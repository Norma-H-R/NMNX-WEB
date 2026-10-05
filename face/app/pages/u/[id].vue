<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { fetchAuthorBlogsLive, fetchAuthorLive } from '~/composables/useBlog'
import { goWithVeil } from '~/composables/usePageLink'
import { refreshMyDecor, saveDecor, uploadDecorImage } from '~/composables/useProfileDecor'

/**
 * 作者的个人主页（/u/{id}）—— 也就是他的**博客主页**。
 *
 * 这是"装修"的落点：作者将来能自己换主题色、换头图、写简介、置顶几篇。
 * 本期只把**数据形状**和布局定下来，装修编辑器是后面的事：
 *   · `hue`     主题色相   → 换一个数，整页的点缀色跟着变
 *   · `banner`  头图       → 没上传就是占位块（同封面那套规则）
 *   · `bio`     简介
 *   · `decorated` 是否装修过 —— 没装修的走默认样式
 *
 * 数据走 useBlog 的**真接口**：GET /api/v1/public/authors/{id}。
 *
 * ⚠️ 装修已从 localStorage 改为**服务端**（2026-10-05）：
 *    写 `PATCH /api/v1/member/profile/decor`，读由作者接口一并返回。
 *    所以本页**不再有 `readImage` / `setDecor` / `clearDecor`** ——
 *    图片先走上传接口拿 URL，再存 URL（细节见 useProfileDecor 文件头）。
 */

const route = useRoute()

/**
 * 作者资料 —— **真接口**（`GET /api/v1/public/authors/{id}`）。
 *
 * ⚠️ 这里从"同步 computed"改成了 `useAsyncData`：
 *    以前 `fetchAuthor` 是本地造假数据、**同步**返回，所以能直接写进 `computed`。
 *    接了接口之后它变成 **async** —— 再用 `computed` 拿到的会是 Promise 而不是数据，
 *    整个页面的响应式都会崩。这是这次改造最容易踩的地方。
 */
const { data: author, error } = await useAsyncData(
  () => `author:${route.params.id}`,
  () => fetchAuthorLive(Number(route.params.id)),
)

/**
 * 他的已发布博客。**依赖作者加载完**才能拿 id —— 所以用 `watch` 而不是并列的 `useAsyncData`。
 */
const { data: blogsData } = await useAsyncData(
  () => `author:blogs:${route.params.id}`,
  () => fetchAuthorBlogsLive(Number(route.params.id)),
  // 作者不存在时后端返回 404，列表接口拿不到有意义的结果就先不请求
  { watch: [author] },
)

const blogs = computed(() => blogsData.value ?? [])

/**
 * 装修改完要让页面立刻反映出来。
 *
 * 装修现在**存在服务端**（`PATCH /api/v1/member/profile/decor`），
 * 而公开的作者接口也读同一批列，所以改完只需**重打一次作者接口**。
 *
 * `refreshNuxtData` 返回的 Promise 不用 await —— 面板不用等它，
 * 让它自己回来触发重渲就行。
 */
function refreshAuthor() {
  void refreshNuxtData(`author:${route.params.id}`)
}

// ---------------------------------------------------------------------------
// 装修（只有本人能看到面板）
// ---------------------------------------------------------------------------
const { logged, sessionReady, user, token } = useAccount()

/**
 * 同 `blog/[slug].vue`：`sessionReady` 与 `user.id` 都要就绪。
 * `logged` 在同步段就变 true，但 `user.id` 要等异步段 `/me` 回来 ——
 * 只看 `logged` 的话，本人看自己的主页会先"没有装修面板"、闪一下才出来。
 */
const isMe = computed(
  () => sessionReady.value && logged.value && !!user.id && author.value?.id === user.id,
)

/** 装修操作的忙碌/失败态 —— 以前是纯本地操作，不会失败，所以没有这两个状态 */
const decoBusy = ref(false)
const decoError = ref('')

