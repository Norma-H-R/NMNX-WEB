<?php

declare(strict_types=1);

/**
 * FileLibraryService —— 后台「文件库」的查询（模块 15 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：给后台的文件库页供数 —— **它此前是整页死数据**（`fileLibraryData.ts`）。
 * 谁在调：`AdminFileController`（`/api/v1/admin/files*`）。
 *
 * ## 一件要紧的事：`refs`（被谁引用）**不能靠全表 LIKE 扫 HTML**
 *
 *   页面要显示"这个文件被哪些内容用了"，删之前要据此拦一下。
 *   最省事的写法是 `where('body_html', 'like', '%'.$url.'%')` —— 那是**灾难**：
 *     · 每查一个文件就要扫全表、而且要扫几个内容表 ✗
 *     · HTML 里的 URL 可能是转义过的（`&amp;`）或带尺寸后缀，**LIKE 会漏** ✗
 *     · `body_html` 是 longtext，`LIKE '%…%'` 用不上索引 ✗
 *
 *   所以这里改成**查"登记过的引用字段"**：
 *     · 博客封面 → `blogs.cover_url`
 *     · 博客附件 → `blog_attachments.url`
 *     · 用户头像 → `users.avatar_url`（等装修功能落地）
 *   这几个是**明确知道"会存文件地址"的列**，查起来是等值匹配、能走索引，
 *   而且**不会误报**（正文里"提到"某个链接不算"引用这个文件"）。
 *
 *   ⚠️ 代价是：**正文里内联的图片不会被算作引用**。
 *      这是有意的取舍 —— 准确地统计内联图片需要解析 HTML，
 *      那是另一个量级的事（而且要做就该做成"引用关系表"，而不是每次现算）。
 *      在文档里记明了这一点，别让后人以为"没被引用 = 真的没人用"。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md
 * @todo    正文内联图片的引用统计（需要专门的引用关系表）
 */

namespace App\Modules\Media\Services;

