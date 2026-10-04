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
| `/blog` 列表 | `useBlog.ts` 假数据（`buildBlogs(50)`） | `GET /public/blogs` | `blogs` | 🟡 **接口已能出数（实测 200 / 11.6KB），前端未接** |
| `/blog/{slug}` 详情 | 同上（前端用 `marked` 自己渲染） | `GET /public/blogs/{slug}` | `blogs` + `blog_attachments` | 🟡 同上 ⚠️ 还牵 XSS（见 `security.md` P0-2 同源问题） |
| `/blog/{slug}` 相关推荐 | 本地按 tag 过滤 | `GET /public/blogs/{slug}/related` | `blogs` | 🟡 |
| `/blog/mine` 我的 | 本地假数据 | `GET /member/blogs` + `/stats` | `blogs` | 🟡 |
| `/blog/new`、`/blog/edit/{id}` 投稿 | **写 localStorage + `alert('假保存')`** | `POST/PUT /member/blogs`、`/publish`、`POST /member/uploads` | `blogs` + `blog_attachments` | ⛔ **上传接口未实现** |
| 列表/详情的点赞·收藏·拉黑 | **纯本地乐观更新**（刷新即丢） | `POST/DELETE /member/blogs/{id}/reactions` | `reactions` | 🟡 |
| 评论区（`CommentThread`） | `useComments.ts` 假数据 | `GET/POST /comments`、`/comments/{id}/reactions` | `comments` + `reactions` | 🟡 ⚠️ 前端 `v-html` 有 XSS（P0-2） |
| `/forum` 列表 + 版块筛选 | `useForum.ts` 假数据（5 版块） | `GET /public/forum/boards`、`/posts?board=slug` | `forum_boards` + `forum_posts` | ⛔ **接口未实现**（表 ✅ + 45 帖 ✅） |
| `/forum/{slug}` 详情 | 假数据 + 本地互动按钮 | `GET /public/forum/posts/{slug}` | `forum_posts` | ⛔ 同上 |
| `/forum/new` 发帖 | **假发布**（`submit()` 只打日志） | `POST /member/forum/posts`（**未实现**） | `forum_posts` | ⛔ |
| `/products` 列表 | `useProduct.ts` 假数据（10 个） | `GET /public/products` | `products` | ⛔ 接口未实现（表 ✅ + 40 个 ✅） |
| `/products/{slug}` 详情 | 假数据 | `GET /public/products/{slug}` | `products` | ⛔ |
| `/account` 登录/注册 | ✅ 真接口 | `/member/register`、`/login`、`/me` | `users` | ✅ **已接通** |
| `/u/{id}` 作者主页 | 假数据 | `GET /public/authors/{id}[/blogs]`（**未实现**） | `users` + `blogs` | ⛔ |
| `/articles` 官方文章 | `PageStub` 占位 | 模块 02 全未实现 | — | ⛔ |

## 二、后台 `admin/`

| 菜单 | 组件 | 后端接口 | 状态 |
|---|---|---|---|
| 概览 | `OverviewView` | 无（纯前端） | ✅ |
| **博客** `/admin/blog` | `BlogView` | `GET /admin/blogs`（`permission:blog.read`）、`POST /{id}/hide`（`blog.publish`） | ✅ **已接通**（另一条链做的） |
| **论坛** `/admin/forum` | `ForumView` | 无 | 🧱 **占位壳** |
| **产品** `/admin/products` | `ProductView` | 无 | 🧱 **占位壳** |
| 用户 `/admin/users` | `UserView` | ⚠️ 仍是 `mock/users.ts` | 🟡 **还吃假数据** |
| 身份权限 `/admin/permissions` | `PermissionManager` + `RolePermissionPanel` | ✅ `/admin/permissions*`、`/admin/roles*` | ✅ **已接通**（含 `users_count` 真算） |
| 审计 / 授权 / 插件 / 统计 / 系统 / 自媒体 … | 各 `*View` | 无 | 🧱 占位壳 |

> ⚠️ `/admin/permissions` 与 `/admin/roles` 六个写接口**漏挂 `permission:`** ——
> 见 `security.md` **P0-1**（可提权，留到最后修，但对外发布前必须修）。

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

```
1. face 的 useBlog.ts → 打真接口        ← 接口早就存在（实测能出数），改前端即可，**见效最快**
2. face 的 useForum.ts / useProduct.ts  ← 要先补两个公开读接口（表与数据都就绪）
3. admin 的 ForumView / ProductView     ← 占位壳换真页（照 BlogView 的范式）
4. admin 的 UserView                    ← 还在吃 mock/users.ts，最容易漏掉的一块假数据
5. 后台其余接口统一挂 permission:        ← 顺带把 security.md 的 P0-1 做掉
```

> **规矩提醒**（`standards.md` 铁律 4）：上面每接一条，都要**同时**做
> 「后端接口 + 前端换掉假数据 + 补测试 + 更新本表状态」——
> **🟡 半通状态是最危险的**：它看起来在跑，其实用户在操作假数据。
