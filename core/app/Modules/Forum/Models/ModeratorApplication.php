<?php

declare(strict_types=1);

/**
 * ModeratorApplication —— 版主申请（模块 11 Forum）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块。
 * 用途：官网 `/forum/moderator` 那张表提交上来之后落库，等后台审。
 * 谁在调：`MemberModeratorApplicationController`（写）、
 *        `AdminModeratorApplicationController`（读 —— **本轮没做**，见下）。
 *
 * ## ⚠️ 联系信息是**快照**，不要"顺手改成关联用户表"
 *
 *   `name` / `contact` 直接存表单值。理由与 `trial_applications` 一样：
 *   申请要的是"**能联系上他的**那个联系方式"，与登录账号未必同一个；
 *   而且用户后来改了邮箱之后，运营当时是照旧地址联系的，记录必须还对得上。
 *
 * ## 三态，不做中间态
 *
 *   `pending` / `approved` / `rejected` —— 运营的实际动作只有"联系并决定"，
 *   多出来的状态没人推进，最后全卡在中间。
 *
 * ## 为什么 `board_name` 要单独存一份
 *
 *   版块会被改名、也会被删。只存 `board_id` 的话，
 *   后台看到的就成了一条"想管（未知版块）"的记录 —— 而运营正是靠
 *   "他想管哪个版块"来判断该不该批的。所以名字存快照。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Models;

use App\Models\User;
use App\Modules\Auth\Models\Admin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class ModeratorApplication extends Model
{
    use SoftDeletes;

    /** 待处理（**后台"通知"数的来源**） */
    public const STATUS_PENDING = 'pending';

    /** 已通过 */
    public const STATUS_APPROVED = 'approved';

    /** 已拒绝 */
    public const STATUS_REJECTED = 'rejected';

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `status` / `reviewed_*`** —— 那几个是**审核结果**，
     *    只能由后台接口写。放进 fillable 会让"申请人自己提交一条 approved"成立。
     *
     * ⚠️ 也**不含 `board_name`** —— 它是**服务端从版块表快照来的**，
     *    不该让请求指定（否则可以伪造"我申请的是 A 版块"而 `board_id` 指 B）。
     *
     * @var list<string>
     */
    protected $fillable = ['user_id', 'name', 'contact', 'board_id', 'experience', 'reason'];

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
        return ['reviewed_at' => 'datetime'];
    }

    /**
     * 申请人（可空：人删了记录要留着）。
     *
     * @return BelongsTo<User, $this>  申请人
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * 想管理的版块（可空：版块可能在申请后被删）。
     *
     * @return BelongsTo<ForumBoard, $this>  版块
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function board(): BelongsTo
    {
        return $this->belongsTo(ForumBoard::class, 'board_id');
    }

    /**
     * 处理人。
     *
     * @return BelongsTo<Admin, $this>  处理人
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }

    /**
     * 只取待处理的。
     *
     * @param  Builder<ModeratorApplication>  $query  查询
     * @return Builder<ModeratorApplication>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * 出参整形。
     *
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function toPayload(): array
    {
        return [
            'id' => (int) $this->getKey(),
            'user_id' => $this->user_id,
            'name' => (string) $this->name,
            'contact' => (string) $this->contact,
            'board_id' => $this->board_id,
            // 版块名快照 —— 版块没了也看得出他当时想管哪个
            'board_name' => (string) $this->board_name,
            'experience' => (string) ($this->experience ?? ''),
            'reason' => (string) $this->reason,
            'status' => (string) $this->status,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
