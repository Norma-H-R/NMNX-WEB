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
 * ## 装修四件套已接真列（2026-10-05 改动）
 *
 *   前端类型 `AuthorProfile` 里的 `hue` / `banner` / `avatar` / `decorated`
 *   **此前是硬编码的降级值**（`banner` 恒 null、`decorated` 恒 false、`hue` 按 id 派生）——
 *   那时 `users` 表确实没有这几列，属于有意的占位。
 *
 *   现在列已经落地（迁移 `2026_10_05_140000_add_profile_decor_and_create_notifications`），
 *   写侧是 `MemberProfileController`（`PATCH /api/v1/member/profile/decor`），
 *   所以这里改成**读真实值**。
 *
 *   ⚠️ 不改的话会出现最迷惑的一种断链：**用户自己看得到装修、别人看不到** ——
 *      因为写进库了、读却读的假值，而前端当时还留着 localStorage 缓存兜底。
 *
 * ⚠️ **仍然不编造**：只有 `hue` 在**没设过**时才按 id 派生（让"没装修的人"页页同色，
 *    而不是所有人一个色）；`banner` / `avatar` 没设就是 **null**，前端按占位块渲染。
 *    其它字段（邮箱/手机/状态）一律不出 —— 这是匿名可调的公开接口。
 *
 * @version 0.2.0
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
     *   200 → data: { id, public_id, name, bio, hue, banner, avatar, decorated, stats:{posts,like,favorite,view} }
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
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无（装修四列已落地并读真值）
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

        /*
         * 装修四件套：**读 `users` 表上的真实列**（迁移 2026_10_05_140000 加的）。
         *
         * ⚠️ 这里此前返回的是**硬编码的降级值**（`hue` 按 id 派生、`banner` 恒 null、
         *    `decorated` 恒 false）—— 那时列还不存在，属于有意的占位。
         *    现在列已经落地、`/member/profile/decor` 也能写了，**再返回假值就成了断链**：
         *    用户在装修面板换的头图存进了库，别人打开他的主页却看不到
         *    （而自己看得到 —— 因为前端还读着 localStorage，两边不一致最迷惑）。
         *
         * 三个字段的口径：
         *   · `hue`      —— 设过就用它；**没设过（null）才按 id 派生**。
         *                   派生而非给常量，是为了"没装修的人页页同色"，看着不糊。
         *   · `banner`   —— 没上传就是 null，前端渲染占位块（它本来就按 null 处理）。
         *   · `decorated`—— **任意一项装修过**即为 true，让前端能切默认样式。
         */
        $hue = $user->getAttribute('hue');
        $banner = $user->getAttribute('banner_url');
        $avatar = $user->getAttribute('avatar_url');
        $bio = (string) ($user->getAttribute('bio') ?? '');

        return [
            'id' => $user->getKey(),
            'public_id' => $user->public_id,
            'name' => $user->name,
            'bio' => $bio,
            'hue' => $hue === null ? ($user->getKey() * 47) % 360 : (int) $hue,
            'banner' => $banner,
            // 头像要给出去 —— 前端 `AuthorProfile.avatar` 就是从这里来的
            'avatar' => $avatar,
            'decorated' => ($banner !== null) || ($avatar !== null) || ($bio !== '') || ($hue !== null),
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
