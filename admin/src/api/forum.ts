/**
 * 论坛管理 —— **从 core（PHP）读回来**
 *
 * 对应接口（模块 11 R13 / R19）：
 *   GET    /api/v1/admin/forum/posts            列表（跨版块，含已下架）
 *   GET    /api/v1/admin/forum/posts/{id}       单个（编辑回显，带 body_md）
 *   POST   /api/v1/admin/forum/posts/{id}/pin   置顶 / 取消置顶
 *   DELETE /api/v1/admin/forum/posts/{id}       删除（软删）
 *   GET    /api/v1/public/forum/boards          版块（筛选下拉用）
 *
 * ⚠️ **没有"下架"接口**（刻意的，不是漏了）：`forum_posts.status` 有这个字段，
 *   但权限目录里没有对应的 key。拿 `forum.post.edit` 顶替会 403（那个基线只有 owner 有）。
 *   详见 core/docs/modules/11-forum.md。
 *
 * ⚠️ 权限：列表要 `forum.read`；置顶要 `forum.post.pin`（**版主也有**）；
 *   删除要 `forum.post.delete`（owner / admin / moderator）。
 *
 * @version 0.1.0
 * @since 2026-10-04
 */

import { apiRequest, apiRequestWithMeta } from './client'

/** 版块 */
export interface ForumBoardItem {
  id: number
  slug: string
  name: string
  description: string
  /** 主题色相 0-360 */
  hue: number
  post_count: number
  reply_count: number
  last_reply_at: string | null
}

/** 论坛帖子（与 core 的 `ForumService::toPayload` 逐字对齐） */
export interface ForumItem {
  id: number
  slug: string
  title: string
  excerpt: string
  board: { slug: string, name: string, hue: number } | null
  author: {
    id: number
    public_id: string | null
    name: string
    /** 头像属 Profile 模块，本期恒为 null */
    avatar: null
  } | null
  tags: string[]
  /** 置顶。列表排序规则：置顶在前、其余按最后回复倒序 */
  is_pinned: boolean
  status: 'normal' | 'hidden'
  stats: { view: number, like: number, comment: number }
  created_at: string | null
  last_reply_at: string | null
  /** 只有详情接口带 */
  body_html?: string
  /** 只有后台详情带 —— 编辑表单要用它回填编辑器 */
  body_md?: string
}

export interface ForumListResult {
  items: ForumItem[]
  page: number
  perPage: number
  total: number
}

export interface ForumQuery {
  board?: string
  keyword?: string
  page?: number
}

/**
 * 拉版块（筛选下拉用）。
 *
 * 边界/注意：
 *   版块是固定 5 个（策略讨论/使用求助/经验分享/公告与更新/灌水区），
 *   量级极小，**一次拉完**即可，不需要分页。
 */
export async function fetchForumBoards(): Promise<ForumBoardItem[]> {
  const data = await apiRequest<{ items: ForumBoardItem[] }>('/api/v1/public/forum/boards')

  return data.items ?? []
}

/**
 * 拉帖子列表（后台，跨版块、含已下架）。
 *
 * 边界/注意：
 *   用 `apiRequestWithMeta` 拿分页信息（在响应的 `meta` 里）。
 */
export async function fetchForumPosts(query: ForumQuery = {}): Promise<ForumListResult> {
  const search = new URLSearchParams()

  if (query.board) search.set('board', query.board)
  if (query.keyword?.trim()) search.set('keyword', query.keyword.trim())
  if (query.page && query.page > 1) search.set('page', String(query.page))

  const qs = search.toString()
  const { data, meta } = await apiRequestWithMeta<{ items: ForumItem[] }>(
    `/api/v1/admin/forum/posts${qs ? `?${qs}` : ''}`,
  )

  return {
    items: data.items ?? [],
    page: Number(meta.page ?? 1),
    perPage: Number(meta.per_page ?? 20),
    total: Number(meta.total ?? 0),
  }
}

/**
 * 取单个帖子（查看详情 / 编辑回显）。
 *
 * 边界/注意：
 *   这个接口**带 `body_md`**（Markdown 源）。编辑表单必须用它回填 ——
 *   拿 `body_html` 回填的话，用户一保存就把 Markdown 结构弄丢了。
 *
 * ⚠️ 参数是**自增 id**（路由模型绑定），不是 slug。
 */
export async function fetchForumPost(id: number): Promise<ForumItem> {
  const data = await apiRequest<{ post: ForumItem }>(`/api/v1/admin/forum/posts/${id}`)

  return data.post
}

/**
 * 置顶 / 取消置顶。
 *
 * 边界/注意：
 *   这是**版主日常操作**，权限比删除低（`forum.post.pin` 版主也有）。
 */
export async function pinForumPost(id: number, pinned: boolean): Promise<ForumItem> {
  const data = await apiRequest<{ post: ForumItem }>(`/api/v1/admin/forum/posts/${id}/pin`, {
    method: 'POST',
    body: { pinned },
  })

  return data.post
}

/**
 * 删除帖子（软删）。
 *
 * 边界/注意：
 *   是**软删**（表上有 `deleted_at`）：评论与互动都指着它，物理删会留下孤儿记录。
 *   所以文案上不要说"彻底删除"，说"删除"就好 —— 与产品的"真删"不同。
 */
export async function deleteForumPost(id: number): Promise<void> {
  await apiRequest(`/api/v1/admin/forum/posts/${id}`, { method: 'DELETE' })
}
