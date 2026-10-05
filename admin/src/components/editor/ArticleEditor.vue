<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import { NButton, NFormItem, NInput, NModal, NPopconfirm, NSelect, useMessage } from 'naive-ui'
import RichTextEditor from './RichTextEditor.vue'
import { ApiError } from '@/api/client'
import { hasPermission } from '@/api/permissions'
import { createPost, fetchPost, publishPost, updatePost, type PostStatus } from '@/api/posts'
import { fetchCategories, fetchTags, type TaxonomyCategory, type TaxonomyTag } from '@/api/taxonomy'

/**
 * ArticleEditor —— **独立页面**的文章编辑器
 *
 * 本文件属于 admin（后台管理端）。
 * 用途：文章 / 公告的整页编辑。用户 2026-10-04 明确要求：
 *   "新建文章的时候，应该是一个页面，毕竟我们这里要开发一个非常棒的全功能富文本编辑器的，
 *    功能会非常的多" —— 塞进弹窗里放不下那么多功能，所以从 `PostManager` 的
 *   弹窗表单搬出来，做成独立路由页面。
 *
 * 谁在用：
 *   `views/admin/ArticleNewView.vue`  → props.id = null      （新建）
 *   `views/admin/ArticleEditView.vue` → props.id = 路由参数  （编辑）
 *
 * ⚠️ **三条不能改的规矩**：
 *   1. **编辑时不提交 `status`** —— 改可见性走单独的"发布 / 撤稿"按钮，
 *      那条路径对应 `article.publish`（基线里只有 owner 有）。
 *      表单能直接改 status 就等于让有 `article.edit` 的人绕过了发布权限。
 *   2. **分类/标签走全局字典的 id**（`category_ids` / `tag_ids`），不是字符串。
 *      私有项也一起显示（后台本来就能用私有的），但会**标注"私有"**，
 *      免得运营在会员侧看不到时以为是 bug。
 *   3. **未保存就离开要拦一下** —— 长文写了一半被误点走，是最让人火大的事故。
 *
 * @version 0.1.0
 * @since 2026-10-04
 * @see core/docs/modules/02-content.md
 */

const props = defineProps<{
  /** 要编辑的文章 id；`null` 表示新建 */
  id: number | null
}>()

const route = useRoute()
const router = useRouter()
const message = useMessage()

// ─────────────────────────── 状态 ───────────────────────────

const loading = ref(false)
const saving = ref(false)

/** 当前文章 id。新建保存成功后会就地变成新建出来的那个 id（之后就是编辑了） */
const currentId = ref<number | null>(props.id)

const form = reactive({
  title: '',
  slug: '',
  excerpt: '',
  bodyHtml: '',
  categoryIds: [] as number[],
  tagIds: [] as number[],
  status: 'draft' as PostStatus,
})

/** 新建时的初始状态（编辑时**不显示**这个字段，见文件头规矩 1） */
const initialStatus = ref<PostStatus>('draft')

const categories = ref<TaxonomyCategory[]>([])
const tags = ref<TaxonomyTag[]>([])

const canCreate = computed(() => hasPermission('article.create'))
const canEdit = computed(() => hasPermission('article.edit'))
const canPublish = computed(() => hasPermission('article.publish'))

/** 新建要有 create，编辑要有 edit。两个都没有就别让人在这儿白忙 */
const allowed = computed(() => (currentId.value === null ? canCreate.value : canEdit.value))

const STATUS_LABEL: Record<PostStatus, string> = {
  draft: '草稿',
  published: '已发布',
  hidden: '已下架',
}

// ─────────────────────────── 字典选项 ───────────────────────────

const categoryOptions = computed(() =>
  categories.value.map((item) => ({
    label: item.is_private ? `${item.name}（私有）` : item.name,
    value: item.id,
  })),
)

const tagOptions = computed(() =>
  tags.value.map((item) => ({
    label: item.is_private ? `${item.name}（私有 · ${item.use_count}）` : `${item.name} · ${item.use_count}`,
    value: item.id,
  })),
)

async function loadTaxonomy(): Promise<void> {
  try {
    const [categoryList, tagList] = await Promise.all([fetchCategories(), fetchTags()])
    categories.value = categoryList
    tags.value = tagList
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '分类标签加载失败')
  }
}

// ─────────────────────────── 载入 ───────────────────────────

