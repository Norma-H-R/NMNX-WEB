<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import ArticleEditor from '@/components/editor/ArticleEditor.vue'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-article-edit' })

/**
 * 编辑文章（独立页面，模块 02 Content）。
 *
 * 与 `ArticleNewView` 共用同一个编辑器组件，只是把路由参数里的 id 递进去。
 *
 * ⚠️ **id 是 computed 而不是读一次**：页签被复用时（从"编辑 A"切到"编辑 B"），
 *   路由变了但组件实例还在 —— 读一次的话，编辑器里显示的会一直是 A 的内容，
 *   而用户以为自己打开的是 B，一保存就把 B 覆盖成 A。这类事故很难当场发现。
 *   所以这里保持响应式，由 `ArticleEditor` 内部 watch 它重新载入。
 */
const route = useRoute()

const id = computed<number | null>(() => {
  const raw = Array.isArray(route.params.id) ? route.params.id[0] : route.params.id
  const value = Number(raw)

  return Number.isFinite(value) && value > 0 ? value : null
})
</script>

<template>
  <ArticleEditor :id="id" />
</template>
