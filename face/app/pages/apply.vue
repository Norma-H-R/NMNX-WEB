<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { ApiError, apiRequest } from '~/composables/useApi'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 测试资格申请（/apply）。
 *
 * 从页脚那两项「观摩领取 / 测试领取」合并来的 —— 一个入口、一张表。
 *
 * ⚠️ **必须先注册**：没登录的人只能看到一句提示和去注册的按钮，**看不到表**。
 *    这条是用户明确要求的（"当然要求他必须先注册，如果没注册的话，提示他不可以申请"）。
 *    表单字段是按"填完我们能联系上他、并据此发资格"来定的。
 *
 * 提交是**假提交**（见 `submit()`），真接口该走
 * `POST /api/v1/member/trial-applications`，落库后由运营在后台处理。
 */

const { logged, sessionReady, user, restoreSession, token } = useAccount()

onMounted(restoreSession)

/** 字段跟着登录信息预填一部分，少让人敲字 */
const form = reactive({
  name: '',
  phone: '',
  email: '',
  platform: 'MT4',
  scale: '1-5 万',
  kind: 'test',
  note: '',
})

/** 登录之后把已知信息填进去（只填空的，不覆盖用户已经改过的） */
function prefill() {
  if (!logged.value) return

  form.name ||= user.name
  form.email ||= user.email
  // 手机号**不从账户带** —— 申请资格要的是"能联系上"的那个号，
  // 跟登录用的未必是同一个，让他自己填
}

// 会话恢复是异步的（要等 localStorage 读完），恢复完再预填一次
watch(sessionReady, (v) => { if (v) prefill() }, { immediate: true })

const PLATFORMS = ['MT4', 'MT5', 'CTrader', '其它']
const SCALES = ['1 万以下', '1-5 万', '5-20 万', '20 万以上']
const KINDS = [
  { value: 'test', label: '测试资格', desc: '拿到软件与授权，自己跑一遍' },
  { value: 'watch', label: '观摩资格', desc: '只看，不动手' },
]

const sent = ref(false)
const touched = ref(false)

/** 提交中 / 失败原因（失败原因直接用后端给的 message） */
const sending = ref(false)
const error = ref('')

/** 后端说"你已经提交过了"时为真 —— 提示文案与首次成功不同 */
const duplicated = ref(false)

const canSubmit = computed(
  () => form.name.trim() && form.phone.trim() && /^\S+@\S+\.\S+$/.test(form.email.trim()),
)

/**
 * 提交申请 —— **真的落库**（`POST /api/v1/member/trial-applications`）。
 *
 * 三件事：
 *   1. **未登录不发请求**：页面本来就要求"先注册才能申请"（后端也会 401），
 *      直接拦在前端，提示更清楚，也省一次必然失败的请求；
 *   2. **`duplicated: true`**：同一个人已有待处理申请时，后端不会重复落库，
 *      而是把那一条还回来并置这个标记 —— 这时候要告诉用户"你已经提交过了"，
 *      而不是又演一遍"提交成功"（那会让他以为申请了两份）；
 *   3. **失败把后端 message 原样显示**（"手机号格式不对"之类），不拼笼统的"提交失败"。
 */
