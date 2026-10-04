<?php

declare(strict_types=1);

/**
 * ProductGrant —— 产品试用资格（模块 14 的延伸）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块。
 * 用途：**用户维度**的试用资格 —— 谁拿到了哪个产品的试用、什么时候到期。
 *       后台可发放/撤销，用户也能在官网自己领（`source` 区分）。
 * 谁在调：ProductGrantService、`/api/v1/admin/products/{id}/grants`、
 *        `/api/v1/member/product-grants`。
 *
 * ⚠️ 与 License 模块（模块 03）**不是一回事**，别混：
 *   | | 这张表 | License 模块 |
 *   |---|---|---|
 *   | 维度 | **用户**（站内会员） | **机器**（`machine_id`） |
 *   | 用途 | 官网上的试用资格 | EA 客户端的激活校验 |
 *   | 凭证 | 无（登录即认） | `license_key` |
 *   | 宽限期 | 不涉及 | 核心机制（`grace_until`） |
 *
 * 两个约定（写在这里，因为它们容易被"顺手简化"掉）：
 *   1. **`expires_at = null` 表示永久有效**，不是"忘了填"。
 *      查询"当前是否有效"时，`null` 必须当成"永不过期"，写反了就变成"永不可用"。
 *   2. **`status` 只有 `active` / `revoked`**。**"已过期"不写进 status** ——
 *      那是 `expires_at` 算出来的结论，存进去就等于给自己造了一个
 *      必须定时任务去刷新的状态字段（不刷就永远显示 active）。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
 */

namespace App\Modules\Product\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ProductGrant extends Model
{
    /** 状态：有效 */
    public const STATUS_ACTIVE = 'active';

    /** 状态：已撤销（后台手动收回） */
    public const STATUS_REVOKED = 'revoked';

    /** 来源：后台发放 */
    public const SOURCE_ADMIN = 'admin';

    /** 来源：用户自己在官网领取 */
    public const SOURCE_SELF = 'self';

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `revoked_at`**：撤销是一个有语义的动作（同时要改 `status`），
     *    走 `ProductGrantService::revoke()`，不要在这里开口子让"只改时间不改状态"成立。
     *
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'user_id',
        'status',
        'source',
        'granted_at',
        'expires_at',
        'note',
    ];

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
        return [
            'granted_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * 所属产品。
     *
     * @return BelongsTo<Product, $this>  产品
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * 被授权的用户。
     *
     * @return BelongsTo<User, $this>  会员总表里的用户
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * 当前是否有效。
     *
     * 用法：
     *   $grant->isEffective();
     *
     * 边界/注意：
     *   两个条件缺一不可：
     *     - `status` 必须是 `active`（被撤销了，哪怕还没到期也无效）
     *     - `expires_at` 为 null（永久）**或**还没到
     *
     *   ⚠️ `expires_at === null` 的判断**不能省**。省掉的话，永久有效的资格
     *   会被 `null < now()` 判成"已过期"，而后台看不出任何异常
     *   （记录明明在、状态也是 active）—— 这类 bug 极难定位。
     *
     * @return bool 有效返回 true
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function isEffective(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        if ($this->expires_at === null) {
            return true;
        }

        return $this->expires_at->isFuture();
    }

    /**
     * 剩余天数（用于界面显示"还剩几天"）。
     *
     * 用法：
     *   $grant->remainingDays();   // 12，或 null（永久）
     *
     * 边界/注意：
     *   永久资格返回 **null** 而不是一个大数字；已经过期的返回 **0**（不返回负数）——
     *   界面上"还剩 -5 天"是没有意义的文案。
     *
     * @return int|null 剩余天数；永久有效时为 null
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function remainingDays(): ?int
    {
        if ($this->expires_at === null) {
            return null;
        }

        if ($this->expires_at->isPast()) {
            return 0;
        }

        // ceil：还差 3 小时到期应当显示"还剩 1 天"，而不是"还剩 0 天"
        return (int) ceil(now()->diffInHours($this->expires_at) / 24);
    }
}
