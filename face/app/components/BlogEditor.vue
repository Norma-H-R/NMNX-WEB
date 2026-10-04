<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { marked } from 'marked'
import {
  createBlog,
  updateBlog,
  type Blog,
  type BlogDraft,
} from '~/composables/useBlog'
import { useAccount } from '~/composables/useAccount'
import { ApiError, apiRequest } from '~/composables/useApi'

/**
 * 博客编辑器 —— 新建与编辑共用。
 *
 * ⚠️ **这一版是自建的轻量编辑器**（textarea + 实时预览），不是文档里选定的
 *    `md-editor-v3`。原因：那个库依赖 DOM，在 Nuxt 里必须用 `<ClientOnly>` 包一层，
 *    而本轮先把「50 篇 + 100 条评论」的效果跑通更重要。
 *    **换它只动这个文件**（页面不用动）—— 已记进 10-blog.md 的待办。
 *
 * 正文一直是 Markdown 源（对应后端的 `body_md`），预览只是拿 marked 渲一遍，
 * 不参与存储 —— 这条不能反，否则"富文本再导出 MD"那套老问题会回来。
 */

/**
 * 新文章的初始正文骨架。
 *
 * ⚠️ 必须放在 `<script setup>` 里、**且在用到它的那行之前**：`const` 有 TDZ，
 *    塞到后面的 `<script>` 块里会在 setup 顶层直接抛 ReferenceError。
 *    用数组 join 而不是模板字符串，省得正文里的代码围栏还要转义。
 */
const DEFAULT_BODY = [
  '## 先说结论',
  '',
  '把最要紧的一句放这里。',
  '',
  '## 过程',
  '',
  '1. 第一步',
  '2. 第二步',
  '',
  '## 数据',
  '',
  '| 场景 | 改前 | 改后 |',
  '|---|---|---|',
  '| 常规 | 18ms | 17ms |',
  '',
  '> 引用写在这里。',
  '',
  '```js',
  '// 代码块',
  'const x = 1',
  '```',
].join('\n')

const props = defineProps<{
  /** 传了就是编辑已有，不传就是新建 */
  blog?: Blog | null
}>()

const title = ref(props.blog?.title ?? '')
const slug = ref(props.blog?.slug ?? '')
const tags = ref((props.blog?.tags ?? []).join(', '))
/**
 * 正文 —— **Markdown 源**。
 *
 * ⚠️ 初值必须来自 `props.blog.body`，而它只有 `GET /member/blogs/{id}`
 *    会给（编辑页负责取）。用 `bodyHtml` 回填会烂：那是渲染后的 HTML，
 *    再当 Markdown 渲染一次，缩进、转义、代码围栏全乱。
 */
const body = ref(props.blog?.body || DEFAULT_BODY)

/**
 * 封面**地址**（不是文件）。
 *
 * ⚠️ 后端那一列叫 `cover_url`，要的是**可访问地址** ——
 *    所以上传成功后把接口返回的 `url` 存进来，而不是本地 blob 预览地址。
 *    以前这里用的是 `URL.createObjectURL(file)`（blob: 开头），
 *    那个地址**服务器根本访问不到**，存进去等于封了一个坏链接。
 */
const coverUrl = ref<string | null>(props.blog?.cover ?? null)

const preview = ref(false)
const slugTouched = ref(!!props.blog)

/** 登录态与令牌：投稿要登录 */
const { token } = useAccount()

/** 保存结果 / 失败原因（显示在底部按钮旁边） */
const error = ref('')
const savedAt = ref('')

/** 封面上传中（上传有往返，期间把按钮禁掉） */
const uploading = ref(false)

/** 中文标题这里只能生成个占位：正式是**后端**用拼音库转（overtrue/pinyin） */
watch(title, (v) => {
  if (slugTouched.value) return
  slug.value = v.trim()
    ? `blog-${v.trim().length}${v.trim().slice(0, 2)}`
    : ''
})

const DRAFT_KEY = 'blog-draft-key'

