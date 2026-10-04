# 模块 14 · 产品与回测（Product）

> 文档版本：`0.2.0` · 最后更新：`2026-10-04`

> **补齐说明**：本文档原为占位骨架。现在的内容是**从已落地的表结构与模型反推**的
> （`2026_10_04_110000_create_forum_and_product_tables.php` + `App\Modules\Product\Models\Product`）。
> 与 `11-forum.md` 同一批补齐。后续新增决策请**先改本文件**。

## 状态

**表、模型、演示数据已就绪；接口与服务未做。**

| 端 | 情况 |
|---|---|
| `core/`（后端） | `products` 表已建；模型 `Product` 已写；`DemoDataSeeder` 灌入 **40 个产品**（其中 10 个与官网 `useProduct.ts` 对齐）。**Service 与接口未做。** |
| `face/`（官网） | 未开始（`useProduct.ts` 目前是假数据） |
| `admin/`（后台） | 仍是 `ModulePlaceholder` 占位壳 |

需求编号：**R16**（产品展示模块）、**R17**（回测报告模块，数据来源待澄清 C-2，**本期不做**）。
见 [../requirements.md](../requirements.md)。

## 职责

**做什么：**

- **产品展示**：官网 `/products` 列表 + `/products/{slug}` 详情
- 字段：名称、版本号、一句话简介、产品阶段、标签、详细介绍（Markdown）、主题色相
- **后台增删改**：产品是**官方维护的展示内容**，后台必须能维护（这是本模块与博客/论坛最大的区别）

**不负责（边界）：**

- **回测报告**（R17）→ 数据来源还没定（需求里的 C-2 问题），**本期不做**
- **授权 / 激活码**（R20）→ 模块 03 License
- **文件存储**（产品截图 / 安装包）→ 见模块 10 的「附件与媒体」

## 关键架构决策

1. **没有作者字段。** 产品是官方维护的展示内容，不是会员 UGC ——
   所以它没有 `user_id`，后台也不需要"仅作者可改"这类判断。
2. **没有软删语义。** 表里没有 `deleted_at`。产品下架就直接删，或者改 `status`。
   ⚠️ **但这里有个必须澄清的点**：`status` 是**产品阶段**
   （`stable` 稳定版 / `beta` 测试版 / `planned` 规划中），**不是发布状态**。
   也就是说 —— **当前表结构里没有"这个产品要不要对外显示"的开关**。
   如果后台需要"先建好草稿、准备好了再上架"，得**新增一个字段**（比如 `is_visible`），
   而不是拿 `status` 顶替：那样会把"产品成熟度"和"是否展示"两件事搅在一起。
   → **待确认，记在待办里。**
3. **`hue` 是详情页动效基色**（0-360），前端拿它算渐变色。
4. **正文与博客同规矩**：`body_md` 是唯一真实来源，`body_html` 是服务端渲染的缓存。
5. **中文映射在前端**：库里存 `stable` / `beta` / `planned`，中文文案由前端负责 ——
   后端不该管界面文案（否则改个字都要发后端）。

## 对外接口

> 响应体格式统一由**模块 00 Support** 定义。状态图例：✅ / 🟡 / ⛔

### 公开读（`/api/v1/public/products`）—— 无需登录

| 方法 | 路径 | 说明 | 状态 |
|---|---|---|---|
| GET | `/products` | 产品列表（按 `sort`，同序则按名称） | ⛔ 待做 |
| GET | `/products/{slug}` | 产品详情（带 `body_html`，列表不带） | ⛔ 待做 |

### 后台（`/api/v1/admin/products`）—— `auth:admin`

产品是官方内容，所以后台是**完整的 CRUD**（不是只读 + 下架）：

| 方法 | 路径 | 权限 | 说明 | 状态 |
|---|---|---|---|---|
| GET | `/products` | `product.read` | 列表 | ⛔ 待做 |
| POST | `/products` | `product.create` | 新增 | ⛔ 待做 |
| PUT | `/products/{id}` | `product.edit` | 修改 | ⛔ 待做 |
| DELETE | `/products/{id}` | `product.delete` | 删除（**物理删**，无软删语义） | ⛔ 待做 |

> ✅ **权限点已核对**（`docs/permissions.md` 第 150-155 行）：`product.read` / `create` / `edit` /
> `version` / `pricing` / `delete` 六个都已登记。
> 注意**基线里只有 owner 有**（`product.read` 连 admin 都没有）——
> 这是设计意图：产品是官方内容，不开放给普通管理员维护。
> 另外键名是 `product.edit` 而**不是** `product.update`，别写错。

## 数据表

### `products`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint PK | 自增主键。对外用 `slug` |
| `slug` | string(64) **unique** | 对外标识，如 `master-ea` |
| `name` | string(64) | 产品名，如「主控 EA」 |
| `version` | string(32) | 版本号。详情页顶部动效展示的就是它 |
| `tagline` | string(255) | 一句话简介（列表页一行） |
| `status` | string(16) | **产品阶段**：`stable` / `beta` / `planned`（⚠️ 不是发布状态） |
| `tags` | json null | 标签数组 |
| `body_md` | longtext | 详细介绍的 **Markdown 源** |
| `body_html` | longtext null | 渲染好的 HTML（服务端渲染缓存） |
| `hue` | smallint 默认 200 | 主题色相（0-360），详情页动效基色 |
| `sort` | smallint 默认 0 | 显示顺序 |
| `created_at` / `updated_at` | | |

> **没有** `user_id` / `deleted_at` —— 见上面决策 1、2。

## 待办

- [ ] **确认"产品是否需要对外可见开关"**：当前表没有这个字段，
      若后台要"草稿 → 上架"的流程，需新增（**不要用 `status` 顶替**）
- [ ] 核对 `product.*` 权限点是否已登记；没有就先在 `PermissionRegistry` 加
- [ ] 补 `ProductService`：列表 / 详情（公开）+ 增删改（后台）
- [ ] `face/` 的产品页接上接口（现在 `useProduct.ts` 是假数据）
- [ ] 测试
