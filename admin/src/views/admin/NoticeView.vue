<script setup lang="ts">
import PostManager from '@/components/admin/PostManager.vue'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-notice' })

/**
 * 公告管理。
 *
 * 公告**不是独立模块** —— 它是「文章」（Content）里 `category = notice` 的那部分。
 * 当初把"官方发布的内容"收拢到一个模块，就是为了避免"公告一套、文章一套"
 * 这种后期必然重复实现的结构（见 core/docs/modules/02-content.md）。
 *
 * 所以这里只是给同一个 `PostManager` 传一个分类筛选。
 */
</script>

<template>
  <PostManager category="notice" />
</template>
