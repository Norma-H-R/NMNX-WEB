/**
 * 产品数据层 —— **从 core API 取真数据**（模块 14 Product）
 *
 * 本文件原来是"本地假数据 + `seeded()` 造数"（文件头自己写着"当前是假数据"）。
 * 现在**不造任何数据**：全部来自 `/api/v1/public/products`。
 *
 * 两层设计（其余模块照这个改）：
 *   1. **对外类型不变**（`Product` 仍是前端的 camelCase：`updatedAt`），
 *      所以在**数据层内部做字段映射**（后端的 snake_case → 前端 camelCase）——
 *      好处是**页面的模板一行都不用改**，改动面最小、最不容易撞坏别人的文件；
 *   2. **正文用后端渲染好的 `body_html`**，前端**不再** `marked.parse()`：
 *      - 安全：服务端渲染时已做 XSS 过滤（`Support\Markdown`，`html_input=strip`），
 *        前端自己解析等于把过滤绕过去（`security.md` 里评论那处就是这么中招的）；
 *      - 正确：两端渲染同一份源，不会出现"服务端和客户端渲染结果不一致"导致的水合失败。
 *
 * @version 0.2.0
 * @since 2026-10-04
 */

import { apiRequest } from './useApi'

/** 一个产品（**对外形状与改前完全一致** —— 页面不用改模板） */
export interface Product {
  id: number
  slug: string
  name: string
  /** 详情页顶部动效"下面是版本号"用的就是它 */
  version: string
  tagline: string
  status: 'stable' | 'beta' | 'planned'
  tags: string[]
  /** 主题色相 —— 多层错开动效的基色 */
  hue: number
  updatedAt: string
  /** 服务端渲染好的正文 HTML（**只有详情接口带**） */
  bodyHtml: string
  /** Markdown 源（只有详情接口带；后台编辑回填要用它，前台展示不用） */
  bodyMd: string
}

/** 后端返回的原始结构（snake_case） */
interface ApiProduct {
  id: number
  slug: string
  name: string
  version: string
  tagline: string
  status: Product['status']
  status_label: string
  tags: string[]
  hue: number
  updated_at: string
  body_html?: string
  body_md?: string
}

/**
 * 后端结构 → 前端结构（**字段映射只在这一处**）。
 *
 * 为什么要映射而不是让页面直接用 snake_case：
 *   页面的模板已经在用 `p.updatedAt`；改模板要动别人的文件，改映射只动这一个文件。
 *   **改数据层比改别人写好的模板安全。**
 *
 * @param item 后端返回的产品
 * @returns 前端使用的产品结构
 */
function toProduct(item: ApiProduct): Product {
  return {
    id: item.id,
    slug: item.slug,
    name: item.name,
    version: item.version,
    tagline: item.tagline,
    status: item.status,
    tags: item.tags ?? [],
    hue: item.hue ?? 200,
    updatedAt: (item.updated_at ?? '').slice(0, 10),
    bodyHtml: item.body_html ?? '',
    bodyMd: item.body_md ?? '',
  }
}

/**
 * 产品列表（**不分页**）。
 *
 * 边界/注意：
 *   官网的产品是**精选展示**，量级几十个以内，后端也不分页（见 `02-content.md` 的姊妹决策）。
 *   所以这里直接返回数组，调用方不需要关心 `total`。
 *
 * @returns 产品数组（按后端给的顺序）
 * @throws ApiError 后端不可用或返回非 2xx
 */
export async function fetchProducts(): Promise<Product[]> {
  const data = await apiRequest<{ items: ApiProduct[] }>('/api/v1/public/products')

  return (data.items ?? []).map(toProduct)
}

/**
 * 单个产品（带正文）。
 *
 * @param slug 产品标识
 * @returns 产品（含 `bodyHtml`）
 * @throws ApiError 不存在 / 后端不可用
 */
export async function fetchProduct(slug: string): Promise<Product> {
  const data = await apiRequest<{ product: ApiProduct }>(
    `/api/v1/public/products/${encodeURIComponent(slug)}`,
  )

  return toProduct(data.product)
}

/**
 * 产品阶段的中文名。
 *
 * 边界/注意：
 *   后端**已经给了** `status_label`（中文），但页面现在传的是 `status` 短键，
 *   所以这里保留一份映射 —— 两边文案要一致，改的时候别只改一处。
 *
 * @param status 阶段短键（stable / beta / planned）
 * @returns 中文名（认不出就原样返回）
 */
export function statusText(status: string): string {
  const map: Record<string, string> = {
    stable: '稳定版',
    beta: '测试版',
    planned: '规划中',
  }

  return map[status] ?? status
}
