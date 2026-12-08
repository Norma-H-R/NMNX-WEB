# 交接文档（HANDOFF）

> 最后更新：`2026-12-09` · 内部版本 `0.53.3`
> 项目总览见 [`docs/OVERVIEW.md`](docs/OVERVIEW.md)。
> **凭据（SSH / 数据库 / MCP token）只在本地 [`HANDOFF.local.md`](HANDOFF.local.md)，已 gitignore，不随仓库走。**

## 0. 一句话状态

三端 + SGSP 授权服务都已上线并验证通过；后台授权码已拆成「列表 / 生成 / 验证」三页。
**唯一没完成的动作是 Git 推送**（本地提交 `47fb21e`，`origin/main` 还停在 `d8a1a9c`，当时 GitHub 443 连不上）。
客户端（DLL/EA）消费 v3 心跳口令仍是二期。

## 1. 当前能用的东西

| 能力 | 状态 | 入口 |
|---|---|---|
| 官网 | ✅ 生产静态站 | `http://134.175.27.80` |
| 管理后台 | ✅ 生产可用 | `http://134.175.27.80/admin/` |
| 后台授权码三页 | ✅ 列表 / 生成 / 验证 | `/admin/sgsp`、`/sgsp/issue`、`/sgsp/verify` |
| core API | ✅ PHP-FPM 8.4 + nginx `/api/` | `/api/v1/*` |
| SGSP 短钥服务 | ✅ systemd `sgsp-server` | `127.0.0.1:18080` |
| SGSP 签发机 | ⚠️ 本机进程，需常开 | `127.0.0.1:18081` |
| 签发机隧道 | ⚠️ paramiko 反向隧道，需常开 | 服务器 `127.0.0.1:18081` |
| 面板 MCP | ✅ btmcp 已接入，98 工具 | CodeBuddy MCP（需重启加载） |
| 客户端 v3 口令 | ❌ 未做 | DLL/EA 二期 |

## 2. 环境与访问

### 本机

- 工作区：`E:\CODE\NMNX-WEB`
- 原项目备份：`E:\code\NMNX-WEB-backup-20251205`
- 本机 RustDLL（长钥签发机）：`D:\Program Files\MT45\MT5 - demo - 1\MQL5\Experts\核心应用\RustDLL`
- 本地 MySQL：`MySQL84` 服务，`E:\dev\mysql`，`127.0.0.1:3306`，`root` 无密码，库 `NMNX-web-Server`
- 本地端口：core `8000`、admin `3100`、face `3000`、签发机 `18081`

### 服务器

| 项 | 值 |
|---|---|
| 地址 | `134.175.27.80`（SSH `22`，root） |
| 系统 | CentOS 8.5（EOL） |
| 站点根 | `/www/wwwroot/134.175.27.80`（官网静态 + `admin/` + `core/`） |
| API | nginx `/api/` → `core/public/index.php`（PHP-FPM 8.4） |
| 数据库 | MySQL 8.0.46，库 `nmnx_web`，`127.0.0.1:3306` |
| 宝塔面板 | `https://134.175.27.80:8888` |
| MCP | `https://134.175.27.80:8765/bt-mcp-****/mcp`（前缀/token 见 `HANDOFF.local.md`） |
| SGSP | `127.0.0.1:18080`（systemd），配置 `/etc/nmnnx/sgsp/` |

> 凭据：SSH 密码、DB 用户/密码、SGSP server token、btmcp token 全部在 **`HANDOFF.local.md`**。
> 服务器上对应的 `core/.env`、`/etc/nmnnx/sgsp/server.json` 也有原始值。

## 3. 本地怎么跑

```bash
# 1) MySQL（管理员权限的服务方式，或以当前用户直接跑）
net start MySQL84
# 或
E:\dev\mysql\bin\mysqld.exe --defaults-file=E:/dev/mysql/my.ini --console

# 2) core（必须）
cd core && php artisan serve            # 127.0.0.1:8000

# 3) admin
cd admin && npm run dev                 # localhost:3100

# 4) face
cd face && npm run dev                  # localhost:3000
```

账号：后台 `root / 11111`；face 会员 `11111 / 11111`。

## 4. 服务器运维

### 4.1 nginx 伪静态（关键）

文件：`/www/server/panel/vhost/rewrite/134.175.27.80.conf`

```
location = / { try_files /index.html =404; }
location /api/ { try_files $uri $uri/ /index.php?$query_string; }
location /admin/ { try_files $uri $uri/ /admin/index.html; }
location / { try_files $uri $uri/ /200.html; }   # 官网 SPA 壳，别改回 index.html
```