async function submit() {
  touched.value = true
  if (!canSubmit.value || sending.value) return

  if (token.value === null) {
    error.value = '请先注册登录后再申请。'

    return
  }

  sending.value = true
  error.value = ''

  try {
    const data = await apiRequest<{ application: unknown, duplicated: boolean }>(
      '/api/v1/member/trial-applications',
      {
        method: 'POST',
        token: token.value,
        body: {
          name: form.name.trim(),
          phone: form.phone.trim(),
          email: form.email.trim(),
          platform: form.platform,
          scale: form.scale,
          kind: form.kind,
          ...(form.note.trim() ? { note: form.note.trim() } : {}),
        },
      },
    )

    duplicated.value = data.duplicated === true
    sent.value = true
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : '提交失败，请稍后重试。'
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <section class="section">
    <!-- 入口在产品页底部（"测试资格申请领取"那块），所以"上一层"是产品页，不是首页 -->
    <BackFab fallback="/products" label="产品介绍" />

    <div class="container">
      <header class="head" v-reveal="{ selector: '.rv', stagger: 0.1 }">
        <p class="eyebrow rv">申请</p>
        <h1 class="title rv">测试资格<em>申请领取</em></h1>
        <p class="lead rv">
          填完下面的表，我们会在两个工作日内联系你，确认之后发放测试资格。
        </p>
      </header>

      <!-- 没登录：只有这一句提示，看不到表 -->
      <div v-if="sessionReady && !logged" class="gate rv" v-reveal>
        <span class="gate__icon" aria-hidden="true">🔒</span>
        <h2 class="gate__t">还不能申请</h2>
        <p class="gate__p">
          测试资格只发给注册用户 —— 我们要按账户发放授权，也方便后续联系你。
          <br >
          先注册一个账号，回来就能填表了。
        </p>
        <a class="btn" href="/account" @click="goWithVeil($event, '/account')">
          <span>去注册 / 登录</span>
        </a>
      </div>

      <!-- 已登录：表格 -->
      <template v-else-if="logged">
        <!-- 提交成功 -->
        <div v-if="sent" class="done rv" v-reveal>
          <span class="done__icon" aria-hidden="true">✓</span>
          <!-- 后端说这条是重复提交时，标题要不一样 —— 否则用户会以为申请了两份 -->
          <h2 class="done__t">{{ duplicated ? '你已经提交过了' : '申请已提交' }}</h2>
          <p class="done__p">
            <template v-if="duplicated">
              你的申请还在处理队列里，不用重复提交。我们会通过
              <b>{{ form.phone }}</b> 或 <b>{{ form.email }}</b> 联系你。
            </template>
            <template v-else>
              我们会在两个工作日内通过 <b>{{ form.phone }}</b> 或
              <b>{{ form.email }}</b> 联系你。
            </template>
          </p>
          <a class="btn btn--ghost" href="/" @click="goWithVeil($event, '/')">
            <span>回到首页</span>
          </a>
        </div>

        <!-- 申请表 -->
        <div v-else class="sheet rv" v-reveal>
          <div class="sheet__cap">申请信息</div>

          <div class="row">
            <label class="row__k" for="ap-name">称呼</label>
            <div class="row__v">
              <input id="ap-name" v-model="form.name" class="in" placeholder="怎么称呼你" maxlength="40" >
              <p v-if="touched && !form.name.trim()" class="err">这一项必填</p>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="ap-phone">手机号</label>
            <div class="row__v">
              <input id="ap-phone" v-model="form.phone" class="in" placeholder="方便联系的号码" >
              <p class="hint">发放资格时我们主要打这个号</p>
              <p v-if="touched && !form.phone.trim()" class="err">这一项必填</p>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="ap-email">邮箱</label>
            <div class="row__v">
              <input id="ap-email" v-model="form.email" class="in" placeholder="接收安装包与授权" >
              <p v-if="touched && !/^\S+@\S+\.\S+$/.test(form.email.trim())" class="err">
                邮箱格式不对
              </p>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="ap-platform">交易平台</label>
            <div class="row__v">
              <select id="ap-platform" v-model="form.platform" class="in">
                <option v-for="p in PLATFORMS" :key="p" :value="p">{{ p }}</option>
              </select>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="ap-scale">账户规模</label>
            <div class="row__v">
              <select id="ap-scale" v-model="form.scale" class="in">
                <option v-for="s in SCALES" :key="s" :value="s">{{ s }}</option>
              </select>
              <p class="hint">按大概量级选就行，不影响审批</p>
            </div>
          </div>

          <div class="row">
            <span class="row__k">申请类型</span>
            <div class="row__v">
              <div class="kinds">
                <label
                  v-for="k in KINDS"
                  :key="k.value"
                  class="kind"
                  :class="{ 'is-on': form.kind === k.value }"
                >
                  <input v-model="form.kind" type="radio" :value="k.value" hidden >
                  <span class="kind__t">{{ k.label }}</span>
                  <span class="kind__d">{{ k.desc }}</span>
                </label>
              </div>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="ap-note">备注</label>
            <div class="row__v">
              <textarea
                id="ap-note"
                v-model="form.note"
                class="in in--area"
                rows="3"
                placeholder="跑什么品种、什么周期，或者想先了解什么（选填）"
              />
            </div>
          </div>

          <div class="row row--foot">
            <span class="row__k" />
            <div class="row__v foot">
              <!-- 失败原因直接用后端给的那句；提交中给个明确反馈，别让人重复点 -->
              <span class="foot__tip">
                <em v-if="error" class="foot__err">{{ error }}</em>
                <template v-else-if="sending">正在提交…</template>
                <template v-else>提交后我们会在两个工作日内联系你</template>
              </span>
              <button
                type="button"
                class="btn"
                :disabled="(touched && !canSubmit) || sending"
                @click="submit"
              >
                提交申请
              </button>
            </div>
          </div>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped>
.head {
  max-width: 660px;
}

/* ---------------------------- 未登录的闸门 ---------------------------- */
.gate {
  max-width: 560px;
  margin-top: clamp(24px, 3vw, 36px);
  padding: clamp(26px, 3vw, 38px);
  border: 1px solid var(--line);
  border-radius: 18px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.01));
  text-align: center;
}