const previewHtml = computed(() => marked.parse(body.value, { async: false }) as string)

const wordCount = computed(() => body.value.replace(/\s/g, '').length)

const tagList = computed(() =>
  tags.value
    .split(/[,，\s]+/)
    .map((t) => t.trim())
    .filter(Boolean)
    .slice(0, 5),
)

/**
 * 选封面 → **真上传**，拿到可访问地址。
 *
 * 为什么不能只做本地预览（以前那样）：
 *   `URL.createObjectURL()` 给的是 `blob:` 地址，**只有当前这个浏览器会话认得** ——
 *   存进数据库之后，别人打开这篇博客看到的是一个坏图，而且刷新就失效。
 *   所以必须先把文件传到服务端（本地盘或对象存储，由后端配置决定），
 *   拿回真正的 URL 再随正文提交。
 */
async function onCover(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return

  if (token.value === null) {
    error.value = '登录后才能上传封面。'

    return
  }

  uploading.value = true
  error.value = ''

  try {
    const form = new FormData()
    form.append('file', file)

    const data = await apiRequest<{ upload: { url: string } }>('/api/v1/member/uploads', {
      method: 'POST',
      token: token.value,
      body: form,
    })

    coverUrl.value = data.upload.url
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : '封面上传失败，请重试。'
  } finally {
    uploading.value = false
    // 清掉 input 的值，好让"选同一个文件"也能再触发一次 change
    input.value = ''
  }
}

/** 正在提交（防连点：不做的话连点两次会发出两篇） */
const saving = ref(false)

/**
 * 提交（草稿 / 发布）—— **真的写库**。
 *
 * 边界/注意：
 *   1. **`slug` 不上传**：它由后端从标题生成（那边有拼音库）。前端算出来那个
 *      只是给人看的预览，写在请求里会让人误以为生效。
 *   2. **封面传 `cover_url`**（不是 `upload_id`）—— 后端那一列要的是**可访问地址**，
 *      所以上传接口返回的 `url` 直接放进来即可。
 *   3. **附件形状 `{ kind, url, name, size, mime }`** 与上传接口返回的
 *      `{ id, kind, name, size, mime, url }` 几乎一致 —— 去掉 `id` 即可，不用逐个搬字段。
 *   4. 失败把后端 message 原样显示（"标题过长""封面必填"等），不拼笼统的"保存失败"。
 */
