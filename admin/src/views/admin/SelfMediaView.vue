<script setup lang="ts">
import { computed, h, ref } from 'vue'
import { useRouter } from 'vue-router'
import {
  NButton,
  NDataTable,
  NInput,
  NPopconfirm,
  NSelect,
  NSwitch,
  NTag,
  useMessage,
  type DataTableColumns,
  type SelectOption,
} from 'naive-ui'
import {
  ENCRYPT_MODE_META,
  MEDIA_ACCOUNTS,
  PLATFORM_CAPABILITIES,
  PLATFORM_LABEL,
  SETUP_STEPS,
  TYPE_LABEL,
  type MediaAccount,
  type MediaPlatform,
} from './data/selfMediaData'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-media' })

/**
 * 自媒体 · 账号管理（模块 15）
 *
 * 这是**站外分发**那一块：关联微信公众号 / 小程序（后续 Telegram），
 * 把我们的文章多方发布出去。
 *
 * ⚠️ **和侧栏另一个入口「文件库」不是一回事**（这两个概念被混过，写在最前面）：
 *   · 本页（自媒体）：**站外平台账号**，往外发内容
 *   · 文件库（`admin-files`）：**站内上传文件的登记册**（图床性质）
 *   物理上两者同在 `app/Modules/Media/` 目录下，业务上毫无关系。
 *
 * ⚠️ **本页数据是页内死数据**（见 `./data/selfMediaData.ts`）。
 *    后端由另一条工具链负责 —— 本页不调任何接口，所以页头挂了「演示数据」标记，
 *    免得看的人以为这些账号是真的（那样可能会真去微信后台找这些 AppID）。
 *    完整规格在 `core/docs/modules/15-media.md`（含「账号接入」与「推送方向」两节）。
 *
 * 「删除」与「设为默认」在这里**只改内存**，刷新即回 —— 页面脚注也写了。
 */

const router = useRouter()
const message = useMessage()

// ── 账号列表（内存副本，让增删改看得见效果） ───────────────────────────

const accounts = ref<MediaAccount[]>(MEDIA_ACCOUNTS.map((item) => ({ ...item })))

// ── 筛选 ──────────────────────────────────────────────────────────────

const platform = ref<MediaPlatform | ''>('')
const keyword = ref('')

const platformOptions: SelectOption[] = [
  { label: '全部平台', value: '' },
  { label: '微信公众号', value: 'wechat_oa' },
  { label: '微信小程序', value: 'wechat_mini' },
]

const filtered = computed(() =>
  accounts.value.filter((account) => {
    if (platform.value !== '' && account.platform !== platform.value) return false

    if (keyword.value.trim() !== '') {
      const q = keyword.value.trim().toLowerCase()
      const haystack = `${account.name} ${account.app_id} ${account.remark}`.toLowerCase()
      if (!haystack.includes(q)) return false
    }

    return true
  }),
)

// ── 动作（只改内存） ──────────────────────────────────────────────────

/** 新增 / 编辑都跳去同一个编辑页（带 id 就是编辑） */
function openEdit(id?: number): void {
  void router.push({ name: 'admin-media-new', query: id === undefined ? {} : { id: String(id) } })
}

function setDefault(row: MediaAccount): void {
  // 同平台只能有一个默认 —— 这里连着内存里的一起改，界面上才讲得通
  accounts.value = accounts.value.map((item) => ({
    ...item,
    is_default: item.id === row.id ? true : item.platform === row.platform ? false : item.is_default,
  }))

  message.success(`已把「${row.name}」设为该平台的默认账号（仅界面，未落库）`)
}

function toggleStatus(row: MediaAccount, next: boolean): void {
  accounts.value = accounts.value.map((item) =>
    item.id === row.id ? { ...item, status: next ? 'active' : 'disabled' } : item,
  )

  message.success(`「${row.name}」已${next ? '启用' : '停用'}（仅界面，未落库）`)
}

function remove(row: MediaAccount): void {
  accounts.value = accounts.value.filter((item) => item.id !== row.id)
  message.success(`已移除「${row.name}」（仅界面，刷新即回）`)
}

// ── 展示工具 ──────────────────────────────────────────────────────────

/** 相对时间：凭据最近一次调通是多久前；`null` 表示从没通过 */
function lastOkText(iso: string | null): string {
  if (iso === null) return '从未调通'

  const diff = Date.now() - new Date(iso).getTime()
  if (Number.isNaN(diff)) return '—'

  const minutes = Math.floor(diff / 60_000)
  if (minutes < 1) return '刚刚'
  if (minutes < 60) return `${minutes} 分钟前`

  const hours = Math.floor(minutes / 60)
  if (hours < 24) return `${hours} 小时前`

  return `${Math.floor(hours / 24)} 天前`
}

