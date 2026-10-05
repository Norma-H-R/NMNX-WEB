<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { fetchAuthorLive, fetchPublicBlog, fetchPublicBlogs, reactToBlog, type Blog, type BlogAttachment } from '~/composables/useBlog'
import { useAccount } from '~/composables/useAccount'
import { ApiError } from '~/composables/useApi'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 博客详情（/blog/{slug}）—— 正文 + 附件 + 互动 + 评论区。
 *
 * **数据来自数据库**（`/api/v1/public/blogs/{slug}`）。
 *
 * ⚠️ 这一版**把 `marked` 去掉了** —— 原来是在前端解析 Markdown 再 `v-html`，
 *    旧注释自己就写着"只对可信内容成立，正式环境必须服务端渲染 + 白名单过滤"。
 *    博客正文是**用户写的 UGC**，所以那个"将来"就是现在：
 *    改为吃后端渲染并过滤过的 `bodyHtml`（`Support\Markdown`，`html_input=strip`）。
 *    此处 `v-html` 因此是安全的 —— **别把这个写法抄到吃用户输入的地方**
 *    （`security.md` 的 P0-2 就是评论那里抄错了）。
 *
 * 左侧那张作者卡走 `GET /public/authors/{id}` —— **已经是真数据**。
 */

const route = useRoute()
const slug = computed(() => String(route.params.slug))

const { data: blog } = await useAsyncData(
  () => `blog:${slug.value}`,
  () => fetchPublicBlog(slug.value),
)

const { data: allBlogs } = await useAsyncData('blog:list', () => fetchPublicBlogs())

/** 正文：后端渲染好的 HTML（**不再自己 `marked.parse`** —— 那是一条 XSS 路子） */
const html = computed(() => blog.value?.bodyHtml ?? '')

/**
 * 作者的公开资料 —— 左侧那张悬浮卡。**真接口**（`GET /public/authors/{id}`）。
 *
 * 博客先到、作者后到，所以这里用 `watch: [blog]` 挂在博客上：
 * 博客一有作者 id 就自动去取，不用自己写"等博客加载完再请求"那套。
 * 取不到（作者被删等）时卡片整块不渲染，不影响正文 —— 所以不抛错。
 */
const { data: author } = await useAsyncData(
  () => `blog:author:${blog.value?.author.id ?? 0}`,
  async () => {
    const id = blog.value?.author.id
    if (!id) return null

    try {
      return await fetchAuthorLive(id)
    } catch {
      return null
    }
  },
  { watch: [blog] },
)

/**
 * 这篇是不是我写的 —— 决定返回按钮回哪儿。
 * 「我的博客」和「公共博客」是两个地方，写死了就会把人送错。
 */
const { logged, sessionReady, user } = useAccount()

/**
 * 判断时把 `sessionReady` 和 `user.id` 一起要上。
 *
 * `logged` 在 `restoreSession` 的**同步段**（读 localStorage）就变 true 了，
 * 而 `user.id` 要等**异步段** `/me` 回来才填上。只看 `logged` 的话，
 * 这中间有一小段"已登录但 id 还是 null"的窗口 —— 本人打开自己的博客
 * 会看到返回按钮先显示"全部博客"、闪一下才变成"我的博客"。
 */
const isMine = computed(
  () => sessionReady.value && logged.value && !!user.id && blog.value?.author.id === user.id,
)

/**
 * 相关推荐：同 tag 的前 3 篇。
 *
 * 从**真数据**里本地筛（用的就是列表接口拿回来的那批）——
 * 后端另有 `/blogs/{slug}/related`，等列表页要分页时再换，现在本地筛省一次请求。
 */
const related = computed(() => {
  const b = blog.value
  if (!b) return []

  return (allBlogs.value ?? [])
    .filter((x) => x.id !== b.id && x.tags.some((t) => b.tags.includes(t)))
    .slice(0, 3)
})

const dateText = (iso: string) => iso.slice(0, 10)

