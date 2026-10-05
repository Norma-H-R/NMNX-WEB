/**
 * 审计页的**页内死数据**（前端临时填充，不进数据库）
 *
 * ⚠️ 这些日志**不是真的**。写在这里只为让「审计」页面能看见版式与交互
 *    （级别筛选、差异抽屉、分页）。按用户 2026-10-05 的要求，
 *    本页**不做真分页、不发请求**，后端由另一条工具链负责。
 *
 * ## 两档级别是怎么定的（这是策略，不是实现细节）
 *
 * 用户 2026-10-05 的原话：
 *   "1. 简单记录：谁看了什么、做了什么。
 *    2. 重点标记：谁删了什么、谁改了什么，做成'沉默提醒'。"
 *
 * 落到这张表上就是 `level` 两个值：
 *
 * | 动作 | 级别 | 为什么 |
 * |---|---|---|
 * | `viewed`（看详情） | `normal` | 日常留痕，量大但每条都不重要 |
 * | `created`（新增） | `normal` | 是"增加了内容"，不危险 |
 * | `updated`（修改） | **`notice`** | **改了什么是最需要回溯的** —— 事后扯皮全靠它 |
 * | `deleted`（删除） | **`notice`** | 删是不可逆的，必须能被一眼看到 |
 * | `login_failed`（登录失败） | **`notice`** | 可能是爆破，也可能是本人忘了密码，两种都要看 |
 * | `permission_changed`（权限变更） | **`notice`** | 提权/收权是最敏感的写操作 |
 *
 * `notice` 就是"沉默提醒"：**不弹窗、不打断**，只在审计页顶部聚合成一行
 * （"今天有 N 处修改、M 处删除"），并在列表里给那几行加一道金色竖条。
 *
 * ## 约定
 *
 * - `changes` 只对 `updated` / `deleted` 有值（其它动作为 `null`）——
 *   看一个"查看"动作的前后差异是没有意义的。
 * - 时间**相对今天**生成，越靠后越早，保证列表倒序天然成立。
 *
 * @version 0.1.0
 * @since 2026-10-05
 */

import type { ToneName } from '@/types/user'

export type AuditAction =
  | 'viewed'
  | 'created'
  | 'updated'
  | 'deleted'
  | 'login'
  | 'logout'
  | 'login_failed'
  | 'permission_changed'

export type AuditLevel = 'normal' | 'notice'

export interface AuditChange {
  field: string
  before: string
  after: string
}

export interface AuditLogItem {
  id: number
  actor: { type: 'admin' | 'member' | 'system', id: number | null, name: string }
  action: AuditAction
  level: AuditLevel
  subject: { type: string, id: number | null, label: string }
  changes: AuditChange[] | null
  ip: string
  created_at: string
}

/** 动作的中文名与配色（列表上的标签用它） */
export const ACTION_META: Record<AuditAction, { label: string, tone: ToneName }> = {
  viewed: { label: '查看', tone: 'slate' },
  created: { label: '新增', tone: 'green' },
  updated: { label: '修改', tone: 'gold' },
  deleted: { label: '删除', tone: 'red' },
  login: { label: '登录', tone: 'cyan' },
  logout: { label: '登出', tone: 'slate' },
  login_failed: { label: '登录失败', tone: 'red' },
  permission_changed: { label: '权限变更', tone: 'violet' },
}

/**
 * 动作 → 级别。
 *
 * ⚠️ 这张表是**唯一**的判定来源：生成数据用它、将来的真后端也应当照它实现。
 *    页面里不要另外写 if 判断，否则加一个动作就会漏掉一处。
 */
export const NOTICE_ACTIONS: readonly AuditAction[] = [
  'updated',
  'deleted',
  'login_failed',
  'permission_changed',
]

export function levelOf(action: AuditAction): AuditLevel {
  return NOTICE_ACTIONS.includes(action) ? 'notice' : 'normal'
}

// ── 生成用具 ──────────────────────────────────────────────────────────

function makeRandom(seed: number): () => number {
  let state = seed >>> 0

  return () => {
    state = (state * 1664525 + 1013904223) >>> 0

    return state / 0x1_0000_0000
  }
}

