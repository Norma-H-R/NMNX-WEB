<script setup lang="ts">
import { useMessage } from '@/composables/useNaiveApi'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { hasPermission } from '@/api/permissions'
import {
  fetchSgspProducts,
  issueSgspLicense,
  type SgspIssueResult,
  type SgspProduct,
} from '@/api/sgsp'
import { SGSP_TIER_OPTIONS, sgspExpireText, sgspShortCode } from '@/utils/sgsp'
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'

/**
 * 授权码 · 生成页。
 *
 * 独立成页而不是弹窗：发码要选项目、档位、到期方式、数量，是个"坐下来填"的动作；
 * 发完还要把码复制/分发。弹窗装不下这些，也会让人误以为它是列表的一个附属动作。
 *
 * 产品编号约定 = `products` 表的 id（EA 的 SetProduct 与之保持一致）。
 */
defineOptions({ name: 'admin-sgsp-issue' })

const router = useRouter()
const message = useMessage()

const canIssue = computed(() => hasPermission('license.create'))

const products = ref<SgspProduct[]>([])
const loadingProducts = ref(false)

const expiryMode = ref<'days' | 'date' | 'never'>('days')
const issuing = ref(false)
const issued = ref<SgspIssueResult[]>([])

const form = reactive({
  login: '',
  broker: '',
  days: '30',
  expire: '',
  tier: 'none',
  product: '0',
  count: '1',
  note: '',
})

function num(v: string): number | undefined {
  const n = Number(v)
  return v.trim() !== '' && Number.isFinite(n) ? n : undefined
}

const productName = computed(() => {
  const id = Number(form.product)
  if (!id) return '不限'
  return products.value.find((p) => p.id === id)?.name ?? `#${id}`
})

const tierName = computed(() => {
  if (form.tier === 'none') return '不限'
  const option = SGSP_TIER_OPTIONS.find((o) => o.value === form.tier)
  return option?.label ?? form.tier
})

const expiryName = computed(() => {
  if (expiryMode.value === 'never') return '永久'
  if (expiryMode.value === 'days') return form.days ? `${form.days} 天` : '未填'
  return form.expire || '未填'
})

const summary = computed(() => [
  ['项目', productName.value],
  ['档位', tierName.value],
  ['账户', form.login || '不限'],
  ['经纪商', form.broker || '不限'],
  ['到期', expiryName.value],
  ['数量', form.count || '1'],
])

const firstLicense = computed(() => issued.value[0]?.license ?? null)

async function loadProducts() {
  loadingProducts.value = true
  try {
    products.value = (await fetchSgspProducts()).items
  } catch {
    products.value = []
  } finally {
    loadingProducts.value = false
  }
}

function resetForm() {
  form.login = ''
  form.broker = ''
  form.days = '30'
  form.expire = ''
  form.tier = 'none'
  form.product = '0'
  form.count = '1'
  form.note = ''
  expiryMode.value = 'days'
  issued.value = []
}

async function submit() {
  if (!canIssue.value) {
    message.error('当前账号没有 license.create 权限')
    return
  }
  if (expiryMode.value === 'days' && !num(form.days)) {
    message.warning('填有效天数，或改成“指定到期 / 永久”')
    return
  }
  if (expiryMode.value === 'date' && !form.expire.trim()) {
    message.warning('填指定到期时间（UTC）')
    return
  }

  issuing.value = true

  try {
    const result = await issueSgspLicense({
      login: num(form.login),
      broker: form.broker.trim() || undefined,
      days: expiryMode.value === 'days' ? num(form.days) : undefined,
      expire: expiryMode.value === 'date' ? form.expire.trim() : undefined,
      never: expiryMode.value === 'never',
      tier: form.tier === 'none' ? undefined : form.tier,
      product: num(form.product),
      count: num(form.count),
      note: form.note.trim() || undefined,
    })
    issued.value = result.items
    message.success(`已签发 ${result.count} 枚`)
  } catch (e) {
    issued.value = []
    message.error(e instanceof Error ? e.message : '签发失败')
  } finally {
    issuing.value = false
  }
}

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    message.success('已复制')
  } catch {
    message.error('复制失败，请手动选中')
  }
}

async function copyAll() {
  if (!issued.value.length) return
  await copy(issued.value.map((x) => x.code).join('\n'))
}

function goList() {
  void router.push({ name: 'admin-sgsp' })
}

onMounted(() => {
  void loadProducts()
})
</script>

