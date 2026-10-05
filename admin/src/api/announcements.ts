/**
 * 公告管理 —— Content 模块（模块 02）
 *
 * ⚠️ **公告不是文章**（这一点本文档改过一次，别照旧代码抄）：
 *   `NoticeView` 原来写的是 `<PostManager category="notice" />` ——
 *   拿文章的 `notice` 分类当公告用。那是**实现取巧，不是产品定义**。
 *   后果是公告拿不到它专有的三个能力：**受众、展示窗口、级别**
 *   （见 `core/docs/modules/02-content.md` 的"定义更正"一节）。
 *
 * 公告与文章的三处不同：
 *   1. **受众 `audience`** —— 决定这条公告进哪条通道：
 *        `site`   全站 → 官网顶部滚动横幅
 *        `member` 用户 → 个人中心登录后的弹窗
 *   2. **展示窗口 `starts_at` / `ends_at`** —— 可都为空（立刻生效、永不结束）
 *   3. **级别 `level`** —— info / warning / critical，**只决定前端配色**
 *
 * 还有两个与文章一致但容易踩的点：
 *   · **分页信息在 `data` 里**（`{ total, items }`），用 `apiRequest` 而不是
 *     `apiRequestWithMeta`（后者拿到的 meta 是空的）
 *   · **更新用 `PATCH`**，不是 `PUT`
 *
 * ⚠️ **`audience` 字段后端还没落地**（需求见 `BACKEND-TODO-announcement.md`）。
 *    所以本文件的类型里它是**可选**的，写入时后端会忽略它。
 *    后端补上之后本文件不用改 —— 它会自然开始生效。
 *
 * @version 0.1.0
 * @since 2026-10-05
 */

import { apiRequest } from './client'

/** 公告级别 —— 只决定配色，不是受众 */
export type AnnouncementLevel = 'info' | 'warning' | 'critical'

/**
 * 公告受众 —— 决定走哪条通道。
 *
 * `site`   全站：官网最顶部的滚动横幅
 * `member` 用户：个人中心弹窗
 */
export type AnnouncementAudience = 'site' | 'member'

export type AnnouncementStatus = 'draft' | 'published' | 'hidden'

/** 一条公告（与后端 `Announcement::toPayload()` 对齐） */
export interface AnnouncementItem {
  id: number
  title: string
  level: AnnouncementLevel
  status: AnnouncementStatus
  starts_at: string | null
  ends_at: string | null
  author: { name: string } | null
  created_at: string | null
  updated_at: string | null
  /** **只有详情接口带**（列表刻意不带正文，省流量） */
  body_html?: string
  /**
   * 受众。
   *
   * ⚠️ 后端还没补这个字段（需求见 `admin/BACKEND-TODO-announcement.md`），
   *    所以在它到位之前这里**一定是 undefined**。
   *    页面要能优雅地处理这个情况，别写成 `item.audience === 'site'` 这种
   *    在字段缺失时静默判错的逻辑 —— 用 `?? 'site'` 兜底。
   */
  audience?: AnnouncementAudience
}

export interface AnnouncementListResult {
  items: AnnouncementItem[]
  total: number
}

export interface AnnouncementQuery {
  status?: AnnouncementStatus | ''
  page?: number
  perPage?: number
}

export interface AnnouncementInput {
  title: string
  body_html: string
  level?: AnnouncementLevel
  audience?: AnnouncementAudience
  starts_at?: string | null
  ends_at?: string | null
}

/**
 * 公告列表（**后台看得到全部状态**：草稿 / 已发布 / 已下架）。
 *
 * 与公开接口正相反 —— 官网只出"已发布且在窗口内"。
 *
 * 权限：`notice.read`
 *
 * @param query 筛选（状态 / 分页）
 * @returns 列表与总数
 * @throws ApiError 无权限或后端不可用
 */