function pick(list: readonly string[], rnd: () => number, fallback = '—'): string {
  return list[Math.floor(rnd() * list.length)] ?? fallback
}

function pickFrom<T>(list: readonly T[], rnd: () => number): T | undefined {
  return list[Math.floor(rnd() * list.length)]
}

// ── 素材池 ────────────────────────────────────────────────────────────

const ADMIN_ACTORS: readonly string[] = ['root', '林晚', '周叙', '陈屿', '许知遥', '顾清和']
const MEMBER_ACTORS: readonly string[] = ['NMX-U-000913', 'NMX-U-001744', 'NMX-U-002205', 'NMX-U-000088']

/**
 * 主体定义。
 *
 * ⚠️ `changes` 设成**必填**（哪怕空数组）是刻意的：这样"查一个动作改了什么"时
 *    不需要任何类型收窄，也就不存在"某个分支忘了处理"的可能。
 */
interface SubjectDef {
  type: string
  label: string
  changes: AuditChange[]
}

/** 主体池：按类型给出"对什么做的" */
const SUBJECTS: readonly SubjectDef[] = [
  {
    type: '文章',
    label: '主控 EA 快速上手',
    changes: [
      { field: 'title', before: '主控 EA 快速上手', after: '主控 EA 快速上手（2026 修订）' },
      { field: 'excerpt', before: '从安装到第一笔委托。', after: '从安装、授权到第一笔委托的完整流程。' },
    ],
  },
  {
    type: '文章',
    label: '跟随端延迟实测报告',
    changes: [
      { field: 'body_html', before: '<p>平均延迟 1.8ms</p>', after: '<p>平均延迟 1.4ms（重测 12000 笔）</p>' },
      { field: 'categories', before: '策略与参数', after: '策略与参数、版本发布' },
    ],
  },
  {
    type: '博客',
    label: '命名管道直驱的三个坑',
    changes: [
      { field: 'status', before: 'draft', after: 'published' },
      { field: 'tags', before: 'IPC', after: 'IPC、延迟、Windows' },
    ],
  },
  {
    type: '论坛帖',
    label: '如何看懂回测报告',
    changes: [
      { field: 'is_pinned', before: 'false', after: 'true' },
      { field: 'board_id', before: '策略交流', after: '公告与置顶' },
    ],
  },
  {
    type: '产品',
    label: 'NMNX 跟随端 Pro',
    changes: [
      { field: 'version', before: '1.4.2', after: '1.5.0' },
      { field: 'status', before: 'beta', after: 'stable' },
    ],
  },
  {
    type: '角色',
    label: '论坛版主',
    changes: [
      { field: 'permissions', before: 'forum.read、forum.post.pin', after: 'forum.read、forum.post.pin、forum.post.delete' },
    ],
  },
  {
    type: '会员',
    label: 'NMX-U-000913',
    changes: [
      { field: 'status', before: 'active', after: 'banned' },
      { field: 'note', before: '', after: '多次发布引流内容' },
    ],
  },
  {
    type: '文件',
    label: '首页主视觉-深色版.webp',
    changes: [
      { field: 'deleted_at', before: '—', after: '2026-10-05 14:02' },
    ],
  },
]

const IPS: readonly string[] = [
  '127.0.0.1', '192.168.1.24', '10.0.0.7', '203.0.113.42', '198.51.100.18', '121.40.88.210',
]

const VIEW_TARGETS: readonly string[] = [
  '文章列表', '博客审核', '论坛帖子', '产品详情', '会员列表', '资格申请', '分类标签', '文件库',
]

// ── 生成 ──────────────────────────────────────────────────────────────

const TOTAL = 132

/**
 * 动作配比。
 *
 * 刻意让**查看最多**（日常留痕本来就该是量最大的一类），删改次之（重点），
 * 登录类最少 —— 真实系统的分布大致就是这样，配比离谱的话看数据的人一眼就知道是假的。
 */
function actionAt(index: number): AuditAction {
  const bucket = index % 12

  if (bucket < 5) return 'viewed' // 5/12 —— 日常查看
  if (bucket < 7) return 'updated' // 2/12 —— 重点
  if (bucket < 8) return 'deleted' // 1/12 —— 重点
  if (bucket < 9) return 'created' // 1/12
  if (bucket === 9) return 'permission_changed' // 重点（敏感写操作）
  if (bucket === 10) return 'login'

  // 每两轮里出一次失败 —— 既不会淹没在正常登录里，也不会多到像在被人爆破
  return index % 24 === 11 ? 'login_failed' : 'logout'
}

