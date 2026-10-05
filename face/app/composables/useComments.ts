/**
 * 评论数据层（**全部是真接口**）。
 *
 * ⚠️ 它是独立系统，不是博客的一部分（见 core/docs/modules/10-blog.md 决策 9）。
 *    博客、论坛、官方文章，全都走这里同一个入口 —— 区别只在 `targetType`：
 *
 *      'blog'        博客
 *      'forum_post'  论坛帖
 *      'post'        官方文章   ⚠️ 后端白名单还没放开，见
 *                              `admin/BACKEND-TODO-comment-post.md`
 *
 * 接口：`GET /api/v1/comments?target_type=…&target_id=…`
 *
 * ⚠️ **本文件原来的本地假数据（`seeded` / `hash` / `build` / 素材池 /
 *    `fetchComments` / `countComments`）已经删掉了**（2026-10-05）：
 *    评论区早就切到真接口，那套假数据只剩两个死代码在引用
 *    （`useBlog` / `useForum` 的本地生成器），一并清掉了。
 *
 *    "列表页显示多少条评论"现在走 `useCommentCount`（它读的是**同一个接口**，
 *    所以数字与评论树永远一致 —— 这是它存在的原因，见那个文件的说明）。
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
