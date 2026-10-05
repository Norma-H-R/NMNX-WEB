<script setup lang="ts">

// 需要登录 —— 守卫见 app/middleware/auth.ts
definePageMeta({ middleware: 'auth' })
import { computed, ref, watch } from 'vue'
import { marked } from 'marked'
import { fetchPublicBoards, type Board } from '~/composables/useForum'
import { ApiError, apiRequest } from '~/composables/useApi'
import { useAccount } from '~/composables/useAccount'

/**
 * 发帖（/forum/new）—— **已经接上接口**（不再是假发布）。
 *
 * 三件事都从假变真：
 *   1. **版块列表**：从 `/public/forum/boards` 取（原来读本地假数据的 `BOARDS`）；
 *   2. **发布**：`POST /api/v1/member/forum/posts`，成功后跳帖子详情；
 *   3. **登录**：令牌来自 `useAccount`（没登录直接提示，不发请求）。
 *
 * ⚠️ 这里的 `marked` **只用于本地预览** —— 渲染的是作者自己还没提交的草稿，
 *    不入库。正文的 HTML 一律由**服务端**渲染并过滤（`Support\Markdown`），
 *    提交给后端的是 Markdown 源 `body_md`。
 *
 * ⚠️ 提交字段用 **`board_id`**：后端对"编辑"把 `board_id` 设成了 prohibited
 *    （换版块要维护两个版块的计数，且会断掉原版块的讨论上下文），
 *    反过来说**创建时它是必填**。
 *
 * ⚠️ `server: false`：版块列表本身是公开数据，但这一页要登录才能用，
 *    在服务端取一遍没有意义（还会让首屏多一次无用请求）。
 */

const { token } = useAccount()

const { data: boardsData } = await useAsyncData('forum:boards', () => fetchPublicBoards(), { server: false })

const boards = computed<Board[]>(() => boardsData.value ?? [])

/** 发到哪个版：列表到了之后默认选第一个（0 = 还没选） */
const boardId = ref(0)

watch(boards, (list) => {
  if (boardId.value === 0 && list.length > 0) {
    boardId.value = list[0]!.id
  }
}, { immediate: true })

const title = ref('')
const body = ref('## 现象\n\n把遇到的问题写清楚。\n\n## 我试过的\n\n1. \n2. \n')
const preview = ref(false)

const previewHtml = computed(() => marked.parse(body.value, { async: false }) as string)
const canPost = computed(() => title.value.trim().length > 0 && body.value.trim().length > 0)

/** 提交中 / 失败原因（失败原因直接用后端给的 message） */
const submitting = ref(false)
const error = ref('')

/**
 * 发布。
 *
 * 边界/注意：
 *   1. **未登录不发请求** —— 打过去只会拿 401，不如直接提示（省一次请求、提示也更清楚）；
 *   2. 失败时把**后端给的 message 原样显示**（比如"标题过长""版块不存在"），
 *      不要自己拼一句笼统的"发布失败" —— 那样用户只能猜；
 *   3. `submitting` 防连点：不做的话连点两次会发出两个帖子。
 */
async function submit() {
  if (!canPost.value || submitting.value) {
    return
  }

  /*
   * 到这一步正常来说一定是登录的（守卫在中间件里，见本文件顶部的 definePageMeta）。
   * 保留这一手有两个用处：
   *   · 守卫万一失效时兜底 —— 别让请求带着 null 出去
   *   · 把 `token.value` 从 `string | null` **收窄成 `string`**，下面的请求要用
   */
  if (token.value === null) {
    error.value = '请先登录再发帖。'

    return
  }

  submitting.value = true
  error.value = ''

  try {
    const data = await apiRequest<{ post: { slug: string } }>('/api/v1/member/forum/posts', {
      method: 'POST',
      token: token.value,
      body: {
        board_id: boardId.value,
        title: title.value.trim(),
        body_md: body.value,
      },
    })

    // 成功后直接进详情页看结果（而不是留在表单上"发布成功"四个字）
    await navigateTo(`/forum/${data.post.slug}`)
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : '发布失败，请稍后重试。'
  } finally {
    submitting.value = false
  }
}

useHead({ title: '发帖 · 论坛' })
</script>

