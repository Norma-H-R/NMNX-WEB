<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建 uploads 表 —— **全站文件的登记册**（附件上传的地基）
 *
 * 本文件属于 core（纯 API 后端）。
 * 用途：任何上传进来的文件**先在这里登记一行**，业务表（博客附件、封面、产品图…）
 *      只要引用 `uploads.id` 就能拿到"这个文件在哪、是什么、多大"。
 *
 * ## 为什么要单独一张登记册，而不是业务表各自存 URL
 *
 * 用户明确要"**本地与对象存储两个驱动，后续会引入对象存储**"。这件事的要害是：
 *   **今天存在本机的文件，明天切到对象存储之后还得能访问**。
 *   如果各业务表存的是 URL（`/storage/xxx` 或 `https://bucket…`），
 *   那么"换存储"就等于**全库改 URL** —— 那是灾难。
 *   所以这里存 **`disk` + `path`**（"在哪个盘、盘里的什么路径"），
 *   **URL 由代码按当前配置算出来**（`Storage::disk($disk)->url($path)`）。
 *   换存储 = 改配置；老文件因为带着自己的 `disk`，照旧能取到。
 *
 * ## 与 `blog_attachments` 的关系
 *
 * 本次同时给 `blog_attachments` 加一个**可空**的 `upload_id`：
 *   · 新上传的附件会带上它（从而共享这份登记信息）；
 *   · 老的附件行 `upload_id` 为 null，照旧用自己那份 `url/name/size/mime`，**不用回填**。
 *   这样是"新老并存、逐步收敛"，而不是一次性大改（那会把已经在跑的数据打坏）。
 *
 * ⚠️ 文件**不存二进制进库** —— 库里只登记"在哪、是什么"，文件本体在盘上。
 *    往数据库里塞二进制会让备份、迁移、主从复制全部变慢，且没有好处。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/15-media.md（媒体模块后续会复用这份登记）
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
     *   1. `disk` 存**短键**（`local` / `public` / `s3` / 将来的 `oss`…），
     *      对应 `config/filesystems.php` 里的 disk 名。
     *   2. `path` 是**盘内相对路径**（如 `uploads/2026/10/ab12cd.png`），
     *      **不含域名也不含前导斜杠** —— 这样换 CDN 不用改数据。
     *   3. `sha256` 用于**去重与完整性校验**：同一份文件重复上传可以复用（省空间），
     *      下载时也能校验有没有被改坏。允许为空（大文件可以先不算）。
     *   4. `kind` 与 `blog_attachments.kind` **同一套取值**（image/audio/video/doc/sheet/pdf/other），
     *      且**由后端按 MIME 判定**（不信任前端说的"这是图片"）。
     *   5. `deleted_at` 软删：删记录**不等于删文件**。物理清理要另做命令
     *      （否则"用户手滑删了图"就再也找不回来）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    文件清理命令（扫软删记录 + 孤儿文件）
     */
    public function up(): void
    {
        Schema::create('uploads', function (Blueprint $table): void {
            $table->id()->comment('自增主键。业务表用 upload_id 引用它');
            $table->foreignId('user_id')->nullable()->comment('上传者。**可空**：系统/后台也能造文件（如批量导入的素材）')->constrained('users')->nullOnDelete();
            $table->string('disk', 32)->comment('存在哪个盘（local / public / s3 / 将来的 oss…）对应 config/filesystems.php 的 disk 名。**换存储靠它，不靠改 URL**');
            $table->string('path', 500)->comment('盘内相对路径，如 uploads/2026/10/ab12cd.png。不含域名、不含前导斜杠 —— 换 CDN 不用改数据');
            $table->string('original_name', 255)->comment('用户上传时的原始文件名（展示与下载命名用）');
            $table->string('mime', 128)->comment('MIME 原文。kind 是从它推出来的，留原文便于以后重新归类');
            $table->string('kind', 16)->comment('展示类型：image/audio/video/doc/sheet/pdf/other（**后端按 MIME 判定**，不信任前端）');
            $table->unsignedBigInteger('size')->default(0)->comment('字节数（用来算配额、也用来前端显示 KB/MB）');
            $table->string('sha256', 64)->nullable()->comment('内容哈希：去重与完整性校验。**允许为空**（大文件可以先不算）');
            $table->json('meta')->nullable()->comment('驱动相关的补充信息（如对象的 ETag、图片宽高）。换驱动时不用加列');
            $table->timestamp('created_at')->nullable()->comment('上传时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');
            $table->softDeletes()->comment('软删时间。**删记录不等于删文件** —— 物理清理由单独的命令做，否则手滑删了就找不回');

            // 按上传者查他的文件（配额、个人素材库）
            $table->index(['user_id', 'created_at'], 'uploads_user_index');
            // 按内容哈希找重复（去重：同一份文件不必存两遍）
            $table->index('sha256', 'uploads_hash_index');
        });

        // 让博客附件能引用登记册（可空：老数据不回填，新老并存逐步收敛）
        Schema::table('blog_attachments', function (Blueprint $table): void {
            $table->foreignId('upload_id')->nullable()->after('blog_id')
                ->comment('指向 uploads 登记册。**可空**：老附件没有它，照旧用自己的 url/name/size/mime')
                ->constrained('uploads')->nullOnDelete();
        });
    }

    /**
     * 回滚迁移。
     *
     * 用法：
     *   php artisan migrate:rollback
     *
     * 边界/注意：
     *   先摘掉 `blog_attachments.upload_id` 这个外键，再删 `uploads` ——
     *   否则删表会被外键挡住。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function down(): void
    {
        Schema::table('blog_attachments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('upload_id');
        });

        Schema::dropIfExists('uploads');
    }
};
