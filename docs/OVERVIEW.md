# 南门拈星 · 项目总览

> 最后更新：`2026-12-09` · 对应内部版本：`0.53.3`
> 交接与当前环境见 [`../HANDOFF.md`](../HANDOFF.md)；凭据只放在本地 `HANDOFF.local.md`（不入库）。

## 1. 这是什么

一个「门户 + 管理后台 + 纯 API 后端 + 授权服务」的单仓库项目：

| 目录 | 角色 | 技术栈 | 本地地址 |
|---|---|---|---|
| `core/` | 纯 API 后端（唯一服务端） | PHP 8.4 / Laravel 13 | `127.0.0.1:8000` |
| `admin/` | 管理后台 | Vue 3 + Vite + shadcn-vue + Tailwind v4 | `localhost:3100`（端口固定） |
| `face/` | 官网 / 前台 | Nuxt 4（SSR / 静态生成） | `localhost:3000` |
| `license-service/` | SGSP 授权服务（Rust） | 长钥签发机 + 短钥签票服务 | `127.0.0.1:18081 / 18080` |
| `deploy/` | 生产环境文件（`.env.remote`、数据库 dump、站点包） | — | — |

生产：`http://134.175.27.80`（官网在根、后台在 `/admin/`、API 在 `/api/v1/*`）。

## 2. 总体架构

```
浏览器 ──► nginx ──┬─ /admin/      → 静态 SPA（admin/dist）
                   ├─ /            → face 静态站（nuxt generate 产物，未知路径回退 200.html）
                   └─ /api/        → core/public/index.php（PHP-FPM 8.4）
                                        │
                                        ├─ MySQL 8.0（nmnx_web）
                                        └─ 127.0.0.1:18080 sgsp-server（短钥，systemd）
                                                 │ /issue 转发
                                                 └─ SSH 反向隧道 ─► 签发机 sgsp-signer（长钥，本机）

EA（MT5）──► sgsp_bridge.dll ──► 共享内存 ──► 管理软件
                 └─ 内嵌长公钥，离线验初始码；v3 心跳口令由短钥签（客户端改造二期）
```

## 3. 功能清单

### 3.1 管理后台（`admin/`）

| 模块 | 路由 | 说明 |
|---|---|---|
| 登录 | `/admin/login` | 账号密码登录，令牌存 localStorage（24h） |
| 概览 | `/admin` | 指标、趋势、快捷入口 |
| 博客 | `/admin/blog` | 文章审核/管理、评论 |
| 论坛 | `/admin/forum` | 版块、帖子、版主申请 |
| 文章 | `/admin/articles` | 官方文章 CRUD（富文本） |
| 公告 | `/admin/notices` | 公告/横幅，面向站点或会员 |
| 审计 | `/admin/audit` | 操作审计、安全事件 |
| 自媒体 | `/admin/media`、`/admin/media/new` | 站外平台账号（公众号/小程序） |
| 文件库 | `/admin/files` | 全站上传文件登记 |
| 用户 | `/admin/users` | 会员列表、详情抽屉、禁言/封禁、角色 |
| 产品 | `/admin/products` | 产品 CRUD（官方内容） |
| **授权码** | `/admin/sgsp` | **列表**：统计/搜索/档位+项目筛选/分页/复制/跳转验证 |
| | `/admin/sgsp/issue` | **生成**：选项目/档位/到期方式/批量/备注 + 本次摘要 + 结果复制 |
| | `/admin/sgsp/verify` | **验证**：模拟 EA 环境（账户/公司/项目/档位）+ 测试口令 + 结果明细 |
| 资格申请 | `/admin/trial-applications` | 试用/观摩申请，通过可发产品资格 |
| 版主申请 | `/admin/moderator-applications` | 论坛版主申请审核 |
| 客户端检测 | `/admin/client-monitor` | 客户端在线、账户、授权、通知 |
| 积分商品 | `/admin/points` | 积分商品与兑换 |
| 系统设置 | `/admin/system/taxonomy`、`/admin/system/admins` | 全局分类标签、管理员与权限 |

### 3.2 后端模块（`core/app/Modules/`）

18 个业务模块：`Support`（统一响应/异常/错误码）、`Auth`（admin 守卫）、`Content`（文章/公告/动态）、`License`（NMNX 授权码）、`Client`（EA 校验/上报/检测）、`Audit`、`Crypto`、`Member`（会员/积分/通知）、`Rbac`（121 权限点/角色）、`Menu`、`Blog`、`Forum`、`Feedback`、`Profile`、`Product`、`Media`、`Plugin`、`Stats`、`ClientMonitor`，以及新增的 **`Sgsp`**（SGSP 授权客户端与后台接口）。

- API 前缀：`/api/v1/{public,member,admin,client}/...`
- 统一响应：`{ code, message, data, meta }`
- 后台鉴权：Sanctum（`auth:admin`）+ `permission:<key>` 中间件
- 会员鉴权：Sanctum（`auth`）
- 客户端鉴权：HMAC（`client.sign` + `client.replay` + 限流）
- 审计：关键写操作留痕；授权码签发记录在 `sgsp_codes`

