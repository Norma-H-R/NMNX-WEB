<script setup lang="ts">
import { computed, h, onMounted, reactive, ref } from 'vue'
import {
  NButton,
  NDataTable,
  NFormItem,
  NInput,
  NInputNumber,
  NModal,
  NPopconfirm,
  NSwitch,
  NTabPane,
  NTabs,
  NTag,
  useMessage,
  type DataTableColumns,
} from 'naive-ui'
import { ApiError } from '@/api/client'
import { hasPermission } from '@/api/permissions'
import {
  createCategory,
  createTag,
  deleteCategory,
  deleteTag,
  fetchCategories,
  fetchTags,
  updateCategory,
  updateTag,
  type TaxonomyCategory,
  type TaxonomyTag,
} from '@/api/taxonomy'

/**
 * 分类标签 —— **全局字典**的维护页（横切能力）
 *
 * 本文件属于 admin（后台管理端）。
 * 用途：维护"文章 / 博客 / 论坛共用"的那一套分类与标签。
 * 权限：**统一 `article.category`**（字典是全局唯一的，用两个 key 管同一份数据必然打架，
 *       理由见 core 的 `AdminTaxonomyController` 文件头）。
 *
 * ⚠️ **私有（`is_private`）是权限边界，不是显示开关**：
 *   标成私有的分类/标签，**会员侧既看不到也挂不上**（后端会直接拒，
 *   不是"前端不给它选"）。官网公开出参里也不会出现它。
 *   后台这里当然能看到、能改 —— 不然运营没法维护。
 *
 * ⚠️ **删分类与删标签的规则不一样**（这是刻意的，不是实现漏了）：
 *   · **分类**：还被内容引用时**不允许删**（422）。直接删会让那些内容悄悄少一个分类，
 *     而编辑者根本不知道。要删先把引用清掉。
 *   · **标签**：**允许**被引用时删。标签轻量、数量多，要求"先清干净引用"在实际中做不到；
 *     关联行随外键级联删除。要"保留标签但不再让人选"，用**私有**或排序，别删。
 *
 * @version 0.1.0
 * @since 2026-10-04
 * @see core/docs/modules/02-content.md
 */

defineOptions({ name: 'admin-taxonomy' })

const message = useMessage()

const canManage = computed(() => hasPermission('article.category'))

const activeTab = ref<'category' | 'tag'>('category')
const loading = ref(false)

const categories = ref<TaxonomyCategory[]>([])
const tags = ref<TaxonomyTag[]>([])

async function load(): Promise<void> {
  loading.value = true
  try {
    const [categoryList, tagList] = await Promise.all([fetchCategories(), fetchTags()])
    categories.value = categoryList
    tags.value = tagList
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '字典加载失败')
  } finally {
    loading.value = false
  }
}

// ─────────────────────────── 新建 / 编辑 ───────────────────────────

const modalOpen = ref(false)
/** `null` = 新建 */
const editingId = ref<number | null>(null)
const editKind = ref<'category' | 'tag'>('category')
const saving = ref(false)

const form = reactive({
  name: '',
  slug: '',
  description: '',
  hue: 200,
  is_private: false,
  sort: 0,
})

function resetForm(): void {
  form.name = ''
  form.slug = ''
  form.description = ''
  form.hue = 200
  form.is_private = false
  form.sort = 0
}

function openCreate(kind: 'category' | 'tag'): void {
  editKind.value = kind
  editingId.value = null
  resetForm()
  // 新建分类时给个顺眼的默认色相，免得一堆灰扑扑的分类
  form.hue = kind === 'category' ? Math.floor(Math.random() * 360) : 200
  modalOpen.value = true
}

function openEditCategory(row: TaxonomyCategory): void {
  editKind.value = 'category'
  editingId.value = row.id
  form.name = row.name
  form.slug = row.slug
  form.description = row.description
  form.hue = row.hue
  form.is_private = Boolean(row.is_private)
  form.sort = row.sort
  modalOpen.value = true
}

function openEditTag(row: TaxonomyTag): void {
  editKind.value = 'tag'
  editingId.value = row.id
  form.name = row.name
  form.slug = row.slug
  form.description = ''
  form.is_private = Boolean(row.is_private)
  form.sort = row.sort
  modalOpen.value = true
}

async function save(): Promise<void> {
  if (form.name.trim() === '') {
    message.warning('名称不能为空')
    return
  }

  saving.value = true

  try {
    const base = {
      name: form.name.trim(),
      // 留空让后端从名字生成（中文名生成不出可读 slug 时后端会兜底）
      slug: form.slug.trim() || null,
      is_private: form.is_private,
      sort: form.sort,
    }

    if (editKind.value === 'category') {
      const draft = { ...base, description: form.description.trim(), hue: form.hue }

      if (editingId.value === null) {
        await createCategory(draft)
        message.success(`已新建分类「${draft.name}」`)
      } else {
        await updateCategory(editingId.value, draft)
        message.success(`已保存分类「${draft.name}」`)
      }
    } else if (editingId.value === null) {
      await createTag(base)
      message.success(`已新建标签「${base.name}」`)
    } else {
      await updateTag(editingId.value, base)
      message.success(`已保存标签「${base.name}」`)
    }

    modalOpen.value = false
    await load()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '保存失败')
  } finally {
    saving.value = false
  }
}

