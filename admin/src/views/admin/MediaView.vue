<script setup lang="ts">
import { computed, h, reactive, ref } from 'vue'
import {
  NButton,
  NDataTable,
  NDrawer,
  NDrawerContent,
  NInput,
  NPagination,
  NPopconfirm,
  NSelect,
  NTag,
  useMessage,
  type DataTableColumns,
  type SelectOption,
} from 'naive-ui'
import { KIND_META, KIND_OPTIONS, FILE_ITEMS, type FileItem } from './data/fileLibraryData'
import { TONE_COLORS } from '@/types/user'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配。
//
// ⚠️ 这里**必须是 `admin-files`**，不能用原来的 `admin-media`：
//    那个 key 已经还给「自媒体」了（`SelfMediaView.vue`）。
//    两者曾经共用同一个组件，拆开之后各管一个入口 —— 见 admin-menu.ts 里的注释。
defineOptions({ name: 'admin-files' })

/**
 * 文件库 —— 全站上传文件的登记册（**所有人，含官方**）。
 *
 * ## 两件事必须先说清楚
 *
 * **1. 本页数据是页内死数据。**
 *    见 `./data/fileLibraryData.ts`。它**没有关联后端接口** ——
 *    按用户 2026-10-05 的要求，这类页面只做前端与版式，后端由另一条工具链负责。
 *    ⚠️ 所以这里的"删除"**只改内存、刷新即回**，不会真的删掉任何东西。
 *    页头挂了「演示数据」标记，就是为了不让看的人误以为这些操作真落库了。
 *
 * **2. 分页是前端切片，不是真分页。**
 *    用户原话："数据不需要你做真分页，你只需要把分页按钮和页数表做好就行了"。
 *    所以数据一次性 import 进内存，翻页只是 `slice`；
 *    **不发请求、没有 loading**。接口就绪后把数据源换成 `fetchFiles()` 即可，
 *    分页那一块要改成"把 page/pageSize 发给后端"（那时 `pageItems` 直接吃返回的 items）。
 *
 * ## 名字的事（别再搞混）
 *
 * 「文件库」= 上传文件的登记册（本页，表 `uploads`）——
 * 它跟侧栏另一个入口「自媒体」（公众号 / 小程序，把文章多方发布）**不是一回事**。
 * 目录仍叫 `Media/`（改目录要动几十处 `use` 与路由，收益远小于风险），
 * 所以代码里的 `Media` 指的是"文件库"，别当成自媒体。
 */

const message = useMessage()

// ── 筛选 ──────────────────────────────────────────────────────────────

const kind = ref<string>('')
const uploaderId = ref<number | null>(null)
const keyword = ref('')
const view = ref<'grid' | 'list'>('grid')

const kindOptions: SelectOption[] = [
  { label: '全部类型', value: '' },
  ...KIND_OPTIONS.map((item) => ({ label: item.label, value: item.value })),
]

/**
 * 上传者选项。
 *
 * ⚠️ **必须从全量数据取，不能从"当前筛选结果"取** ——
 *    从筛选结果取的话，一旦选了某个人，选项就只剩他自己，
 *    想换成别人就得先清空筛选。这种"选项跟着自己变窄"的下拉框非常难用。
 *    `0` 是"系统生成"（没有上传者的那些，如批量导入的素材）。
 */
const uploaderOptions = computed<SelectOption[]>(() => {
  const seen = new Map<number, string>()

  for (const item of FILE_ITEMS) {
    if (item.uploader === null) {
      seen.set(0, '系统生成')
      continue
    }

    seen.set(item.uploader.id, item.uploader.name)
  }

  return [...seen.entries()].map(([id, name]) => ({ label: name, value: id }))
})

/**
 * 已"删除"的记录（**只在内存里**）。
 *
 * 为什么真做这个交互：删除确认里那句"被谁引用了"是本页最重要的信息，
 * 点不下去就没法验证它。但绝不会碰任何真实文件或接口 —— 刷新即回。
 */
const removedIds = reactive(new Set<string>())

