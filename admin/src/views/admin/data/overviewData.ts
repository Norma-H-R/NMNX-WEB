/**
 * 概览页的**页内死数据**（前端临时填充，不进数据库）
 *
 * ⚠️ 这个文件里的每一个数字都是**假的**，写在这里只有一个目的：
 *    让「概览」这个页面能看见版式与交互。它**不代表真实业务量**。
 *
 * 为什么不做成"调接口"：
 *   用户 2026-10-05 明确要求 —— 没有关联 API 的页面，后端由**另一条工具链**去写，
 *   这边只把页面做出来、用死数据填充，不要碰 core（不建表、不写 Seeder、不写接口）。
 *
 * 将来接线怎么改（**只改这一个文件，页面模板一行都不用动**）：
 *   把下面导出的常量换成 `await fetchOverview()` 之类的调用即可，
 *   字段名刻意与真实契约对齐（`value` / `delta` / `created_at`），
 *   所以页面里 `v-for` 的取字段方式不会变。
 *
 * ⚠️ **分页说明**：本页没有列表分页（它是聚合页）。有列表的两个页
 *    （文件库 / 审计）各自带分页 UI，见 `fileLibraryData.ts` / `auditData.ts`。
 *
 * @version 0.1.0
 * @since 2026-10-05
 */

/** 当前登录管理员名 —— ⚠️ 占位。真实身份要从 `/api/v1/admin/me` 来，接口就绪后替换 */
export const ADMIN_NAME = 'root'

/** 一张指标卡 */
export interface MetricCard {
  key: string
  label: string
  /** 总数 */
  value: number
  /** 近 7 天增量（正数=增长） */
  delta: number
  /** 卡片右下角那句补充说明 */
  hint: string
}

/** 六张指标卡。顺序就是页面上的顺序 */
export const METRICS: MetricCard[] = [
  { key: 'article', label: '文章', value: 128, delta: 6, hint: '含公告 24 篇' },
  { key: 'blog', label: '博客', value: 412, delta: 23, hint: '会员投稿 · 待审 9 篇' },
  { key: 'forum', label: '论坛帖', value: 1286, delta: 87, hint: '今日新帖 12' },
  { key: 'comment', label: '评论', value: 5420, delta: 312, hint: '含回复' },
  { key: 'member', label: '注册会员', value: 2318, delta: 45, hint: '近 30 天活跃 806' },
  { key: 'product', label: '产品', value: 12, delta: 1, hint: '其中 2 个停售' },
]

/**
 * 待处理提醒（金色，可点击跳转）。
 *
 * ⚠️ 这两个数字**刻意与筛选无关** —— 它表达的是"还有多少活没干"，
 *    跟着筛选变的话它就不是提醒了（这条约束和资格申请页那个红点是一致的）。
 */
export const PENDING = {
  /** 资格申请待处理数 → 跳 `/admin/trial-applications` */
  trialApplications: 7,
  /** 审计页的"重点标记"数（今天的修改 + 删除）→ 跳 `/admin/audit` */
  auditNotice: 23,
} as const

/** 趋势图的一个点 */
export interface TrendPoint {
  /** X 轴标签，形如 `10-05` */
  label: string
  /** 当天新增内容数（文章 + 博客 + 论坛帖） */
  created: number
}

/** 一个动态条目 */
export interface ActivityItem {
  id: number
  /** 谁做的 */
  actor: string
  /** 做了什么（动词） */
  verb: string
  /** 对什么做的 */
  target: string
  /** 发生在什么时候（ISO 8601） */
  at: string
}

// ── 生成用具：确定性伪随机（同一个种子每次结果一样，便于截图比对） ──

function makeRandom(seed: number): () => number {
  let state = seed >>> 0

  return () => {
    // 线性同余（Numerical Recipes 那组常数），够用且不引依赖
    state = (state * 1664525 + 1013904223) >>> 0

    return state / 0x1_0000_0000
  }
}

function pick(list: readonly string[], rnd: () => number, fallback = '—'): string {
  return list[Math.floor(rnd() * list.length)] ?? fallback
}

// ── 近 7 天趋势 ──

const TREND_SEED = [
  118, 142, 96, 165, 203, 157, 231,
] as const

export const TREND: TrendPoint[] = TREND_SEED.map((created, index) => {
  const date = new Date()
  // index 0 = 6 天前，index 6 = 今天（从左到右）
  date.setDate(date.getDate() - (TREND_SEED.length - 1 - index))

  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')

  return { label: `${month}-${day}`, created }
})

/** 趋势图的刻度上限（柱高按它算百分比，留 1 格余量让最高柱不顶格） */
export const TREND_MAX = Math.max(...TREND.map((point) => point.created))

// ── 最近动态（生成 108 条，页面只取前 8 展示） ──

const ACTORS = [
  'root', '林晚', '周叙', '陈屿', '苏行', '许知遥', '沈砚', '南山', '顾清和', '叶瑄',
  '陆含章', '温声', '裴然', '祁越', '江照', '钟离', '系统',
] as const

