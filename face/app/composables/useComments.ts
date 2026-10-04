/**
 * 评论数据层 —— **一半真、一半假**（过渡状态）
 *
 * 已经接真数据的（文件末尾那一段）：
 *   fetchPublicComments(type, id)  ← GET /api/v1/comments?target_type=…&target_id=…
 *     —— 评论区组件（`CommentThread.vue`）顶层已经切到它。
 *
 * **仍是假数据**的：本地 `seeded()` 造的那一套（列表页的"多少条评论"还记得是假的）。
 *
 * ⚠️ 它是独立系统，不是博客的一部分（见 core/docs/modules/10-blog.md 决策 9）。
 *    博客、论坛、以后的官方文章，全都走这里同一个入口 —— 区别只在 `targetType`：
 *
 *      fetchComments('blog', 12)        博客
 *      fetchComments('forum_post', 88)  论坛帖
 *
 * 接口：`GET /api/v1/comments?target_type=…&target_id=…`
 *
 * ⚠️ 假数据一律**确定性生成**：同一个 target 不论在服务端还是浏览器里算，
 *    结果必须一模一样，否则 hydration 直接崩。
 *    `seeded()` 的种子由 `targetType:targetId` 拼出来，所以 "谁的第几条评论"
 *    永远是同一批 —— 也不需要预先造好全站评论。
 */

import { apiRequest } from '~/composables/useApi'
import { useAccount } from '~/composables/useAccount'

export interface Commenter {
  id: number
  name: string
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
  user: Commenter
  body: string
  stats: CommentStats
  createdAt: string
  children: Comment[]
  /**
   * 当前登录会员对这条的操作状态。
   * 真接口里它叫 `mine`；这里挂成 `mineState`，因为接口来之前是**本地改的**
   * （乐观更新），得有个地方放得住。
   */
  mineState?: { liked?: boolean, disliked?: boolean, favorited?: boolean }
}

// ---------------------------------------------------------------------------
// 真数据：走 core 的通用评论接口
// ---------------------------------------------------------------------------

/** 后端返回的单条评论（snake_case，字段名与前端契约不同） */
interface ApiComment {
  id: number
  parent_id: number | null
  depth: number
  path: string
  user: { id: number, name: string } | null
  body: string
  stats: { like: number, dislike: number, favorite: number, reply: number }
  /** ⚠️ 未登录时是 `null` */
  mine: { liked?: boolean, disliked?: boolean, favorited?: boolean } | null
  created_at: string | null
  children: ApiComment[]
}

/**
 * 后端评论 → 前端评论（**字段映射只在这一处**）。
 *
 * 边界/注意：
 *   `mine` → `mineState`：**接口叫 mine、前端类型叫 mineState**（历史原因，
 *   见上面 `Comment` 的注释）。映射时转一次，前端各处就不用记两个名字。
 *   未登录时接口给 `null`，映射成 `undefined`（前端类型是可选的）。
 *
 * @param item 后端评论
 * @returns 前端评论（含递归子节点）
 */
function toComment(item: ApiComment): Comment {
  return {
    id: item.id,
    parentId: item.parent_id,
    depth: item.depth,
    path: item.path,
    user: { id: item.user?.id ?? 0, name: item.user?.name ?? '' },
    body: item.body,
    stats: item.stats ?? { like: 0, dislike: 0, favorite: 0, reply: 0 },
    createdAt: item.created_at ?? '',
    children: (item.children ?? []).map(toComment),
    mineState: item.mine ?? undefined,
  }
}

/**
 * 取某个目标对象的**顶层评论树**（从接口来）。
 *
 * 边界/注意：
 *   1. 返回的是**顶层**评论（子级挂在各自的 `children` 里，递归已由映射处理）。
 *   2. 后端对"这个目标还没有评论"返回空数组，不报错 —— 调用方不用特判。
 *   3. **评论树与"评论数"必须同源**：列表上那个数字要跟这里对得上，
 *      否则会出现"显示 7 条评论，点进去一条都没有"。
 *
 * @param targetType 目标类型（`blog` / `forum_post` / …）
 * @param targetId 目标 ID
 * @returns 顶层评论（每条含完整子树）
 * @throws ApiError 后端不可用或返回非 2xx
 */
export async function fetchPublicComments(targetType: string, targetId: number): Promise<Comment[]> {
  const data = await apiRequest<{ total: number, items: ApiComment[] }>(
    `/api/v1/comments?target_type=${encodeURIComponent(targetType)}&target_id=${targetId}`,
  )

  return (data.items ?? []).map(toComment)
}

