//! 激活码格式（v2）
//!
//! 码 = Base64(payload 32B ‖ Ed25519 签名 64B)，定长 96 字节 → 128 个字符，无填充。
//!
//! payload 布局（小端）：
//! ```text
//! off  len 字段
//!   0    2  magic  'S' 'G'
//!   2    1  格式版本 = 2
//!   3    1  产品档位位掩码（0 = 不限）
//!   4    4  授权账户 u32（0 = 不限）
//!   8    4  到期时间 u32 Unix 秒（0 = 永久）
//!  12   12  授权经纪商 ASCII（全 0 = 不限，按前缀忽略大小写匹配）
//!  24    2  产品编号 u16（0 = 不限）
//!  26    1  标志位（bit0 = 演示码）
//!  27    1  保留
//!  28    4  保留
//! ```
//!
//! 签名覆盖完整 32 字节 payload。私钥只存在于 `sgsp-keygen`，DLL 内仅嵌公钥，
//! 因此没有私钥无法伪造出能通过校验的码。

use base64::engine::general_purpose::STANDARD_NO_PAD;
use base64::Engine as _;
pub use ed25519_dalek::{Signature, Signer, SigningKey, VerifyingKey};

pub const PAYLOAD_LEN: usize = 32;
pub const SIG_LEN: usize = 64;
pub const RAW_LEN: usize = PAYLOAD_LEN + SIG_LEN;
pub const TEXT_LEN: usize = 128;
pub const FMT_VERSION: u8 = 2;
pub const MAGIC: [u8; 2] = [b'S', b'G'];

/// 档位：Lv-1
pub const TIER_LV1: u8 = 0x01;
/// 档位：Lv-2
pub const TIER_LV2: u8 = 0x02;
/// 档位：Lv-3
pub const TIER_LV3: u8 = 0x04;
/// 档位：Lv-4
pub const TIER_LV4: u8 = 0x08;
/// 档位：Lv-5
pub const TIER_LV5: u8 = 0x10;
/// 档位：公测
pub const TIER_BETA: u8 = 0x20;
/// 全部档位
pub const TIER_ALL: u8 = 0x3f;

//--- 旧名保留，避免已编译的调用方突然失效（0x01/0x02/0x04 语义不变）
pub const TIER_BASIC: u8 = TIER_LV1;
pub const TIER_PRO: u8 = TIER_LV2;
pub const TIER_ULTIMATE: u8 = TIER_LV3;

/// 档位位 -> 显示名
pub const TIER_NAMES: [(u8, &str); 6] = [
    (TIER_LV1, "Lv-1"),
    (TIER_LV2, "Lv-2"),
    (TIER_LV3, "Lv-3"),
    (TIER_LV4, "Lv-4"),
    (TIER_LV5, "Lv-5"),
    (TIER_BETA, "公测"),
];
/// 标志：演示码
pub const FLAG_DEMO: u8 = 0x01;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum CodeError {
    Empty,
    Length,
    Base64,
    Magic,
    Version,
    Signature,
}

impl CodeError {
    pub fn as_i32(self) -> i32 {
        match self {
            CodeError::Empty => -4,
            CodeError::Length => -4,
            CodeError::Base64 => -4,
            CodeError::Magic => -4,
            CodeError::Version => -4,
            CodeError::Signature => -5,
        }
    }

    pub fn message(self) -> &'static str {
        match self {
            CodeError::Empty => "激活码为空",
            CodeError::Length => "激活码长度不正确（应为 128 个字符）",
            CodeError::Base64 => "激活码含非法字符或编码损坏",
            CodeError::Magic => "激活码标识不匹配，不是本产品的码",
            CodeError::Version => "激活码格式版本不支持",
            CodeError::Signature => "激活码签名校验失败，已损坏或被伪造",
        }
    }
}

/// 解析后的授权内容。
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub struct License {
    pub tier: u8,
    pub login: u32,
    pub expire_at: u32,
    pub broker: [u8; 12],
    pub product: u16,
    pub flags: u8,
}

impl License {
    pub fn is_demo(&self) -> bool {
        self.flags & FLAG_DEMO != 0
    }

    pub fn is_perpetual(&self) -> bool {
        self.expire_at == 0
    }

    pub fn broker_text(&self) -> String {
        crate::util::cstr(&self.broker).to_string()
    }

    pub fn tier_text(&self) -> String {
        if self.tier == 0 {
            return "不限".to_string();
        }
        let mut v = Vec::new();
        for (bit, name) in TIER_NAMES {
            if self.tier & bit != 0 {
                v.push(name.to_string());
            }
        }
        if v.is_empty() {
            format!("未知(0x{:02x})", self.tier)
        } else {
            v.join(" · ")
        }
    }

