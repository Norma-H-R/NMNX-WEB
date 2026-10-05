<script setup lang="ts">
import AnnouncementManager from '@/components/admin/AnnouncementManager.vue'

// 组件名必须和路由 name 一致 —— KeepAlive 的 include 按它匹配
defineOptions({ name: 'admin-notice' })

/**
 * 公告管理。
 *
 * ⚠️ **这一页刚被改掉，说明一下之前为什么是错的**：
 *
 * 原来这里写的是 `<PostManager category="notice" />` —— 把公告当成
 * 「文章里分类为 notice 的那部分」来管。那是当时图省事的实现取巧。
 *
 * 后果是公告**拿不到它专有的三个能力**：
 *   · 受众（`audience`）—— 决定进官网哪条通道（顶部横幅 / 个人中心弹窗）
 *   · 展示窗口（`starts_at` / `ends_at`）—— "活动只在某段时间挂出来"做不到
 *   · 级别（`level`）—— 公告的严重程度
 *
 * 后端早就把公告拆成**独立的表与接口**了（`announcements` 表，
 * `AdminAnnouncementController`，5 条路由，权限用现成的 `notice.*`），
 * 这一页现在切到它。
 *
 * 见 `core/docs/modules/02-content.md` 的"定义更正"一节。
 *
 * ⚠️ **已知待办（不在这条链的范围里）**：
 *   公告的「正文」目前用一个多行输入框收 HTML，**还不是富文本编辑器**。
 *   要求是"用与文章同一个 TipTap 编辑器"（见 02-content.md 的
 *   「给 admin 的要求」第 2 条）。换的时候只动 `AnnouncementManager.vue`
 *   里那个 NInput，其余逻辑不用改。
 */
</script>

<template>
  <AnnouncementManager />
</template>
