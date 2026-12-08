//! sgsp-server —— 服务器侧短周期签票服务。
//!
//! 只监听回环地址（127.0.0.1），由同机 PHP-FPM 通过 curl 调用；
//! 短钥只存在于本机，长钥永远不在这里。
//!
//! 端点（全部要求 `Authorization: Bearer <token>`）：
//!   POST <prefix>/issue   转发到签发机（经 SSH 隧道）签发 v2 初始码
//!   POST <prefix>/token   用短钥签发 5 秒心跳口令（v3）
//!   POST <prefix>/verify  校验 v2 码 / v3 口令（长钥 + 叶子证书链）
//!   GET  <prefix>/leaf    下发长钥签名的短钥证书
//!   GET  <prefix>/health  健康检查
//!
//! 配置 `server.json`：
//!   {
//!     "listen": "127.0.0.1:18080",
//!     "prefix": "/x-xxxx",
//!     "token": "…",
//!     "short_key_file": "/etc/nmnnx/sgsp/short.key",
//!     "leaf_cert_file": "/etc/nmnnx/sgsp/leaf.cert",
//!     "long_pub_file": "/etc/nmnnx/sgsp/long.pub",
//!     "signer_url": "http://127.0.0.1:18081/x-xxxx",
//!     "signer_token": "…",
//!     "token_ttl": 60
//!   }

use base64::engine::general_purpose::{STANDARD, STANDARD_NO_PAD};
use base64::Engine as _;
use serde::Deserialize;
use serde_json::json;
use sha2::{Digest, Sha256};
use sgsp_core::code::{self, License, Signature, Signer, SigningKey, VerifyingKey};
use sgsp_core::util::hex;
use std::fs;
use std::io::Read;
use std::time::{SystemTime, UNIX_EPOCH};
use tiny_http::{Header, Method, Response, Server, StatusCode};

#[derive(Deserialize)]
struct Config {
    listen: String,
    prefix: String,
    token: String,
    short_key_file: String,
    leaf_cert_file: String,
    long_pub_file: String,
    signer_url: String,
    signer_token: String,
    #[serde(default = "default_ttl")]
    token_ttl: u32,
}

fn default_ttl() -> u32 {
    60
}

#[derive(Deserialize)]
struct TokenReq {
    code: String,
}

#[derive(Deserialize)]
struct VerifyReq {
    code: String,
    #[serde(default)]
    token: Option<String>,
    #[serde(default)]
    login: Option<u64>,
    #[serde(default)]
    company: Option<String>,
    #[serde(default)]
    product: Option<u16>,
    #[serde(default)]
    tier: Option<u8>,
    #[serde(default)]
    now: Option<u32>,
}

fn now_secs() -> u32 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs() as u32)
        .unwrap_or(0)
}

fn json_header() -> Header {
    Header::from_bytes(&b"Content-Type"[..], &b"application/json; charset=utf-8"[..]).unwrap()
}

fn reply(req: tiny_http::Request, status: u16, body: serde_json::Value) {
    let resp = Response::from_string(body.to_string())
        .with_status_code(StatusCode(status))
        .with_header(json_header());
    let _ = req.respond(resp);
}

fn err(req: tiny_http::Request, status: u16, msg: &str) {
    reply(req, status, json!({ "error": msg }));
}

fn authorized(req: &tiny_http::Request, token: &str) -> bool {
    req.headers()
        .iter()
        .find(|h| h.field.equiv("Authorization"))
        .map(|h| h.value.as_str().strip_prefix("Bearer ").map(|t| t == token).unwrap_or(false))
        .unwrap_or(false)
}

fn license_json(lic: &License) -> serde_json::Value {
    json!({
        "tier": lic.tier,
        "tier_text": lic.tier_text(),
        "login": lic.login,
        "expire_at": lic.expire_at,
        "broker": lic.broker_text(),
        "product": lic.product,
        "demo": lic.is_demo(),
        "perpetual": lic.is_perpetual(),
    })
}

fn license_digest(text: &str) -> [u8; 4] {
    let norm = code::normalize(text);
    let h = Sha256::digest(norm.as_bytes());
    [h[0], h[1], h[2], h[3]]
}

