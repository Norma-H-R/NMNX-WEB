<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  NButton,
  NCheckbox,
  NFormItem,
  NInput,
  NRadioButton,
  NRadioGroup,
  NSelect,
  NSwitch,
  NTag,
  useMessage,
  type SelectOption,
} from 'naive-ui'
import {
  ENCRYPT_MODE_META,
  MEDIA_ACCOUNTS,
  MENU_DRAFT,
  MENU_LIMITS,
  MENU_TYPE_META,
  PLATFORM_LABEL,
  SETUP_CHECKS,
  TYPE_LABEL,
  type MediaEncryptMode,
  type MediaPlatform,
  type MenuActionType,
  type MenuButton,
} from '../data/selfMediaData'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-media-new' })

/**
 * 自媒体 · 新增 / 编辑账号（模块 15）
 *
 * 这一页就是用户说的"新增管理，可能会对公众号进行一些菜单管理"：
 *   · 主干：**微信公众号 / 小程序的接入参数**（照微信官方口径，逐项标注从哪取）
 *   · 附加：**自定义菜单**编辑（仅公众号）—— 因为一旦接管消息推送，
 *           公众号后台自带的菜单与自动回复就**全部失效**，菜单只能由我们下发
 *
 * ⚠️ **本页不调任何接口**：表单不落库，提交只弹提示。后端由另一条工具链负责。
 *    所以页头挂了「演示数据」标记 —— 免得有人真拿这里的值去微信后台填。
 *
 * ⚠️ **AppSecret 与 EncodingAESKey 永不回显明文**（规格决策 6）：
 *    编辑既有账号时显示的是 `****7f3a` 这种提示串，输入框占位写"不填则保持原值"。
 *    这不是偷懒 —— 明文能回显就意味着库一泄就能被拿去群发。
 *
 * 规格：`core/docs/modules/15-media.md` 的「账号接入」一节。
 */

const route = useRoute()
const router = useRouter()
const message = useMessage()

/** 从 query 取要编辑的账号 id；没有就是新增 */
const editingId = computed<number | null>(() => {
  const raw = Array.isArray(route.query.id) ? route.query.id[0] : route.query.id
  const value = Number(raw)

  return Number.isFinite(value) && value > 0 ? value : null
})

const existing = computed(() =>
  editingId.value === null ? null : MEDIA_ACCOUNTS.find((item) => item.id === editingId.value) ?? null,
)

// ── 表单 ──────────────────────────────────────────────────────────────

const form = reactive({
  platform: 'wechat_oa' as MediaPlatform,
  type: 'service' as string,
  name: '',
  remark: '',

  // 服务器配置
  token: '',
  aesKey: '',
  encryptMode: 'safe' as MediaEncryptMode,

  // 开发者凭据
  appId: '',
  appSecret: '',
  isDefault: false,
  active: true,
})

/** 编辑既有账号时把值填回去（**密文字段只回填提示串，不回填明文**） */
if (existing.value !== null) {
  const account = existing.value

  form.platform = account.platform
  form.type = account.type
  form.name = account.name
  form.remark = account.remark
  form.token = account.token
  form.aesKey = account.aes_key_hint
  form.encryptMode = account.encrypt_mode
  form.appId = account.app_id
  form.isDefault = account.is_default
  form.active = account.status === 'active'
}

const isOfficialAccount = computed(() => form.platform === 'wechat_oa')

const platformOptions: SelectOption[] = [
  { label: '微信公众号', value: 'wechat_oa' },
  { label: '微信小程序', value: 'wechat_mini' },
]

/** 账号类型随平台联动：小程序只有 `mini` 一种 */
const typeOptions = computed<SelectOption[]>(() =>
  form.platform === 'wechat_oa'
    ? [
        { label: TYPE_LABEL.service, value: 'service' },
        { label: TYPE_LABEL.subscription, value: 'subscription' },
      ]
    : [{ label: TYPE_LABEL.mini, value: 'mini' }],
)

/** 回调地址：由 APP_URL 算出来，界面上**只显示给复制**，不让填 */
const callbackUrl = computed(
  () => `${window.location.origin.replace(/:\d+$/, '')}/api/v1/public/media/${form.platform}/callback`,
)

// ── 服务器配置的随机生成（官方允许 EncodingAESKey 随机生成） ───────────

/** 43 位、字符集 `A-Z a-z 0-9` —— 这是微信对 EncodingAESKey 的硬要求 */
function randomAesKey(): string {
  const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'
  let out = ''

  for (let i = 0; i < 43; i++) {
    out += chars[Math.floor(Math.random() * chars.length)] ?? 'A'
  }

  return out
}