/**
 * 载入正文与字典。
 *
 * 边界/注意：
 *   `body_html` **必须**来自详情接口（列表接口刻意不带正文）。
 *   拿不到就填了空编辑器，用户一保存就把整篇正文清空 —— 这是丢数据。
 */
async function load(): Promise<void> {
  currentId.value = props.id

  if (props.id === null) {
    resetForm()
    applyPresetCategory()
    return
  }

  loading.value = true
  try {
    const post = await fetchPost(props.id)

    form.title = post.title
    form.slug = post.slug
    form.excerpt = post.excerpt
    form.bodyHtml = post.body_html ?? ''
    form.categoryIds = post.categories.map((item) => item.id)
    form.tagIds = post.tags.map((item) => item.id)
    form.status = post.status

    markSaved()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '文章加载失败')
  } finally {
    loading.value = false
  }
}

function resetForm(): void {
  form.title = ''
  form.slug = ''
  form.excerpt = ''
  form.bodyHtml = ''
  form.categoryIds = []
  form.tagIds = []
  form.status = 'draft'
  initialStatus.value = 'draft'
  markSaved()
}

/**
 * 从"公告"页新建时预选分类。
 *
 * 用法：`/admin/articles/new?category=notice`（`NoticeView` 传的）
 *
 * 边界/注意：
 *   预设的是**分类 slug**，要等字典加载完才能翻成 id —— 所以这个方法
 *   既在 `load()` 里调（新建时），也要在字典到位后补一次（见 watch）。
 */
function applyPresetCategory(): void {
  const slug = String(route.query.category ?? '').trim()
  if (slug === '' || categories.value.length === 0) return

  const matched = categories.value.find((item) => item.slug === slug)
  if (matched && !form.categoryIds.includes(matched.id)) {
    form.categoryIds = [...form.categoryIds, matched.id]
  }
}

// 字典是异步到的；新建进入时可能先于字典完成，这里补一次预选
watch(categories, () => {
  if (currentId.value === null) applyPresetCategory()
})

// ─────────────────────────── 脏数据追踪 ───────────────────────────

/** 上次保存时的表单快照（JSON 串）。用来判断"有没有改过" */
const savedSnapshot = ref('')

function snapshot(): string {
  return JSON.stringify({
    title: form.title,
    slug: form.slug,
    excerpt: form.excerpt,
    bodyHtml: form.bodyHtml,
    categoryIds: [...form.categoryIds].sort(),
    tagIds: [...form.tagIds].sort(),
  })
}

function markSaved(): void {
  savedSnapshot.value = snapshot()
}

const dirty = computed(() => snapshot() !== savedSnapshot.value)

/**
 * 未保存就离开 → 拦一下。
 *
 * 边界/注意：
 *   只拦"改过且没保存"的。保存成功后 `markSaved()` 会把快照对齐，
 *   这时跳转不该再弹窗（不然每次保存完点返回都弹一次，非常烦）。
 */
onBeforeRouteLeave(() => {
  if (!dirty.value) return true

  return window.confirm('这篇还有未保存的改动，确定离开吗？')
})

// ─────────────────────────── 保存 ───────────────────────────

/**
 * 保存。
 *
 * 边界/注意：
 *   1. 新建成功后**把路由 replace 成编辑路由**（并带上新 id）——
 *      否则再点一次保存会又建一篇，用户会得到两篇一样的文章。
 *   2. 编辑时**不带 `status`**（文件头规矩 1）。
 *   3. 三个字段分开判"要不要发"：`category_ids` / `tag_ids` 是**整组替换**语义，
 *      不传 = 不改。这里整页提交，所以每次都传全量 —— 但要传**真的选中了哪些**，
 *      而不是空数组（传空数组 = 清空）。
 */
async function save(): Promise<void> {
  if (!allowed.value) return

  if (form.title.trim() === '') {
    message.warning('标题不能为空')
    return
  }

  saving.value = true

  try {
    if (currentId.value === null) {
      const created = await createPost({
        title: form.title.trim(),
        slug: form.slug.trim() || undefined,
        excerpt: form.excerpt.trim(),
        body_html: form.bodyHtml,
        category_ids: form.categoryIds,
        tag_ids: form.tagIds,
        status: initialStatus.value,
      })

      currentId.value = created.id
      form.status = created.status
      form.slug = created.slug
      markSaved()

      // 换成编辑路由：之后每次保存都是"更新"，不会重复建
      await router.replace({ name: 'admin-article-edit', params: { id: String(created.id) } })

      message.success(`已保存「${created.title}」`)
      return
    }

    const updated = await updatePost(currentId.value, {
      title: form.title.trim(),
      slug: form.slug.trim() || undefined,
      excerpt: form.excerpt.trim(),
      body_html: form.bodyHtml,
      category_ids: form.categoryIds,
      tag_ids: form.tagIds,
    })

    form.slug = updated.slug
    markSaved()
    message.success(`已保存「${updated.title}」`)
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '保存失败')
  } finally {
    saving.value = false
  }
}