/**
 * 选图 → **先上传拿 URL** → 再把 URL 存进装修。
 *
 * ⚠️ 这里原来是 `readImage()`（`FileReader` 转 base64 存 localStorage）。
 *    改成走上传接口的理由见 `useProfileDecor` 文件头：
 *    base64 一条几十上百 KB，塞进 `users` 表会让行变胖，
 *    而"按作者取博客列表"这类查询每次都拖着它。
 *
 * @param e 文件选择事件
 * @param field 存到哪个字段（banner / avatar）
 */
async function pickImage(e: Event, field: 'banner' | 'avatar') {
  const input = e.target as HTMLInputElement
  const f = input.files?.[0]

  // 选完就清空 input 的 value —— 否则连选同一张图不会再触发 change
  input.value = ''

  if (!f || !token.value) return

  decoBusy.value = true
  decoError.value = ''

  try {
    const url = await uploadDecorImage(f, token.value)
    await saveDecor({ [field]: url }, token.value)
    refreshAuthor()
  } catch (err) {
    // 后端的原话要显示出来（类型不允许 / 太大 / 未登录都在这里）
    decoError.value = (err as { message?: string })?.message ?? '上传失败，请稍后重试'
  } finally {
    decoBusy.value = false
  }
}

function pickBanner(e: Event) {
  void pickImage(e, 'banner')
}

function pickAvatar(e: Event) {
  void pickImage(e, 'avatar')
}

/**
 * 把我自己的装修从服务端同步进本地缓存。
 *
 * 为什么要有这一步：本地缓存（localStorage）现在只是**首屏加速**用的，
 * 真相在服务端。而别人（以及换台机器的自己）看到的装修**只能来自服务端** ——
 * 所以看完自己的页后把服务端结果写进缓存，下次进站首屏就有东西可看，
 * 不会先闪一下"没装修"的默认样式。
 *
 * ⚠️ 只在 `isMe` 成立时调 —— 接口是 `/member/profile/decor`（读"我的"），
 *    对别人的主页调它只会白拿一份自己的数据。
 */
onMounted(() => {
  if (!token.value || !user.id) return

  void refreshMyDecor(token.value, user.id).catch(() => {
    // 拿不到就算了：页面本来就有服务端返回的装修，缓存只是锦上添花
  })
})

/** 改简介 —— 同样落服务端（`change` 事件，失焦或回车才触发，不会每敲一个字打一次） */
async function saveBio(v: string) {
  if (!author.value || !token.value) return
  if (v === author.value.bio) return

  decoBusy.value = true
  decoError.value = ''

  try {
    await saveDecor({ bio: v }, token.value)
    refreshAuthor()
  } catch (err) {
    decoError.value = (err as { message?: string })?.message ?? '保存失败，请稍后重试'
  } finally {
    decoBusy.value = false
  }
}

/**
 * 恢复默认 —— 四项一起清掉。
 *
 * ⚠️ 这里**不能只清本地缓存**（原来那样）：真相已经在服务端，
 *    只清本地的话刷新一下装修又回来了（而用户以为自己清掉了）。
 *    所以对四个字段各传一次 `null` / 空串 —— 后端把 null 视为"清掉那一项"。
 */
async function reset() {
  if (!author.value || !token.value) return
  if (!window.confirm('把顶图、头像、简介、主题色都恢复成默认？')) return

  decoBusy.value = true
  decoError.value = ''

  try {
    await saveDecor({ banner: null, avatar: null, bio: '', hue: null }, token.value)
    refreshAuthor()
  } catch (err) {
    decoError.value = (err as { message?: string })?.message ?? '恢复失败，请稍后重试'
  } finally {
    decoBusy.value = false
  }
}

useHead(() => ({
  title: author.value ? `${author.value.name} 的主页 · 博客` : '作者主页 · 南门拈星',
}))

const dateText = (iso: string) => iso.slice(0, 10)
</script>

