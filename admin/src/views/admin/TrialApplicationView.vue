<script setup lang="ts">
import { computed, h, onMounted, ref } from 'vue'
import {
  NButton,
  NDataTable,
  NSelect,
  NTag,
  NAlert,
  NBadge,
  NPagination,
  type DataTableColumns,
  type SelectOption,
} from 'naive-ui'
import {
  fetchTrialApplications,
  kindText,
  statusText,
  statusTone,
  timeText,
  type TrialApplicationItem,
} from '@/api/trialApplications'
import { TONE_COLORS } from '@/types/user'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-trial' })

/**
 * 资格申请（模块 14 R17 的会员申请 + 本轮补的后台读接口）。
 *
 * 用户点名的"**试用申请在后台做好通知**"就是这一页：
 *   顶部那个红点（`pending_count`）**恒等于待处理申请数**，且**不随筛选变化** ——
 *   它表达的是"还有多少活没干"，切了筛选就变的话它就不是通知了。
 *
 * ⚠️ **本页只有读**：通过 / 拒绝**刻意没做** —— 那是会**发资格**的决定性动作，
 *    比"改个昵称"重得多。按"安全统一设计"的要求（core/docs/security.md 第六节），
 *    它与用户写接口那批一起做：独立权限点 + 服务端二次确认 + 审计留痕。
 *    所以这里**不摆**那两个按钮 —— 摆上去点不了比不摆更糟。
 *
 * 权限：后端挂 `product.read`（能看产品域即可，不必给 `user.read`）。
 */

const loading = ref(false)
const items = ref<TrialApplicationItem[]>([])
const total = ref(0)
const page = ref(1)
const pageSize = ref(20)
const status = ref<string>('')
/** 后台红点 —— 待处理总数，**与 `status` 筛选无关** */
const pendingCount = ref(0)
const loadError = ref('')

const statusOptions: SelectOption[] = [
  { label: '全部状态', value: '' },
  { label: '待处理', value: 'pending' },
  { label: '已通过', value: 'approved' },
  { label: '已拒绝', value: 'rejected' },
]

/** 拉一页（筛选与分页都发给后端 —— 申请量会累积，不像用户那样能一次拉完） */
async function load() {
  loading.value = true
  loadError.value = ''

  try {
    const result = await fetchTrialApplications({
      status: status.value || undefined,
      page: page.value,
      perPage: pageSize.value,
    })

    items.value = result.items
    total.value = result.total
    pendingCount.value = result.pendingCount
  } catch (caught) {
    items.value = []
    total.value = 0
    loadError.value = (caught as { message?: string })?.message ?? '申请列表加载失败'
  } finally {
    loading.value = false
  }
}

onMounted(load)

/** 切筛选要**回到第 1 页** —— 否则在第 5 页切到一个只有 1 页的筛选，会看到空列表 */
function onStatusChange() {
  page.value = 1
  load()
}

function onPageChange(next: number) {
  page.value = next
  load()
}

const columns = computed<DataTableColumns<TrialApplicationItem>>(() => [
  {
    title: '申请人',
    key: 'name',
    width: 150,
    render: (row) => h('div', { class: 'who' }, [
      h('b', null, row.name),
      h('span', { class: 'who__id' }, row.user_id === null ? '账号已删除' : `#${row.user_id}`),
    ]),
  },
  {
    title: '联系方式',
    key: 'contact',
    width: 230,
    // 运营要联系他 —— 这是这张表存在的目的，所以电话与邮箱都直接列出来
    render: (row) => h('div', { class: 'contact' }, [
      h('span', null, row.phone),
      h('span', { class: 'contact__mail' }, row.email),
    ]),
  },
  {
    title: '类型',
    key: 'kind',
    width: 110,
    render: (row) => kindText(row.kind),
  },
  {
    title: '平台 / 规模',
    key: 'platform',
    width: 150,
    render: (row) => h('div', { class: 'contact' }, [
      h('span', null, row.platform),
      h('span', { class: 'contact__mail' }, row.scale || '—'),
    ]),
  },
  {
    title: '备注',
    key: 'note',
    // 申请人自己写的一段话，往往是判断的关键（他到底想干什么）
    render: (row) => row.note || h('span', { class: 'dim' }, '—'),
  },
  {
    title: '提交时间',
    key: 'created_at',
    width: 150,
    render: (row) => timeText(row.created_at),
  },
  {
    title: '状态',
    key: 'status',
    width: 100,
    render: (row) => {
      const tone = statusTone(row.status)
      const colors = TONE_COLORS[tone]

      return h(
        NTag,
        { size: 'small', bordered: true, color: { color: colors.color, textColor: colors.textColor, borderColor: colors.borderColor } },
        { default: () => statusText(row.status) },
      )
    },
  },
])
</script>

