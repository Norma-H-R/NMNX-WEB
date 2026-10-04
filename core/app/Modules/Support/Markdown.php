<?php

declare(strict_types=1);

/**
 * Markdown —— 全项目**唯一**的 Markdown → HTML 渲染入口
 *
 * 本文件属于 core（纯 API 后端）的 Support 模块。
 * 用途：把用户/后台写的 Markdown 源渲染成可安全展示的 HTML，存进 `*_html` 缓存列
 *       （`blogs.body_html` / `posts.body_html` / 将来的 `forum_posts.body_html`）。
 * 谁在调：BlogService、Content 的写接口、Forum（落地时）。
 *
 * **为什么要抽成一个公共入口**（而不是各模块各写一份）：
 *   渲染时的那两个安全选项**少写一个就是 XSS 漏洞**，而"每处都记得写对"迟早会漏。
 *   安全审查（`docs/security.md` P1-3）明确指出过：
 *   **Forum 的 `body_html` 在 `$fillable` 里但没有渲染调用**，
 *   将来谁把请求里的 `body_html` 直接落库，就绕过了过滤。
 *   收敛到一个入口后，那个隐患从"靠自觉"变成"没别的路可走"。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/security.md P1-3
 */

namespace App\Modules\Support;

use Illuminate\Support\Str;

final class Markdown
{
    /**
     * 渲染 Markdown 为 HTML（**已经做过安全过滤**，可直接给前端 `v-html`）。
     *
     * 用法：
     *   Markdown::toHtml($request->string('body_md')->toString());
     *   Markdown::toPlain($markdown, 120);   // 取纯文本摘要
     *
     * 边界/注意：
     *   1. `html_input => 'strip'` —— **剥掉原始 HTML 标签**。
     *      不设它（或用 `allow`）等于让作者直接往页面里写任意 HTML。
     *   2. `allow_unsafe_links => false` —— 挡 `javascript:` / `data:` 协议。
     *      否则 `[点我](javascript:alert(1))` 就是一个可点的 XSS。
     *   3. **这两个选项不许改**。要放开先读 `docs/security.md`。
     *
     * @param  string  $markdown  Markdown 源
     * @return string  可安全展示的 HTML
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public static function toHtml(string $markdown): string
    {
        return (string) Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    /**
     * 从 Markdown 取一段**纯文本**（列表摘要 / meta description 用）。
     *
     * 用法：
     *   Markdown::toPlain($bodyMd, 120);   // 前 120 字，无标签无换行
     *
     * 边界/注意：
     *   先渲染再 `strip_tags`，最后压掉多余空白 ——
     *   直接对 Markdown 源 `strip_tags` 会把 `**加粗**` 这类标记原样留在摘要里。
     *
     * @param  string  $markdown  Markdown 源
     * @param  int  $limit  最多取多少字
     * @return string  单行纯文本
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public static function toPlain(string $markdown, int $limit = 120): string
    {
        $plain = strip_tags(self::toHtml($markdown));
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? '';

        return mb_substr(trim($plain), 0, $limit);
    }
}