async function submit(kind: 'draft' | 'publish') {
  if (!title.value.trim() || !body.value.trim() || saving.value) {
    return
  }

  if (token.value === null) {
    error.value = '登录后才能投稿。'

    return
  }

  saving.value = true
  error.value = ''

  const draft: BlogDraft = {
    title: title.value.trim(),
    body_md: body.value,
    tags: tagList.value,
    status: kind === 'publish' ? 'published' : 'draft',
    cover_url: coverUrl.value,
  }

  try {
    const saved = props.blog
      ? await updateBlog(props.blog.id, draft, token.value)
      : await createBlog(draft, token.value)

    // 用服务端返回的**真实 slug** 刷新本地（标题生成的结果只有它知道）
    slug.value = saved.slug

    // 存草稿留在编辑器上；发布则跳去详情页看结果
    if (kind === 'publish') {
      await navigateTo(`/blog/${saved.slug}`)
    } else {
      savedAt.value = `已存草稿（${new Date().toLocaleTimeString()}）`

      // 转到编辑页：草稿也有 id 了，接着改就走 PUT 而不是再 POST 一篇
      if (!props.blog) {
        await navigateTo(`/blog/edit/${saved.id}`)
      }
    }
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : '保存失败，请重试。'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="ed">
    <!-- 顶部：标题 -->
    <input v-model="title" class="ed__title" placeholder="标题" maxlength="160" />

    <div class="ed__row">
      <label class="fld fld--grow">
        <span class="fld__k">网址别名（slug）</span>
        <input
          v-model="slug"
          class="fld__i fld__i--mono"
          placeholder="留空则自动生成"
          @input="slugTouched = true"
        />
      </label>

      <label class="fld fld--grow">
        <span class="fld__k">标签（最多 5 个，逗号分隔）</span>
        <input v-model="tags" class="fld__i" placeholder="实测, 性能" />
      </label>
    </div>

    <!-- 封面：强制上传；没传就显示占位块 -->
    <div class="fld">
      <span class="fld__k">封面（必填，发布时校验）</span>
      <div class="cover" :class="{ 'is-empty': !coverUrl }">
        <img v-if="coverUrl" :src="coverUrl" alt="" />
        <span v-else class="ph" aria-hidden="true" />

        <label class="cover__pick">
          <input type="file" accept="image/*" hidden @change="onCover" />
          <span>{{ uploading ? '上传中…' : (coverUrl ? '换一张' : '选择图片') }}</span>
        </label>
      </div>
    </div>

    <!-- 正文 -->
    <div class="ed__body">
      <div class="ed__bar">
        <div class="tabs">
          <button type="button" class="tab" :class="{ 'is-on': !preview }" @click="preview = false">
            编辑
          </button>
          <button type="button" class="tab" :class="{ 'is-on': preview }" @click="preview = true">
            预览
          </button>
        </div>

        <span class="ed__meta">{{ wordCount }} 字 · Markdown</span>
      </div>

      <textarea v-if="!preview" v-model="body" class="ed__ta" spellcheck="false" />
      <div v-else class="prose" v-html="previewHtml" />
    </div>

    <!-- 附件：真实现是走上传接口，再按 kind 渲染卡片 -->
    <div class="ed__atts">
      <span class="fld__k">附件（图片 / 音频 / 视频 / doc / xls / pdf）</span>
      <p class="ed__hint">
        正式版：点上传 → POST /api/v1/member/uploads → 后端按 MIME 判 kind → 正文里插链接。
      </p>
    </div>

    <!-- 底部操作 -->
    <div class="ed__foot">
      <!-- 提交结果都写在这一行：未登录、保存中、已存草稿、失败原因 -->
      <span class="ed__tip">
        <em v-if="error" class="ed__err">{{ error }}</em>
        <template v-else-if="!token">登录后才能投稿</template>
        <template v-else-if="saving">正在保存…</template>
        <template v-else-if="savedAt">{{ savedAt }}</template>
        <template v-else>封面没传也能存草稿，但发布时会拦下来</template>
      </span>

      <div class="ed__acts">
        <button
          type="button"
          class="btn btn--ghost"
          :disabled="saving || !token"
          @click="submit('draft')"
        >
          存草稿
        </button>
        <button type="button" class="btn" :disabled="saving || !token" @click="submit('publish')">
          发布
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.ed {
  margin-top: clamp(20px, 2.2vw, 28px);
}

.ed__title {
  display: block;
  width: 100%;
  padding: 12px 0;
  border: 0;
  border-bottom: 1px solid var(--line-strong);
  background: transparent;
  color: var(--text);
  font: inherit;
  font-size: clamp(20px, 2.4vw, 26px);
  font-weight: 500;
}

.ed__title:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.5);
}

.ed__row {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
  gap: 14px;
  margin-top: 18px;
}

.fld {
  display: block;
}

.fld__k {
  display: block;
  margin-bottom: 7px;
  font-size: 11.5px;
  letter-spacing: 0.14em;
  color: var(--muted);
}

.fld__i {
  display: block;
  width: 100%;
  padding: 10px 12px;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: rgba(0, 0, 0, 0.25);
  color: var(--text);
  font: inherit;
  font-size: 13.5px;
}

.fld__i--mono {
  font-family: var(--mono);
  letter-spacing: 0.04em;
}

.fld__i:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.45);
}

