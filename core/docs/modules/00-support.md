# 模块 0 · Support（公共层）

> 文档版本：`0.3.0` · 最后更新：`2026-10-04`

## 状态

**已实现**。三部分：

1. **协议三件套**（一期完成）：统一响应体、错误码、异常转 JSON。
2. **全局分类与标签**（2026-10-04 新增）：`categories` / `tags` 两张字典表
   + `categorizables` / `taggables` 两张多态关联表，服务文章 / 博客 / 论坛。
3. **富文本消毒**（2026-10-04 新增）：`Html` —— 全项目唯一的 HTML 白名单过滤入口。

## 职责

- 定义**统一的 API 响应体**（四字段结构），所有模块的出参都按它返回
- 定义**错误码**，给前端与 EA 客户端一套稳定的机器可读标识
- 把框架抛出的异常统一转成上面那套结构（不返回 HTML、不重定向）
- 提供探针接口
- **全局分类与标签字典**（横切能力，不归任何单一内容模块）
- **富文本 HTML 消毒**（`Html`），以及仍在用的 Markdown 渲染（`Markdown`）

**不负责**：内容本身的业务规则（那属于 Content / Blog / Forum）。
本模块的 Service 只认 `Model`，**不认识"文章/博客/帖子"这些概念** ——
这正是它能被三个模块共用的原因。

## 全局分类与标签（新增）

### 为什么放这里

分类与标签要被 Content（文章）、Blog（博客）、Forum（论坛）**同时**使用。
挂在任何一个业务模块下都会让另外两个反向依赖它。

### 四张表

| 表 | 说明 |
|---|---|
| `categories` | 全局分类。`slug` 唯一、有 `description` 与 `hue`（主题色相），**没有 `use_count`**（分类只十几个，"多少个内容用了它"用一次 `COUNT(*)` 就够，不值得维护冗余计数） |
| `tags` | 全局标签。`slug` 唯一、有 **`use_count`**（冗余计数，挂/摘时同事务 ±1） |
| `categorizables` | `(category_id, categorizable_type, categorizable_id)` 多态关联，唯一约束防重复挂 |
| `taggables` | `(tag_id, taggable_type, taggable_id)` 同理 |

⚠️ `*_type` 存的是**模型全类名**（如 `App\Modules\Content\Models\Post`，已经 33 字符），
两列都给 **128** —— 按"字符串"想当然给 32 会静默截断。

### `is_private` 是**权限边界**，不是显示开关

`is_private = true` 表示"**只有官方能挂**"：

- **会员侧**（`$allowPrivate = false`）：私有项**既不可见、也不能挂**。
  传了私有 id 会**直接抛错**，不是静默忽略 —— 静默忽略会让调用方以为保存成功了。
- **公开出参**：私有项不出现（但内容本身照常展示，只是那个标签不显示）。
- **后台**：看得到、能编辑、能挂（不然运营没法用）。

过滤的**位置**很讲究：`TaxonomyService::linksOfMany()` **不过滤**
（后台在用，必须看得见），公开过滤是**调用方（控制器）的责任**。

### 对外接口

| 方法 | 路径 | 鉴权 | 说明 |
|---|---|---|---|
| GET | `/api/v1/public/taxonomy/categories` | 无 | 公开分类（不含私有，**不返回 `is_private`**） |
| GET | `/api/v1/public/taxonomy/tags` | 无 | 公开标签（同上） |
| GET | `/api/v1/admin/taxonomy/categories` | `article.category` | 后台分类（**含私有**） |
| POST | `/api/v1/admin/taxonomy/categories` | `article.category` | 新建分类 |
| PATCH | `/api/v1/admin/taxonomy/categories/{id}` | `article.category` | 修改分类 |
| DELETE | `/api/v1/admin/taxonomy/categories/{id}` | `article.category` | 删除分类（**被引用时 422**） |
| GET/POST/PATCH/DELETE | `/api/v1/admin/taxonomy/tags…` | `article.category` | 标签同理 |

⚠️ 权限点统一用 **`article.category`**：字典是全局唯一的，用 `article.category` 与
`blog.category` 两个 key 管同一份数据必然打架（"能改文章分类却改不了全局字典"说不通）。

