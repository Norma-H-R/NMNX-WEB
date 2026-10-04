<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建 `moderator_applications` 表 —— 版主申请
 *
 * ## 为什么要有这张表
 *
 *   官网 `/forum/moderator` 页面上有完整的申请表单（称呼、联系方式、想管的版块、
 *   经验、理由），但提交是**假提交**（只置了个 `sent = true`）——
 *   用户填完以为申请了，**实际上什么都不会发生**。
 *   这是"看起来有功能、其实没有"里最伤人的一类：填了一屏字，石沉大海。
 *
 * ## 与 `trial_applications`（测试资格）同一个套路
 *
 *   那张表已经跑通了，这张照它来 —— 联系信息**按表单原样快照**，
 *   而不是去关联用户表：申请要的是"**能联系上他的**那个联系方式"，
 *   与登录账号未必同一个；而且**快照一份**还有个好处 ——
 *   用户后来改了邮箱，运营当时是照旧地址联系的，记录仍要对得上。
 *
 * ## 三态，与资格申请一致
 *
 *   `pending` 待处理 / `approved` 已通过 / `rejected` 已拒绝。
 *   不做"审核中/复审中"这类中间态 —— 运营的动作只有"联系并决定"一件事，
 *   多出来的状态没人推进，最后全卡在中间。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     face/app/pages/forum/moderator.vue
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
     *   1. `board_id` **可空**：前端是按 `boardSlug` 选的，而这个版块
     *      可能在申请之后被删掉。存 id 是为了后台能直接关联，
     *      但**版块名也存一份快照**（`board_name`）——
     *      否则版块改名/删除后，后台看到的申请就成了一条"想管（未知版块）"的记录；
     *   2. `user_id` 可空且 `nullOnDelete`：**人删了，申请记录要留着** ——
     *      它是运营的工作凭证（"当时是谁申请的、我们怎么处理的"）；
     *   3. **同一人可重复申请**（不像资格申请那种"一次排队"）：
     *      被拒之后换个版块再申请是合理的，所以**不加"唯一待处理"约束**。
     *      防刷由"后台看得到全部历史"来管，不需要在库层堵死。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('moderator_applications', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('user_id')->nullable()->comment('申请人。可空：人删了申请记录要留着（运营的工作凭证）')->constrained('users')->nullOnDelete();

            // 联系信息按表单快照（见文件头）
            $table->string('name', 64)->comment('申请人填的称呼（可能与账号昵称不同，以表单为准）');
            $table->string('contact', 128)->comment('联系方式（邮箱或其它，运营照这个联系他）');

            // 想管的版块：id 用于关联，名字存快照
            $table->foreignId('board_id')->nullable()->comment('想管理的版块。可空：版块可能在申请后被删')->constrained('forum_boards')->nullOnDelete();
            $table->string('board_name', 64)->default('')->comment('版块名快照 —— 版块改名或删除后，后台仍看得出他当时想管哪个');

            $table->text('experience')->nullable()->comment('相关经验（他自己写的）');
            $table->text('reason')->comment('申请理由（前端要求至少 10 字，所以这里非空）');

            $table->string('status', 16)->default('pending')->comment('pending 待处理 | approved 已通过 | rejected 已拒绝（只有三态）');
            $table->foreignId('reviewed_by')->nullable()->comment('处理人（admins 表）。留空 = 还没人处理')->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->comment('处理时间');
            $table->string('review_note', 255)->default('')->comment('处理备注（运营写给自己人看的，不对申请人展示）');

            $table->timestamp('created_at')->nullable()->comment('提交时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');
            $table->softDeletes()->comment('软删时间。误删可恢复，且不影响统计');

            // 后台待处理列表：按状态筛、最新的在前
            $table->index(['status', 'created_at'], 'moderator_applications_status_index');
            // 按人查"他申请过几次"
            $table->index('user_id', 'moderator_applications_user_index');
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
        Schema::dropIfExists('moderator_applications');
    }
};
