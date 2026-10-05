<script setup lang="ts">
import { computed, ref } from 'vue'
import { boardName, boardSlug, fetchPublicPost, fetchPublicPosts } from '~/composables/useForum'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 帖子详情（/forum/{slug}）—— **数据来自数据库**。
 *
 * ⚠️ 和博客详情的关键区别：**论坛详情页不做静态预渲染**（见 02-content.md 的缓存策略）——
 *    论坛高频写入，每条回复都重新生成 HTML 会把构建撑爆。生产环境这里应该是
 *    客户端拉数据 + 短 TTL。
 *
 * ⚠️ 这一版**把 `marked` 去掉了**，理由与博客/产品详情一样：
 *    帖子正文是**用户写的 UGC**，前端自己解析 Markdown 再 `v-html`
 *    等于绕过后端那道过滤（`security.md` 的 P0-2 / #3）。
 *    改为吃后端渲染并过滤过的 `bodyHtml`（`Support\Markdown`，`html_input=strip`）。
 *
 * 评论区**直接复用同一套插件**，只把 `targetType` 换成 `forum_post` —— 一行代码的差别。
 * ⚠️ 但评论数据本身**仍是假的**（`useComments.ts`），见 coordination.md 的待办。
 */

const route = useRoute()
const slug = computed(() => String(route.params.slug))

const { data: post } = await useAsyncData(
  () => `forum:${slug.value}`,
  () => fetchPublicPost(slug.value),
)

const { data: allPosts } = await useAsyncData('forum:posts', () => fetchPublicPosts())

/** 正文：后端渲染好的 HTML（**不再自己 `marked.parse`** —— 那是一条 XSS 路子） */
const html = computed(() => post.value?.bodyHtml ?? '')

/** 同版块的其它帖子：从**真数据**里本地筛（后端的顺序已经排好，不再重排） */
const siblings = computed(() => {
  const p = post.value
  if (!p) return []

  return (allPosts.value ?? []).filter((x) => x.boardId === p.boardId && x.id !== p.id).slice(0, 5)
})

const liked = ref(false)
const favorited = ref(false)

/**
 * 回复数 —— 与评论树读**同一个接口**，两边永远对得上。
 * （以前用 `post.commentCount` 那个快照，发完回复不会变；详情接口也不带这个字段。）
 */
const { total: commentCount } = useCommentCount(
  'forum_post',
  computed(() => post.value?.id),
)

const dateText = (iso: string) => iso.slice(0, 10)

useHead(() => ({
  title: post.value ? `${post.value.title} · 论坛` : '论坛 · 南门拈星',
}))
</script>

<template>
  <section class="section">
    <!--
      回**这个版块**的帖子列表，比回论坛首页更贴"上一层" ——
      用户是从某个版里点进来的，退回去当然该看到那个版。
      帖子取不到时才退回论坛首页。
    -->
    <BackFab
      :fallback="post ? `/forum?board=${boardSlug(post.boardId)}` : '/forum'"
      :label="post ? boardName(post.boardId) : '返回论坛'"
    />

    <!-- 原标题滚出页头之后，这条会逐字翻上来 -->
    <StickyTitle v-if="post" :text="post.title" />

    <div class="container">
      <template v-if="post">
        <nav class="crumb">
          <a href="/forum" @click="goWithVeil($event, '/forum')">论坛</a>
          <span class="crumb__sep">/</span>
          <a
            :href="`/forum?board=${boardSlug(post.boardId)}`"
            @click="goWithVeil($event, `/forum?board=${boardSlug(post.boardId)}`)"
          >
            {{ boardName(post.boardId) }}
          </a>
        </nav>

        <header class="head">
          <h1 id="page-title" class="title">
            <span v-if="post.pin" class="pin">置顶</span>
            {{ post.title }}
          </h1>

          <div class="meta">
            <span class="avatar">{{ post.author.name.charAt(0) }}</span>
            <span class="meta__who">{{ post.author.name }}</span>
            <span class="dot">·</span>
            <span>{{ dateText(post.createdAt) }}</span>
            <span class="dot">·</span>
            <span>{{ post.views }} 浏览</span>
            <span class="dot">·</span>
            <span>{{ commentCount }} 回复</span>
          </div>
        </header>

        <div class="react">
          <button type="button" class="rbtn" :class="{ 'is-on': liked }" @click="liked = !liked">
            <span class="rbtn__i">♥</span> 有用 {{ post.likes + (liked ? 1 : 0) }}
          </button>
          <button
            type="button"
            class="rbtn rbtn--fav"
            :class="{ 'is-on': favorited }"
            @click="favorited = !favorited"
          >
            <span class="rbtn__i">★</span> 收藏
          </button>
        </div>

        <article class="prose" v-html="html" />

        <!--
          评论区：同一套插件，只换 targetType。
          `@count` 接住评论树报上来的总数，发完回复就地更新上面那个数字。
        -->
        <CommentThread
          target-type="forum_post"
          :target-id="post.id"
          @count="commentCount = $event"
        />

        <div v-if="siblings.length" class="sib">
          <h2 class="sib__title">同版其它帖子</h2>
          <ul class="sib__list">
            <li v-for="s in siblings" :key="s.id">
              <a :href="`/forum/${s.slug}`" @click="goWithVeil($event, `/forum/${s.slug}`)">
                {{ s.title }}
              </a>
              <span class="sib__n">{{ s.commentCount }} 回复</span>
            </li>
          </ul>
        </div>
      </template>

      <template v-else>
        <p class="eyebrow">论坛</p>
        <h1 class="title">没有找到<em>这个帖子</em></h1>
        <p class="lead">它可能已经被删除了，或者链接拼错了。</p>

        <p class="acts">
          <a class="btn" href="/forum" @click="goWithVeil($event, '/forum')">
            <span>回到论坛</span>
          </a>
        </p>
      </template>
    </div>
  </section>