/** 附件图标的字形（不引图标库，够用了） */
const ICON: Record<BlogAttachment['kind'], string> = {
  image: '🖼',
  audio: '♪',
  video: '▶',
  doc: '📄',
  sheet: '▦',
  pdf: '📕',
  other: '📎',
}

const sizeText = (n: number) => (n > 1_048_576 ? `${(n / 1_048_576).toFixed(1)} MB` : `${Math.round(n / 1024)} KB`)

const reacted = ref<{ liked: boolean, favorited: boolean, blocked: boolean }>({
  liked: false,
  favorited: false,
  blocked: false,
})

/** 会员令牌 + 互动失败原因（未登录不发请求、失败要有话可说） */
const { token } = useAccount()
const reactError = ref('')

/**
 * 评论总数 —— **和评论树读同一个接口**，所以两边永远对得上。
 *
 * 以前这里是 `ref(0)` 靠评论树 emit 上来，结果 SSR 阶段拿不到值，
 * 页面上一直显示 0 条（详见 `useCommentCount` 的注释）。
 */
const { total: commentCount } = useCommentCount('blog', computed(() => blog.value?.id))

/*
 * 初始状态**来自服务端**：详情接口带 `mine`（"我点过没"）。
 * 后端对**未登录**返回 `mine: null` —— 那是刻意的："你没登录"和"你没点过赞"是两件事。
 * 数据层已把 null 映射成"三个 false"，这里直接抄过来。
 * 用 watch 而不是直接读：数据是异步到的（先渲染、后填）。
 */
watch(blog, (value) => {
  reacted.value = {
    liked: value?.mine?.liked ?? false,
    favorited: value?.mine?.favorited ?? false,
    blocked: value?.mine?.blocked ?? false,
  }
}, { immediate: true })

/**
 * 互动（点赞 / 收藏 / 拉黑）—— **现在真的写库了**（与列表页同一套三段式）。
 *
 * ① 乐观改本地 → ② 真写库 → ③ 失败回滚并留提示。
 * **回滚是必须的**：只乐观不回滚比不乐观更糟 —— 用户以为点上了，刷新一看没变。
 * 未登录时**不发请求**（会 401），只留一句提示，让人知道"要登录才有互动"。
 */
async function react(type: 'like' | 'favorite' | 'block') {
  const b = blog.value
  if (!b) return

  const key = type === 'like' ? 'liked' : type === 'favorite' ? 'favorited' : 'blocked'
  const wasOn = reacted.value[key]
  const next = !wasOn

  // ① 乐观
  reacted.value[key] = next
  b.stats[type] += next ? 1 : -1

  if (token.value === null) {
    reactError.value = '登录后才能互动。'

    return
  }

  reactError.value = ''

  try {
    // ② 真写库
    await reactToBlog(b.id, type, next, token.value)
  } catch (caught) {
    // ③ 回滚 —— 见函数注释
    reacted.value[key] = wasOn
    b.stats[type] += next ? -1 : 1
    reactError.value = caught instanceof ApiError ? caught.message : '操作没成功，请重试。'
  }
}

useHead(() => ({
  title: blog.value ? `${blog.value.title} · 博客` : '博客 · 南门拈星',
}))
</script>

