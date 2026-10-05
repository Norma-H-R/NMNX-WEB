<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue'
import {
  createComment,
  currentMemberId,
  deleteComment,
  fetchPublicComments,
  reactToComment,
  type Comment,
  type CommentReaction,
} from '~/composables/useComments'
import { useAccount } from '~/composables/useAccount'
import { ApiError } from '~/composables/useApi'
import CommentNode from '~/components/comment/CommentNode.vue'

/**
 * 评论区（**插件主入口**）—— 挂到任何对象下面。
 *
 * ⚠️ 业务侧只需要传两个 props：`targetType` / `targetId`，**不认识"博客"这个词**。
 *    论坛、文章详情将来都只是换一个 `targetType` 再插一次，代码一行不用改。
 *    （见 core/docs/modules/10-blog.md 决策 9）
 *
 * 视觉照 Reddit：一行 `排序 [最佳▾] + [⌕ 搜索评论]` 工具条；每条评论左侧一条
 * **线程线**把它的整棵子树框住，子评论再画自己的线 —— 层级全靠它，不靠缩进标记。
 *
 * ⚠️ 递归靠**自引用组件名**（`<CommentThread>` 出现在自己的模板里），
 *    Vue 靠文件名解析，不需要 `export default { name }`；
 *    这里也**不能**再写第二个 `<script>` 块 —— 那会把 setup 的属性收进 `$setup`，
 *    父级传 `nodes` 就会失效。
 *
 * 两个配合递归用的 props：
 *   · `nodes`     —— 子层直接传子树；**顶层不传**，由 `targetType/targetId` 自己取
 *   · `isChild`   —— 告诉渲染"我现在是某一层的子树"（决定要不要画工具条、线）
 */

const props = withDefaults(
  defineProps<{
    /** 目标类型：`blog` / `forum_post` / `article`… */
    targetType?: string
    targetId?: number
    /** 子层传入的子树；顶层留空 */
    nodes?: Comment[]
    /** 是不是子层（由父层显式传，避免用 nodes 反推） */
    isChild?: boolean
    /** 最多渲染几层 */
    maxDepth?: number
  }>(),
  { targetType: '', targetId: 0, nodes: undefined, isChild: false, maxDepth: 6 },
)

type Kind = 'like' | 'dislike' | 'favorite'

const emit = defineEmits<{
  (e: 'react', node: Comment, kind: Kind): void
  (e: 'reply', node: Comment): void
  /**
   * 评论总数变了（发表 / 删除后）。
   *
   * 为什么要有这个：父页面上印着"多少条评论"，而那个数字来自**列表接口的快照** ——
   * 用户在详情页发完一条，那块数字还是旧的，得刷新页面才变。
   * 由评论树把最新的总数抛上去，父页面就能就地更新。
   *
   * 只在**顶层**抛（子层实例是递归出来的，抛上去会按层数重复计数）。
   */
  (e: 'count', n: number): void
}>()

// ---------------------------------------------------------------------------
// 数据：顶层自己取；子层用父级给的
// ---------------------------------------------------------------------------
/*
 * 数据：顶层**从接口取**（`fetchPublicComments`），子层用父级给的 `nodes`。
 *
 * 两个刻意的写法：
 *   1. `useAsyncData` **无条件调用** —— 它是组合式函数，有条件地调会破坏 hook 顺序；
 *      而这个组件是**递归**的，问题会被放大。所以"子层"的 fetcher 直接返回空数组，
 *      不发请求（key 含 target，同一个目标的多层实例共用一个请求）。
 *   2. `own` 仍然是**可写的 ref**，数据到了再填进去 ——
 *      原有的"发言后本地插入一条"逻辑依赖它可写，换成 computed 就全废了。
 */
const { data: fetched } = await useAsyncData(
  () => `comments:${props.targetType}:${props.targetId}`,
  () => (props.nodes === undefined && props.targetType !== ''
    ? fetchPublicComments(props.targetType, props.targetId)
    : Promise.resolve([] as Comment[])),
)

