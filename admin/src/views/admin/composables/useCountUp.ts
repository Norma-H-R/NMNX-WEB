import { onBeforeUnmount, ref, type Ref } from 'vue'

/**
 * useCountUp —— 数字从 0 滚动递增到目标值
 *
 * 本文件属于 admin（后台管理端），给概览页那些"大数字"用。
 *
 * ⚠️ **为什么是一个循环驱动多个数字，而不是每个数字一个 rAF**：
 *   概览页一屏有十几个数字。一数字一个 `requestAnimationFrame` 循环，
 *   就是十几个并行的 rAF 回调，每帧各算各的缓动 —— 白白浪费，
 *   而且它们**帧不对齐**，滚动过程中数字之间的进度会肉眼可见地参差。
 *   这里用**一个**循环把所有目标一起推进，帧同步、开销恒定为 1。
 *
 * ⚠️ **`prefers-reduced-motion` 必须直接出终值**：
 *   数字滚动属于动效。用户在系统里关掉动效时还让数字从 0 蹦上来，
 *   是在违背他的明确意愿（而且前庭敏感人群会不适）。
 *   所以那种情况下**同步**返回终值，一帧都不播。
 *
 * 用法：
 *   const { values } = useCountUp(() => [METRICS.map(m => m.value)])
 *   // 模板里：{{ values[0] }}
 *
 * @version 0.1.0
 * @since   2026-10-05
 */

/** 缓出曲线（与全站 --ease 同族）：起手快、收尾稳，数字滚动最忌讳匀速 */
function easeOutCubic(t: number): number {
  return 1 - (1 - t) ** 3
}

export interface CountUpOptions {
  /** 总时长（毫秒） */
  duration?: number
  /** 整体延迟（毫秒）—— 用来等入场动画先起来 */
  delay?: number
}

/**
 * 把一组目标值做成"从 0 滚上去"的响应式数组。
 *
 * @param targets 目标值来源。**传函数**而不是数组：数据可能后到（将来接了接口是异步的），
 *                传函数才能在数据变化时重新滚动；传数组字面量就只在初始化那一次生效。
 * @param options 时长与延迟
 * @returns `values` —— 与 targets 等长的响应式数组，随动画推进逐帧更新
 *
 * 边界/注意：
 *   1. `targets` 每次求值都会重新触发一轮滚动（所以返回的是**新数组**，
 *      长度变了也能跟上）。
 *   2. 组件卸载时 `cancelAnimationFrame` —— 不取消的话回调会继续跑，
 *      试图去改一个已经销毁的组件的 ref。
 *
 * @version 0.1.0
 * @since   2026-10-05
 */
export function useCountUp(
  targets: () => number[],
  options: CountUpOptions = {},
): { values: Ref<number[]> } {
  const { duration = 900, delay = 0 } = options

  const values = ref<number[]>([])

  /** 当前这一轮的 rAF 句柄；0 = 没有在跑 */
  let raf = 0
  let timer = 0

  /** 关掉动效就直接给终值 —— 见文件头说明，这条不能省 */
  const reducedMotion =
    typeof window !== 'undefined' &&
    typeof window.matchMedia === 'function' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches

  function stop(): void {
    if (raf) {
      cancelAnimationFrame(raf)
      raf = 0
    }
    if (timer) {
      clearTimeout(timer)
      timer = 0
    }
  }

  function run(): void {
    stop()

    const goal = targets()

    if (reducedMotion) {
      values.value = [...goal]
      return
    }

    // 起点固定为 0（而不是当前值）—— 每次进页面都从 0 起，观感一致。
    // 若将来要"从当前值滚到新值"，这里改成 `[...values.value]` 并补长度对齐即可。
    values.value = goal.map(() => 0)

    const startAt = performance.now()

    const step = (now: number): void => {
      const elapsed = now - startAt
      const t = duration <= 0 ? 1 : Math.min(1, elapsed / duration)
      const eased = easeOutCubic(t)

      values.value = goal.map((target) => Math.round(target * eased))

      if (t < 1) {
        raf = requestAnimationFrame(step)
      } else {
        // 收尾时**显式写回精确目标值**：缓动乘法可能有 ±1 的舍入误差，
        // 最后停在 4099 而不是 4100，看着就像出错了
        values.value = [...goal]
        raf = 0
      }
    }

    if (delay > 0) {
      timer = window.setTimeout(() => {
        timer = 0
        raf = requestAnimationFrame(step)
      }, delay)
    } else {
      raf = requestAnimationFrame(step)
    }
  }

  run()

  onBeforeUnmount(stop)

  return { values }
}
