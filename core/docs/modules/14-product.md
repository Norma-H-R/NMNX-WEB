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

## 产品试用资格（延伸，2026-10-04）

> **不做成侧栏菜单**（用户明确要求）：它是"某个产品"的属性，
> 作为「产品」页里每个产品的一个入口（抽屉）。放进侧栏的话，进去还得再选一次产品，反而绕。

### 数据表 `product_grants`

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | bigint PK | |
| `product_id` | bigint FK→products | 授权的产品 |
| `user_id` | bigint FK→users | 被授权的会员 |
| `status` | string(16) | `active` / `revoked` —— **"已过期"不写这里** |
| `source` | string(16) | `admin`（后台发）/ `self`（用户在官网自己领） |
| `granted_at` | timestamp | 最近一次发放/领取时间。重复领取是续期，覆盖这里 |
| `expires_at` | timestamp null | 到期时间。**null = 永久有效** |
| `revoked_at` | timestamp null | 被撤销的时间（审计用；结论看 `status`） |
| `note` | string(255) | 备注 |

索引：**唯一 `(product_id, user_id)`** —— 见下面第 1 条；另有按产品、按用户查询的索引。

### 五条必须守住的规则

1. **一个用户对一个产品只有一条记录。** 重复发放/领取是**续期**，不是新增。
   否则"他还有几天到期"就没有唯一答案。
2. **`expires_at = null` 表示永久有效**，不是"忘了填"。判断有效性时 `null` 必须当"永不过期" ——
   写反了就变成"永不可用"，而界面上看不出任何异常（记录在、状态也是 active）。
3. **"已过期"不写进 `status`。** 那是 `expires_at` 算出来的结论。
   存进去就等于造了一个必须靠定时任务刷新的状态字段（不刷就永远显示 active）。
4. **自助领取幂等，且不续期。** 已有有效资格就原样返回（带 `already: true`）。
   若重复领取时"顺便续期"，用户每次点按钮都能把有效期往后推 —— 等于无限试用。
5. **撤销不是删除。** 记录保留（审计要回答"他曾经有过吗"），
   撤销后用户**仍可再次领取**。要"禁止某人再领"那是另一个功能（黑名单），别拿撤销当封禁。

### 接口

| 方法 | 路径 | 鉴权 | 说明 |
|---|---|---|---|
| GET | `/api/v1/admin/products/{product}/grants` | `permission:product.read` | 某产品的资格列表（可 `?effective=1` 只看有效） |
| POST | `/api/v1/admin/products/{product}/grants` | `permission:product.edit` | 发放 / 续期（`days` 留空或 null = 永久） |
| POST | `/api/v1/admin/product-grants/{grant}/revoke` | `permission:product.edit` | 撤销 |
| GET | `/api/v1/member/product-grants` | `auth:member` | 我的资格 |
| POST | `/api/v1/member/product-grants` | `auth:member` | 自助领取 `{ product_id }` |

**权限说明**：`product.*` 里没有专门的"发放资格"权限点，语义上它属于"维护这个产品的用户权益"，
所以沿用 `product.read` / `product.edit`。将来若要拆成独立权限
（比如"只有运营能发资格、编辑产品的人不行"），按规矩**只在 `PermissionRegistry` 登记新 key**，
再改路由那两行中间件即可。

⚠️ **会员侧刻意不挂 `permission:`** —— 那些 key 描述的是**后台管理动作**，
而"领一个产品试用"是任何登录会员都有的普通能力，`auth:member` 保证身份就够了。
给普通用户挂 `product.*` 反而是错的。

### `planned` 的产品不能领

还没做出来的东西没有"试用"可言。让它可领只会产出一堆指向空产品的资格记录。
（判断在 `ProductGrantService::claim()` 的开头。）

### 归属判断（回应 `docs/security.md` 的 P1-1）

> P1-1 警告的是：**新增带 `{模型}` 的写接口，忘了写归属判断就是 IDOR，
> 而光看路由文件看不出来。**

本节新增的接口逐个核对过：

| 接口 | 归属判断 |
|---|---|
| 后台列表 / 发放 / 撤销 | 由 `permission:product.*` 保证（后台本就该能操作任何产品） |
| 会员「我的资格」 | **查询条件是 `user_id = 当前登录用户`**，不接受任何外部传入的用户参数 |
| 会员「自助领取」 | 只写入 `user_id = 当前登录用户`；外部只能传 `product_id`（领哪个产品），**不涉及他人数据** |

**没有 IDOR 面** —— 会员侧两个接口都不接受"用户"这个入参，也就无从越权访问他人记录。

### 待办

- [ ] 发放时只能填用户 ID，**没有"搜索用户"的选择器**（需要用户搜索接口）
- [ ] 官网（`face/`）侧的「领取」入口未接（后端接口已就绪）
- [ ] **限流未挂**：`docs/security.md` 的 P1-2 指出"写接口几乎都没挂限流"，
      这两个会员写接口同样没有（等统一处理）

---

## 待办

- [ ] **确认"产品是否需要对外可见开关"**：当前表没有这个字段，
      若后台要"草稿 → 上架"的流程，需新增（**不要用 `status` 顶替**）
- [ ] 核对 `product.*` 权限点是否已登记；没有就先在 `PermissionRegistry` 加
- [ ] 补 `ProductService`：列表 / 详情（公开）+ 增删改（后台）
- [ ] `face/` 的产品页接上接口（现在 `useProduct.ts` 是假数据）
- [ ] 测试
