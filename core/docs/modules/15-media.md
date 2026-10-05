# 模块 15 · 自媒体（Media）

> 文档版本：`0.3.0` · 最后更新：`2026-10-05`

## 状态

**规格已定；四张表已建；业务代码未开始。**

| 步骤 | 状态 |
|---|---|
| ① 模块代码 | ⛔ 未开始（`app/Modules/Media/` 下目前只有**文件库**那三个类：`Upload` / `UploadService` / `MemberUploadController`，见下面的"术语澄清"） |
| ② 落库 | ✅ **四张表已建**（迁移 `2026_10_04_140000_create_media_tables.php`）：`media_accounts` / `media_followers` / `media_messages` / `media_materials` |
| ③ API | ⛔ 清单见下（已定） |
| ④ 对接后台 | 🔶 **前端已完成两个页面**（账号管理 / 新增账号），数据是**页内死数据**，等接口 |
| ⑤ 测试与文档 | 🔶 本文档 ✅（`0.3.0` 补了「账号接入」与「推送方向」两节），其余 ⛔ |

> ⚠️ 本文档 2026-10-04 那版写着"目录只有 `.gitkeep`"，**已经不准了** ——
> 四张表在那天就建好了，而且 `Media/` 目录里还住着文件库的三个类。已修正。

## ⚠️ 术语澄清：**文件库 ≠ 自媒体**（这两个概念被混过，写在这里防复发）

| 概念 | 是什么 | 代码归属 | 后台入口 |
|---|---|---|---|
| **文件库** | 全站**上传文件**的登记册（图床性质，先本地盘、后期对象存储） | `Media/Models/Upload.php`、`Media/Services/UploadService.php`、`Media/Http/Controllers/{Member,Admin}MediaController.php` | 侧栏「文件库」`admin-files` |
| **自媒体** | **站外平台**（公众号 / 小程序 → 后续 Telegram），把我们的内容**多方发布**出去 | **本文档**要落地的那些（`media_*` 四张表 + driver） | 侧栏「自媒体」`admin-media` |

两者**物理上同在 `app/Modules/Media/` 目录下**（当时取的名字就是这么来的），
但**业务上毫无关系**，别互相引用。目录名暂不改（一改要动几十处 `use` 与路由）。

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

## 账号接入：公众号 / 小程序（**照微信官方口径**）

> 这一节是 2026-10-05 用户明确要求补的：
> "后期这里要对接微信的公众号和小程序，所以在后台开发时需要对它进行实际连接，
> 填写很多参数，这些内容都要保留"。
> **内容取自微信官方文档**（`developers.weixin.qq.com`），不是凭印象写的。
> 后台的「新增账号」页就按这张表来。

### 1. 服务器配置（**5 项，一项都不能少**）

入口：微信公众平台 →「设置与开发 → 基本配置 → 服务器配置」。
（新版在「微信开发者平台 → 我的业务 → 公众号 → 消息与事件推送」。）

| 项 | 官方要求 | 我们怎么存 |
|---|---|---|
| **URL（服务器地址）** | 必须以 `http://` 或 `https://` 开头，**分别只支持 80 / 443 端口**。填我们的回调地址 `{APP_URL}/api/v1/public/media/{platform}/callback` | 不入库（由 `APP_URL` 算出来），页面上**只显示给他复制** |
| **Token（令牌）** | 开发者**任意填写**，用于生成签名 | `media_accounts.token`，**明文**（它是验签用的共享密钥，不是账号口令） |
| **EncodingAESKey** | 开发者**手动填写或随机生成**，**43 位**，字符集 `A-Z a-z 0-9` | `media_accounts.encoding_aes_key_enc`，**密文**（走 06 Crypto） |
| **消息加解密方式** | **三选一**：`明文模式`（默认，**不推荐**）/ `兼容模式`（明文密文共存，**不推荐**）/ `安全模式`（纯密文，**官方强烈推荐**） | ⚠️ **见下面的字段缺口** |
| **数据格式** | **仅支持 XML**（没有 JSON 选项） | 不入库（固定值） |

