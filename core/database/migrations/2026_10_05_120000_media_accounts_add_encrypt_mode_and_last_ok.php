<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 给 `media_accounts` 补两列：`encrypt_mode` 与 `last_ok_at`
 *
 * ## `encrypt_mode` —— 规格文档已经点名要求的缺口
 *
 * 它是微信官方的**必填项**（三选一：明文 / 兼容 / 安全），
 * 而且**决定回调要不要解密**：选安全模式就得用 EncodingAESKey 解密，选明文模式直接读。
 * 现表没有这一列，所以 `docs/modules/15-media.md` 的待办里写着"补一列"。
 *
 * ⚠️ **默认取 `safe` 而不是官方默认的 `plain`**（文档里的原话）：
 *    "默认值应该站在更安全那一边 —— 用户不填时不该悄悄降到明文。"
 *    这是**有意的偏离官方默认**，写在列备注里免得后人以为写错了。
 *
 * ## `last_ok_at` —— 前端契约要求、表里没有
 *
 * 前端 `MediaAccount` 类型里有 `last_ok_at`（"最近一次成功调接口的时间，
 * 说明凭据是通的"），而表里没有。它是**运行记录**（要持久化），不是能算出来的，
 * 所以补列而不是在出参里编。
 *
 * ## 为什么 `follower_count` **不加列**
 *
 * 前端契约里也有它，但它能从 `media_followers` 表 COUNT 出来。
 * **能算出来的东西不存第二份** —— 存了就要在"关注/取关"两处同时维护，
 * 迟早漂成"显示 1200、实际 1180"。出参里现算即可（本模块的接口会这么做）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md 的「账号接入」第 1 节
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
     *   1. `encrypt_mode` 放在 `encoding_aes_key_enc` **后面** ——
     *      它们是一组（"用哪种方式加解密" + "用哪把密钥"），
     *      在表结构里挨着，看表的人才好理解；
     *   2. `last_ok_at` 可空：**空值有明确含义**（"还没成功调过接口"），
     *      不能用 `created_at` 之类顶替；
     *   3. 两列都可安全地加到已有数据上（`encrypt_mode` 有默认值、
     *      `last_ok_at` 可空），不需要数据回填。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function up(): void
    {
        Schema::table('media_accounts', function (Blueprint $table): void {
            $table->string('encrypt_mode', 16)->default('safe')->after('encoding_aes_key_enc')
                ->comment('消息加解密方式：plain 明文 | compatible 兼容 | safe 安全。⚠️ 默认 safe 而非微信官方的 plain —— 不填时不该悄悄降到明文');

            $table->timestamp('last_ok_at')->nullable()->after('status')
                ->comment('最近一次成功调通平台接口的时间（空 = 还没成功过，说明凭据可能还没配好）');
        });
    }

    /**
     * 回滚迁移。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function down(): void
    {
        Schema::table('media_accounts', function (Blueprint $table): void {
            $table->dropColumn(['encrypt_mode', 'last_ok_at']);
        });
    }
};
