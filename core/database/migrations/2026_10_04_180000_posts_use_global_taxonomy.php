<?php

declare(strict_types=1);

use App\Modules\Content\Models\Post;
use App\Modules\Support\Models\Category;
use App\Modules\Support\Models\Tag;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 把「官方文章」接进全局分类与标签，正文改存 HTML
 *
 * ⚠️ **这是一次明确的需求变更 + 一次不兼容变更，如实记下**：
 *
 *   1. **`posts.category`（字符串）废弃** —— 用户 2026-10-04 定调：
 *      "全局分类接管，废弃 category 字符串"。原先那个自由字符串（`general`/`notice`…）
 *      区分"文章 / 公告"用途，现在统一由 `categories` 表承载。
 *      ⚠️ 这也意味着 `?category=notice` 的**含义变了**：从"用途短键"变成"分类 slug"。
 *      好在新旧取值**基本重合**（公告在两套里都叫 `notice`），迁移时按 slug 合并不冲突。
 *
 *   2. **`posts.tags`（JSON）废弃** —— 迁进 `tags` + `taggables` 多态关联。
 *      理由见 `2026_10_04_160000_create_taxonomy_tables` 的文件头：
 *      JSON 回答不了"这个标签下有哪些内容"，也没有唯一约束。
 *
 *   3. **`posts.body_md` 废弃** —— 正文改存 HTML（用户："存最好调用的格式，
 *      也最好保存的格式"）。`body_html` 从"渲染缓存"升格为**唯一真实来源**，
 *      由编辑器（TipTap）直接产出，服务端用 `Support\Html` 消毒后落库。
 *
 * 为什么把三件事放进**同一个迁移**：
 *   它们共同定义"一条文章记录长什么样"。拆成三个迁移，中间那一小段时间里
 *   `Post` 模型的字段口径是自相矛盾的（模型已经不认 `category`，列还在），
 *   任何一个并发请求都会踩上。一次改完，模型与表始终一致。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

