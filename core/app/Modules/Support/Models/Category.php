<?php

declare(strict_types=1);

/**
 * Category —— **全局分类**（横切能力，文章 / 博客 / 论坛共用）
 *
 * 本文件属于 core（纯 API 后端）的 **Support 模块**，理由同 `Tag`：
 * 分类要被三个内容模块共用，挂在任何一个业务模块下都会造成反向依赖。
 *
 * 与 Tag 的三处不同（都是刻意的）：
 *   1. **没有 `use_count`**：分类是"大颗粒"的（全站也就十几个），
 *      "每个分类下多少内容"用一次 `COUNT(*)` 就能出，不值得为它维护冗余计数 ——
 *      冗余计数的代价是"每次挂/摘都要同事务维护，漏一处就永远对不上"。
 *   2. **有 `description`**：分类要让人选对，一句说明比多一次点击划算得多。
 *   3. **有 `hue`**：分类在界面上是带色的分组（和论坛版块、产品一个做法）。
 *
 * ⚠️ **论坛的「版块」不是分类**，两者并存：
 *   版块（`forum_boards`）是论坛自己的结构（"去哪个区发帖"），有独立表与计数；
 *   分类是跨模块的主题归类（"这条内容属于什么主题"）。
 *   一篇帖子可以既在「使用求助」版块、又属于「安装部署」分类。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Support\Models;

use Illuminate\Database\Eloquent\Model;

final class Category extends Model
{
    /**
     * 可批量赋值字段。
     *
     * @var list<string>
     */
    protected $fillable = ['slug', 'name', 'description', 'hue', 'is_private', 'sort'];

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
            'hue' => 'integer',
            'sort' => 'integer',
        ];
    }

    /**
     * 出参形状（公开与后台共用）。
     *
     * @param  Category  $category  分类
     * @param  bool  $withPrivateFlag  是否带上 `is_private`（后台用）
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public static function payload(Category $category, bool $withPrivateFlag = false): array
    {
        $payload = [
            'id' => (int) $category->getKey(),
            'slug' => (string) $category->slug,
            'name' => (string) $category->name,
            'description' => (string) $category->description,
            'hue' => (int) $category->hue,
            'sort' => (int) $category->sort,
        ];

        if ($withPrivateFlag) {
            $payload['is_private'] = (bool) $category->is_private;
        }

        return $payload;
    }
}
