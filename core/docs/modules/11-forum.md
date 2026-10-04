# 模块 11 · 论坛（难点）（Forum）

> 文档版本：`0.2.0` · 最后更新：`2026-10-04`

> **补齐说明**：本文档原为占位骨架。现在的内容是**从已落地的表结构与模型反推**的
> （`2026_10_04_110000_create_forum_and_product_tables.php` + `App\Modules\Forum\Models\*`）。
> 顺序上确实是"表先行、文档后补"—— `0.22.0` 的 CHANGELOG 里已如实记过这一笔。
> 后续新增决策请**先改本文件**，别再反着来。

## 状态

**表、模型、演示数据已就绪；接口与服务未做。**

| 端 | 情况 |
|---|---|
| `core/`（后端） | `forum_boards` / `forum_posts` 已建；模型 `ForumBoard` / `ForumPost` 已写；`DemoDataSeeder` 灌入 **5 版块 / 45 帖（含 6 置顶）/ 112 条帖子评论**。**Service 与接口未做。** |
| `face/`（官网） | 未开始 |
| `admin/`（后台） | 仍是 `ModulePlaceholder` 占位壳 |
| **评论 / 互动** | **直接复用** `comments` / `reactions` 两张通用表（`target_type = 'forum_post'`），**表结构一行都没改** |

需求编号：**R13**（论坛模块，难点需专门设计）、**R14**（博客与论坛互通）、**R19**（官方对博客、论坛的管理）。
见 [../requirements.md](../requirements.md)，改需求说编号即可。

## 职责

**做什么：**

- **版块**：固定 5 个（策略讨论 / 使用求助 / 经验分享 / 公告与更新 / 灌水区），
  列表页横排筛选按 `slug` 走 `?board=slug`
- **帖子**：会员发帖、编辑、软删；正文与博客同规矩（`body_md` 是唯一真实来源 + `body_html` 缓存）
- **列表排序固定为「置顶在前，其余按 `last_reply_at` 倒序」**
- **帖子详情**：正文 + 评论树（复用通用评论）+ 互动（复用通用互动）
- 浏览数递增

**不负责（边界，最容易搞混的地方）：**

- **评论与互动** → 归通用层（`CommentService` / `ReactionService`）。
  论坛**只是换一个 `target_type`**，不新增表、不新增接口。
- **官方的文章 / 公告** → 模块 02 Content（R10 / R18）
- **博客**（R12）→ 模块 10。两者表、接口、缓存策略都分开
- **文件存储本身**（对象存储 / CDN / 病毒扫描）→ 见模块 10 的「附件与媒体」
- 官方对论坛的**审核 / 置顶 / 封禁 / 下架** → R19，归后台（`/api/v1/admin/forum/*`）

## 关键架构决策

1. **评论与互动直接复用，绝不另起一套**（这是当初把评论做成通用多态的**目的**）。
   `comments` 表用 `target_type + target_id` 挂载，论坛落地时加一个 `forum_post` 即可 ——
   **表结构一行不用动**。验证方式很简单：`CommentService` 里搜不到 "blog" 这个词。
2. **缓存策略与博客相反。** 论坛是**高频写入**：
   - 详情页**不做静态预渲染**（每次回复都要让它变，预渲染等于白做）
   - 缓存按**帖**或按**版块**失效
   - ⚠️ **严禁**"每次回复就全站失效" —— 那是把论坛的写入频率放大到整个站点
3. **列表排序固定**：置顶在前，其余按 `last_reply_at` 倒序。
   ⚠️ 注意**不是按发帖时间** —— 一篇半年前的帖被回复后要浮上来，
   否则论坛就变成了"信息流"，讨论会断掉。
4. **`is_pinned` 不经 `fillable`**（模型里刻意排除）：
   让发帖接口能直接置顶，等于给了普通会员一个版主能力。
   后台置顶时用 `forceFill()` 显式赋值。
5. **计数冗余在版块表上**（`post_count` / `reply_count` / `last_reply_at`）：
   版块列表要显示"每版多少帖、最后回复时间"，每次 `COUNT(*)` + `MAX()` 会拖垮首页。
   一致性靠"发帖/回复时在同一事务里维护"。
6. **`slug` 形如 `t-{boardSlug}-{n}`**（如 `t-strategy-12`），全局唯一。
   详情页不做静态预渲染，但 URL 仍然要可读。

## 对外接口

> 响应体格式统一由**模块 00 Support** 定义（`{ code, message, data, meta }`），这里不另立一套。
> 状态图例：✅ 已完成 / 🟡 部分 / ⛔ 待做

