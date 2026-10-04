<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 公告与动态的正文改走 HTML —— `body_md` 改成可空
 *
 * ## 背景（用户 2026-10-05 定调）
 *
 * 建这两张表时，正文写的是 `body_md`（Markdown）+ `body_html`（渲染缓存）。
 * 但**文章那边已经改成"只存 `body_html`（HTML）"**：
 * 内容由富文本编辑器（TipTap）直接产出 HTML，服务端过 `Support\Html` 消毒后落库
 * —— `Post` 模型里已经**没有 `body_md`** 了。
 *
 * 于是站内出现了两套正文规矩。用户明确要**统一走 HTML**，理由是：
 *   **公告里要能直接贴链接让读者点**（HTML 里写 `<a href="…">` 即可，
 *     Markdown 得让运营手写 `[文字](链接)` 语法）。
 *
 * ## 这个迁移做什么
 *
 * 把 `body_md` 改成**可空**（新写入不再用它），保留列不删：
 *   1. **不删列**是因为"删数据不可逆" —— 万一还有旧内容存着 Markdown，
 *      列在就还能捞回来；确认没用了再另起一个迁移删（那时是有意识的决定）。
 *   2. 改成可空是**必须**的：不改成可空，新写入（只给 HTML）会撞非空约束报错。
 *
 * ⚠️ 已有的 `body_html` 本来就是 nullable，不用动。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/02-content.md 的"定义更正"一节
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
     *   1. **要装 `doctrine/dbal` 才能改列**（Laravel 改列类型的老要求）。
     *      但这里用的 `->change()` 在新版 Laravel 里走的是原生方言，
     *      MySQL 与 SQLite 都支持 —— 若真报缺 dbal，改成"新增列 + 数据搬运"也可以，
     *      只是没必要，因为这两张表**还没有生产数据**。
     *   2. SQLite 下 `change()` 会重建表，**索引与注释会跟着保留**（Laravel 处理过），
     *      但测试套件用的是内存库，重建很快，不影响。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    确认旧内容都搬进 body_html 后，另起迁移删掉 body_md
     */
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table): void {
            $table->longText('body_md')->nullable()->comment('⚠️ 废弃：正文统一走 body_html（HTML）。留列不删是为了保住旧内容，新写入不再用它')->change();
        });

        Schema::table('moments', function (Blueprint $table): void {
            $table->text('body_md')->nullable()->comment('⚠️ 废弃：正文统一走 body_html（HTML）。留列不删是为了保住旧内容，新写入不再用它')->change();
        });
    }

    /**
     * 回滚迁移。
     *
     * 边界/注意：
     *   回滚会把 `body_md` 改回非空 —— 如果那时已经有"只有 HTML 没有 Markdown"的行，
     *   回滚**会失败**（这是对的：回滚不该悄悄把数据弄坏）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table): void {
            $table->longText('body_md')->nullable(false)->change();
        });

        Schema::table('moments', function (Blueprint $table): void {
            $table->text('body_md')->nullable(false)->change();
        });
    }
};
