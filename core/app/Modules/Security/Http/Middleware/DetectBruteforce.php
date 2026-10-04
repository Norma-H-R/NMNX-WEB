<?php

declare(strict_types=1);

/**
 * DetectBruteforce —— 登录爆破检测（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：登录接口进控制器之前，先看"这个账号 + 这个 IP"是不是已经被锁了。
 * 谁在调：**默认不挂任何路由**。要启用就挂在登录路由上：
 *         `->middleware(['throttle:admin-login', 'security.bruteforce'])`
 *
 * ## 与 `throttle:` 限流**互补，不是重复**
 *
 *   | | `throttle:` | 本中间件 |
 *   |---|---|---|
 *   | 依据 | **请求次数**（不管成不成功） | **失败次数**（成功会清零） |
 *   | 形状 | 均匀限速 | 连续失败到阈值就锁 |
 *   | 挡什么 | 高频试探 | **慢速爆破**（每分钟 1 次那种，限流看不出来） |
 *
 *   两者都要：只靠限流挡不住慢速爆破；只靠失败计数挡不住"广撒网试用户名的"高频请求。
 *
 * ## ⚠️ 锁定的粒度是"账号 + IP 组合"，不是单看账号
 *
 *   单看账号会有一个**很严重的副作用**：攻击者拿错密码去撞，
 *   就能把**别人的账号**锁死（拒绝服务）——
 *   他不需要知道密码，只要知道用户名。
 *   加上 IP 之后，"锁"只落在攻击者自己那条线上。
 *
 * ## 与 `SecurityService::bruteforceKey()` 的关系
 *
 *   key 的构造放在服务里（**只有一处**）——中间件在这里读、登录控制器在那边写，
 *   两边必须算出**同一个 key**，否则计数永远为 0（而且不会有任何报错）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     config/security.php 的 bruteforce 段
 * @todo    启用时**必须同时**在登录控制器里调 `SecurityService::recordLoginFailure()`
 *          —— 只挂这个中间件而不记录失败，它永远不会锁（这一条写在类注释里，
 *          因为它是"挂上了但完全不生效"的典型）
 */

namespace App\Modules\Security\Http\Middleware;

use App\Modules\Security\Services\SecurityService;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class DetectBruteforce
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
     *   Route::post('/login', ...)->middleware('security.bruteforce');
     *   // 中间件从路由参数取场景名，默认进站（member）：
     *   Route::post('/admin/login', ...)->middleware('security.bruteforce:admin');
     *
     * 边界/注意：
     *   1. **只判"要不要拦"，不在这里计失败** —— 登录是否失败要等控制器
     *      真正验完密码才知道，中间件在 `$next` 之前拿不到答案。
     *      所以计失败是**登录控制器**的责任（见类注释的 @todo，
     *      这是"挂上了却不生效"最容易发生的地方）；
     *   2. **账号优先取 `username`，其次 `email`，再其次 `phone`** ——
     *      后台用 username，前台用手机/邮箱，三种都可能；
     *      取不到就退化成"只按 IP 计"（仍比不设防好）；
     *   3. 被锁返回 **429**（不是 403）：这是"你太频繁了，过一会儿再来"，
     *      与"你的请求有问题"是两回事，客户端该按重试处理。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next  下一个处理者
     * @param  string  $scope  场景（`member` / `admin`），由路由参数传入
     * @return \Symfony\Component\HttpFoundation\Response  响应
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  已被锁定（429）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function handle(Request $request, Closure $next, string $scope = 'member'): Response
    {
        if (config('security.bruteforce.enabled') !== true) {
            return $next($request);
        }

        $ip = $this->security->clientIp($request);
        $account = $this->accountOf($request);

        $key = $this->security->bruteforceKey($scope, $ip, $account);
        $maxAttempts = (int) config('security.bruteforce.max_attempts', 5);

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);

            $this->security->logBlock($request, '账号连续失败已锁定，剩余 '.$seconds.' 秒', 'bruteforce');

            throw new ApiException(
                ErrorCode::SYS_RATE_LIMITED,
                '失败次数过多，请 '.ceil($seconds / 60).' 分钟后再试',
            );
        }

        return $next($request);
    }

    /**
     * 从请求里取"用于计数的账号"。
     *
     * 边界/注意：
     *   取不到时返回空串（而不是 null）——`bruteforceKey()` 内部会把它哈希成
     *   一个固定值，于是退化成"只按 IP 计数"。这是**有意的降级**：
     *   宁可防护弱一点，也不该因为"账号字段叫别的名字"就让整个检测失效。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return string  账号（取不到为空串）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function accountOf(Request $request): string
    {
        foreach (['username', 'email', 'phone'] as $field) {
            $value = $request->input($field);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }
}
