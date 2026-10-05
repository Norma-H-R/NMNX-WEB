<script setup lang="ts">
import { computed } from 'vue'
import { fetchProduct, fetchProducts, statusText } from '~/composables/useProduct'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 产品详情（/products/{slug}）—— **数据来自数据库**。
 *
 * ⚠️ 这一版把 `marked` 去掉了，原因有两条（都不是洁癖）：
 *   1. **安全**：原来前端自己解析 Markdown 再 `v-html`（旧注释自认"只对本地假数据成立"）。
 *      现在正文吃**后端渲染好并过滤过**的 `body_html`（`Support\Markdown`，`html_input=strip`）。
 *      此处 `v-html` 安全的前提是**内容来自服务端渲染** —— 别把这个写法抄到吃用户输入的地方
 *      （`security.md` 的 P0-2 就是评论那里抄错了）。
 *   2. **正确**：两端渲染同一份源，不会出现服务端/客户端结果不一致导致的水合失败。
 *
 * 顶部那块动效（`ProductHero`）：上面产品名、下面版本号，名字分 5 层错开浮起。
 */

const route = useRoute()
const slug = computed(() => String(route.params.slug))

const { data: product } = await useAsyncData(
  () => `products:${slug.value}`,
  () => fetchProduct(slug.value),
)

const { data: allProducts } = await useAsyncData('products:list', () => fetchProducts())

/** 正文：后端已渲染并过滤（**不要**再在前端 parse 一遍） */
const html = computed(() => product.value?.bodyHtml ?? '')

/** 其它产品：除了自己，取前 4 个 */
const others = computed(() =>
  (allProducts.value ?? []).filter((x) => x.id !== product.value?.id).slice(0, 4),
)

useHead(() => ({
  title: product.value ? `${product.value.name} v${product.value.version} · 产品` : '产品 · 南门拈星',
}))

/**
 * 功能清单。
 *
 * ⚠️ 现在是**前端写死的通用清单** —— 后端产品的字段里还没有"功能"这一项。
 *    等接口加上之后应该按产品返回，这里改成从 `product` 上读即可。
 *
 * 其中「回测报告」是**可点的**（`to` 字段），它有独立页 `/reports`。
 * 用户要求把它作为**功能显示项**放进产品详情 —— 不再是一个单独的分类入口。
 */
const FEATURES = [
  { icon: '◈', name: '信号生成', desc: '点阵确认后才下单，一帧内完成' },
  { icon: '⬢', name: '三道风控闸', desc: '单笔上限 / 日内回撤 / 连续亏损' },
  { icon: '⇄', name: '多机同步', desc: '断线自动补偿，状态自动对账' },
  { icon: '⚙', name: '参数优化', desc: '批量跑参数组合，按夏普排序' },
  { icon: '▤', name: '回测报告', desc: '固定区间与参数，每一份都能复现', to: '/reports' },
]
</script>

<template>
  <section class="section">
    <BackFab fallback="/products" label="全部产品" />

    <div class="container">
      <template v-if="product">
        <!-- 顶部动效：上产品名、下版本号 -->
        <ProductHero :name="product.name" :version="product.version" :hue="product.hue" />

        <div class="meta">
          <span class="status" :class="`is-${product.status}`">{{ statusText(product.status) }}</span>
          <span v-for="t in product.tags" :key="t" class="tag">{{ t }}</span>
          <span class="meta__date">更新于 {{ product.updatedAt }}</span>
        </div>

        <!-- 功能清单：这是"这个产品能干什么"，属于产品本身的一部分 -->
        <h2 class="sec">功能</h2>

        <ul class="feats">
          <li v-for="f in FEATURES" :key="f.name" class="feat" :class="{ 'is-link': !!f.to }">
            <!-- 有独立页面的做成真链接（回测报告），其余只是展示 -->
            <a v-if="f.to" class="feat__hit" :href="f.to" @click="goWithVeil($event, f.to)">
              <span class="feat__i" aria-hidden="true">{{ f.icon }}</span>
              <span class="feat__body">
                <span class="feat__t">{{ f.name }}</span>
                <span class="feat__d">{{ f.desc }}</span>
              </span>
              <span class="feat__go" aria-hidden="true">›</span>
            </a>

            <template v-else>
              <span class="feat__i" aria-hidden="true">{{ f.icon }}</span>
              <span class="feat__body">
                <span class="feat__t">{{ f.name }}</span>
                <span class="feat__d">{{ f.desc }}</span>
              </span>
            </template>
          </li>
        </ul>

        <div id="intro" class="prose" v-html="html" />

        <!-- 其它产品 -->
        <div v-if="others.length" class="more">
          <h2 class="more__title">其它产品</h2>
          <ul class="more__list">
            <li v-for="o in others" :key="o.id">
              <a
                :href="`/products/${o.slug}`"
                @click="goWithVeil($event, `/products/${o.slug}`)"
              >
                <span class="more__name">{{ o.name }}</span>
                <span class="more__ver">v{{ o.version }}</span>
              </a>
            </li>
          </ul>
        </div>
      </template>

      <template v-else>
        <p class="eyebrow">产品</p>
        <h1 class="title">没有找到<em>这个产品</em></h1>
        <p class="lead">链接可能拼错了，或者它已经下线了。</p>

        <p class="acts">
          <a class="btn" href="/products" @click="goWithVeil($event, '/products')">
            <span>看看全部产品</span>
          </a>
        </p>
      </template>
    </div>
  </section>