#### ⚠️ 现有表缺一个字段：`encrypt_mode`

`media_accounts` 目前**没有地方存"消息加解密方式"** —— 而它是官方的必填项，
而且**决定了回调要不要解密**：选安全模式就得用 `EncodingAESKey`（配 AppID）解密，
选明文模式则直接读明文。

所以**需要给 `media_accounts` 补一列**：

```
encrypt_mode  string(16)  默认 'safe'   comment('消息加解密方式：plain 明文 | compatible 兼容 | safe 安全（微信推荐）')
```

> 默认取 `safe` 而不是官方默认的 `plain`：我们**强烈建议走安全模式**，
> 默认值应该站在"更安全"那一边 —— 用户不填时不该悄悄降到明文。

### 2. 接入流程：微信会先发一个 **GET** 来验签

提交服务器配置后，微信会往 URL 发一次 GET，带四个参数：

| 参数 | 说明 |
|---|---|
| `signature` | 微信加密签名（由 `token` + `timestamp` + `nonce` 合成） |
| `timestamp` | 时间戳 |
| `nonce` | 随机数 |
| `echostr` | 随机字符串 |

**校验三步**（官方给出的就是这套，官方还附了 PHP 示例）：

1. 把 `token`、`timestamp`、`nonce` 三个值**按字典序排序**（`sort($arr, SORT_STRING)`）；
2. **拼接**成一个字符串；
3. 做 **sha1**，与 `signature` 比对。

一致 → **原样返回 `echostr`**（注意：是**原样返回这个字符串**，不是返回 JSON 包一层信封），
微信那边才会显示"配置成功"。不一致 → 接入失败。

> ⚠️ 两个容易踩的：
> 1. **`echostr` 只在接入那一次出现**，之后不再需要，别为它设计常驻逻辑。
> 2. 这个接口**免鉴权**（微信来调我们的），所以**验签是唯一防线** —— 验不过直接拒，
>    而且**不能**因为"解析不了"就放过（见本文档前面的决策 5）。
> 3. 返回 `echostr` 时**别套我们那套 `{code,message,data,meta}` 信封** ——
>    微信要的是裸字符串，套了就永远配置不成功。

### 3. ⚠️ 接管之后，公众号后台自带的菜单与自动回复**全部失效**

官方原文：

> **"启用后，用户发送的消息将转发至该地址，网站中设置的自动回复和自定义菜单将失效。"**

**这条直接决定了本模块必须自己做菜单管理** —— 一旦接管，运营就不能再去公众号后台点菜单了，
菜单只能由**我们通过接口下发**。所以后台的「新增账号」页里有自定义菜单编辑区块，
不是可选项，是必需品。

**自定义菜单的官方限制**：最多 **3 个一级菜单**，每个一级最多 **5 个二级菜单**。

### 4. 接入运维清单（这几条不做，接口就是调不通）

| # | 事项 | 不做的后果 |
|---|---|---|
| 1 | **配 IP 白名单**：调微信接口的服务器出口 IP 要加到公众平台白名单 | 报 **`errcode 40164`**（invalid ip），取 `access_token` 就失败 |
| 2 | **`access_token` 必须集中缓存** | 它**全局唯一、有效期 7200 秒**，且**新取一次会让旧的失效**。多进程各取各的会互相顶掉，表现为"接口偶发 401" |
| 3 | **`AppSecret` 只显示一次** | 在公众平台点"查看"后离开页面就再也看不到，必须当场存好（我们加密存） |
| 4 | **订阅号 vs 服务号权限不同** | 自定义菜单**服务号默认开通**，**订阅号需认证**才有。同一个功能在两种号上可能一个能用一个 403 |
| 5 | **服务器必须公网可达且已备案** | 微信要求 URL 可公网访问；多数场景还要 HTTPS + 备案域名 |

