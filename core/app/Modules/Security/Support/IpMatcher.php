<?php

declare(strict_types=1);

/**
 * IpMatcher —— IP 与 CIDR 网段的匹配（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：给 IP 黑白名单提供判定。支持单个 IP 与 CIDR（IPv4 与 IPv6）。
 * 谁在调：`SecurityService`（黑白名单）、将来审计模块查"某段 IP 的操作"。
 *
 * ## 为什么不直接用 `filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_...)`
 *
 * 那个只能判**单个** IP 相不相等，CIDR（`203.0.113.0/24`）判不了。
 * 而运维配白名单时几乎一定会写网段（"我们公司出口是这一段"）——
 * 不支持 CIDR 的白名单等于逼人把 256 个 IP 全列一遍。
 *
 * ## 做法：把两个 IP 都转成二进制，比前缀
 *
 *   `inet_pton()` 把 IPv4 转成 4 字节、IPv6 转成 16 字节；
 *   然后逐字节比对前 `mask` 位。比"转成整数"稳 ——
 *   PHP 的整数在 32 位平台上是 32 位的，IPv4 的最高位地址会溢出；
 *   而二进制串比较不受平台字长影响。
 *
 * ⚠️ **IPv4 与 IPv6 不能互相匹配**（`203.0.113.7` 不会匹配 `::ffff:203.0.113.7`）。
 *    这是**刻意的**：混着比会让人以为"配了一个网段就全包住了"，
 *    而实际上漏了一半。要覆盖就两条都配。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/security-module.md
 */

namespace App\Modules\Security\Support;

final class IpMatcher
{
    /**
     * 这个 IP 是否落在给定的规则列表里（任意一条命中即算命中）。
     *
     * 用法：
     *   IpMatcher::matches('203.0.113.7', ['10.0.0.0/8', '203.0.113.7']);   // true
     *   IpMatcher::matches('198.51.100.1', ['10.0.0.0/8']);                  // false
     *
     * 边界/注意：
     *   · `$ip` 不是合法 IP 时**返回 false**（不是抛异常）——
     *     这个函数在中间件里被调用，不该因为一个畸形的 IP 让整个请求 500。
     *     非法 IP 该由"是不是可信来源"那一步去处理，不是这里。
     *   · 规则列表里的**空串会被忽略**（配置从 `.env` 来，末尾逗号会产生空项）。
     *
     * @param  string  $ip  待判定的 IP
     * @param  list<string>  $rules  规则列表（单个 IP 或 CIDR）
     * @return bool  命中任意一条返回 true
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public static function matches(string $ip, array $rules): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        foreach ($rules as $rule) {
            $rule = trim($rule);

            if ($rule === '') {
                continue;
            }

            if (self::matchesOne($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 单个规则是否匹配。
     *
     * @param  string  $ip  已确认合法的 IP
     * @param  string  $rule  单个 IP 或 CIDR
     * @return bool  匹配返回 true
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private static function matchesOne(string $ip, string $rule): bool
    {
        // 不带 `/` 就是精确匹配 —— 走字符串比，不用转二进制
        if (! str_contains($rule, '/')) {
            return $ip === $rule;
        }

        [$subnet, $maskRaw] = explode('/', $rule, 2);

        if (filter_var($subnet, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $mask = filter_var($maskRaw, FILTER_VALIDATE_INT);

        if ($mask === false) {
            return false;
        }

        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);

        // 一个 IPv4 一个 IPv6 → 永不相交（见文件头的说明）
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = strlen($ipBin) * 8;

        // mask 越界视为非法规则（0 是合法的 —— 它表示"全网匹配"，虽然没人会这么配）
        if ($mask < 0 || $mask > $bits) {
            return false;
        }

        return self::samePrefix($ipBin, $subnetBin, $mask);
    }

    /**
     * 两个二进制 IP 的前 `$mask` 位是否相同。
     *
     * 做法：把掩码拆成"整字节"与"剩余位"两段 ——
     *   比如 /20 = 前 2 个整字节（16 位）+ 又 4 位。
     *   整字节直接 `substr` 比，剩余位用位运算把低位清掉再比。
     *
     * 边界/注意：
     *   · `$mask` 为 0 时前 0 位相同 ——**任何 IP 都匹配**（数学上正确，配置上危险）；
     *   · 剩余位为 0 时**不要**做位运算 ——`chr(0xFF) << 0` 之类的移位
     *     在边界上容易写出"永远相等"或"永远不等"的 bug，直接跳过更清楚。
     *
     * @param  string  $a  二进制 IP
     * @param  string  $b  二进制 IP
     * @param  int  $mask  前缀位数
     * @return bool  前 $mask 位相同返回 true
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private static function samePrefix(string $a, string $b, int $mask): bool
    {
        $wholeBytes = intdiv($mask, 8);
        $restBits = $mask % 8;

        if ($wholeBytes > 0 && substr($a, 0, $wholeBytes) !== substr($b, 0, $wholeBytes)) {
            return false;
        }

        if ($restBits === 0) {
            return true;
        }

        // 取下一个字节，把不参与比较的低位清掉
        $byteA = ord($a[$wholeBytes] ?? "\0");
        $byteB = ord($b[$wholeBytes] ?? "\0");
        $keep = 0xFF << (8 - $restBits) & 0xFF;

        return ($byteA & $keep) === ($byteB & $keep);
    }
}
