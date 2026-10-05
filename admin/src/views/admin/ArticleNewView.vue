<script setup lang="ts">
import ArticleEditor from '@/components/editor/ArticleEditor.vue'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-article-new' })

/**
 * 新建文章（独立页面，模块 02 Content）。
 *
 * 为什么是独立路由而不是弹窗：
 *   正文编辑器是全功能的（标题层级 / 表格 / 代码块 / 任务清单 / 对齐 / 颜色…），
 *   功能还会继续加。弹窗那点空间放不下工具栏，也放不下右侧的分类标签面板。
 *   用户 2026-10-04 明确要求"新建文章应该是一个页面"。
 *
 * 真正的实现在 `components/editor/ArticleEditor.vue` —— 这个文件只是把它挂上来，
 * 顺便声明 KeepAlive 需要的组件名（与 `ArticleEditView` 共用同一个编辑器）。
 */
</script>

<template>
  <ArticleEditor :id="null" />
</template>
