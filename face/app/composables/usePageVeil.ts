import { ref } from 'vue'

/**
 * 页面级过渡遮罩（"闸门"）的全局状态机 —— 与 admin 的 usePageVeil 是同一套。
 *
 * 为什么用模块级单例而不是 useState：
 *   它是纯视觉开关，只有 4 个相位、生命周期就夹在一次换页之间；
 *   而且必须在换页的同一瞬间被"旧页面（发动）"和"App 外壳（渲染遮罩）"
 *   同时读到 —— 模块单例最直接，也省掉了跨组件的时序问题。
 *   注意它只在客户端被 transitionTo 推动（SSR 期间永远是 idle，
 *   所以不存在跨请求串状态的问题）。
 *
 * 时序是这个东西唯一容易翻车的地方，错一拍就会在换页那一刻闪出旧页/白底：
 *
 *   covering  闸门合拢（560ms）。**合拢完成、屏被完全遮住之后才换路由**，
 *             这样旧页卸载与新页渲染的空白/交替全藏在遮罩后面；
 *             揭开时机由 `page:finish` 决定，数据没回来就继续盖着。
 *   covered   屏被完全遮住 —— 此刻换页、等新页面就绪
 *   …settle   再给新页面留一点点时间做首帧布局
 *   revealing 闸门反向打开（620ms）
 *   idle      归位，等下一次
 */

export type VeilPhase = 'idle' | 'covering' | 'covered' | 'revealing'

// 关掉动效的用户不该被晾在原地干等一秒多，时长压到几乎瞬时（视觉由 CSS 一起降级）
const reduced =
  typeof window !== 'undefined' && typeof window.matchMedia === 'function'
    ? window.matchMedia('(prefers-reduced-motion: reduce)').matches
    : false

const COVER_MS = reduced ? 90 : 560
const REVEAL_MS = reduced ? 90 : 620
const SETTLE_MS = reduced ? 20 : 80

// 浏览器前进/后退：URL 变化时页面可能已经切换，没有"先盖上"的机会，
// 所以用一个更短的完整合拢 + 揭开，做一次明确的过场确认。
const POP_COVER_MS = reduced ? 60 : 300
const POP_REVEAL_MS = reduced ? 60 : 420

// 等新页面真正渲染进 DOM 的上限。博客 / 论坛页都是 `await useAsyncData(...)`，
// 数据不回来 Suspense 就不替换旧页面；遮罩必须等它，否则揭开即穿帮。
// 但不能无限等 —— 接口挂掉时得给用户一条生路，超时后照常揭开。
const PAGE_READY_MAX_MS = reduced ? 80 : 1500

const phase = ref<VeilPhase>('idle')

/** 本次过渡是否由浏览器前进/后退触发（CSS 用它缩短时长） */
const pop = ref(false)

const wait = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms))

// ── "新页面已就绪"信号 ──────────────────────────────────────────────
// 纯模块里拿不到 Nuxt 实例（useNuxtApp 只能在 setup 中调用），
// 所以拆成两半：模块存 resolver，PageVeil.vue 负责注册 `page:finish` hook 并回传。
let pageReady: (() => void) | null = null

/** 由 PageVeil.vue 在客户端 `page:finish` 时调用：新页面（含异步 setup）已渲染完成 */
export function notifyPageReady() {
  pageReady?.()
  pageReady = null
}

/** 等待下一次页面就绪；带超时兜底，避免接口卡住时遮罩永远盖着 */
function waitPageReady(): Promise<void> {
  return new Promise<void>((resolve) => {
    const done = () => {
      clearTimeout(timer)
      if (pageReady === done) pageReady = null
      resolve()
    }
    const timer = setTimeout(done, PAGE_READY_MAX_MS)
    pageReady = done
  })
}

/**
 * 盖上遮罩 → 换页 → 揭开。
 *
 * "换页"这件事做成回调传进来、由遮罩精确地包住它，而不是去监听路由变化 ——
 * 监听的话新页面会先渲染出来闪一帧，然后遮罩才盖上，那一帧就是穿帮。
 *
 * 用法：await transitionTo(() => navigateTo('/account'))
 */
export async function transitionTo(swap: () => unknown | Promise<unknown>) {
  if (phase.value !== 'idle') return // 过渡中再点不给进，避免两条时序互相踩

  pop.value = false
  phase.value = 'covering'

  // ① 等闸门**完全合上**再换页。
  //    之前是"合拢到 55% 就跳"，结果旧页已经卸载、新页还没渲染，
  //    中缝里会露出空白/旧页脚 —— 那一瞬就是"时序不对"的根源。
  await wait(COVER_MS)
  phase.value = 'covered'

  // ② 屏已全黑，再换路由：页面交替完全藏在遮罩后面。
  //    先挂上"就绪"等待再 swap，避免 page:finish 抢在前面触发。
  const ready = waitPageReady()
  const swapDone = Promise.resolve().then(swap)

  try {
    await swapDone
  } finally {
    // ③ 新页面没就绪就继续盖着（HUD 的进度条就是给这段等待的），
    //    绝不在旧页面还挂在 DOM 上时揭开。swap 抛错也要把门走完。
    await ready
    await wait(SETTLE_MS)

    phase.value = 'revealing'
    await wait(REVEAL_MS)
    phase.value = 'idle'
  }
}

/**
 * 浏览器前进/后退的过场。
 *
 * 为什么不能复用 transitionTo：后退时 URL 已经变了，没有"点击瞬间"可以包住导航。
 * 这里只做一次短的完整合拢 + 揭开，给用户一个明确的"页面换了"的反馈。
 *
 * 用法：PageVeil.vue 在 window 的 popstate 上调用。
 */
export async function transitionFromHistory() {
  if (phase.value !== 'idle') return

  pop.value = true
  phase.value = 'covering'
  await wait(POP_COVER_MS)
  phase.value = 'covered'
  await wait(40)
  phase.value = 'revealing'
  await wait(POP_REVEAL_MS)
  phase.value = 'idle'
  pop.value = false
}

export function usePageVeil() {
  return { phase, pop }
}
