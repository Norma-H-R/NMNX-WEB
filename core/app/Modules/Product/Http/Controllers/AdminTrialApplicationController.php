<?php

declare(strict_types=1);

/**
 * AdminTrialApplicationController —— 后台的资格申请（**含"通知"**）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块。
 * 用途：给后台的资格申请页供数 —— 用户点名要的"**试用申请在后台做好通知**"。
 * 谁在调：`routes/api.php` 的 `GET /api/v1/admin/trial-applications`。
 *
 * ## "通知"就是这一个数字，而且刻意不建 notifications 表
 *
 *   返回里的 `pending_count` 就是后台那个红点 —— 它**永远是准的**，因为它就是
 *   "待处理申请的条数"本身。如果另建一张 notifications 表，就要在"提交申请"与
 *   "处理申请"两处同时维护它，迟早会漂成"红点显示 3、点进去有 5 条"。
 *   **能算出来的东西不要存第二份。**
 *
 * ## 本轮只做"读"
 *
 *   通过 / 拒绝（写 `status` + `reviewed_by`）**刻意没做**：那是一次会**发资格**的
 *   决定性动作，写下去的后果比"改个昵称"重得多。按用户"安全统一设计"的要求，
 *   它要和用户写接口那批一起定（权限点、二次确认、审计留痕）。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @todo    通过 / 拒绝接口（含发资格、审计留痕）—— 与用户写接口一批做
 */

namespace App\Modules\Product\Http\Controllers;

use App\Modules\Product\Models\TrialApplication;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminTrialApplicationController
{
    /** 列表每页上限（不许 `?per_page=100000` 把库拖死） */
    private const MAX_PER_PAGE = 50;

    /**
     * 申请列表（含待处理数）。
     *
     * 用法：
     *   GET /api/v1/admin/trial-applications?status=pending&page=1&per_page=20
     *   200 → data: { total, page, per_page, items: [ …申请… ], pending_count }
     *
     * 路由权限：`product.read`
     *
     * 边界/注意：
     *   1. `pending_count` **不受 `status` 筛选影响** —— 它是"后台红点"，
     *      点开某个筛选之后红点不该跟着变（那不是通知，那是筛选结果）。
     *   2. 默认按**提交时间倒序**：运营先处理排得最久的那个（队列语义）。
     *   3. 列表带上 `phone` / `email`：运营要联系他，这是这张表存在的目的。
     *      所以这个接口挂的是 `product.read`（能看产品域），而不是更宽的 `user.read`。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));
        $status = $request->string('status')->toString();

        $query = TrialApplication::query();

        if ($status !== '') {
            $query->where('status', $status);
        }

        $total = (clone $query)->count();

        $items = $query->orderByDesc('created_at')
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => $total,
            'page' => (int) $request->integer('page', 1),
            'per_page' => $perPage,
            'items' => $items->map(fn (TrialApplication $application): array => $application->toPayload())->all(),
            // 后台红点：**恒为"待处理总数"**，不受上面 status 筛选影响（见边界第 1 条）
            'pending_count' => TrialApplication::query()->pending()->count(),
        ]);
    }
}
