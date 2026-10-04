<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 两件事：
 *   ① 给 `users` 补装修四列（顶图 / 头像 / 简介 / 色相）
 *   ② 建 `notifications` 表（"我收到的回复"）
 *
 * ## ① 装修为什么落在 `users` 表上而不是单开一张表
 *
 *   装修是**每个用户恰好一份**的东西（不是一对多），
 *   单开一张 `user_profiles` 表只会让每次读用户都要多一次 JOIN ——
 *   而收益（"字段分组清楚"）用列备注与注释就能达到。
 *   等将来真出现"一个人多套装修"（比如按主题切换）再拆表。
 *
 * ## ② 通知表的形状：**刻意做得很薄**
 *
 *   只存"给谁、什么类型、指向什么、读没读、什么时候"，
 *   **不存标题与正文** —— 那两样在**目标对象**上（评论、博客、帖子）。
 *
 *   为什么：通知是会过期的快照。把正文抄一份进来的话，
 *   原作者改了内容、删了评论之后，通知里还是旧文字 ——
 *   用户点进去看到的和通知里写的不一样，那种不一致很难向用户解释。
 *   所以这里只存"**去哪儿看**"，展示时现取（拿不到就显示"内容已删除"）。
 *
 *   ⚠️ 代价：列表要按 `target_type` 分头取标题，查询略复杂。
 *      这是有意的取舍 —— 比起"通知内容与事实不一致"，多一次查询划算。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     face/app/composables/useNotices.ts、useProfileDecor.ts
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
     *   1. 装修四列**都可空**：绝大多数用户不装修，给他们空值是正常的
     *      （前端按"没有就用默认色/首字母头像"渲染）；
     *   2. `avatar_url` / `banner_url` 存的是**上传接口返回的可访问地址**，
     *      不是 data URL —— 前端以前用 `FileReader` 转 base64 存 localStorage
     *      （那东西几十 KB 一条，塞进数据库的 text 列会让行变胖、备份变大）。
     *      接真接口时要改成"先上传拿 URL，再存 URL"；
     *   3. `hue` 限制 0~359：它是色相环角度，越界值在 CSS 里会被忽略，
     *      于是"设了但看不出变化"，很难查；
     *   4. `notifications.read_at` 为 null 表示未读（用 null 而不是布尔，
     *      因为"什么时候读的"本身有用，且 `whereNull` 比 `where false` 更省心）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('banner_url', 500)->nullable()->after('points')
                ->comment('个人空间顶图地址（上传接口给的 URL，不是 data URL）');
            $table->string('avatar_url', 500)->nullable()->after('banner_url')
                ->comment('头像地址。空 = 前端按昵称首字母 + 派生色渲染色块');
            $table->string('bio', 255)->default('')->after('avatar_url')
                ->comment('一句话简介');
            $table->unsignedSmallInteger('hue')->nullable()->after('bio')
                ->comment('主题色相 0-359（换个数整页点缀色跟着变）。空 = 前端按用户 id 派生');
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('user_id')->comment('收件人')->constrained('users')->cascadeOnDelete();

            $table->string('kind', 32)->comment('通知类型：reply 回复了你的评论 | comment 评论了你的内容 | mention 提到了你');

            /*
             * 指向"去哪儿看"。**不存标题与正文**（见文件头）——
             * 只记类型与 id，展示时回目标对象现取。
             */
            $table->string('target_type', 32)->comment('目标类型：blog 博客 | blog_comment 博客评论 | forum_post 论坛帖 | forum_comment 论坛评论');
            $table->unsignedBigInteger('target_id')->comment('目标 id');
            $table->foreignId('actor_id')->nullable()->comment('触发者（谁回复的）。可空：人删了通知要留着')->constrained('users')->nullOnDelete();

            /*
             * ⚠️ 这一列**不是正文副本**，只在"目标已被删"时兜一句
             *    （"某人回复了你"），让通知列表不至于只剩一行空白。
             *    正文永远以目标对象为准 —— 见文件头。
             */
            $table->string('excerpt', 200)->default('')->comment('触发时的摘要（仅用于目标被删后仍能显示一句话，不是正文副本）');

            $table->timestamp('read_at')->nullable()->comment('已读时间。null = 未读');
            $table->timestamp('created_at')->nullable()->comment('产生时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            // 最常用的查询：某人的未读通知，最新的在前
            $table->index(['user_id', 'read_at', 'created_at'], 'notifications_user_unread_index');
            // 幂等：同一件事不重复通知（比如同一条评论被重复写入时）
            $table->index(['user_id', 'target_type', 'target_id', 'kind'], 'notifications_dedupe_index');
        });
    }

    /**
     * 回滚迁移。
     *
     * 边界/注意：
     *   先删表、再摘列 —— 反过来也没问题（两者独立），但先删表更符合直觉。
     *   注意 SQLite 下 `dropColumn` 多列时会重建表，索引与注释由 Laravel 保留。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['banner_url', 'avatar_url', 'bio', 'hue']);
        });
    }
};