> ⚠️ **`access_token` 的缓存不能依赖队列**：`docs/database.md` 明确记载
> "队列表就位但**没跑 worker**"。取 token 必须是**同步缓存写入**（写 `cache` 表，已就绪），
> 交给队列会出现"任务堆着没人跑、token 一直取不到"。

### 5. 小程序侧（与公众号不同）

| 差异点 | 说明 |
|---|---|
| 凭据 | 同样是 **AppID + AppSecret**，在**小程序后台 → 开发设置**里取 |
| **服务器域名** | 小程序前端要请求我们的接口，必须把域名加到 **request 合法域名**（否则小程序端直接拦截） |
| **IP 白名单** | 与服务端调小程序接口时同样要配 |
| 第三方平台授权 | 若要代多个小程序开发，走**开放平台第三方平台**模式（授权关系在微信开发者平台管理），而不是逐个填 AppSecret |
| **没有自定义菜单** | 小程序没有"自定义菜单"这个概念 —— 后台那个菜单编辑区块**只对公众号显示**（代码里按 `type` 判断，别做成两种都显示） |

### 6. 「新增账号」表单字段一览（后台照这个做）

| 区块 | 字段 | 明文/密文 | 说明 |
|---|---|---|---|
| 基本信息 | `platform` | 明文 | 下拉：公众号 `wechat_oa` / 小程序 `wechat_mini` |
| | `type` | 明文 | 下拉：服务号 `service` / 订阅号 `subscription` / 小程序 `mini` |
| | `name` / `remark` | 明文 | 显示名与备注，给人看的 |
| 服务器配置 | URL | — | **只读展示** + 一键复制（由 `APP_URL` 算） |
| | `token` | 明文 | 提供**随机生成**按钮；长度 3~32，字母数字下划线 |
| | `encoding_aes_key` | **密文** | 提供**随机生成**按钮；**43 位**，`A-Z a-z 0-9` |
| | `encrypt_mode` | 明文 | 三选一，**默认安全模式** |
| | 数据格式 | — | 固定 XML，只读 |
| 开发者凭据 | `app_id` | 明文 | 与 `platform` 组合唯一 |
| | `app_secret` | **密文** | 输入框用 password；**列表与详情永不回显**，只显示"已配置" + **末 4 位** |
| 开关 | `is_default` / `status` | 明文 | 同平台多账号时的默认号 / 启停 |
| 自定义菜单 | 三层结构 | 明文 | **仅公众号**；最多 3 个一级、每个一级最多 5 个二级 |

---

## 推送方向（**两层，别混为一谈**）

> 用户原话：
> "我们在后端显示只有我们官方写的文章会有推送方向这里面会有选择，
> 比如选择公众号、小程序或者是网站本站。默认是带网站本站的，公众号与小程序是可选项"
> "首页用户自己写的博客会推送到这个后台。他想发公众号或者小程序的话，
> 会把这东西推送到后台，后台管理员审核没问题了……才可以让他推送"

**"推送方向"这个词在这两段话里指的不是同一件事**，必须分成两层实现：

| 层 | 谁在用 | 本质 | 落点 |
|---|---|---|---|
| **第 1 层 · 分发目标** | **官方**文章 / 公告 | "这篇要发到哪几个地方" —— 一个**多选** | 多态关联表（**同 `categorizables`**） |
| **第 2 层 · 审核队列** | **会员**博客 | "会员申请推送 → 管理员审" —— 一条**待审记录** | 状态机表（**同 `product_grants`**） |

范围：**文章（含公告）+ 博客**。论坛帖与产品**不在本次范围**（用户明确没勾）。

### 第 1 层 · 分发目标（官方内容）

**交互**：官方文章编辑页多一个「推送方向」多选：

- **本站 —— 默认勾上，且不可取消**（内容总得先在自己站点上存在）
- **公众号 —— 可选**；同平台有多个账号时要能**选到具体哪一个**
- **小程序 —— 可选**

