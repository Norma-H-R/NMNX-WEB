<script setup lang="ts">
import { computed, h, onMounted, ref } from 'vue'
import {
  NButton,
  NDataTable,
  NDatePicker,
  NForm,
  NFormItem,
  NInput,
  NModal,
  NPopconfirm,
  NRadioButton,
  NRadioGroup,
  NSelect,
  NTag,
  useMessage,
  type SelectOption,
} from 'naive-ui'
import { ApiError } from '@/api/client'
import { hasPermission } from '@/api/permissions'
import {
  AUDIENCE_HINT,
  AUDIENCE_LABEL,
  LEVEL_LABEL,
  STATUS_LABEL,
  createAnnouncement,
  deleteAnnouncement,
  fetchAnnouncement,
  fetchAnnouncements,
  publishAnnouncement,
  updateAnnouncement,
  type AnnouncementAudience,
  type AnnouncementItem,
  type AnnouncementLevel,
  type AnnouncementStatus,
} from '@/api/announcements'

/**
 * 公告管理。
 *
 * ⚠️ **这个组件是新建的，之前公告复用的是 `PostManager`**（把公告当成
 *    `category = notice` 的文章）。那是实现取巧 —— 后果是公告拿不到它的
 *    三个专有能力：**受众、展示窗口、级别**。
 *
 * 与 `PostManager` 的三处关键差别：
 *
 *   1. **有受众**（`audience`）—— 决定这条公告进官网哪条通道。
 *      这是本次唯一"文章没有、只有公告有"的必填语义字段。
 *   2. **有展示窗口**（`starts_at` / `ends_at`）—— 都可以不填。
 *      "双十一活动只在某段时间挂出来"就靠它。
 *   3. **有级别**（`level`）—— 只决定前端配色。
 *
 * 沿用 `PostManager` 已验证的两个做法：
 *
 *   · **"改内容"与"改可见性"是两个动作**：编辑表单里**没有 status 字段**，
 *     发布走列表上的独立按钮（对应 `notice.publish`）。
 *     否则有 `notice.edit` 的人就能绕过发布权限。
 *   · **正文用 rich text 编辑器**，产出 HTML。这里为了不引入对
 *     `ArticleEditor` 的耦合，先用一个多行输入框收 HTML ——
 *     ⚠️ **这是一个待办**：正式上线前要换成与文章同一个 TipTap 编辑器
 *     （见 core/docs/modules/02-content.md 的"给 admin 的要求"第 2 条）。
 *     换的时候只动这一个 NInput 的标签块，其余逻辑不用改。
 */

const props = withDefaults(
  defineProps<{
    /** 预留：以后想按受众固定筛选某个页签时用 */
    audience?: AnnouncementAudience | ''
  }>(),
  { audience: '' },
)

const message = useMessage()

// ── 权限 ──────────────────────────────────────────────────────────────

const canCreate = computed(() => hasPermission('notice.create'))
const canEdit = computed(() => hasPermission('notice.edit'))
const canPublish = computed(() => hasPermission('notice.publish'))
const canDelete = computed(() => hasPermission('notice.delete'))

// ── 列表 ──────────────────────────────────────────────────────────────

const loading = ref(false)
const items = ref<AnnouncementItem[]>([])
const status = ref<AnnouncementStatus | ''>('')

const statusOptions: SelectOption[] = [
  { label: '全部状态', value: '' },
  { label: '已发布', value: 'published' },
  { label: '草稿', value: 'draft' },
  { label: '已下架', value: 'hidden' },
]

const STATUS_TAG: Record<AnnouncementStatus, 'default' | 'success' | 'warning'> = {
  draft: 'default',
  published: 'success',
  hidden: 'warning',
}

const LEVEL_TAG: Record<AnnouncementLevel, 'default' | 'warning' | 'error'> = {
  info: 'default',
  warning: 'warning',
  critical: 'error',
}

/**
 * 受众 —— **字段缺失时兜底成 `site`**。
 *
 * ⚠️ 后端还没补 `audience` 列（见 `BACKEND-TODO-announcement.md`），
 *    所以现在拿到的**一定是 undefined**。
 *    这里必须兜底，不能直接 `item.audience === 'site'` ——
 *    那样字段缺失时会静默判成"不是全站"，列表标签就全错了。
 *
 *    兜底到 `site` 的理由与官网一致：弹窗会打断人，宁可当全站。
 */
function audienceOf(item: AnnouncementItem): AnnouncementAudience {
  return item.audience ?? 'site'
}

async function load() {
  loading.value = true

  try {
    const res = await fetchAnnouncements({ status: status.value })
    items.value = res.items
  } catch (err) {
    message.error(err instanceof ApiError ? err.message : '公告列表加载失败')
  } finally {
    loading.value = false
  }
}

onMounted(load)

// ── 编辑 ──────────────────────────────────────────────────────────────

const show = ref(false)
const editingId = ref<number | null>(null)
const saving = ref(false)

/** 表单。日期走时间戳（NDatePicker 的 v-model 是 number | null） */
const form = ref({
  title: '',
  body_html: '',
  audience: 'site' as AnnouncementAudience,
  level: 'info' as AnnouncementLevel,
  startsAt: null as number | null,
  endsAt: null as number | null,
})

