<?php

declare(strict_types=1);

/**
 * PublicAnnouncementController —— 公告的公开读（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：给官网的公告页 / 顶部通知条供数。**无需登录**。
 * 谁在调：`routes/api.php` 的 `/api/v1/public/announcements`。
 *
 * ⚠️ **两条接口都必须走 `visible()`**（模型上的 scope）：
 *    它一处实现"已发布 + 在展示窗口内"的判定。
 *    各写一遍的话，迟早出现"列表里点得进去、详情却 404"，
 *    或者更糟：**已经过期的公告还能被直接访问**（有人存了链接）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Content\Models\Announcement;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicAnnouncementController
{
    /** 列表每页上限（不许 `?per_page=100000` 把库拖死） */
    private const MAX_PER_PAGE = 50;

    /**
     * 公告列表（公开）。
     *
     * 用法：
     *   GET /api/v1/public/announcements?level=warning&per_page=20
     *   200 → data: { total, items: [ …公告… ] }
     *
     * 边界/注意：
     *   1. **只出"已发布 + 在窗口内"**（见 `visible()`）。
     *   2. 排序：**严重的在前**（critical → warning → info），同级别按时间倒序 ——
     *      公告列表是给人"扫一眼看有没有要紧事"用的，
     *      把 critical 排在下面等于让最重要的那条被忽略。
     *   3. 列表**不带 `body_html`**（正文可能很长，一页 20 条会撑大响应）。
     *      但**带 `title`** —— 公告列表靠标题就能看懂大半。
     *
     * @param  \Illuminate\Http\Request  $request  请求（读 query 上的 level / per_page）
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));
        $level = $request->string('level')->toString();

        $query = Announcement::query()->visible()->with('author:id,name');

        if ($level !== '') {
            $query->where('level', $level);
        }

        /*
         * 严重度排序：用 FIELD() 需要按方言分支，这里改成"映射成数字再排"——
         * MySQL 与 SQLite 都能跑（本项目测试用 SQLite、开发用 MySQL，
         * 写方言相关的 SQL 会让两边行为不一致）。
         */
        $severity = "CASE level WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END";

        $items = $query
            ->orderByRaw($severity)
            ->orderByDesc('created_at')
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            'items' => $items->map(fn (Announcement $item): array => $item->toPayload())->all(),
        ]);
    }

    /**
     * 公告详情（公开）。
     *
     * 用法：
     *   GET /api/v1/public/announcements/3
     *   200 → data: { …公告…, body_html: "<p>…</p>" }
     *
     * 边界/注意：
     *   **草稿、已下架、以及不在展示窗口内的公告，一律 404**（不是 403）——
     *   403 等于告诉对方"有这么一条，只是不给你看"，而"国庆活动"这种
     *   还没开始 / 已经结束的内容，**连存在性都不该暴露**。
     *
     * @param  int  $id  公告 id（路由参数）
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  不存在 / 不可见（404）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function show(int $id): JsonResponse
    {
        $announcement = Announcement::query()
            ->visible()
            ->with('author:id,name')
            ->whereKey($id)
            ->first();

        if ($announcement === null) {
            throw new ApiException(ErrorCode::SYS_NOT_FOUND);
        }

        return ApiResponse::ok($announcement->toPayload(withBody: true));
    }
}
