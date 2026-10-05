/**
 * 论坛数据层。
 *
 * 论坛和博客的分工（见 core/docs/modules/11-forum.md 与 10-blog.md 的边界）：
 *   · **博客**是长文，低频写入 → 详情可静态预渲染、按 tag 清列表；
 *   · **论坛**是高频互动，帖子短、回复多 → **详情页不做静态**，按帖 / 按版块失效。
 *   两边**共用同一套评论系统**（`useComments`），区别只在 `targetType='forum_post'`。
 *
 * 接口：
 *   GET  /api/v1/public/forum/boards
 *   GET  /api/v1/public/forum/posts?board=…
 *   GET  /api/v1/public/forum/posts/{slug}
 *   POST /api/v1/member/forum/posts
 *
 * ⚠️ **本文件原来的本地假数据（帖子生成器、素材池、`seeded`）已经删掉了**
 *    （2026-10-05）。页面早就全部切到下面的真接口，那套假数据成了纯死代码，
 *    还拖着一个 `countComments` 的跨模块依赖。
 *
 *    **唯一保留的假数据是 `BOARDS`** —— 它被 `boardName` / `boardSlug` 和
 *    后台申请页（`forum/moderator.vue`）用着。那三个的定位是"id ↔ 名称的字典"，
 *    真接口给的版块也是同一套 id/slug，所以功能上是对的。
 *    等版块列表能在启动时就拿到，`BOARDS` 也可以换成从接口取。
 */

import { apiRequest } from '~/composables/useApi'

export interface Member {
  id: number
  name: string
}

export interface Board {
  id: number
  slug: string
  name: string
  desc: string
  hue: number
  /**
   * 下面三个是**列表接口额外带的**（版块卡片要显示"多少帖、最后回复"）。
   *
   * 标成可选：本地 `BOARDS` 常量里没有它们，而真接口直接给。
   * 不标可选的话，两种来源的类型对不上。
   */
  postCount?: number
  replyCount?: number
  lastReplyAt?: string
}

export interface ForumPost {
  id: number
  slug: string
  boardId: number
  title: string
  excerpt: string
  /** Markdown 正文（**只有本地假数据有**；真数据走 `bodyHtml`） */
  body: string
  author: Member
  tags: string[]
  /** 置顶：1 = 置顶，0 = 普通 */
  pin: number
  views: number
  likes: number
  commentCount: number
  createdAt: string
  lastReplyAt: string
  /**
   * 服务端渲染好的正文 HTML（**只有详情接口给**）。
   *
   * 与博客同一条底线：公开接口不给 Markdown 源，前端**不要**自己 `marked.parse()`
   * —— 那等于绕过后端那道 XSS 过滤（论坛帖子同样是用户写的 UGC）。
   */
  bodyHtml?: string
}

// ---------------------------------------------------------------------------
// 版块
// ---------------------------------------------------------------------------
export const BOARDS: Board[] = [
  {
    id: 1,
    slug: 'announce',
    name: '公告与更新',
    desc: '版本发布、维护窗口、规则变更。只读为主。',
    hue: 192,
  },
  {
    id: 2,
    slug: 'help',
    name: '使用求助',
    desc: '装不上、连不上、对不上账 —— 先在这里问。',
    hue: 42,
  },
  {
    id: 3,
    slug: 'share',
    name: '经验分享',
    desc: '参数、脚本、踩坑记录，欢迎贴实测数据。',
    hue: 262,
  },
  {
    id: 4,
    slug: 'strategy',
    name: '策略讨论',
    desc: '信号逻辑、仓位分配、风控阈值。',
    hue: 12,
  },
  {
    id: 5,
    slug: 'offtopic',
    name: '灌水区',
    desc: '和交易没关系的话题放这儿。',
    hue: 145,
  },
]

const boardOf = (id: number) => BOARDS.find((b) => b.id === id)!


// ---------------------------------------------------------------------------
// 真数据：走 core 的公开接口（**论坛首页已切换**）
// ---------------------------------------------------------------------------

/*
 * ⚠️ 与 `useBlog.ts` 同样的过渡状态：上面那些 `fetchXxx` 仍读本地造的数据。
 *    论坛首页 `/forum` 已切到下面这三条真接口；详情页与发帖页仍是假数据。
 *
 * 两个必须处理的差异（不处理就一定出错）：
 *   1. **详情接口不给 `boardId`**，只给 `board: { slug, name, hue }` ——
 *      而前端类型要 `boardId`。所以映射时**用版块 slug 反查 id**（映射表由版块接口填充）。
 *      反查不到就落 0（宁可显示不出所属版块，也别让整页崩）。
 *   2. **列表默认只出 20 条**，官网要一次铺满 → 显式带 `per_page=50`。
 */

