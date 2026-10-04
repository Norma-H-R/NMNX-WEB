/**
 * 博客数据层 —— **一半真、一半假**（过渡状态）
 *
 * 已经接真数据的（走 core 的公开接口，文件末尾那一段）：
 *   fetchPublicBlogs()      ← GET /api/v1/public/blogs        公共列表页 /blog 已切换
 *   fetchPublicBlog(slug)   ← GET /api/v1/public/blogs/{slug} 详情页 /blog/{slug} 已切换
 *
 * **仍是假数据**的（文件上半部分那些 `fetchXxx`，读本地 `seeded()` 造的）：
 *   我的博客（含草稿）、作者主页、评论树 —— 见 `core/docs/coordination.md` 的待办。
 *
 * 规格见 `core/docs/modules/10-blog.md`（v0.4.0）。这里导出的每个函数都对应那儿的一个接口：
 *
 *   fetchBlogs()            ← GET  /api/v1/public/blogs
 *   fetchBlog(slug)         ← GET  /api/v1/public/blogs/{slug}
 *   fetchComments(target)   ← GET  /api/v1/comments?target_type=…&target_id=…
 *   reactTo(...)            ← POST /api/v1/member/blogs/{id}/reactions
 *
 * ⚠️ **假数据不许用 `Math.random()`。** 这些数据在服务端渲染时生成一遍、客户端 hydration
 *    时又生成一遍，两次结果只要差一个数，Vue 就会报 hydration mismatch，页面直接崩。
 *    所以统一走下面的 `seeded()` —— 同一颗种子永远给同一串数。
 *
 * ⚠️ 评论是**独立系统**（见文档决策 9）：这里的 `CommentThread` 只认 `targetType` /
 *    `targetId`，不认识"博客"。论坛落地时这套原样拿去用。
 */

// 评论是**独立系统**（见 10-blog.md 决策 9），这里只引用它的计数，
// 不自己造评论 —— 否则列表页显示的条数会和详情页的评论树对不上。
import { countComments } from '~/composables/useComments'
import { getDecor } from '~/composables/useProfileDecor'
import { apiRequest } from '~/composables/useApi'

// ---------------------------------------------------------------------------
// 确定性伪随机（mulberry32）
// ---------------------------------------------------------------------------
function seeded(seed: number) {
  let s = seed >>> 0

  return () => {
    s = (s + 0x6d2b79f5) >>> 0
    let t = Math.imul(s ^ (s >>> 15), 1 | s)
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t

    return ((t ^ (t >>> 14)) >>> 0) / 4294967296
  }
}

type Rnd = () => number

const pick = <T,>(rnd: Rnd, list: readonly T[]): T => list[Math.floor(rnd() * list.length)]!
const int = (rnd: Rnd, min: number, max: number) => min + Math.floor(rnd() * (max - min + 1))

// ---------------------------------------------------------------------------
// 类型
// ---------------------------------------------------------------------------
export interface Member {
  id: number
  name: string
}

export interface BlogStats {
  like: number
  favorite: number
  block: number
  view: number
  comment: number
}

export interface BlogAttachment {
  id: string
  /** 后端按 MIME 判定，前端只负责渲染 —— 别在前端按扩展名猜 */
  kind: 'image' | 'audio' | 'video' | 'doc' | 'sheet' | 'pdf' | 'other'
  url: string
  name: string
  size: number
}

export interface Blog {
  id: number
  slug: string
  title: string
  excerpt: string
  /** Markdown 源 */
  body: string
  /** null 表示作者没上传封面 —— 前端渲染占位块（决策 8） */
  cover: string | null
  author: Member
  tags: string[]
  stats: BlogStats
  /**
   * 当前登录会员对这篇的三个状态。
   * 接口出参里叫 `mine`（未登录时为 null），这里一律给个对象，省得模板到处判空。
   */
  mine: { liked: boolean, favorited: boolean, blocked: boolean }
  atts: BlogAttachment[]
  status: 'draft' | 'published'
  publishedAt: string
  updatedAt: string
  /**
   * 服务端渲染好的正文 HTML（**只有详情接口给**）。
   *
   * 公开接口刻意**不给 `body_md`**（Markdown 源是作者的东西，公众不需要），
   * 所以详情页要展示正文时只能吃这个字段 —— 也**必须**吃它：
   * 前端自己 `marked.parse()` 等于绕过后端那道 XSS 过滤。
   */
  bodyHtml?: string
}

