<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SGSP 授权码签发记录。
 *
 * 只记录“谁在什么时候发了什么码”，**不参与验签** —— 码的有效性完全由
 * Ed25519 签名与到期时间决定。存这张表的目的是：
 *   1. 后台能查历史、客服能核对（纯签名方案本身不落库）；
 *   2. 统计已签发 / 今日 / 即将到期；
 *   3. 出问题时能追溯是哪个管理员发的。
 *
 * @since 2026-12-09
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sgsp_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 160)->unique();
            $table->unsignedBigInteger('login')->default(0);
            $table->string('broker', 20)->default('');
            $table->unsignedTinyInteger('tier')->default(0);
            $table->unsignedSmallInteger('product')->default(0);
            // 0 = 永久
            $table->unsignedBigInteger('expire_at')->default(0);
            $table->boolean('demo')->default(false);
            $table->string('note', 255)->default('');
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('admin_name', 64)->default('');
            $table->timestamps();

            $table->index('created_at');
            $table->index('login');
            $table->index('expire_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sgsp_codes');
    }
};
