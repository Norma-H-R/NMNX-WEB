import { ref } from 'vue'

/**
 * 吸顶标题的全局状态（**模块级单例**，和 `usePageVeil` 一个思路）。
 *
 * 为什么要单例而不是 provide/inject：
 *   显示标题的是**页头**（`SiteHeader`），而"什么时候该显示"只有**详情页**知道
 *   （它得盯住自己那个 h1）。但这两者在组件树里是**平级**的 —— 页头不是页面的父级，
 *   注不进去。用模块级 ref 最直接，也省掉了一层中转事件。
 *
 * 分工：
 *   详情页挂 `<StickyTitle>` → 它只干一件事：盯住 h1，把结果写进来
 *   页头（SiteHeader）        → 读这里，在 top bar 里把标题逐字翻出来
 *
 * 注意只在客户端被推动（SSR 期间永远是初始值），所以不存在跨请求串状态的问题。
 */

/** 当前该显示的标题文字 */
const text = ref('')

/** 是否已经进入"原标题被页头盖住"的状态 */
const shown = ref(false)

export function setStickyTitle(next: string) {
  text.value = next
}

export function setStickyShown(next: boolean) {
  shown.value = next
}

export function useStickyTitle() {
  return { text, shown }
}

/** 页面卸载时清掉 —— 否则跳到别的页面，页头还挂着上一篇的标题 */
export function clearStickyTitle() {
  text.value = ''
  shown.value = false
}
