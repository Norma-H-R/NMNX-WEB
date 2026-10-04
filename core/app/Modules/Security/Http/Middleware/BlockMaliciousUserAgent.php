<?php

declare(strict_types=1);

/**
 * BlockMaliciousUserAgent —— 拦截扫描器与攻击工具的 UA（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：`sqlmap` / `nikto` / `acunetix` 这类工具都带着**固定的 UA 特征**，
 *      在这里按名单拦掉，省掉后面所有处理的开销。
 * 谁在调：**默认不挂任何路由**。
 *
 * ## 建议的挂法：只挂**写接口**，不挂读接口
 *
 *   理由：读接口被扫一遍**不构成损害**（扫的是公开内容），
 *   而写接口被扫可能留下垃圾数据。全站挂还会误伤一类正常流量 ——
 *   **监控探针**（很多探针不带 UA 或用奇怪的自定义 UA）。
 *
 * ## ⚠️ 这一条**不是**主要的防护，是"降噪"
 *
 *   改一个 UA 太容易了（`curl -A "Mozilla/5.0"`），所以**不能把它当安全边界**。
 *   它的价值是：把**没伪装的**批量扫描挡在日志之外，
 *   让真正的攻击（伪装过的）在日志里更显眼。真正的防护在认证、权限与限流上。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     config/security.php 的 user_agent 段
 */

namespace App\Modules\Security\Http\Middleware;

use App\Modules\Security\Services\SecurityService;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BlockMaliciousUserAgent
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
     *   Route::middleware('security.ua')->group(function () {
     *       Route::post('/comments', ...);
     *   });
     *
     * 边界/注意：
     *   1. 空 UA **默认放行**（`block_empty` 关闭）——
     *      健康检查与部分 SDK 不带 UA，拦了会把监控打挂；
     *   2. 命中原因进日志：那正是它的价值所在（见类注释）；
     *   3. 对外**不回**"你的 UA 被拦了"—— 那等于告诉工具"改个 UA 就能过"。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next  下一个处理者
     * @return \Symfony\Component\HttpFoundation\Response  响应
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  UA 命中黑名单（403）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function handle(Request $request, Closure $next): Response
    {
        $reason = $this->security->detectMaliciousUserAgent($request);

        if ($reason !== '') {
            $this->security->logBlock($request, $reason, 'ua');

            throw new ApiException(ErrorCode::SYS_FORBIDDEN, '请求被安全策略拒绝');
        }

        return $next($request);
    }
}
