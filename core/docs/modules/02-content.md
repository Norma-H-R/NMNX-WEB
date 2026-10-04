# 模块 2 · Content（官网内容）

> 文档版本：`1.0.0` · 最后更新：`2026-10-04`

## 状态

**文章（`posts`）已实现并跑通纵切** —— 后台编辑 → 存库 → 官网读到，这条链完整可用。

| 部分 | 状态 |
|---|---|
| `posts` 表 + `Post` 模型 | ✅ |
| 后台增删改（`AdminPostController`） | ✅ 含列表筛选、发布/撤稿、软删 |
| 公开读（`PublicPostController`） | ✅ 只出已发布，草稿/已下架 404 |
| 全局分类与标签 | ✅ 走 Support 模块的字典（**不是本模块的表**） |
| 正文存储 | ✅ **HTML**（编辑器产出 → 服务端消毒 → 落库） |
| `moments`（动态）/ `announcements`（公告） | ⚠️ **表已建**（迁移 `2026_10_04_150000`），**模型与接口未落地** —— 本轮补（见下面"定义更正"一节，公告是**独立表**，不再借文章的分类） |
| `announcements.body_md` / `moments.body_md` | ⚠️ **要改成可空**：正文统一走 HTML（`body_html`），`body_md` 只是迁移留下的旧列，**新写入不再用它** |

> ### ⚠️ 定义更正（2026-10-05）
>
> **本文档旧版写过"文章与公告不是两张表、是同一个模块同一张表，靠 `公告` 分类区分用途"**
> —— **那条作废**（用户 2026-10-05 明确："**公告是公告，文章是文章**"）。
>
> | | 文章 | 公告 |
> |---|---|---|
> | 表 | `posts` | **`announcements`**（独立） |
> | 用途 | 官方发布的**通用内容**（说明 / 长文 / 指南） | **公告**：有**展示窗口**与**级别**的通知 |
> | 独有能力 | 分类与标签（`categorizables` / `taggables`） | **`starts_at` / `ends_at` 展示窗口**、`level`（普通/注意/严重）、弹窗推送 |
> | 后台页 | 「文章」菜单 | 「公告」菜单（**要改成管 `announcements`**，见下） |
>
> **为什么会搞错**：后台「公告」页当时图省事写成了 `<PostManager category="notice" />`
> （拿文章的分类当公告用）。**那是实现取巧，不是产品定义** ——
> 结果公告**拿不到"展示窗口"这个能力**（"活动只在某段时间挂出来"做不到）。
>
> `moments`（动态）是**同一条线上的另一个**：官方发的**短内容**，
> 没有标题、没有详情页，出现在官网首页那条"动态流"里。

> ## 📌 给 `admin/` 的要求（做公告页前**必读**）
>
> 1. **后台「公告」页要从 `PostManager category="notice"` 改成管理 `announcements`** ——
>    公告有文章没有的三个字段，页面上必须有：
>    · **展示窗口**（`starts_at` / `ends_at`，可都为 null = 立刻生效、永不结束）
>    · **级别**（`level`：`info` 普通 / `warning` 注意 / `critical` 严重 —— **只决定前端样式，后端不判权重**）
>    · **弹窗推送**（`notice.push` 权限）与**定向推送**（`notice.target`）
> 2. **正文是 HTML，不是 Markdown**（与文章一致）：
>    · 用**与文章同一个富文本编辑器**（TipTap，见 `admin/src/components/editor/`）；
>    · **公告要让运营能直接贴链接**（用户明确要求的）——
>      编辑器里"插入链接"按钮产出的 `<a href="…">` 是**允许保留**的（见下"能放什么"）；
>    · 提交的是 `body_html`；服务端会过 `Support\Html` 消毒。
> 3. **能放什么、不能放什么**（服务端消毒的白名单，前端做按钮时按这个来）：
>    ```
>    ✅ 保留：<a href="https://…">  <strong> <em> <ul>/<ol>/<li>  <h2>~<h4>
>             <p> <blockquote> <code> <img src="上传接口给的URL">  <br> <hr>
>    ❌ 剥掉：<script>  事件属性（onclick / onerror …）  javascript: 协议
>             <iframe>  <style>  <form>
>    ```
>    也就是说：**公告里贴链接是可以的（点了就跳），但不能贴脚本。**
> 4. **动态（`moments`）页**：新建一个（或与公告同页分页签）。它**只有正文 + 置顶**，
>    没有标题、没有窗口、没有级别 —— 别照抄公告的表单，那会让运营填一堆没用的字段。
>
> **接口见下面的「对外接口」一节**（公开读 / 后台写各自的路径与权限点）。