    pub fn to_payload(&self) -> [u8; PAYLOAD_LEN] {
        let mut b = [0u8; PAYLOAD_LEN];
        b[0..2].copy_from_slice(&MAGIC);
        b[2] = FMT_VERSION;
        b[3] = self.tier;
        b[4..8].copy_from_slice(&self.login.to_le_bytes());
        b[8..12].copy_from_slice(&self.expire_at.to_le_bytes());
        b[12..24].copy_from_slice(&self.broker);
        b[24..26].copy_from_slice(&self.product.to_le_bytes());
        b[26] = self.flags;
        b
    }

    pub fn from_payload(b: &[u8; PAYLOAD_LEN]) -> Result<Self, CodeError> {
        if b[0..2] != MAGIC {
            return Err(CodeError::Magic);
        }
        if b[2] != FMT_VERSION {
            return Err(CodeError::Version);
        }
        let mut broker = [0u8; 12];
        broker.copy_from_slice(&b[12..24]);
        let mut product = [0u8; 2];
        product.copy_from_slice(&b[24..26]);
        Ok(License {
            tier: b[3],
            login: u32::from_le_bytes([b[4], b[5], b[6], b[7]]),
            expire_at: u32::from_le_bytes([b[8], b[9], b[10], b[11]]),
            broker,
            product: u16::from_le_bytes(product),
            flags: b[26],
        })
    }
}

/// 只保留 Base64 字母表内的字符，用户粘贴时带的空格、减号、换行全部丢弃。
pub fn normalize(text: &str) -> String {
    text.chars()
        .filter(|c| c.is_ascii_alphanumeric() || *c == '+' || *c == '/')
        .collect()
}

/// 签发一个激活码。
pub fn issue(sk: &SigningKey, lic: &License) -> String {
    let payload = lic.to_payload();
    let sig: Signature = sk.sign(&payload);
    let mut raw = [0u8; RAW_LEN];
    raw[..PAYLOAD_LEN].copy_from_slice(&payload);
    raw[PAYLOAD_LEN..].copy_from_slice(&sig.to_bytes());
    debug_assert_eq!(STANDARD_NO_PAD.encode(raw).len(), TEXT_LEN);
    STANDARD_NO_PAD.encode(raw)
}

/// 校验并解析激活码。
pub fn parse(text: &str, vk: &VerifyingKey) -> Result<License, CodeError> {
    let norm = normalize(text);
    if norm.is_empty() {
        return Err(CodeError::Empty);
    }
    if norm.len() != TEXT_LEN {
        return Err(CodeError::Length);
    }
    let raw = STANDARD_NO_PAD
        .decode(norm.as_bytes())
        .map_err(|_| CodeError::Base64)?;
    if raw.len() != RAW_LEN {
        return Err(CodeError::Length);
    }
    let mut payload = [0u8; PAYLOAD_LEN];
    payload.copy_from_slice(&raw[..PAYLOAD_LEN]);
    let mut sig_bytes = [0u8; SIG_LEN];
    sig_bytes.copy_from_slice(&raw[PAYLOAD_LEN..]);
    let sig = Signature::from_bytes(&sig_bytes);
    vk.verify_strict(&payload, &sig)
        .map_err(|_| CodeError::Signature)?;
    License::from_payload(&payload)
}

/// 运行环境，用于判断授权是否适用于当前账户。
pub struct Runtime<'a> {
    pub login: u64,
    pub company: &'a str,
    pub product: u16,
    pub tier: u8,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Verdict {
    /// 授权有效
    Ok,
    /// 演示码，功能受限
    Demo,
    /// 已过到期日
    Expired,
    /// 授权账户不符
    LoginMismatch,
    /// 授权经纪商不符
    BrokerMismatch,
    /// 未授权该产品
    ProductMismatch,
    /// 未授权该档位
    TierMismatch,
    /// 无法取得可信时间，不能判断到期
    NoTime,
}

impl Verdict {
    pub fn is_ok(self) -> bool {
        matches!(self, Verdict::Ok | Verdict::Demo)
    }

    pub fn text(self) -> &'static str {
        match self {
            Verdict::Ok => "已授权",
            Verdict::Demo => "演示授权",
            Verdict::Expired => "授权已到期",
            Verdict::LoginMismatch => "授权账户不符",
            Verdict::BrokerMismatch => "授权经纪商不符",
            Verdict::ProductMismatch => "未授权本产品",
            Verdict::TierMismatch => "未授权当前档位",
            Verdict::NoTime => "缺少服务器时间",
        }
    }

    pub fn as_i32(self) -> i32 {
        match self {
            Verdict::Ok | Verdict::Demo => 0,
            Verdict::Expired => -6,
            Verdict::LoginMismatch => -7,
            Verdict::BrokerMismatch => -8,
            Verdict::TierMismatch => -9,
            Verdict::ProductMismatch => -12,
            Verdict::NoTime => -13,
        }
    }
}

