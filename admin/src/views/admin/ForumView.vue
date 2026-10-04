<script setup lang="ts">
import { computed, h, onMounted, ref } from 'vue'
import {
  NButton,
  NInput,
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
  deleteForumPost,
  fetchForumBoards,
  fetchForumPost,
  fetchForumPosts,
  pinForumPost,
  type ForumItem,
} from '@/api/forum'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-forum' })

/**
 * 论坛管理（模块 11 R19）—— 跨版块的帖子管理。
 *
 * **为什么没有"新建"按钮**（这是刻意的，不是漏了）：
 *   论坛帖子是**会员 UGC** —— 由会员在官网发帖，后台负责管理（置顶/删除）。
 *   如果后台能"新建帖子"，就会出现一篇没有真实作者的帖子，
 *   而帖子表有 `user_id` 外键（指向 users），假作者既查不到也说不清。
 *   后台要发官方内容，那是「文章」模块（Content）的事。
 *
 * **为什么没有"下架"**：`forum_posts.status` 有这个字段，但权限目录里
 *   没有对应的 key。拿 `forum.post.edit` 顶替会 403（那个基线只有 owner 有）。
 *   详见 core/docs/modules/11-forum.md。
 *
 * 权限（后端定，前端只控显隐）：
 *   进页面 `forum.read`；置顶 `forum.post.pin`（**版主也有**）；删除 `forum.post.delete`。
 */

const message = useMessage()

// ── 列表状态 ──────────────────────────────────────────────────────────

const loading = ref(false)
const items = ref<ForumItem[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const keyword = ref('')
const board = ref<string>('')
const boardOptions = ref<SelectOption[]>([{ label: '全部版块', value: '' }])

const canPin = computed(() => hasPermission('forum.post.pin'))
const canDelete = computed(() => hasPermission('forum.post.delete'))

/**
 * 拉一页。
 *
 * 失败时**不动列表里的旧数据**：拉取失败还清空表格，会让人以为"帖子被删了"。
 */
async function load(): Promise<void> {
  loading.value = true
  try {
    const result = await fetchForumPosts({ board: board.value, keyword: keyword.value, page: page.value })

    items.value = result.items
    total.value = result.total
    pageSize.value = result.perPage
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '加载失败')
  } finally {
    loading.value = false
  }
}

/** 拉版块填筛选下拉。失败不打断页面 —— 下拉里只剩"全部版块"，列表照常能用 */
async function loadBoards(): Promise<void> {
  try {
    const boards = await fetchForumBoards()

    boardOptions.value = [
      { label: '全部版块', value: '' },
      ...boards.map((item) => ({ label: `${item.name}（${item.post_count}）`, value: item.slug })),
    ]
  } catch {
    // 忽略：筛选下拉少几个选项，不影响主流程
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

// ── 置顶 / 删除 ───────────────────────────────────────────────────────

/**
 * 置顶 / 取消置顶。
 *
 * 成功后**只改这一行**，不整表重拉：重拉会让当前页的排序整体变化
 * （置顶帖要跳到最前），用户正在看的那个位置就跳掉了。
 */
async function onTogglePin(row: ForumItem): Promise<void> {
  const next = !row.is_pinned

  try {
    const updated = await pinForumPost(row.id, next)
    const index = items.value.findIndex((item) => item.id === row.id)
    if (index >= 0) items.value[index] = updated

    message.success(next ? `已置顶「${updated.title}」` : `已取消置顶「${updated.title}」`)
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '操作失败')
  }
}

/** 删除（**软删**：评论与互动指着它，所以还能从库里恢复，但界面上看不到了） */
async function remove(row: ForumItem): Promise<void> {
  try {
    await deleteForumPost(row.id)
    message.success(`已删除「${row.title}」`)
    await load()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '删除失败')
  }
}

// ── 详情 ─────────────────────────────────────────────────────────────

const detailOpen = ref(false)
const detail = ref<ForumItem | null>(null)

async function openDetail(row: ForumItem): Promise<void> {
  detail.value = null
  detailOpen.value = true

  try {
    detail.value = await fetchForumPost(row.id)
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '详情加载失败')
  }
}

// ── 表格列 ────────────────────────────────────────────────────────────

