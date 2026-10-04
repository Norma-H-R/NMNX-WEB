<script setup lang="ts">
import { computed } from 'vue'
import { fetchReport, signed } from '~/composables/useReports'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 单份回测报告（/reports/{slug}）—— **数据来自接口**。
 *
 * 此前 `fetchReport` 是同步查一份前端造的数组（永不返回 null）；
 * 现在它是异步请求，**未发布或不存在会拿不到** ——
 * 所以下面的模板分支从"有/没有"两态变成三态：
 * 加载中 / 拿到了 / 没有这份。
 */

const route = useRoute()

const { data: report, pending } = await useAsyncData(
  () => `report:${String(route.params.slug)}`,
  () => fetchReport(String(route.params.slug)),
)

useHead(() => ({
  title: report.value ? `${report.value.name} · 回测报告` : '回测报告 · 南门拈星',
}))
</script>

<template>
  <section class="section">
    <BackFab fallback="/reports" label="全部报告" />

    <div class="container narrow">
      <template v-if="report">
        <p class="eyebrow">回测报告</p>
        <h1 id="page-title" class="title">
          {{ report.strategy }}<em>{{ report.symbol }}</em>
        </h1>

        <p class="win">
          区间 <b>{{ report.window }}</b>
          <span class="dot">·</span>
          共 {{ report.trades }} 笔
        </p>

        <!-- 四个关键指标 -->
        <ul class="kpi">
          <li class="kpi__i">
            <span class="kpi__k">累计收益</span>
            <span class="kpi__v" :class="report.ret >= 0 ? 'is-up' : 'is-down'">
              {{ signed(report.ret) }}
            </span>
          </li>
          <li class="kpi__i">
            <span class="kpi__k">最大回撤</span>
            <span class="kpi__v is-down">-{{ report.dd }}%</span>
          </li>
          <li class="kpi__i">
            <span class="kpi__k">夏普</span>
            <span class="kpi__v">{{ report.sharpe }}</span>
          </li>
          <li class="kpi__i">
            <span class="kpi__k">交易笔数</span>
            <span class="kpi__v">{{ report.trades }}</span>
          </li>
        </ul>

        <!-- 权益曲线：位置留好了，等数据 -->
        <div class="chart">
          <div class="chart__cap">
            <span>权益曲线</span>
            <span class="chart__hint">待接数据</span>
          </div>
          <div class="chart__box" aria-hidden="true">
            <span class="chart__ph">曲线画在这里</span>
          </div>
        </div>

        <!-- 参数 -->
        <h2 class="sec">关键参数</h2>
        <div class="sheet">
          <div v-for="p in report.params" :key="p.k" class="row">
            <span class="row__k">{{ p.k }}</span>
            <span class="row__v">{{ p.v }}</span>
          </div>
        </div>

        <!-- 用了哪些产品 -->
        <h2 class="sec">跑这套用到的产品</h2>
        <ul class="uses">
          <li v-for="u in report.uses" :key="u.product">
            <span class="uses__p">{{ u.product }}</span>
            <span class="uses__v">v{{ u.version }}</span>
          </li>
        </ul>

        <p class="disc">
          ⚠️ 回测是**历史区间的复现**，不等于未来表现。参数固定、数据源固定，
          所以这份报告可以随时重新跑出同样的结果。
        </p>

        <p class="back">
          <a class="btn btn--ghost" href="/reports" @click="goWithVeil($event, '/reports')">
            <span>看全部报告</span>
          </a>
        </p>
      </template>

      <!--
        加载中：**必须单独一态**。
        数据是异步取的，不区分的话，加载期间会先闪一下"没有找到这份报告" ——
        那对用户是明确的误导（他以为链接错了），而其实只是还没取回来。
      -->
      <template v-else-if="pending">
        <p class="eyebrow">回测报告</p>
        <h1 class="title">正在读取<em>报告</em>…</h1>
        <p class="lead">稍等一下。</p>
      </template>

      <template v-else>
        <p class="eyebrow">回测报告</p>
        <h1 class="title">没有找到<em>这份报告</em></h1>
        <p class="lead">链接可能拼错了，或者它已经被下架。</p>

        <p class="back">
          <a class="btn" href="/reports" @click="goWithVeil($event, '/reports')">
            <span>看全部报告</span>
          </a>
        </p>
      </template>
    </div>
  </section>
