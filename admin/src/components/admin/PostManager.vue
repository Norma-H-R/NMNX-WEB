<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue'
import {
  NButton,
  NForm,
  NFormItem,
  NInput,
  NModal,
  NPopconfirm,
  NSelect,
  NTag,
  useMessage,
  type DataTableColumns,
  type SelectOption,
} from 'naive-ui'
import { ApiError } from '@/api/client'
import { hasPermission } from '@/api/permissions'
import {
  createPost,
  deletePost,
  fetchPost,
  fetchPosts,
  publishPost,
  updatePost,
  type PostDraft,
  type PostItem,
  type PostStatus,
} from '@/api/posts'

/**
 * 文章/公告管理 —— **一个组件服务两个页面**。
 *
 * 为什么能复用：文章与公告在 core 里**本来就是同一个模块**（Content），
 * 只用 `category` 区分用途（公告是 `notice`）。写两份的话，
 * 加一个字段就要改两处，而且两边很快就会长得不一样。
 *
 *   ArticleView  →  <PostManager />                    （不筛分类）
 *   NoticeView   →  <PostManager category="notice" />  （只看公告）
 *
 * ⚠️ **"改内容"与"改可见性"是两个动作，权限也不同**：
 *   表单里**没有 status 字段**（编辑时）—— 发布/撤稿走单独的按钮，
 *   对应后端 `article.publish` 权限（基线里只有超管有）。
 *   如果表单能直接改 status，就等于让有 `article.edit` 的人绕过了发布权限。
 *   （新建时可以选初始状态，那走的是 `article.create`，语义不同。）
 */

const props = withDefaults(
  defineProps<{
    /** 用途分类。空字符串 = 不筛；`notice` = 只看公告 */
    category?: string
  }>(),
  { category: '' },
)

const message = useMessage()

// ── 列表 ──────────────────────────────────────────────────────────────

const loading = ref(false)
const items = ref<PostItem[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const keyword = ref('')
const status = ref<PostStatus | ''>('')

const canCreate = computed(() => hasPermission('article.create'))
const canEdit = computed(() => hasPermission('article.edit'))
const canPublish = computed(() => hasPermission('article.publish'))
const canDelete = computed(() => hasPermission('article.delete'))

const statusOptions: SelectOption[] = [
  { label: '全部状态', value: '' },
  { label: '已发布', value: 'published' },
  { label: '草稿', value: 'draft' },
  { label: '已下架', value: 'hidden' },
]

const STATUS_META: Record<PostStatus, { label: string, tag: 'default' | 'success' | 'warning' }> = {
  draft: { label: '草稿', tag: 'default' },
  published: { label: '已发布', tag: 'success' },
  hidden: { label: '已下架', tag: 'warning' },
}

/**
 * 拉一页。
 *
 * 失败时不动旧数据：拉取失败还清空表格，会让人以为"文章被删了"。
 */
async function load(): Promise<void> {
  loading.value = true
  try {
    const result = await fetchPosts({
      status: status.value,
      category: props.category,
      keyword: keyword.value,
      page: page.value,
    })

    items.value = result.items
    total.value = result.total
    pageSize.value = result.perPage
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '加载失败')
  } finally {
    loading.value = false
  }
}

function search(): void {
  page.value = 1
  void load()
}

function onPageChange(next: number): void {
  page.value = next
  void load()
}

// ── 新建 / 编辑 ───────────────────────────────────────────────────────

const editorOpen = ref(false)
const editingId = ref<number | null>(null)
const saving = ref(false)

/** 表单草稿。**没有 status** —— 编辑时改可见性要走 publish 按钮，见文件头说明 */
const form = reactive({
  title: '',
  category: '',
  tags: [] as string[],
  excerpt: '',
  body_md: '',
  /** 只在**新建**时可选初始状态 */
  initialStatus: 'draft' as PostStatus,
})

function resetForm(): void {
  form.title = ''
  form.category = props.category
  form.tags = []
  form.excerpt = ''
  form.body_md = ''
  form.initialStatus = 'draft'
}