<template>
  <section class="section">
    <!--
      返回的落点要**看情况**：
        看自己的主页（多半是从「装修主页」点进来的）→ 回「我的博客」
        看别人的主页 → 回公共博客
      有历史记录时仍然优先 back()（那才是最准的来路），这里只是没历史时的兜底。
    -->
    <BackFab
      :fallback="isMe ? '/blog/mine' : '/blog'"
      :label="isMe ? '我的博客' : '公共博客'"
    />

    <div class="container">
      <template v-if="author">
        <!-- 头图 + 身份 -->
        <div class="hero" :style="{ '--h': author.hue }">
          <div class="hero__banner" :class="{ 'is-empty': !author.banner }">
            <img v-if="author.banner" :src="author.banner" alt="" />
            <span v-else class="ph" aria-hidden="true" />
          </div>

          <div class="hero__bar">
            <span class="hero__avatar">
              <img v-if="author.avatar" :src="author.avatar" :alt="author.name" >
              <template v-else>{{ author.name.charAt(0) }}</template>
            </span>

            <div class="hero__id">
              <h1 class="hero__name">{{ author.name }}</h1>
              <p class="hero__bio">{{ author.bio }}</p>
            </div>

            <span v-if="author.decorated" class="hero__tag">已装修</span>
          </div>
        </div>

        <!--
          装修面板：**只有本人看得到**。
          用户要求能自定义顶图和小图 —— 选完立刻生效（存在 localStorage，
          见 useProfileDecor 的说明），不用等后端。
        -->
        <div v-if="isMe" class="deco">
          <div class="deco__cap">装修我的主页</div>

          <div class="deco__row">
            <span class="deco__k">顶图</span>
            <label class="deco__pick">
              <input type="file" accept="image/*" hidden @change="pickBanner" >
              <span>{{ author.banner ? '换一张' : '选择图片' }}</span>
            </label>
          </div>

          <div class="deco__row">
            <span class="deco__k">小图（头像）</span>
            <label class="deco__pick">
              <input type="file" accept="image/*" hidden @change="pickAvatar" >
              <span>{{ author.avatar ? '换一张' : '选择图片' }}</span>
            </label>
          </div>

          <div class="deco__row">
            <label class="deco__k" for="deco-bio">简介</label>
            <input
              id="deco-bio"
              :value="author.bio"
              class="deco__in"
              maxlength="60"
              placeholder="一句话介绍自己"
              @change="saveBio(($event.target as HTMLInputElement).value)"
            >
          </div>

          <div class="deco__foot">
            <span class="deco__tip">
              <template v-if="decoBusy">正在保存…</template>
              <template v-else-if="decoError">{{ decoError }}</template>
              <template v-else>改完立刻生效，所有人可见</template>
            </span>
            <button type="button" class="deco__reset" :disabled="decoBusy" @click="reset">恢复默认</button>
          </div>
        </div>

        <!-- 数据 -->
        <ul class="stats">
          <li>
            <span class="stats__k">博客</span>
            <span class="stats__v">{{ author.stats.posts }}</span>
          </li>
          <li class="stats__i--like">
            <span class="stats__k">总点赞</span>
            <span class="stats__v">{{ author.stats.like }}</span>
          </li>
          <li class="stats__i--fav">
            <span class="stats__k">总收藏</span>
            <span class="stats__v">{{ author.stats.favorite }}</span>
          </li>
          <li>
            <span class="stats__k">总阅读</span>
            <span class="stats__v">{{ author.stats.view }}</span>
          </li>
        </ul>

        <!-- 他写的博客 -->
        <h2 class="sec">他的博客</h2>

        <ul class="posts">
          <li v-for="b in blogs" :key="b.id" class="post">
            <a
              class="post__cover"
              :class="{ 'is-empty': !b.cover }"
              :href="`/blog/${b.slug}`"
              @click="goWithVeil($event, `/blog/${b.slug}`)"
            >
              <img v-if="b.cover" :src="b.cover" alt="" loading="lazy" />
              <span v-else class="ph" aria-hidden="true" />
            </a>

            <div class="post__body">
              <a
                class="post__title"
                :href="`/blog/${b.slug}`"
                @click="goWithVeil($event, `/blog/${b.slug}`)"
              >
                {{ b.title }}
              </a>
              <p class="post__ex">{{ b.excerpt }}</p>
              <p class="post__meta">
                {{ dateText(b.publishedAt) }} · {{ b.stats.view }} 阅读 ·
                ♥ {{ b.stats.like }} · ★ {{ b.stats.favorite }} · {{ b.stats.comment }} 条评论
              </p>
            </div>
          </li>
        </ul>

        <p v-if="!blogs.length" class="empty">他还没有发布过博客。</p>

        <p class="back">
          <a class="btn" href="/blog" @click="goWithVeil($event, '/blog')">
            <span>回到公共博客</span>
          </a>
        </p>
      </template>

      <template v-else-if="error">
        <p class="eyebrow">作者</p>
        <h1 class="title">没有找到<em>这位作者</em></h1>
        <p class="lead">
          {{ error.statusCode === 404 ? '这个链接指向的用户不存在。' : '资料没能加载出来，稍后再试。' }}
        </p>

        <p class="back">
          <a class="btn" href="/blog" @click="goWithVeil($event, '/blog')">
            <span>回到公共博客</span>
          </a>
        </p>
      </template>

      <template v-else>
        <p class="eyebrow">作者</p>
        <h1 class="title">正在<em>读取资料</em></h1>
      </template>
    </div>
  </section>