/** 图片加载失败的 id —— 离线或链接失效时退化成图块，避免整页都是破图 */
const failedImages = reactive(new Set<string>())

// ── 过滤 + 分页（**前端切片**） ────────────────────────────────────────

const visibleItems = computed<FileItem[]>(() =>
  FILE_ITEMS.filter((item) => {
    if (removedIds.has(item.id)) return false
    if (kind.value !== '' && item.kind !== kind.value) return false
    if (uploaderId.value !== null) {
      const current = item.uploader?.id ?? 0
      if (current !== uploaderId.value) return false
    }
    if (keyword.value.trim() !== '') {
      const q = keyword.value.trim().toLowerCase()
      if (!item.name.toLowerCase().includes(q)) return false
    }

    return true
  }),
)

const page = ref(1)
const pageSize = ref(24)

const total = computed(() => visibleItems.value.length)

/** 当前页的数据 —— 纯前端切片，等价于后端的 `forPage()` */
const pageItems = computed<FileItem[]>(() => {
  const start = (page.value - 1) * pageSize.value

  return visibleItems.value.slice(start, start + pageSize.value)
})

/** 切筛选或每页条数都要**回到第 1 页** —— 否则会停在一个已经不存在的页码上，看到空列表 */
function resetPage(): void {
  page.value = 1
}

function onPageSizeChange(size: number): void {
  pageSize.value = size
  resetPage()
}

// ── 展示工具 ──────────────────────────────────────────────────────────

