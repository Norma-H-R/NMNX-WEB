<?php

declare(strict_types=1);

/**
 * ReportSeeder —— 回测报告的种子数据（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：把官网 `/reports` 那 12 份报告**变成库里的真数据**
 *       （此前它们是前端 `seeded()` 现造出来的）。
 * 谁在调：`php artisan db:seed --class=ReportSeeder`。
 *
 * ## ⚠️ 与前端那份假数据的**关系**
 *
 *   前端的 `useReports.ts` 用固定种子造了 12 份，字段与这里一致 ——
 *   所以**灌完之后页面看起来几乎不变**（同样的 12 个名字、同样的形状）。
 *   这是**有意的**：换数据源不该顺手把内容也换掉，
 *   否则"接线"与"换内容"两件事混在一起，出了问题分不清是哪件。
 *
 *   数值**不完全相同**（前端用 JS 的 seeded PRNG，这里用 PHP 的另一套），
 *   但量级与分布保持一致（收益以正为主、掺几个负的、回撤在 8~34% 之间 —
 *   好把盈亏两种样式都试到）。
 *
 * ## 为什么用 seeder 而不是后台录入
 *
 *   后台的录入界面本轮没做（那是 admin 侧新开一个页面）。
 *   所以现在**只能靠 seed** —— 这一点写进文档，免得以为"后台漏了"。
 *
 * ## 是否进 DatabaseSeeder
 *
 *   ⚠️ **不进**。报告是"对外公示的经营数据"，
 *   真实环境不该被演示数据污染（与 DemoDataSeeder 同一个规矩）。
 *   但开发环境建议跑：`php artisan db:seed --class=ReportSeeder`。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     face/app/composables/useReports.ts
 */

namespace Database\Seeders;

use App\Modules\Content\Models\Report;
use Illuminate\Database\Seeder;

final class ReportSeeder extends Seeder
{
    /** 策略清单（与前端 `STRATEGIES` 一致） */
    private const STRATEGIES = ['点阵·趋势', '点阵·回归', '点阵·突破', '跟随·同步'];

    /** 品种清单（与前端 `SYMBOLS` 一致） */
    private const SYMBOLS = ['XAUUSD', 'EURUSD', 'GBPJPY', 'US30', 'BTCUSD'];

    /** 参数池（前端 `PARAM_POOL` 的前四项起） */
    private const PARAM_POOL = [
        ['k' => '开仓确认', 'v' => '1 帧'],
        ['k' => '单笔上限', 'v' => '2%'],
        ['k' => '日内回撤熔断', 'v' => '6%'],
        ['k' => '连续亏损熔断', 'v' => '4 笔'],
        ['k' => '滑点补偿', 'v' => '开'],
        ['k' => '点差上限', 'v' => '12 points'],
    ];

    /** 用到的产品（前端 `USE_POOL`） */
    private const USE_POOL = [
        ['product' => '主控 EA', 'version' => '7.1.2'],
        ['product' => '跟随端', 'version' => '7.1.0'],
        ['product' => '风控闸', 'version' => '4.0.3'],
        ['product' => '回测引擎', 'version' => '3.4.1'],
    ];

    /**
     * 执行灌数。
     *
     * 用法：
     *   php artisan db:seed --class=ReportSeeder
     *
     * 边界/注意：
     *   1. **幂等**：按 `slug`（表上唯一键）判断已存在就跳过 ——
     *      重复跑不会报唯一键冲突；
     *   2. 数值用 `mt_srand` 固定种子生成，**每次跑结果一样** ——
     *      演示数据每次不同会让人以为"有人在改数据"；
     *   3. 造 12 份（与前端一致）：4 策略 × 3 轮，品种按序轮转。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function run(): void
    {
        // 固定种子 → 每次生成同一批数字（见边界第 2 条）
        mt_srand(20261004);

        $created = 0;

        for ($i = 1; $i <= 12; $i++) {
            $slug = 'r-'.$i;

            if (Report::query()->where('slug', $slug)->exists()) {
                continue;
            }

            $strategy = self::STRATEGIES[($i - 1) % count(self::STRATEGIES)];
            $symbol = self::SYMBOLS[intdiv($i - 1, count(self::STRATEGIES)) % count(self::SYMBOLS)];
            $year = 2023 + ($i % 3);

            $report = new Report;
            $report->slug = $slug;
            $report->name = $strategy.' · '.$symbol;
            $report->strategy = $strategy;
            $report->symbol = $symbol;
            $report->window = sprintf('%d-0%d ~ %d-0%d', $year, 1 + ($i % 6), $year + 1, 1 + (($i + 3) % 6));

            // 收益以正为主、掺几个负的（好把盈亏两种样式都试到）
            $report->ret = round(mt_rand(-400, 1400) / 10, 1);
            $report->dd = round(mt_rand(80, 340) / 10, 1);
            $report->sharpe = round(mt_rand(60, 280) / 100, 2);
            $report->trades = mt_rand(120, 2520);

            $report->params = array_slice(self::PARAM_POOL, 0, mt_rand(4, 6));
            $report->uses = array_slice(self::USE_POOL, 0, mt_rand(2, 4));

            // 已发布（否则公开接口读不到，页面还是空的）
            $report->published_at = now()->subDays(12 - $i);

            $report->save();
            $created++;
        }

        $this->command?->info('回测报告：新增 '.$created.' 份（已存在的跳过）。');
    }
}