fn load_short_key(path: &str) -> Result<SigningKey, String> {
    let b = fs::read(path).map_err(|e| format!("读取短钥 {path} 失败: {e}"))?;
    if b.len() != 32 {
        return Err(format!("{path} 应为 32 字节，实际 {}", b.len()));
    }
    let mut seed = [0u8; 32];
    seed.copy_from_slice(&b);
    Ok(SigningKey::from_bytes(&seed))
}

fn load_long_pub(path: &str) -> Result<VerifyingKey, String> {
    let b = fs::read(path).map_err(|e| format!("读取长公钥 {path} 失败: {e}"))?;
    if b.len() != 32 {
        return Err(format!("{path} 应为 32 字节，实际 {}", b.len()));
    }
    let mut pk = [0u8; 32];
    pk.copy_from_slice(&b);
    VerifyingKey::from_bytes(&pk).map_err(|e| format!("长公钥非法: {e}"))
}

/// 解析长钥签名的短钥证书，返回短钥公钥与有效期。
fn parse_leaf(cert_text: &str, long_vk: &VerifyingKey) -> Result<(VerifyingKey, u32, u32), String> {
    let raw = STANDARD_NO_PAD
        .decode(cert_text.trim().as_bytes())
        .or_else(|_| STANDARD.decode(cert_text.trim().as_bytes()))
        .map_err(|_| "证书不是合法 Base64".to_string())?;
    if raw.len() != 128 {
        return Err(format!("证书应为 128 字节，实际 {}", raw.len()));
    }
    let mut payload = [0u8; 64];
    payload.copy_from_slice(&raw[..64]);
    let mut sig_bytes = [0u8; 64];
    sig_bytes.copy_from_slice(&raw[64..]);
    let sig = Signature::from_bytes(&sig_bytes);
    long_vk
        .verify_strict(&payload, &sig)
        .map_err(|_| "证书签名校验失败".to_string())?;
    if payload[0..2] != [b'S', b'G'] || payload[2] != 1 {
        return Err("证书标识或版本不匹配".to_string());
    }
    let mut pk = [0u8; 32];
    pk.copy_from_slice(&payload[4..36]);
    let short_vk = VerifyingKey::from_bytes(&pk).map_err(|e| format!("证书里的短公钥非法: {e}"))?;
    let not_before = u32::from_le_bytes([payload[36], payload[37], payload[38], payload[39]]);
    let not_after = u32::from_le_bytes([payload[40], payload[41], payload[42], payload[43]]);
    Ok((short_vk, not_before, not_after))
}

/// 解析 v3 心跳口令。
fn parse_token(text: &str, short_vk: &VerifyingKey) -> Result<(License, [u8; 4]), String> {
    let norm = code::normalize(text);
    if norm.len() != code::TEXT_LEN {
        return Err("口令长度不正确".to_string());
    }
    let raw = STANDARD_NO_PAD
        .decode(norm.as_bytes())
        .map_err(|_| "口令 Base64 解码失败".to_string())?;
    if raw.len() != code::RAW_LEN {
        return Err("口令长度不正确".to_string());
    }
    let mut payload = [0u8; code::PAYLOAD_LEN];
    payload.copy_from_slice(&raw[..code::PAYLOAD_LEN]);
    let mut sig_bytes = [0u8; code::SIG_LEN];
    sig_bytes.copy_from_slice(&raw[code::PAYLOAD_LEN..]);
    let sig = Signature::from_bytes(&sig_bytes);
    short_vk
        .verify_strict(&payload, &sig)
        .map_err(|_| "口令签名校验失败".to_string())?;
    if payload[0..2] != code::MAGIC || payload[2] != 3 {
        return Err("不是 v3 心跳口令".to_string());
    }
    let mut broker = [0u8; 12];
    broker.copy_from_slice(&payload[12..24]);
    let lic = License {
        tier: payload[3],
        login: u32::from_le_bytes([payload[4], payload[5], payload[6], payload[7]]),
        expire_at: u32::from_le_bytes([payload[8], payload[9], payload[10], payload[11]]),
        broker,
        product: u16::from_le_bytes([payload[24], payload[25]]),
        flags: payload[26],
    };
    let digest = [payload[28], payload[29], payload[30], payload[31]];
    Ok((lic, digest))
}

