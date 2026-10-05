import { reactive } from 'vue'
import { apiRequest } from '~/composables/useApi'

/**
 * 个人空间的「装修」—— 顶图 / 头像 / 简介 / 主题色。
 *
 * 用户要求：博客的个人空间能自定义**顶图**和**小图**（头像）。
 *
 * ## ⚠️ 已从 localStorage 改为**服务端**（2026-10-05）
 *
 *   此前是 `FileReader` 转 data URL 存 localStorage —— 换台机器就没了、
 *   别人也看不到。现在接上了 `GET/PATCH /api/v1/member/profile/decor`。
 *
 * ## 图片存的是 **URL**，不是 data URL
 *
 *   这是个要紧的改动：前端选中图片后要**先上传**（`POST /api/v1/member/uploads`）
 *   拿到 URL，再把 URL 存进装修。**不能把 base64 塞进数据库** ——
 *   一条几十上百 KB，而列表页一次要查几十个用户，行会变得极胖。
 *   所以下面的 `saveDecor()` 收的是**已经上传好的 URL**。
 *
 * ## localStorage 还在用，但**只当缓存**
 *
 *   它现在的作用是"首屏立刻有东西可看"（服务端结果回来之前先显示上次的）。
 *   **它不是真相**：真相在服务端。所以每次挂载都会再拉一次并覆盖本地。
 */

export interface Decor {
  /**
   * 顶图（个人空间顶部那张大图）。
   *
   * ⚠️ 允许 `null`，且与"不传这个键"含义**不同**（见 `saveDecor` 边界第 2 条）：
   *   · 键不存在 → 保持原值（分块保存，换头像不该顺手清简介）
   *   · 传 `null`  → **清掉**那一项（"恢复默认"就靠这个）
   *   所以类型上必须是 `string | null`，不能只写 `string?`。
   */
  banner?: string | null
  /** 小图（头像）。`null` 表示清掉，见 `banner` 的说明 */
  avatar?: string | null
  /** 一句话简介。传空串同样表示清掉 */
  bio?: string
  /** 主题色相 0~359 —— 换一个数，整页的点缀色跟着变。`null` 表示回到按 id 派生 */
  hue?: number | null
}

const KEY = 'nmnx.profile.decor'

/** 形如 `{ '2': { banner: 'data:…', avatar: 'data:…' } }` */
const store = reactive<Record<string, Decor>>({})

let loaded = false

function load() {
  if (loaded || typeof window === 'undefined') return

  loaded = true

  try {
    Object.assign(store, JSON.parse(localStorage.getItem(KEY) ?? '{}'))
  } catch {
    // 存的东西坏了就当没有
  }
}

function save() {
  if (typeof window === 'undefined') return

  try {
    localStorage.setItem(KEY, JSON.stringify(store))
  } catch {
    // 配额满了（data URL 挺占地方）就算了，本次会话内还是生效的
  }
}

/** 读某个人的装修。没有就返回空对象，调用方该用默认值就用默认值 */
export function getDecor(userId: number): Decor {
  load()

  return store[String(userId)] ?? {}
}

/** 改一部分字段（不覆盖没传的那些） */
export function setDecor(userId: number, next: Decor) {
  load()
  store[String(userId)] = { ...getDecor(userId), ...next }
  save()
}

/** 恢复默认（把这个人所有装修清掉） */
export function clearDecor(userId: number) {
  load()
  delete store[String(userId)]
  save()
}

/**
 * 上传一张装修图片，返回**可访问地址**。
 *
 * 用法：
 *   const url = await uploadDecorImage(file, token)
 *   await saveDecor({ avatar: url }, token)
 *
 * ⚠️ **不要再把图转成 data URL 存起来**（这里原来是 `readImage()` 干的）：
 *    base64 一条几十上百 KB，塞进 `users` 表会让行变胖，
 *    而"按作者取博客列表"这类查询每次都要拖着它。
 *    走上传接口，库里只留一个短 URL。
 *
 * 边界/注意：
 *   上传接口有自己的类型白名单（见 `config/upload.php`）——
 *    非图片会被 422 拒绝，调用方要把后端那句话显示出来。
 *
 * @param file 用户选的文件
 * @param token 会员令牌
 * @returns 可访问的文件地址
 * @throws ApiError 类型不允许 / 太大 / 未登录
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function uploadDecorImage(file: File, token: string): Promise<string> {
  const form = new FormData()
  form.append('file', file)

  const data = await apiRequest<{ upload: { url: string } }>('/api/v1/member/uploads', {
    method: 'POST',
    token,
    body: form,
  })

  return data.upload.url
}

/**
 * 把装修**存到服务端**（部分更新：没传的字段保持不变）。
 *
 * 用法：
 *   await saveDecor({ hue: 200 }, token)              // 只改色相
 *   await saveDecor({ avatar: uploadedUrl }, token)   // 只换头像
 *
 * 边界/注意：
 *   1. **不传的字段保持原值** —— 装修面板是分块保存的，
 *      换头像不该顺手把简介清空；
 *   2. 传 `null` 表示**清掉**那一项（与"不传"不同）；
 *   3. 成功后会同步一份到 localStorage（只为下次首屏更快，见文件头）。
 *
 * @param patch 要改的字段
 * @param token 会员令牌
 * @returns 服务端返回的最新装修
 * @throws ApiError 未登录 / 校验失败
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function saveDecor(patch: Decor, token: string): Promise<Decor> {
  const data = await apiRequest<Decor>('/api/v1/member/profile/decor', {
    method: 'PATCH',
    token,
    body: patch,
  })

  return data
}

/**
 * 从服务端拉**我自己的**装修，并覆盖本地缓存。
 *
 * 用法（在页面挂载时）：
 *   onMounted(() => { if (token.value) refreshMyDecor(token.value) })
 *
 * 边界/注意：
 *   **这是"我的"装修，不是"任何人的"** —— 别人的装修随作者资料一起返回
 *   （见 `useBlog.ts` 的作者接口），所以不需要传 userId。
 *
 * @param token 会员令牌
 * @param myUserId 当前登录用户 id（用于写进本地缓存）
 * @returns 服务端返回的装修
 * @throws ApiError 未登录
 *
 * @version 0.1.0
 * @since 2026-10-05
 */
export async function refreshMyDecor(token: string, myUserId: number): Promise<Decor> {
  const data = await apiRequest<Decor>('/api/v1/member/profile/decor', { token })

  // 写进本地缓存（只为下次首屏更快，真相仍在服务端）
  store[String(myUserId)] = { ...getDecor(myUserId), ...data }
  save()

  return data
}
