<?php

declare(strict_types=1);

/**
 * Html —— 全项目**唯一**的「富文本 HTML 消毒」入口
 *
 * 本文件属于 core（纯 API 后端）的 Support 模块。
 * 用途：把富文本编辑器（TipTap）提交的 HTML **洗一遍**再落库，
 *       官网直接 `v-html` 展示，不需要在前端再做一次过滤。
 * 谁在调：Content 的写接口（`AdminPostController`），后续 Blog / Forum 的写接口也应走这里。
 *
 * ⚠️ **为什么必须是服务端、且只有一个入口**：
 *   编辑器产出的 HTML 是**用户可控输入**。不洗就落库 = **存储型 XSS**：
 *   谁都能在文章里塞 `<img src=x onerror=fetch('/api/v1/admin/...')>`，
 *   而这类正文会以**管理员的身份**在后台渲染（安全审查 `docs/security.md` P0-2 正是这条）。
 *   前端过滤一律不算数 —— 攻击者直接打 API 就绕过去了。
 *
 * ⚠️ **这条路径取代了原来的 `Support\Markdown`**：
 *   正文格式由 Markdown 改成了 HTML（用户 2026-10-04 决定：
 *   "存最好调用的格式，也最好保存的格式"）。`Markdown` 仍然保留 ——
 *   博客/论坛/种子数据还在用，将来那两块迁完再一并收敛。
 *
 * 白名单策略（**不是黑名单**）：
 *   用 `allowSafeElements()` 拿到 W3C 参考里标记为安全的元素与属性集合，
 *   在此之上只**追加**编辑器真正需要的少数几个（表格合并、代码块语言标记）。
 *   黑名单（"过滤 script 就行"）必漏 —— `<svg onload>`、`<math href>` 这类绕过
 *   每隔几个月就出一个新的，白名单不会。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 * @see     docs/security.md P0-2（存储型 XSS）
 */

namespace App\Modules\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class Html
{
    /**
     * 单例的消毒器。
     *
     * 边界/注意：
     *   构建配置表（遍历 W3C 参考）有点开销，一次请求里可能洗多篇正文，
     *   所以缓存住。**不动它的状态** —— `HtmlSanitizer` 本身是无状态的。
     */
    private static ?HtmlSanitizer $sanitizer = null;

    /**
     * 正文 HTML 的长度上限（字节）。
     *
     * 与 `longText`（4GB）差得很远，但这里限的是**单次写入**：
     * 给到 2MB 已经远超任何正常文章的正文，再大基本就是攻击或误粘贴。
     * 超过上限时消毒器会**直接返回空串**（不是截断）—— 那是明确失败，不是悄悄改内容。
     */
    private const MAX_INPUT_LENGTH = 2_000_000;

    /**
     * 洗一遍 HTML（**已经做过安全过滤**，可直接给前端 `v-html`）。
     *
     * 用法：
     *   $safe = Html::sanitize($request->string('body_html')->toString());
     *   $excerpt = Html::toPlain($safe, 120);
     *
     * 边界/注意：
     *   1. `null` / 空白一律返回**空串**，不返回 null ——
     *      调用方拿到的永远是可直接落库的字符串，少一处判空。
     *   2. **不要**把消毒结果再喂回编辑器当"原始内容"：
     *      `class` 之类属性会被保留，但被剥掉的标签**回不来了**。
     *      编辑器要拿的应当是**库里的这份**（已经洗过），而不是再洗一次。
     *
     * @param  string|null  $html  编辑器提交的 HTML
     * @return string  可安全展示的 HTML（可能为空串）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public static function sanitize(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return self::sanitizer()->sanitize($html);
    }

    /**
     * 从 HTML 取一段**纯文本**（列表摘要 / meta description 用）。
     *
     * 边界/注意：
     *   1. **先消毒再 `strip_tags`**：直接用原始 HTML 取摘要，等于把攻击者的
     *      标签内容也当成"正文文字"带进摘要（还可能生成一段带标签的 meta）。
     *   2. 结果压成单行：摘要栏位是一行，换行会把列表排版撑坏。
     *
     * @param  string|null  $html  原始 HTML
     * @param  int  $limit  最多取多少字
     * @return string  单行纯文本（可能为空串）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public static function toPlain(?string $html, int $limit = 120): string
    {
        $plain = strip_tags(self::sanitize($html));
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? '';

        return mb_substr(trim($plain), 0, $limit);
    }

    /**
     * 是否"看起来是空的"（只有空标签、没有实际内容）。
     *
     * 用法：
     *   if (Html::isEmpty($bodyHtml)) { /* 正文等于没写 *\/ }
     *
     * 边界/注意：
     *   TipTap 在没输入任何东西时会吐出 `<p></p>` —— 它**不是空串**，
     *   但业务上就是空的。只判 `=== ''` 会让一批"空文章"混过去。
     *   这里用 `strip_tags` + 压空白后判空，顺带把 `&nbsp;` 也算成空。
     *
     * @param  string|null  $html  待判定的 HTML
     * @return bool  无实际内容返回 true
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public static function isEmpty(?string $html): bool
    {
        if ($html === null || $html === '') {
            return true;
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/[\s\x{00A0}]+/u', '', $text) ?? '') === '';
    }

    /**
     * 构建（并缓存）消毒器。
     *
     * 边界/注意：
     *   1. `allowSafeElements()` 是**白名单的底座**，不许删。
     *   2. `allowRelativeLinks()` / `allowRelativeMedias()`：官网图片走站内路径
     *      （`/uploads/xxx.png`），不给这两个开关相对路径会被整条丢掉。
     *      它们**不放行 `javascript:` / `data:`** —— 那几个协议本来就在 W3C 的不安全集合里。
     *   3. `allowAttribute(..., '*')`：`class` 要留着 —— 编辑器的高亮 / 对齐 /
     *      代码块语言都靠 class 表达，剥掉的话样式全丢。class 本身不可执行，风险可控。
     *   4. 表格的 `colspan/rowspan` 要显式补：W3C 的"安全属性"集合里没有它们，
     *      而编辑器合并单元格后会产出，剥掉表格就散架。
     *
     * @return HtmlSanitizer  可复用实例
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private static function sanitizer(): HtmlSanitizer
    {
        if (self::$sanitizer !== null) {
            return self::$sanitizer;
        }

        $config = (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            // 编辑器靠 class 表达高亮/对齐/代码语言，必须留
            ->allowAttribute('class', '*')
            // 表格合并单元格
            ->allowAttribute('colspan', ['td', 'th'])
            ->allowAttribute('rowspan', ['td', 'th'])
            // 代码块语言标记（`<pre><code class="language-php">` 里 class 已覆盖，
            // 这里补 setext 场景用的 data-* 语义标记）
            ->allowAttribute('data-language', ['code', 'pre'])
            ->withMaxInputLength(self::MAX_INPUT_LENGTH);

        return self::$sanitizer = new HtmlSanitizer($config);
    }
}
