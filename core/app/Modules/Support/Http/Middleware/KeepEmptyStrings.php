<?php

declare(strict_types=1);

/**
 * KeepEmptyStrings —— 保留指定的空串字段，不转成 null（模块 0 Support）
 *
 * 本文件属于 core（纯 API 后端）的 Support 模块。
 * 用途：替换框架默认的 `ConvertEmptyStringsToNull`，让**少数几个字段**
 *       的空串保持原样。
 * 谁在调：`bootstrap/app.php` 里用 `$middleware->replace(...)` 换掉默认那个。
 *
 * ## 为什么需要它（一个真实的坑）
 *
 *   框架默认把请求里**所有**空串转成 `null`。对大多数字段这没问题
 *   （"没填"就是 null），但**对"清空某个字段"这个语义是破坏性的**：
 *
 *     运营在编辑页上**清空密钥输入框并保存**，意图是"删掉这个凭据"。
 *     请求体确实是 `{"app_secret": ""}` —— 但到校验层之前被转成了 `null`，
 *     于是校验规则 `string` 拒绝它，返回
 *     **422「app_secret 必须是字符串」** —— 而运营明明什么都没填错。
 *     结果：**"清空凭据"这个操作永远做不成**，只能绕道删号重建。
 *
 *   更麻烦的是它还会破坏"三态区分"：编辑一个带密钥的表单时，
 *   业务需要分清 **不传（保持原值）/ 传空串（清空）/ 传新值（替换）**。
 *   空串被转成 null 之后，前两者就**变得一模一样**了。
 *
 * ## 为什么是子类而不是配置
 *
 *   ⚠️ 框架那个中间件**没有** `except()` 方法（`TrimStrings` 有，它没有）。
 *   它只提供：
 *     · `skipWhen(Closure)` —— **整个中间件跳过**（粒度太粗，那会让
 *       所有字段都保留空串，等于把框架的保护全关了）；
 *     · 受保护的 `transform($key, $value)` —— **这才是该覆盖的点**。
 *   所以这里继承它、只改 `transform`：**默认行为完全不变**，
 *   只对白名单里的字段放行空串。
 *
 * ## ⚠️ 白名单要窄
 *
 *   只放"**空串有明确业务含义**"的字段（"清空这个值"）。
 *   放得太宽会有一个隐蔽后果：一堆本来该是 null 的字段变成空串，
 *   于是 `whereNull()` 查不到它们（`''` 与 `NULL` 在 SQL 里不是一回事）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     bootstrap/app.php 里替换中间件那一处
 */

namespace App\Modules\Support\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;

final class KeepEmptyStrings extends ConvertEmptyStringsToNull
{
    /**
     * 这些字段的空串**保持空串**（不转 null）。
     *
     * 目前只有两个：自媒体账号的两个平台凭据。
     * 它们的空串含义是"清空这个凭据"，与"没传"必须能区分开。
     *
     * @var list<string>
     */
    private const KEEP_EMPTY = [
        'app_secret',
        'encoding_aes_key',
    ];

    /**
     * 转换一个字段的值。
     *
     * 用法：
     *   // 由框架在遍历请求输入时调用，业务代码不直接调
     *
     * 边界/注意：
     *   **父类的行为必须原样保留** —— 白名单之外的字段仍然
     *   `'' → null`（见类注释：默认行为不变）。
     *
     * @param  string  $key  字段名
     * @param  mixed  $value  字段值
     * @return mixed  转换后的值
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    protected function transform($key, $value)
    {
        if (in_array($key, self::KEEP_EMPTY, true)) {
            return $value;
        }

        return parent::transform($key, $value);
    }
}
