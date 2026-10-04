<?php

declare(strict_types=1);

/**
 * AdminOverviewController —— 后台概览的统计数字（模块 0 Support）
 *
 * 本文件属于 core（纯 API 后端）的 Support 模块。
 * 用途：给后台首页那些"总览卡片"供数 —— 它此前是**整页死数据**（`overviewData.ts`）。
 * 谁在调：`routes/api.php` 的 `GET /api/v1/admin/overview`。
 *
 * ## 为什么算在 Support 模块而不是某一业务模块
 *
 *   它**横跨所有模块**（用户数、内容数、待办数）——
 *   放进任何一个业务模块都会形成"那个模块要依赖其它所有模块"的怪结构。
 *   Support 是"横切能力"的家（Taxonomy 也在那儿），放这里最合适。
 *
 * ## ⚠️ 统计接口最容易变成性能事故，所以三条纪律
 *
 *   1. **每个数字一条 COUNT**，不做"一次拉全表再在 PHP 里数" ——
 *      后者在数据量上来后会把内存吃光（把 40 万行博客读进 PHP 只为了 count）;
 *   2. **只给"关于数量"的数字，不给明细** —— 概览页要的是"有多少"，
 *      点进去才看明细。混在一起会变成第二个内容列表接口;
 *   3. **待办数是"需要人去处理的东西"** —— 那才是概览页真正的价值
 *      （"有多少内容"只是背景。"有 3 条申请没人管"才是我该动手的）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     admin/src/views/admin/data/overviewData.ts
 */

namespace App\Modules\Support\Http\Controllers;

use App\Modules\Blog\Models\Blog;
use App\Modules\Content\Models\Announcement;
use App\Modules\Content\Models\Post;
use App\Modules\Forum\Models\ForumPost;
use App\Modules\Forum\Models\ModeratorApplication;
use App\Modules\Media\Models\MediaAccount;
use App\Modules\Media\Models\Upload;
use App\Modules\Product\Models\Product;
use App\Modules\Product\Models\TrialApplication;
use App\Modules\Support\Http\ApiResponse;
use App\Models\User;
use Illuminate\Http\JsonResponse;

final class AdminOverviewController
{
    /**
     * 概览数字。
     *
     * 用法：
     *   GET /api/v1/admin/overview
     *   200 → data: { content: {…}, users: {…}, pending: {…} }
     *
     * 路由权限：`system.read` —— 它是"看全站家底"，不是某一模块的权限。
     *
     * 边界/注意：
     *   1. **`pending` 是这一页的主角**：它回答"有没有活儿要我干"。
     *      其余都是背景数字；
     *   2. 所有计数都用**模型的 `count()`**（不 `get()->count()`），
     *      也**不加载任何关联** —— 概览不需要任何一行内容;
     *   3. 数字都出成 **int**（有些驱动会把 COUNT 返回成字符串，
     *      前端拿去做算术会变成字符串拼接 —— "3" + 1 = "31" 那种）。
     *
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    加"最近 N 天趋势"（需要按天聚合，现在没数据支撑，先不做）
     */
    public function index(): JsonResponse
    {
        return ApiResponse::ok([
            // 内容家底（背景数字）
            'content' => [
                'blogs' => (int) Blog::query()->count(),
                'forum_posts' => (int) ForumPost::query()->count(),
                'posts' => (int) Post::query()->count(),
                'products' => (int) Product::query()->count(),
                'announcements' => (int) Announcement::query()->count(),
                'uploads' => (int) Upload::query()->count(),
            ],

            // 用户与渠道
            'users' => [
                'members' => (int) User::query()->count(),
                'media_accounts' => (int) MediaAccount::query()->count(),
            ],

            /*
             * 待办：**这一页真正要回答的问题**（"有没有活儿等我干"）。
             * ⚠️ 这些数字会随着运营处理而降到 0 —— 那正是它有用的表现。
             */
            'pending' => [
                'trial_applications' => (int) TrialApplication::query()->pending()->count(),
                'moderator_applications' => (int) ModeratorApplication::query()->pending()->count(),
                // 未发布的草稿：不是"必须处理"，但值得提醒（挂着的东西容易被忘掉）
                'draft_posts' => (int) Post::query()->where('status', Post::STATUS_DRAFT)->count(),
                'draft_announcements' => (int) Announcement::query()->where('status', Announcement::STATUS_DRAFT)->count(),
            ],
        ]);
    }
}