export interface CommentStats {
  like: number
  dislike: number
  favorite: number
  reply: number
}

export interface Comment {
  id: number
  parentId: number | null
  depth: number
  /** 物化路径，形如 `0000012/0000451/`；取子树靠 `path LIKE '0000012/%'` */
  path: string
  user: Member
  body: string
  stats: CommentStats
  createdAt: string
  children: Comment[]
  /**
   * 当前登录会员对这条评论的操作状态。
   * 接口出参里叫 `mine`；这里挂成 `mineState` 是因为真接口来之前，
   * **`mine` 是本地改的**（乐观更新），需要有个地方放得住。
   */
  mineState?: { liked?: boolean, disliked?: boolean, favorited?: boolean }
}

// ---------------------------------------------------------------------------
// 素材池
// ---------------------------------------------------------------------------
const MEMBERS: Member[] = [
  { id: 2, name: '南门会员' },
  { id: 7, name: '星河' },
  { id: 11, name: '灰度观察员' },
  { id: 15, name: '夜航' },
  { id: 18, name: '老K' },
  { id: 23, name: '点阵工' },
  { id: 31, name: 'Dora' },
  { id: 44, name: '半仓先生' },
]

const TOPICS = [
  '点阵延迟', '开仓确认', '离线激活', '席位扩容', '跟单滑点',
  '极端行情', '回测曲线', '授权宽限期', '多机同步', '订单去重',
  '本地缓存', '风控闸', '仓位分配', '信号抖动', '断线重连',
  '平仓时机', '滑点补偿', '机器指纹', '灰度发布', '日志采样',
]

const SHAPES = [
  '是怎么测出来的', '的一次踩坑记录', '背后的取舍', '到底值不值',
  '为什么我要换掉它', '上线三周的复盘', '被问到最多的三个问题',
  '和去年的方案对比', '一个反直觉的结论', '写在返工之后',
]

const TAGS = [
  '实测', '架构', '性能', '踩坑', '复盘', '监控',
  '回测', '风控', '工程', '延迟', '稳定性', '心得',
]

const EXCERPTS = [
  '端到端，从数据落库到出下一帧，采样方式是每 100ms 打一个包、连续打 10 分钟取 P95。',
  '结论先说：大部分场景下它比想象中简单，坑都在边界条件上。',
  '把三次返工的过程完整记下来，希望你别再踩一遍。',
  '用两组对照数据说话，其中一组是反例。',
  '这篇写得比较长，建议先看结论，后面是推导过程。',
  '一句话版本：不是算法问题，是时钟问题。',
]

const BODY_BLOCKS = [
  '## 起因\n\n事情是这样的：上周有用户反馈，极端行情下偶发重复下单。我第一反应是信号线程的问题，查了两天才发现根子在时钟上。',
  '## 我的做法\n\n1. 先把现象固定下来，写了一个能稳定复现的脚本\n2. 打点，确认不是我以为的那一段慢\n3. 改一处、测一次，不攒着一起改',
  '## 实测数据\n\n| 场景 | 改前 | 改后 |\n|---|---|---|\n| 常规行情 | 18ms | 17ms |\n| 极端行情 | 41ms | 19ms |\n| 断线重连 | 220ms | 195ms |',
  '## 结论\n\n问题不在算法，而在于我用了一个不该信的本地时钟。换成服务端校准之后，抖动从 40ms 降到 3ms 以内。',
  '> 一句话：**能在边界上固定下来的问题，都不算难题。**',
  '## 还没解决的\n\n多机场景下偶尔还是会差一帧，目前只能靠事后补偿。这块留到下个版本。',
  '## 为什么不用现成的方案\n\n试过三个开源库，两个不支持我们要的断线补偿，第三个 API 设计得很漂亮但依赖太重。',
  '```js\n// 关键就这一行：不信本地时钟\nconst t = await sync.now()\n```',
]

