<?php

declare(strict_types=1);

/**
 * PostSeeder —— 官方文章（模块 02 Content）的演示数据
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：给官网 `/articles` 与后台「文章」页灌一批**像样的官方文章**，
 *       让"后端编辑 → 前端能看到"这条链**一接上就有内容可看**（不用等真写文章）。
 * 谁在调：`php artisan db:seed --class=PostSeeder`（开发 / 演示）。
 *
 * 为什么单独一个 Seeder 而不是塞进 `DemoDataSeeder`：
 *   `DemoDataSeeder` 是"大批量压测数据"（45 帖 / 40 产品 / 68 博客），面向**列表撑不撑得住**；
 *   官方文章是**精挑的少量内容**（官网门面），两者目的不同，混在一起会让"要清掉哪类"说不清。
 *
 * 全部**写死不用随机数**（与其它 Seeder 同一原则）：演示可复现，重复跑结果一致（按 slug 幂等）。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace Database\Seeders;

use App\Modules\Content\Models\Post;
use App\Modules\Support\Html;
use App\Modules\Support\Markdown;
use App\Modules\Support\Models\Category;
use App\Modules\Support\Models\Tag;
use App\Modules\Support\Services\TaxonomyService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

final class PostSeeder extends Seeder
{
    /**
     * 演示文章（slug => [标题, 分类, 标签, 状态, 是否置顶, 摘要]）。
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>, 3: string, 4: bool, 5: string}>
     */
    private const POSTS = [
        'about-nanmen-nianxing' => [
            '关于南门拈星：我们在做什么',
            'general',
            ['介绍', '平台'],
            Post::STATUS_PUBLISHED,
            true,
            '一个把交易工具、内容社区与授权体系放在一起的地方。',
        ],
        'ea-quick-start' => [
            '主控 EA 快速上手：十五分钟跑起来',
            'guide',
            ['指南', 'EA'],
            Post::STATUS_PUBLISHED,
            true,
            '从安装到第一笔委托，按顺序走一遍。',
        ],
        'follower-setup' => [
            '跟随端配置指南：延迟、风控与断线处理',
            'guide',
            ['指南', '跟随端'],
            Post::STATUS_PUBLISHED,
            false,
            '三个参数决定跟单质量，以及断线后会发生什么。',
        ],
        'backtest-honest-numbers' => [
            '回测结果与实盘差多少：把偏差摊开算',
            'general',
            ['回测', '复盘'],
            Post::STATUS_PUBLISHED,
            false,
            '滑点、点差、成交延迟，三块偏差各占多少。',
        ],
        'risk-gate-explained' => [
            '风控闸到底在挡什么',
            'general',
            ['风控'],
            Post::STATUS_PUBLISHED,
            false,
            '单笔、单日、回撤三道闸门，以及它们各自拦的是哪种亏损。',
        ],
        'license-policy' => [
            '授权码政策：签发、换机与回收',
            'notice',
            ['授权', '规则'],
            Post::STATUS_PUBLISHED,
            false,
            '什么情况允许换机，什么情况会回收，写清楚免得来回问。',
        ],
        'community-rules' => [
            '社区规则：博客、论坛与评论',
            'notice',
            ['规则', '社区'],
            Post::STATUS_PUBLISHED,
            true,
            '三件最容易被忽略的事：不要贴实盘账号、不要发售卖信号、不要人身攻击。',
        ],
        'data-sync-design' => [
            '数据同步器是怎么做到幂等的',
            'general',
            ['技术', '同步'],
            Post::STATUS_PUBLISHED,
            false,
            '同一批行情重复推过来，为什么不会写重。',
        ],
        'roadmap-draft' => [
            '（草稿）接下来半年的路线图',
            'general',
            ['路线图'],
            Post::STATUS_DRAFT,
            false,
            '还没定稿，先占个位置。',
        ],
        'security-disclosure' => [
            '安全漏洞披露流程',
            'notice',
            ['安全'],
            Post::STATUS_PUBLISHED,
            false,
            '发现漏洞请私下联系，别直接公开。',
        ],
        'deprecated-old-api' => [
            '（已下架）旧版接口迁移说明',
            'notice',
            ['接口'],
            Post::STATUS_HIDDEN,
            false,
            '这一版已经不用了，保留只为老链接能查到去向。',
        ],
        'how-we-write-docs' => [
            '我们为什么坚持"先写文档再写代码"',
            'general',
            ['工程', '规范'],
            Post::STATUS_PUBLISHED,
            false,
            '不是因为规矩多，是因为换人接手时那几小时能省下来。',
        ],
    ];

    /**
     * 执行种子。
     *
     * 用法：
     *   php artisan db:seed --class=PostSeeder
     *
     * 边界/注意：
     *   1. **幂等**：按 `slug` 更新，重复跑不会堆重复文章。
     *   2. 正文仍先写成 Markdown 再渲染，但**落到 `body_html`（唯一正文列）**，
     *      并且**再走一遍 `Support\Html`** —— 与真实写入路径同一条链，
     *      不会出现"种子数据绕过了安全过滤"这种只有演示环境才有的假安全。
     *   3. 三种状态都造了样本（published / draft / hidden）：
     *      这样才能看出**后台能看到全部、官网只看得到已发布**这个区别。
     *   4. `author_id` 留空 —— 演示数据不属于某个具体管理员（真实发布时会写入当前管理员）。
     *   5. ⚠️ **分类与标签不再是列**（2026-10-04 结构变更）：
     *      先确保字典项存在（找不到就按名字建一个），再调
     *      `TaxonomyService::syncCategories()` / `syncTags()` 挂上去 ——
     *      走的是**跟后台接口完全一样的那条路径**，所以 `use_count` 也是对的。
     *
     * @return void
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function run(): void
    {
        $taxonomy = app(TaxonomyService::class);
        $index = 0;

        foreach (self::POSTS as $slug => [$title, $category, $tags, $status, $pinned, $excerpt]) {
            $bodyMd = $this->bodyFor($title, $excerpt, $index);

            $post = Post::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'title' => $title,
                    'excerpt' => $excerpt,
                    // 与真实写入同一条链：Markdown → HTML → 消毒
                    'body_html' => Html::sanitize(Markdown::toHtml($bodyMd)),
                    'status' => $status,
                    'published_at' => $status === Post::STATUS_PUBLISHED
                        ? now()->subDays(count(self::POSTS) - $index)
                        : null,
                ],
            );

            // is_pinned / view_count 不在 $fillable 里（见 Post 模型注释），种子作为可信写入方显式赋值
            $post->forceFill([
                'is_pinned' => $pinned,
                'view_count' => 40 + $index * 13,
            ])->save();

            // 分类：按 slug 找已有字典项（`notice` / `guide` 这些 TaxonomySeeder 已经建过）
            $categoryId = Category::query()->where('slug', $category)->value('id');

            if ($categoryId === null) {
                $categoryId = Category::query()->create([
                    'slug' => $category,
                    'name' => $category,
                    'description' => '',
                    'hue' => 200,
                    'is_private' => false,
                    'sort' => 0,
                ])->getKey();
            }

            $taxonomy->syncCategories($post, [(int) $categoryId], allowPrivate: true);

            // 标签：按**名字**找（字典里的标签是中文名 + 英文 slug，按 slug 找会对不上）
            $tagIds = array_map(fn (string $name): int => $this->tagId($name), $tags);
            $taxonomy->syncTags($post, $tagIds, allowPrivate: true);

            $index++;
        }

        $this->command?->info(sprintf(
            '官方文章就绪：%d 篇（已发布 %d / 草稿 %d / 已下架 %d）',
            count(self::POSTS),
            Post::query()->where('status', Post::STATUS_PUBLISHED)->count(),
            Post::query()->where('status', Post::STATUS_DRAFT)->count(),
            Post::query()->where('status', Post::STATUS_HIDDEN)->count(),
        ));
    }

    /**
     * 取（必要时新建）一个标签的 id。
     *
     * 用法：
     *   $id = $this->tagId('性能');   // 命中字典里已有的「性能」
     *
     * 边界/注意：
     *   1. **按名字命中，不按 slug**：`TaxonomySeeder` 里的标签是
     *      「中文名 + 英文 slug」（`性能` / `performance`），
     *      而这里拿到的是中文名。按 slug 找会把 `性能` 再建一遍。
     *   2. 新建时 slug 用 `Str::slug()`，中文转不出可读 slug 时退回短哈希 ——
     *      `slug` 是唯一键，**空串第二次插入就撞车**。
     *   3. 刻意**不写 `use_count`**：它是冗余计数，由 `syncTags()` 同事务维护。
     *
     * @param  string  $name  标签显示名
     * @return int  标签 id
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function tagId(string $name): int
    {
        $slug = Str::slug($name);

        $tag = Tag::query()->firstOrCreate(
            ['name' => $name],
            [
                'slug' => $slug !== '' ? $slug : 'tag-'.substr(md5($name), 0, 8),
                'is_private' => false,
                'sort' => 0,
            ],
        );

        return (int) $tag->getKey();
    }

    /**
     * 生成一篇像样的 Markdown 正文（有层级、列表、引用，方便看渲染效果）。
     *
     * @param  string  $title  标题
     * @param  string  $excerpt  摘要（作开篇段）
     * @param  int  $index  序号（让每篇内容不同）
     * @return string  Markdown 源
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function bodyFor(string $title, string $excerpt, int $index): string
    {
        return <<<MD
        {$excerpt}

        ## 背景

        这是官网的**官方文章**（区别于会员写的博客），由运营方发布。
        内容会走服务端渲染成 HTML，前端直接展示 —— 前端**不自己解析 Markdown**。

        ## 要点

        1. 文章与博客是**两套表、两套接口**，只有"评论/互动"和"渲染"是共用的；
        2. 后台能看到的比官网多：**草稿与已下架只有后台看得见**；
        3. 发布与删除的权限比"写文章"更高（只有 owner），因为它们改变的是"能不能被看到"。

        ## 一段示例代码

        ```php
        // 渲染统一走 Support\Markdown，安全选项钉死在里面
        \$html = \\App\\Modules\\Support\\Markdown::toHtml(\$bodyMd);
        ```

        > 本文是第 {$index} 篇演示数据，由 `PostSeeder` 生成，用于验证"后端编辑 → 前端能看到"。
        MD;
    }
}
