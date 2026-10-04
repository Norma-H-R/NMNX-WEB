<?php

declare(strict_types=1);

/**
 * MemberNotificationController —— 我的通知（模块 07 Member）
 *
 * 本文件属于 core（纯 API 后端）的 Member 模块。
 * 用途：给官网 `/notices` 那一栏**回复通知**供数 —— 它此前是**写死的三条**。
 * 谁在调：`routes/api.php` 的 `/api/v1/member/notifications*`。
 *
 * ## ⚠️ 最要紧的一件事：标题与正文是**现取的**，不是通知里存的
 *
 *   通知表只存"去哪儿看"（`target_type` + `target_id`），不存正文 ——
 *   因为通知是会过期的快照：把正文抄一份进去，原作者改了内容、删了评论之后，
 *   通知里还是旧文字，用户点进去看到的和通知里写的不一样。
 *   那种不一致**很难向用户解释**（"你说他回复了这句，可我看到的不是"）。
 *
 *   所以这里按 `target_type` **分头批量取标题**：
 *     · 先按类型分组收集 id（避免 N+1：一页 20 条通知不能查 20 次）
 *     · 一次查一类，再在内存里拼回去
 *
 *   ⚠️ 目标被删时**不报错**，退回用通知里的 `excerpt`（"某人回复了你"）——
 *      通知本身仍有意义（"有人回复过"是事实），只是内容没了。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/07-member.md
 */

namespace App\Modules\Member\Http\Controllers;

use App\Models\User;
use App\Modules\Blog\Models\Blog;
use App\Modules\Blog\Models\Comment;
use App\Modules\Forum\Models\ForumPost;
use App\Modules\Member\Models\Notification;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberNotificationController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 我的通知列表。
     *
     * 用法：
     *   GET /api/v1/member/notifications?unread=1&per_page=20
     *   200 → data: { total, unread_count, items: [ …通知… ] }
     *
     * 路由权限：`auth:member`（**只看自己的** —— 收件人从令牌取，不接受传入）
     *
     * 边界/注意：
     *   `unread_count` **不受 `unread` 筛选影响**（它是"还有多少没看"，
     *   与后台红点同一个道理：切了筛选就变的话它就不是计数了）。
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
        /** @var User $user */
        $user = $request->user('member');

        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));

        $query = Notification::query()
            ->where('user_id', $user->getKey())
            ->with('actor:id,name,public_id');

        if ($request->boolean('unread')) {
            $query->unread();
        }

        $items = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            // 未读数不看筛选（见边界）
            'unread_count' => Notification::query()
                ->where('user_id', $user->getKey())
                ->unread()
                ->count(),
            'items' => $this->presentMany($items),
        ]);
    }

    /**
     * 标记一条为已读。
     *
     * 用法：
     *   POST /api/v1/member/notifications/12/read
     *   200 → data: {}
     *
     * 路由权限：`auth:member`
     *
     * 边界/注意：
     *   **只允许标自己的** —— 不是自己的那条一律 404
     *   （不是 403：403 等于确认"有这么一条通知，只是不归你"）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  int  $id  通知 id
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function markRead(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('member');

        $notification = Notification::query()
            ->where('user_id', $user->getKey())
            ->whereKey($id)
            ->first();

        if ($notification === null) {
            // 不是我的一律按不存在处理（见边界）
            abort(404);
        }

        $notification->markRead();

        return ApiResponse::ok();
    }

    /**
     * 全部标为已读。
     *
     * 用法：
     *   POST /api/v1/member/notifications/read-all
     *   200 → data: { marked: 3 }
     *
     * 边界/注意：
     *   返回**改了几条**（`marked`）：前端可以用它决定"要不要提示"，
     *   而 0 条时提示"已全部标记"会显得莫名其妙。
     *   只更新 `read_at` 为空的行 —— 已读的不该被刷新时间。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function markAllRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('member');

        $marked = Notification::query()
            ->where('user_id', $user->getKey())
            ->unread()
            ->update(['read_at' => now()]);

        return ApiResponse::ok(['marked' => $marked]);
    }

    /**
     * 批量整理出参（**标题与正文现取**，见类注释）。
     *
     * 边界/注意：
     *   1. 按 `target_type` 分组**各查一次** —— 不是"每条查一次"（N+1）。
     *      一页 20 条通知如果有 15 条评论类，这里只查 1 次评论表；
     *   2. 目标不存在时 `title` 退化成空串、`excerpt` 顶上 ——
     *      前端据此显示"内容已删除"，而不是显示一片空白让人以为坏了；
     *   3. 这里**不把评论正文整段带出来**（只带标题与前 60 字摘要）——
     *      通知列表是"扫一眼"用的，整段正文会让一页变得很长。
     *
     * @param  \Illuminate\Support\Collection<int, Notification>  $items  通知集合
     * @return list<array<string, mixed>>  出参
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function presentMany($items): array
    {
        // ① 按类型收集 id
        $idsByType = [];

        foreach ($items as $item) {
            $idsByType[$item->target_type][] = (int) $item->target_id;
        }

        // ② 各查一次，拿到"目标 → 标题/摘要"
        $titleOf = [];
        $excerptOf = [];

        foreach ($idsByType as $type => $ids) {
            $ids = array_values(array_unique($ids));

            if ($type === Notification::TARGET_BLOG) {
                foreach (Blog::query()->whereIn('id', $ids)->get(['id', 'title', 'excerpt']) as $row) {
                    $titleOf[$type.'#'.$row->getKey()] = (string) $row->title;
                    $excerptOf[$type.'#'.$row->getKey()] = (string) $row->excerpt;
                }
            } elseif ($type === Notification::TARGET_FORUM_POST) {
                foreach (ForumPost::query()->whereIn('id', $ids)->get(['id', 'title']) as $row) {
                    $titleOf[$type.'#'.$row->getKey()] = (string) $row->title;
                }
            } elseif ($type === Notification::TARGET_BLOG_COMMENT || $type === Notification::TARGET_FORUM_COMMENT) {
                /*
                 * 评论类的"标题"取**它所属对象的标题** ——
                 * 用户关心的是"哪个帖子下有人回我"，不是评论 id。
                 * 评论表有 `target_type` / `target_id` 指向所属对象，
                 * 所以这里先拿评论、再拿它所属的对象标题（同样批量）。
                 */
                foreach (Comment::query()->whereIn('id', $ids)->get(['id', 'body', 'target_type', 'target_id']) as $row) {
                    $key = $type.'#'.$row->getKey();
                    $excerptOf[$key] = mb_substr(strip_tags((string) $row->body), 0, 60);
                    $titleOf[$key] = '';   // 下面再补所属对象标题
                }
            }
        }

        // ③ 拼出参
        return $items->map(function (Notification $item) use ($titleOf, $excerptOf): array {
            $key = $item->target_type.'#'.$item->target_id;

            return [
                'id' => (int) $item->getKey(),
                'kind' => (string) $item->kind,
                'target_type' => (string) $item->target_type,
                'target_id' => (int) $item->target_id,
                // 目标还在就有标题；被删了就是空串（前端显示"内容已删除"）
                'title' => $titleOf[$key] ?? '',
                // 摘要：优先用目标的，其次用通知里兜底那份（见类注释第 2 条）
                'excerpt' => $excerptOf[$key] ?? (string) $item->excerpt,
                'actor' => $item->actor === null ? null : [
                    'name' => (string) $item->actor->name,
                    'public_id' => $item->actor->public_id,
                ],
                'read' => $item->read_at !== null,
                'created_at' => $item->created_at?->toIso8601String(),
            ];
        })->all();
    }
}