<template>
  <section class="section">
    <div class="container">
      <!-- 自己的博客 → 回「我的博客」；别人的 → 回公共列表 -->
      <BackFab
        :fallback="isMine ? '/blog/mine' : '/blog'"
        :label="isMine ? '我的博客' : '全部博客'"
      />

      <!-- 原标题滚出页头之后，这条会逐字翻上来（盯的是下面那个 h1） -->
      <StickyTitle v-if="blog" :text="blog.title" />

      <div v-if="blog" class="two">
        <!--
          左侧：作者悬浮卡。宽屏时 sticky 跟着滚，点进他的个人主页。
          （sticky 就是"悬浮"最省事也最稳的写法 —— 不用 fixed + 手算偏移）
        -->
        <aside class="side">
          <div v-if="author" class="who">
            <div class="who__banner" :class="{ 'is-empty': !author.banner }">
              <img v-if="author.banner" :src="author.banner" alt="" />
              <span v-else class="ph" aria-hidden="true" />

              <!--
                头像放在头图**里面**、靠 bottom + translate 骑在下沿上。
                以前它是相对整张卡绝对定位，top 写了个 calc 算头图高度 ——
                那算错了（算出 128px，比头图自身还高），头像就被推到下方压住了名字。
                这样写不依赖卡片宽度，头图多高都骑得准。
              -->
              <span class="who__avatar" :style="{ '--h': author.hue }">
                {{ author.name.charAt(0) }}
              </span>
            </div>

            <div class="who__body">
              <p class="who__name">{{ author.name }}</p>
              <p class="who__bio">{{ author.bio }}</p>

              <ul class="who__stats">
                <li><b>{{ author.stats.posts }}</b><span>篇</span></li>
                <li><b>{{ author.stats.like }}</b><span>赞</span></li>
                <li><b>{{ author.stats.view }}</b><span>阅读</span></li>
              </ul>

              <a
                class="who__go"
                :href="`/u/${author.id}`"
                @click="goWithVeil($event, `/u/${author.id}`)"
              >
                进入他的主页 ›
              </a>
            </div>
          </div>
        </aside>

        <!-- 右侧：正文那一条 -->
        <div class="main">
          <header class="head">
          <div class="head__tags">
            <span v-for="t in blog.tags" :key="t" class="tag">{{ t }}</span>
            <span v-if="blog.status === 'draft'" class="tag tag--draft">草稿</span>
          </div>

          <h1 id="page-title" class="title">{{ blog.title }}</h1>

          <div class="meta">
            <span class="who">{{ blog.author.name }}</span>
            <span class="dot">·</span>
            <span>{{ dateText(blog.publishedAt) }}</span>
            <span class="dot">·</span>
            <span>{{ blog.stats.view }} 阅读</span>
            <!-- 评论数由评论树报上来（见 commentCount 的说明），发完评论就地变 -->
            <span class="dot">·</span>
            <span>{{ commentCount }} 条评论</span>
          </div>
        </header>

        <!-- 封面：没有就是占位块 -->
        <div class="cover" :class="{ 'is-empty': !blog.cover }">
          <img v-if="blog.cover" :src="blog.cover" alt="" />
          <span v-else class="ph" aria-hidden="true" />
        </div>

        <!-- 互动条 -->
        <div class="react">
          <button
            type="button"
            class="rbtn rbtn--like"
            :class="{ 'is-on': reacted.liked }"
            @click="react('like')"
          >
            <span class="rbtn__i">♥</span> 点赞 {{ blog.stats.like }}
          </button>
          <button
            type="button"
            class="rbtn rbtn--fav"
            :class="{ 'is-on': reacted.favorited }"
            @click="react('favorite')"
          >
            <span class="rbtn__i">★</span> 收藏 {{ blog.stats.favorite }}
          </button>
          <button
            type="button"
            class="rbtn rbtn--block"
            :class="{ 'is-on': reacted.blocked }"
            @click="react('block')"
          >
            <span class="rbtn__i">⊘</span> 不想再看 {{ blog.stats.block }}
          </button>
        </div>

        <!--
          互动失败的原因。
          ⚠️ 以前 `reactError` 只赋值、**模板里没有位置** —— 点赞失败时
          数字会回滚（乐观更新那套生效 ✓），但用户看不到"为什么不成功"，
          只会以为"点了没反应"。CommentThread 那边早就补了，这里一直漏着。
        -->
        <p v-if="reactError" class="react-err" role="status">{{ reactError }}</p>

        <!-- 正文：Markdown 渲染（XSS 说明见脚本顶部） -->
        <article class="prose" v-html="html" />

        <!-- 附件：按后端给的 kind 出不同卡片 -->
        <div v-if="blog.atts.length" class="atts">
          <h2 class="atts__title">附件 <span>{{ blog.atts.length }}</span></h2>

          <ul class="atts__list">
            <li v-for="a in blog.atts" :key="a.id" class="att" :class="`att--${a.kind}`">
              <!-- 图片：直接铺开 -->
              <template v-if="a.kind === 'image'">
                <img :src="a.url" :alt="a.name" loading="lazy" />
                <p class="att__name">{{ a.name }}</p>
              </template>

              <!-- 音视频：内嵌播放器 -->
              <template v-else-if="a.kind === 'audio' || a.kind === 'video'">
                <audio v-if="a.kind === 'audio'" class="att__player" controls :src="a.url" />
                <video v-else class="att__player" controls :src="a.url" />
                <p class="att__name">{{ a.name }}</p>
              </template>

              <!-- 文件：图标 + 名字 + 大小 + 下载 -->
              <template v-else>
                <div class="att__row">
                  <span class="att__icon" aria-hidden="true">{{ ICON[a.kind] }}</span>
                  <div class="att__info">
                    <p class="att__name">{{ a.name }}</p>
                    <p class="att__size">{{ a.kind.toUpperCase() }} · {{ sizeText(a.size) }}</p>
                  </div>
                  <a class="att__dl" :href="a.url" download>下载</a>
                </div>
              </template>
            </li>
          </ul>
        </div>

          <!-- 评论：插件，只认 targetType / targetId（论坛、文章将来插同一套） -->
          <CommentThread
            :target-type="'blog'"
            :target-id="blog.id"
            @count="commentCount = $event"
          />

          <!-- 相关推荐 -->
          <div v-if="related.length" class="rel">
            <h2 class="rel__title">相关</h2>
            <ul class="rel__list">
              <li v-for="r in related" :key="r.id">
                <a :href="`/blog/${r.slug}`" @click="goWithVeil($event, `/blog/${r.slug}`)">
                  {{ r.title }}
                </a>
              </li>
            </ul>
          </div>
        </div>
      </div>

      <template v-else>
        <p class="eyebrow">博客</p>
        <h1 class="title">没有找到<em>这篇博客</em></h1>
        <p class="lead">它可能已经被作者删除，或者链接拼错了。</p>

        <p class="acts">
          <a class="btn" href="/blog" @click="goWithVeil($event, '/blog')">
            <span>看看全部博客</span>
          </a>
        </p>
      </template>
    </div>
  </section>
