/**
 * 全局分类与标签 —— Support 模块（横切能力，文章 / 博客 / 论坛共用）
 *
 * ⚠️ 这套字典**只有一份**：文章、博客、论坛都在用它。
 *   所以前端也**只该有这一个客户端** —— 各页面自己再抄一份必然和后端漂移
 *   （改了分类却漏了博客那边的下拉框，用户就会拿到一个"选不中的分类"）。
 *
 * 端点与权限（见 core/routes/api.php）：
 *   GET    /api/v1/admin/taxonomy/categories        读（含私有）
 *   POST   /api/v1/admin/taxonomy/categories        建
 *   PATCH  /api/v1/admin/taxonomy/categories/{id}   改
 *   DELETE /api/v1/admin/taxonomy/categories/{id}   删（**被内容引用时后端会拒**）
 *   GET|POST|PATCH|DELETE .../taxonomy/tags         标签同理
 *   统一权限点：`article.category`
 *
 * ⚠️ 后台列表**带 `is_private`**（公开列表不带）—— 后台要能看见并编辑它。
 *   私有 = "只有官方能挂到内容上"，会员侧既看不到也挂不上。
 *   这不是显示开关，是**权限边界**，真正的拦截在 `TaxonomyService::sync*()`。
 *
 * @version 0.1.0
 * @since 2026-10-04
 */

import { apiRequest } from './client'

/** 一个全局分类 */
export interface TaxonomyCategory {
  id: number
  slug: string
  name: string
  description: string
  /** 主题色相 0-360（官网按它上色） */
  hue: number
  sort: number
  /** 只有后台列表带这个字段 */
  is_private?: boolean
}

/** 一个全局标签 */
export interface TaxonomyTag {
  id: number
  slug: string
  name: string
  /** 被多少条内容用了（冗余计数，后端维护；后台列表拿它排序看热门） */
  use_count: number
  sort: number
  is_private?: boolean
}

/** 新建 / 修改分类时提交的字段。`slug` 留空由后端从名字生成 */
export interface CategoryDraft {
  name?: string
  slug?: string | null
  description?: string
  hue?: number
  is_private?: boolean
  sort?: number
}

/** 新建 / 修改标签时提交的字段 */
export interface TagDraft {
  name?: string
  slug?: string | null
  is_private?: boolean
  sort?: number
}

// ───────────────────────────── 分类 ─────────────────────────────

/** 分类列表（含私有）。**不分页** —— 全站分类撑死几十个 */
export async function fetchCategories(): Promise<TaxonomyCategory[]> {
  const data = await apiRequest<{ items: TaxonomyCategory[] }>('/api/v1/admin/taxonomy/categories')

  return data.items ?? []
}

/** 新建分类 */
export async function createCategory(draft: CategoryDraft): Promise<TaxonomyCategory> {
  const data = await apiRequest<{ category: TaxonomyCategory }>('/api/v1/admin/taxonomy/categories', {
    method: 'POST',
    body: draft,
  })

  return data.category
}

/** 修改分类（部分更新：只提交要改的字段） */
export async function updateCategory(id: number, draft: CategoryDraft): Promise<TaxonomyCategory> {
  const data = await apiRequest<{ category: TaxonomyCategory }>(
    `/api/v1/admin/taxonomy/categories/${id}`,
    { method: 'PATCH', body: draft },
  )

  return data.category
}

/**
 * 删除分类。
 *
 * ⚠️ **还被内容引用时后端会返回 422**（`SYS_VALIDATION`，文案"该分类还有内容在用"）。
 *   那是刻意的：直接删会让那些内容悄悄少一个分类，编辑者根本不知道。
 *   调用方应当把这条 message 原样显示出来 —— 它已经说清了原因。
 */
export async function deleteCategory(id: number): Promise<void> {
  await apiRequest(`/api/v1/admin/taxonomy/categories/${id}`, { method: 'DELETE' })
}

// ───────────────────────────── 标签 ─────────────────────────────

/** 标签列表（含私有）。默认按用量倒序（常用的排前面） */
export async function fetchTags(): Promise<TaxonomyTag[]> {
  const data = await apiRequest<{ items: TaxonomyTag[] }>('/api/v1/admin/taxonomy/tags')

  return data.items ?? []
}

/** 新建标签 */
export async function createTag(draft: TagDraft): Promise<TaxonomyTag> {
  const data = await apiRequest<{ tag: TaxonomyTag }>('/api/v1/admin/taxonomy/tags', {
    method: 'POST',
    body: draft,
  })

  return data.tag
}

/** 修改标签（部分更新） */
export async function updateTag(id: number, draft: TagDraft): Promise<TaxonomyTag> {
  const data = await apiRequest<{ tag: TaxonomyTag }>(`/api/v1/admin/taxonomy/tags/${id}`, {
    method: 'PATCH',
    body: draft,
  })

  return data.tag
}

/**
 * 删除标签。
 *
 * ⚠️ 与分类**不同**：标签**允许**在被引用时删除（轻量、数量多，
 *   要求"先清干净引用"在实际使用中做不到）。关联行随外键级联删除。
 *   要"保留标签但不再让人选"，用 `is_private` 或排序，别删。
 */
export async function deleteTag(id: number): Promise<void> {
  await apiRequest(`/api/v1/admin/taxonomy/tags/${id}`, { method: 'DELETE' })
}
