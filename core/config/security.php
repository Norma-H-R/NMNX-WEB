<?php

declare(strict_types=1);

/**
 * 安全检测配置 —— 全模块**唯一的阈值来源**
 *
 * 本文件属于 core（纯 API 后端）。
 * 用途：安全模块的每一个可调项都在这里。中间件与检测器**不写死任何数字**。
 *
 * ## 为什么阈值必须集中
 *
 * 安全阈值是**要按线上情况反复调**的东西（今天放宽、明天收紧）。
 * 散在五个中间件里的魔数，调一次要翻五处，而且必然漏掉一处 ——
 * 那种"一半生效"的防护比没有更危险：你以为拦住了，其实没有。
 *
 * ## 上线前怎么调
 *
 * 改这里 + 改 `.env` 即可，**不用碰中间件代码**。
 * 每一个开关默认值都是"**保守但不会误伤正常业务**"。
 *
 * ⚠️ 本模块的中间件**默认不挂在任何路由上**（见 `bootstrap/app.php` 的别名注册）。
 *    对外启用时要按 `docs/security-module.md` 的清单逐条挂 ——
 *    尤其是 `block_suspicious_input`，它**会对正常请求做正则匹配**，
 *    上线前必须先用真实流量验一遍，否则可能把带特殊字符的正常内容拦掉。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/security-module.md
 */

