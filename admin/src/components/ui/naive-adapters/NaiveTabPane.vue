<script setup lang="ts">
/**
 * NaiveTabPane —— NaiveTabs 的子项，对应 naive-ui `<n-tab-pane>`。
 * 挂载时把 name/tab 注册到父，父据此渲染触发器；内容按 active 显隐。
 */
import { inject, computed, onMounted, useSlots, type ComputedRef, type VNode } from 'vue'

const props = defineProps<{ name?: string | number; tab?: string }>()
const slots = useSlots()

const group = inject<{
  active: ComputedRef<string | number | undefined>
  register: (p: { name: string | number; tab: string }) => void
  select: (v: string | number) => void
} | null>('naive-tabs', null)

const visible = computed(() => group?.active.value === props.name)

/**
 * 取 `#tab` 插槽里的文本。
 *
 * TabBar 用 `<template #tab>{{ t.title }}</template>` 传中文标题；
 * 这个适配器最初只读 `tab` prop，插槽被忽略，于是页签回退成路由 key（admin-sgsp）。
 * 这里把插槽的文本 VNode 抽出来注册，插槽与 prop 两种写法都支持。
 */
function tabLabel(): string {
  const nodes = slots.tab?.() ?? []
  const text = nodes
    .map((node: VNode) => {
      if (typeof node.children === 'string') return node.children
      if (Array.isArray(node.children)) {
        return node.children.filter((c) => typeof c === 'string').join('')
      }
      return ''
    })
    .join('')
    .trim()

  return text || String(props.tab ?? props.name ?? '')
}

onMounted(() => {
  if (props.name != null) {
    group?.register({ name: props.name, tab: tabLabel() })
  }
})
</script>

<template>
  <div v-show="visible" role="tabpanel"><slot /></div>
</template>