const own = ref<Comment[]>([])

watch(fetched, (value) => { own.value = value ?? [] }, { immediate: true })

const items = computed(() => props.nodes ?? own.value)

/*
 * 登录态与令牌：评论的写操作**全都要登录**，未登录时不该发请求（只会拿 401）。
 * 这里只在**顶层**用（子层不重复持有状态，交互一律冒泡到顶层处理）。
 */
const { logged, token } = useAccount()

/** 当前这条评论能不能由我删（后端也判，这里只决定按钮显不显示） */
const canDelete = (node: Comment): boolean => logged.value && node.user.id === currentMemberId()

/**
 * 在评论树里按 id 找到一条评论（含子孙）。
 *
 * 为什么需要它：发评论成功后要拿服务端返回的真实评论**替换**掉本地那条临时条目，
 * 而"临时条目"和"真实评论"的 id 不同（临时的是 `Date.now()`），
 * 所以替换时得先按临时 id 定位到它在树里的位置。
 *
 * 边界/注意：
 *   `own.value` 是**当前这一层**的数据 —— 顶层组件里它就是整棵树（因为子层是
 *   同一个 `own` 里的子数组）。所以替换操作只在**顶层**做，子层收到的 `nodes` 是
 *   同一个数组的引用，改了就都改到了。
 *
 * @param id 要替换的评论 id
 * @param next 新对象（null 表示删除）
 * @returns 找到并替换返回 true
 */
function replaceInTree(id: number, next: Comment | null): boolean {
  const walk = (list: Comment[]): boolean => {
    for (let i = 0; i < list.length; i++) {
      const node = list[i]!

      if (node.id === id) {
        if (next === null) {
          list.splice(i, 1)
        } else {
          // 保留子节点：服务端返回的是"刚创建的那条"，本身没有 children
          next.children = node.children
          list[i] = next
        }

        return true
      }

      if (node.children.length > 0 && walk(node.children)) {
        return true
      }
    }

    return false
  }

  return walk(own.value)
}

/** 按路径找父评论对象（发回复时要用它挂子节点） */
function findInTree(id: number): Comment | null {
  const walk = (list: Comment[]): Comment | null => {
    for (const node of list) {
      if (node.id === id) {
        return node
      }

      const hit = walk(node.children)

      if (hit !== null) {
        return hit
      }
    }

    return null
  }

  return walk(own.value)
}

/** 写操作失败的原因（未登录、被拒、网络…）—— 显示在输入区下方 */
const actionError = ref('')
/** 正在提交（防连点：不做的话连点两次会发两条一样的评论） */
const posting = ref(false)

/** 折叠状态（每个实例只管自己这一层） */
const collapsed = reactive<Record<number, boolean>>({})

const sort = ref<'best' | 'new' | 'old'>('best')
const keyword = ref('')
const draft = ref('')
const replyTo = ref<Comment | null>(null)

// ---------------------------------------------------------------------------
// 排序 / 搜索 / 计数
// ---------------------------------------------------------------------------
/** 分值 = 赞 - 踩，与画面上显示的那个数字一个口径 */
const score = (c: Comment) => c.stats.like - c.stats.dislike

function countAll(list: Comment[]): number {
  let n = 0
  const walk = (l: Comment[]) => l.forEach((c) => (n += 1, walk(c.children)))
  walk(list)

  return n
}

function descendants(c: Comment): number {
  return countAll(c.children)
}

/** 搜索：命中的留下，**祖先也一并保留**（否则回复会变成孤儿） */
function filterTree(list: Comment[], kw: string): Comment[] {
  if (!kw) return list

  const walk = (items2: Comment[]): Comment[] =>
    items2
      .map((c) => {
        const kids = walk(c.children)
        const hit = c.body.toLowerCase().includes(kw) || c.user.name.toLowerCase().includes(kw)

        return hit || kids.length ? { ...c, children: kids } : null
      })
      .filter((c): c is Comment => c !== null)

  return walk(list)
}

