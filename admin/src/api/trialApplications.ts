/**
 * 资格申请（测试 / 观摩）—— **从 core 读回来**
 *
 * 对应接口（本轮补的后端）：
 *   GET /api/v1/admin/trial-applications   申请列表 + 待处理数
 *
 * ## 后台那个"红点"就是 `pending_count`
 *
 *   它**恒等于"待处理申请数"**，而且**不受 `status` 筛选影响** ——
 *   这是刻意设计：红点表达的是"还有多少活没干"，不该因为你切了筛选就变。
 *   后端也**没有** notifications 表：那需要在"提交申请"与"处理申请"两处
 *   同时维护它，迟早漂成"红点显示 3、点进去 5 条"。能算出来的东西不存第二份。
 *
 * ⚠️ **通过 / 拒绝本轮刻意没做**：那是会**发资格**的决定性动作，比"改个昵称"重得多。
 *    按"安全统一设计"的要求，它与用户写接口那批一起做
 *    （权限点、二次确认、审计留痕）—— 见 `core/docs/security.md` 第六节。
 *    所以这个文件目前**只有读**。
 *
 * @version 0.1.0
 * @since 2026-10-05
 */

import { apiRequest } from './client'

/** 申请类型：测试资格（拿软件自己跑）| 观摩资格（只看不动手） */
export type TrialKind = 'test' | 'watch'

/** 处理状态：**只有三态**（不做"审核中"这类中间态，运营的动作只有"联系并决定"） */
export type TrialStatus = 'pending' | 'approved' | 'rejected'

/** 一条申请（与 `TrialApplication::toPayload()` 逐字对齐） */
export interface TrialApplicationItem {
  id: number
  /** 申请人（**可能为 null**：人删了申请记录要留着，那是运营的工作凭证） */
  user_id: number | null
  name: string
  phone: string
  email: string
  platform: string
  scale: string
  kind: TrialKind | string
  note: string
  status: TrialStatus | string
  reviewed_at: string | null
  created_at: string | null
}

/** 列表结果（含后台红点） */
export interface TrialApplicationListResult {
  items: TrialApplicationItem[]
  page: number
  perPage: number
  total: number
  /** **后台红点** —— 待处理总数，不受 `status` 筛选影响 */
  pendingCount: number
}

/**
 * 申请列表。
 *
 * 用法：
 *   const { items, pendingCount } = await fetchTrialApplications({ status: 'pending' })
 *
 * 边界/注意：
 *   1. **分页信息在 `data` 里**（`{ total, page, per_page, items, pending_count }`）。
 *   2. `status` 不传就是**全部**（含已处理的历史记录）——
 *      这是个"工作队列 + 台账"两用的列表。
 *   3. 列表**带手机号与邮箱**：运营要联系他，这是这张表存在的目的。
 *      所以这条接口挂的是 `product.read`（能看产品域），不是更宽的 `user.read`。
 *
 * @param query 查询条件（status / page / perPage）
 * @returns 申请列表与待处理数
 * @throws ApiError 未登录 / 没有 `product.read`（403）
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function fetchTrialApplications(query: {
  status?: string
  page?: number
  perPage?: number
} = {}): Promise<TrialApplicationListResult> {
  const search = new URLSearchParams()

  if (query.status?.trim()) search.set('status', query.status.trim())
  if (query.page && query.page > 1) search.set('page', String(query.page))
  if (query.perPage) search.set('per_page', String(query.perPage))

  const qs = search.toString()

  const data = await apiRequest<{
    items: TrialApplicationItem[]
    total: number
    page: number
    per_page: number
    pending_count: number
  }>(`/api/v1/admin/trial-applications${qs ? `?${qs}` : ''}`)

  return {
    items: data.items ?? [],
    page: Number(data.page ?? 1),
    perPage: Number(data.per_page ?? 20),
    total: Number(data.total ?? 0),
    pendingCount: Number(data.pending_count ?? 0),
  }
}

/** 申请类型的中文名（后端存短键，文案归前端管） */
export function kindText(kind: string): string {
  const map: Record<string, string> = {
    test: '测试资格',
    watch: '观摩资格',
  }

  return map[kind] ?? kind
}

/** 状态的中文名 */
export function statusText(status: string): string {
  const map: Record<string, string> = {
    pending: '待处理',
    approved: '已通过',
    rejected: '已拒绝',
  }

  return map[status] ?? status
}

/** 状态徽章色调（用统一调色板） */
export function statusTone(status: string): 'gold' | 'green' | 'red' | 'slate' {
  const map: Record<string, 'gold' | 'green' | 'red' | 'slate'> = {
    pending: 'gold',
    approved: 'green',
    rejected: 'red',
  }

  return map[status] ?? 'slate'
}

/** 把 ISO 时间取成 `YYYY-MM-DD HH:mm`（"什么时候提交的"比机器格式有用） */
export function timeText(iso: string | null): string {
  if (!iso) return '—'

  return iso.slice(0, 16).replace('T', ' ')
}
