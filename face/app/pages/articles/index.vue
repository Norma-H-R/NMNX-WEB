<script setup lang="ts">
import { fetchPosts, dateText, primaryCategory, primaryHue } from '~/composables/usePosts'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 文章列表（`/articles`）—— **数据来自数据库**，不再是本地假数据。
 *
 * 用 `useAsyncData` 而不是裸 `await`：它在**服务端预取 + 把结果带给客户端**，
 * 客户端 hydration 时不会重新请求、也不会因为两次数据不同而水合失败。
 *
 * 边界/注意：
 *   后端**只返回已发布**的文章（草稿与已下架是 404），所以这里不需要再过滤状态。
 */
const { data, error, pending } = await useAsyncData('articles:list', () => fetchPosts())

const posts = computed(() => data.value?.items ?? [])
</script>

<template>
  <section class="section">
    <div class="container">
      <header class="head" v-reveal="{ selector: '.rv', stagger: 0.1 }">
        <p class="eyebrow rv">文章</p>
        <h1 class="title rv">官方写的<em>长文与说明</em></h1>
        <p class="lead rv">
          平台怎么用、规则怎么定、技术怎么做的。会员写的东西在
          <NuxtLink to="/blog">博客</NuxtLink>，讨论在
          <NuxtLink to="/forum">论坛</NuxtLink>，这里是官方发布。
        </p>
      </header>

      <!-- 加载中：给个占位，别让页面看起来是空的 -->
      <p v-if="pending" class="state">正在读取…</p>

      <!-- 失败：**必须把后端给的话原样显示**，不要笼统说"加载失败" -->
      <p v-else-if="error" class="state is-error">
        文章没能加载出来：{{ error.message }}
      </p>

      <p v-else-if="posts.length === 0" class="state">还没有发布任何文章。</p>

      <ol v-else class="list">
        <li
          v-for="(p, i) in posts"
          :key="p.slug"
          class="row"
          :class="{ 'is-pinned': p.is_pinned }"
        >
          <a class="row__hit" :href="`/articles/${p.slug}`" @click="goWithVeil($event, `/articles/${p.slug}`)">
            <span class="row__no">{{ String(i + 1).padStart(2, '0') }}</span>

            <div class="row__main">
              <div class="row__top">
                <h2 class="row__title">{{ p.title }}</h2>
                <span v-if="p.is_pinned" class="pin">置顶</span>
                <!--
                  分类名直接用后端给的 `name`；`hue` 是分类自己的主题色相，
                  按它上一圈描边 —— 官网上"同一类"的文章能一眼认出来。
                -->
                <span
                  v-if="primaryCategory(p.categories)"
                  class="cat"
                  :style="{ borderColor: `hsl(${primaryHue(p.categories)} 80% 62% / 0.45)`, color: `hsl(${primaryHue(p.categories)} 80% 72%)` }"
                >{{ primaryCategory(p.categories) }}</span>
              </div>

              <p class="row__excerpt">{{ p.excerpt }}</p>

              <div class="row__meta">
                <span v-for="t in p.tags" :key="t.id" class="tag">{{ t.name }}</span>
                <span class="dim">{{ dateText(p.published_at) }}</span>
                <span class="dim">{{ p.view_count }} 次阅读</span>
              </div>
            </div>

            <span class="row__go" aria-hidden="true">›</span>
          </a>
        </li>
      </ol>
    </div>
  </section>
</template>

<style scoped>
.head {
  max-width: 660px;
}

.lead :deep(a) {
  color: var(--cyan);
  text-decoration: none;
  border-bottom: 1px solid rgba(110, 231, 255, 0.35);
}

.state {
  margin-top: clamp(26px, 3vw, 40px);
  font-size: 13.5px;
  color: var(--muted);
}

.state.is-error {
  color: var(--gold);
}

/* ---------------------------- 纵向列表 ---------------------------- */
.list {
  margin: clamp(26px, 3vw, 40px) 0 0;
  padding: 0;
  list-style: none;
  border-top: 1px solid var(--line);
}

.row {
  border-bottom: 1px solid var(--line);
}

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

.row__no {
  flex: none;
  width: 42px;
  font-family: var(--mono);
  font-size: 13px;
  color: var(--muted);
  transition: color 0.35s var(--ease);
}

.row:hover .row__no {
  color: var(--cyan);
}

.row__main {
  flex: 1;
  min-width: 0;
}

.row__top {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 9px;
}

.row__title {
  font-size: clamp(16px, 1.8vw, 19px);
  font-weight: 500;
  transition: color 0.3s var(--ease);
}

.row:hover .row__title {
  color: var(--cyan);
}

/* 置顶标记：只在置顶文章上出现，压过分类标签的视觉重量 */
.pin {
  padding: 2px 8px;
  border: 1px solid rgba(242, 209, 141, 0.4);
  border-radius: 99px;
  font-size: 11px;
  color: var(--gold);
}

.cat {
  padding: 2px 9px;
  border: 1px solid var(--line);
  border-radius: 99px;
  font-size: 11px;
  letter-spacing: 0.06em;
  color: var(--muted);
}

.row__excerpt {
  margin-top: 7px;
  font-size: 13px;
  line-height: 1.7;
  color: var(--text-dim);
}

.row__meta {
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

.dim {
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
  color: var(--cyan);
  transform: translateX(4px);
}

@media (max-width: 640px) {
  .row__no {
    display: none;
  }
}

@media (prefers-reduced-motion: reduce) {
  .row__hit,
  .row__no,
  .row__title,
  .row__go {
    transition: none;
  }
}
</style>
