<script setup lang="ts">
import { useMessage } from '@/composables/useNaiveApi'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { hasPermission } from '@/api/permissions'
import {
  createSgspToken,
  fetchSgspProducts,
  verifySgspLicense,
  type SgspProduct,
  type SgspVerifyResult,
} from '@/api/sgsp'
import { sgspExpireText, sgspTierText } from '@/utils/sgsp'
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

/**
 * 授权码 · 验证页。
 *
 * 只读核对：不消耗码、不写库。列表页的「验证」会带着码/账户/项目/档位跳过来。
 *
 * ⚠️ 账户 / 项目 / 档位不是“筛选”，而是**模拟 EA 的运行环境**：
 *   Rust 的 judge 会拿这些值与码里的字段比对，不一致就返回对应原因。
 *   所以这里填的值要和 EA 的 SetProduct / SetTier、ACCOUNT_LOGIN / ACCOUNT_COMPANY 对齐。
 */
defineOptions({ name: 'admin-sgsp-verify' })

const route = useRoute()
const router = useRouter()
const message = useMessage()

const canRead = computed(() => hasPermission('license.read'))

const products = ref<SgspProduct[]>([])
const verifying = ref(false)
const makingToken = ref(false)
const result = ref<SgspVerifyResult | null>(null)

const form = reactive({
  code: '',
  token: '',
  login: '',
  company: '',
  product: 'any',
  tier: '63',
})

const tierOptions = [
  { value: '63', label: '全部档位（63）' },
  { value: '1', label: 'Lv-1（1）' },
  { value: '2', label: 'Lv-2（2）' },
  { value: '4', label: 'Lv-3（4）' },
  { value: '8', label: 'Lv-4（8）' },
  { value: '16', label: 'Lv-5（16）' },
  { value: '32', label: '公测（32）' },
]

function num(v: string): number | undefined {
  const n = Number(v)
  return v.trim() !== '' && Number.isFinite(n) ? n : undefined
}

const productName = computed(() => {
  if (form.product === 'any') return '不比对'
  const id = Number(form.product)
  if (!id) return '不限（0）'
  return products.value.find((p) => p.id === id)?.name ?? `#${id}`
})

function productTextOf(id: number): string {
  if (!id) return '不限'
  return products.value.find((p) => p.id === id)?.name ?? `#${id}`
}

async function loadProducts() {
  try {
    products.value = (await fetchSgspProducts()).items
  } catch {
    products.value = []
  }
}

async function makeToken() {
  if (!form.code.trim()) {
    message.warning('先填授权码')
    return
  }
  makingToken.value = true

  try {
    const r = await createSgspToken(form.code.trim())
    form.token = r.token
    message.success(`测试口令已生成，${r.ttl} 秒有效`)
  } catch (e) {
    message.error(e instanceof Error ? e.message : '生成失败')
  } finally {
    makingToken.value = false
  }
}

async function submit() {
  if (!canRead.value) {
    message.error('当前账号没有 license.read 权限')
    return
  }
  if (!form.code.trim()) {
    message.warning('请填授权码')
    return
  }

  verifying.value = true

  try {
    result.value = await verifySgspLicense({
      code: form.code.trim(),
      token: form.token.trim() || undefined,
      login: num(form.login),
      company: form.company.trim() || undefined,
      product: form.product === 'any' ? undefined : num(form.product),
      tier: num(form.tier),
    })
  } catch (e) {
    result.value = null
    message.error(e instanceof Error ? e.message : '校验失败')
  } finally {
    verifying.value = false
  }
}

function resetForm() {
  form.code = ''
  form.token = ''
  form.login = ''
  form.company = ''
  form.product = 'any'
  form.tier = '63'
  result.value = null
}

function goList() {
  void router.push({ name: 'admin-sgsp' })
}

onMounted(() => {
  const q = route.query
  if (typeof q.code === 'string') form.code = q.code
  if (typeof q.login === 'string') form.login = q.login
  if (typeof q.product === 'string') form.product = q.product
  if (typeof q.tier === 'string') form.tier = q.tier
  void loadProducts()
})
</script>

