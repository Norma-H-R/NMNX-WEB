# 模块 15 · 自媒体（Media）

> 文档版本：`0.2.0` · 最后更新：`2026-10-04`

## 状态

**文档已补全；代码未开始**（目录 `app/Modules/Media/` 目前只有 `.gitkeep`）。

| 步骤 | 状态 |
|---|---|
| ① 模块代码 | ⛔ |
| ② 落库 | ⛔ 表结构见下（已定） |
| ③ API | ⛔ 清单见下（已定） |
| ④ 对接后台 | ⛔ |
| ⑤ 测试与文档 | 🔶 本文档 ✅，其余 ⛔ |

## 职责

**把站内内容/账号，与"站外的宣传阵地"打通。**

按用户明确的定位（2026-10-04）：

- **第一阶段目标：微信公众号**（服务号 / 订阅号）+ **小程序**；
- **后续扩展**：Telegram 等其它平台；
- 它是**一块很大的宣传模块**，将来还要**与用户表打通**（公众号关注者 ↔ 站内会员）。

所以这一模块的**前期基础**（本文）要把三件事定死：**平台怎么扩展、外部用户怎么挂到用户表、凭据怎么存**。

## 不负责（边界）

- **不负责网站自身的内容**（博客 10 / 论坛 11 / 文章 02）—— 那是**站内**；
  本模块管的是**站外**（公众号、小程序、Telegram）
- **不负责字段加密算法本身** → 模块 06 Crypto（本模块**只用**它加密 AppSecret）
- **不负责"插件"框架** → 模块 16 Plugin（本模块是 Plugin 的一个**使用者场景**）
- **不负责会员权限** → 模块 08 Rbac。本模块**不产生任何权限点给关注者**（见决策 3）

## 依赖

`Support` `Crypto`（凭据加密）`Plugin`（后续插件化）`Rbac`（后台操作鉴权）

## 需求编号

R22 R23（见 [../requirements.md](../requirements.md)）

---

## 关键架构决策（**这九条就是"前期基础"**）

### 1. 平台是"驱动式"的，加平台**不改表结构**

每个平台实现同一个 `MediaDriver` 接口（`verifySignature()` / `parseCallback()` / `send()` / `fetchUser()`），
库里的 `platform` 字段存**短键**（`wechat_oa` / `wechat_mini` / `telegram` / …）。

> 这是从博客/论坛那次的**通用 `comments` / `reactions` 表**学来的同一招：
> 当时论坛接入 `target_type='forum_post'` **一行结构都没改**。
> 这里同理 —— **加 Telegram 只需要加一个 driver，不动任何表**。

### 2. **一个平台可以有多个账号**，不是单例配置

服务号 + 订阅号 + 小程序可能**同时**存在，各自有 appid/secret。
所以是 `media_accounts` **表**，不是 `.env` 里一组常量。

### 3. ⚠️ **关注者不是会员，也永远不因为"关注了"就获得任何权限**

这条是**安全红线**，与 `permissions-model.md` 第 1.1 节一致：

- 权限的**唯一主体永远是 `users` 总表**；
- 公众号关注者只是"站外的人"（一个 `open_id`），**默认与 `users` 无任何关系**；
- 关注、取关、发消息**都不触发任何授权**。

### 4. 外部用户挂到用户表：**`user_id` 可空 + 三种绑定方式**

这是"以后关联用户表"的落地形式：

```
media_followers.user_id  → 可空外键 → users.id
```

- **未绑定**：`user_id` 为 null（绝大多数关注者）；
- **已绑定**：说明"这个关注者就是站内某个会员"。

绑定入口（按可靠度从高到低）：

| 方式 | 说明 |
|---|---|
| **unionid** | 同一微信开放平台下的多应用可识别同一人 —— **最可靠**，有就自动绑 |
| **扫码绑定** | 站内已登录 → 生成带一次性 ticket 的二维码 → 用户扫码关注 → 回调带 ticket → 绑定 |
| **手机号** | 关注者授权手机号后与 `users.phone` 匹配（需用户同意，且要处理重号） |

> ⚠️ 一个 `user_id` 可对应**多条** follower 记录（同一个人关注了服务号又关注订阅号），
> 所以**不设唯一约束**；唯一约束在 `(account_id, open_id)` 上。

### 5. 微信回调**必须幂等**（微信会重试同一条消息）

微信在收不到 5 秒内响应时会**重发**同一条。所以：

- `media_messages.platform_msg_id` **唯一**；重复投递直接返回成功、**不重复处理**；
- 回调处理**不放在请求里做重活**（拉素材、群发）：请求里只落库，耗时的事交给队列（配合模块 16 已就绪的 `jobs` 表）。

### 6. 凭据**必须加密存**（AppSecret / Token / EncodingAESKey）

明文存库等于"库一泄，公众号就被别人群发"。

- 走模块 06 Crypto 的字段加密；
- **列表接口永不回显** secret 字段（只回显"已配置/未配置" + 末尾 4 位）；
- 详见安全审查里那条"字段加密"的待办。

### 7. 消息**双向都记**（`direction`），一张表够