⚠️ **与全局分类标签是两件事**（别合并）：
分类标签管"站内怎么归类"（筛选、导航、官网展示），推送方向管"往站外发不发"。
一个内容可以"分类 = 使用指南，推送方向 = 只在本站"，两者正交。

**表结构**（复用 `categorizables` 那套已验证的多态形态）：

```
content_dispatch_targets
  id
  content_type    string(128)   -- 内容模型全类名（同 categorizables 的写法）
  content_id      unsignedBigInteger
  target_key      string(64)    -- 'site' | 'wechat_oa' | 'wechat_mini' | 将来的 'telegram'
  account_id      unsignedBigInteger null  -- 指向 media_accounts；target_key='site' 时为 null
  status          string(16)    -- 'pending' 待发 | 'sent' 已发 | 'failed' 失败（本站恒为 sent）
  error           string(255)
  dispatched_at   timestamp null
  索引：(content_type, content_id)
        (target_key, status)   -- 后台"哪些还没发出去"靠它
  唯一：(content_type, content_id, target_key, account_id)
```

**为什么不像 `categorizables` 那样用两张纯关联表**：这里多了一个**投递状态**
（待发/已发/失败），它是有状态的一行记录，不是纯粹的"挂上去了"。所以字段更多，
但**多态定位方式与 `categorizables` 完全一致**（`*_type` 存全类名、`*_id` 存主键）。

**权限**：**不新增权限点** ——
写方向走既有的 `article.edit` / `article.create`（改内容时顺手改方向），
真正"发出去"走 `media.publish`。

**⚠️ 一个必须写明的约束**：`status` 只能在**投递服务**里改。
页面上的勾选改的是"**要不要发**"，不是"发成功了没" —— 两者混在一起会出现
"用户以为已经发出去了，其实还在队列里"。

### 第 2 层 · 审核队列（会员博客）

**流程**（用户原话的落地）：

```
会员写完博客
  → 点「申请推送到公众号 / 小程序」
  → 落一条待审记录（status = pending）
  → 后台出现提醒（与资格申请那个红点同一套做法：计数不随筛选变化）
  → 管理员审核：通过 / 拒绝（拒绝要填理由）
  → 通过后：才允许推送（此时才真的产生第 1 层的分发目标）
  → 结果通知作者（用户问的那句"会有提示吗" —— 答案：要提示）
```

**"提示"要落在三处**（只说"会通知"是不够的，要写清在哪儿看到）：

1. **提交后立刻**：作者在自己的博客列表上看到"审核中"标记；
2. **审核完成后**：进作者的通知中心（"你的博客《X》已通过推送审核" / "被驳回：理由"）；
3. **后台**：待审数量进概览页与侧栏的红点。

**表结构**（复用 `product_grants` 那套已验证的状态机形态）：

```
blog_dispatch_requests
  id
  blog_id         foreignId -> blogs
  user_id         foreignId -> users          -- 申请人（= 作者）
  account_id      foreignId -> media_accounts -- 申请推到哪个号
  status          string(16)   -- 'pending' | 'approved' | 'rejected' | 'revoked'
  source          string(16)   -- 'self' 会员申请（与 product_grants.source 同一套取值）
  reason          string(255)  -- 驳回理由（status = rejected 时必填）
  reviewed_by     foreignId null -> admins
  reviewed_at     timestamp null
  created_at / updated_at
  唯一：(blog_id, account_id)   -- 同一篇对同一个号只有一条申请（重复点 = 幂等）
  索引：(status, created_at)    -- 后台待审列表
```

**为什么照 `product_grants` 而不是新发明**：那套已经跑通过完整闭环 ——
`status` + `source`(admin/self) + 时间戳 + `note`，`grant()` 用 `updateOrCreate` 做**续期**、
`claim()` 做**幂等**自助领取，注册/审核/撤销都有现成语义。照抄能少踩很多坑。

**两条硬约束**：

1. **已发布的博客不因此变成"官方内容"** —— 审核通过只是"允许推送"，
   博客仍然是会员 UGC，仍受 `10-blog.md` 那三条不变量约束（`body_md` 唯一真实来源 /
   `*_count` 同事务 / 对外只出 `published`）。