/* ---------------------------- 封面 ---------------------------- */
.cover {
  position: relative;
  margin-top: 6px;
  aspect-ratio: 16 / 9;
  max-width: 420px;
  border: 1px solid var(--line);
  border-radius: 12px;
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

.cover__pick {
  position: absolute;
  inset: auto 10px 10px auto;
  padding: 6px 14px;
  border: 1px solid var(--line-strong);
  border-radius: 99px;
  background: rgba(6, 7, 13, 0.75);
  color: var(--text-dim);
  font-size: 12px;
  cursor: pointer;
  transition: color 0.3s var(--ease), border-color 0.3s var(--ease);
}

.cover__pick:hover {
  color: var(--cyan);
  border-color: var(--cyan);
}

/* ---------------------------- 正文 ---------------------------- */
.ed__body {
  margin-top: 22px;
}

.ed__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 10px;
}

.tabs {
  display: inline-flex;
  gap: 4px;
  padding: 3px;
  border: 1px solid var(--line);
  border-radius: 99px;
  background: rgba(255, 255, 255, 0.03);
}

.tab {
  padding: 6px 16px;
  border: 0;
  border-radius: 99px;
  background: transparent;
  color: var(--muted);
  font: inherit;
  font-size: 12.5px;
  cursor: pointer;
  transition: color 0.3s var(--ease), background 0.4s var(--ease);
}

.tab.is-on {
  color: #06070d;
  background: var(--grad);
}

.ed__meta {
  font-family: var(--mono);
  font-size: 11.5px;
  color: var(--muted);
}

.ed__ta {
  display: block;
  width: 100%;
  min-height: 420px;
  padding: 14px 16px;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: rgba(0, 0, 0, 0.28);
  color: var(--text-dim);
  font-family: var(--mono);
  font-size: 13.5px;
  line-height: 1.85;
  resize: vertical;
}

.ed__ta:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.45);
}

/* 预览区沿用正文那套样式（简版） */
.prose {
  min-height: 420px;
  padding: 14px 16px;
  border: 1px solid var(--line);
  border-radius: 12px;
  font-size: 14.5px;
  line-height: 1.9;
  color: var(--text-dim);
}

.prose :deep(h2) {
  margin: 22px 0 10px;
  font-size: 17px;
  color: var(--text);
}

.prose :deep(p) {
  margin: 10px 0;
}

.prose :deep(blockquote) {
  margin: 14px 0;
  padding: 10px 14px;
  border-left: 2px solid var(--cyan);
  background: rgba(110, 231, 255, 0.05);
  border-radius: 0 8px 8px 0;
}

.prose :deep(code) {
  padding: 2px 6px;
  border-radius: 5px;
  background: rgba(255, 255, 255, 0.07);
  font-family: var(--mono);
  font-size: 12.5px;
  color: var(--cyan);
}

.prose :deep(pre) {
  margin: 14px 0;
  padding: 12px 14px;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: rgba(0, 0, 0, 0.35);
  overflow-x: auto;
}

.prose :deep(pre code) {
  padding: 0;
  background: transparent;
}

.prose :deep(table) {
  width: 100%;
  margin: 14px 0;
  border-collapse: collapse;
  font-size: 13px;
}

.prose :deep(th),
.prose :deep(td) {
  padding: 8px 10px;
  border: 1px solid var(--line);
  text-align: left;
}

/* ---------------------------- 附件与底部 ---------------------------- */
.ed__atts {
  margin-top: 20px;
  padding: 14px;
  border: 1px dashed var(--line-strong);
  border-radius: 12px;
}

.ed__hint {
  margin-top: 8px;
  font-size: 12px;
  line-height: 1.7;
  color: var(--muted);
}

.ed__foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
  margin-top: 24px;
  padding-top: 18px;
  border-top: 1px solid var(--line);
}

.ed__tip {
  font-size: 12px;
  color: var(--muted);
}

.ed__acts {
  display: flex;
  gap: 10px;
}

/* 失败提示用告警色，和"封面没传也能存草稿"这种说明区分开 */
.ed__err {
  color: var(--gold);
  font-style: normal;
}

@media (prefers-reduced-motion: reduce) {
  .tab,
  .cover__pick {
    transition: none;
  }
}
</style>
