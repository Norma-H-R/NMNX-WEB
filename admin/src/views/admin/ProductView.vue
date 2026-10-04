<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue'
import {
  NButton,
  NDrawer,
  NDrawerContent,
  NForm,
  NFormItem,
  NInput,
  NInputNumber,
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
  createProduct,
  deleteProduct,
  fetchProduct,
  fetchProductGrants,
  fetchProducts,
  grantProduct,
  revokeProductGrant,
  updateProduct,
  type ProductDraft,
  type ProductGrantItem,
  type ProductItem,
  type ProductStatus,
} from '@/api/products'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-product' })

/**
 * 产品管理（模块 14 R16）—— 官方内容，**完整 CRUD**。
 *
 * 和博客/论坛后台的区别就在这：那两个是 UGC，后台只做"审核 + 下架"；
 * 产品本来就只有官方在维护，所以增、删、改都得有。
 *
 * ⚠️ **删除是真删**（产品表没有 `deleted_at`，规格定的），删完不可恢复 ——
 * 所以删除按钮挂了二次确认，且确认文案里写明了这一点。
 *
 * 权限（后端定，前端只控显隐）：`product.read` / `create` / `edit` / `delete`，
 * 基线里**只有超管有**。没有权限就不显示按钮，但真正的拦截在后端中间件上。
 */

const message = useMessage()

// ── 列表状态 ──────────────────────────────────────────────────────────

const loading = ref(false)
const items = ref<ProductItem[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const keyword = ref('')
const status = ref<ProductStatus | ''>('')

const canCreate = computed(() => hasPermission('product.create'))
const canEdit = computed(() => hasPermission('product.edit'))
const canDelete = computed(() => hasPermission('product.delete'))

// ── 试用资格（**刻意不做成侧栏菜单**：它是"某个产品"的属性，挂在这里才对） ──

const grantOpen = ref(false)
/** 当前正在操作哪个产品的资格。**不能叫 grantProduct** —— 会和导入的 API 函数重名 */
const grantTarget = ref<ProductItem | null>(null)
const grantItems = ref<ProductGrantItem[]>([])
const grantLoading = ref(false)
const grantUserId = ref<number | null>(null)
const grantDays = ref<number | null>(null)
const granting = ref(false)

/** 只显示现在有效的（筛选在**后端**做 —— 列表是分页的，前端过滤会算错总数） */
const effectiveOnly = ref(false)

const grantProductName = computed(() => grantTarget.value?.name ?? '')

/**
 * 打开某个产品的资格抽屉。
 *
 * 边界/注意：
 *   先把产品记下来（后面发放/拉列表都要它的 id），再拉数据。
 */
async function openGrants(row: ProductItem): Promise<void> {
  grantTarget.value = row
  grantItems.value = []
  grantUserId.value = null
  grantDays.value = null
  effectiveOnly.value = false
  grantOpen.value = true

  await loadGrants()
}

async function loadGrants(): Promise<void> {
  const product = grantTarget.value
  if (!product) return

  grantLoading.value = true
  try {
    const result = await fetchProductGrants(product.id, { effective: effectiveOnly.value })
    grantItems.value = result.items
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '资格列表加载失败')
  } finally {
    grantLoading.value = false
  }
}

/**
 * 发放资格。
 *
 * 边界/注意：
 *   `days` 留空（null）表示**永久有效** —— 这是后端明确定义的语义，
 *   不是"用默认值"。所以这里把 null 原样传下去，不要转成 0 或 undefined。
 */
async function doGrant(): Promise<void> {
  const product = grantTarget.value

  if (!product || !grantUserId.value) {
    message.warning('请填写要发放的用户 ID')
    return
  }

  granting.value = true
  try {
    await grantProduct(product.id, grantUserId.value, grantDays.value)
    message.success('已发放（同一用户重复发放是续期）')
    await loadGrants()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '发放失败')
  } finally {
    granting.value = false
  }
}

async function doRevoke(row: ProductGrantItem): Promise<void> {
  try {
    await revokeProductGrant(row.id)
    message.success('已撤销（记录保留，用户仍可再次领取）')
    await loadGrants()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '撤销失败')
  }
}

/** 剩余天数的显示：null 是"永久"，0 是"已过期" —— 两者文案完全不同 */
function remainingText(row: ProductGrantItem): string {
  if (row.remaining_days === null) return '永久'
  if (row.remaining_days === 0) return '已过期'

  return `${row.remaining_days} 天`
}