/** Token：官方只要求"任意字符串"，长度 3~32、字母数字下划线 */
function randomToken(): string {
  const chars = 'abcdefghijklmnopqrstuvwxyz0123456789_'
  let out = 'nmnx_'

  for (let i = 0; i < 20; i++) {
    out += chars[Math.floor(Math.random() * chars.length)] ?? 'a'
  }

  return out
}

function generateAesKey(): void {
  form.aesKey = randomAesKey()
  message.success('已生成 43 位 EncodingAESKey —— 记得把它填回微信后台（两边必须一致）')
}

function generateToken(): void {
  form.token = randomToken()
  message.success('已生成 Token —— 同样要填回微信后台的服务器配置')
}

async function copyCallback(): Promise<void> {
  try {
    await navigator.clipboard.writeText(callbackUrl.value)
    message.success('回调地址已复制')
  } catch {
    message.warning('浏览器不允许自动复制，请手动选中')
  }
}

// ── 接入检查清单 ──────────────────────────────────────────────────────

const checked = reactive<Record<string, boolean>>({})

const allChecked = computed(() => SETUP_CHECKS.every((item) => checked[item.id] === true))

// ── 自定义菜单编辑 ────────────────────────────────────────────────────

/**
 * 菜单草稿的一个深拷贝。
 *
 * ⚠️ **必须深拷贝，不能直接用 `MENU_DRAFT`** —— 那个常量是模块级共享的，
 *    直接改它会让"重置"永远回不到初始值（初始值已经被前面的编辑改掉了），
 *    而且离开页面再进来会看到上次改的残留。
 */
const menu = ref<MenuButton[]>(structuredClone(MENU_DRAFT))

/** 当前选中的一级菜单下标（右侧编辑它的二级菜单） */
const activeTop = ref(0)

const currentTop = computed<MenuButton | null>(() => menu.value[activeTop.value] ?? null)

const canAddTop = computed(() => menu.value.length < MENU_LIMITS.topLevel)

const canAddChild = computed(() => {
  const top = currentTop.value
  return top !== null && top.children.length < MENU_LIMITS.children
})

function addTop(): void {
  if (!canAddTop.value) {
    message.warning(`微信最多只允许 ${MENU_LIMITS.topLevel} 个一级菜单`)
    return
  }

  menu.value.push({ name: '新菜单', type: 'view', value: '', children: [] })
  activeTop.value = menu.value.length - 1
}

function removeTop(index: number): void {
  menu.value.splice(index, 1)
  // 删完可能越界，把选中项夹回合法范围
  activeTop.value = Math.min(activeTop.value, Math.max(0, menu.value.length - 1))
}

function addChild(): void {
  const top = currentTop.value
  if (top === null) return

  if (!canAddChild.value) {
    message.warning(`每个一级菜单下最多 ${MENU_LIMITS.children} 个二级菜单`)
    return
  }

  top.children.push({ name: '新子项', type: 'view', value: '', children: [] })
}

function removeChild(index: number): void {
  currentTop.value?.children.splice(index, 1)
}

function resetMenu(): void {
  menu.value = structuredClone(MENU_DRAFT)
  activeTop.value = 0
  message.success('菜单已重置为初始草稿')
}

const menuTypeOptions: SelectOption[] = (
  Object.keys(MENU_TYPE_META) as MenuActionType[]
).map((key) => ({ label: MENU_TYPE_META[key].label, value: key }))

/** 有子菜单的一级菜单自己不能再配动作（微信规定：要么跳转，要么带子菜单） */
const topHasChildren = computed(() => (currentTop.value?.children.length ?? 0) > 0)

// ── 提交（不落库） ────────────────────────────────────────────────────

function submit(): void {
  if (form.name.trim() === '') {
    message.warning('请填账号显示名')
    return
  }

  if (form.appId.trim() === '') {
    message.warning('请填 AppID —— 去微信公众平台的「设置与开发 → 基本配置」取')
    return
  }

  // ⚠️ 刻意只弹提示、不发请求：本页不接后端，假成功比报错更危险
  message.warning(
    editingId.value === null
      ? '界面上已保存 —— 本页未接后端，刷新即回（写接口由后端工具链实现）'
      : '界面上已更新 —— 本页未接后端，刷新即回（写接口由后端工具链实现）',
  )
}