<template>
  <section class="module">
    <header class="mod-head">
      <div class="head-row">
        <div>
          <h1 class="mod-title">生成授权码</h1>
          <p class="mod-sub">长钥在签发机上签名，服务器只负责转发与记录。一次最多签发 50 枚。</p>
        </div>
        <Button variant="ghost" @click="goList">← 返回列表</Button>
      </div>
    </header>

    <p v-if="!canIssue" class="load-error">当前账号没有 license.create 权限，无法发码。</p>

    <div class="layout">
      <div class="panel">
        <div class="panel-head">
          <h2 class="panel-title">签发参数</h2>
          <p class="panel-desc">留空的项表示“不限”。经纪商按公司名前缀匹配，最长 12 字节。</p>
        </div>

        <div class="panel-body form-grid">
          <div class="field">
            <label>项目</label>
            <Select v-model="form.product" :disabled="loadingProducts">
              <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="0">不限（0）</SelectItem>
                <SelectItem v-for="p in products" :key="p.id" :value="String(p.id)">
                  {{ p.name }}（{{ p.id }}）
                </SelectItem>
              </SelectContent>
            </Select>
          </div>

          <div class="field">
            <label>档位</label>
            <Select v-model="form.tier">
              <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem v-for="o in SGSP_TIER_OPTIONS" :key="o.value" :value="o.value">
                  {{ o.label }}
                </SelectItem>
              </SelectContent>
            </Select>
          </div>

          <div class="field">
            <label>授权账户</label>
            <Input v-model="form.login" inputmode="numeric" placeholder="留空 = 不限" />
          </div>

          <div class="field">
            <label>经纪商前缀</label>
            <Input v-model="form.broker" maxlength="12" placeholder="如 ICMarkets" />
          </div>

          <div class="field">
            <label>到期方式</label>
            <Select v-model="expiryMode">
              <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="days">从今天起 N 天</SelectItem>
                <SelectItem value="date">指定到期时间（UTC）</SelectItem>
                <SelectItem value="never">永久</SelectItem>
              </SelectContent>
            </Select>
          </div>

          <div v-if="expiryMode === 'days'" class="field">
            <label>有效天数</label>
            <Input v-model="form.days" inputmode="numeric" placeholder="如 30" />
          </div>

          <div v-else-if="expiryMode === 'date'" class="field">
            <label>到期时间（UTC）</label>
            <Input v-model="form.expire" placeholder="2027-12-31 23:59:59" />
          </div>

          <div v-else class="field">
            <label>到期</label>
            <div class="static-value">永久有效</div>
          </div>

          <div class="field">
            <label>数量</label>
            <Input v-model="form.count" inputmode="numeric" placeholder="1 ~ 50" />
          </div>

          <div class="field field--wide">
            <label>备注</label>
            <Input v-model="form.note" maxlength="255" placeholder="客户 / 订单号（可选，只进后台记录）" />
          </div>
        </div>

        <div class="panel-foot">
          <Button variant="ghost" @click="resetForm">重置</Button>
          <Button :disabled="issuing || !canIssue" @click="submit">
            {{ issuing ? '签发中…' : '签发' }}
          </Button>
        </div>
      </div>

      <div class="side">
        <div class="panel">
          <div class="panel-head">
            <h2 class="panel-title">本次摘要</h2>
            <p class="panel-desc">签发前核对一遍。</p>
          </div>
          <dl class="summary">
            <div v-for="[k, v] in summary" :key="k" class="summary-row">
              <dt>{{ k }}</dt>
              <dd>{{ v }}</dd>
            </div>
          </dl>
        </div>

        <div v-if="issued.length" class="panel result-panel">
          <div class="panel-head">
            <h2 class="panel-title">本次签发 {{ issued.length }} 枚</h2>
            <Button variant="secondary" size="sm" @click="copyAll">复制全部</Button>
          </div>
          <div class="result-list">
            <div v-for="(item, i) in issued" :key="item.code" class="result-row">
              <span class="result-index">{{ i + 1 }}</span>
              <code :title="item.code">{{ sgspShortCode(item.code) }}</code>
              <Button variant="ghost" size="sm" @click="copy(item.code)">复制</Button>
            </div>
          </div>
          <div class="panel-foot">
            <Button variant="ghost" @click="goList">去列表</Button>
            <Button variant="secondary" @click="resetForm">继续签发</Button>
          </div>
        </div>
      </div>
    </div>

    <div v-if="firstLicense" class="result-hint">
      <Badge variant="outline">已记录</Badge>
      <span>账户 {{ firstLicense.login || '不限' }} · 档位 {{ firstLicense.tier_text }} ·
        到期 {{ sgspExpireText(firstLicense.expire_at) }}</span>
    </div>
  </section>
</template>

<style scoped>
.module {
  max-width: 1180px;
}

.mod-head {
  margin-bottom: 14px;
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

.load-error {
  margin: 0 0 12px;
  padding: 10px 14px;
  border: 1px solid rgba(239, 68, 68, 0.35);
  border-radius: 10px;
  background: rgba(239, 68, 68, 0.08);
  font-size: 12.5px;
  color: #fca5a5;
}

.layout {
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(0, 0.65fr);
  gap: 16px;
  align-items: start;
}

.side {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.panel {
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.012));
  overflow: hidden;
}

.panel-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding: 16px 18px 0;
}

.panel-title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: #e9ecf5;
}

.panel-desc {
  margin: 6px 0 0;
  font-size: 11.5px;
  color: #7c849b;
}

.panel-body {
  padding: 16px 18px;
}

.form-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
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

.field--wide {
  grid-column: 1 / -1;
}

.static-value {
  height: 36px;
  display: flex;
  align-items: center;
  padding: 0 12px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 8px;
  font-size: 12.5px;
  color: #a9b1c6;
}

.panel-foot {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding: 0 18px 16px;
}

.summary {
  margin: 0;
  padding: 14px 18px 18px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.summary-row {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
  font-size: 12.5px;
}

.summary-row dt {
  color: #7c849b;
}

.summary-row dd {
  margin: 0;
  color: #d5dbea;
}

.result-panel {
  border-color: rgba(110, 231, 255, 0.22);
  background: rgba(110, 231, 255, 0.04);
}

.result-list {
  max-height: 260px;
  overflow: auto;
  padding: 8px 18px 0;
}

.result-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.04);
}

.result-row:last-child {
  border-bottom: none;
}

.result-index {
  width: 18px;
  flex: none;
  font-size: 11px;
  color: #7c849b;
  text-align: right;
}

.result-row code {
  flex: 1;
  min-width: 0;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11.5px;
  color: #d5dbea;
}

.result-hint {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 14px;
  font-size: 12px;
  color: #7c849b;
}

@media (max-width: 1024px) {
  .layout {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 640px) {
  .form-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
