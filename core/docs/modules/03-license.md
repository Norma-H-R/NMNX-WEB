# 模块 3 · License（授权内核）

> 文档版本：`0.2.0` · 最后更新：`2026-10-05`
>
> **本文档是权威规格。** 主链按它实现。与本文冲突的其他文档/注释以本文为准。
> 本次 0.1.0 → 0.2.0 只做**补充与澄清**，**没有推翻任何既有决策**（见「已冻结的决策」一节，
> 那九条原样保留语义）。新增的部分是：决策数据结构、**宽限期行为定义**、驱动体系的扩展方式、
> 数据表与缓存键、以及把「待定」与「已定」明确分开。

## 状态

**未实现**（规格已冻结）。核实于 2026-10-05：

- `core/app/Modules/License/` 目录**只有 `.gitkeep`**（空）
- `core/routes/api.php` 里**没有任何** `license` 相关路由
- `core/database/migrations/` 里**没有** `licenses` / `license_activations` 迁移
- `core/routes/api.php` 的 `/client` 路由组是**空壳**（组内只有一行 `//`），注释写着
  「按用户要求，**这块暂不实现，后续单独详细规划**」

> ⚠️ 本模块**没有自己的 HTTP 路由**（见「对外接口」），所以"没有路由"是设计如此，不是漏了。

## 职责

**授权业务规则本体**：

- 授权码（`license_key`）的有效性判定
- **产品维度解析**：同一个接口服务多个 EA，按 `product_code` 走不同规则
- **宽限期（`grace_until`）** —— 交易系统绝不能因为授权服务器抖动就断单
- 授权状态的缓存与失效
- 机器绑定（`machine_id`）与到期时间

**不负责**（这些是**模块 4 Client** 的事）：

- 签名校验、防重放、幂等、限流、响应签名
- HTTP 层的一切

> 这样拆的原因：以后换接入方式（比如加 WebSocket 心跳），业务规则一行都不用动。

## 对外接口

本模块**没有自己的 HTTP 路由**，由模块 4 Client 调用其服务类。

内部服务接口（规划）：

```php
// app/Modules/License/Services/LicenseService.php
public function verify(VerifyContext $ctx): LicenseDecision;
```

> 路径写全一点：既有文档写的是 `app/Modules/License/LicenseService.php`，
> 但本项目其它模块一律是 `Services/` 子目录（`Blog/Services/BlogService.php`…）。
> 照 `Services/LicenseService.php` 放，与全项目一致。

### `VerifyContext`（入参，内部对象）

| 字段 | 类型 | 说明 |
|---|---|---|
| `licenseKey` | string | 授权码 |
| `productCode` | string | 产品维度；**由模块 4 解析后传入**（路由里的优先） |
| `edition` | string | 版本（`pro` / `basic`…） |
| `version` | string | EA 版本号 |
| `machineId` | string | 机器标识 |
| `appId` | string | 应用标识 |
| `ip` | ?string | 来源 IP（进审计；判定不依赖它） |
| `occurredAt` | CarbonImmutable | 判定时刻（**注入而不是到处 `now()`**，否则宽限期边界没法写测试） |

> **为什么把 `occurredAt` 放进上下文**：宽限期判定全是时间比较，
> 若内部直接调 `now()`，那段逻辑就只能靠"等到真的过期"来测。
> 注入时刻之后，边界用例（差 1 秒到期 / 刚好到期 / 宽限最后一秒）都是纯函数测试。

### `LicenseDecision`（出参，内部对象）

⚠️ **这是内部对象，不是对外响应体。** 它的字段**比**发给 EA 的响应体**多** ——
对外只取其中 5 个（见 `04-client.md`）。别把两者混为一谈。