function compare(a: Comment, b: Comment) {
  if (sort.value === 'new') return b.createdAt.localeCompare(a.createdAt)
  if (sort.value === 'old') return a.createdAt.localeCompare(b.createdAt)

  return score(b) - score(a)
}

const total = computed(() => countAll(items.value))

/*
 * 总数一变就往上报（**只在顶层** —— 子层是递归出来的，抛上去会按层数重复计数）。
 *
 * ⚠️ 这里**不能用 `watch(..., { immediate: true })`**。
 *    immediate 的那次上报发生在**数据到达之前**，抛出去的是 `0`；
 *    而 SSR 阶段渲染父页面时评论树还没取到数据，于是服务端吐出的 HTML 里
 *    就是"0 条评论"，客户端 hydration 又把这个 0 认作初始值 ——
 *    结果明明有 6 条评论，页面上一直显示 0。
 *
 *    改成 `watchEffect`：它会在**数据真的到了之后**才算出非零的值再上报，
 *    同时保留了"数据一变就重报"的能力。
 */
watchEffect(() => {
  if (!props.isChild) emit('count', total.value)
})

const visible = computed(() =>
  filterTree([...items.value].sort(compare), keyword.value.trim().toLowerCase()),
)

// ---------------------------------------------------------------------------
// 交互：统一往上传，由**顶层**那一份数据来改 —— 子层不各自持有一份状态
// ---------------------------------------------------------------------------

/**
 * 评论互动（赞 / 踩 / 收藏）—— **真的写库**。
 *
 * ⚠️ 这里与博客互动有一个重要区别：**评论接口会返回权威的 `stats` 与 `mine`**，
 *    所以不用"手动 +1 + 失败回滚"那套 —— **直接用服务端算好的数字覆盖本地**。
 *    这样连点两下也不会和服务器算出的值打架（手动加法的版本会）。
 *
 * 子层继续冒泡到顶层处理（`onReact` 被递归组件转发上来），
 * 所以"乐观更新/失败回滚"只写一份。
 *
 * 边界/注意：
 *   1. **未登录不发请求**（就是 401），只留一句提示；
 *   2. **不能给自己的评论互动**（后端 403 `BLOG_SELF_REACTION`）——
 *      前端先拦一道，省一次必然失败的请求，也让提示更明白；
 *   3. 失败的提示**用后端给的 message**，不自己拼。
 *
 * @param node 目标评论
 * @param kind 互动类型（like / dislike / favorite —— 评论**没有** block）
 */
const onReact = async (node: Comment, kind: Kind) => {
  if (!logged.value || token.value === null) {
    actionError.value = '登录后才能互动。'

    return
  }

  if (node.user.id === currentMemberId()) {
    actionError.value = '不能给自己的评论点赞。'

    return
  }

  const key = kind === 'like' ? 'like' : kind === 'dislike' ? 'dislike' : 'favorite'
  const before = { ...node.stats }
  const mineBefore = { ...node.mineState }
  const on = !node.mineState?.[`${kind}ed` as 'liked' | 'disliked' | 'favorited']

  // ① 乐观：先动本地，点击立刻有反馈
  node.stats[key] += on ? 1 : -1
  node.mineState = { ...node.mineState, [`${kind}ed`]: on }

  try {
    // ② 真写库，并用**服务端返回的权威数字**覆盖
    const state = await reactToComment(node.id, kind as CommentReaction, on, token.value)

    node.stats = { ...node.stats, ...state.stats }

    if (state.mine !== null) {
      node.mineState = { ...node.mineState, ...state.mine }
    }

    actionError.value = ''
  } catch (caught) {
    // ③ 回滚
    node.stats = before
    node.mineState = mineBefore
    actionError.value = caught instanceof ApiError ? caught.message : '操作没成功，请重试。'
  }
}

