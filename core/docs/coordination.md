# 多工具链协作纪律（Coordination）

> 文档版本：`1.0.0` · 最后更新：`2026-10-04`
> **任何一条工具链（AI 或人）开工前先读本文件，收工后必须更新第 4 节的进度表。**

## 0. 先回答一个真实问题：多条链能不能协作？

**不能实时协作，但能"异步协作"—— 而且已经成功过一次。**

| | 结论 |
|---|---|
| 共享上下文 / 记忆 | ❌ **不能**。每个对话窗口是独立的 AI，互相不知道对方存在 |
| 互相发消息 | ❌ **不能** |
| 知道对方此刻在改哪个文件 | ❌ **不能** |
| **同时改同一个文件** | ❌ **绝对不能** —— 双向静默覆盖，**未提交的东西直接永久丢失** |
| **通过共享文件协作** | ✅ **能，而且已经发生过**（见第 1 节） |

**所以：不需要重新准备工具，需要一条纪律。**

---

## 1. 协作靠这四个信道（都是今天真实发生过的）

| 信道 | 真实案例 |
|---|---|
| **代码注释** | B 链往 A 链的控制器里补了 `show()`，注释写明"这条路由是**补上去的**，因为拿不到 `body_md` 编辑器会**清空正文**" —— A 链读到才知道自己漏了什么 |
| **接口契约对齐** | B 链的 `admin/src/api/posts.ts` **逐字对齐** A 链的控制器（字段名 / `PATCH` / `{items,total,page,per_page}`），并写明"为什么不能用 update 改 status —— 会**绕过** `article.publish` 权限" |
| **文档** | B 链往 `CHANGELOG.md` 追加 `0.23.0`/`0.24.0`，填了 `11-forum.md`/`14-product.md` —— A 链靠这些知道它做了什么 |
| **git 历史** | 唯一"不可争辩"的进度账本（但**只有提交了才算**） |

**要点：协作 = 把意图写进共享文件，而不是指望 AI 之间对话。**

---

## 2. 四条硬规则

### 规则 1：划地盘，绝不重叠

按**目录/模块**分工，一个时间一个区域只有一条链在写。共享文件**只由主链改**：

```
共享文件（最容易撞，只由主链动）：
  core/routes/api.php          ← 所有链都要往里注册路由 ⚠️ 最高风险
  admin/src/main.ts
  admin/src/components.d.ts
  core/docs/CHANGELOG.md       ← 要追加，但追加也会冲突
  core/docs/README.md
```

### 规则 2：动完就提交 —— 未提交 = 对别的链不存在

**未提交的改动对别的链是"看不见"的**，被覆盖就是**永久丢失**。
2026-10-04 发生过两次双向覆盖，**全靠运气才没丢东西**。

提交前**必须**：
```bash
git status --short          # 先看清单！不许直接 git add -A
```
⚠️ `git add -A` 曾经把 `node_modules`（几万个文件）和验证用截图一起提交上去。
**提交前把不该进的挑出去**（加到 `.gitignore` 或显式列路径）。

### 规则 3：开工前读本文件，收工后更新第 4 节

### 规则 4：**改任何已存在的文件之前，先读它**

> 这条是拿血换来的：2026-10-04 同一天里，主链因为**没读就动手**，
> 犯过三次同类错误 —— 覆盖了别人的控制器、`git add -A` 把依赖推上仓库、
> 给一个**别人已经补过**的方法加出重复定义（导致整个后端 Fatal error 起不来）。
> **读一遍的成本是几秒，覆盖的代价是不可逆。**

---

## 3. 验证截图不要进仓库

`face/cr*.png` 那类**截图是验证过程的临时产物**，用完即弃。
应当加进 `.gitignore`：

```
# 验证用截图（工具链自查时生成，不入库）
face/cr*.png
*.local.png
```

---

## 4. 进度表（**每条链收工后必须更新这里**）

> 格式：`链 | 负责范围 | 做了什么 | 状态 | 最后更新时间`
> 最新在最上面。**只写事实，不写"大概做完了"。**

### 2026-10-04 · 主链（A）

