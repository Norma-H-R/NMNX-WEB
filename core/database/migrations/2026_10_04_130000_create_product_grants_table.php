<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建「产品试用资格」表（模块 14 的延伸）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块。
 * 用途：记录"哪个用户拿到了哪个产品的试用资格" —— 谁领的、什么时候领的、什么时候到期。
 * 后台可以发放/撤销；用户也可以在官网自己领（`source` 区分两者）。
 *
 * 为什么叫 `product_grants` 而不是 `product_licenses`：
 *   项目里已经有一个 **License 模块（模块 03）**，管的是 EA 客户端的授权码
 *   （`license_key` / `machine_id` / 宽限期，见 `docs/modules/03-license.md`）。
 *   那是**机器维度**的、面向客户端的；这张表是**用户维度**的、面向站内会员的试用资格。
 *   两者用途完全不同 —— 名字必须能一眼分开，否则半年后必然有人问"到底看哪张表"。
 *
 * ⚠️ **唯一索引 `(product_id, user_id)`** 是这张表的语义核心：
 *   一个用户对一个产品**只该有一条资格记录**。重复领取不是新增一条，
 *   而是把这条**续期**（更新 `granted_at` / `expires_at` / `status`）。
 *   不这么设计的话，"这个人还有几天到期"就没有唯一答案了。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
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
     *   1. `expires_at` **可为 null**：null 表示"永久有效"（后台发的正式资格）。
     *      不要用 `9999-12-31` 这种魔法值代替 null —— 排序和比较时它是个陷阱。
     *   2. `revoked_at` 与 `status` 是两回事：`status` 是当前结论（便于查询与索引），
     *      `revoked_at` 是"什么时候被撤的"（审计用）。两个都留。
     *   3. 两处 `cascadeOnDelete`：产品删了、用户注销了，资格记录随之清掉 ——
     *      留着指不到人的记录只会让后台列表出现空白行。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('product_grants', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('product_id')->comment('授权的产品（products）')->constrained('products')->cascadeOnDelete();
            $table->foreignId('user_id')->comment('被授权的会员（users 总表）')->constrained('users')->cascadeOnDelete();

            $table->string('status', 16)->default('active')->comment('active 有效 | revoked 已撤销（到期不写状态，按 expires_at 现算）');
            $table->string('source', 16)->default('admin')->comment('admin 后台发放 | self 用户自己在官网领取');
            $table->timestamp('granted_at')->comment('最近一次发放/领取时间。重复领取是续期，覆盖这里');
            $table->timestamp('expires_at')->nullable()->comment('到期时间。**null = 永久有效**（别用魔法日期代替）');
            $table->timestamp('revoked_at')->nullable()->comment('被撤销的时间（审计用；结论看 status）');
            $table->string('note', 255)->default('')->comment('备注（后台发放时可写"内测用户"之类）');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            // 一个用户对一个产品只有一条 —— 这张表的语义核心，见文件头
            $table->unique(['product_id', 'user_id'], 'product_grants_unique');

            // 后台按产品查"谁领了"；也支持按用户查"他有哪些"
            $table->index(['product_id', 'status'], 'product_grants_product_index');
            $table->index(['user_id', 'status'], 'product_grants_user_index');
        });
    }

    /**
     * 回滚。
     *
     * 用法：
     *   php artisan migrate:rollback --step=1
     *
     * 边界/注意：
     *   只删本表。`products` / `users` 是别的迁移建的主表，不在这里动。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function down(): void
    {
        Schema::dropIfExists('product_grants');
    }
};