</template>

<style scoped>
/* ---------------------------- 两栏骨架 ---------------------------- */
.two {
  display: grid;
  grid-template-columns: 264px minmax(0, 1fr);
  gap: clamp(20px, 2.6vw, 36px);
  align-items: start;
}

.side {
  /* 悬浮：跟着滚但停在视口里。sticky 比 fixed 省事，也不用算偏移 */
  position: sticky;
  top: 96px;
}

.main {
  min-width: 0;
  max-width: 780px;
}

/* ---------------------------- 作者卡 ---------------------------- */
.who {
  position: relative;
  border: 1px solid var(--line);
  border-radius: 16px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.01));
  overflow: hidden;
}

.who__banner {
  /* 头像相对它定位（骑在下沿上） */
  position: relative;
  aspect-ratio: 16 / 7;
  background: #0b0f1a;
}

.who__banner img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.who__banner .ph {
  display: block;
  width: 100%;
  height: 100%;
  background-image: repeating-linear-gradient(
    -45deg,
    rgba(255, 255, 255, 0.05),
    rgba(255, 255, 255, 0.05) 8px,
    transparent 8px,
    transparent 16px
  );
}

.who__avatar {
  position: absolute;
  /* 骑在头图下沿上：贴着底、再往下挪自己的一半 */
  left: 16px;
  bottom: 0;
  translate: 0 50%;
  display: grid;
  place-items: center;
  width: 46px;
  height: 46px;
  border: 3px solid var(--bg);
  border-radius: 50%;
  background: linear-gradient(140deg, hsl(var(--h), 70%, 62%), hsl(calc(var(--h) + 40), 66%, 50%));
  color: #06070d;
  font-size: 18px;
  font-weight: 600;
}

