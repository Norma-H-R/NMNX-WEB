<script setup lang="ts">
import { computed, h, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import {
  NButton,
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
import { deletePost, fetchPost, fetchPosts, publishPost, type PostItem, type PostStatus } from '@/api/posts'

/**
 * 文章/公告**列表** —— 一个组件服务两个页面。
 *
 * 为什么能复用：文章与公告在 core 里**本来就是同一个模块**（Content），
 * 靠"挂在 `公告` 这个全局分类下"区分用途。写两份的话，
 * 加一个字段就要改两处，而且两边很快就会长得不一样。
 *
 *   ArticleView  →  <PostManager />                    （不筛分类）
 *   NoticeView   →  <PostManager category="notice" />  （只看公告）
 *
 * ⚠️ **这个组件里已经没有"编辑器"了**（2026-10-04 搬走）：
 *   新建 / 修改都 `router.push` 到独立的编辑页（`admin-article-new` /
 *   `admin-article-edit`）。原因：正文编辑器是全功能的（标题层级 / 表格 /
 *   代码块 / 任务清单 / 对齐 / 颜色 / 链接…），弹窗那点空间放不下工具栏，
 *   也没有地方放分类标签面板。用户明确要求"新建文章应该是一个页面"。
 *
 * ⚠️ **"改内容"与"改可见性"是两个动作，权限也不同**：
 *   编辑页里**没有 status 字段**；发布/撤稿走列表上这个独立按钮，
 *   对应后端 `article.publish` 权限（基线里只有超管有）。
 *   如果编辑页能直接改 status，就等于让有 `article.edit` 的人绕过了发布权限。
 */

const props = withDefaults(
  defineProps<{
    /** 用途分类（**分类 slug**）。空字符串 = 不筛；`notice` = 只看公告 */
    category?: string
  }>(),
  { category: '' },
)

const router = useRouter()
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

// ── 跳到独立编辑页 ────────────────────────────────────────────────────

/**
 * 新建 → 独立编辑页。
 *
 * 从"公告"页新建时带上 `?category=notice`，编辑页会把 `公告` 分类预选上
 * （文章与公告是同一个模块，靠分类区分用途）。
 */
function openCreate(): void {
  void router.push({
    name: 'admin-article-new',
    query: props.category ? { category: props.category } : {},
  })
}

/** 修改 → 独立编辑页（带文章 id） */
function openEdit(row: PostItem): void {
  void router.push({ name: 'admin-article-edit', params: { id: String(row.id) } })
}

// ── 发布 / 撤稿 ───────────────────────────────────────────────────────

/**
 * 改可见性。
 *
 * ⚠️ 走 `publishPost`（`article.publish`，只有超管有），**不是** updatePost ——
 *   两者权限点不同，用 update 改 status 会绕过发布权限。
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
    minWidth: 300,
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
    key: 'categories',
    title: '分类',
    width: 180,
    render: (row) => {
      if (row.categories.length === 0) return h('span', { class: 'muted' }, '—')

      return h('div', { class: 'chips' }, row.categories.map((item) =>
        h(
          NTag,
          {
            size: 'small',
            bordered: false,
            // 分类自带主题色相 —— 用它的浅色底，一眼能对上官网
            color: { color: `hsl(${item.hue} 80% 62% / 0.16)`, textColor: `hsl(${item.hue} 80% 72%)` },
          },
          { default: () => item.name },
        ),
      ))
    },
  },
  {
    key: 'tags',
    title: '标签',
    minWidth: 170,
    render: (row) => {
      if (row.tags.length === 0) return h('span', { class: 'muted' }, '—')

      return h('div', { class: 'chips' }, row.tags.slice(0, 4).map((item) =>
        h(NTag, { size: 'tiny', bordered: false, type: 'info' }, { default: () => item.name }),
      ).concat(
        row.tags.length > 4
          ? [h('span', { class: 'muted' }, `+${row.tags.length - 4}`)]
          : [],
      ))
    },
  },
  {
    key: 'author',
    title: '作者',
    width: 110,
    render: (row) => h('span', { class: 'muted' }, row.author?.name ?? '—'),
  },
  {
    key: 'status',
    title: '状态',
    width: 88,
    render: (row) => {
      const meta = STATUS_META[row.status]
      return h(NTag, { size: 'small', bordered: false, type: meta.tag }, { default: () => meta.label })
    },
  },
  {
    key: 'view_count',
    title: '浏览',
    width: 74,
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
    width: 220,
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

    <!-- 详情：正文用服务端消毒好的 HTML，前端不再渲染一遍 -->
    <n-modal
      v-model:show="detailOpen"
      preset="card"
      :title="detail?.title ?? '加载中…'"
      :style="{ width: '680px' }"
    >
      <div v-if="detail" class="detail-body">
        <div class="detail-meta">
          <n-tag
            v-for="item in detail.categories"
            :key="item.id"
            size="small"
            :bordered="false"
            :color="{ color: `hsl(${item.hue} 80% 62% / 0.16)`, textColor: `hsl(${item.hue} 80% 72%)` }"
          >
            {{ item.name }}
          </n-tag>
          <n-tag size="small" :bordered="false" :type="STATUS_META[detail.status].tag">
            {{ STATUS_META[detail.status].label }}
          </n-tag>
          <span class="muted">浏览 {{ detail.view_count }}</span>
          <span class="muted">/{{ detail.slug }}</span>
        </div>

        <div v-if="detail.tags.length" class="detail-tags">
          <n-tag v-for="item in detail.tags" :key="item.id" size="tiny" :bordered="false" type="info">
            {{ item.name }}
          </n-tag>
        </div>

        <p class="detail-excerpt">{{ detail.excerpt || '（没有摘要）' }}</p>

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

.detail-body {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.detail-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.detail-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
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

:deep(.chips) {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}

:deep(.actions) {
  display: flex;
  align-items: center;
  gap: 2px;
}
</style>
