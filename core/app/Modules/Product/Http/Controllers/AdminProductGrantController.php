<?php

declare(strict_types=1);

/**
 * AdminProductGrantController —— 后台发放产品试用资格（模块 14 的延伸）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块。
 * 用途：看某个产品"谁领了资格"、给某个用户发放（或续期）、撤销。
 * 谁在调：`/api/v1/admin/products/{product}/grants`、`/api/v1/admin/product-grants/{grant}/revoke`。
 *
 * ⚠️ **为什么挂 product.* 权限而不是新开一个**：
 *   `docs/permissions.md` 的 `product.*` 里有 read / create / edit / version /
 *   pricing / delete，**没有"发放资格"这一项**。发放资格本质上是"维护这个产品的
 *   用户权益"，语义上属于 `product.edit`。
 *   如果以后要把它拆成独立权限（比如"只有运营能发资格，编辑产品的人不行"），
 *   按规矩**只在 `PermissionRegistry` 登记新 key**，然后改这里的两行中间件即可。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
 */

namespace App\Modules\Product\Http\Controllers;

use App\Models\User;
use App\Modules\Product\Models\Product;
use App\Modules\Product\Models\ProductGrant;
use App\Modules\Product\Services\ProductGrantService;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminProductGrantController
{
    /**
     * 构造：注入资格服务。
     *
     * @param  ProductGrantService  $grants  资格读写
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function __construct(
        private readonly ProductGrantService $grants,
    ) {}

    /**
     * 某个产品的资格列表。
     *
     * 用法：
     *   GET /api/v1/admin/products/3/grants?status=active
     *   200 → data: { "items": [ { "id":1, "user":{…}, "effective":true,
     *                             "remaining_days":23, "source":"admin", … } ] }
     *         meta: { page, per_page, total }
     *
     * 边界/注意：
     *   `effective` 与 `remaining_days` 是**后端算好的**（服务器时间才算权威）。
     *   前端不要自己拿 `expires_at` 减去本机时间去算 —— 客户端时钟不准，
     *   界面会显示"还有 3 天"而实际已过期。
     *
     * @param  Request  $request  请求（读 status / effective）
     * @param  Product  $product  路由模型绑定的目标产品
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(Request $request, Product $product): JsonResponse
    {
        $page = $this->grants->listForProduct($product, [
            'status' => $request->query('status'),
            'effective' => $request->boolean('effective'),
        ]);

        return ApiResponse::ok(
            [
                'items' => $page->getCollection()
                    ->map(fn (ProductGrant $grant): array => $this->grants->toPayload($grant))
                    ->values()
                    ->all(),
            ],
            [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        );
    }

    /**
     * 发放资格（发给某个用户）。
     *
     * 用法：
     *   POST /api/v1/admin/products/3/grants
     *   { "user_id": 7, "days": 30, "note": "内测用户" }
     *   { "user_id": 7, "days": null }                  ← 永久
     *   200 → data: { "grant": { … } }
     *
     *   422 → SYS_VALIDATION（天数越界 / 用户不存在）
     *
     * 边界/注意：
     *   1. **同一个用户重复发放是"续期"**（覆盖 `granted_at` / `expires_at`），
     *      不会产生第二条记录 —— 表上有唯一索引兜住。
     *   2. `days` 传 **null 表示永久**；不传则用默认 30 天。
     *      注意 `$request->input('days')` 对 JSON 里的 `null` 返回 null、
     *      对"字段不存在"也返回 null —— 这两者在这里语义相同（都当"用默认值"），
     *      所以下面用 `has()` 区分"显式传了 null（要永久）"。
     *   3. `user_id` 必须是**真实存在的会员**：不校验会撞外键约束，
     *      报出来是数据库错误（500）而不是友好的 422。
     *
     * @param  Request  $request  请求
     * @param  Product  $product  目标产品
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function store(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = User::query()->find((int) $validated['user_id']);

        if ($user === null) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '用户不存在');
        }

        // 显式传了 days（包括传 null）就用它；没传则走服务层的默认 30 天
        $days = $request->has('days')
            ? ($validated['days'] === null ? null : (int) $validated['days'])
            : ProductGrantService::DEFAULT_DAYS;

        $grant = $this->grants->grant(
            $product,
            $user,
            $days,
            (string) ($validated['note'] ?? ''),
        );

        return ApiResponse::ok(['grant' => $this->grants->toPayload($grant)]);
    }

    /**
     * 撤销资格。
     *
     * 用法：
     *   POST /api/v1/admin/product-grants/12/revoke
     *   200 → data: { "grant": { …, "status":"revoked" } }
     *
     * 边界/注意：
     *   1. 用 **`revoke` 而不是 `DELETE`**：撤销是"收回权益"，不是"删掉记录"。
     *      记录要留着 —— "这个人曾经有过资格吗"是审计要回答的问题。
     *   2. 撤销后用户**仍可再次自助领取**。若需要"禁止某人再领"，
     *      那是另一个功能（黑名单），不要拿撤销当封禁。
     *
     * @param  ProductGrant  $grant  路由模型绑定的目标资格
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function revoke(ProductGrant $grant): JsonResponse
    {
        return ApiResponse::ok(['grant' => $this->grants->toPayload($this->grants->revoke($grant))]);
    }
}