/** 评论上的互动类型。**注意没有 `block`** —— 评论是 like / dislike / favorite（与博客刻意不同） */
export type CommentReaction = 'like' | 'dislike' | 'favorite'

/** 每类评论互动的计数键（`reply` 不是互动，是回复数，所以不在这里） */
export const COMMENT_REACTION_KEYS: CommentReaction[] = ['like', 'dislike', 'favorite']

/**
 * 发表评论或回复（**真的落库**）。
 *
 * 用法：
 *   const created = await createComment('blog', 12, '正文', null, token)
 *   const reply = await createComment('blog', 12, '回复正文', parentCommentId, token)
 *
 * 边界/注意：
 *   1. **`parent_id` 省略即顶层评论** —— 传 `null`/`undefined` 都行（后端按"有没有"判）。
 *      省略时不要传 `parent_id: null` 之外的占位值（`0` 会被当成"找 id=0 的父评论"）。
 *   2. `path` / `depth` **由服务端算，不接受传入**（算错一条整棵树的归属就乱）。
 *   3. 返回的是**服务端那一条**（带真实 id、时间、统计、`children: []`）——
 *      调用方应当用它**替换掉本地乐观插入的临时条目**，而不是自己拼一条。
 *
 * @param targetType 目标类型（`blog` / `forum_post` / …）
 * @param targetId 目标 ID
 * @param body 正文（**纯文本**，评论刻意不支持 Markdown）
 * @param parentId 父评论 id（顶层传 null）
 * @param token 会员令牌
 * @returns 服务端创建好的评论
 * @throws ApiError 未登录 / 父评论不属于该对象（422）/ 父评论不存在（404）
 *
 * @version 0.1.0
 * @since 2026-10-04
 */
export async function createComment(
  targetType: string,
  targetId: number,
  body: string,
  parentId: number | null,
  token: string,
): Promise<Comment> {
  const payload: Record<string, unknown> = {
    target_type: targetType,
    target_id: targetId,
    body,
  }

  // 只在真的有父评论时才带这个键（见边界第 1 条）
  if (parentId !== null) {
    payload.parent_id = parentId
  }

  const data = await apiRequest<{ comment: ApiComment }>('/api/v1/comments', {
    method: 'POST',
    token,
    body: payload,
  })

  return toComment(data.comment)
}

/**
 * 评论互动结果：后端返回的**权威**统计与我的状态。
 *
 * ⚠️ 与博客互动最大的不同：评论这条**返回 `stats` 与 `mine`**，
 *    所以前端**不要**用"手动 +1 / 失败回滚"那套 —— 直接用返回的数字覆盖本地更准，
 *    也不会在"连点两下"时和服务器算出的值打架。
 */
export interface CommentReactionState {
  stats: { like: number, dislike: number, favorite: number, reply: number }
  mine: { liked: boolean, disliked: boolean, favorited: boolean } | null
}

/** 后端返回的互动状态（snake 映射前的形状） */
interface ApiReactionState {
  stats: { like: number, dislike: number, favorite: number, reply: number }
  mine: Record<string, boolean> | null
}

/**
 * 给评论点赞 / 踩 / 收藏（或取消）—— **真的写库**。
 *
 * 用法：
 *   const state = await reactToComment(451, 'like', true, token)
 *   // 拿 state.stats / state.mine 直接覆盖本地那条评论
 *
 * 边界/注意：
 *   1. **两个动词、参数位置不同**（与博客互动同一套约定，后端就是这么定的）：
 *      `POST` 的 `type` 走 **body**，`DELETE` 的 `type` 走 **query**。
 *      写错不会报错，只会静默地发一次"没指定类型"的请求。
 *   2. **类型只有 like / dislike / favorite** —— 评论没有 `block`（见类型注释）。
 *      传 `block` 会被后端判为目标类型不允许。
 *   3. **给自己评论互动会被拒**（403 `BLOG_SELF_REACTION`）—— 调用方要能接住这个错。
 *
 * @param commentId 评论 id
 * @param kind 互动类型
 * @param on true = 加上，false = 取消
 * @param token 会员令牌
 * @returns 后端算好的统计与我的状态
 * @throws ApiError 未登录 / 给自己互动（403）
 *
 * @version 0.1.0
 * @since 2026-10-04
 */