<template>
  <section class="module">
    <header class="mod-head">
      <div class="head-row">
        <div>
          <h1 class="mod-title">验证授权码</h1>
          <p class="mod-sub">只读核对，不消耗、不写库。账户 / 项目 / 档位要和客户端运行环境一致。</p>
        </div>
        <Button variant="ghost" @click="goList">← 返回列表</Button>
      </div>
    </header>

    <p v-if="!canRead" class="load-error">当前账号没有 license.read 权限，无法校验。</p>

    <div class="layout">
      <div class="panel">
        <div class="panel-head">
          <h2 class="panel-title">待校验内容</h2>
          <p class="panel-desc">带口令时按 v3 心跳口令验；留空则按初始码验。</p>
        </div>

        <div class="panel-body form">
          <div class="field">
            <label>授权码</label>
            <Textarea v-model="form.code" class="code-area" placeholder="粘贴 128 字符初始码" />
          </div>

          <div class="field">
            <div class="field-head">
              <label>心跳口令（可选）</label>
              <Button variant="ghost" size="sm" :disabled="makingToken" @click="makeToken">
                {{ makingToken ? '生成中…' : '生成测试口令' }}
              </Button>
            </div>
            <Textarea v-model="form.token" class="code-area" placeholder="留空则只校验初始码" />
          </div>

          <div class="form-grid">
            <div class="field">
              <label>账户（模拟 EA）</label>
              <Input v-model="form.login" inputmode="numeric" placeholder="ACCOUNT_LOGIN" />
            </div>
            <div class="field">
              <label>经纪商公司名</label>
              <Input v-model="form.company" placeholder="如 ICMarketsSC Ltd" />
            </div>
            <div class="field">
              <label>项目（模拟 SetProduct）</label>
              <Select v-model="form.product">
                <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="any">不比对</SelectItem>
                  <SelectItem value="0">不限（0）</SelectItem>
                  <SelectItem v-for="p in products" :key="p.id" :value="String(p.id)">
                    {{ p.name }}（{{ p.id }}）
                  </SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div class="field">
              <label>档位（模拟 SetTier）</label>
              <Select v-model="form.tier">
                <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem v-for="o in tierOptions" :key="o.value" :value="o.value">
                    {{ o.label }}
                  </SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>
        </div>

        <div class="panel-foot">
          <Button variant="ghost" @click="resetForm">重置</Button>
          <Button :disabled="verifying || !canRead" @click="submit">
            {{ verifying ? '校验中…' : '校验' }}
          </Button>
        </div>
      </div>

      <div class="panel result-panel">
        <div class="panel-head">
          <h2 class="panel-title">校验结果</h2>
          <p class="panel-desc">签名、到期、账户、经纪商、项目、档位逐项判定。</p>
        </div>

        <div v-if="!result" class="result-empty">
          <p>还没有校验结果。</p>
          <p class="muted">填好左侧内容后点「校验」；失败原因会逐项说明。</p>
        </div>

        <div v-else class="panel-body">
          <div class="verdict">
            <Badge :variant="result.ok ? 'default' : 'destructive'" class="verdict-badge">
              {{ result.ok ? '通过' : '未通过' }}
            </Badge>
            <span class="verdict-reason">{{ result.reason }}</span>
            <code class="verdict-code">{{ result.verdict }}（{{ result.code }}）</code>
          </div>

          <dl class="detail-grid">
            <div class="detail-row">
              <dt>账户</dt>
              <dd>{{ result.license.login || '不限' }}</dd>
            </div>
            <div class="detail-row">
              <dt>经纪商</dt>
              <dd>{{ result.license.broker || '不限' }}</dd>
            </div>
            <div class="detail-row">
              <dt>项目</dt>
              <dd>{{ productTextOf(result.license.product) }}</dd>
            </div>
            <div class="detail-row">
              <dt>档位</dt>
              <dd>{{ result.license.tier_text || sgspTierText(result.license.tier) }}</dd>
            </div>
            <div class="detail-row">
              <dt>到期</dt>
              <dd>{{ sgspExpireText(result.license.expire_at) }}</dd>
            </div>
            <div class="detail-row">
              <dt>剩余</dt>
              <dd>{{ result.days_left }} 天</dd>
            </div>
          </dl>

          <p class="result-note">
            校验用的是码里的字段，不会改库。要“立即吊销”只能靠客户端联网/口令到期，纯离线码做不到。
          </p>
        </div>
      </div>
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
  grid-template-columns: minmax(0, 1.2fr) minmax(0, 0.8fr);
  gap: 16px;
  align-items: start;
}

.panel {
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.012));
  overflow: hidden;
}

.panel-head {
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
  padding: 14px 18px;
}

.panel-foot {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding: 0 18px 16px;
}

.form {
  display: flex;
  flex-direction: column;
  gap: 14px;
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

.field-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.code-area {
  height: 78px;
  resize: none;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11.5px;
  line-height: 1.6;
}

.result-panel {
  min-height: 320px;
}

.result-empty {
  padding: 40px 18px;
  text-align: center;
  font-size: 12.5px;
  color: #7c849b;
}

.result-empty .muted {
  margin-top: 6px;
  color: #5a6178;
}

.verdict {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 14px;
}

.verdict-badge {
  font-size: 12px;
}

.verdict-reason {
  font-size: 13px;
  color: #e9ecf5;
}

.verdict-code {
  margin-left: auto;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 11px;
  color: #7c849b;
}

.detail-grid {
  margin: 0;
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 16px;
}

.detail-row {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 10px;
  padding-bottom: 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  font-size: 12.5px;
}

.detail-row dt {
  color: #7c849b;
}

.detail-row dd {
  margin: 0;
  color: #d5dbea;
}

.result-note {
  margin: 16px 0 0;
  font-size: 11.5px;
  line-height: 1.7;
  color: #5a6178;
}

@media (max-width: 1024px) {
  .layout {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (max-width: 640px) {
  .form-grid,
  .detail-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