</template>

<style scoped>
.crumb {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 14px;
  font-size: 12.5px;
  color: var(--muted);
}

.crumb a {
  transition: color 0.3s var(--ease);
}

.crumb a:hover {
  color: var(--cyan);
}

.crumb__sep {
  opacity: 0.5;
}

.title {
  display: flex;
  align-items: center;
  gap: 12px;
}

.pin {
  flex: none;
  padding: 3px 10px;
  border: 1px solid rgba(242, 209, 141, 0.45);
  border-radius: 6px;
  font-size: 11.5px;
  font-weight: 400;
  color: var(--gold);
}

.meta {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 14px;
  font-size: 12.5px;
  color: var(--muted);
}

.avatar {
  display: grid;
  place-items: center;
  width: 22px;
  height: 22px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-dim);
  font-size: 11px;
}

.meta__who {
  color: var(--text-dim);
}

.dot {
  opacity: 0.5;
}

.react {
  display: flex;
  gap: 8px;
  margin-top: 18px;
}

.rbtn {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 8px 16px;
  border: 1px solid var(--line-strong);
  border-radius: 99px;
  background: transparent;
  color: var(--text-dim);
  font: inherit;
  font-size: 13px;
  font-variant-numeric: tabular-nums;
  cursor: pointer;
  transition: color 0.3s var(--ease), border-color 0.3s var(--ease), background 0.3s var(--ease);
}

.rbtn__i {
  font-size: 14px;
  line-height: 1;
}

.rbtn:hover {
  color: var(--text);
  border-color: var(--cyan);
}

.rbtn.is-on {
  color: var(--cyan);
  border-color: rgba(110, 231, 255, 0.5);
  background: rgba(110, 231, 255, 0.1);
}

.rbtn--fav.is-on {
  color: var(--gold);
  border-color: rgba(242, 209, 141, 0.5);
  background: rgba(242, 209, 141, 0.1);
}

.prose {
  max-width: 780px;
  margin-top: clamp(22px, 2.6vw, 32px);
  font-size: 15px;
  line-height: 1.95;
  color: var(--text-dim);
}

.prose :deep(h2) {
  margin: 30px 0 12px;
  font-size: 18px;
  color: var(--text);
}

.prose :deep(p) {
  margin: 13px 0;
}

.prose :deep(ul),
.prose :deep(ol) {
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

.prose :deep(code) {
  padding: 2px 6px;
  border-radius: 5px;
  background: rgba(255, 255, 255, 0.07);
  font-family: var(--mono);
  font-size: 13px;
  color: var(--cyan);
}

.prose :deep(pre) {
  margin: 18px 0;
  padding: 14px 16px;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: rgba(0, 0, 0, 0.35);
  overflow-x: auto;
}

.prose :deep(pre code) {
  padding: 0;
  background: transparent;
  color: var(--text-dim);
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

.sib {
  margin-top: clamp(30px, 3.4vw, 44px);
  padding-top: clamp(20px, 2.2vw, 28px);
  border-top: 1px solid var(--line);
}

.sib__title {
  font-size: 13px;
  font-weight: 500;
  letter-spacing: 0.22em;
  text-transform: uppercase;
  color: var(--muted);
}

.sib__list {
  margin: 14px 0 0;
  padding: 0;
  list-style: none;
}

.sib__list li {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 14px;
  padding: 9px 0;
}

.sib__list a {
  font-size: 14px;
  color: var(--text-dim);
  transition: color 0.3s var(--ease);
}

.sib__list a:hover {
  color: var(--cyan);
}

.sib__n {
  flex: none;
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

.acts {
  margin-top: clamp(26px, 2.8vw, 38px);
}
</style>
