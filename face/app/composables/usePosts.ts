/**
 * 文章数据层 —— **从 core API 取真数据**（模块 02 Content）
 *
 * 与 `useBlog.ts` / `useForum.ts` / `useProduct.ts` 的区别，也是本文件的意义：
 *   那几个还写着「**当前是假数据**」（本地 `seeded()` 造数），
 *   而**这里不造任何数据** —— 页面拿到的每一个字都来自数据库。
 *   这是"从数据库向外调"的参照实现：其余三个模块照这个改即可。
 *
 * 三条约定（照抄即可，别改）：
 *   1. **只出已发布** —— 后端已经做了（草稿与已下架返回 404），前端不要再自己判一遍；
 *   2. **正文吃 `body_html`，绝不自己解析** ——
 *      服务端落库前已经过白名单消毒（`Support\Html`）。
 *      前端自己 `innerHTML = …` 之外的处理（比如再渲染一遍 Markdown）等于绕开过滤。
 *   3. **分类与标签是对象数组**（2026-10-04 结构变更）：
 *      从"字符串短键"变成了 `{ id, slug, name, hue }` —— **显示名直接用 `name`**，
 *      前端不再维护"短键 → 中文名"的映射表（那种表必然和后端漂移）。
 *      `hue` 也一起给，官网可以按分类上色（那是"高科技感"的一部分）。
 *
 * @version 0.2.0
 * @since 2026-10-04
 */

import { apiRequest } from './useApi'

/** 内容上挂的一个分类（全局字典项，文章/博客/论坛共用同一份） */
export interface PostCategory {
  id: number
  slug: string
  name: string
  description: string
  /** 主题色相 0-360 */
  hue: number
  sort: number
}

/** 内容上挂的一个标签 */
export interface PostTag {
  id: number
  slug: string
  name: string
  use_count: number
  sort: number
}

/** 一篇文章（**与 core 的 `PublicPostController::present()` 逐字对齐**） */
export interface Post {
  slug: string
  title: string
  excerpt: string
  /** 挂在这篇文章上的全局分类（可能多个） */
  categories: PostCategory[]
  /** 挂在这篇文章上的全局标签（**私有的不会出现在这里**，后端已过滤） */
  tags: PostTag[]
  author: { name: string } | null
  is_pinned: boolean
  view_count: number
  published_at: string | null
  updated_at: string | null
  /** **只有详情接口带** —— 列表刻意不带（省流量） */
  body_html?: string
}

export interface PostListResult {
  items: Post[]
  total: number
  page: number
  perPage: number
}

export interface PostQuery {
  /** 分类 **slug**（如 `guide`）—— 不是 id，公开 URL 要可读可分享 */
  category?: string
  /** 标签 slug */
  tag?: string
  keyword?: string
  page?: number
  perPage?: number
}

/**
 * 拉文章列表（只出已发布）。
 *
 * 用法：
 *   const { data } = await useAsyncData('articles', () => fetchPosts())
 *   data.value?.items
 *
 * 边界/注意：
 *   1. **分页信息在 `data` 里**（`{ total, page, per_page, items }`）——
 *      不在 `meta` 里，别去 meta 找。
 *   2. 后端的搜索参数名是 **`q`**（不是 `keyword`）；传错不报错，只是静默不生效。
 *   3. 后端 `per_page` 上限 50，超了会被夹到 50（不会报错）。
 *
 * @param query 查询条件（都可选）
 * @returns 文章列表与分页
 * @throws ApiError 后端不可用或返回非 2xx
 */
export async function fetchPosts(query: PostQuery = {}): Promise<PostListResult> {
  const search = new URLSearchParams()

  if (query.category?.trim()) search.set('category', query.category.trim())
  if (query.tag?.trim()) search.set('tag', query.tag.trim())
  if (query.keyword?.trim()) search.set('q', query.keyword.trim())
  if (query.page && query.page > 1) search.set('page', String(query.page))
  if (query.perPage) search.set('per_page', String(query.perPage))

  const qs = search.toString()

  const data = await apiRequest<{
    items: Post[]
    total: number
    page: number
    per_page: number
  }>(`/api/v1/public/posts${qs ? `?${qs}` : ''}`)

  return {
    items: data.items ?? [],
    total: Number(data.total ?? 0),
    page: Number(data.page ?? 1),
    perPage: Number(data.per_page ?? 20),
  }
}

/**
 * 拉单篇文章（带 `body_html`）。
 *
 * 边界/注意：
 *   **草稿与已下架会抛 `ApiError`（404）** —— 后端刻意不区分"不存在"和"你看不到"，
 *   免得泄漏"有这么一篇还没发布"。调用方按普通 404 处理即可。
 *
 * @param slug 文章标识
 * @returns 文章（含服务端消毒好的正文 HTML）
 * @throws ApiError 不存在 / 未发布 / 后端不可用
 */
export async function fetchPost(slug: string): Promise<Post> {
  return apiRequest<Post>(`/api/v1/public/posts/${encodeURIComponent(slug)}`)
}

/** 把 ISO 时间取成 `YYYY-MM-DD`（列表上只显示日期） */
export function dateText(iso: string | null): string {
  return iso ? iso.slice(0, 10) : ''
}

/**
 * 取"主分类"的显示名（列表卡片上只放一个）。
 *
 * 边界/注意：
 *   一篇文章可以挂多个分类，但**列表卡片的位置只够放一个**。
 *   这里取排序后的第一个（后端已按 `sort` 排好），没有分类就返回空串 ——
 *   调用方用 `v-if` 判断，别显示一个 "undefined"。
 *
 * @param categories 文章的分类数组
 * @returns 主分类名，没有则空串
 */
export function primaryCategory(categories: PostCategory[] | undefined): string {
  return categories?.[0]?.name ?? ''
}

/**
 * 取"主分类"的主题色相（官网按它给那一小块文字上色）。
 *
 * @param categories 文章的分类数组
 * @returns 0-360 的色相；没有分类时给一个中性值
 */
export function primaryHue(categories: PostCategory[] | undefined): number {
  return categories?.[0]?.hue ?? 200
}