<template>
  <section class="module">
    <header class="head">
      <div class="head__main">
        <h1 class="title">
          资格申请
          <!--
            红点：待处理数。**与下面的筛选无关** ——
            它表达"还有多少活没干"，切筛选就变的话它就不是通知了。
          -->
          <n-badge v-if="pendingCount > 0" :value="pendingCount" :max="99" class="badge" />
        </h1>
        <p class="lead">
          官网「测试资格申请」提交上来的都在这里。按提交时间倒序 —— 先处理排得最久的。
        </p>
      </div>

      <div class="filters">
        <n-select
          v-model:value="status"
          class="filter"
          :options="statusOptions"
          @update:value="onStatusChange"
        />
      </div>
    </header>

    <!-- 没有权限 / 加载失败：把后端那句话显示出来，别让表格空着让人以为没数据 -->
    <n-alert v-if="loadError" type="warning" class="alert" :bordered="false">
      {{ loadError }}
    </n-alert>

    <!--
      ⚠️ 本页**只有读**：通过 / 拒绝没做（会发资格的决定性动作，要配权限点 + 二次确认 + 审计）。
      所以这里说明一句，免得运营以为是漏做了。
    -->
    <p v-if="pendingCount > 0" class="note">
      待处理 {{ pendingCount }} 条。通过 / 拒绝要等「安全统一设计」那批做完（那时会带上二次确认与操作留痕）。
    </p>

    <n-data-table
      class="table"
      :columns="columns"
      :data="items"
      :loading="loading"
      :bordered="false"
      :single-line="false"
      :row-key="(row: TrialApplicationItem) => row.id"
      size="small"
    />

    <div v-if="total > pageSize" class="pager">
      <n-pagination
        :page="page"
        :page-size="pageSize"
        :item-count="total"
        @update:page="onPageChange"
      />
    </div>

    <p v-else-if="!loading && items.length === 0 && !loadError" class="empty">
      还没有申请。
    </p>
  </section>
</template>

<style scoped>
.module {
  max-width: 1180px;
}

.head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 20px;
  margin-bottom: 18px;
}

.title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 20px;
  font-weight: 600;
}

.badge {
  margin-top: 2px;
}

.lead {
  margin-top: 6px;
  font-size: 12.5px;
  line-height: 1.7;
  color: #8b93a7;
}

.filters {
  display: flex;
  gap: 10px;
}

.filter {
  width: 140px;
}

.alert,
.note {
  margin-bottom: 14px;
}

.note {
  font-size: 12px;
  color: #8b93a7;
}

.table {
  --n-td-color: transparent;
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 14px;
}

.empty {
  margin-top: 18px;
  font-size: 13px;
  color: #8b93a7;
}

/* 表格里的两行式单元格：上面是主要的，下面是补充的 */
.who,
.contact {
  display: flex;
  flex-direction: column;
  line-height: 1.5;
}

.who__id,
.contact__mail {
  font-size: 11.5px;
  color: #8b93a7;
}

.dim {
  color: #8b93a7;
}
</style>