.who__body {
  /* 上面留够：头像骑下来会吃掉约半个身位，不留就会压到名字上 */
  padding: 30px 16px 16px;
}

.who__name {
  font-size: 15px;
  font-weight: 500;
}

.who__bio {
  margin-top: 8px;
  font-size: 12.5px;
  line-height: 1.75;
  color: var(--muted);
}

.who__stats {
  display: flex;
  gap: 16px;
  margin: 14px 0 0;
  padding: 12px 0 0;
  border-top: 1px solid var(--line);
  list-style: none;
}

.who__stats li {
  display: flex;
  align-items: baseline;
  gap: 4px;
}

.who__stats b {
  font-family: var(--mono);
  font-size: 14px;
  font-weight: 500;
  color: var(--text);
}

.who__stats span {
  font-size: 11px;
  color: var(--muted);
}

.who__go {
  display: block;
  margin-top: 14px;
  padding: 9px 0;
  border: 1px solid rgba(110, 231, 255, 0.35);
  border-radius: 99px;
  text-align: center;
  font-size: 12.5px;
  color: var(--cyan);
  background: rgba(110, 231, 255, 0.07);
  transition: background 0.35s var(--ease), border-color 0.35s var(--ease);
}

.who__go:hover {
  background: rgba(110, 231, 255, 0.14);
  border-color: var(--cyan);
}

.back {
  display: inline-block;
  margin-bottom: clamp(18px, 2vw, 26px);
  font-size: 13px;
  letter-spacing: 0.06em;
  color: var(--muted);
  transition: color 0.35s var(--ease);
}

.back:hover {
  color: var(--cyan);
}

.head__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.tag {
  padding: 2px 8px;
  border: 1px solid var(--line);
  border-radius: 6px;
  font-size: 11px;
  letter-spacing: 0.06em;
  color: var(--muted);
}

.tag--draft {
  border-color: rgba(242, 209, 141, 0.4);
  color: var(--gold);
}

.title {
  margin-top: 14px;
}

.meta {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 12px;
  font-size: 12.5px;
  color: var(--muted);
}

.meta .who {
  color: var(--text-dim);
}

.meta .dot {
  opacity: 0.5;
}

/* ---------------------------- 封面 ---------------------------- */
.cover {
  margin-top: clamp(20px, 2.4vw, 30px);
  aspect-ratio: 16 / 9;
  border: 1px solid var(--line);
  border-radius: 14px;
  background: #0b0f1a;
  overflow: hidden;
}

.cover img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.cover .ph {
  display: block;
  width: 100%;
  height: 100%;
  background-image: repeating-linear-gradient(
    -45deg,
    rgba(255, 255, 255, 0.045),
    rgba(255, 255, 255, 0.045) 10px,
    transparent 10px,
    transparent 20px
  );
}

/* ---------------------------- 互动条 ---------------------------- */
.react {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 16px;
}

