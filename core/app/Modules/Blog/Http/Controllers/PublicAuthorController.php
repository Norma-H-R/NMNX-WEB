<?php

declare(strict_types=1);

/**
 * PublicAuthorController —— 作者的公开资料（**补上一处缺口**）
 *
 * 本文件属于 core（纯 API 后端）。
 * 用途：给官网 `face` 的 `/u/{id}`（作者主页）与**博客详情页左侧那张作者卡**供数。
 * 谁在调：`routes/api.php` 的 `/api/v1/public/authors/{id}` 与 `/{id}/blogs`。
 *
 * **为什么之前没有**：这两个接口在 `face/app/composables/useBlog.ts` 里早就被前端调着
 * （`fetchAuthor` / `fetchAuthorBlogs`），但后端一直没实现 —— 前端只能拿本地假数据顶着。
 * 所以 `/u/{id}` 整页、以及博客详情页的作者卡，看到的都是**编出来的人**。
 *
 * ⚠️ **诚实边界**（重要，别以为这里返回的是完整资料）：
 *   前端类型 `AuthorProfile` 里有三个"主页装修"字段 —— `hue` / `banner` / `decorated`，
 *   而 `users` 表里**根本没有这三列**（`User` 的 fillable 只有 name/email/phone/status/tier/points/role_id）。
 *   所以：
 *     · `banner` 返回 **null**、`decorated` 返回 **false**（前端本来就按"占位块"渲染 null ✓）；
 *     · `hue` **按 id 派生**（`(id * 47) % 360`）—— 不是存出来的，但同一个作者永远同一个色，
 *       这样作者卡的主题色不会因为"没装修"而消失。真做装修功能时要加列，并把这里改掉。
 *   **不编造其它字段** —— 库里没有的一律为空，让前端自己决定怎么显示空值。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/coordination.md（这次统筹盘点里列的第 2 项缺口）
 */

namespace App\Modules\Blog\Http\Controllers;

use App\Models\User;
use App\Modules\Blog\Models\Blog;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

final class PublicAuthorController
{
    /**
     * 作者的公开资料（含累计统计）。
     *
     * 用法：
     *   GET /api/v1/public/authors/3
     *   200 → data: { id, public_id, name, bio, hue, banner, decorated, stats:{posts,like,favorite,view} }
     *
     * 边界/注意：
     *   1. **只出"有已发布博客的人"吗？不 —— 任何存在的用户都能查到。**
     *      但统计只算**已发布**的博客（草稿不该进公开的"他写了多少篇"）。
     *   2. 找不到就是 404（`SYS_NOT_FOUND`），不区分"没有这个人"和"这个人没写过东西"。
     *   3. **不返回邮箱/手机/状态** —— 这是公开接口，任何匿名访客都能调，
     *      把联系方式吐出去等于送一份通讯录。
     *
     * @param  int  $id  用户 id（路由参数）
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  找不到（404）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    主页装修（hue/banner/decorated 三列）落地后，把派生色改成读列
     */
    public function show(int $id): JsonResponse
    {
        $user = User::query()->whereKey($id)->first();

        if ($user === null) {
            throw new ApiException(ErrorCode::SYS_NOT_FOUND);
        }

        return ApiResponse::ok($this->present($user));
    }

    /**
     * 某个作者的**已发布**博客列表。
     *
     * 用法：
     *   GET /api/v1/public/authors/3/blogs
     *   200 → data: { items: [ …blog… ], total }
     *
     * 边界/注意：
     *   1. **只出已发布** —— 作者主页是公开页面，不能把他的草稿列出来（那是他自己的东西）。
     *   2. 与 `/public/blogs` 用**同一套出参结构**（`slug/title/excerpt/cover/tags/stats/...`），
     *      这样前端可以复用同一个卡片组件。**列表不带 `body_html`**（省流量）。
     *   3. 作者不存在时返回**空列表**而不是 404 —— 前端把"作者页"和"作品列表"当两个请求发，
     *      一个 404 会让整页进错误分支，而"这个人还没写过"其实很正常。
     *
     * @param  int  $id  用户 id
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function blogs(int $id): JsonResponse
    {
        $blogs = Blog::query()
            ->where('user_id', $id)
            ->where('status', Blog::STATUS_PUBLISHED)
            ->orderByDesc('published_at')
            ->get();

        return ApiResponse::ok([
            'total' => $blogs->count(),
            'items' => $blogs->map(fn (Blog $blog): array => $this->presentBlog($blog))->all(),
        ]);
    }

    /**
     * 整理作者资料。
     *
     * 边界/注意：
     *   `bio` 用 `getAttribute()` **防御式**取 —— 这个列是否存在还没确认（member 资料字段
     *   是分几次迁移加的），取不到就是空串，**不要让一个可选字段把整个接口打成 500**。
     *
     * @param  \App\Models\User  $user  用户
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function present(User $user): array
    {
        $published = Blog::query()
            ->where('user_id', $user->getKey())
            ->where('status', Blog::STATUS_PUBLISHED);

        $ids = (clone $published)->pluck('id');

        return [
            'id' => $user->getKey(),
            'public_id' => $user->public_id,
            'name' => $user->name,
            'bio' => (string) ($user->getAttribute('bio') ?? ''),
            /*
             * 装修三件套：库里没有列，给的是一致但**非持久**的降级值。
             * 见类注释 —— 这里刻意不假装"有装修"，只保证颜色稳定、占位块正常。
             */
            'hue' => ($user->getKey() * 47) % 360,
            'banner' => null,
            'decorated' => false,
            'stats' => [
                'posts' => $ids->count(),
                // 用 SUM 而不是遍历：作者可能有几百篇，遍历会把内存拉满
                'like' => (int) Blog::query()->whereIn('id', $ids)->sum('like_count'),
                'favorite' => (int) Blog::query()->whereIn('id', $ids)->sum('favorite_count'),
                'view' => (int) Blog::query()->whereIn('id', $ids)->sum('view_count'),
            ],
        ];
    }

    /**
     * 整理一条博客（与 `/public/blogs` 的列表结构保持一致，便于前端复用卡片）。
     *
     * @param  \App\Modules\Blog\Models\Blog  $blog  博客
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function presentBlog(Blog $blog): array
    {
        return [
            'id' => $blog->getKey(),
            'slug' => $blog->slug,
            'title' => $blog->title,
            'excerpt' => $blog->excerpt,
            'cover' => $blog->cover_url,
            'tags' => $blog->tags ?? [],
            'stats' => [
                'like' => $blog->like_count,
                'favorite' => $blog->favorite_count,
                'block' => $blog->block_count,
                'view' => $blog->view_count,
                'comment' => $blog->comment_count,
            ],
            'status' => $blog->status,
            'published_at' => $blog->published_at?->toIso8601String(),
            'updated_at' => $blog->updated_at?->toIso8601String(),
        ];
    }
}
