<?php

declare(strict_types=1);

/**
 * EnforceBodySizeLimit —— 请求体大小上限（模块 0 Security）
 *
 * 本文件属于 core（纯 API 后端）的 Security 模块。
 * 用途：在**应用层**再设一道体积上限，超了就早拒，不浪费后面的解析与校验。
 * 谁在调：**默认不挂任何路由**。
 *
 * ## ⚠️ 它拦不到真正的大请求 —— 这一点必须清楚
 *
 *   请求体超过 `php.ini` 的 `post_max_size` 时，**PHP 根本不会把数据交给应用**，
 *   中间件连看都看不到（请求会变成一个空 POST）。
 *   所以这个中间件的作用是"**在 PHP 之后再加一道更严的闸**"：
 *     · PHP 那道是硬上限（比如 8M，全局的、不好按接口调）；
 *     · 这道可以按接口调（比如"登录接口 2M 都不该有"）。
 *
 *   **要让这道生效，配置值必须小于 `post_max_size`** —— 否则永远轮不到它。
 *
 * ## ⚠️ 上传接口不要挂它
 *
 *   附件上传走 multipart，上限由 `config/upload.php` 管（20MB）。
 *   挂上这个 2MB 的闸，等于把 20MB 的图片全挡掉 ——
 *   而报错会是"请求被安全策略拒绝"，排查时很难想到是这里。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     config/security.php 的 max_body_kb、config/upload.php
 */

namespace App\Modules\Security\Http\Middleware;

use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceBodySizeLimit
{
    /**
     * 处理请求。
     *
     * 用法：
     *   Route::middleware('security.body')->group(function () {
     *       Route::post('/comments', ...);
     *   });
     *
     * 边界/注意：
     *   1. **优先读 `Content-Length`**（最省事，不用把 body 读进内存）；
     *      它缺失时（分块传输）才去读实际内容 —— 直接读内容会让
     *      "防大请求"这件事本身消耗内存，得不偿失；
     *   2. 上限为 0 视为**不限制**（有些环境确实需要"关掉这一条"）；
     *   3. 返回 **413**（`SYS_VALIDATION` 是 422，语义不对）——
     *      这里用 422 会让客户端以为"字段填错了"。
     *      本项目 ErrorCode 里没有 413，所以**直接构造响应**，
     *      走 ApiResponse 的统一结构（不能用 ApiException，它的状态码表里没 413）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next  下一个处理者
     * @return \Symfony\Component\HttpFoundation\Response  响应（超限则是 413）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limitKb = (int) config('security.max_body_kb', 2048);

        if ($limitKb <= 0) {
            return $next($request);
        }

        $limitBytes = $limitKb * 1024;
        $size = $this->sizeOf($request);

        if ($size !== null && $size > $limitBytes) {
            /*
             * ⚠️ 这里**不用 ApiException** —— 它的状态码映射表里没有 413，
             *    会被兜成 500（表现为"发个大请求就 500"，而不是干净的 413）。
             *    所以直接构造一个统一结构的响应。
             */
            return response()->json([
                'code' => ErrorCode::SYS_VALIDATION,
                'message' => '请求体过大，上限 '.round($limitKb / 1024, 2).' MB',
                'data' => null,
                'meta' => [],
            ], 413);
        }

        return $next($request);
    }

    /**
     * 取请求体大小（字节）—— 拿不到返回 null。
     *
     * 边界/注意：
     *   `Content-Length` 是客户端声明的，**可以撒谎**（声明小、实际大）。
     *   但这里不为此做额外校验：真正兜底的是 PHP 的 `post_max_size`
     *   （它按实际读取量截断）。客户端撒谎占不到便宜，
     *   而为了戳穿它把整个 body 读进内存，反而给了"用大请求打内存"的入口。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return int|null  字节数（拿不到为 null）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function sizeOf(Request $request): ?int
    {
        $declared = $request->header('Content-Length');

        if (is_string($declared) && is_numeric($declared)) {
            return (int) $declared;
        }

        // 分块传输（没有 Content-Length）：只能问实际内容
        $content = $request->getContent();

        return $content === '' ? null : strlen($content);
    }
}
