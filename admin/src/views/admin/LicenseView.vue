<script setup lang="ts">
import { useMessage } from '@/composables/useNaiveApi'
import { NaiveDataTable, NaivePagination, NaiveStatistic } from '@/components/ui/naive-adapters'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { InputGroup, InputGroupAddon } from '@/components/ui/input-group'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import NavIcon from '@/components/admin/NavIcon.vue'
import { hasPermission } from '@/api/permissions'
import {
  createSgspToken,
  fetchSgspCodes,
  fetchSgspStatus,
  issueSgspLicense,
  verifySgspLicense,
  type SgspCodeItem,
  type SgspIssueResult,
  type SgspStatus,
  type SgspVerifyResult,
} from '@/api/sgsp'
import { formatDateTime } from '@/utils/datetime'
import { computed, h, onMounted, reactive, ref } from 'vue'

/**
 * 授权码（SGSP 长短钥体系）。
 *
 * 与「产品资格」「NMNX 授权」是三套独立系统：
 *   · 产品资格：用户维度的权益；
 *   · NMNX 授权：查库 + 机器绑定；
 *   · SGSP：Ed25519 离线验签 + 5 秒短口令。
 *
 * 本页只做四件事：发码、看历史、只读校验、看短钥服务状态。
 * 5 秒口令的**下发**由客户端/管理软件走 client.sign 通道，后台只提供测试生成。
 */
defineOptions({ name: 'admin-sgsp' })

const message = useMessage()

const canIssue = computed(() => hasPermission('license.create'))
const canRead = computed(() => hasPermission('license.read'))

// ── 列表 ────────────────────────────────────────────────────────────

const items = ref<SgspCodeItem[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const loading = ref(false)
const loadError = ref('')

const keyword = ref('')
const tierFilter = ref('any')

const stats = reactive({ total: 0, today: 0, expiring7: 0 })
const status = ref<SgspStatus | null>(null)

const certDays = computed(() => {
  if (!status.value?.leaf_exp) return '—'
  const left = Math.ceil((status.value.leaf_exp * 1000 - Date.now()) / 86400000)
  return left > 0 ? `${left} 天` : '已过期'
})

const tierOptions = [
  { value: 'any', label: '全部档位' },
  { value: '0', label: '不限' },
  { value: '1', label: 'Lv-1' },
  { value: '2', label: 'Lv-2' },
  { value: '4', label: 'Lv-3' },
  { value: '8', label: 'Lv-4' },
  { value: '16', label: 'Lv-5' },
  { value: '32', label: '公测' },
]

const TIER_NAMES: Array<[number, string]> = [
  [1, 'Lv-1'],
  [2, 'Lv-2'],
  [4, 'Lv-3'],
  [8, 'Lv-4'],
  [16, 'Lv-5'],
  [32, '公测'],
]

function tierText(tier: number): string {
  if (!tier) return '不限'
  const names = TIER_NAMES.filter(([bit]) => (tier & bit) !== 0).map(([, name]) => name)
  return names.length ? names.join(' · ') : `未知(0x${tier.toString(16)})`
}

function expireText(sec: number): string {
  if (!sec) return '永久'
  return new Date(sec * 1000).toLocaleDateString('zh-CN')
}

function shortCode(code: string): string {
  return code.length > 22 ? `${code.slice(0, 22)}…` : code
}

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

async function loadStatus() {
  if (!canRead.value) return
  try {
    status.value = await fetchSgspStatus()
  } catch {
    status.value = null
  }
}

function search() {
  page.value = 1
  void load(1)
}

function resetFilters() {
  keyword.value = ''
  tierFilter.value = 'any'
  search()
}

function onPageChange(p: number) {
  page.value = p
  void load(p)
}

const hasFilter = computed(() => keyword.value.trim() !== '' || tierFilter.value !== 'any')

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    message.success('已复制')
  } catch {
    message.error('复制失败，请手动选中')
  }
}

async function copyMany(texts: string[]) {
  if (!texts.length) return
  await copy(texts.join('\n'))
}

