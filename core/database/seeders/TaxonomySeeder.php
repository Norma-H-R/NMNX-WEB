<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Support\Models\Category;
use App\Modules\Support\Models\Tag;
use Illuminate\Database\Seeder;

/**
 * TaxonomySeeder —— 分类与标签的初始字典（横切能力）
 *
 * 本文件属于 core（纯 API 后端）。
 * 用途：灌一批**开箱可用**的分类与标签，免得前端的选择器是空的。
 * 谁在调：`php artisan db:seed` / `--class=TaxonomySeeder`，以及 `DatabaseSeeder`。
 *
 * ⚠️ 这里是**字典**，不是内容 —— 所以数量是十几个到几十个，不是几十条。
 *    （用户说的"40~50 条"指的是内容数据；把字典也灌成 50 个反而没法用。）
 *
 * 幂等策略：**`updateOrCreate` 按 `slug` 命中**。
 *   理由：字典是可反复调整的（改名字、改颜色、改排序），
 *   每次 seed 都该把名字/颜色校正回本文档定义的样子 ——
 *   这与"账号类种子不重置密码"的策略**不同**（那边怕把人踢下线）。
 *
 * ⚠️ 刻意保留几个 `is_private` 的项，用来验证权限边界：
 *   公开接口**看不到**它们，会员也**挂不上**它们。
 *   没有私有项的话，"私有"这条规则永远没被真正执行过。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */
final class TaxonomySeeder extends Seeder
{
    /**
     * 公开分类。
     *
     * @var list<array{slug: string, name: string, description: string, hue: int, sort: int}>
     */
    private const CATEGORIES = [
        ['slug' => 'guide', 'name' => '使用指南', 'description' => '安装、配置、上手', 'hue' => 200, 'sort' => 10],
        ['slug' => 'release', 'name' => '版本发布', 'description' => '新版本与更新说明', 'hue' => 150, 'sort' => 20],
        ['slug' => 'strategy', 'name' => '策略与参数', 'description' => '思路、参数、复盘', 'hue' => 270, 'sort' => 30],
        ['slug' => 'faq', 'name' => '常见问题', 'description' => '装不上、跑不起来、报错', 'hue' => 30, 'sort' => 40],
        ['slug' => 'notice', 'name' => '公告', 'description' => '维护通知、重要提醒', 'hue' => 350, 'sort' => 50],
    ];

    /**
     * 私有分类 —— **只有官方能挂**，会员侧不可见也不能选。
     *
     * @var list<array{slug: string, name: string, description: string, hue: int, sort: int}>
     */
    private const PRIVATE_CATEGORIES = [
        ['slug' => 'internal', 'name' => '内部资料', 'description' => '仅官方可见（私有，用于验证权限边界）', 'hue' => 0, 'sort' => 900],
    ];

    /**
     * 公开标签。
     *
     * @var list<string>
     */
    private const TAGS = [
        '性能', '回测', '实盘', '风控', '参数调优',
        '安装部署', '报错排查', '版本更新', '数据源', '延迟',
        '主控EA', '跟随端', '多品种', '资金管理', '止盈止损',
        'MT5', 'MT4', 'VPS', '网络', '日志',
        '新手', '进阶', '经验', '避坑', '工具',
        // 下面这批是 `PostSeeder` 的演示文章在用的词。
        // ⚠️ 必须登记在这里、并配上英文短键 —— 否则那一批会退化成
        //    `tag-b0fae043` 这种哈希 slug，而 slug 是要出现在公开筛选 URL
        //    （`/articles?tag=xxx`）里的，哈希 slug 既不可读也没法被搜索引擎收录。
        '介绍', '平台', '指南', 'EA', '复盘',
        '授权', '规则', '社区', '技术', '同步',
        '路线图', '安全', '接口', '工程', '规范',
    ];

    /**
     * 私有标签 —— 只有官方能用。
     *
     * 刻意留两个：一个像是"内部备注"，一个像是"未公开的功能代号"，
     * 这样在后台列表里一眼能看出这是官方自用的东西。
     *
     * @var list<string>
     */
    private const PRIVATE_TAGS = ['官方备注', '内测中'];