const onReply = (node: Comment) => {
  if (props.isChild) {
    emit('reply', node)

    return
  }

  replyTo.value = node
  nextTick(() => document.getElementById('ct-input')?.focus())
}

function toggle(node: Comment) {
  collapsed[node.id] = !collapsed[node.id]
}

/**
 * 提交评论（顶层或回复）—— **真的落库**。
 *
 * 三段式（与互动一致）：
 *   ① 先在本地插一条**临时**评论（`id` 用 `Date.now()`）—— 立刻能看到自己发的话；
 *   ② 调 `createComment` 落库；
 *   ③ 成功 → 用**服务端返回的真实评论替换**临时条目（拿到真 id、真时间、真统计）；
 *      失败 → **删掉临时条目**并提示。
 *
 * ⚠️ 失败必须删掉那条临时的：留着的话，用户会看到一条"发出去但实际不存在"的评论，
 *    刷新就消失 —— 那比"报警失败"更让人困惑。
 */
async function submit() {
  const body = draft.value.trim()
  if (!body || posting.value) return

  if (!logged.value || token.value === null) {
    actionError.value = '登录后才能发言。'

    return
  }

  const parent = replyTo.value

  // ① 乐观插入（临时条目：id 用时间戳，且记下来以便替换/删除）
  const tempId = Date.now()
  const optimistic: Comment = {
    id: tempId,
    parentId: parent ? parent.id : null,
    depth: parent ? parent.depth + 1 : 1,
    path: '',
    user: { id: currentMemberId(), name: '我' },
    body,
    stats: { like: 0, dislike: 0, favorite: 0, reply: 0 },
    createdAt: new Date().toISOString(),
    children: [],
    mineState: {},
  }

  if (parent) {
    parent.children.unshift(optimistic)
    parent.stats.reply += 1
    collapsed[parent.id] = false
  } else {
    own.value.unshift(optimistic)
  }

  // 清空输入框：让用户能立刻接着打字，不用等网络
  draft.value = ''
  replyTo.value = null
  posting.value = true
  actionError.value = ''

  try {
    // ② 落库
    const created = await createComment(
      props.targetType,
      props.targetId,
      body,
      parent ? parent.id : null,
      token.value,
    )

    // ③ 用真实评论替换临时条目
    replaceInTree(tempId, created)
  } catch (caught) {
    // ③' 失败：把临时条目撤掉，并把输入内容还回去（别让用户白打一遍）
    if (parent) {
      const hit = parent.children.findIndex((a) => a.id === tempId)

      if (hit >= 0) {
        parent.children.splice(hit, 1)
        parent.stats.reply -= 1
      }
    } else {
      const hit = own.value.findIndex((a) => a.id === tempId)

      if (hit >= 0) {
        own.value.splice(hit, 1)
      }
    }

    if (draft.value === '') {
      draft.value = body
    }

    actionError.value = caught instanceof ApiError ? caught.message : '发言失败，请重试。'
  } finally {
    posting.value = false
  }
}

/**
 * 删除评论（只用于自己发的那条）。
 *
 * 后端是**软删 + 清空正文**，所以这里**不从树里移除**：
 * 留着壳，让子回复不变成孤儿（服务端返回的树也是这么给的 —— `body` 为空，
 * 渲染成"该评论已删除"）。这一点和"失败时删掉临时条目"是两回事，别混。
 */
async function remove(node: Comment) {
  if (!logged.value || token.value === null) {
    actionError.value = '登录后才能删除。'

    return
  }

  const bodyBefore = node.body

  // 乐观：先把正文清空（视觉上立刻变成"已删除"）
  node.body = ''

  try {
    await deleteComment(node.id, token.value)
    actionError.value = ''
  } catch (caught) {
    node.body = bodyBefore
    actionError.value = caught instanceof ApiError ? caught.message : '删除没成功，请重试。'
  }
}