function cancel(): void {
  void router.push({ name: 'admin-media' })
}
</script>

<template>
  <div class="account-edit">
    <!-- ── 页头 ─────────────────────────────────────────────── -->
    <header class="page-head">
      <div>
        <p class="eyebrow">自媒体 · 接入</p>
        <h1 class="title">
          {{ editingId === null ? '新增账号' : '编辑账号' }}
          <n-tag size="tiny" :bordered="false" round class="demo-tag">演示数据</n-tag>
        </h1>
      </div>

      <div class="page-head__actions">
        <n-button size="small" quaternary @click="cancel">返回</n-button>
        <n-button size="small" type="primary" @click="submit">
          {{ editingId === null ? '创建账号' : '保存修改' }}
        </n-button>
      </div>
    </header>

    <p class="lead">
      参数取自微信公众平台「设置与开发 → 基本配置」。
      带 <b>🔒</b> 的是<strong>密文存储</strong>的字段 —— 保存后<strong>不会再回显明文</strong>，
      这是刻意的：能回显就意味着库一泄露就能被人拿去群发。
    </p>

    <!-- ── 一、基本信息 ─────────────────────────────────────── -->
    <section class="panel">
      <header class="panel__head">
        <h2 class="panel__title">一、基本信息</h2>
      </header>

      <div class="grid">
        <n-form-item label="平台" :show-feedback="false">
          <n-select v-model:value="form.platform" :options="platformOptions" size="small" />
        </n-form-item>

        <n-form-item label="账号类型" :show-feedback="false">
          <n-select v-model:value="form.type" :options="typeOptions" size="small" />
        </n-form-item>

        <n-form-item label="显示名" :show-feedback="false">
          <n-input v-model:value="form.name" size="small" placeholder="如：南门拈星服务号" />
        </n-form-item>

        <n-form-item label="备注" :show-feedback="false">
          <n-input v-model:value="form.remark" size="small" placeholder="这个号用来做什么" />
        </n-form-item>
      </div>
    </section>

    <!-- ── 二、服务器配置（微信官方 5 项） ──────────────────── -->
    <section class="panel">
      <header class="panel__head">
        <h2 class="panel__title">二、服务器配置</h2>
        <span class="panel__hint">微信官方要求的 5 项，一项都不能少</span>
      </header>

      <div class="field">
        <div class="field__head">
          <span class="field__label">1. 回调地址（URL）</span>
          <span class="field__tag">要填到微信后台</span>
        </div>
        <div class="field__row">
          <n-input :value="callbackUrl" size="small" readonly />
          <n-button size="small" @click="copyCallback">复制</n-button>
        </div>
        <p class="field__hint">
          必须 <code>http://</code> 或 <code>https://</code> 开头，微信分别只支持
          <strong>80 / 443 端口</strong>。填好后微信会先发一次 GET 来验签 ——
          我们要<b>原样返回 echostr</b>，且<b>不能套统一响应信封</b>。
        </p>
      </div>

      <div class="field">
        <div class="field__head">
          <span class="field__label">2. Token（令牌）</span>
          <span class="field__tag is-plain">明文</span>
        </div>
        <div class="field__row">
          <n-input v-model:value="form.token" size="small" placeholder="任意字符串，3~32 位，字母数字下划线" />
          <n-button size="small" @click="generateToken">随机生成</n-button>
        </div>
        <p class="field__hint">用于生成签名（<code>token</code> + <code>timestamp</code> + <code>nonce</code> 字典序排序后 sha1）。</p>
      </div>

      <div class="field">
        <div class="field__head">
          <span class="field__label">3. EncodingAESKey</span>
          <span class="field__tag is-secret">🔒 密文</span>
        </div>
        <div class="field__row">
          <n-input
            v-model:value="form.aesKey"
            size="small"
            placeholder="43 位，可随机生成；编辑时不填则保持原值"
          />
          <n-button size="small" @click="generateAesKey">随机生成</n-button>
        </div>
        <p class="field__hint">
          消息体加解密密钥。要求<strong>恰好 43 位</strong>、字符集 <code>A-Z a-z 0-9</code> ——
          长度或字符集不符，微信会直接拒绝保存服务器配置。
        </p>
      </div>

      <div class="field">
        <div class="field__head">
          <span class="field__label">4. 消息加解密方式</span>
          <span class="field__tag">三选一</span>
        </div>
        <n-radio-group v-model:value="form.encryptMode" size="small">
          <n-radio-button value="safe">安全模式</n-radio-button>
          <n-radio-button value="compatible">兼容模式</n-radio-button>
          <n-radio-button value="plain">明文模式</n-radio-button>
        </n-radio-group>
        <p class="field__hint" :class="{ 'is-warn': form.encryptMode !== 'safe' }">
          {{ ENCRYPT_MODE_META[form.encryptMode].hint }}
          <template v-if="form.encryptMode !== 'safe'">
            　⚠️ 微信官方把<strong>安全模式</strong>列为强烈推荐；选非安全模式意味着回调内容在公网上是明文。
          </template>
        </p>
      </div>

      <div class="field">
        <div class="field__head">
          <span class="field__label">5. 数据格式</span>
          <span class="field__tag is-fixed">固定值</span>
        </div>
        <n-input value="XML（微信仅支持这一种）" size="small" readonly />
        <p class="field__hint">没有 JSON 选项，所以回调解析要按 XML 写。</p>
      </div>
    </section>

    <!-- ── 三、开发者凭据 ───────────────────────────────────── -->
    <section class="panel">
      <header class="panel__head">
        <h2 class="panel__title">三、开发者凭据</h2>
        <span class="panel__hint">在「基本配置 → 开发者 ID」里取</span>
      </header>

      <div class="grid">
        <n-form-item label="AppID" :show-feedback="false">
          <n-input v-model:value="form.appId" size="small" placeholder="wx 开头的 18 位字符串" />
        </n-form-item>

        <n-form-item label="AppSecret 🔒" :show-feedback="false">
          <n-input
            v-model:value="form.appSecret"
            type="password"
            show-password-on="click"
            size="small"
            :placeholder="existing === null ? '只显示一次，务必当场存好' : '不填则保持原值'"
          />
        </n-form-item>
      </div>

      <p class="field__hint is-warn">
        ⚠️ AppSecret 在微信后台<strong>只显示一次</strong>，离开页面就再也看不到；
        它配合 AppID 用来取 <code>access_token</code>（全局唯一、7200 秒过期）。
        我们<strong>加密存、且列表与详情永不回显</strong>，只给"已配置"+ 末 4 位。
      </p>

      <div class="switches">
        <label class="switch">
          <n-switch v-model:value="form.isDefault" size="small" />
          <span>设为该平台的默认账号（同平台多个号时，发消息不指定就走它）</span>
        </label>

        <label class="switch">
          <n-switch v-model:value="form.active" size="small" />
          <span>启用</span>
        </label>
      </div>
    </section>

    <!-- ── 四、自定义菜单（仅公众号） ───────────────────────── -->
    <section v-if="isOfficialAccount" class="panel">
      <header class="panel__head">
        <h2 class="panel__title">四、自定义菜单</h2>
        <span class="panel__hint">
          最多 {{ MENU_LIMITS.topLevel }} 个一级、每个一级最多 {{ MENU_LIMITS.children }} 个二级
        </span>
      </header>

      <p class="field__hint is-warn">
        ⚠️ 为什么菜单要在这里配：微信官方明确写着
        <strong>"启用后，用户发送的消息将转发至该地址，网站中设置的自动回复和自定义菜单将失效"</strong>。
        也就是说一旦我们接管了消息推送，公众号后台里点出来的菜单就作废了 ——
        菜单只能由我们通过接口下发。
        <template v-if="form.type === 'subscription'">
          　另外：<strong>订阅号的自定义菜单需要认证才有权限</strong>（服务号默认开通）。
        </template>
      </p>

      <div class="menu">
        <!-- 左：一级菜单 -->
        <div class="menu__col">
          <div class="menu__col-head">
            <span>一级菜单</span>
            <n-button size="tiny" quaternary :disabled="!canAddTop" @click="addTop">+ 添加</n-button>
          </div>

          <ul class="menu__list">
            <li
              v-for="(item, index) in menu"
              :key="index"
              class="menu__item"
              :class="{ 'is-active': index === activeTop }"
              @click="activeTop = index"
            >
              <span class="menu__item-name">{{ item.name }}</span>
              <span class="menu__item-count">{{ item.children.length }} 项</span>
              <button class="menu__del" type="button" title="删除" @click.stop="removeTop(index)">×</button>
            </li>
          </ul>
        </div>

        <!-- 右：选中一级的详情 + 它的二级 -->
        <div class="menu__col menu__col--main">
          <template v-if="currentTop !== null">
            <div class="menu__form">
              <n-form-item label="菜单名" :show-feedback="false">
                <n-input v-model:value="currentTop.name" size="small" placeholder="如：了解我们" />
              </n-form-item>

              <!-- 有子菜单的一级自己不能再配动作（微信规定二选一） -->
              <template v-if="!topHasChildren">
                <n-form-item label="动作" :show-feedback="false">
                  <n-select v-model:value="currentTop.type" :options="menuTypeOptions" size="small" />
                </n-form-item>
                <n-form-item :label="MENU_TYPE_META[currentTop.type].valueLabel" :show-feedback="false">
                  <n-input
                    v-model:value="currentTop.value"
                    size="small"
                    :placeholder="MENU_TYPE_META[currentTop.type].placeholder"
                  />
                </n-form-item>
              </template>
              <p v-else class="field__hint">
                这个一级菜单已经带了子菜单，按微信规定它自己就不能再配跳转了。
              </p>
            </div>

            <div class="menu__children">
              <div class="menu__col-head">
                <span>二级菜单（{{ currentTop.children.length }} / {{ MENU_LIMITS.children }}）</span>
                <n-button size="tiny" quaternary :disabled="!canAddChild" @click="addChild">+ 添加</n-button>
              </div>

              <div
                v-for="(child, index) in currentTop.children"
                :key="index"
                class="menu__child"
              >
                <n-input v-model:value="child.name" size="small" placeholder="名称" class="menu__child-name" />
                <n-select v-model:value="child.type" :options="menuTypeOptions" size="small" class="menu__child-type" />
                <n-input
                  v-model:value="child.value"
                  size="small"
                  :placeholder="MENU_TYPE_META[child.type].placeholder"
                  class="menu__child-value"
                />
                <button class="menu__del" type="button" title="删除" @click="removeChild(index)">×</button>
              </div>

              <p v-if="currentTop.children.length === 0" class="field__hint">
                还没有二级菜单。要么加几个，要么给这个一级菜单配一个跳转动作。
              </p>
            </div>
          </template>
        </div>
      </div>

      <div class="menu__foot">
        <n-button size="small" quaternary @click="resetMenu">重置为初始草稿</n-button>
        <span class="field__hint">（菜单保存也要走接口下发；本页不落库）</span>
      </div>
    </section>

    <!-- ── 五、接入检查清单 ─────────────────────────────────── -->
    <section class="panel">
      <header class="panel__head">
        <h2 class="panel__title">五、接入检查清单</h2>
        <span class="panel__hint">这几条不做，接口就是调不通</span>
      </header>

      <ul class="checks">
        <li v-for="item in SETUP_CHECKS" :key="item.id" class="check">
          <n-checkbox v-model:checked="checked[item.id]" size="small" />
          <div class="check__body">
            <span class="check__label">{{ item.label }}</span>
            <span class="check__risk">{{ item.risk }}</span>
          </div>
        </li>
      </ul>

      <p v-if="allChecked" class="checks__done">✓ 全部确认完毕，可以提交了。</p>
    </section>

    <p class="footnote">
      本页为<b>演示数据</b>：表单不会提交到任何后端，<b>刷新即回</b>，请勿把这里的值填进微信后台。
      真实的账号接口、验签回调、菜单下发与凭据加密由后端工具链实现，规格见
      <code>core/docs/modules/15-media.md</code>。
    </p>
  </div>
