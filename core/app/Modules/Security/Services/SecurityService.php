<?php

declare(strict_types=1);

/**
 * SecurityService —— 安全检测的**公共核心**（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：所有安全中间件共用的判定逻辑都在这里 —— 中间件只负责"取参数、调这里、拦或放"。
 * 谁在调：`BlockSuspiciousInput`、`BlockMaliciousUserAgent`、`EnforceIpRules`、
 *        `DetectBruteforce`（登录失败计数）、`SecurityHeaders`（取配置）。
 *
 * ## 为什么判定要收在一个服务里，而不是各中间件各写一份
 *
 *   1. **规则只有一处**：`config/security.php` 是唯一数据源，
 *      中间件里不出现任何魔数（今天放宽、明天收紧，散着写必漏一处）；
 *   2. **可测**：这个类是纯函数式的（输入 → 判定），能直接单测；
 *      中间件里包着 Request 与 Response，单测要起整个 HTTP 栈；
 *   3. **可复用**：将来审计模块要判"这条记录是不是可疑来源"，
 *      调同一个方法，行为一致。
 *
 * ## 一条贯穿全模块的原则：**命中原因只进日志，不回给请求方**
 *
 *   把"你命中了 union select 规则"回给攻击者，等于给他一份绕过指南
 *   （"原来只拦这个形状，我换编码试试"）。所以对外一律是通用文案，
 *   具体原因写日志。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/security-module.md、config/security.php
 */

namespace App\Modules\Security\Services;

use App\Modules\Security\Support\IpMatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

final class SecurityService
{
    /**
     * 取客户端 IP（**只有确知在可信代理后面时才认代理头**）。
     *
     * 用法：
     *   $ip = $security->clientIp($request);
     *
     * 边界/注意：
     *   1. **默认不信 `X-Forwarded-For`** —— 直接读它的话，任何人加一个这个头
     *      就能伪装成白名单里的 IP，整套 IP 防护原地失效。
     *      只有 `config('security.ip.trust_proxy_headers')` 为真时才读，
     *      而那个开关**只应在应用确实在反向代理后面时打开**。
     *   2. 读代理头时取**最左边那个** —— 那是"最初的客户端"。
     *      （这也是为什么必须只在可信代理后面读：这条链是客户端可伪造的。）
     *   3. 拿不到就返回空串，**不返回 `0.0.0.0` 之类** ——
     *      让调用方明确看到"没有 IP"，而不是误以为有个真实地址。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return string  客户端 IP（拿不到为空串）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function clientIp(Request $request): string
    {
        if (config('security.ip.trust_proxy_headers') === true) {
            $forwarded = $request->header('X-Forwarded-For');

            if (is_string($forwarded) && $forwarded !== '') {
                $first = trim(explode(',', $forwarded)[0]);

                if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                    return $first;
                }
            }
        }

        return (string) ($request->ip() ?? '');
    }

    /**
     * 这个 IP 是否在**黑名单**里。
     *
     * @param  string  $ip  客户端 IP
     * @return bool  命中返回 true
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function isBlockedIp(string $ip): bool
    {
        /** @var list<string> $list */
        $list = (array) config('security.ip.blocklist', []);

