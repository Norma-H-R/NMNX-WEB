<?php

declare(strict_types=1);

/**
 * PublicProductController —— 官网产品展示的公开读（模块 14 R16）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块，按 `docs/modules/14-product.md` 实现。
 * 用途：官网 `/products` 列表与 `/products/{slug}` 详情的取数。
 * 谁在调：`routes/api.php` 里 `/api/v1/public/products*`。
 *
 * ⚠️ 这一组**必须无鉴权**：官网是 SSR + SEO 的，产品页更是要被搜索引擎收录的主页之一，
 *    加鉴权等于让爬虫拿不到 —— 页面上也就没有内容可索引。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
 */

namespace App\Modules\Product\Http\Controllers;

use App\Modules\Product\Models\Product;
use App\Modules\Product\Services\ProductService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;

final class PublicProductController
{
    /**
     * 构造：注入产品服务。
     *
     * @param  ProductService  $products  产品读写
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function __construct(
        private readonly ProductService $products,
    ) {}

    /**
     * 产品列表（公开，不分页）。
     *
     * 用法：
     *   GET /api/v1/public/products
     *   200 → data: { "items": [ { "slug":"master-ea", "name":"主控 EA",
     *                             "version":"1.2.0", "status":"stable", "hue":200, … } ] }
     *
     * 边界/注意：
     *   **不分页**是刻意的：官网的产品是"精选展示"，量级在几十个以内。
     *   分页会让"我们到底有哪些产品"这件事看不全，而那是产品页最重要的信息。
     *   出参也不带 `body_html`（只有详情带）。
     *
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(): JsonResponse
    {
        return ApiResponse::ok([
            'items' => $this->products
                ->publicList()
                ->map(fn (Product $product): array => $this->products->toPayload($product))
                ->values()
                ->all(),
        ]);
    }

    /**
     * 产品详情（公开）。
     *
     * 用法：
     *   GET /api/v1/public/products/master-ea
     *   200 → data: { "product": { …, "body_html":"<h2>介绍</h2>" } }
     *
     *   404 → SYS_NOT_FOUND
     *
     * 边界/注意：
     *   详情**带 `body_html`**（服务端渲染好的正文），列表不带。
     *   前端**不要**自己再渲染一遍 Markdown —— 两份渲染器必然有细节差异，
     *   同一个产品在两个页面会长得不一样。
     *
     * @param  string  $slug  产品对外标识
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function show(string $slug): JsonResponse
    {
        $product = $this->products->findPublicBySlug($slug);

        return ApiResponse::ok([
            'product' => $this->products->toPayload($product, withBody: true),
        ]);
    }
}