const replyName = computed(() => replyTo.value?.user.name ?? '')
</script>

<template>
  <!-- 只有顶层带 id：子层也带的话会撞 id（也顺便给 #comments 一个落脚点） -->
  <div class="ct" :id="isChild ? undefined : 'comments'" :class="{ 'is-kids': isChild }">
    <!-- 工具条：只有顶层画 -->
    <div v-if="!isChild" class="ct__bar">
      <label class="sort">
        <span class="sort__k">排序</span>
        <select v-model="sort" class="sort__s">
          <option value="best">最佳</option>
          <option value="new">最新</option>
          <option value="old">最早</option>
        </select>
      </label>

      <label class="search">
        <span class="search__i" aria-hidden="true">⌕</span>
        <input v-model="keyword" class="search__in" placeholder="搜索评论" />
      </label>

      <span class="ct__n">{{ total }} 条</span>
    </div>

    <!-- 发表框：只有顶层画（子层的"回复"会滚到顶层那个框里） -->
    <div v-if="!isChild" class="box">
      <span class="box__avatar">我</span>

      <div class="box__main">
        <p v-if="replyTo" class="box__to">
          回复 <b>{{ replyName }}</b>
          <button type="button" class="box__cancel" @click="replyTo = null">取消</button>
        </p>

        <textarea
          id="ct-input"
          v-model="draft"
          class="box__ta"
          rows="2"
          :disabled="!logged"
          :placeholder="logged
            ? (replyTo ? `回复 ${replyName}…` : '写点你的看法…')
            : '登录后才能发言'"
        />

        <div class="box__foot">
          <!-- 写操作的结果都显示在这一行：未登录、发布中、失败原因 -->
          <span class="box__tip">
            <em v-if="actionError" class="box__err">{{ actionError }}</em>
            <template v-else-if="!logged">登录后才能发言</template>
            <template v-else-if="posting">正在发送…</template>
            <template v-else>纯文本，支持贴链接</template>
          </span>
          <button
            type="button"
            class="box__ok"
            :disabled="!draft.trim() || !logged || posting"
            @click="submit"
          >
            发表
          </button>
        </div>
      </div>
    </div>

    <!-- 这一层的评论 -->
    <div v-if="visible.length" class="ct__list">
      <div v-for="c in visible" :key="c.id" class="th">
        <CommentNode
          :comment="c"
          :hue="(c.user.id * 47) % 360"
          :mine="canDelete(c)"
          :collapsed="!!collapsed[c.id]"
          :hidden="descendants(c)"
          @react="(k) => onReact(c, k)"
          @reply="onReply(c)"
          @toggle="toggle(c)"
          @remove="remove(c)"
        />

        <!-- 子树：递归自己；折叠就整个不渲染 -->
        <div v-if="!collapsed[c.id] && c.children.length" class="th__kids">
          <CommentThread
            :nodes="c.children"
            :is-child="true"
            :max-depth="maxDepth - 1"
            :target-type="targetType"
            :target-id="targetId"
            @react="onReact"
            @reply="onReply"
            @remove="remove"
          />
        </div>
      </div>
    </div>

    <p v-else-if="!isChild" class="ct__empty">还没有评论，来说第一句。</p>
  </div>
</template>

<style scoped>
.ct.is-kids {
  margin-top: 0;
}

/* ---------------------------- 工具条 ---------------------------- */
.ct__bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 14px;
}

.sort {
  display: inline-flex;
  align-items: center;
  gap: 7px;
}

.sort__k {
  font-size: 12.5px;
  color: var(--muted);
}

.sort__s {
  padding: 6px 12px;
  border: 1px solid var(--line-strong);
  border-radius: 99px;
  background: rgba(255, 255, 255, 0.04);
  color: var(--text);
  font: inherit;
  font-size: 12.5px;
  cursor: pointer;
}

.sort__s:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.5);
}

