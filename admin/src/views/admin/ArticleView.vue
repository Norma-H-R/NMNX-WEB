<script setup lang="ts">
import PostManager from '@/components/admin/PostManager.vue'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-article' })

/**
 * 文章管理（模块 02 Content R10 / R18）。
 *
 * 内容全在 `PostManager` 里 —— 文章与公告在 core 里**本来就是同一个模块**
 * （`Content`），只用 `category` 区分用途。这个文件只是把它挂上来，
 * 顺便声明 KeepAlive 需要的组件名。
 *
 * 传空 `category` = 不筛，看全部官方内容。
 */
</script>

<template>
  <PostManager />
</template>