function openCreate(): void {
  editingId.value = null
  resetForm()
  editorOpen.value = true
}

/**
 * 打开编辑。
 *
 * 边界/注意：
 *   列表条目**没有 `body_md`**（列表接口不带正文），所以必须**再拉一次详情**。
 *   否则编辑器是空白的，用户一保存就把正文清空 —— 这是最容易漏、又最致命的一步。
 */
async function openEdit(row: PostItem): Promise<void> {
  editingId.value = row.id
  resetForm()

  form.title = row.title
  form.category = row.category
  form.tags = [...row.tags]
  form.excerpt = row.excerpt

  editorOpen.value = true

  try {
    const full = await fetchPost(row.id)
    form.body_md = full.body_md ?? ''
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '正文加载失败，请重开编辑')
  }
}

async function save(): Promise<void> {
  if (!form.title.trim()) {
    message.warning('标题不能为空')
    return
  }

  saving.value = true
  try {
    if (editingId.value === null) {
      const draft: PostDraft = {
        title: form.title.trim(),
        category: form.category.trim() || props.category,
        tags: form.tags,
        excerpt: form.excerpt.trim(),
        body_md: form.body_md,
        // 新建时可以选初始状态（那走 `article.create`，与"发布"是两回事）
        status: form.initialStatus,
      }

      await createPost(draft)
      message.success(`已新建「${draft.title}」`)
    } else {
      // ⚠️ 刻意**不带 status**：改可见性要走 publishPost（权限不同）
      const draft: PostDraft = {
        title: form.title.trim(),
        category: form.category.trim(),
        tags: form.tags,
        excerpt: form.excerpt.trim(),
        body_md: form.body_md,
      }

      await updatePost(editingId.value, draft)
      message.success(`已保存「${draft.title}」`)
    }

    editorOpen.value = false
    await load()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '保存失败')
  } finally {
    saving.value = false
  }
}

// ── 发布 / 撤稿 ───────────────────────────────────────────────────────

/**
 * 改可见性。
 *
 * ⚠️ 走 `publishPost`（`article.publish`，只有超管有），**不是** updatePost ——
 *   两者权限点不同，用 update 改 status 会绕过发布权限。见文件头说明。
 */
async function onPublish(row: PostItem, next: PostStatus): Promise<void> {
  try {
    const updated = await publishPost(row.id, next)
    const index = items.value.findIndex((item) => item.id === row.id)
    if (index >= 0) items.value[index] = { ...items.value[index], ...updated }

    message.success(next === 'published' ? `已发布「${updated.title}」` : `已撤稿「${updated.title}」`)
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '操作失败')
  }
}

// ── 详情 ─────────────────────────────────────────────────────────────

const detailOpen = ref(false)
const detail = ref<PostItem | null>(null)

async function openDetail(row: PostItem): Promise<void> {
  detail.value = null
  detailOpen.value = true

  try {
    detail.value = await fetchPost(row.id)
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '详情加载失败')
  }
}

// ── 删除 ─────────────────────────────────────────────────────────────

async function remove(row: PostItem): Promise<void> {
  try {
    await deletePost(row.id)
    message.success(`已删除「${row.title}」`)
    await load()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '删除失败')
  }
}

// ── 表格列 ────────────────────────────────────────────────────────────

