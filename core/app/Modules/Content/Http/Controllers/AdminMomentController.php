<?php

declare(strict_types=1);

/**
 * AdminMomentController —— 动态的后台增删改（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：后台发一条短动态 → 存库 → 官网首页动态流读到。
 * 谁在调：`routes/api.php` 的 `/api/v1/admin/moments*`。
 *
 * ## 比公告简单得多，这是**刻意的**
 *
 * 动态只有：正文 + 置顶 + 状态。**没有标题、没有窗口、没有级别**。
 * 它不是"简化版公告"，而是另一种东西 —— 给动态加上"什么时候下线"
 * 会逼运营回答一个对一句话更新来说没有意义的问题。
 * 所以这里的接口只有四条，字段也只有两个（`body_html` / `is_pinned`）。
 *
 * ⚠️ 与公告一致的三条规矩：
 *   1. 权限挂路由上（`moment.*`）；
 *   2. 正文只走 `Support\Html` 消毒；
 *   3. **`status` 与 `is_pinned` 都不吃请求**（前者走 `publish()`，
 *      后者走 `pin()`）—— 否则"任何能发动态的人都能把自己的话顶到最前面"。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Auth\Models\Admin;
use App\Modules\Content\Models\Moment;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Html;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminMomentController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 动态列表（后台）。
     *
     * 用法：
     *   GET /api/v1/admin/moments?status=draft
     *   200 → data: { total, items: [ …动态… ] }
     *
     * 路由权限：`moment.read`
     *
     * 边界/注意：
     *   后台看得到全部状态；排序沿用动态流那套（置顶在前 + 时间倒序），
     *   这样"后台看到的第一条"和"官网看到的第一条"是同一条，便于核对。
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
        $status = $request->string('status')->toString();

        $query = Moment::query();

        if ($status !== '') {
            $query->where('status', $status);
        }

        $items = $query
            ->feedOrder()
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            'items' => $items->map(fn (Moment $item): array => $item->toPayload())->all(),
        ]);
    }

    /**
     * 新建动态（**固定落为草稿**）。
     *
     * 用法：
     *   POST /api/v1/admin/moments   { body_html }
     *   200 → data: { moment: { … } }
     *
     * 路由权限：`moment.create`
     *
     * 边界/注意：
     *   正文空则拒（422），用 `Html::isEmpty()` 判 —— 动态本来就短，
     *   一条"只有空格"的动态发出去会变成一个莫名其妙的空格子。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  正文为空（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function store(Request $request): JsonResponse
    {
        $body = Html::sanitize($request->string('body_html')->toString());

        if (Html::isEmpty($body)) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '动态内容不能为空');
        }

        /** @var Admin $admin */
        $admin = $request->user('admin');

        $moment = new Moment;
        $moment->body_html = $body;
        $moment->author_id = $admin->getKey();
        $moment->is_pinned = false;
        // 新建一律草稿，上线走 publish()
        $moment->status = Moment::STATUS_DRAFT;
        $moment->save();

        return ApiResponse::ok(['moment' => $moment->toPayload()]);
    }

    /**
     * 编辑动态（**只改正文**）。
     *
     * 用法：
     *   PATCH /api/v1/admin/moments/7   { body_html }
     *   200 → data: { moment: { … } }
     *
     * 路由权限：`moment.edit`
     *
     * 边界/注意：
     *   `status` 与 `is_pinned` 都**不在**这里改（各有专门接口）——
     *   混在一起的话，"改个错别字"和"把它顶到首页第一条"就是同一个请求了。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Moment  $moment  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  正文为空（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function update(Request $request, Moment $moment): JsonResponse
    {
        $body = Html::sanitize($request->string('body_html')->toString());

        if (Html::isEmpty($body)) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '动态内容不能为空');
        }

        $moment->body_html = $body;
        $moment->save();

        return ApiResponse::ok(['moment' => $moment->toPayload()]);
    }

    /**
     * 发布 / 下线。
     *
     * 用法：
     *   POST /api/v1/admin/moments/7/publish   { publish: true }
     *   200 → data: { moment: { … } }
     *
     * 路由权限：`moment.edit`（**与公告不同**：公告发布是 `notice.publish` 单列的，
     * 而动态的发布风险低得多 —— 它只是一句话，没有窗口、没有推送能力。
     * 权限点与风险的粒度应当相称，不该为了"整齐"把小动作也升级成大权限。）
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Moment  $moment  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function publish(Request $request, Moment $moment): JsonResponse
    {
        $publish = $request->boolean('publish', true);

        if ($publish && Html::isEmpty($moment->body_html)) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '动态内容不能为空');
        }

        $moment->status = $publish ? Moment::STATUS_PUBLISHED : Moment::STATUS_HIDDEN;
        $moment->published_at ??= $publish ? now() : null;
        $moment->save();

        return ApiResponse::ok(['moment' => $moment->toPayload()]);
    }

    /**
     * 置顶 / 取消置顶。
     *
     * 用法：
     *   POST /api/v1/admin/moments/7/pin   { pinned: true }
     *   200 → data: { moment: { … } }
     *
     * 路由权限：`moment.edit`
     *
     * 边界/注意：
     *   **单独一个接口**，不是 `PATCH` 的一个字段 ——
     *   置顶是"决定什么在最前面"的编辑决策，与改错别字不该是同一个动作。
     *   单列出来还有一个好处：它天然是个**可审计的动作**（谁在什么时候顶了哪条）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Moment  $moment  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function pin(Request $request, Moment $moment): JsonResponse
    {
        $moment->is_pinned = $request->boolean('pinned', true);
        $moment->save();

        return ApiResponse::ok(['moment' => $moment->toPayload()]);
    }

    /**
     * 删除动态（**软删**）。
     *
     * 用法：
     *   DELETE /api/v1/admin/moments/7
     *   200 → data: {}
     *
     * 路由权限：`moment.delete`
     *
     * @param  \App\Modules\Content\Models\Moment  $moment  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function destroy(Moment $moment): JsonResponse
    {
        $moment->delete();

        return ApiResponse::ok();
    }
}
