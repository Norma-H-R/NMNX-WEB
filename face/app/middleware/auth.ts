/**
 * 登录守卫（路由中间件）。
 *
 * 用法：需要登录的页面在**自己文件里**写一行
 *
 *     definePageMeta({ middleware: 'auth' })
 *
 * 于是"这个页面要不要登录"就写在路由上，而不是每个页面各写一段 `v-if` 挡着。
 * 好处是**漏了会被结构暴露** —— 打开文件看不到那一行，就该警觉。
 *
 * 未登录就送去 `/account`，并带上来路（`?redirect=…`），登录完能回原地。
 *
 * ---------------------------------------------------------------------------
 * ⚠️ 边界（别把它误解成安全机制）
 *
 * 这是**客户端拦截**，不是服务端强制。
 *
 * 原因：会话存在 `localStorage` 的 `nmnx.member.session` 里，**服务端读不到**。
 * 所以真正的强制只能由**后端接口鉴权**兜住 —— 前端这一层的作用是
 * "别让人看见一扇进不去的门"，不是"把门锁上"。
 *
 * 要变成服务端强制，得把 token 挪进 cookie，那是后端接口层面的事，不在本轮。
 * ---------------------------------------------------------------------------
 */

export default defineNuxtRouteMiddleware((to) => {
  /*
   * SSR / 预渲染期间**必须直接放行**。
   *
   * `nuxt generate` 会顺着页面里的 <a href> 把详情页一个个爬出来预渲染。
   * 那会儿没有 localStorage、`logged` 必为 false —— 要是这里照常判定，
   * 每个需要登录的页面都会在构建时被"重定向"走，预渲染整片失败。
   */
  if (import.meta.server) return

  const { logged, sessionReady, restoreSession } = useAccount()

  /*
   * 首次导航时登录态可能还没恢复。
   *
   * `restoreSession()` 的**同步段**（读 localStorage）会立刻把 `sessionReady`
   * 置为 true，所以这里**不需要 await 整个 Promise** —— 那会把异步段
   * `/me` 的网络往返也一起等上，每次导航都白等一次。
   */
  if (!sessionReady.value) restoreSession()

  /*
   * 同步段过后还没定下来：放行。
   *
   * 宁可漏拦，也不要在"登录态都还没搞清"的瞬间把人踢去登录页 ——
   * 那种误踢对已登录用户是很糟的体验（刷新一下突然被登出）。
   */
  if (!sessionReady.value) return

  if (logged.value) return

  return navigateTo(
    { path: '/account', query: { redirect: to.fullPath } },
    { replace: true },
  )
})
