<?php

declare(strict_types=1);

/**
 * Report —— 回测报告（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：把"某套策略在某个品种上跑了某段区间"的结果公布出来。
 * 谁在调：`PublicReportController`（读）。**后台写接口本轮没做** —— 见下。
 *
 * ## ⚠️ 归类说明：它为什么在 Content 模块
 *
 *   回测报告是**官方发布的公开内容**（与文章、公告同类）：
 *   后台产出、官网展示、访客可读。
 *   它**不是**产品的一部分（一份报告可能用到多个产品），
 *   也不是会员的 UGC。所以归 Content。
 *
 * ## 本轮只做"读"
 *
 *   后台的录入界面（把那 12 份报告的字段填进去）**没做** ——
 *   因为那是**另一个页面**（admin 侧要新开一个"回测报告"管理页），
 *   而本轮的任务是"把死数据变成真数据"：先让官网那一侧读到真东西。
 *   ⚠️ 所以现在**只能靠 seeder 灌**，后台改不了。这一点写在文档里，
 *      免得以为"后台漏了"。
 *
 * ## 三个数字用 decimal（前端契约里有小数，浮点会出错）
 *
 *   `ret`（收益）会被拿去做"涨绿跌红"的判断。用 float 存 `12.3`
 *   读出来可能是 `12.299999999999999`，而 **0 变成 -0.0000001 会让
 *   本该显示成灰色的判成下跌（红色）** —— 那种错很难查，因为数字"看起来是对的"。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     face/app/composables/useReports.ts
 */

namespace App\Modules\Content\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class Report extends Model
{
    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `published_at`** —— 它是"要不要对外展示"的开关，
     *    应当由发布流程显式设置（与文章、公告同一个规矩）。
     *    放进 fillable 会让"新建时顺手传个发布时间"绕过那道门。
     *
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'strategy',
        'symbol',
        'window',
        'ret',
        'dd',
        'sharpe',
        'trades',
        'params',
        'uses',
    ];

    /**
     * 取字段的类型转换表。
     *
     * 边界/注意：
     *   `ret` / `dd` / `sharpe` **不加 `float` cast** ——
     *   它们从 decimal 列出来是字符串（如 `"12.30"`），
     *   而 cast 成 float 会把 decimal 的精度又丢回浮点。
     *   出参里用 `(float)` 显式转（在 `toPayload()` 里），
     *   那样前端拿到的是数字、库里存的是精确值。
     *
     * @return array<string, string>  字段 => cast 规则
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'uses' => 'array',
            'published_at' => 'datetime',
            'trades' => 'integer',
        ];
    }

    /**
     * 只取**已发布**的（公开接口用）。
     *
     * @param  Builder<Report>  $query  查询
     * @return Builder<Report>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at');
    }

    /**
     * 出参整形（与前端 `Report` 契约逐字对齐）。
     *
     * 边界/注意：
     *   1. `ret` / `dd` / `sharpe` **显式转 float** ——
     *      decimal 列出来是字符串，不转的话前端拿到 `"12.30"`，
     *      而它会去做 `n > 0` 这类比较与 `+` 运算：
     *      字符串比较在 JS 里是**字典序**（`"9" > "10"` 为真！），
     *      那种 bug 极难发现，因为数字看起来都对；
     *   2. `params` / `uses` 保证是**数组**（列可空，空值时给空数组）——
     *      前端直接 `.map()` 它们，给 null 会崩；
     *   3. **不带 slug 之外的主键 id 语义**：前端契约里有 `id`，照给。
     *
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function toPayload(): array
    {
        return [
            'id' => (int) $this->getKey(),
            'slug' => (string) $this->slug,
            'name' => (string) $this->name,
            'strategy' => (string) $this->strategy,
            'symbol' => (string) $this->symbol,
            'window' => (string) $this->window,
            // ⚠️ 显式 float（见边界第 1 条）
            'ret' => (float) $this->ret,
            'dd' => (float) $this->dd,
            'sharpe' => (float) $this->sharpe,
            'trades' => (int) $this->trades,
            // ⚠️ 保证是数组（见边界第 2 条）
            'params' => $this->params ?? [],
            'uses' => $this->uses ?? [],
        ];
    }
}