⚠️ **删分类与删标签规则不同**（刻意）：分类**被引用时不允许删**（422，直接删会让内容
静默少一个分类）；标签**允许**带引用删（轻量、数量多，"先清干净引用"实际做不到）。
要"保留标签但不再让人选"，用 `is_private` 或排序，别删。

### 关键类

| 位置 | 类 / 方法 | 说明 |
|---|---|---|
| `Support/Services/TaxonomyService.php` | `categories(bool $includePrivate)` / `tags(bool)` | 字典列表（过滤在 SQL 里做，不是拿回来再 filter） |
| 同上 | `createCategory/updateCategory/deleteCategory` | 字典维护（`updateCategory` **允许改 slug**，分类是内部字典） |
| 同上 | `syncCategories(Model, int[], bool $allowPrivate)` | **整组替换**某条内容的分类（空数组 = 清空） |
| 同上 | `syncTags(Model, int[], bool $allowPrivate)` | 同上，且**在同事务里维护 `use_count`** |
| 同上 | `categoriesOf(Model)` / `tagsOf(Model)` | 读单条内容的分类/标签（**不过滤私有**） |
| 同上 | `categoriesOfMany(class, ids)` / `tagsOfMany(class, ids)` | 列表页批量读（**一次查完**，避免 N+1） |
| `Support/Models/Category.php` | `Category::payload($category, bool $withPrivateFlag)` | 出参形状（公开与后台共用） |
| `Support/Models/Tag.php` | `Tag::payload($tag, bool $withPrivateFlag)` | 同上；**没有"标签 → 内容"的关联方法**（反向要知道具体内容类型，由调用方按类型查） |
| `Support/Http/Controllers/PublicTaxonomyController.php` | — | 公开字典 |
| `Support/Http/Controllers/AdminTaxonomyController.php` | — | 后台字典 CRUD |

## 富文本消毒：`Support\Html`（新增）

正文格式从 Markdown 改成 HTML（用户 2026-10-04 定）之后，**它就是用户可控输入**。
不洗就落库 = **存储型 XSS**（`docs/security.md` P0-2）：
任何人都能在正文里塞 `<img src=x onerror=fetch('/api/v1/admin/...')>`，
而这类正文会以**管理员的身份**在后台渲染。

| 位置 | 方法 | 说明 |
|---|---|---|
| `Support/Html.php` | `Html::sanitize(?string): string` | 白名单消毒（`symfony/html-sanitizer` + `allowSafeElements()`） |
| 同上 | `Html::toPlain(?string, int): string` | 取纯文本（摘要用）；**先消毒再 strip_tags** |
| 同上 | `Html::isEmpty(?string): bool` | 判"看起来是空的"（TipTap 空稿是 `<p></p>`，不是空串） |

⚠️ **白名单而不是黑名单**：黑名单（"过滤 script 就行"）对 `<svg onload>`、
`<math href>` 这类绕过必漏，白名单不会。`class` 要留着（编辑器的高亮/对齐/代码语言都靠它），
`colspan`/`rowspan` 要显式补（W3C 的安全属性集合里没有，剥掉表格就散架）。

⚠️ **前端过滤一律不算数** —— 攻击者直接打 API 就绕过去了。防线只有服务端这一条。

`Support\Markdown` **仍然保留**：博客 / 论坛 / 种子数据还在用它（见 CHANGELOG 0.30.0 待办）。

## 响应体结构（固定四字段）

```json
{
  "code":    "OK",
  "message": "成功",
  "data":    { "id": 1 },
  "meta":    {}
}
```

| 字段 | 说明 |
|---|---|
| `code` | **机器可读**，见 `ErrorCode`。**客户端按它分支** |
| `message` | 人读文案，将来国际化。**客户端不要拿它做判断** |
| `data` | 成功时为业务数据；失败时恒为 `null`。为空时输出 `{}`（不是 `[]`），客户端可无条件按对象取字段 |
| `meta` | 附加信息：分页、错误上下文。**永远是对象**，为空时输出 `{}` |

中文不做 `\uXXXX` 转义（`JSON_UNESCAPED_UNICODE`），字节数更小、日志可读。

## 对外接口