| 字段 | 类型 | 对外? | 说明 |
|---|---|---|---|
| `active` | bool | ✅ | **严格判定结果**：授权本身当前是否有效。⚠️ 它**不**包含宽限期（见下节） |
| `graceUntil` | ?CarbonImmutable | ✅ | 宽限期截止。**null 只用于"这张授权码确知从未存在/已被硬删"** |
| `expiresAt` | ?CarbonImmutable | ✅ | 授权到期时间 |
| `serverTime` | CarbonImmutable | ✅ | 服务器时间，防客户端改时钟。⚠️ **每次现算，不进缓存** |
| `edition` | string | ❌ | 回显产品维度，供审计与驱动判定 |
| `productCode` | string | ❌ | 同上 |
| `reason` | ?string | 见下 | 未通过时的机器可读原因（`expired` / `revoked` / `machine_mismatch` / `unknown_license` / `unknown_product` / `rules_denied`） |
| `licenseId` | ?int | ❌ | 命中的授权行 id（没有则为 null），供审计关联 |

对外响应**不含** `productCode` / `edition`：那是 EA 自己发过来的，回显没有意义。

> **建议新增（待拍板）**：把 `reason` 也带给 EA（作为**追加字段**，不是替换）。
> 现在定还来得及；等 EA 装到别人机器上就只能加了。
> 理由：EA 侧统一逻辑是"看 `active`"，但出问题时（"为什么没过"）
> 只能给用户一句"授权失败"，客服完全没法排查。加了 `reason` 就能直接告诉用户原因。
> ⚠️ 取舍：`reason` 会告诉攻击者"这张码存在但机器不匹配"还是"这张码根本不存在"。
> 若要防空枚举，可以只在**签名验证通过之后**才吐 `reason`（攻击者没有 secret 就看不到）。

## 已冻结的决策（原样保留，不得推翻）

这九条是 2026-10-03 之前定下的，本次升级**一条都没有改**：

1. **职责切分**：License 管业务规则，Client 管传输与安全（换接入方式时业务规则不动）
2. **没有自己的 HTTP 路由**，由模块 4 调用服务类
3. **宽限期 `grace_until`**：交易系统不能因为授权服务器抖动就断单
4. **驱动体系**：加一个新 EA = 新增一个 Driver 类，路由/控制器/中间件全都不动
5. **不用"每个 EA 一个端点"**：URL 爆炸、加 EA 要改代码发版、无法统一限流与审计
6. **数据表 `licenses`**：`license_key`(唯一) / `product_code` / `edition` / `machine_id` /
   `status` / `expires_at` / `grace_days` / `activated_at`
7. **缓存里必须有 `grace_until`**：即使缓存与 DB 同时不可用，EA 侧仍能按宽限期继续跑
8. **宽限期天数按产品维度放在 Driver 里**，而不是全局常量
9. **`license_activations`**（换机/多机绑定历史）：视规则再定是否要

## `grace_days` 与 `grace_until` 不是一回事（澄清一处易读错的地方）

`03-license.md` 0.1.0 的表结构里写的是 **`grace_days`**，而其余各处一律写 **`grace_until`**。
初看像命名不一致，**其实是两个东西**，这次写清楚：

| | `grace_days` | `grace_until` |
|---|---|---|
| 是什么 | **配置**：允许的宽限**天数** | **结果**：宽限期的**截止时刻** |
| 在哪 | `licenses` 表的**列** | `LicenseDecision` 的**字段** |
| 谁定 | 后台 / Driver 默认值 | 由 `expires_at` + `grace_days` 算出 |

计算关系（写死，避免各处各算一遍）：

```
grace_until = expires_at + grace_days（天）
```

- `grace_days` 为 `null` 或 `0` → **没有宽限**，`grace_until = expires_at`
- `expires_at` 为 `null`（永久授权）→ `grace_until = null`（无到期概念，也就不需要宽限）
- 一个授权行上的 `grace_days` 若为空，**取 Driver 给出的产品默认值**（决策 8）

## 宽限期行为定义（本模块最要紧的一节）

> 用户原话（2026-10-04 归档于 `security.md`）：
> **"交易系统绝不能因为我们服务器抖动就断单。"**
> 所以这一节必须把"什么时候继续放行"写到不用猜。

