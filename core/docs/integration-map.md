# 前后端关联对照表（Integration Map）

> 文档版本：`1.0.0` · 最后更新：`2026-10-04`
> **这张表就是"还有哪些页面没连上"的清单。** 每接一条，把状态从 ⛔/🟡 改成 ✅ 并注明日期。

## 怎么读

| 状态 | 含义 |
|---|---|
| ✅ **已接通** | 页面真的从数据库出数（不是前端假数据） |
| 🟡 **半通** | 后端接口有，但前端还在吃假数据（**最危险的状态**：看起来在跑，其实不是真数据） |
| ⛔ **未实现** | 接口还没有（表可能有） |
| 🧱 **占位壳** | 后台页面还是 `ModulePlaceholder`（9 行） |

---

## 一、官网 `face/`（面向公众）

| 页面 | 数据来源（现状） | 该打的接口 | 表 | 状态 |
|---|---|---|---|---|
| `/blog` 列表 | ✅ 真接口 | `GET /public/blogs` | `blogs` | ✅ **已接通** |
| `/blog/{slug}` 详情 | ✅ 真接口 | `GET /public/blogs/{slug}` | `blogs` + `blog_attachments` | ✅ **已接通**（正文已改由后端净化，见 `Html.php`） |
| `/blog/{slug}` 相关推荐 | ✅ 真接口 | `GET /public/blogs/{slug}/related` | `blogs` | ✅ **已接通** |
| `/blog/mine` 我的 | ✅ 真接口 | `GET /member/blogs` + `/stats` | `blogs` | ✅ **已接通** |
| `/blog/new`、`/blog/edit/{id}` 投稿 | ✅ 真接口 | `POST/PATCH /member/blogs`、`POST /member/uploads` | `blogs` + `blog_attachments` | ✅ **已接通** |
| 列表/详情的点赞·收藏·拉黑 | ✅ 真写库（三段式：乐观→落库→失败回滚） | `POST/DELETE /member/blogs/{id}/reactions` | `reactions` | ✅ **已接通** |
| 评论区（`CommentThread`） | ✅ 真接口（发表/互动/删除） | `GET/POST /comments`、`/comments/{id}/reactions` | `comments` + `reactions` | ✅ **已接通**（删除为**软删**） |
| `/forum` 列表 + 版块筛选 | ✅ 真接口 | `GET /public/forum/boards`、`/posts?board=slug` | `forum_boards` + `forum_posts` | ✅ **已接通** |
| `/forum/{slug}` 详情 | ✅ 真接口 | `GET /public/forum/posts/{slug}` | `forum_posts` | ✅ **已接通** |
| `/forum/new` 发帖 | ✅ 真接口 | `POST /member/forum/posts` | `forum_posts` | ✅ **已接通** |
| `/products` 列表 | ✅ 真接口 | `GET /public/products` | `products` | ✅ **已接通** |
| `/products/{slug}` 详情 | ✅ 真接口 | `GET /public/products/{slug}` | `products` | ✅ **已接通** |
| `/account` 登录/注册 | ✅ 真接口 | `/member/register`、`/login`、`/me` | `users` | ✅ **已接通**（注册后自动进站） |
| `/apply` 资格申请 | ✅ 真接口 | `POST /member/trial-applications` | `trial_applications` | ✅ **已接通**（含 `duplicated` 分支） |
| `/u/{id}` 作者主页 | ✅ 真接口 + **装修已存服务端** | `GET /public/authors/{id}[/blogs]`、`PATCH /member/profile/decor` | `users`（装修四列）+ `blogs` | ✅ **已接通**（见 CHANGELOG 0.35.0） |
| `/articles` 官方文章 | ✅ 真接口 | `GET /public/posts` | `posts` + `taxonomy` | ✅ **已接通** |
| 全站公告 | ✅ 真接口 | 公告接口 | `announcements` | ✅ **已接通** |

> **本表已全绿** —— `face` 下**不再有任何本地假数据文件**。
> 数据层（`useBlog` / `useComments` / `useForum` / `usePosts`）里的 `seeded()` /
> `buildBlogs()` 那套已随接线一并删除，不会再出现"两套真相"。

## 二、后台 `admin/`