/**
 * 发布 / 撤稿。
 *
 * ⚠️ 走 `publishPost`（`article.publish`，基线里只有 owner 有），
 *   **不是** `updatePost` —— 两者权限点不同，用 update 改 status 会绕过发布权限。
 */
async function setStatus(next: PostStatus): Promise<void> {
  if (currentId.value === null) {
    message.warning('先保存，再发布')
    return
  }

  try {
    const updated = await publishPost(currentId.value, next)
    form.status = updated.status
    message.success(next === 'published' ? '已发布，官网立即可见' : '已撤稿，官网不再显示')
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '操作失败')
  }
}

// ─────────────────────────── 链接回正文 ───────────────────────────

/** 正文里的站内链接（只做提示，不做校验 —— 校验是后端的事） */
const exitHintOpen = ref(false)

function goBack(): void {
  if (dirty.value) {
    exitHintOpen.value = true
    return
  }

  router.back()
}

function goBackAnyway(): void {
  exitHintOpen.value = false
  router.back()
}

// ─────────────────────────── 生命周期 ───────────────────────────

onMounted(() => {
  void loadTaxonomy()
  void load()
})

// 同一路由下切换文章（页签被复用）时也要重新载入
watch(
  () => props.id,
  () => {
    void load()
  },
)
</script>

<template>
  <div class="article-editor">
    <!-- ── 顶部：标题 + 动作 ─────────────────────────────────── -->
    <header class="head">
      <div class="head-left">
        <n-input
          v-model:value="form.title"
          class="title-input"
          size="large"
          placeholder="文章标题"
          :disabled="!allowed"
        />
        <div class="meta-line">
          <span class="chip" :class="`chip--${form.status}`">{{ STATUS_LABEL[form.status] }}</span>
          <span class="muted">{{ currentId === null ? '尚未保存' : `#${currentId}` }}</span>
          <span v-if="dirty" class="muted dirty">· 有未保存的改动</span>
        </div>
      </div>

      <div class="head-right">
        <n-button size="small" quaternary @click="goBack">返回</n-button>

        <template v-if="currentId !== null">
          <n-popconfirm
            v-if="canPublish && form.status === 'published'"
            positive-text="撤稿"
            negative-text="取消"
            @positive-click="setStatus('hidden')"
          >
            <template #trigger>
              <n-button size="small" quaternary type="warning">撤稿</n-button>
            </template>
            撤稿后官网不再显示这篇。确定？
          </n-popconfirm>

          <n-button
            v-else-if="canPublish"
            size="small"
            quaternary
            type="success"
            @click="setStatus('published')"
          >
            发布
          </n-button>
        </template>

        <n-button
          size="small"
          type="primary"
          :loading="saving"
          :disabled="!allowed"
          @click="save"
        >
          保存
        </n-button>
      </div>
    </header>

    <div v-if="!allowed" class="warn">
      你没有这篇文章的编辑权限（新建需要 <code>article.create</code>，修改需要 <code>article.edit</code>）。
    </div>

    <!-- ── 主体：正文 + 侧栏 ─────────────────────────────────── -->
    <div class="body">
      <div class="main" :class="{ 'is-loading': loading }">
        <RichTextEditor v-model="form.bodyHtml" :editable="allowed" />
      </div>

      <aside class="side">
        <n-form-item label="分类" :show-feedback="false">
          <n-select
            v-model:value="form.categoryIds"
            multiple
            filterable
            clearable
            size="small"
            :options="categoryOptions"
            :disabled="!allowed"
            placeholder="全局分类（文章与博客、论坛共用同一套）"
          />
        </n-form-item>

        <n-form-item label="标签" :show-feedback="false">
          <n-select
            v-model:value="form.tagIds"
            multiple
            filterable
            clearable
            size="small"
            :options="tagOptions"
            :disabled="!allowed"
            placeholder="全局标签（带「私有」的只有官方能用）"
          />
        </n-form-item>

        <n-form-item label="摘要" :show-feedback="false">
          <n-input
            v-model:value="form.excerpt"
            type="textarea"
            size="small"
            :autosize="{ minRows: 3, maxRows: 6 }"
            :disabled="!allowed"
            placeholder="列表卡片上显示的一行。留空则保存时自动从正文取前 200 字"
          />
        </n-form-item>

        <n-form-item label="链接标识 slug" :show-feedback="false">
          <n-input
            v-model:value="form.slug"
            size="small"
            :disabled="!allowed"
            placeholder="留空由标题生成；**发布后不建议再改**（旧链接会断）"
          />
        </n-form-item>

        <!-- ⚠️ 初始状态**只在新建时**出现：编辑时改可见性要走上面的"发布/撤稿" -->
        <n-form-item v-if="currentId === null" label="初始状态" :show-feedback="false">
          <n-select
            v-model:value="initialStatus"
            size="small"
            :options="[
              { label: '存草稿（官网看不到）', value: 'draft' },
              { label: '直接发布', value: 'published' },
            ]"
          />
        </n-form-item>

        <div class="side-note">
          <p>正文以 <b>HTML</b> 保存，提交时由服务端白名单消毒（前端不做过滤）。</p>
          <p>分类与标签是<b>全局字典</b>：文章、博客、论坛指的都是同一份，去「分类标签」页维护。</p>
        </div>
      </aside>
    </div>

    <!-- ── 未保存离开确认 ─────────────────────────────────────── -->
    <n-modal
      v-model:show="exitHintOpen"
      preset="card"
      title="还有未保存的改动"
      :style="{ width: '380px' }"
    >
      <p class="dialog-text">离开后这些改动会丢失。要继续吗？</p>
      <template #footer>
        <div class="dialog-footer">
          <n-button size="small" @click="exitHintOpen = false">留下继续编辑</n-button>
          <n-button size="small" type="error" @click="goBackAnyway">丢弃并离开</n-button>
        </div>
      </template>
    </n-modal>
  </div>
