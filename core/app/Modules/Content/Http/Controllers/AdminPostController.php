<?php

declare(strict_types=1);

/**
 * AdminPostController —— 官方文章的**后台增删改**（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：用户在后台编辑文章 → 存库 → 官网 `face` 立刻能读到。
 *      **这就是"后端改了，前端能看到"那条链的写入口。**
 * 谁在调：`routes/api.php` 的 `/api/v1/admin/posts*`。
 *
 * ⚠️ 四条**刻意**的设计（都不是随手写的）：
 *   1. **每条路由都在路由层挂 `permission:`**，控制器里**不再**写 `if (! can(...))`。
 *      散落判断必漏，而且漏掉的那个从路由上看不出来（见 `docs/permissions-model.md` 第 1 节）。
 *   2. **正文是 HTML，且只走 `Support\Html` 消毒** —— 它是全项目唯一入口。
 *      请求里的 `body_html` 会被洗一遍再落库；前端**不许**自己过滤。
 *   3. **分类与标签走全局字典**（`Support\TaxonomyService`），
 *      入参是 `category_ids` / `tag_ids`（**id 数组**，不是字符串）。
 *      后台传 `allowPrivate: true` —— 官方可以挂私有分类/标签（那是"官方自用"的边界，
 *      会员侧接口才传 false）。
 *   4. **发布与删除的权限点刻意更高**（只有 `owner`）：
 *      `article.publish` / `article.delete` 在角色基线里**只有 owner 有**（见 `docs/permissions.md` 矩阵）。
 *      写文章和"让它上线/让它消失"是两件事，权限不该一样。
 *
 * @version 0.2.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Auth\Models\Admin;
use App\Modules\Content\Models\Post;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Html;
use App\Modules\Support\Http\ApiResponse;
use App\Modules\Support\Services\TaxonomyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AdminPostController
{
    /** 列表每页上限（不许有人 ?per_page=100000 把库拖死） */
    private const MAX_PER_PAGE = 50;

    /**
     * 构造：注入全局分类标签服务。
     *
     * @param  TaxonomyService  $taxonomy  分类/标签读写
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function __construct(
        private readonly TaxonomyService $taxonomy,
    ) {}

    /**
     * 文章列表（**含草稿与已下架**）。
     *
     * 用法：
     *   GET /api/v1/admin/posts?status=draft&q=关键词&category=notice&tag=latency&page=1&per_page=20
     *
     * 路由权限：`article.read`
     *
     * 边界/注意：
     *   1. 后台和公开读的关键区别：**全部状态都出**。
     *      后台要能看到"外面没人看得见的那部分"（草稿、下架的），只出已发布等于把后台变残废。
     *   2. `category` / `tag` 收的是**全局字典的 slug**（分类短键），
     *      不是以前的"用途字符串" —— 公告页现在传的 `notice` 恰好也是分类 slug，
     *      但更准确的说法是"筛 `公告` 这个分类"。
     *   3. 分类/标签**批量取**（`*OfMany`）：一页 20 条逐条查就是 20 次查询。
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
        $status = $request->string('status')->toString();
        $keyword = trim($request->string('q')->toString());
        $category = trim($request->string('category')->toString());
        $tag = trim($request->string('tag')->toString());

        $query = Post::query()->with('author:id,username,name');

        if ($status !== '') {
            $query->where('status', $status);
        }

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
        $posts = $query->orderByDesc('is_pinned')->orderByDesc('updated_at')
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
                $categoryMap[(int) $post->getKey()] ?? [],
                $tagMap[(int) $post->getKey()] ?? [],
            ))->all(),
        ]);
    }

    /**
     * 单个文章（编辑回显 / 查看详情用）。
     *
     * 用法：
     *   GET /api/v1/admin/posts/12
     *   200 → data: { "post": { id, slug, title, …, body_html, categories, tags } }
     *
     * 路由权限：`article.read`
     *
     * 边界/注意：
     *   这个接口**必须带 `body_html`** —— 编辑表单要拿它回填编辑器。
     *   只给列表那份形状（不含正文）的话，用户一打开编辑器就是空白，
     *   一保存就把文章正文清空。这是最容易被漏掉、又最致命的一处。
     *
     *   ⚠️ 回填用的是**库里那份已经消毒过的 HTML**。不要再让前端洗一遍：
     *      洗两次不会更安全，只会让"用户看到的"和"存的"出现细微差异。
     *
     * @param  \App\Modules\Content\Models\Post  $post  路由模型绑定的目标文章
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function show(Post $post): JsonResponse
    {
        return ApiResponse::ok([
            'post' => $this->present($post, ...$this->taxonomyPayload($post), withBody: true),
        ]);
    }

    /**
     * 新建文章（可存草稿，也可直接发布）。
     *
     * 用法：
     *   POST /api/v1/admin/posts
     *   { title, body_html, excerpt?, slug?, category_ids?, tag_ids?, status? }
     *
     * 路由权限：`article.create`
     *
     * 边界/注意：
     *   1. `slug` 留空则从标题生成（中文标题生成不出可读 slug 时兜底用随机串）——
     *      直接 `Str::slug()` 中文会得到空串，`posts.slug` 是唯一键，**空串第二次插入就撞车**。
     *   2. `body_html` **由服务端 `Support\Html` 消毒**（见类注释第 2 条）。
     *   3. `excerpt` 留空则**从正文取纯文本前 200 字**（用户在表单里不填摘要时，
     *      列表卡片不该是空的）。
     *   4. 直接发布时写 `published_at`；草稿留 null。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $post = new Post;
        $post->fill($this->toAttributes($data));
        $post->body_html = Html::sanitize($data['body_html'] ?? '');
        $post->slug = $this->uniqueSlug($data['slug'] ?? null, $data['title']);
        $post->author_id = $this->currentAdmin($request)->getKey();
        $this->fillExcerpt($post);

        if ($post->status === Post::STATUS_PUBLISHED) {
            $post->published_at = now();
        }

        $post->save();

        $this->syncTaxonomy($post, $data);

        return ApiResponse::ok([
            'post' => $this->present($post, ...$this->taxonomyPayload($post), withBody: true),
        ]);
    }

    /**
     * 编辑文章。
     *
     * 用法：
     *   PATCH /api/v1/admin/posts/{id}
     *   { title?, body_html?, excerpt?, slug?, category_ids?, tag_ids? }
     *
     * 路由权限：`article.edit`
     *
     * 边界/注意：
     *   1. **请求里没出现的键一律不动** —— 尤其是 `category_ids` / `tag_ids`：
     *      `sync*` 是"整组替换"语义，传空数组 = 清空。如果编辑标题时顺手把
     *      `category_ids` 也当默认值传了个 `[]`，文章的分类就会被**无声清掉**。
     *   2. **改正文就重新消毒**；没改就不动它。
     *   3. `slug` **发布后不建议改**（旧链接会断）。这里允许改，但要重新查唯一性。
     *   4. 不在这里改 `is_pinned` —— 置顶是独立动作，应当有自己的权限点。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Post  $post  文章（路由模型绑定）
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function update(Request $request, Post $post): JsonResponse
    {
        $data = $this->validated($request, partial: true);

        $post->fill($this->toAttributes($data, partial: true));

        if (array_key_exists('body_html', $data)) {
            $post->body_html = Html::sanitize($data['body_html']);
            $this->fillExcerpt($post);
        }

        if (array_key_exists('slug', $data) && $data['slug'] !== $post->slug) {
            $post->slug = $this->uniqueSlug($data['slug'], $post->title, $post->getKey());
        }

        $post->save();

        $this->syncTaxonomy($post, $data);

        return ApiResponse::ok([
            'post' => $this->present($post, ...$this->taxonomyPayload($post), withBody: true),
        ]);
    }

    /**
     * 发布 / 撤稿（转草稿 / 下架）。
     *
     * 用法：
     *   POST /api/v1/admin/posts/{id}/publish   { status: 'published' | 'draft' | 'hidden' }
     *
     * 路由权限：`article.publish` —— **只有 owner 有**（角色基线里定的）
     *
     * 边界/注意：
     *   转 `published` 时**若 `published_at` 为空才写当前时间** ——
     *   否则"下架再上线"会把首发时间冲掉，看起来像刚发的。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Post  $post  文章
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function publish(Request $request, Post $post): JsonResponse
    {
        $status = $request->string('status')->toString();

        if (! in_array($status, [Post::STATUS_DRAFT, Post::STATUS_PUBLISHED, Post::STATUS_HIDDEN], true)) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, 'status 只能是 draft / published / hidden');
        }

        $post->status = $status;

        if ($status === Post::STATUS_PUBLISHED && $post->published_at === null) {
            $post->published_at = now();
        }

        $post->save();

        return ApiResponse::ok([
            'post' => $this->present($post, ...$this->taxonomyPayload($post)),
        ]);
    }

    /**
     * 删除文章（软删）。
     *
     * 用法：
     *   DELETE /api/v1/admin/posts/{id}
     *
     * 路由权限：`article.delete` —— **只有 owner 有**
     *
     * @param  \App\Modules\Content\Models\Post  $post  文章
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    public function destroy(Post $post): JsonResponse
    {
        $post->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    // ------------------------------------------------------------------
    // 内部辅助
    // ------------------------------------------------------------------

    /**
     * 校验请求字段。
     *
     * 边界/注意：
     *   1. `category_ids` / `tag_ids` 用 **id 数组**而不是 slug 数组：
     *      slug 可以改（`TaxonomyService::updateCategory` 允许），
     *      而 id 是稳定的。用 slug 会出现"运营改了分类短键 → 编辑器回填对不上"。
     *   2. 上限 `max:10` / `max:20` 是防滥用：没有上限的话，
     *      一个请求可以往关联表里灌几千行。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  bool  $partial  是否为编辑（部分字段）：编辑时字段全部可选
     * @return array<string, mixed>  已校验的数据
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title' => [$required, 'string', 'max:200'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:190', 'regex:/^[a-z0-9-]+$/'],
            'excerpt' => ['sometimes', 'nullable', 'string', 'max:500'],
            'body_html' => ['sometimes', 'nullable', 'string', 'max:2000000'],
            'category_ids' => ['sometimes', 'array', 'max:10'],
            'category_ids.*' => ['integer', 'min:1'],
            'tag_ids' => ['sometimes', 'array', 'max:20'],
            'tag_ids.*' => ['integer', 'min:1'],
            'status' => ['sometimes', 'in:draft,published,hidden'],
        ]);
    }

    /**
     * 把校验后的数据翻成模型属性（**白名单**，不做批量赋值）。
     *
     * 边界/注意：
     *   刻意**不接受** `author_id` / `is_pinned` / `view_count` / 分类标签：
     *   前三个各有入口；分类标签走 `syncTaxonomy()`，**不是列**。
     *
     * @param  array<string, mixed>  $data  校验后的数据
     * @param  bool  $partial  是否部分更新
     * @return array<string, mixed>  模型属性
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function toAttributes(array $data, bool $partial = false): array
    {
        $map = [
            'title' => 'title',
            'excerpt' => 'excerpt',
            'status' => 'status',
        ];

        $attributes = [];

        foreach ($map as $input => $column) {
            if (array_key_exists($input, $data)) {
                $attributes[$column] = $data[$input] ?? ($input === 'excerpt' ? '' : null);
            } elseif (! $partial && $input === 'status') {
                $attributes['status'] = Post::STATUS_DRAFT;
            }
        }

        return $attributes;
    }

    /**
     * 摘要兜底：为空时从正文取前 200 字。
     *
     * 边界/注意：
     *   只在**当前值为空**时才填 —— 用户显式写了摘要就不能覆盖。
     *   取 200 而不是 500（列宽）：列表卡片一行放不下那么多字，
     *   而且 500 字的中文摘要本身就不是"摘要"了。
     *
     * @param  Post  $post  文章（就地修改，调用方负责 save）
     * @return void
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function fillExcerpt(Post $post): void
    {
        if (trim((string) $post->excerpt) !== '') {
            return;
        }

        $post->excerpt = Html::toPlain($post->body_html, 200);
    }

    /**
     * 同步分类与标签（**只处理请求里出现过的**）。
     *
     * 边界/注意：
     *   `syncCategories` / `syncTags` 是"整组替换"，所以**必须**先判键是否存在：
     *   编辑标题的请求里没有 `tag_ids`，若照默认值 `[]` 去同步，
     *   一保存就把文章的标签全摘了。这是这条链上最危险的一处。
     *
     *   后台传 `allowPrivate: true` —— 官方可以挂私有分类/标签。
     *
     * @param  Post  $post  文章
     * @param  array<string, mixed>  $data  校验后的数据
     * @return void
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function syncTaxonomy(Post $post, array $data): void
    {
        if (array_key_exists('category_ids', $data)) {
            $this->taxonomy->syncCategories($post, $data['category_ids'] ?? [], allowPrivate: true);
        }

        if (array_key_exists('tag_ids', $data)) {
            $this->taxonomy->syncTags($post, $data['tag_ids'] ?? [], allowPrivate: true);
        }
    }

    /**
     * 取某条文章的分类/标签出参。
     *
     * 用法：
     *   [$categories, $tags] = $this->taxonomyPayload($post);
     *   $this->present($post, $categories, $tags);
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
            ->map(static fn ($category): array => \App\Modules\Support\Models\Category::payload($category))
            ->values()
            ->all();

        $tags = $this->taxonomy->tagsOf($post)
            ->map(static fn ($tag): array => \App\Modules\Support\Models\Tag::payload($tag))
            ->values()
            ->all();

        return [$categories, $tags];
    }

    /**
     * 按分类 slug 取内容 id 子查询。
     *
     * 边界/注意：
     *   用**子查询**而不是 `join`：join 之后 `count()` 与分页都会被
     *   关联表的行数影响（一条内容挂两个分类就会出现两行），
     *   而 `whereIn(subquery)` 保持"一条内容一行"。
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
            ->where('categories.slug', $slug);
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
            ->where('tags.slug', $slug);
    }

    /**
     * 生成一个**不会撞车**的 slug。
     *
     * 边界/注意：
     *   中文标题 `Str::slug()` 会得到**空串** —— 而 `slug` 是唯一键，
     *   第二条中文标题的文章就会撞车报错。所以空的时候兜底用 `post-{随机}`。
     *
     * @param  string|null  $slug  指定 slug（可为空）
     * @param  string  $title  标题
     * @param  int|null  $ignoreId  编辑时忽略自己
     * @return string  唯一 slug
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function uniqueSlug(?string $slug, string $title, ?int $ignoreId = null): string
    {
        $base = $slug !== null && $slug !== '' ? $slug : Str::slug($title);

        if ($base === '') {
            $base = 'post-'.Str::lower(Str::random(8));
        }

        $candidate = $base;
        $suffix = 2;

        while (Post::withTrashed()->where('slug', $candidate)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix++;
        }

        return $candidate;
    }

    /**
     * 取当前登录管理员（用于写 `author_id`）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \App\Modules\Auth\Models\Admin  管理员
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function currentAdmin(Request $request): Admin
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');

        return $admin;
    }

    /**
     * 出参整形（**不把模型直接吐出去**，避免字段泄漏）。
     *
     * 边界/注意：
     *   分类与标签是**调用方算好传进来的**，不是这里查的 ——
     *   列表页要批量取（20 条不能变成 40 次查询），单条页直接传两条。
     *   本方法只负责拼装，不负责取数。
     *
     * @param  Post  $post  文章
     * @param  list<array<string, mixed>>  $categories  分类出参
     * @param  list<array<string, mixed>>  $tags  标签出参
     * @param  bool  $withBody  是否带正文 HTML（编辑回显 / 详情传 true）
     * @return array<string, mixed>  对外结构
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function present(Post $post, array $categories = [], array $tags = [], bool $withBody = false): array
    {
        $data = [
            'id' => $post->getKey(),
            'slug' => $post->slug,
            'title' => $post->title,
            'excerpt' => $post->excerpt,
            'categories' => $categories,
            'tags' => $tags,
            'status' => $post->status,
            'is_pinned' => (bool) $post->is_pinned,
            'view_count' => $post->view_count,
            'author' => $post->author === null ? null : [
                'id' => $post->author->getKey(),
                'name' => $post->author->name,
            ],
            'published_at' => $post->published_at?->toIso8601String(),
            'updated_at' => $post->updated_at?->toIso8601String(),
        ];

        if ($withBody) {
            /*
             * ⚠️ 编辑回填**必须**带 `body_html`，而且**必须**来自详情接口 ——
             *    列表接口刻意不带正文（省流量），前端若拿列表对象去填编辑器，
             *    用户一保存就把正文**清空**了（这是丢数据，不是显示问题）。
             *
             * 这里给的是**库里那份已经消毒过的 HTML** —— 编辑器直接吃它。
             */
            $data['body_html'] = (string) $post->body_html;
        }

        return $data;
    }
}
