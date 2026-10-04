<?php

declare(strict_types=1);

/**
 * MemberProductController —— 会员自助领取产品试用资格（模块 14 的延伸）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块。
 * 用途：用户看自己有哪些资格、以及自己领一个。
 * 谁在调：`/api/v1/member/product-grants`（`auth:member`）。
 *
 * ⚠️ 这一组**不需要 `permission:`**：权限点管的是"能不能管理后台的某件事"，
 *   而"领一个产品试用"是任何登录会员都有的普通能力，由 `auth:member` 保证身份即可。
 *   给普通用户挂 `product.*` 反而是错的 —— 那些 key 描述的是后台管理动作。
 *
 * 自助领取的两条限制（都在服务层，见 ProductGrantService::claim）：
 *   1. **幂等**：已经有有效资格就原样返回，不报错也不重复发；
 *   2. **`planned` 的产品不能领** —— 还没做出来的东西没有试用可言。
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

final class MemberProductController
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
     * 我的资格列表。
     *
     * 用法：
     *   GET /api/v1/member/product-grants
     *   200 → data: { "items": [ { "id":1, "product":{ "name":"主控 EA", … },
     *                             "effective":true, "remaining_days":23 } ] }
     *
     * 边界/注意：
     *   **不分页**：一个用户的资格数量级很小（产品总共才几十个）。
     *   带上产品信息，用户要看的是"我有哪些产品的资格"，不是一串 id。
     *
     * @param  Request  $request  请求
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('member');

        return ApiResponse::ok([
            'items' => $this->grants->listMine($user)
                ->map(fn (ProductGrant $grant): array => $this->grants->toPayload($grant))
                ->values()
                ->all(),
        ]);
    }

    /**
     * 领取一个产品的试用资格。
     *
     * 用法：
     *   POST /api/v1/member/product-grants
     *   { "product_id": 3 }
     *   200 → data: { "grant": { …, "remaining_days":7 }, "already": false }
     *
     *   422 → SYS_VALIDATION（产品还在规划中 / 产品不存在）
     *
     * 边界/注意：
     *   1. **幂等**：已经有有效资格时返回同一条记录，并带 `already: true` ——
     *      前端据此提示"你已领取过"而不是"领取成功"，但**不报错**。
     *      用户连点两下按钮、网络重试，都不该看到错误弹窗。
     *   2. 产品用 `product_id`（数字）而不是 slug：这是**写**操作，
     *      目标就是页面上那个产品，id 最直接。
     *
     * @param  Request  $request  请求
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function claim(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
        ]);

        /** @var User $user */
        $user = $request->user('member');

        $product = Product::query()->find((int) $validated['product_id']);

        if ($product === null) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '产品不存在');
        }

        // 领之前先看有没有 —— 用来区分"这次真的发了"和"你早就有了"
        $before = $this->grants->findEffective($user, $product);

        $grant = $this->grants->claim($product, $user);

        return ApiResponse::ok([
            'grant' => $this->grants->toPayload($grant),
            'already' => $before !== null,
        ]);
    }
}
