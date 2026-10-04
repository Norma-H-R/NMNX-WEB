# 安全审查与待修清单

> 文档版本：`1.0.0` · 首次审查：`2026-10-04`
> **⚠️ 本文件的「待修项」按用户决定：留到项目最后统一修，不在功能开发期插入。**
> 但**P0 两条必须在任何对外发布之前解决**（见下）。

---

## 🔴 决定：这些先记下来，最后统一修

用户 2026-10-04 明确：
> "先把修 bug 这个提到文档中做重点标记，我们这个要留到项目最后修。"

**为什么这个决定是合理的**：
- 现在没有对外入口（`face` 还在用前端假数据，没真连库），P0 的提权路径**打不到外网**；
- 项目还在"模块一个接一个"的阶段，中途插安全重构会打乱节奏，还容易和并行任务链撞车。

**但必须守住的底线（两条，铁律级）**：

1. **🚨 任何对外发布（真实用户能访问）之前，P0 必须清零。** 现在没入口 ≠ 永远没有；
2. **🚨 P1 里的"结构性风险"要在对应模块动手时就顺手带上** ——
   它不是"将来记得修"，而是"每次新写接口时都要遵守的写法"（见 R1）。

---

## 一、总体结论（首次审查）

| 维度 | 结论 |
|---|---|
| **SQL 注入** | ✅ **干净** —— 全仓仅 6 处原始 SQL，全部安全；无列名注入面；无 `$request->all()` 入库 |
| **提权** | 🔴 **有 1 条可直接利用的真漏洞**（P0-1） |
| **XSS** | 🔴 **前端 1 处确认漏洞**（P0-2）；后端 Markdown 渲染配置正确 |
| **越权（IDOR）** | ✅ 当前安全，但**没有安全网**（P1-1，结构性风险） |
| **限流** | 🟠 写接口几乎都没挂（P1-2） |
| **批量赋值** | ✅ 干净 —— 全仓零命中 `$request->all()` → `create/fill` |

---

## 二、🔴 P0 —— 真漏洞（对外发布前必须修）

### P0-1 后台 RBAC 写接口漏挂 `permission:` → **任何管理员可提权成超级管理员**

**位置**：`core/routes/api.php:158-166`

```php
Route::middleware('auth:admin')->group(function () {
    ...
    Route::post('/permissions', ...);                          // ← 无 permission:
    Route::patch('/permissions/{permission}', ...);            // ← 无
    Route::delete('/permissions/{permission}', ...);           // ← 无
    Route::post('/roles', ...);                                // ← 无
    Route::patch('/roles/{role}', ...);                        // ← 无
    Route::delete('/roles/{role}', ...);                       // ← 无

    // 对比：博客那两条是挂了的（另一条任务链做的）
    Route::get('/blogs', ...)->middleware('permission:blog.read');
    Route::post('/blogs/{blog}/hide', ...)->middleware('permission:blog.publish');
});
```

**为什么能提权**：`RbacService::updateRole()`（`RbacService.php:259-288`）**只挡 `grants_all` 的 owner**，
其它角色随便改基线；写完 `flush()`，**下一个请求立刻生效**。所以：

```
PATCH /api/v1/admin/roles/{我自己的角色}
{ "permissions": ["system.role", "user.delete", "license.issue", …全部 121 个] }
```
→ 提权完成。任何拿到 `auth:admin` 令牌的账号都能做（包括 `moderator` 这种低权限管理员）。

**触发条件**：能登录后台 + 有任一管理角色。**这是"当前就能打"的，不是"将来可能"。**

**修法**（改动极小）：6 条各补 `->middleware('permission:system.role')`。
权限点 `system.role` **早就存在**（见 `docs/permissions.md`）。

**回归测试**：低权限管理员改角色 → 期望 403。

---

### P0-2 评论前端 `v-html` 消费未过滤文本 → **存储型 XSS**

**位置**：`face/app/components/comment/CommentNode.vue:59`（配合 `:40-45` 的 `withLinks`）

```ts
function withLinks(text: string) {
  return text.replace(/(https?:\/\/[^\s]+)/g, '<a href="$1" …>$1</a>')
}
// 模板：
<p class="node__body" v-html="withLinks(comment.body)" />
```