// ── 发码 ────────────────────────────────────────────────────────────

const issueOpen = ref(false)
const issuing = ref(false)
const issued = ref<SgspIssueResult[]>([])

const issueForm = reactive({
  login: '',
  broker: '',
  days: '30',
  never: false,
  tier: 'none',
  product: '1',
  count: '1',
  note: '',
})

function num(v: string): number | undefined {
  const n = Number(v)
  return v.trim() !== '' && Number.isFinite(n) ? n : undefined
}

function openIssue() {
  issued.value = []
  issueOpen.value = true
}

async function submitIssue() {
  issuing.value = true

  try {
    const result = await issueSgspLicense({
      login: num(issueForm.login),
      broker: issueForm.broker.trim() || undefined,
      days: issueForm.never ? undefined : num(issueForm.days),
      never: issueForm.never,
      tier: issueForm.tier === 'none' ? undefined : issueForm.tier,
      product: num(issueForm.product),
      count: num(issueForm.count),
      note: issueForm.note.trim() || undefined,
    })
    issued.value = result.items
    message.success(`已签发 ${result.count} 枚`)
    await load(1)
  } catch (e) {
    issued.value = []
    message.error(e instanceof Error ? e.message : '签发失败')
  } finally {
    issuing.value = false
  }
}

// ── 校验 ────────────────────────────────────────────────────────────

const verifyOpen = ref(false)
const verifying = ref(false)
const makingToken = ref(false)
const verifyResult = ref<SgspVerifyResult | null>(null)

const verifyForm = reactive({
  code: '',
  token: '',
  login: '',
  company: '',
  product: '',
  tier: '',
})

function openVerify(row?: SgspCodeItem) {
  verifyResult.value = null
  if (row) {
    verifyForm.code = row.code
    verifyForm.login = row.login ? String(row.login) : ''
    verifyForm.product = row.product ? String(row.product) : ''
    verifyForm.tier = row.tier ? String(row.tier) : ''
    verifyForm.token = ''
  }
  verifyOpen.value = true
}

async function makeToken() {
  if (!verifyForm.code.trim()) {
    message.warning('先填授权码')
    return
  }
  makingToken.value = true

  try {
    const r = await createSgspToken(verifyForm.code.trim())
    verifyForm.token = r.token
    message.success(`测试口令已生成，${r.ttl} 秒有效`)
  } catch (e) {
    message.error(e instanceof Error ? e.message : '生成失败')
  } finally {
    makingToken.value = false
  }
}

async function submitVerify() {
  verifying.value = true

  try {
    verifyResult.value = await verifySgspLicense({
      code: verifyForm.code.trim(),
      token: verifyForm.token.trim() || undefined,
      login: num(verifyForm.login),
      company: verifyForm.company.trim() || undefined,
      product: num(verifyForm.product),
      tier: num(verifyForm.tier),
    })
  } catch (e) {
    verifyResult.value = null
    message.error(e instanceof Error ? e.message : '校验失败')
  } finally {
    verifying.value = false
  }
}

// ── 表格列 ──────────────────────────────────────────────────────────

const columns: any[] = [
  {
    title: '授权码',
    key: 'code',
    width: 220,
    render: (row: SgspCodeItem) =>
      h('span', { class: 'code-cell', title: row.code }, shortCode(row.code)),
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
    render: (row: SgspCodeItem) => h(Badge, { variant: 'outline' }, () => tierText(row.tier)),
  },
  {
    title: '产品',
    key: 'product',
    width: 80,
    render: (row: SgspCodeItem) => (row.product ? String(row.product) : '不限'),
  },
  {
    title: '到期',
    key: 'expire_at',
    width: 120,
    render: (row: SgspCodeItem) => expireText(row.expire_at),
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
    width: 150,
    render: (row: SgspCodeItem) =>
      h('div', { class: 'row-actions' }, [
        h(Button, { variant: 'ghost', size: 'sm', onClick: () => void copy(row.code) }, () => '复制'),
        h(Button, { variant: 'ghost', size: 'sm', onClick: () => openVerify(row) }, () => '校验'),
      ]),
  },
]