## 职责

官网 `face` 展示的**官方**内容：**文章**（`posts`）、**公告**（`announcements`）、**动态**（`moments`）——
三块各自独立的表与接口（见上面"定义更正"）。

**不负责**：
- 会员投稿的 UGC（→ 模块 10 Blog、模块 11 Forum）；
- 全局分类/标签字典本身（→ 模块 0 Support，本模块只是**调用方**）；
- 富文本消毒（→ 模块 0 Support 的 `Html`）—— 本模块**不许**自己写过滤；
- 页面静态外壳与动效（→ `face/` 的构建期产物）。

## 本模块横跨两个守卫层

| 动作 | 走哪层 | 鉴权 |
|---|---|---|
| 读取（列表、详情） | `/api/v1/public` | 无 |
| 增删改（后台发布） | `/api/v1/admin` | 令牌 + `permission:` |

## 对外接口

### 公开读（`/api/v1/public/posts`）

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/posts?category={slug}&tag={slug}&q=&page=&per_page=` | 文章列表（**只出 `published`**） |
| GET | `/posts/{slug}` | 文章详情（带 `body_html`） |

边界：
1. **草稿与已下架一律 404**（不是 403 —— 不泄漏"存在但你看不到"）。
2. `category` / `tag` 收的是**字典 slug**（可读、可分享、可被收录），不是 id。
3. **私有分类/标签不出现在出参里**；按私有 slug 筛也筛不出来。
4. 详情 `view_count + 1`（列表不加，否则每张卡片都 +1）。
5. 列表**不带 `body_html`**（省流量）。

### 后台写（`/api/v1/admin/posts`）

| 方法 | 路径 | 权限点 |
|---|---|---|
| GET | `/posts` | `article.read` |
| GET | `/posts/{post}` | `article.read` |
| POST | `/posts` | `article.create` |
| PATCH | `/posts/{post}` | `article.edit` |
| POST | `/posts/{post}/publish` | **`article.publish`（基线里只有 owner 有）** |
| DELETE | `/posts/{post}` | **`article.delete`（只有 owner）** |

### 公告（`announcements`）—— **独立表、独立接口**

**公开读**（无需登录）：

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/api/v1/public/announcements` | 列表。**只出"已发布 + 当前在展示窗口内"** |
| GET | `/api/v1/public/announcements/{id}` | 详情（带 `body_html`） |

⚠️ **"在窗口内"的判定必须只有一处实现**（模型上的 `visible()` scope）：
`starts_at` 为 null = 立刻生效；`ends_at` 为 null = 永不结束；
两者都不在窗口内时**列表与详情一起不可见** —— 否则会出现"列表里点得进去、详情却 404"。

**后台写**：

| 方法 | 路径 | 权限点 |
|---|---|---|
| GET | `/api/v1/admin/announcements` | `notice.read` |
| GET | `/api/v1/admin/announcements/{announcement}` | `notice.read` |
| POST | `/api/v1/admin/announcements` | `notice.create` |
| PATCH | `/api/v1/admin/announcements/{announcement}` | `notice.edit` |
| POST | `/api/v1/admin/announcements/{announcement}/publish` | `notice.publish` |
| DELETE | `/api/v1/admin/announcements/{announcement}` | `notice.delete` |

**公告出参**：

```jsonc
{
  "id": 3,
  "title": "国庆期间维护通知",
  "level": "warning",              // info 普通 / warning 注意 / critical 严重
  "status": "published",           // draft / published / hidden
  "starts_at": "2026-10-01T00:00:00+08:00",   // null = 立刻生效
  "ends_at":   "2026-10-08T00:00:00+08:00",   // null = 永不结束
  "author": { "name": "…" },
  "created_at": "…",
  "updated_at": "…",
  "body_html": "<p>…</p>"          // 只有详情接口带（列表省流量）
}
```

### 动态（`moments`）—— **短内容，没有标题也没有详情页**

**公开读**：`GET /api/v1/public/moments` —— 只出已发布；**置顶在前，其余按 `published_at` 倒序**。