function sizeText(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`

  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

function timeText(iso: string): string {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return '—'

  const pad = (n: number) => String(n).padStart(2, '0')

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

function dimensionText(item: FileItem): string {
  if (item.meta.width && item.meta.height) return `${item.meta.width} × ${item.meta.height}`
  if (item.meta.duration) {
    const minutes = Math.floor(item.meta.duration / 60)
    const seconds = item.meta.duration % 60

    return `${minutes}:${String(seconds).padStart(2, '0')}`
  }

  return '—'
}

function kindTag(item: FileItem) {
  const meta = KIND_META[item.kind]
  const colors = TONE_COLORS[meta.tone]

  return h(
    NTag,
    {
      size: 'tiny',
      bordered: true,
      color: { color: colors.color, textColor: colors.textColor, borderColor: colors.borderColor },
    },
    { default: () => meta.label },
  )
}

// ── 操作 ──────────────────────────────────────────────────────────────

async function copyUrl(item: FileItem): Promise<void> {
  try {
    await navigator.clipboard.writeText(item.url)
    message.success('地址已复制')
  } catch {
    // 剪贴板不可用（非安全上下文 / 用户拒绝授权）时，把地址显示出来让人自己复制
    message.info(item.url, { duration: 6000 })
  }
}

/**
 * 删除（**只改内存**）。
 *
 * ⚠️ 真实后端这里做的是"软删记录、不动磁盘文件"（`uploads` 表有 `deleted_at`，
 *    迁移注释写明"删记录不等于删文件"）—— 因为正文里可能还引用着它。
 *    本页是死数据，所以只从可见列表里摘掉，刷新即回。
 */
function remove(item: FileItem): void {
  removedIds.add(item.id)
  message.success(`已移除「${item.name}」（演示数据，刷新即回）`)
}

function restoreAll(): void {
  removedIds.clear()
  message.success('已恢复全部演示数据')
}

// ── 详情抽屉 ──────────────────────────────────────────────────────────

const detailOpen = ref(false)
const detail = ref<FileItem | null>(null)

function openDetail(item: FileItem): void {
  detail.value = item
  detailOpen.value = true
}

// ── 行内动作 ──────────────────────────────────────────────────────────

/**
 * 一行三个动作。
 *
 * `compact = true` 时按钮文字更短（"复制"而不是"复制地址"）——
 * 列表视图里列宽很紧张，长文案会把"引用"那一列挤出可视区（这是实测踩到的）。
 * 网格视图空间宽裕，用完整文案更清楚。
 */
function rowActions(item: FileItem, compact = false) {
  return [
    h(
      NButton,
      { size: 'tiny', quaternary: true, onClick: () => copyUrl(item) },
      { default: () => (compact ? '复制' : '复制地址') },
    ),
    h(NButton, { size: 'tiny', quaternary: true, onClick: () => openDetail(item) }, { default: () => '详情' }),
    h(
      NPopconfirm,
      { onPositiveClick: () => remove(item), positiveText: '确认移除', negativeText: '取消' },
      {
        trigger: () => h(NButton, { size: 'tiny', quaternary: true, type: 'error' }, { default: () => '移除' }),
        default: () => removeHint(item),
      },
    ),
  ]
}

/**
 * 删除确认里那句话。
 *
 * ⚠️ **被引用时必须把引用来源列出来**，不能只说一句"可能被引用" ——
 *    运营要知道"是这篇文章在用"，才知道该先去改谁。
 */
function removeHint(item: FileItem): string {
  if (item.refs.length === 0) return `确定移除「${item.name}」？没有内容在引用它。`

  const lines = item.refs.map((ref) => `${ref.type}「${ref.label}」`)
  const suffix = `（演示数据，刷新即回）`

  return `${item.name} 正被 ${lines.join('、')} 引用，移除后那些内容的图会裂。确定移除？${suffix}`
}

// ── 列表视图的列 ──────────────────────────────────────────────────────

/**
 * 列表列。
 *
 * ⚠️ **各列宽度之和必须能塞进内容区**（约 1000px）。第一版给宽了
 *    （加起来 1100+），结果最右边的"引用"列被固定列盖住、直接看不见 ——
 *    表格横向溢出时**不会报错**，只会静静吃掉一列，很容易漏掉。
 *    改宽度时请把这一行加回去算一遍：230+72+84+108+96+132+62+150 ≈ 934。
 */
const columns = computed<DataTableColumns<FileItem>>(() => [
  {
    key: 'name',
    title: '文件名',
    minWidth: 230,
    // 文件名一行 + 地址一行；地址完整内容挂在 title 上，鼠标停一下就能看全
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('span', { class: 'strong', title: row.name }, row.name),
        h('span', { class: 'muted mono', title: row.url }, row.url),
      ]),
  },
  {
    key: 'kind',
    title: '类型',
    width: 72,
    render: (row) => kindTag(row),
  },
  {
    key: 'size',
    title: '大小',
    width: 84,
    render: (row) => h('span', { class: 'muted' }, sizeText(row.size)),
  },
  {
    key: 'meta',
    title: '尺寸/时长',
    width: 108,
    render: (row) => h('span', { class: 'muted' }, dimensionText(row)),
  },
  {
    key: 'uploader',
    title: '上传者',
    width: 96,
    render: (row) => h('span', { class: 'muted' }, row.uploader?.name ?? '系统生成'),
  },
  {
    key: 'created_at',
    title: '上传时间',
    width: 132,
    render: (row) => h('span', { class: 'muted' }, timeText(row.created_at)),
  },
  {
    key: 'refs',
    title: '引用',
    width: 62,
    render: (row) =>
      row.refs.length === 0
        ? h('span', { class: 'muted' }, '—')
        : h(NTag, { size: 'tiny', bordered: false, type: 'warning' }, { default: () => String(row.refs.length) }),
  },
  {
    key: 'actions',
    title: '操作',
    width: 150,
    // fixed: 'right' 必须挂在**最后一列**上，否则它会盖住排在它后面的列
    fixed: 'right',
    render: (row) => h('div', { class: 'actions' }, rowActions(row, true)),
  },
])
</script>

<template>
  <section class="module">
    <header class="head">
      <div class="head__main">
        <h1 class="title">
          文件库
          <n-tag size="tiny" :bordered="false" round class="demo-tag">演示数据</n-tag>
        </h1>
        <p class="lead">
          全站上传的文件登记册 —— 官方与会员传的都在这里。先落本地磁盘，后期切对象存储
          （库里只存 `disk` + `path`，换存储不用改数据）。
        </p>
      </div>

      <div class="head__side">
        <n-button v-if="removedIds.size > 0" size="small" quaternary @click="restoreAll">
          恢复已移除（{{ removedIds.size }}）
        </n-button>
      </div>
    </header>

    <!-- ── 工具条 ───────────────────────────────────────────── -->
    <div class="toolbar">
      <n-select
        v-model:value="kind"
        class="filter filter--kind"
        size="small"
        :options="kindOptions"
        @update:value="resetPage"
      />

      <n-select
        v-model:value="uploaderId"
        class="filter filter--user"
        size="small"
        clearable
        placeholder="全部上传者"
        :options="uploaderOptions"
        @update:value="resetPage"
      />

      <n-input
        v-model:value="keyword"
        class="filter filter--kw"
        size="small"
        placeholder="搜文件名"
        clearable
        @keyup.enter="resetPage"
        @clear="resetPage"
      />

      <n-button size="small" quaternary @click="resetPage">查询</n-button>

      <div class="view-toggle">
        <button
          class="view-btn"
          type="button"
          :class="{ 'is-on': view === 'grid' }"
          title="网格视图"
          @click="view = 'grid'"
        >▦</button>
        <button
          class="view-btn"
          type="button"
          :class="{ 'is-on': view === 'list' }"
          title="列表视图"
          @click="view = 'list'"
        >☰</button>
      </div>

      <span class="count">共 {{ total }} 个文件</span>
    </div>

    <!-- ── 网格视图 ─────────────────────────────────────────── -->
    <div v-if="view === 'grid'" class="grid">
      <article v-for="item in pageItems" :key="item.id" class="card">
        <div class="card__thumb" @click="openDetail(item)">
          <img
            v-if="item.kind === 'image' && !failedImages.has(item.id)"
            class="card__img"
            :src="item.url"
            :alt="item.name"
            loading="lazy"
            referrerpolicy="no-referrer"
            @error="failedImages.add(item.id)"
          />
          <span v-else class="card__fallback">
            <span class="card__kind">{{ KIND_META[item.kind].label }}</span>
            <span class="card__ext">{{ item.name.split('.').pop()?.toUpperCase() ?? 'FILE' }}</span>
          </span>

          <span v-if="item.refs.length > 0" class="card__refs">
            被引用 {{ item.refs.length }}
          </span>
        </div>

        <div class="card__body">
          <span class="card__name" :title="item.name">{{ item.name }}</span>
          <span class="card__meta">
            {{ KIND_META[item.kind].label }} · {{ sizeText(item.size) }} · {{ dimensionText(item) }}
          </span>
          <span class="card__meta">
            {{ item.uploader?.name ?? '系统生成' }} · {{ timeText(item.created_at) }}
          </span>
        </div>

        <div class="card__actions">
          <n-button size="tiny" quaternary @click="copyUrl(item)">复制地址</n-button>
          <n-popconfirm
            positive-text="确认移除"
            negative-text="取消"
            @positive-click="remove(item)"
          >
            <template #trigger>
              <n-button size="tiny" quaternary type="error">移除</n-button>
            </template>
            {{ removeHint(item) }}
          </n-popconfirm>
        </div>
      </article>

      <p v-if="pageItems.length === 0" class="empty">没有匹配的文件。</p>
    </div>

    <!-- ── 列表视图 ─────────────────────────────────────────── -->
    <n-data-table
      v-else
      :columns="columns"
      :data="pageItems"
      :bordered="false"
      :single-line="false"
      :row-key="(row: FileItem) => row.id"
      size="small"
      :max-height="560"
    />

    <!-- ── 分页（前端切片；接口就绪后改成把 page 发给后端） ──── -->
    <div v-if="total > 0" class="pager">
      <n-pagination
        v-model:page="page"
        :page-size="pageSize"
        :item-count="total"
        :page-sizes="[12, 24, 48, 96]"
        show-size-picker
        @update:page-size="onPageSizeChange"
      />
    </div>

    <!-- ⚠️ 这里用 <b> 而不是 Markdown 的 ** —— 模板里的 ** 会被原样渲染成星号 -->
    <p class="footnote">
      本页为<b>演示数据</b>：文件记录与图片地址都是临时的，图片用网络占位图代替真实文件，
      链接可能失效；「移除」只改内存、刷新即回。真实文件库与接口由后端工具链实现。
    </p>

    <!-- ── 详情抽屉 ─────────────────────────────────────────── -->
    <n-drawer v-model:show="detailOpen" :width="460" placement="right">
      <n-drawer-content :title="detail?.name ?? '详情'" closable>
        <div v-if="detail" class="detail">
          <div class="detail__preview">
            <img
              v-if="detail.kind === 'image' && !failedImages.has(detail.id)"
              class="detail__img"
              :src="detail.url"
              :alt="detail.name"
              referrerpolicy="no-referrer"
              @error="failedImages.add(detail.id)"
            />
            <span v-else class="detail__fallback">
              {{ KIND_META[detail.kind].label }} · 无可预览内容
            </span>
          </div>

          <dl class="detail__list">
            <div class="detail__row">
              <dt>类型</dt>
              <dd>{{ KIND_META[detail.kind].label }} · {{ detail.mime }}</dd>
            </div>
            <div class="detail__row">
              <dt>大小</dt>
              <dd>{{ sizeText(detail.size) }}</dd>
            </div>
            <div class="detail__row">
              <dt>尺寸 / 时长</dt>
              <dd>{{ dimensionText(detail) }}</dd>
            </div>
            <div class="detail__row">
              <dt>上传者</dt>
              <dd>{{ detail.uploader?.name ?? '系统生成' }}</dd>
            </div>
            <div class="detail__row">
              <dt>上传时间</dt>
              <dd>{{ timeText(detail.created_at) }}</dd>
            </div>
            <div class="detail__row">
              <dt>地址</dt>
              <dd class="mono break">{{ detail.url }}</dd>
            </div>
          </dl>

          <div class="detail__refs">
            <span class="detail__label">被这些内容引用</span>
            <ul v-if="detail.refs.length > 0" class="refs">
              <li v-for="(ref, index) in detail.refs" :key="index" class="refs__item">
                <b>{{ ref.type }}</b>「{{ ref.label }}」
                <span class="muted">· {{ ref.field }}</span>
              </li>
            </ul>
            <p v-else class="muted">没有任何内容在引用它，可以放心移除。</p>
          </div>
        </div>
      </n-drawer-content>
    </n-drawer>
  </section>
</template>

<style scoped>
.module {
  max-width: 1320px;
}

/* ── 页头 ───────────────────────────────────────────────────────── */

.head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 20px;
  margin-bottom: 16px;
}

.title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 20px;
  font-weight: 600;
  color: #e9ecf5;
}

.demo-tag {
  --n-text-color: #a9b1c6;
  background: rgba(255, 255, 255, 0.06);
  font-size: 10.5px;
  font-weight: 400;
}

.lead {
  margin-top: 6px;
  font-size: 12.5px;
  line-height: 1.7;
  color: #8b93a7;
}

/* ── 工具条 ─────────────────────────────────────────────────────── */

.toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
}

.filter {
  flex: none;
}

.filter--kind {
  width: 130px;
}

.filter--user {
  width: 140px;
}

.filter--kw {
  width: 200px;
}

.view-toggle {
  display: flex;
  gap: 2px;
  padding: 2px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 7px;
  background: #0a0c15;
}

.view-btn {
  width: 26px;
  height: 24px;
  border: none;
  border-radius: 5px;
  background: transparent;
  color: #7c849b;
  font-size: 12px;
  cursor: pointer;
  transition: background-color 0.16s ease, color 0.16s ease;
}

.view-btn:hover {
  color: #e9ecf5;
}

.view-btn.is-on {
  background: rgba(110, 231, 255, 0.16);
  color: #6ee7ff;
}

.count {
  margin-left: auto;
  font-size: 12px;
  color: #7c849b;
}

/* ── 网格 ───────────────────────────────────────────────────────── */

.grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(212px, 1fr));
  gap: 12px;
}

.card {
  display: flex;
  flex-direction: column;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
  overflow: hidden;
  transition: border-color 0.16s ease, transform 0.16s ease;
}

.card:hover {
  border-color: rgba(110, 231, 255, 0.28);
  transform: translateY(-2px);
}

.card__thumb {
  position: relative;
  display: grid;
  place-items: center;
  height: 132px;
  /* 图加载不出来时露出来的底 —— 有它才不会是一块白 */
  background: linear-gradient(135deg, #0e1120 0%, #12162a 100%);
  cursor: pointer;
  overflow: hidden;
}

.card__img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.card__fallback {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
}

.card__kind {
  font-size: 12px;
  color: #a9b1c6;
}

.card__ext {
  font-family: ui-monospace, Consolas, monospace;
  font-size: 11px;
  letter-spacing: 0.12em;
  color: #6ee7ff;
}

.card__refs {
  position: absolute;
  top: 8px;
  right: 8px;
  padding: 1px 7px;
  border: 1px solid rgba(242, 209, 141, 0.4);
  border-radius: 99px;
  background: rgba(10, 12, 21, 0.8);
  font-size: 10.5px;
  color: #f2d18d;
}

.card__body {
  display: flex;
  flex-direction: column;
  gap: 3px;
  padding: 10px 12px 8px;
}

.card__name {
  font-size: 12.5px;
  color: #e9ecf5;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.card__meta {
  font-size: 11px;
  color: #7c849b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.card__actions {
  display: flex;
  gap: 2px;
  padding: 0 6px 8px;
}

/* ── 分页与脚注 ─────────────────────────────────────────────────── */

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}

.footnote {
  margin-top: 14px;
  font-size: 11.5px;
  line-height: 1.8;
  color: #7c849b;
}

.empty {
  grid-column: 1 / -1;
  padding: 40px 0;
  text-align: center;
  font-size: 13px;
  color: #7c849b;
}

/* ── 详情抽屉 ───────────────────────────────────────────────────── */

.detail {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.detail__preview {
  display: grid;
  place-items: center;
  min-height: 180px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: linear-gradient(135deg, #0e1120 0%, #12162a 100%);
  overflow: hidden;
}

.detail__img {
  width: 100%;
  max-height: 320px;
  object-fit: contain;
}

.detail__fallback {
  font-size: 12.5px;
  color: #7c849b;
}

.detail__list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
}

.detail__row {
  display: flex;
  gap: 12px;
  font-size: 12.5px;
}

.detail__row dt {
  flex: none;
  width: 84px;
  color: #7c849b;
}

.detail__row dd {
  margin: 0;
  min-width: 0;
  color: #d5dbe8;
}

.detail__refs {
  padding-top: 12px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

.detail__label {
  font-size: 12px;
  color: #7c849b;
}

.refs {
  margin: 8px 0 0;
  padding: 0;
  list-style: none;
}

.refs__item {
  padding: 6px 0;
  font-size: 12.5px;
  color: #d5dbe8;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
}

.refs__item:last-child {
  border-bottom: none;
}

/* ── 单元格内部（render 出来的元素，scoped 命中不到，用 :deep） ── */

:deep(.cell-stack) {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

:deep(.strong) {
  font-size: 13px;
  color: #e9ecf5;
}

:deep(.muted) {
  font-size: 11px;
  color: #7c849b;
}

:deep(.mono) {
  font-family: ui-monospace, Consolas, monospace;
}

:deep(.actions) {
  display: flex;
  align-items: center;
  gap: 2px;
}

.mono {
  font-family: ui-monospace, Consolas, monospace;
}

.break {
  word-break: break-all;
}

@media (prefers-reduced-motion: reduce) {
  .card,
  .view-btn {
    transition: none;
  }
}
</style>
