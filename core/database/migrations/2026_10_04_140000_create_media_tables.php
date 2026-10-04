<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建自媒体（模块 15）的四张表
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块，按 `docs/modules/15-media.md` 实现。
 * 用途：把站内内容/账号与**站外宣传阵地**（微信公众号 / 小程序 → 后续 Telegram）打通。
 *
 * 四条决策落到表上的样子（规格里定的，别改）：
 *   1. **平台是"驱动式"的**：`platform` 存短键（`wechat_oa` / `wechat_mini` / `telegram`），
 *      加平台**只加一个 driver，不动表结构** —— 同一招在论坛接过 `comments`/`reactions` 时验证过；
 *   2. **一个平台可以有多个账号**（服务号 + 订阅号 + 小程序同时存在）→ 是表，不是 `.env` 单例；
 *   3. **关注者不是会员**：`media_followers.user_id` **可空**指回 `users` ——
 *      未绑定 = 站外的人；绑定 = 站内会员。**关注本身不授予任何权限**（权限唯一主体仍是 users）；
 *   4. **回调必须幂等**（微信收不到 5 秒响应会重发同一条）→ `platform_msg_id` 唯一。
 *
 * ⚠️ `app_secret_enc` / `encoding_aes_key_enc` 是**加密后**的密文（走模块 06 Crypto）：
 *    明文存库等于"库一泄，公众号就被别人群发"。列表接口**永不回显**这些字段。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/15-media.md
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
     *   1. `media_followers` 的**唯一约束在 `(account_id, open_id)` 上**，
     *      而 `user_id` **不设唯一** —— 同一个人可以同时关注服务号和订阅号。
     *   2. `media_messages` 用一个 `direction` 区分收发，不拆两张表：
     *      收发消息的字段重合度极高，拆开只会让"查某人的完整往来"变成 union。
     *   3. `media_materials` 是**永久素材**（微信分配 `platform_media_id`），
     *      生命周期与"消息"不同，所以独立建表。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('media_accounts', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->string('platform', 32)->comment('平台短键：wechat_oa 公众号 | wechat_mini 小程序 | telegram …（**加平台不改表**）');
            $table->string('name', 64)->comment('账号显示名，如「南门拈星服务号」');
            $table->string('type', 16)->default('service')->comment('服务号 service | 订阅号 subscription | 小程序 mini');
            $table->string('app_id', 128)->comment('平台侧的 AppID（公开标识）');
            $table->text('app_secret_enc')->nullable()->comment('⚠️ AppSecret 的**密文**（走 06 Crypto）。明文存库等于库一泄公众号就被别人群发');
            $table->string('token', 128)->default('')->comment('回调验签用的 Token（平台后台自己填的那个）');
            $table->text('encoding_aes_key_enc')->nullable()->comment('⚠️ EncodingAESKey 的**密文**（安全模式下解密回调用）');
            $table->boolean('is_default')->default(false)->comment('同平台多账号时，默认用哪个（发消息不指定就走它）');
            $table->string('status', 16)->default('active')->comment('active 启用 | disabled 停用');
            $table->string('remark', 255)->default('')->comment('备注，给人看的');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            // 同一个平台的同一个 AppID 只能有一个账号
            $table->unique(['platform', 'app_id'], 'media_accounts_unique');
        });

        Schema::create('media_followers', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('account_id')->comment('属于哪个渠道账号')->constrained('media_accounts')->cascadeOnDelete();
            $table->string('platform', 32)->comment('平台短键（冗余，免得多查一次表就能按平台筛）');
            // ⚠️ comment() 必须在 constrained() 之前 —— 写在后面会挂到外键上，列上就没备注了
            $table->string('open_id', 128)->comment('平台内的用户标识（openid）。**不同账号下不通用**');
            $table->string('union_id', 128)->nullable()->comment('开放平台唯一标识 unionid。**有它就能自动把多个账号的同一人认出来**');
            $table->foreignId('user_id')->nullable()->comment('绑定的站内会员。**可空**：绝大多数关注者还不是会员；绑定后才打通')->constrained('users')->nullOnDelete();
            $table->string('nickname', 64)->default('')->comment('平台昵称（会变，只作展示）');
            $table->string('avatar_url', 500)->default('')->comment('头像地址（平台给的，可能过期）');
            $table->boolean('subscribed')->default(true)->comment('是否还在关注。取关后置 false，**不删记录**（往来消息要保留上下文）');
            $table->timestamp('subscribed_at')->nullable()->comment('首次关注时间');
            $table->timestamp('unsubscribed_at')->nullable()->comment('取关时间');
            $table->timestamp('last_interact_at')->nullable()->comment('最后互动时间');
            $table->json('tags')->nullable()->comment('运营打的标签（JSON），用于分组群发');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            // 一个账号下的一个 openid 只有一行（**这条必须唯一**，否则重复关注会造出两个人）
            $table->unique(['account_id', 'open_id'], 'media_followers_unique');
            // 按会员查他绑了哪些渠道
            $table->index('user_id', 'media_followers_user_index');
            $table->index('union_id', 'media_followers_union_index');
        });

        Schema::create('media_messages', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('account_id')->comment('渠道账号')->constrained('media_accounts')->cascadeOnDelete();
            $table->foreignId('follower_id')->nullable()->comment('对方（**可空**：群发/系统事件可能没有具体对象）')->constrained('media_followers')->nullOnDelete();
            $table->string('direction', 8)->comment('in 收（关注者发来 / 平台推来的事件）| out 发（我们发出去的）');
            $table->string('kind', 24)->default('event')->comment('类型：event 事件（关注/取关/扫码/菜单）| text | image | news | template 模板消息');
            $table->string('platform_msg_id', 128)->nullable()->comment('平台侧消息 ID。**回调必须靠它幂等** —— 微信收不到 5 秒响应会重发同一条');
            $table->json('content')->nullable()->comment('内容原文（JSON）。原始报文留全，方便以后重新解析');
            $table->string('status', 16)->default('done')->comment('pending 待发 | sent 已发 | failed 失败 | done 已处理（收到的）');
            $table->string('error', 255)->default('')->comment('失败原因');
            $table->timestamp('sent_at')->nullable()->comment('发送成功时间');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            // 幂等的落点：同一条平台消息只处理一次
            $table->unique('platform_msg_id', 'media_messages_platform_unique');
            // 查某账号的往来记录（后台列表）
            $table->index(['account_id', 'created_at'], 'media_messages_list_index');
        });

        Schema::create('media_materials', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('account_id')->comment('渠道账号')->constrained('media_accounts')->cascadeOnDelete();
            $table->string('kind', 16)->comment('素材类型：image 图片 | news 图文 | video 视频 | voice 语音');
            $table->string('platform_media_id', 128)->comment('平台分配的素材 ID（群发时必须引用它）');
            $table->string('title', 128)->default('')->comment('标题（图文素材用）');
            $table->string('url', 500)->default('')->comment('素材地址（我们这边留一份，便于展示）');
            $table->timestamp('expires_at')->nullable()->comment('过期时间。**永久素材为 null**，临时素材要填');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            $table->unique(['account_id', 'platform_media_id'], 'media_materials_unique');
        });
    }

    /**
     * 回滚迁移。
     *
     * 用法：
     *   php artisan migrate:rollback
     *
     * 边界/注意：
     *   先删有外键引用的（消息 / 素材 / 关注者），再删被引用的（账号）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function down(): void
    {
        Schema::dropIfExists('media_materials');
        Schema::dropIfExists('media_messages');
        Schema::dropIfExists('media_followers');
        Schema::dropIfExists('media_accounts');
    }
};
