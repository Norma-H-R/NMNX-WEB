<?php

declare(strict_types=1);

/**
 * Tag —— **全局标签**（横切能力，文章 / 博客 / 论坛共用）
 *
 * 本文件属于 core（纯 API 后端）的 **Support 模块**，不属于哪个具体的内容模块。
 * 理由：标签要被 Content（文章）、Blog（博客）、Forum（论坛）同时使用，
 * 挂在任何一个业务模块下都会让另外两个反向依赖它。
 *
 * ⚠️ 与各内容表上的 `tags` **json 列**的关系：
 *   那些 json 列是历史遗留（各模块文档里"先用 JSON 够用"的产物），**保留但不再新增**。
 *   本表才是权威 —— 只有它能支持反向查询（"这个标签下有哪些内容"）、唯一约束与用量统计。
 *   新代码一律用本表，不要再往 json 列里写。
 *
 * ⚠️ **本模型刻意不提供"标签 → 内容"的关联方法**：
 *   多态关联的方向是「内容 → 标签」（`morphToMany`），
 *   反向（标签 → 内容）要知道**具体是哪种内容**才能查 ——
 *   而"哪种内容"是调用方才知道的事（文章页只关心文章，博客页只关心博客）。
 *   硬写一个返回"混合类型集合"的关联，用起来必然要在外面再过滤一遍，
 *   还不如由 `TaxonomyService` 按类型显式查询来得清楚。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Support\Models;

use Illuminate\Database\Eloquent\Model;

final class Tag extends Model
{
    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `use_count`**：它是冗余计数，只能由 `TaxonomyService`
     * 在挂/摘标签的**同一事务**里 ±1。放开批量赋值等于给"凭空改计数"开口子。
     *
     * @var list<string>
     */
    protected $fillable = ['slug', 'name', 'is_private', 'sort'];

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
            'is_private' => 'boolean',
            'use_count' => 'integer',
            'sort' => 'integer',
        ];
    }

    /**
     * 出参形状（公开与后台共用）。
     *
     * 用法：
     *   $payload = Tag::payload($tag);
     *
     * 边界/注意：
     *   `is_private` **只在后台的出参里给**。公开接口拿到的标签列表
     *   本来就该是过滤过的（见 `TaxonomyService::publicTags()`），
     *   但这里仍然把字段吐出来，是为了让后台能编辑它 ——
     *   公开侧要不要显示由调用方决定，不由模型决定。
     *
     * @param  Tag  $tag  标签
     * @param  bool  $withPrivateFlag  是否带上 `is_private`（后台用）
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public static function payload(Tag $tag, bool $withPrivateFlag = false): array
    {
        $payload = [
            'id' => (int) $tag->getKey(),
            'slug' => (string) $tag->slug,
            'name' => (string) $tag->name,
            'use_count' => (int) $tag->use_count,
            'sort' => (int) $tag->sort,
        ];

        if ($withPrivateFlag) {
            $payload['is_private'] = (bool) $tag->is_private;
        }

        return $payload;
    }
}
