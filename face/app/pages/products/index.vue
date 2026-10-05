<script setup lang="ts">
import { computed } from 'vue'
import { fetchProducts, statusText } from '~/composables/useProduct'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 产品列表（/products）—— **从上到下**一列。
 *
 * **数据来自数据库**（`/api/v1/public/products`），不再是本地假数据。
 * 用 `useAsyncData`：服务端预取 + 结果带给客户端，hydration 不会二次请求、也不会不一致。
 *
 * 为什么用纵向列表而不是卡片网格：产品之间是"同一套东西的不同部件"的关系，
 * 竖着排读起来是一条线；横着摊成网格反而像一堆互不相干的商品。
 */

const { data, error, pending } = await useAsyncData('products:list', () => fetchProducts())

const products = computed(() => data.value ?? [])

/** 状态标签的色调：稳定=青、测试=金、规划=灰 */
const statusClass = (s: string) => `is-${s}`


</script>

<template>
  <section class="section">
    <div class="container">
      <header class="head" v-reveal="{ selector: '.rv', stagger: 0.1 }">
        <p class="eyebrow rv">产品</p>
        <h1 class="title rv">每一块都<em>单独能用</em></h1>
        <p class="lead rv">
          主控、跟随、回测、风控…… 十块拼成一套。每块都能单独跑，也能一起跑。
        </p>
      </header>

      <!-- 加载中 / 失败 / 空：三种状态都要有，否则接口一挂就是一片空白 -->
      <p v-if="pending" class="state">正在读取…</p>
      <p v-else-if="error" class="state is-error">产品没能加载出来：{{ error.message }}</p>
      <p v-else-if="products.length === 0" class="state">还没有上架任何产品。</p>

      <ol v-else class="list">
        <li
          v-for="(p, i) in products"
          :key="p.id"
          class="row"
          :style="{ '--h': p.hue }"
          @click="goWithVeil($event, `/products/${p.slug}`)"
        >
          <!-- 整行是一个真链接：预渲染要靠 href 才能爬到各产品页，
               顺带键盘 Tab 也能逐个走 -->
          <a
            class="row__hit"
            :href="`/products/${p.slug}`"
            @click="goWithVeil($event, `/products/${p.slug}`)"
          >
          <span class="row__no">{{ String(i + 1).padStart(2, '0') }}</span>

          <div class="row__main">
            <div class="row__top">
              <h2 class="row__name">{{ p.name }}</h2>
              <span class="row__ver">v{{ p.version }}</span>
              <span class="status" :class="statusClass(p.status)">
                {{ statusText(p.status) }}
              </span>
            </div>

            <p class="row__tag">{{ p.tagline }}</p>

            <div class="row__tags">
              <span v-for="t in p.tags" :key="t" class="tag">{{ t }}</span>
              <span class="row__date">更新于 {{ p.updatedAt }}</span>
            </div>
          </div>

          <span class="row__go" aria-hidden="true">›</span>
          </a>
        </li>
      </ol>

      <p class="foot">
        想看某一块的细节？点进去，最上面是它的名字和版本号。
      </p>

      <!--
        「申请测试」改成了**右侧悬浮条**（ApplyFab）—— 用户要求悬浮在屏幕右侧、
        鼠标经过展开。原来摆在列表底部那一大块去掉了：
        产品列表可能很长，滚到哪儿都看得见才是它该有的样子。
      -->
      <ApplyFab />
    </div>
  </section>
</template>

<style scoped>
.head {
  max-width: 660px;
}

/* ---------------------------- 纵向列表 ---------------------------- */
.list {
  margin: clamp(26px, 3vw, 40px) 0 0;
  padding: 0;
  list-style: none;
  border-top: 1px solid var(--line);
}

.row {
  position: relative;
  border-bottom: 1px solid var(--line);
}

/* 整行是一个链接：布局放在 a 身上，li 只留边框和左侧那条主题色竖线 */
.row__hit {
  display: flex;
  align-items: center;
  gap: clamp(14px, 2vw, 26px);
  padding: clamp(16px, 2vw, 22px) 4px;
  transition: background 0.4s var(--ease);
}

.row__hit:hover {
  background: rgba(255, 255, 255, 0.025);
}

.row::before {
  content: '';
  position: absolute;
  left: 0;
  top: 0;
  bottom: 0;
  width: 2px;
  background: hsl(var(--h), 82%, 62%);
  transform: scaleY(0);
  transform-origin: top;
  transition: transform 0.45s var(--ease);
}

.row:hover {
  background: rgba(255, 255, 255, 0.025);
}

/* 悬停时左侧亮起一道该产品的主题色 —— 十个产品各一个色 */
.row:hover::before {
  transform: scaleY(1);
}

.row__no {
  flex: none;
  width: 42px;
  font-family: var(--mono);
  font-size: 13px;
  color: var(--muted);
  transition: color 0.35s var(--ease);
}

.row:hover .row__no {
  color: hsl(var(--h), 82%, 68%);
}

.row__main {
  flex: 1;
  min-width: 0;
}

.row__top {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 10px;
}

.row__name {
  font-size: clamp(16px, 1.8vw, 19px);
  font-weight: 500;
  transition: color 0.3s var(--ease);
}

.row:hover .row__name {
  color: hsl(var(--h), 82%, 72%);
}

.row__ver {
  font-family: var(--mono);
  font-size: 12px;
  color: var(--muted);
}

.status {
  padding: 2px 9px;
  border: 1px solid var(--line);
  border-radius: 99px;
  font-size: 11px;
  letter-spacing: 0.06em;
}

.status.is-stable {
  border-color: rgba(110, 231, 255, 0.35);
  color: var(--cyan);
}

.status.is-beta {
  border-color: rgba(242, 209, 141, 0.35);
  color: var(--gold);
}