export async function reactToComment(
  commentId: number,
  kind: CommentReaction,
  on: boolean,
  token: string,
): Promise<CommentReactionState> {
  const data = on
    ? await apiRequest<ApiReactionState>(`/api/v1/comments/${commentId}/reactions`, {
      method: 'POST',
      token,
      body: { type: kind },
    })
    : await apiRequest<ApiReactionState>(
      `/api/v1/comments/${commentId}/reactions?type=${encodeURIComponent(kind)}`,
      { method: 'DELETE', token },
    )

  return {
    stats: {
      like: data.stats?.like ?? 0,
      dislike: data.stats?.dislike ?? 0,
      favorite: data.stats?.favorite ?? 0,
      reply: data.stats?.reply ?? 0,
    },
    // `mine` 是**按目标类型动态生成**的键集合（评论是 liked/disliked/favorited）——
    // 未登录时为 null，这里保留 null 让调用方决定怎么显示
    mine: data.mine === null
      ? null
      : {
        liked: data.mine.liked ?? false,
        disliked: data.mine.disliked ?? false,
        favorited: data.mine.favorited ?? false,
      },
  }
}

/**
 * 删除自己的评论（**软删 + 清空正文**，子回复保留在树里显示成"该评论已删除"）。
 *
 * 边界/注意：
 *   能删的不只是作者 —— **目标对象的作者也能删**（比如博主删掉自己文章下的某条评论）。
 *   两种人之外一律 404（不是 403，故意不区分"不存在"与"你没权限"）。
 *
 * @param commentId 评论 id
 * @param token 会员令牌
 * @returns 无
 * @throws ApiError 未登录 / 没有权限（404）
 *
 * @version 0.1.0
 * @since 2026-10-04
 */
export async function deleteComment(commentId: number, token: string): Promise<void> {
  await apiRequest(`/api/v1/comments/${commentId}`, { method: 'DELETE', token })
}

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

function hash(str: string): number {
  let h = 2166136261

  for (let i = 0; i < str.length; i++) {
    h ^= str.charCodeAt(i)
    h = Math.imul(h, 16777619)
  }

  return h >>> 0
}

type Rnd = () => number

const pick = <T,>(rnd: Rnd, list: readonly T[]): T => list[Math.floor(rnd() * list.length)]!
const int = (rnd: Rnd, min: number, max: number) => min + Math.floor(rnd() * (max - min + 1))

// ---------------------------------------------------------------------------
// 素材
// ---------------------------------------------------------------------------
const COMMENTERS: Commenter[] = [
  { id: 7, name: '星河' },
  { id: 11, name: '灰度观察员' },
  { id: 15, name: '夜航' },
  { id: 18, name: '老K' },
  { id: 23, name: '点阵工' },
  { id: 31, name: 'Dora' },
  { id: 44, name: '半仓先生' },
  { id: 52, name: '不追高' },
  { id: 63, name: 'Aki' },
  { id: 77, name: '旧时钟' },
]

const BODIES = [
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
  '两个账户跑同一套信号，结果能差这么多？',
  '看完了，准备明天上测试账户试一下。',
  '这条我在官方仓库也看到过类似的 issue。',
  '链接挂了，能补一下吗',
]

const PAD6 = (n: number) => String(n).padStart(6, '0')

/**
 * 不同 target 的评论数量差很多，好把"长帖 / 冷帖"都试到。
 *
 * ⚠️ 用户明确要求：**至少 50 条**，而且要能看出"一个评论下面挂多个回复"。
 *    所以头几篇博客 / 头几个帖子给足量（50+），后面的零散几条 ——
 *    冷热对比也顺便试到了。
 */
function countOf(targetType: string, targetId: number): number {
  if (targetType === 'blog') {
    return targetId <= 6 ? 56 - targetId * 2 : (targetId % 5) + 2
  }

  // ⚠️ 论坛帖的 id 是**从 101 起**的（见 useForum 的 buildPosts），
  // 不能像博客那样从 1 开始算 —— 之前这里写的是 `targetId <= 4`，
  // 结果论坛帖永远走不到"给足量"那个分支，评论一直只有三五行。
  //
  // id 段对照（按 useForum 的版块顺序：公告 5 帖 → 求助 10 帖 → …）：
  //   101-105  公告版
  //   106-115  求助版 ← 《离线激活码换机器要走什么流程》是这版第 1 帖 = **106**
  if (targetId === 106) return 100

  if (targetId > 106 && targetId <= 110) return 80 - (targetId - 106) * 8

  if (targetId <= 105) return 40 - (targetId - 101) * 4

  return (targetId % 12) + 3
}

/**
 * 造一棵评论树。
 *
 * 直接评论的与回复的混在一起（用户明确要求"既有直接回复的、也有回复评论的"）；
 * 回复偏向从**最近几条**里挑爹，这样自然串成一串一串的对话，
 * 而不是均匀撒开 —— Reddit 那种长链就是这么来的。
 */