    /**
     * 执行填充。
     *
     * 用法：
     *   php artisan db:seed --class=TaxonomySeeder
     *
     * 边界/注意：
     *   1. **不删任何东西**（不 truncate）。已经挂到内容上的标签被删掉会连带
     *      清掉关联行，那是破坏性的。要清理请明确地手工做。
     *   2. `slug` 用英文短键：它是筛选参数（`?tag=performance`），
     *      中文 slug 在 URL 里要转义，可读性反而更差。
     *
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function run(): void
    {
        foreach (self::CATEGORIES as $item) {
            Category::query()->updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'name' => $item['name'],
                    'description' => $item['description'],
                    'hue' => $item['hue'],
                    'sort' => $item['sort'],
                    'is_private' => false,
                ],
            );
        }

        foreach (self::PRIVATE_CATEGORIES as $item) {
            Category::query()->updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'name' => $item['name'],
                    'description' => $item['description'],
                    'hue' => $item['hue'],
                    'sort' => $item['sort'],
                    'is_private' => true,
                ],
            );
        }

        foreach (self::TAGS as $name) {
            $this->upsertTag($name, false);
        }

        foreach (self::PRIVATE_TAGS as $name) {
            $this->upsertTag($name, true);
        }

        $categories = count(self::CATEGORIES) + count(self::PRIVATE_CATEGORIES);
        $tags = count(self::TAGS) + count(self::PRIVATE_TAGS);

        $this->command?->info(
            "分类与标签就绪：分类 {$categories} 个（含 ".count(self::PRIVATE_CATEGORIES)." 个私有），".
            "标签 {$tags} 个（含 ".count(self::PRIVATE_TAGS).' 个私有）。',
        );
    }

    /**
     * 写入一个标签（**先按 slug 命中，再按名字命中**）。
     *
     * 边界/注意：
     *   中文名生成不出可读 slug，所以这里**显式给 slug** ——
     *   交给 `TaxonomyService::uniqueSlug()` 的话会退化成 `tag-20261004...`，
     *   那种 slug 出现在筛选 URL 里没人看得懂。
     *   这里用固定的英文短键表，保证可读且稳定。
     *
     *   ⚠️ **为什么要退一步按 `name` 找**：
     *     内容侧（`PostSeeder`、迁移）在"名字对不上任何登记项"时会**自动建一个标签**，
     *     slug 只能是 `tag-{哈希}`。等这个标签后来被登记进 `TAG_SLUGS`，
     *     重跑 seed 若只按 slug 找，就会**再建一个新的**（同名、好 slug），
     *     库里于是留着两个「规则」—— 一个哈希 slug、一个 `rules`。
     *     按名字命中就能把它**改名回可读 slug**，而不是制造重复。
     *
     * ⚠️ **不改 `use_count`**：它是"被多少内容用了"，由挂载逻辑维护。
     *    seed 时把它重置成 0 会把真实用量抹掉。
     *
     * @param  string  $name  标签显示名
     * @param  bool  $isPrivate  是否私有
     * @return void
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function upsertTag(string $name, bool $isPrivate): void
    {
        // 没有登记英文短键的标签，退回"按名字哈希"生成一个稳定的 slug
        $slug = self::TAG_SLUGS[$name] ?? 'tag-'.substr(md5($name), 0, 8);

        $tag = Tag::query()->where('slug', $slug)->first()
            ?? Tag::query()->where('name', $name)->first();

        if ($tag === null) {
            Tag::query()->create(['slug' => $slug, 'name' => $name, 'is_private' => $isPrivate]);

            return;
        }

        $tag->fill(['slug' => $slug, 'name' => $name, 'is_private' => $isPrivate])->save();
    }

    /**
     * 标签 → 英文短键 的对照表。
     *
     * 为什么单独维护一份而不是用 `Str::slug()`：
     *   中文标签 `Str::slug('性能')` 返回**空串**（或不可读的拼音候选），
     *   而 `slug` 是唯一键 —— 空串第二次插入就撞车。
     *   手工登记最笨也最可靠，而且 slug 更短更好看。
     *
     * @var array<string, string>
     */
    private const TAG_SLUGS = [
        '性能' => 'performance',
        '回测' => 'backtest',
        '实盘' => 'live-trading',
        '风控' => 'risk-control',
        '参数调优' => 'tuning',
        '安装部署' => 'install',
        '报错排查' => 'troubleshooting',
        '版本更新' => 'changelog',
        '数据源' => 'data-feed',
        '延迟' => 'latency',
        '主控EA' => 'master-ea',
        '跟随端' => 'follower',
        '多品种' => 'multi-symbol',
        '资金管理' => 'money-management',
        '止盈止损' => 'sl-tp',
        'MT5' => 'mt5',
        'MT4' => 'mt4',
        'VPS' => 'vps',
        '网络' => 'network',
        '日志' => 'logs',
        '新手' => 'beginner',
        '进阶' => 'advanced',
        '经验' => 'experience',
        '避坑' => 'pitfalls',
        '工具' => 'tools',
        '官方备注' => 'official-note',
        '内测中' => 'beta-testing',
        '介绍' => 'intro',
        '平台' => 'platform',
        '指南' => 'howto',
        'EA' => 'ea',
        '复盘' => 'review',
        '授权' => 'licensing',
        '规则' => 'rules',
        '社区' => 'community',
        '技术' => 'tech',
        '同步' => 'sync',
        '路线图' => 'roadmap',
        '安全' => 'security',
        '接口' => 'api',
        '工程' => 'engineering',
        '规范' => 'standards',
    ];
}