/* 互动失败提示：紧跟在按钮下面一行 */
.react-err {
  margin-top: 10px;
  padding: 9px 14px;
  border: 1px solid rgba(255, 155, 155, 0.3);
  border-radius: 10px;
  background: rgba(255, 155, 155, 0.07);
  font-size: 12.5px;
  color: #ffb4b4;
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

.rbtn--like.is-on {
  color: var(--cyan);
  border-color: rgba(110, 231, 255, 0.5);
  background: rgba(110, 231, 255, 0.1);
}

.rbtn--fav.is-on {
  color: var(--gold);
  border-color: rgba(242, 209, 141, 0.5);
  background: rgba(242, 209, 141, 0.1);
}

.rbtn--block.is-on {
  color: #ff9b9b;
  border-color: rgba(255, 155, 155, 0.45);
  background: rgba(255, 155, 155, 0.1);
}

/* ---------------------------- 正文 ---------------------------- */
.prose {
  margin-top: clamp(26px, 3vw, 40px);
  font-size: 15.5px;
  line-height: 2;
  color: var(--text-dim);
}

.prose :deep(h2) {
  margin: 34px 0 12px;
  font-size: 19px;
  font-weight: 500;
  color: var(--text);
}

.prose :deep(p) {
  margin: 14px 0;
}

.prose :deep(strong) {
  color: var(--text);
  font-weight: 500;
}

.prose :deep(a) {
  color: var(--cyan);
  border-bottom: 1px solid rgba(110, 231, 255, 0.35);
}

.prose :deep(ul),
.prose :deep(ol) {
  margin: 14px 0;
  padding-left: 22px;
}

.prose :deep(li) {
  margin: 6px 0;
}

.prose :deep(blockquote) {
  margin: 20px 0;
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
  margin: 20px 0;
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

.prose :deep(img) {
  margin: 20px 0;
  border: 1px solid var(--line);
  border-radius: 12px;
}

.prose :deep(table) {
  width: 100%;
  margin: 20px 0;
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

/* ---------------------------- 附件 ---------------------------- */
.atts {
  margin-top: clamp(30px, 3.4vw, 44px);
  padding-top: clamp(22px, 2.4vw, 30px);
  border-top: 1px solid var(--line);
}

.atts__title {
  font-size: 13px;
  font-weight: 500;
  letter-spacing: 0.22em;
  text-transform: uppercase;
  color: var(--muted);
}

.atts__title span {
  margin-left: 6px;
  font-family: var(--mono);
  letter-spacing: 0;
  color: var(--text-dim);
}

.atts__list {
  display: grid;
  gap: 10px;
  margin: 16px 0 0;
  padding: 0;
  list-style: none;
}

.att {
  padding: 12px 14px;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.022);
}

.att--image {
  padding: 0;
  border: 0;
  background: transparent;
}

.att--image img {
  display: block;
  width: 100%;
  border: 1px solid var(--line);
  border-radius: 12px;
}

.att__player {
  display: block;
  width: 100%;
  border-radius: 10px;
}

.att__row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.att__icon {
  flex: none;
  display: grid;
  place-items: center;
  width: 34px;
  height: 34px;
  border: 1px solid var(--line);
  border-radius: 9px;
  font-size: 15px;
}

.att__info {
  flex: 1;
  min-width: 0;
}

.att__name {
  margin-top: 8px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13px;
  color: var(--text);
}

.att__row .att__name {
  margin-top: 0;
}

.att__size {
  margin-top: 3px;
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

.att__dl {
  flex: none;
  padding: 6px 14px;
  border: 1px solid var(--line-strong);
  border-radius: 99px;
  font-size: 12.5px;
  color: var(--text-dim);
  transition: color 0.3s var(--ease), border-color 0.3s var(--ease);
}

.att__dl:hover {
  color: var(--cyan);
  border-color: var(--cyan);
}

/* ---------------------------- 相关 ---------------------------- */
.rel {
  margin-top: clamp(30px, 3.4vw, 44px);
  padding-top: clamp(20px, 2.2vw, 28px);
  border-top: 1px solid var(--line);
}

.rel__title {
  font-size: 13px;
  font-weight: 500;
  letter-spacing: 0.22em;
  text-transform: uppercase;
  color: var(--muted);
}

.rel__list {
  margin: 14px 0 0;
  padding: 0;
  list-style: none;
}

.rel__list li + li {
  margin-top: 9px;
}

.rel__list a {
  font-size: 14px;
  color: var(--text-dim);
  transition: color 0.3s var(--ease);
}

.rel__list a:hover {
  color: var(--cyan);
}

.acts {
  margin-top: clamp(26px, 2.8vw, 38px);
}

@media (prefers-reduced-motion: reduce) {
  .back,
  .rbtn,
  .att__dl,
  .rel__list a {
    transition: none;
  }
}
</style>
