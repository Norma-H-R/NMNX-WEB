<script setup lang="ts">
import { useMessage } from '@/composables/useNaiveApi'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { issueSgspLicense, verifySgspLicense, type SgspIssueResult, type SgspVerifyResult } from '@/api/sgsp'
import { computed, reactive, ref } from 'vue'

/**
 * 授权码（SGSP 长短钥体系）。
 *
 * 这里只做两件事：
 *   1. 后台签发初始码（长钥在签发机上签，服务端只转发）；
 *   2. 只读校验（客服核对客户手里的码/口令）。
 *
 * ⚠️ 与「产品资格」「NMNX 授权」不是一回事：
 *   · 产品资格是用户维度的权益；
 *   · NMNX 授权是查库 + 机器绑定；
 *   · SGSP 是 Ed25519 离线验签 + 短周期口令。
 *   别把三套混在一个页面里，否则日后没人说得清哪张码归哪套。
 *
 * 5 秒心跳口令由客户端 / 管理软件拉取，后台不代拉（那条通道要客户端 HMAC 签名）。
 */
defineOptions({ name: 'admin-sgsp' })

const message = useMessage()

const TIER_OPTIONS = [
  { value: 'none', label: '不限' },
  { value: 'lv1', label: 'Lv-1' },
  { value: 'lv2', label: 'Lv-2' },
  { value: 'lv3', label: 'Lv-3' },
  { value: 'lv4', label: 'Lv-4' },
  { value: 'lv5', label: 'Lv-5' },
  { value: 'beta', label: '公测' },
  { value: 'all', label: '全部' },
]

const form = reactive({
  login: '',
  broker: '',
  days: '30',
  never: false,
  tier: 'none',
  product: '1',
})

const issuing = ref(false)
const result = ref<SgspIssueResult | null>(null)

const verifyForm = reactive({
  code: '',
  token: '',
  login: '',
  company: '',
  product: '',
  tier: '',
})

const verifying = ref(false)
const verifyResult = ref<SgspVerifyResult | null>(null)

const resultLicense = computed(() => result.value?.license ?? null)

function num(v: string): number | undefined {
  const n = Number(v)
  return v.trim() !== '' && Number.isFinite(n) ? n : undefined
}

function expireText(expireAt: number): string {
  if (!expireAt) return '永久'
  return new Date(expireAt * 1000).toLocaleString('zh-CN', { timeZone: 'UTC', hour12: false }) + ' UTC'
}

async function issue() {
  issuing.value = true
  verifyResult.value = null

  try {
    const payload = {
      login: num(form.login),
      broker: form.broker.trim() || undefined,
      days: form.never ? undefined : num(form.days),
      never: form.never,
      tier: form.tier === 'none' ? undefined : form.tier,
      product: num(form.product),
    }
    result.value = await issueSgspLicense(payload)
    message.success('授权码已签发')
  } catch (e) {
    result.value = null
    message.error(e instanceof Error ? e.message : '签发失败')
  } finally {
    issuing.value = false
  }
}