/** 生成一张 SVG 封面（data URI）—— 假数据不引外部图片，省得 404 */
function coverSvg(rnd: Rnd): string {
  const h1 = int(rnd, 180, 280)
  const h2 = (h1 + int(rnd, 40, 120)) % 360
  const svg
    = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 360">`
      + `<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">`
      + `<stop offset="0" stop-color="hsl(${h1},72%,58%)"/>`
      + `<stop offset="1" stop-color="hsl(${h2},66%,44%)"/>`
      + `</linearGradient></defs>`
      + `<rect width="640" height="360" fill="#0b0f1a"/>`
      + `<rect width="640" height="360" fill="url(#g)" opacity="0.55"/>`
      + `<circle cx="${int(rnd, 80, 560)}" cy="${int(rnd, 60, 300)}" r="${int(rnd, 60, 150)}"`
      + ` fill="#ffffff" opacity="0.12"/>`
      + `<circle cx="${int(rnd, 80, 560)}" cy="${int(rnd, 60, 300)}" r="${int(rnd, 30, 90)}"`
      + ` fill="#ffffff" opacity="0.08"/>`
      + `</svg>`

  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
}

/** 附件：刻意把六种 kind 都造出来，好把渲染分支全试到 */
function makeAttachments(rnd: Rnd, blogId: number): BlogAttachment[] {
  const atts: BlogAttachment[] = []

  if (rnd() < 0.55) {
    atts.push({
      id: `a-${blogId}-img`,
      kind: 'image',
      url: coverSvg(seeded(blogId * 31)),
      name: `对比图-${int(rnd, 1, 9)}.png`,
      size: int(rnd, 80_000, 640_000),
    })
  }

  if (rnd() < 0.5) {
    atts.push({
      id: `a-${blogId}-audio`,
      kind: 'audio',
      url: '/samples/tone.wav',
      name: `复盘录音-${int(rnd, 1, 20)}.wav`,
      size: 66_194,
    })
  }

  if (rnd() < 0.3) {
    atts.push({
      id: `a-${blogId}-video`,
      kind: 'video',
      url: '/samples/screen.mp4',
      name: `录屏-复现过程.mp4`,
      size: int(rnd, 4_000_000, 28_000_000),
    })
  }

  if (rnd() < 0.3) {
    atts.push({
      id: `a-${blogId}-doc`,
      kind: 'doc',
      url: '/samples/notes.docx',
      name: `排查笔记-v${int(rnd, 1, 6)}.docx`,
      size: int(rnd, 40_000, 900_000),
    })
  }

  if (rnd() < 0.3) {
    atts.push({
      id: `a-${blogId}-sheet`,
      kind: 'sheet',
      url: '/samples/samples.xlsx',
      name: `原始数据-${int(rnd, 10, 30)}组.xlsx`,
      size: int(rnd, 20_000, 400_000),
    })
  }

  if (rnd() < 0.25) {
    atts.push({
      id: `a-${blogId}-pdf`,
      kind: 'pdf',
      url: '/samples/report.pdf',
      name: `回测报告-${int(rnd, 1, 12)}月.pdf`,
      size: int(rnd, 200_000, 3_000_000),
    })
  }

  return atts
}

