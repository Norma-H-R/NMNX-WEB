<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建 `audit_logs` 表 —— 操作审计（模块 05 Audit）
 *
 * ## 为什么这张表现在才建
 *
 *   前面几轮的"高危动作"（改用户角色、配权限、封禁、通过申请）**全都推迟了**，
 *   理由里有一条是共同的：**它们都要留痕，而审计模块还没做**。
 *   也就是说 —— 这张表是那些功能的前置，不是收尾。
 *
 * ## 两档级别是**用户定下的策略**（不是实现细节）
 *
 *   用户原话：
 *     "1. 简单记录：谁看了什么、做了什么。
 *      2. 重点标记：谁删了什么、谁改了什么，做成'沉默提醒'。"
 *
 *   落到 `level` 两个值：
 *     · `normal` —— 日常留痕（查看、新增、登录）。量大，但每条都不重要；
 *     · `notice` —— **沉默提醒**（修改、删除、登录失败、权限变更）。
 *       不弹窗、不打断，只在审计页顶部聚合成一行
 *       （"今天有 N 处修改、M 处删除"），并在列表里给那几行加一道金色竖条。
 *
 *   ⚠️ **为什么"修改"也算重点**：事后扯皮全靠它 ——
 *      "这个值是谁改成这样的"是审计最常回答的问题。
 *
 * ## `changes` 只对修改/删除有值
 *
 *   看一个"查看"动作的前后差异是没有意义的。所以它是可空的，
 *   而且**存 JSON 而不是拆成子表**：差异的形状随内容类型变
 *   （有的改标题、有的改权限数组），拆表会变成一张"什么都能装"的宽表。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/05-audit.md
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
     *   1. **`actor` 存"类型 + id + 快照名"三件套**，不建外键：
     *      操作者可能是管理员、会员、也可能是系统（定时任务）——
     *      多态外键在这个项目里没有先例，而且**审计记录不该因为人被删而消失**
     *      （那正是最需要留痕的时候）。所以 `actor_id` 不加约束、名字存快照；
     *   2. **`subject` 同理**：被操作的对象可能是任何东西（用户、博客、权限点…），
     *      存 `type` + `id` + `label` 快照。对象被删了，这条记录仍然读得懂；
     *   3. **不加 `updated_at`**：审计记录**一旦写入就不该被改**。
     *      没有"最后更新时间"这一列，就没有"它被改过"这个可能
     *      （用了 `Model` 的话记得关掉 timestamps，见模型注释）；
     *   4. `ip` 与 `user_agent` 存下来：事后追查"是不是同一个人干的"要靠它们。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id()->comment('自增主键');

            // 操作者：类型 + id + 名字快照（**不建外键**，见边界第 1 条）
            $table->string('actor_type', 16)->default('admin')->comment('操作者类型：admin 管理员 | member 会员 | system 系统');
            $table->unsignedBigInteger('actor_id')->nullable()->comment('操作者 id。**不加外键**：人删了，审计记录要留着（那正是最需要留痕的时候）');
            $table->string('actor_name', 64)->default('')->comment('操作者名字快照 —— 人改名或删号后，这条记录仍然读得懂');

            $table->string('action', 32)->comment('动作：viewed 查看 | created 新增 | updated 修改 | deleted 删除 | login 登录 | logout 登出 | login_failed 登录失败 | permission_changed 权限变更');
            $table->string('level', 16)->default('normal')->comment('级别：normal 日常留痕 | notice 沉默提醒（修改、删除、登录失败、权限变更）');

            // 被操作对象：类型 + id + 标签快照（同 actor）
            $table->string('subject_type', 32)->default('')->comment('对象类型：user 用户 | blog 博客 | post 文章 | permission 权限点 | role 角色 …');
            $table->unsignedBigInteger('subject_id')->nullable()->comment('对象 id');
            $table->string('subject_label', 128)->default('')->comment('对象标签快照（标题 / 用户名 / 权限点 key）—— 对象被删后仍看得懂');

            /*
             * 差异：只对修改 / 删除有值（见文件头）。
             * 存 JSON 而不是拆子表 —— 差异的形状随内容类型变，拆表会宽得没法用。
             */
            $table->json('changes')->nullable()->comment('字段级差异 [{field, before, after}]。只对 updated / deleted 有值');

            $table->string('ip', 45)->default('')->comment('来源 IP（IPv6 最长 45 字符）');
            $table->string('user_agent', 255)->default('')->comment('User-Agent（追查是否同一人所为）');

            // ⚠️ 只有 created_at：审计记录写入后不该被修改（见边界第 3 条）
            $table->timestamp('created_at')->nullable()->comment('发生时间。**没有 updated_at** —— 审计记录一旦写入就不该被改');

            // 最常用的查询：按时间倒序翻页（审计页默认就是这么看的）
            $table->index('created_at', 'audit_logs_created_index');
            // 后台红点与"沉默提醒"：找最近的重点记录
            $table->index(['level', 'created_at'], 'audit_logs_level_index');
            // "某个人都干了什么"
            $table->index(['actor_type', 'actor_id', 'created_at'], 'audit_logs_actor_index');
            // "这个东西被谁动过"
            $table->index(['subject_type', 'subject_id'], 'audit_logs_subject_index');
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
        Schema::dropIfExists('audit_logs');
    }
};
