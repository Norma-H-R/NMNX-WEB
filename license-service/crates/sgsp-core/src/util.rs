//! 杂项工具。

/// FNV-1a 32 位哈希，用于把任意字符串压成稳定标识。
pub fn fnv1a32(data: &[u8]) -> u32 {
    let mut h: u32 = 0x811c_9dc5;
    for b in data {
        h ^= *b as u32;
        h = h.wrapping_mul(0x0100_0193);
    }
    h
}

/// 取以 0 结尾的定长字节数组中的有效部分（按 UTF-8 宽松解码）。
pub fn cstr(buf: &[u8]) -> &str {
    let end = buf.iter().position(|b| *b == 0).unwrap_or(buf.len());
    core::str::from_utf8(&buf[..end]).unwrap_or("")
}

/// 把字符串写入定长数组，超长截断，剩余补 0。截断点回退到 UTF-8 边界。
pub fn put_str(dst: &mut [u8], s: &str) {
    dst.fill(0);
    let bytes = s.as_bytes();
    let n = bytes.len().min(dst.len().saturating_sub(1));
    let mut cut = n;
    while cut > 0 && !s.is_char_boundary(cut) {
        cut -= 1;
    }
    dst[..cut].copy_from_slice(&bytes[..cut]);
}

/// 把字符串写入定长数组，**占满整个宽度**（不预留结尾 0），超出截断。
/// 用于 payload 里本来就按定长解析的字段（如经纪商 12 字节），
/// 这样 12 个字符的名字不会被静默截成 11 个。
pub fn put_fixed(dst: &mut [u8], s: &str) {
    dst.fill(0);
    let bytes = s.as_bytes();
    let mut cut = bytes.len().min(dst.len());
    while cut > 0 && !s.is_char_boundary(cut) {
        cut -= 1;
    }
    dst[..cut].copy_from_slice(&bytes[..cut]);
}

/// 定长数组转大写字符串（只处理 ASCII）。
pub fn cstr_upper(buf: &[u8]) -> String {
    cstr(buf).to_ascii_uppercase()
}

/// 大小写不敏感的"公司名前缀匹配"。
pub fn company_matches(company: &str, want: &str) -> bool {
    let c = company.trim().to_ascii_uppercase();
    let w = want.trim().to_ascii_uppercase();
    !w.is_empty() && c.starts_with(&w)
}

/// 公历日期转 Unix 天数（Howard Hinnant 算法，1970-01-01 为 0）。
pub fn days_from_civil(y: i64, m: u32, d: u32) -> i64 {
    let y = if m <= 2 { y - 1 } else { y };
    let era = if y >= 0 { y } else { y - 399 } / 400;
    let yoe = y - era * 400;
    let mp = ((m + 9) % 12) as i64;
    let doy = (153 * mp + 2) / 5 + d as i64 - 1;
    let doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    era * 146097 + doe - 719468
}

/// Unix 天数转公历 (年, 月, 日)。
pub fn civil_from_days(z: i64) -> (i64, u32, u32) {
    let z = z + 719468;
    let era = if z >= 0 { z } else { z - 146096 } / 146097;
    let doe = z - era * 146097;
    let yoe = (doe - doe / 1460 + doe / 36524 - doe / 146096) / 365;
    let y = yoe + era * 400;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = (doy - (153 * mp + 2) / 5 + 1) as u32;
    let m = if mp < 10 { mp + 3 } else { mp - 9 } as u32;
    (if m <= 2 { y + 1 } else { y }, m, d)
}

/// 把 Unix 秒格式化成 UTC 日期 `YYYY-MM-DD`。
pub fn fmt_date(ts: u32) -> String {
    let (y, m, d) = civil_from_days(ts as i64 / 86400);
    format!("{:04}-{:02}-{:02}", y, m, d)
}

/// 把 Unix 秒格式化成 UTC 时间 `YYYY-MM-DD HH:MM:SS`。
pub fn fmt_datetime(ts: u32) -> String {
    let days = (ts / 86400) as i64;
    let secs = ts % 86400;
    let (y, m, d) = civil_from_days(days);
    format!(
        "{:04}-{:02}-{:02} {:02}:{:02}:{:02}",
        y,
        m,
        d,
        secs / 3600,
        (secs % 3600) / 60,
        secs % 60
    )
}

/// 解析 `YYYY-MM-DD` 为 Unix 秒（UTC 00:00:00）。`YYYY-MM-DD HH:MM:SS` 亦可。
pub fn parse_date(s: &str) -> Option<u32> {
    let s = s.trim();
    let (date_part, time_part) = match s.split_once(['T', ' ']) {
        Some((a, b)) => (a, Some(b)),
        None => (s, None),
    };
    let mut it = date_part.split('-');
    let y: i64 = it.next()?.parse().ok()?;
    let m: u32 = it.next()?.parse().ok()?;
    let d: u32 = it.next()?.parse().ok()?;
    if !(1..=12).contains(&m) || !(1..=31).contains(&d) {
        return None;
    }
    let mut secs = days_from_civil(y, m, d) * 86400;
    if let Some(t) = time_part {
        let mut tp = t.split(':');
        let hh: i64 = tp.next()?.parse().ok()?;
        let mm: i64 = tp.next().unwrap_or("0").parse().ok()?;
        let ss: i64 = tp.next().unwrap_or("0").parse().ok()?;
        secs += hh * 3600 + mm * 60 + ss;
    }
    if secs < 0 || secs > u32::MAX as i64 {
        return None;
    }
    Some(secs as u32)
}

/// 十六进制输出。
pub fn hex(bytes: &[u8]) -> String {
    let mut s = String::with_capacity(bytes.len() * 2);
    for b in bytes {
        s.push_str(&format!("{:02x}", b));
    }
    s
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn epoch_roundtrip() {
        assert_eq!(days_from_civil(1970, 1, 1), 0);
        assert_eq!(civil_from_days(0), (1970, 1, 1));
        assert_eq!(days_from_civil(2027, 12, 31), 21183);
        assert_eq!(civil_from_days(21183), (2027, 12, 31));
    }

    #[test]
    fn date_parse_and_format() {
        let ts = parse_date("2027-12-31").unwrap();
        assert_eq!(fmt_date(ts), "2027-12-31");
        assert_eq!(parse_date("2027-12-31 12:00:00").unwrap(), ts + 43200);
        assert!(parse_date("2027-13-01").is_none());
    }
}