### 3.3 官网（`face/`）

- 首页（Hero / 理念 / 能力 / 联系）
- 博客：列表、详情、投稿、我的博客、编辑
- 论坛：版块、帖子、发帖、版主申请
- 产品：列表、详情
- 文章：列表、详情
- 公告：列表、详情；站点横幅 + 会员弹窗
- 会员：登录/注册、用户中心（授权/设备/订单/积分）、个人主页
- 申请页（试用/测试资格）
- 换页过渡「闸门」（`PageVeil`）：点击走 `transitionTo`，浏览器前进/后退走 `popstate` 短过场
- 静态部署：`nuxt generate`；未知路径 nginx 回退 `200.html`（SPA 壳）

### 3.4 SGSP 授权（`license-service/` + `core/app/Modules/Sgsp`）

**两套授权，互不相干**：

| | NMNX 授权（`License` 模块） | SGSP 授权（`Sgsp` + Rust 服务） |
|---|---|---|
| 码形态 | `NMNX-XXXX-XXXX-XXXX`（随机 + 校验位） | `Base64(payload 32B ‖ Ed25519 签名 64B)`，128 字符 |
| 判定 | 查 `licenses` 表 + 机器绑定 + 吊销 | 离线验签（长公钥）+ 到期/账户/经纪商/项目/档位 |
| 签发 | PHP 直接写库 | 长钥签发机签名，服务器转发 |
| 吊销 | 支持 | 纯离线不支持（靠短口令/联网） |

SGSP 细节见 [`../core/docs/sgsp-license.md`](../core/docs/sgsp-license.md)。要点：

- 长钥（根）只在签发机，签发 v2 初始码 + 短钥证书；短钥在服务器签 5 秒口令（v3，TTL 60 秒）。
- 后台三页：列表 / 生成 / 验证；接口 8 条（含 `/admin/sgsp/products`）。
- `sgsp_codes` 只记签发历史，**不参与验签**。

## 4. 数据模型

生产库：MySQL 8.0.46，库 `nmnx_web`，**52 张表**。关键表：

| 表 | 用途 |
|---|---|
| `admins` | 后台管理员（Sanctum） |
| `users` | 前台会员 |
| `roles` / `permissions` / `role_has_permissions` / `model_has_roles` | RBAC（121 权限点） |
| `products` | 产品/项目（SGSP 产品编号 = `products.id`） |
| `licenses` / `license_activations` | NMNX 授权码与机器绑定 |
| `sgsp_codes` | SGSP 签发历史（码/账户/经纪商/档位/产品/到期/备注/操作人） |
| `client_devices` / `client_apps` / `client_mt5_clients` / `client_device_accounts` | 客户端检测 |
| `blogs` / `blog_attachments` / `comments` | 博客与评论 |
| `forum_boards` / `forum_posts` | 论坛 |
| `categories` / `categorizables` | 全局分类标签 |
| `announcements` / `client_notices` | 公告与通知 |
| `audit_logs` | 操作审计 |
| `cache` / `jobs` / `failed_jobs` | 框架表 |

> 旧文档 `core/docs/database.md` 是 15 张表时期的快照，字段以实际库与迁移为准。

## 5. 技术栈与版本（生产实测）

- 服务器：CentOS 8.5（已 EOL）；nginx 1.30.8；PHP 8.4.28（另有 8.3.37）；MySQL 8.0.46；systemd 239
- 后端：Laravel 13.34，PHP 扩展含 openssl/sodium/curl
- 后台：Vue 3 + Vite 8 + shadcn-vue + Tailwind v4（naive-ui 已卸载）
- 官网：Nuxt 4.5.2（静态生成）
- 授权服务：Rust 1.100.1（服务器）/ 1.99.1（本机），ed25519-dalek

## 6. 文档地图

| 文档 | 内容 |
|---|---|
| [`../HANDOFF.md`](../HANDOFF.md) | **交接**：环境、部署、运维、待办、坑 |
| [`../core/docs/standards.md`](../core/docs/standards.md) | 四条铁律 + 代码/文档规范（最高约束） |
| [`../core/docs/CHANGELOG.md`](../core/docs/CHANGELOG.md) | 逐条变更记录（每次操作必写） |
| [`../core/docs/modules/*.md`](../core/docs/modules/) | 18 个模块的规格与状态 |
| [`../core/docs/sgsp-license.md`](../core/docs/sgsp-license.md) | SGSP 架构、码格式、部署与运维 |
| [`../core/docs/permissions.md`](../core/docs/permissions.md) | 权限点总表 |
| [`../core/docs/database.md`](../core/docs/database.md) | 数据库字段字典（部分表较旧） |

## 7. 约定

1. 每次操作必须留痕（CHANGELOG + 模块文档）；
2. 先写文档再写代码；
3. 每个函数/方法都要完整注释块；
4. 一个模块端到端做完（代码 → 落库 → API → 后台 → 浏览器验证）。