</template>

<style scoped>
/* ---------------------------- 头图 ---------------------------- */
.hero {
  border: 1px solid var(--line);
  border-radius: 18px;
  overflow: hidden;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.01));
}

.hero__banner {
  aspect-ratio: 16 / 4;
  background: #0b0f1a;
}

.hero__banner img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

/* 头图颜色带一点作者的主题色，好让"装修"看得出来 */
.hero__banner.is-empty .ph {
  display: block;
  width: 100%;
  height: 100%;
  background:
    linear-gradient(
      120deg,
      hsl(var(--h), 60%, 40%, 0.45),
      transparent 60%
    ),
    repeating-linear-gradient(
      -45deg,
      rgba(255, 255, 255, 0.045),
      rgba(255, 255, 255, 0.045) 10px,
      transparent 10px,
      transparent 20px
    );
}

.hero__bar {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 14px 20px 18px;
}

.hero__avatar {
  flex: none;
  display: grid;
  place-items: center;
  width: 62px;
  height: 62px;
  margin-top: -40px;
  border: 3px solid var(--bg);
  border-radius: 50%;
  background: linear-gradient(140deg, hsl(var(--h), 70%, 62%), hsl(calc(var(--h) + 40), 66%, 50%));
  color: #06070d;
  font-size: 24px;
  font-weight: 600;
}

.hero__id {
  flex: 1;
  min-width: 0;
}

.hero__name {
  font-size: clamp(19px, 2.2vw, 24px);
  font-weight: 500;
}

.hero__bio {
  margin-top: 6px;
  font-size: 13px;
  color: var(--muted);
}

.hero__tag {
  flex: none;
  padding: 3px 11px;
  border: 1px solid hsl(var(--h), 70%, 60%, 0.4);
  border-radius: 99px;
  font-size: 11px;
  letter-spacing: 0.08em;
  color: hsl(var(--h), 80%, 72%);
}

/* ---------------------------- 数据 ---------------------------- */
.stats {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: clamp(10px, 1.2vw, 14px);
  margin: clamp(18px, 2vw, 26px) 0 0;
  padding: 0;
  list-style: none;
}

.stats li {
  display: grid;
  gap: 6px;
  padding: 13px 15px;
  border: 1px solid var(--line);
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.01));
}

.stats__k {
  font-size: 11.5px;
  letter-spacing: 0.14em;
  color: var(--muted);
}

.stats__v {
  font-family: var(--mono);
  font-size: 21px;
  font-weight: 500;
  font-variant-numeric: tabular-nums;
}

.stats__i--like .stats__v {
  color: var(--cyan);
}

.stats__i--fav .stats__v {
  color: var(--gold);
}

/* ---------------------------- 博客列表 ---------------------------- */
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