fn build_token(lic: &License, short_key: &SigningKey, ttl: u32, code_text: &str) -> (String, u32) {
    let exp = now_secs().saturating_add(ttl);
    let mut payload = lic.to_payload();
    payload[2] = 3; // v3 心跳口令
    payload[8..12].copy_from_slice(&exp.to_le_bytes());
    payload[28..32].copy_from_slice(&license_digest(code_text));
    let sig = short_key.sign(&payload);
    let mut raw = [0u8; code::RAW_LEN];
    raw[..code::PAYLOAD_LEN].copy_from_slice(&payload);
    raw[code::PAYLOAD_LEN..].copy_from_slice(&sig.to_bytes());
    (STANDARD_NO_PAD.encode(raw), exp)
}

fn verdict_json(v: code::Verdict, lic: &License, now: u32) -> serde_json::Value {
    json!({
        "ok": v.is_ok(),
        "verdict": format!("{:?}", v),
        "reason": v.text(),
        "code": v.as_i32(),
        "license": license_json(lic),
        "days_left": code::days_left(lic, now),
    })
}

fn handle_issue(mut req: tiny_http::Request, cfg: &Config) {
    let mut body = String::new();
    if req.as_reader().read_to_string(&mut body).is_err() {
        return err(req, 400, "读取请求体失败");
    }
    let url = format!("{}/issue", cfg.signer_url.trim_end_matches('/'));
    let resp = ureq::post(&url)
        .set("Authorization", &format!("Bearer {}", cfg.signer_token))
        .set("Content-Type", "application/json")
        .send_string(&body);
    match resp {
        Ok(r) => {
            let status = r.status();
            let text = r.into_string().unwrap_or_default();
            let value: serde_json::Value = serde_json::from_str(&text)
                .unwrap_or_else(|_| json!({ "error": "签发机返回非 JSON", "raw": text }));
            reply(req, status, value);
        }
        Err(ureq::Error::Status(status, r)) => {
            let text = r.into_string().unwrap_or_default();
            let value: serde_json::Value = serde_json::from_str(&text)
                .unwrap_or_else(|_| json!({ "error": "签发机返回错误", "raw": text }));
            reply(req, status, value);
        }
        Err(e) => err(req, 502, &format!("连接签发机失败（隧道是否在线？）: {e}")),
    }
}

fn handle_token(mut req: tiny_http::Request, cfg: &Config, short_key: &SigningKey, long_vk: &VerifyingKey, short_vk: &VerifyingKey) {
    let mut body = String::new();
    if req.as_reader().read_to_string(&mut body).is_err() {
        return err(req, 400, "读取请求体失败");
    }
    let input: TokenReq = match serde_json::from_str(&body) {
        Ok(v) => v,
        Err(e) => return err(req, 400, &format!("JSON 非法: {e}")),
    };
    let lic = match code::parse(&input.code, long_vk) {
        Ok(v) => v,
        Err(e) => return err(req, 400, &format!("初始授权码无效: {}", e.message())),
    };
    if short_key.verifying_key() != *short_vk {
        return err(req, 500, "短钥与叶子证书不匹配");
    }
    let (token, exp) = build_token(&lic, short_key, cfg.token_ttl, &input.code);
    reply(req, 200, json!({ "token": token, "expires_at": exp, "ttl": cfg.token_ttl }));
}

fn handle_verify(mut req: tiny_http::Request, _cfg: &Config, long_vk: &VerifyingKey, short_vk: &VerifyingKey, leaf_exp: u32) {
    let mut body = String::new();
    if req.as_reader().read_to_string(&mut body).is_err() {
        return err(req, 400, "读取请求体失败");
    }
    let input: VerifyReq = match serde_json::from_str(&body) {
        Ok(v) => v,
        Err(e) => return err(req, 400, &format!("JSON 非法: {e}")),
    };
    let now = input.now.unwrap_or_else(now_secs);
    let rt = code::Runtime {
        login: input.login.unwrap_or(0),
        company: input.company.as_deref().unwrap_or(""),
        product: input.product.unwrap_or(0),
        tier: input.tier.unwrap_or(0),
    };

    // v3 心跳口令：证书链 + 短钥验签 + 绑定初始码摘要
    if let Some(tok) = input.token.as_deref() {
        if now > leaf_exp {
            return err(req, 403, "叶子证书已过期");
        }
        let (lic, digest) = match parse_token(tok, short_vk) {
            Ok(v) => v,
            Err(e) => return err(req, 400, &e),
        };
        if digest != license_digest(&input.code) {
            return err(req, 400, "口令与授权码不匹配");
        }
        let v = code::judge(&lic, &rt, now);
        return reply(req, 200, verdict_json(v, &lic, now));
    }

    // v2 初始码：长钥验签
    let lic = match code::parse(&input.code, long_vk) {
        Ok(v) => v,
        Err(e) => return err(req, 400, &format!("{}（{}）", e.message(), e.as_i32())),
    };
    let v = code::judge(&lic, &rt, now);
    reply(req, 200, verdict_json(v, &lic, now));
}