/** 平台标签 */
function platformTag(row: MediaAccount) {
  const isMini = row.platform === 'wechat_mini'

  return h(
    NTag,
    { size: 'small', bordered: false, type: isMini ? 'info' : 'success' },
    { default: () => PLATFORM_LABEL[row.platform] },
  )
}

/** 加解密方式标签 —— 非安全模式**必须显眼**，那是在裸奔 */
function encryptTag(row: MediaAccount) {
  const meta = ENCRYPT_MODE_META[row.encrypt_mode]

  return h(
    NTag,
    { size: 'tiny', bordered: false, type: meta.tone === 'ok' ? 'success' : 'warning' },
    { default: () => meta.label },
  )
}

// ── 表格 ──────────────────────────────────────────────────────────────

/**
 * 列表列。
 *
 * ⚠️ **这一行是拿两次踩坑换来的**：表格宽度超出内容区时**不报错、只是静静把
 *    最右边的列裁掉**（第一版裁掉了「启停」开关，第二版又让「凭据状态」与它重叠）。
 *    页面看着**完全正常**，只是少了一列 —— 这种错最容易带病交付。
 *
 * **做法上的一条取舍**：不自顾自地给每列凑最小宽度，而是**合并语义接近的列**：
 *   · AppID 与「凭据」合成一栏「凭据」（AppID 一行 + AppSecret 提示与加解密标一行）
 *   · 「粉丝」与「凭据状态」合成一栏「关联」（粉丝数 + 最近调通时间）
 *   9 列降到 7 列，宽度一下就松了 —— 比把每列硬压到 60px 可读得多。
 *
 * 当前账（内容区约 1000px，`fixed: 'right'` 那列额外占位）：
 *   240(最小) + 88 + 66 + 168 + 108 + 62 + 132 ≈ 864 ✅ 有余量
 *
 * **改任何一列宽度后，把这一行加回去重算一遍。**
 */
const columns = computed<DataTableColumns<MediaAccount>>(() => [
  {
    key: 'name',
    title: '账号',
    minWidth: 240,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('div', { class: 'title' }, [
          row.is_default
            ? h(NTag, { size: 'tiny', bordered: false, type: 'warning' }, { default: () => '默认' })
            : null,
          h('span', { class: 'strong', title: row.name }, row.name),
        ]),
        h('span', { class: 'muted', title: row.remark }, row.remark || '（无备注）'),
      ]),
  },
  {
    key: 'platform',
    title: '平台',
    width: 88,
    render: (row) => platformTag(row),
  },
  {
    key: 'type',
    title: '类型',
    width: 66,
    render: (row) => h('span', { class: 'muted' }, TYPE_LABEL[row.type]),
  },
  {
    // AppID 与凭据合成一栏：它们都是"这个号的身份与密钥"，本来就该放一起看
    key: 'credential',
    title: '凭据',
    width: 168,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('span', { class: 'muted mono', title: row.app_id }, row.app_id),
        h('div', { class: 'row-tags' }, [
          // ⚠️ 只显示"已配置 + 末 4 位"，**永不回显明文**（见规格决策 6）
          h('span', { class: row.secret_hint ? 'mono' : 'muted' }, row.secret_hint || '未配密钥'),
          encryptTag(row),
        ]),
      ]),
  },
  {
    // 粉丝数与最近调通时间合成一栏：都是"这个号的关联状态"
    key: 'link',
    title: '关联',
    width: 108,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h(
          'span',
          { class: 'muted' },
          row.platform === 'wechat_mini'
            ? h('span', { class: 'muted' }, '小程序无粉丝')
            : `粉丝 ${row.follower_count.toLocaleString('zh-CN')}`,
        ),
        row.last_ok_at === null
          ? h(NTag, { size: 'tiny', bordered: false, type: 'default' }, { default: () => '未联调' })
          : h('span', { class: 'muted', title: row.last_ok_at }, `调通 ${lastOkText(row.last_ok_at)}`),
      ]),
  },
  {
    key: 'status',
    title: '启停',
    width: 62,
    render: (row) =>
      h(NSwitch, {
        size: 'small',
        value: row.status === 'active',
        'onUpdate:value': (value: boolean) => toggleStatus(row, value),
      }),
  },
  {
    key: 'actions',
    title: '操作',
    width: 132,
    fixed: 'right',
    render: (row) =>
      h('div', { class: 'actions' }, [
        h(NButton, { size: 'tiny', quaternary: true, type: 'primary', onClick: () => openEdit(row.id) }, { default: () => '编辑' }),
        // 「设为默认」默认账号不需要（它已经是了），省下的宽度留给别的列
        row.is_default
          ? null
          : h(NButton, { size: 'tiny', quaternary: true, onClick: () => setDefault(row) }, { default: () => '默认' }),
        h(
          NPopconfirm,
          { onPositiveClick: () => remove(row), positiveText: '确认移除', negativeText: '取消' },
          {
            trigger: () => h(NButton, { size: 'tiny', quaternary: true, type: 'error' }, { default: () => '移除' }),
            default: () => `移除「${row.name}」？已发布到该号的内容不会受影响。`,
          },
        ),
      ]),
  },
])
</script>

