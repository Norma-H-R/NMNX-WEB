import { createRouter, createWebHistory } from 'vue-router'
import { leafMenus } from './admin-menu'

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
 * 管理端没有匿名可看的内容，所以根路径直接落到登录页。
 * 登录守卫（未登录跳回 /login、已登录跳过 /login）等 core 的 Sanctum 接口
 * 就绪后再挂 —— 那时把 token 落到 pinia，在下面的路由上加 meta.requiresAuth 判断。
 */

// 模块增强：让 route.meta.title / icon / affix 有类型，拼错字段名时编译期就能发现
declare module 'vue-router' {
  interface RouteMeta {
    title?: string
    icon?: string
    affix?: boolean
  }
}

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/',
      redirect: { name: 'login' },
    },
    {
      path: '/login',
      name: 'login',
      component: () => import('@/views/LoginView.vue'),
    },
    {
      path: '/admin',
      // 外壳常驻，子路由在里面切换（也正因为常驻，页签栏才不会被切页面时重建）
      component: () => import('@/layouts/AdminLayout.vue'),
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

export default router
