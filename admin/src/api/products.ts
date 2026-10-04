/**
 * 产品管理 —— **从 core（PHP）读回来**，不再是本地假数据
 *
 * 对应接口（模块 14 R16）：
 *   GET    /api/v1/admin/products           列表（分页、按关键词/阶段筛）
 *   GET    /api/v1/admin/products/{id}      单个（编辑回显，带 body_md）
 *   POST   /api/v1/admin/products           新增
 *   PUT    /api/v1/admin/products/{id}      修改
 *   DELETE /api/v1/admin/products/{id}      删除（**物理删，不可恢复**）
 *
 * ⚠️ 产品是**官方内容**，所以后台是完整 CRUD（不同于博客/论坛后台的"只审核"）。
 *   权限上 `product.*` 基线里**只有超管有**（见 core/docs/permissions.md 第 308-313 行），
 *   前端按 `hasPermission(...)` 控显隐只是不让用户白点，真正的拦截在后端。
 *
 * ⚠️ **删除是真删**：产品表没有 `deleted_at`，删完不可恢复。调用方必须二次确认。
 *
 * @version 0.1.0
 * @since 2026-10-04
 */

import { apiRequest, apiRequestWithMeta } from './client'

/** 产品阶段（**不是**发布状态） */
export type ProductStatus = 'stable' | 'beta' | 'planned'

/** 一个产品（与 core 的 `ProductService::toPayload` 逐字对齐） */
export interface ProductItem {
  id: number
  slug: string
  name: string
  version: string
  tagline: string
  status: ProductStatus
  /** 后端给的中文（前端也可以自己映射，这里直接用） */
  status_label: string
  tags: string[]
  /** 主题色相 0-360，详情页动效基色 */
  hue: number
  sort: number
  updated_at: string | null
  /** 只有详情接口带 */
  body_html?: string
  /** 只有后台详情带 —— 编辑表单要用它填回编辑器 */
  body_md?: string
}

export interface ProductListResult {
  items: ProductItem[]
  page: number
  perPage: number
  total: number
}

export interface ProductQuery {
  keyword?: string
  status?: ProductStatus | ''
  page?: number
}

/** 新增 / 修改时提交的字段（都可选：编辑是部分更新） */
export interface ProductDraft {
  name?: string
  version?: string
  tagline?: string
  status?: ProductStatus
  tags?: string[]
  body_md?: string
  hue?: number
  sort?: number
}

/**
 * 产品列表。
 *
 * 边界/注意：
 *   用 `apiRequestWithMeta` —— 分页信息在响应的 `meta` 里，`apiRequest` 拿不到 total。
 */
export async function fetchProducts(query: ProductQuery = {}): Promise<ProductListResult> {
  const search = new URLSearchParams()

  if (query.keyword?.trim()) search.set('keyword', query.keyword.trim())
  if (query.status) search.set('status', query.status)
  if (query.page && query.page > 1) search.set('page', String(query.page))

  const qs = search.toString()
  const { data, meta } = await apiRequestWithMeta<{ items: ProductItem[] }>(
    `/api/v1/admin/products${qs ? `?${qs}` : ''}`,
  )

  return {
    items: data.items ?? [],
    page: Number(meta.page ?? 1),
    perPage: Number(meta.per_page ?? 20),
    total: Number(meta.total ?? 0),
  }
}

/**
 * 取单个产品（编辑回显用）。
 *
 * 边界/注意：
 *   这个接口**带 `body_md`**（Markdown 源）。编辑表单必须用它回填 ——
 *   拿 `body_html` 回填的话，用户一保存就把 Markdown 结构弄丢了
 *   （把渲染后的 HTML 当源用，再渲染一次会出各种转义问题）。
 */
export async function fetchProduct(id: number): Promise<ProductItem> {
  const data = await apiRequest<{ product: ProductItem }>(`/api/v1/admin/products/${id}`)

  return data.product
}

/** 新增产品 */
export async function createProduct(draft: ProductDraft): Promise<ProductItem> {
  const data = await apiRequest<{ product: ProductItem }>('/api/v1/admin/products', {
    method: 'POST',
    body: draft,
  })

  return data.product
}

/** 修改产品（只提交改动过的字段） */
export async function updateProduct(id: number, draft: ProductDraft): Promise<ProductItem> {
  const data = await apiRequest<{ product: ProductItem }>(`/api/v1/admin/products/${id}`, {
    method: 'PUT',
    body: draft,
  })

  return data.product
}

/**
 * 删除产品。
 *
 * ⚠️ **物理删除，不可恢复**（产品表没有 `deleted_at`）。调用方必须先二次确认。
 */
export async function deleteProduct(id: number): Promise<void> {
  await apiRequest(`/api/v1/admin/products/${id}`, { method: 'DELETE' })
}