<template>
  <div class="self-media">
    <!-- ── 页头 ─────────────────────────────────────────────── -->
    <header class="page-head">
      <div class="page-head__left">
        <p class="eyebrow">站外分发</p>
        <h1 class="title">
          自媒体
          <n-tag size="tiny" :bordered="false" round class="demo-tag">演示数据</n-tag>
        </h1>
      </div>

      <div class="page-head__right">
        <n-button size="small" type="primary" @click="openEdit()">+ 新增账号</n-button>
      </div>
    </header>

    <p class="lead">
      这里是<strong>站外平台</strong>（微信公众号 / 小程序 → 后续 Telegram）的接入管理，
      用来把内容多方发布出去。它不是侧栏那个「文件库」——
      文件库管的是<strong>站内上传的文件</strong>，两者只是恰好都在这套代码里。
      完整规格见 <code>core/docs/modules/15-media.md</code>。
    </p>

    <!-- ── 接入进度四步 ─────────────────────────────────────── -->
    <div class="steps">
      <div
        v-for="(step, index) in SETUP_STEPS"
        :key="step.label"
        class="step"
        :class="{ 'is-done': step.done }"
        :style="{ '--i': index }"
      >
        <span class="step__no">{{ step.done ? '✓' : index + 1 }}</span>
        <div class="step__body">
          <span class="step__label">{{ step.label }}</span>
          <span class="step__hint">{{ step.hint }}</span>
        </div>
      </div>
    </div>

    <!-- ── 平台能力对照 ─────────────────────────────────────── -->
    <section class="panel">
      <header class="panel__head">
        <h2 class="panel__title">平台能力对照</h2>
        <span class="panel__hint">照着微信官方给，别自己加</span>
      </header>

      <div class="caps">
        <div v-for="cap in PLATFORM_CAPABILITIES" :key="cap.platform" class="cap">
          <div class="cap__top">
            <span class="cap__name">{{ PLATFORM_LABEL[cap.platform] }}</span>
          </div>
          <ul class="cap__flags">
            <li :class="{ 'is-no': !cap.menu }">
              <i class="flag" />自定义菜单
            </li>
            <li :class="{ 'is-no': !cap.template }">
              <i class="flag" />模板 / 订阅消息
            </li>
            <li :class="{ 'is-no': !cap.oauth }">
              <i class="flag" />网页授权
            </li>
          </ul>
          <p class="cap__note">{{ cap.note }}</p>
        </div>
      </div>
    </section>

    <!-- ── 工具条 ───────────────────────────────────────────── -->
    <div class="toolbar">
      <n-input
        v-model:value="keyword"
        size="small"
        class="filter-keyword"
        placeholder="搜账号名 / AppID / 备注"
        clearable
      />

      <n-select
        v-model:value="platform"
        :options="platformOptions"
        size="small"
        class="filter-platform"
      />

      <span class="count">共 {{ filtered.length }} 个账号</span>
    </div>

    <!-- ── 账号表 / 空态 ────────────────────────────────────── -->
    <n-data-table
      v-if="filtered.length > 0"
      :columns="columns"
      :data="filtered"
      :bordered="false"
      :single-line="false"
      :row-key="(row: MediaAccount) => row.id"
      size="small"
      class="table"
    />

    <div v-else class="empty">
      <p class="empty__title">还没有接入任何账号</p>
      <p class="empty__text">
        去微信公众平台的「设置与开发 → 基本配置」取这几样，再回来新增账号：
      </p>
      <ul class="empty__list">
        <li><b>AppID</b> — 开发者 ID，公开标识</li>
        <li><b>AppSecret</b> — 应用密钥，<strong>只显示一次</strong>，离开页面就看不到了</li>
        <li><b>Token</b> — 你自己任意填的字符串，用于回调验签</li>
        <li><b>EncodingAESKey</b> — 43 位，可随机生成（选安全模式时必填）</li>
      </ul>
      <n-button size="small" type="primary" @click="openEdit()">去新增账号</n-button>
    </div>

    <p class="footnote">
      本页为<b>演示数据</b>：账号、AppID、Token 全是临时编的，<b>不要拿去微信后台核对</b>。
      新增、移除、设为默认都<b>只改内存、刷新即回</b>。真实接口与后端由另一条工具链实现。
    </p>
  </div>
