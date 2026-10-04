<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建 posts 表 —— 官网**官方文章**（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块，按 `docs/modules/02-content.md` 实现。
 * 用途：后台编辑文章 → 存库 → 官网 `face` 读取展示（用户要的"后端改了前端能看到"）。
 *
 * ⚠️ **这是"文章"，不是"博客"**（用户 2026-10-04 明确划界）：
 *   - **文章** = 官方发布、**通用内容**（可复用：公告/说明/长文都用它）→ 本模块（02）
 *   - **博客** = 会员投稿的 UGC → 模块 10 Blog（博主的模块）
 *   - **论坛** = 会员讨论 → 模块 11 Forum
 *   三者**表分开、接口分开**，唯一共用的是「通用评论/互动」那套多态表与 Markdown 渲染。
 *
 * 字段口径与博客保持一致（`body_md` + `body_html`、`status`、`published_at`），
 * 这样"文章"和"博客"的详情页在**前端可以用同一个渲染组件**，后端写起来也能互相抄。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

return new class extends Migration
{
    /**
     * 执行迁移。
     *
     * 用法：
     *   php artisan migrate
     *
     * 边界/注意：
     *   1. `slug` 全局唯一，对外标识（详情页 URL 可读）。
     *   2. **正文存两份**：`body_md` 是唯一真实来源、`body_html` 是服务端渲染缓存 ——
     *      与博客同一套规矩（前端**不许**自己渲染 Markdown）。
     *   3. `author_id` 指向**管理员**（`admins` 表）而不是会员 ——
     *      文章是官方发布的，作者是运营方的人。这也让"谁发的"能追溯。
     *   4. `moments`（动态）与 `announcements`（公告）同构，但字段更简单；
     *      按规格"**别提前设计**"，等真要用再加，本文件只建 `posts`。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    `moments` / `announcements` 两张表与接口
     */
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $table): void {
            $table->id()->comment('自增主键。对外用 slug');
            $table->string('slug', 190)->unique()->comment('对外标识，全局唯一；发布后不宜再改（旧链接会断）');
            $table->string('title', 200)->comment('标题');
            $table->string('excerpt', 500)->default('')->comment('摘要（列表卡片用）');
            $table->longText('body_md')->comment('正文 **Markdown 源** —— 唯一真实来源，后台再次编辑用这份');
            $table->longText('body_html')->nullable()->comment('正文渲染好的 HTML（服务端渲染缓存，前端直接展示）');
            $table->string('category', 32)->default('general')->comment('分类短键（general 通用 / guide 指南 / notice 说明…）。**先用字符串，别过早建分类表**');
            $table->json('tags')->nullable()->comment('标签数组（JSON），与博客同一套做法');
            $table->string('status', 16)->default('draft')->comment('draft 草稿 | published 已发布 | hidden 已下架');
            $table->boolean('is_pinned')->default(false)->comment('置顶（官网列表要能把它顶到最前）');
            $table->unsignedInteger('view_count')->default(0)->comment('阅读数（冗余计数）');
            $table->foreignId('author_id')->nullable()->comment('发布者（admins 表，官方的人）。留空允许"系统自动发布"')->constrained('admins')->nullOnDelete();
            $table->timestamp('published_at')->nullable()->comment('发布时间；草稿为 null');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');
            $table->softDeletes()->comment('软删时间。删了可恢复，且不影响已关联的评论');

            // 官网列表：已发布的按"置顶优先 + 发布时间倒序"取
            $table->index(['status', 'is_pinned', 'published_at'], 'posts_list_index');
            $table->index('category', 'posts_category_index');
        });
    }

    /**
     * 回滚迁移。
     *
     * 用法：
     *   php artisan migrate:rollback
     *
     * 边界/注意：
     *   ⚠️ 回滚**不会**清 `comments` / `reactions` 里 `target_type='post'` 的行（如果将来接了评论），
     *   那些会变成孤儿数据。演示环境无所谓，生产回滚要另行清理。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function down(): void
    {
        Schema::dropIfExists('posts');
    }
};
