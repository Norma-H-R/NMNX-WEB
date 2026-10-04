<?php

declare(strict_types=1);

/**
 * ProductService —— 产品的业务规则层（模块 14）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块，按 `docs/modules/14-product.md` 实现。
 * 用途：产品的读（官网）与增删改（后台）全在这里。Controller 只做参数转发。
 * 谁在调：PublicProductController、AdminProductController。
 *
 * 与博客 / 论坛的 Service 最大的不同，来自产品本身的性质：
 *   1. **没有作者** → 不存在"仅作者可改"的判断，后台是完整 CRUD；
 *   2. **没有软删** → `delete()` 是**物理删除**。这是规格定的（产品是官方内容，
 *      不需要回收站语义）；但请注意：**删了就真没了**，后台的删除按钮要有二次确认；
 *   3. **`status` 是产品阶段**（stable / beta / planned），**不是发布状态**。
 *      所以这里没有"发布 / 下架"这种方法 —— 当前表结构下，
 *      要让一个产品从官网消失只能删掉它。见模块文档「待办」第 1 条。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
 */

namespace App\Modules\Product\Services;

use App\Modules\Product\Models\Product;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ProductService
{
    /** 后台列表每页条数 */
    private const PER_PAGE = 20;

    /** slug 冲突时最多尝试的序号 */
    private const SLUG_MAX_TRY = 50;

    /**
     * 官网的产品列表（公开）。
     *
     * 用法：
     *   $items = $productService->publicList();
     *
     * 边界/注意：
     *   1. **不分页**。官网的产品是"精选展示"，量级在几十个以内，
     *      分页反而会让"我们有哪些产品"这件事看不全。
     *   2. 排序按 `sort`，同序则按名称 —— `sort` 是运营手工排的，
     *      相同 `sort` 若不指定次级排序，不同数据库返回的顺序会不一样。
     *
     * @return Collection<int, Product>  产品集合
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function publicList(): Collection
    {
        return Product::query()
            ->orderBy('sort')
            ->orderBy('name')
            ->get();
    }

    /**
     * 按 slug 取产品详情（公开）。
     *
     * 用法：
     *   $product = $productService->findPublicBySlug('master-ea');
     *
     * 边界/注意：
     *   不存在就抛 `SYS_NOT_FOUND` —— 产品没有"草稿"概念（见类注释第 3 条），
     *   所以这里不需要像博客那样把"存在但不可见"也按 404 处理。
     *
     * @param  string  $slug  对外标识
     * @return Product 产品
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function findPublicBySlug(string $slug): Product
    {
        return Product::query()->where('slug', $slug)->first()
            ?? throw new ApiException(ErrorCode::SYS_NOT_FOUND);
    }

    /**
     * 后台列表（分页）。
     *
     * 用法：
     *   $page = $productService->adminList(['keyword' => 'EA']);
     *
     * 边界/注意：
     *   后台**分页**（和官网相反）：后台要看的是全量、要维护，也会随业务增长；
     *   而官网是展示精选。
     *
     * @param  array{keyword?: string|null, status?: string|null}  $filters  筛选条件
     * @return LengthAwarePaginator 分页结果
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function adminList(array $filters = []): LengthAwarePaginator
    {
        $query = Product::query();

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('name', 'like', "%{$keyword}%")
                    ->orWhere('slug', 'like', "%{$keyword}%")
                    ->orWhere('tagline', 'like', "%{$keyword}%");
            });
        }

        return $query->orderBy('sort')->orderByDesc('id')->paginate(self::PER_PAGE);
    }

    /**
     * 新增产品。
     *
     * 用法：
     *   $product = $productService->create([
     *       'name' => '主控 EA', 'version' => '1.2.0', 'tagline' => '…',
     *       'status' => 'stable', 'tags' => ['EA'], 'body_md' => '## 介绍…',
     *   ]);
     *
     * 边界/注意：
     *   1. `slug` **不接受传入**，由名称生成且全局唯一（与博客同一套做法）。
     *   2. `status` 只允许 `stable` / `beta` / `planned`（产品阶段），
     *      校验在 FormRequest 里做。
     *   3. `hue` 不传时给 200（迁移里的默认值）——
     *      但**显式写出来**，不要依赖数据库默认值：那样模型对象上就没有该属性，
     *      紧接着的 `toPayload()` 会取到 null。
     *
     * @param  array<string, mixed>  $data  已校验的入参
     * @return Product 新建的产品
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function create(array $data): Product
    {
        $product = new Product;
        $product->slug = $this->uniqueSlug((string) $data['name']);
        $product->name = $data['name'];
        $product->version = $data['version'] ?? '';
        $product->tagline = $data['tagline'] ?? '';
        $product->status = $data['status'] ?? Product::STATUS_STABLE;
        $product->tags = $data['tags'] ?? null;
        $product->body_md = $data['body_md'] ?? '';
        $product->body_html = $this->renderHtml((string) ($data['body_md'] ?? ''));
        $product->hue = (int) ($data['hue'] ?? 200);
        $product->sort = (int) ($data['sort'] ?? 0);
        $product->save();

        return $product;
    }

    /**
     * 修改产品。
     *
     * 用法：
     *   $product = $productService->update($product, ['version' => '1.3.0']);
     *
     * 边界/注意：
     *   1. **`slug` 不改**：它是对外 URL 的一部分（`/products/{slug}`），
     *      改了旧链接就断，而那是要被抓取的。
     *   2. 传了 `body_md` 就必须重算 `body_html`，两者不能各改各的
     *      （与博客同一条规则）。
     *   3. 只处理**请求里出现的键**（`array_key_exists`），
     *      这样"只改版本号"的请求不会把简介清空。
     *
     * @param  Product  $product  目标产品
     * @param  array<string, mixed>  $data  已校验的入参
     * @return Product 更新后的产品
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function update(Product $product, array $data): Product
    {
        foreach (['name', 'version', 'tagline', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $product->{$field} = $data[$field];
            }
        }

        if (array_key_exists('tags', $data)) {
            $product->tags = $data['tags'];
        }

        if (array_key_exists('body_md', $data)) {
            $product->body_md = $data['body_md'];
            $product->body_html = $this->renderHtml((string) $data['body_md']);
        }

        if (array_key_exists('hue', $data)) {
            $product->hue = (int) $data['hue'];
        }

        if (array_key_exists('sort', $data)) {
            $product->sort = (int) $data['sort'];
        }

        $product->save();

        return $product;
    }

    /**
     * 删除产品（**物理删除**）。
     *
     * 用法：
     *   $productService->delete($product);
     *
     * 边界/注意：
     *   产品表**没有 `deleted_at`** —— 这是规格定的（决策 2：官方内容不需要回收站）。
     *   所以这里是真删，**删完不可恢复**。后台的删除按钮必须二次确认。
     *   将来若接缓存，记得在删之前按 slug 失效官网详情页的静态产物。
     *
     * @param  Product  $product  目标产品
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    接入官网静态缓存后，在删除前按 slug 失效
     */
    public function delete(Product $product): void
    {
        $product->delete();
    }

    /**
     * 单个产品的出参形状（官网与后台**共用**）。
     *
     * 用法：
     *   $payload = $productService->toPayload($product);              // 列表
     *   $payload = $productService->toPayload($product, withBody: true); // 详情
     *
     * 边界/注意：
     *   1. **列表不带 `body_html`**（详细介绍全文），只有详情带 —— 同博客的理由。
     *   2. `status_label` 一并给中文：库里存 `stable`，而中文文案**本该由前端映射**。
     *      这里额外给一份是为了让后台列表少写一坨 switch；前端仍可自行覆盖。
     *      如果哪天觉得这是重复，删掉它的影响面只有后台列表一处。
     *   3. 形状只在这一处定义：官网、后台列表、后台编辑回显全走它。
     *
     * @param  Product  $product  产品
     * @param  bool  $withBody  是否带 `body_html`（详情才需要）
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toPayload(Product $product, bool $withBody = false): array
    {
        $payload = [
            'id' => (int) $product->getKey(),
            'slug' => (string) $product->slug,
            'name' => (string) $product->name,
            'version' => (string) $product->version,
            'tagline' => (string) $product->tagline,
            'status' => (string) $product->status,
            'status_label' => $this->statusLabel((string) $product->status),
            'tags' => $product->tags ?? [],
            'hue' => (int) $product->hue,
            'sort' => (int) $product->sort,
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];

        if ($withBody) {
            $payload['body_html'] = (string) $product->body_html;
            // 编辑回显要用 Markdown 源，不能用渲染后的 HTML
            $payload['body_md'] = (string) $product->body_md;
        }

        return $payload;
    }

    // ------------------------------------------------------------------
    // 内部辅助
    // ------------------------------------------------------------------

    /**
     * 产品阶段 → 中文。
     *
     * 边界/注意：
     *   未知值原样返回（不抛异常）—— 出参构造过程中不应该再抛错，
     *   而且将来后端加了新阶段、前端还没更新时，至少不会整页报错。
     *
     * @param  string  $status  产品阶段
     * @return string 中文
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function statusLabel(string $status): string
    {
        return match ($status) {
            Product::STATUS_STABLE => '稳定版',
            Product::STATUS_BETA => '测试版',
            Product::STATUS_PLANNED => '规划中',
            default => $status,
        };
    }

    /**
     * 把 Markdown 源渲染成 HTML。
     *
     * 边界/注意：
     *   参数与博客一致（`html_input = strip` + `allow_unsafe_links = false`）：
     *   产品内容虽然只有超管能编辑，但"信任编辑者"不是一个好理由 ——
     *   真要出问题，受害的是所有访问官网的人。
     *
     * @param  string  $markdown  Markdown 源
     * @return string 渲染好的 HTML
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function renderHtml(string $markdown): string
    {
        return (string) Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    /**
     * 生成全局唯一的 slug。
     *
     * 用法：
     *   $slug = $this->uniqueSlug('主控 EA');   // 中文名退回 product-{时间戳} 兜底
     *
     * 边界/注意：
     *   `Str::slug()` 处理纯中文名称时常常得到空串，所以**必须有兜底**，
     *   否则会生成一堆空 slug 互相冲突（第一次能存，第二次就撞唯一索引）。
     *   产品**没有软删**，所以不需要 `withTrashed()`。
     *
     * @param  string  $name  产品名
     * @return string 唯一 slug
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name, '-', 'zh');

        if ($base === '') {
            $base = 'product-'.now()->format('YmdHis');
        }

        $base = Str::limit($base, 48, '');

        for ($i = 1; $i <= self::SLUG_MAX_TRY; $i++) {
            $candidate = $i === 1 ? $base : $base.'-'.$i;

            if (! Product::query()->where('slug', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $base.'-'.Str::lower(Str::random(6));
    }
}
