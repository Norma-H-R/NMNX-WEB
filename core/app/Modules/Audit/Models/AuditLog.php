<?php

declare(strict_types=1);

/**
 * AuditLog —— 操作审计（模块 05 Audit）
 *
 * 本文件属于 core（纯 API 后端）的 Audit 模块。
 * 用途：记录"谁在什么时候对什么做了什么" —— 尤其是**修改与删除**。
 * 谁在调：`AuditService::record()`（写）、`AdminAuditController`（读）。
 *
 * ## ⚠️ 三条与普通模型不同的地方，都是刻意的
 *
 * **1. 没有 `updated_at`（`$timestamps = false` 之外只写 created_at）**
 *   审计记录**一旦写入就不该被改**。没有那一列，就没有"它被改过"这个可能。
 *   这不是洁癖 —— 能被修改的审计记录**在出问题时是没有证明力的**
 *   （"你怎么证明这条不是事后改的？"）。
 *
 * **2. `actor` 与 `subject` 都不用外键、都存名字/标签快照**
 *   操作者可能是管理员、会员、或系统；被操作对象可能是任何东西。
 *   更重要的是：**人删了、内容删了之后，审计记录必须还读得懂** ——
 *   而那正是最需要它的时刻。如果靠 JOIN 取名字，删号之后
 *   记录就成了一条"某人（已删除）做了某事（对象已删除）"的废纸。
 *
 * **3. 本模型不提供 `update()` 路径**
 *   不是技术限制，是**约定**：写代码的人要改审计记录时，
 *   会发现"这里没有能用的入口"，从而停下来想一想 —— 那正是目的。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/05-audit.md
 */

namespace App\Modules\Audit\Models;

use Illuminate\Database\Eloquent\Model;

final class AuditLog extends Model
{
    /** 操作者：管理员 */
    public const ACTOR_ADMIN = 'admin';

    /** 操作者：会员 */
    public const ACTOR_MEMBER = 'member';

    /** 操作者：系统（定时任务、队列） */
    public const ACTOR_SYSTEM = 'system';

    /** 动作：查看详情（日常留痕，量最大） */
    public const ACTION_VIEWED = 'viewed';

    /** 动作：新增 */
    public const ACTION_CREATED = 'created';

    /** 动作：修改（**重点** —— 事后扯皮全靠它） */
    public const ACTION_UPDATED = 'updated';

    /** 动作：删除（**重点** —— 不可逆） */
    public const ACTION_DELETED = 'deleted';

    /** 动作：登录 */
    public const ACTION_LOGIN = 'login';

    /** 动作：登出 */
    public const ACTION_LOGOUT = 'logout';

    /** 动作：登录失败（**重点** —— 可能是爆破） */
    public const ACTION_LOGIN_FAILED = 'login_failed';

    /** 动作：权限变更（**重点** —— 提权/收权最敏感） */
    public const ACTION_PERMISSION_CHANGED = 'permission_changed';

    /** 级别：日常留痕 */
    public const LEVEL_NORMAL = 'normal';

    /** 级别：沉默提醒（不弹窗、只聚合与标色） */
    public const LEVEL_NOTICE = 'notice';

    /**
     * ⚠️ **关掉自带的 timestamps**，只手动写 `created_at`。
     *
     * 原因见类注释第 1 条：表上没有 `updated_at` 这一列，
     * 开着 timestamps 会让 Eloquent 去写一个不存在的列 → SQL 报错。
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * 哪些动作属于"沉默提醒"。
     *
     * ⚠️ 这张表是**策略的落点**（用户定的两档级别），不是随手分类：
     *   · 修改 / 删除 —— 事后扯皮全靠它，且删不可逆；
     *   · 登录失败 —— 可能是爆破，也可能是本人忘了密码，两种都要看；
     *   · 权限变更 —— 提权/收权是最敏感的写操作。
     *
     * 而"查看""新增""登录成功"只是日常留痕 —— 量大且每条都不重要，
     * 把它们也标成重点会让真正的重点淹没在噪音里。
     *
     * @var list<string>
     */
    private const NOTICE_ACTIONS = [
        self::ACTION_UPDATED,
        self::ACTION_DELETED,
        self::ACTION_LOGIN_FAILED,
        self::ACTION_PERMISSION_CHANGED,
    ];

    /**
     * 可批量赋值字段。
     *
     * ⚠️ 不含 `level` —— 它由 `levelFor()` 从 `action` 推导，
     *    不该让调用方随手指定（否则会出现"删了东西却标成 normal"）。
     *
     * @var list<string>
     */
    protected $fillable = [
        'actor_type',
        'actor_id',
        'actor_name',
        'action',
        'subject_type',
        'subject_id',
        'subject_label',
        'changes',
        'ip',
        'user_agent',
        'created_at',
    ];

    /**
     * 取字段的类型转换表。
     *
     * @return array<string, string>  字段 => cast 规则
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * 按动作推导级别（**唯一的判定处**）。
     *
     * 用法：
     *   AuditLog::levelFor(AuditLog::ACTION_DELETED);   // 'notice'
     *   AuditLog::levelFor(AuditLog::ACTION_VIEWED);    // 'normal'
     *
     * 边界/注意：
     *   收在这里是为了**只有一处规则** —— 各处自己判断的话，
     *   迟早出现"同样是删除，这里标重点那里不标"，而审计的价值就建立在一致性上。
     *
     * @param  string  $action  动作
     * @return string  级别
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public static function levelFor(string $action): string
    {
        return in_array($action, self::NOTICE_ACTIONS, true)
            ? self::LEVEL_NOTICE
            : self::LEVEL_NORMAL;
    }

    /**
     * 出参整形（与前端 `AuditLogItem` 契约逐字对齐）。
     *
     * ⚠️ `changes` 只在修改/删除时有值（其余为 null）——
     *    前端据此决定要不要显示"看差异"那个入口。
     *
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function toPayload(): array
    {
        return [
            'id' => (int) $this->getKey(),
            'actor' => [
                'type' => (string) $this->actor_type,
                'id' => $this->actor_id === null ? null : (int) $this->actor_id,
                'name' => (string) $this->actor_name,
            ],
            'action' => (string) $this->action,
            'level' => (string) $this->level,
            'subject' => [
                'type' => (string) $this->subject_type,
                'id' => $this->subject_id === null ? null : (int) $this->subject_id,
                'label' => (string) $this->subject_label,
            ],
            /*
             * ⚠️ **必须显式 `getAttribute()`，不能写 `$this->changes`** ——
             *    这是个极隐蔽的坑（实测踩到并逐层排查出来的）：
             *
             *    Eloquent 内部有个 **`getChanges()`** 方法（"自上次同步以来
             *    被改过的属性"）。而 `$this->changes` 这种魔术属性访问遇到
             *    同名方法时，**会先走方法** —— 于是它返回的是"哪几个字段被改过"
             *    （对刚从数据库查出来的模型来说是**空数组**），
             *    而不是我们这个同名 JSON 列的内容。
             *
             *    症状极具迷惑性：`$log->changes` 单独取值**是对的**
             *    （某些调用路径下走的是属性），而 `toPayload()` 里恒为空数组 ——
             *    同一个属性、两种取法、结果不同。
             *
             *    `getAttribute('changes')` 直取属性，绕开那个撞名的方法。
             */
            'changes' => $this->getAttribute('changes'),
            'ip' => (string) $this->ip,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