onMounted(() => {
  void load(1)
  void loadStatus()
})
</script>

<template>
  <section class="module">
    <header class="mod-head">
      <h1 class="mod-title">授权码</h1>
      <p class="mod-sub">SGSP 长短钥体系：初始码由签发机长钥签名，5 秒口令由服务器短钥签发</p>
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
          <SelectItem v-for="opt in tierOptions" :key="opt.value" :value="opt.value">
            {{ opt.label }}
          </SelectItem>
        </SelectContent>
      </Select>

      <Button variant="ghost" @click="search">查询</Button>
      <Button v-if="hasFilter" variant="ghost" @click="resetFilters">重置</Button>

      <Button v-if="canIssue" variant="default" @click="openIssue">+ 签发授权码</Button>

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

    <!-- ── 发码 ───────────────────────────────────────────────────── -->
    <Dialog v-model:open="issueOpen">
      <DialogContent class="max-w-[620px]">
        <DialogHeader>
          <DialogTitle>签发授权码</DialogTitle>
          <DialogDescription>
            留空表示“不限”。经纪商按公司名前缀匹配，最长 12 字节。可一次签发多枚。
          </DialogDescription>
        </DialogHeader>

        <div class="form-grid">
          <div class="field">
            <label>授权账户</label>
            <Input v-model="issueForm.login" inputmode="numeric" placeholder="留空 = 不限" />
          </div>
          <div class="field">
            <label>经纪商前缀</label>
            <Input v-model="issueForm.broker" maxlength="12" placeholder="如 ICMarkets" />
          </div>
          <div class="field">
            <label>有效天数</label>
            <Input v-model="issueForm.days" inputmode="numeric" :disabled="issueForm.never" />
          </div>
          <div class="field">
            <label>档位</label>
            <Select v-model="issueForm.tier">
              <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="none">不限</SelectItem>
                <SelectItem value="lv1">Lv-1</SelectItem>
                <SelectItem value="lv2">Lv-2</SelectItem>
                <SelectItem value="lv3">Lv-3</SelectItem>
                <SelectItem value="lv4">Lv-4</SelectItem>
                <SelectItem value="lv5">Lv-5</SelectItem>
                <SelectItem value="beta">公测</SelectItem>
                <SelectItem value="all">全部</SelectItem>
              </SelectContent>
            </Select>
          </div>
          <div class="field">
            <label>产品编号</label>
            <Input v-model="issueForm.product" inputmode="numeric" placeholder="0 = 不限" />
          </div>
          <div class="field">
            <label>数量</label>
            <Input v-model="issueForm.count" inputmode="numeric" placeholder="1 ~ 50" />
          </div>
          <div class="field">
            <label>备注</label>
            <Input v-model="issueForm.note" maxlength="255" placeholder="客户 / 订单号（可选）" />
          </div>
          <label class="check">
            <input v-model="issueForm.never" type="checkbox">
            永久授权
          </label>
        </div>

        <div v-if="issued.length" class="result-box">
          <div class="result-head">
            <span>本次签发 {{ issued.length }} 枚</span>
            <Button variant="secondary" size="sm" @click="copyMany(issued.map((x) => x.code))">
              复制全部
            </Button>
          </div>
          <div class="result-list">
            <div v-for="item in issued" :key="item.code" class="result-row">
              <code :title="item.code">{{ shortCode(item.code) }}</code>
              <Button variant="ghost" size="sm" @click="copy(item.code)">复制</Button>
            </div>
          </div>
        </div>

        <DialogFooter>
          <Button variant="ghost" @click="issueOpen = false">关闭</Button>
          <Button :disabled="issuing" @click="submitIssue">
            {{ issuing ? '签发中…' : '签发' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>

    <!-- ── 校验 ───────────────────────────────────────────────────── -->
    <Dialog v-model:open="verifyOpen">
      <DialogContent class="max-w-[640px]">
        <DialogHeader>
          <DialogTitle>校验授权码</DialogTitle>
          <DialogDescription>
            只读核对，不消耗、不写库。带口令时按心跳口令校验，否则按初始码校验。
          </DialogDescription>
        </DialogHeader>

        <div class="field">
          <label>授权码</label>
          <Textarea v-model="verifyForm.code" class="code-area" placeholder="粘贴 128 字符初始码" />
        </div>

        <div class="field">
          <div class="field-head">
            <label>心跳口令（可选）</label>
            <Button variant="ghost" size="sm" :disabled="makingToken" @click="makeToken">
              {{ makingToken ? '生成中…' : '生成测试口令' }}
            </Button>
          </div>
          <Textarea v-model="verifyForm.token" class="code-area" placeholder="留空则只校验初始码" />
        </div>

        <div class="form-grid">
          <div class="field">
            <label>账户</label>
            <Input v-model="verifyForm.login" inputmode="numeric" placeholder="用于比对" />
          </div>
          <div class="field">
            <label>经纪商公司名</label>
            <Input v-model="verifyForm.company" placeholder="如 ICMarketsSC Ltd" />
          </div>
          <div class="field">
            <label>产品编号</label>
            <Input v-model="verifyForm.product" inputmode="numeric" placeholder="用于比对" />
          </div>
          <div class="field">
            <label>档位位掩码</label>
            <Input v-model="verifyForm.tier" inputmode="numeric" placeholder="如 2 = Lv-2" />
          </div>
        </div>

        <div v-if="verifyResult" class="verify-result">
          <div class="verify-head">
            <Badge :variant="verifyResult.ok ? 'default' : 'destructive'">
              {{ verifyResult.ok ? '通过' : '未通过' }}
            </Badge>
            <span>{{ verifyResult.reason }}</span>
          </div>
          <p class="verify-meta">
            账户 {{ verifyResult.license.login || '不限' }} ·
            经纪商 {{ verifyResult.license.broker || '不限' }} ·
            档位 {{ verifyResult.license.tier_text }} ·
            剩余 {{ verifyResult.days_left }} 天
          </p>
        </div>

        <DialogFooter>
          <Button variant="ghost" @click="verifyOpen = false">关闭</Button>
          <Button :disabled="verifying || !verifyForm.code.trim()" @click="submitVerify">
            {{ verifying ? '校验中…' : '校验' }}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </section>
</template>

<style scoped>
.module {
  max-width: 1180px;
}

.mod-head {
  margin-bottom: 4px;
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

/* ── 指标卡 ───────────────────────────────────────────────────────── */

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

/* ── 工具栏 ───────────────────────────────────────────────────────── */

.toolbar {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 14px;
}

.search {
  max-width: 320px;
}

.filter {
  width: 142px;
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

/* ── 表格 ─────────────────────────────────────────────────────────── */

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

/* ── 弹窗表单 ─────────────────────────────────────────────────────── */

.form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.field label {
  font-size: 12.5px;
  color: #a9b1c6;
}

.field-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.check {
  display: flex;
  align-items: center;
  gap: 8px;
  padding-top: 22px;
  font-size: 12.5px;
  color: #a9b1c6;
}

.code-area {
  height: 84px;
  resize: none;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11.5px;
  line-height: 1.6;
}

.result-box {
  margin-top: 14px;
  border: 1px solid rgba(110, 231, 255, 0.22);
  border-radius: 12px;
  background: rgba(110, 231, 255, 0.05);
  overflow: hidden;
}

.result-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 12.5px;
}

.result-list {
  max-height: 220px;
  overflow: auto;
}

.result-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 6px 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.04);
}

.result-row:last-child {
  border-bottom: none;
}

.result-row code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11.5px;
  color: #d5dbea;
}

.verify-result {
  margin-top: 14px;
  padding: 12px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
}

.verify-head {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
}

.verify-meta {
  margin: 8px 0 0;
  font-size: 12px;
  color: #7c849b;
}

@media (max-width: 1080px) {
  .stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 720px) {
  .toolbar {
    flex-wrap: wrap;
  }

  .search {
    max-width: none;
    flex: 1;
    min-width: 200px;
  }

  .form-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
