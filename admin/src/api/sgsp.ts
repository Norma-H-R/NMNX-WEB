import { apiRequest } from './client'

/**
 * SGSP 授权（独立通道）的前端 API。
 *
 * 注意：这里只调用 **admin** 端点；`client/sgsp/*` 需要客户端 HMAC 签名，
 * 后台页面没有那套密钥，不能直接调。
 *
 * @version 0.1.0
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
}

export interface SgspIssueResult {
  code: string
  license: SgspLicense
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

/** 后台签发一枚 SGSP 初始授权码 */
export function issueSgspLicense(payload: SgspIssuePayload): Promise<SgspIssueResult> {
  return apiRequest<SgspIssueResult>('/api/v1/admin/sgsp/issue', {
    method: 'POST',
    body: payload,
  })
}

/** 后台校验一枚码 / 口令（只读，用于客服核对） */
export function verifySgspLicense(payload: SgspVerifyPayload): Promise<SgspVerifyResult> {
  return apiRequest<SgspVerifyResult>('/api/v1/admin/sgsp/verify', {
    method: 'POST',
    body: payload,
  })
}