/**
 * 版块 id ↔ 名称 / slug 的**本地映射**（`boardName` / `boardSlug` 用）。
 *
 * ⚠️ 这两个函数**当初夹在一堆死代码中间**（前后都是 `fetchPost` / `fetchBoard` /
 *    `forumStats` 那批无人调用的假数据生成器），2026-10-05 清理死代码时
 *    **被连着一起删掉过**，构建立刻报 `MISSING_EXPORT: "boardName" is not exported`
 *    （`forum/[slug].vue:37`、`forum/index.vue:39` 都在用）。
 *    —— 教训：删"连续一段"之前，得把段落里**每一个**导出都过一遍，
 *    别因为"夹在死代码中间"就默认它也是死的。
 *
 * 它们依赖 `BOARDS`（本文件唯一保留的假数据，定位是"id ↔ 名称的字典"）。
 * 真接口给的版块也是同一套 id/slug，所以功能上是对的。
 */
export const boardName = (id: number) => boardOf(id)?.name ?? ''
export const boardSlug = (id: number) => boardOf(id)?.slug ?? ''

/** 后端版块结构 */
interface ApiBoard {
  id: number
  slug: string
  name: string
  description: string
  hue: number
  post_count: number
  reply_count: number
  last_reply_at: string | null
}

/** 后端帖子结构（**注意没有 boardId**） */
interface ApiForumPost {
  id: number
  slug: string
  title: string
  excerpt: string
  board: { slug: string, name: string, hue: number } | null
  author: { id: number, name: string } | null
  tags: string[]
  is_pinned: boolean
  status: string
  stats: { view: number, like: number, comment: number }
  created_at: string | null
  last_reply_at: string | null
  body_html?: string
}

/** 版块 slug → id 的反查表（由 `fetchPublicBoards` 填充，供帖子映射用） */
const boardIdBySlug = new Map<string, number>()

/**
 * 后端版块 → 前端版块。
 *
 * @param item 后端版块
 * @returns 前端版块（字段名与改前一致，页面模板不用动）
 */
function toBoard(item: ApiBoard): Board {
  boardIdBySlug.set(item.slug, item.id)

  return {
    id: item.id,
    slug: item.slug,
    name: item.name,
    desc: item.description,
    hue: item.hue,
    postCount: item.post_count,
    replyCount: item.reply_count,
    lastReplyAt: item.last_reply_at ?? '',
  }
}

/**
 * 后端帖子 → 前端帖子。
 *
 * 边界/注意：
 *   `boardId` 靠 `boardIdBySlug` 反查 —— **必须先调过 `fetchPublicBoards()`**，
 *   否则它是 0（页面显示不出所属版块名）。列表页天然是"先版块后帖子"，顺序没问题。
 *
 * @param item 后端帖子
 * @returns 前端帖子
 */
function toForumPost(item: ApiForumPost): ForumPost {
  return {
    id: item.id,
    slug: item.slug,
    boardId: boardIdBySlug.get(item.board?.slug ?? '') ?? 0,
    title: item.title,
    excerpt: item.excerpt,
    // 公开接口不给 Markdown 源；展示走详情接口的 bodyHtml
    body: '',
    author: { id: item.author?.id ?? 0, name: item.author?.name ?? '' },
    tags: item.tags ?? [],
    pin: item.is_pinned ? 1 : 0,
    views: item.stats?.view ?? 0,
    likes: item.stats?.like ?? 0,
    commentCount: item.stats?.comment ?? 0,
    createdAt: item.created_at ?? '',
    lastReplyAt: item.last_reply_at ?? '',
    bodyHtml: item.body_html ?? '',
  }
}

/** ← GET /api/v1/public/forum/boards —— 版块（带每版帖子数） */
export async function fetchPublicBoards(): Promise<Board[]> {
  const data = await apiRequest<{ items: ApiBoard[] }>('/api/v1/public/forum/boards')

  return (data.items ?? []).map(toBoard)
}

/**
 * ← GET /api/v1/public/forum/posts —— 帖子列表。
 *
 * 边界/注意：
 *   排序后端已经做了（置顶在前、其余按最后回复倒序），这里**不再本地排** ——
 *   两边各排一次，规则一旦不一致就会互相打架。
 *
 * @param boardSlug 版块标识（空 = 全部版块）
 * @returns 帖子数组
 */
export async function fetchPublicPosts(boardSlug?: string): Promise<ForumPost[]> {
  const qs = boardSlug ? `?board=${encodeURIComponent(boardSlug)}&per_page=50` : '?per_page=50'
  const data = await apiRequest<{ items: ApiForumPost[] }>(`/api/v1/public/forum/posts${qs}`)

  return (data.items ?? []).map(toForumPost)
}

/**
 * ← GET /api/v1/public/forum/posts/{slug} —— 帖子详情（带 `bodyHtml`）。
 *
 * 边界/注意：
 *   返回形状**两种都接**（`data.post` 或裸对象）—— 详情接口没探测到实际形状，
 *   与其猜错一个字段名让整页崩，不如两种都兼容。
 *
 * @param slug 帖子标识
 * @returns 帖子（含 `bodyHtml`）
 */
export async function fetchPublicPost(slug: string): Promise<ForumPost> {
  const data = await apiRequest<{ post?: ApiForumPost } & Partial<ApiForumPost>>(
    `/api/v1/public/forum/posts/${encodeURIComponent(slug)}`,
  )

  const item = (data.post ?? data) as ApiForumPost

  return toForumPost(item)
}
