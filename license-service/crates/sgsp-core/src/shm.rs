//! Windows 共享内存映射封装（不依赖 windows-sys，直接声明 kernel32 导出）。

#![cfg(windows)]

use core::ffi::c_void;
use core::ptr;
use core::sync::atomic::{AtomicU32, AtomicU64};

type Handle = *mut c_void;
const INVALID_HANDLE: Handle = usize::MAX as Handle;

const PAGE_READWRITE: u32 = 0x04;
const FILE_MAP_ALL_ACCESS: u32 = 0x000F_001F;
const ERROR_ALREADY_EXISTS: u32 = 183;
const PROCESS_QUERY_LIMITED_INFORMATION: u32 = 0x1000;

#[link(name = "kernel32")]
extern "system" {
    fn CreateFileMappingW(
        h: Handle,
        sa: *const c_void,
        protect: u32,
        hi: u32,
        lo: u32,
        name: *const u16,
    ) -> Handle;
    #[allow(dead_code)]
    fn OpenFileMappingW(access: u32, inherit: i32, name: *const u16) -> Handle;
    fn MapViewOfFile(h: Handle, access: u32, hi: u32, lo: u32, len: usize) -> *mut c_void;
    fn UnmapViewOfFile(p: *const c_void) -> i32;
    fn CloseHandle(h: Handle) -> i32;
    fn OpenProcess(access: u32, inherit: i32, pid: u32) -> Handle;
    fn GetCurrentProcessId() -> u32;
    fn GetTickCount64() -> u64;
    fn GetLastError() -> u32;
}

fn wide(s: &str) -> Vec<u16> {
    s.encode_utf16().chain(core::iter::once(0)).collect()
}

fn full_name(name: &str) -> String {
    if name.contains('\\') {
        name.to_string()
    } else {
        format!("Local\\{}", name)
    }
}

fn map_view(h: Handle, name: String, size: usize, created: bool) -> Result<Mapping, u32> {
    let p = unsafe { MapViewOfFile(h, FILE_MAP_ALL_ACCESS, 0, 0, 0) };
    if p.is_null() {
        let e = last_error();
        unsafe { CloseHandle(h) };
        return Err(e);
    }
    Ok(Mapping {
        ptr: p as *mut u8,
        size,
        created,
        name,
        handle: h,
    })
}

/// 当前进程 PID。
pub fn current_pid() -> u32 {
    unsafe { GetCurrentProcessId() }
}

/// 进程启动至今的毫秒数。
pub fn tick_ms() -> u64 {
    unsafe { GetTickCount64() }
}

/// 判断 PID 是否仍存活。
pub fn pid_alive(pid: u32) -> bool {
    if pid == 0 {
        return false;
    }
    let h = unsafe { OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, 0, pid) };
    if h.is_null() || h == INVALID_HANDLE {
        return false;
    }
    unsafe { CloseHandle(h) };
    true
}

/// 最近一次系统调用失败的错误码。
pub fn last_error() -> u32 {
    unsafe { GetLastError() }
}

/// 一块共享内存映射视图。
pub struct Mapping {
    ptr: *mut u8,
    size: usize,
    created: bool,
    name: String,
    handle: Handle,
}

unsafe impl Send for Mapping {}
unsafe impl Sync for Mapping {}

impl Mapping {
    /// 创建或打开同名共享内存并映射。
    ///
    /// 名称不含反斜杠时会自动加 `Local\` 前缀（同会话可见）。
    pub fn open_or_create(name: &str, size: usize) -> Result<Mapping, u32> {
        let full = full_name(name);
        let w = wide(&full);
        let h = unsafe {
            CreateFileMappingW(
                INVALID_HANDLE,
                ptr::null(),
                PAGE_READWRITE,
                (size >> 32) as u32,
                (size & 0xFFFF_FFFF) as u32,
                w.as_ptr(),
            )
        };
        let err = last_error();
        if h.is_null() || h == INVALID_HANDLE {
            return Err(if err == 0 { 0 } else { err });
        }
        let created = err != ERROR_ALREADY_EXISTS;
        match map_view(h, full, size, created) {
            Ok(m) => Ok(m),
            Err(e) => Err(e),
        }
    }

    /// 只打开已存在的共享内存，不创建。不存在时返回错误码。
    pub fn open_existing(name: &str, size: usize) -> Result<Mapping, u32> {
        let full = full_name(name);
        let w = wide(&full);
        let h = unsafe { OpenFileMappingW(FILE_MAP_ALL_ACCESS, 0, w.as_ptr()) };
        if h.is_null() || h == INVALID_HANDLE {
            return Err(last_error());
        }
        map_view(h, full, size, false)
    }

    pub fn size(&self) -> usize {
        self.size
    }

    /// 本次调用是否是创建者（而非打开已存在的对象）。
    pub fn created(&self) -> bool {
        self.created
    }

    pub fn name(&self) -> &str {
        &self.name
    }

