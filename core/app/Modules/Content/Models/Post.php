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
 *   三者表与接口分开；**唯一共用**的是通用 `comments`/`reactions`（`target_type='post'`）、
 *   全局分类与标签（`categories` / `tags` + 两张多态关联表）。
 *
 * ⚠️ **本模型没有 `category` / `tags` 字段了**（2026-10-04 结构变更）：
 *   分类与标签**不再是本表上的列**，而是走 `categorizables` / `taggables`
 *   多态关联（见 `Support\TaxonomyService`）。
 *   所以读写分类标签**不能**靠 `$post->categories` 这类关联属性 ——
 *   本模型**刻意不提供**它们：多态反查在列表页会产生 N+1，
 *   统一由 `TaxonomyService::{categoriesOfMany,tagsOfMany}()` 批量取。
 *
 * ⚠️ **正文存 `body_html`（HTML），没有 `body_md` 了**：
 *   内容由富文本编辑器（TipTap）直接产出 HTML，服务端过 `Support\Html` 消毒后落库。
 *
 * @version 0.2.0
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
     * ⚠️ **不含 `category` / `tags`**：那两样已经不在本表上了（见类注释）。
     *
     * @var list<string>
     */
    protected $fillable = [
        'slug', 'title', 'excerpt', 'body_html',
        'status', 'author_id', 'published_at',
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