return [

    /*
    |--------------------------------------------------------------------------
    | 安全响应头
    |--------------------------------------------------------------------------
    |
    | 纯 API 后端也要发这些头 —— 浏览器在**同一个源**下打开接口（或将来有
    | 任何同域页面）时会读它们。
    |
    | ⚠️ **这里刻意不发 CSP**（`Content-Security-Policy`）：
    |    纯 JSON 接口的响应体不会被浏览器当页面解析，CSP 对它没有意义；
    |    而一旦将来把静态页/文档挂到同一域下，一条写错的 CSP 会**静默拦掉**
    |    页面自己的脚本（表现为"白屏但接口正常"，极难查）。
    |    需要 CSP 时应当是**静态资源那一层**的事，不是 API 的事。
    */
    'headers' => [
        'enabled' => env('SECURITY_HEADERS_ENABLED', true),

        // 禁止被嵌进 iframe（防点击劫持）。纯 API 没人嵌，但加上无害且挡住了将来误用
        'x_frame_options' => env('SECURITY_X_FRAME_OPTIONS', 'DENY'),

        // 禁止浏览器"猜"类型（防把上传的 HTML 当页面执行）
        'x_content_type_options' => 'nosniff',

        // 不把完整 URL 带给第三方（URL 里可能有查询参数）
        'referrer_policy' => env('SECURITY_REFERRER_POLICY', 'no-referrer'),

        // 关掉用不到的危险特性
        'permissions_policy' => env('SECURITY_PERMISSIONS_POLICY', 'geolocation=(), microphone=(), camera=()'),

        /*
         * HSTS（强制 HTTPS）。
         *
         * ⚠️ **默认关闭**，而且**只应在确切知道全站已有 HTTPS 时才开**：
         *    这个头一旦被浏览器记住，在它过期之前**该域名下的 HTTP 会被硬拒**。
         *    在本地/内网开着它，会让"http://192.168.x.x"直接打不开 ——
         *    这是那种"改了配置之后连排查入口都没了"的坑。
         */
        'hsts' => [
            'enabled' => env('SECURITY_HSTS_ENABLED', false),
            'max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
            'include_subdomains' => env('SECURITY_HSTS_SUBDOMAINS', true),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 请求体大小上限
    |--------------------------------------------------------------------------
    |
    | ⚠️ 它拦的是**已经进到应用层**的请求。
    |    `php.ini` 的 `post_max_size` / `upload_max_filesize` 更早生效，
    |    两者要协调：这里比 PHP 小才有意义（PHP 先拦掉就轮不到这层）。
    |
    | 默认 2 MB：JSON 接口（登录、发帖、评论）远用不到这么多。
    | **附件上传**走的是 multipart，它另有 `config/upload.php` 的上限，
    | 所以上传路由**不要挂这个中间件**（否则 20MB 的图片会被 2MB 拦掉）。
    */
    'max_body_kb' => (int) env('SECURITY_MAX_BODY_KB', 2048),

    /*
    |--------------------------------------------------------------------------
    | IP 黑白名单
    |--------------------------------------------------------------------------
    |
    | 两边的用途完全不同：
    |   · **黑名单**是应急手段（有人在打你，先封掉）；
    |   · **白名单**是给后台/管理接口用的（"只有公司出口 IP 能进后台管理"）。
    |
    | ⚠️ 白名单**默认关闭且默认为空**：一旦配错（比如把自己的 IP 写错），
    |    结果是**所有人都进不来**，包括你。所以它只应由 `SECURITY_IP_ALLOWLIST`
    |    显式打开，且**不要用在登录接口上**（那等于把账号密码换成 IP 当凭证）。
    |
    | 支持写法：
    |   · 单个 IP：`203.0.113.7`
    |   · CIDR：`203.0.113.0/24`（IPv4）与 `2001:db8::/32`（IPv6）
    */
    'ip' => [
        'blocklist' => array_filter(explode(',', (string) env('SECURITY_IP_BLOCKLIST', ''))),
        'allowlist_enabled' => env('SECURITY_IP_ALLOWLIST_ENABLED', false),
        'allowlist' => array_filter(explode(',', (string) env('SECURITY_IP_ALLOWLIST', ''))),

        /*
         * ⚠️ 代理头要不要信 ——**默认不信**，这是刻意的。
         *
         * 如果直接读 `X-Forwarded-For`，那么**任何人**只要加一个这个头
         * 就能伪装成任意 IP（包括白名单里的那个）—— 防护会原地失效。
         * 只有当应用**确实在反向代理后面**（Nginx / 网关）时才打开，
         * 而且要配合 `TrustProxies` 中间件一起配（见 `bootstrap/app.php`）。
         */
        'trust_proxy_headers' => env('SECURITY_TRUST_PROXY_HEADERS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | 可疑输入检测
    |--------------------------------------------------------------------------
    |
    | 按**参数名**与**参数值**两组规则扫描。命中就拦（429/422 见下）。
    |
    | ⚠️ 这一块是**双刃剑**，上线前必须用真实流量验：
    |    · 扫描对象**只有字符串**（数组/文件不扫，避免把上传与批量接口拦掉）；
    |    · 只扫 `query` 与 `body`，**不扫 header** —— header 里
    |      `User-Agent` 本来就带各种奇怪的符号，扫它必然误伤；
    |    · 公告/文章正文是 HTML，里面**天然带 `<script>` 字样**（富文本编辑器的
    |      代码块、文档示例）。所以**正文类字段名默认在白名单里**（见下），
    |      否则运营一发技术文章就被自己拦掉 —— 那种事故很典型。
    */
    'input' => [
        'enabled' => env('SECURITY_INPUT_GUARD_ENABLED', true),

        /*
         * 这些字段名**跳过值扫描**（仍然扫参数名）。
         * 它们是"本来就可以含 HTML/代码"的正文类字段。
         */
        'allow_fields' => [
            'body_html', 'body_md', 'body', 'content', 'note', 'description',
            'excerpt', 'bio', 'comment', 'reply', 'message',
        ],

        /*
         * 参数名黑名单：出现就拦。
         * 这些名字**正常业务不会用**，而攻击工具与扫描器会成批带上。
         */
        'blocked_keys' => [
            'union', 'select', 'insert', 'update', 'delete', 'drop', 'alter',
            'script', 'iframe', 'eval', 'assert', 'system', 'exec', 'shell_exec',
            'passthru', 'phpinfo', 'base64_decode',
        ],

        /*
         * 参数值里的可疑模式（**用 pcre 定界符，注意转义**）。
         *
         * 每一条都是"正常文本里几乎不会出现、而攻击载荷里几乎一定有"的形状：
         *   · SQL 注释与联合查询
         *   · 路径穿越（`../` 与其编码形式）
         *   · 空字节截断
         *   · 常见 XSS 触发片段
         */
        'patterns' => [
            '/(\%27)|(\')|(\-\-)|(\%23)|(#)/' => '疑似 SQL 注入（注释符 / 引号）',
            '/\b(union\s+select|select\s+.+\s+from)\b/i' => '疑似 SQL 联合查询',
            '/(\.\.\/|\.\.\\\\|%2e%2e%2f)/i' => '疑似路径穿越',
            '/(%00|\x00)/' => '疑似空字节截断',
            '/<\s*script[^>]*>/i' => '疑似 XSS（script 标签）',
            '/javascript\s*:/i' => '疑似 XSS（协议）',
            '/on(error|load|click|mouseover)\s*=/i' => '疑似 XSS（事件属性）',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 恶意 User-Agent
    |--------------------------------------------------------------------------
    |
    | ⚠️ **不是"UA 里有关键字就拦"的粗规则** —— 那样会误伤（比如
    |    `python-requests` 是正经的 SDK 用户）。这里只拦**公认的扫描器/攻击工具**，
    |    并且**只对写接口建议启用**（读接口被扫一遍不构成损害）。
    |
    | 空 UA 单独处理：正常浏览器与 SDK 都会带 UA，**空 UA 基本只有工具**。
    | 但有些健康检查也不带 UA，所以它是个开关而不是硬规则。
    */
    'user_agent' => [
        'enabled' => env('SECURITY_UA_GUARD_ENABLED', true),
        'block_empty' => env('SECURITY_UA_BLOCK_EMPTY', false),
        'blocklist' => [
            'sqlmap', 'nikto', 'nmap', 'masscan', 'acunetix', 'nessus',
            'netsparker', 'w3af', 'havij', 'zgrab', 'dirbuster', 'gobuster',
            'wpscan', 'hydra', 'metasploit', 'curl/7.0', 'zgrab/0',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 登录爆破检测
    |--------------------------------------------------------------------------
    |
    | 与 Laravel 自带的 `throttle:` 限流**互补而不是重复**：
    |   · `throttle` 按"账号 + IP"限次数，是**均匀**的防护；
    |   · 这里是**失败计数**：连续失败到阈值就临时锁住这个"账号 + IP"组合。
    |
    | 为什么两者都要：限流挡不住"慢速爆破"（每分钟 1 次、换个 IP 继续），
    | 而失败计数能把"同一组合连续失败"这件事本身识别出来。
    |
    | ⚠️ 锁定范围是 **账号 + IP 的组合**，不是单看账号 ——
    |    单看账号的话，攻击者可以用错密码把**别人的账号**锁死（拒绝服务）。
    */
    'bruteforce' => [
        'enabled' => env('SECURITY_BRUTEFORCE_ENABLED', true),

        /** 允许的连续失败次数（超过就锁） */
        'max_attempts' => (int) env('SECURITY_BRUTEFORCE_MAX', 5),

        /** 计数窗口与锁定时长（秒）。默认 10 分钟内失败 5 次 → 锁 10 分钟 */
        'decay_seconds' => (int) env('SECURITY_BRUTEFORCE_DECAY', 600),
        'lock_seconds' => (int) env('SECURITY_BRUTEFORCE_LOCK', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | 命中之后的响应
    |--------------------------------------------------------------------------
    |
    | ⚠️ **默认一律给 403 + 通用文案**，不回具体命中了哪条规则。
    |    理由：把规则名字回给攻击者，等于**给他一份绕过指南**
    |    （"哦，原来只拦 union select，那我换大小写/换编码"）。
    |    具体原因**只进日志**。
    */
    'response' => [
        'code' => env('SECURITY_BLOCK_CODE', 'SYS_FORBIDDEN'),

        /** 是否把拦截原因写进 Laravel 日志（**建议一直开着**，否则出问题无从查） */
        'log' => env('SECURITY_LOG_BLOCKED', true),
    ],

];