.search {
  position: relative;
  display: inline-flex;
  align-items: center;
  flex: 1;
  min-width: 180px;
  max-width: 320px;
}

.search__i {
  position: absolute;
  left: 12px;
  font-size: 13px;
  color: var(--muted);
}

.search__in {
  width: 100%;
  padding: 7px 12px 7px 30px;
  border: 1px solid var(--line-strong);
  border-radius: 99px;
  background: rgba(255, 255, 255, 0.04);
  color: var(--text);
  font: inherit;
  font-size: 12.5px;
}

.search__in:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.5);
}

.ct__n {
  margin-left: auto;
  font-family: var(--mono);
  font-size: 12px;
  color: var(--muted);
}

/* ---------------------------- 发表框 ---------------------------- */
.box {
  display: flex;
  gap: 10px;
  margin-bottom: 18px;
}

.box__avatar {
  display: grid;
  place-items: center;
  flex: none;
  width: 26px;
  height: 26px;
  border-radius: 50%;
  background: var(--grad);
  color: #06070d;
  font-size: 11.5px;
  font-weight: 600;
}

.box__main {
  flex: 1;
  min-width: 0;
}

.box__to {
  margin-bottom: 6px;
  font-size: 12px;
  color: var(--muted);
}

.box__to b {
  color: var(--text-dim);
  font-weight: 500;
}

.box__cancel {
  margin-left: 8px;
  border: 0;
  background: transparent;
  color: var(--muted);
  font: inherit;
  font-size: 12px;
  cursor: pointer;
}

.box__cancel:hover {
  color: var(--cyan);
}

.box__ta {
  display: block;
  width: 100%;
  padding: 9px 12px;
  border: 1px solid var(--line-strong);
  border-radius: 10px;
  background: rgba(0, 0, 0, 0.28);
  color: var(--text);
  font: inherit;
  font-size: 13.5px;
  line-height: 1.7;
  resize: vertical;
}

.box__ta:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.5);
}

.box__foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-top: 8px;
}

.box__tip {
  font-size: 11.5px;
  color: var(--muted);
}

/* 失败提示用告警色，和"纯文本，支持贴链接"这种说明区分开 */
.box__err {
  color: var(--gold);
  font-style: normal;
}

.box__ok {
  padding: 7px 18px;
  border: 0;
  border-radius: 99px;
  background: var(--grad);
  color: #06070d;
  font: inherit;
  font-size: 12.5px;
  font-weight: 500;
  cursor: pointer;
  transition: filter 0.3s var(--ease), opacity 0.3s var(--ease);
}

.box__ok:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.box__ok:not(:disabled):hover {
  filter: brightness(1.08);
}

/* ---------------------------- 列表与线程线 ---------------------------- */
.ct__list {
  display: grid;
  gap: 16px;
}

/*
 * 子层这一格：
 *   · gap 收小一点，同层兄弟挨近些，拐角看着更成串
 *   · 背景补一条竖线 —— 兄弟之间有 gap，光靠主枝画不到缝里，
 *     补上之后整条线才连贯（x 取 -22px，和 .th__kids 的主枝同一条竖线）
 */
.ct.is-kids .ct__list {
  gap: 14px;
  background-image: linear-gradient(
    90deg,
    rgba(255, 255, 255, 0.19) 0 1.5px,
    transparent 1.5px
  );
  background-position: -22px 0;
  background-repeat: repeat-y;
}

/*
 * 最后一条**不做特殊处理**（试过"去掉横线只留竖线"，那样它会变成没接上的孤儿）。
 * 拖尾靠两件事解决：
 *   · 主枝自己有底部的渐隐（`::before` 那条 linear-gradient）
 *   · 最后一条的拐角照常画，视觉上终止在这条评论上
 */