// ---------------------------------------------------------------------------
// 50 篇博客
// ---------------------------------------------------------------------------
function buildBlogs(total = 50): Blog[] {
  const rnd = seeded(20261004)
  const list: Blog[] = []
  const used = new Set<string>()

  for (let i = 1; i <= total; i++) {
    const topic = TOPICS[(i - 1) % TOPICS.length]!
    const shape = SHAPES[Math.floor((i - 1) / TOPICS.length) % SHAPES.length]!
    const title = `${topic}${shape}`

    // slug：真实后端会用拼音（overtrue/pinyin），这里直接沿用拼音形态
    let slug = `blog-${i}`
    if (!used.has(slug)) used.add(slug)
    else slug = `blog-${i}-2`

    const blocks = [pick(rnd, BODY_BLOCKS), pick(rnd, BODY_BLOCKS), pick(rnd, BODY_BLOCKS)]
    const body = `![封面](${coverSvg(seeded(i * 17))})\n\n${blocks.join('\n\n')}`

    const days = int(rnd, 0, 120)
    const date = new Date(Date.UTC(2026, 9, 4) - days * 86_400_000)
    const iso = date.toISOString().replace('.000Z', '+00:00')

    list.push({
      id: i,
      slug,
      title,
      excerpt: pick(rnd, EXCERPTS),
      body,
      // 每 4 篇留一个没封面的，专门用来验占位块
      cover: i % 4 === 0 ? null : coverSvg(seeded(i * 7919)),
      author: MEMBERS[i % MEMBERS.length]!,
      tags: [pick(rnd, TAGS), pick(rnd, TAGS)].filter((t, idx, arr) => arr.indexOf(t) === idx),
      stats: {
        like: int(rnd, 3, 320),
        favorite: int(rnd, 0, 96),
        block: int(rnd, 0, 12),
        view: int(rnd, 120, 9800),
        comment: 0, // 稍后按实际生成的评论数回填
      },
      // 随机给一部分种上"我已点过"的状态，好把点亮态的样式也试到
      mine: {
        liked: rnd() < 0.25,
        favorited: rnd() < 0.12,
        blocked: rnd() < 0.04,
      },
      atts: makeAttachments(rnd, i),
      status: i % 11 === 0 ? 'draft' : 'published',
      publishedAt: iso,
      updatedAt: iso,
    })
  }

  return list
}

// ---------------------------------------------------------------------------
// 100 条评论（树形）
// ---------------------------------------------------------------------------
const COMMENT_BODIES = [
  '这个我踩过，最后也是卡在时钟上。',
  '请问 P95 是怎么算的？直接取的采样点吗',
  '收藏了，回头照着排查一遍。',
  '第 3 步我持保留意见，我们那边实测没那么简单。',
  '写得很清楚，比官方文档好用。',
  '同意结论，但多机那块是不是还有别的原因？',
  '楼主能贴一下那个复现脚本吗',
  '看完觉得自己之前白折腾了两个月……',
  '这个方案在断线超过 30 秒的时候还成立吗？',
  '补充一点：如果机器时间被 NTP 校正过，结论可能反过来。',
  '刚好在做这块，省了我不少时间，谢谢。',
  '不认同"不是算法问题"，我们遇到的就是算法问题。',
  '有没有考虑过用单调时钟？',
  '数据表能不能补一列标准差',
  '试了，有效。就是日志量有点大。',
  '太硬核了，先马后看。',
  '这个坑我也踩过，我当时是因为容器时区。',
  '想请教一个问题：宽限期那段怎么处理的',
]

const pad6 = (n: number) => String(n).padStart(6, '0')

/**
 * 造一棵评论树。
 *
 * 规则刻意做得"像真的"：约 6 成是直接评论博客的顶层评论，其余是回复；
 * 回复**偏向挑最近的几条**，这样会自然形成一串一串的对话，而不是均匀散开。
 * 深度随机到 6 层 —— 正好用来验前端的折叠逻辑。
 */
