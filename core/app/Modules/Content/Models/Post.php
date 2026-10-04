<?php

declare(strict_types=1);

/**
 * Post —— 官网**官方文章**（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：后台编辑文章 → 存库 → 官网读取。**"后端改了前端能看到"这条链的主角**。
 * 谁在调：`AdminPostController`（写）、`PublicPostController`（读）。
 *
 * ⚠️ **文章 ≠ 博客**（用户 2026-10-04 划界）：
 *   - **文章**：官方发布、**通用内容**（公告/说明/长文都用它）→ 本模块；
 *   - **博客**：会员投稿 UGC → 模块 10 Blog；**论坛** → 模块 11 Forum。
 *   三者表与接口分开；**唯一共用**的是通用 `comments`/`reactions`（`target_type='post'`）
 *   与 Markdown 渲染那一套。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Models;

use App\Modules\Auth\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Post extends Model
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
     * ⚠️ **不含 `*_count` 与 `is_pinned`**：计数由阅读逻辑维护；
     *    置顶是**编辑决策**，应当只在后台接口里由明确的字段设置，不该被批量赋值带进来。
     *
     * @var list<string>
     */
    protected $fillable = [
        'slug', 'title', 'excerpt', 'body_md', 'body_html',
        'category', 'tags', 'status', 'author_id', 'published_at',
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
            'tags' => 'array',
            'is_pinned' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    /**
     * 发布者（官方的人）。
     *
     * 边界/注意：
     *   指向 `admins` 表而不是 `users` —— 文章是官方发布的。
     *   可以为 null（系统自动发布 / 发布者已删）。
     *
     * @return BelongsTo<Admin, $this>  管理员
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'author_id');
    }

    /**
     * 是否已发布（对外可见的判据）。
     *
     * 用法：
     *   $post->isPublished();
     *
     * 边界/注意：
     *   用 `status` 判，**不要**用 `published_at` 是否为空 —— 将来做"定时发布"时，
     *   "有发布时间但还没到点"会成为合法状态。
     *
     * @return bool  已发布返回 true
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }
}