const grantColumns: DataTableColumns<ProductGrantItem> = [
  {
    key: 'user',
    title: '用户',
    render: (row) => h('span', { class: 'strong' }, row.user?.name ?? '—'),
  },
  {
    key: 'source',
    title: '来源',
    width: 76,
    render: (row) =>
      h(
        NTag,
        { size: 'small', bordered: false, type: row.source === 'self' ? 'info' : 'default' },
        { default: () => (row.source === 'self' ? '自己领' : '后台发') },
      ),
  },
  {
    key: 'remaining',
    title: '剩余',
    width: 80,
    render: (row) =>
      h(
        'span',
        { class: row.effective ? 'strong' : 'muted' },
        row.status === 'revoked' ? '已撤销' : remainingText(row),
      ),
  },
  {
    key: 'actions',
    title: '',
    width: 64,
    render: (row) =>
      row.status === 'active' && canEdit.value
        ? h(
            NPopconfirm,
            { onPositiveClick: () => doRevoke(row), positiveText: '撤销', negativeText: '取消' },
            {
              trigger: () => h(NButton, { size: 'tiny', quaternary: true, type: 'error' }, { default: () => '撤销' }),
              default: () => `撤销「${row.user?.name ?? '该用户'}」的资格？记录会保留。`,
            },
          )
        : null,
  },
]

const statusOptions: SelectOption[] = [
  { label: '全部阶段', value: '' },
  { label: '稳定版', value: 'stable' },
  { label: '测试版', value: 'beta' },
  { label: '规划中', value: 'planned' },
]

const STATUS_TAG: Record<ProductStatus, 'success' | 'warning' | 'default'> = {
  stable: 'success',
  beta: 'warning',
  planned: 'default',
}

/**
 * 拉一页。
 *
 * 失败时**不清空列表**：拉取失败还把表格清空，会让人以为"产品被删了"，
 * 实际只是后端没连上。
 */
async function load(): Promise<void> {
  loading.value = true
  try {
    const result = await fetchProducts({ keyword: keyword.value, status: status.value, page: page.value })

    items.value = result.items
    total.value = result.total
    pageSize.value = result.perPage
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '加载失败')
  } finally {
    loading.value = false
  }
}

/** 换筛选条件时回到第 1 页 */
function search(): void {
  page.value = 1
  void load()
}

function onPageChange(next: number): void {
  page.value = next
  void load()
}

// ── 新建 / 编辑 ──────────────────────────────────────────────────────

const editorOpen = ref(false)
const editingId = ref<number | null>(null)
const saving = ref(false)

/** 表单草稿。字段与 `ProductDraft` 对齐 */
const form = reactive<Required<Pick<ProductDraft, 'name' | 'version' | 'tagline' | 'status' | 'body_md' | 'hue' | 'sort'>> & { tags: string[] }>({
  name: '',
  version: '',
  tagline: '',
  status: 'stable',
  tags: [],
  body_md: '',
  hue: 200,
  sort: 0,
})

function resetForm(): void {
  form.name = ''
  form.version = ''
  form.tagline = ''
  form.status = 'stable'
  form.tags = []
  form.body_md = ''
  form.hue = 200
  form.sort = 0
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
 *   列表里的条目**没有 `body_md`**（列表接口不带正文，省带宽），
 *   所以这里必须**再拉一次详情**——否则一保存就会把正文清空。
 *   这是最容易漏的一步：界面上看起来正常（正文框是空的），一保存正文就没了。
 */
async function openEdit(row: ProductItem): Promise<void> {
  editingId.value = row.id
  resetForm()

  // 先把列表里已有的字段填上，界面不会白一下
  form.name = row.name
  form.version = row.version
  form.tagline = row.tagline
  form.status = row.status
  form.tags = [...row.tags]
  form.hue = row.hue
  form.sort = row.sort

  editorOpen.value = true

  try {
    const full = await fetchProduct(row.id)
    form.body_md = full.body_md ?? ''
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '正文加载失败，请重开编辑')
  }
}

async function save(): Promise<void> {
  if (!form.name.trim()) {
    message.warning('产品名不能为空')
    return
  }

  saving.value = true
  try {
    const draft: ProductDraft = {
      name: form.name.trim(),
      version: form.version.trim(),
      tagline: form.tagline.trim(),
      status: form.status,
      tags: form.tags,
      body_md: form.body_md,
      hue: form.hue,
      sort: form.sort,
    }

    if (editingId.value === null) {
      await createProduct(draft)
      message.success(`已新增「${draft.name}」`)
    } else {
      await updateProduct(editingId.value, draft)
      message.success(`已保存「${draft.name}」`)
    }

    editorOpen.value = false
    await load()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '保存失败')
  } finally {
    saving.value = false
  }
}

