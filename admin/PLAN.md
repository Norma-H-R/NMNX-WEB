# admin · 工作计划与注意事项

> 版本：`1.0.0` · 最后更新：`2026-10-05`
> 这份文档**替代**了 `BACKEND-TODO-announcement.md` 与 `BACKEND-TODO-comment-post.md`（原件已删）。

---

## 一、这个目录是什么

`admin/` 是**后台管理端**（Vue 3 + Naive UI + Vite）。

```
技术栈   Vue 3 / Naive UI / TypeScript / Vite
端口     127.0.0.1:3100
取数     全部走 core 的 /api/v1/admin/*（**没有自己的后端**）
登录     管理员令牌（存 localStorage），页面上按权限 key 隐藏按钮
```

---

## 二、现在的状态（2026-10-05）

### 页面接线情况

| 页面 | 状态 | 取数来源 |
|---|---|---|
`LoginView` | ✅ | `/admin/login`、`/admin/me/permissions` |
`OverviewView`（概览） | ✅ **本轮新接** | `GET /admin/overview` |
`UserView`（用户） | ✅ | `GET /admin/users`、`/admin/users/{id}` |
`SystemAdminsView`（系统管理员） | ⚠️ **只读** | `GET /admin/users`；**写操作没接**（见 3.1） |
`BlogView`（博客） | ✅ | `/admin/blogs`、`/hide` |
`ForumView`（论坛） | ✅ | `/admin/forum/posts`、`/pin`、`DELETE` |
`ProductView`（产品） | ✅ | `/admin/products` CRUD |
`ArticleView/New/Edit`（文章） | ✅ | 转发 `PostManager` → `/admin/posts` |
`NoticeView`（公告） | ✅ | 转发 `AnnouncementManager` → `/admin/announcements` |
`TaxonomyView`（分类标签） | ✅ | `/admin/taxonomy/*` |
`TrialApplicationView`（资格申请） | ✅ | `/admin/trial-applications`（含待处理红点） |
`MediaView`（文件库） | ✅ **本轮新接** | `GET /admin/files`、`/files/{id}`、`DELETE` |
`SelfMediaView`＋`media/AccountEditView`（自媒体） | ✅ **本轮新接** | `/admin/media/accounts` CRUD |
`AuditView`（审计） | ✅ **本轮新接** | `GET /admin/audit-logs`（含"沉默提醒"汇总） |

### ⚠️ 但**前端页面还没全部改成读真接口**

本轮做的是**后端**（core 里那 8 处死数据全部入库）。
上面这些页面的**数据源改成接口**是下一步的活 —— 现在它们仍读
`src/views/admin/data/*.ts` 里那份页内死数据。

**但契约已经对齐**：那些死数据文件的字段是**照着真接口的出参写的**，
所以接线时**改数据源即可，模板一行不用动**。
逐页对照：

```
OverviewView       → GET /admin/overview          出参：content / users / pending
AuditView          → GET /admin/audit-logs         出参：items / today
MediaView（文件库） → GET /admin/files              出参：items / total（**真分页**）
SelfMediaView      → GET /admin/media/accounts      出参：items / total
```

⚠️ **文件库那一页要注意**：它现在是**前端切片分页**（一次性 import 全部再 `slice`），
改成真接口时要换成"把 page/pageSize 发给后端"（后端已是真分页）。

---

## 三、⚠️ 注意事项

### 3.1 那三个写操作**改不了库**（这是刻意的，别以为是 bug）

`SystemAdminsView` 里"设为管理员 / 保存 / 移除管理员"三个动作，
**只改内存、刷新即回**，提示里明确写着"尚未落库"。

**为什么**：它们是**提权入口**（改身份、配个人权限）——
全项目至今**没有任何写 `user_permissions` 的代码**，
这类动作要配独立权限点 + 不许改自己 + 不许动 owner + 服务端二次确认 + 审计留痕。
用户要求"等整个网站落地后统一处理安全"，所以现在**宁可不做**，
也不做一个"看起来成功了、其实没落库"的假动作。

**同样没接的写入**：资格申请的通过/拒绝、审计的写入（只有读）、
公告/动态/回测报告的**后台编辑**（详情页的写接口本轮没做）。

### 3.2 权限数硬编码在 core 的测试里

`admin` 角色的权限基线数量被写死在 core 的测试里
（当前 **23** 个，权限点总数 **126**）。

**给某个角色加权限后，core 的测试会红** —— 那不是"测试坏了"，
**是它本来就要你显式改一次那个数字**（守"权限字典没被悄悄改动"）。
同步更新 `core/tests/Feature/Rbac/RbacRegistryTest.php` 与 `RbacApiTest.php`。

### 3.3 图标与菜单是"单一数据源"

侧栏菜单来自 `src/router/admin-menu.ts` —— **改菜单只改那一个文件**，
路由是从它生成的。加页面时：
```ts
{
  key: 'admin-xxx',        // ⚠️ 必须与页面里的 defineOptions({ name: 'admin-xxx' }) 一致
  path: 'xxx',             // KeepAlive 的 include 按 name 匹配，对不上会丢状态
  title: '…',
  icon: '…',               // 图标名要在 NavIcon.vue 里有对应
  component: () => import('@/views/admin/XxxView.vue'),
}
```

### 3.4 死数据文件在哪（接线时逐个删）

```
src/views/admin/data/overviewData.ts      概览
src/views/admin/data/auditData.ts         审计
src/views/admin/data/fileLibraryData.ts   文件库
src/views/admin/data/selfMediaData.ts     自媒体
```
它们都在文件头写明了"这是页内死数据、没有关联后端接口"。
本轮之后**后端接口都有了**，可以接线并删掉这些文件。

### 3.5 `mock/` 目录已是"兼容层"

```
mock/roles.ts        空数据，转发 @/api/roles
mock/permissions.ts  空数据，转发 @/api/rbac
mock/users.ts        ⚠️ **仍是完整的本地假数据，且已无人 import** → 可直接删
```

---

## 四、待办

```
① 把上面四个页面的数据源从 data/*.ts 换成接口（后端的都就绪了）
   注意文件库要改真分页
② 公告页：现在转发 AnnouncementManager（走 /admin/announcements ✓ 已经是真的）
③ 自媒体：AccountEditView 的**提交**要接 POST/PATCH /admin/media/accounts ——
   ⚠️ 凭据字段（app_secret / encoding_aes_key）是**明文入参**，服务端会加密存；
   详情接口**不回显明文**，所以编辑页那两格应当留空 = "不修改"，
   只有填了新值才会覆盖。清空要传**空串**（传 null 会被 422 拒）。
④ 回测报告的后台管理页（**后端写接口还没做**，先等 core）
⑤ 等 core 把高危动作做了，再给 SystemAdminsView 接上真正的写操作
```

---

## 五、常用命令

```bash
npm run dev            # 起开发服务（:3100）
npm run type-check     # 类型检查（**改完必跑**）
npm run build          # 构建
```

**type-check 不是形式主义**：本轮它帮我们抓到过 32 个错 ——
其中一类是"字段名用 snake_case 喂给期望驼峰名的模板"，
**页面上表现为整片空白**，只看代码看不出来。