**问题方向反了**：后端把评论**当纯文本存**（正确 —— `CommentRequest.php:80` 只校验 `string|max:2000`，
评论**刻意不支持 Markdown**），但**前端把它喂给了 `v-html`**。

**利用**：任意会员发一条评论 `<img src=x onerror=alert(1)>` → 所有看到这条评论的人**浏览器里执行**。
（`<script>` 标签经 `innerHTML` 不执行，但 `<img onerror>` / `<svg onload>` 会。）

**修法**：前端改 `{{ }}` 文本插值，链接用组件渲染（不要用字符串拼 HTML）。

---

## 三、🟠 P1 —— 结构性风险（改动大，但要"边做边守"）

### P1-1 路由模型绑定没有归属 scope ——"没有安全网的斜坡"

**现状**：`{blog}` / `{comment}` / `{role}` 的归属校验**100% 靠每个 Service 自觉调用**：
- `BlogRequest::authorize()` 恒 `true`（`BlogRequest.php:60-63`，注释明说"是不是我的由 Service 判"）；
- 全库**没有** `Route::model()` / `resolveRouteBinding()` / `getRouteKeyName()`。

**当前安全**：`BlogService::update/delete/togglePublish` 四处都调了 `assertOwner`（`:306/:368/:395`，
定义在 `:432-439`，不匹配抛 404 而非 403 —— 避免泄漏存在性）；`CommentService::delete` 也是。

**风险**：将来谁加一个 `POST /member/blogs/{blog}/flag`，**只要忘了写归属判断就是 IDOR**，
而**光看路由文件完全看不出来**（`auth:member` 只保证"登录"，不保证"是你的"）。

**修法**：给 `Blog`/`Comment` 加路由级 scope，把"默认放行、靠自觉拦截"翻成"**默认拒绝**"。

**⚠️ 铁律级提醒（对应上面的底线 2）**：**在这个改动落地之前，每新增一个带 `{模型}` 的写接口，
都必须在 Service 里写归属判断**，并在模块文档的接口表里标出来。

---

### P1-2 写接口几乎都没限流

**现状**：只有 3 条挂了 `throttle`（`api.php:94/97/140` —— 会员注册/登录、管理员登录）。

**没有限流的写接口**：
```
POST   /member/blogs                    发博客
POST   /member/blogs/{blog}/publish     发布
POST   /member/blogs/{blog}/reactions   互动
POST   /comments                        评论
POST   /comments/{comment}/reactions    评论互动
```

**后果**：评论/互动可无限刷 —— 而 `like_count` / `comment_count` 是**冗余计数列**，
刷出来的数字会**直接写进库**（对账命令 `blog:recount` 还没做）；也能用于写库 DoS。

**修法**：加一条 `throttle:api-write`，挂到所有写接口上。

---

### P1-3 两处"当前不可利用、但按常规写法写就会变漏洞"

这类最需要盯 —— 因为它防的是**未来某一次正常编码**：

| 位置 | 风险 | 条件 |
|---|---|---|
| `ForumPost.php:50` — `body_html` 在 `$fillable` 里，而 **Forum 模块还没有任何 `Str::markdown`/`renderHtml` 调用** | 绕过 `html_input='strip'` 的 XSS 过滤 | 实现 `ForumService` 时若把请求里的 `body_html` 直接落库 |
| 将来可能的 `PUT /admin/users/{user}` | 请求驱动赋权 = 任何管理员能给任何人发 owner | 只要写成 `$user->role_id = $request->input('role_id')` |

**加固建议**（随手可做）：
- Forum 落地时**必须**走 `BlogService::renderHtml()` 那套（现在它是唯一且正确的渲染点）；
- `RbacService` 层加"调用者是否有权改该角色"的校验，别只靠路由中间件；
- `ReactionService.php:379` 的列名变量 `$column` 加白名单断言（`in_array(..., true)`）——
  当前来源可信（内部映射），但缺断言；
- `EnsurePermission.php:78` 的 `?? $request->user()` 兜底改成**显式抛异常** ——
  防将来有人写出 `auth:sanctum`（provider=null，放行任何令牌）的路由。

---

## 四、✅ 已确认安全（附证据，供复查）