// ── 详情 ─────────────────────────────────────────────────────────────

const detailOpen = ref(false)
const detail = ref<ProductItem | null>(null)

async function openDetail(row: ProductItem): Promise<void> {
  detail.value = null
  detailOpen.value = true

  try {
    detail.value = await fetchProduct(row.id)
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '详情加载失败')
  }
}

// ── 删除 ─────────────────────────────────────────────────────────────

async function remove(row: ProductItem): Promise<void> {
  try {
    await deleteProduct(row.id)
    message.success(`已删除「${row.name}」`)
    await load()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '删除失败')
  }
}

// ── 表格列 ────────────────────────────────────────────────────────────

const columns = computed<DataTableColumns<ProductItem>>(() => [
  {
    key: 'name',
    title: '产品',
    minWidth: 240,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('span', { class: 'strong' }, row.name),
        h('span', { class: 'muted' }, `/${row.slug}`),
      ]),
  },
  {
    key: 'version',
    title: '版本',
    width: 90,
    render: (row) => h('span', { class: 'mono' }, row.version || '—'),
  },
  {
    key: 'tagline',
    title: '一句话简介',
    minWidth: 220,
    render: (row) => h('span', { class: 'muted clamp' }, row.tagline || '—'),
  },
  {
    key: 'status',
    title: '阶段',
    width: 90,
    render: (row) =>
      h(
        NTag,
        { size: 'small', bordered: false, type: STATUS_TAG[row.status] ?? 'default' },
        { default: () => row.status_label },
      ),
  },
  {
    key: 'tags',
    title: '标签',
    width: 150,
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
    key: 'sort',
    title: '排序',
    width: 70,
    render: (row) => h('span', { class: 'muted' }, String(row.sort)),
  },
  {
    key: 'actions',
    title: '操作',
    width: 208,
    fixed: 'right',
    render: (row) =>
      h('div', { class: 'actions' }, [
        h(
          NButton,
          { size: 'tiny', quaternary: true, onClick: () => openDetail(row) },
          { default: () => '详情' },
        ),

        // 试用资格入口。**不做侧栏菜单**（用户要求）：它是"某个产品"的属性，
        // 挂在产品行上才符合"这个产品有多少人领了"的心智
        h(
          NButton,
          { size: 'tiny', quaternary: true, onClick: () => openGrants(row) },
          { default: () => '资格' },
        ),

        // 没权限就不渲染按钮 —— 只是不让用户白点，真正的拦截在后端
        canEdit.value
          ? h(
              NButton,
              { size: 'tiny', quaternary: true, type: 'primary', onClick: () => openEdit(row) },
              { default: () => '修改' },
            )
          : null,

        canDelete.value
          ? h(
              NPopconfirm,
              {
                onPositiveClick: () => remove(row),
                positiveText: '确认删除',
                negativeText: '取消',
              },
              {
                trigger: () =>
                  h(
                    NButton,
                    { size: 'tiny', quaternary: true, type: 'error' },
                    { default: () => '删除' },
                  ),
                default: () => `「${row.name}」将被**彻底删除**，无法恢复。确定？`,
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
  <div class="product-view">
    <div class="toolbar">
      <n-input
        v-model:value="keyword"
        size="small"
        class="filter-keyword"
        placeholder="搜名称 / slug / 简介，回车查询"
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
        + 新建产品
      </n-button>

      <span class="count">共 {{ total }} 个</span>
    </div>

    <n-data-table
      :columns="columns"
      :data="items"
      :loading="loading"
      :bordered="false"
      :single-line="false"
      :row-key="(row: ProductItem) => row.id"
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

    <!-- 新建 / 编辑 -->
    <n-modal
      v-model:show="editorOpen"
      preset="card"
      class="editor"
      :title="editingId === null ? '新建产品' : '修改产品'"
      :style="{ width: '620px' }"
    >
      <n-form label-placement="left" label-width="72" size="small">
        <n-form-item label="名称">
          <n-input v-model:value="form.name" placeholder="如：主控 EA" />
        </n-form-item>

        <n-form-item label="版本号">
          <n-input v-model:value="form.version" placeholder="如：1.1.0" />
        </n-form-item>

        <n-form-item label="简介">
          <n-input v-model:value="form.tagline" placeholder="列表页显示的一行" />
        </n-form-item>

        <n-form-item label="阶段">
          <n-select v-model:value="form.status" :options="statusOptions.slice(1)" />
        </n-form-item>

        <n-form-item label="标签">
          <n-select v-model:value="form.tags" multiple filterable tag :options="[]" placeholder="输入后回车添加" />
        </n-form-item>

        <n-form-item label="色相">
          <n-input-number v-model:value="form.hue" :min="0" :max="360" class="narrow" />
          <span class="hint">0-360，详情页动效基色</span>
        </n-form-item>

        <n-form-item label="排序">
          <n-input-number v-model:value="form.sort" :min="0" class="narrow" />
          <span class="hint">数字小的排前面</span>
        </n-form-item>

        <n-form-item label="详细介绍">
          <n-input
            v-model:value="form.body_md"
            type="textarea"
            :autosize="{ minRows: 6, maxRows: 14 }"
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
      class="detail"
      :title="detail?.name ?? '加载中…'"
      :style="{ width: '620px' }"
    >
      <div v-if="detail" class="detail-body">
        <div class="detail-meta">
          <n-tag size="small" :bordered="false" :type="STATUS_TAG[detail.status] ?? 'default'">
            {{ detail.status_label }}
          </n-tag>
          <span class="mono">{{ detail.version || '—' }}</span>
          <span class="muted">/{{ detail.slug }}</span>
        </div>

        <p class="detail-tagline">{{ detail.tagline || '（没有简介）' }}</p>

        <!--
          正文用 **服务端渲染好的 HTML**（v-html）。
          后端渲染时已做 `html_input = strip` 与不安全链接过滤，
          前端不要再自己渲染一遍 Markdown —— 两份渲染器必然有细节差异。
        -->
        <div v-if="detail.body_html" class="detail-html" v-html="detail.body_html" />
        <p v-else class="muted">（没有正文）</p>
      </div>
      <div v-else class="muted">加载中…</div>
    </n-modal>

    <!--
      试用资格抽屉。
      **刻意不做成侧栏菜单**（用户要求）：资格是"某个产品"的属性，
      挂在产品的行上，看到的是"这个产品有多少人领了、谁领了"。
      放进侧栏的话，进去还得再选一次产品，反而绕。
    -->
    <n-drawer v-model:show="grantOpen" :width="540">
      <n-drawer-content :title="`试用资格 · ${grantProductName}`" closable>
        <!-- 发放：按用户 ID 直接发 -->
        <div class="grant-form">
          <n-input-number
            v-model:value="grantUserId"
            size="small"
            :min="1"
            class="grant-user"
            placeholder="用户 ID"
          />
          <n-input-number
            v-model:value="grantDays"
            size="small"
            :min="1"
            :max="3650"
            class="grant-days"
            placeholder="天数"
          />
          <n-button v-if="canEdit" size="small" type="primary" :loading="granting" @click="doGrant">
            发放
          </n-button>
        </div>
        <p class="grant-hint">
          天数留空 = <strong>永久有效</strong>；填了就按天算。同一用户重复发放是「续期」，不会产生第二条记录。
        </p>

        <div class="grant-toolbar">
          <n-button size="tiny" quaternary @click="effectiveOnly = !effectiveOnly; loadGrants()">
            {{ effectiveOnly ? '显示全部' : '只看有效' }}
          </n-button>
          <span class="muted">共 {{ grantItems.length }} 条（当前页）</span>
        </div>

        <n-data-table
          :columns="grantColumns"
          :data="grantItems"
          :loading="grantLoading"
          :bordered="false"
          :row-key="(row: ProductGrantItem) => row.id"
          size="small"
        />
      </n-drawer-content>
    </n-drawer>
  </div>
</template>

<style scoped>
/*
 * 后台页面一律做紧：长时间停留的操作台，一屏多看到几行比留白重要。
 */
.product-view {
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
  width: 260px;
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

/* ── 试用资格抽屉 ── */

.grant-form {
  display: flex;
  align-items: center;
  gap: 8px;
}

.grant-user {
  width: 124px;
}

.grant-days {
  width: 112px;
}

.grant-hint {
  margin: 8px 0 14px;
  font-size: 11px;
  line-height: 1.7;
  color: #7c849b;
}

.grant-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.grant-hint strong {
  color: #d5dbe8;
}

.narrow {
  width: 120px;
}

.hint {
  margin-left: 10px;
  font-size: 11px;
  color: #7c849b;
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

.detail-tagline {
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
  font-size: 12px;
  color: #a9b1c6;
}

:deep(.clamp) {
  display: block;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

:deep(.tag-row) {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-wrap: nowrap;
  overflow: hidden;
}

:deep(.actions) {
  display: flex;
  align-items: center;
  gap: 2px;
}
</style>