</template>

<style scoped>
.article-editor {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 0;
}

/* ── 顶部 ─────────────────────────────────────────────── */

.head {
  display: flex;
  align-items: flex-start;
  gap: 16px;
}

.head-left {
  flex: 1;
  min-width: 0;
}

.title-input {
  font-size: 17px;
}

.meta-line {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 7px;
}

.chip {
  padding: 1px 8px;
  border-radius: 999px;
  font-size: 11px;
  line-height: 18px;
}

.chip--draft {
  background: rgba(255, 255, 255, 0.08);
  color: #a9b1c6;
}

.chip--published {
  background: rgba(94, 230, 168, 0.14);
  color: #5ee6a8;
}

.chip--hidden {
  background: rgba(242, 209, 141, 0.14);
  color: #f2d18d;
}

.muted {
  font-size: 11px;
  color: #7c849b;
}

.dirty {
  color: #f2d18d;
}

.head-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex: none;
}

.warn {
  padding: 9px 12px;
  border: 1px solid rgba(255, 143, 143, 0.3);
  border-radius: 8px;
  background: rgba(255, 143, 143, 0.08);
  font-size: 12px;
  color: #ffb4b4;
}

.warn code {
  padding: 1px 5px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.08);
  font-family: ui-monospace, Consolas, monospace;
}

/* ── 主体 ─────────────────────────────────────────────── */

.body {
  display: flex;
  gap: 16px;
  align-items: flex-start;
  min-height: 0;
}

.main {
  flex: 1;
  min-width: 0;
}

.main.is-loading {
  opacity: 0.55;
  pointer-events: none;
  transition: opacity 0.2s ease;
}

.side {
  display: flex;
  flex-direction: column;
  gap: 12px;
  flex: none;
  width: 300px;
  padding: 14px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
}

.side-note {
  padding-top: 10px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

.side-note p {
  margin: 0 0 6px;
  font-size: 11px;
  line-height: 1.8;
  color: #7c849b;
}

.side-note b {
  color: #a9b1c6;
  font-weight: 500;
}

/* ── 对话框 ───────────────────────────────────────────── */

.dialog-text {
  margin: 0;
  font-size: 13px;
  color: #d5dbe8;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

@media (max-width: 1100px) {
  .body {
    flex-direction: column;
  }

  .side {
    width: 100%;
  }
}
</style>
