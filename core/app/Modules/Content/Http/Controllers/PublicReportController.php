<?php

declare(strict_types=1);

/**
 * PublicReportController —— 回测报告的公开读（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：给官网 `/reports` 与 `/reports/{slug}` 供数 —— 此前那 12 份是**前端造出来的**。
 * 谁在调：`routes/api.php` 的 `/api/v1/public/reports*`。
 *
 * ## 为什么只做读
 *
 *   后台录入界面**本轮没做**（那是 admin 侧新开一个页面的活），
 *   所以现在数据靠 seeder 灌。等后台页做好，写接口再补。
 *   **先让官网读到真东西**是本轮的目标。
 *
 * ## 筛选参数的语义
 *
 *   `strategy` / `symbol` 是**精确匹配**（不是模糊搜）——
 *   它们是下拉选项，值来自 `meta` 里给的那两组清单。
 *   ⚠️ 所以出参里一并给 `strategies` / `symbols` 两个清单：
 *      前端那两个下拉**必须**用接口给的值，不能自己维护一份
 *      （自己维护的话，后台加了一个新品种，前端筛选就漏了它）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     face/app/composables/useReports.ts
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Content\Models\Report;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicReportController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 报告列表（公开）。
     *
     * 用法：
     *   GET /api/v1/public/reports?strategy=点阵·趋势&symbol=XAUUSD
     *   200 → data: { items, total, strategies, symbols }
     *
     * 边界/注意：
     *   1. **只出已发布的**（`published_at` 非空）—— 草稿态的报告不该被访客看到；
     *   2. `strategies` / `symbols` 两个清单**从已发布的数据里现取**
     *      （不是写死常量）：前台那两个下拉与内容**永远一致**，
     *      后台加了新品种，筛选里立刻就有；
     *   3. 报告**只有 12 份左右、字段不多**，所以**不做真分页**：
     *      一次给全，前端自己筛。⚠️ 等报告上百份时要改成服务端分页 ——
     *      这一条写在这里，免得后人以为"本来就该一次拉全"。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    报告数量上来后改服务端分页
     */
    public function index(Request $request): JsonResponse
    {
        $query = Report::query()->published();

        if ($strategy = $request->string('strategy')->toString()) {
            $query->where('strategy', $strategy);
        }

        if ($symbol = $request->string('symbol')->toString()) {
            $query->where('symbol', $symbol);
        }

        $items = $query
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(self::MAX_PER_PAGE)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            'items' => $items->map(fn (Report $report): array => $report->toPayload())->all(),
            /*
             * 筛选清单：**从全量已发布数据里取**（不受当前筛选影响）——
             * 否则选了"XAUUSD"之后，品种下拉里就只剩 XAUUSD 一项，换不回去。
             */
            'strategies' => Report::query()->published()->distinct()->orderBy('strategy')->pluck('strategy')->all(),
            'symbols' => Report::query()->published()->distinct()->orderBy('symbol')->pluck('symbol')->all(),
        ]);
    }

    /**
     * 报告详情（公开）。
     *
     * 用法：
     *   GET /api/v1/public/reports/r-3
     *   200 → data: { …报告… }
     *
     * 边界/注意：
     *   **未发布的一律 404**（不是 403）—— 不泄漏"有这么一份，只是没发"。
     *   与文章、公告同一条规矩。
     *
     * @param  string  $slug  报告标识
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  不存在或未发布（404）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function show(string $slug): JsonResponse
    {
        $report = Report::query()
            ->published()
            ->where('slug', $slug)
            ->first();

        if ($report === null) {
            throw new ApiException(ErrorCode::SYS_NOT_FOUND);
        }

        return ApiResponse::ok($report->toPayload());
    }
}
