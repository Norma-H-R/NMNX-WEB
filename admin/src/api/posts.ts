/**
 * 官方文章与公告 —— Content 模块（模块 02 R10 / R18）
 *
 * ⚠️ 这个模块有**两处与博客/产品不同**，很容易踩：
 *   1. **分页信息在 `data` 里**（`{ total, page, per_page, items }`），不在 `meta` 里 ——
 *      所以用 `apiRequest`，**不要**用 `apiRequestWithMeta`（那样拿回来的 meta 是空的）。
 *   2. **更新用 `PATCH`**，不是 `PUT`。
 *
 * 文章与公告**是同一个模块**：`category` 区分用途（公告用 `notice`）。
 * 后端已经把"官方内容"这件事收拢到 Content —— 见 core/docs/modules/02-content.md。
 *
 * @version 0.1.0
 * @since 2026-10-04
 */

import { apiRequest } from './client'

/** 文章状态 */
export type PostStatus = 'draft' | 'published' | 'hidden'

/** 一篇文章（与 core 的 `AdminPostController::present()` 逐字对齐） */
export interface PostItem {
  id: number
  slug: string
  title: string
  excerpt: string
  /** 用途分类（公告用 `notice`）。后端是自由字符串，不限定枚举 */
  category: string
  tags: string[]
  status: PostStatus
  is_pinned: boolean
  view_count: number
  author: { id: number, name: string } | null
  published_at: string | null
  updated_at: string | null
  /** 只有单个接口带 */
  body_html?: string
  /** 只有单个接口带 —— 编辑表单要用它回填编辑器 */
  body_md?: string
}

export interface PostListResult {
  items: PostItem[]
  total: number
  page: number
  perPage: number
}

export interface PostQuery {
  status?: PostStatus | ''
  /** 用途分类（公告页传 `notice`） */
  category?: string
  keyword?: string
  page?: number
}

/** 新建 / 修改时提交的字段 */
export interface PostDraft {
  title?: string
  slug?: string
  excerpt?: string
  body_md?: string
  category?: string
  tags?: string[]
  status?: PostStatus
}

/**
 * 列表。
 *
 * 边界/注意：
 *   分页在 `data` 里（见文件头说明）。`q` 是后端的搜索参数名 ——
 *   不是 `keyword`，别传错（传错了不会报错，只是静默不生效）。
 */
export async function fetchPosts(query: PostQuery = {}): Promise<PostListResult> {
  const search = new URLSearchParams()

  if (query.status) search.set('status', query.status)
  if (query.category?.trim()) search.set('category', query.category.trim())
  if (query.keyword?.trim()) search.set('q', query.keyword.trim())
  if (query.page && query.page > 1) search.set('page', String(query.page))

  const qs = search.toString()
  const data = await apiRequest<{ items: PostItem[], total: number, page: number, per_page: number }>(
    `/api/v1/admin/posts${qs ? `?${qs}` : ''}`,
  )

  return {
    items: data.items ?? [],
    total: Number(data.total ?? 0),
    page: Number(data.page ?? 1),
    perPage: Number(data.per_page ?? 20),
  }
}

/**
 * 取单篇（编辑回显 / 查看详情）。
 *
 * 边界/注意：
 *   **必须用这个接口拿 `body_md`** —— 列表接口不带正文。
 *   拿不到正文就打开编辑器，用户一保存就把文章内容清空。
 *
 * ⚠️ 这条路由是**补上去的**（后端原先只有 index/store/patch/publish/delete）。
 */
export async function fetchPost(id: number): Promise<PostItem> {
  const data = await apiRequest<{ post: PostItem }>(`/api/v1/admin/posts/${id}`)

  return data.post
}

/** 新建 */
export async function createPost(draft: PostDraft): Promise<PostItem> {
  const data = await apiRequest<{ post: PostItem }>('/api/v1/admin/posts', {
    method: 'POST',
    body: draft,
  })

  return data.post
}

/**
 * 修改。
 *
 * ⚠️ 是 **PATCH** 不是 PUT —— 后端路由注册的就是 patch。
 * 用错动词会得到 405，而错误信息不会告诉你"应该用 PATCH"。
 *
 * 边界/注意：
 *   `status` 也在可提交字段里，所以"发布 / 转草稿"直接走这里即可，
 *   不必单独调 `/publish` 那条路由（那条的入参形状不同，用统一入口更省事）。
 */
export async function updatePost(id: number, draft: PostDraft): Promise<PostItem> {
  const data = await apiRequest<{ post: PostItem }>(`/api/v1/admin/posts/${id}`, {
    method: 'PATCH',
    body: draft,
  })

  return data.post
}

/**
 * 发布 / 撤稿（转草稿 / 下架）。
 *
 * ⚠️ **为什么必须走这个接口，而不能用 `updatePost` 带 `status`**：
 *   两条路由的权限点**不同** ——
 *     `PATCH /posts/{id}`            → `article.edit`
 *     `POST  /posts/{id}/publish`    → `article.publish`（**基线里只有 owner 有**）
 *   如果前端用 update 改 status，就等于让只有 `article.edit` 的人
 *   **绕过了发布权限**。所以"改内容"与"改可见性"在前端也要分成两个独立动作。
 *
 * 边界/注意：
 *   转回 `published` 时后端只在 `published_at` 为空时才写当前时间 ——
 *   "下架再上线"不会把首发时间冲掉。
 */
export async function publishPost(id: number, status: PostStatus): Promise<PostItem> {
  const data = await apiRequest<{ post: PostItem }>(`/api/v1/admin/posts/${id}/publish`, {
    method: 'POST',
    body: { status },
  })

  return data.post
}

/**
 * 删除。
 *
 * ⚠️ 权限点 `article.delete` 在角色基线里**只有超管有**（见 core/docs/permissions.md）。
 *   所以这个按钮对普通管理员是不显示的 —— 后端也会拦。
 */
export async function deletePost(id: number): Promise<void> {
  await apiRequest(`/api/v1/admin/posts/${id}`, { method: 'DELETE' })
}
