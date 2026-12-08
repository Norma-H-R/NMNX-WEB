<?php

declare(strict_types=1);

/**
 * SgspController —— SGSP 授权服务的独立 HTTP 入口。
 *
 * 三个端点（与现有 License 模块完全分开）：
 *   POST /api/v1/admin/sgsp/issue    后台发码（需要 license.create 权限）
 *   POST /api/v1/client/sgsp/token   客户端换 5 秒心跳口令（走 client.sign 签名）
 *   POST /api/v1/client/sgsp/verify  校验初始码 / 心跳口令（走 client.sign 签名）
 *
 * 边界/注意：
 *   1. 本控制器**不碰** licenses 表，也不调用 LicenseService —— 两套授权互不影响。
 *   2. 参数校验只做"形状与范围"，真正的签名/到期/机器判定在 Rust 服务里。
 *   3. 上游错误由 SgspClient 统一转成 ApiException，这里不重复猜错误原因。
 *
 * @version 0.1.0
 * @since   2026-12-09
 */
namespace App\Modules\Sgsp\Http\Controllers;

use App\Modules\Sgsp\Services\SgspClient;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SgspController
{
    /**
     * 构造控制器。
     *
     * @param  SgspClient  $client  本地 Rust 授权服务的客户端
     */
    public function __construct(
        private readonly SgspClient $client,
    ) {}

    /**
     * 后台签发一张 SGSP 初始授权码。
     *
     * 用法：
     *   POST /api/v1/admin/sgsp/issue
     *   { "login": 51234567, "broker": "ICMarkets", "days": 30, "tier": "pro", "product": 1 }
     *
     * 返回：
     *   200 → { "code": "…128 字符…", "license": { … } }
     *
     * @param  Request  $request  已通过 auth:admin 与 permission:license.create
     * @return JsonResponse
     */
    public function issue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'broker' => ['nullable', 'string', 'max:12'],
            'expire' => ['nullable', 'string', 'max:32'],
            'days' => ['nullable', 'integer', 'between:1,3650'],
            'never' => ['nullable', 'boolean'],
            'tier' => ['nullable', 'string', 'in:lv1,lv2,lv3,lv4,lv5,beta,all,basic,pro,ultimate'],
            'product' => ['nullable', 'integer', 'between:0,65535'],
            'demo' => ['nullable', 'boolean'],
        ]);

        return ApiResponse::ok($this->client->issue($data));
    }

    /**
     * 客户端用初始码换一枚短周期心跳口令。
     *
     * 用法：
     *   POST /api/v1/client/sgsp/token
     *   { "code": "…128 字符…" }
     *
     * 返回：
     *   200 → { "token": "…", "expires_at": 1796765657, "ttl": 60 }
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:256'],
        ]);

        return ApiResponse::ok($this->client->token($data['code']));
    }

    /**
     * 校验初始码或心跳口令（返回是否放行、原因与剩余天数）。
     *
     * 用法：
     *   POST /api/v1/client/sgsp/verify
     *   { "code": "…", "token": "…", "login": 51234567,
     *     "company": "ICMarketsSC Ltd", "product": 1, "tier": 2 }
     *
     * 返回：
     *   200 → { "ok": true, "reason": "已授权", "license": { … }, "days_left": 29 }
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:256'],
            'token' => ['nullable', 'string', 'max:256'],
            'login' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'company' => ['nullable', 'string', 'max:64'],
            'product' => ['nullable', 'integer', 'between:0,65535'],
            'tier' => ['nullable', 'integer', 'between:0,255'],
            'now' => ['nullable', 'integer', 'min:0'],
        ]);

        return ApiResponse::ok($this->client->verify($data));
    }
}