| 项 | 证据 |
|---|---|
| 6 处原始 SQL 全安全 | `PublicBlogController:90`（硬编码字面量，`sort` 只做 `===` 比较）；`BlogService:215-219`；`CommentService:483/514`（列名硬编码 + 整数增量）；`ReactionService:379`；`backfill_users_public_id:71` |
| `tag`/`q` 过滤 | 第三参数走 **PDO 参数绑定**，即使含 `"` `%` 也注入不了（只是匹配语义偏差，属业务问题） |
| 无列名注入面 | 全仓 `orderBy` 的列名**全是硬编码字面量**；没有任何 `orderBy($request->…('sort'))` |
| 无裸 SQL 执行 | 搜 `unprepared` / `PDO::query` / `DB::statement` → **零命中** |
| 注册不能提权 | `MemberAuthService::register:70-79` 逐字段赋值；`role_id` 固定 `member`（`:76`），**不读请求** |
| 无批量赋值 | 搜 `$request->all()` / `create($request` / `fill($request` → **零命中** |
| `permission:` 主体不可伪造 | 主体只来自守卫（`EnsurePermission:78`）；权限由 `effectiveFor` 服务端算；**有回归测试**：请求体塞 `role/permissions/grants_all` 照样 403 |
| `/me` 不能查别人 | `permissionsOf()` **不接受任何 id 参数**；`/member/blogs`、`/stats` 均 `where('user_id', 自己)` |
| 后台守卫覆盖完整 | `api.php:143` 的 `auth:admin` 组把 `/me`、permissions×4、roles×4、blogs×2 全包住了（**只缺 `permission:`**） |
| 后端 Markdown 渲染 | `BlogService:486-492` 显式 `html_input => 'strip'` + `allow_unsafe_links => false`；全仓唯二渲染点都经它 |
| 守卫双向隔离 | `GuardIsolationTest` 钉死：会员令牌过不了 `auth:admin`，反之亦然 |

---

## 五、待修清单（收尾时逐条打勾）

```
🔴 P0-1  6 条 RBAC 写接口补 permission:system.role          ← 对外发布前必须
🔴 P0-2  CommentNode.vue 去掉 v-html，改文本插值             ← 对外发布前必须
🟠 P1-1  Blog/Comment 加路由级归属 scope（默认拒绝）
🟠 P1-2  写接口补 throttle:api-write
🟠 P1-3  Forum 落地必须走 renderHtml；RbacService 加调用者校验；
        ReactionService 的 $column 加白名单；
        EnsurePermission 的兜底改显式抛异常
⚪ 复查   本文件第 4 节的"确认安全"项，在有新接口后重新走一遍
```

> **每次功能开发都可能引入新的安全面** —— 所以这份清单不是一次性的。
> 建议做法：**每完成一个模块，把该模块的接口按第 1 节的四个维度过一遍**，
> 结论追加到本文件。这也是 `standards.md` 铁律 4「一个模块端到端做完」的一部分。

---

## 六、2026-10-04 追加：状态更新 + 推迟处理的高危动作

> **用户决定（2026-10-04）**：
> "安全性问题全都记录到文档里去。**我们等整合前后端全部沟通完毕之后，统一去处理安全问题。**"
> 所以本节是**收集**，不是"以后再说" —— 每一条都写清了**风险**与**要做什么**，
> 到时候照着做即可，不需要重新调查一遍。

### 6.1 已关闭（原 P0 / #3）—— 这一节的价值在于"别再重复查"

| 原编号 | 问题 | 处理 | 验证 |
|---|---|---|---|
| **P0-1** | 六条 RBAC 写接口漏挂 `permission:` → 任何管理员可把自己改成超管 | 全部补 `permission:system.role` | 新增 `RbacWritePermissionTest`（4 条），逐条确认拒绝**且库里真的没被改动** |
| **P0-2** | 评论 `v-html` 消费未过滤文本 → 存储型 XSS | `CommentNode.vue` 改为**只切片段 + 文本插值**，链接单独渲染（正则只认 `http(s)://`） | 代码审查 |
| **#3** | 三个详情页前端 `marked` 渲染 UGC | 博客/产品/论坛详情页**全部改为吃后端 `body_html`** —— 全站只剩 `Support\Markdown` 一个渲染入口 | 页面实测 |

**结论：安全审查里"当前就能打"的洞已经清零。** 下面全是**结构性风险**与**推迟的高危动作**。

### 6.2 🔴 推迟的高危动作（**这些是"做错了比不做更糟"的一类**）

