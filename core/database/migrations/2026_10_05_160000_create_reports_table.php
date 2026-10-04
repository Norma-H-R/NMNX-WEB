<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 建 `reports` 表 —— 回测报告
 *
 * ## 为什么单独一张表，而不是"挂到产品上"
 *
 *   一份回测报告是「**某套策略 × 某个品种 × 某段区间**」的结果，
 *   它可能用到**多个产品**（主控 EA + 跟随端 + 风控闸，见前端契约里的 `uses`）。
 *   挂在某一个产品下面会立刻不知道该挂谁 —— 而报告本身是独立的东西：
 *   用户看的是"这套打法在黄金上跑了两年效果如何"，不是"这个产品的报告"。
 *
 * ## ⚠️ 三处刻意的类型选择
 *
 *   1. **收益率与回撤用 `decimal` 而不是 `float`**：
 *      浮点数存 `12.3` 再读出来可能是 `12.299999999999999`，
 *      而这两个数字会被拿去做"涨绿跌红"的判断与求和 ——
 *      那种误差会让 `0.0` 变成 `-0.0000001`，于是**本该是灰的显示成红的**。
 *   2. **`slug` 唯一**：它是对外地址（`/reports/{slug}`），
 *      重了会让其中一份永远访问不到。前端现在是 `r-1`…`r-12`，
 *      将来人工命名也要保持唯一。
 *   3. **`params` / `uses` 存 JSON 而不是拆两张子表**：
 *      它们的形状是"一串键值对"，**不需要被单独查询**（不会有人问
 *      "所有用了滑点补偿的报告有哪些"）。拆表的代价是每次读报告都要两次 JOIN，
 *      收益是"结构更正规"—— 那个收益在这里用不上。
 *      ⚠️ 但如果将来真要按参数筛，就必须拆表（JSON 列筛不了）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     face/app/composables/useReports.ts
 */

return new class extends Migration
{
    /**
     * 执行迁移。
     *
     * 用法：
     *   php artisan migrate
     *
     * 边界/注意：
     *   1. `strategy` / `symbol` 存**明文短串**（`点阵·趋势` / `XAUUSD`）而不是字典 id：
     *      它们是展示与筛选用的标签，改一次要动的地方不多，
     *      而建字典表要多两张表与一套同步逻辑 —— 收益不抵。
     *      代价是拼写不一致（"XAUUSD" 与 "xauusd"）要靠录入规范，
     *      这一条写在这里提醒后人；
     *   2. `published_at` 可空：报告可以**先建后发**（草稿态），
     *      公开接口只出有发布时间的；
     *   3. **不做软删**：报告是"对外公示"的东西，删了就删了 ——
     *      留着一个软删的残骸反而让人以为"这个链接还在，只是打不开"。
     *      真需要留档时用"下架"（不填 published_at）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table): void {
            $table->id()->comment('自增主键');
            $table->string('slug', 64)->unique()->comment('对外地址用的标识（/reports/{slug}）。**唯一** —— 重了会有一份永远访问不到');
            $table->string('name', 128)->comment('展示名，如「点阵·趋势 · XAUUSD」');
            $table->string('strategy', 64)->comment('策略名（明文短串，不是字典 id —— 见文件头边界第 1 条）');
            $table->string('symbol', 32)->comment('交易品种，如 XAUUSD / EURUSD');
            $table->string('window', 64)->default('')->comment('回测区间，形如 2024-01 ~ 2025-06（**存展示串**：区间起止按月表达，不是精确到日的日期范围）');

            /*
             * ⚠️ 收益与回撤用 decimal：float 的误差会让 0 变成 -0.0000001，
             *    于是"本该显示成灰的"被判成下跌显示成红色。
             *    (10,2) 对应前端契约里的"保留一位小数"还留了余量。
             */
            $table->decimal('ret', 10, 2)->default(0)->comment('累计收益率 %（有正有负）。⚠️ 用 decimal 不用 float —— 浮点误差会让 0 变成负数从而显示成红色');
            $table->decimal('dd', 10, 2)->default(0)->comment('最大回撤 %（正数表示幅度）');
            $table->decimal('sharpe', 8, 2)->default(0)->comment('夏普比率');
            $table->unsignedInteger('trades')->default(0)->comment('交易笔数');

            // 形状是"一串键值对"，不需要被单独查询 → 存 JSON（见文件头第 3 条）
            $table->json('params')->nullable()->comment('关键参数 [{k, v}]。**不拆子表**：不需要按参数筛');
            $table->json('uses')->nullable()->comment('用到的产品与版本 [{product, version}]。一份报告可能用到多个产品，所以不挂在产品下');

            $table->timestamp('published_at')->nullable()->comment('发布时间。**为空 = 未发布**（公开接口只出有值的）');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('最后更新时间');

            // 列表页的两种筛法（前端有策略与品种两个下拉）
            $table->index(['strategy', 'published_at'], 'reports_strategy_index');
            $table->index(['symbol', 'published_at'], 'reports_symbol_index');
        });
    }

    /**
     * 回滚迁移。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