.posts {
  display: grid;
  gap: 12px;
  margin: 16px 0 0;
  padding: 0;
  list-style: none;
}

.post {
  display: flex;
  gap: 14px;
  padding: 12px;
  border: 1px solid var(--line);
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.03), rgba(255, 255, 255, 0.008));
  transition: border-color 0.4s var(--ease);
}

.post:hover {
  border-color: var(--line-strong);
}

.post__cover {
  flex: none;
  display: block;
  width: 150px;
  aspect-ratio: 16 / 9;
  border-radius: 10px;
  background: #0b0f1a;
  overflow: hidden;
}

.post__cover img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.post__cover .ph {
  display: block;
  width: 100%;
  height: 100%;
  background-image: repeating-linear-gradient(
    -45deg,
    rgba(255, 255, 255, 0.045),
    rgba(255, 255, 255, 0.045) 8px,
    transparent 8px,
    transparent 16px
  );
}

.post__body {
  flex: 1;
  min-width: 0;
}

.post__title {
  display: block;
  font-size: 15px;
  transition: color 0.3s var(--ease);
}

.post__title:hover {
  color: var(--cyan);
}

.post__ex {
  margin-top: 7px;
  font-size: 12.5px;
  line-height: 1.7;
  color: var(--muted);
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.post__meta {
  margin-top: 9px;
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

.empty {
  padding: 26px 0;
  text-align: center;
  font-size: 13px;
  color: var(--muted);
}

.back {
  margin-top: clamp(24px, 2.6vw, 34px);
}

@media (max-width: 640px) {
  .post {
    flex-direction: column;
  }

  .post__cover {
    width: 100%;
  }
}

/* ---------------------------- 装修面板 ---------------------------- */
.deco {
  margin-top: clamp(18px, 2vw, 26px);
  border: 1px solid var(--line);
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.035), rgba(255, 255, 255, 0.008));
  overflow: hidden;
}

.deco__cap {
  padding: 11px 18px;
  border-bottom: 1px solid var(--line);
  font-size: 12px;
  letter-spacing: 0.18em;
  color: var(--muted);
  background: rgba(255, 255, 255, 0.02);
}

.deco__row {
  display: grid;
  grid-template-columns: 130px minmax(0, 1fr);
  align-items: center;
  border-bottom: 1px solid var(--line);
}

.deco__k {
  padding: 13px 18px;
  font-size: 13px;
  color: var(--muted);
}

.deco__pick {
  justify-self: start;
  margin: 10px 18px;
  padding: 7px 16px;
  border: 1px solid var(--line-strong);
  border-radius: 99px;
  font-size: 12.5px;
  color: var(--text-dim);
  cursor: pointer;
  transition: color 0.3s var(--ease), border-color 0.3s var(--ease);
}

.deco__pick:hover {
  color: var(--cyan);
  border-color: var(--cyan);
}

.deco__in {
  width: calc(100% - 36px);
  margin: 10px 18px;
  padding: 8px 12px;
  border: 1px solid var(--line);
  border-radius: 9px;
  background: rgba(0, 0, 0, 0.26);
  color: var(--text);
  font: inherit;
  font-size: 13px;
}

.deco__in:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.5);
}

.deco__foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 12px 18px;
}

.deco__tip {
  font-size: 11.5px;
  color: var(--muted);
}

.deco__reset {
  border: 0;
  background: transparent;
  color: var(--muted);
  font: inherit;
  font-size: 12px;
  cursor: pointer;
}

.deco__reset:hover {
  color: #ff9b9b;
}

/* 头像里的自定义图：填满那个圆 */
.hero__avatar img {
  width: 100%;
  height: 100%;
  border-radius: 50%;
  object-fit: cover;
}

@media (max-width: 560px) {
  .deco__row {
    grid-template-columns: minmax(0, 1fr);
  }

  .deco__k {
    padding: 12px 18px 0;
  }
}

@media (prefers-reduced-motion: reduce) {
  .post,
  .post__title {
    transition: none;
  }
}
</style>
