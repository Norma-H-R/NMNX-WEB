<?php

declare(strict_types=1);

/**
 * EnforceIpRules —— IP 黑白名单（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：黑名单命中即拦；白名单启用时只放行名单内的 IP。
 * 谁在调：**默认不挂任何路由**。
 *
 * ## 建议的挂法（两条规则分得很开）
 *
 *   · **黑名单**：适合挂成**全局** —— 它在应急时最有用（有人在打你，
 *     配一行环境变量就把他挡在门外，不用改代码、不用发版）；
 *   · **白名单**：适合只挂在**后台管理**那一组上（"只有公司出口能进后台"），
 *     ⚠️ **绝不要挂在登录接口上** —— 那等于把"账号密码"换成"你的 IP"当凭证，
 *     而且手机切网、家里断网重拨都会变 IP，运营第二天就进不去了。
 *
 * ## ⚠️ 读 IP 的方式决定了这套防护有没有用
 *
 *   默认**不信** `X-Forwarded-For`（见 `SecurityService::clientIp()`）。
 *   直接信它的话，任何人加一个这个头就能伪装成白名单里的 IP ——
 *   防护原地失效，而且**从代码上看不出来**（中间件看起来好好的）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     config/security.php 的 ip 段
 */

namespace App\Modules\Security\Http\Middleware;

use App\Modules\Security\Services\SecurityService;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceIpRules
{
    /**
     * 构造：注入安全服务。
     *
     * @param  \App\Modules\Security\Services\SecurityService  $security  安全服务
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function __construct(private readonly SecurityService $security) {}

    /**
     * 处理请求。
     *
     * 用法：
     *   // 黑名单：全局
     *   $middleware->append(\App\Modules\Security\Http\Middleware\EnforceIpRules::class);
     *   // 白名单：只挂后台那一组（并在配置里打开 allowlist_enabled）
     *   Route::middleware('security.ip')->group(...);
     *
     * 边界/注意：
     *   1. **黑名单先判**：黑名单是"明确的拒绝"，白名单是"允许范围" ——
     *      一个 IP 同时出现在两边时，**拒绝优先**（宁可错拒，不可错放）；
     *   2. 白名单未启用 / 名单为空时**不拦**（配了个空名单就拒掉所有人，
     *      那是配置事故而不是安全）；
     *   3. 命中原因进日志，对外只给通用文案（与其它安全中间件一致）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next  下一个处理者
     * @return \Symfony\Component\HttpFoundation\Response  响应
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  黑名单命中或不在白名单（403）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function handle(Request $request, Closure $next): Response
    {
        $ip = $this->security->clientIp($request);

        // ① 黑名单：拒绝优先（见边界第 1 条）
        if ($this->security->isBlockedIp($ip)) {
            $this->security->logBlock($request, 'IP 命中黑名单：'.$ip, 'ip');

            throw new ApiException(ErrorCode::SYS_FORBIDDEN, '当前来源不被允许');
        }

        // ② 白名单：未启用或为空时不拦
        if (! $this->security->passesAllowlist($ip)) {
            $this->security->logBlock($request, 'IP 不在白名单：'.($ip === '' ? '(取不到)' : $ip), 'ip');

            throw new ApiException(ErrorCode::SYS_FORBIDDEN, '当前来源不被允许');
        }

        return $next($request);
    }
}