### 公开读（`/api/v1/public/forum`）—— 无需登录

| 方法 | 路径 | 说明 | 状态 |
|---|---|---|---|
| GET | `/boards` | 版块列表（含每版的 `post_count` / `reply_count` / `last_reply_at`） | ⛔ 待做 |
| GET | `/posts` | 帖子列表：`?board=slug&keyword=&sort=latest\|hot&page=` | ⛔ 待做 |
| GET | `/posts/{slug}` | 帖子详情（带 `body_html`，列表不带） | ⛔ 待做 |

### 会员写（`/api/v1/member/forum/posts`）—— `auth:member`

| 方法 | 路径 | 说明 | 状态 |
|---|---|---|---|
| POST | `/posts` | 发帖 | ⛔ 待做 |
| PUT | `/posts/{id}` | 编辑（**仅作者本人**） | ⛔ 待做 |
| DELETE | `/posts/{id}` | 软删（仅作者本人） | ⛔ 待做 |

> 帖子的**评论**走通用接口 `/api/v1/comments?target_type=forum_post&target_id={id}`，
> **不在本模块新开**。互动同理（`/api/v1/comments/{id}/reactions` 走的是同一条通用链路）。

### 后台（`/api/v1/admin/forum`）—— R19

| 方法 | 路径 | 权限 | 说明 | 状态 |
|---|---|---|---|---|
| GET | `/posts` | `forum.read` | 跨版块列表（含已下架） | ⛔ 待做 |
| POST | `/posts/{id}/pin` | `forum.post.pin` | 置顶 / 取消置顶 | ⛔ 待做 |
| DELETE | `/posts/{id}` | `forum.post.delete` | 删除（软删） | ⛔ 待做 |

> ✅ **权限点已核对**（`docs/permissions.md` 第 115-130 行）：论坛共 16 个 key，
> 上表用到的三个都在。基线里 `forum.post.pin` **版主也有**（owner + moderator），
> 而 `forum.post.delete` 是 owner + admin + moderator —— 与"置顶是版主日常、删除更慎重"的分工吻合。
>
> ⚠️ **后台暂不做"下架"**：`forum_posts.status` 有这个字段（`normal` / `hidden`），
> 但权限目录里**没有对应的 key**（只有 lock / move / delete 这类）。
> 拿 `forum.post.edit` 顶替也不行 —— 那个基线里只有 owner 有，admin 会直接 403。
> 要开这个功能，先按规矩在 `PermissionRegistry` 加一个 `forum.post.hide` 再挂路由。

## 数据表

### `forum_boards`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint PK | 自增主键。对外用 `slug` |
| `slug` | string(64) **unique** | 对外标识，如 `strategy` / `help` |
| `name` | string(64) | 版块名 |
| `description` | string(255) | 版块简介 |
| `hue` | smallint 默认 200 | 主题色相（0-360），前端动效基色 |
| `post_count` | int 默认 0 | **冗余计数**，版块列表要显示 |
| `reply_count` | int 默认 0 | **冗余计数** |
| `last_reply_at` | timestamp null | **版块列表要按它排** |
| `sort` | smallint 默认 0 | 显示顺序 |

### `forum_posts`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint PK | 对外用 `slug` |
| `slug` | string(190) **unique** | 形如 `t-strategy-12` |
| `board_id` | bigint FK→forum_boards | |
| `user_id` | bigint FK→users | 作者 |
| `title` / `excerpt` | string | |
| `body_md` | longtext | **Markdown 源，唯一真实来源** |
| `body_html` | longtext null | 服务端渲染的缓存 |
| `tags` | json null | |
| `is_pinned` | bool 默认 false | 置顶。**不经 `fillable`** |
| `status` | string(16) | `normal` / `hidden`（官方下架） |
| `view_count` / `like_count` / `comment_count` | int 默认 0 | 冗余计数 |
| `last_reply_at` | timestamp null | 列表排序用 |
| `created_at` / `updated_at` / `deleted_at` | | 软删 |

索引：`(board_id, is_pinned, last_reply_at)` —— 列表查询的三段正好对应排序规则。

## 待办

- [ ] 补 `ForumService`：版块列表、帖子列表（置顶 + last_reply_at 排序）、发帖/编辑/软删
- [ ] 接通用评论与互动（**验证方式**：`CommentService` 里搜不到 "blog"）
- [ ] 后台 `/api/v1/admin/forum/*`（R19）
- [ ] `face/` 的论坛页面接上接口
- [ ] 若权限目录里缺 `forum.*` 相关 key，先在 `PermissionRegistry` 登记
- [ ] 测试
