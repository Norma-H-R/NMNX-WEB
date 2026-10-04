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
