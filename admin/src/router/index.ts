import { createRouter, createWebHistory } from 'vue-router'
import { leafMenus } from './admin-menu'
import { getToken } from '@/api/client'

/**
 * 路由表。
 *
 * 所有页面组件一律用动态 import —— 每个页面会被切成独立 chunk，
 * 只在真正访问时下载，首屏不需要的模块完全不进初始包。
 *
 * 路径约定：
 *   /            重定向到 /login
 *   /login       登录 / 注册
 *   /admin       控制台外壳（侧栏 + 顶部页签栏），子路由由 ADMIN_MENUS 生成
 *     /admin           概览（默认落地页）
 *     /admin/blog      博客
 *     /admin/forum     论坛
 *     /admin/articles  文章
 *     /admin/notices   公告
 *     /admin/audit     审计
 *     /admin/media     自媒体
 *     /admin/users     用户
 *     /admin/products  产品
 *
 * 子路由不在这里手写，而是从 router/admin-menu.ts 推出来 ——
 * 那个文件同时是侧栏菜单和页签标题的数据源，加模块只改那一处。
 *
 * 管理端没有匿名可看的内容，所以根路径直接落到登录页，
 * 且 `/admin` 整棵子树标了 `meta.requiresAuth`（守卫见文件末尾）。
 */

// 模块增强：让 route.meta.title / icon / affix 有类型，拼错字段名时编译期就能发现
declare module 'vue-router' {
  interface RouteMeta {
    title?: string
    icon?: string
    affix?: boolean
    /** 需要登录才能进（守卫据此拦人，见文件末尾的 `beforeEach`） */
    requiresAuth?: boolean
  }
}

const router = createRouter({
  /*
   * 路由 base 固定为 `/`，**不要**用 `import.meta.env.BASE_URL`。
   *
   * 后台部署在 `/admin/` 下（Vite 的 base 也是 `/admin/`，资源才带前缀），
   * 但路由表里的路径本身已经写了 `/admin`。若这里再用 `/admin/` 当 base，
   * 浏览器地址 `/admin/sgsp` 会被剥成 `/sgsp`，再去匹配 `/admin/sgsp` —— 永远匹配不到，
   * 表现就是整页空白（只剩过渡遮罩）。
   *
   * 所以：Vite base 管资源前缀，路由 base 用 `/`，路由路径自己带 `/admin`。
   */
  history: createWebHistory(),
  routes: [
    {
      path: '/',
      redirect: { name: 'admin-overview' },
    },
    {
      path: '/admin/login',
      name: 'login',
      component: () => import('@/views/LoginView.vue'),
      meta: { title: '登录' },
    },
    {
      path: '/admin',
      // 外壳常驻，子路由在里面切换（也正因为常驻，页签栏才不会被切页面时重建）
      component: () => import('@/layouts/AdminLayout.vue'),
      /*
       * 登录要求标在**父路由**上，不逐个写在子路由里。
       *
       * 子路由是 `leafMenus()` 推出来的（还有两条文章编辑页），
       * 逐个标记意味着"加一个模块就要记得加一次"—— 迟早漏。
       * 标在父级上，整棵子树自动继承（Vue Router 的 `meta` 会沿路由记录合并）。
       */
      meta: { requiresAuth: true },
      children: [
        // 只展开叶子 —— "系统设置"这种分组没有自己的页面，不该占一条路由
        ...leafMenus().map((menu) => ({
          path: menu.path,
          name: menu.key,
          component: menu.component,
          meta: { title: menu.title, icon: menu.icon, affix: menu.affix },
        })),

        /*
         * 文章的**编辑页**（新建 / 修改）。
         *
         * ⚠️ 它们**刻意不在侧栏菜单里**（所以没写进 `admin-menu.ts`）：
         *   侧栏是"模块清单"，而"编辑第 5 篇文章"是**从列表点进去的临时页面**，
         *   列进菜单既没意义（点它要编辑哪一篇？）也会把侧栏撑乱。
         *   它们是**页签**（`tabs.open()` 认 `route.name` + `meta.title`），
         *   所以打开后会出现在顶部页签栏，可以来回切。
         *
         * 为什么新建与编辑是**两个路由**而不是一个带可选参数的路由：
         *   页签的 key 就是路由 name，两个 name 才能出现"新建文章"与"编辑文章"
         *   两个不同的页签标题。共用编辑器组件的做法见两个 View 文件。
         */
        {
          path: 'articles/new',
          name: 'admin-article-new',
          component: () => import('@/views/admin/ArticleNewView.vue'),
          meta: { title: '新建文章', icon: 'article' },
        },
        {
          // `\\d+` 约束：`/admin/articles/foo/edit` 不该匹配到这里（那是脏 URL）
          path: 'articles/:id(\\d+)/edit',
          name: 'admin-article-edit',
          component: () => import('@/views/admin/ArticleEditView.vue'),
          meta: { title: '编辑文章', icon: 'article' },
        },
      ],
    },
  ],
})

/**
 * 登录守卫。
 *
 * ## 为什么必须挂（这不是"锦上添花"）
 *
 *   后台是"没有匿名可看的内容"，但此前**没有守卫** —— 直接敲 `/admin/blog`
 *   会真的把页面渲染出来，然后页面里每个请求挨个挨 401。表现是
 *   "白屏 / 空列表闪一下，再跳登录页"，而不是进门就被拦住。
 *
 *   更糟的是**退出登录**：那时侧栏的"退出"只做了路由跳转，
 *   令牌根本没清 —— 配着没有守卫，点完"退出"直接敲 `/admin` 又进去了。
 *   （登出本身已在 `AdminLayout.logout()` 里补全：撤服务端令牌 + 清本地。）
 *
 * ## 三条规则
 *
 *   1. 去 `/login`：**已登录就别再登一次**，直接进控制台。
 *      否则用户点收藏夹里的 `/login` 会看到登录页，以为掉线了。
 *   2. 去 `/admin/*`：没令牌 → 跳登录页，并把**原目标**记进 `query.redirect`，
 *      登录成功后回到他本来要去的那一页（不然每次都被扔回概览）。
 *   3. 其余放行。
 *
 * ## 两道防线，各管一段（别把两者搞混）
 *
 *   - **这里**判的是"**有没有**令牌" —— 纯本地判断，不发请求。
 *   - "令牌**还有效吗**"只有服务端知道：那个由 `client.ts` 收到 401 时
 *     清令牌并广播 `nmnx:unauthenticated`、`main.ts` 监听后把人送回登录页。
 *
 *   ⚠️ 本地那份会话自带 24 小时过期，`getToken()` 会顺手清掉已过期的，
 *      所以"过期了但没发过请求"这种情况也进不来。
 *
 * ⚠️ 这里**不拉权限**：权限由 `main.ts` 启动时拉、403 时重拉。
 *    放这里会多一次重复请求，还会让守卫依赖网络（网络慢就卡在跳转上）。
 */
router.beforeEach((to) => {
  const authed = getToken() !== null

  if (to.name === 'login') {
    return authed ? { name: 'admin-overview' } : true
  }

  if (to.meta.requiresAuth && !authed) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }

  return true
})

export default router