| 方法 | 路径 | 鉴权 | 说明 | 状态 |
|---|---|---|---|---|
| GET | `/api/v1/health` | 无 | API 探针，返回服务名与**服务器时间**（EA 侧对时用） | ✅ |
| GET | `/up` | 无 | Laravel 内置健康检查 | ✅ |
| GET | `/` | 无 | 根探针（web 层，纯 JSON 无视图） | ✅ |

## 关键类与函数

| 位置 | 类 / 方法 | 说明 |
|---|---|---|
| `app/Modules/Support/Http/ApiResponse.php` | `ApiResponse::ok(array $data = [], array $meta = []): JsonResponse` | 成功响应，HTTP 200 |
| 同上 | `ApiResponse::fail(string $code, array $meta = [], ?string $message = null): JsonResponse` | 失败响应，**状态码由错误码反查**，不在这里传 |
| 同上 | `ApiResponse::JSON_OPTIONS`（private const） | `JSON_UNESCAPED_UNICODE \| JSON_UNESCAPED_SLASHES` |
| `app/Modules/Support/ErrorCode.php` | `ErrorCode::httpStatus(string $code): int` | 错误码 → HTTP 状态码；未登记一律 **500**（刻意） |
| 同上 | `ErrorCode::message(string $code): string` | 错误码 → 默认中文文案（兜底用） |
| 同上 | `ErrorCode::has(string $code): bool` | 是否已登记 |
| `app/Modules/Support/Exceptions/ApiException.php` | `new ApiException(string $errorCode, ?string $message = null, array $meta = [], ?Throwable $previous = null)` | 业务异常。消息留 null 时取默认文案 |
| 同上 | `->errorCode(): string` / `->meta(): array` / `->httpStatus(): int` | 取业务码 / 上下文 / 对应状态码 |

### 异常 → 响应体的映射（在 `bootstrap/app.php`）

| 抛出的异常 | 转成 | HTTP |
|---|---|---|
| `ApiException` | 它自己带的错误码 | 由 `ErrorCode::httpStatus()` 反查 |
| `ValidationException` | `SYS_VALIDATION`，明细在 `meta.errors` | 422 |
| `AuthenticationException` | `SYS_UNAUTHENTICATED` | 401 |
| `NotFoundHttpException` | `SYS_NOT_FOUND` | 404 |
| 其它 `HttpExceptionInterface` | 405→`SYS_METHOD_NOT_ALLOWED`、429→`SYS_RATE_LIMITED`、403→`SYS_FORBIDDEN`，其余→`SYS_INTERNAL` | 原状态码 |

### 已登记的错误码

系统级 `SYS_*`（INTERNAL / VALIDATION / NOT_FOUND / METHOD_NOT_ALLOWED / UNAUTHENTICATED / FORBIDDEN / RATE_LIMITED）、
鉴权 `AUTH_*`、授权 `LICENSE_*`、EA 接入 `CLIENT_*`、内容 `CONTENT_NOT_FOUND`。
**新增错误码只改 `ErrorCode.php`**（加常量 + 两条映射），不要在各模块拼字符串。

## 数据表

无。

## 配置与环境变量

| 变量 | 作用 |
|---|---|
| `CORS_ALLOWED_ORIGINS` | 跨域白名单，见 `config/cors.php` |
| `APP_DEBUG` | 开发期 `true`；**上线必须关**，否则 500/404 会把堆栈与文件绝对路径返回给客户端 |

## 实测（2026-10-03）

```
GET  /api/v1/health        200  {"code":"OK","message":"成功","data":{"service":"nmnx-core",...},"meta":{}}
GET  /api/v1/public/ping   200  {"code":"OK","message":"成功","data":{"guard":"public"},"meta":{}}
GET  /api/v1/admin/me      401  {"code":"SYS_UNAUTHENTICATED","message":"未登录或令牌无效","data":null,"meta":{}}
GET  /api/v1/nope          404  {"code":"SYS_NOT_FOUND","message":"请求的资源不存在","data":null,"meta":{}}
DELETE /api/v1/health      405  {"code":"SYS_METHOD_NOT_ALLOWED",...}
```

## 待办

- [ ] `meta.request_id`：请求追踪 ID，便于和审计日志对齐
- [ ] 错误码的 `message` 走 `lang/`（国际化，按 `Accept-Language`）
- [ ] 分页信息的统一约定（`meta.page` / `meta.total` 的字段名定死）
