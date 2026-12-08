<script setup lang="ts">
import { useMessage } from '@/composables/useNaiveApi'
import { NaiveDataTable, NaivePagination, NaiveStatistic } from '@/components/ui/naive-adapters'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { InputGroup, InputGroupAddon } from '@/components/ui/input-group'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import NavIcon from '@/components/admin/NavIcon.vue'
import { hasPermission } from '@/api/permissions'
import {
  fetchSgspCodes,
  fetchSgspProducts,
  fetchSgspStatus,
  type SgspCodeItem,
  type SgspProduct,
  type SgspStatus,
} from '@/api/sgsp'
import { formatDateTime } from '@/utils/datetime'
import { SGSP_TIER_FILTER_OPTIONS, sgspExpireText, sgspShortCode, sgspTierText } from '@/utils/sgsp'
import { computed, h, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'

/**
 * 授权码 · 列表页。
 *
 * 只做「看/搜/筛/复制/跳转验证」；发码在独立的生成页，校验在独立的验证页。
 * 三个页面分开是为了让每件事都有稳定入口，而不是在一个页面里开两个弹窗。
 */
defineOptions({ name: 'admin-sgsp' })

const router = useRouter()
const message = useMessage()

const canIssue = computed(() => hasPermission('license.create'))
const canRead = computed(() => hasPermission('license.read'))

const items = ref<SgspCodeItem[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const loading = ref(false)
const loadError = ref('')

const keyword = ref('')
const tierFilter = ref('any')
const productFilter = ref('any')

const stats = reactive({ total: 0, today: 0, expiring7: 0 })
const status = ref<SgspStatus | null>(null)
const products = ref<SgspProduct[]>([])

const certDays = computed(() => {
  if (!status.value?.leaf_exp) return '—'
  const left = Math.ceil((status.value.leaf_exp * 1000 - Date.now()) / 86400000)
  return left > 0 ? `${left} 天` : '已过期'
})

const hasFilter = computed(
  () => keyword.value.trim() !== '' || tierFilter.value !== 'any' || productFilter.value !== 'any',
)

async function load(p = page.value) {
  if (!canRead.value) {
    loadError.value = '当前账号没有 license.read 权限'
    return
  }
  loading.value = true
  loadError.value = ''

  try {
    const result = await fetchSgspCodes({
      keyword: keyword.value.trim() || undefined,
      tier: tierFilter.value === 'any' ? undefined : Number(tierFilter.value),
      product: productFilter.value === 'any' ? undefined : Number(productFilter.value),
      page: p,
      perPage: pageSize.value,
    })
    items.value = result.data.items
    total.value = result.data.total
    page.value = result.data.page
    stats.total = result.meta.total
    stats.today = result.meta.today
    stats.expiring7 = result.meta.expiring7
  } catch (e) {
    items.value = []
    total.value = 0
    loadError.value = e instanceof Error ? e.message : '加载失败'
  } finally {
    loading.value = false
  }
}

async function loadSide() {
  if (!canRead.value) return
  try {
    status.value = await fetchSgspStatus()
  } catch {
    status.value = null
  }
  try {
    products.value = (await fetchSgspProducts()).items
  } catch {
    products.value = []
  }
}

function search() {
  page.value = 1
  void load(1)
}

function resetFilters() {
  keyword.value = ''
  tierFilter.value = 'any'
  productFilter.value = 'any'
  search()
}

function onPageChange(p: number) {
  page.value = p
  void load(p)
}

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    message.success('已复制')
  } catch {
    message.error('复制失败，请手动选中')
  }
}

function productText(row: SgspCodeItem): string {
  if (!row.product) return '不限'
  return row.product_name || `#${row.product}`
}

/** 跳到验证页，顺手带上运行环境，省得再抄一遍 */
function goVerify(row: SgspCodeItem) {
  void router.push({
    name: 'admin-sgsp-verify',
    query: {
      code: row.code,
      login: row.login ? String(row.login) : undefined,
      product: row.product ? String(row.product) : undefined,
      tier: row.tier ? String(row.tier) : undefined,
    },
  })
}

function goIssue() {
  void router.push({ name: 'admin-sgsp-issue' })
}

const columns: any[] = [
  {
    title: '授权码',
    key: 'code',
    width: 220,
    render: (row: SgspCodeItem) =>
      h('span', { class: 'code-cell', title: row.code }, sgspShortCode(row.code)),
  },
  {
    title: '账户',
    key: 'login',
    width: 110,
    render: (row: SgspCodeItem) => (row.login ? String(row.login) : '不限'),
  },
  {
    title: '经纪商',
    key: 'broker',
    width: 120,
    render: (row: SgspCodeItem) => row.broker || '不限',
  },
  {
    title: '档位',
    key: 'tier',
    width: 120,
    render: (row: SgspCodeItem) => h(Badge, { variant: 'outline' }, () => sgspTierText(row.tier)),
  },
  {
    title: '项目',
    key: 'product',
    width: 150,
    render: (row: SgspCodeItem) => productText(row),
  },
  {
    title: '到期',
    key: 'expire_at',
    width: 110,
    render: (row: SgspCodeItem) => sgspExpireText(row.expire_at),
  },
  {
    title: '签发时间',
    key: 'created_at',
    width: 160,
    render: (row: SgspCodeItem) => (row.created_at ? formatDateTime(row.created_at) : '—'),
  },
  {
    title: '操作',
    key: 'actions',
    width: 140,
    render: (row: SgspCodeItem) =>
      h('div', { class: 'row-actions' }, [
        h(Button, { variant: 'ghost', size: 'sm', onClick: () => void copy(row.code) }, () => '复制'),
        h(Button, { variant: 'ghost', size: 'sm', onClick: () => goVerify(row) }, () => '验证'),
      ]),
  },
]