/** 格式化时间：只到分钟 */
function formatTime(value: string | null): string {
  if (!value) return '—'

  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'

  const pad = (n: number) => String(n).padStart(2, '0')

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

const columns = computed<DataTableColumns<ForumItem>>(() => [
  {
    key: 'title',
    title: '帖子',
    minWidth: 300,
    render: (row) =>
      h('div', { class: 'cell-title' }, [
        // 置顶标记放在标题前：论坛列表里"哪些是置顶"是首要信息
        row.is_pinned
          ? h(NTag, { size: 'tiny', bordered: false, type: 'warning' }, { default: () => '置顶' })
          : null,
        h('div', { class: 'title-text' }, [
          h('div', { class: 'title' }, row.title),
          h('div', { class: 'slug' }, `/${row.slug}`),
        ]),
      ]),
  },
  {
    key: 'board',
    title: '版块',
    width: 116,
    render: (row) =>
      row.board
        ? h(NTag, { size: 'small', bordered: false }, { default: () => row.board?.name })
        : h('span', { class: 'muted' }, '—'),
  },
  {
    key: 'author',
    title: '作者',
    width: 130,
    render: (row) => h('span', { class: 'muted' }, row.author?.name ?? '—'),
  },
  {
    key: 'tags',
    title: '标签',
    width: 140,
    render: (row) => {
      if (!row.tags.length) return h('span', { class: 'muted' }, '—')

      const shown = row.tags.slice(0, 2)
      const rest = row.tags.length - shown.length

      return h('div', { class: 'tag-row' }, [
        ...shown.map((tag) => h(NTag, { size: 'small', bordered: false, key: tag }, { default: () => tag })),
        rest > 0 ? h('span', { class: 'muted' }, `+${rest}`) : null,
      ])
    },
  },
  {
    key: 'stats',
    title: '数据',
    width: 140,
    render: (row) =>
      h('div', { class: 'cell-stats' }, [
        h('span', `览 ${row.stats.view}`),
        h('span', `赞 ${row.stats.like}`),
        h('span', `评 ${row.stats.comment}`),
      ]),
  },
  {
    key: 'last_reply_at',
    title: '最后回复',
    width: 140,
    render: (row) => h('span', { class: 'muted' }, formatTime(row.last_reply_at)),
  },
  {
    key: 'actions',
    title: '操作',
    width: 168,
    fixed: 'right',
    render: (row) =>
      h('div', { class: 'actions' }, [
        h(
          NButton,
          { size: 'tiny', quaternary: true, onClick: () => openDetail(row) },
          { default: () => '详情' },
        ),

        canPin.value
          ? h(
              NButton,
              {
                size: 'tiny',
                quaternary: true,
                type: row.is_pinned ? 'default' : 'primary',
                onClick: () => onTogglePin(row),
              },
              { default: () => (row.is_pinned ? '取消置顶' : '置顶') },
            )
          : null,

        canDelete.value
          ? h(
              NPopconfirm,
              { onPositiveClick: () => remove(row), positiveText: '确认删除', negativeText: '取消' },
              {
                trigger: () =>
                  h(NButton, { size: 'tiny', quaternary: true, type: 'error' }, { default: () => '删除' }),
                default: () =>
                  `删除后官网不再显示「${row.title}」，评论与互动仍保留（可恢复）。确定？`,
              },
            )
          : null,
      ]),
  },
])

onMounted(() => {
  void loadBoards()
  void load()
})
</script>

<template>
  <div class="forum-view">
    <!--
      工具栏：一行放下筛选。**没有"新建帖子"按钮** —— 论坛帖子是会员 UGC，
      由会员在官网发布，后台负责管理（置顶 / 删除）。见 script 里的说明。
    -->
    <div class="toolbar">
      <n-input
        v-model:value="keyword"
        size="small"
        class="filter-keyword"
        placeholder="搜标题或 slug，回车查询"
        clearable
        @keyup.enter="search"
        @clear="search"
      />

      <n-select
        v-model:value="board"
        :options="boardOptions"
        size="small"
        class="filter-board"
        @update:value="search"
      />

      <n-button size="small" quaternary @click="search">查询</n-button>

      <span class="count">共 {{ total }} 帖</span>
    </div>

    <n-data-table
      :columns="columns"
      :data="items"
      :loading="loading"
      :bordered="false"
      :single-line="false"
      :row-key="(row: ForumItem) => row.id"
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

    <!-- 详情。帖子详情只读：后台不编辑会员的帖子内容，只做置顶/删除 -->
    <n-modal
      v-model:show="detailOpen"
      preset="card"
      class="detail"
      :title="detail?.title ?? '加载中…'"
      :style="{ width: '680px' }"
    >
      <div v-if="detail" class="detail-body">
        <div class="detail-meta">
          <n-tag v-if="detail.board" size="small" :bordered="false">{{ detail.board.name }}</n-tag>
          <n-tag v-if="detail.is_pinned" size="small" :bordered="false" type="warning">置顶</n-tag>
          <span class="muted">{{ detail.author?.name ?? '—' }}</span>
          <span class="muted">/{{ detail.slug }}</span>
        </div>

        <p class="detail-excerpt">{{ detail.excerpt || '（没有摘要）' }}</p>

        <!--
          正文用**服务端渲染好的 HTML**。后端渲染时已做 `html_input = strip`
          与不安全链接过滤，前端不要再自己渲染一遍 Markdown。
        -->
        <div v-if="detail.body_html" class="detail-html" v-html="detail.body_html" />
        <p v-else class="muted">（没有正文）</p>
      </div>
      <div v-else class="muted">加载中…</div>
    </n-modal>
  </div>
</template>

<style scoped>
.forum-view {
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

.filter-board {
  width: 176px;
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

:deep(.cell-title) {
  display: flex;
  align-items: center;
  gap: 6px;
}

:deep(.title-text) {
  min-width: 0;
}

:deep(.title) {
  font-size: 13px;
  color: #e9ecf5;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

:deep(.slug) {
  margin-top: 2px;
  font-size: 11px;
  color: #7c849b;
}

:deep(.muted) {
  font-size: 11px;
  color: #7c849b;
}

:deep(.tag-row) {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-wrap: nowrap;
  overflow: hidden;
}

:deep(.cell-stats) {
  display: flex;
  gap: 8px;
  font-size: 11px;
  color: #a9b1c6;
  white-space: nowrap;
}

:deep(.actions) {
  display: flex;
  align-items: center;
  gap: 2px;
}
</style>
