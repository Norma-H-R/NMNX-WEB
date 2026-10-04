<?php

declare(strict_types=1);

/**
 * Notification —— 站内通知（模块 07 Member）
 *
 * 本文件属于 core（纯 API 后端）的 Member 模块。
 * 用途：让用户知道"有人回复了我"。官网 `/notices` 里那一栏回复通知此前是**写死的**，
 *       因为"我收到的回复"是**用户维度**的数据（公告是公开数据，所以能先接）。
 * 谁在调：`MemberNotificationController`（读、标已读）。
 *        **写入口暂时没有** —— 见下。
 *
 * ## ⚠️ 本文件只做"读"，通知的产生**还没接**
 *
 *   一个通知应该在"有人回复了你的评论"那一刻产生（在 `CommentService` 里）。
 *   本轮**刻意没做那个写入** —— 因为它是**跨越评论模块的一个副作用**：
 *   回复要判断"被回复的是谁的评论"、"要不要给自己回复自己发通知"、
 *   "同一件事重复触发怎么办"，那些规则要和通知中心一起设计，
 *   顺手塞进 `CommentService` 会让那个文件多出一堆与评论无关的分支。
 *
 *   所以现在的状态是：**表与读接口就绪，写入待接**。
 *   界面上的那一栏在没人回复过的时候是空的（这是**诚实**的：
 *   确实没有通知）。等写入接上，它自然就满了。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/07-member.md
 */

namespace App\Modules\Member\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Notification extends Model
{
    /** 类型：有人回复了你的评论 */
    public const KIND_REPLY = 'reply';

    /** 类型：有人评论了你的内容（博客 / 帖子） */
    public const KIND_COMMENT = 'comment';

    /** 类型：有人在评论里提到了你 */
    public const KIND_MENTION = 'mention';

    /** 目标：博客 */
    public const TARGET_BLOG = 'blog';

    /** 目标：博客评论 */
    public const TARGET_BLOG_COMMENT = 'blog_comment';

    /** 目标：论坛帖 */
    public const TARGET_FORUM_POST = 'forum_post';

    /** 目标：论坛评论 */
    public const TARGET_FORUM_COMMENT = 'forum_comment';

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `user_id`**：收件人必须由服务端决定（"给被回复的那个人"），
     *    让请求指定收件人等于可以给任何人发通知。
     *
     * ⚠️ **不含 `read_at`**：已读状态走 `markRead()`，不该能被 create 带进来。
     *
     * @var list<string>
     */
    protected $fillable = ['kind', 'target_type', 'target_id', 'actor_id', 'excerpt'];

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
        return ['read_at' => 'datetime'];
    }

    /**
     * 收件人。
     *
     * @return BelongsTo<User, $this>  收件人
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
     * 触发者（谁回复的）。
     *
     * @return BelongsTo<User, $this>  触发者
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * 只看未读的。
     *
     * @param  Builder<Notification>  $query  查询
     * @return Builder<Notification>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    /**
     * 标记为已读（幂等：已读的再标一次不改时间）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function markRead(): void
    {
        if ($this->read_at !== null) {
            return;
        }

        $this->read_at = now();
        $this->save();
    }
}
