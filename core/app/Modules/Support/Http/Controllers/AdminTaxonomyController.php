<?php

declare(strict_types=1);

/**
 * AdminTaxonomyController —— 分类与标签的后台维护（横切能力）
 *
 * 本文件属于 core（纯 API 后端）的 Support 模块。
 * 用途：维护全局字典 —— 新增/改名/改色/设私有/排序/删除。
 * 谁在调：`/api/v1/admin/taxonomy/*`（`auth:admin` + `permission:article.category`）。
 *
 * ⚠️ **权限点为什么用 `article.category`**：
 *   `docs/permissions.md` 里没有"全局分类标签"这一项，但有两个语义相近的：
 *   `article.category`（文章-分类与标签）与 `blog.category`（博客-分类与标签）。
 *   字典是**全局唯一**的，用两个 key 去管同一份数据必然打架（谁有权改？
 *   一个人能改文章分类却改不了全局字典，说不通）。
 *   所以统一用 `article.category`（article 是"官方内容"的主线）。
 *   将来要拆成独立的 `taxonomy.*`，按规矩**只在 `PermissionRegistry` 登记新 key**，
 *   再改路由那几行中间件。
 *
 * ⚠️ **后台列表返回 `is_private`**（公开列表不返回）—— 后台要能看见并编辑它。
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
use Illuminate\Http\Request;

final class AdminTaxonomyController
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
     * 分类列表（**含私有**）。
     *
     * 用法：
     *   GET /api/v1/admin/taxonomy/categories
     *   200 → data: { "items": [ { …, "is_private":true } ] }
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
            'items' => $this->taxonomy->categories(includePrivate: true)
                ->map(static fn (Category $category): array => Category::payload($category, true))
                ->values()
                ->all(),
        ]);
    }

    /**
     * 新建分类。
     *
     * 用法：
     *   POST /api/v1/admin/taxonomy/categories
     *   { "name":"指南", "slug":"guide", "description":"…", "hue":200, "is_private":false, "sort":0 }
     *   200 → data: { "category": { … } }
     *
     * 边界/注意：
     *   `slug` 可留空（由 `name` 生成）—— 中文名生成不出可读 slug 时会兜底，
     *   见 `TaxonomyService::uniqueSlug()`。
     *
     * @param  Request  $request  请求
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function storeCategory(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hue' => ['sometimes', 'integer', 'min:0', 'max:360'],
            'is_private' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        $category = $this->taxonomy->createCategory($validated);

        return ApiResponse::ok(['category' => Category::payload($category, true)]);
    }

    /**
     * 修改分类。
     *
     * 用法：
     *   PATCH /api/v1/admin/taxonomy/categories/3   { "name":"新名字" }
     *
     * 边界/注意：
     *   只处理请求里出现的键（部分更新）。**`slug` 允许改** ——
     *   分类是内部字典，改 slug 只影响筛选参数，不涉及已发布内容的链接。
     *
     * @param  Request  $request  请求
     * @param  Category  $category  目标分类
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function updateCategory(Request $request, Category $category): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:64'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hue' => ['sometimes', 'integer', 'min:0', 'max:360'],
            'is_private' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        $updated = $this->taxonomy->updateCategory($category, $validated);

        return ApiResponse::ok(['category' => Category::payload($updated, true)]);
    }

    /**
     * 删除分类。
     *
     * 用法：
     *   DELETE /api/v1/admin/taxonomy/categories/3
     *   200 → data: {}
     *
     *   422 → SYS_VALIDATION（还有内容在用它）
     *
     * 边界/注意：
     *   **被引用时不允许删**（"先把引用清掉再删"），理由见服务层注释：
     *   直接删会让那些内容悄悄少一个分类，而编辑者并不知道。
     *
     * @param  Category  $category  目标分类
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function destroyCategory(Category $category): JsonResponse
    {
        $this->taxonomy->deleteCategory($category);

        return ApiResponse::ok();
    }

    /**
     * 标签列表（**含私有**）。
     *
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function tags(): JsonResponse
    {
        return ApiResponse::ok([
            'items' => $this->taxonomy->tags(includePrivate: true)
                ->map(static fn (Tag $tag): array => Tag::payload($tag, true))
                ->values()
                ->all(),
        ]);
    }

    /**
     * 新建标签。
     *
     * 用法：
     *   POST /api/v1/admin/taxonomy/tags
     *   { "name":"性能", "slug":"performance", "is_private":false }
     *   200 → data: { "tag": { … } }
     *
     * 边界/注意：
     *   `is_private: true` 的标签**只会出现在后台的列表里**，
     *   会员侧既看不到也挂不上（由 `TaxonomyService::syncTags()` 拦）。
     *
     * @param  Request  $request  请求
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function storeTag(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'is_private' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        $tag = $this->taxonomy->createTag($validated);

        return ApiResponse::ok(['tag' => Tag::payload($tag, true)]);
    }

    /**
     * 修改标签。
     *
     * @param  Request  $request  请求
     * @param  Tag  $tag  目标标签
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function updateTag(Request $request, Tag $tag): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:64'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'is_private' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        $updated = $this->taxonomy->updateTag($tag, $validated);

        return ApiResponse::ok(['tag' => Tag::payload($updated, true)]);
    }

    /**
     * 删除标签。
     *
     * 边界/注意：
     *   与分类不同，标签**允许被引用时删除**（标签是轻量的、数量多，
     *   要求"先清掉所有引用"在实际使用中做不到）。
     *   关联行随外键级联删除。要"保留标签但不再让人选"，用 `is_private` 或排序，
     *   不要删。
     *
     * @param  Tag  $tag  目标标签
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function destroyTag(Tag $tag): JsonResponse
    {
        $this->taxonomy->deleteTag($tag);

        return ApiResponse::ok();
    }
}
