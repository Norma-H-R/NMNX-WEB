<?php

declare(strict_types=1);

/**
 * SecurityHeaders —— 给响应加安全头（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：在响应上加 `X-Frame-Options` / `X-Content-Type-Options` 等安全头。
 * 谁在调：**默认不挂任何路由**。要启用就挂成全局中间件
 *        （`$middleware->append(...)`）—— 它对所有响应有效且**不改请求行为**，
 *        是这套里最没有副作用的一个，适合第一个启用。
 *
 * ## 为什么纯 API 也要发这些头
 *
 *   接口本身返回 JSON，浏览器不会把它当页面解析 —— 但**同一个域下**将来会有页面
 *   （文档、静态页、管理端入口），而那些头是**按域生效**的。
 *   等到那时候再加，就要回头排查"是不是页面自己的脚本被拦了"，
 *   不如一开始就把基线立好。
 *
 * ## ⚠️ 这里刻意不发 CSP
 *
 *   `Content-Security-Policy` 对 JSON 响应没有意义（响应体不会被当页面解析），
 *   而**写错会静默拦掉同域页面的脚本** —— 表现为"白屏但接口全正常"，
 *   是最难查的那类故障。要加 CSP 应当在**静态资源那一层**加，不是 API。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     config/security.php 的 headers 段
 */

namespace App\Modules\Security\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    /**
     * 处理请求。
     *
     * 用法：
     *   // 全局启用（推荐，且它不挑路由）
     *   $middleware->append(\App\Modules\Security\Http\Middleware\SecurityHeaders::class);
     *
     * 边界/注意：
     *   1. **逐个 `header()` 而不是拼一个大字符串** —— 将来某一条要按环境关掉时，
     *      改动最小；
     *   2. **不覆盖已有的同名头**（`$response->headers->has()` 判断）：
     *      控制器或反向代理可能已经设了更精确的值，中间件不该把它盖掉；
     *   3. HSTS **默认关闭**（见配置注释）：它一旦被浏览器记住，
     *      在过期前该域名的 HTTP 会被硬拒 —— 在本地/内网开着会让排查入口都没了。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next  下一个处理者
     * @return \Symfony\Component\HttpFoundation\Response  响应（已加安全头）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (config('security.headers.enabled') !== true) {
            return $response;
        }

        $headers = $response->headers;

        // 防点击劫持：禁止被嵌进 iframe
        $this->setIfAbsent($headers, 'X-Frame-Options', (string) config('security.headers.x_frame_options', 'DENY'));

        // 防类型嗅探：不让浏览器把上传的 HTML 当页面执行
        $this->setIfAbsent($headers, 'X-Content-Type-Options', (string) config('security.headers.x_content_type_options', 'nosniff'));

        // 不把完整 URL 带给第三方（URL 的查询串里可能有东西）
        $this->setIfAbsent($headers, 'Referrer-Policy', (string) config('security.headers.referrer_policy', 'no-referrer'));

        // 关掉用不到的危险特性
        $permissions = (string) config('security.headers.permissions_policy', '');

        if ($permissions !== '') {
            $this->setIfAbsent($headers, 'Permissions-Policy', $permissions);
        }

        // HSTS：默认关闭（原因见类注释与配置注释）
        if (config('security.headers.hsts.enabled') === true && $request->isSecure()) {
            $value = 'max-age='.(int) config('security.headers.hsts.max_age', 31536000);

            if (config('security.headers.hsts.include_subdomains') === true) {
                $value .= '; includeSubDomains';
            }

            $this->setIfAbsent($headers, 'Strict-Transport-Security', $value);
        }

        return $response;
    }

    /**
     * 只在没有这个头时才设（不覆盖别人设过的更精确值）。
     *
     * @param  \Symfony\Component\HttpFoundation\ResponseHeaderBag  $headers  响应头袋
     * @param  string  $name  头名
     * @param  string  $value  头值
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function setIfAbsent(object $headers, string $name, string $value): void
    {
        if ($value === '' || $headers->has($name)) {
            return;
        }

        $headers->set($name, $value);
    }
}
