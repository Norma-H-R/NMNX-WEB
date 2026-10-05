/**
 * 自媒体模块的**页内死数据**（前端临时填充，不进数据库）
 *
 * ⚠️ 这个文件里的账号、Token、AppID 全是**假的**，写在这里只有一个目的：
 *    让「自媒体 → 账号管理 / 新增账号」两个页面能看见版式与交互。
 *
 * 为什么不做成"调接口"：
 *   用户 2026-10-05 明确要求 —— 没有关联 API 的页面，后端由**另一条工具链**去写，
 *   这边只把页面做出来、用死数据填充，不要碰 core（不建表、不写 Seeder、不写接口）。
 *
 * 将来接线怎么改（**只改这一个文件，页面模板一行都不用动**）：
 *   把下面导出的常量换成 `await fetchMediaAccounts()` 之类的调用即可。
 *   字段名刻意与真实契约对齐 —— 也就是 `media_accounts` 表的列
 *   （`platform` / `name` / `type` / `app_id` / `secret_hint` / `token` /
 *     `aes_key_hint` / `encrypt_mode` / `is_default` / `status`），
 *   所以页面里取字段的方式不会变。
 *
 * 规格在哪：`core/docs/modules/15-media.md` 的「账号接入」与「推送方向」两节 ——
 *   这个文件里的每一个字段，那份文档里都有对应的说明与取值来源。
 *
 * @version 0.1.0
 * @since 2026-10-05
 */

/** 平台短键。**加平台只加这个联合类型的一个成员，不动表结构**（见规格决策 1） */
export type MediaPlatform = 'wechat_oa' | 'wechat_mini'

/** 账号类型 */
export type MediaAccountType = 'service' | 'subscription' | 'mini'

/** 消息加解密方式（微信官方三选一） */
export type MediaEncryptMode = 'plain' | 'compatible' | 'safe'

/** 账号状态 */
export type MediaAccountStatus = 'active' | 'disabled'

/**
 * 一个接入账号。
 *
 * ⚠️ **注意这里没有 `app_secret` 字段** —— 只有一个 `secret_hint`。
 *    AppSecret 是密文存的、**列表与详情永不回显**（见规格决策 6），
 *    界面上只显示"已配置" + **末 4 位**。
 *    这个类型里没有明文字段，是为了让"想回显明文"这件事**在类型层面就做不出来**。
 */
export interface MediaAccount {
  id: number
  platform: MediaPlatform
  name: string
  type: MediaAccountType
  /** 公开标识，明文 */
  app_id: string
  /** AppSecret 的提示串，形如 `****7f3a`；空串 = 还没配 */
  secret_hint: string
  /** 回调验签用的 Token（明文 —— 它是共享密钥，不是口令） */
  token: string
  /** EncodingAESKey 的提示串，形如 `****K9dQ` */
  aes_key_hint: string
  encrypt_mode: MediaEncryptMode
  is_default: boolean
  status: MediaAccountStatus
  /** 关联的粉丝数（展示用） */
  follower_count: number
  /** 最近一次成功调接口的时间（ISO 8601）；说明凭据是通的 */
  last_ok_at: string | null
  remark: string
}

/** 平台短键 → 展示名 */
export const PLATFORM_LABEL: Record<MediaPlatform, string> = {
  wechat_oa: '微信公众号',
  wechat_mini: '微信小程序',
}

/** 账号类型 → 展示名 */
export const TYPE_LABEL: Record<MediaAccountType, string> = {
  service: '服务号',
  subscription: '订阅号',
  mini: '小程序',
}

/** 加解密方式 → 展示名 + 说明（说明直接对应微信官方的措辞） */
export const ENCRYPT_MODE_META: Record<MediaEncryptMode, { label: string, hint: string, tone: 'ok' | 'warn' }> = {
  safe: { label: '安全模式', hint: '纯密文，微信强烈推荐', tone: 'ok' },
  compatible: { label: '兼容模式', hint: '明文密文共存，不推荐', tone: 'warn' },
  plain: { label: '明文模式', hint: '不加密，微信默认但最不安全', tone: 'warn' },
}