</template>

<style scoped>
.narrow {
  max-width: 820px;
}

.win {
  margin-top: 12px;
  font-size: 13px;
  color: var(--muted);
}

.win b {
  font-family: var(--mono);
  font-weight: 400;
  color: var(--text-dim);
}

.dot {
  margin: 0 6px;
  opacity: 0.5;
}

/* ---------------------------- 关键指标 ---------------------------- */
.kpi {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  gap: clamp(10px, 1.2vw, 14px);
  margin: clamp(20px, 2.4vw, 28px) 0 0;
  padding: 0;
  list-style: none;
}

.kpi__i {
  display: grid;
  gap: 6px;
  padding: 13px 15px;
  border: 1px solid var(--line);
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.01));
}

.kpi__k {
  font-size: 11.5px;
  letter-spacing: 0.14em;
  color: var(--muted);
}

.kpi__v {
  font-family: var(--mono);
  font-size: 21px;
  font-weight: 500;
  font-variant-numeric: tabular-nums;
  color: var(--text);
}

/* 涨绿跌红 —— 报告页的惯例色，跟站点主色区分开，一眼看出盈亏 */
.is-up {
  color: #5ee6a8;
}

.is-down {
  color: #ff9b9b;
}

/* ---------------------------- 权益曲线（占位） ---------------------------- */
.chart {
  margin-top: clamp(22px, 2.6vw, 32px);
  border: 1px solid var(--line);
  border-radius: 16px;
  overflow: hidden;
}

.chart__cap {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 11px 18px;
  border-bottom: 1px solid var(--line);
  font-size: 12px;
  letter-spacing: 0.16em;
  color: var(--muted);
  background: rgba(255, 255, 255, 0.02);
}

.chart__hint {
  font-family: var(--mono);
  letter-spacing: 0;
  opacity: 0.8;
}

.chart__box {
  display: grid;
  place-items: center;
  height: clamp(160px, 22vw, 260px);
  background-image: repeating-linear-gradient(
    -45deg,
    rgba(255, 255, 255, 0.03),
    rgba(255, 255, 255, 0.03) 12px,
    transparent 12px,
    transparent 24px
  );
}

.chart__ph {
  font-size: 12.5px;
  color: var(--muted);
}

/* ---------------------------- 参数表 ---------------------------- */
.sec {
  margin-top: clamp(28px, 3.2vw, 40px);
  padding-bottom: 12px;
  border-bottom: 1px solid var(--line);
  font-size: 13px;
  font-weight: 500;
  letter-spacing: 0.22em;
  text-transform: uppercase;
  color: var(--muted);
}

.sheet {
  margin-top: 14px;
  border: 1px solid var(--line);
  border-radius: 14px;
  overflow: hidden;
}

.row {
  display: grid;
  grid-template-columns: 180px minmax(0, 1fr);
  border-bottom: 1px solid var(--line);
}

.row:last-child {
  border-bottom: 0;
}

.row__k {
  padding: 12px 16px;
  border-right: 1px solid var(--line);
  font-size: 13px;
  color: var(--muted);
  background: rgba(255, 255, 255, 0.015);
}

.row__v {
  padding: 12px 16px;
  font-family: var(--mono);
  font-size: 13px;
  color: var(--text);
}

/* ---------------------------- 用到的产品 ---------------------------- */
.uses {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 10px;
  margin: 14px 0 0;
  padding: 0;
  list-style: none;
}

.uses li {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
  padding: 11px 14px;
  border: 1px solid var(--line);
  border-radius: 12px;
}

.uses__p {
  font-size: 13.5px;
}

.uses__v {
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

.disc {
  margin-top: clamp(24px, 2.8vw, 34px);
  padding: 12px 16px;
  border: 1px dashed var(--line-strong);
  border-radius: 12px;
  font-size: 12.5px;
  line-height: 1.8;
  color: var(--muted);
}

.back {
  margin-top: clamp(24px, 2.6vw, 34px);
}

@media (max-width: 600px) {
  .row {
    grid-template-columns: minmax(0, 1fr);
  }

  .row__k {
    padding: 10px 16px 4px;
    border-right: 0;
    background: transparent;
  }

  .row__v {
    padding: 0 16px 12px;
  }
}
</style>
