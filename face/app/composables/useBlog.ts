/**
 * 博客数据层（**全部是真接口**）。
 *
 * 规格见 `core/docs/modules/10-blog.md`（v0.4.0）。这里导出的每个函数对应那儿一个接口：
 *
 *   fetchPublicBlogs()       ← GET  /api/v1/public/blogs
 *   fetchPublicBlog(slug)    ← GET  /api/v1/public/blogs/{slug}
 *   fetchMyBlogsLive(token)  ← GET  /api/v1/member/blogs
 *   fetchMyStatsLive(token)  ← GET  /api/v1/member/blogs/stats
 *   fetchMyBlog(id, token)   ← GET  /api/v1/member/blogs/{id}     编辑回填用
 *   createBlog / updateBlog  ← POST/PATCH /api/v1/member/blogs
 *   reactToBlog(...)         ← POST/DELETE /api/v1/member/blogs/{id}/reactions
 *   fetchAuthorLive(id)      ← GET  /api/v1/public/authors/{id}
 *   fetchAuthorBlogsLive(id) ← GET  /api/v1/public/authors/{id}/blogs
 *
 * ⚠️ **本文件原来的本地假数据已经删掉了**（2026-10-05）。
 *    之前是"真接口与假数据两套并存"的过渡状态，现在所有页面都切到真接口了，
 *    那套假数据（`seeded` / `buildBlogs` / `buildComments` / 素材池 /
 *    以及读它们的 `fetchBlogs` / `fetchMyBlogs` / `fetchComments` /
 *    `fetchAuthor`(旧版) 等）成了纯死代码，一并清掉 —— 本文件从 1043 行降到约 470 行。
 *
 *    唯一从那时保留下来的是 `getDecor()`（本地装修），见下面的说明。
 *
 * ⚠️ 评论是**独立系统**（见文档决策 9）：`CommentThread` 只认 `targetType` /
 *    `targetId`，不认识"博客"。评论相关的东西全在 `useComments.ts`。
 */

import { getDecor } from '~/composables/useProfileDecor'
import { apiRequest } from '~/composables/useApi'

// ---------------------------------------------------------------------------
// 个人主页（作者的博客主页，后期可"装修"）
// ---------------------------------------------------------------------------

export interface AuthorProfile extends Member {
  bio: string
  /** 主页主题色相 —— "装修"的第一期就是让作者挑一个色 */
  hue: number
  /** 覆盖图（未上传为 null，前端渲染占位块，同封面的处理） */
  banner: string | null
  /** 小图 / 头像（未上传为 null，前端用名字首字兜底） */
  avatar: string | null
  /** 主页是否被作者"装修"过 */
  decorated: boolean
  stats: { posts: number, like: number, favorite: number, view: number }
}

/**
 * 后端 `/public/authors/{id}` 的出参（snake_case）。
 *
 * ## 装修四件套已经能拿到**真值**（2026-10-05 改动）
 *
 *   此前 `hue` / `banner` / `decorated` 是后端的固定降级值（hue 由 id 推、
 *   banner 恒 null、decorated 恒 false），因为库里没这几列 —— 所以 `toAuthor`
 *   里写的是**本地装修优先**（localStorage 盖住后端空值）。
 *
 *   现在列落地了（`users.banner_url / avatar_url / bio / hue`），
 *   后端 `PublicAuthorController::present()` 改成读真列，写侧是
 *   `PATCH /api/v1/member/profile/decor`。于是**优先顺序调过来**：
 *   **服务端 > 本地缓存**（本地那层降级成"首屏先有东西可看"的缓存，
 *   不再是真相 —— 否则会出现"自己看得到装修、别人看不到"）。
 *
 *   `avatar` 是这次新加进契约的：写侧一直能存头像，但公开接口以前没吐出来，
 *   等于**头像存了也白存**。留成可选是为了兼容老响应。
 */
interface ApiAuthor {
  id: number
  public_id?: string
  name: string
  bio?: string
  hue?: number
  banner?: string | null
  avatar?: string | null
  decorated?: boolean
  stats?: { posts?: number, like?: number, favorite?: number, view?: number }
}