- `/` 回退 `200.html` 是修「详情页刷新回首页」的关键；
- `/admin/` 回退 `admin/index.html`；
- 改完：`nginx -t && nginx -s reload`；
- 备份：`134.175.27.80.conf.bak-20261209064236`。

### 4.2 服务

```bash
systemctl status sgsp-server
systemctl restart sgsp-server
ss -lntp | grep -E '18080|3306|80'
```

- `sgsp-server`：短钥签票，独立用户 `sgsp`，只监听 127.0.0.1；
- PHP-FPM 84：`systemctl status php-fpm-84`（宝塔命名可能是 `php-fpm-84`）；
- nginx：`nginx -t`；
- MySQL：`systemctl status mysqld`（宝塔环境）。

### 4.3 签发机与隧道（本机）

```bat
D:\...\RustDLL\run-signer.bat     :: 启动长钥签发机（18081）
D:\...\RustDLL\run-tunnel.bat     :: 启动反向隧道（提示输入服务器密码）
```

- 顺序：先 signer，再 tunnel；
- 验证：服务器上 `curl 127.0.0.1:18081/<签发机前缀>/health`（前缀/token 见 signer.json）；
- 隧道用 paramiko 密码认证（Windows OpenSSH 私钥在受限环境读不了，已从 authorized_keys 移除）；
- 机器重启后这两步必须重做；想自动化就把两个 bat 做成计划任务（密码通过 `SSH_PASS` 环境变量传）。

## 5. 部署流程

### 5.1 admin

```bash
cd admin
npm run type-check
MSYS_NO_PATHCONV=1 VITE_API_BASE= npx vite build --base=/admin/
```

- **必须** `MSYS_NO_PATHCONV=1`，否则 Git Bash 会把 `/admin/` 转成 Windows 路径；
- `VITE_API_BASE=` 为空 → 客户端请求同源 `/api/v1`；
- 产物 `admin/dist` 覆盖服务器 `/www/wwwroot/134.175.27.80/admin/`，覆盖前备份旧目录，`chown -R www:www`。

### 5.2 face（官网静态）

```bash
cd face
NUXT_PUBLIC_API_BASE=http://134.175.27.80 npx nuxt generate
```

- **必须**带 `NUXT_PUBLIC_API_BASE`；不带会出现预渲染取不到数据 → `/blog` 静态 HTML「0 篇」；
- 产物 `face/.output/public` 覆盖服务器站点根（**只覆盖官网文件，不要删 `core/`、`admin/`、`index.php`**）；
- 服务器备份示例：`/root/face-backup-20261209064430.tgz`。

### 5.3 PHP / 数据库

- 改 `core/` 后：上传文件或本地改好再同步；执行
  `php artisan migrate --force && php artisan config:clear && php artisan route:clear`；
- 生产库 `nmnx_web`；新增表迁移：`2026_12_09_120000_create_sgsp_codes_table`；
- 备份：`mysqldump`（凭据见 `.env` / `HANDOFF.local.md`）。

## 6. SGSP 授权运维

### 6.1 健康检查

```bash
# 服务器
curl -s -H "Authorization: Bearer <server token>" http://127.0.0.1:18080/<server prefix>/health
curl -s -H "Authorization: Bearer <server token>" http://127.0.0.1:18080/<server prefix>/leaf

# 隧道 → 签发机
curl -s -H "Authorization: Bearer <signer token>" http://127.0.0.1:18081/<signer prefix>/health
```

签发机 health 里的 pub 应为 `0e00fb2673c444abb3b178fc2f05ec6883e9c2b7d1778349bacccb5567765d27`（长公钥指纹）。

### 6.2 端到端自测（不经过 HTTP 鉴权）

在服务器 `core/` 下用 artisan 引导一个临时脚本，调用
`App\Modules\Sgsp\Services\SgspClient`：`issue`（可 count）→ `token` → `verify`；
或直接用后台三页（需 `license.read/create`）。

### 6.3 叶子证书轮换

- 在签发机调 `POST /leaf/gen`（`{"days":30}`）→ 返回 `short_key_b64` 与 `cert`；
- 覆盖服务器 `/etc/nmnnx/sgsp/short.key`、`leaf.cert`，`systemctl restart sgsp-server`；
- 客户端需拿到新证书（二期 DLL/管理软件实现）。

### 6.4 安全边界（别做错）

- **长钥 `keys/master.key` 只在签发机**，绝不复制到服务器/仓库；
- 随机路径 + Bearer token 只挡扫描器，不是加密；
- 纯离线码无法吊销；要立即吊销必须让客户端联网（v3 口令就是为此铺路）。

## 7. 面板 MCP（btmcp）

