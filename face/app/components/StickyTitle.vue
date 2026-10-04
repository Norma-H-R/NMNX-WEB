<script setup lang="ts">
import { onBeforeUnmount, onMounted, watch } from 'vue'
import { clearStickyTitle, setStickyShown, setStickyTitle } from '~/composables/useStickyTitle'

/**
 * 吸顶标题的**触发器**（无渲染组件）。
 *
 * ⚠️ 它自己不显示任何东西 —— 显示标题的是**页头**（`SiteHeader` 里那个槽位）。
 *    原因：标题要出现在 top bar 那一行里，而页头和详情页是平级的组件，
 *    所以这里只负责"盯住原标题 + 把状态写进 `useStickyTitle`"。
 *
 * 触发用 `IntersectionObserver` 盯**原标题元素本身**，不去监听 scroll 算坐标 ——
 * scroll + getBoundingClientRect 每帧都要读写布局、还得自己节流，
 * 而这活儿浏览器有原生工具，交给它既准又便宜。
 *
 * `rootMargin` 上边留 -84px：页头高 76px，再给 8px 缓冲 ——
 * **原标题只要还露在页头下面，就不算被盖住**。
 */

const props = withDefaults(
  defineProps<{
    /** 要吸顶的标题文字 */
    text: string
    /** 盯哪个元素 —— 传原标题的 id */
    anchorId?: string
  }>(),
  { anchorId: 'page-title' },
)

let observer: IntersectionObserver | null = null

onMounted(() => {
  setStickyTitle(props.text)

  const el = document.getElementById(props.anchorId)
  if (!el) return

  observer = new IntersectionObserver(
    (entries) => {
      setStickyShown(!entries[0]?.isIntersecting)
    },
    { rootMargin: '-84px 0px 0px 0px', threshold: 0 },
  )

  observer.observe(el)
})

// 同一路由换 id（比如上一篇/下一篇跳转）时，文字要跟着换
watch(
  () => props.text,
  (next) => setStickyTitle(next),
)

onBeforeUnmount(() => {
  observer?.disconnect()
  clearStickyTitle()
})
</script>

<template>
  <!-- 无渲染：这里不输出任何可见内容 -->
  <span hidden />
</template>