/** 账号列表（3 个演示账号，覆盖公众号 / 订阅号 / 小程序） */
export const MEDIA_ACCOUNTS: MediaAccount[] = [
  {
    id: 1,
    platform: 'wechat_oa',
    name: '南门拈星服务号',
    type: 'service',
    app_id: 'wx8f2a1c4e6b9d0f37',
    secret_hint: '****7f3a',
    token: 'nmnx_oa_token_2026',
    aes_key_hint: '****K9dQ',
    encrypt_mode: 'safe',
    is_default: true,
    status: 'active',
    follower_count: 4821,
    last_ok_at: new Date(Date.now() - 6 * 60_000).toISOString(),
    remark: '主号，承接文章分发与模板消息',
  },
  {
    id: 2,
    platform: 'wechat_oa',
    name: '南门拈星订阅号',
    type: 'subscription',
    app_id: 'wx3c7e5a2b8f1d9046',
    secret_hint: '****c1e8',
    token: 'nmnx_sub_token_2026',
    aes_key_hint: '',
    // ⚠️ 这条刻意做成"明文模式"：用来演示界面对**非安全模式**要有明确警示
    encrypt_mode: 'plain',
    is_default: false,
    status: 'active',
    follower_count: 1276,
    last_ok_at: new Date(Date.now() - 54 * 60_000).toISOString(),
    remark: '订阅号无自定义菜单权限（需认证），也不建议用明文模式',
  },
  {
    id: 3,
    platform: 'wechat_mini',
    name: '南门拈星小程序',
    type: 'mini',
    app_id: 'wxa1d4f7c0e3b62581',
    secret_hint: '****40b7',
    token: '',
    aes_key_hint: '',
    encrypt_mode: 'safe',
    is_default: false,
    status: 'disabled',
    follower_count: 0,
    last_ok_at: null,
    remark: '暂未启用；小程序没有自定义菜单（走 request 合法域名）',
  },
]

// ── 接入进度（页头那条状态带） ─────────────────────────────────────────

/** 接入进度四步，用来一眼看出"做到哪了" */
export interface SetupStep {
  label: string
  done: boolean
  hint: string
}

export const SETUP_STEPS: SetupStep[] = [
  { label: '规格已定', done: true, hint: '15-media.md 九条决策 + 账号接入 + 推送方向' },
  { label: '数据表已建', done: true, hint: 'media_accounts / followers / messages / materials' },
  { label: '后端未开始', done: false, hint: 'driver 接口、验签回调、凭据加密都还没做' },
  { label: '待接入联调', done: false, hint: '需要真实 AppID / AppSecret 才能联调' },
]

// ── 自定义菜单草稿（新增账号页的编辑区块用） ───────────────────────────

/** 菜单按钮的动作类型（微信官方支持的一小部分，够用即可） */
export type MenuActionType = 'view' | 'click' | 'miniprogram'

/** 一个菜单按钮。`children` 只有一级菜单会有；二级的 children 恒为空 */
export interface MenuButton {
  name: string
  type: MenuActionType
  /** `view` = 网页地址；`click` = 自定义事件 key；`miniprogram` = 小程序 appid+path */
  value: string
  children: MenuButton[]
}

/**
 * 微信官方的硬限制。
 *
 * ⚠️ 这两条**必须由界面强制**（加按钮时禁用/提示），不能等提交后让微信报错 ——
 *    那种错误信息对运营来说完全看不懂。
 */
export const MENU_LIMITS = {
  /** 一级菜单最多 3 个 */
  topLevel: 3,
  /** 每个一级菜单下最多 5 个二级菜单 */
  children: 5,
  /** 一级菜单名字节上限（微信按字节算，不是字符） */
  nameBytes: 16,
} as const

/** 菜单动作类型 → 展示名与"值"那一栏的填写提示 */
export const MENU_TYPE_META: Record<MenuActionType, { label: string, valueLabel: string, placeholder: string }> = {
  view: { label: '跳转网页', valueLabel: '网页地址', placeholder: 'https://' },
  click: { label: '自定义事件', valueLabel: '事件 key', placeholder: '如 ABOUT_US' },
  miniprogram: { label: '跳转小程序', valueLabel: 'appid:path', placeholder: 'wx123…:/pages/index' },
}