2. **审核通过 ≠ 已经发出**。中间还隔着一次真正的投递（第 1 层那张表的 `status`）。
   界面上这两件事要**分开显示**，否则作者会以为"通过了"就是"发出去了"。

**权限**：审核动作走既有的 **`media.publish`**（本身就是"往站外发"的权限）。
**不新增权限点** —— 与决策 9 一致（后台操作走既有 `media.*`）。

### 与既有文档的关系

- 与决策 1（driver 化）**相容**：`target_key` 就是平台短键，加 Telegram 只是多一个 driver + 多一个短键，**表结构不动**。
- 与决策 3（**关注者不是会员、不授予任何权限**）**不冲突**：推送方向是**我们往外出**，与"谁关注了我们"无关。
- 与决策 6（凭据加密）**一致**：第 1 层引用的是 `account_id`，拿凭据仍要过 `Crypto`。

---

## 待办

### 已完成的

- [x] **落表**：`media_accounts` / `media_followers` / `media_messages` / `media_materials`
      （迁移 `2026_10_04_140000`，含列备注与唯一约束）
- [x] 后台**前端两个页面**：账号管理（`admin-media`）+ 新增/编辑账号（`admin-media-new`，
      含服务器配置 5 项与自定义菜单三层编辑）—— 数据仍是**页内死数据**，等接口

### 后端（归另一条工具链）

- [ ] **补一列**：`media_accounts.encrypt_mode`（`plain` / `compatible` / `safe`，默认 `safe`）
      —— 官方必填项，现表没有，见「账号接入」第 1 节
- [ ] `MediaDriver` 接口 + `WechatOaDriver`（验签、解析、发送）
- [ ] `WechatMiniDriver`（小程序：登录 `code2session`，**没有自定义菜单**）
- [ ] **回调接口**：`GET /public/media/{platform}/callback` **原样返回 `echostr`**
      （⚠️ **不套统一信封**），`POST` 验签 + 按 `platform_msg_id` 幂等 + 只落库、重活交队列
- [ ] 凭据加密（接 06 Crypto）+ 列表**不回显** secret（只给"已配置"+ 末 4 位）
- [ ] **`access_token` 集中缓存**（同步写 `cache` 表，**不依赖队列** —— 没跑 worker）
- [ ] **自定义菜单下发**接口（增删查；≤3 个一级、每级 ≤5 个二级）—— 接管后后台菜单已失效，这是必需品
- [ ] 三种绑定方式（unionid 自动 / 扫码 ticket / 手机号）
- [ ] 后台账号接口 + 按 `media.*` 挂 `permission:`（`media.read` / `media.config`）
- [ ] **推送方向 · 第 1 层**：`content_dispatch_targets` 表 + 官方文章编辑页的读写接口
- [ ] **推送方向 · 第 2 层**：`blog_dispatch_requests` 表 + 会员申请 / 后台审核接口 + 通知作者
- [ ] 测试：**验签失败必须拒**、**重复投递只处理一次**、**未绑定关注者不获得任何权限**、
      **`encrypt_mode` 缺省必须是 `safe`**、**审核通过不等于已推送**
- [ ] Telegram driver（第一个"证明扩展性"的验证 —— 应当**不动任何表**）

### 前端待接线

- [ ] 账号管理页：`selfMediaData.ts` 的死数据换成 `GET /admin/media/accounts`
- [ ] 新增账号页：提交走 `POST /admin/media/accounts`；菜单区块走菜单接口
- [ ] 概览页：待审推送数进提醒条（与资格申请并列）

## 相关文档

- [`docs/database.md`](../database.md) —— 四张表落库后要在这里补字段说明
- [`docs/permissions.md`](../permissions.md) —— `media.*` 那 9 个权限点
- [`06-crypto.md`](06-crypto.md) —— 凭据加密
- [`16-plugin.md`](16-plugin.md) —— 插件化
