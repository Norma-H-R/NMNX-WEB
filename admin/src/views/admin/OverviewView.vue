<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { NTag } from 'naive-ui'
import {
  ACTIVITIES,
  ACTIVITY_PREVIEW_COUNT,
  ADMIN_NAME,
  CATEGORY_RANKS,
  CATEGORY_RANK_TOP,
  CONTENT_SHARES,
  GRANT_ROWS,
  METRICS,
  PAID_METRIC,
  PENDING,
  REVIEW_PROGRESS,
  TODAY_CREATED,
  TODAY_DELTAS,
  TREND_30,
  TREND_30_MAX,
} from './data/overviewData'
import { useCountUp } from './composables/useCountUp'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-overview' })

/**
 * 概览（控制台首页，模块 17 Stats）。
 *
 * ⚠️ **本页数据全部是页内死数据**（见 `./data/overviewData.ts`）。
 *    它**没有关联后端接口** —— 按用户 2026-10-05 的要求，
 *    这类页面只做前端与版式，后端由另一条工具链负责，这里不碰 `core/`。
 *    为了不让看的人误以为这些数字是真的，页头上挂了一枚「演示数据」标记
 *    （与 `docs/security.md` 第 6.7 节"界面上的写操作与真的写库必须一眼可辨"同一个道理）。
 *
 * 它是 `affix` 页：每次登录第一眼看到的就是它，所以版式优先、信息密度其次。
 *
 * 接线时怎么改：**只改 `./data/overviewData.ts` 一个文件**，
 * 本页模板与字段取法都不用动（字段名已按真实契约对齐）。
 */

const router = useRouter()

// ── 时钟：页头那句"当前时间" ──────────────────────────────────────────

const now = ref(new Date())
let timer = 0

onMounted(() => {
  // 30 秒一跳就够 —— 显示的是分钟级时间，每秒重算纯属浪费
  timer = window.setInterval(() => (now.value = new Date()), 30_000)
})

onBeforeUnmount(() => {
  window.clearInterval(timer)
})

