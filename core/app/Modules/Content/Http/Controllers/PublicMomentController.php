<?php

declare(strict_types=1);

/**
 * PublicMomentController —— 动态的公开读（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：给官网首页那条"动态流"供数。**无需登录**。
 * 谁在调：`routes/api.php` 的 `/api/v1/public/moments`。
 *
 * ⚠️ 动态**没有详情接口** —— 它就是一兩句话，列表里已经全给了。
 *    硬做一个 `/moments/{id}` 只会多一个"点进去发现内容和列表一样"的页面。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Content\Models\Moment;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicMomentController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 动态流（公开）。
     *
     * 用法：
     *   GET /api/v1/public/moments?per_page=20
     *   200 → data: { total, items: [ …动态… ] }
     *
     * 边界/注意：
     *   1. **只出已发布**（`visible()`）。
     *   2. 排序交给模型的 `feedOrder()`（置顶在前 + 时间倒序）——
     *      与论坛帖列表同一个套路，**不要在控制器里再排一次**
     *      （两处各排一次，规则一旦不一致就会互相打架）。
     *   3. **列表就带 `body_html`**：动态只有一两句话，不带的话列表没东西可显示。
     *      这与公告/文章相反（它们的正文可能很长）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));

        $query = Moment::query()->visible();

        $items = $query
            ->feedOrder()
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            'items' => $items->map(fn (Moment $moment): array => $moment->toPayload())->all(),
        ]);
    }
}