/**
 * ← GET /api/v1/public/authors/{id}（**真接口**）
 *
 * @param id 用户 id
 * @returns 作者公开资料
 * @throws ApiError 404（没有这个人）/ 后端不可用
 */
export async function fetchAuthorLive(id: number): Promise<AuthorProfile> {
  const data = await apiRequest<ApiAuthor>(`/api/v1/public/authors/${id}`)

  return toAuthor(data)
}

/**
 * ← GET /api/v1/public/authors/{id}/blogs（**真接口**）
 *
 * 后端**只出已发布**（草稿是作者自己的东西，不该出现在公开的作者主页）。
 * 作者不存在时返回空数组而不是 404 —— 所以这里不用 try/catch，
 * "这个人还没写过"会被正常地表示成空列表。
 *
 * @param id 用户 id
 * @returns 已发布的博客（不含 `bodyHtml`，省流量）
 * @throws ApiError 后端不可用
 */
export async function fetchAuthorBlogsLive(id: number): Promise<Blog[]> {
  const data = await apiRequest<{ items: ApiBlog[], total: number }>(
    `/api/v1/public/authors/${id}/blogs`,
  )

  return (data.items ?? []).map(toBlog)
}

/**
 * 后端出参 → 页面用的形状。
 *
 * ## 装修的优先顺序：**服务端 > 本地缓存**（2026-10-05 调过来了）
 *
 *   以前是反的（本地 > 服务端），因为那时后端读不出真值，只有本地是用户真改过的。
 *   现在后端列已落地、装修面板也改成写服务端了，所以：
 *
 *     `srv ?? local` —— **服务端有值就用服务端的**，本地只补服务端给不出的空。
 *
 *   ⚠️ 反过来写会出最迷惑的那种 bug：**自己在本地改了，以为存住了，
 *      换台机器/清缓存就没了，别人更是从来没见过**。
 *
 *   注意 `hue` 判断用的是 `!= null` 而不是 `??` 短路 —— 后端**没设过**时返回 null
 *   （此时才派生），而 `0` 是合法的"正红"，不能被当成"没值"。
 */
function toAuthor(item: ApiAuthor): AuthorProfile {
  const decor = getDecor(item.id)

  // 后端给得出就信后端；给不出（null）才回落到本地缓存。
  // `hue` 单独处理：null 才是"没设过"，0 是合法色相。
  const hue = item.hue ?? decor.hue ?? (item.id * 47) % 360
  const banner = item.banner ?? decor.banner ?? null
  const avatar = item.avatar ?? decor.avatar ?? null
  const bio = item.bio !== undefined && item.bio !== '' ? item.bio : (decor.bio ?? '')

  return {
    id: item.id,
    name: item.name,
    bio,
    hue,
    banner,
    avatar,
    decorated: item.decorated ?? !!(banner || avatar || bio || item.hue != null),
    stats: {
      posts: item.stats?.posts ?? 0,
      like: item.stats?.like ?? 0,
      favorite: item.stats?.favorite ?? 0,
      view: item.stats?.view ?? 0,
    },
  }
}


// ---------------------------------------------------------------------------
// 真数据：走 core 的公开接口（**公共列表页与详情页已切到这里**）
// ---------------------------------------------------------------------------

/*
 * ⚠️ 本文件现在是**两套并存**：上面那些 `fetchXxx` 仍读本地 `seeded()` 造的数据。
 *    这是**有意的过渡状态，不是设计** —— 公共列表 `/blog` 与详情 `/blog/{slug}`
 *    已经切到下面这两条真接口，其余页面（我的博客 / 作者主页）**仍是假数据**。
 *
 *    为什么不一次全切：改一条数据层要连带改它**所有**调用页，
 *    一次动五个页面、其中两个还带评论区，风险比"先切两个看效果"大得多。
 *    剩余页面的改法与本文件完全一致（删 `seeded()`、打接口、**在数据层映射字段**）。
 *
 * 为什么字段映射放在**数据层**而不是改页面：
 *   页面模板用的是 camelCase（`publishedAt` / `mine.liked`），后端是 snake_case。
 *   改数据层只动这一个文件；改模板要动五个人家写好的页面 —— 前者的破坏面小得多。
 */