// ─────────────────────────── 删除 ───────────────────────────

async function removeCategory(row: TaxonomyCategory): Promise<void> {
  try {
    await deleteCategory(row.id)
    message.success(`已删除分类「${row.name}」`)
    await load()
  } catch (error) {
    // 被引用时后端返回 422，message 已经说清了原因（"该分类还有内容在用，请先取消引用"）
    message.error(error instanceof ApiError ? error.message : '删除失败')
  }
}

async function removeTag(row: TaxonomyTag): Promise<void> {
  try {
    await deleteTag(row.id)
    message.success(`已删除标签「${row.name}」`)
    await load()
  } catch (error) {
    message.error(error instanceof ApiError ? error.message : '删除失败')
  }
}

// ─────────────────────────── 表格 ───────────────────────────

function privacyTag(row: { is_private?: boolean }) {
  return row.is_private
    ? h(NTag, { size: 'tiny', bordered: false, type: 'warning' }, { default: () => '私有 · 官方' })
    : h('span', { class: 'muted' }, '公开')
}

const categoryColumns = computed<DataTableColumns<TaxonomyCategory>>(() => [
  {
    key: 'name',
    title: '名称',
    minWidth: 180,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('div', { class: 'title' }, [
          h('span', {
            class: 'swatch',
            style: { background: `hsl(${row.hue} 80% 62%)` },
          }),
          h('span', { class: 'strong' }, row.name),
        ]),
        h('span', { class: 'muted' }, `/articles?category=${row.slug}`),
      ]),
  },
  {
    key: 'slug',
    title: 'slug',
    width: 130,
    render: (row) => h('span', { class: 'muted mono' }, row.slug),
  },
  {
    key: 'description',
    title: '说明',
    minWidth: 160,
    render: (row) => h('span', { class: 'muted' }, row.description || '—'),
  },
  {
    key: 'hue',
    title: '色相',
    width: 70,
    render: (row) => h('span', { class: 'muted' }, String(row.hue)),
  },
  {
    key: 'is_private',
    title: '可见性',
    width: 110,
    render: (row) => privacyTag(row),
  },
  {
    key: 'sort',
    title: '排序',
    width: 66,
    render: (row) => h('span', { class: 'muted' }, String(row.sort)),
  },
  {
    key: 'actions',
    title: '操作',
    width: 140,
    fixed: 'right',
    render: (row) =>
      h('div', { class: 'actions' }, [
        canManage.value
          ? h(NButton, { size: 'tiny', quaternary: true, type: 'primary', onClick: () => openEditCategory(row) }, { default: () => '修改' })
          : null,
        canManage.value
          ? h(
              NPopconfirm,
              { onPositiveClick: () => removeCategory(row), positiveText: '确认删除', negativeText: '取消' },
              {
                trigger: () => h(NButton, { size: 'tiny', quaternary: true, type: 'error' }, { default: () => '删除' }),
                default: () => `删除「${row.name}」？还有内容在用它的话会删不掉（那是对的）。`,
              },
            )
          : null,
      ]),
  },
])

