<?php

declare(strict_types=1);

/**
 * Moment —— 官网**动态**（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：后台发一条短动态 → 存库 → 官网首页那条"动态流"读它。
 * 谁在调：`AdminMomentController`（写）、`PublicMomentController`（读）。
 *
 * ## 动态是什么、不是什么
 *
 * **是**：官方随手发的一两句话（"新版点阵延迟降到 2ms"），出现在首页动态流里。
 * **不是**：文章（没有标题、没有详情页、没有分类标签）、
 *          也不是公告（**没有展示窗口、没有级别** —— 发出来就在那儿）。
 *
 * ⚠️ **别照抄公告的字段**：公告有 `starts_at` / `ends_at` / `level`，
 *    动态一个都没有。给动态加上"窗口"会逼运营回答"这条动态什么时候下线"，
 *    而那个问题对一句话的更新来说没有意义 —— **字段不是越多越好**。
 *
 * ## 正文是 HTML（与文章、公告一致）
 *
 * `body_html` 是唯一真实来源，由编辑器产出 + 服务端 `Support\Html` 消毒。
 * `body_md` 是建表留下的旧列，新写入不再用它。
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

final class Moment extends Model
{
    use SoftDeletes;

    /** 状态：草稿 */
    public const STATUS_DRAFT = 'draft';

    /** 状态：已发布 */
    public const STATUS_PUBLISHED = 'published';

    /** 状态：已下架 */
    public const STATUS_HIDDEN = 'hidden';

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `status` 与 `is_pinned`**：
     *   · `status` 是"要不要对外展示"，只能走发布接口（`moment.*` 那套权限）；
     *   · `is_pinned` 是**编辑决策** —— 让"新建时顺手传个置顶"能生效的话，
     *     任何能发动态的人都能把自己的话顶到最前面（与文章那边同一个理由）。
     *   两者都由服务层在处理发布/编辑时显式设置。
     *
     * ⚠️ 也不含 `author_id`：作者由服务端从当前登录管理员取。
     *
     * @var list<string>
     */
    protected $fillable = ['body_html'];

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
            'is_pinned' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    /**
     * 发布者（可空）。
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
     * **当前应当对外展示的动态** —— 与公告的 `visible()` 是同一种东西。
     *
     * 规则：`status = published`（动态**没有窗口** —— 发出来就在，下线靠改状态）。
     *
     * @param  Builder<Moment>  $query  查询
     * @return Builder<Moment>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * 动态流的默认顺序：**置顶在前，其余按发布时间倒序**。
     *
     * 边界/注意：
     *   与论坛帖列表同一个套路 —— 两级排序缺一不可：
     *   只按 `published_at` 排，置顶的会沉下去；
     *   只按 `is_pinned` 排，置顶之间与普通之间的顺序就是随机的。
     *   `COALESCE` 兜住"已发布但 `published_at` 为空"的脏数据（否则那几条会排到最后）。
     *
     * @param  Builder<Moment>  $query  查询
     * @return Builder<Moment>  排好序的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopeFeedOrder(Builder $query): Builder
    {
        return $query
            ->orderByDesc('is_pinned')
            ->orderByRaw('COALESCE(published_at, created_at) DESC');
    }

    /**
     * 出参整形。
     *
     * 边界/注意：
     *   动态**没有标题也没有详情页**，所以出参很薄 ——
     *   前端拿它渲染成一小块文字，点了不跳转（如果里面有链接，链接自己跳）。
     *
     * @param  bool  $withBody  是否带正文（列表页也带：动态就一两句话，省不了什么流量，
     *                          而不带的话列表要显示什么？）
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function toPayload(bool $withBody = true): array
    {
        $payload = [
            'id' => (int) $this->getKey(),
            'is_pinned' => (bool) $this->is_pinned,
            'status' => (string) $this->status,
            'published_at' => $this->published_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($withBody) {
            $payload['body_html'] = (string) $this->body_html;
        }

        return $payload;
    }
}