export async function fetchAnnouncements(query: AnnouncementQuery = {}): Promise<AnnouncementListResult> {
  const params = new URLSearchParams()

  if (query.status) params.set('status', query.status)

  params.set('page', String(query.page ?? 1))
  params.set('per_page', String(query.perPage ?? 20))

  const data = await apiRequest<{ items?: AnnouncementItem[], total?: number }>(
    `/api/v1/admin/announcements?${params.toString()}`,
  )

  return { items: data.items ?? [], total: data.total ?? 0 }
}

/**
 * 单条公告（**带正文**，编辑回填用）。
 *
 * ⚠️ 没有这条接口的话编辑器会**空白打开**，运营一保存就把正文清空 ——
 *    这是**丢数据**。文章与博客都踩过这个坑（见 `coordination.md` 的 A-2）。
 *
 * 权限：`notice.read`
 *
 * @param id 公告 id
 * @returns 公告详情（含 `body_html`）
 * @throws ApiError 不存在 / 无权限
 */
export async function fetchAnnouncement(id: number): Promise<AnnouncementItem> {
  const data = await apiRequest<{ announcement: AnnouncementItem }>(
    `/api/v1/admin/announcements/${id}`,
  )

  return data.announcement
}

/**
 * 新建公告（**一律存为草稿**）。
 *
 * 想让它上线要再调 `publishAnnouncement()` ——
 * "能写公告"和"能让公告上线"是两道门，对应两个权限点。
 *
 * 权限：`notice.create`
 *
 * @param input 公告内容
 * @returns 新建的公告
 * @throws ApiError 校验失败（正文为空会 422）
 */
export async function createAnnouncement(input: AnnouncementInput): Promise<AnnouncementItem> {
  const data = await apiRequest<{ announcement: AnnouncementItem }>(
    '/api/v1/admin/announcements',
    { method: 'POST', body: input },
  )

  return data.announcement
}

/**
 * 编辑公告（**PATCH**）。
 *
 * 权限：`notice.edit`
 *
 * @param id 公告 id
 * @param input 要改的字段（只传改动的）
 * @returns 更新后的公告
 * @throws ApiError 校验失败 / 不存在
 */
export async function updateAnnouncement(
  id: number,
  input: Partial<AnnouncementInput>,
): Promise<AnnouncementItem> {
  const data = await apiRequest<{ announcement: AnnouncementItem }>(
    `/api/v1/admin/announcements/${id}`,
    { method: 'PATCH', body: input },
  )

  return data.announcement
}

/**
 * 发布公告。
 *
 * 权限：**`notice.publish`** —— 这个权限基线里只有 owner 有。
 * "能写"是干活，"能让它上线"是对外承诺，所以单独一个键。
 *
 * @param id 公告 id
 * @returns 发布后的公告
 * @throws ApiError 正文为空 / 无权限
 */
export async function publishAnnouncement(id: number): Promise<AnnouncementItem> {
  const data = await apiRequest<{ announcement: AnnouncementItem }>(
    `/api/v1/admin/announcements/${id}/publish`,
    { method: 'POST' },
  )

  return data.announcement
}

/**
 * 删除公告（软删）。
 *
 * 权限：**`notice.delete`**
 *
 * @param id 公告 id
 * @throws ApiError 无权限
 */
export async function deleteAnnouncement(id: number): Promise<void> {
  await apiRequest(`/api/v1/admin/announcements/${id}`, { method: 'DELETE' })
}

/** 受众的中文名 —— 页面各处共用，别各写各的 */
export const AUDIENCE_LABEL: Record<AnnouncementAudience, string> = {
  site: '全站公告',
  member: '用户公告',
}

/** 受众的说明 —— 编辑表单里给运营看的，写清楚会出现在哪儿 */
export const AUDIENCE_HINT: Record<AnnouncementAudience, string> = {
  site: '显示在官网最顶部的滚动横幅，所有访客可见',
  member: '会员登录后弹窗提示（个人中心）',
}

/** 级别的中文名 */
export const LEVEL_LABEL: Record<AnnouncementLevel, string> = {
  info: '普通',
  warning: '注意',
  critical: '严重',
}

/** 状态的中文名 */
export const STATUS_LABEL: Record<AnnouncementStatus, string> = {
  draft: '草稿',
  published: '已发布',
  hidden: '已下架',
}
