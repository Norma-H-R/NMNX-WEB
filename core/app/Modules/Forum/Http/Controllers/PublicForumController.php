<?php

declare(strict_types=1);

/**
 * PublicForumController —— 论坛的公开读入口（模块 11）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块，按 `docs/modules/11-forum.md` 实现。
 * 用途：版块列表、帖子列表、帖子详情。**官网 SSR 与爬虫直接吃这一组**。
 * 谁在调：`routes/api.php` 里 `/api/v1/public/forum/*`。
 *
 * ⚠️ 这一组**必须无鉴权**：官网是 SSR + SEO 的，加鉴权爬虫就拿不到内容。
 * 帖子的评论与互动**不在这个控制器里** —— 它们走通用接口
 * `/api/v1/comments?target_type=forum_post&target_id={id}`（模块 10 的 CommentController）。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Http\Controllers;

use App\Modules\Forum\Models\ForumBoard;
use App\Modules\Forum\Models\ForumPost;
use App\Modules\Forum\Services\ForumService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicForumController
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
     * 版块列表（公开）。
     *
     * 用法：
     *   GET /api/v1/public/forum/boards
     *   200 → data: { "items": [ { "slug":"strategy", "name":"策略讨论",
     *                             "post_count":12, "reply_count":34, "last_reply_at":"…" } ] }
     *
     * 边界/注意：
     *   三个计数都是**冗余列**，直接读，这里不做 COUNT。
     *   版块列表是首页级别的接口，每次 COUNT + MAX 会把首页拖慢。
     *
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function boards(): JsonResponse
    {
        return ApiResponse::ok([
            'items' => $this->forum->boards()
                ->map(static fn (ForumBoard $board): array => [
                    'id' => (int) $board->getKey(),
                    'slug' => (string) $board->slug,
                    'name' => (string) $board->name,
                    'description' => (string) $board->description,
                    'hue' => (int) $board->hue,
                    'post_count' => (int) $board->post_count,
                    'reply_count' => (int) $board->reply_count,
                    'last_reply_at' => $board->last_reply_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * 帖子列表（公开）。
     *
     * 用法：
     *   GET /api/v1/public/forum/posts?board=strategy&keyword=止盈&page=1
     *   200 → data: { "items": [ { …, "is_pinned":true, "board":{…} } ] }
     *         meta: { "page":1, "per_page":20, "total":45 }
     *
     * 边界/注意：
     *   **排序规则固定**（置顶在前、其余按最后回复倒序），不接受前端传 `sort` ——
     *   论坛的排序是产品决定，不是用户偏好。要改就改服务层一处。
     *
     * @param  Request  $request  请求（读 query 上的 board / keyword）
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function posts(Request $request): JsonResponse
    {
        $page = $this->forum->publicList([
            'board' => $request->query('board'),
            'keyword' => $request->query('keyword'),
            // ⚠️ 必须把 `per_page` 透进服务层，否则前端传了也不认（见 ForumService::publicList 的注释）
            'per_page' => $request->integer('per_page') ?: null,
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
     * 帖子详情（公开）。
     *
     * 用法：
     *   GET /api/v1/public/forum/posts/t-strategy-12
     *   200 → data: { "post": { …, "body_html":"<h2>…</h2>" } }
     *
     *   404 → SYS_NOT_FOUND（不存在 **或** 已下架）
     *
     * 边界/注意：
     *   详情带 `body_html`（服务端渲染好的正文），列表不带。
     *   前端**不要**自己渲染 Markdown —— 两份渲染器必然有细节差异。
     *
     * @param  string  $slug  帖子对外标识
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    浏览量递增（需要"同一人短时间不重复计"的策略，单独设计后再加）
     */
    public function show(string $slug): JsonResponse
    {
        $post = $this->forum->findPublicBySlug($slug);

        return ApiResponse::ok(['post' => $this->forum->toPayload($post, withBody: true)]);
    }
}