.gate__icon {
  display: block;
  font-size: 26px;
}

.gate__t {
  margin-top: 12px;
  font-size: 18px;
  font-weight: 500;
}

.gate__p {
  margin: 10px 0 22px;
  font-size: 13.5px;
  line-height: 1.9;
  color: var(--muted);
}

/* ---------------------------- 表格 ---------------------------- */
.sheet {
  margin-top: clamp(22px, 2.6vw, 32px);
  border: 1px solid var(--line);
  border-radius: 16px;
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.035), rgba(255, 255, 255, 0.008));
  overflow: hidden;
}

.sheet__cap {
  padding: 12px 20px;
  border-bottom: 1px solid var(--line);
  font-size: 12px;
  letter-spacing: 0.2em;
  color: var(--muted);
  background: rgba(255, 255, 255, 0.02);
}

/* 一行 = 左标签 + 右内容，像表一样对齐 */
.row {
  display: grid;
  grid-template-columns: 150px minmax(0, 1fr);
  border-bottom: 1px solid var(--line);
}

.row:last-child {
  border-bottom: 0;
}

.row__k {
  display: flex;
  align-items: center;
  padding: 14px 20px;
  border-right: 1px solid var(--line);
  font-size: 13px;
  color: var(--muted);
  background: rgba(255, 255, 255, 0.015);
}

.row__v {
  padding: 14px 20px;
  min-width: 0;
}

.in {
  display: block;
  width: 100%;
  padding: 9px 12px;
  border: 1px solid var(--line);
  border-radius: 9px;
  background: rgba(0, 0, 0, 0.26);
  color: var(--text);
  font: inherit;
  font-size: 13.5px;
}

.in:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.5);
}

.in--area {
  resize: vertical;
  line-height: 1.7;
}

.hint {
  margin-top: 7px;
  font-size: 11.5px;
  color: var(--muted);
}

.err {
  margin-top: 7px;
  font-size: 11.5px;
  color: #ff9b9b;
}

/* 申请类型：两张小卡 */
.kinds {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 10px;
}

.kind {
  display: grid;
  gap: 3px;
  padding: 11px 13px;
  border: 1px solid var(--line);
  border-radius: 11px;
  cursor: pointer;
  transition: border-color 0.3s var(--ease), background 0.3s var(--ease);
}

.kind:hover {
  border-color: var(--line-strong);
}

.kind.is-on {
  border-color: rgba(110, 231, 255, 0.5);
  background: rgba(110, 231, 255, 0.08);
}

.kind__t {
  font-size: 13.5px;
}

.kind__d {
  font-size: 11.5px;
  color: var(--muted);
}

.row--foot .row__k {
  background: transparent;
}

.foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
}

.foot__tip {
  font-size: 12px;
  color: var(--muted);
}

/* 失败提示用告警色，和"提交后我们会在两个工作日内联系你"这种说明区分开 */
.foot__err {
  color: var(--gold);
  font-style: normal;
}

.btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

/* ---------------------------- 提交成功 ---------------------------- */
.done {
  max-width: 560px;
  margin-top: clamp(24px, 3vw, 36px);
  padding: clamp(26px, 3vw, 38px);
  border: 1px solid rgba(110, 231, 255, 0.3);
  border-radius: 18px;
  background: rgba(110, 231, 255, 0.06);
  text-align: center;
}

.done__icon {
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  margin: 0 auto;
  border-radius: 50%;
  background: var(--grad);
  color: #06070d;
  font-size: 20px;
}

.done__t {
  margin-top: 14px;
  font-size: 18px;
  font-weight: 500;
}

.done__p {
  margin: 10px 0 22px;
  font-size: 13.5px;
  line-height: 1.9;
  color: var(--text-dim);
}

.done__p b {
  color: var(--cyan);
  font-weight: 500;
}

@media (max-width: 640px) {
  .row {
    grid-template-columns: minmax(0, 1fr);
  }

  .row__k {
    padding: 12px 16px 6px;
    border-right: 0;
    border-bottom: 0;
    background: transparent;
  }

  .row__v {
    padding: 0 16px 14px;
  }

  .row--foot .row__k {
    display: none;
  }
}

@media (prefers-reduced-motion: reduce) {
  .kind,
  .in {
    transition: none;
  }
}
</style>
