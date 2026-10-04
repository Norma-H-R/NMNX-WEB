<?php

declare(strict_types=1);

/**
 * MemberForumController —— 会员的发帖（模块 11）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块，按 `docs/modules/11-forum.md` 实现。
 * 用途：发帖、编辑、软删自己的帖子。
 * 谁在调：`routes/api.php` 里 `/api/v1/member/forum/posts*`（`auth:member`）。
 *
 * 权限判定（"这帖是不是我的"）不在控制器里写 —— 统一交给 ForumService，
 * 因为后台删除要跳过同一个检查，判定写两份迟早漂移。
 *
 * ⚠️ 帖子的**评论与互动不在这里**：走通用接口
 *    `/api/v1/comments?target_type=forum_post&target_id={id}`（模块 10）。
 *    这是"评论做成通用多态"的直接收益 —— 论坛一行新接口都不用加。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Http\Controllers;

use App\Models\User;
use App\Modules\Forum\Http\Requests\PostRequest;
use App\Modules\Forum\Models\ForumPost;
use App\Modules\Forum\Services\ForumService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

final class MemberForumController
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
     * 发帖。
     *
     * 用法：
     *   POST /api/v1/member/forum/posts
     *   { "board_id":1, "title":"止盈回撤怎么调", "body_md":"## 背景…", "tags":["策略"] }
     *   200 → data: { "post": { …, "slug":"t-strategy-46" } }
     *
     *   422 → SYS_VALIDATION（版块不存在 / 标题正文为空）
     *
     * 边界/注意：
     *   `slug` 由后端生成（形如 `t-{boardSlug}-{n}`），**不接受传入**。
     *   新帖**永远不会置顶**（`is_pinned` 不在可提交字段里）——
     *   置顶是后台动作，见 `AdminForumController::pin`。
     *
     * @param  PostRequest  $request  已校验的入参
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function store(PostRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('member');

        $post = $this->forum->create($user, $request->toPostData());

        return ApiResponse::ok(['post' => $this->forum->toPayload($post, withBody: true)]);
    }

    /**
     * 编辑自己的帖子。
     *
     * 用法：
     *   PUT /api/v1/member/forum/posts/12
     *   { "title":"新标题" }        ← 只传要改的字段
     *   200 → data: { "post": { … } }
     *
     *   404 → SYS_NOT_FOUND（不是作者 / 不存在）
     *   422 → SYS_VALIDATION（试图改 `board_id`，那是 `prohibited`）
     *
     * 边界/注意：
     *   `slug` 改了不生效（它是对外 URL 的一部分）；
     *   `board_id` 则是**直接报错**（换版块要走后台的 move 权限）。
     *
     * @param  PostRequest  $request  已校验的入参
     * @param  ForumPost  $post  路由模型绑定的目标帖子
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function update(PostRequest $request, ForumPost $post): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('member');

        $updated = $this->forum->update($user, $post, $request->toPostData());

        return ApiResponse::ok(['post' => $this->forum->toPayload($updated, withBody: true)]);
    }

    /**
     * 删除自己的帖子（软删）。
     *
     * 用法：
     *   DELETE /api/v1/member/forum/posts/12
     *   200 → data: {}
     *
     * 边界/注意：
     *   软删（表上有 `deleted_at`）：评论与互动都指着它，物理删会留下孤儿记录。
     *   版块计数会同步减 1（在服务层的同一事务里）。
     *
     * @param  PostRequest  $request  请求（取当前会员）
     * @param  ForumPost  $post  目标帖子
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function destroy(PostRequest $request, ForumPost $post): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('member');

        $this->forum->delete($user, $post);

        return ApiResponse::ok();
    }
}
