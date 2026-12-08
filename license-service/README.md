# SGSP 授权服务

长周期根钥离线签发初始授权码，短周期叶子钥在服务器签 5 秒心跳口令。
完整架构与 PHP 接入见 [`../core/docs/sgsp-license.md`](../core/docs/sgsp-license.md)。

## 目录

| 路径 | 内容 |
|---|---|
| `crates/sgsp-core` | 码格式、Ed25519 签发/验签、共享内存布局（与 MT5 DLL 共用） |
| `crates/sgsp-signer` | **签发机**（长钥）：`/issue`、`/leaf/gen`、`/health`，只监听 127.0.0.1 |
| `crates/sgsp-server` | **服务器**（短钥）：`/issue`（隧道转发）、`/token`、`/verify`、`/leaf` |
| `keys/master.pub` | 公钥（入库）；`keys/master.key` **不入库**，只存签发机 |
| `deploy/sgsp-server.service` | 服务器 systemd 单元模板 |
| `signer.example.json` / `server.example.json` | 配置模板（令牌自行生成） |

## 构建

```bash
cargo build --release -p sgsp-signer -p sgsp-server
```

## 签发机（长钥，本机）

```bash
cp signer.example.json signer.json      # 填 prefix / token / key_dir
./target/release/sgsp-signer signer.json
```

`keys/master.key` 必须留在签发机；丢失等于废掉整个码族，泄露等于别人可以伪造。

## 服务器（短钥）

```bash
# 源码放 /opt/nmnnx/sgsp-src，构建：
cd /opt/nmnnx/sgsp-src && /root/.cargo/bin/cargo build --release -p sgsp-server

# 配置与密钥放 /etc/nmnnx/sgsp（0700，独立用户 sgsp）
# server.json / short.key / leaf.cert / long.pub 均 0600/0644
```

`short.key` 与 `leaf.cert` 由签发机的 `/leaf/gen` 生成（长钥给短公钥签证书），
不要把长钥放到服务器。

## 安全边界

- 只监听回环；随机前缀 + Bearer 令牌只是挡扫描器，**不是**加密。
- 长钥离线是唯一有效的保护；服务器被 root 时攻击者只拿到短钥。
- 纯离线码无法吊销；要立即吊销必须让客户端联网（5 秒口令就是为此铺路）。