### 判定表

| 场景 | `active` | `graceUntil` | EA 侧应做什么 |
|---|---|---|---|
| 未到期 | `true` | `expires_at + grace_days` | 正常运行 |
| 已到期，仍在宽限内 | **`false`** | 同上（**未来时刻**） | **继续运行**（这就是宽限期的全部意义） |
| 已过宽限期 | `false` | 同上的过去时刻 | 停止运行 / 提示续期 |
| 授权码**确知不存在**或**已被硬删** | `false` | **`null`** | 停止运行（宽限期是给"曾经有效"的授权用的，不是给凭空造的码） |
| 状态为 `revoked`（人工吊销） | `false` | **`null`** | 立即停止（吊销是**主动**动作，不该被宽限期拖住） |
| **服务端内部故障**（DB / 缓存都读不到） | — | — | 见下面 §"服务器故障 ≠ 授权无效" |

### 三个必须写死的规则

**规则 A：`active` 是严格判定，宽限期不并入它。**

不要写成"宽限内 `active = true`"。原因：`active` 的含义必须是**授权本身有效吗**，
而"能不能继续跑"是 EA 侧的**决策**（它还要考虑自己是不是已经跑在宽限里、用户有没有续期提醒）。
两者混在一个布尔里之后，**没法区分"正常"和"宽限中"** ——
而这两种状态在用户界面上应该是**两句话**（"授权正常" vs "授权已过期，宽限期至 X 日"）。

**规则 B：`graceUntil` 只有三种取值，不许出现第四种。**

- 未来时刻 → 在宽限内（EA 继续跑）
- 过去时刻 → 宽限已过（EA 停）
- `null` → **从来不适用**（永久授权 / 授权码根本不存在 / 已被吊销）

⚠️ **绝不要**在"服务器读不到数据"时返回 `active = false` + `graceUntil = null`。
那等于告诉 EA"这张码无效" —— EA 会理直气壮地停机，而这正是"服务器抖动导致断单"。

**规则 C：服务器故障 ≠ 授权无效（这条是防断单的关键）。**

| 情况 | 服务端应该 | 为什么 |
|---|---|---|
| DB 连不上 / 缓存挂了 / 代码抛异常 | 返回 **HTTP 5xx**（或超时） | EA 侧据此判定"是网络/服务问题"，**用本地上次缓存**的 `grace_until` 继续跑 |
| 查得到授权行，只是过期了 | **HTTP 200** + `active = false` + 真实 `graceUntil` | 这是"查询成功，结论是过期"，EA 按宽限期处理 |

**判据：`active = false` 只能表示"我们查过了，它确实不能用"。**
服务端没查到东西时，**不许**借用 `active = false` 表达"我这边出问题了"。

### 缓存与宽限期的关系（决策 7 的落地）

缓存快照里**必须含 `grace_until`**，这样即使缓存与 DB 同时不可用，
EA 侧仍能按宽限期继续跑。**但 `server_time` 绝不能进缓存** ——
它是"防客户端改时钟"的基准，缓存了就等于把时钟停在上次写入的时刻。

| 进缓存 | 不进缓存 |
|---|---|
| `active` / `expiresAt` / `graceUntil` / `edition` / `productCode` / `status` | **`serverTime`**（每次现算）/ `reason` / `licenseId` |

## 驱动体系（模块化的真正落点）

**加一个新 EA = 新增一个 Driver 类，路由/控制器/中间件全都不动。**

```
app/Modules/License/Drivers/
├─ LicenseDriver.php        （接口）
├─ NmnxMasterDriver.php     （主控 EA）
├─ NmnxFollowerDriver.php   （跟随端 EA）
└─ DriverManager.php        （按 product_code 解析出对应 Driver）
```