use App\Models\User;
use App\Modules\Blog\Models\Blog;
use App\Modules\Blog\Models\BlogAttachment;
use App\Modules\Media\Models\Upload;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class FileLibraryService
{
    /** 每页上限（不许 `?per_page=100000` 把库拖死） */
    private const MAX_PER_PAGE = 100;

    /**
     * 分页查询上传登记册。
     *
     * 用法：
     *   $page = $service->paginate(['kind' => 'image', 'keyword' => '报表']);
     *
     * 边界/注意：
     *   1. **只查数据库，不去问存储** —— 页面要显示"文件还在不在"需要逐个访问存储
     *      （S3 上一次 `exists` 就是一次网络请求，一页 40 个就是 40 次）。
     *      所以列表**不判断文件是否存在**，那是"清理任务"该做的事；
     *   2. `keyword` 同时匹配**原始文件名**与**上传者昵称** ——
     *      后台找人时手上可能只有其中任一个；
     *   3. 默认按上传时间倒序（最近传的最需要看）。
     *
     * @param  array<string, mixed>  $filters  筛选（kind / uploader_id / keyword / page / per_page）
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator  分页结果
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($filters['per_page'] ?? 40)));

        $query = Upload::query()->with('user:id,name');

        if (! empty($filters['kind'])) {
            $query->where('kind', (string) $filters['kind']);
        }

        if (! empty($filters['uploader_id'])) {
            $query->where('user_id', (int) $filters['uploader_id']);
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));

        if ($keyword !== '') {
            $query->where(function (Builder $inner) use ($keyword): void {
                $inner->where('original_name', 'like', '%'.$keyword.'%')
                    ->orWhereHas('user', function (Builder $user) use ($keyword): void {
                        $user->where('name', 'like', '%'.$keyword.'%');
                    });
            });
        }

        return $query
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * 取某个文件**被引用的位置**（见类注释：只查登记过的引用列）。
     *
     * 用法：
     *   $refs = $service->referencesOf($upload);
     *   // [ ['type'=>'blog', 'id'=>12, 'label'=>'标题', 'field'=>'cover_url'], … ]
     *
     * 边界/注意：
     *   1. 只查**三处**已知会存文件地址的地方（博客封面、博客附件、用户头像）：
     *      与其"扫所有表猜哪里可能存了地址"，不如**明确列出**并随新功能补充。
     *      漏了的地方表现为"显示没被引用"，而**最坏后果只是删的时候少拦一道** ——
     *      比全表 LIKE 拖垮数据库划算得多；
     *   2. **比的是完整地址**（`$upload->url()`）—— 库里存的就是完整地址，
     *      不做"取文件名再比"那种模糊匹配（那会误报：不同目录下的同名文件会互相撞）；
     *   3. 每一处**只取少量条**（列表里不需要几百条引用，只要"有没有、大概是谁"）。
     *
     * @param  \App\Modules\Media\Models\Upload  $upload  目标文件
     * @return list<array{type: string, id: int, label: string, field: string}>  引用位置
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    内容内联图片上线后，在这里补一处（那时要先有引用关系表）
     */
    public function referencesOf(Upload $upload): array
    {
        $url = $upload->url();
        $refs = [];

        // ① 博客封面
        foreach (Blog::query()->where('cover_url', $url)->limit(10)->get(['id', 'title']) as $blog) {
            $refs[] = [
                'type' => 'blog',
                'id' => (int) $blog->getKey(),
                'label' => (string) $blog->title,
                'field' => 'cover_url',
            ];
        }

        // ② 博客附件
        foreach (BlogAttachment::query()->where('url', $url)->limit(10)->get(['id', 'blog_id', 'name']) as $att) {
            $refs[] = [
                'type' => 'blog_attachment',
                'id' => (int) $att->getKey(),
                'label' => (string) $att->name,
                'field' => 'url',
            ];
        }

        /*
         * ③ 用户头像。
         *    ⚠️ 这一处**现在恒不命中** —— `users` 表还没有 `avatar_url` 列
         *    （作者装修是待做项）。所以这里**用 Schema::hasColumn 保护**：
         *    列一加上就自动开始生效，不用回来改代码。
         *    直接查不存在的列会抛异常，那种"等装修上线才炸"的写法不该留。
         */
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'avatar_url')) {
            foreach (User::query()->where('avatar_url', $url)->limit(10)->get(['id', 'name']) as $user) {
                $refs[] = [
                    'type' => 'user',
                    'id' => (int) $user->getKey(),
                    'label' => (string) $user->name,
                    'field' => 'avatar_url',
                ];
            }
        }

        return $refs;
    }

    /**
     * 整理成后台要的出参形状（与前端 `FileItem` 契约逐字对齐）。
     *
     * ⚠️ **契约对齐是有意的**：前端那份死数据当初就是照着这个形状写的
     *    （它自己的注释写着"将来接上真接口时只换数据来源，页面模板一行都不用改"）。
     *    所以这里字段名不能自己发挥 —— 改了就要动页面。
     *
     * 边界/注意：
     *   · `id` 出成**字符串**（前端 `FileItem.id` 是 string）——
     *     数字与字符串在前端做 `row-key` 比较时容易出"看起来一样但不相等"的怪问题；
     *   · `uploader` 为 null 表示"系统/后台产生的文件"（`user_id` 可空）；
     *   · `refs` 见 `referencesOf()`；
     *   · `meta` 现在只有对象存储的 etag（见 `UploadService`），
     *     图片宽高是待办 —— 所以前端那三个可选字段可能拿不到，页面要能接受"没有"。
     *
     * @param  \App\Modules\Media\Models\Upload  $upload  文件
     * @param  bool  $withRefs  是否附带引用位置（列表里为每行都查会变慢，默认不带）
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    图片宽高（存进 meta）—— 上传时用 getimagesize 补
     */
    public function toPayload(Upload $upload, bool $withRefs = false): array
    {
        $payload = [
            'id' => (string) $upload->getKey(),
            'kind' => (string) $upload->kind,
            'name' => (string) $upload->original_name,
            'size' => (int) $upload->size,
            'mime' => (string) $upload->mime,
            'url' => $upload->url(),
            'uploader' => $upload->user === null ? null : [
                'id' => (int) $upload->user->getKey(),
                'name' => (string) $upload->user->name,
            ],
            'created_at' => $upload->created_at?->toIso8601String(),
            'refs' => $withRefs ? $this->referencesOf($upload) : [],
            'meta' => (array) ($upload->meta ?? []),
        ];

        return $payload;
    }
}
