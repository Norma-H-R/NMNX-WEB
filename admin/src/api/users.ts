/**
 * 用户管理 —— **从 core（PHP）读回来**，不再是本地假数据
 *
 * 对应接口（本轮补的后端）：
 *   GET /api/v1/admin/users             用户列表（关键词 / 角色 / 状态 / 分页）
 *   GET /api/v1/admin/users/{id}        用户详情（含生效权限、授权、活动）
 *
 * ⚠️ 两条接口的门槛**不一样**（照 `RbacSeeder` 的语义，不是我随手挑的）：
 *   列表要 `user.read`（"浏览用户"），
 *   详情要 `user.detail`（"查看完整资料与业务数据"）。
 *   详情里有邮箱、手机、授权与活动轨迹 —— 比列表敏感一档，不该一个键通吃。
 *
 * ⚠️ **写接口刻意还没有**（改身份 / 配权限 / 封禁 / 禁言）：
 *   其中"给他人授予权限"是提权最敏感的入口，按用户的"安全统一设计"要求，
 *   它与其它几个高危动作一起做（见 core/docs/security.md 第六节）。
 *   所以这个文件目前**只有读**。
 *
 * @version 0.1.0
 * @since 2026-10-05
 */

import { apiRequestWithMeta, apiRequest } from './client'
import type {
  PermissionKey,
  UserActivity,
  UserDetail as AdminUserDetail,
  UserLicense,
  UserRecord,
  UserRole,
  UserStatus,
} from '@/types/user'

/** 一个用户（列表用）—— **与 core 的 `AdminUserController::presentListItem` 逐字对齐** */
export interface UserItem {
  id: number
  /** 对外展示一律用它，**不要把自增 id 给用户看** */
  public_id: string
  /** 显示名。后端那一列叫 `name`，出口已经改成契约里的 `nickname` */
  nickname: string
  email: string
  /** 角色的 key（`owner` / `admin` / …）。前端拿它去 `/admin/roles` 的结果里查名字与配色 */
  role: string | null
  role_id: number | null
  status: string
  registered_at: string | null
  /** ⚠️ 库里是 `last_login_at`，且**可能为 null**（从没登录过） */
  last_seen_at: string | null
}

/** 用户详情（比列表多：手机、简介、生效权限、授权、活动） */
export interface UserDetail extends UserItem {
  phone: string
  bio: string
  /** **生效权限**（角色基线 ± 个人增减）—— 与 `/me/permissions` 同源，后台看到的必须和他实际能做的一致 */
  permissions: string[]
  /**
   * 授权明细。
   *
   * ⚠️ **现在恒为空数组** —— 不是漏了：授权要么等 License 模块（03）落地，
   *    要么与产品授权字段对齐后再接。**宁可空，也不按 id 编造授权码** ——
   *    后台看到假数据会让人以为"这个人真的有这张授权"。
   */
  licenses: unknown[]
  /** 活动轨迹。同上：等审计模块（05）落地，现在恒为空 */
  activity: unknown[]
}

/** 列表查询条件 */
export interface UserQuery {
  keyword?: string
  role?: string
  status?: string
  page?: number
  perPage?: number
}

/** 列表结果（含分页信息） */
export interface UserListResult {
  items: UserItem[]
  page: number
  perPage: number
  total: number
}