/** 后端 `/public/blogs` 返回的单条结构（snake_case） */
interface ApiBlog {
  id: number
  slug: string
  title: string
  excerpt: string
  cover: string | null
  author: { id: number, name: string } | null
  tags: string[]
  stats: { like: number, favorite: number, block: number, view: number, comment: number }
  /** ⚠️ **未登录时后端给 `null`**（不是对象） */
  mine: { liked: boolean, favorited: boolean, blocked: boolean } | null
  status: 'draft' | 'published'
  published_at: string | null
  updated_at: string | null
  body_html?: string
  /** ⚠️ 只有 `GET /member/blogs/{id}` 会给（编辑回填用）；公开与列表接口都没有 */
  body_md?: string
  atts?: { id: string, kind: string, url: string, name: string, size: number }[]
}

/**
 * 后端结构 → 前端结构。
 *
 * 边界/注意：
 *   **`mine` 为 null 时必须补默认值** —— 模板直接读 `b.mine.liked`，
 *   不补的话游客一进列表页就报错（后端对未登录刻意返回 null，
 *   因为"你没登录"和"你没点过赞"是两件事，不该混）。
 *
 * @param item 后端返回的博客
 * @returns 前端使用的博客结构
 */
function toBlog(item: ApiBlog): Blog {
  return {
    id: item.id,
    slug: item.slug,
    title: item.title,
    excerpt: item.excerpt,
    /*
     * Markdown 源。
     *
     * ⚠️ **只有"取我自己某一篇"的接口会给**（`GET /member/blogs/{id}`）——
     *    公开接口与列表接口刻意都不给（源是作者的东西；列表要省流量）。
     *    所以这里取 `body_md`，取不到就是空串：详情页展示走 `bodyHtml`，
     *    而**编辑器必须用这里**（拿 HTML 当源再渲染一次，正文会烂）。
     */
    body: item.body_md ?? '',
    cover: item.cover,
    author: { id: item.author?.id ?? 0, name: item.author?.name ?? '' },
    tags: item.tags ?? [],
    stats: item.stats ?? { like: 0, favorite: 0, block: 0, view: 0, comment: 0 },
    mine: item.mine ?? { liked: false, favorited: false, blocked: false },
    atts: (item.atts ?? []) as BlogAttachment[],
    status: item.status,
    publishedAt: item.published_at ?? '',
    updatedAt: item.updated_at ?? '',
    bodyHtml: item.body_html ?? '',
  }
}

/**
 * 公共博客列表（**只出已发布**）。
 *
 * 边界/注意：
 *   后端支持分页与 `sort`，但官网列表页现在是"一次拿回来 + 本地排序"，
 *   所以这里只返回数组（不暴露 total）。要加分页时改这一处即可。
 *
 * @returns 博客数组
 * @throws ApiError 后端不可用或返回非 2xx
 */
export async function fetchPublicBlogs(): Promise<Blog[]> {
  const data = await apiRequest<{ items: ApiBlog[] }>('/api/v1/public/blogs?per_page=50')

  return (data.items ?? []).map(toBlog)
}

/**
 * 公共博客详情（带**服务端渲染好的** `bodyHtml`）。
 *
 * 边界/注意：
 *   草稿与已下架返回 **404**（后端刻意不区分"不存在"与"你看不到"）。
 *
 * @param slug 博客标识
 * @returns 博客（含 `bodyHtml`）
 * @throws ApiError 不存在 / 未发布 / 后端不可用
 */
export async function fetchPublicBlog(slug: string): Promise<Blog> {
  const data = await apiRequest<ApiBlog>(`/api/v1/public/blogs/${encodeURIComponent(slug)}`)

  return toBlog(data)
}

// ---------------------------------------------------------------------------
// 我的博客（要登录）—— `/blog/mine` 用
// ---------------------------------------------------------------------------

/** 我的累计（对应后端 `/member/blogs/stats` 的 `stats`） */
export interface MyBlogStats {
  posts: number
  like: number
  favorite: number
  block: number
  view: number
}

/**
 * 我的博客列表（**含草稿**）。
 *
 * 边界/注意：
 *   1. **未登录时直接返回空数组、不发请求** —— 没令牌打过去只会拿 401，
 *      而"没登录"不是错误、不该让页面报错（调用方也就不用区分 401 和其它失败）。
 *   2. 这条接口的 `author` 是 **null**（"我的"列表不重复给作者），
 *      映射成 `{ id: 0, name: '' }` —— 页面本来也不该在我的列表里显示作者名。
 *
 * @param token 会员令牌（未登录传 null）
 * @returns 我的博客（含草稿）
 * @throws ApiError 令牌失效或后端不可用
 */