**后台写**：`GET/POST/PATCH/DELETE /api/v1/admin/moments`
+ `POST /api/v1/admin/moments/{moment}/publish`
权限点：`moment.read` / `moment.create` / `moment.edit` / `moment.delete`
（**`moment.*` 是本轮新增的**，登记在权限字典的「公告与动态」组里 —— 见 `docs/permissions.md`）。

```jsonc
{
  "id": 7,
  "is_pinned": true,
  "published_at": "2026-10-05T10:00:00+08:00",
  "created_at": "…",
  "body_html": "<p>新版点阵延迟降到 2ms。</p>"
}
```

### 出参形状（公开与后台**字段名一致**，前端可复用组件）

```jsonc
{
  "slug": "ea-quick-start",
  "title": "主控 EA 快速上手",
  "excerpt": "从安装到第一笔委托…",
  "categories": [ { "id": 1, "slug": "guide", "name": "使用指南", "hue": 200, "sort": 10 } ],
  "tags":       [ { "id": 12, "slug": "latency", "name": "延迟", "use_count": 3 } ],
  "author": { "name": "…" },
  "is_pinned": true,
  "view_count": 40,
  "published_at": "2026-10-01T…",
  "updated_at": "2026-10-04T…",
  "body_html": "<p>…</p>"   // 只有详情接口带
}
```

⚠️ 后台出参比公开多一个 `id`（公开用 `slug` 寻址）。

## 接口入参（写）

```jsonc
POST /api/v1/admin/posts
{
  "title": "…",
  "body_html": "<p>…</p>",      // ✅ 现在是 HTML，由 Support\Html 消毒后落库
  "excerpt": "…",               // 可留空 → 服务端自动从正文取前 200 字纯文本
  "slug": "ea-quick-start",     // 可留空 → 从标题生成（中文标题会兜底成随机串）
  "category_ids": [1, 5],       // ⚠️ id 数组，**整组替换**
  "tag_ids": [12, 30],
  "status": "draft"             // 只在**新建**时有意义
}
```

⚠️ **三条最容易踩的**：

1. **`category_ids` / `tag_ids` 用 id 而不是 slug**：slug 允许改（分类是内部字典），
   id 才是稳定的。用 slug 会出现"运营改了短键 → 编辑器回填对不上"。
2. **不传 ≠ 传空数组**：这两个键是**整组替换**语义。
   `PATCH` 里**没有**这两个键 → 原样保留；传了 `[]` → **清空**。
   控制器是按"键是否存在"判的（有测试钉住：`test_patch_without_taxonomy_keys_keeps_existing_links`）。
3. **`PATCH` 不提交 `status`**：改可见性走 `/publish`，那条路径的权限点更高
   （`article.publish`，基线只有 owner）。表单能直接改 status 等于让
   `article.edit` 的人**绕过发布权限**。

## 正文存储：**HTML（唯一真实来源）**

`body_html` 是正文的**唯一**存储（`body_md` 已随迁移 `2026_10_04_180000` 删除）。

链路：

```
富文本编辑器（TipTap）
  → 产出 HTML（前端不过滤）
  → POST/PATCH 提交
  → 服务端 Support\Html::sanitize() 白名单消毒
  → body_html 落库
  → 官网 v-html 直接展示
```

⚠️ **前端过滤一律不算数**：攻击者直接打 API 就绕过去了。防线只有服务端这一条。
⚠️ 请求里任何"已经洗干净的"声明都**无视** —— 只信服务端这一遍。

## 分类与标签（**不归本模块**）

分类与标签字典属于**模块 0 Support**（`TaxonomyService` + 四张表）。
本模块只是调用方：

- 写：`TaxonomyService::syncCategories()` / `syncTags()`（后台传 `allowPrivate: true`，
  官方可以挂私有项）；
- 读单条：`categoriesOf()` / `tagsOf()`；
- 读列表：`categoriesOfMany()` / `tagsOfMany()`（**批量**，一页 20 条不能变 40 次查询）。

**公开出参要自己过滤私有项** —— `linksOfMany()` 刻意不过滤（后台依赖它看得见私有项）。

## 缓存策略

官网采用 **「静态外壳 + 动态数据」**：

- 首页布局、动效、星场是**构建期产物**，扔 CDN，永不重渲；
- 文章走 API **异步拉取**；
- 后台发布时只做 **「数据失效」**，不做「页面失效」：
  1. 在**保存请求内**同步清 Redis（毫秒级，用户立刻能看到）
  2. 再**异步走队列**刷 CDN（失败可重试）
  3. **绝不重新生成整页 HTML**