/**
 * 用户列表。
 *
 * 用法：
 *   const { items, total } = await fetchUsers({ keyword: '张', role: 'blogger' })
 *
 * 边界/注意：
 *   1. **分页信息在 `data` 里**（`{ total, page, per_page, items }`），
 *      **不在 `meta`** —— 所以下面两个都要看：`data` 取列表与分页，`meta` 留着备用。
 *   2. **列表不带手机号**（那是详情才给的）—— 一屏 20 条手机号没必要，
 *      真要看的人去点详情（他有 `user.detail` 才行）。
 *
 * @param query 查询条件（都可选）
 * @returns 用户列表与分页
 * @throws ApiError 未登录 / 没有 `user.read`（403）
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function fetchUsers(query: UserQuery = {}): Promise<UserListResult> {
  const search = new URLSearchParams()

  if (query.keyword?.trim()) search.set('keyword', query.keyword.trim())
  if (query.role?.trim()) search.set('role', query.role.trim())
  if (query.status?.trim()) search.set('status', query.status.trim())
  if (query.page && query.page > 1) search.set('page', String(query.page))
  if (query.perPage) search.set('per_page', String(query.perPage))

  const qs = search.toString()
  const { data } = await apiRequestWithMeta<{
    items: UserItem[]
    total: number
    page: number
    per_page: number
  }>(`/api/v1/admin/users${qs ? `?${qs}` : ''}`)

  return {
    items: data.items ?? [],
    page: Number(data.page ?? 1),
    perPage: Number(data.per_page ?? 20),
    total: Number(data.total ?? 0),
  }
}

/**
 * 用户详情。
 *
 * 边界/注意：
 *   要 `user.detail` 权限 —— 比列表的 `user.read` 高一档（见文件头）。
 *
 * @param id 用户 id
 * @returns 用户详情
 * @throws ApiError 不存在（404）/ 没有 `user.detail`（403）
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function fetchUserDetail(id: number): Promise<UserDetail> {
  return apiRequest<UserDetail>(`/api/v1/admin/users/${id}`)
}

/**
 * 把后端结构映射成**页面在用的 `UserRecord`**。
 *
 * 为什么要映射（而不是让页面改成后端的字段名）：
 *   页面、`UserIdentity`、`StatusTag`、`RoleTag` 全都按 `UserRecord` 的形状写好了，
 *   还有本地的筛选/排序依赖 `publicId` 这种驼峰名。**改这一处映射，
 *   页面一行不用动**；反过来改页面要动好几个组件（还在被另一条链改着）。
 *
 * ⚠️ **必须补默认值的地方**（不补页面会炸）：
 *   · `status` 后端给字符串，`UserStatus` 是联合类型 —— 认不出的落 `active`，
 *     但**只在这一处兜底**（写死别的值会把"封禁"显示成"正常"，那是事故）；
 *   · `registeredAt` / `lastSeenAt` 后端**可能为 null**（从没登录过），
 *     而页面直接 `slice()` 取前 10 位 —— 所以这里补空串。
 *
 * @param item 后端返回的用户（snake_case）
 * @returns 页面在用的 `UserRecord`
 */
export function toUserRecord(item: UserItem): UserRecord {
  const status: UserStatus = (['active', 'muted', 'banned'] as const).includes(item.status as UserStatus)
    ? (item.status as UserStatus)
    : 'active'

  return {
    id: item.id,
    publicId: item.public_id,
    nickname: item.nickname,
    email: item.email,
    // 后端给角色的 key；缺失时落 `member`（列表页按它查角色名与配色）
    role: (item.role ?? 'member') as UserRole,
    status,
    // ⚠️ 列表接口**不给**个人权限增减（那是详情的事）——
    //    这里给空数组，含义是"没有额外调整"，与页面的理解一致
    permissions: [],
    registeredAt: item.registered_at ?? '',
    lastSeenAt: item.last_seen_at ?? '',
  }
}

/**
 * 详情：后端结构 → 页面在用的 `UserDetail`。
 *
 * ⚠️ 必须做这层映射（typecheck 抓出来的）：
 *   页面与 `UserIdentity` 要的是驼峰名（`publicId` / `registeredAt` / `lastSeenAt`），
 *   直接塞后端的 snake_case 会让模板取不到字段（显示空白），
 *   而且 `status` 是 `string` 进不了 `UserStatus` 联合类型。
 *
 * ⚠️ `permissions` 后端给的是**字符串数组**，页面要 `PermissionKey[]` ——
 *   这里做一次断言：**取值完全由后端决定**（它给的就是登记过的 key），
 *   前端不参与判断，所以断言是安全的。
 *
 * @param item 后端返回的详情（snake_case）
 * @returns 页面在用的 `UserDetail`
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export function toUserDetail(item: UserDetail): AdminUserDetail {
  return {
    ...toUserRecord(item),
    phone: item.phone,
    bio: item.bio,
    permissions: item.permissions as PermissionKey[],
    // ⚠️ 这两个后端**现在恒为空数组**（授权等 License 模块、动态等审计模块）——
    //    保留原样传下去，页面自然渲染成空列表，不会编出假记录
    licenses: item.licenses as UserLicense[],
    activity: item.activity as UserActivity[],
  }
}


