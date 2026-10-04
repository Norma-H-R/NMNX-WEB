<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { fetchReports } from '~/composables/useReports'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 回测报告（/reports）—— **数据来自接口**。
 *
 * 此前那 12 份是 `useReports.ts` 用固定种子现造的（页面上全是编的数字）。
 * 现在走 `GET /api/v1/public/reports`。
 *
 * ⚠️ **筛选交给服务端**（把 strategy / symbol 发过去），不是前端过滤：
 *    报告会越攒越多，前端一次拉全再筛迟早会变成几 MB 的响应。
 *    现在的量级（十几份）前端筛也没问题，但**不该把那个写法当成常态**。
 *
 * ⚠️ 两个下拉的选项**来自接口**（`strategies` / `symbols`）——
 *    见 `useReports.ts` 的说明：前端自己维护一份清单，
 *    后台加了新品种就会漏。
 */

const strategy = ref('')
const symbol = ref('')

const { data, pending, error } = await useAsyncData(
  // key 含筛选条件 → 改筛选项会重新取数
  () => `reports:${strategy.value}:${symbol.value}`,
  () => fetchReports({
    ...(strategy.value ? { strategy: strategy.value } : {}),
    ...(symbol.value ? { symbol: symbol.value } : {}),
  }),
  { watch: [strategy, symbol] },
)

const list = computed(() => data.value?.items ?? [])

/** 下拉选项由接口给（不受当前筛选影响 —— 否则选了之后换不回去） */
const strategies = computed(() => data.value?.strategies ?? [])
const symbols = computed(() => data.value?.symbols ?? [])

/** 汇总那一行：这轮筛出来的整体表现 */
const summary = computed(() => {
  const l = list.value
  if (!l.length) return null

  return {
    count: l.length,
    avgRet: Number((l.reduce((s, r) => s + r.ret, 0) / l.length).toFixed(1)),
    worstDd: Math.max(...l.map((r) => r.dd)),
    avgSharpe: Number((l.reduce((s, r) => s + r.sharpe, 0) / l.length).toFixed(2)),
  }
})

/** 清空筛选（列表为空时给一个出口） */
function reset() {
  strategy.value = ''
  symbol.value = ''
}

// 让"切换筛选"时滚动位置留在原处（否则 useAsyncData 重新取数会看起来像页面闪了一下）
watch([strategy, symbol], () => {
  // 只做占位：将来若加了骨架屏，在这里同步状态
})

const SIGN = (n: number) => (n > 0 ? '+' : '')
</script>

<template>
  <section class="section">
    <BackFab fallback="/products" label="产品介绍" />

    <div class="container">
      <header class="head" v-reveal="{ selector: '.rv', stagger: 0.1 }">
        <p class="eyebrow rv">报告</p>
        <h1 class="title rv">回测<em>报告</em></h1>
        <p class="lead rv">
          每一份都是能复现的：固定区间、固定参数、固定数据源。点开能看逐笔。
        </p>
      </header>

      <!-- 筛选 -->
      <div class="filters rv" v-reveal>
        <label class="fld">
          <span class="fld__k">策略</span>
          <!-- 选项来自接口（见脚本里的说明：自己维护一份清单会漏掉新增的品种） -->
          <select v-model="strategy" class="fld__s">
            <option value="">全部</option>
            <option v-for="s in strategies" :key="s" :value="s">{{ s }}</option>
          </select>
        </label>

        <label class="fld">
          <span class="fld__k">品种</span>
          <select v-model="symbol" class="fld__s">
            <option value="">全部</option>
            <option v-for="s in symbols" :key="s" :value="s">{{ s }}</option>
          </select>
        </label>

        <span class="filters__n">{{ list.length }} 份</span>
      </div>

      <!-- 汇总 -->
      <ul v-if="summary" class="sum">
        <li><span class="sum__k">报告数</span><span class="sum__v">{{ summary.count }}</span></li>
        <li>
          <span class="sum__k">平均收益</span>
          <span class="sum__v" :class="summary.avgRet >= 0 ? 'is-up' : 'is-down'">
            {{ SIGN(summary.avgRet) }}{{ summary.avgRet }}%
          </span>
        </li>
        <li>
          <span class="sum__k">最大回撤</span>
          <span class="sum__v is-down">-{{ summary.worstDd }}%</span>
        </li>
        <li><span class="sum__k">平均夏普</span><span class="sum__v">{{ summary.avgSharpe }}</span></li>
      </ul>

      <!-- 表格 -->
      <div class="tbl">
        <div class="tbl__head">
          <span>报告</span>
          <span>区间</span>
          <span class="ta-r">收益</span>
          <span class="ta-r">回撤</span>
          <span class="ta-r">夏普</span>
          <span class="ta-r">笔数</span>
        </div>

        <a
          v-for="r in list"
          :key="r.id"
          class="tbl__row"
          :href="`/reports/${r.slug}`"
          @click="goWithVeil($event, `/reports/${r.slug}`)"
        >
          <span class="cell-name">
            <b>{{ r.strategy }}</b>
            <i>{{ r.symbol }}</i>
          </span>
          <span class="cell-win">{{ r.window }}</span>
          <span class="ta-r" :class="r.ret >= 0 ? 'is-up' : 'is-down'">
            {{ SIGN(r.ret) }}{{ r.ret }}%
          </span>
          <span class="ta-r is-down">-{{ r.dd }}%</span>
          <span class="ta-r">{{ r.sharpe }}</span>
          <span class="ta-r dim">{{ r.trades }}</span>
        </a>

        <p v-if="!list.length" class="tbl__empty">这个组合下还没有报告。</p>
      </div>

      <p class="note">
        ⚠️ 这一页是**骨架**：结构、筛选、数据形状已经定下来了，视觉细节与详情页在后面做。
      </p>
    </div>
  </section>
