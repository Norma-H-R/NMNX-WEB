<?php

declare(strict_types=1);

/**
 * SgspController —— SGSP 授权服务的独立 HTTP 入口。
 *
 * 端点（与现有 License 模块完全分开）：
 *   POST /api/v1/admin/sgsp/issue    后台发码（可批量，记录签发历史）
 *   POST /api/v1/admin/sgsp/verify   后台只读校验
 *   POST /api/v1/admin/sgsp/token    后台生成测试口令
 *   GET  /api/v1/admin/sgsp/codes    签发历史（搜索 / 分页 / 统计）
 *   GET  /api/v1/admin/sgsp/status   短钥服务状态（证书到期 / 工具数）
 *   POST /api/v1/client/sgsp/token   客户端换 5 秒心跳口令（走 client.sign）
 *   POST /api/v1/client/sgsp/verify  客户端校验码 / 口令（走 client.sign）
 *
 * 边界/注意：
 *   1. 本控制器不碰 licenses 表，也不调用 LicenseService —— 两套授权互不影响。
 *   2. `sgsp_codes` 只记录签发历史，**不是**验签依据；删记录不会让码失效。
 *   3. 参数校验只做形状与范围；签名/到期/机器判定在 Rust 服务里。
 *
 * @version 0.2.0
 * @since   2026-12-09
 */
namespace App\Modules\Sgsp\Http\Controllers;

use App\Modules\Product\Models\Product;
use App\Modules\Sgsp\Models\SgspCode;
use App\Modules\Sgsp\Services\SgspClient;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

final class SgspController
{
    public function __construct(
        private readonly SgspClient $client,
    ) {}

    /**
     * 后台签发 SGSP 初始授权码（支持批量 1~50 枚）。
     *
     * 用法：
     *   POST /api/v1/admin/sgsp/issue
     *   { "login": 51234567, "broker": "ICMarkets", "days": 30,
     *     "tier": "pro", "product": 1, "count": 1, "note": "张三" }
     *
     * 返回：
     *   200 → { "items": [ { "code": "…128 字符…", "license": { … } } ], "count": 1 }
     *
     * @param  Request  $request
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
            'count' => ['nullable', 'integer', 'between:1,50'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $count = (int) ($data['count'] ?? 1);
        $note = (string) ($data['note'] ?? '');
        unset($data['count'], $data['note']);

        /** @var \App\Modules\Auth\Models\Admin|null $admin */
        $admin = $request->user();
        $adminName = (string) ($admin?->name ?: $admin?->username ?: '');

        $items = [];

        for ($i = 0; $i < $count; $i++) {
            $result = $this->client->issue($data);
            $license = $result['license'] ?? [];

            SgspCode::query()->create([
                'code' => $result['code'],
                'login' => (int) ($license['login'] ?? 0),
                'broker' => (string) ($license['broker'] ?? ''),
                'tier' => (int) ($license['tier'] ?? 0),
                'product' => (int) ($license['product'] ?? 0),
                'expire_at' => (int) ($license['expire_at'] ?? 0),
                'demo' => (bool) ($license['demo'] ?? false),
                'note' => $note,
                'admin_id' => $admin?->id,
                'admin_name' => $adminName,
            ]);

            $items[] = $result;
        }

        return ApiResponse::ok(['items' => $items, 'count' => count($items)]);
    }

    /**
     * 签发历史（搜索 / 筛选 / 分页 + 顶部统计）。
     *
     * 用法：
     *   GET /api/v1/admin/sgsp/codes?keyword=5123&tier=2&page=1&perPage=20
     *
     * 返回：
     *   200 → data: { items, total, page, perPage }
     *         meta: { total, today, expiring7 }
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function codes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'keyword' => ['nullable', 'string', 'max:64'],
            'tier' => ['nullable', 'integer', 'between:0,255'],
            'product' => ['nullable', 'integer', 'between:0,65535'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['perPage'] ?? 20);

        $query = SgspCode::query();

        if (($keyword = trim((string) ($data['keyword'] ?? ''))) !== '') {
            $query->where(function ($q) use ($keyword): void {
                $q->where('code', 'like', '%'.$keyword.'%')
                    ->orWhere('login', 'like', $keyword.'%')
                    ->orWhere('broker', 'like', '%'.$keyword.'%')
                    ->orWhere('note', 'like', '%'.$keyword.'%');
            });
        }
        if (isset($data['tier'])) {
            $query->where('tier', $data['tier']);
        }
        if (isset($data['product'])) {
            $query->where('product', $data['product']);
        }

        $paginator = $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        $now = Carbon::now()->getTimestamp();

        // 产品编号 → 名称：列表里直接显示项目名，别让人对着数字猜
        $productIds = collect($paginator->items())->pluck('product')->filter()->unique()->values();
        $productNames = $productIds->isEmpty()
            ? collect()
            : Product::query()->whereIn('id', $productIds)->pluck('name', 'id');

        $items = collect($paginator->items())->map(fn (SgspCode $row): array => [
            'id' => $row->id,
            'code' => $row->code,
            'login' => $row->login,
            'broker' => $row->broker,
            'tier' => $row->tier,
            'product' => $row->product,
            'product_name' => $row->product ? (string) ($productNames[$row->product] ?? '') : '',
            'expire_at' => $row->expire_at,
            'demo' => $row->demo,
            'note' => $row->note,
            'admin_name' => $row->admin_name,
            'created_at' => $row->created_at?->toIso8601String(),
        ])->all();

        return ApiResponse::ok(
            [
                'items' => $items,
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
            ],
            [
                'total' => SgspCode::query()->count(),
                'today' => SgspCode::query()->where('created_at', '>=', Carbon::now()->startOfDay())->count(),
                'expiring7' => SgspCode::query()
                    ->where('expire_at', '>', $now)
                    ->where('expire_at', '<=', $now + 7 * 86400)
                    ->count(),
            ],
        );
    }

    /**
     * 生成页的项目下拉：直接取 products 表（id / 名称）。
     *
     * 约定：SGSP 的产品编号使用 `products.id`，EA 的 `SetProduct()` 与这里保持一致。
     * 这样后台看到的是项目名，而不是一串数字。
     *
     * @return JsonResponse
     */
    public function products(): JsonResponse
    {
        $items = Product::query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'name', 'slug']);

        return ApiResponse::ok(['items' => $items]);
    }

    /**
     * 后台生成一枚测试口令（只读用途；客户端仍走 client.sign 通道）。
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
     * 短钥服务状态（证书到期、TTL、工具数）。
     *
     * @return JsonResponse
     */
    public function status(): JsonResponse
    {
        return ApiResponse::ok($this->client->status());
    }

    /**
     * 后台只读校验：码或口令 + 运行环境。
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
