//! sgsp-signer —— 离线签发机（长周期根钥）HTTP 服务。
//!
//! 只监听 127.0.0.1，必须经 SSH/WireGuard 隧道被公网服务器调用；
//! 私钥 `master.key` 只在本机内存中使用，不上传、不出现在日志。
//!
//! 端点（全部要求 `Authorization: Bearer <token>`）：
//!   POST <prefix>/issue  签发 v2 激活码
//!   POST <prefix>/leaf   用长钥给短钥公钥签证书
//!   GET  <prefix>/health 健康检查
//!   GET  <prefix>/pub    长钥公钥指纹
//!
//! 配置 `signer.json`：
//!   { "listen": "127.0.0.1:18081", "prefix": "/x-xxxx", "token": "…", "key_dir": "keys" }

use base64::engine::general_purpose::{STANDARD, STANDARD_NO_PAD};
use base64::Engine as _;
use serde::Deserialize;
use serde_json::json;
use sgsp_core::code::{self, License, Signer, SigningKey, VerifyingKey};
use sgsp_core::util::{hex, parse_date, put_fixed};
use std::fs;
use std::io::Read;
use std::path::PathBuf;
use std::time::{SystemTime, UNIX_EPOCH};
use tiny_http::{Header, Method, Response, Server, StatusCode};

#[derive(Deserialize)]
struct Config {
    listen: String,
    prefix: String,
    token: String,
    key_dir: String,
}

#[derive(Deserialize)]
struct IssueReq {
    login: Option<u64>,
    broker: Option<String>,
    expire: Option<String>,
    days: Option<i64>,
    never: Option<bool>,
    tier: Option<String>,
    product: Option<u16>,
    demo: Option<bool>,
}

#[derive(Deserialize)]
struct LeafReq {
    short_pub_b64: String,
    not_before: u32,
    not_after: u32,
}

