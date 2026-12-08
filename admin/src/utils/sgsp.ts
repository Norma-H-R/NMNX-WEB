/**
 * SGSP 后台三个页面共用的小工具。
 *
 * 只放纯展示转换（档位文本 / 到期文本 / 码截断）与下拉选项，
 * 不放请求、不放业务判断 —— 那边在 api/sgsp.ts 与 Rust 服务。
 *
 * @version 0.1.0
 * @since   2026-12-09
 */

export const SGSP_TIER_NAMES: Array<[number, string]> = [
  [1, 'Lv-1'],
  [2, 'Lv-2'],
  [4, 'Lv-3'],
  [8, 'Lv-4'],
  [16, 'Lv-5'],
  [32, '公测'],
]

/** 档位位掩码 → 中文（支持组合，如 3 = Lv-1 · Lv-2） */
export function sgspTierText(tier: number): string {
  if (!tier) return '不限'
  const names = SGSP_TIER_NAMES.filter(([bit]) => (tier & bit) !== 0).map(([, name]) => name)
  return names.length ? names.join(' · ') : `未知(0x${tier.toString(16)})`
}

/** Unix 秒 → 日期；0 = 永久 */
export function sgspExpireText(sec: number): string {
  if (!sec) return '永久'
  return new Date(sec * 1000).toLocaleDateString('zh-CN')
}

/** 列表里截断显示，完整码放 title 与复制按钮 */
export function sgspShortCode(code: string, max = 22): string {
  return code.length > max ? `${code.slice(0, max)}…` : code
}

/** 生成页的档位下拉 */
export const SGSP_TIER_OPTIONS = [
  { value: 'none', label: '不限' },
  { value: 'lv1', label: 'Lv-1' },
  { value: 'lv2', label: 'Lv-2' },
  { value: 'lv3', label: 'Lv-3' },
  { value: 'lv4', label: 'Lv-4' },
  { value: 'lv5', label: 'Lv-5' },
  { value: 'beta', label: '公测' },
  { value: 'all', label: '全部' },
]

/** 列表页的档位筛选 */
export const SGSP_TIER_FILTER_OPTIONS = [
  { value: 'any', label: '全部档位' },
  { value: '0', label: '不限' },
  { value: '1', label: 'Lv-1' },
  { value: '2', label: 'Lv-2' },
  { value: '4', label: 'Lv-3' },
  { value: '8', label: 'Lv-4' },
  { value: '16', label: 'Lv-5' },
  { value: '32', label: '公测' },
]
