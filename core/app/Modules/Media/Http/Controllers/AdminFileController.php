<?php

declare(strict_types=1);

/**
 * AdminFileController —— 后台「文件库」（模块 15 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：给后台的文件库页供数 —— **它此前是整页死数据**（`admin/src/views/admin/data/fileLibraryData.ts`）。
 * 谁在调：`routes/api.php` 的 `/api/v1/admin/files*`。
 *
 * ## 名字澄清（这是页面里踩过的坑，写在这里免得再混）
 *
 *   · **文件库**（本控制器，表 `uploads`）＝ 全站上传文件的登记册；
 *   · **自媒体**（`media_*` 四张表）＝ 公众号 / 小程序，把内容多方发布。
 *   两者完全不同，曾经共用一个入口（都叫 Media），现已拆开。
 *
 * ## 本轮只做"读"+"软删"
 *
 *   上传是会员侧的事（`POST /member/uploads` 已存在）。
 *   后台能做的是**看**与**删**，不做"后台代传" ——
 *   那会让"谁传的"这个信息失去意义（登记册的价值就在于追责）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md
 */

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\FileLibraryService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminFileController
{
    /**
     * 构造。
     *
     * @param  \App\Modules\Media\Services\FileLibraryService  $files  文件库服务
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function __construct(private readonly FileLibraryService $files) {}

    /**
     * 文件列表。
     *
     * 用法：
     *   GET /api/v1/admin/files?kind=image&keyword=报表&page=1&per_page=40
     *   200 → data: { items, total, page, per_page }
     *
     * 路由权限：`media.read`
     *
     * 边界/注意：
     *   1. **列表不带 `refs`** —— 每行都去查三张表会变成 N×3 次查询，
     *      一页 40 个就是 120 次。要看引用就去**详情**（`show`）；
     *   2. **真分页**（不是前端切片）：文件会越攒越多，
     *      一次性拉回来迟早会变成几 MB 的响应。
     *      前端页面当初写的是"前端切片"，接真接口时**这一处要改**（改数据源，不动版式）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $page = $this->files->paginate([
            'kind' => $request->string('kind')->toString(),
            'uploader_id' => $request->integer('uploader_id') ?: null,
            'keyword' => $request->string('keyword')->toString(),
            'per_page' => $request->integer('per_page', 40),
            'page' => $request->integer('page', 1),
        ]);

        return ApiResponse::ok([
            'items' => collect($page->items())
                ->map(fn (Upload $upload): array => $this->files->toPayload($upload))
                ->all(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
        ]);
    }

    /**
     * 文件详情（**带 `refs`**）。
     *
     * 用法：
     *   GET /api/v1/admin/files/12
     *   200 → data: { …字段…, refs: [ { type, id, label, field } ] }
     *
     * 路由权限：`media.read`
     *
     * 边界/注意：
     *   引用位置只在详情里算（列表里算会拖慢，见 index 的边界第 1 条）。
     *   前端在**点开删除确认时**才需要它 —— 正好是详情被调用的时机。
     *
     * @param  \App\Modules\Media\Models\Upload  $file  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function show(Upload $file): JsonResponse
    {
        $file->load('user:id,name');

        return ApiResponse::ok($this->files->toPayload($file, withRefs: true));
    }

    /**
     * 删除文件登记（**软删**）。
     *
     * 用法：
     *   DELETE /api/v1/admin/files/12
     *   200 → data: {}
     *
     * 路由权限：`media.delete`
     *
     * 边界/注意：
     *   1. **只软删登记，不删盘上的文件** —— 这是刻意的：
     *      盘上文件可能正被内容引用（封面、附件），物理删掉会让那些页面变成裂图；
     *      而且"删了登记"往往只是"从列表里清掉"，不代表要销毁文件。
     *      真正清盘由**单独的清理任务**做（扫描软删记录 + 确认无引用），
     *      那样才来得及发现"咦这个还有人在用"；
     *   2. **不拦"有引用的删除"** —— 但**把引用情况返回给前端**，
     *      由操作的人看完确认再删。硬拦会让"确实要删"的情况无路可走，
     *      而"让人看到风险"比"禁止操作"更适合后台工具。
     *
     * @param  \App\Modules\Media\Models\Upload  $file  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    清理任务（扫描软删记录 + 确认无引用后删盘）
     */
    public function destroy(Upload $file): JsonResponse
    {
        $file->delete();

        return ApiResponse::ok();
    }
}
