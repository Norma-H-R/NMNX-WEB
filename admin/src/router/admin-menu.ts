import type { Component } from 'vue'

/**
 * 后台模块清单 —— 侧栏菜单、子路由、页签标题的**唯一数据源**。
 *
 * 之前想的是"路由表里写一遍、侧栏菜单里再写一遍"，那样加一个模块要改两处，
 * 迟早会漏。现在改成：这里写一次，router 用它生成子路由、AdminLayout 用它渲染菜单。
 *
 * key 有两个身份，必须成对保持一致：
 *   1) 路由 name（router.push({ name }) 用它）
 *   2) 页面组件的 defineOptions({ name })，也就是 <KeepAlive :include> 的匹配名
 *
 * 支持两层结构：
 *   带 children 的是**分组**（如"系统设置"）—— 它本身没有页面、不进路由表、
 *   也不会被开成页签，只在菜单里当可展开的父项；只有叶子节点（有 component）
 *   才会生成路由。所以加一个分组下面挂几个页面，不需要动路由逻辑。
 */
export type AdminMenu = {
  key: string
  /** 相对 /admin 的路径，空串就是 /admin 本身。分组节点的 path 当前缀用 */
  path: string
  title: string
  icon: string
  /** 固定页签：不可关闭。概览作为落地页必须常驻 */
  affix?: boolean
  /** 叶子节点才有；没有它说明这是分组 */
  component?: () => Promise<Component>
  children?: AdminMenu[]
}

