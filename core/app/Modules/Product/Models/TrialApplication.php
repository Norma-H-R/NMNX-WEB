<?php

declare(strict_types=1);

/**
 * TrialApplication —— 测试/观摩资格申请（一行 = 一次申请）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块。
 * 用途：官网 `/apply` 提交上来的申请落在这里，运营在后台处理。
 * 谁在调：`MemberTrialApplicationController`（写）、`AdminTrialApplicationController`（读与处理）。
 *
 * ⚠️ **联系信息是快照**（`name`/`phone`/`email` 直接存表单值）。
 *    不要"顺手改成关联用户表" —— 申请要的是"能联系上他的那个号"，
 *    而且用户后来改号之后，运营当时是照旧号联系的，记录必须还对得上。
 *
 * ⚠️ 状态机**只有三态**：`pending` / `approved` / `rejected`。
 *    不做"审核中/复审中"这类中间态 —— 运营的实际动作只有"联系并决定"一件事，
 *    多出来的状态没人推进，最后全卡在中间。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     face/app/pages/apply.vue
 */

namespace App\Modules\Product\Models;

use App\Models\User;
use App\Modules\Auth\Models\Admin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class TrialApplication extends Model
{
    use SoftDeletes;

    /** 待处理（**后台"通知"数就是它的条数**） */
    public const STATUS_PENDING = 'pending';

    /** 已通过 */
    public const STATUS_APPROVED = 'approved';

    /** 已拒绝 */
    public const STATUS_REJECTED = 'rejected';

    /** 申请类型：测试资格（拿软件自己跑） */
    public const KIND_TEST = 'test';

    /** 申请类型：观摩资格（只看，不动手） */
    public const KIND_WATCH = 'watch';

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `status` / `reviewed_by` / `reviewed_at` / `review_note`** ——
     *    那几个是**运营处理的结果**，只能由后台接口写。
     *    放进 fillable 会让"申请人自己提交一条 approved"变成可能。
     *
     * @var list<string>
     */
    protected $fillable = ['user_id', 'name', 'phone', 'email', 'platform', 'scale', 'kind', 'note'];

    /**
     * 取字段的类型转换表。
     *
     * @return array<string, string>  字段 => cast 规则
     *
     * @version 0.1.0
     * @since   2026-10-04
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
     * @since   2026-10-04
     * @todo    无
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * 处理人。
     *
     * @return BelongsTo<Admin, $this>  处理人
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }

    /**
     * 只取待处理的（后台通知与默认列表都用它）。
     *
     * @param  Builder<TrialApplication>  $query  查询
     * @return Builder<TrialApplication>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /**
     * 出参整形。
     *
     * 边界/注意：
     *   对外字段名用 **snake_case**（与其它后台接口一致），前端那套映射由它的数据层做。
     *   `review_note`（内部备注）**只给后台** —— 前台接口不要复用它，那是运营写给自己人看的。
     *
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->getKey(),
            'user_id' => $this->user_id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'platform' => $this->platform,
            'scale' => $this->scale,
            'kind' => $this->kind,
            'note' => (string) $this->note,
            'status' => $this->status,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