    #[inline]
    fn at<T>(&self, off: usize) -> *const T {
        debug_assert!(off + core::mem::size_of::<T>() <= self.size);
        unsafe { self.ptr.add(off) as *const T }
    }

    #[inline]
    fn at_mut<T>(&self, off: usize) -> *mut T {
        debug_assert!(off + core::mem::size_of::<T>() <= self.size);
        unsafe { self.ptr.add(off) as *mut T }
    }

    #[inline]
    pub fn rd_u8(&self, off: usize) -> u8 {
        unsafe { ptr::read_unaligned(self.at::<u8>(off)) }
    }
    #[inline]
    pub fn rd_u16(&self, off: usize) -> u16 {
        unsafe { ptr::read_unaligned(self.at::<u16>(off)) }
    }
    #[inline]
    pub fn rd_u32(&self, off: usize) -> u32 {
        unsafe { ptr::read_unaligned(self.at::<u32>(off)) }
    }
    #[inline]
    pub fn rd_i32(&self, off: usize) -> i32 {
        unsafe { ptr::read_unaligned(self.at::<i32>(off)) }
    }
    #[inline]
    pub fn rd_u64(&self, off: usize) -> u64 {
        unsafe { ptr::read_unaligned(self.at::<u64>(off)) }
    }
    #[inline]
    pub fn rd_f64(&self, off: usize) -> f64 {
        f64::from_bits(self.rd_u64(off))
    }

    #[inline]
    pub fn wr_u8(&self, off: usize, v: u8) {
        unsafe { ptr::write_unaligned(self.at_mut::<u8>(off), v) }
    }
    #[inline]
    pub fn wr_u16(&self, off: usize, v: u16) {
        unsafe { ptr::write_unaligned(self.at_mut::<u16>(off), v) }
    }
    #[inline]
    pub fn wr_u32(&self, off: usize, v: u32) {
        unsafe { ptr::write_unaligned(self.at_mut::<u32>(off), v) }
    }
    #[inline]
    pub fn wr_i32(&self, off: usize, v: i32) {
        unsafe { ptr::write_unaligned(self.at_mut::<i32>(off), v) }
    }
    #[inline]
    pub fn wr_u64(&self, off: usize, v: u64) {
        unsafe { ptr::write_unaligned(self.at_mut::<u64>(off), v) }
    }
    #[inline]
    pub fn wr_f64(&self, off: usize, v: f64) {
        self.wr_u64(off, v.to_bits())
    }

    /// 读取定长字节区。
    pub fn rd_bytes(&self, off: usize, dst: &mut [u8]) {
        debug_assert!(off + dst.len() <= self.size);
        unsafe { ptr::copy_nonoverlapping(self.ptr.add(off), dst.as_mut_ptr(), dst.len()) }
    }

    /// 写入定长字节区，源长度超出时截断。
    pub fn wr_bytes(&self, off: usize, src: &[u8]) {
        let n = src.len().min(self.size.saturating_sub(off));
        debug_assert!(off + n <= self.size);
        unsafe { ptr::copy_nonoverlapping(src.as_ptr(), self.ptr.add(off), n) }
    }

    /// 取得指定偏移处的原子 u32 视图（用于 seqlock 计数）。
    ///
    /// # Safety
    /// 偏移必须 4 字节对齐且位于视图内，调用方需保证不与其他非原子写重叠。
    #[inline]
    pub fn atomic_u32(&self, off: usize) -> &AtomicU32 {
        debug_assert_eq!(off % 4, 0);
        unsafe { AtomicU32::from_ptr(self.at_mut::<u32>(off)) }
    }

    /// 取得指定偏移处的原子 u64 视图（用于槽位位图）。
    #[inline]
    pub fn atomic_u64(&self, off: usize) -> &AtomicU64 {
        debug_assert_eq!(off % 8, 0);
        unsafe { AtomicU64::from_ptr(self.at_mut::<u64>(off)) }
    }
}

impl Drop for Mapping {
    fn drop(&mut self) {
        unsafe {
            UnmapViewOfFile(self.ptr as *const c_void);
            CloseHandle(self.handle);
        }
    }
}

/// seqlock 写入：进入时计数+1（变奇数），写完再+1（回偶数）。
pub fn seq_begin(seq: &AtomicU32) {
    use core::sync::atomic::Ordering;
    seq.fetch_add(1, Ordering::Release);
}

pub fn seq_end(seq: &AtomicU32) {
    use core::sync::atomic::Ordering;
    seq.fetch_add(1, Ordering::Release);
}

/// seqlock 读取，最多重试 `retries` 次。成功返回 true。
pub fn seq_read<T>(seq: &AtomicU32, retries: usize, mut f: impl FnMut() -> T) -> Option<T> {
    use core::sync::atomic::Ordering;
    for _ in 0..retries {
        let a = seq.load(Ordering::Acquire);
        if a & 1 != 0 {
            core::hint::spin_loop();
            continue;
        }
        let v = f();
        let b = seq.load(Ordering::Acquire);
        if a == b {
            return Some(v);
        }
    }
    None
}
