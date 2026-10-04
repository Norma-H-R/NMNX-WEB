<?php

declare(strict_types=1);

/**
 * AdminProductController —— 后台产品管理（模块 14 R16）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块，按 `docs/modules/14-product.md` 实现。
 * 用途：产品的**完整 CRUD** —— 这是本模块与博客/论坛后台最大的不同：
 *       博客/论坛是 UGC，后台只做"审核 + 下架"；而产品是官方内容，
 *       本来就只有后台在维护，所以增删改都得有。
 * 谁在调：`routes/api.php` 里 `/api/v1/admin/products*`（`auth:admin` + `permission:product.*`）。
 *
 * ⚠️ 权限基线里 **只有超管（owner）有 `product.*`**（见 docs/permissions.md 第 308-313 行）——
 *    产品不开放给普通管理员维护。这是设计意图，不要因为"admin 看不到菜单"就放宽它。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
 */

namespace App\Modules\Product\Http\Controllers;

use App\Modules\Product\Http\Requests\ProductRequest;
use App\Modules\Product\Models\Product;
use App\Modules\Product\Services\ProductService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminProductController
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
     * 产品列表（分页）。
     *
     * 用法：
     *   GET /api/v1/admin/products?keyword=EA&status=stable&page=1
     *   200 → data: { "items": [ { "id":1, "name":"主控 EA", "status":"stable",
     *                             "status_label":"稳定版", … } ] }
     *         meta: { "page":1, "per_page":20, "total":40 }
     *
     * 边界/注意：
     *   出参**不带 `body_md` / `body_html`**（详细介绍全文）——
     *   一页 20 个带上去会很占带宽，而且列表上也用不到。
     *   要看正文走详情接口（`show`）。
     *
     * @param  Request  $request  请求（读 query 上的 keyword / status）
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $page = $this->products->adminList([
            'keyword' => $request->query('keyword'),
            'status' => $request->query('status'),
        ]);

        return ApiResponse::ok(
            [
                'items' => $page->getCollection()
                    ->map(fn (Product $product): array => $this->products->toPayload($product))
                    ->values()
                    ->all(),
            ],
            [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        );
    }

    /**
     * 单个产品（编辑回显 / 查看详情用）。
     *
     * 用法：
     *   GET /api/v1/admin/products/3
     *   200 → data: { "product": { …, "body_html":"…", "body_md":"## 介绍…" } }
     *
     * 边界/注意：
     *   **这里带 `body_md`**（Markdown 源）—— 编辑表单要拿它填回编辑器。
     *   只给 `body_html` 的话，用户一编辑就会把 Markdown 结构丢光
     *   （把渲染后的 HTML 当源用，再渲染一次就会出各种转义问题）。
     *
     * @param  Product  $product  路由模型绑定的目标产品
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function show(Product $product): JsonResponse
    {
        return ApiResponse::ok([
            'product' => $this->products->toPayload($product, withBody: true),
        ]);
    }

    /**
     * 新增产品。
     *
     * 用法：
     *   POST /api/v1/admin/products
     *   { "name":"主控 EA", "version":"1.0.0", "tagline":"…", "status":"stable",
     *     "tags":["EA"], "body_md":"## 介绍", "hue":200, "sort":0 }
     *   200 → data: { "product": { … } }
     *
     * 边界/注意：
     *   `slug` 由后端从名称生成（唯一），**不接受传入** ——
     *   让调用方决定对外 URL 等于把"重名"和"改链"两个问题都交给它。
     *
     * @param  ProductRequest  $request  已校验的入参
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function store(ProductRequest $request): JsonResponse
    {
        $product = $this->products->create($request->toProductData());

        return ApiResponse::ok(['product' => $this->products->toPayload($product, withBody: true)]);
    }

    /**
     * 修改产品。
     *
     * 用法：
     *   PUT /api/v1/admin/products/3   { "version":"1.1.0" }    ← 只改版本号
     *   200 → data: { "product": { … } }
     *
     * 边界/注意：
     *   只改请求里出现的字段（`toProductData()` 负责挑）。**`slug` 改了也不生效** ——
     *   它是对外 URL 的一部分，而官网详情页是要被抓取的。
     *
     * @param  ProductRequest  $request  已校验的入参
     * @param  Product  $product  目标产品
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function update(ProductRequest $request, Product $product): JsonResponse
    {
        $updated = $this->products->update($product, $request->toProductData());

        return ApiResponse::ok(['product' => $this->products->toPayload($updated, withBody: true)]);
    }

    /**
     * 删除产品。
     *
     * 用法：
     *   DELETE /api/v1/admin/products/3
     *   200 → data: {}
     *
     * 边界/注意：
     *   ⚠️ **物理删除，删完不可恢复**（产品表没有 `deleted_at`，规格就是这么定的）。
     *   前端必须二次确认 —— 这里不做软删兜底，是因为"半套回收站"（能删不能恢复）
     *   比没有回收站更让人误解。
     *
     * @param  Product  $product  目标产品
     * @return JsonResponse 统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function destroy(Product $product): JsonResponse
    {
        $this->products->delete($product);

        return ApiResponse::ok();
    }
}