async function verify() {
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

async function copyCode() {
  if (!result.value) return

  try {
    await navigator.clipboard.writeText(result.value.code)
    message.success('已复制')
  } catch {
    message.error('复制失败，请手动选中')
  }
}
</script>

<template>
  <div class="space-y-4">
    <div>
      <h1 class="text-xl font-semibold">授权码</h1>
      <p class="mt-1 text-sm text-muted-foreground">
        SGSP 长短钥体系：初始码由签发机上的长钥签名，服务器只负责转发；5 秒心跳口令由客户端与管理软件完成。
      </p>
    </div>

    <div class="grid gap-4 xl:grid-cols-2">
      <Card>
        <CardHeader>
          <CardTitle>签发初始码</CardTitle>
          <CardDescription>留空的字段表示“不限”。经纪商按公司名前缀匹配，最长 12 字节。</CardDescription>
        </CardHeader>
        <CardContent class="space-y-3">
          <div class="grid gap-3 sm:grid-cols-2">
            <div class="space-y-1.5">
              <label class="text-sm font-medium">授权账户</label>
              <Input v-model="form.login" inputmode="numeric" placeholder="留空 = 不限" />
            </div>
            <div class="space-y-1.5">
              <label class="text-sm font-medium">经纪商前缀</label>
              <Input v-model="form.broker" maxlength="12" placeholder="如 ICMarkets，留空 = 不限" />
            </div>
            <div class="space-y-1.5">
              <label class="text-sm font-medium">有效天数</label>
              <Input v-model="form.days" inputmode="numeric" :disabled="form.never" />
            </div>
            <div class="space-y-1.5">
              <label class="text-sm font-medium">档位</label>
              <Select v-model="form.tier">
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem v-for="o in TIER_OPTIONS" :key="o.value" :value="o.value">{{ o.label }}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div class="space-y-1.5">
              <label class="text-sm font-medium">产品编号</label>
              <Input v-model="form.product" inputmode="numeric" placeholder="0 = 不限" />
            </div>
            <label class="flex items-center gap-2 pt-6 text-sm">
              <input v-model="form.never" type="checkbox" class="size-4 rounded border-input">
              永久授权
            </label>
          </div>

          <Button :disabled="issuing" @click="issue">
            {{ issuing ? '签发中…' : '签发' }}
          </Button>

          <div v-if="resultLicense" class="space-y-3 rounded-lg border bg-muted/30 p-3">
            <div class="flex flex-wrap gap-2">
              <Badge variant="outline">账户 {{ resultLicense.login || '不限' }}</Badge>
              <Badge variant="outline">经纪商 {{ resultLicense.broker || '不限' }}</Badge>
              <Badge variant="outline">到期 {{ expireText(resultLicense.expire_at) }}</Badge>
              <Badge variant="outline">档位 {{ resultLicense.tier_text }}</Badge>
              <Badge variant="outline">产品 {{ resultLicense.product || '不限' }}</Badge>
            </div>
            <Textarea
              :model-value="result?.code"
              readonly
              class="h-24 resize-none font-mono text-xs leading-relaxed"
              @click="($event.target as HTMLTextAreaElement).select()"
            />
            <Button variant="secondary" size="sm" @click="copyCode">复制授权码</Button>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>校验</CardTitle>
          <CardDescription>只读核对，不消耗码、不写库。带口令时按心跳口令校验，否则按初始码校验。</CardDescription>
        </CardHeader>
        <CardContent class="space-y-3">
          <div class="space-y-1.5">
            <label class="text-sm font-medium">授权码</label>
            <Textarea v-model="verifyForm.code" class="h-20 resize-none font-mono text-xs" placeholder="粘贴 128 字符初始码或口令" />
          </div>
          <div class="space-y-1.5">
            <label class="text-sm font-medium">心跳口令（可选）</label>
            <Textarea v-model="verifyForm.token" class="h-20 resize-none font-mono text-xs" placeholder="粘贴 v3 口令；留空则校验初始码" />
          </div>
          <div class="grid gap-3 sm:grid-cols-2">
            <div class="space-y-1.5">
              <label class="text-sm font-medium">账户</label>
              <Input v-model="verifyForm.login" inputmode="numeric" placeholder="用于比对" />
            </div>
            <div class="space-y-1.5">
              <label class="text-sm font-medium">经纪商公司名</label>
              <Input v-model="verifyForm.company" placeholder="如 ICMarketsSC Ltd" />
            </div>
            <div class="space-y-1.5">
              <label class="text-sm font-medium">产品编号</label>
              <Input v-model="verifyForm.product" inputmode="numeric" placeholder="用于比对" />
            </div>
            <div class="space-y-1.5">
              <label class="text-sm font-medium">档位位掩码</label>
              <Input v-model="verifyForm.tier" inputmode="numeric" placeholder="如 2 = Lv-2" />
            </div>
          </div>

          <Button :disabled="verifying || !verifyForm.code.trim()" @click="verify">
            {{ verifying ? '校验中…' : '校验' }}
          </Button>

          <div v-if="verifyResult" class="space-y-2 rounded-lg border p-3">
            <div class="flex items-center gap-2">
              <Badge :variant="verifyResult.ok ? 'default' : 'destructive'">
                {{ verifyResult.ok ? '通过' : '未通过' }}
              </Badge>
              <span class="text-sm">{{ verifyResult.reason }}</span>
            </div>
            <div class="text-xs text-muted-foreground">
              账户 {{ verifyResult.license.login || '不限' }} ·
              经纪商 {{ verifyResult.license.broker || '不限' }} ·
              档位 {{ verifyResult.license.tier_text }} ·
              剩余 {{ verifyResult.days_left }} 天
            </div>
          </div>
        </CardContent>
      </Card>
    </div>
  </div>
</template>