const clockText = computed(() => {
  const date = now.value
  const pad = (n: number) => String(n).padStart(2, '0')
  const weekday = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][date.getDay()] ?? ''

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${weekday} ${pad(date.getHours())}:${pad(date.getMinutes())}`
})

// ── 指标卡 ────────────────────────────────────────────────────────────

/**
 * 指标卡数字滚动。
 *
 * ⚠️ `targets` 传**函数**而不是数组：数组字面量只在初始化那一次求值，
 *    将来接了真接口（数据异步到）数字就不会滚了。传函数才能跟数据变化。
 *    延迟 120ms 是留给外层入场动画的 —— 数字和卡片同时冲进来会很吵。
 */
const { values: metricValues } = useCountUp(
  () => METRICS.map((metric) => metric.value),
  { duration: 900, delay: 120 },
)

/** 今日增量那六个数也滚一下（同样的道理） */
const { values: todayValues } = useCountUp(
  () => TODAY_DELTAS.map((item) => item.value),
  { duration: 900, delay: 220 },
)

// ── ① 审核完成度（环形图） ─────────────────────────────────────────────

/** SVG 圆环几何：半径 52 → 周长 2πr；`r` 定死是为了让 dasharray 好算 */
const RING_R = 52
const RING_C = 2 * Math.PI * RING_R

/**
 * 已发布占比（0~1）。
 *
 * 边界/注意：
 *   分母为 0 时**返回 0**（而不是 NaN）—— 空库时 NaN 会让 `stroke-dashoffset`
 *   变成 "NaN"，整个圆环直接不渲染，而且是静默的。
 */
const reviewRatio = computed(() => {
  const { published, pending } = REVIEW_PROGRESS
  const total = published + pending

  return total <= 0 ? 0 : published / total
})

/** 百分比整数（显示在环心） */
const reviewPercent = computed(() => Math.round(reviewRatio.value * 100))

/** 圆环上"已画出来"的那一段长度 */
const ringDash = computed(() => RING_C * reviewRatio.value)

// ── ② 内容类型占比（堆叠条） ──────────────────────────────────────────

const shareTotal = computed(() =>
  CONTENT_SHARES.reduce((sum, item) => sum + item.value, 0),
)

const shareSegments = computed(() =>
  CONTENT_SHARES.map((item) => ({
    ...item,
    percent: shareTotal.value <= 0 ? 0 : (item.value / shareTotal.value) * 100,
  })),
)

// ── ③ 栏目排行（横向条形） ────────────────────────────────────────────

/** 排序只在这里做（数据源刻意不排序），取前 N */
const rankRows = computed(() =>
  [...CATEGORY_RANKS].sort((a, b) => b.comments - a.comments).slice(0, CATEGORY_RANK_TOP),
)

/** 条宽基准：第一名撑满 */
const rankCeiling = computed(() => Math.max(1, rankRows.value[0]?.comments ?? 1))

const rankPercent = (comments: number): number =>
  Math.round((comments / rankCeiling.value) * 100)

// ── ④ 产品资格发放（双向进度条） ──────────────────────────────────────

/**
 * 每个产品的发放情况，算出两段各自的宽度百分比。
 *
 * 边界/注意：
 *   `granted` 与 `claimed` 是**并列**不是包含关系（一个是官方发的、一个是自领的），
 *   所以基准取两者之和里最大的那一行 —— 这样各行之间的长度**可以横向比较**，
 *   而不是每行自己撑满（那样卡片一多就看不出谁多谁少）。
 */
const grantRows = computed(() => {
  const totals = GRANT_ROWS.map((row) => row.granted + row.claimed)
  const ceiling = Math.max(1, ...totals)

  return GRANT_ROWS.map((row) => {
    const granted = Math.round((row.granted / ceiling) * 100)
    const claimed = Math.round((row.claimed / ceiling) * 100)

    return {
      ...row,
      grantedPercent: granted,
      claimedPercent: claimed,
      total: row.granted + row.claimed,
    }
  })
})

// ── ⑤ 30 天趋势（面积图） ─────────────────────────────────────────────

/** 面积图视图框（SVG 用户坐标，与 CSS 像素解耦，靠 preserveAspectRatio 自适应） */
const AREA_W = 640
const AREA_H = 150

/**
 * 把 30 个点算成 SVG path。
 *
 * 边界/注意：
 *   1. `TREND_30_MAX` 为 0 时用 `Math.max(1, …)` 兜底 —— 否则除法出 Infinity，
 *      路径变成 "M NaN …"，浏览器**不报错、只是什么都不画**（静默失败）。
 *   2. 纵轴留 12% 顶部余量：让最高点不至于贴着上边缘，看着才像有"还有空间"。
 */
const areaGeometry = computed(() => {
  const ceiling = Math.max(1, TREND_30_MAX)
  const stepX = AREA_W / Math.max(1, TREND_30.length - 1)

  const points = TREND_30.map((point, index) => ({
    x: index * stepX,
    y: AREA_H - (point.value / ceiling) * AREA_H * 0.88 - AREA_H * 0.06,
  }))

  if (points.length === 0) {
    return { line: '', fill: '', points }
  }

  const line = points
    .map((point, index) => `${index === 0 ? 'M' : 'L'}${point.x.toFixed(1)},${point.y.toFixed(1)}`)
    .join(' ')

  const last = points[points.length - 1]
  const first = points[0]

  // 闭合到右下 → 左下，形成填充区域。两个端点都要判空（TS 的 noUncheckedIndexedAccess）
  const fill =
    last && first ? `${line} L${last.x.toFixed(1)},${AREA_H} L${first.x.toFixed(1)},${AREA_H} Z` : ''

  return { line, fill, points }
})

/** 面积图上要打点的位置：第一个、最后一个、以及峰值那天 */
const areaMarkers = computed(() => {
  const { points } = areaGeometry.value
  if (points.length === 0) return []

  let peakIndex = 0
  TREND_30.forEach((point, index) => {
    const peak = TREND_30[peakIndex]
    if (peak && point.value > peak.value) peakIndex = index
  })

  const indexes = [...new Set([0, peakIndex, points.length - 1])]

  return indexes
    .map((index) => {
      const point = points[index]
      const source = TREND_30[index]
      return point && source ? { ...point, label: source.label, value: source.value } : null
    })
    .filter((item): item is NonNullable<typeof item> => item !== null)
})

// ── 最近动态 ──────────────────────────────────────────────────────────

/** 相对时间："12 分钟前"。比绝对时间更适合动态流 —— 一眼看出"新不新" */
function relativeTime(iso: string): string {
  const diff = Date.now() - new Date(iso).getTime()

  if (Number.isNaN(diff)) return '—'
  if (diff < 60_000) return '刚刚'

  const minutes = Math.floor(diff / 60_000)
  if (minutes < 60) return `${minutes} 分钟前`

  const hours = Math.floor(minutes / 60)
  if (hours < 24) return `${hours} 小时前`

  return `${Math.floor(hours / 24)} 天前`
}

const activities = computed(() => ACTIVITIES.slice(0, ACTIVITY_PREVIEW_COUNT))

// ── 待处理跳转 ────────────────────────────────────────────────────────

function goTrialApplications(): void {
  void router.push({ name: 'admin-trial' })
}

/**
 * 跳到审计页，并**直接落在「重点标记」**上。
 *
 * ⚠️ 必须显式带 query：不带的话会落到「全部」——
 *    因为"改了 23 处"这个提醒**本来就是在说重点那批**，
 *    跳过去却要用户再点一下"重点标记"，等于没说清。
 *    （第一次实测时它看着是对的，其实是 KeepAlive 缓存了上一次点的 Tab，
 *     刷新一次就露馅了 —— 这类"靠缓存偶然正确"的行为必须落成显式参数。）
 */
function goAudit(): void {
  void router.push({ name: 'admin-audit', query: { level: 'notice' } })
}

/** 页头那句摘要：把今天的量、待办的量压成一行 */
const summaryText = computed(
  () => `今日新增内容 ${TODAY_CREATED} 条 · 资格申请待处理 ${PENDING.trialApplications} 条 · 重点操作 ${PENDING.auditNotice} 处`,
)

// ── 大数字千分位 ──────────────────────────────────────────────────────

/** 统一走 `toLocaleString` —— 手拼千分位迟早会在负数/小数上出错 */
function num(value: number): string {
  return value.toLocaleString('zh-CN')
}
</script>

<template>
  <section class="module">
    <!-- ── 欢迎带 ───────────────────────────────────────────── -->
    <header class="hero">
      <div class="hero__text">
        <p class="hero__eyebrow">控制台概览</p>
        <h1 class="hero__title">
          {{ ADMIN_NAME }}，欢迎回来
          <n-tag size="tiny" :bordered="false" round class="hero__tag">演示数据</n-tag>
        </h1>
        <p class="hero__sub">{{ summaryText }}</p>
      </div>

      <div class="hero__clock">
        <span class="hero__clock-label">当前时间</span>
        <span class="hero__clock-value">{{ clockText }}</span>
      </div>
    </header>

    <!-- ── 指标卡组 ─────────────────────────────────────────── -->
    <div class="metrics">
      <article
        v-for="(metric, index) in METRICS"
        :key="metric.key"
        class="metric"
        :style="{ '--i': index }"
      >
        <span class="metric__label">{{ metric.label }}</span>
        <strong class="metric__value">{{ num(metricValues[index] ?? 0) }}</strong>
        <span class="metric__delta" :class="{ 'is-zero': metric.delta === 0 }">
          近 7 天 +{{ metric.delta }}
        </span>
        <span class="metric__hint">{{ metric.hint }}</span>
      </article>

      <!--
        ⚠️ 付费指标是**占位卡**，不是数据卡。
        项目当前没有任何订单/支付/金额表（全库检索确认），
        所以这里刻意**不显示任何数字** —— 编一个出来最容易被当真拿去决策。
        订单模块落地后把 PAID_METRIC.ready 置 true 并填真实字段即可。
      -->
      <article class="metric metric--placeholder" :style="{ '--i': METRICS.length }">
        <span class="metric__label">{{ PAID_METRIC.label }}</span>
        <strong class="metric__value metric__value--none">—</strong>
        <span class="metric__hint">{{ PAID_METRIC.hint }}</span>
        <span class="metric__badge">占位</span>
      </article>
    </div>

    <!-- ── 待处理提醒条（金色） ─────────────────────────────── -->
    <div class="alerts">
      <button class="alert" type="button" @click="goTrialApplications">
        <span class="alert__dot" aria-hidden="true" />
        <span class="alert__text">
          <b>{{ PENDING.trialApplications }}</b> 条资格申请待处理
        </span>
        <span class="alert__go" aria-hidden="true">›</span>
      </button>

      <button class="alert" type="button" @click="goAudit">
        <span class="alert__dot" aria-hidden="true" />
        <span class="alert__text">
          今天有 <b>{{ PENDING.auditNotice }}</b> 处修改与删除
        </span>
        <span class="alert__go" aria-hidden="true">›</span>
      </button>
    </div>

    <!-- ── 今日增量 ─────────────────────────────────────────── -->
    <section class="panel panel--strip">
      <header class="panel__head">
        <h2 class="panel__title">今日新增</h2>
        <span class="panel__hint">按内容类型分列 · 与上方总数是两个问题</span>
      </header>

      <div class="deltas">
        <div
          v-for="(item, index) in TODAY_DELTAS"
          :key="item.label"
          class="delta"
          :style="{ '--i': index }"
        >
          <span class="delta__value">{{ num(todayValues[index] ?? 0) }}</span>
          <span class="delta__label">{{ item.label }}</span>
          <span class="delta__hint">{{ item.hint }}</span>
        </div>
      </div>
    </section>

    <!-- ── 图表区（全部手写 SVG / CSS，不引图表库） ───────────── -->
    <div class="charts">
      <!-- ① 审核完成度：环形进度 -->
      <section class="panel panel--ring">
        <header class="panel__head">
          <h2 class="panel__title">内容审核完成度</h2>
          <span class="panel__hint">已发布 ÷（已发布 + 待审）</span>
        </header>

        <div class="ring">
          <svg class="ring__svg" viewBox="0 0 120 120" role="img" :aria-label="`完成度 ${reviewPercent}%`">
            <!-- 轨道 -->
            <circle class="ring__track" cx="60" cy="60" :r="RING_R" />
            <!--
              进度弧：靠 stroke-dasharray 只画一段。
              `rotate(-90)` 是把起点从 3 点钟挪到 12 点钟（否则从右边开始画，不像进度环）。
            -->
            <circle
              class="ring__value"
              cx="60"
              cy="60"
              :r="RING_R"
              :stroke-dasharray="`${ringDash} ${RING_C}`"
              transform="rotate(-90 60 60)"
            />
          </svg>

          <div class="ring__center">
            <span class="ring__percent">{{ reviewPercent }}<i>%</i></span>
            <span class="ring__caption">已发布</span>
          </div>
        </div>

        <div class="ring__legend">
          <span><i class="dot dot--cyan" />已发布 {{ num(REVIEW_PROGRESS.published) }}</span>
          <span><i class="dot dot--gold" />待审 {{ num(REVIEW_PROGRESS.pending) }}</span>
        </div>
      </section>

      <!-- ② 内容类型占比：堆叠条 -->
      <section class="panel">
        <header class="panel__head">
          <h2 class="panel__title">内容类型占比</h2>
          <span class="panel__hint">合计 {{ num(shareTotal) }} 条</span>
        </header>

        <div class="stack">
          <div
            v-for="(segment, index) in shareSegments"
            :key="segment.label"
            class="stack__seg"
            :style="{
              '--w': `${segment.percent}%`,
              '--c': segment.color,
              '--i': index,
            }"
            :title="`${segment.label} ${num(segment.value)} 条（${segment.percent.toFixed(1)}%）`"
          />
        </div>

        <ul class="legend">
          <li v-for="segment in shareSegments" :key="segment.label" class="legend__item">
            <i class="dot" :style="{ background: segment.color }" />
            <span class="legend__name">{{ segment.label }}</span>
            <span class="legend__value">{{ num(segment.value) }}</span>
            <span class="legend__pct">{{ segment.percent.toFixed(1) }}%</span>
          </li>
        </ul>
      </section>

      <!-- ③ 栏目排行：横向条形 -->
      <section class="panel">
        <header class="panel__head">
          <h2 class="panel__title">栏目排行 Top {{ CATEGORY_RANK_TOP }}</h2>
          <span class="panel__hint">按评论数</span>
        </header>

        <ul class="ranks">
          <li
            v-for="(row, index) in rankRows"
            :key="row.name"
            class="rank"
            :style="{ '--i': index }"
            :title="`浏览量 ${num(row.views)}`"
          >
            <span class="rank__no">{{ String(index + 1).padStart(2, '0') }}</span>
            <span class="rank__name">{{ row.name }}</span>
            <span class="rank__track">
              <span class="rank__bar" :style="{ width: `${rankPercent(row.comments)}%` }" />
            </span>
            <span class="rank__value">{{ num(row.comments) }}</span>
          </li>
        </ul>
      </section>

      <!-- ④ 产品资格发放：双向进度条 -->
      <section class="panel">
        <header class="panel__head">
          <h2 class="panel__title">试用资格发放</h2>
          <span class="panel__hint">⚠️ 不是付费数据</span>
        </header>

        <ul class="grants">
          <li v-for="(row, index) in grantRows" :key="row.product" class="grant" :style="{ '--i': index }">
            <div class="grant__top">
              <span class="grant__name">{{ row.product }}</span>
              <span class="grant__total">{{ num(row.total) }}</span>
            </div>
            <span class="grant__track">
              <span class="grant__bar grant__bar--granted" :style="{ width: `${row.grantedPercent}%` }" />
              <span class="grant__bar grant__bar--claimed" :style="{ width: `${row.claimedPercent}%` }" />
            </span>
            <div class="grant__foot">
              <span><i class="dot dot--cyan" />官方 {{ row.granted }}</span>
              <span><i class="dot dot--violet" />自领 {{ row.claimed }}</span>
            </div>
          </li>
        </ul>
      </section>

      <!-- ⑤ 30 天趋势：面积图（横跨整行） -->
      <section class="panel panel--wide">
        <header class="panel__head">
          <h2 class="panel__title">近 30 天新增内容</h2>
          <span class="panel__hint">文章 + 博客 + 论坛帖 · 峰值 {{ num(TREND_30_MAX) }}</span>
        </header>

        <svg
          class="area"
          :viewBox="`0 0 ${AREA_W} ${AREA_H}`"
          preserveAspectRatio="none"
          role="img"
          aria-label="近 30 天新增内容趋势"
        >
          <defs>
            <linearGradient id="area-fill" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="#6ee7ff" stop-opacity="0.34" />
              <stop offset="100%" stop-color="#6ee7ff" stop-opacity="0" />
            </linearGradient>
          </defs>

          <!-- 三条基准横线：给数值一个参照，不然面积图是悬浮的 -->
          <line
            v-for="n in 3"
            :key="n"
            class="area__grid"
            x1="0"
            :x2="AREA_W"
            :y1="(AREA_H / 4) * n"
            :y2="(AREA_H / 4) * n"
          />

          <path class="area__fill" :d="areaGeometry.fill" />
          <path class="area__line" :d="areaGeometry.line" />

          <circle
            v-for="marker in areaMarkers"
            :key="marker.label"
            class="area__dot"
            :cx="marker.x"
            :cy="marker.y"
            r="3"
          >
            <title>{{ marker.label }} · {{ marker.value }}</title>
          </circle>
        </svg>

        <div class="area__axis">
          <span>{{ TREND_30[0]?.label }}</span>
          <span>{{ TREND_30[TREND_30.length - 1]?.label }}</span>
        </div>
      </section>
    </div>

    <!-- ── 动态流 ───────────────────────────────────────────── -->
    <div class="columns">
      <section class="panel panel--wide">
        <header class="panel__head">
          <h2 class="panel__title">最近动态</h2>
          <span class="panel__hint">最新 {{ activities.length }} 条</span>
        </header>

        <ul class="feed">
          <li v-for="item in activities" :key="item.id" class="feed__item">
            <span class="feed__actor">{{ item.actor }}</span>
            <span class="feed__verb">{{ item.verb }}</span>
            <span class="feed__target">{{ item.target }}</span>
            <span class="feed__time">{{ relativeTime(item.at) }}</span>
          </li>
        </ul>
      </section>
    </div>
  </section>
</template>

<style scoped>
.module {
  max-width: 1320px;
}

/* ── 欢迎带 ─────────────────────────────────────────────────────── */

.hero {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 20px;
  margin-bottom: 18px;
}

.hero__eyebrow {
  font-size: 11px;
  letter-spacing: 0.22em;
  color: #6ee7ff;
  text-transform: uppercase;
}

.hero__title {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 8px;
  font-size: 22px;
  font-weight: 600;
  color: #e9ecf5;
}

.hero__tag {
  --n-text-color: #a9b1c6;
  background: rgba(255, 255, 255, 0.06);
  font-size: 10.5px;
  font-weight: 400;
}

.hero__sub {
  margin-top: 8px;
  font-size: 12.5px;
  line-height: 1.7;
  color: #8b93a7;
}

.hero__clock {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
  flex: none;
  padding-top: 4px;
}

.hero__clock-label {
  font-size: 10.5px;
  letter-spacing: 0.18em;
  color: #7c849b;
}

.hero__clock-value {
  font-family: ui-monospace, Consolas, monospace;
  font-size: 13px;
  color: #a9b1c6;
}

/* ── 指标卡 ─────────────────────────────────────────────────────── */

/*
 * 指标卡排布：**3 列 × 2 行**。
 *
 * 为什么不用 `auto-fit minmax(...)` 让它自己排：
 *   6 张卡在常见的 1000px 内容宽下会排成"5 + 1"—— 第二行孤零零一张，
 *   看着像没做完。固定 3 列就是规整的 3×2；屏幕很宽时再摊成一行 6 张。
 */
.metrics {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}

@media (min-width: 1500px) {
  .metrics {
    grid-template-columns: repeat(6, minmax(0, 1fr));
  }
}

.metric {
  display: flex;
  flex-direction: column;
  gap: 3px;
  padding: 14px 16px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
  transition: border-color 0.16s ease, background-color 0.16s ease;
}

.metric:hover {
  border-color: rgba(110, 231, 255, 0.28);
  background: #0c1020;
}

.metric__label {
  font-size: 12px;
  color: #7c849b;
}

.metric__value {
  font-size: 25px;
  font-weight: 600;
  line-height: 1.2;
  color: #e9ecf5;
}

.metric__delta {
  font-size: 11px;
  color: #6ee7ff;
}

.metric__delta.is-zero {
  color: #7c849b;
}

.metric__hint {
  margin-top: 2px;
  font-size: 11px;
  color: #7c849b;
}

/* ── 待处理提醒条 ───────────────────────────────────────────────── */

.alerts {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 12px;
}

.alert {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 9px 14px;
  border: 1px solid rgba(242, 209, 141, 0.3);
  border-radius: 8px;
  background: rgba(242, 209, 141, 0.08);
  color: #f2d18d;
  font-size: 12.5px;
  cursor: pointer;
  transition: background-color 0.16s ease, border-color 0.16s ease;
}

.alert:hover {
  border-color: rgba(242, 209, 141, 0.55);
  background: rgba(242, 209, 141, 0.14);
}

.alert:focus-visible {
  outline: 1px solid rgba(242, 209, 141, 0.7);
  outline-offset: 2px;
}

.alert__dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #f2d18d;
  flex: none;
}

.alert__text b {
  font-size: 14px;
  font-weight: 600;
}

.alert__go {
  margin-left: 2px;
  font-size: 15px;
  line-height: 1;
  opacity: 0.7;
  transition: transform 0.16s ease;
}

.alert:hover .alert__go {
  transform: translateX(3px);
}

/* ── 两栏 ───────────────────────────────────────────────────────── */

.columns {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
  gap: 12px;
  margin-top: 14px;
}

.panel {
  padding: 16px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
}

.panel__head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 16px;
}

.panel__title {
  font-size: 14px;
  font-weight: 600;
  color: #e9ecf5;
}

.panel__hint {
  font-size: 11px;
  color: #7c849b;
}

/* ── 柱状图 ─────────────────────────────────────────────────────── */

.chart {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 8px;
  height: 190px;
}

.chart__col {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  flex: 1;
  height: 100%;
}

.chart__bar {
  width: 100%;
  max-width: 34px;
  min-height: 4px;
  border-radius: 4px 4px 2px 2px;
  background: linear-gradient(180deg, #6ee7ff 0%, rgba(110, 231, 255, 0.22) 100%);
  transition: filter 0.16s ease;
}

.chart__col:hover .chart__bar {
  filter: brightness(1.25);
}

.chart__label {
  font-size: 10.5px;
  color: #7c849b;
}

/* 悬停才出现的数值 —— 平时不写数字，图才干净 */
.chart__tip {
  position: absolute;
  bottom: calc(100% - 22px);
  padding: 2px 7px;
  border: 1px solid rgba(110, 231, 255, 0.35);
  border-radius: 5px;
  background: #0e1120;
  color: #8beeff;
  font-size: 11px;
  opacity: 0;
  transform: translateY(4px);
  transition: opacity 0.16s ease, transform 0.16s ease;
  pointer-events: none;
}

.chart__col:hover .chart__tip {
  opacity: 1;
  transform: translateY(0);
}

/* ── 动态流 ─────────────────────────────────────────────────────── */

.feed {
  margin: 0;
  padding: 0;
  list-style: none;
}

.feed__item {
  display: flex;
  align-items: baseline;
  gap: 7px;
  padding: 7px 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  font-size: 12.5px;
}

.feed__item:last-child {
  border-bottom: none;
}

.feed__actor {
  flex: none;
  color: #e9ecf5;
}

.feed__verb {
  flex: none;
  color: #7c849b;
}

.feed__target {
  flex: 1;
  min-width: 0;
  color: #a9b1c6;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.feed__time {
  flex: none;
  font-size: 11px;
  color: #7c849b;
}

/* ══════════════════════════════════════════════════════════════════════
   2026-10-05 新增：今日增量 / 五张图表 / 入场动效
   ══════════════════════════════════════════════════════════════════════ */

/* ── 今日增量 ───────────────────────────────────────────────────── */

.panel--strip {
  margin-top: 12px;
}

.deltas {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 10px;
}

.delta {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 10px 12px;
  border-left: 2px solid rgba(110, 231, 255, 0.28);
  border-radius: 0 6px 6px 0;
  background: rgba(255, 255, 255, 0.02);
  transition: background-color 0.16s ease, border-color 0.16s ease;
}

.delta:hover {
  border-left-color: #6ee7ff;
  background: rgba(110, 231, 255, 0.06);
}

.delta__value {
  font-family: ui-monospace, Consolas, monospace;
  font-size: 19px;
  font-weight: 600;
  line-height: 1.2;
  color: #e9ecf5;
}

.delta__label {
  font-size: 12px;
  color: #a9b1c6;
}

.delta__hint {
  font-size: 10.5px;
  color: #7c849b;
}

/* ── 图表区：两列网格，面积图与动态流横跨整行 ───────────────────── */

.charts {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
  margin-top: 14px;
}

.panel--wide {
  grid-column: 1 / -1;
}

/* ── ① 环形进度 ─────────────────────────────────────────────────── */

.ring {
  position: relative;
  width: 168px;
  height: 168px;
  margin: 4px auto 14px;
}

.ring__svg {
  width: 100%;
  height: 100%;
  /* 从 12 点方向开始画（见模板里的 rotate） */
  transform: rotate(0deg);
}

.ring__track {
  fill: none;
  stroke: rgba(255, 255, 255, 0.07);
  stroke-width: 9;
}

.ring__value {
  fill: none;
  stroke: #6ee7ff;
  stroke-width: 9;
  stroke-linecap: round;
  filter: drop-shadow(0 0 6px rgba(110, 231, 255, 0.45));
  /* 入场：弧长从 0 画到目标（用 dashoffset 从整圈退到 0） */
  animation: ring-draw 0.8s cubic-bezier(0.22, 1, 0.36, 1) 0.15s backwards;
}

@keyframes ring-draw {
  from {
    stroke-dashoffset: 200;
    opacity: 0;
  }
  to {
    stroke-dashoffset: 0;
    opacity: 1;
  }
}

.ring__center {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
}

.ring__percent {
  font-family: ui-monospace, Consolas, monospace;
  font-size: 30px;
  font-weight: 600;
  line-height: 1;
  color: #e9ecf5;
}

.ring__percent i {
  font-size: 14px;
  font-style: normal;
  color: #7c849b;
}

.ring__caption {
  font-size: 11px;
  color: #7c849b;
}

.ring__legend {
  display: flex;
  justify-content: center;
  gap: 18px;
  font-size: 11.5px;
  color: #a9b1c6;
}

/* ── ② 堆叠条 ───────────────────────────────────────────────────── */

.stack {
  display: flex;
  height: 14px;
  margin-bottom: 16px;
  border-radius: 7px;
  overflow: hidden;
  background: rgba(255, 255, 255, 0.04);
}

.stack__seg {
  width: var(--w);
  background: var(--c);
  opacity: 0.85;
  /* 每段错开 60ms 展开 */
  animation: seg-grow 0.7s cubic-bezier(0.22, 1, 0.36, 1) calc(0.2s + var(--i) * 60ms) backwards;
  transition: opacity 0.16s ease;
}

.stack__seg:hover {
  opacity: 1;
}

@keyframes seg-grow {
  from {
    width: 0;
  }
}

.legend {
  margin: 0;
  padding: 0;
  list-style: none;
}

.legend__item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  font-size: 12px;
}

.legend__item:last-child {
  border-bottom: none;
}

.legend__name {
  color: #a9b1c6;
}

.legend__value {
  margin-left: auto;
  font-family: ui-monospace, Consolas, monospace;
  color: #e9ecf5;
}

.legend__pct {
  width: 46px;
  text-align: right;
  font-size: 11px;
  color: #7c849b;
}

/* ── ③ 栏目排行 ─────────────────────────────────────────────────── */

.ranks {
  margin: 0;
  padding: 0;
  list-style: none;
}

.rank {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 7px 0;
  font-size: 12px;
}

.rank__no {
  width: 20px;
  flex: none;
  font-family: ui-monospace, Consolas, monospace;
  font-size: 11px;
  color: #7c849b;
}

.rank__name {
  width: 84px;
  flex: none;
  color: #a9b1c6;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.rank__track {
  flex: 1;
  min-width: 0;
  height: 6px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.05);
  overflow: hidden;
}

.rank__bar {
  display: block;
  height: 100%;
  border-radius: 3px;
  background: linear-gradient(90deg, #6ee7ff, rgba(110, 231, 255, 0.4));
  animation: bar-grow 0.7s cubic-bezier(0.22, 1, 0.36, 1) calc(0.2s + var(--i) * 60ms) backwards;
}

@keyframes bar-grow {
  from {
    width: 0;
  }
}

.rank__value {
  width: 52px;
  flex: none;
  text-align: right;
  font-family: ui-monospace, Consolas, monospace;
  color: #e9ecf5;
}

/* ── ④ 资格发放双向条 ───────────────────────────────────────────── */

.grants {
  margin: 0;
  padding: 0;
  list-style: none;
}

.grant {
  padding: 8px 0;
}

.grant__top {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 5px;
}

.grant__name {
  font-size: 12px;
  color: #a9b1c6;
}

.grant__total {
  font-family: ui-monospace, Consolas, monospace;
  font-size: 12px;
  color: #e9ecf5;
}

.grant__track {
  display: flex;
  gap: 2px;
  height: 8px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.04);
  overflow: hidden;
}

.grant__bar {
  display: block;
  height: 100%;
  animation: bar-grow 0.7s cubic-bezier(0.22, 1, 0.36, 1) calc(0.2s + var(--i) * 60ms) backwards;
}

.grant__bar--granted {
  background: linear-gradient(90deg, #6ee7ff, rgba(110, 231, 255, 0.5));
  border-radius: 4px 0 0 4px;
}

.grant__bar--claimed {
  background: linear-gradient(90deg, rgba(167, 139, 250, 0.75), #a78bfa);
  border-radius: 0 4px 4px 0;
}

.grant__foot {
  display: flex;
  gap: 14px;
  margin-top: 5px;
  font-size: 10.5px;
  color: #7c849b;
}

/* ── ⑤ 面积图 ───────────────────────────────────────────────────── */

.area {
  display: block;
  width: 100%;
  height: 150px;
  overflow: visible;
}

.area__grid {
  stroke: rgba(255, 255, 255, 0.05);
  stroke-width: 1;
  /* 纵轴被 preserveAspectRatio="none" 拉伸，所以线宽得用 vector-effect 锁住 */
  vector-effect: non-scaling-stroke;
}

.area__fill {
  fill: url(#area-fill);
  animation: fade-in 0.7s ease 0.45s backwards;
}

/*
 * 描边生长：dasharray 设成一个足够大的值（超过路径长度），
 * 再从 offset=2000 收到 0。用大常数而不是真实长度 —— 真实长度要在
 * 运行时量（`getTotalLength()`），那就要在 DOM 就绪后再算一次，不值当。
 */
.area__line {
  fill: none;
  stroke: #6ee7ff;
  stroke-width: 1.6;
  vector-effect: non-scaling-stroke;
  stroke-linejoin: round;
  stroke-linecap: round;
  stroke-dasharray: 2000;
  animation: line-draw 1.1s cubic-bezier(0.22, 1, 0.36, 1) 0.3s backwards;
}

@keyframes line-draw {
  from {
    stroke-dashoffset: 2000;
  }
  to {
    stroke-dashoffset: 0;
  }
}

@keyframes fade-in {
  from {
    opacity: 0;
  }
}

.area__dot {
  fill: #0a0c15;
  stroke: #6ee7ff;
  stroke-width: 1.6;
  vector-effect: non-scaling-stroke;
  animation: fade-in 0.4s ease 1.15s backwards;
}

.area__axis {
  display: flex;
  justify-content: space-between;
  margin-top: 6px;
  font-family: ui-monospace, Consolas, monospace;
  font-size: 10.5px;
  color: #7c849b;
}

/* ── 小圆点 / 图标 ──────────────────────────────────────────────── */

.dot {
  display: inline-block;
  width: 7px;
  height: 7px;
  margin-right: 5px;
  border-radius: 50%;
  vertical-align: 1px;
}

.dot--cyan {
  background: #6ee7ff;
}

.dot--gold {
  background: #f2d18d;
}

.dot--violet {
  background: #a78bfa;
}

/* ── 指标卡：付费占位卡 ─────────────────────────────────────────── */

.metric--placeholder {
  position: relative;
  border-style: dashed;
  border-color: rgba(242, 209, 141, 0.28);
  background: repeating-linear-gradient(
    -45deg,
    rgba(242, 209, 141, 0.03) 0 8px,
    transparent 8px 16px
  );
}

.metric__value--none {
  color: #7c849b;
}

.metric__badge {
  position: absolute;
  top: 10px;
  right: 12px;
  padding: 1px 7px;
  border: 1px solid rgba(242, 209, 141, 0.35);
  border-radius: 99px;
  font-size: 10px;
  color: #f2d18d;
}

/* ══════════════════════════════════════════════════════════════════════
   入场动效（用户要求"有一个加载的动效进来"）
   ══════════════════════════════════════════════════════════════════════ */

/*
 * 面板分节奏入场：欢迎带 → 指标卡 → 增量 → 图表 → 动态流。
 * 用 `backwards` 而不是 `both`：动画结束就交还给自身样式，
 * 免得留下 transform 影响 hover 的位移（这条在别处已经踩过）。
 */
.module > * {
  animation: rise-in 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.module > *:nth-child(1) { animation-delay: 0s; }
.module > *:nth-child(2) { animation-delay: 80ms; }
.module > *:nth-child(3) { animation-delay: 160ms; }
.module > *:nth-child(4) { animation-delay: 230ms; }
.module > *:nth-child(5) { animation-delay: 300ms; }
.module > *:nth-child(6) { animation-delay: 360ms; }

@keyframes rise-in {
  from {
    opacity: 0;
    transform: translateY(8px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

/* 指标卡逐张入场（比容器再往内一层，错开 60ms） */
.metric {
  animation: rise-in 0.45s cubic-bezier(0.22, 1, 0.36, 1) calc(0.1s + var(--i) * 60ms) backwards;
}

.delta {
  animation: rise-in 0.45s cubic-bezier(0.22, 1, 0.36, 1) calc(0.25s + var(--i) * 50ms) backwards;
}

/* 卡片 hover 浮起 —— 用户要"动效"，这是成本最低、感知最强的一处 */
.metric:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 20px -10px rgba(110, 231, 255, 0.5);
}

.metric {
  transition:
    border-color 0.16s ease,
    background-color 0.16s ease,
    transform 0.16s ease,
    box-shadow 0.16s ease;
}

@media (max-width: 1240px) {
  .deltas {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 1080px) {
  .columns {
    grid-template-columns: minmax(0, 1fr);
  }

  .charts {
    grid-template-columns: minmax(0, 1fr);
  }
}

/*
 * ⚠️ 降级分支必须"直接出终态"，而不是"把时长改成 0.01ms"。
 *    对这几张图来说，`stroke-dashoffset` 停在 from 值 = **图是空的**，
 *    所以这里用 `animation: none` 让元素完全按自身样式渲染（也就是画满）。
 */
@media (prefers-reduced-motion: reduce) {
  .metric,
  .alert,
  .chart__tip,
  .alert__go,
  .delta {
    transition: none;
  }

  .module > *,
  .metric,
  .delta,
  .ring__value,
  .stack__seg,
  .rank__bar,
  .grant__bar,
  .area__fill,
  .area__line,
  .area__dot {
    animation: none;
  }

  .metric:hover {
    transform: none;
  }
}
</style>