</template>

<style scoped>
.meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding-bottom: clamp(18px, 2vw, 26px);
  border-bottom: 1px solid var(--line);
}

/* ---------------------------- 功能清单 ---------------------------- */
.sec {
  margin-top: clamp(26px, 3vw, 38px);
  padding-bottom: 12px;
  border-bottom: 1px solid var(--line);
  font-size: 13px;
  font-weight: 500;
  letter-spacing: 0.22em;
  text-transform: uppercase;
  color: var(--muted);
}

.feats {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 10px;
  margin: 16px 0 0;
  padding: 0;
  list-style: none;
}

.feat {
  border: 1px solid var(--line);
  border-radius: 13px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.032), rgba(255, 255, 255, 0.008));
  transition: border-color 0.35s var(--ease), background 0.35s var(--ease);
}

/* 有独立页面的那项给点区别：可点、悬停亮起 */
.feat.is-link {
  border-color: rgba(110, 231, 255, 0.28);
  background: linear-gradient(180deg, rgba(110, 231, 255, 0.07), rgba(110, 231, 255, 0.015));
}

.feat.is-link:hover {
  border-color: rgba(110, 231, 255, 0.55);
}

.feat__hit,
.feat {
  display: flex;
  align-items: center;
  gap: 13px;
  padding: 13px 15px;
}

.feat__hit {
  /* 撑满 li：li 负责 padding 和边框，链接只当"可点层" */
  flex: 1;
  padding: 0;
}

.feat__i {
  flex: none;
  display: grid;
  place-items: center;
  width: 30px;
  height: 30px;
  border-radius: 9px;
  background: rgba(255, 255, 255, 0.055);
  font-size: 14px;
  color: var(--text-dim);
}

.feat.is-link .feat__i {
  background: rgba(110, 231, 255, 0.14);
  color: var(--cyan);
}

.feat__body {
  flex: 1;
  min-width: 0;
  display: grid;
  gap: 3px;
}

.feat__t {
  font-size: 13.5px;
  color: var(--text);
}

.feat__d {
  font-size: 11.5px;
  line-height: 1.6;
  color: var(--muted);
}

.feat__go {
  flex: none;
  font-size: 17px;
  line-height: 1;
  color: var(--cyan);
  transition: transform 0.3s var(--ease);
}

.feat.is-link:hover .feat__go {
  transform: translateX(4px);
}

.status {
  padding: 3px 10px;
  border: 1px solid var(--line);
  border-radius: 99px;
  font-size: 11.5px;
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

.tag {
  padding: 3px 9px;
  border: 1px solid var(--line);
  border-radius: 6px;
  font-size: 11.5px;
  color: var(--muted);
}

.meta__date {
  margin-left: auto;
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

/* ---------------------------- 正文 ---------------------------- */
.prose {
  max-width: 760px;
  margin-top: clamp(24px, 3vw, 36px);
  font-size: 15px;
  line-height: 1.95;
  color: var(--text-dim);
}

.prose :deep(h2) {
  margin: 32px 0 12px;
  font-size: 18px;
  font-weight: 500;
  color: var(--text);
}

.prose :deep(p) {
  margin: 13px 0;
}

.prose :deep(ul) {
  margin: 13px 0;
  padding-left: 22px;
}

.prose :deep(li) {
  margin: 6px 0;
}

.prose :deep(blockquote) {
  margin: 18px 0;
  padding: 12px 18px;
  border-left: 2px solid var(--cyan);
  border-radius: 0 10px 10px 0;
  background: rgba(110, 231, 255, 0.05);
  color: var(--text);
}

.prose :deep(blockquote p) {
  margin: 0;
}

.prose :deep(table) {
  width: 100%;
  margin: 18px 0;
  border-collapse: collapse;
  font-size: 13.5px;
}

.prose :deep(th),
.prose :deep(td) {
  padding: 9px 12px;
  border: 1px solid var(--line);
  text-align: left;
}

.prose :deep(th) {
  color: var(--text);
  background: rgba(255, 255, 255, 0.04);
}

/* ---------------------------- 其它产品 ---------------------------- */
.more {
  margin-top: clamp(34px, 4vw, 48px);
  padding-top: clamp(22px, 2.4vw, 30px);
  border-top: 1px solid var(--line);
}

.more__title {
  font-size: 13px;
  font-weight: 500;
  letter-spacing: 0.22em;
  text-transform: uppercase;
  color: var(--muted);
}

.more__list {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 10px;
  margin: 16px 0 0;
  padding: 0;
  list-style: none;
}

.more__list a {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 14px;
  border: 1px solid var(--line);
  border-radius: 12px;
  transition: border-color 0.35s var(--ease), background 0.35s var(--ease);
}

.more__list a:hover {
  border-color: var(--line-strong);
  background: rgba(255, 255, 255, 0.03);
}

.more__name {
  font-size: 14px;
}

.more__ver {
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

.acts {
  margin-top: clamp(26px, 2.8vw, 38px);
}

@media (prefers-reduced-motion: reduce) {
  .more__list a {
    transition: none;
  }
}
</style>