/** 一份菜单草稿（演示数据，给编辑区块当初始值） */
export const MENU_DRAFT: MenuButton[] = [
  {
    name: '了解我们',
    type: 'view',
    value: '',
    children: [
      { name: '产品介绍', type: 'view', value: 'https://nmnx.example/products', children: [] },
      { name: '团队理念', type: 'view', value: 'https://nmnx.example/about', children: [] },
      { name: '实测报告', type: 'view', value: 'https://nmnx.example/reports', children: [] },
    ],
  },
  {
    name: '内容',
    type: 'view',
    value: '',
    children: [
      { name: '官方文章', type: 'view', value: 'https://nmnx.example/articles', children: [] },
      { name: '会员博客', type: 'view', value: 'https://nmnx.example/blog', children: [] },
      { name: '论坛', type: 'view', value: 'https://nmnx.example/forum', children: [] },
    ],
  },
  {
    name: '领取测试资格',
    type: 'view',
    value: 'https://nmnx.example/apply',
    children: [],
  },
]

// ── 接入检查清单（新增账号页最后一段） ─────────────────────────────────

/** 一条接入前必须做完的检查项 */
export interface SetupCheckItem {
  id: string
  label: string
  /** 为什么必须做 —— 不做会出什么事 */
  risk: string
}

/**
 * 接入检查清单。
 *
 * ⚠️ 这几条**每一条都对应一个"不做就调不通"的具体后果**，不是泛泛的提醒：
 *    IP 白名单不做会报 `errcode 40164`；token 不集中缓存会偶发 401；
 *    回调地址填错则微信那边永远显示"配置失败"。详见 15-media.md 的「接入运维清单」。
 */
export const SETUP_CHECKS: SetupCheckItem[] = [
  {
    id: 'callback-url',
    label: '已把回调地址填进微信后台的「服务器配置」',
    risk: '填错或漏填，微信那边永远停在"配置失败"，消息一条也收不到',
  },
  {
    id: 'ip-whitelist',
    label: '已把服务器出口 IP 加入公众平台的 IP 白名单',
    risk: '不做则取 access_token 直接失败，报 errcode 40164（invalid ip）',
  },
  {
    id: 'echostr',
    label: '回调接口已能原样返回 echostr（微信会先发一次 GET 验签）',
    // ⚠️ 这句是要**显示给用户看的**（渲染在页面上），所以不能写 Markdown 的 ** ——
    //    模板里 ** 会原样变成星号。要强调就用「」或者让页面自己加粗。
    risk: '返回时【不要】套 {code,message,data,meta} 信封，套了就永远配置不成功',
  },
  {
    id: 'token-cache',
    label: 'access_token 走集中缓存（不是每次现取）',
    risk: '它全局唯一、7200 秒过期，新取一次会让旧的失效 —— 多进程各取各的会偶发 401',
  },
  {
    id: 'aes-key',
    label: '若选安全模式，EncodingAESKey 已配且为 43 位',
    risk: '长度不对或字符集不符，微信直接拒绝保存配置',
  },
]

// ── 平台能力对照（账号管理页的说明用） ─────────────────────────────────

/** 一个平台支持哪些能力（照着微信官方给，别自己加） */
export interface PlatformCapability {
  platform: MediaPlatform
  /** 自定义菜单：**服务号默认开通、订阅号需认证**；小程序没有这个概念 */
  menu: boolean
  /** 模板消息 / 订阅消息 */
  template: boolean
  /** 网页授权（拿 openid / unionid） */
  oauth: boolean
  /** 补充说明 */
  note: string
}

export const PLATFORM_CAPABILITIES: PlatformCapability[] = [
  { platform: 'wechat_oa', menu: true, template: true, oauth: true, note: '服务号默认有自定义菜单与模板消息；订阅号需认证才有菜单' },
  { platform: 'wechat_mini', menu: false, template: true, oauth: true, note: '小程序没有自定义菜单，改走 request 合法域名与订阅消息' },
]
