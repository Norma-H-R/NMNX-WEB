# SGSP 授权服务（长钥离线 + 短钥在线）

> 本文记录 2026-12-09 落地的 SGSP 授权链路。它与现有的 NMNX License 模块
> （`licenses` 表、`NMNX-XXXX-XXXX-XXXX` 码、机器绑定/吊销）**完全独立**。

## 1. 架构

```
管理软件 ──5s 拉口令──► PHP-FPM 84 ──curl 127.0.0.1:18080──► sgsp-server（短钥）
                                                                 │
                                                                 └─/issue 转发─► SSH 反向隧道
                                                                                     │
                                                              sgsp-signer（长钥，签发机）
                                                                                     │
DLL（MT5）──离线验签（长公钥）──► 初始码 / 叶子证书 / 心跳口令
```

- **长钥（根）**：只在签发机（本机 Windows）内存里使用，签发 v2 初始码与「短钥公钥证书」。
- **短钥（叶子）**：只在服务器 `sgsp-server` 进程里，签 5 秒心跳口令（v3）。
- 服务器被攻破时，攻击者最多拿到短钥；没有长钥就签不出新的初始码或新叶子证书。
- 客户端最终仍以**离线验签**为准，吊销/心跳属于第二层（见第 6 节）。

## 2. 码格式

### v2 初始码（现有 sgsp-core 格式，未改）

`Base64(payload 32B ‖ Ed25519 签名 64B)`，定长 128 字符，无填充。

| 偏移 | 长度 | 字段 |
|---|---|---|
| 0 | 2 | magic `SG` |
| 2 | 1 | 版本 = 2 |
| 3 | 1 | 档位位掩码 |
| 4 | 4 | 授权账户 u32（0 = 不限） |
| 8 | 4 | 到期 Unix 秒（0 = 永久） |
| 12 | 12 | 经纪商前缀 ASCII |
| 24 | 2 | 产品编号 u16 |
| 26 | 1 | 标志位（bit0 = 演示） |
| 27 | 5 | 保留 |

### 叶子证书（长钥签）

`Base64(payload 64B ‖ 签名 64B)` = 128 字节 → 171 字符。

payload：`SG` / 版本 1 / 标志 / 短公钥 32B / not_before u32 / not_after u32 / 保留。

> v2 初始码的保留位 28..32 现在会写入 4 字节随机 nonce。
> Ed25519 是确定性签名，payload 相同就会得到相同的码；同一秒内用同样参数连发多枚
> （批量签发、连点两次）会撞码。nonce 让每枚码唯一，而解析只读到偏移 26，
> 保留位不参与判定，所以**不影响 DLL 兼容性**。

### v3 心跳口令（短钥签）

复用 32B 负载结构，版本字节改为 `3`，到期改为 `now + TTL`（默认 60 秒），
保留区前 4 字节放「初始码 SHA-256 前 4 字节」用于绑定。签名仍是 64B，128 字符。

## 3. 服务端部署（已完成）

| 项 | 路径 |
|---|---|
| 源码 | `/opt/nmnnx/sgsp-src`（仅 sgsp-core + sgsp-server，不含私钥） |
| 二进制 | `/opt/nmnnx/sgsp-src/target/release/sgsp-server` |
| 短钥 / 证书 / 长公钥 | `/etc/nmnnx/sgsp/{short.key,leaf.cert,long.pub}`（root:sgsp，0600/0644） |
| 配置 | `/etc/nmnnx/sgsp/server.json`（0600，含随机前缀与令牌） |
| 服务 | `systemd sgsp-server.service`（已 enable，只监听 127.0.0.1:18080） |

服务以独立用户 `sgsp` 运行，启用了 `ProtectSystem=strict`、`PrivateTmp`、
`MemoryDenyWriteExecute`、`IPAddressAllow=localhost` 等限制。

## 4. PHP 接入（已完成，独立接口）

- `config/sgsp.php`：`SGSP_BASE_URL` / `SGSP_TOKEN` / `SGSP_TIMEOUT` 从 `.env` 读。
- `app/Modules/Sgsp/Services/SgspClient.php`：curl/HTTP 客户端，异常统一转 `ApiException`。
- `app/Modules/Sgsp/Http/Controllers/SgspController.php`：

