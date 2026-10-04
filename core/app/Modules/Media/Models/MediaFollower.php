<?php

declare(strict_types=1);

/**
 * MediaFollower —— 自媒体账号下的关注者（模块 15 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：记录"谁关注了我们的公众号 / 小程序"，以及他与站内用户是否已绑定。
 * 谁在调：`MediaAccount::followers()`（拿数量）、
 *        将来的绑定接口（unionid 自动绑定 / 扫码 / 手机号，见规格文档待办）。
 *
 * ## 本文件当前只服务于一件事：`follower_count`
 *
 *   前端账号列表要显示"关联的粉丝数"。那个数字**从这张表 COUNT 出来**，
 *   不在 `media_accounts` 上存冗余列 —— 存了就要在"关注"与"取关"两处
 *   同时维护它，迟早漂成"显示 1200、实际 1180"。
 *
 * ## ⚠️ 一张有"未绑定"状态的表（将来做绑定功能时的关键）
 *
 *   `user_id` **可空**：关注者可以在微信里关注了我们，但**还没在站内注册/绑定**。
 *   规格文档里有一条要求："**未绑定关注者不获得任何权限**" ——
 *   所以业务侧判断权限时**只能认 `user_id` 非空**，
 *   不能因为"他是我们的关注者"就给他什么。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md
 */

namespace App\Modules\Media\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MediaFollower extends Model
{
    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `user_id`**：绑定关系是**安全边界**（"未绑定不获得任何权限"），
     *    只能由绑定流程显式写入（且要有验证过程：unionid 一致 / 扫码 / 短信）。
     *    放进 fillable 会让"请求里带个 user_id 就把关注者绑成某个会员"成立 ——
     *    那是拿别人身份的操作。
     *
     * @var list<string>
     */
    protected $fillable = [
        'account_id',
        'platform',
        'open_id',
        'union_id',
        'nickname',
        'avatar_url',
        'subscribed',
        'subscribed_at',
        'unsubscribed_at',
        'last_interact_at',
        'tags',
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
            'subscribed' => 'boolean',
            'tags' => 'array',
            'subscribed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
            'last_interact_at' => 'datetime',
        ];
    }

    /**
     * 所属账号。
     *
     * @return BelongsTo<MediaAccount, $this>  账号
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(MediaAccount::class, 'account_id');
    }

    /**
     * 绑定的站内用户（**可空 = 还没绑定**）。
     *
     * @return BelongsTo<User, $this>  站内用户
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
     * 只取"仍在关注"的（取关的要留在表里做历史，但不算数）。
     *
     * @param  Builder<MediaFollower>  $query  查询
     * @return Builder<MediaFollower>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopeSubscribed(Builder $query): Builder
    {
        return $query->where('subscribed', true);
    }
}
