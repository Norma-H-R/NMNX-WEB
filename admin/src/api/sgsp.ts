import { apiRequest, apiRequestWithMeta } from './client'

/**
 * SGSP 授权（独立通道）的前端 API。
 *
 * 注意：这里只调用 **admin** 端点；`client/sgsp/*` 需要客户端 HMAC 签名，
 * 后台页面没有那套密钥，不能直接调。
 *
 * @version 0.2.0
 * @since   2026-12-09
 */

export interface SgspLicense {
  tier: number
  tier_text: string
  login: number
  expire_at: number
  broker: string
  product: number
  demo: boolean
  perpetual: boolean
}

export interface SgspIssuePayload {
  login?: number
  broker?: string
  expire?: string
  days?: number
  never?: boolean
  tier?: string
  product?: number
  demo?: boolean
  count?: number
  note?: string
}

export interface SgspIssueResult {
  code: string
  license: SgspLicense
}

export interface SgspIssueResponse {
  items: SgspIssueResult[]
  count: number
}

export interface SgspVerifyPayload {
  code: string
  token?: string
  login?: number
  company?: string
  product?: number
  tier?: number
  now?: number
}

export interface SgspVerifyResult {
  ok: boolean
  reason: string
  verdict: string
  code: number
  license: SgspLicense
  days_left: number
}

export interface SgspCodeItem {
  id: number
  code: string
  login: number
  broker: string
  tier: number
  product: number
  product_name: string
  expire_at: number
  demo: boolean
  note: string
  admin_name: string
  created_at: string | null
}

export interface SgspProduct {
  id: number
  name: string
  slug: string
}

export interface SgspCodeList {
  items: SgspCodeItem[]
  total: number
  page: number
  perPage: number
}

export interface SgspCodeStats {
  total: number
  today: number
  expiring7: number
}

export interface SgspStatus {
  ok: boolean
  leaf_exp: number | null
  token_ttl: number | null
  long_pub: string | null
  cert?: string | null
}

/** 签发（支持 1~50 枚批量） */
export function issueSgspLicense(payload: SgspIssuePayload): Promise<SgspIssueResponse> {
  return apiRequest<SgspIssueResponse>('/api/v1/admin/sgsp/issue', {
    method: 'POST',
    body: payload,
  })
}

/** 签发历史（搜索 / 筛选 / 分页；统计在 meta 里） */
export function fetchSgspCodes(params: {
  keyword?: string
  tier?: number
  product?: number
  page?: number
  perPage?: number
}): Promise<{ data: SgspCodeList; meta: SgspCodeStats }> {
  const query = new URLSearchParams()
  if (params.keyword) query.set('keyword', params.keyword)
  if (params.tier !== undefined) query.set('tier', String(params.tier))
  if (params.product !== undefined) query.set('product', String(params.product))
  query.set('page', String(params.page ?? 1))
  query.set('perPage', String(params.perPage ?? 20))

  return apiRequestWithMeta<SgspCodeList>(`/api/v1/admin/sgsp/codes?${query.toString()}`)
    .then(({ data, meta }) => ({ data, meta: meta as unknown as SgspCodeStats }))
}

/** 后台校验（只读） */
export function verifySgspLicense(payload: SgspVerifyPayload): Promise<SgspVerifyResult> {
  return apiRequest<SgspVerifyResult>('/api/v1/admin/sgsp/verify', {
    method: 'POST',
    body: payload,
  })
}

/** 生成测试口令（短钥签，TTL 默认 60 秒） */
export function createSgspToken(code: string): Promise<{ token: string; expires_at: number; ttl: number }> {
  return apiRequest<{ token: string; expires_at: number; ttl: number }>('/api/v1/admin/sgsp/token', {
    method: 'POST',
    body: { code },
  })
}

/** 短钥服务状态（证书到期 / TTL） */
export function fetchSgspStatus(): Promise<SgspStatus> {
  return apiRequest<SgspStatus>('/api/v1/admin/sgsp/status')
}

/** 生成页的项目下拉（products 表；SGSP 产品编号 = products.id） */
export function fetchSgspProducts(): Promise<{ items: SgspProduct[] }> {
  return apiRequest<{ items: SgspProduct[] }>('/api/v1/admin/sgsp/products')
}