onMounted(() => {
  void load(1)
  void loadSide()
})
</script>

<template>
  <section class="module">
    <header class="mod-head">
      <div class="head-row">
        <div>
          <h1 class="mod-title">授权码列表</h1>
          <p class="mod-sub">全部签发记录。发码与校验在左侧「生成授权码」「验证授权码」两页。</p>
        </div>
        <Button v-if="canIssue" variant="default" @click="goIssue">+ 生成授权码</Button>
      </div>
    </header>

    <div class="stats">
      <div class="stat-card">
        <NaiveStatistic label="已签发" :value="stats.total" />
        <p class="stat-hint">全部历史记录</p>
      </div>
      <div class="stat-card">
        <NaiveStatistic label="今日签发" :value="stats.today" />
        <p class="stat-hint">按自然日</p>
      </div>
      <div class="stat-card">
        <NaiveStatistic label="7 天内到期" :value="stats.expiring7" />
        <p class="stat-hint">建议提前续期</p>
      </div>
      <div class="stat-card">
        <NaiveStatistic label="短钥证书" :value="certDays" />
        <p class="stat-hint">剩余有效期</p>
      </div>
    </div>

    <div class="toolbar">
      <InputGroup>
        <InputGroupAddon align="inline-start">
          <NavIcon name="search" />
        </InputGroupAddon>
        <Input
          v-model="keyword"
          class="search"
          placeholder="搜授权码 / 账户 / 经纪商 / 备注"
          @keyup.enter="search"
        />
      </InputGroup>

      <Select v-model="tierFilter" @update:model-value="search">
        <SelectTrigger size="default" class="filter w-full">
          <SelectValue placeholder="全部档位" />
        </SelectTrigger>
        <SelectContent>
          <SelectItem v-for="o in SGSP_TIER_FILTER_OPTIONS" :key="o.value" :value="o.value">
            {{ o.label }}
          </SelectItem>
        </SelectContent>
      </Select>

      <Select v-model="productFilter" @update:model-value="search">
        <SelectTrigger size="default" class="filter filter--wide w-full">
          <SelectValue placeholder="全部项目" />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value="any">全部项目</SelectItem>
          <SelectItem value="0">不限（0）</SelectItem>
          <SelectItem v-for="p in products" :key="p.id" :value="String(p.id)">
            {{ p.name }}
          </SelectItem>
        </SelectContent>
      </Select>

      <Button variant="ghost" @click="search">查询</Button>
      <Button v-if="hasFilter" variant="ghost" @click="resetFilters">重置</Button>

      <span class="count">共 {{ total }} 条</span>
    </div>

    <p v-if="loadError" class="load-error">{{ loadError }}</p>

    <NaiveDataTable
      class="table"
      :columns="columns"
      :data="items"
      :loading="loading"
      :bordered="false"
      :single-line="false"
      :row-key="(row: SgspCodeItem) => row.id"
      :pagination="false"
      size="small"
    />

    <div class="pager">
      <NaivePagination
        :page="page"
        :page-size="pageSize"
        :item-count="total"
        size="small"
        :page-slot="6"
        @update:page="onPageChange"
      />
    </div>
  </section>
</template>

<style scoped>
.module {
  max-width: 1180px;
}

.mod-head {
  margin-bottom: 4px;
}

.head-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
}

.mod-title {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: #f2f5ff;
}

.mod-sub {
  margin: 8px 0 0;
  font-size: 12.5px;
  color: #7c849b;
}

.stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
  margin: 20px 0 18px;
}

.stat-card {
  padding: 16px 18px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.012));
}

.stat-hint {
  margin: 6px 0 0;
  font-size: 11.5px;
  color: rgba(124, 132, 155, 0.9);
}

.toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-bottom: 14px;
}

.search {
  max-width: 300px;
}

.filter {
  width: 132px;
}

.filter--wide {
  width: 170px;
}

.count {
  margin-left: auto;
  white-space: nowrap;
  font-size: 12px;
  color: #7c849b;
}

.load-error {
  margin: 0 0 12px;
  padding: 10px 14px;
  border: 1px solid rgba(239, 68, 68, 0.35);
  border-radius: 10px;
  background: rgba(239, 68, 68, 0.08);
  font-size: 12.5px;
  color: #fca5a5;
}

.table {
  border: 1px solid rgba(255, 255, 255, 0.06);
  border-radius: 14px;
  overflow: hidden;
}

.table :deep(.row-actions) {
  display: flex;
  justify-content: flex-end;
  gap: 2px;
}

.table :deep(.code-cell) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11.5px;
  color: #a9b1c6;
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}

@media (max-width: 1080px) {
  .stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 720px) {
  .search {
    max-width: none;
    flex: 1 1 100%;
  }

  .count {
    margin-left: 0;
  }
}
</style>
