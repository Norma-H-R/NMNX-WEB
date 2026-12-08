//! SGSP 桥接层公共库
//!
//! - `code`   激活码格式、Ed25519 签名与校验
//! - `layout` 共享内存的字节布局常量
//! - `shm`    Windows 共享内存映射封装
//! - `keys`   内置主公钥等常量
//! - `util`   杂项工具

pub mod code;
pub mod keys;
pub mod layout;
pub mod shm;
pub mod util;

pub use code::{CodeError, License, Runtime, Verdict};
pub use layout::*;

/// 桥接层布局版本，改动结构体布局时必须 +1
pub const LAYOUT_VERSION: u16 = 1;
/// 库版本，展示用
pub const VERSION: &str = env!("CARGO_PKG_VERSION");
