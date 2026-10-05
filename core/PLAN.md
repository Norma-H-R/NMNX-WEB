# core · 工作计划与注意事项

> 版本：`1.0.0` · 最后更新：`2026-10-05`
> 这份文档**替代**了此前散在各处的临时文档（见文末对照表）。

---

## 一、这个目录是什么

`core/` 是**纯 PHP API 后端**（Laravel 13 + MySQL）。

```
技术栈   PHP 8.4 / Laravel 13 / MySQL（库名 NMNX-web-Server）
端口     127.0.0.1:8000
对外     /api/v1/{public,member,admin}/…
只做     JSON 接口。**不含任何页面、不含前端资源**
```

**它在三个目录里的位置**：`core/`（后端）＋ `face/`（Nuxt 官网）＋ `admin/`（Vue3 后台）。
三者**通过 HTTP 接口通信**，没有共享代码 —— 改后端不影响前端的构建，反之亦然。

---

## 二、现在的状态（2026-10-05）

### 接口规模

```
public  约 26 条  无需登录（内容展示、报告、公告、动态）
member  约 24 条  要会员令牌（投稿、评论、上传、申请、通知、装修）
admin   约 45 条  要管理员令牌 + 具体权限点
client   0 条     EA 接入（**整块未做**，见待办）
```

### 已跑通纵切的模块