.status.is-planned {
  color: var(--muted);
}

.row__tag {
  margin-top: 7px;
  font-size: 13px;
  line-height: 1.7;
  color: var(--text-dim);
}

.row__tags {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 7px;
  margin-top: 10px;
}

.tag {
  padding: 2px 8px;
  border: 1px solid var(--line);
  border-radius: 6px;
  font-size: 11px;
  color: var(--muted);
}

.row__date {
  margin-left: 4px;
  font-size: 11.5px;
  color: var(--muted);
}

.row__go {
  flex: none;
  font-size: 18px;
  line-height: 1;
  color: var(--muted);
  transition: transform 0.35s var(--ease), color 0.35s var(--ease);
}

.row:hover .row__go {
  color: hsl(var(--h), 82%, 68%);
  transform: translateX(4px);
}

.foot {
  margin-top: clamp(22px, 2.4vw, 30px);
  font-size: 12.5px;
  color: var(--muted);
}

/* ---------------------------- 回测报告入口 ---------------------------- */
/* 比"测试资格"那块克制一档：它是常规入口，不需要抢注意力 */
.entry {
  display: flex;
  align-items: center;
  gap: 16px;
  margin-top: clamp(16px, 1.8vw, 22px);
  padding: clamp(16px, 2vw, 22px) clamp(18px, 2.4vw, 26px);
  border: 1px solid var(--line);
  border-radius: 16px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.035), rgba(255, 255, 255, 0.008));
  transition: border-color 0.4s var(--ease), transform 0.4s var(--ease);
}

.entry:hover {
  border-color: var(--line-strong);
  transform: translateY(-2px);
}

.entry__body {
  flex: 1;
  min-width: 0;
  display: grid;
  gap: 5px;
}

.entry__eyebrow {
  font-family: var(--mono);
  font-size: 11px;
  letter-spacing: 0.22em;
  color: var(--muted);
}

.entry__title {
  font-size: clamp(17px, 2vw, 21px);
  font-weight: 500;
  color: var(--text);
}

.entry__desc {
  font-size: 12.5px;
  line-height: 1.7;
  color: var(--muted);
}

.entry__go {
  flex: none;
  font-size: 20px;
  line-height: 1;
  color: var(--muted);
  transition: transform 0.35s var(--ease), color 0.35s var(--ease);
}

.entry:hover .entry__go {
  color: var(--cyan);
  transform: translateX(4px);
}

/* ---------------------------- 测试资格入口 ---------------------------- */
.apply {
  position: relative;
  display: flex;
  align-items: center;
  gap: clamp(16px, 3vw, 40px);
  margin-top: clamp(30px, 3.6vw, 46px);
  padding: clamp(20px, 2.6vw, 32px) clamp(20px, 2.8vw, 36px);
  border: 1px solid rgba(110, 231, 255, 0.32);
  border-radius: 18px;
  background: linear-gradient(120deg, rgba(110, 231, 255, 0.1), rgba(167, 139, 250, 0.08) 60%, transparent);
  overflow: hidden;
  transition: border-color 0.4s var(--ease), transform 0.4s var(--ease);
}

.apply:hover {
  border-color: rgba(110, 231, 255, 0.62);
  transform: translateY(-2px);
}

/* 右上角一团光：静态时也有存在感，悬停时更亮 */
.apply__glow {
  position: absolute;
  top: -60%;
  right: -10%;
  width: 380px;
  height: 380px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(110, 231, 255, 0.22), transparent 68%);
  filter: blur(10px);
  transition: opacity 0.5s var(--ease), transform 0.6s var(--ease);
  opacity: 0.75;
  pointer-events: none;
}

.apply:hover .apply__glow {
  opacity: 1;
  transform: scale(1.12);
}

.apply__body {
  position: relative;
  flex: 1;
  min-width: 0;
  display: grid;
  gap: 7px;
}

.apply__eyebrow {
  font-family: var(--mono);
  font-size: 11px;
  letter-spacing: 0.24em;
  color: var(--cyan);
}

/* 字号给得比页内别处大一档 —— 用户要求"醒目一点，方便看到" */
.apply__title {
  font-size: clamp(22px, 3.4vw, 32px);
  font-weight: 600;
  line-height: 1.25;
  letter-spacing: -0.01em;
  color: var(--text);
}

.apply__title em {
  font-style: normal;
  background: var(--grad);
  -webkit-background-clip: text;
  background-clip: text;
  color: transparent;
}

.apply__desc {
  font-size: 13px;
  line-height: 1.8;
  color: var(--text-dim);
}

.apply__cta {
  position: relative;
  flex: none;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 13px 26px;
  border-radius: 99px;
  background: var(--grad);
  color: #06070d;
  font-size: 15px;
  font-weight: 600;
  transition: filter 0.3s var(--ease);
}

.apply:hover .apply__cta {
  filter: brightness(1.08);
}

.apply__arrow {
  font-size: 18px;
  line-height: 1;
  transition: transform 0.35s var(--ease);
}

.apply:hover .apply__arrow {
  transform: translateX(4px);
}

@media (max-width: 720px) {
  .apply {
    flex-direction: column;
    align-items: stretch;
    gap: 18px;
  }

  .apply__cta {
    justify-content: center;
  }
}

@media (prefers-reduced-motion: reduce) {
  .apply,
  .apply__glow,
  .apply__cta,
  .apply__arrow {
    transition: none;
  }

  .apply:hover {
    transform: none;
  }
}

@media (max-width: 640px) {
  .row__no {
    display: none;
  }
}

@media (prefers-reduced-motion: reduce) {
  .row,
  .row::before,
  .row__no,
  .row__name,
  .row__go {
    transition: none;
  }
}
</style>
