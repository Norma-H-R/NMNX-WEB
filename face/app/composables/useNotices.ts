import { computed, ref } from 'vue'
import { apiRequest } from '~/composables/useApi'

/**
 * 通知 / 公告。
 *
 * ---------------------------------------------------------------------------
 * 一、公告按**受众**分两条通道（本轮新增，这是核心）
 *
 *   audience = 'site'   → **全站公告** → 官网最顶部的滚动横幅（SiteNoticeBar）
 *   audience = 'member' → **用户公告** → 个人中心弹窗（NoticeModal）
 *
 * 两者**互不干扰**：一条公告只进一条通道。
 *
 * ⚠️ 为什么必须分流（踩过的坑，别再踩）：
 *    早先两条通道都吃"未读公告"、还共用一套已读 —— 弹窗先弹出来，
 *    用户一关就等于标记已读，通知条那边一看"这条读过了"就把自己取消，
 *    表现就是"通知条从来没出现过"。按受众分流之后，同一 id 只归一条通道管，
 *    就不会互相取消了。
 *
 * ---------------------------------------------------------------------------
 * 二、回复类通知
 *
 *   reply → 博客 / 论坛的回复。**不弹窗、页头也不提示**，
 *           必须登录并进到用户中心的「通知」里才看得到。
 *
 * ---------------------------------------------------------------------------
 * 三、已读状态
 *
 * 仍存在 localStorage。**回复通知的已读、公告的已读共用同一个 key**，
 * 因为一条通知只有一个 id，不存在冲突。
 *
 * 已读只在用户**主动关闭**时写入 —— 用户没关，就是还没看到。
 *
 * ⚠️ 存服务端要等后端做用户维度的已读接口，那时这一块整体替换即可。
 */

/** 公告受众：全站 / 用户 */
export type Audience = 'site' | 'member'

export interface Notice {
  id: string
  kind: 'announcement' | 'reply'
  /**
   * 受众（只有公告有）。
   *
   * ⚠️ 后端 `announcements` 表**暂时还没有这一列**（需求已写进
   *    `admin/BACKEND-TODO-announcement.md`）。所以这里是"字段可能缺失"的：
   *    **拿到就用，拿不到一律当 `site`**。
   *
   *    为什么降级到 `site` 而不是 `member`：弹窗会**打断**用户操作。
   *    万一字段缺失就当 member，一堆老公告会突然开始弹窗 —— 那是更糟的错。
   */
  audience: Audience
  title: string
  /** 列表里显示的一行摘要（也是横幅上滚动的文字） */
  text: string
  /** 详情页的正文段落 —— 有它才可点击 */
  body?: string[]
  /** 详情正文 HTML（公告详情接口给的；有它就意味着可点进详情） */
  bodyHtml?: string
  time: string
  /** 公告级别：普通 / 注意 / 严重 —— **只决定配色，不是受众** */
  level?: 'info' | 'warn' | 'critical'
}

const READ_KEY = 'nmnx:notice.v2'

// ---------------------------------------------------------------------------
// 公告：真接口
// ---------------------------------------------------------------------------

/** 后端 `/public/announcements` 的出参（snake_case） */
interface ApiAnnouncement {
  id: number
  title: string
  /** ⚠️ 后端补字段前这里是 undefined —— 见 Notice.audience 的说明 */
  audience?: string
  level?: string
  status?: string
  starts_at?: string | null
  ends_at?: string | null
  author?: { name: string } | null
  created_at?: string
  updated_at?: string
  body_html?: string
}

/**
 * 把后端的 `level` 映射成本地那两个值。
 *
 * 后端有三级（info / warning / critical），本地之前只区分
 * "要不要弹窗"两档 —— 现在弹窗改由 `audience` 决定，`level` **纯粹是配色**，
 * 所以这里保留三级，交给展示层决定颜色。
 */
function toLevel(raw?: string): Notice['level'] {
  if (raw === 'critical') return 'critical'
  if (raw === 'warning') return 'warn'

  return 'info'
}

/** 后端出参 → 本地形状 */
function toAnnouncement(item: ApiAnnouncement): Notice {
  return {
    id: String(item.id),
    kind: 'announcement',
    /*
     * 受众：拿到就用，拿不到当全站（理由见 Notice.audience 的注释）。
     * 认不出的值也当全站 —— 宁可少弹一次窗，不要乱弹。
     */
    audience: item.audience === 'member' ? 'member' : 'site',
    title: item.title,
    /*
     * 列表接口**不带正文**（省流量），所以摘要先拿不到。
     * 横幅滚动需要文字，这里退化成标题 —— 标题本身就够短、够读。
     * 等有「摘要」字段了再换。
     */
    text: item.title,
    /*
     * ⚠️ 这里**曾经恒为 `undefined`**，而 `noticeLink()` 判的是 `body?.length` ——
     *    两者一撞，结果是**所有真公告都点不进详情页**：
     *    列表上看着有链接样式，点了没反应（或者根本不显示为可点）。
     *
     *    修法：`body` 用**标题**兜（它至少保证"有内容可显示"），
     *    而"能不能点"改判 `bodyHtml`（列表接口**确实给了**这个字段，
     *    见下面那行）—— 见 `noticeLink()` 的注释。
     *
     *    为什么不在这里发详情请求：列表可能有十几条，逐条拉正文是
     *    十几次请求；详情页自己会去取（`/notices/{id}` 走 `fetchAnnouncement`）。
     */
    body: item.title,
    bodyHtml: item.body_html,
    time: (item.created_at ?? '').slice(0, 16).replace('T', ' '),
    level: toLevel(item.level),
  }
}

