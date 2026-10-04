<script setup lang="ts">
import { fetchPost, dateText, categoryText } from '~/composables/usePosts'

/**
 * 文章详情（`/articles/{slug}`）—— 数据来自数据库。
 *
 * ⚠️ **`v-html` 在这里是安全且必须的，原因写清楚**（别照着抄到别处）：
 *   这段 HTML 是 **后端渲染的**（`Support\Markdown`，`html_input='strip'` +
 *   `allow_unsafe_links=false`）—— 原始 HTML 标签已被剥掉、`javascript:` 链接已被过滤。
 *   换任何**未经后端渲染**的字段（评论、标题、用户输入）用 `v-html` 都是 XSS。
 *   见 `core/docs/security.md` 的 P0-2（评论那处就是这么中招的）。
 *
 * 未发布的文章后端返回 **404**（不是 403）—— 刻意不泄漏"存在但你看不到"。
 * 所以这里统一按"没了"处理，不要再提示"你没权限"。
 */
const route = useRoute()
const slug = String(route.params.slug)

const { data: post, error } = await useAsyncData(
  `articles:${slug}`,
  () => fetchPost(slug),
)
</script>

<template>
  <section class="section">
    <div class="container">
      <p v-if="error" class="state is-error">
        {{ error.message }}
      </p>

      <article v-else-if="post" class="article">
        <header class="head" v-reveal="{ selector: '.rv', stagger: 0.08 }">
          <div class="meta rv">
            <NuxtLink to="/articles" class="back">‹ 全部文章</NuxtLink>
            <span class="cat">{{ categoryText(post.category) }}</span>
            <span v-if="post.is_pinned" class="pin">置顶</span>
          </div>

          <h1 class="title rv">{{ post.title }}</h1>

          <p class="sub rv">
            <span v-if="post.author">{{ post.author.name }} · </span>
            {{ dateText(post.published_at) }} · {{ post.view_count }} 次阅读
          </p>

          <div v-if="post.tags?.length" class="tags rv">
            <span v-for="t in post.tags" :key="t" class="tag">{{ t }}</span>
          </div>
        </header>

        <!-- 正文：后端已渲染并过滤过的 HTML（理由见脚本顶部注释） -->
        <div class="prose" v-html="post.body_html" />

        <footer class="foot">
          <NuxtLink to="/articles" class="back">‹ 返回文章列表</NuxtLink>
        </footer>
      </article>
    </div>
  </section>
</template>

<style scoped>
.state {
  margin-top: clamp(26px, 3vw, 40px);
  font-size: 13.5px;
  color: var(--muted);
}

.state.is-error {
  color: var(--gold);
}

.article {
  max-width: 760px;
}

.head {
  padding-bottom: clamp(18px, 2.2vw, 26px);
  border-bottom: 1px solid var(--line);
}

.meta {
  display: flex;
  align-items: center;
  gap: 10px;
}

.back {
  font-size: 12.5px;
  color: var(--muted);
  text-decoration: none;
  transition: color 0.3s var(--ease);
}

.back:hover {
  color: var(--cyan);
}

.cat {
  padding: 2px 9px;
  border: 1px solid var(--line);
  border-radius: 99px;
  font-size: 11px;
  letter-spacing: 0.06em;
  color: var(--muted);
}

.pin {
  padding: 2px 8px;
  border: 1px solid rgba(242, 209, 141, 0.4);
  border-radius: 99px;
  font-size: 11px;
  color: var(--gold);
}

.title {
  margin-top: 14px;
  font-size: clamp(24px, 3.4vw, 34px);
  line-height: 1.3;
}

.sub {
  margin-top: 10px;
  font-family: var(--mono);
  font-size: 12px;
  color: var(--muted);
}

.tags {
  display: flex;
  flex-wrap: wrap;
  gap: 7px;
  margin-top: 12px;
}

.tag {
  padding: 2px 8px;
  border: 1px solid var(--line);
  border-radius: 6px;
  font-size: 11px;
  color: var(--muted);
}

/* 正文排版的容器类名与项目其它详情页保持一致（`.prose` 是全局样式） */
.prose {
  margin-top: clamp(22px, 2.6vw, 32px);
}

.foot {
  margin-top: clamp(30px, 4vw, 44px);
  padding-top: clamp(16px, 2vw, 22px);
  border-top: 1px solid var(--line);
}

@media (prefers-reduced-motion: reduce) {
  .back {
    transition: none;
  }
}
</style>