| 类 | 职责 |
|---|---|
| `LicenseDriver`（接口） | 声明 `productCode(): string`、`rules(): array`、`verify(...)` 等 |
| `NmnxMasterDriver` / `NmnxFollowerDriver` | 各自产品的具体规则（有效期策略、允许的机器数、版本门槛…） |
| `DriverManager` | `for(string $productCode): LicenseDriver`，未知产品抛业务异常 |

**为什么不用"每个 EA 一个端点"**：那会导致 URL 爆炸、加 EA 要改代码发版、无法统一限流与审计。

### 扩展方式（一步一步）

新增一个 EA 产品时，只做这一步：

1. 在 `Drivers/` 下新建 `XxxDriver implements LicenseDriver`
2. 在 `DriverManager` 的映射表里加一行 `'xxx-product' => XxxDriver::class`

**不要**做的事（做了就是走回"URL 爆炸"的老路）：

- ❌ 不要加新路由（`/client/ea/xxx/verify` 这种**别名路由**已经有了，不用再加一个）
- ❌ 不要改 `EaVerifyController`（它是唯一处理器）
- ❌ 不要在 Driver 里做签名/防重放/限流（那是 Client 层的事，Driver 碰不到 HTTP）

### 未知 `product_code` 怎么办

`DriverManager::for()` 抛业务异常，控制器把它映射成：

```
HTTP 200 + active = false + reason = "unknown_product" + graceUntil = null
```

**为什么是 200 而不是 4xx**：EA 侧的统一逻辑是"看 `active`"。
给它一个 4xx 会让它走"网络异常"分支（进而在宽限期内**继续跑**）——
而实际问题是产品码配错了，应该让它**明确知道没过**。

## 数据表

**规划中**（迁移尚未创建）：

| 表 | 关键字段 |
|---|---|
| `licenses` | `id` `license_key`(唯一) `product_code` `edition` `machine_id` `status` `expires_at` `grace_days` `activated_at` |
| `license_activations` | 换机 / 多机时记录绑定历史（视规则再定是否要） |

本次补充的列语义（0.1.0 只列了列名）：

| 列 | 说明 |
|---|---|
| `license_key` | **唯一索引**。⚠️ 它是凭证，别写进日志/URL/缓存键的**明文**（见下节缓存键处理） |
| `status` | 取值建议固定为 `active` / `revoked` / `expired`；**`expired` 可以是算出来的**，不一定要存 |
| `machine_id` | 一期是**单机绑定**（一码一机）。多机/换机规则取决于 `license_activations` 是否启用 |
| `grace_days` | 见上文"不是一回事"一节。为 `null` 时取 Driver 默认 |
| `activated_at` | 首次激活时刻（用于"激活后 N 天"这类规则） |

> ⚠️ **`status` 与 `expires_at` 可能不一致**（比如 status 还是 `active` 但已过期）。
> 规格要求：**`active` 的判定以时间为准**，`status = revoked` 是**一票否决**。
> 不要写成"status 是 active 就放行" —— 那会让过期授权永远有效。

## 缓存

授权状态**必须**缓存：后台改授权时要主动失效；EA 侧每次初始化都会读一遍。

### 缓存后端（⚠️ 更正 0.1.0 的一处错误描述）

0.1.0 写的是「`CACHE_STORE=redis` 已配好」。**这不准确**。核实于 2026-10-05：

| 项 | **实际值** |
|---|---|
| `CACHE_STORE` | **`database`**（不是 redis） |
| `CACHE_PREFIX` | `nmnx`（✅ 与 0.1.0 一致） |
| 承载表 | `cache` + `cache_locks` 两张表**已建** |
| Redis 配置 | 保留但**当前不会被连接**（`php_redis` 扩展已装） |

`core/.env` 里写明了为什么不走 Redis：

> 一期：缓存走 MySQL 的 cache 表（database 驱动），不依赖任何外部服务，测试最快。
> 之前设成 redis —— Redis 进程一挂，`optimize:clear` / `cache:clear` 都要卡 2 秒超时，反而拖慢开发。
> 后期要上 Redis 时，把这一行改成 redis 即可：**代码全程走 Cache 门面，不用动任何代码。**