/**
 * 后端 `/public/announcements` 的原始数据。
 *
 * ⚠️ **不能在模块顶层调 `useAsyncData`** —— 它会抛 `NUXT_E1001`。
 *
 * 原因：本文件是**共享状态模块**（状态写在顶层、`useNotices()` 只负责 return），
 * 而模块顶层的代码跑在 **Nuxt 上下文之外**，`useAsyncData` 拿不到 Nuxt 实例。
 * 只有 Vue 的 `setup()`、Nuxt 插件、中间件里才有那个上下文。
 *
 * 所以改成**惰性初始化**：第一次有人调 `useNotices()`（一定是某个组件的 setup 里）
 * 时才真正请求，之后所有调用方共用同一份结果 —— 行为跟"顶层只取一次"完全一样。
 */
const fetched = ref<Notice[] | null>(null)
const fetchError = ref(false)
let fetching: Promise<void> | null = null

function ensureAnnouncements() {
  if (fetching) return fetching

  fetching = (async () => {
    try {
      const data = await apiRequest<{ items: ApiAnnouncement[] }>(
        '/api/v1/public/announcements?per_page=20',
      )

      fetched.value = (data.items ?? []).map(toAnnouncement)
    } catch {
      // 公告接口挂了不该拖垮整站：当成"没有公告"，页面照常
      fetchError.value = true
      fetched.value = []
    }
  })()

  return fetching
}

/** 公告列表（真数据）。没取到时是空数组 */
const announcements = computed<Notice[]>(() => fetched.value ?? [])

/** 接口失败的原因（给排障用，不在页面上展示） */
const announcementsError = computed(() => (fetchError.value ? '公告读取失败' : ''))

// ---------------------------------------------------------------------------
// 回复通知（**仍是占位**）
// ---------------------------------------------------------------------------

/*
 * ⚠️ 回复类通知还是写死的。
 *
 * 它需要的是**用户维度**的接口（"我收到的回复"），后端还没做 ——
 * 公告是公开数据所以能先接，回复不是。
 * 需求已记在 HANDOFF-face-wiring.md 的待办里。
 */
const replies = ref<Notice[]>([
  {
    id: 'rp-20261003-a',
    kind: 'reply',
    audience: 'member',
    title: '离线激活码换机器要走什么流程',
    text: '论坛 · 星河 回复了你',
    body: [
      '星河：直接在新机器上激活就行，旧机器会自动降为未激活状态，不需要先解绑。',
      '星河：不过如果旧机器还在跑实盘，建议先停掉再换，避免两边同时占着同一个席位。',
    ],
    time: '2 小时前',
  },
  {
    id: 'rp-20261002-b',
    kind: 'reply',
    audience: 'member',
    title: '点阵延迟 3ms 是怎么测出来的',
    text: '博客 · 收到 1 条新评论',
    body: [
      '匿名用户：文里的 3ms 是端到端延迟还是只统计了渲染那一段？',
      '你：端到端，从数据落库到点阵上出下一帧，采样方式是每 100ms 打一个包、连续打 10 分钟取 P95。',
    ],
    time: '昨天 21:40',
  },
  {
    id: 'rp-20260930-c',
    kind: 'reply',
    audience: 'member',
    title: '跟随端 2 台和 6 台的差距在哪里',
    text: '论坛 · 有人引用了你的回复',
    body: ['「…实测 2 台到 6 台的差异主要出现在同时开仓那一下，4 台以内基本看不出区别。」'],
    time: '09-30 16:12',
  },
])

// ---------------------------------------------------------------------------
// 已读
// ---------------------------------------------------------------------------
const readIds = ref<string[]>([])
let loaded = false

/** 幂等；只在客户端调用（SSR 没有 localStorage） */
function loadRead() {
  if (loaded || typeof localStorage === 'undefined') return
  loaded = true

  try {
    const raw = localStorage.getItem(READ_KEY)
    readIds.value = raw ? (JSON.parse(raw) as string[]) : []
  } catch {
    readIds.value = []
  }
}

function saveRead() {
  if (typeof localStorage === 'undefined') return

  try {
    localStorage.setItem(READ_KEY, JSON.stringify(readIds.value))
  } catch {
    // 存不进去就算这次不记，不影响浏览
  }
}