export async function fetchMyBlogsLive(token: string | null): Promise<Blog[]> {
  if (token === null || token === '') {
    return []
  }

  const data = await apiRequest<{ items: ApiBlog[] }>('/api/v1/member/blogs', { token })

  return (data.items ?? []).map(toBlog)
}

/**
 * 我的累计数（篇数 / 总赞 / 总藏 / 总拉黑 / 总浏览）。
 *
 * ⚠️ 后端的字段叫 **`blog`**（篇数），前端类型叫 `posts` —— 映射在这里改一次，
 *    页面里就统一用 `posts`（不然每个页面都要记住两套名字）。
 *
 * @param token 会员令牌（未登录传 null）
 * @returns 累计数（未登录时为全 0）
 * @throws ApiError 令牌失效或后端不可用
 */
export async function fetchMyStatsLive(token: string | null): Promise<MyBlogStats> {
  const empty: MyBlogStats = { posts: 0, like: 0, favorite: 0, block: 0, view: 0 }

  if (token === null || token === '') {
    return empty
  }

  const data = await apiRequest<{
    stats: { blog: number, like: number, favorite: number, block: number, view: number }
  }>('/api/v1/member/blogs/stats', { token })

  return {
    posts: data.stats?.blog ?? 0,
    like: data.stats?.like ?? 0,
    favorite: data.stats?.favorite ?? 0,
    block: data.stats?.block ?? 0,
    view: data.stats?.view ?? 0,
  }
}

/**
 * 对一篇博客点赞 / 收藏 / 拉黑（或取消）。
 *
 * 用法：
 *   await reactToBlog(13, 'like', true, token)    // 点赞
 *   await reactToBlog(13, 'like', false, token)   // 取消点赞
 *
 * 边界/注意：
 *   1. **两个动词、参数位置不同**（后端就是这么设计的，别想着统一）：
 *      `POST …/reactions` 的 `type` 走 **body**，`DELETE …/reactions` 的 `type` 走 **query**。
 *      写错了不会报错，只会静默地对"没指定类型"发一次请求 —— 所以这里写死清楚。
 *   2. 调用方应当**乐观更新 + 失败回滚**（页面注释里早就这么要求了）：
 *      先改本地数字让点击立刻有反馈，失败再改回来。这个函数只负责发请求，
 *      **不做乐观更新** —— 那件事必须由持有列表的页面做，数据层不知道 UI 想怎么画。
 *
 * @param id 博客 id
 * @param type 互动类型
 * @param on true = 加上，false = 取消
 * @param token 会员令牌（未登录时调用方**不该**调它 —— 这里不兜底，直接发就会 401）
 * @returns 无
 * @throws ApiError 未登录 / 令牌失效 / 后端不可用
 *
 * @version 0.1.0
 * @since 2026-10-04
 */
export async function reactToBlog(
  id: number,
  type: 'like' | 'favorite' | 'block',
  on: boolean,
  token: string,
): Promise<void> {
  if (on) {
    await apiRequest(`/api/v1/member/blogs/${id}/reactions`, {
      method: 'POST',
      token,
      body: { type },
    })

    return
  }

  await apiRequest(`/api/v1/member/blogs/${id}/reactions?type=${encodeURIComponent(type)}`, {
    method: 'DELETE',
    token,
  })
}

// ---------------------------------------------------------------------------
// 投稿：新建 / 编辑（要登录）
// ---------------------------------------------------------------------------

