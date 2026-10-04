<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建 moments（动态）与 announcements（公告）两张表 —— 官方内容的另两块
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块（模块 02）。
 * `02-content.md` 里这个模块的职责就是三块：**文章 / 动态 / 公告**。
 * 文章的表与接口已落地（`posts` + `AdminPostController` + `PublicPostController`），这里是另两块。
 *
 * ⚠️ **两处刻意偏离规格**（规格原文只给了最少字段，说"别提前设计"；
 *    但真做起来有两件事躲不开，偏离的理由写在下面，改回去要先想清楚）：
 *
 *   1. **都加了 `status`（draft/published/hidden）**
 *      规格没写状态字段。但"后台编辑 → 官网展示"必然包含"还没写完先存起来"这个动作，
 *      没有状态就只能靠"直接发布" —— 那等于把草稿暴露在官网上。
 *   2. **正文用 `body_md` + `body_html`**（规格里叫 `body`）
 *      与 `posts`/`blogs` 统一：**服务端渲染、前端只展示 HTML**。
 *      全项目只有一个渲染入口（`Support\Markdown`，安全选项钉死在里面），
 *      不这么统一就会出现"公告这块忘了过滤"的 XSS 口子。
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
     *   1. `moments` 是**短内容**（一两句话），所以没有标题、没有摘要字段；
     *      它在官网首页那条"动态流"里出现，不单独开详情页。
     *   2. `announcements` 有 `starts_at` / `ends_at` —— 它是**有展示窗口**的
     *      （比如"双十一活动"只在某段时间挂出来），这与文章"发布就一直在"不同。
     *   3. 公告的 `level` 决定前端样式（info 普通 / warning 注意 / critical 严重），
     *      **后端只存值、不判权重**（颜色是展示层的事）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('moments', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->text('body_md')->comment('内容 **Markdown 源**（短内容，一两句话为主）');
            $table->text('body_html')->nullable()->comment('渲染好的 HTML（服务端渲染缓存，前端直接展示）');
            $table->string('status', 16)->default('draft')->comment('draft 草稿 | published 已发布 | hidden 已下架');
            $table->boolean('is_pinned')->default(false)->comment('置顶（动态流里要能把重要的一条顶住）');
            $table->foreignId('author_id')->nullable()->comment('发布者（admins 表）；留空表示系统自动发布')->constrained('admins')->nullOnDelete();
            $table->timestamp('published_at')->nullable()->comment('发布时间；草稿为 null');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');
            $table->softDeletes()->comment('软删时间');

            // 官网动态流：已发布的，置顶优先 + 时间倒序
            $table->index(['status', 'is_pinned', 'published_at'], 'moments_feed_index');
        });

        Schema::create('announcements', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->string('title', 200)->comment('公告标题');
            $table->longText('body_md')->comment('正文 **Markdown 源**');
            $table->longText('body_html')->nullable()->comment('渲染好的 HTML（服务端渲染缓存）');
            $table->string('level', 16)->default('info')->comment('info 普通 | warning 注意 | critical 严重（**只存值，颜色在前端**）');
            $table->string('status', 16)->default('draft')->comment('draft 草稿 | published 已发布 | hidden 已下架');
            $table->timestamp('starts_at')->nullable()->comment('开始展示时间。null = 立刻生效 —— 公告**有展示窗口**，与文章不同');
            $table->timestamp('ends_at')->nullable()->comment('结束展示时间。null = 一直挂到手动下架');
            $table->foreignId('author_id')->nullable()->comment('发布者（admins 表）')->constrained('admins')->nullOnDelete();
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');
            $table->softDeletes()->comment('软删时间');

            // 官网取"当前应当展示的公告"：已发布 + 在窗口内
            $table->index(['status', 'starts_at', 'ends_at'], 'announcements_window_index');
        });
    }

    /**
     * 回滚迁移。
     *
     * 用法：
     *   php artisan migrate:rollback
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function down(): void
    {
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('moments');
    }
};
