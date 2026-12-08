//! 内置密钥。
//!
//! `master.pub` 在构建时被整个读进二进制；私钥 `master.key` 只由 `sgsp-keygen` 使用，
//! 绝不能随 DLL 一起分发。

use crate::code::VerifyingKey;

/// 主公钥（32 字节 Ed25519）。重新生成密钥后需重新编译 DLL。
pub const MASTER_PUBKEY: [u8; 32] = *include_bytes!("../../../keys/master.pub");

/// 取得内置公钥对象。
pub fn verifying_key() -> VerifyingKey {
    VerifyingKey::from_bytes(&MASTER_PUBKEY).expect("内置公钥非法（keys/master.pub 损坏）")
}