**对本模块的影响**：本模块只通过 `Cache` 门面读写，**换后端不用改代码**。
但依赖"原子性"的地方（下面 Client 模块的 nonce/幂等）要确认：
`database` 驱动**同样支持**原子锁（`cache_locks` 表）与 `Cache::add()` 的原子语义
（靠主键唯一约束），所以 **不需要为了一期上 Redis**。

### 键设计

| 键 | 内容 | TTL |
|---|---|---|
| `nmnx.license.{sha1(license_key)}` | 授权状态快照（含 `grace_until`，**不含 `server_time`**） | 建议 60~300s，与心跳间隔同量级 |

两处与 0.1.0 的差异，都是刻意的：

1. **分隔符用 `.` 而不是 `:`** —— 与项目既有约定一致
   （权限预加载用的是 `nmnx.rbac.registry.v2`）。混用两种分隔符纯属给自己找麻烦。
2. **键里放 `sha1(license_key)` 而不是明文 `license_key`** ——
   授权码是**凭证**。缓存键会进 `cache` 表、可能进日志、可能被慢查询日志打出来。
   放明文等于把凭证又多抄了一份到别处。

后台改授权时**主动失效**该键。

## 配置与环境变量

| 配置 | 说明 |
|---|---|
| `CACHE_STORE=database` | ⚠️ **实际值**（0.1.0 写的 redis 是错的）。后期可改 redis，代码不用动 |
| `CACHE_PREFIX=nmnx` | 已配好，避免与其他项目冲突 |
| 宽限期天数 | **按产品维度放在 Driver 里**（决策 8），不是全局常量 |

## 待定项（明确标注，不要当成已定）

| # | 待定 | 现状 / 倾向 |
|---|---|---|
| L-1 | `reason` 是否带给 EA | **倾向带**（追加字段，现在定还来得及）。见 `LicenseDecision` 一节的取舍说明 |
| L-2 | `licenses.status` 是否包含 `expired` | 倾向**不存**（过期是算出来的），避免 `status` 与 `expires_at` 打架 |
| L-3 | 多机 / 换机规则 | 取决于 `license_activations` 是否启用（决策 9 原样保留） |
| L-4 | 授权码生成规则（长度/字符集/是否带校验位） | 后台发码时定；**不要用自增 id 或时间戳**（可枚举） |
| L-5 | 后台改授权后的"主动失效"是同步还是走队列 | 倾向**同步**（一行 `Cache::forget`，不值得排队） |

## 待办

- [ ] 定义 `LicenseDriver` 接口（先把「一个 Driver 需要回答哪些问题」想清楚）
- [ ] 定义 `LicenseDecision` 与 `VerifyContext` 数据结构（字段见本文档，**照抄即可**）
- [ ] `DriverManager` + 两个 Driver 的最小实现
- [ ] `licenses` 迁移与模型（列语义见本文档）
- [ ] `LicenseService::verify()` + 缓存读写与失效（**`server_time` 不进缓存**）
- [ ] 宽限期逻辑的单元测试（**这条最重要**：掉线 / 过期 / 宽限内的边界）
      ⚠️ 边界用例清单（照这个写，别只测"正常"）：
      `expires_at - 1s`（还有效）/ `expires_at`（刚好到期）/ `expires_at + 1s`（宽限第一天）/
      `grace_until - 1s`（宽限最后一秒）/ `grace_until`（宽限最后一刻）/ `grace_until + 1s`（已停）/
      `expires_at = null`（永久）/ `status = revoked`（一票否决，即便没到期）
- [ ] `unknown_product` 映射成 `active=false` + `reason` 的处理与测试
- [ ] 服务器故障路径的测试：**断言它走的是 5xx，而不是 `active=false`**
      （这条防的是"断单"，比上面那条还容易被写错）
