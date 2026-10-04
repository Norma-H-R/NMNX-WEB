<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建 trial_applications 表 —— 测试/观摩资格申请
 *
 * 本文件属于 core（纯 API 后端）。
 * 用途：官网 `/apply` 那张表提交上来之后落库，由运营在后台联系并处理。
 * 前端调用点：`face/app/pages/apply.vue`（那条链画好的页面，
 * 它一直在等 `POST /api/v1/member/trial-applications`）。
 *
 * ## 三个刻意的设计
 *
 *   1. **联系信息按表单原样快照**（`name` / `phone` / `email` 直接存值，**不是**去关联用户表取）。
 *      页面注释解释了原因：申请要的是"能联系上他的那个号"，
 *      跟登录用的账号未必是同一个。而且**快照一份**还有个好处 ——
 *      用户后来改了手机号，运营当时是照旧号联系的，记录仍要对得上。
 *   2. **要登录**（`user_id` 非空）：页面明确写了"没注册不能申请"。
 *      但 `user_id` 仍然 `nullOnDelete`：**人删了，申请记录要留着**（它是运营的工作凭证）。
 *   3. **状态机只有三态**（pending / approved / rejected）——
 *      不做"审核中/复审中"这种中间态：运营的实际动作只有"联系并决定"这一件事，
 *      多出来的状态没人会去推进，最后全卡在中间。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     face/app/pages/apply.vue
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
     *   1. `platform` / `scale` / `kind` 存**短键或原文**（`MT4` / `1-5 万` / `test`），
     *      不建字典表 —— 它们是表单选项，运营要改就直接改前端那份常量，
     *      建字典表反而多一层没人维护的同步。
     *   2. **后台"通知"就是查这张表**（`status = pending` 的条数）——
     *      不另建 notifications 表：那样会出现"通知显示 3 条、实际申请 5 条"的漂移，
     *      而这张表的待处理数**永远是准的**。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('trial_applications', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->foreignId('user_id')->nullable()->comment('申请人。**可空**：人删了申请记录要留着（那是运营的工作凭证）')->constrained('users')->nullOnDelete();

            // 联系信息**按表单快照**（不是 JOIN 用户表取）—— 见文件头第 1 条
            $table->string('name', 64)->comment('申请人填的名字（可能与账号昵称不同，以表单为准）');
            $table->string('phone', 32)->comment('联系手机（**刻意不从账户带**：要的是"能联系上他"的那个号）');
            $table->string('email', 128)->comment('联系邮箱');

            $table->string('platform', 16)->default('MT4')->comment('交易平台：MT4 / MT5 / CTrader / 其它');
            $table->string('scale', 32)->default('')->comment('资金规模档：1 万以下 / 1-5 万 / 5-20 万 / 20 万以上');
            $table->string('kind', 16)->default('test')->comment('申请类型：test 测试资格（拿软件自己跑）| watch 观摩资格（只看不动手）');
            $table->text('note')->nullable()->comment('申请人自己写的一段话（想解决什么、当前情况）');

            $table->string('status', 16)->default('pending')->comment('pending 待处理 | approved 已通过 | rejected 已拒绝（**只有三态**，见文件头第 3 条）');
            $table->foreignId('reviewed_by')->nullable()->comment('处理人（admins 表）。留空 = 还没人处理')->constrained('admins')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->comment('处理时间');
            $table->string('review_note', 255)->default('')->comment('处理备注（运营写给自己人看的，不对申请人展示）');

            $table->timestamp('created_at')->nullable()->comment('提交时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');
            $table->softDeletes()->comment('软删时间。误删可恢复，且不影响"统计这个月申请了多少"');

            // 后台待处理列表：按状态筛、最新的在前
            $table->index(['status', 'created_at'], 'trial_applications_status_index');
            // 按人查"他申请过几次"（防重复申请时也要用）
            $table->index('user_id', 'trial_applications_user_index');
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
        Schema::dropIfExists('trial_applications');
    }
};
