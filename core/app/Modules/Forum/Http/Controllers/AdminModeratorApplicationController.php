<?php

declare(strict_types=1);

/**
 * AdminModeratorApplicationController —— 后台看版主申请（模块 11 Forum）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块。
 * 用途：给后台的版主申请列表供数 —— 用户在原页面上填了字，
 *       总得有人能看见。**没有这个接口的话，"落库"等于丢进黑洞。**
 * 谁在调：`routes/api.php` 的 `GET /api/v1/admin/moderator-applications`。
 *
 * ## 本轮只做"读"
 *
 *   通过 / 拒绝（写 `status` + `reviewed_by`）**刻意没做** ——
 *   通过版主申请会**真的给人挂上版块管理权限**，那是发权限，
 *   与"资格申请的通过"（发资格）属于同一类高危动作。
 *   按用户"安全统一设计"的要求，它们要一起做（独立权限点 + 二次确认 + 审计留痕）。
 *
 *   在那之前，**运营至少能看到申请内容并线下联系** ——
 *   这比"看不见"好得多，也不用等安全那批。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Http\Controllers;

use App\Modules\Forum\Models\ModeratorApplication;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminModeratorApplicationController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 申请列表（含待处理数）。
     *
     * 用法：
     *   GET /api/v1/admin/moderator-applications?status=pending
     *   200 → data: { total, page, per_page, items, pending_count }
     *
     * 路由权限：`forum.read`
     *
     * 边界/注意：
     *   `pending_count` **不受 `status` 筛选影响** —— 它是"还有多少活没干"，
     *   切了筛选就变的话它就不是通知了。与资格申请那一页同一个做法：
     *   **能算出来的东西不存第二份**（不建通知表）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    通过 / 拒绝（含挂版块管理权限 + 审计）—— 与安全那批一起做
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));
        $status = $request->string('status')->toString();

        $query = ModeratorApplication::query();

        if ($status !== '') {
            $query->where('status', $status);
        }

        $items = $query
            ->orderByDesc('created_at')
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            'page' => (int) $request->integer('page', 1),
            'per_page' => $perPage,
            'items' => $items->map(fn (ModeratorApplication $item): array => $item->toPayload())->all(),
            // 后台红点：恒为"待处理总数"，不受上面 status 筛选影响
            'pending_count' => ModeratorApplication::query()->pending()->count(),
        ]);
    }
}