</template>

<style scoped>
.account-edit {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-width: 1080px;
}

/* ── 页头 ───────────────────────────────────────────────────────── */

.page-head {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 16px;
}

.page-head__actions {
  display: flex;
  align-items: center;
  gap: 6px;
}

.eyebrow {
  font-size: 11px;
  letter-spacing: 0.22em;
  color: #6ee7ff;
  text-transform: uppercase;
}

.title {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 7px;
  font-size: 22px;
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
  padding: 11px 14px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
  font-size: 12px;
  line-height: 1.9;
  color: #7c849b;
}

.lead b {
  color: #f2d18d;
  font-weight: 500;
}

.lead strong {
  color: #a9b1c6;
  font-weight: 500;
}

/* ── 面板 ───────────────────────────────────────────────────────── */

.panel {
  padding: 15px 17px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
}

.panel__head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 14px;
}

.panel__title {
  font-size: 14px;
  font-weight: 600;
  color: #e9ecf5;
}

.panel__hint {
  font-size: 11px;
  color: #7c849b;
}

.grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px 16px;
}

/* ── 字段块 ─────────────────────────────────────────────────────── */

.field {
  padding: 11px 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
}

.field:last-of-type {
  border-bottom: none;
}

.field__head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 7px;
}

.field__label {
  font-size: 12.5px;
  color: #e9ecf5;
}

