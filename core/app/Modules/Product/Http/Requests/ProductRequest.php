<?php

declare(strict_types=1);

/**
 * ProductRequest —— 产品新建 / 编辑的入参校验（模块 14）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块，按 `docs/modules/14-product.md` 实现。
 * 用途：校验后台提交的产品字段，并提供 `toProductData()` 把"请求里真正出现的字段"
 *       取成一个数组交给 ProductService。
 * 谁在调：AdminProductController::store() / update()。
 *
 * 两个要点：
 *   1. **新建与编辑共用一份规则**（同一个控制器、同一套路由动词区分），
 *      靠 `$this->isMethod('POST')` 决定 `name` 是 `required` 还是 `sometimes`。
 *      分成两个 Request 类当然更"纯粹"，但两边的字段清单会立刻开始漂移 ——
 *      加一个字段忘了同步另一边，表现为"新建能填、编辑改不了"。
 *   2. **只取出现过的键**：编辑是部分更新，"只改版本号"的请求不能把简介清空。
 *
 * ⚠️ `slug` **不在规则里**：它由后端从名称生成，且是对外 URL 的一部分，不接受修改。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
 */

namespace App\Modules\Product\Http\Requests;

use App\Modules\Product\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ProductRequest extends FormRequest
{
    /** 一个产品最多允许的标签数 */
    private const MAX_TAGS = 10;

    /**
     * 是否允许本次请求。
     *
     * 边界/注意：
     *   恒为 true —— 管理员身份由路由上的 `auth:admin` 保证，
     *   "能不能维护产品"由 `permission:product.*` 中间件判定。
     *   这里再判一次等于把同一件事写三遍。
     *
     * @return bool 恒为 true
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * 校验规则。
     *
     * 用法：
     *   POST   /api/v1/admin/products   { "name":"…", "version":"1.0.0" }
     *   PUT    /api/v1/admin/products/3 { "version":"1.1.0" }        ← 只改版本号
     *
     * 边界/注意：
     *   1. `name` 在 POST 时必填、PUT 时可选 —— 这就是 $(this->isMethod) 的用处。
     *   2. `hue` 限定 0-360：它是色相角，写进 CSS 的 `hsl()` 里，
     *      超出范围的值会让整个页面的配色算错（而不是报错），很难排查。
     *   3. `sort` 用 `max:65535` 对齐数据库的 `unsignedSmallInteger` ——
     *      不设上限的话，超范围的值会变成数据库层的报错，而不是友好的 422。
     *
     * @return array<string, mixed>  校验规则
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function rules(): array
    {
        return [
            'name' => [$this->isMethod('POST') ? 'required' : 'sometimes', 'string', 'max:64'],
            'version' => ['sometimes', 'nullable', 'string', 'max:32'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'required', Rule::in([
                Product::STATUS_STABLE,
                Product::STATUS_BETA,
                Product::STATUS_PLANNED,
            ])],
            'tags' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_TAGS],
            'tags.*' => ['string', 'max:32'],
            'body_md' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'hue' => ['sometimes', 'integer', 'min:0', 'max:360'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }

    /**
     * 取本次请求真正提交的产品字段。
     *
     * 用法：
     *   $product = $productService->update($product, $request->toProductData());
     *
     * 边界/注意：
     *   只放**请求里出现过的键**（`$this->has()`）—— 见类注释第 2 条。
     *   `body_md` 用 `has()` 而不是 `filled()`：传空串是"我要清空正文"，
     *   与"我没改正文"是两件事，`filled('')` 会把前者当成后者而丢掉。
     *
     * @return array<string, mixed>  可交给 ProductService 的数据
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toProductData(): array
    {
        $data = [];

        foreach (['name', 'version', 'tagline', 'status', 'body_md'] as $field) {
            if ($this->has($field)) {
                $data[$field] = $this->input($field);
            }
        }

        if ($this->has('tags')) {
            $data['tags'] = array_values((array) $this->input('tags', []));
        }

        foreach (['hue', 'sort'] as $field) {
            if ($this->has($field)) {
                $data[$field] = (int) $this->input($field);
            }
        }

        return $data;
    }
}
