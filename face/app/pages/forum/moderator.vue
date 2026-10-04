<script setup lang="ts">

// 需要登录 —— 守卫见 app/middleware/auth.ts
definePageMeta({ middleware: 'auth' })
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { BOARDS } from '~/composables/useForum'
import { ApiError, apiRequest } from '~/composables/useApi'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 申请当版主（/forum/moderator）。
 *
 * 和 `/apply`（测试资格）同一套规矩：**必须先注册** ——
 * 没登录只能看到一句提示，看不到表。
 *
 * 提交是**假提交**，真接口该走 `POST /api/v1/member/forum/moderator-applications`，
 * 落库后由官方在后台审（R19 的范畴），通过后给这个人在对应版块挂管理权限。
 */

const { logged, sessionReady, user, restoreSession, token } = useAccount()

onMounted(restoreSession)

const form = reactive({
  name: '',
  contact: '',
  boardSlug: BOARDS[1]?.slug ?? '',
  experience: '',
  reason: '',
})

function prefill() {
  if (!logged.value) return

  form.name ||= user.name
  form.contact ||= user.email
}

watch(sessionReady, (v) => { if (v) prefill() }, { immediate: true })

const sent = ref(false)
const touched = ref(false)

/** 提交中 / 失败原因（直接用后端给的 message） */
const sending = ref(false)
const error = ref('')

const canSubmit = computed(
  () => form.name.trim() && form.contact.trim() && form.reason.trim().length >= 10,
)

/**
 * 提交申请 —— **真的落库**（`POST /api/v1/member/forum/moderator-applications`）。
 *
 * ⚠️ 这里原来只置了个 `sent = true` —— 界面上显示"已提交"，
 *    而**库里什么都没有**。填了一屏字、什么都没发生，
 *    这是最伤人的一类假功能（用户会一直等一个永远不会来的回音）。
 *
 * 边界/注意：
 *   1. **未登录不发请求**：页面已经挂了 `auth` 中间件（见文件头的
 *      `definePageMeta`），但这里再判一道 —— 会话可能在这期间过期；
 *   2. 版块传的是 **`board_slug`**（不是 id）：版块列表接口给的就是 slug，
 *      服务端负责解析成 id 并快照版块名（见后端控制器注释）；
 *   3. 失败把后端 message 原样显示（"申请理由至少写 10 个字"这类）。
 */
async function submit() {
  touched.value = true
  if (!canSubmit.value || sending.value) return

  if (token.value === null) {
    error.value = '登录后才能申请。'

    return
  }

  sending.value = true
  error.value = ''

  try {
    await apiRequest('/api/v1/member/forum/moderator-applications', {
      method: 'POST',
      token: token.value,
      body: {
        name: form.name.trim(),
        contact: form.contact.trim(),
        board_slug: form.boardSlug,
        ...(form.experience.trim() ? { experience: form.experience.trim() } : {}),
        reason: form.reason.trim(),
      },
    })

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
    <BackFab fallback="/forum" label="返回论坛" />

    <div class="container">
      <header class="head" v-reveal="{ selector: '.rv', stagger: 0.1 }">
        <p class="eyebrow rv">论坛</p>
        <h1 class="title rv">申请<em>版主</em></h1>
        <p class="lead rv">
          版主要做的事很实在：把垃圾帖清掉、把好帖顶上去、帮新人把问题说清楚。
          我们按版块缺人的情况来批。
        </p>
      </header>

      <!-- 未登录的拦截见 app/middleware/auth.ts；这里的 v-if 只是兜底 -->
      <template v-if="logged">
        <div v-if="sent" class="done rv" v-reveal>
          <span class="done__icon" aria-hidden="true">✓</span>
          <h2 class="done__t">申请已提交</h2>
          <p class="done__p">
            我们会在三个工作日内通过 <b>{{ form.contact }}</b> 联系你。
          </p>
          <a class="btn btn--ghost" href="/forum" @click="goWithVeil($event, '/forum')">
            <span>回到论坛</span>
          </a>
        </div>

        <div v-else class="sheet rv" v-reveal>
          <div class="sheet__cap">申请信息</div>

          <div class="row">
            <label class="row__k" for="md-name">称呼</label>
            <div class="row__v">
              <input id="md-name" v-model="form.name" class="in" placeholder="怎么称呼你" maxlength="40" >
              <p v-if="touched && !form.name.trim()" class="err">这一项必填</p>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="md-contact">联系方式</label>
            <div class="row__v">
              <input id="md-contact" v-model="form.contact" class="in" placeholder="手机号或邮箱" >
              <p class="hint">审批结果我们主要靠这个通知你</p>
              <p v-if="touched && !form.contact.trim()" class="err">这一项必填</p>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="md-board">想管哪个版</label>
            <div class="row__v">
              <select id="md-board" v-model="form.boardSlug" class="in">
                <option v-for="b in BOARDS" :key="b.id" :value="b.slug">{{ b.name }}</option>
              </select>
              <p class="hint">{{ BOARDS.find((b) => b.slug === form.boardSlug)?.desc }}</p>
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="md-exp">相关经验</label>
            <div class="row__v">
              <textarea
                id="md-exp"
                v-model="form.experience"
                class="in in--area"
                rows="3"
                placeholder="管过什么社区 / 论坛，或者在这个领域做过什么（选填，但写了更容易过）"
              />
            </div>
          </div>

          <div class="row">
            <label class="row__k" for="md-reason">申请理由</label>
            <div class="row__v">
              <textarea
                id="md-reason"
                v-model="form.reason"
                class="in in--area"
                rows="4"
                placeholder="说说你打算怎么管这个版，以及每天大概能花多少时间（至少 10 个字）"
              />
              <p class="hint">已填 {{ form.reason.trim().length }} 字</p>
              <p v-if="touched && form.reason.trim().length < 10" class="err">
                写得太短了，我们看不出你的想法
              </p>
            </div>
          </div>

          <div class="row row--foot">
            <span class="row__k" />
            <div class="row__v foot">
              <!-- 失败原因直接用后端那句话；提交中给明确反馈，别让人重复点 -->
              <span class="foot__tip">
                <em v-if="error" class="foot__err">{{ error }}</em>
                <template v-else-if="sending">正在提交…</template>
                <template v-else>三个工作日内答复</template>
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

/* 失败提示用告警色，和"三个工作日内答复"这种说明区分开 */
.foot__err {
  color: var(--gold);
  font-style: normal;
}

.btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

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
    background: transparent;
  }

  .row__v {
    padding: 0 16px 14px;
  }

  .row--foot .row__k {
    display: none;
  }
}
</style>