| 项 | 内容 |
|---|---|
| **负责范围** | `core/`（后端）+ 文档；前端由 B 链负责后被交接 |
| **做了什么** | ① 权限鉴权通道（`permission:` 中间件 + `admins.user_id` 挂回总表 + 提权回归测试）<br>② 数据库迁 MySQL + 列备注 109/109 + 字段字典<br>③ 博客/论坛/产品的表与演示数据（45 帖 / 40 产品 / 68 博客 / 112 条帖内评论）<br>④ **文章模块（02 Content）后端**：`posts` 表 + 模型 + 后台增删改（5 条路由，按 `article.read/create/edit/publish/delete` 分档）+ 公开读 2 条 + `PostSeeder` 12 篇<br>⑤ `Support\Markdown`（全项目唯一渲染入口）<br>⑥ 文档：`security.md` / `integration-map.md` / `permissions*.md` / 本文 |

### 2026-10-04 · B 链（已停）

| 项 | 内容 |
|---|---|
| **负责范围** | 论坛 + 产品（后端 + 后台页 + 官网页面） |
| **做了什么** | ① 论坛：`Forum/Http/` + `Services/`（公开读 / 会员写 / 后台管理含 `show`+`pin`）<br>② 产品：`Product/Http/` + `Services/` + `admin/src/api/products.ts` + `ProductView.vue`<br>③ 博客后台管理（`AdminBlogController` + `BlogView.vue` + `permission:blog.read/blog.publish`）<br>④ 文章：给主链的 `AdminPostController` **补了 `show()`**、写了 `admin/src/api/posts.ts` + `PostManager.vue` + 改 `ArticleView.vue`<br>⑤ 官网：改 `SiteHeader`/`CommentThread`/`blog/[slug]`/`forum/[slug]`/`use*` 等，新增 `StickyTitle`<br>⑥ 文档：`11-forum.md`/`14-product.md` 补全、`CHANGELOG` 追加 `0.23.0`/`0.24.0` |

### 待处理（**接手的人先看这里**）

> 更新于 2026-10-04 · 主链

```
✅ 已解决：41 个文件已提交（77dc846）；face/cr*.png 已加 .gitignore 并删除；
           工作区 git status = 0

🔴 **最重要的一条发现**：官网的数据层**大部分还是假数据** ❌
   后台侧 B 链确实接了真数据（BlogView / PermissionManager / RolePermissionPanel），
   但 **face 的 composable 仍在本地造数**：
     face/app/composables/useProduct.ts  ← 文件第 2 行自己写着「（当前是假数据）」
     face/app/composables/useForum.ts    ← 待核
     face/app/composables/useBlog.ts     ← 待核
   用户要的"页面不再是死数据"，**官网这一侧当时并未实现**。
   → **参照实现已就绪：`face/app/composables/usePosts.ts`**（零假数据，全走 API）
      + `pages/articles/index.vue`、`pages/articles/[slug].vue`（用 `useAsyncData`）
     改法：删掉 `seeded()` 造数 → `apiRequest` 打 `/api/v1/public/*`；
     页面里的 `ref(fetchX())`（同步）要改成 `await useAsyncData(...)`。

🟠 文章（02）：后端 ✅ 6 条路由（article.* 分档）；官网 ✅ 已接真数据（主链，实测 view_count 真实 +1）；
            后台 ArticleView / PostManager 由 B 链写到一半且**未验证**
🟠 security.md 的 P0-2（CommentNode.vue 的 v-html → 存储型 XSS）仍未修
🔴 security.md 的 P0-1（6 条 RBAC 写接口漏挂 permission:system.role）仍在
⛔ 测试：文章/论坛/产品/博客的接口**一条测试都没有**（铁律 4 第 5 步被跳过）
⛔ media（15）四张表未建（设计已定，见 modules/15-media.md）
⛔ moments / announcements（02 剩余两块）未建
```


---

## 5. 一条链内部的并行（这条是可行的）

主链**自己**可以并行跑子任务（同一窗口内的子代理），这个是**共享上下文**的，不受上面限制：

- 适合：大范围只读扫描（"扫一遍两个前端看有哪些页面没接库"）、安全审查、代码结构梳理；
- 不适合：写代码（会与主链的编辑互相干扰）。

**跨窗口没有这个能力** —— 这也是为什么跨窗口只能靠第 1 节的四个信道。
