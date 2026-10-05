<?php

declare(strict_types=1);

/**
 * PublicTaxonomyController —— 分类与标签的公开读（横切能力）
 *
 * 本文件属于 core（纯 API 后端）的 Support 模块。
 * 用途：给官网前端提供"可选的分类 / 标签列表"（筛选栏、编辑器里的标签选择器）。
 * 谁在调：`/api/v1/public/taxonomy/*`。
 *
 * ⚠️ 这一组返回的是**可见字典**：`is_private = true` 的项**不会出现**。
 *    过滤在 `TaxonomyService` 里用 SQL 做（不是拿回来再 filter），
 *    见那边的注释。**这里是前端唯一该用的来源** ——
 *    前端自己维护一份标签列表必然和后端漂移。
 *
 * ⚠️ "某个标签/分类下有哪些内容"不在这里 —— 那要按内容类型分别查，
 *    属于各内容模块的接口（文章列表支持 `?tag=xxx`，博客/论坛同理）。
 *    本控制器只管**字典本身**。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Support\Http\Controllers;

use App\Modules\Support\Http\ApiResponse;
use App\Modules\Support\Models\Category;
use App\Modules\Support\Models\Tag;
use App\Modules\Support\Services\TaxonomyService;
use Illuminate\Http\JsonResponse;

final class PublicTaxonomyController
{
    /**
     * 构造：注入分类标签服务。
     *
     * @param  TaxonomyService  $taxonomy  字典读写
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function __construct(
        private readonly TaxonomyService $taxonomy,
    ) {}

    /**
     * 公开分类列表。
     *
     * 用法：
     *   GET /api/v1/public/taxonomy/categories
     *   200 → data: { "items": [ { "id":1, "slug":"guide", "name":"指南",
     *                             "description":"…", "hue":200 } ] }
     *
     * 边界/注意：
     *   **不返回 `is_private`**：这一组本来就只含公开项，
     *   再把标记吐出去等于告诉外界"后台还有一些隐藏分类"，没必要。
     *
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function categories(): JsonResponse
    {
        return ApiResponse::ok([
            'items' => $this->taxonomy->categories()
                ->map(static fn (Category $category): array => Category::payload($category))
                ->values()
                ->all(),
        ]);
    }

    /**
     * 公开标签列表。
     *
     * 用法：
     *   GET /api/v1/public/taxonomy/tags
     *   200 → data: { "items": [ { "id":5, "slug":"performance", "name":"性能",
     *                             "use_count":12 } ] }
     *
     * 边界/注意：
     *   **按 `use_count` 倒序**（热门在前）。编辑器里的标签选择器
     *   按这个顺序展示最省事 —— 常用标签一眼可见。
     *   上线后如果标签量很大，这里应当加分页或"按前缀搜索"，目前上限 200 条。
     *
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    标签量大时补搜索与分页
     */
    public function tags(): JsonResponse
    {
        return ApiResponse::ok([
            'items' => $this->taxonomy->tags()
                ->map(static fn (Tag $tag): array => Tag::payload($tag))
                ->values()
                ->all(),
        ]);
    }
}