</template>

<style scoped>
.head {
  max-width: 660px;
}

/* ---------------------------- 筛选 ---------------------------- */
.filters {
  display: flex;
  align-items: flex-end;
  flex-wrap: wrap;
  gap: 14px;
  margin-top: clamp(22px, 2.4vw, 30px);
}

.fld {
  display: grid;
  gap: 6px;
}

.fld__k {
  font-size: 11.5px;
  letter-spacing: 0.14em;
  color: var(--muted);
}

.fld__s {
  padding: 8px 14px;
  border: 1px solid var(--line-strong);
  border-radius: 99px;
  background: rgba(255, 255, 255, 0.04);
  color: var(--text);
  font: inherit;
  font-size: 13px;
  cursor: pointer;
}

.fld__s:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.5);
}

.filters__n {
  margin-left: auto;
  font-family: var(--mono);
  font-size: 12.5px;
  color: var(--muted);
}

/* ---------------------------- 汇总 ---------------------------- */
.sum {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: clamp(10px, 1.2vw, 14px);
  margin: clamp(18px, 2vw, 24px) 0 0;
  padding: 0;
  list-style: none;
}

.sum li {
  display: grid;
  gap: 5px;
  padding: 12px 14px;
  border: 1px solid var(--line);
  border-radius: 13px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.01));
}

.sum__k {
  font-size: 11px;
  letter-spacing: 0.14em;
  color: var(--muted);
}

.sum__v {
  font-family: var(--mono);
  font-size: 19px;
  font-weight: 500;
  font-variant-numeric: tabular-nums;
  color: var(--text);
}

/* 涨绿跌红 —— 报告页的惯例色，和站点主色区分开，不然一眼看不出盈亏 */
.is-up {
  color: #5ee6a8;
}

.is-down {
  color: #ff9b9b;
}

/* ---------------------------- 表格 ---------------------------- */
.tbl {
  margin-top: clamp(20px, 2.2vw, 28px);
  border-top: 1px solid var(--line);
}

.tbl__head,
.tbl__row {
  display: grid;
  grid-template-columns: minmax(180px, 1.6fr) 1fr 90px 80px 70px 80px;
  align-items: center;
  gap: 12px;
  padding: 12px 4px;
}

.tbl__head {
  font-size: 11.5px;
  letter-spacing: 0.14em;
  color: var(--muted);
  border-bottom: 1px solid var(--line);
}

.tbl__row {
  border-bottom: 1px solid var(--line);
  font-size: 13.5px;
  font-variant-numeric: tabular-nums;
  transition: background 0.3s var(--ease);
}

.tbl__row:hover {
  background: rgba(255, 255, 255, 0.025);
}

.cell-name {
  display: flex;
  align-items: baseline;
  gap: 9px;
  min-width: 0;
}

.cell-name b {
  font-weight: 500;
  transition: color 0.3s var(--ease);
}

.tbl__row:hover .cell-name b {
  color: var(--cyan);
}

.cell-name i {
  font-style: normal;
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

.cell-win {
  font-family: var(--mono);
  font-size: 12px;
  color: var(--muted);
}

.ta-r {
  text-align: right;
  font-family: var(--mono);
}

.dim {
  color: var(--muted);
}

.tbl__empty {
  padding: 30px 0;
  text-align: center;
  font-size: 13px;
  color: var(--muted);
}

.note {
  margin-top: clamp(22px, 2.4vw, 30px);
  padding: 12px 16px;
  border: 1px dashed var(--line-strong);
  border-radius: 12px;
  font-size: 12.5px;
  line-height: 1.8;
  color: var(--muted);
}

@media (max-width: 820px) {
  .tbl__head,
  .tbl__row {
    grid-template-columns: minmax(140px, 1.6fr) 1fr 90px;
  }

  /* 窄屏只留报告名、区间、收益三列，其余藏掉 */
  .tbl__head > :nth-child(n + 4),
  .tbl__row > :nth-child(n + 4) {
    display: none;
  }
}

@media (prefers-reduced-motion: reduce) {
  .tbl__row,
  .cell-name b {
    transition: none;
  }
}
</style>
