/**
 * 回测报告数据层 —— **已接真接口**（2026-10-05）。
 *
 * 此前这里用 `seeded()` 现造 12 份，页面上的名字、收益、回撤全是编的。
 * 现在：
 *
 *   GET /api/v1/public/reports?strategy=…&symbol=…   → fetchReports()
 *   GET /api/v1/public/reports/{slug}                → fetchReport(slug)
 *
 * ⚠️ **筛选清单（策略 / 品种）也从接口取**（`fetchReports` 的返回里带），
 *    不要在这里维护常量 —— 后端加了一个新品种，写死的清单就漏了它，
 *    而那种遗漏在界面上表现为"筛不出某些报告"，很难归因。
 *
 * ⚠️ 数据取数在**页面**里用 `useAsyncData` 做（见 `pages/reports.vue`）——
 *    这里只负责"怎么请求、怎么映射字段"。这样与其它模块的写法一致，
 *    也不会把 Nuxt 的取数机制塞进一个数据层文件。
 */

import { apiRequest } from '~/composables/useApi'

export interface Report {
  id: number
  slug: string
  /** 展示名，如「点阵·趋势 · XAUUSD」 */
  name: string
  strategy: string
  symbol: string
  /** 回测区间，形如 `2024-01 ~ 2025-06` */
  window: string
  /** 累计收益率 %（有正有负） */
  ret: number
  /** 最大回撤 %（正数表示幅度） */
  dd: number
  sharpe: number
  trades: number
  /** 关键参数，详情页列成表 */
  params: { k: string, v: string }[]
  /** 用的是哪套产品与版本 */
  uses: { product: string, version: string }[]
}

/** 列表接口的返回（含筛选清单） */
export interface ReportsResult {
  items: Report[]
  /** 策略筛选清单（**从已发布数据里现取**，不是写死的常量） */
  strategies: string[]
  /** 品种筛选清单（同上） */
  symbols: string[]
}

/**
 * 拉报告列表。
 *
 * 用法：
 *   const data = await fetchReports({ strategy: '点阵·趋势' })
 *
 * 边界/注意：
 *   1. **筛选清单随列表一起返回**（见文件头的说明）——
 *      不要在前端再维护一份 `STRATEGIES` 常量；
 *   2. 筛选值是**精确匹配**（后端那两个下拉选项就是这么用的），
 *      传一个不存在的策略会得到空列表（而不是"模糊匹配到别的"）。
 *
 * @param filters 可选的筛选（strategy / symbol）
 * @returns 报告列表与筛选清单
 * @throws ApiError 后端不可用
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function fetchReports(
  filters: { strategy?: string, symbol?: string } = {},
): Promise<ReportsResult> {
  const search = new URLSearchParams()

  if (filters.strategy) search.set('strategy', filters.strategy)
  if (filters.symbol) search.set('symbol', filters.symbol)

  const qs = search.toString()

  const data = await apiRequest<{
    items: Report[]
    strategies: string[]
    symbols: string[]
  }>(`/api/v1/public/reports${qs ? `?${qs}` : ''}`)

  return {
    items: data.items ?? [],
    strategies: data.strategies ?? [],
    symbols: data.symbols ?? [],
  }
}

/**
 * 拉单份报告。
 *
 * 边界/注意：
 *   **未发布 / 不存在都会 404** —— 前端要把这个错接住并显示"没有这份报告"，
 *   而不是让详情页空着（空白页看起来像坏了）。
 *
 * @param slug 报告标识
 * @returns 报告；不存在返回 null（**不抛** —— 调用方按"没找到"处理更自然）
 * @throws ApiError 后端不可用（网络/500）
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function fetchReport(slug: string): Promise<Report | null> {
  try {
    return await apiRequest<Report>(`/api/v1/public/reports/${encodeURIComponent(slug)}`)
  } catch {
    // 404 与"后端挂了"在这里都归为"拿不到"——详情页只需显示一句人话
    return null
  }
}

/** 涨绿跌红，全站统一 */
export const signed = (n: number) => `${n > 0 ? '+' : ''}${n}%`