- 二进制：`C:\Users\南门拈星\AppData\Local\btmcp\btmcp.exe`
- 配置：`C:\Users\南门拈星\AppData\Roaming\btmcp\config.json`（服务器名 `linux服务器`）
- CodeBuddy MCP：`C:\Users\南门拈星\.codebuddy\mcp.json` 的 `bt-panel`（stdio，`btmcp.exe serve`）
- 已装技能：`~/.codebuddy/skills/bt-*`（code-audit / incident-response / project-deploy / seo / web-design / website-troubleshoot）
- 用法：**重启 CodeBuddy** 后生效，或命令行 `btmcp status` / `btmcp call --server linux服务器 <Tool> --json-args '{...}'`
- 面板凭据/前缀：`HANDOFF.local.md`；面板 `MCP 服务 → 安全` 白名单已通过（接入时未报 403）

## 8. SSH 访问方式（本机）

本机无 `sshpass`，Windows OpenSSH 私钥在受限环境会报 `Permission denied`。用 Python paramiko：

```python
import paramiko, os
c = paramiko.SSHClient()
c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
c.connect('134.175.27.80', 22, 'root', os.environ['SSH_PASS'], timeout=15,
          look_for_keys=False, allow_agent=False)
print(c.exec_command('hostname')[1].read().decode())
```

密码见 `HANDOFF.local.md`。**不要**用 `taskkill /f /im node.exe` 这类命令停服务（会误杀其它进程）。

## 9. 数据库速查

- 生产：MySQL 8.0.46 / `nmnx_web` / 52 张表；新增 `sgsp_codes`；
- 本地：MySQL 8.4 / `NMNX-web-Server` / root 无密码（库名带连字符，SQL 要反引号）；
- 迁移：`php artisan migrate --force`；
- 关键表：`admins`、`users`、`roles/permissions`、`products`、`licenses`、`sgsp_codes`、`client_devices`、`blogs`、`forum_posts`、`announcements`、`audit_logs`；
- 旧文档 `core/docs/database.md` 只覆盖早期 15 张表，字段以实际库为准。

## 10. 已知问题 / 待办

1. **Git 未推送**：本地 `47fb21e`（三页 + 路由修复），`origin/main` 在 `d8a1a9c`；当时 `github.com:443` 连接重置。网络恢复后 `git push`。
2. **DLL/EA 二期**：v3 心跳口令、叶子证书链、管理软件每 5 秒中继都还没做。
3. **官网博客封面**：数据里是 `https://cdn.nmnx.local/...`，域名不存在，封面裂图（演示数据问题）。
4. **权限**：后台「授权码」需要 `license.read` / `license.create`；非超管角色要在 RBAC 中授权。
5. **PHP `display_errors = On`**：用户明确要求暂不改；CentOS 8 已 EOL，系统层补丁停更。
6. **签发机/隧道不持久**：当前是进程/计划任务形态；重启机器后要重新跑 `run-signer.bat`、`run-tunnel.bat`。
7. **根 README 是 0.25.0 历史快照**：最新以 `docs/OVERVIEW.md` + 本文件为准。
8. **备份文件**：服务器上有 `admin.bak-*` 多份、`routes/api.php.bak-*`、`.env.bak-*`、`/root/face-backup-*.tgz`，确认没问题后可清理。

## 11. 常用命令速查

```bash
# 生产健康
curl -s -o /dev/null -w '%{http_code}\n' http://134.175.27.80/
curl -s -o /dev/null -w '%{http_code}\n' http://134.175.27.80/admin/
curl -s -o /dev/null -w '%{http_code}\n' http://134.175.27.80/api/v1/public/blogs

# 服务器
systemctl status sgsp-server
nginx -t && nginx -s reload
php artisan route:list --path=sgsp
php artisan migrate --force

# 本机
npm run type-check        # admin
MSYS_NO_PATHCONV=1 VITE_API_BASE= npx vite build --base=/admin/
NUXT_PUBLIC_API_BASE=http://134.175.27.80 npx nuxt generate
```

## 12. 下一个对话的起手清单

1. 读 `HANDOFF.md`、`docs/OVERVIEW.md`、`HANDOFF.local.md`；
2. `git status -sb`：确认 ahead 1，网络恢复后先 `git push`；
3. 查服务：服务器 `systemctl is-active sgsp-server`、`ss -lntp | grep 18080`；本机签发机 18081、隧道 18081；
4. 跑一次 SGSP 链路自测（issue/token/verify），确认长钥与隧道都在线；
5. 查 MySQL 与后台三页（列表/生成/验证）；
6. 再决定下一步：优先 **DLL/EA v3**，其次封面数据、备份清理、权限收口。