function markRead(id: string) {
  if (readIds.value.includes(id)) return
  readIds.value = [...readIds.value, id]
  saveRead()
}

/** 模板里直接调，读的是 readIds，所以已读变化会带动重渲染 */
const isRead = (n: Notice) => readIds.value.includes(n.id)

/**
 * 可点击的通知才有详情页；判断收在这里，模板里别各写各的。
 *
 * ## 这里修过一个"所有公告都点不进去"的 Bug
 *
 *   原来的判据是 `n.body?.length`，而 `toAnnouncement()` 里 `body` **恒为 `undefined`**
 *   （列表接口只给标题）—— 两者一撞，结果是**公告列表上每一条都不可点**。
 *
 * ## ⚠️ 为什么现在"公告一律可点"（而不是判有没有正文）
 *
 *   因为**列表接口根本不返回正文**（这是我在后端刻意的设计：
 *   正文可能很长，一页 20 条会把响应撑大 —— 见 `PublicAnnouncementController`
 *   的边界第 3 条）。
 *
 *   所以"这条有没有正文"在列表页**无从判断**。
 *   我一度想改成判 `bodyHtml` —— 那同样是错的（列表里根本没有这个字段，
 *   等于把 Bug 换个写法留住）。**正确做法是按"类型"判**：
 *   只要是公告，就一定能点进详情，正文由详情页自己去取
 *   （`/notices/{id}` 会调 `fetchAnnouncement`）。
 *
 * ## 为什么必须把 `kind` 判上
 *
 *   只有公告有详情页。回复通知（`kind: 'reply'`）走的是另一套东西，
 *   给它拼 `/notices/{id}` 会点进去 404。
 */
const noticeLink = (n: Notice) => (n.kind === 'announcement' ? `/notices/${n.id}` : '')

// ---------------------------------------------------------------------------
// 派生
// ---------------------------------------------------------------------------

/**
 * **全站公告** —— 顶部滚动横幅用（`SiteNoticeBar`）。
 *
 * 用户明确：同一时间只会有一条全站公告（后台发新的，旧的自动失效），
 * 所以这里只取最新的一条。
 */
const siteAnnouncements = computed(() =>
  announcements.value.filter((n) => n.audience === 'site'),
)

/** 横幅要显示的那条（最新的那条全站公告） */
const bannerNotice = computed(() => siteAnnouncements.value[0] ?? null)

/** **用户公告** —— 弹窗用（`NoticeModal`），登录后才弹 */
const memberAnnouncements = computed(() =>
  announcements.value.filter((n) => n.audience === 'member'),
)

/**
 * 弹窗要显示的那条：最新的未读**用户公告**。
 * 已读一条就顺延到下一条。
 *
 * ⚠️ 这里**故意不看 `level`** —— 以前是"warn 才弹"，现在弹不弹由
 * `audience` 决定，`level` 只管配色。两个概念别混。
 */
const latestUnread = computed(() => memberAnnouncements.value.find((n) => !isRead(n)) ?? null)

/**
 * 未读的**用户公告** —— 页头头像那个红点用的是它。
 *
 * 只算 `member`：`site` 类交给顶部横幅了，不该再在头像上重复提示。
 */
const unreadAnnouncements = computed(() =>
  memberAnnouncements.value.filter((n) => !isRead(n)),
)

const unreadReplies = computed(() => replies.value.filter((n) => !isRead(n)))

/** 用户中心「通知」用的：公告 + 回复混排 */
const notices = computed(() => [...announcements.value, ...replies.value])

/** 通知列表页用的 */
const noticeFeed = computed(() => [...announcements.value, ...replies.value])

/** 按 id 取一条，给详情页用 */
const findNotice = (id: string) => notices.value.find((n) => n.id === id) ?? null

const unreadTotal = computed(() => unreadAnnouncements.value.length + unreadReplies.value.length)

/** 本地已经记了多少条已读 */
const readCount = computed(() => readIds.value.length)

export function useNotices() {
  /*
   * 惰性拉一次公告（见 ensureAnnouncements 的说明）。
   *
   * 放在这里而不是模块顶层，是因为 `useNotices()` 一定是被某个组件在
   * `setup()` 里调用的 —— 那一刻才在 Nuxt 上下文内。
   * 幂等：第二次调用直接复用同一个 Promise，不会重复请求。
   */
  void ensureAnnouncements()

  return {
    // 数据
    announcements,
    replies,
    announcementsError,
    // 按受众分流（本轮核心）
    siteAnnouncements,
    bannerNotice,
    memberAnnouncements,
    // 未读
    latestUnread,
    unreadAnnouncements,
    unreadReplies,
    unreadTotal,
    readCount,
    // 已读
    isRead,
    markRead,
    loadRead,
    // 工具
    noticeLink,
    notices,
    noticeFeed,
    findNotice,
  }
}