function build(targetType: string, targetId: number): Comment[] {
  const rnd = seeded(hash(`${targetType}:${targetId}`))
  const total = countOf(targetType, targetId)
  const roots: Comment[] = []
  const flat: Comment[] = []
  let nextId = targetId * 1000

  for (let i = 0; i < total; i++) {
    const id = ++nextId

    let parent: Comment | null = null

    // 约 6 成挂到已有评论下（= 回复评论），其余是直接评论（顶层）。
    // 用户要的就是这两种混在一起。
    if (i >= 2 && rnd() < 0.62) {
      // 只在 6 层以内挑爹；再深前端就折叠了
      const pool = flat.filter((c) => c.depth < 6)

      if (pool.length) {
        // **刻意偏向"已经被回复过"的父评论** —— 这样自然会形成
        // "一个评论下面挂好几个回复"的小簇，而不是每条父都只分到一个孩子
        const hot = pool.filter((c) => c.stats.reply > 0)
        const src = hot.length && rnd() < 0.55 ? hot : pool.slice(-10)
        parent = src[Math.floor(rnd() * src.length)]!
      }
    }

    const comment: Comment = {
      id,
      parentId: parent ? parent.id : null,
      depth: parent ? parent.depth + 1 : 1,
      path: '',
      user: pick(rnd, COMMENTERS),
      body: pick(rnd, BODIES),
      stats: {
        like: int(rnd, 0, 58),
        dislike: int(rnd, 0, 7),
        favorite: int(rnd, 0, 16),
        reply: 0,
      },
      createdAt: new Date(Date.UTC(2026, 9, 4) - int(rnd, 0, 26) * 3_600_000)
        .toISOString()
        .replace('.000Z', '+00:00'),
      children: [],
      mineState: {
        liked: rnd() < 0.2,
        disliked: rnd() < 0.06,
        favorited: rnd() < 0.08,
      },
    }

    comment.path = parent ? `${parent.path}${PAD6(id)}/` : `${PAD6(id)}/`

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

// ---------------------------------------------------------------------------
// 缓存：同一个 target 只算一次（结果确定，所以缓存是安全的）
// ---------------------------------------------------------------------------
const cache = new Map<string, Comment[]>()

/** ← GET /api/v1/comments?target_type=…&target_id=… */
export function fetchComments(targetType: string, targetId: number): Comment[] {
  const key = `${targetType}:${targetId}`

  if (!cache.has(key)) cache.set(key, build(targetType, targetId))

  return cache.get(key)!
}

/** 整棵树有多少条（列表页显示"N 条评论"用） */
export function countComments(targetType: string, targetId: number): number {
  let n = 0
  const walk = (list: Comment[]) => list.forEach((c) => (n += 1, walk(c.children)))
  walk(fetchComments(targetType, targetId))

  return n
}

/**
 * 当前登录会员 id —— 用来判"这条评论是不是我发的"（决定要不要显示"删除"）。
 *
 * ⚠️ 这里原来**写死返回 2** —— 也就是说任何人打开页面，
 *    都会看到"2 号发的评论"带着"我"的标记与删除按钮。现在接真实账号：
 *      · 已登录 → 真实会员 id；
 *      · 未登录 → **0**（`users.id` 从 1 开始，所以 0 永远不会撞上任何人，
 *        也就不会出现"未登录却看到别人的评论带我的标记"）。
 *
 * ⚠️ **值会变**：会话恢复是异步的（要读 localStorage），这个函数在
 *    首屏渲染时很可能还是 0。所以**不要在 setup 顶层算一次就存起来** ——
 *    要么在模板里直接调（每次渲染都取最新值），要么用 computed/watch 跟着它走。
 *    `CommentThread.vue` 里模板是直接调用的，所以是安全的。
 *
 * @returns 会员 id（未登录为 0）
 *
 * @version 0.2.0
 * @since 2026-10-04
 */
export function currentMemberId(): number {
  const { user } = useAccount()

  /*
   * ⚠️ **必须全程防御式取值，不能写 `user.value.id`** ——
   *    实测过：服务端渲染时 `user.value` 是 `undefined`（不是"id 为空"，是**整个对象没有**），
   *    直接点 `.id` 会把整页打成 500：
   *      `Cannot read properties of undefined (reading 'id')`
   *      at currentMemberId (useComments.ts)
   *      at CommentThread.vue（模板里每个根评论都会调一次）
   *    所以这里从 `user` 到 `.value` 到 `.id` 逐层兜底 ——
   *    这个函数只用来判"这条是不是我发的"，
   *    **认不出就返回 0**（0 不会撞上任何真实用户），不该让它有能力弄崩页面。
   */
  const current = (user as { value?: { id?: number | null } | null } | undefined)?.value

  return current?.id ?? 0
}
