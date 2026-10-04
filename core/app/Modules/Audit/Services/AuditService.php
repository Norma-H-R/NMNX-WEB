<?php

declare(strict_types=1);

/**
 * AuditService —— 审计记录的**唯一写入口**（模块 05 Audit）
 *
 * 本文件属于 core（纯 API 后端）的 Audit 模块。
 * 用途：业务代码调用 `record()` 留痕，由它统一推导级别、快照名字、抓 IP。
 * 谁在调：将来那些高危动作（改角色、配权限、封禁、通过申请）都要调它。
 *
 * ## 为什么要有这么一层，而不是各处 `AuditLog::create()`
 *
 *   1. **级别只有一处推导**（`AuditLog::levelFor()`）——
 *      各处写的话，迟早"同样是删除，这里标重点那里不标"，
 *      而审计的价值就建立在**一致性**上；
 *   2. **快照与 IP 的取法只有一处** —— 名字快照要在**删除之前**取
 *      （删完就查不到了），这个顺序容易写反；
 *   3. **写审计不能影响主流程**（见下面的边界）—— 这个保障也该只有一份。
 *
 * ## ⚠️ 一条重要的边界：**审计写失败不能拖垮业务**
 *
 *   如果真的"记不上审计就不让操作成功"，那审计表一满/一坏，
 *   整个后台就动不了了 —— 那比"少一条审计"严重得多。
 *   所以这里 `record()` **吞掉异常并写日志**，业务继续。
 *
 *   ⚠️ 但这个取舍有代价：**"少了一条审计"是静默的**。
 *      所以它写 `Log::error`（而不是 debug）—— 让人在日志里能发现。
 *      将来接告警时，这条日志应当是告警源之一。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/05-audit.md
 */

namespace App\Modules\Audit\Services;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class AuditService
{
    /**
     * 记一条审计。
     *
     * 用法：
     *   $audit->record(
     *       action: AuditLog::ACTION_UPDATED,
     *       subjectType: 'user',
     *       subjectId: $user->id,
     *       subjectLabel: $user->name,
     *       changes: [['field' => 'role', 'before' => 'member', 'after' => 'admin']],
     *   );
     *
     * 边界/注意：
     *   1. **`subjectLabel` 要传快照**（对象被删之前取的那个值）——
     *      删完再查就取不到了，而"删了什么"正是最该记住的；
     *   2. `changes` **只对修改/删除有值**，其余动作传 null（见模型注释）；
     *   3. 操作者默认取当前登录管理员；系统任务要显式传 `actorType`；
     *   4. **吞异常**（见类注释）—— 但写 error 日志，不静默。
     *
     * @param  string  $action  动作（`AuditLog::ACTION_*`）
     * @param  string  $subjectType  对象类型（user / blog / post / permission …）
     * @param  int|null  $subjectId  对象 id
     * @param  string  $subjectLabel  对象标签**快照**
     * @param  list<array{field: string, before: string, after: string}>|null  $changes  字段级差异
     * @param  \Illuminate\Http\Request|null  $request  请求（用来抓 IP 与 UA；不传则不记）
     * @param  string|null  $actorType  操作者类型（默认 admin）
     * @param  int|null  $actorId  操作者 id（默认当前登录管理员）
     * @param  string|null  $actorName  操作者名（默认当前登录管理员的名字）
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    接告警：把下面那条 error 日志接到告警源
     */
    public function record(
        string $action,
        string $subjectType = '',
        ?int $subjectId = null,
        string $subjectLabel = '',
        ?array $changes = null,
        ?Request $request = null,
        ?string $actorType = null,
        ?int $actorId = null,
        ?string $actorName = null,
    ): void {
        try {
            // 操作者：优先用显式传入的，否则取当前登录管理员，再不行当系统
            $admin = $request?->user('admin');

            $type = $actorType ?? ($admin !== null ? AuditLog::ACTOR_ADMIN : AuditLog::ACTOR_SYSTEM);
            $id = $actorId ?? $admin?->getKey();
            $name = $actorName ?? (string) ($admin?->name ?? '系统');

            AuditLog::query()->create([
                'actor_type' => $type,
                'actor_id' => $id,
                'actor_name' => $name,
                'action' => $action,
                // ⚠️ 级别统一从动作推导（只有一处规则，见类注释第 1 条）
                'level' => AuditLog::levelFor($action),
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'subject_label' => $subjectLabel,
                'changes' => $changes,
                'ip' => $this->clientIp($request),
                'user_agent' => mb_substr((string) ($request?->userAgent() ?? ''), 0, 255),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            /*
             * ⚠️ **吞掉异常**（见类注释）：审计写失败不该让业务操作失败。
             *    但**用 error 级别**记日志 —— "少了一条审计"必须能被发现，
             *    否则它就成了一件静默发生的坏事。
             */
            Log::error('[audit] 审计写入失败（业务操作已继续）', [
                'action' => $action,
                'subject' => $subjectType.'#'.$subjectId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 取客户端 IP（**优先用安全模块那一套取法**）。
     *
     * 边界/注意：
     *   这里**不自己读 `X-Forwarded-For`** —— 那件事有专门的配置开关
     *   （`config/security.php` 的 `trust_proxy_headers`），
     *   在审计模块里再判一次会导致"两处规则不一致"：
     *   安全模块认为该信、审计模块认为不该信，于是日志里的 IP 和拦截用的 IP 对不上。
     *   直接 `$request->ip()` —— 它走 Laravel 的 TrustProxies，
     *   那是**唯一**该决定"信不信代理头"的地方。
     *
     * @param  \Illuminate\Http\Request|null  $request  请求
     * @return string  IP（拿不到为空串）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function clientIp(?Request $request): string
    {
        if ($request === null) {
            return '';
        }

        return mb_substr((string) ($request->ip() ?? ''), 0, 45);
    }
}