const EVENTS: readonly { verb: string, target: string }[] = [
  { verb: '发布了文章', target: '主控 EA 快速上手' },
  { verb: '更新了文章', target: '跟随端延迟实测报告' },
  { verb: '下架了文章', target: '旧版授权流程说明' },
  { verb: '审核通过了博客', target: '命名管道直驱的三个坑' },
  { verb: '驳回了博客', target: '一次失败的网格复盘' },
  { verb: '置顶了帖子', target: '如何看懂回测报告' },
  { verb: '删除了帖子', target: '出售账号（违规）' },
  { verb: '封禁了会员', target: 'NMX-U-000913' },
  { verb: '解除了禁言', target: 'NMX-U-001744' },
  { verb: '调整了角色权限', target: '论坛版主' },
  { verb: '新建了许可', target: 'NMX-L-2026-0431' },
  { verb: '吊销了许可', target: 'NMX-L-2025-1187' },
  { verb: '新增了产品', target: 'NMNX 跟随端 Pro' },
  { verb: '修改了产品价格', target: 'NMNX 主控 EA' },
  { verb: '通过了资格申请', target: '张工 · 观摩' },
  { verb: '上传了素材', target: '首页主视觉-深色版.webp' },
  { verb: '修改了分类', target: '策略与参数' },
  { verb: '登录了控制台', target: '控制台' },
] as const

const EVENT_COUNT = 108

/**
 * 动态流（按时间倒序）。
 *
 * 为什么生成 108 条而页面只用 8 条：
 *   概览只展示最新的 8 条，但将来接上真接口后，这个列表一定会带"查看全部"。
 *   数据源先按"完整列表"的形状给，页面自己 `slice` —— 这样加"查看全部"时不用改数据结构。
 */
export const ACTIVITIES: ActivityItem[] = (() => {
  const rnd = makeRandom(20261005)
  const list: ActivityItem[] = []

  for (let index = 0; index < EVENT_COUNT; index++) {
    const event = EVENTS[index % EVENTS.length] ?? EVENTS[0]
    if (!event) break

    // 越靠后（index 越大）越久以前 —— 保证"时间倒序"这件事天然成立
    const minutesBack = index * 37 + Math.floor(rnd() * 30)

    list.push({
      id: EVENT_COUNT - index,
      actor: pick(ACTORS, rnd, 'root'),
      verb: event.verb,
      target: event.target,
      at: new Date(Date.now() - minutesBack * 60_000).toISOString(),
    })
  }

  return list
})()

/** 概览页展示的动态条数 */
export const ACTIVITY_PREVIEW_COUNT = 8

/** 今天新增的内容总量（顶栏那句摘要用） */
export const TODAY_CREATED = TREND.at(-1)?.created ?? 0

// ══════════════════════════════════════════════════════════════════════
// 以下为 2026-10-05 新增的六组数据（用户要求"再丰富一点"）
//
// ⚠️ 全部同样是**页内死数据**，写在这里只为让版式与图表能看见。
//    字段名对齐真实契约（能直接算出这个数的那种），接线时只换数据源。
// ══════════════════════════════════════════════════════════════════════

// ── ① 今日增量（"今天发了多少篇、注册了多少人"） ──────────────────────

/** 今日新增的一项 */
export interface TodayDelta {
  /** 展示名 */
  label: string
  /** 今日新增数 */
  value: number
  /** 右侧补充说明 */
  hint: string
}

/**
 * 今日增量。
 *
 * 边界/注意：
 *   刻意做成**独立一列数字**而不是塞进上面的大卡 —— 上面那 6 张卡回答的是
 *   "一共有多少"，这里回答的是"今天动了多少"。两个问题不一样，
 *   混在一起会让人以为"总数只有两位数"。
 */
export const TODAY_DELTAS: TodayDelta[] = [
  { label: '文章', value: 6, hint: '含公告 2 篇' },
  { label: '博客', value: 23, hint: '待审 9 篇' },
  { label: '论坛帖', value: 87, hint: '回帖 214 条' },
  { label: '评论', value: 312, hint: '含回复' },
  { label: '注册会员', value: 45, hint: '较昨日 +8' },
  { label: '上传文件', value: 68, hint: '合计 412 MB' },
]

// ── ② 内容审核完成度（环形进度图） ────────────────────────────────────

/** 审核完成度：分子 = 已发布，分母 = 已发布 + 待审 */
export interface ReviewProgress {
  published: number
  pending: number
}

/**
 * 审核完成度。
 *
 * 边界/注意：
 *   页面自己算百分比（`published / (published + pending)`），**不在数据里存百分比** ——
 *   存了就会出现"分子分母改了、百分比忘了改"的对不上。
 */
export const REVIEW_PROGRESS: ReviewProgress = {
  published: 1712,
  pending: 89,
}

// ── ③ 内容类型占比（堆叠条） ──────────────────────────────────────────

/** 占比条的一项 */
export interface ContentShare {
  label: string
  value: number
  /** 该段的颜色（**取自站点配色**，不要用图表库默认那套红绿蓝） */
  color: string
}