export const ADMIN_MENUS: AdminMenu[] = [
  {
    key: 'admin-overview',
    path: '',
    title: '概览',
    icon: 'overview',
    affix: true,
    component: () => import('@/views/admin/OverviewView.vue'),
  },
  {
    key: 'admin-blog',
    path: 'blog',
    title: '博客',
    icon: 'blog',
    component: () => import('@/views/admin/BlogView.vue'),
  },
  {
    key: 'admin-forum',
    path: 'forum',
    title: '论坛',
    icon: 'forum',
    component: () => import('@/views/admin/ForumView.vue'),
  },
  {
    key: 'admin-article',
    path: 'articles',
    title: '文章',
    icon: 'article',
    component: () => import('@/views/admin/ArticleView.vue'),
  },
  {
    key: 'admin-notice',
    path: 'notices',
    title: '公告',
    icon: 'notice',
    component: () => import('@/views/admin/NoticeView.vue'),
  },
  {
    key: 'admin-audit',
    path: 'audit',
    title: '审计',
    icon: 'audit',
    component: () => import('@/views/admin/AuditView.vue'),
  },
  {
    /*
     * 自媒体 —— **站外平台**（微信公众号 / 小程序 → 后续 Telegram），把内容多方发布。
     *
     * ⚠️ **它和下面的「文件库」不是一回事**（这两个概念被混过，写在这里防复发）：
     *   · **自媒体**（这个分组）：站**外**平台账号，往外发内容。
     *   · **文件库**（`admin-files`）：站**内**上传文件的登记册，图床性质。
     *   刻意把它们**放在相邻两行** —— 摆在一起，一眼就看得出是两个东西。
     *
     * ⚠️ 后端目录仍叫 `app/Modules/Media/`（里面同时住着这两块的东西）。
     *   改目录要动几十处 `use` 与路由，收益远小于风险，所以不改；
     *   名字上的区分靠这条注释与 `15-media.md` 的术语澄清。
     *
     * 做成**分组**而不是单个页面：账号管理是"看有哪些号"，新增账号是"配参数 + 配菜单"，
     * 两件事各自独立。分组机制见下方「系统设置」那一段。
     */
    key: 'admin-media',
    path: 'media',
    title: '自媒体',
    icon: 'media',
    children: [
      {
        /*
         * 账号管理（列表）。
         *
         * `key` 仍是 `admin-media` —— 它原来就是这个入口的路由 name，
         * 继承了它是为了让**已经开着的页签不作废**（改了 key，页签会指不到东西）。
         */
        key: 'admin-media',
        path: 'media',
        title: '账号管理',
        icon: 'media',
        component: () => import('@/views/admin/SelfMediaView.vue'),
      },
      {
        /*
         * 新增 / 编辑账号。
         *
         * 刻意也进侧栏（而不是只从列表页点进去）：这一页要填 **AppID / AppSecret /
         * Token / EncodingAESKey** 一大堆参数，还要配自定义菜单 —— 是个"坐下来干一阵"的活，
         * 不是随手一点的动作。给它一个固定入口，配到一半切走了也能回来。
         */
        key: 'admin-media-new',
        path: 'media/new',
        title: '新增账号',
        icon: 'plus',
        component: () => import('@/views/admin/media/AccountEditView.vue'),
      },
    ],
  },

  /*
   * 文件库 —— 全站上传文件的登记册（**所有人，含官方**）。
   *
   * ⚠️ **它和上面那组「自媒体」不是一回事**（这是本项目最容易混的一对概念）：
   *   · **自媒体**（`admin-media` 分组）：站**外**平台账号（公众号 / 小程序），往外发内容。
   *   · **文件库**（本项）：站**内**上传文件的登记册，图床性质，先本地后对象存储。
   *   刻意把它们**放在相邻两行** —— 摆在一起，一眼就看得出这是两个东西。
   *
   * ⚠️ 后端目录仍叫 `app/Modules/Media/`（里面同时住着这两块的东西）。
   *   改目录要动几十处 `use` 与路由，收益远小于风险，所以不改；
   *   名字上的区分靠这一行注释与 `15-media.md` 的术语澄清。
   */
  {
    key: 'admin-files',
    path: 'files',
    title: '文件库',
    icon: 'files',
    component: () => import('@/views/admin/MediaView.vue'),
  },
  {
    key: 'admin-user',
    path: 'users',
    title: '用户',
    icon: 'user',
    component: () => import('@/views/admin/UserView.vue'),
  },
  {
    key: 'admin-product',
    path: 'products',
    title: '产品',
    icon: 'product',
    component: () => import('@/views/admin/ProductView.vue'),
  },
  {
    /*
     * 资格申请（测试 / 观摩）。
     *
     * 摆在「产品」旁边而不是塞进系统设置：它是产品域的一条**业务流**
     * （用户申请 → 运营联系 → 发资格），不是一个配置项。
     * 后端挂的也是 `product.read`（能看产品域即可），权限归属与位置是一致的。
     *
     * 页面上的红点 = 待处理申请数（`pending_count`），且**不随状态筛选变化**。
     */
    key: 'admin-trial',
    path: 'trial-applications',
    title: '资格申请',
    icon: 'product',
    component: () => import('@/views/admin/TrialApplicationView.vue'),
  },
  {
    /*
     * 系统设置 —— 放的是**全局的、跨模块的**东西。
     *
     * 判断标准不是"这个页面重不重要"，而是"它属于某一个内容模块，还是被多个模块共用"。
     * 属于单个模块的（文章、博客、论坛…）留在侧栏一级；共用的收进这里。
     * 这样一级菜单就是"业务模块清单"，不会被配置项越挤越长。
     */
    key: 'admin-system',
    path: 'system',
    title: '系统设置',
    icon: 'settings',
    children: [
      {
        /*
         * 全局分类与标签（横切能力，模块 0 Support）。
         *
         * ⚠️ 它**不是"文章的分类"** —— 文章、博客、论坛共用同一份字典，
         *   所以放在这里（全局设置）而不是挂在文章旁边：
         *   挂在文章下面会让人以为"改的是文章的分类"，而这个页面一改，
         *   博客和论坛的筛选、官网的导航跟着一起变。
         *
         * `key` 保持 `admin-taxonomy` 不变（只改了 `path`）——
         * 它是路由 name，也是页签的标识：改了 key，已经开着的页签就废了。
         */
        key: 'admin-taxonomy',
        path: 'system/taxonomy',
        title: '分类标签',
        icon: 'tag',
        component: () => import('@/views/admin/TaxonomyView.vue'),
      },
      {
        key: 'admin-system-admins',
        path: 'system/admins',
        title: '管理员设置',
        icon: 'team',
        component: () => import('@/views/admin/SystemAdminsView.vue'),
      },
    ],
  },
]

/**
 * 把菜单树拍平成叶子节点。
 * 路由表只需要叶子（分组没有页面），页签也不会因为点了一个分组而凭空多出来。
 */
export function flattenMenus(menus: AdminMenu[] = ADMIN_MENUS): AdminMenu[] {
  return menus.flatMap((menu) => (menu.children?.length ? flattenMenus(menu.children) : [menu]))
}

/** 叶子节点（确定有 component）—— 路由表用这个，TS 也能顺势收窄类型 */
export type LeafMenu = AdminMenu & { component: () => Promise<Component> }

export function leafMenus(menus: AdminMenu[] = ADMIN_MENUS): LeafMenu[] {
  return flattenMenus(menus).filter(
    (menu): menu is LeafMenu => typeof menu.component === 'function',
  )
}