/// 判断授权是否适用于当前环境。`now` 必须是券商服务器时间，0 表示不可用。
pub fn judge(lic: &License, rt: &Runtime, now: u32) -> Verdict {
    if lic.login != 0 && lic.login as u64 != rt.login {
        return Verdict::LoginMismatch;
    }
    let broker = lic.broker_text();
    if !broker.trim().is_empty() && !crate::util::company_matches(rt.company, &broker) {
        return Verdict::BrokerMismatch;
    }
    if lic.product != 0 && lic.product != rt.product {
        return Verdict::ProductMismatch;
    }
    if lic.tier != 0 && (lic.tier & rt.tier) == 0 {
        return Verdict::TierMismatch;
    }
    if lic.expire_at != 0 {
        if now == 0 {
            return Verdict::NoTime;
        }
        if now > lic.expire_at {
            return Verdict::Expired;
        }
    }
    if lic.is_demo() {
        return Verdict::Demo;
    }
    Verdict::Ok
}

/// 剩余天数，永久返回 0。
pub fn days_left(lic: &License, now: u32) -> i32 {
    if lic.expire_at == 0 {
        return 0;
    }
    if now == 0 || now >= lic.expire_at {
        return 0;
    }
    ((lic.expire_at - now) / 86400) as i32
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::util::put_str;

    fn keypair() -> (SigningKey, VerifyingKey) {
        let seed = [7u8; 32];
        let sk = SigningKey::from_bytes(&seed);
        let vk = sk.verifying_key();
        (sk, vk)
    }

    fn sample() -> License {
        let mut lic = License {
            tier: TIER_PRO,
            login: 51234567,
            expire_at: 1_893_456_000,
            broker: [0u8; 12],
            product: 1,
            flags: 0,
        };
        put_str(&mut lic.broker, "ICMarkets");
        lic
    }

    #[test]
    fn roundtrip() {
        let (sk, vk) = keypair();
        let lic = sample();
        let text = issue(&sk, &lic);
        assert_eq!(text.len(), TEXT_LEN);
        let back = parse(&text, &vk).unwrap();
        assert_eq!(back, lic);
    }

    #[test]
    fn broker_full_width() {
        let (sk, vk) = keypair();
        let mut lic = License::default();
        crate::util::put_fixed(&mut lic.broker, "ABCDEFGHIJKL");
        let back = parse(&issue(&sk, &lic), &vk).unwrap();
        assert_eq!(back.broker_text(), "ABCDEFGHIJKL");
    }

    #[test]
    fn tamper_detected() {
        let (sk, vk) = keypair();
        let text = issue(&sk, &sample());
        let mut chars: Vec<char> = text.chars().collect();
        chars[5] = if chars[5] == 'A' { 'B' } else { 'A' };
        let bad: String = chars.into_iter().collect();
        assert!(matches!(parse(&bad, &vk), Err(CodeError::Signature)));
    }

    #[test]
    fn normalize_accepts_grouped() {
        let (sk, vk) = keypair();
        let text = issue(&sk, &sample());
        let grouped: String = text
            .chars()
            .enumerate()
            .map(|(i, c)| if i > 0 && i % 16 == 0 { format!("-{}", c) } else { c.to_string() })
            .collect();
        assert!(parse(&grouped, &vk).is_ok());
    }

    #[test]
    fn wildcards() {
        let (sk, vk) = keypair();
        let lic = License::default();
        let text = issue(&sk, &lic);
        let back = parse(&text, &vk).unwrap();
        let rt = Runtime {
            login: 1,
            company: "Anything Ltd",
            product: 9,
            tier: TIER_BASIC,
        };
        assert_eq!(judge(&back, &rt, 0), Verdict::Ok);
        assert_eq!(days_left(&back, 1_700_000_000), 0);
    }

    #[test]
    fn judges() {
        let lic = sample();
        let ok = Runtime {
            login: 51234567,
            company: "ICMarketsSC Ltd",
            product: 1,
            tier: TIER_PRO,
        };
        assert_eq!(judge(&lic, &ok, 1_800_000_000), Verdict::Ok);
        assert_eq!(judge(&lic, &ok, 1_900_000_000), Verdict::Expired);
        assert_eq!(judge(&lic, &ok, 0), Verdict::NoTime);

        let bad_login = Runtime { login: 1, ..ok };
        assert_eq!(judge(&lic, &bad_login, 1_800_000_000), Verdict::LoginMismatch);
    }
}
