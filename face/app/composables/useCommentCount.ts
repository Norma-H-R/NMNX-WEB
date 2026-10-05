import { computed, type ComputedRef, type Ref, type WritableComputedRef } from 'vue'
import { fetchPublicComments } from '~/composables/useComments'

/**
 * 取某个目标的**评论总数**（给"多少条评论"那种展示用）。
 *
 * ---------------------------------------------------------------------------
 * 为什么要有这个，而不是让 `CommentThread` 把数字 emit 给父页面
 *
 * 试过那条路（子组件用 `watch(total, …, { immediate: true })` 上报），有两个坑：
 *
 *   1. **SSR 时序**：`immediate` 的那次上报发生在数据到达**之前**，抛出去是 `0`；
 *      服务端渲染父页面时评论树还没取到数，于是吐出的 HTML 就是"0 条评论"，
 *      客户端 hydration 又把这个 0 当成初始值 —— 明明有 6 条，一直显示 0。
 *   2. **递归重复**：`CommentThread` 是递归的，子层实例也会 hold 一份 `total`，
 *      得上报时再判断 `isChild`，容易漏。
 *
 * 改成"父页面自己取一次"就没有这两个问题：**服务端就能算出正确的数字**，
 * 而且和评论树读的是**同一个接口的同一个 `total`**，天然同源。
 *
 * ---------------------------------------------------------------------------
 * 用法
 *
 * ```ts
 * const { total } = useCommentCount('blog', computed(() => blog.value?.id))
 * ```
 *
 * `targetId` 传 computed：详情页是先有页面、后有数据的（slug → 接口 → id），
 * 所以 id 到位之前不请求，到位了自动请求一次。
 */

export interface UseCommentCountResult {
  /** 权威的评论总数（进页面那一刻） */
  total: ComputedRef<number>
  /** 请求失败时的原因，空串表示没问题 */
  error: Ref<string>
}

export function useCommentCount(
  targetType: string,
  targetId: ComputedRef<number | undefined> | Ref<number | undefined>,
): {
  /** 可写 —— 评论树本地发表/删除后可以直接覆盖（比重新请求快） */
  total: WritableComputedRef<number>
  error: Ref<string>
} {
  const key = computed(() => `comment-count:${targetType}:${targetId.value ?? 0}`)

  const { data, error: fetchError } = useAsyncData(
    key,
    async () => {
      const id = targetId.value
      if (!id) return 0

      const items = await fetchPublicComments(targetType, id)

      // 接口给的是**顶层**评论（子级在 children 里），所以要自己数整棵树
      let n = 0
      const walk = (list: { children: unknown[] }[]) => {
        list.forEach((c) => {
          n += 1
          walk(c.children as { children: unknown[] }[])
        })
      }
      walk(items)

      return n
    },
    { watch: [targetId] },
  )

  const error = computed(() => (fetchError.value ? '评论数读取失败' : ''))

  return {
    /*
     * 写成**可写** computed：读的时候是接口数，写的时候直接盖掉。
     * 评论树在本地发表/删除后会 `emit('count')` 传上来 —— 那条路比重新请求快，
     * 也避免"我刚发的评论还没进去，数字先跳回去了"。
     * 刷新页面时又回到接口给的值，两边不会长期偏离。
     */
    total: computed({
      get: () => data.value ?? 0,
      set: (v: number) => { data.value = v },
    }),
    error: error as unknown as Ref<string>,
  }
}
