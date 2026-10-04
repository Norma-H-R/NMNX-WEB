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
 * ⚠️ 三条**刻意**的设计（都不是随手写的）：
 *   1. **每条路由都在路由层挂 `permission:`**，控制器里**不再**写 `if (! can(...))`。
 *      散落判断必漏，而且漏掉的那个从路由上看不出来（见 `docs/permissions-model.md` 第 1 节）。
 *   2. **渲染只走 `Support\Markdown`** —— 它是全项目唯一入口，安全选项钉死在里面。
 *      绝不接受请求里的 `body_html`（那等于绕过 XSS 过滤）。
 *   3. **发布与删除的权限点刻意更高**（只有 `owner`）：
 *      `article.publish` / `article.delete` 在角色基线里**只有 owner 有**（见 `docs/permissions.md` 矩阵）。
 *      写文章和"让它上线/让它消失"是两件事，权限不该一样。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Auth\Models\Admin;
use App\Modules\Content\Models\Post;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use App\Modules\Support\Markdown;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AdminPostController
{
    /** 列表每页上限（不许有人 ?per_page=100000 把库拖死） */
    private const MAX_PER_PAGE = 50;

    /**
     * 文章列表（**含草稿与已下架**）。
     *
     * 用法：
     *   GET /api/v1/admin/posts?status=draft&q=关键词&page=1&per_page=20
     *
     * 路由权限：`article.read`
     *
     * 边界/注意：
     *   后台和公开读的关键区别：**全部状态都出**。
     *   后台要能看到"外面没人看得见的那部分"（草稿、下架的），只出已发布等于把后台变残废。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));
        $status = $request->string('status')->toString();
        $keyword = trim($request->string('q')->toString());
        $category = trim($request->string('category')->toString());

        $query = Post::query()->with('author:id,username,name');

        if ($status !== '') {
            $query->where('status', $status);
        }

        /*
         * 按用途分类筛。公告页用它：`?category=notice`。
         *
         * 补这一条的原因：文章与公告是**同一个模块**（只靠 `category` 区分用途），
         * 没有它，公告页就只能拉全量再在前端过滤 —— 而列表是分页的，
         * 前端过滤会把"这一页里恰好有几条公告"当成"一共就这几条"，数字全是错的。
         */
        if ($category !== '') {
            $query->where('category', $category);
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

        return ApiResponse::ok([
            'total' => $total,
            'page' => (int) $request->integer('page', 1),
            'per_page' => $perPage,
            'items' => $posts->map(fn (Post $post): array => $this->present($post))->all(),
        ]);
    }

    /**
     * 单个文章（编辑回显 / 查看详情用）。
     *
     * 用法：
     *   GET /api/v1/admin/posts/12
     *   200 → data: { "post": { id, slug, title, …, body_md, body_html } }
     *
     * 路由权限：`article.read`
     *
     * 边界/注意：
     *   这个接口**必须带 `body_md`**（Markdown 源）—— 编辑表单要拿它回填编辑器。
     *   只给 `present()` 那份形状（不含正文）的话，用户一打开编辑器就是空白，
     *   一保存就把文章正文清空。这是最容易被漏掉、又最致命的一处。
     *   `body_html` 一并给出，是为了"查看详情"时能直接渲染。
     *
     * ⚠️ 这条路由原先不存在（只有 index / store / patch / publish / delete），
     *    是补上的。原因就是上面那条：没有它，后台改不了正文。
     *
     * @param  \App\Modules\Content\Models\Post  $post  路由模型绑定的目标文章
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function show(Post $post): JsonResponse
    {
        // 数组联合：左边现有的键保持不变，右边把正文相关的两个补进去。
        // 用 `+` 而不是 array_merge —— 后者在键冲突时会用右边的值覆盖，
        // 而这里两者不该有交集的键，用 `+` 语义更准确（"补齐缺的"）。
        return ApiResponse::ok([
            'post' => $this->present($post) + [
                'body_html' => (string) $post->body_html,
                'body_md' => (string) $post->body_md,
            ],
        ]);
    }

    /**
     * 新建文章（可存草稿，也可直接发布）。
     *
     * 用法：
     *   POST /api/v1/admin/posts
     *   { title, body_md, excerpt?, slug?, category?, tags?, status? }
     *
     * 路由权限：`article.create`
     *
     * 边界/注意：
     *   1. `slug` 留空则从标题生成（中文标题生成不出可读 slug 时兜底用随机串）——
     *      直接 `Str::slug()` 中文会得到空串，`posts.slug` 是唯一键，**空串第二次插入就撞车**。
     *   2. `body_html` **由服务端渲染**，请求里传了也**一律忽略**（见类注释第 2 条）。
     *   3. 直接发布时写 `published_at`；草稿留 null。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $post = new Post;
        $post->fill($this->toAttributes($data));
        $post->slug = $this->uniqueSlug($data['slug'] ?? null, $data['title']);
        $post->author_id = $this->currentAdmin($request)->getKey();
        $post->body_html = Markdown::toHtml($post->body_md);

        if ($post->status === Post::STATUS_PUBLISHED) {
            $post->published_at = now();
        }

        $post->save();

        return ApiResponse::ok(['post' => $this->present($post)]);
    }

    /**
     * 编辑文章。
     *
     * 用法：
     *   PATCH /api/v1/admin/posts/{id}
     *
     * 路由权限：`article.edit`
     *
     * 边界/注意：
     *   1. **改正文就重渲染 `body_html`**；没改正文就不动它（省一次渲染，也避免白改缓存）。
     *   2. `slug` **发布后不建议改**（旧链接会断）。这里允许改，但要重新查唯一性。
     *   3. 不在这里改 `is_pinned` —— 置顶是独立动作，应当有自己的权限点。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Post  $post  文章（路由模型绑定）
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function update(Request $request, Post $post): JsonResponse
    {
        $data = $this->validated($request, partial: true);

        $bodyChanged = isset($data['body_md']) && $data['body_md'] !== $post->body_md;

        $post->fill($this->toAttributes($data, partial: true));

        if (array_key_exists('slug', $data) && $data['slug'] !== $post->slug) {
            $post->slug = $this->uniqueSlug($data['slug'], $post->title, $post->getKey());
        }

        if ($bodyChanged) {
            $post->body_html = Markdown::toHtml($post->body_md);
        }

        $post->save();

        return ApiResponse::ok(['post' => $this->present($post)]);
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
     * @version 0.1.0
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

        return ApiResponse::ok(['post' => $this->present($post)]);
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
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function destroy(Post $post): JsonResponse
    {
        $post->delete();

        return ApiResponse::ok(['deleted' => true]);
    }

    /**
     * 校验请求字段。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  bool  $partial  是否为编辑（部分字段）：编辑时字段全部可选
     * @return array<string, mixed>  已校验的数据
     *
     * @version 0.1.0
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
            'body_md' => [$required, 'string', 'max:200000'],
            'category' => ['sometimes', 'string', 'max:32'],
            'tags' => ['sometimes', 'array', 'max:10'],
            'tags.*' => ['string', 'max:32'],
            'status' => ['sometimes', 'in:draft,published,hidden'],
        ]);
    }

    /**
     * 把校验后的数据翻成模型属性（**白名单**，不做批量赋值）。
     *
     * 边界/注意：
     *   刻意**不接受** `body_html` / `author_id` / `is_pinned` / `view_count`：
     *   前两个由服务端决定，后两个有各自的入口。
     *
     * @param  array<string, mixed>  $data  校验后的数据
     * @param  bool  $partial  是否部分更新
     * @return array<string, mixed>  模型属性
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function toAttributes(array $data, bool $partial = false): array
    {
        $map = [
            'title' => 'title',
            'excerpt' => 'excerpt',
            'body_md' => 'body_md',
            'category' => 'category',
            'tags' => 'tags',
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
     * @version 0.1.0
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
     * @version 0.1.0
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
     * @param  \App\Modules\Content\Models\Post  $post  文章
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function present(Post $post, bool $withBody = false): array
    {
        $data = [
            'id' => $post->getKey(),
            'slug' => $post->slug,
            'title' => $post->title,
            'excerpt' => $post->excerpt,
            'category' => $post->category,
            'tags' => $post->tags ?? [],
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
             * ⚠️ 编辑回填**必须**带 `body_md`，而且**必须**来自详情接口 ——
             *    列表接口刻意不带正文（省流量），前端若拿列表对象去填编辑器，
             *    用户一保存就把正文**清空**了（这是丢数据，不是显示问题）。
             *
             * `body_html` 也一并给：后台的"预览"直接用服务端渲染好的结果，
             * 前端**不要**自己解析 Markdown（前端渲染 = 把 XSS 风险搬到客户端）。
             */
            $data['body_md'] = $post->body_md;
            $data['body_html'] = $post->body_html ?? '';
        }

        return $data;
    }
}