return new class extends Migration
{
    /**
     * 分类 slug → 显示名。
     *
     * 边界/注意：
     *   迁移里要把旧的 `posts.category` 短键翻成分类行。已经存在同名分类
     *   （`TaxonomySeeder` 灌的那 6 个）会被复用，**不覆盖它的名字与颜色** ——
     *   字典是运营在后台调过的，迁移不该把它们改回去。
     *
     * @var array<string, string>
     */
    private const CATEGORY_NAMES = [
        'general' => '说明',
        'guide' => '使用指南',
        'notice' => '公告',
        'release' => '版本发布',
        'strategy' => '策略与参数',
        'faq' => '常见问题',
    ];

    /**
     * 执行迁移。
     *
     * 用法：
     *   php artisan migrate
     *
     * 边界/注意：
     *   1. **先搬数据再删列**，顺序不能反 —— 反了就永久丢失，且回滚不回来。
     *   2. 整个迁移**不包在事务里**：DDL（`dropColumn`）在 MySQL 下是隐式提交的，
     *       包了也白包，反而让人误以为能整体回滚。
     *   3. 每一步都**幂等**（`firstOrCreate` / `insertOrIgnore`）——
     *       迁移中断后重跑不会产生重复关联。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function up(): void
    {
        $this->migrateBody();
        $this->migrateCategories();
        $this->migrateTags();

        /*
         * ⚠️ **必须先删索引再删列**，否则 SQLite 直接报错：
         *   `error in index posts_category_index after drop column: no such column: "category"`
         *   —— SQLite 删列是"重建整张表"，重建时会照着旧索引定义再建一次，
         *   而那一列已经不在了。
         *   MySQL 会随列自动删索引，所以这条在 MySQL 上是多余的，但**不会有害**；
         *   而测试跑的是 SQLite（`RefreshDatabase` + `:memory:`），没这条整个套件全红。
         */
        if (Schema::hasIndex('posts', 'posts_category_index')) {
            Schema::table('posts', function (Blueprint $table): void {
                $table->dropIndex('posts_category_index');
            });
        }

        Schema::table('posts', function (Blueprint $table): void {
            $table->dropColumn(['category', 'tags', 'body_md']);
        });
    }

    /**
     * 正文：`body_md` → `body_html`。
     *
     * 边界/注意：
     *   `body_html` 已经渲染过的行**原样保留**（那是当时按真实路径渲染的），
     *   只有空的行才现渲染一次。**不要**无脑全量重渲染 —— 那会覆盖掉
     *   将来"富文本编辑器产出、消毒后落库"的 HTML（Markdown 渲染器不认识它）。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function migrateBody(): void
    {
        DB::table('posts')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                if (trim((string) $row->body_html) !== '') {
                    continue;
                }

                DB::table('posts')->where('id', $row->id)->update([
                    'body_html' => Str::markdown((string) $row->body_md, [
                        'html_input' => 'strip',
                        'allow_unsafe_links' => false,
                    ]),
                ]);
            }
        });
    }

    /**
     * 分类：`posts.category` → `categories` + `categorizables`。
     *
     * 边界/注意：
     *   1. 空的 / 默认的 `general` 也照建 —— "说明"是一个真实分类，
     *      不是"没有分类"。
     *   2. 关联行用 `insertOrIgnore`：`categorizables` 上有
     *      `(category_id, type, id)` 唯一键，重跑时靠它挡重复。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function migrateCategories(): void
    {
        $pairs = DB::table('posts')
            ->select('id', 'category')
            ->whereNotNull('category')
            ->get();

        foreach ($pairs as $pair) {
            $slug = trim((string) $pair->category);

            if ($slug === '') {
                continue;
            }

            $category = Category::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name' => self::CATEGORY_NAMES[$slug] ?? $slug,
                    'description' => '',
                    'hue' => 200,
                    'is_private' => false,
                    'sort' => 0,
                ],
            );

            DB::table('categorizables')->insertOrIgnore([
                'category_id' => $category->getKey(),
                'categorizable_type' => Post::class,
                'categorizable_id' => (int) $pair->id,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * 标签：`posts.tags`（JSON 数组）→ `tags` + `taggables`。
     *
     * 边界/注意：
     *   1. 按**名字**找已有标签（种子字典里的标签有英文 slug、中文名），
     *      找到就复用 —— 按 slug 找的话 `性能` 会被 `Str::slug` 变成空串，
     *      又会新建一个重名标签。
     *   2. `use_count` 最后**整体重算**，不在循环里 ±1：
     *      迁移是一次性批处理，整体重算既简单又不会漏。
     *      重算语句用相关子查询，MySQL 与 SQLite 都支持。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function migrateTags(): void
    {
        $rows = DB::table('posts')->select('id', 'tags')->whereNotNull('tags')->get();

        foreach ($rows as $row) {
            $names = json_decode((string) $row->tags, true);

            if (! is_array($names)) {
                continue;
            }

            foreach ($names as $name) {
                $name = trim((string) $name);

                if ($name === '') {
                    continue;
                }

                $tag = Tag::query()->firstOrCreate(
                    ['name' => $name],
                    [
                        // 中文名生成不出可读 slug，兜底用短哈希（唯一键不允许空串）
                        'slug' => 'tag-'.substr(md5($name), 0, 8),
                        'is_private' => false,
                        'sort' => 0,
                    ],
                );

                DB::table('taggables')->insertOrIgnore([
                    'tag_id' => $tag->getKey(),
                    'taggable_type' => Post::class,
                    'taggable_id' => (int) $row->id,
                    'created_at' => now(),
                ]);
            }
        }

        // 整体重算用量：`use_count` 是冗余计数，迁移结束时必须与关联行对上
        DB::statement('UPDATE tags SET use_count = (SELECT COUNT(*) FROM taggables WHERE taggables.tag_id = tags.id)');
    }

    /**
     * 回滚。
     *
     * 用法：
     *   php artisan migrate:rollback --step=1
     *
     * 边界/注意：
     *   1. 三列是**重建**而不是"恢复数据"：`body_md` 拿不回来（HTML 反推 Markdown
     *      是有损的），`category` / `tags` 只能从当前分类/标签**反填一份近似值**。
     *      这是刻意的 —— 回滚是"退回旧结构"，不是"时光倒流"。
     *   2. 回填 `tags` 时用 `json_encode`，MySQL / SQLite 的 json 列都吃字符串。
     *   3. **不动 `categories` / `tags` / 关联表**：那些表是全局的，
     *      博客与论坛也在用，回滚文章模块不该连带把它们清掉。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->string('category', 32)->default('general')->after('body_html')
                ->comment('分类短键（已废弃，由全局分类接管）');
            $table->json('tags')->nullable()->after('category')
                ->comment('标签数组（已废弃，由全局标签接管）');
            // 正文源：把 HTML 原样放回去，至少保证列非空可写
            $table->longText('body_md')->nullable()->after('body_html')
                ->comment('正文 Markdown 源（已废弃，正文改存 body_html）');

            /*
             * ⚠️ 索引要一起恢复 —— 它是 `create_posts_table` 里建的，
             *    `up()` 里为了能删列把它删掉了。不回填的话，
             *    "回滚再迁移一次"就会在 dropIndex 那步失败（索引不存在）。
             *    另外 `category` 仍然要能被筛（回滚后走的还是老逻辑）。
             */
            $table->index('category', 'posts_category_index');
        });

        DB::statement('UPDATE posts SET body_md = body_html');

        // 分类回填：取每条内容挂的第一个分类的 slug
        DB::table('posts')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $slug = DB::table('categorizables')
                    ->join('categories', 'categories.id', '=', 'categorizables.category_id')
                    ->where('categorizables.categorizable_type', Post::class)
                    ->where('categorizables.categorizable_id', (int) $row->id)
                    ->orderBy('categories.sort')
                    ->value('categories.slug');

                if ($slug !== null) {
                    DB::table('posts')->where('id', $row->id)->update(['category' => $slug]);
                }
            }
        });

        // 标签回填：取每条内容挂上的所有标签名
        DB::table('posts')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $names = DB::table('taggables')
                    ->join('tags', 'tags.id', '=', 'taggables.tag_id')
                    ->where('taggables.taggable_type', Post::class)
                    ->where('taggables.taggable_id', (int) $row->id)
                    ->pluck('tags.name')
                    ->all();

                if ($names !== []) {
                    DB::table('posts')->where('id', $row->id)->update([
                        'tags' => json_encode($names, JSON_UNESCAPED_UNICODE),
                    ]);
                }
            }
        });
    }
};
