<?php

declare(strict_types=1);

/**
 * AdminForumController —— 后台论坛管理（模块 11 R19）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块，按 `docs/modules/11-forum.md` 实现。
 * 用途：跨版块的帖子列表、置顶 / 取消置顶、删除（软删）。
 * 谁在调：`routes/api.php` 里 `/api/v1/admin/forum/*`（`auth:admin` + `permission:forum.*`）。
 *
 * ⚠️ **为什么没有"下架"接口**（这是刻意留白的，不是漏了）：
 *   `forum_posts.status` 有这个字段（`normal` / `hidden`），但权限目录里
 *   **没有对应的 key**（只有 lock / move / delete 这类）。
 *   而拿 `forum.post.edit` 顶替不行 —— 那个基线里只有 owner 有，admin 会直接 403。
 *   要开这个功能，先按规矩在 `PermissionRegistry` 登记一个 `forum.post.hide`，再来挂路由。
 *   详见 `docs/modules/11-forum.md` 的「后台接口」一节。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Http\Controllers;

use App\Modules\Forum\Http\Requests\PostRequest;
use App\Modules\Forum\Models\ForumPost;
use App\Modules\Forum\Services\ForumService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminForumController
{
    /**
     * 构造：注入论坛服务。
     *
     * @param  ForumService  $forum  版块与帖子读写
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function __construct(
        private readonly ForumService $forum,
    ) {}

    /**
     * 帖子列表（跨版块，**含已下架**）。
     *
     * 用法：
     *   GET /api/v1/admin/forum/posts?board=strategy&keyword=止盈&page=1
     *   200 → data: { "items": [ { …, "status":"normal", "is_pinned":false } ] }
     *         meta: { page, per_page, total }
     *
     * 边界/注意：
     *   与公开列表的两点不同：**不筛状态**（后台要看得见已下架的）、
     *   排序按 `created_at` 而不是"置顶 + 最后回复" ——
     *   后台关心的是"最近提交了什么"，置顶帖不该在后台被顶到最前。
     *
     * @param  Request  $request  请求（读 query 上的 board / keyword）
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $page = $this->forum->adminList([
            'board' => $request->query('board'),
            'keyword' => $request->query('keyword'),
        ]);

        return ApiResponse::ok(
            [
                'items' => $page->getCollection()
                    ->map(fn (ForumPost $post): array => $this->forum->toPayload($post))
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
     * 单个帖子（查看详情 / 编辑回显用）。
     *
     * 用法：
     *   GET /api/v1/admin/forum/posts/12
     *   200 → data: { "post": { …, "body_html":"…", "body_md":"## …" } }
     *
     * 边界/注意：
     *   **带 `body_md`**（Markdown 源）—— 编辑表单要拿它回填编辑器。
     *   只给渲染后的 HTML 的话，用户一编辑就会把 Markdown 结构弄丢。
     *
     * @param  ForumPost  $post  路由模型绑定的目标帖子
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function show(ForumPost $post): JsonResponse
    {
        return ApiResponse::ok(['post' => $this->forum->toPayload($post, withBody: true)]);
    }

    /**
     * 置顶 / 取消置顶。
     *
     * 用法：
     *   POST /api/v1/admin/forum/posts/12/pin
     *   { "pinned": true }     // 不传默认 true
     *   200 → data: { "post": { …, "is_pinned":true } }
     *
     * 边界/注意：
     *   权限是 `forum.post.pin`，基线里 **owner 与 moderator 都有** ——
     *   置顶是版主的日常操作，不必每次都找超管。
     *   服务层用 `forceFill`（`is_pinned` 不在 `fillable` 里，见那边注释）。
     *
     * @param  Request  $request  请求（读 `pinned`）
     * @param  ForumPost  $post  目标帖子
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function pin(Request $request, ForumPost $post): JsonResponse
    {
        $updated = $this->forum->setPinned($post, $request->boolean('pinned', true));

        return ApiResponse::ok(['post' => $this->forum->toPayload($updated)]);
    }

    /**
     * 删除帖子（软删）。
     *
     * 用法：
     *   DELETE /api/v1/admin/forum/posts/12
     *   200 → data: {}
     *
     * 边界/注意：
     *   走的是**软删**（表上有 `deleted_at`）：评论与互动都指着它，
     *   物理删会留下一堆指向不存在对象的记录。
     *   ⚠️ 这里**不做作者校验** —— 权限由 `forum.post.delete` 保证
     *   （基线里 owner / admin / moderator 都有），而后台本来就该能删任何帖。
     *   所以调用 `ForumService::delete()` 前要先"跳过归属检查"，
     *   见这个方法的实现（用模型自身的 `delete()` + 版块计数维护）。
     *
     * @param  ForumPost  $post  目标帖子
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function destroy(ForumPost $post): JsonResponse
    {
        $this->forum->deleteAsAdmin($post);

        return ApiResponse::ok();
    }
}