/** 时间：越靠后越早（列表按时间倒序天然成立） */
function atMinutesAgo(minutes: number): string {
  return new Date(Date.now() - minutes * 60_000).toISOString()
}

export const AUDIT_LOGS: AuditLogItem[] = (() => {
  const rnd = makeRandom(20261007)
  const list: AuditLogItem[] = []

  for (let index = 0; index < TOTAL; index++) {
    const action = actionAt(index)
    const isAdmin = rnd() > 0.32
    const actorName = isAdmin
      ? pick(ADMIN_ACTORS, rnd, 'root')
      : pick(MEMBER_ACTORS, rnd, 'NMX-U-000001')

    // 查看 / 登录 这类动作没有"主体"（它们不是对某条内容做的）
    const isSubjectless = action === 'viewed' || action === 'login' || action === 'logout' || action === 'login_failed'

    const subject: SubjectDef = isSubjectless
      ? {
          type: action === 'viewed' ? '页面' : '会话',
          label: action === 'viewed' ? pick(VIEW_TARGETS, rnd, '文章列表') : '控制台',
          changes: [],
        }
      : (pickFrom(SUBJECTS, rnd) ?? { type: '文章', label: '—', changes: [] })

    // ⚠️ 只有"改"与"删"才记前后差异 —— 给一个"查看"动作算 diff 是没有意义的，
    //    而且会让详情抽屉里出现一堆"字段没变"的噪音行。
    let changes: AuditChange[] | null = null
    if (action === 'updated') {
      changes = subject.changes.slice(0, 1 + (index % 2))
    } else if (action === 'deleted') {
      changes = [{ field: 'deleted_at', before: '—', after: '已删除（软删，可恢复）' }]
    }

    list.push({
      id: TOTAL - index,
      actor: {
        type: action === 'login_failed' ? 'system' : isAdmin ? 'admin' : 'member',
        id: isAdmin ? 1 + (index % ADMIN_ACTORS.length) : 900 + (index % 400),
        name: action === 'login_failed' ? '未知账号' : actorName,
      },
      action,
      level: levelOf(action),
      subject: {
        type: subject.type,
        id: isSubjectless ? null : 10 + index,
        label: subject.label,
      },
      changes,
      ip: pick(IPS, rnd, '127.0.0.1'),
      created_at: atMinutesAgo(index * 43 + Math.floor(rnd() * 25)),
    })
  }

  return list
})()

/**
 * 「沉默提醒」汇总 —— 顶部那一行，不弹窗不打断。
 *
 * ⚠️ 它**不受任何筛选影响**：表达的是"今天攒了多少需要看的"，
 *    跟着筛选变的话就不是提醒了（与资格申请页那个红点同一条原则）。
 */
export const NOTICE_SUMMARY = {
  updated: AUDIT_LOGS.filter((log) => log.action === 'updated').length,
  deleted: AUDIT_LOGS.filter((log) => log.action === 'deleted').length,
  loginFailed: AUDIT_LOGS.filter((log) => log.action === 'login_failed').length,
  permissionChanged: AUDIT_LOGS.filter((log) => log.action === 'permission_changed').length,
} as const

/** 「重点标记」总数（列表 Tab 上的红点） */
export const NOTICE_COUNT = AUDIT_LOGS.filter((log) => log.level === 'notice').length

/** 动作筛选项（只列数据里真实出现过的动作，免得选了个永远为空的） */
export const ACTION_OPTIONS: readonly { label: string, value: AuditAction }[] = (
  Object.keys(ACTION_META) as AuditAction[]
).filter((action) => AUDIT_LOGS.some((log) => log.action === action)).map((action) => ({
  label: ACTION_META[action].label,
  value: action,
}))

/** 对象类型筛选项（同上） */
export const SUBJECT_TYPE_OPTIONS: readonly string[] = [
  ...new Set(AUDIT_LOGS.map((log) => log.subject.type)),
]