const isEdit = computed(() => editingId.value !== null)

function reset() {
  form.value = {
    title: '',
    body_html: '',
    audience: 'site',
    level: 'info',
    startsAt: null,
    endsAt: null,
  }
}

/** 时间戳 → ISO 字符串；空值传 null（后端收 null = 立刻生效 / 永不结束） */
const toIso = (ts: number | null) => (ts === null ? null : new Date(ts).toISOString())

/** 后端给的是 ISO，转回时间戳给日期选择器 */
const toTs = (iso: string | null) => (iso ? new Date(iso).getTime() : null)

async function openCreate() {
  reset()
  editingId.value = null
  show.value = true
}

async function openEdit(row: AnnouncementItem) {
  reset()
  editingId.value = row.id
  show.value = true

  try {
    /*
     * ⚠️ **必须重新取详情**，不能拿列表那一行。
     *    列表接口刻意不带正文 —— 直接回填的话编辑器是空的，
     *    运营一保存就把正文清空（**丢数据**，见 coordination.md 的 A-2）。
     */
    const full = await fetchAnnouncement(row.id)

    form.value = {
      title: full.title,
      body_html: full.body_html ?? '',
      audience: audienceOf(full),
      level: full.level,
      startsAt: toTs(full.starts_at),
      endsAt: toTs(full.ends_at),
    }
  } catch (err) {
    message.error(err instanceof ApiError ? err.message : '公告内容读取失败')
    show.value = false
  }
}

async function save() {
  if (!form.value.title.trim()) {
    message.warning('标题不能为空')
    return
  }

  if (!form.value.body_html.trim()) {
    message.warning('正文不能为空')
    return
  }

  if (form.value.startsAt !== null && form.value.endsAt !== null
    && form.value.endsAt < form.value.startsAt) {
    message.warning('结束时间不能早于开始时间，否则公告永远不会展示')
    return
  }

  saving.value = true

  try {
    const payload = {
      title: form.value.title.trim(),
      body_html: form.value.body_html,
      audience: form.value.audience,
      level: form.value.level,
      starts_at: toIso(form.value.startsAt),
      ends_at: toIso(form.value.endsAt),
    }

    if (editingId.value === null) {
      await createAnnouncement(payload)
      message.success('已保存为草稿 —— 想让它上线要点「发布」')
    } else {
      await updateAnnouncement(editingId.value, payload)
      message.success('已保存')
    }

    show.value = false
    await load()
  } catch (err) {
    message.error(err instanceof ApiError ? err.message : '保存失败')
  } finally {
    saving.value = false
  }
}

async function doPublish(row: AnnouncementItem) {
  try {
    await publishAnnouncement(row.id)
    message.success('已发布')
    await load()
  } catch (err) {
    message.error(err instanceof ApiError ? err.message : '发布失败')
  }
}

async function doDelete(row: AnnouncementItem) {
  try {
    await deleteAnnouncement(row.id)
    message.success('已删除')
    await load()
  } catch (err) {
    message.error(err instanceof ApiError ? err.message : '删除失败')
  }
}

// ── 表格列 ──────────────────────────────────────────────────────────────

const columns = computed(() => [
  {
    title: '标题',
    key: 'title',
    minWidth: 240,
    render: (row: AnnouncementItem) => row.title,
  },
  {
    title: '受众',
    key: 'audience',
    width: 110,
    render: (row: AnnouncementItem) => {
      const a = audienceOf(row)

      return h(
        NTag,
        { size: 'small', type: a === 'site' ? 'info' : 'default', bordered: false },
        { default: () => AUDIENCE_LABEL[a] },
      )
    },
  },
  {
    title: '级别',
    key: 'level',
    width: 90,
    render: (row: AnnouncementItem) =>
      h(NTag, { size: 'small', type: LEVEL_TAG[row.level], bordered: false }, {
        default: () => LEVEL_LABEL[row.level],
      }),
  },
  {
    title: '展示窗口',
    key: 'window',
    width: 190,
    render: (row: AnnouncementItem) => {
      // 都不填 = 立刻生效、永不结束 —— 这是最常见的情况，直接说白
      if (!row.starts_at && !row.ends_at) return '长期有效'

      const f = (iso: string | null) => (iso ? iso.slice(0, 10) : '不限')

      return `${f(row.starts_at)} ~ ${f(row.ends_at)}`
    },
  },
  {
    title: '状态',
    key: 'status',
    width: 90,
    render: (row: AnnouncementItem) =>
      h(NTag, { size: 'small', type: STATUS_TAG[row.status], bordered: false }, {
        default: () => STATUS_LABEL[row.status],
      }),
  },
  {
    title: '操作',
    key: 'actions',
    width: 210,
    render: (row: AnnouncementItem) => {
      const btns = []

      if (canEdit.value) {
        btns.push(
          h(NButton, { size: 'small', quaternary: true, onClick: () => openEdit(row) }, {
            default: () => '编辑',
          }),
        )
      }

      // 已发布的就不用再发布了 —— 按钮放出来只会让人以为能重复发
      if (canPublish.value && row.status !== 'published') {
        btns.push(
          h(
            NPopconfirm,
            { onPositiveClick: () => doPublish(row) },
            {
              trigger: () =>
                h(NButton, { size: 'small', quaternary: true, type: 'primary' }, {
                  default: () => '发布',
                }),
              default: () => '发布后官网立刻可见，确认？',
            },
          ),
        )
      }

      if (canDelete.value) {
        btns.push(
          h(
            NPopconfirm,
            { onPositiveClick: () => doDelete(row) },
            {
              trigger: () =>
                h(NButton, { size: 'small', quaternary: true, type: 'error' }, {
                  default: () => '删除',
                }),
              default: () => '删除后不可恢复，确认？',
            },
          ),
        )
      }

      return btns
    },
  },
])
</script>

