<?php

declare(strict_types=1);

/**
 * AuditLogSeeder —— 审计日志的演示数据（模块 05 Audit）
 *
 * 本文件属于 core（纯 API 后端）的 Audit 模块。
 * 用途：让后台审计页**有东西可看** —— 它此前是整页死数据，
 *       而真数据要靠各业务动作去写（那些高危动作还没接，见下）。
 * 谁在调：`php artisan db:seed --class=AuditLogSeeder`
 *        （**不进 DatabaseSeeder** —— 属于演示数据，真实环境不该跑）。
 *
 * ## ⚠️ 这些是**编的**日志，但**形状是真的**
 *
 *   它们写进真表、走真接口、页面看到的和真实产生的完全一样。
 *   唯一不同的是"这些事没真发生过"。
 *
 *   为什么不伪造得更多、更花哨：**演示数据的价值是"让页面不空"**，
 *   不是"造一个像真的历史"。造得越像真的，越容易让人（包括将来的自己）
 *   误以为"这些操作真的发生过" —— 所以：
 *     · 操作者名字用**真实存在的管理员**（`root`），不用虚构人名；
 *     · 对象标签明确写成"（演示）…"，一眼能看出是样例。
 *
 * ## 为什么现在只能靠 seed
 *
 *   审计的**写入**要在业务动作里调 `AuditService::record()`，
 *   而那些高危动作（改角色、配权限、封禁、通过申请）**全都被推迟了**
 *   （等安全统一设计）。所以现在只有登录能自然产生审计 ——
 *   等那批做完，这张表会自己长出数据，这个 seeder 就可以退休了。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/05-audit.md
 */

namespace Database\Seeders;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\Seeder;

final class AuditLogSeeder extends Seeder
{
    /**
     * 演示日志。
     *
     * 字段与真实调用 `AuditService::record()` 时一致 ——
     * 这样"演示数据"与"真实数据"在页面上长得完全一样，
     * 不会出现"接上真数据后版式变了"。
     *
     * @var list<array<string, mixed>>
     */
    private const LOGS = [
        [
            'action' => AuditLog::ACTION_UPDATED,
            'subject_type' => 'user',
            'subject_label' => '（演示）南门会员',
            'changes' => [
                ['field' => 'role', 'before' => 'member', 'after' => 'blogger'],
            ],
            'minutes_ago' => 25,
        ],
        [
            'action' => AuditLog::ACTION_DELETED,
            'subject_type' => 'blog',
            'subject_label' => '（演示）一篇被删掉的投稿',
            'changes' => [
                ['field' => 'title', 'before' => '（演示）一篇被删掉的投稿', 'after' => ''],
            ],
            'minutes_ago' => 80,
        ],
        [
            'action' => AuditLog::ACTION_LOGIN_FAILED,
            'subject_type' => 'admin',
            'subject_label' => 'root',
            'changes' => null,
            'minutes_ago' => 130,
        ],
        [
            'action' => AuditLog::ACTION_VIEWED,
            'subject_type' => 'user',
            'subject_label' => '（演示）某会员详情',
            'changes' => null,
            'minutes_ago' => 200,
        ],
        [
            'action' => AuditLog::ACTION_PERMISSION_CHANGED,
            'subject_type' => 'role',
            'subject_label' => '（演示）博客博主',
            'changes' => [
                ['field' => 'permissions', 'before' => 'blog.read, blog.create', 'after' => 'blog.read, blog.create, blog.edit'],
            ],
            'minutes_ago' => 300,
        ],
        [
            'action' => AuditLog::ACTION_CREATED,
            'subject_type' => 'post',
            'subject_label' => '（演示）一篇新文章',
            'changes' => null,
            'minutes_ago' => 420,
        ],
    ];

    /**
     * 执行灌数。
     *
     * 用法：
     *   php artisan db:seed --class=AuditLogSeeder
     *
     * 边界/注意：
     *   **幂等**：按 `subject_label` 判断已存在就跳过 ——
     *   重复跑不会造出一堆重复日志（那会让审计页看起来很怪）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function run(): void
    {
        $created = 0;

        foreach (self::LOGS as $row) {
            $exists = AuditLog::query()
                ->where('subject_label', $row['subject_label'])
                ->where('action', $row['action'])
                ->exists();

            if ($exists) {
                continue;
            }

            AuditLog::query()->create([
                'actor_type' => AuditLog::ACTOR_ADMIN,
                'actor_id' => null,
                'actor_name' => 'root',
                'action' => $row['action'],
                // 级别统一从动作推导（与真实写入同一条规则）
                'level' => AuditLog::levelFor($row['action']),
                'subject_type' => $row['subject_type'],
                'subject_id' => null,
                'subject_label' => $row['subject_label'],
                'changes' => $row['changes'],
                'ip' => '127.0.0.1',
                'user_agent' => 'seeder',
                'created_at' => now()->subMinutes((int) $row['minutes_ago']),
            ]);

            $created++;
        }

        $this->command?->info('审计日志：新增 '.$created.' 条（已存在的跳过）。');
    }
}
