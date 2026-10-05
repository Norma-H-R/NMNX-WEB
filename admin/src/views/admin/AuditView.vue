<script setup lang="ts">
import { computed, h, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import {
  NButton,
  NDataTable,
  NDrawer,
  NDrawerContent,
  NInput,
  NPagination,
  NSelect,
  NTag,
  type DataTableColumns,
  type SelectOption,
} from 'naive-ui'
import {
  ACTION_META,
  ACTION_OPTIONS,
  AUDIT_LOGS,
  NOTICE_COUNT,
  NOTICE_SUMMARY,
  SUBJECT_TYPE_OPTIONS,
  type AuditLogItem,
} from './data/auditData'
import { TONE_COLORS } from '@/types/user'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-audit' })

/**
 * 审计 —— 谁在什么时候对什么做了什么。
 *
 * ## 这一页的核心是「两档」
 *
 * 用户 2026-10-05 定的：
 *   "1. 简单记录：谁看了什么、做了什么。
 *    2. 重点标记：谁删了什么、谁改了什么，做成'沉默提醒'。"
 *
 * 所以列表**默认可看全部**，但顶部永远挂着一行**不打断**的汇总
 * （"今天有 N 处修改、M 处删除…"），点它就只看重点那批 ——
 * **不弹窗、不遮挡**，因为审计是"回头查"的场景，不是"实时告警"的场景。
 * `notice` 的行左侧有一道金色竖条，扫一眼就能定位。
 *
 * ⚠️ **本页数据是页内死数据**（见 `./data/auditData.ts`），没有关联后端接口，
 *    按用户要求后端由另一条工具链负责。分页是前端切片，翻页**不发请求**。
 *    页头挂了「演示数据」标记，避免被误当成真实审计记录。
 *
 * ## 一个安全细节
 *
 * 差异抽屉里的"改动前 / 改动后"**一律用文本插值**，绝不 `v-html`。
 * 这里的数据虽然是假的，但真审计日志里存的是**用户可控的历史内容**
 * （文章标题、正文片段…），用 `v-html` 渲染它就是一条现成的存储型 XSS 通道。
 * 项目此前在评论模块踩过这个坑（`docs/security.md` P0-2）。
 */

const route = useRoute()

const level = ref<'all' | 'notice'>('all')
const action = ref<string>('')
const subjectType = ref<string>('')
const keyword = ref('')

const actionOptions: SelectOption[] = [
  { label: '全部动作', value: '' },
  ...ACTION_OPTIONS.map((item) => ({ label: item.label, value: item.value })),
]

const subjectOptions: SelectOption[] = [
  { label: '全部对象', value: '' },
  ...SUBJECT_TYPE_OPTIONS.map((item) => ({ label: item, value: item })),
]

// ── 过滤（前端切片；接口就绪后把这些条件发给后端） ────────────────────

const filtered = computed<AuditLogItem[]>(() =>
  AUDIT_LOGS.filter((log) => {
    if (level.value === 'notice' && log.level !== 'notice') return false
    if (action.value !== '' && log.action !== action.value) return false
    if (subjectType.value !== '' && log.subject.type !== subjectType.value) return false

    if (keyword.value.trim() !== '') {
      const q = keyword.value.trim().toLowerCase()
      const haystack = `${log.actor.name} ${log.subject.label} ${log.ip}`.toLowerCase()
      if (!haystack.includes(q)) return false
    }

    return true
  }),
)

const page = ref(1)
const pageSize = ref(20)

const total = computed(() => filtered.value.length)

const pageItems = computed<AuditLogItem[]>(() => {
  const start = (page.value - 1) * pageSize.value

  return filtered.value.slice(start, start + pageSize.value)
})

/** 切筛选要回到第 1 页 —— 否则会停在一个已经不存在的页码上 */
function resetPage(): void {
  page.value = 1
}

function onPageSizeChange(size: number): void {
  pageSize.value = size
  resetPage()
}

/**
 * 按路由 query 决定落哪个 Tab。
 *
 * 用法：概览页的"今天有 N 处修改与删除"会跳到 `?level=notice`，直接只看重点。
 *
 * 边界/注意：
 *   1. **必须用 watch 而不是只在 onMounted 里读一次** —— 本页被 KeepAlive 缓存，
 *      从别处再跳进来时组件**不会重新挂载**，只在 mount 里读会一直用上一次的状态。
 *      （这也是它第一次实测"看着对、其实是缓存偶然对"的原因。）
 *   2. ⚠️ **这段必须放在 `page` / `resetPage()` 之后**。
 *      它带 `immediate: true`，会在 setup 期间就执行；放到前面会调到 `resetPage()` →
 *      访问还没初始化的 `const page` → **撞 TDZ 直接白屏**。
 *      这不是理论风险：第一版就是放在 `keyword` 后面，页面真的整块白掉了，
 *      因为 `const` 是块级作用域、声明之前访问会抛错（用 `var` 反而不会，所以更容易骗过人）。
 */
watch(
  () => route.query.level,
  (value) => {
    if (value === 'notice') {
      level.value = 'notice'
      resetPage()
    }
  },
  { immediate: true },
)

/** 顶部那行汇总被点击：切到"只看重点标记" */
function showNoticeOnly(): void {
  level.value = 'notice'
  resetPage()
}

// ── 展示工具 ──────────────────────────────────────────────────────────

function timeText(iso: string): string {
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return '—'

  const pad = (n: number) => String(n).padStart(2, '0')

  return `${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

function relativeTime(iso: string): string {
  const diff = Date.now() - new Date(iso).getTime()
  if (Number.isNaN(diff)) return '—'

  const minutes = Math.floor(diff / 60_000)
  if (minutes < 1) return '刚刚'
  if (minutes < 60) return `${minutes} 分钟前`

  const hours = Math.floor(minutes / 60)
  if (hours < 24) return `${hours} 小时前`

  return `${Math.floor(hours / 24)} 天前`
}

function actionTag(log: AuditLogItem) {
  const meta = ACTION_META[log.action]
  const colors = TONE_COLORS[meta.tone]

  return h(
    NTag,
    {
      size: 'tiny',
      bordered: true,
      color: { color: colors.color, textColor: colors.textColor, borderColor: colors.borderColor },
    },
    { default: () => meta.label },
  )
}

/** 列表里那一列"改了什么" —— 只列出字段名，细节点开抽屉看 */
function changeSummary(log: AuditLogItem): string {
  if (log.changes === null || log.changes.length === 0) return '—'

  return log.changes.map((change) => change.field).join('、')
}

// ── 差异抽屉 ──────────────────────────────────────────────────────────

const detailOpen = ref(false)
const detail = ref<AuditLogItem | null>(null)

function openDetail(log: AuditLogItem): void {
  detail.value = log
  detailOpen.value = true
}

// ── 表格 ──────────────────────────────────────────────────────────────

const columns = computed<DataTableColumns<AuditLogItem>>(() => [
  {
    key: 'created_at',
    title: '时间',
    width: 130,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('span', { class: 'strong' }, timeText(row.created_at)),
        h('span', { class: 'muted' }, relativeTime(row.created_at)),
      ]),
  },
  {
    key: 'actor',
    title: '操作人',
    width: 130,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('span', { class: 'strong' }, row.actor.name),
        h('span', { class: 'muted' }, row.actor.type),
      ]),
  },
  {
    key: 'action',
    title: '动作',
    width: 96,
    render: (row) => actionTag(row),
  },
  {
    key: 'subject',
    title: '对象',
    minWidth: 220,
    render: (row) =>
      h('div', { class: 'cell-stack' }, [
        h('span', { class: 'muted' }, row.subject.type),
        h('span', { class: 'strong' }, row.subject.label),
      ]),
  },
  {
    key: 'changes',
    title: '改了什么',
    width: 180,
    render: (row) =>
      row.level === 'notice' && row.changes !== null
        ? h('span', { class: 'notice-text' }, changeSummary(row))
        : h('span', { class: 'muted' }, changeSummary(row)),
  },
  {
    key: 'ip',
    title: 'IP',
    width: 122,
    render: (row) => h('span', { class: 'muted mono' }, row.ip),
  },
  {
    key: 'actions',
    title: '',
    width: 84,
    fixed: 'right',
    render: (row) =>
      h(
        NButton,
        {
          size: 'tiny',
          quaternary: true,
          disabled: row.changes === null,
          onClick: () => openDetail(row),
        },
        { default: () => (row.changes === null ? '无差异' : '查看差异') },
      ),
  },
])

/**
 * 给重点行挂一个类名 —— 列表左侧那道金色竖条靠它。
 *
 * 为什么不用 `row-class-name`：那是 Naive 的旧属性，`row-props` 才是现在的方式，
 * 而且它同时能挂别的属性（以后要"点击整行打开抽屉"也用同一个口子）。
 */
function rowProps(row: AuditLogItem) {
  return { class: row.level === 'notice' ? 'row-notice' : '' }
}

/** 当前筛选条件下的重点数（不是全局的数）—— 与顶部那行的全局汇总不是一回事 */
const filteredNoticeCount = computed(() => filtered.value.filter((log) => log.level === 'notice').length)
</script>

<template>
  <section class="module">
    <header class="head">
      <div class="head__main">
        <h1 class="title">
          审计
          <n-tag size="tiny" :bordered="false" round class="demo-tag">演示数据</n-tag>
        </h1>
        <p class="lead">
          谁在什么时候对什么做了什么。查看与新增是<b>普通记录</b>；
          <b>修改、删除、登录失败、权限变更</b>标为<b>重点标记</b>，左侧有金色竖条。
        </p>
      </div>
    </header>

    <!--
      ── 沉默提醒 ──
      ⚠️ **刻意做成一行、不弹窗、不遮挡**：审计是"回头查"的场景，
        实时弹窗只会打断正在做的事。点它才只看重点那批。
    -->
    <button class="whisper" type="button" @click="showNoticeOnly">
      <span class="whisper__dot" aria-hidden="true" />
      <span class="whisper__text">
        今天有 <b>{{ NOTICE_SUMMARY.updated }}</b> 处修改、
        <b>{{ NOTICE_SUMMARY.deleted }}</b> 处删除、
        <b>{{ NOTICE_SUMMARY.loginFailed }}</b> 次登录失败
      </span>
      <span class="whisper__go">只看重点标记 ›</span>
    </button>

    <!-- ── 检索栏 + 级别切换 ────────────────────────────────── -->
    <div class="toolbar">
      <div class="seg">
        <button
          class="seg__btn"
          type="button"
          :class="{ 'is-on': level === 'all' }"
          @click="level = 'all'; resetPage()"
        >
          全部
          <span class="seg__n">{{ AUDIT_LOGS.length }}</span>
        </button>
        <button
          class="seg__btn"
          type="button"
          :class="{ 'is-on': level === 'notice' }"
          @click="level = 'notice'; resetPage()"
        >
          重点标记
          <span class="seg__n seg__n--notice">{{ NOTICE_COUNT }}</span>
        </button>
      </div>

      <n-select
        v-model:value="action"
        class="filter filter--action"
        size="small"
        :options="actionOptions"
        @update:value="resetPage"
      />

      <n-select
        v-model:value="subjectType"
        class="filter filter--subject"
        size="small"
        :options="subjectOptions"
        @update:value="resetPage"
      />

      <n-input
        v-model:value="keyword"
        class="filter filter--kw"
        size="small"
        placeholder="搜操作人 / 对象 / IP"
        clearable
        @keyup.enter="resetPage"
        @clear="resetPage"
      />

      <n-button size="small" quaternary @click="resetPage">查询</n-button>

      <span class="count">
        共 {{ total }} 条
        <template v-if="level === 'all' && filteredNoticeCount > 0">
          · 其中重点 {{ filteredNoticeCount }}
        </template>
      </span>
    </div>

    <!-- ── 日志表 ───────────────────────────────────────────── -->
    <n-data-table
      :columns="columns"
      :data="pageItems"
      :bordered="false"
      :single-line="false"
      :row-key="(row: AuditLogItem) => row.id"
      :row-props="rowProps"
      size="small"
      :max-height="560"
    />

    <div v-if="total > 0" class="pager">
      <n-pagination
        v-model:page="page"
        :page-size="pageSize"
        :item-count="total"
        :page-sizes="[10, 20, 50, 100]"
        show-size-picker
        @update:page-size="onPageSizeChange"
      />
    </div>

    <p v-else class="empty">没有符合条件的记录。</p>

    <!-- ⚠️ 这里用 <b> 而不是 Markdown 的 ** —— 模板里的 ** 会被原样渲染成星号 -->
    <p class="footnote">
      本页为<b>演示数据</b>：日志是临时生成的，不代表真实操作记录；分页为前端切片（不发请求）。
      真实的审计写入点与查询接口由后端工具链实现。
    </p>

    <!-- ── 差异抽屉 ─────────────────────────────────────────── -->
    <n-drawer v-model:show="detailOpen" :width="560" placement="right">
      <n-drawer-content title="改动详情" closable>
        <div v-if="detail" class="detail">
          <div class="detail__head">
            <span class="detail__who">{{ detail.actor.name }}</span>
            <span class="detail__verb">{{ ACTION_META[detail.action].label }}</span>
            <span class="detail__what">{{ detail.subject.type }}「{{ detail.subject.label }}」</span>
          </div>

          <dl class="detail__list">
            <div class="detail__row">
              <dt>时间</dt>
              <dd>{{ timeText(detail.created_at) }}（{{ relativeTime(detail.created_at) }}）</dd>
            </div>
            <div class="detail__row">
              <dt>IP</dt>
              <dd class="mono">{{ detail.ip }}</dd>
            </div>
            <div class="detail__row">
              <dt>级别</dt>
              <dd>
                <span :class="detail.level === 'notice' ? 'notice-text' : 'muted'">
                  {{ detail.level === 'notice' ? '重点标记' : '普通记录' }}
                </span>
              </dd>
            </div>
          </dl>

          <div class="diff">
            <span class="diff__label">改动前后</span>

            <table v-if="detail.changes && detail.changes.length > 0" class="diff__table">
              <thead>
                <tr>
                  <th>字段</th>
                  <th>改动前</th>
                  <th>改动后</th>
                </tr>
              </thead>
              <tbody>
                <!-- ⚠️ 全部走文本插值，绝不用 v-html —— 见脚本顶部的安全说明 -->
                <tr v-for="change in detail.changes" :key="change.field">
                  <td class="diff__field">{{ change.field }}</td>
                  <td class="diff__before">{{ change.before }}</td>
                  <td class="diff__after">{{ change.after }}</td>
                </tr>
              </tbody>
            </table>

            <p v-else class="muted">这条记录没有字段级差异（查看 / 登录类动作本来就不产生差异）。</p>
          </div>
        </div>
      </n-drawer-content>
    </n-drawer>
  </section>
</template>

<style scoped>
.module {
  max-width: 1320px;
}

/* ── 页头 ───────────────────────────────────────────────────────── */

.head {
  margin-bottom: 14px;
}

.title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 20px;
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
  margin-top: 6px;
  font-size: 12.5px;
  line-height: 1.7;
  color: #8b93a7;
}

/* ── 沉默提醒（金色，一行，不打断） ─────────────────────────────── */

.whisper {
  display: flex;
  align-items: center;
  gap: 9px;
  width: 100%;
  margin-bottom: 12px;
  padding: 9px 14px;
  border: 1px solid rgba(242, 209, 141, 0.3);
  border-radius: 8px;
  background: rgba(242, 209, 141, 0.07);
  color: #f2d18d;
  font-size: 12.5px;
  text-align: left;
  cursor: pointer;
  transition: background-color 0.16s ease, border-color 0.16s ease;
}

.whisper:hover {
  border-color: rgba(242, 209, 141, 0.55);
  background: rgba(242, 209, 141, 0.13);
}

.whisper:focus-visible {
  outline: 1px solid rgba(242, 209, 141, 0.7);
  outline-offset: 2px;
}

.whisper__dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #f2d18d;
  flex: none;
}

.whisper__text b {
  font-size: 14px;
  font-weight: 600;
}

.whisper__go {
  margin-left: auto;
  font-size: 12px;
  opacity: 0.8;
}

/* ── 检索栏 ─────────────────────────────────────────────────────── */

.toolbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
}

.seg {
  display: flex;
  gap: 2px;
  padding: 2px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 7px;
  background: #0a0c15;
}

.seg__btn {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 4px 11px;
  border: none;
  border-radius: 5px;
  background: transparent;
  color: #a9b1c6;
  font-size: 12px;
  cursor: pointer;
  transition: background-color 0.16s ease, color 0.16s ease;
}

.seg__btn:hover {
  color: #e9ecf5;
}

.seg__btn.is-on {
  background: rgba(110, 231, 255, 0.16);
  color: #6ee7ff;
}

.seg__n {
  padding: 0 6px;
  border-radius: 99px;
  background: rgba(255, 255, 255, 0.08);
  font-size: 10.5px;
  line-height: 16px;
}

.seg__n--notice {
  background: rgba(242, 209, 141, 0.18);
  color: #f2d18d;
}

.filter {
  flex: none;
}

.filter--action {
  width: 130px;
}

.filter--subject {
  width: 120px;
}

.filter--kw {
  width: 210px;
}

.count {
  margin-left: auto;
  font-size: 12px;
  color: #7c849b;
}

/* ── 分页与脚注 ─────────────────────────────────────────────────── */

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}

.empty {
  padding: 40px 0;
  text-align: center;
  font-size: 13px;
  color: #7c849b;
}

.footnote {
  margin-top: 14px;
  font-size: 11.5px;
  line-height: 1.8;
  color: #7c849b;
}

/* ── 抽屉 ───────────────────────────────────────────────────────── */

.detail {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.detail__head {
  display: flex;
  align-items: baseline;
  flex-wrap: wrap;
  gap: 6px;
  font-size: 13px;
}

.detail__who {
  color: #e9ecf5;
}

.detail__verb {
  color: #7c849b;
}

.detail__what {
  color: #a9b1c6;
}

.detail__list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
}

.detail__row {
  display: flex;
  gap: 12px;
  font-size: 12.5px;
}

.detail__row dt {
  flex: none;
  width: 60px;
  color: #7c849b;
}

.detail__row dd {
  margin: 0;
  min-width: 0;
  color: #d5dbe8;
}

.diff__label {
  font-size: 12px;
  color: #7c849b;
}

.diff__table {
  width: 100%;
  margin-top: 8px;
  border-collapse: collapse;
  font-size: 12px;
  table-layout: fixed;
}

.diff__table th {
  padding: 6px 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.1);
  color: #7c849b;
  font-weight: 500;
  text-align: left;
}

.diff__table td {
  padding: 7px 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  vertical-align: top;
  word-break: break-word;
}

.diff__field {
  width: 26%;
  font-family: ui-monospace, Consolas, monospace;
  color: #8beeff;
}

/* 改动前的旧值压暗、加删除线；改动后的新值提亮 —— 一眼看出"变了什么" */
.diff__before {
  width: 37%;
  color: #7c849b;
  text-decoration: line-through;
  text-decoration-color: rgba(255, 143, 143, 0.5);
}

.diff__after {
  width: 37%;
  color: #e9ecf5;
}

.notice-text {
  color: #f2d18d;
}

/* ── 表格内部（render 出来的元素与行类名，scoped 命中不到，用 :deep） ── */

:deep(.cell-stack) {
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 0;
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

/*
 * 重点标记那道金色竖条。
 * 用 inset box-shadow 而不是 border-left —— border 会把单元格内容顶偏一格，
 * 而 box-shadow 是画在里面的，不影响任何布局。
 */
:deep(.row-notice td:first-child) {
  box-shadow: inset 3px 0 0 #f2d18d;
}

.mono {
  font-family: ui-monospace, Consolas, monospace;
}

@media (prefers-reduced-motion: reduce) {
  .whisper,
  .seg__btn {
    transition: none;
  }
}
</style>