.field__tag {
  padding: 1px 7px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 99px;
  font-size: 10px;
  color: #7c849b;
}

.field__tag.is-secret {
  border-color: rgba(242, 209, 141, 0.4);
  color: #f2d18d;
}

.field__tag.is-plain {
  border-color: rgba(94, 230, 168, 0.35);
  color: #5ee6a8;
}

.field__tag.is-fixed {
  border-style: dashed;
}

.field__row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.field__hint {
  margin: 7px 0 0;
  font-size: 11px;
  line-height: 1.8;
  color: #7c849b;
}

.field__hint strong {
  color: #a9b1c6;
  font-weight: 500;
}

.field__hint.is-warn {
  color: #d8b977;
}

.field__hint code {
  padding: 1px 4px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.06);
  font-family: ui-monospace, Consolas, monospace;
  font-size: 10.5px;
}

.switches {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-top: 14px;
  padding-top: 13px;
  border-top: 1px solid rgba(255, 255, 255, 0.05);
}

.switch {
  display: flex;
  align-items: center;
  gap: 9px;
  font-size: 12px;
  color: #a9b1c6;
  cursor: pointer;
}

/* ── 菜单编辑 ───────────────────────────────────────────────────── */

.menu {
  display: grid;
  grid-template-columns: 220px minmax(0, 1fr);
  gap: 14px;
  margin-top: 12px;
}

