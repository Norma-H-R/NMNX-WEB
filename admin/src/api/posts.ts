/**
 * 官方文章与公告 —— Content 模块（模块 02 R10 / R18）
 *
 * ⚠️ 这个模块有几处**与博客/产品不同**，很容易踩：
 *   1. **分页信息在 `data` 里**（`{ total, page, per_page, items }`），不在 `meta` 里 ——
 *      所以用 `apiRequest`，**不要**用 `apiRequestWithMeta`（那样拿回来的 meta 是空的）。
 *   2. **更新用 `PATCH`**，不是 `PUT`。
 *   3. **正文是 HTML**（2026-10-04 结构变更）：字段名是 `body_html`，**没有 `body_md`**。
 *      它由富文本编辑器（TipTap）产出、**服务端 `Support\Html` 消毒后**落库。
 *      前端**不要**自己过滤，也不要自己拼 HTML 之外的东西。
 *   4. **分类与标签是全局字典的 id 数组**（`category_ids` / `tag_ids`），
 *      不再是 `category` 字符串 + `tags` 字符串数组。字典见 `api/taxonomy.ts`。
 *
 * 文章与公告**是同一个模块**：靠"挂在 `公告` 这个全局分类下"区分用途。
 * 后端已经把"官方内容"这件事收拢到 Content —— 见 core/docs/modules/02-content.md。
 *
 * @version 0.2.0
 * @since 2026-10-04
 */

import { apiRequest } from './client'
import type { TaxonomyCategory, TaxonomyTag } from './taxonomy'

/** 文章状态 */
export type PostStatus = 'draft' | 'published' | 'hidden'

/** 一篇文章（与 core 的 `AdminPostController::present()` 逐字对齐） */
export interface PostItem {
  id: number
  slug: string
  title: string
  excerpt: string
  /** 全局分类（一个内容可以挂多个） */
  categories: TaxonomyCategory[]
  /** 全局标签 */
  tags: TaxonomyTag[]
  status: PostStatus
  is_pinned: boolean
  view_count: number
  author: { id: number, name: string } | null
  published_at: string | null
  updated_at: string | null
  /** **只有单个接口带**（列表刻意不带正文，省流量） */
  body_html?: string
}

export interface PostListResult {
  items: PostItem[]
  total: number
  page: number
  perPage: number
}

export interface PostQuery {
  status?: PostStatus | ''
  /** 分类 **slug**（不是 id）—— 公告页传 `notice` */
  category?: string
  /** 标签 slug */
  tag?: string
  keyword?: string
  page?: number
}

/** 新建 / 修改时提交的字段 */
export interface PostDraft {
  title?: string
  slug?: string
  excerpt?: string
  /**
   * 正文 HTML（编辑器直接产出）。
   *
   * ⚠️ **改标题时不要顺手把它带上**：带上就等于用当前编辑器内容覆盖正文。
   *   本模块的编辑页是"整篇提交"，不存在这个问题；但别在别处养成习惯。
   */
  body_html?: string
  /**
   * 分类 id 数组（**整组替换**语义）。
   *
   * ⚠️ **不传 = 不改；传空数组 = 清空**。后端是按"键是否存在"判的，
   *   编辑标题的请求里漏了它，分类会原样保留；而如果传了 `[]`，文章的分类就没了。
   */
  category_ids?: number[]
  /** 标签 id 数组。语义同 `category_ids` */
  tag_ids?: number[]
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
  if (query.tag?.trim()) search.set('tag', query.tag.trim())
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
 *   **必须用这个接口拿 `body_html`** —— 列表接口不带正文。
 *   拿不到正文就打开编辑器，用户一保存就把文章内容清空。
 *
 *   ⚠️ 回填用的是**库里那份已经消毒过的 HTML**，编辑器直接吃它。
 *      不要再在前端洗一遍：洗两次不会更安全，只会让"看到的"和"存的"出现细微差异。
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