<template>
  <div class="am">
    <header class="am__bar">
      <NSelect
        v-model:value="status"
        :options="statusOptions"
        size="small"
        style="width: 130px"
        @update:value="load"
      />

      <span class="am__spacer" />

      <NButton v-if="canCreate" size="small" type="primary" @click="openCreate">
        新建公告
      </NButton>
    </header>

    <!--
      后端提示：audience 字段还没落地时，这条说明能避免运营困惑
      ——"我选了受众怎么没生效"。
    -->
    <p v-if="items.length && items.every((i) => i.audience === undefined)" class="am__warn">
      ⚠️ 后端还没有「受众」字段（见 <code>BACKEND-TODO-announcement.md</code>），
      所以现在所有公告都会被官网当成<strong>全站公告</strong>处理。
      字段补上后这一页会自动开始生效，不用改代码。
    </p>

    <NDataTable
      :columns="columns"
      :data="items"
      :loading="loading"
      :bordered="false"
      :row-key="(row: AnnouncementItem) => row.id"
      size="small"
    />

    <!-- 新建 / 编辑用同一个弹窗 -->
    <NModal v-model:show="show" preset="card" :title="isEdit ? '编辑公告' : '新建公告'" style="max-width: 620px">
      <NForm label-placement="top">
        <NFormItem label="标题">
          <NInput v-model:value="form.title" placeholder="一句话说清这条公告要传达什么" maxlength="200" />
        </NFormItem>

        <NFormItem label="受众">
          <NRadioGroup v-model:value="form.audience">
            <NRadioButton value="site">{{ AUDIENCE_LABEL.site }}</NRadioButton>
            <NRadioButton value="member">{{ AUDIENCE_LABEL.member }}</NRadioButton>
          </NRadioGroup>
          <p class="am__hint">{{ AUDIENCE_HINT[form.audience] }}</p>
        </NFormItem>

        <NFormItem label="级别">
          <NRadioGroup v-model:value="form.level">
            <NRadioButton value="info">{{ LEVEL_LABEL.info }}</NRadioButton>
            <NRadioButton value="warning">{{ LEVEL_LABEL.warning }}</NRadioButton>
            <NRadioButton value="critical">{{ LEVEL_LABEL.critical }}</NRadioButton>
          </NRadioGroup>
          <p class="am__hint">只决定前端配色，不影响展示位置</p>
        </NFormItem>

        <NFormItem label="展示窗口">
          <div class="am__range">
            <NDatePicker v-model:value="form.startsAt" type="datetime" clearable placeholder="开始（留空=立刻）" />
            <span class="am__tilde">~</span>
            <NDatePicker v-model:value="form.endsAt" type="datetime" clearable placeholder="结束（留空=永不）" />
          </div>
          <p class="am__hint">两个都不填 = 立刻生效、一直挂着</p>
        </NFormItem>

        <NFormItem label="正文（HTML）">
          <NInput
            v-model:value="form.body_html"
            type="textarea"
            :rows="7"
            placeholder="<p>正文内容…</p>"
          />
          <!--
            ⚠️ 待办：这里用多行输入框收 HTML 是**临时方案**。
            正式上线前要换成与文章同一个 TipTap 编辑器
            （见 core/docs/modules/02-content.md「给 admin 的要求」第 2 条）。
          -->
          <p class="am__hint">
            ⚠️ 暂用 HTML 文本输入（待换成与文章同一个富文本编辑器）。支持贴链接。
          </p>
        </NFormItem>
      </NForm>
    </NModal>
  </div>
</template>

<style scoped>
.am__bar {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 14px;
}

.am__spacer {
  flex: 1;
}

.am__warn {
  margin: 0 0 12px;
  padding: 9px 13px;
  border: 1px solid rgba(248, 184, 3, 0.35);
  border-radius: 8px;
  background: rgba(248, 184, 3, 0.08);
  font-size: 12.5px;
  line-height: 1.7;
  color: #d8b062;
}

.am__warn code {
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(0, 0, 0, 0.3);
  font-size: 12px;
}

.am__hint {
  margin: 6px 0 0;
  font-size: 12px;
  line-height: 1.6;
  opacity: 0.6;
}

.am__range {
  display: flex;
  align-items: center;
  gap: 8px;
}

.am__tilde {
  opacity: 0.5;
}
</style>