- `in`：关注者发来的、微信推来的事件（关注/取关/扫码/菜单点击）；
- `out`：我们发出去的（客服消息 / 模板消息 / 群发）。

不拆两张表：它们的字段重合度极高（账号、对象、内容、状态、时间），
拆开只会让"查某人的完整往来"变成 union。

### 8. 素材（永久素材）单独一张表

公众号的**永久素材**（图片 / 图文 / 视频）由微信分配 `media_id`，**有效期与"临时素材"不同**，
且用于群发时必须引用它 —— 与"消息"是两种生命周期，所以 `media_materials` 独立。

### 9. 本模块**不产生权限点给外部用户**；后台操作走既有 `media.*` 权限

`media.*`（9 个）已经存在于权限目录，**足够覆盖**后台的管理动作
（见 `docs/permissions.md`）。**不新增**"关注者能干什么"这类权限点 —— 见决策 3。

---

## 数据表（**已定，待实现**）

> 口径与既有模块一致：库内用后端命名（`*_count` / `body_md` / `is_*`），
> 出参 snake_case；列**全部带 `->comment()`**；`comment()` 必须写在 `constrained()` **之前**。

| 表 | 作用 | 关键字段 |
|---|---|---|
| `media_accounts` | 一个平台的**一个账号**（服务号/订阅号/小程序） | `platform`、`name`、`app_id`、`app_secret_enc`（加密）、`token`、`encoding_aes_key_enc`、`type`、`status`、`is_default` |
| `media_followers` | 站外的"人"（一个 openid 一行） | `account_id`、`platform`、`open_id`、`union_id`、**`user_id` 可空→users**、`nickname`、`avatar_url`、`subscribed`、`subscribed_at`、`unsubscribed_at`、`last_interact_at`、`tags`(JSON) |
| `media_messages` | **双向**消息与事件 | `account_id`、`follower_id`(可空)、`direction`(in/out)、`kind`(event/text/image/template/menu)、`platform_msg_id`(**唯一，幂等**)、`content`(JSON)、`status`、`error`、`sent_at` |
| `media_materials` | 永久素材 | `account_id`、`kind`(image/news/video)、`platform_media_id`、`title`、`url`、`expires_at` |

**唯一约束**：`media_followers` → `(account_id, open_id)`；`media_messages` → `platform_msg_id`；
`media_accounts` → `(platform, app_id)`。

**索引**：`media_followers(user_id)`（按会员查他的关注）、`media_messages(account_id, created_at)`。

## 对外接口（**已定，待实现**）

### 平台回调（公开，但**必须验签**）

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/api/v1/public/media/{platform}/callback` | 微信服务器**验证**（回显 `echostr`，校验签名） |
| POST | `/api/v1/public/media/{platform}/callback` | 事件与消息（验签 + **按 `platform_msg_id` 幂等** + 只落库，重活交队列） |

> ⚠️ 这两个接口是**免鉴权**的（外部平台调用），所以**验签是唯一防线** ——
> 验签失败必须直接拒绝，且**不能**因为"解析不了"就放过。

### 后台管理（`/api/v1/admin/media`，`auth:admin` + `permission:media.*`）

| 方法 | 路径 | 权限点 |
|---|---|---|
| GET | `/accounts` | `media.read` |
| POST/PATCH/DELETE | `/accounts[/{id}]` | `media.config` |
| GET | `/followers` | `media.read` |
| POST | `/messages/send` | `media.publish` |
| GET | `/messages` | `media.read` |
| GET | `/materials` | `media.read` |
| GET | `/stats` | `media.stats` |

### 会员侧（`/api/v1/member/media`）

| 方法 | 路径 | 说明 |
|---|---|---|
| GET | `/bindings` | 我绑定了哪些平台账号 |
| POST | `/bind-ticket` | 生成扫码绑定的一次性 ticket |
| DELETE | `/bindings/{id}` | 解绑（**只解绑，不删关注记录**） |

---

## 待办

- [ ] **先落表**：`media_accounts` / `media_followers` / `media_messages` / `media_materials`
- [ ] `MediaDriver` 接口 + `WechatOaDriver`（验签、解析、发送）
- [ ] 回调接口（幂等 + 验签），队列化重活
- [ ] 凭据加密（接 06 Crypto）+ 列表**不回显** secret
- [ ] 三种绑定方式（unionid 自动 / 扫码 ticket / 手机号）
- [ ] 后台四个页面的数据接口 + 按 `media.*` 挂 `permission:`
- [ ] 测试：**验签失败必须拒**、**重复投递只处理一次**、**未绑定关注者不获得任何权限**
- [ ] Telegram driver（第一个"证明扩展性"的验证 —— 应当**不动任何表**）

## 相关文档

- [`docs/database.md`](../database.md) —— 四张表落库后要在这里补字段说明
- [`docs/permissions.md`](../permissions.md) —— `media.*` 那 9 个权限点
- [`06-crypto.md`](06-crypto.md) —— 凭据加密
- [`16-plugin.md`](16-plugin.md) —— 插件化