function buildCommentsFor(blog: Blog, count: number, rnd: Rnd, idBase: { n: number }): Comment[] {
  const roots: Comment[] = []
  const flat: Comment[] = []

  for (let i = 0; i < count; i++) {
    const id = ++idBase.n

    let parent: Comment | null = null
    if (i >= 2 && rnd() < 0.6) {
      // 只在 6 层以内挑爹；再深前端就折叠了
      const candidates = flat.filter((c) => c.depth < 6)
      if (candidates.length) {
        // 池子取小一点、且只从"最近几条"里挑 —— 这样才会一串一串往下扎，
        // 而不是均匀撒开（Reddit 那种长链就是这么来的）
        const pool = candidates.slice(-8)
        parent = pool[Math.floor(rnd() * pool.length)]!
      }
    }

    const comment: Comment = {
      id,
      parentId: parent ? parent.id : null,
      depth: parent ? parent.depth + 1 : 1,
      path: '',
      user: pick(rnd, MEMBERS.filter((m) => m.id !== blog.author.id)),
      body: pick(rnd, COMMENT_BODIES),
      stats: {
        like: int(rnd, 0, 46),
        dislike: int(rnd, 0, 6),
        favorite: int(rnd, 0, 14),
        reply: 0,
      },
      createdAt: new Date(Date.UTC(2026, 9, 4) - int(rnd, 0, 20) * 3_600_000)
        .toISOString()
        .replace('.000Z', '+00:00'),
      children: [],
      // 随机给一部分种上"我已点过"，好把点亮态也试到
      mineState: {
        liked: rnd() < 0.2,
        disliked: rnd() < 0.06,
        favorited: rnd() < 0.08,
      },
    }

    comment.path = parent ? `${parent.path}${pad6(id)}/` : `${pad6(id)}/`

    if (parent) {
      parent.children.push(comment)
      parent.stats.reply += 1
    } else {
      roots.push(comment)
    }

    flat.push(comment)
  }

  return roots
}

function buildComments(blogs: Blog[], total = 100): Record<number, Comment[]> {
  const rnd = seeded(77213)
  const idBase = { n: 0 }
  const map: Record<number, Comment[]> = {}
  let made = 0

  blogs.forEach((blog, i) => {
    const left = blogs.length - i
    const remain = total - made

    // 余量按剩余篇数分配，但**前几篇刻意多分**：
    // 评论全堆在一处才看得出深层嵌套；均摊到 50 篇的话每篇只剩两条，树根本长不起来。
    // bias 6 的意思大致是"头几篇各拿十来条"，剩下的零头再摊给其余各篇。
    // 最后一篇兜底收干净，保证总数刚好 100。
    // 头几篇给**固定条数**，而不是按比例随机 ——
    // 按比例的话运气差一点就只分到六七条，树扎不下去，根本看不到深层嵌套的效果。
    const FIXED = [18, 15, 12, 10, 8, 6]
    let n = i === blogs.length - 1
      ? remain
      : i < FIXED.length
        ? Math.min(FIXED[i]!, remain)
        : Math.max(1, Math.round((remain / left) * 0.75))

    n = Math.min(n, remain)

    if (n > 0) {
      map[blog.id] = buildCommentsFor(blog, n, rnd, idBase)
      made += n
      // ⚠️ 计数改从**评论层**拿，别用这里造的 n ——
      // 详情页的评论树走的是 useComments（独立系统），两处必须同源
      blog.stats.comment = countComments('blog', blog.id)
    }
  })

  return map
}

// ---------------------------------------------------------------------------
// 组装（模块级只算一次）
// ---------------------------------------------------------------------------
const BLOGS = buildBlogs(50)
const COMMENTS = buildComments(BLOGS, 100)
const COMMENT_INDEX = new Map<number, Comment>()

function indexComments(list: Comment[]) {
  list.forEach((c) => {
    COMMENT_INDEX.set(c.id, c)
    indexComments(c.children)
  })
}

Object.values(COMMENTS).forEach(indexComments)

/** 当前登录会员（假数据里固定是 2 号；真实环境来自 useAccount） */
const ME = 2

// ---------------------------------------------------------------------------
// 对外：签名对齐 core 的接口，接口好了只换函数体
// ---------------------------------------------------------------------------

/** ← GET /api/v1/public/blogs */
export function fetchBlogs(): Blog[] {
  return [...BLOGS].sort((a, b) => (a.publishedAt < b.publishedAt ? 1 : -1))
}

/** ← GET /api/v1/public/blogs/{slug} */
export function fetchBlog(slug: string): Blog | null {
  return BLOGS.find((b) => b.slug === slug) ?? null
}

