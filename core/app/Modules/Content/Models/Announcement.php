<?php

declare(strict_types=1);

/**
 * Announcement —— 官网**公告**（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：后台发公告 → 存库 → 官网读。**"官方通知"这条链的主角**。
 * 谁在调：`AdminAnnouncementController`（写）、`PublicAnnouncementController`（读）。
 *
 * ## ⚠️ 公告 ≠ 文章（用户 2026-10-05 定调："公告是公告，文章是文章"）
 *
 * 曾经图省事把公告做成"文章挂 `notice` 分类"（`PostManager category="notice"`），
 * **那条路已经作废** —— 因为那样公告**拿不到两个关键能力**：
 *
 *   | 能力 | 说明 | 为什么文章给不了 |
 *   |---|---|---|
 *   | **展示窗口** `starts_at` / `ends_at` | "活动只在某段时间挂出来" | 文章只有 `published_at`（发布就一直在） |
 *   | **级别** `level` | 普通 / 注意 / 严重，决定前端样式 | 文章没有这个概念 |
 *
 * 所以公告是**独立表、独立接口**，不是文章的一种。
 *
 * ## 正文是 HTML，不是 Markdown
 *
 * `body_html` 是**唯一真实来源**（与文章一致）：内容由富文本编辑器产出，
 * 服务端过 `Support\Html` 消毒后落库。**本模块不许自己写过滤**（那是模块 0 的职责）。
 * `body_md` 是建表时留下的旧列，**新写入不再用它**。
 *
 * 这也正是用户要的"**公告里可以直接贴链接让人点**"——
 * HTML 里写 `<a href="…">` 就行，不用非让运营学 Markdown 语法。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Models;

use App\Modules\Auth\Models\Admin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Announcement extends Model
{
    use SoftDeletes;

    /** 状态：草稿（还没想好要不要发） */
    public const STATUS_DRAFT = 'draft';

    /** 状态：已发布（**还要看在不在展示窗口内**） */
    public const STATUS_PUBLISHED = 'published';

    /** 状态：已下架（手动撤下，不再展示，但记录留着） */
    public const STATUS_HIDDEN = 'hidden';

    /** 级别：普通 */
    public const LEVEL_INFO = 'info';

    /** 级别：注意 */
    public const LEVEL_WARNING = 'warning';

    /** 级别：严重 */
    public const LEVEL_CRITICAL = 'critical';

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `status`** —— 它是"决定要不要对外展示"的开关，
     *    只能由后台的发布接口写（`notice.publish` 权限），
     *    放进 fillable 会让"新建时顺手传个 published"绕过那道权限。
     *
     * ⚠️ **不含 `author_id`** —— 作者由服务端从当前登录管理员取，
     *    不该让请求指定"这条公告是谁发的"。
     *
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'body_html',
        'level',
        'starts_at',
        'ends_at',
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
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * 发布者（可空：系统/导入的公告可能没有具体作者）。
     *
     * @return BelongsTo<Admin, $this>  发布者
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'author_id');
    }

    /**
     * **当前应当对外展示的公告** —— 这个 scope 是"窗口逻辑的唯一实现"。
     *
     * 用法：
     *   Announcement::query()->visible()->orderBy('id', 'desc')->get();
     *
     * 规则（三条缺一不可）：
     *   1. `status = published`（草稿与已下架都不出）
     *   2. `starts_at` 为 null **或** 已到时间（null = 立刻生效）
     *   3. `ends_at` 为 null **或** 还没到时间（null = 永不结束）
     *
     * ⚠️ **列表与详情必须都走它** —— 各写一遍的话，迟早出现
     *    "列表里点得进去、详情却 404"（或者反过来：本该下线的公告还能被直接访问）。
     *    这种不一致很难在测试里发现，因为两个接口单独看都"正常"。
     *
     * @param  Builder<Announcement>  $query  查询
     * @return Builder<Announcement>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopeVisible(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('status', self::STATUS_PUBLISHED)
            ->where(function (Builder $inner) use ($now): void {
                $inner->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function (Builder $inner) use ($now): void {
                $inner->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            });
    }

    /**
     * 出参整形（列表与详情共用，**只有 `body_html` 按需带**）。
     *
     * 边界/注意：
     *   `level` 与 `status` 都给**短键**（`info` / `published`）——
     *   中文文案归前端管（改文案不用动后端）。
     *
     * @param  bool  $withBody  是否带正文（列表不带，省流量）
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function toPayload(bool $withBody = false): array
    {
        $payload = [
            'id' => (int) $this->getKey(),
            'title' => (string) $this->title,
            'level' => (string) $this->level,
            'status' => (string) $this->status,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'author' => $this->relationLoaded('author') && $this->author !== null
                ? ['name' => (string) $this->author->name]
                : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($withBody) {
            $payload['body_html'] = (string) $this->body_html;
        }

        return $payload;
    }
}