| 方法 | 路径 | 鉴权 | 说明 |
|---|---|---|---|
| POST | `/api/v1/admin/sgsp/issue` | `auth:admin` + `permission:license.create` | 后台发码（可批量 1~50） |
| POST | `/api/v1/admin/sgsp/verify` | `auth:admin` + `permission:license.read` | 后台只读校验 |
| POST | `/api/v1/admin/sgsp/token` | `auth:admin` + `permission:license.read` | 生成测试口令 |
| GET | `/api/v1/admin/sgsp/codes` | `auth:admin` + `permission:license.read` | 签发历史 + 统计 |
| GET | `/api/v1/admin/sgsp/status` | `auth:admin` + `permission:license.read` | 短钥证书/服务状态 |
| POST | `/api/v1/client/sgsp/token` | `client.sign` + `client.replay` + `throttle:120,1` | 换 5 秒口令 |
| POST | `/api/v1/client/sgsp/verify` | 同上 | 验初始码 / 口令 |

现有 License 模块一行未改；`.env` 只追加了 `SGSP_*` 三行。

### 4.1 签发历史（`sgsp_codes`）

后台「授权码」页会把每次签发记到 `sgsp_codes`（码、账户、经纪商、档位、产品、到期、
备注、操作人），用于查询、统计与追溯。

**它不参与验签**：删记录不会让码失效，改记录也不会改变码内容 —— 授权只看签名与到期。
表由迁移 `2026_12_09_120000_create_sgsp_codes_table` 创建。

## 5. 本机签发机与隧道

| 项 | 说明 |
|---|---|
| 签发机 | 本机 `RustDLL` 目录，`run-signer.bat` 启动；私钥 `keys/master.key` 只在本机 |
| 隧道 | `run-tunnel.bat`（`tunnel.py`，密码认证 + 断线重连）；把服务器 18081 转发到本机 18081 |
| 签发机接口 | `POST <prefix>/issue`、`POST <prefix>/leaf/gen`（生成短钥+证书）、`GET <prefix>/health` |
| 注意 | 签发机与隧道必须常开；机器重启后先跑 `run-signer.bat`，再跑 `run-tunnel.bat` |

如果希望用原生 `ssh -R`（无需 Python），在本机终端执行：

```bat
ssh -i %USERPROFILE%\.ssh\sgsp_tunnel -N -R 127.0.0.1:18081:127.0.0.1:18081 root@134.175.27.80
```

（受限账户下 OpenSSH 可能因私钥 ACL 拒绝加载，此时用 `run-tunnel.bat`。）

## 6. 安全边界与后续

- **路径混淆不是安全**：SGSP 的算法与格式在 DLL 里公开，唯一秘密是长钥。
  随机前缀 + Bearer 令牌只能挡扫描器；真正的保护是长钥不上公网服务器。
- **纯离线码无法吊销**：码一旦发出，DLL 本地验签即可用到到期。要支持"立即吊销"，
  需要客户端联网查服务端（本方案的 5 秒口令就是为此铺的路）。
- **TTL 与宽限**：建议刷新 5 秒、口令 TTL 60 秒、允许连续 3 次心跳失败，
  否则网络抖动会误锁正在交易的 EA。当前服务端 TTL 60 秒，客户端宽限待实现。
- **客户端二期**：DLL 需要支持 v3 口令与叶子证书链（长公钥验证书 → 短公钥验口令），
  管理软件需要每 5 秒拉口令并写入共享内存。当前仅服务端与 PHP 侧完成。

## 7. 验证记录（2026-12-09）

- 签发机：`health` 返回公钥指纹 `0e00fb…5d27`，`issue` 返回 128 字符码。
- 隧道：服务器 `127.0.0.1:18081` 可达，`health` 正常。
- 服务端：`sgsp-server` active/enabled；`/issue`、`/token`、`/verify` 全通。
- 负例：经纪商不匹配返回 `BrokerMismatch`（-8）。
- PHP：`SgspClient` 直连测试发码 128 字符、口令 128 字符 TTL 60、验签 `已授权`。
- HTTP：三条路由已注册，未授权请求返回 401（鉴权生效）。