/*
 * 连接线：**主枝 + 半圆拐角**，做成 git 提交图那种勾连感。
 *
 *   主枝   画在"子树容器"上（伪元素，不是 border）——
 *          因为要给它一个**底部淡出**，border 做不到。
 *          线到末梢自己淡掉，而不是一刀切到底，这是 git 图的味道。
 *   半圆   画在**每一条直接子评论**上：左上角用一个 border-radius 弯一下，
 *          看着就像从主枝上分出来的一支。这一笔是"互相勾连"的关键 ——
 *          只用直线的话，看着就是几根竖条平行摆着，没有"接上"的感觉。
 *
 * 选择器用 `.ct__list > .th` 限死**直接子级**：
 * 递归下去还有更深的 .th，那些归它们自己那层容器管，
 * 用普通后代选择器会一路匹配到底、重复画线。
 */
/*
 * 几何关系（改之前先把数对上，不然拐角接不上）：
 *
 *   .th__kids 的内容区左边缘 = 主枝往右 22px（padding-left）
 *   主枝本身在 `left: 0`，也就是内容区的左侧 -22px
 *   拐角要**从主枝出发**，所以它的 left 必须是 -22px（= 主枝的 x）
 *
 * 拐角盒子比主枝宽一点（24px）再右拐，落到内容首行 ——
 * 大半径 + 右下都留直线段，弧线才**从主干里长出来**，而不是看着挂在旁边。
 */
.th__kids {
  position: relative;
  margin: 10px 0 0 30px;
  padding-left: 22px;
}

/* 主枝 */
.th__kids::before {
  content: '';
  position: absolute;
  left: 0;
  /*
   * 顶端从 8px 起画，不是 0：
   * 第一条子评论的拐角也在 top: 0 附近，两个起点重合会在交汇处叠出粗一截。
   * 往下让 8px，让拐角自己接上去，接口才干净。
   */
  top: 8px;
  bottom: 0;
  width: 1.5px;
  /* 比 --line（7% 白）明显一档：线要是和背景一样淡，
     那"勾连"就白做了 —— 用户要能一眼看出谁挂在谁下面 */
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.17) 68%, transparent);
  transition: background 0.35s var(--ease);
}

.th__kids:hover::before {
  background: linear-gradient(180deg, rgba(110, 231, 255, 0.42) 68%, transparent);
}

/* 半圆拐角：每条直接子评论一枚 */
.th__kids .ct__list > .th {
  position: relative;
}

/*
 * 拐角的画法：一个 24×16 的盒子，只留**左边 + 下边**两条线，
 * 左下角用大半径拐弯 —— 于是它就是一段"从上方下来、向右拐出去"的弧。
 *
 * 几个数值是配套的，动一个要回头看其它：
 *   left   -22px   贴在主枝上（和上面注释里的几何关系一致）
 *   width   24px   比到内容的距离 22px 多 2px，弧尾能真正挨上内容
 *   height  16px   短一点，弧线更快拐平，看着更"顺"
 *   radius  16px   等于高度 → 左下角是**四分之一圆**，过渡最顺滑
 *
 * 线宽 2px（主枝 1.5px）：拐角压在主干上，略粗一点能盖住交汇处的毛边。
 */
.th__kids .ct__list > .th::before {
  content: '';
  position: absolute;
  left: -22px;
  top: 0;
  width: 24px;
  height: 16px;
  border-left: 2px solid rgba(255, 255, 255, 0.19);
  border-bottom: 2px solid rgba(255, 255, 255, 0.19);
  border-bottom-left-radius: 16px;
  /* 下端收一点圆，避免线头看着是"剁断"的 */
  border-bottom-right-radius: 2px;
  transition: border-color 0.35s var(--ease);
}

.th__kids:hover .ct__list > .th::before {
  border-color: rgba(110, 231, 255, 0.5);
}

.ct__empty {
  padding: 22px 0;
  text-align: center;
  font-size: 13px;
  color: var(--muted);
}

@media (max-width: 640px) {
  .th__kids {
    margin-left: 14px;
    padding-left: 10px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .box__ok,
  .th__kids {
    transition: none;
  }
}
</style>