#[derive(Deserialize)]
struct LeafGenReq {
    #[serde(default)]
    days: Option<u32>,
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

fn reply(req: tiny_http::Request, code: u16, body: serde_json::Value) {
    let resp = Response::from_string(body.to_string())
        .with_status_code(StatusCode(code))
        .with_header(json_header());
    let _ = req.respond(resp);
}

fn err(req: tiny_http::Request, code: u16, msg: &str) {
    reply(req, code, json!({ "error": msg }));
}

fn authorized(req: &tiny_http::Request, token: &str) -> bool {
    req.headers()
        .iter()
        .find(|h| h.field.equiv("Authorization"))
        .map(|h| {
            let v = h.value.as_str();
            v.strip_prefix("Bearer ").map(|t| t == token).unwrap_or(false)
        })
        .unwrap_or(false)
}

fn parse_tier(s: &str) -> Result<u8, String> {
    Ok(match s.to_ascii_lowercase().as_str() {
        "lv1" | "1" | "basic" | "std" | "标准" => code::TIER_LV1,
        "lv2" | "2" | "pro" | "专业" => code::TIER_LV2,
        "lv3" | "3" | "ultimate" | "旗舰" => code::TIER_LV3,
        "lv4" | "4" => code::TIER_LV4,
        "lv5" | "5" => code::TIER_LV5,
        "beta" | "公测" => code::TIER_BETA,
        "all" | "全部" => code::TIER_ALL,
        other => return Err(format!("无法识别档位: {other}")),
    })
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

/// 签发一枚 v2 码，并在保留位写 4 字节随机 nonce。
///
/// 为什么需要 nonce：Ed25519 是确定性签名，payload 相同 → 签名相同 → 码相同。
/// 同一秒内用完全相同的参数连发多枚（批量签发、连续点两次），`expire_at` 相同，
/// 就会得到重复的码。`sgsp-core` 的解析只读到偏移 26，保留位（27..32）不参与判定，
/// 所以加 nonce **不会影响 DLL 兼容性** —— 签名覆盖的是完整 32 字节 payload。
fn issue_code(sk: &SigningKey, lic: &License) -> String {
    let mut payload = lic.to_payload();
    let mut nonce = [0u8; 4];
    let _ = getrandom::getrandom(&mut nonce);
    payload[28..32].copy_from_slice(&nonce);

    let sig = sk.sign(&payload);
    let mut raw = [0u8; code::RAW_LEN];
    raw[..code::PAYLOAD_LEN].copy_from_slice(&payload);
    raw[code::PAYLOAD_LEN..].copy_from_slice(&sig.to_bytes());

    STANDARD_NO_PAD.encode(raw)
}

fn handle_issue(mut req: tiny_http::Request, sk: &SigningKey) {
    let mut body = String::new();
    if req.as_reader().read_to_string(&mut body).is_err() {
        return err(req, 400, "读取请求体失败");
    }
    let input: IssueReq = match serde_json::from_str(&body) {
        Ok(v) => v,
        Err(e) => return err(req, 400, &format!("JSON 非法: {e}")),
    };

    let login = match input.login.unwrap_or(0) {
        n if n <= u32::MAX as u64 => n as u32,
        _ => return err(req, 400, "login 超出 u32 范围"),
    };

    let mut lic = License {
        login,
        tier: match input.tier.as_deref() {
            Some(s) => match parse_tier(s) {
                Ok(v) => v,
                Err(e) => return err(req, 400, &e),
            },
            None => 0,
        },
        product: input.product.unwrap_or(0),
        ..Default::default()
    };

    if let Some(b) = input.broker.as_deref() {
        if b.len() > 12 {
            return err(req, 400, "broker 最长 12 字节");
        }
        put_fixed(&mut lic.broker, b);
    }

    if input.expire.is_some() && input.days.is_some() {
        return err(req, 400, "expire 与 days 只能取其一");
    }
    if let Some(d) = input.expire.as_deref() {
        match parse_date(d) {
            Some(v) => lic.expire_at = v,
            None => return err(req, 400, "expire 格式错误，应为 YYYY-MM-DD [HH:MM:SS]"),
        }
    } else if let Some(n) = input.days {
        if n < 0 {
            return err(req, 400, "days 不能为负");
        }
        lic.expire_at = now_secs().saturating_add((n as u32).saturating_mul(86400));
    } else if input.never.unwrap_or(true) {
        lic.expire_at = 0;
    }

    if input.demo.unwrap_or(false) {
        lic.flags |= code::FLAG_DEMO;
    }

    let text = issue_code(sk, &lic);
    reply(req, 200, json!({ "code": text, "license": license_json(&lic) }));
}

fn decode_pub(s: &str) -> Result<[u8; 32], String> {
    let raw = STANDARD_NO_PAD
        .decode(s.as_bytes())
        .or_else(|_| STANDARD.decode(s.as_bytes()))
        .map_err(|_| "short_pub_b64 不是合法 Base64".to_string())?;
    if raw.len() != 32 {
        return Err(format!("短钥公钥应为 32 字节，实际 {}", raw.len()));
    }
    let mut pk = [0u8; 32];
    pk.copy_from_slice(&raw);
    Ok(pk)
}

/// 用长钥给短钥公钥签一张 64B 负载的证书，返回 128B 的 Base64 文本。
fn sign_leaf(sk: &SigningKey, pk: [u8; 32], not_before: u32, not_after: u32) -> String {
    let mut payload = [0u8; 64];
    payload[0..2].copy_from_slice(&[b'S', b'G']);
    payload[2] = 1; // 证书版本
    payload[3] = 0; // 标志位
    payload[4..36].copy_from_slice(&pk);
    payload[36..40].copy_from_slice(&not_before.to_le_bytes());
    payload[40..44].copy_from_slice(&not_after.to_le_bytes());

    let sig = sk.sign(&payload);
    let mut raw = [0u8; 128];
    raw[..64].copy_from_slice(&payload);
    raw[64..].copy_from_slice(&sig.to_bytes());
    STANDARD_NO_PAD.encode(raw)
}

fn handle_leaf(mut req: tiny_http::Request, sk: &SigningKey) {
    let mut body = String::new();
    if req.as_reader().read_to_string(&mut body).is_err() {
        return err(req, 400, "读取请求体失败");
    }
    let input: LeafReq = match serde_json::from_str(&body) {
        Ok(v) => v,
        Err(e) => return err(req, 400, &format!("JSON 非法: {e}")),
    };
    if input.not_after <= input.not_before {
        return err(req, 400, "not_after 必须大于 not_before");
    }
    let pk = match decode_pub(&input.short_pub_b64) {
        Ok(v) => v,
        Err(e) => return err(req, 400, &e),
    };

    // 证书负载 64B：magic / 版本 / 短钥公钥 / 生效期 / 保留
    let cert = sign_leaf(sk, pk, input.not_before, input.not_after);

    reply(
        req,
        200,
        json!({ "cert": cert, "short_pub": hex(&pk), "not_before": input.not_before, "not_after": input.not_after }),
    );
}

/// 生成一对新的短钥并当场用长钥签证书。短私钥只经隧道返回一次，由服务器落盘。
fn handle_leaf_gen(mut req: tiny_http::Request, sk: &SigningKey) {
    let mut body = String::new();
    let _ = req.as_reader().read_to_string(&mut body);
    let input: LeafGenReq = serde_json::from_str(&body).unwrap_or(LeafGenReq { days: None });
    let days = input.days.unwrap_or(30).clamp(1, 3650);

    let mut seed = [0u8; 32];
    if getrandom::getrandom(&mut seed).is_err() {
        return err(req, 500, "随机数生成失败");
    }
    let short = SigningKey::from_bytes(&seed);
    let pk = short.verifying_key().to_bytes();
    let nb = now_secs().saturating_sub(60);
    let na = now_secs().saturating_add(days.saturating_mul(86400));
    let cert = sign_leaf(sk, pk, nb, na);

    reply(
        req,
        200,
        json!({
            "short_key_b64": STANDARD_NO_PAD.encode(seed),
            "short_pub": hex(&pk),
            "cert": cert,
            "not_before": nb,
            "not_after": na,
        }),
    );
}

fn main() {
    let cfg_path = std::env::var("SGSP_SIGNER_CONFIG")
        .ok()
        .or_else(|| std::env::args().nth(1))
        .unwrap_or_else(|| "signer.json".to_string());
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

    let key_dir = PathBuf::from(&cfg.key_dir);
    let sk = match fs::read(key_dir.join("master.key")) {
        Ok(b) if b.len() == 32 => {
            let mut seed = [0u8; 32];
            seed.copy_from_slice(&b);
            SigningKey::from_bytes(&seed)
        }
        Ok(b) => {
            eprintln!("master.key 长度应为 32 字节，实际 {}", b.len());
            std::process::exit(2);
        }
        Err(e) => {
            eprintln!("读取 master.key 失败: {e}");
            std::process::exit(2);
        }
    };
    let vk: VerifyingKey = sk.verifying_key();
    let pub_hex = hex(&vk.to_bytes());

    let server = match Server::http(&cfg.listen) {
        Ok(s) => s,
        Err(e) => {
            eprintln!("监听 {} 失败: {e}", cfg.listen);
            std::process::exit(2);
        }
    };

    eprintln!("sgsp-signer 已启动: {}  前缀 {}  公钥 {}", cfg.listen, cfg.prefix, pub_hex);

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
            (Method::Post, "/issue") => handle_issue(req, &sk),
            (Method::Post, "/leaf") => handle_leaf(req, &sk),
            (Method::Post, "/leaf/gen") => handle_leaf_gen(req, &sk),
            (Method::Get, "/health") => reply(
                req,
                200,
                json!({ "ok": true, "service": "sgsp-signer", "pub": pub_hex }),
            ),
            (Method::Get, "/pub") => reply(req, 200, json!({ "pub": pub_hex })),
            _ => err(req, 404, "not found"),
        }
    }
}