/** 我的博客（含草稿）← GET /api/v1/member/blogs */
export function fetchMyBlogs(): Blog[] {
  return fetchBlogs().filter((b) => b.author.id === ME)
}

/** 我的汇总 ← GET /api/v1/member/blogs/stats */
export function fetchMyStats() {
  const mine = fetchMyBlogs()

  return {
    posts: mine.length,
    like: mine.reduce((s, b) => s + b.stats.like, 0),
    favorite: mine.reduce((s, b) => s + b.stats.favorite, 0),
    block: mine.reduce((s, b) => s + b.stats.block, 0),
    view: mine.reduce((s, b) => s + b.stats.view, 0),
  }
}

/**
 * ← GET /api/v1/comments?target_type=…&target_id=…
 *
 * ⚠️ 这个函数签名是**通用的**：只认 targetType / targetId，不认识"博客"。
 * 论坛落地时原样调用，`targetType` 换成 `forum_post` 即可。
 */
export function fetchComments(targetType: string, targetId: number): Comment[] {
  if (targetType !== 'blog') return []

  return COMMENTS[targetId] ?? []
}

/** 全部评论的扁平列表（审阅用：一眼看清 100 条都挂在谁下面） */
export function fetchAllComments(): { total: number, roots: number, deepest: number, items: Comment[] } {
  const all = [...COMMENT_INDEX.values()]

  return {
    total: all.length,
    roots: all.filter((c) => c.parentId === null).length,
    deepest: all.reduce((m, c) => Math.max(m, c.depth), 0),
    items: all.sort((a, b) => a.id - b.id),
  }
}

/** 当前会员 id —— 用来判"这条是不是我发的" */
export function currentMemberId(): number {
  return ME
}

export const memberPool = MEMBERS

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

const BIOS = [
  '做点自动化交易的小工具，顺手记点过程。',
  '十年手动，两年自动。踩过的坑比赚过的钱多。',
  '只写实测过的，不写听说的。',
  '白天做工程，晚上做回测。',
  '相信数据，怀疑结论。',
  '把每一次返工都记下来，别白返。',
]

/** ← GET /api/v1/public/authors/{id} */
export function fetchAuthor(id: number, fallbackName?: string): AuthorProfile | null {
  /*
   * ⚠️ **必须能兜底，不能返回 null。**
   *
   * 博客列表和详情已经切到数据库了（见文件下半部分），作者 id 是库里的 user id，
   * 跟下面 `MEMBERS` 这个假数据池**对不上**。之前这里 `find` 不到就 `return null`，
   * 结果详情页左侧那张作者卡因为 `v-if="author"` 整块不渲染 —— 用户报的就是这个。
   *
   * 作者接口接上之前，找不到就用「博客里带的作者名」拼一个出来，
   * 卡片至少能正常显示。
   */
  const base = MEMBERS.find((m) => m.id === id) ?? {
    id,
    name: fallbackName ?? `用户 ${id}`,
  }

  const rnd = seeded(id * 977)
  const posts = fetchBlogs().filter((b) => b.author.id === id)

  // 用户**自己装修过**的部分优先：顶图 / 头像 / 简介 / 主题色
  const decor = getDecor(id)

  return {
    ...base,
    bio: decor.bio ?? pick(rnd, BIOS),
    hue: decor.hue ?? (id * 47) % 360,
    banner: decor.banner ?? (id % 3 === 0 ? null : coverSvg(seeded(id * 31))),
    avatar: decor.avatar ?? null,
    decorated: !!(decor.banner || decor.avatar || decor.bio || decor.hue != null),
    stats: {
      posts: posts.length,
      like: posts.reduce((s, b) => s + b.stats.like, 0),
      favorite: posts.reduce((s, b) => s + b.stats.favorite, 0),
      view: posts.reduce((s, b) => s + b.stats.view, 0),
    },
  }
}

/** ← GET /api/v1/public/authors/{id}/blogs */
export function fetchAuthorBlogs(id: number): Blog[] {
  return fetchBlogs().filter((b) => b.author.id === id && b.status === 'published')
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