用户明确要求**安全统一设计**，所以下面这些**功能上该做、但我刻意没做** —— 它们都需要同一套防护，一起做才一致：

| # | 动作 | 为什么危险 | 做的时候必须满足 |
|---|---|---|---|
| **S-1** | `PATCH /admin/users/{id}` 改**角色** | 等于**发身份**：能把自己提成 owner | 路由挂**独立**的 `user.role`（不是 `user.edit`）；**不许改自己的角色**；**不许改 owner**；服务层再校验一次"调用者够不够格动这个角色" |
| **S-2** | `PATCH /admin/users/{id}` 配**个人权限** | 全项目**至今没有写 `user_permissions` 的代码**（见 P1-3）——这是**第一次**开这个口子 | 挂 `user.permission`；**不许给自己加权限**；要记录"谁在什么时候给谁加了什么"（审计） |
| **S-3** | `POST /admin/users/{id}/status`（封禁/禁言） | 能把任何人（含超管）踢下线 | 挂 `user.ban` / `user.mute`（两个 key 已存在、语义分开）；**不许封自己**；**不许封 owner** |
| **S-4** | `POST /admin/trial-applications/{id}/approve`（通过申请） | 会**真的发资格**（下游发授权） | 挂 `product.grant` 类权限；二次确认；**发资格与改状态要在同一事务里**（否则会出现"显示已通过但没发资格"） |
| **S-5** | `POST /admin/register`（管理员注册） | 后门：能自己造一个管理员账号 | **默认不开放**；真要做应落"**待审核申请**"而不是直接建号；挂 `system.admin` |
| **S-6** | `POST /admin/media/*`（自媒体推送） | 能**以官方名义对外群发** | 挂 `media.publish`；内容留痕；频率限制 |

> **共同要求（做 S-1~S-6 时一并落地）**：
> 1. **审计留痕** —— 这六个动作每一个都必须落审计日志（谁、何时、对谁、改了什么）。
>    审计模块（05）**还没做** ✗，所以它其实是这六个动作的**前置**。
> 2. **二次确认**在服务端体现为"要求显式传一个确认字段"（如 `confirm: true`），
>    不能只靠前端弹窗 —— 前端拦不住手写的请求。
> 3. **不许自伤/自升**：所有"改自己"的路径都要显式拒绝，写测试钉住。

### 6.3 🟠 本轮新引入的面（附件上传）

| # | 项 | 现状 | 待办 |
|---|---|---|---|
| **U-1** | 可执行文件伪装上传 | ✅ **已挡**：白名单 + `mimetypes:`（查**内容**不查扩展名）。实测把 PHP 代码改名成 `.png` → **422** | — |
| **U-2** | 上传配额 | ⛔ 无：单个文件有上限（`config/upload.php`），**但没限"每人每天多少/总量多少"** | 加按用户的配额（`uploads` 表已有 `user_id` 与 `size`，能直接算） |
| **U-3** | 恶意内容（病毒/宏） | ⛔ 无扫描 | 接入扫描或至少**禁止他人下载后直接打开**（下载走 `Content-Disposition: attachment`） |
| **U-4** | 软删文件不清理 | ⛔ `uploads` 软删只是标记，**盘上的文件还在** | 清理命令（扫软删记录 + 孤儿文件）。注释里写了"删记录不等于删文件"是**刻意**的，但要有配套命令 |
| **U-5** | 对象存储的**私密文件** | ⛔ 现在所有上传都进可公开访问的盘 | 私密文件（对账单等）走另一个 disk + 签名 URL |
| **U-6** | SVG 上传 | ⚠️ 白名单里**有 `image/svg+xml`** | SVG **能内嵌脚本**：要么去掉它，要么只当下载不给内联展示 |

### 6.4 🟠 仍然存在的结构性风险（第一~五节里那几条）

```
P1-1  路由模型绑定没有归属 scope —— 归属校验靠每个 Service 自觉调用
      → 新增带 {模型} 的写接口时忘了判归属，就是直接 IDOR，而且路由文件上看不出来
P1-2  写接口几乎都没限流（只有登录/注册挂了 throttle）
      → 评论/互动可无限刷，而 like_count 等是**冗余计数列，会被写脏**
P1-3  ForumPost.body_html 在 fillable 里但 Forum 没走渲染入口
      → 加了 Support\Markdown 唯一入口后风险降低，但**没有测试钉住**
P1-4  EnsurePermission 的 `?? $request->user()` 兜底
      → 若将来有人写出 auth:sanctum（provider=null，放行任何令牌）就会拿到"任意类型主体"
P1-5  queue:work 没在跑 —— 一旦有 dispatch() 会**静默堆积不报错**
```

