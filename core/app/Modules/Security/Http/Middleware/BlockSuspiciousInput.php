<?php

declare(strict_types=1);

/**
 * BlockSuspiciousInput —— 拦截可疑输入（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：请求进控制器**之前**扫一遍参数名与参数值，命中可疑模式就拦掉。
 * 谁在调：**默认不挂任何路由**。
 *
 * ## ⚠️ 启用前必读：这一条最容易误伤
 *
 *   它会对**正常请求做正则匹配**，所以上线顺序必须是：
 *     1. 先只开日志（把 `security.response.log` 打开、`enabled` 设 false），
 *        观察一段时间日志里有没有正常请求被命中；
 *     2. 确认真实流量不会被误伤之后，再把 `enabled` 打开。
 *
 *   已知的误伤来源与它们的豁免（都在 `config/security.php` 里）：
 *     · **技术文章正文**里天然带 `<script>` 字样（代码示例）→ 正文类字段名已豁免值扫描
 *     · **搜索关键词**可能含引号 / 连字符（"C++ 的 `--` 参数"）→ 需要时把 `keyword` 加进豁免
 *     · **富文本编辑器**提交的 HTML → 同上
 *
 *   我**没有**把 `keyword` / `search` / `q` 默认放进豁免名单，是因为那样等于
 *   给注入开了一个标准入口（搜索框是最常被注入的地方）。
 *   但这意味着**如果你发现搜索功能被拦，第一件事是把字段名加进 `allow_fields`**，
 *   而不是把整个中间件关掉 —— 关掉等于全站不设防。
 *
 * ## 拦截不是"拒绝服务"：它区分了两件事
 *
 *   · 命中 → **403**（不是 429）：这是"这个请求有问题"，不是"你太频繁了"。
 *     用 429 会让客户端以为"等一会儿重试就好"，而它其实永远不该重试。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     config/security.php 的 input 段
 */

namespace App\Modules\Security\Http\Middleware;

use App\Modules\Security\Services\SecurityService;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BlockSuspiciousInput
{
    /**
     * 构造：注入安全服务（判定逻辑全在那边，这里只做"调 + 拦"）。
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
     *   Route::post('/comments', ...)->middleware('security.input');
     *
     * 边界/注意：
     *   1. **在 `$next` 之前判**（这是"拦截"，不是"响应处理"）；
     *   2. 命中原因**只进日志不回给请求方**（见类注释与 SecurityService 的说明）；
     *   3. 拦掉的请求**不继续往下走** —— 抛异常出去，由全局异常处理器
     *      统一转成 ApiResponse 结构（与项目其它错误一条路）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next  下一个处理者
     * @return \Symfony\Component\HttpFoundation\Response  响应
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  命中可疑模式（403）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function handle(Request $request, Closure $next): Response
    {
        $reason = $this->security->detectSuspiciousInput($request);

        if ($reason !== '') {
            $this->security->logBlock($request, $reason, 'input');

            /*
             * ⚠️ 对外**只说"请求被安全策略拒绝"** —— 不回具体命中了哪条规则。
             *    把规则名字回给攻击者等于给他一份绕过指南
             *    （"原来只拦 union select，那我换大小写"）。
             */
            throw new ApiException(
                ErrorCode::SYS_FORBIDDEN,
                '请求被安全策略拒绝',
            );
        }

        return $next($request);
    }
}
