<?php

declare(strict_types=1);

/**
 * PublicPostController —— 官方文章的**公开读**（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：给官网 `face` 的 `/articles` 供数 —— **从数据库向外调**。
 * 谁在调：`routes/api.php` 的 `/api/v1/public/posts*`（无需登录）。
 *
 * 这是"后端编辑文章 → 前端能看到"那条链的**读出口**，
 * 与 `AdminPostController`（写入口）成对。
 *
 * ⚠️ 出参**只给已发布的**，详情带 `body_html`（服务端已消毒）。
 *    前端直接 `v-html`，**不许**自己解析/拼接/过滤正文。
 *
 * ⚠️ **分类与标签出参的形状变了**（2026-10-04 结构变更）：
 *   以前是 `category: "notice"`（字符串）+ `tags: ["性能"]`（字符串数组）；
 *   现在是 `categories: [{id,slug,name,hue,…}]` + `tags: [{id,slug,name,use_count,…}]`。
 *   `hue` 一起给，官网才能按分类上色（那是"高科技感"的一部分）。
 *
 * @version 0.2.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Content\Models\Post;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use App\Modules\Support\Models\Category;
use App\Modules\Support\Models\Tag;
use App\Modules\Support\Services\TaxonomyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicPostController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 构造：注入全局分类标签服务（列表页要批量取，不能逐条查）。
     *
     * @param  TaxonomyService  $taxonomy  分类/标签读
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function __construct(
        private readonly TaxonomyService $taxonomy,
    ) {}

    /**
     * 文章列表（只出已发布）。
     *
     * 用法：
     *   GET /api/v1/public/posts?category=guide&tag=performance&q=关键词&page=1&per_page=20
     *
     *   200 → data: { total, page, per_page, items: [ …post… ] }
     *
     * 边界/注意：
     *   1. **只出 `published`** —— 草稿与已下架的对公众不可见（后台接口才出全部）。
     *   2. 排序：**置顶优先，其次发布时间倒序**（官网列表要能把重要文章顶住）。
     *   3. 列表**不带 `body_html`**（省流量），详情才带。
     *   4. `category` / `tag` 收的是**字典 slug**（不是 id）——
     *      公开 URL 要可读、可分享、可被搜索引擎收录。
     *   5. ⚠️ **私有分类/标签不出现在公开出参里**，但"内容挂了它"不影响内容本身：
     *      后台给一篇文章打上私有标签「内测中」，官网这篇照常展示，
     *      只是那个标签不出现在标签行里（`tagsOf()` 会带出来私有项，
     *      所以这里**要显式过滤**）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));
        $category = trim($request->string('category')->toString());
        $tag = trim($request->string('tag')->toString());
        $keyword = trim($request->string('q')->toString());

        $query = Post::query()
            ->with('author:id,username,name')
            ->where('status', Post::STATUS_PUBLISHED);

        if ($category !== '') {
            $query->whereIn('id', $this->contentIdsByCategory($category));
        }

        if ($tag !== '') {
            $query->whereIn('id', $this->contentIdsByTag($tag));
        }

        if ($keyword !== '') {
            $query->where(function ($inner) use ($keyword): void {
                $inner->where('title', 'like', '%'.$keyword.'%')
                    ->orWhere('excerpt', 'like', '%'.$keyword.'%');
            });
        }

        $total = (clone $query)->count();

        $posts = $query->orderByDesc('is_pinned')->orderByDesc('published_at')
            ->forPage((int) $request->integer('page', 1), $perPage)->get();

        $ids = $posts->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $categoryMap = $this->taxonomy->categoriesOfMany(Post::class, $ids);
        $tagMap = $this->taxonomy->tagsOfMany(Post::class, $ids);

        return ApiResponse::ok([
            'total' => $total,
            'page' => (int) $request->integer('page', 1),
            'per_page' => $perPage,
            'items' => $posts->map(fn (Post $post): array => $this->present(
                $post,
                $this->visibleOnly($categoryMap[(int) $post->getKey()] ?? [], true),
                $this->visibleOnly($tagMap[(int) $post->getKey()] ?? [], false),
                false,
            ))->all(),
        ]);
    }

    /**
     * 文章详情。
     *
     * 用法：
     *   GET /api/v1/public/posts/{slug}
     *   200 → data: { …post…, body_html: "<p>…</p>" }
     *
     * 边界/注意：
     *   1. 详情**带 `body_html`**（服务端消毒过的），前端直接展示。
     *   2. **只公开已发布的**：草稿/已下架一律 404（不是 403 —— 不泄漏"存在但你看不到"）。
     *      后台要看草稿走 `/api/v1/admin/posts`（有 `article.read` 权限才行）。
     *   3. 阅读数在这里 +1（列表不加，否则列表里每张卡片都 +1，数字会失真）。
     *
     * @param  string  $slug  文章标识
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  找不到（404）
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function show(string $slug): JsonResponse
    {
        $post = Post::query()
            ->with('author:id,username,name')
            ->where('slug', $slug)
            ->where('status', Post::STATUS_PUBLISHED)
            ->first();

        if ($post === null) {
            throw new ApiException(ErrorCode::SYS_NOT_FOUND);
        }

        $post->increment('view_count');

        [$categories, $tags] = $this->taxonomyPayload($post);

        return ApiResponse::ok($this->present($post, $categories, $tags, true));
    }

    /**
     * 过滤掉私有项（公开出参不该出现 `is_private = true` 的分类/标签）。
     *
     * 用法：
     *   $visible = $this->visibleOnly($rows, true);   // 分类
     *   $visible = $this->visibleOnly($rows, false);  // 标签
     *
     * 边界/注意：
     *   `TaxonomyService::categoriesOfMany()` / `tagsOfMany()` 出的出参**不含**
     *   `is_private`（那是后台字段），所以这里**不能按字段过滤** ——
     *   得回到字典里查一次私有 id 集合。这里用一个轻量查询：
     *   公开列表本就只有几十项，代价可忽略。
     *
     *   ⚠️ 之所以不直接改 `linksOfMany()` 让它过滤：那个方法后台也在用，
     *      后台**必须**看得到私有的（不然运营编辑文章时会以为标签丢了）。
     *      公开过滤是**调用方的责任**，不是服务的默认。
     *
     * @param  list<array<string, mixed>>  $rows  出参列表
     * @param  bool  $isCategory  true=分类，false=标签
     * @return list<array<string, mixed>>  只剩公开项
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function visibleOnly(array $rows, bool $isCategory): array
    {
        if ($rows === []) {
            return [];
        }

        $model = $isCategory ? Category::class : Tag::class;

        $privateIds = $model::query()
            ->where('is_private', true)
            ->pluck('id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        if ($privateIds === []) {
            return $rows;
        }

        $private = array_flip($privateIds);

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => ! isset($private[(int) ($row['id'] ?? 0)]),
        ));
    }

    /**
     * 取某条文章的分类/标签出参（含私有，由调用方决定是否过滤）。
     *
     * @param  Post  $post  文章
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}  [分类, 标签]
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function taxonomyPayload(Post $post): array
    {
        $categories = $this->taxonomy->categoriesOf($post)
            ->map(static fn ($category): array => Category::payload($category))
            ->values()
            ->all();

        $tags = $this->taxonomy->tagsOf($post)
            ->map(static fn ($tag): array => Tag::payload($tag))
            ->values()
            ->all();

        return [$this->visibleOnly($categories, true), $this->visibleOnly($tags, false)];
    }

    /**
     * 按分类 slug 取内容 id 子查询。
     *
     * @param  string  $slug  分类 slug
     * @return \Illuminate\Database\Query\Builder  子查询
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function contentIdsByCategory(string $slug): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('categorizables')
            ->select('categorizables.categorizable_id')
            ->join('categories', 'categories.id', '=', 'categorizables.category_id')
            ->where('categorizables.categorizable_type', Post::class)
            ->where('categories.slug', $slug)
            // 私有分类的内容**不通过公开接口按它筛**：那等于承认它存在
            ->where('categories.is_private', false);
    }

    /**
     * 按标签 slug 取内容 id 子查询。
     *
     * @param  string  $slug  标签 slug
     * @return \Illuminate\Database\Query\Builder  子查询
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function contentIdsByTag(string $slug): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('taggables')
            ->select('taggables.taggable_id')
            ->join('tags', 'tags.id', '=', 'taggables.tag_id')
            ->where('taggables.taggable_type', Post::class)
            ->where('tags.slug', $slug)
            ->where('tags.is_private', false);
    }

    /**
     * 出参整形（与后台那条**共用同一套字段名**，前端可以复用同一个组件）。
     *
     * 边界/注意：
     *   公开出参**不带 `id`**（文章）—— 对外用 `slug` 寻址。
     *   但分类/标签项里带 `id`：那是字典项的内部标识，前端做 key 用，
     *   泄漏它没有风险（它本来就在公开的字典接口里）。
     *
     * @param  Post  $post  文章
     * @param  list<array<string, mixed>>  $categories  公开分类
     * @param  list<array<string, mixed>>  $tags  公开标签
     * @param  bool  $withBody  是否带正文 HTML（详情传 true）
     * @return array<string, mixed>  对外结构
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function present(Post $post, array $categories, array $tags, bool $withBody): array
    {
        $data = [
            'slug' => $post->slug,
            'title' => $post->title,
            'excerpt' => $post->excerpt,
            'categories' => $categories,
            'tags' => $tags,
            'author' => $post->author === null ? null : ['name' => $post->author->name],
            'is_pinned' => (bool) $post->is_pinned,
            'view_count' => $post->view_count,
            'published_at' => $post->published_at?->toIso8601String(),
            'updated_at' => $post->updated_at?->toIso8601String(),
        ];

        if ($withBody) {
            $data['body_html'] = (string) $post->body_html;
        }

        return $data;
    }
}