function formatTime(value: string | null): string {
  if (!value) return '—'

  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'

  const pad = (n: number) => String(n).padStart(2, '0')

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

const columns = computed<DataTableColumns<PostItem>>(() => [
  {
    key: 'title',
    title: '标题',
    minWidth: 280,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('div', { class: 'title' }, [
          row.is_pinned ? h(NTag, { size: 'tiny', bordered: false, type: 'warning' }, { default: () => '置顶' }) : null,
          h('span', { class: 'strong' }, row.title),
        ]),
        h('span', { class: 'muted' }, `/${row.slug}`),
      ]),
  },
  {
    key: 'category',
    title: '分类',
    width: 110,
    render: (row) =>
      row.category ? h(NTag, { size: 'small', bordered: false }, { default: () => row.category }) : h('span', { class: 'muted' }, '—'),
  },
  {
    key: 'author',
    title: '作者',
    width: 120,
    render: (row) => h('span', { class: 'muted' }, row.author?.name ?? '—'),
  },
  {
    key: 'status',
    title: '状态',
    width: 90,
    render: (row) => {
      const meta = STATUS_META[row.status]
      return h(NTag, { size: 'small', bordered: false, type: meta.tag }, { default: () => meta.label })
    },
  },
  {
    key: 'view_count',
    title: '浏览',
    width: 76,
    render: (row) => h('span', { class: 'muted' }, String(row.view_count)),
  },
  {
    key: 'updated_at',
    title: '最后更新',
    width: 140,
    render: (row) => h('span', { class: 'muted' }, formatTime(row.updated_at)),
  },
  {
    key: 'actions',
    title: '操作',
    width: 210,
    fixed: 'right',
    render: (row) =>
      h('div', { class: 'actions' }, [
        h(NButton, { size: 'tiny', quaternary: true, onClick: () => openDetail(row) }, { default: () => '详情' }),

        canEdit.value
          ? h(NButton, { size: 'tiny', quaternary: true, type: 'primary', onClick: () => openEdit(row) }, { default: () => '修改' })
          : null,

        // 已发布的给"撤稿"，草稿/已下架的给"发布"
        canPublish.value
          ? row.status === 'published'
            ? h(
                NPopconfirm,
                { onPositiveClick: () => onPublish(row, 'hidden'), positiveText: '撤稿', negativeText: '取消' },
                {
                  trigger: () => h(NButton, { size: 'tiny', quaternary: true, type: 'warning' }, { default: () => '撤稿' }),
                  default: () => `撤稿后官网不再显示「${row.title}」。确定？`,
                },
              )
            : h(
                NButton,
                { size: 'tiny', quaternary: true, type: 'success', onClick: () => onPublish(row, 'published') },
                { default: () => '发布' },
              )
          : null,

        canDelete.value
          ? h(
              NPopconfirm,
              { onPositiveClick: () => remove(row), positiveText: '确认删除', negativeText: '取消' },
              {
                trigger: () => h(NButton, { size: 'tiny', quaternary: true, type: 'error' }, { default: () => '删除' }),
                default: () => `「${row.title}」将被删除（软删，可恢复）。确定？`,
              },
            )
          : null,
      ]),
  },
])

onMounted(() => {
  void load()
})
</script>