<template>
  <section class="section">
    <BackFab fallback="/forum" label="返回论坛" />

    <div class="container narrow">
      <p class="eyebrow">发帖</p>
      <h1 class="title">说清楚<em>就好</em></h1>

      <div class="form">
        <label class="fld">
          <span class="fld__k">发到哪个版</span>
          <select v-model.number="boardId" class="fld__i">
            <option v-for="b in boards" :key="b.id" :value="b.id">{{ b.name }}</option>
          </select>
        </label>

        <label class="fld">
          <span class="fld__k">标题</span>
          <input v-model="title" class="fld__i" placeholder="一句话说清问题或主题" maxlength="160" />
        </label>

        <div class="fld">
          <div class="bar">
            <span class="fld__k">正文（Markdown）</span>
            <div class="tabs">
              <button type="button" class="tab" :class="{ 'is-on': !preview }" @click="preview = false">
                编辑
              </button>
              <button type="button" class="tab" :class="{ 'is-on': preview }" @click="preview = true">
                预览
              </button>
            </div>
          </div>

          <textarea v-if="!preview" v-model="body" class="ta" spellcheck="false" />
          <div v-else class="prose" v-html="previewHtml" />
        </div>

        <div class="foot">
          <span class="tip">
            <!-- 失败原因**直接用后端给的 message**（比如"标题不能超过 160 字"），
                 不要笼统的"发布失败" —— 那样用户只能猜自己哪里写错了 -->
            <em v-if="error" class="err">{{ error }}</em>
            <template v-else>发帖前搜一下，也许已经有人问过</template>
          </span>
          <button
            type="button"
            class="btn"
            :disabled="!canPost || submitting"
            @click="submit"
          >{{ submitting ? '发布中…' : '发布' }}</button>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.narrow {
  max-width: 860px;
}

.form {
  margin-top: clamp(20px, 2.2vw, 28px);
}

.fld {
  display: block;
}

.fld + .fld,
.fld + div.fld {
  margin-top: 18px;
}

.fld__k {
  display: block;
  margin-bottom: 7px;
  font-size: 11.5px;
  letter-spacing: 0.14em;
  color: var(--muted);
}

.fld__i {
  display: block;
  width: 100%;
  padding: 10px 12px;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: rgba(0, 0, 0, 0.25);
  color: var(--text);
  font: inherit;
  font-size: 13.5px;
}

.fld__i:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.45);
}

.bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.bar .fld__k {
  margin-bottom: 0;
}

.tabs {
  display: inline-flex;
  gap: 3px;
  padding: 3px;
  border: 1px solid var(--line);
  border-radius: 99px;
}

.tab {
  padding: 5px 14px;
  border: 0;
  border-radius: 99px;
  background: transparent;
  color: var(--muted);
  font: inherit;
  font-size: 12px;
  cursor: pointer;
}

.tab.is-on {
  color: #06070d;
  background: var(--grad);
}

.ta {
  display: block;
  width: 100%;
  min-height: 300px;
  margin-top: 10px;
  padding: 13px 15px;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: rgba(0, 0, 0, 0.28);
  color: var(--text-dim);
  font-family: var(--mono);
  font-size: 13px;
  line-height: 1.8;
  resize: vertical;
}

.ta:focus {
  outline: none;
  border-color: rgba(110, 231, 255, 0.45);
}

.prose {
  min-height: 300px;
  margin-top: 10px;
  padding: 13px 15px;
  border: 1px solid var(--line);
  border-radius: 12px;
  font-size: 14px;
  line-height: 1.9;
  color: var(--text-dim);
}

.prose :deep(h2) {
  margin: 20px 0 10px;
  font-size: 17px;
  color: var(--text);
}

.prose :deep(blockquote) {
  margin: 14px 0;
  padding: 10px 14px;
  border-left: 2px solid var(--cyan);
  background: rgba(110, 231, 255, 0.05);
  border-radius: 0 8px 8px 0;
}

.foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
  margin-top: 22px;
  padding-top: 18px;
  border-top: 1px solid var(--line);
}

.tip {
  font-size: 12px;
  color: var(--muted);
}

.btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}
</style>