/** 提交给后端的博客字段（**字段名与 core 的 BlogRequest 逐字对齐**） */
export interface BlogDraft {
  title?: string
  /** Markdown 源。**这是唯一真实来源**，不要用渲染后的 HTML 回填（会把结构弄丢） */
  body_md?: string
  excerpt?: string
  /**
   * 封面地址。
   *
   * ⚠️ 后端这一列叫 **`cover_url`**（不是 `upload_id`）——
   *    它要的是**可访问地址**，所以直接把上传接口返回的 `url` 传过来即可。
   */
  cover_url?: string | null
  tags?: string[]
  status?: 'draft' | 'published'
  allow_reference?: boolean
  /**
   * 附件。
   *
   * ⚠️ 形状是 `{ kind, url, name, size, mime }` —— 与上传接口
   *    （`POST /member/uploads` 返回 `{ id, kind, name, size, mime, url }`）
   *    **几乎完全吻合**，所以拿到上传结果后**去掉 `id` 直接传**就行，不用逐个字段搬。
   */
  attachments?: { kind: string, url: string, name: string, size: number, mime?: string }[]
}

/**
 * 新建博客（投稿）。
 *
 * 用法：
 *   const blog = await createBlog({ title: '…', body_md: '…', status: 'published' }, token)
 *
 * 边界/注意：
 *   1. **`slug` 不在可提交字段里** —— 后端从标题生成（它那边有拼音库）。
 *      前端那个"中文标题拼 slug"只是给个预览，**不要传上来**（传了也会被忽略，
 *      但写在请求里会让人以为它生效）。
 *   2. `status` 只允许 `draft` / `published`（没有 hidden —— 下架是后台的事）。
 *   3. 列表/详情的对外类型里**没有 `body_md` 的回填来源**（公开接口刻意不给），
 *      所以**编辑时必须走 `/member/blogs` 那批接口**才能拿到 Markdown 源。
 *
 * @param draft 要提交的字段
 * @param token 会员令牌
 * @returns 服务端创建好的博客（对外结构）
 * @throws ApiError 未登录 / 校验失败（422）
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function createBlog(draft: BlogDraft, token: string): Promise<Blog> {
  const data = await apiRequest<{ blog: ApiBlog }>('/api/v1/member/blogs', {
    method: 'POST',
    token,
    body: draft,
  })

  return toBlog(data.blog)
}

/**
 * 修改博客。
 *
 * 边界/注意：
 *   1. **只提交改动过的字段**（后端按"请求里出现的键"做部分更新）——
 *      不传的字段不会被清空。所以调用方可以只传 `{ title: '新标题' }`。
 *   2. ⚠️ **绝不能把 `body_html` 当 `body_md` 传回去** ——
 *      把渲染后的 HTML 当 Markdown 源，再渲染一次会出各种转义问题（正文会烂）。
 *      编辑回填必须用 `/member/blogs` 给的 `body_md` 原文。
 *
 * @param id 博客 id
 * @param draft 要改的字段（可只传一部分）
 * @param token 会员令牌
 * @returns 更新后的博客
 * @throws ApiError 未登录 / 不是作者 / 校验失败
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function updateBlog(id: number, draft: BlogDraft, token: string): Promise<Blog> {
  const data = await apiRequest<{ blog: ApiBlog }>(`/api/v1/member/blogs/${id}`, {
    method: 'PUT',
    token,
    body: draft,
  })

  return toBlog(data.blog)
}

/**
 * 取**我自己**的某一篇（含 `body_md`）—— **编辑回填的唯一来源**。
 *
 * 用法：
 *   const blog = await fetchMyBlog(id, token)   // → body_md 是 Markdown 原文
 *
 * ⚠️ **为什么不能用公开详情接口代替**：
 *    `GET /public/blogs/{slug}` **刻意不给 `body_md`**（Markdown 源是作者的东西，
 *    公开接口没理由吐出来）。而编辑器要的正是源 —— 拿 `body_html` 当源去回填，
 *    再渲染一次会出各种转义问题，正文会烂。
 *    这个接口（`GET /member/blogs/{id}`）是为"编辑回填"专门补的。
 *
 * 边界/注意：
 *   不是自己的博客会 **404**（不是 403 —— 刻意不泄漏"有这么一篇"）。
 *
 * @param id 博客 id
 * @param token 会员令牌
 * @returns 我的博客（含 `body_md` 与 `body_html`）
 * @throws ApiError 未登录 / 不是作者（404）
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function fetchMyBlog(id: number, token: string): Promise<Blog> {
  const data = await apiRequest<{ blog: ApiBlog }>(`/api/v1/member/blogs/${id}`, { token })

  return toBlog(data.blog)
}
