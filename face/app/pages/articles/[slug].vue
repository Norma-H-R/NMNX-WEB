<script setup lang="ts">
import { computed } from 'vue'
import { fetchPost, dateText } from '~/composables/usePosts'

/**
 * 文章详情（`/articles/{slug}`）—— 数据来自数据库。
 *
 * ⚠️ **`v-html` 在这里是安全且必须的，原因写清楚**（别照着抄到别处）：
 *   这段 HTML 是 **后端消毒过的**（`Support\Html`，白名单 + 剥 script/事件属性）。
 *   正文源由富文本编辑器产出、**在服务端过一遍才落库** ——
 *   前端这一侧不做、也不能做过滤（前端过滤对打 API 的攻击者无效）。
 *   换任何**未经后端处理的**字段（评论、标题、用户输入）用 `v-html` 都是 XSS。
 *   见 `core/docs/security.md` 的 P0-2（评论那处就是这么中招的）。
 *
 * 未发布的文章后端返回 **404**（不是 403）—— 刻意不泄漏"存在但你看不到"。
 * 所以这里统一按"没了"处理，不要再提示"你没权限"。
 */
const route = useRoute()
const slug = String(route.params.slug)

const { data: post, error } = await useAsyncData(
  `articles:${slug}`,
  () => fetchPost(slug),
)

/**
 * 评论总数 —— 与评论树**读同一个接口**，所以两边永远对得上。
 * 见 `useCommentCount` 的说明（为什么不是让评论树 emit 上来）。
 */
const { total: commentCount } = useCommentCount('post', computed(() => post.value?.id))
</script>

<template>
  <section class="section">
    <div class="container">
      <p v-if="error" class="state is-error">
        {{ error.message }}
      </p>

      <article v-else-if="post" class="article">
        <header class="head" v-reveal="{ selector: '.rv', stagger: 0.08 }">
          <div class="meta rv">
            <NuxtLink to="/articles" class="back">‹ 全部文章</NuxtLink>
            <!-- 一篇文章可以挂多个分类，详情页全放出来（列表卡片上只放第一个） -->
            <span
              v-for="c in post.categories"
              :key="c.id"
              class="cat"
              :style="{ borderColor: `hsl(${c.hue} 80% 62% / 0.45)`, color: `hsl(${c.hue} 80% 72%)` }"
            >{{ c.name }}</span>
            <span v-if="post.is_pinned" class="pin">置顶</span>
          </div>

          <h1 class="title rv">{{ post.title }}</h1>

          <p class="sub rv">
            <span v-if="post.author">{{ post.author.name }} · </span>
            {{ dateText(post.published_at) }} · {{ post.view_count }} 次阅读
            <!-- 评论数由评论树/接口算出来（发完评论就地变，不用刷新） -->
            <span v-if="commentCount"> · {{ commentCount }} 条评论</span>
          </p>

          <div v-if="post.tags?.length" class="tags rv">
            <span v-for="t in post.tags" :key="t.id" class="tag">{{ t.name }}</span>
          </div>
        </header>

        <!-- 正文：后端消毒过的 HTML（理由见脚本顶部注释） -->
        <div class="prose" v-html="post.body_html" />

        <footer class="foot">
          <NuxtLink to="/articles" class="back">‹ 返回文章列表</NuxtLink>
        </footer>
      </article>

      <!--
        评论区 —— 与博客、论坛**完全同一套组件**，只换 `targetType`。
        （评论是独立系统，不是博客的附属：见 core/docs/modules/10-blog.md 决策 9）

        ⚠️ **故意放在 `</article>` 外面**：`.article` 限宽 760px（正文的阅读宽度），
           而评论要跟着页面容器走 —— 和博客 / 论坛详情页的评论区一样宽。
           塞进 article 里会挤成一条窄柱，和另外两个详情页看起来不像一家人。

        ⚠️ **后端白名单还没加 `post`**（需求见
           `admin/BACKEND-TODO-comment-post.md`）。
        在那之前的表现是**读得到、写不了**：
          · `GET /comments?target_type=post` → 正常返回（所以评论列表是好的）
          · `POST /comments` → **一律 422**「所选的 target type 无效」
        用户会看到"评论区在，但一发就失败"。**这是后端的事，不是前端 bug** ——
        别照着这里去查前端。后端补完白名单后前端零改动即可生效。
      -->
      <div v-if="post" class="comments">
        <CommentThread
          target-type="post"
          :target-id="post.id"
          @count="commentCount = $event"
        />
      </div>
    </div>
  </section>
</template>

<style scoped>
.state {
  margin-top: clamp(26px, 3vw, 40px);
  font-size: 13.5px;
  color: var(--muted);
}

.state.is-error {
  color: var(--gold);
}

.article {
  max-width: 760px;
}

.head {
  padding-bottom: clamp(18px, 2.2vw, 26px);
  border-bottom: 1px solid var(--line);
}

.meta {
  display: flex;
  align-items: center;
  gap: 10px;
}

.back {
  font-size: 12.5px;
  color: var(--muted);
  text-decoration: none;
  transition: color 0.3s var(--ease);
}

.back:hover {
  color: var(--cyan);
}

.cat {
  padding: 2px 9px;
  border: 1px solid var(--line);
  border-radius: 99px;
  font-size: 11px;
  letter-spacing: 0.06em;
  color: var(--muted);
}

.pin {
  padding: 2px 8px;
  border: 1px solid rgba(242, 209, 141, 0.4);
  border-radius: 99px;
  font-size: 11px;
  color: var(--gold);
}

.title {
  margin-top: 14px;
  font-size: clamp(24px, 3.4vw, 34px);
  line-height: 1.3;
}

.sub {
  margin-top: 10px;
  font-family: var(--mono);
  font-size: 12px;
  color: var(--muted);
}

.tags {
  display: flex;
  flex-wrap: wrap;
  gap: 7px;
  margin-top: 12px;
}

.tag {
  padding: 2px 8px;
  border: 1px solid var(--line);
  border-radius: 6px;
  font-size: 11px;
  color: var(--muted);
}

/* 正文排版的容器类名与项目其它详情页保持一致（`.prose` 是全局样式） */
.prose {
  margin-top: clamp(22px, 2.6vw, 32px);
}

/*
 * 评论区与正文的间距。
 *
 * ⚠️ 评论区**不能**放进 `.article` 里 —— 那个容器限宽 760px（正文的阅读宽度），
 *    而评论要跟着页面容器的宽度走（和博客、论坛详情页一致）。
 *    所以模板里它是 `.article` 的**兄弟节点**。
 */
.comments {
  margin-top: clamp(34px, 4.4vw, 52px);
  padding-top: clamp(20px, 2.4vw, 28px);
  border-top: 1px solid var(--line);
}

.foot {
  margin-top: clamp(30px, 4vw, 44px);
  padding-top: clamp(16px, 2vw, 22px);
  border-top: 1px solid var(--line);
}

@media (prefers-reduced-motion: reduce) {
  .back {
    transition: none;
  }
}
</style>