### 6.5 🟡 测试基建的一处隐患（会让人误判）

测试环境里 **owner 的角色基线未展开**（真实环境实测有全部 121 个权限并真能发布删除）。
表现是"权限测试里 owner 也被拒"，我为此在 `PostApiTest` 里**标了 2 条 incomplete**——
**没有删掉断言**，因为"有权限能通过"这一半恰恰是最容易写成假绿的。
`RbacApiTest` 的根因（裸造管理员、没有 `user_id`）已修；本项待排查。

### 6.6 统一处理时的建议顺序

```
① 先做审计模块（05）—— 6.2 那六个高危动作**全都依赖它**，它是前置而不是收尾
② 然后 S-1 → S-3（用户管理写接口，含三条不许：不许自升、不许改 owner、不许自封）
③ 再做 S-4 / S-5（申请通过、管理员注册）
④ P1-1（路由归属 scope）—— 改动面大，放在写接口都稳定之后
⑤ P1-2 限流、U-2~U-6（配额、扫描、清理、私密盘、SVG）—— 加固类，可并行
⑥ 最后复查第一~五节的"确认安全"项（接口变多了，要重新走一遍）
```

### 6.7 2026-10-05 追加：本轮安全相关的发现与加固

> 本轮做的是"把页面接上真接口"，顺带处理了几个**够得着**的安全面。
> 下面按"已加固"和"新增待办"分开。**仍然遵守用户定的规矩：不在这轮做大改造。**

**已加固（都在本轮实测过）**

| # | 项 | 说明 |
|---|---|---|
| **S-7** | 附件上传**只信内容不信扩展名** | 校验用 `mimetypes:`（查文件真实内容）而不是 `mimes:`（只看扩展名）。实测：把 PHP 代码改名成 `.png` 上传 → **422 被拒** ✓ |
| **S-8** | 附件**同内容不重复落盘** | 按 `sha256` 去重，且**范围限定在同一个人** —— 跨用户复用会让"删掉自己的文件"影响别人 |
| **S-9** | 公开接口**不吐作者联系方式** | 新增的作者接口只给 `public_id` / 名字 / 统计，**不给邮箱手机状态** —— 那是匿名访客都能调的接口，吐出去等于送一份通讯录 |
| **S-10** | 作者接口**非法 id 不 500** | 路由加 `whereNumber` 约束。不加的话控制器签名是 `int $id`，`/authors/abc` 会抛类型错误变成 **500**（而不是干净的 404） |

**新增待办**

| # | 项 | 现状 | 为什么现在不做 |
|---|---|---|---|
| **S-11** | 博客**编辑回填**接口是新增的读接口 | `GET /member/blogs/{id}`，要 `auth:member`，且**只出自己那篇**（不是作者一律 404，不泄漏存在性） | 已按规矩实现；列在这里是因为**"新增读接口"也是新暴露面**，统一复查时要一起过一遍 |
| **S-12** | 后台**用户详情**接口的授权与活动恒为空 | `licenses` / `activity` 后端返回 `[]` | 刻意**不按 id 编造授权码和 IP** —— 后台看到假数据会让人以为"这个人真有这张授权"。等 License（03）与审计（05）落地 |
| **S-13** | 后台**三个写操作仍未做**，但界面**保留着按钮** | `SystemAdminsView` 的"设为管理员/移除/保存"、资格申请页的"通过/拒绝" | 已把提示改成明确的"**尚未落库**"，**不做看起来成功其实没写库的假动作**。真正实现要等 S-1~S-4 那批 |

**一条经验（值得写进纪律）**

> **"界面上的写操作"和"真的写库"必须一眼可辨。**
> 本轮我在后台把三个未实现的写操作从 `message.success("已更新…")` 改成
> `message.warning("…**尚未落库**…")`。原因是：**假成功比不做更危险** ——
> 运营会以为权限已经改完，然后在真实事故里才发现根本没生效。
> 这条同样适用于"前端乐观更新"：乐观可以，但**失败必须回滚并且要说出来**。