fn main() {
    let cfg_path = std::env::var("SGSP_SERVER_CONFIG")
        .ok()
        .or_else(|| std::env::args().nth(1))
        .unwrap_or_else(|| "server.json".to_string());
    let cfg: Config = match fs::read_to_string(&cfg_path)
        .map_err(|e| format!("读取配置 {cfg_path} 失败: {e}"))
        .and_then(|s| serde_json::from_str(&s).map_err(|e| format!("配置 JSON 非法: {e}")))
    {
        Ok(v) => v,
        Err(e) => {
            eprintln!("{e}");
            std::process::exit(2);
        }
    };

    // 只允许回环地址：这个服务绝不能直接暴露到公网
    if !(cfg.listen.starts_with("127.0.0.1:") || cfg.listen.starts_with("[::1]:")) {
        eprintln!("拒绝启动：listen 必须是回环地址，当前为 {}", cfg.listen);
        std::process::exit(2);
    }
    if cfg.token.len() < 16 || cfg.prefix.len() < 8 {
        eprintln!("拒绝启动：token 至少 16 字符，prefix 至少 8 字符");
        std::process::exit(2);
    }

    let short_key = match load_short_key(&cfg.short_key_file) {
        Ok(k) => k,
        Err(e) => {
            eprintln!("{e}");
            std::process::exit(2);
        }
    };
    let long_vk = match load_long_pub(&cfg.long_pub_file) {
        Ok(k) => k,
        Err(e) => {
            eprintln!("{e}");
            std::process::exit(2);
        }
    };
    let cert_text = match fs::read_to_string(&cfg.leaf_cert_file) {
        Ok(v) => v,
        Err(e) => {
            eprintln!("读取叶子证书失败: {e}");
            std::process::exit(2);
        }
    };
    let (leaf_vk, _leaf_nb, leaf_exp) = match parse_leaf(&cert_text, &long_vk) {
        Ok(v) => v,
        Err(e) => {
            eprintln!("叶子证书无效: {e}");
            std::process::exit(2);
        }
    };
    if leaf_vk != short_key.verifying_key() {
        eprintln!("叶子证书里的短公钥与本机短钥不匹配");
        std::process::exit(2);
    }
    if now_secs() > leaf_exp {
        eprintln!("警告：叶子证书已过期，token 签发将不可用，请重新签发证书");
    }

    let server = match Server::http(&cfg.listen) {
        Ok(s) => s,
        Err(e) => {
            eprintln!("监听 {} 失败: {e}", cfg.listen);
            std::process::exit(2);
        }
    };
    eprintln!(
        "sgsp-server 已启动: {}  前缀 {}  短钥 {}  证书到期 {}",
        cfg.listen,
        cfg.prefix,
        hex(&short_key.verifying_key().to_bytes()),
        leaf_exp
    );

    for mut req in server.incoming_requests() {
        let url = req.url().to_string();
        let path = url.split('?').next().unwrap_or("").to_string();
        let method = req.method().clone();

        if !path.starts_with(&cfg.prefix) {
            err(req, 404, "not found");
            continue;
        }
        if !authorized(&req, &cfg.token) {
            err(req, 401, "unauthorized");
            continue;
        }

        let sub = &path[cfg.prefix.len()..];
        match (&method, sub) {
            (Method::Post, "/issue") => handle_issue(req, &cfg),
            (Method::Post, "/token") => handle_token(req, &cfg, &short_key, &long_vk, &leaf_vk),
            (Method::Post, "/verify") => handle_verify(req, &cfg, &long_vk, &leaf_vk, leaf_exp),
            (Method::Get, "/leaf") => reply(req, 200, json!({ "cert": cert_text.trim(), "long_pub": hex(&long_vk.to_bytes()) })),
            (Method::Get, "/health") => reply(
                req,
                200,
                json!({ "ok": true, "service": "sgsp-server", "leaf_exp": leaf_exp, "token_ttl": cfg.token_ttl }),
            ),
            _ => err(req, 404, "not found"),
        }
    }
}
