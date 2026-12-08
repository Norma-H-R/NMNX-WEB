//! 共享内存字节布局。
//!
//! 整块 64 KB，前 512 字节为头部，之后是 64 个 256 字节的实例槽位。
//! 所有多字节字段均为小端。任何读写方都必须走 seqlock 协议（见 `shm`）。

/// 默认共享内存名称（不带 `Local\` 前缀时由实现补上）
pub const SHM_NAME_DEFAULT: &str = "sgsp-nmnx";
/// 整块大小
pub const SHM_SIZE: usize = 64 * 1024;
/// 槽位数量
pub const SLOT_CAP: usize = 64;
/// 单个槽位大小
pub const SLOT_SIZE: usize = 256;
/// 头部大小
pub const HEADER_SIZE: usize = 512;
/// 槽位区起点
pub const SLOT_BASE: usize = HEADER_SIZE;
/// 槽位完整性校验字节数
pub const SLOT_TAG_LEN: usize = 8;

// ---------------------------------------------------------------- 头部
/// 'SGSP' 的小端 u32
pub const MAGIC: u32 = 0x5053_4753;
/// u16 布局版本
pub const H_LAYOUT: usize = 4;
/// u16 槽位容量
pub const H_CAP: usize = 6;
/// u32 头部 seqlock 计数
pub const H_SEQ: usize = 8;
/// u64 槽位占用位图
pub const H_USED: usize = 16;
/// u32 激活码来源：0 无 / 1 EA / 2 管理软件
pub const H_CODE_SRC: usize = 24;
/// u32 激活码长度
pub const H_CODE_LEN: usize = 28;
/// u32 激活码写入时间（Unix 秒）
pub const H_CODE_TS: usize = 32;
/// u32 冲突标志：1 = 两侧码不一致
pub const H_CONFLICT: usize = 36;
/// 激活码文本，UTF-8 / ASCII
pub const H_CODE: usize = 40;
/// 激活码缓冲区上限
pub const H_CODE_CAP: usize = 160;

// ---------------------------------------------------------------- 槽位
/// u32 状态：0 空 / 1 占用 / 2 已回收
pub const S_STATE: usize = 0;
/// u32 终端进程 PID
pub const S_PID: usize = 4;
/// u32 槽位 seqlock 计数
pub const S_SEQ: usize = 8;
/// u32 最近一次心跳（Unix 秒，服务器时间）
pub const S_LAST_SEEN: usize = 12;
/// u64 账户号
pub const S_LOGIN: usize = 16;
/// 服务器名，ASCII
pub const S_SERVER: usize = 24;
pub const S_SERVER_LEN: usize = 32;
/// 经纪商公司名，UTF-8
pub const S_COMPANY: usize = 56;
pub const S_COMPANY_LEN: usize = 40;
/// f64 结余
pub const S_BALANCE: usize = 96;
/// f64 净值
pub const S_EQUITY: usize = 104;
/// f64 已用保证金
pub const S_MARGIN: usize = 112;
/// f64 可用保证金
pub const S_FREE_MARGIN: usize = 120;
/// f64 浮动盈亏
pub const S_PROFIT: usize = 128;
/// 账户货币，ASCII
pub const S_CURRENCY: usize = 136;
pub const S_CURRENCY_LEN: usize = 8;
/// i32 持仓数量
pub const S_POSITIONS: usize = 144;
/// i32 挂单数量
pub const S_ORDERS: usize = 148;
/// u32 服务器时间（Unix 秒）
pub const S_SRV_TIME: usize = 152;
/// u32 EA 版本（major<<16 | minor<<8 | patch）
pub const S_EA_VER: usize = 156;
/// u16 产品编号
pub const S_PRODUCT: usize = 160;
/// u8 当前 EA 要求的档位
pub const S_TIER_REQ: usize = 162;
/// u8 是否美分账户
pub const S_IS_CENT: usize = 163;
/// u8 授权状态，见 `MODE_*`
pub const S_MODE: usize = 164;
/// u8 当前生效码的来源
pub const S_CODE_SRC: usize = 165;
/// u8 授权档位
pub const S_TIER: usize = 166;
/// u8 保留标志
pub const S_FLAGS: usize = 167;
/// i32 最近一次判定结果码
pub const S_RESULT: usize = 168;
/// i32 剩余天数（永久为 0）
pub const S_DAYS_LEFT: usize = 172;
/// u32 终端 build 号
pub const S_BUILD: usize = 176;
/// u32 授权账户
pub const S_LOGIN_AUTH: usize = 180;
/// u32 授权到期（Unix 秒，0 永久）
pub const S_EXPIRE: usize = 184;
/// 授权经纪商，ASCII
pub const S_BROKER_AUTH: usize = 188;
pub const S_BROKER_AUTH_LEN: usize = 12;
/// u16 挂载图表数
pub const S_CHARTS: usize = 200;
/// 完整性校验
pub const S_TAG: usize = 204;

// ---------------------------------------------------------------- 状态码
/// 未授权（无码）
pub const MODE_NONE: u8 = 0;
/// 演示授权
pub const MODE_DEMO: u8 = 1;
/// 正式授权
pub const MODE_FULL: u8 = 2;
/// 已过期
pub const MODE_EXPIRED: u8 = 3;
/// 与当前账户/经纪商/产品不符
pub const MODE_MISMATCH: u8 = 4;
/// EA 与管理软件写入的码冲突
pub const MODE_CONFLICT: u8 = 5;
/// 激活码本身非法
pub const MODE_BADCODE: u8 = 6;

/// 码来源：无
pub const SRC_NONE: u8 = 0;
/// 码来源：EA 面板输入
pub const SRC_EA: u8 = 1;
/// 码来源：管理软件
pub const SRC_MANAGER: u8 = 2;

// ---------------------------------------------------------------- 返回码
pub const RC_OK: i32 = 0;
pub const RC_NOINIT: i32 = -1;
pub const RC_ARG: i32 = -2;
pub const RC_SHM: i32 = -3;
pub const RC_CODEFMT: i32 = -4;
pub const RC_SIG: i32 = -5;
pub const RC_EXPIRED: i32 = -6;
pub const RC_LOGIN: i32 = -7;
pub const RC_BROKER: i32 = -8;
pub const RC_TIER: i32 = -9;
pub const RC_CONFLICT: i32 = -10;
pub const RC_FULL: i32 = -11;
pub const RC_PRODUCT: i32 = -12;
pub const RC_TIME: i32 = -13;
pub const RC_PANIC: i32 = -99;

/// 第 `i` 个槽位的起始偏移。
pub const fn slot_off(i: usize) -> usize {
    SLOT_BASE + i * SLOT_SIZE
}

/// 空闲槽位超过这个秒数仍未心跳即视为死槽
pub const SLOT_STALE_SECS: u32 = 90;
