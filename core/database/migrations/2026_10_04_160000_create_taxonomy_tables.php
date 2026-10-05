<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建「全局分类与标签」（横切能力，服务文章 / 博客 / 论坛）
 *
 * 本文件属于 core（纯 API 后端），**不属于任何单一模块** ——
 * 分类与标签是横切的：文章（模块 02）、博客（模块 10）、论坛（模块 11）共用同一套。
 *
 * ⚠️ **这是一次明确的需求变更，如实记下**：
 *   `2026_10_04_130000_create_posts_table` 与 `docs/modules/02-content.md` 原先都写着
 *   「先用字符串」「标签/分类视需要再加，**别提前设计**」——
 *   当时的口径是"别为还没影的功能建表"。2026-10-04 用户明确要求：
 *   **分类与标签要全局，文章/博客/论坛都能调用，且其中一部分标签是官方私有的**。
 *   于是有了这一次迁移。**已执行的迁移不改**，所以这里不回头动 `posts` 表 ——
 *   `posts.category`(string) 与 `posts.tags`(json) **原样保留**（不删、不做数据迁移），
 *   新逻辑一律以本文件这四张表为准。
 *
 * 四张表：
 *   categories      全局分类
 *   tags            全局标签
 *   categorizables  多态关联：任意内容 ↔ 分类
 *   taggables       多态关联：任意内容 ↔ 标签
 *
 * 为什么用**多态关联表**而不是继续用 json 字段：
 *   json 字段只能回答"这篇内容有哪些标签"，回答不了"这个标签下有哪些内容"。
 *   而"全局标签"的价值恰恰在于反向查询（点一个标签看全站相关内容、统计每个标签的用量）。
 *   json 也不支持唯一约束与索引，重名、重复挂载都拦不住。
 *
 * ⚠️ `*_type` 存的是**模型全类名**（Laravel 多态的默认做法），
 *    形如 `App\Modules\Content\Models\Post`（**已经 33 个字符**）——
 *    所以这两列给 **128**，不要按"字符串"想当然地给 32，那会静默截断。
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
     *   1. **`is_private` 是这套表的核心字段之一**：`true` 表示"只有官方能挂"。
     *      会员侧接口必须**既不可见也不能挂**它 —— 只在前端隐藏是没用的。
     *   2. `slug` 全局唯一：它是对外标识（筛选用的 `?tag=xxx`）。
     *      两个不同用途的标签重名会让筛选结果连自己都说不清。
     *   3. `use_count` 是**冗余计数**：标签列表要显示"多少内容用了它"，
     *      每次都 `COUNT(*)` 会随标签数增长而变慢。一致性靠挂/摘时同事务 ±1。
     *   4. 关联表两处 `cascadeOnDelete`：分类/标签被删时，关联随之清掉；
     *      内容被删时同理（但内容多用软删，所以线上还会有指向"已删内容"的关联，
     *      那是可接受的 —— 反查内容时会自然过滤掉）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id()->comment('自增主键。对外用 slug');
            $table->string('slug', 64)->unique()->comment('对外标识，全局唯一（筛选用 ?category=xxx）');
            $table->string('name', 64)->comment('显示名');
            $table->string('description', 255)->default('')->comment('说明（后台列表里显示，帮助使用者选对）');
            $table->unsignedSmallInteger('hue')->default(200)->comment('主题色相（0-360）');
            $table->boolean('is_private')->default(false)->comment('私有：**只有官方能挂到内容上**，会员侧不可见也不能选');
            $table->unsignedSmallInteger('sort')->default(0)->comment('显示顺序');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            $table->index(['is_private', 'sort'], 'categories_visible_index');
        });

        Schema::create('tags', function (Blueprint $table): void {
            $table->id()->comment('自增主键。对外用 slug');
            $table->string('slug', 64)->unique()->comment('对外标识，全局唯一（筛选用 ?tag=xxx）');
            $table->string('name', 64)->comment('显示名');
            $table->boolean('is_private')->default(false)->comment('私有：**只有官方能挂**，会员侧不可见也不能选');
            $table->unsignedInteger('use_count')->default(0)->comment('被使用次数（冗余计数，列表里显示；挂/摘时同事务 ±1）');
            $table->unsignedSmallInteger('sort')->default(0)->comment('显示顺序');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            $table->index(['is_private', 'sort'], 'tags_visible_index');
            // 热门标签榜：按用量排
            $table->index('use_count', 'tags_use_count_index');
        });

        Schema::create('categorizables', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('category_id')->comment('分类')->constrained('categories')->cascadeOnDelete();
            // ⚠️ 128 而不是 32：存的是模型全类名，长度远超预期，见文件头
            $table->string('categorizable_type', 128)->comment('内容类型（模型全类名，如 App\\Modules\\Content\\Models\\Post）');
            $table->unsignedBigInteger('categorizable_id')->comment('内容 ID');
            $table->timestamp('created_at')->nullable()->comment('创建时间');

            // 同一个内容不能重复挂同一个分类
            $table->unique(['category_id', 'categorizable_type', 'categorizable_id'], 'categorizables_unique');
            // 反查："这条内容有哪些分类"
            $table->index(['categorizable_type', 'categorizable_id'], 'categorizables_content_index');
        });

        Schema::create('taggables', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('tag_id')->comment('标签')->constrained('tags')->cascadeOnDelete();
            // ⚠️ 同上：128
            $table->string('taggable_type', 128)->comment('内容类型（模型全类名）');
            $table->unsignedBigInteger('taggable_id')->comment('内容 ID');
            $table->timestamp('created_at')->nullable()->comment('创建时间');

            // 同一个内容不能重复挂同一个标签
            $table->unique(['tag_id', 'taggable_type', 'taggable_id'], 'taggables_unique');
            // 反查："这条内容有哪些标签"
            $table->index(['taggable_type', 'taggable_id'], 'taggables_content_index');
        });
    }

    /**
     * 回滚。
     *
     * 用法：
     *   php artisan migrate:rollback --step=1
     *
     * 边界/注意：
     *   先删关联表、再删被引用的两张主表（外键方向决定顺序）。
     *   ⚠️ **本表不涉及 `posts.tags` / `blogs.tags` 等 json 列** ——
     *   那些列始终没动过，回滚也不会动它们，旧数据因此不会丢。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function down(): void
    {
        Schema::dropIfExists('taggables');
        Schema::dropIfExists('categorizables');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('categories');
    }
};