| 菜单 | 组件 | 后端接口 | 状态 |
|---|---|---|---|
| 概览 | `OverviewView` | ⚠️ 仍是页内死数据（`views/admin/data/overviewData.ts`） | 🟡 **还吃假数据** |
| **博客** `/admin/blog` | `BlogView` + `PostManager` | `GET /admin/blogs`（`permission:blog.read`）、`POST /{id}/hide`（`blog.publish`） | ✅ **已接通** |
| **新建/编辑文章** | `ArticleNewView` / `ArticleEditView` + `ArticleEditor` | ✅ 已接通（正文改存 HTML） | ✅ **已接通** |
| **分类标签** | `TaxonomyView` | ✅ `taxonomy` 接口（`AdminTaxonomyController`） | ✅ **已接通** |
| **公告** | `AnnouncementManager` + `NoticeView` | ✅ 公告接口 | ✅ **已接通** |
| **论坛** `/admin/forum` | `ForumView` | 无 | 🧱 **占位壳** |
| **产品** `/admin/products` | `ProductView` | 无 | 🧱 **占位壳** |
| 用户 `/admin/users` | `UserView` + `UserDetailDrawer` | ✅ `GET /admin/users`、`GET /admin/users/{id}` | ✅ **已接通**（本轮接线） |
| **资格申请** | `TrialApplicationView` | ✅ `GET /admin/trial-applications`（含 `pending_count` 红点） | ✅ **已接通**（本轮接线） |
| 身份权限 `/admin/permissions` | `PermissionManager` + `RolePermissionPanel` | ✅ `/admin/permissions*`、`/admin/roles*` | ✅ **已接通**（含 `users_count` 真算） |
| **审计** | `AuditView` | ⚠️ 仍是页内死数据（`views/admin/data/auditData.ts`） | 🟡 **还吃假数据** |
| **文件库** | `MediaView` | ⚠️ 仍是页内死数据（`views/admin/data/fileLibraryData.ts`） | 🟡 **还吃假数据** |
| **自媒体** | `SelfMediaView` + `media/AccountEditView` | ⚠️ 仍是页内死数据（`views/admin/data/selfMediaData.ts`） | 🟡 **还吃假数据** |
| 授权 / 插件 / 统计 / 系统 … | 各 `*View` | 无 | 🧱 占位壳 |

> ⚠️ `/admin/permissions` 与 `/admin/roles` 六个写接口**漏挂 `permission:`** ——
> 见 `security.md` **P0-1**（可提权，留到最后修，但对外发布前必须修）。
>
> ⚠️ **用户管理的写接口刻意未做**（改角色/配权限/封禁）—— 属提权高危动作，
> 按用户要求留到"安全统一设计"阶段，目前后台用户页是**只读**的。

#### 🟡 仍吃假数据的四个后台页（**待接线清单**）

`OverviewView` / `AuditView` / `MediaView` / `SelfMediaView` 目前读
`views/admin/data/*.ts`。**这不是遗漏，是有意的过渡状态** ——
每个文件的头部注释都写明了"接线时怎么改"（多数是"只改 `data/*.ts` 一个文件"）。
接线时必须**同时**删掉对应的 `data/*.ts`，否则会留下两套真相。

## 三、模块 ↔ 模块 的关联（**"哪怕没数据也要先关联上"的部分**）

| 关联 | 通过什么 | 状态 |
|---|---|---|
| 博客 ↔ 评论 ↔ 互动 | 通用 `comments` / `reactions`（`target_type='blog'`） | ✅ 已落地 |
| **论坛 ↔ 评论 ↔ 互动** | **同一套表**（`target_type='forum_post'`）—— **一行结构没改** | ✅ 表已就绪（评论数已灌 112 条） |
| 文章（02）↔ 评论 ↔ 互动 | 到时候加 `target_type='post'` 即可 | ⛔ 预留 |
| **权限 ↔ 所有后台接口** | `permission:` 中间件（唯一通道） | 🟡 只有博客两条挂了，其余待挂 |
| 用户 ↔ 会员 ↔ 管理员 | `users` 总表 + `admins.user_id` 挂回 | ✅ 已落地 |
| **自媒体 ↔ 用户表** | `media_followers.user_id`（可空）+ unionid/扫码/手机号绑定 | ⛔ 表未建，**设计已定**（见 `modules/15-media.md` 决策 4） |
| 自媒体 ↔ 加密（06） | AppSecret 走字段加密 | ⛔ 设计已定 |
| 自媒体 ↔ 队列（jobs） | 回调只落库，重活交队列 | ⛔ 设计已定（`jobs` 表已就位，**但没跑 worker**） |
| 审计（05）↔ 所有写操作 | 写操作落审计日志 | ⛔ 表未建 |
| 自媒体 ↔ 插件（16） | 平台 driver 即插件的一种 | ⛔ 设计已定 |

---

## 四、下一步该先接谁（按"效果 ÷ 成本"排）

**已完成**（2026-10-05，实测全通）：
`face` 全站（blog / forum / products / articles / notices）已切真接口，
`admin` 的 UserView / UserDetailDrawer / TrialApplicationView / Taxonomy / 公告 / 文章编辑已接通。
端到端真实 HTTP 实测 17/17 PASS（见 CHANGELOG 0.36.0）。

**剩下的**：

```
1. admin 的四个页面接线            ← OverviewView / AuditView / MediaView / SelfMediaView
                                      每页只需改一个 data/*.ts，且要顺手把它删掉
2. admin 的 ForumView / ProductView ← 占位壳换真页（照 BlogView 的范式）
3. 后台其余接口统一挂 permission:    ← 顺带把 security.md 的 P0-1 做掉（**对外发布前必须**）
4. 用户管理的写接口                 ← 改角色/配权限/封禁，属提权高危，留给"安全统一设计"
```

> **规矩提醒**（`standards.md` 铁律 4）：上面每接一条，都要**同时**做
> 「后端接口 + 前端换掉假数据 + 补测试 + 更新本表状态」——
> **🟡 半通状态是最危险的**：它看起来在跑，其实用户在操作假数据。

> **另一条**（本轮血的教训，已升级为 `standards.md` 铁律 5）：
> 改完必须跑**能拦住你的那一条**命令 —— `php artisan test` 全绿
> **不代表前端没问题**。实测发生过后端 86 个测试全过、`face` 构建直接失败，
> 等于整站打不出包却无人发现。