| 模块 | 状态 |
|---|---|
`Auth`（管理员登录） | ✅ |
`Member`（会员注册/登录/通知/装修） | ✅ |
`Rbac`（权限/角色） | ✅ 含写接口与回归测试 |
`Content`（文章/公告/动态/回测报告） | ✅ |
`Blog`（博客/评论/互动） | ✅ |
`Forum`（版块/帖子/评论/**版主申请**） | ✅ |
`Product`（产品/授权/申请） | ✅ |
`Media`（**附件上传**/**文件库**/**自媒体账号**） | ✅ |
`Support`（分类标签字典/Html 消毒/**后台概览**） | ✅ |
`Crypto`（AES-256-GCM 字段加密） | ✅ |
`Audit`（**审计日志**） | ✅ 只读，写入待接 |
`Security`（中间件套件） | ✅ **已就绪但未挂路由**（见下） |
`License` / `Client`（授权与 EA 接入） | ⛔ **整块未做** |

---

## 三、⚠️ 注意事项（**动手前必读**，都是踩过的坑）

### 3.1 写 PHP 前先 `php -l` —— 这条最有价值

**本项目的注释里不能出现三种字符**，它们会让**整个应用起不来**，而且报错行号会指向很远的地方：

```
✗ 反引号 `        PHP 的"执行外部命令"运算符，即使写在注释里也会被词法分析器当成运算符
✗ SQL 注释分隔符   正好是"关闭块注释"的那对字符，会提前结束注释、后面变成裸代码
✗ 双连字符 --      与自减运算符同形，写在注释里也会报语法错
```

**实测教训**：`config/security.php` 与 `SecurityService.php` 曾因此**整个站点起不来**，
而当时我提交时写的是"实测通过"（那次实测是假的）。
**现在起：提交 PHP 前逐个 `php -l`**。全仓扫描过一次，除了我那两个文件其它都干净 ——
说明这个坑只有我一个人踩，所以特别写在这里。

### 3.2 模型属性名不要与 Eloquent 内部方法撞名

**实测踩到**：`AuditLog` 有一列叫 `changes`，出参里写 `$this->changes` 恒为空数组，
而单独取值 `$log->changes` **是对的**。

原因：Eloquent 内部有 `getChanges()`（"自上次同步以来被改过的属性"），
而魔术属性访问遇到同名方法时**会先走方法**。
**修法**：写 `$this->getAttribute('changes')`。

**其它要避开的同名**：`getOriginal` / `getKey` / `getAttributes` / `wasChanged` …

### 3.3 空串与 null 的三态区分（编辑带密钥的表单时必踩）

Laravel 默认把请求里**所有空串转成 null**。这对大多数字段没问题，
但会**破坏"清空某个字段"的语义**：

```
运营清空密钥框并保存 → 请求体是 {"app_secret": ""} → 被转成 null
→ 校验规则 string 拒绝 null → 422「app_secret 必须是字符串」→ 清空操作做不成
```

**本项目已处理**：`bootstrap/app.php` 里用 `KeepEmptyStrings` 中间件
**替换**了框架默认的 `ConvertEmptyStringsToNull`，白名单里放 `app_secret` / `encoding_aes_key`。

⚠️ **注意**：`ConvertEmptyStringsToNull::except()` **这个方法不存在**
（`TrimStrings` 有，它没有）。我第一次想用那个、结果**整个应用起不来**。
正确做法是继承并覆盖受保护的 `transform()`。

业务侧要区分三态：**不传（保持）/ 传空串（清空）/ 传新值（替换）**，
用 `array_key_exists()` 判断，**不要用 `??` 或 `empty()`**。

### 3.4 `??` 在"键存在但值为 null"时也返回右边

**本轮踩了两次**。写 `$json['data']['hue'] ?? 'X'` 时，如果键存在而值是 `null`，
它会返回 `'X'` —— 看起来像"接口没返回这个字段"。
**要判断"键是否存在"就用 `array_key_exists()`**。

### 3.5 权限点必须先确认存在再挂

路由上写 `->middleware('permission:xxx.yyy')`，如果那个 key **没登记在权限字典里**，
**owner 也会被拦在门外**（403），而错误信息看不出是"拼错了"。

**动手顺序**：先在 `database/seeders/RbacSeeder.php` 里加 key → 跑 seed →
再到路由上挂。已存在的 key 见 `docs/permissions.md` 的矩阵。

### 3.6 提交纪律

```
✗ 禁止 git add -A（曾把 node_modules 推上去）
✗ 禁止 git add <目录>（会把别人的半成品一起带走；实测误提交过 mine.vue）
✓ 提交前先 git status 看那个目录里到底有什么，然后**显式列路径**
✗ 提交消息里别出现未转义的 () & < > —— shell 会当成重定向，
  实测造出过 core/count()、core/delete().'、all()) 这种真实文件
  （其中三个曾是**被提交进仓库**的，已在 0989fb5 清掉）
  → 消息长时写进文件用 git commit -F
```

### 3.7 验证脚本的两条铁律

```
① 碰 Eloquent 前**先 bootstrap**：
   $app = require __DIR__.'/core/bootstrap/app.php';
   $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
   否则报 connection() on null

② 测中文参数**必须 URL 编码**（rawurlencode），
   否则 curl 连请求都不发（HTTP 0），而脚本若不检查状态码就会显示成"没数据"
```

### 3.8 本机环境的一处坑

**火绒会拦截文件写入**（现象：写入工具报成功但磁盘上没有文件，静默失败）。
写文件后**立刻 `dir` 验证**，不要相信"报告成功"。

---

## 四、待办（按优先级）

### 4.1 🔴 安全模块**未挂路由**（就绪但未生效）

`App\Modules\Security\Http\Middleware\*` 六个中间件已写好并在 `bootstrap/app.php`
**注册了别名**，但**默认没挂到任何路由上**。

启用顺序（详见 `docs/security-module.md`）：
```
① security.headers   最安全，可全局启用
② security.input     会误伤，**先只开日志观察**再真拦
③ security.body      **绝不挂上传路由**（它是 2MB，上传是 20MB）
④ security.bruteforce 挂上后**必须**在登录控制器里调 recordLoginFailure()，
                     否则永远不会锁（"挂上了却完全不生效"的典型）
```

### 4.2 🟠 推迟的高危动作（**全都要审计，所以审计是前置**）

用户明确："等整个网站全部落地时再统一处理安全"。
以下动作**功能上该做、但刻意没做**（做错了比不做更糟）：

```
S-1 改用户角色（admin UserView 的按钮在，但提交只改内存）
S-2 配个人权限（全项目至今没有写 user_permissions 的代码）
S-3 封禁/禁言
S-4 通过资格申请 / 版主申请（会真的发资格、挂版块管理权限）
S-5 管理员注册
S-6 自媒体推送
```

**共同要求**：独立权限点 + 不许改自己 + 不许动 owner + 服务端二次确认 + **审计留痕**。

### 4.3 🟠 已就绪但没接的**写入**

```
审计的写入     AuditService::record() 写好了，但**没有业务动作在调它** ——
              目前只有 AuditLogSeeder 灌的演示数据。
              等 4.2 那批动作落地时，它们应当一并调 record()。
通知的写入     notifications 表与读接口就绪，但"有人回复时产生一条通知"没接 ——
              那要跨越评论模块，规则（要不要给自己发、重复触发怎么办）
              要和通知中心一起设计。所以现在 /notices 那栏是空的（这是诚实的）。
```

### 4.4 ⛔ 整块未做

```
License / Client 模块（授权与 EA 接入）—— routes/api.php 里是空组
  影响：官网账户页的"授权 / 设备 / 战报 / 订单"四块仍是占位数据
自媒体**真的对接微信**：MediaDriver 接口 + 微信驱动 + 回调验签 +
  消息幂等入库 + 自定义菜单下发 + 三种绑定方式
  （本轮只做了账号的增删改查与凭据加密，见 docs/modules/15-media.md 的待办）
后台的写入页面：公告 / 动态 / 回测报告 / 自媒体 —— 前端页面会有，写接口待补
```

### 4.5 🟡 测试覆盖

```
已有     86 个测试（Auth / Rbac / Content / Member / Support）
缺       Blog / Forum / Product / Media / Security 五组接口**零测试**
```
**这不是形式主义**：本轮修掉的 6 个后端缺陷里，
**有 4 个是"看起来正常工作"的类型**（读得到写不了、静默 500），
没有测试就发现不了。

---

## 五、常用命令

```bash
php artisan migrate --force              # 迁移
php artisan db:seed --class=RbacSeeder --force   # 权限字典（**改权限后必跑**）
php artisan db:seed --class=MediaAccountSeeder --force  # 自媒体演示数据
php artisan db:seed --class=AuditLogSeeder --force      # 审计演示数据
php artisan db:seed --class=ReportSeeder --force        # 回测报告数据
php artisan test --no-ansi               # 测试（当前 86 passed）
php artisan route:list --path=admin      # 看某个分组的路由
php artisan db:show --counts             # 各表行数
php -l <file>                            # ⚠️ 写 PHP 后**必做**
```

---

## 六、文档地图（归拢后）

| 文档 | 内容 |
|---|---|
`PLAN.md`（本文） | 工作计划、注意事项、待办 |
`docs/README.md` | 文档总入口 |
`docs/standards.md` | 代码规范（**铁律**在那里） |
`docs/coordination.md` | 多工具链协作纪律与进度表 |
`docs/security.md` | 安全清单（含**推迟处理**的高危动作） |
`docs/security-module.md` | 安全中间件的启用指南 |
`docs/permissions.md` / `permissions-model.md` | 权限矩阵与模型 |
`docs/database.md` | 表与字段字典 |
`docs/requirements.md` | 需求编号（A-*/B-*/C-*） |
`docs/integration-map.md` | 前后端接口总览 |
`docs/client-api-contract.md` | EA 接入协议（**未实现**，先定协议） |
`docs/modules/*.md` | 各模块的详细设计（**改模块前先读对应那份**） |
`docs/CHANGELOG.md` | 变更历史（体量最大的一份） |

**归拢说明**：本文替代了以下散落文档（内容已并入，原件删除）：
`WORKLOG-2026-10-04.md`、`WORKLOG-2026-10-05.md`、`WORKLOG-2026-10-05-auth.md`、
`docs/FRONTEND-TODO.md`、`docs/cleanup-backlog.md`、
`admin/BACKEND-TODO-announcement.md`、`admin/BACKEND-TODO-comment-post.md`、
`HANDOFF-face-wiring.md`。
