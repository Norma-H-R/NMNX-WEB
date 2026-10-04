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
 * ⚠️ 出参**只给已发布的**，且带 `body_html`（详情）—— 前端直接展示，
 *    **不要让前端自己渲染 Markdown**（那是把 XSS 风险搬到客户端）。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Content\Models\Post;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicPostController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 文章列表（只出已发布）。
     *
     * 用法：
     *   GET /api/v1/public/posts?category=guide&tag=教程&q=关键词&page=1&per_page=20
     *
     *   200 → data: { total, page, per_page, items: [ …post… ] }
     *
     * 边界/注意：
     *   1. **只出 `published`** —— 草稿与已下架的对公众不可见（后台接口才出全部）。
     *   2. 排序：**置顶优先，其次发布时间倒序**（官网列表要能把重要文章顶住）。
     *   3. 列表**不带 `body_html`**（省流量），详情才带。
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
        $category = $request->string('category')->toString();
        $tag = $request->string('tag')->toString();
        $keyword = trim($request->string('q')->toString());

        $query = Post::query()
            ->with('author:id,username,name')
            ->where('status', Post::STATUS_PUBLISHED);

        if ($category !== '') {
            $query->where('category', $category);
        }

        if ($tag !== '') {
            // tags 是 JSON 列：用 LIKE 命中字符串片段，两种引擎都能跑
            // （JSON_CONTAINS 是 MySQL 专有，SQLite 那边没有）
            $query->where('tags', 'like', '%"'.$tag.'"%');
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

        return ApiResponse::ok([
            'total' => $total,
            'page' => (int) $request->integer('page', 1),
            'per_page' => $perPage,
            'items' => $posts->map(fn (Post $post): array => $this->present($post, false))->all(),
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
     *   1. 详情**带 `body_html`**（服务端渲染好的），前端直接展示。
     *   2. **只公开已发布的**：草稿/已下架一律 404（不是 403 —— 不泄漏"存在但你看不到"）。
     *      后台要看草稿走 `/api/v1/admin/posts`（有 `article.read` 权限才行）。
     *   3. 阅读数在这里 +1（列表不加，否则列表里每张卡片都 +1，数字会失真）。
     *
     * @param  string  $slug  文章标识
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  找不到（404）
     *
     * @version 0.1.0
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

        return ApiResponse::ok($this->present($post, true));
    }

    /**
     * 出参整形（与后台那条**共用同一套字段名**，前端可以复用同一个组件）。
     *
     * @param  \App\Modules\Content\Models\Post  $post  文章
     * @param  bool  $withBody  是否带正文 HTML（详情传 true）
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function present(Post $post, bool $withBody): array
    {
        $data = [
            'slug' => $post->slug,
            'title' => $post->title,
            'excerpt' => $post->excerpt,
            'category' => $post->category,
            'tags' => $post->tags ?? [],
            'author' => $post->author === null ? null : ['name' => $post->author->name],
            'is_pinned' => (bool) $post->is_pinned,
            'view_count' => $post->view_count,
            'published_at' => $post->published_at?->toIso8601String(),
            'updated_at' => $post->updated_at?->toIso8601String(),
        ];

        if ($withBody) {
            $data['body_html'] = $post->body_html ?? '';
        }

        return $data;
    }
}