/** 内容类型占比。顺序就是堆叠条从左到右的顺序 */
export const CONTENT_SHARES: ContentShare[] = [
  { label: '文章', value: 128, color: '#6ee7ff' },
  { label: '博客', value: 412, color: '#a78bfa' },
  { label: '论坛帖', value: 1286, color: '#5ee6a8' },
  { label: '评论', value: 5420, color: '#f2d18d' },
]

// ── ④ 栏目排行（横向条形） ────────────────────────────────────────────

/** 栏目排行的一项 */
export interface CategoryRank {
  name: string
  /** 评论数（排行依据） */
  comments: number
  /** 浏览量（次要指标，鼠标悬停时给） */
  views: number
}

/**
 * 栏目排行 Top 5（按评论数倒序）。
 *
 * 边界/注意：
 *   数据源里**刻意不排序** —— 排序由页面 `computed` 做（`sort` + `slice`）。
 *   在这里排好序，将来接了真接口（后端排的）会以为"数据本来就是有序的"，
 *   一旦后端换了排序，页面会跟着乱。
 */
export const CATEGORY_RANKS: CategoryRank[] = [
  { name: '策略与参数', comments: 862, views: 18420 },
  { name: '常见问题', comments: 604, views: 23180 },
  { name: '版本发布', comments: 388, views: 9640 },
  { name: '使用指南', comments: 296, views: 15230 },
  { name: '内部资料', comments: 74, views: 1860 },
  { name: '公告', comments: 41, views: 8720 },
]

/** 排行只取前几名 */
export const CATEGORY_RANK_TOP = 5

// ── ⑤ 产品资格发放（双向进度条） ──────────────────────────────────────

/**
 * 一个产品的资格发放情况。
 *
 * ⚠️ **这不是"付费"** —— 项目当前**没有任何订单 / 支付 / 金额表与代码**（全库检索确认）。
 *    这里展示的是「试用资格」的发放（`product_grants`），
 *    `granted` = 官方发放、`claimed` = 用户自助领取（对应表的 `source` 字段）。
 *    **付费数据等订单模块落地后再补**，届时另开一张卡，不要改这张的语义。
 */
export interface GrantRow {
  product: string
  /** 官方发放数（source = admin） */
  granted: number
  /** 用户自领数（source = self） */
  claimed: number
}

export const GRANT_ROWS: GrantRow[] = [
  { product: 'NMNX 主控 EA', granted: 128, claimed: 46 },
  { product: 'NMNX 跟随端 Pro', granted: 96, claimed: 62 },
  { product: 'NMNX 跟随端 Lite', granted: 54, claimed: 31 },
  { product: '回测数据工具', granted: 22, claimed: 8 },
]

// ── ⑥ 30 天趋势（面积图） ─────────────────────────────────────────────

/** 面积图的一个点 */
export interface TrendPoint30 {
  label: string
  value: number
}

/**
 * 30 天新增内容趋势。
 *
 * 边界/注意：
 *   用**确定性伪随机**生成（同一个种子每次一样），不是 `Math.random()` ——
 *   否则每次进页面图形都在变，截图没法比对、看起来像在抖动。
 *   整体给一个缓慢上升的走向（乘一个随 index 增长的系数），
 *   这样面积图看着有"趋势"，而不是一团噪声。
 */
export const TREND_30: TrendPoint30[] = (() => {
  const rnd = makeRandom(20261006)
  const days = 30
  const list: TrendPoint30[] = []

  for (let index = 0; index < days; index++) {
    const date = new Date()
    date.setDate(date.getDate() - (days - 1 - index))

    // 基线上扬 + 周末回落，再叠一点噪声 —— 比纯随机更像真实业务曲线
    const growth = 90 + index * 3.4
    const weekday = date.getDay()
    const weekendDip = weekday === 0 || weekday === 6 ? 0.72 : 1
    const noise = 0.82 + rnd() * 0.36

    const month = String(date.getMonth() + 1).padStart(2, '0')
    const day = String(date.getDate()).padStart(2, '0')

    list.push({
      label: `${month}-${day}`,
      value: Math.round(growth * weekendDip * noise),
    })
  }

  return list
})()

/** 面积图的峰值（页面按它把点归一化成 0~1 的坐标） */
export const TREND_30_MAX = Math.max(...TREND_30.map((point) => point.value))

// ── ⑦ 付费（**占位，不是数据**） ──────────────────────────────────────

/**
 * 付费指标的占位说明。
 *
 * ⚠️ **这里刻意不放任何数字。**
 *    全库检索确认：`core/app` 下**没有订单表、没有支付代码、没有金额字段**，
 *    `docs/requirements.md` 里也搜不到"付费 / 订单 / 支付"。
 *    用户 2026-10-05 原话："金融付费这个吧，后期会有的。先做站位表示就行"。
 *
 *    所以页面上只画一张**空的占位卡**，写明"待接入订单模块"，
 *    **绝不编一个数字** —— 那种数字最容易被当真拿去决策。
 *    订单模块落地后：把 `ready` 置 true、填上真实字段即可。
 */
export const PAID_METRIC = {
  ready: false,
  label: '付费转化',
  hint: '待接入订单模块',
} as const
