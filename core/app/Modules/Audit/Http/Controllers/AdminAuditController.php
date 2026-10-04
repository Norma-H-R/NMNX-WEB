<?php

declare(strict_types=1);

/**
 * AdminAuditController —— 审计页（模块 05 Audit）
 *
 * 本文件属于 core（纯 API 后端）的 Audit 模块。
 * 用途：给后台的审计页供数 —— 它此前是**整页死数据**（`auditData.ts`）。
 * 谁在调：`routes/api.php` 的 `GET /api/v1/admin/audit-logs`。
 *
 * ## 页头那句话是**算出来的**，不是编的
 *
 *   用户要的"沉默提醒"是审计页顶部聚合成的一行：
 *   **"今天有 N 处修改、M 处删除"**。
 *   所以出参里给 `today` 那一块（按动作分开数），
 *   前端直接把它拼成人话 —— 而不是让前端自己拿一堆日志去数
 *   （那要先拉全天的记录，翻页机制立刻失效）。
 *
 * ## 为什么只做"读"
 *
 *   审计记录**写入后不该被改、也不该被删** —— 这是它的全部意义。
 *   所以**没有** update / delete 接口，这是刻意的：
 *   一个能被管理员删掉的审计日志，在追责时是没有证明力的。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/05-audit.md
 */

namespace App\Modules\Audit\Http\Controllers;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminAuditController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 100;

    /**
     * 审计日志列表。
     *
     * 用法：
     *   GET /api/v1/admin/audit-logs?level=notice&action=deleted&page=1
     *   200 → data: { total, page, per_page, items, today: {…} }
     *
     * 路由权限：`audit.read`
     *
     * 边界/注意：
     *   1. **`today` 不受任何筛选影响** —— 它是页头那句"今天有 N 处修改"，
     *      切了筛选就变的话它就不是"今天的总况"了（与后台红点同一个道理）；
     *   2. 默认按时间倒序（审计就是"最近发生了什么"）；
     *   3. 支持按**操作者**筛（`actor_type` + `actor_id`）：
     *      "这个人最近干了什么"是最常见的追查入口。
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
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 30)));

        $query = AuditLog::query();

        if ($level = $request->string('level')->toString()) {
            $query->where('level', $level);
        }

        if ($action = $request->string('action')->toString()) {
            $query->where('action', $action);
        }

        if ($actorType = $request->string('actor_type')->toString()) {
            $query->where('actor_type', $actorType);
        }

        if ($actorId = $request->integer('actor_id')) {
            $query->where('actor_id', $actorId);
        }

        // 按对象追查："这个东西被谁动过"
        if ($subjectType = $request->string('subject_type')->toString()) {
            $query->where('subject_type', $subjectType);

            if ($subjectId = $request->integer('subject_id')) {
                $query->where('subject_id', $subjectId);
            }
        }

        $items = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            'page' => (int) $request->integer('page', 1),
            'per_page' => $perPage,
            'items' => $items->map(fn (AuditLog $log): array => $log->toPayload())->all(),
            // 页头那句"今天有 N 处修改、M 处删除"（**不看筛选**，见边界第 1 条）
            'today' => $this->todaySummary(),
        ]);
    }

    /**
     * 今天的汇总 —— 用户要的"沉默提醒"那行字的数据来源。
     *
     * 边界/注意：
     *   1. **只数 `notice` 级别的** —— 用户明确说的是
     *      "谁删了什么、谁改了什么"，而"今天有 300 次查看"是噪音，
     *      混进来会让那行字失去意义；
     *   2. 按 `action` 分组计数，且**只查一次**（不是几个动作查几次）——
     *      `groupBy` + `pluck` 一条 SQL 搞定;
     *   3. 用 `today()` 而不是"最近 24 小时"：用户的说法是"今天"，
     *      而"24 小时"在跨零点时会把昨天下午算进来 —— 那与人的直觉不符。
     *
     * @return array<string, int>  动作 => 条数（含 `total`）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function todaySummary(): array
    {
        $rows = AuditLog::query()
            ->where('level', AuditLog::LEVEL_NOTICE)
            ->where('created_at', '>=', now()->startOfDay())
            ->select('action', DB::raw('COUNT(*) as total'))
            ->groupBy('action')
            ->pluck('total', 'action')
            ->all();

        // 数值化（pluck 出来的可能是字符串，前端要拿去做算术）
        $summary = ['total' => 0];

        foreach ($rows as $action => $count) {
            $summary[(string) $action] = (int) $count;
            $summary['total'] += (int) $count;
        }

        return $summary;
    }
}