</template>

<style scoped>
.self-media {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

/* ── 页头 ───────────────────────────────────────────────────────── */

.page-head {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 16px;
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

.lead strong {
  color: #a9b1c6;
  font-weight: 500;
}

.lead code {
  padding: 1px 5px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.06);
  font-family: ui-monospace, Consolas, monospace;
  font-size: 11px;
}

/* ── 接入进度 ───────────────────────────────────────────────────── */

.steps {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}

.step {
  display: flex;
  align-items: flex-start;
  gap: 9px;
  padding: 11px 13px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
  animation: rise-in 0.45s cubic-bezier(0.22, 1, 0.36, 1) calc(var(--i) * 70ms) backwards;
}

.step.is-done {
  border-color: rgba(94, 230, 168, 0.28);
  background: rgba(94, 230, 168, 0.04);
}

.step__no {
  flex: none;
  width: 20px;
  height: 20px;
  display: grid;
  place-items: center;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.07);
  font-family: ui-monospace, Consolas, monospace;
  font-size: 11px;
  color: #7c849b;
}

.step.is-done .step__no {
  background: rgba(94, 230, 168, 0.16);
  color: #5ee6a8;
}

.step__body {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.step__label {
  font-size: 12.5px;
  color: #e9ecf5;
}

.step__hint {
  font-size: 10.5px;
  line-height: 1.6;
  color: #7c849b;
}

/* ── 面板 / 能力对照 ────────────────────────────────────────────── */

.panel {
  padding: 14px 16px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
}

.panel__head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 12px;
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

.caps {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.cap {
  padding: 11px 13px;
  border: 1px solid rgba(255, 255, 255, 0.06);
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.02);
}

.cap__name {
  font-size: 12.5px;
  color: #e9ecf5;
}

.cap__flags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 16px;
  margin: 9px 0 8px;
  padding: 0;
  list-style: none;
  font-size: 11.5px;
  color: #a9b1c6;
}

.cap__flags li {
  display: flex;
  align-items: center;
  gap: 5px;
}

.cap__flags li.is-no {
  color: #7c849b;
}

.flag {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #5ee6a8;
}

.is-no .flag {
  background: rgba(255, 255, 255, 0.18);
}

.cap__note {
  margin: 0;
  font-size: 10.5px;
  line-height: 1.7;
  color: #7c849b;
}

/* ── 工具条 / 表格 ──────────────────────────────────────────────── */

.toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
}

.filter-keyword {
  width: 240px;
}

.filter-platform {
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

/* ── 空态 ───────────────────────────────────────────────────────── */

.empty {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 10px;
  padding: 30px 20px;
  border: 1px dashed rgba(255, 255, 255, 0.1);
  border-radius: 8px;
  background: #0a0c15;
}

.empty__title {
  margin: 0;
  font-size: 14px;
  color: #e9ecf5;
}

.empty__text {
  margin: 0;
  font-size: 12px;
  color: #7c849b;
}

.empty__list {
  margin: 0;
  padding-left: 18px;
  font-size: 12px;
  line-height: 2;
  color: #a9b1c6;
}

.empty__list b {
  color: #e9ecf5;
  font-weight: 500;
}

.empty__list strong {
  color: #f2d18d;
  font-weight: 500;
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
  gap: 6px;
  min-width: 0;
}

:deep(.strong) {
  font-size: 13px;
  color: #e9ecf5;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

:deep(.muted) {
  font-size: 11px;
  color: #7c849b;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

:deep(.mono) {
  font-family: ui-monospace, Consolas, monospace;
  font-size: 11px;
  color: #a9b1c6;
}

:deep(.row-tags) {
  display: flex;
  gap: 4px;
}

:deep(.actions) {
  display: flex;
  align-items: center;
  gap: 2px;
}

@keyframes rise-in {
  from {
    opacity: 0;
    transform: translateY(8px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

@media (max-width: 1240px) {
  .steps {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 900px) {
  .caps {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (prefers-reduced-motion: reduce) {
  .step {
    animation: none;
  }
}
</style>