列表用**短 TTL**（30s~2min）兜底；详情页可按 `slug` 做细粒度失效。

> ⚠️ **当前实际实现里还没有缓存层**（`ContentCache` 尚未写）。
> 上面这段是**约定**，不是现状 —— 别把它当成"已经有了"。先做对，再加速。

## 关键类与函数

| 位置 | 说明 |
|---|---|
| `app/Modules/Content/Models/Post.php` | 模型。**没有 `category` / `tags` / `body_md`**；**刻意不提供** `categories()` 关联（列表会 N+1，统一走 `TaxonomyService::*OfMany()`） |
| `app/Modules/Content/Http/Controllers/PublicPostController.php` | 公开读 + 私有项过滤 |
| `app/Modules/Content/Http/Controllers/AdminPostController.php` | 后台写。正文走 `Html::sanitize()`，分类标签走 `syncTaxonomy()` |
| `app/Modules/Support/Html.php` | **全项目唯一**的 HTML 消毒入口 |
| `app/Modules/Support/Services/TaxonomyService.php` | 字典读写与挂载 |

**规划中**：`app/Modules/Content/Services/ContentCache.php`（缓存读写 + 失效统一入口）、
`app/Modules/Support/Contracts/CdnPurger.php`（CDN 刷新抽象，**尚未选定 CDN**，先留接口）。

## 数据表

| 表 | 关键字段 |
|---|---|
| `posts` | `id` `slug`(唯一) `title` `excerpt` **`body_html`**(唯一正文) `status`(draft/published/hidden) `is_pinned` `view_count` `author_id`(→`admins`) `published_at` `deleted_at` |
| `moments` | 已建表，未落地代码 |
| `announcements` | 已建表，未落地代码 |

⚠️ **已删的列**（迁移 `2026_10_04_180000_posts_use_global_taxonomy`）：
`category`(string) / `tags`(json) / `body_md`。
分类标签改走 `categories` / `tags` / `categorizables` / `taggables`（模块 0）。

`author_id` 指向 **`admins`**（官方的人）而不是会员 —— 文章是官方发布的。

## 配置与环境变量

| 配置 | 说明 |
|---|---|
| `CACHE_STORE` | 缓存失效要用 Redis tag；开发期可以是 file/array（**功能上不对等**，注意） |
| CDN 相关 | **未定**（暂不上 CDN），预留 `CdnPurger` 抽象 |

## 前端

| 位置 | 说明 |
|---|---|
| `admin/src/components/editor/RichTextEditor.vue` | TipTap 编辑器（全功能，样式自写） |
| `admin/src/components/editor/ArticleEditor.vue` | 整页编辑器（正文 + 分类标签面板 + 未保存离开拦截） |
| `admin/src/views/admin/ArticleNewView.vue` | 路由 `/admin/articles/new`（**不在侧栏菜单**，只作为页签） |
| `admin/src/views/admin/ArticleEditView.vue` | 路由 `/admin/articles/:id/edit` |
| `admin/src/components/admin/PostManager.vue` | 列表页（文章与公告共用，靠 `category` prop 传分类 slug） |
| `admin/src/views/admin/TaxonomyView.vue` | 分类标签维护页（全局字典） |
| `admin/src/api/posts.ts` / `taxonomy.ts` | API 客户端 |
| `face/app/composables/usePosts.ts` + `pages/articles/*` | 官网侧（分类/标签是对象数组，按 `hue` 上色） |

页面设计上的一条硬约束：**编辑页不是弹窗**。正文编辑器是全功能的
（标题层级 / 表格 / 代码块 / 任务清单 / 对齐 / 颜色 / 链接…），功能还会继续加，
弹窗放不下工具栏，也没地方放分类标签面板。

## 待办

- [ ] `moments` / `announcements` 的模型与接口（表已建）
- [ ] 图片上传接口 `POST /member/uploads`（`uploads` 表已建、路由未挂）——
      落地后把编辑器"插入图片"对话框的输入框换成 `n-upload`
- [ ] 缓存层 + 失效逻辑（先只做 Redis tag 失效，CDN 那步等上了 CDN 再接）
- [ ] 定 CDN 方案后再实现 `CdnPurger`
- [ ] 版本历史 / 定时发布（权限点 `article.revision` / `article.schedule` 已登记，功能未做）