.menu__col {
  min-width: 0;
}

.menu__col--main {
  padding-left: 14px;
  border-left: 1px solid rgba(255, 255, 255, 0.06);
}

.menu__col-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 8px;
  font-size: 11.5px;
  color: #7c849b;
}

.menu__list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.menu__item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  margin-bottom: 5px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.02);
  cursor: pointer;
  transition: background-color 0.16s ease, border-color 0.16s ease;
}

.menu__item:hover {
  background: rgba(255, 255, 255, 0.045);
}

.menu__item.is-active {
  border-color: rgba(110, 231, 255, 0.4);
  background: rgba(110, 231, 255, 0.1);
}

.menu__item-name {
  flex: 1;
  min-width: 0;
  font-size: 12.5px;
  color: #e9ecf5;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.menu__item-count {
  flex: none;
  font-size: 10.5px;
  color: #7c849b;
}

.menu__del {
  flex: none;
  width: 18px;
  height: 18px;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: #7c849b;
  font-size: 14px;
  line-height: 1;
  cursor: pointer;
  transition: background-color 0.16s ease, color 0.16s ease;
}

.menu__del:hover {
  background: rgba(255, 143, 143, 0.16);
  color: #ff8f8f;
}

.menu__form {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0 14px;
}

.menu__children {
  margin-top: 4px;
}

.menu__child {
  display: flex;
  align-items: center;
  gap: 7px;
  margin-bottom: 6px;
}

.menu__child-name {
  width: 130px;
  flex: none;
}

.menu__child-type {
  width: 118px;
  flex: none;
}

.menu__child-value {
  flex: 1;
  min-width: 0;
}

.menu__foot {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 14px;
  padding-top: 12px;
  border-top: 1px solid rgba(255, 255, 255, 0.05);
}

/* ── 检查清单 ───────────────────────────────────────────────────── */

.checks {
  margin: 0;
  padding: 0;
  list-style: none;
}

.check {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 9px 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
}

.check:last-child {
  border-bottom: none;
}

.check__body {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.check__label {
  font-size: 12.5px;
  color: #e9ecf5;
}

.check__risk {
  font-size: 10.5px;
  line-height: 1.7;
  color: #7c849b;
}

.checks__done {
  margin: 12px 0 0;
  font-size: 12px;
  color: #5ee6a8;
}

.footnote {
  margin: 0;
  font-size: 11px;
  line-height: 1.8;
  color: #7c849b;
}

.footnote b {
  color: #a9b1c6;
  font-weight: 500;
}

.footnote code {
  padding: 1px 4px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.06);
  font-family: ui-monospace, Consolas, monospace;
  font-size: 10.5px;
}

@media (max-width: 1000px) {
  .grid,
  .menu,
  .menu__form {
    grid-template-columns: minmax(0, 1fr);
  }

  .menu__col--main {
    padding-left: 0;
    border-left: none;
    padding-top: 14px;
    border-top: 1px solid rgba(255, 255, 255, 0.06);
  }
}
</style>