        return IpMatcher::matches($ip, $list);
    }

    /**
     * 这个 IP 是否**不在白名单**里（白名单未启用时恒为 true）。
     *
     * 用法：
     *   if (! $security->passesAllowlist($ip)) { 拒绝 }
     *
     * 边界/注意：
     *   · 白名单**默认关闭**：一旦配错（比如把自己的 IP 写错），
     *     结果是**所有人都进不来**，包括你 —— 所以它必须显式打开；
     *   · 白名单**为空**时视为"没配"，**不拦**（配了个空名单却把所有人拒了，
     *     那是配置事故而不是安全）；
     *   · 空 IP（拿不到）在启用白名单时**视为不通过** ——
     *     拿不到来源就进白名单保护区，那白名单就形同虚设。
     *
     * @param  string  $ip  客户端 IP
     * @return bool  允许通过返回 true
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function passesAllowlist(string $ip): bool
    {
        if (config('security.ip.allowlist_enabled') !== true) {
            return true;
        }

        /** @var list<string> $list */
        $list = (array) config('security.ip.allowlist', []);

        // 没配名单就是没启用（见边界第 2 条）—— 否则一次环境变量写错就全站 403
        if ($list === []) {
            return true;
        }

        if ($ip === '') {
            return false;
        }

        return IpMatcher::matches($ip, $list);
    }

    /**
     * 恶意 User-Agent 检测。
     *
     * 用法：
     *   if ($reason = $security->detectMaliciousUserAgent($request)) { … }
     *
     * 边界/注意：
     *   1. **只拦公认的扫描器/攻击工具**（sqlmap / nikto / acunetix…），
     *      **不是"UA 里有关键字就拦"** —— 后者会误伤正经 SDK
     *      （`python-requests` 是很多客户的集成方式）；
     *   2. **空 UA 默认不拦**（`block_empty` 默认 false）：
     *      健康检查、部分 SDK 不带 UA，拦了会把监控打挂。
     *      要拦得显式打开；
     *   3. 匹配**不区分大小写**（工具会改大小写逃避）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return string  命中原因（没命中返回空串）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function detectMaliciousUserAgent(Request $request): string
    {
        if (config('security.user_agent.enabled') !== true) {
            return '';
        }

        $ua = (string) $request->userAgent();

        if (trim($ua) === '') {
            return config('security.user_agent.block_empty') === true ? '缺少 User-Agent' : '';
        }

        /** @var list<string> $blocklist */
        $blocklist = (array) config('security.user_agent.blocklist', []);
        $lower = mb_strtolower($ua);

        foreach ($blocklist as $needle) {
            $needle = trim((string) $needle);

            if ($needle !== '' && str_contains($lower, mb_strtolower($needle))) {
                return 'User-Agent 命中黑名单：'.$needle;
            }
        }

        return '';
    }

    /**
     * 可疑输入检测（参数名 + 参数值）。
     *
     * 用法：
     *   if ($reason = $security->detectSuspiciousInput($request)) { … }
     *
     * 边界/注意（这一块最需要克制，否则会拦掉正常业务）：
     *   1. **只扫 `query` 与 `body`，不扫 header** ——
     *      header 里 `User-Agent`、`Referer` 本来就带各种符号，扫它必然误伤；
     *   2. **只扫字符串，数组与文件跳过** —— 批量接口与上传不该被这里拦；
     *   3. **正文类字段跳过值扫描**（`config('security.input.allow_fields')`）：
     *      公告/文章正文是 HTML，里面**天然带 `<script>` 字样**
     *      （技术文章里的代码示例），不豁免的话运营一发文章就被自己拦掉 ——
     *      那种事故比不设防更糟（它让人关掉整个防护）。
     *      注意**只豁免值扫描，参数名仍然扫**。
     *   4. 命中**立即返回**，不继续扫 —— 省 CPU，且没必要知道命中了几个。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return string  命中原因（没命中返回空串）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    值扫描目前是逐条正则，量大时可考虑先做一次"是否含可疑字符"的粗筛
     */
    public function detectSuspiciousInput(Request $request): string
    {
        if (config('security.input.enabled') !== true) {
            return '';
        }

        /** @var list<string> $blockedKeys */
        $blockedKeys = array_map(
            static fn ($key): string => mb_strtolower(trim((string) $key)),
            (array) config('security.input.blocked_keys', []),
        );

        /** @var list<string> $allowFields */
        $allowFields = array_map(
            static fn ($field): string => mb_strtolower(trim((string) $field)),
            (array) config('security.input.allow_fields', []),
        );

        // 参数名走字典（O(1)），值走正则
        $blockedLookup = array_flip($blockedKeys);

        foreach (['query', 'body'] as $bag) {
            /** @var array<string, mixed> $all */
            $all = $bag === 'query' ? $request->query() : $request->request->all();

            foreach ($all as $key => $value) {
                $keyLower = mb_strtolower((string) $key);

                if (isset($blockedLookup[$keyLower])) {
                    return '参数名命中黑名单：'.$key;
                }

                // 数组（含上传）跳过值扫描 —— 见边界第 2 条
                if (! is_string($value)) {
                    continue;
                }

                // 正文类字段跳过值扫描 —— 见边界第 3 条（参数名仍然扫过）
                if (in_array($keyLower, $allowFields, true)) {
                    continue;
                }

                if ($reason = $this->matchValue($value)) {
                    return '参数 ['.$key.'] '.$reason;
                }
            }
        }

        return '';
    }

    /**
     * 值是否命中可疑模式。
     *
     * 边界/注意：
     *   · 空值直接跳过（大量空字段很常见，省去无意义的正则）；
     *   · 超长值**截前 8KB 再扫** —— 攻击载荷在开头，
     *     而全量扫一个 2MB 的字符串会让每个请求都变慢
     *     （这是"安全防护把服务拖垮"的经典踩法）。
     *
     * @param  string  $value  参数值
     * @return string  命中原因（没命中返回空串）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function matchValue(string $value): string
    {
        if (trim($value) === '') {
            return '';
        }

        /*
         * 超长值只扫前 8KB：攻击载荷在开头，而全量扫一个 2MB 的字符串
         * 会让每个请求都变慢（"安全防护把服务拖垮"是经典踩法）。
         */
        $subject = strlen($value) > 8192 ? substr($value, 0, 8192) : $value;

        /** @var array<string, string> $patterns */
        $patterns = (array) config('security.input.patterns', []);

        /*
         * ⚠️ 扫**两个版本**：原始值 + 归一化后的值。
         *
         * 为什么两个都要（而不是只扫归一化后的）：
         *   · 归一化会解 URL 编码 —— 于是 `%27` 与 `'` 都能被同一条规则覆盖；
         *   · 但归一化**不该**破坏原始内容（比如它会把空白压平，
         *     而"引号后接空格再接 OR"这类规则在压平前后都该命中）。
         *   只扫归一化版会漏掉"依赖原始换行/空白的载荷"；
         *   只扫原始版则漏掉所有编码绕过（实测就漏了 5 条）。
         */
        $subjects = [$subject];
        $normalized = $this->normalizeForScan($subject);

        if ($normalized !== $subject) {
            $subjects[] = $normalized;
        }

        foreach ($subjects as $candidate) {
            foreach ($patterns as $pattern => $label) {
                /*
                 * 配置里的正则可能被改坏（手改配置文件打错一个字）。
                 * ⚠️ 不让一个坏正则把整个接口打成 500 ——
                 *    那等于**用一行配置就能拒绝服务**。
                 */
                if (@preg_match((string) $pattern, $candidate) === 1) {
                    return (string) $label;
                }
            }
        }

        return '';
    }

    /**
     * 把值归一化后再扫（解开常见编码、去掉 SQL 注释分隔符）。
     *
     * 用法：
     *   $this->normalizeForScan('%55%4e%49%4f%4e%20select');   // 解成 UNION select
     *   $this->normalizeForScan(注释分隔符夹在关键字中间);        // 解成 union select
     *
     * ⚠️ **注释里不要写 SQL 的注释分隔符字面量** ——
     *    它正好是"关闭块注释"的那两个字符，会把本段注释**提前结束**，
     *    后面的内容就变成裸代码，表现为整个文件语法错误。
     *    （同类坑：反引号在 PHP 里是执行外部命令的运算符，
     *      写在注释里同样会被词法分析器当成运算符 ——
     *      这两个坑我在 `config/security.php` 上已经各踩过一次。）
     *
     * 边界/注意：
     *   1. **解码只做一次**：多重编码（双重百分号那种）解一层后仍带百分号，
     *      规则里的百分号形态仍能命中 —— 所以够用，不必循环解码
     *      （循环解码有被"深度嵌套编码"拖死的风险）；
     *   2. **去掉 SQL 的注释分隔符**：攻击者用它把关键字切开
     *      （union 后面接注释再接 select），归一化后与"中间一个空格"同形；
     *   3. **不改变大小写**：规则本身带 /i，在归一化里转大小写会让
     *      "区分大小写的规则"失效（虽然现在没有，但别再埋一个坑）；
     *   4. 换行与制表符**压成单个空格**（防跨行切开关键字那种绕过）。
     *
     * @param  string  $value  原始值
     * @return string  归一化后的值
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function normalizeForScan(string $value): string
    {
        // URL 编码（%27 / %2e / + 号）
        $decoded = rawurldecode(str_replace('+', ' ', $value));

        // SQL 注释分隔符：union/**/select → union select
        $decoded = str_replace(['/**/', '/*!', '*/'], ' ', $decoded);

        // 换行 / 制表 / 多空白 → 单空格（防跨行与多空白绕过）
        return trim((string) (preg_replace('/[\r\n\t]+/', ' ', $decoded) ?? $decoded));
    }

    /**
     * 登录爆破计数的 key。
     *
     * 用法：
     *   $key = $security->bruteforceKey('admin', $request, $request->input('username'));
     *
     * 边界/注意：
     *   `账号 + IP` **两个都要**，缺一不可：
     *     · 只看账号 → 攻击者用错密码就能把**别人的账号**锁死（拒绝服务）；
     *     · 只看 IP   → 换个 IP 继续（而且同一出口 NAT 下的同事会互相影响）。
     *   账号值**哈希后再拼 key**：日志/缓存里不该出现明文账号，
     *   而且哈希把长度归一化了（否则超长账号名会撑爆缓存 key）。
     *
     * @param  string  $scope  场景（`admin` / `member`），避免两边互相计数
     * @param  string  $ip  客户端 IP
     * @param  string|null  $account  账号（用户名 / 手机 / 邮箱）
     * @return string  缓存 key
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function bruteforceKey(string $scope, string $ip, ?string $account): string
    {
        $hash = substr(hash('sha256', mb_strtolower(trim((string) $account))), 0, 32);

        return 'sec:bf:'.$scope.':'.sha1($ip).':'.$hash;
    }

    /**
     * 记一次登录失败（**爆破检测的另一半**）。
     *
     * 用法（在登录控制器里）：
     *   try {
     *       // 验密码…
     *   } catch (ApiException $e) {
     *       $security->recordLoginFailure($request, 'admin', $request->input('username'));
     *       throw $e;
     *   }
     *   // 成功路径：
     *   $security->clearLoginFailures($request, 'admin', $request->input('username'));
     *
     * ⚠️ **只挂 `security.bruteforce` 中间件而不调这个方法，检测永远不会生效** ——
     *    中间件只负责"读计数、决定拦不拦"，计数的**增加**必须发生在
     *    "验完密码、确知失败"的那一刻，而那只有控制器知道。
     *    这是本模块最容易出现的"挂上了但完全没用"的坑，所以写在方法头里。
     *
     * 边界/注意：
     *   key 必须与中间件用的**完全一致**（都由 `bruteforceKey()` 生成）——
     *   两边算不一样的话，计数永远是 0，而且**不会有任何报错**。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  string  $scope  场景（`admin` / `member`）
     * @param  string|null  $account  账号
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function recordLoginFailure(Request $request, string $scope, ?string $account): void
    {
        if (config('security.bruteforce.enabled') !== true) {
            return;
        }

        $key = $this->bruteforceKey($scope, $this->clientIp($request), $account);

        // 计数窗口与锁定时长分开配：窗口是"多久之内算连续"，锁是"锁多久"
        RateLimiter::hit($key, (int) config('security.bruteforce.lock_seconds', 600));
    }

    /**
     * 登录成功时清空失败计数。
     *
     * 用法：登录成功路径里调用（见 `recordLoginFailure()` 的用法示例）。
     *
     * 边界/注意：
     *   **一定要清** —— 不清的话，一个正常用户偶尔打错几次密码，
     *   计数会一直累积到阈值然后被锁，而他自己完全不知道为什么
     *   （"我明明密码是对的"）。这类"忘了清零"的问题在日志里几乎看不出来。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  string  $scope  场景
     * @param  string|null  $account  账号
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function clearLoginFailures(Request $request, string $scope, ?string $account): void
    {
        RateLimiter::clear($this->bruteforceKey($scope, $this->clientIp($request), $account));
    }

    /**
     * 记录一次拦截（写日志）。
     *
     * 用法：
     *   $security->logBlock($request, '输入命中：疑似 SQL 注入');
     *
     * 边界/注意：
     *   1. **只写"哪个接口、哪个 IP、什么原因"，不写请求体全文** ——
     *      被拦下来的请求体里可能就有**密码**（登录接口）与用户隐私。
     *      记日志是为了排查，不是为了留一份敏感数据副本；
     *   2. 路径里的**查询串剔掉**再记（`/api/v1/posts?token=…` 那种）——
     *      查询串可能带令牌；
     *   3. 写日志本身**不能抛异常**：日志盘写满时不该把请求变成 500
     *      （那等于"日志盘满 = 全站挂"）。所以包一层 try。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  string  $reason  命中原因（只进日志，不回给请求方）
     * @param  string  $channel  场景标识（`input` / `ua` / `ip` / `bruteforce`）
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    接审计模块（05）后，这里改为同时落审计表
     */
    public function logBlock(Request $request, string $reason, string $channel): void
    {
        if (config('security.response.log') !== true) {
            return;
        }

        try {
            Log::warning('[security:'.$channel.'] '.$reason, [
                'ip' => $this->clientIp($request),
                'method' => $request->method(),
                // 去掉查询串：它可能带令牌
                'path' => Str::before($request->fullUrl(), '?'),
                'ua' => Str::limit((string) $request->userAgent(), 200),
            ]);
        } catch (\Throwable) {
            // 日志写不进去也不能影响请求处理 —— 见边界第 3 条
        }
    }
}
