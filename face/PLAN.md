# face · 工作计划与注意事项

> 版本：`1.0.0` · 最后更新：`2026-10-05`
> 这份文档**替代**了根目录的 `HANDOFF-face-wiring.md`（原件已删）。

---

## 一、这个目录是什么

`face/` 是**官网**（Nuxt 4，SSR 开启）。

```
技术栈   Nuxt 4 / Vue 3 / TypeScript
端口     127.0.0.1:3000
取数     全部走 core 的 /api/v1/public/*（公开）与 /member/*（要登录）
状态     会员令牌在 localStorage（`useAccount`），**服务端读不到** →
         需要令牌的取数必须 `server: false`
```

---

## 二、现在的状态（2026-10-05）

### 数据层：**零假数据**

| composable | 状态 |
|---|---|
`useApi.ts` | 底座（`apiRequest` / `ApiError`） |
`useAccount.ts` | ✅ 登录/注册/登出/会话恢复（**唯一残留**：`licenses` 是占位，等 License 模块） |
`useBlog.ts` | ✅ 全走接口（含作者主页、我的投稿、投稿增改） |
`useComments.ts` | ✅ 评论读写与互动 |
`useCommentCount.ts` | ✅ |
`useForum.ts` | ✅ 列表/详情/版块走接口（`BOARDS` 常量保留，仅用于"版块名 → slug"映射） |
`useNotices.ts` | ✅ **本轮接上回复通知**（此前写死三条）+ 公告 |
`usePosts.ts` | ✅ |
`useProduct.ts` | ✅ |
`useProfileDecor.ts` | ✅ **本轮从 localStorage 改为服务端** |
`useReports.ts` | ✅ **本轮从造数改为接口** |
`usePageLink/Veil/StickyTitle` | 纯 UI 工具 |

### 页面

```
✅ 已接真数据：/  /articles  /articles/{slug}  /products  /products/{slug}
              /blog  /blog/{slug}  /blog/mine  /blog/new  /blog/edit/{id}
              /forum  /forum/{slug}  /notices  /notices/{id}
              /u/{id}  /account  /apply  /forum/moderator  /reports  /reports/{slug}
```

---

## 三、⚠️ 注意事项

### 3.1 `currentMemberId()` 在 SSR 时 `user.value` 是 undefined

**实测踩到**：我写过 `user.value.id`，而**服务端渲染时 `user.value` 整个是 undefined**，
于是 `Cannot read properties of undefined` → **博客与论坛两个详情页双双 500**。

**规矩**：这个函数（判断"这条是不是我发的"）**必须逐层防御式取值**，
认不出就返回 0 —— 它不该有能力弄崩页面。
```ts
const current = (user as { value?: { id?: number | null } | null } | undefined)?.value
return current?.id ?? 0
```

### 3.2 需要令牌的取数：`server: false` + `watch: [token]`

令牌在 localStorage，**服务端读不到**。不加 `server: false` 的话：
```
服务端取 → 401 → 把"未登录"画进首屏 → 客户端再刷一次
```
而令牌是**异步恢复**的，所以还要 `watch: [token]` 才能在恢复后重取。

### 3.3 乐观更新必须配回滚

本站所有互动（点赞/收藏/评论）都是"**先改本地让点击立刻有反馈**"，
但**只乐观不回滚比不乐观更糟** —— 用户以为点上了，刷新一看没变。

标准三段式（`blog/index.vue` 与本轮多处都是这个写法）：
```
① 乐观改本地 → ② 真写库 → ③ 失败回滚 + 给提示（提示用后端 message）
```

### 3.4 不要拿 `body_html` 当 Markdown 源

编辑器（`BlogEditor`）要的是 **`body_md`**，而**只有
`GET /member/blogs/{id}` 会给** —— 公开接口与列表接口刻意都不给
（源是作者的东西；列表要省流量）。

拿 `body_html` 回填再保存，**正文会烂**（转义、缩进、代码围栏全乱）。

### 3.5 筛选清单不要在前端维护

策略、品种、版块、分类这些清单**从接口取**（列表接口会一并返回）。
前端自己维护一份的话，后端加了一项，筛选里就漏了它 ——
而那种遗漏在界面上表现为"筛不出某些内容"，很难归因。

### 3.6 互动/发布失败时**必须**把原因显示出来

后端返回的 `message` 已经是人话（"申请理由至少写 10 个字"），
直接显示即可。**静默失败最伤人**：用户不知道自己哪里错了。

⚠️ 目前有两处**只赋值没渲染**（`blog/index.vue` 与 `blog/[slug].vue` 的 `reactError`），
失败时数字会回滚但看不到原因 —— 待补。

### 3.7 `useAsyncData` 的 key 要含筛选条件

```ts
() => `reports:${strategy.value}:${symbol.value}`   // ✓ 改筛选会重取
() => `reports`                                      // ✗ 改了筛选不重取
```

### 3.8 异步取数要**单独一态**"加载中"

**实测踩到**：报告详情页的数据是异步取的，不区分加载态的话，
**加载期间会先闪一下"没有找到这份报告"** —— 那对用户是明确误导
（他以为链接错了，其实只是还没取回来）。

---

## 四、待办

```
① 补两处"失败原因没有显示位"（blog/index.vue、blog/[slug].vue 的 reactError）
② 账户页的"授权/设备/战报/订单"四块仍是占位 —— **等 core 的 License 模块**
③ 评论数的就地更新（发完评论，列表上那个数字要刷新才变）
④ 版主申请页的版块下拉仍读 `useForum` 的 BOARDS 常量 ——
   可改成接口的版块列表（`GET /public/forum/boards` 已有）
⑤ 装修面板：**图片要先上传再存 URL**
   （`uploadDecorImage()` 已写好，页面接上即可）
   ⚠️ 不要再退回 data URL —— base64 塞进 users 表会让行变胖
```

---

## 五、常用命令

```bash
npm run dev      # 起开发服务（:3000）
npm run build    # 构建
npx nuxi typecheck   # ⚠️ **当前不可用**：项目没装 vue-tsc
                     #    要用的话先 `npm add -D typescript vue-tsc`
```

**验证方式**：本目录没有类型检查可用，实际靠"**页面能否 200**"来验：
```bash
curl -s -o NUL -w %{http_code} http://localhost:3000/blog
```
⚠️ 但那只能证明"渲染没炸"，**证明不了"数据对"** ——
数据正确性靠 core 侧的接口测试与实测脚本。
