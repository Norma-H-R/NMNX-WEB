<script setup lang="ts">

// 需要登录 —— 守卫见 app/middleware/auth.ts
definePageMeta({ middleware: 'auth' })
import { computed, ref } from 'vue'
import { fetchMyBlog } from '~/composables/useBlog'
import { useAccount } from '~/composables/useAccount'
import { goWithVeil } from '~/composables/usePageLink'

/**
 * 编辑已有博客（/blog/edit/{id}）—— **数据来自数据库**。
 *
 * 与新建共用 `BlogEditor.vue`；这里只负责把已有内容取出来塞进去。
 * 保存走 `PUT /api/v1/member/blogs/{id}`，且**仅作者本人**能改（后端判）。
 *
 * 用 id（不是 slug）作为编辑入口是刻意的：slug 发布后就锁死了，
 * 拿它当编辑主键会在改名场景下绕远路。
 *
 * ⚠️ **必须用 `fetchMyBlog`（`/member/blogs/{id}`），不能用公开详情接口**：
 *    公开接口刻意不给 `body_md`（Markdown 源），拿 `body_html` 回填再保存，
 *    正文会被当 Markdown 再渲染一次而烂掉。这个接口就是为"编辑回填"补的。
 *
 * ⚠️ `server: false`：要登录（令牌在 localStorage，服务端读不到），
 *    服务端取只会拿 401，还会把"未登录"画进首屏。
 */

const route = useRoute()
const { token } = useAccount()

const id = computed(() => Number(route.params.id))

const { data: blog, pending, error } = await useAsyncData(
  () => `blog:edit:${id.value}`,
  () => (token.value === null ? Promise.resolve(null) : fetchMyBlog(id.value, token.value)),
  { server: false, watch: [token] },
)

/** 取不到时给一句人话（而不是让编辑器打开一片空白） */
const loadError = ref('')

watchEffect(() => {
  if (error.value) {
    loadError.value = error.value.message
  } else if (!pending.value && token.value !== null && blog.value === null) {
    loadError.value = '这篇博客不存在，或者不是你写的。'
  } else {
    loadError.value = ''
  }
})

useHead(() => ({
  title: blog.value ? `编辑 · ${blog.value.title}` : '编辑 · 博客',
}))
</script>

<template>
  <section class="section">
    <div class="container narrow">
      <BackFab fallback="/blog/mine" label="我的博客" />

      <!-- 加载中：给它一个明确的等待态，别让编辑器空着（空着会让人以为正文丢了） -->
      <template v-if="pending">
        <p class="eyebrow">编辑</p>
        <h1 class="title">正在读取<em>正文</em>…</h1>
        <p class="lead">稍等一下。</p>
      </template>

      <template v-else-if="blog">
        <p class="eyebrow">编辑</p>
        <h1 class="title">修改<em>这篇博客</em></h1>
        <p class="lead">
          正在编辑 <code class="code">{{ blog.slug }}</code> —— 别名发布后不再变动，改了旧链接就断了。
        </p>

        <BlogEditor :blog="blog" />
      </template>

      <template v-else>
        <p class="eyebrow">编辑</p>
        <h1 class="title">没有找到<em>这篇博客</em></h1>
        <!-- 把真实原因说出来：没登录、不是自己的、真不存在，三种提示不一样 -->
        <p class="lead">{{ loadError || '它可能已经被删除了。' }}</p>

        <p class="acts">
          <a class="btn" href="/blog/mine" @click="goWithVeil($event, '/blog/mine')">
            <span>回到我的博客</span>
          </a>
        </p>
      </template>
    </div>
  </section>
</template>

<style scoped>
.narrow {
  max-width: 860px;
}

.back {
  display: inline-block;
  margin-bottom: clamp(18px, 2vw, 26px);
  font-size: 13px;
  letter-spacing: 0.06em;
  color: var(--muted);
  transition: color 0.35s var(--ease);
}

.back:hover {
  color: var(--cyan);
}

.code {
  padding: 2px 7px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.06);
  font-family: var(--mono);
  font-size: 12.5px;
  color: var(--cyan);
}

.acts {
  margin-top: clamp(26px, 2.8vw, 38px);
}
</style>