<template>
  <div class="post-manager">
    <div class="toolbar">
      <n-input
        v-model:value="keyword"
        size="small"
        class="filter-keyword"
        placeholder="搜标题或摘要，回车查询"
        clearable
        @keyup.enter="search"
        @clear="search"
      />

      <n-select
        v-model:value="status"
        :options="statusOptions"
        size="small"
        class="filter-status"
        @update:value="search"
      />

      <n-button size="small" quaternary @click="search">查询</n-button>

      <n-button v-if="canCreate" size="small" type="primary" @click="openCreate">
        + 新建
      </n-button>

      <span class="count">共 {{ total }} 篇</span>
    </div>

    <n-data-table
      :columns="columns"
      :data="items"
      :loading="loading"
      :bordered="false"
      :single-line="false"
      :row-key="(row: PostItem) => row.id"
      size="small"
      flex-height
      class="table"
    />

    <div class="pager">
      <n-pagination
        v-model:page="page"
        :page-size="pageSize"
        :item-count="total"
        size="small"
        :page-slot="6"
        @update:page="onPageChange"
      />
    </div>

    <!-- 新建 / 修改 -->
    <n-modal
      v-model:show="editorOpen"
      preset="card"
      :title="editingId === null ? '新建' : '修改'"
      :style="{ width: '660px' }"
    >
      <n-form label-placement="left" label-width="72" size="small">
        <n-form-item label="标题">
          <n-input v-model:value="form.title" placeholder="文章标题" />
        </n-form-item>

        <n-form-item label="分类">
          <n-input v-model:value="form.category" placeholder="如 notice（公告）/ guide（指南）" />
        </n-form-item>

        <n-form-item label="摘要">
          <n-input v-model:value="form.excerpt" placeholder="列表页显示的一行，留空则从正文截取" />
        </n-form-item>

        <n-form-item label="标签">
          <n-select v-model:value="form.tags" multiple filterable tag :options="[]" placeholder="输入后回车添加" />
        </n-form-item>

        <!--
          ⚠️ 状态**只在新建时可选**。
          编辑时不放：改可见性走列表上的"发布/撤稿"按钮，
          那条路径对应 `article.publish` 权限（只有超管有）。
          放这里就等于让有 `article.edit` 的人绕过发布权限。
        -->
        <n-form-item v-if="editingId === null" label="初始状态">
          <n-select
            v-model:value="form.initialStatus"
            :options="[
              { label: '草稿', value: 'draft' },
              { label: '直接发布', value: 'published' },
            ]"
          />
        </n-form-item>

        <n-form-item label="正文">
          <n-input
            v-model:value="form.body_md"
            type="textarea"
            :autosize="{ minRows: 8, maxRows: 18 }"
            placeholder="支持 Markdown"
          />
        </n-form-item>
      </n-form>

      <template #footer>
        <div class="editor-footer">
          <n-button size="small" @click="editorOpen = false">取消</n-button>
          <n-button size="small" type="primary" :loading="saving" @click="save">保存</n-button>
        </div>
      </template>
    </n-modal>

    <!-- 详情 -->
    <n-modal
      v-model:show="detailOpen"
      preset="card"
      :title="detail?.title ?? '加载中…'"
      :style="{ width: '680px' }"
    >
      <div v-if="detail" class="detail-body">
        <div class="detail-meta">
          <n-tag v-if="detail.category" size="small" :bordered="false">{{ detail.category }}</n-tag>
          <n-tag size="small" :bordered="false" :type="STATUS_META[detail.status].tag">
            {{ STATUS_META[detail.status].label }}
          </n-tag>
          <span class="muted">浏览 {{ detail.view_count }}</span>
          <span class="muted">/{{ detail.slug }}</span>
        </div>

        <p class="detail-excerpt">{{ detail.excerpt || '（没有摘要）' }}</p>

        <!-- 正文用服务端渲染好的 HTML，前端不再渲染一遍 Markdown -->
        <div v-if="detail.body_html" class="detail-html" v-html="detail.body_html" />
        <p v-else class="muted">（没有正文）</p>
      </div>
      <div v-else class="muted">加载中…</div>
    </n-modal>
  </div>
</template>

<style scoped>
.post-manager {
  display: flex;
  flex-direction: column;
  gap: 10px;
  height: 100%;
}

.toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-keyword {
  width: 240px;
}

.filter-status {
  width: 128px;
}

.count {
  margin-left: auto;
  font-size: 12px;
  color: #7c849b;
}

.table {
  flex: 1;
  min-height: 0;
}

.pager {
  display: flex;
  justify-content: flex-end;
}

.editor-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.detail-body {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.detail-meta {
  display: flex;
  align-items: center;
  gap: 8px;
}

.detail-excerpt {
  margin: 0;
  font-size: 13px;
  color: #a9b1c6;
}

.detail-html {
  font-size: 13px;
  line-height: 1.8;
  color: #d5dbe8;
}

/* ── 单元格内部（render 出来的元素，scoped 命中不到，用 :deep） ── */

:deep(.cell-stack) {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

:deep(.title) {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

:deep(.strong) {
  font-size: 13px;
  color: #e9ecf5;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

:deep(.muted) {
  font-size: 11px;
  color: #7c849b;
}

:deep(.actions) {
  display: flex;
  align-items: center;
  gap: 2px;
}
</style>