const tagColumns = computed<DataTableColumns<TaxonomyTag>>(() => [
  {
    key: 'name',
    title: '名称',
    minWidth: 200,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('div', { class: 'title' }, [h('span', { class: 'strong' }, row.name)]),
        h('span', { class: 'muted' }, `/articles?tag=${row.slug}`),
      ]),
  },
  {
    key: 'slug',
    title: 'slug',
    width: 140,
    render: (row) => h('span', { class: 'muted mono' }, row.slug),
  },
  {
    key: 'use_count',
    title: '用量',
    width: 80,
    render: (row) => h('span', { class: row.use_count > 0 ? 'strong' : 'muted' }, String(row.use_count)),
  },
  {
    key: 'is_private',
    title: '可见性',
    width: 110,
    render: (row) => privacyTag(row),
  },
  {
    key: 'sort',
    title: '排序',
    width: 66,
    render: (row) => h('span', { class: 'muted' }, String(row.sort)),
  },
  {
    key: 'actions',
    title: '操作',
    width: 140,
    fixed: 'right',
    render: (row) =>
      h('div', { class: 'actions' }, [
        canManage.value
          ? h(NButton, { size: 'tiny', quaternary: true, type: 'primary', onClick: () => openEditTag(row) }, { default: () => '修改' })
          : null,
        canManage.value
          ? h(
              NPopconfirm,
              { onPositiveClick: () => removeTag(row), positiveText: '确认删除', negativeText: '取消' },
              {
                trigger: () => h(NButton, { size: 'tiny', quaternary: true, type: 'error' }, { default: () => '删除' }),
                default: () =>
                  `删除「${row.name}」？（标签允许带引用删除，用到它的内容会少一个标签。要"留着但不让人选"，请改用私有）`,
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
  <div class="taxonomy-page">
    <header class="page-head">
      <p class="lead">
        这一份字典是<b>全局唯一</b>的：文章、博客、论坛选的分类与标签都指到这里。
        标成<b>私有</b>的项只有官方能挂 —— 会员侧既看不到也选不了（后端会拦，不是前端藏起来）。
      </p>
    </header>

    <n-tabs v-model:value="activeTab" type="line" animated>
      <n-tab-pane name="category" :tab="`分类（${categories.length}）`">
        <div class="toolbar">
          <n-button v-if="canManage" size="small" type="primary" @click="openCreate('category')">
            + 新建分类
          </n-button>
          <span class="count">共 {{ categories.length }} 个</span>
        </div>

        <n-data-table
          :columns="categoryColumns"
          :data="categories"
          :loading="loading"
          :bordered="false"
          :single-line="false"
          :row-key="(row: TaxonomyCategory) => row.id"
          size="small"
        />
      </n-tab-pane>

      <n-tab-pane name="tag" :tab="`标签（${tags.length}）`">
        <div class="toolbar">
          <n-button v-if="canManage" size="small" type="primary" @click="openCreate('tag')">
            + 新建标签
          </n-button>
          <span class="count">共 {{ tags.length }} 个（按用量排序，常用的在前）</span>
        </div>

        <n-data-table
          :columns="tagColumns"
          :data="tags"
          :loading="loading"
          :bordered="false"
          :single-line="false"
          :row-key="(row: TaxonomyTag) => row.id"
          size="small"
          :max-height="560"
          virtual-scroll
        />
      </n-tab-pane>
    </n-tabs>

    <!-- ── 新建 / 修改 ───────────────────────────────────────── -->
    <n-modal
      v-model:show="modalOpen"
      preset="card"
      :title="`${editingId === null ? '新建' : '修改'}${editKind === 'category' ? '分类' : '标签'}`"
      :style="{ width: '460px' }"
    >
      <div class="form">
        <n-form-item label="名称" :show-feedback="false">
          <n-input v-model:value="form.name" size="small" placeholder="如：使用指南 / 性能" />
        </n-form-item>

        <n-form-item label="slug" :show-feedback="false">
          <n-input v-model:value="form.slug" size="small" placeholder="留空由名称生成；出现在筛选 URL 里" />
        </n-form-item>

        <n-form-item v-if="editKind === 'category'" label="说明" :show-feedback="false">
          <n-input
            v-model:value="form.description"
            size="small"
            placeholder="一句话说明，帮编辑者选对分类"
          />
        </n-form-item>

        <n-form-item v-if="editKind === 'category'" label="色相" :show-feedback="false">
          <n-input-number v-model:value="form.hue" size="small" :min="0" :max="360" />
          <span
            class="preview"
            :style="{ background: `hsl(${form.hue} 80% 62%)` }"
            title="官网按这个色相给分类上色"
          />
        </n-form-item>

        <n-form-item label="排序" :show-feedback="false">
          <n-input-number v-model:value="form.sort" size="small" :min="0" :max="65535" />
        </n-form-item>

        <n-form-item label="私有（仅官方可用）" :show-feedback="false">
          <n-switch v-model:value="form.is_private" size="small" />
        </n-form-item>

        <p class="tip">
          私有项不会出现在官网，也不会出现在会员侧的选择器里 ——
          这条边界由后端强制执行，前端只是不给选择入口。
        </p>
      </div>

      <template #footer>
        <div class="dialog-footer">
          <n-button size="small" @click="modalOpen = false">取消</n-button>
          <n-button size="small" type="primary" :loading="saving" @click="save">保存</n-button>
        </div>
      </template>
    </n-modal>
  </div>
</template>

<style scoped>
.taxonomy-page {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.page-head {
  padding: 10px 14px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
}

.lead {
  margin: 0;
  font-size: 12px;
  line-height: 1.9;
  color: #7c849b;
}

.lead b {
  color: #a9b1c6;
  font-weight: 500;
}

.toolbar {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 10px;
}

.count {
  margin-left: auto;
  font-size: 12px;
  color: #7c849b;
}

.form {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.preview {
  display: inline-block;
  width: 16px;
  height: 16px;
  margin-left: 8px;
  border-radius: 4px;
  vertical-align: -3px;
}

.tip {
  margin: 4px 0 0;
  font-size: 11px;
  line-height: 1.8;
  color: #7c849b;
}

.dialog-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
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
  gap: 7px;
  min-width: 0;
}

:deep(.swatch) {
  display: inline-block;
  width: 10px;
  height: 10px;
  border-radius: 3px;
  flex: none;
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
</style>
