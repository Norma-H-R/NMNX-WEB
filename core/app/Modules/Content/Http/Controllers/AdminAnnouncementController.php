<?php

declare(strict_types=1);

/**
 * AdminAnnouncementController —— 公告的后台增删改（模块 02 Content）
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块。
 * 用途：后台发公告 → 存库 → 官网读到。
 * 谁在调：`routes/api.php` 的 `/api/v1/admin/announcements*`。
 *
 * ⚠️ **四条与 AdminPostController 一致的做法**（同一个模块，规矩要一样）：
 *   1. **权限全部挂在路由上**（`permission:`），控制器里不写 `if (! can(...))`
 *      —— 散落判断必漏，而且漏掉的那个从路由上看不出来。
 *   2. **正文只走 `Support\Html` 消毒** —— 它是全项目唯一入口。
 *      公告**要能放链接**（用户明确要求"直接在公告里传上链接让人点"），
 *      `<a href="https://…">` 会被保留，而 `<script>` 与事件属性会被剥掉。
 *   3. **发布与删除的权限点更高**（`notice.publish` / `notice.delete`）——
 *      写内容和"让它上线 / 让它消失"是两件事。
 *   4. **`status` 不接受请求直接传** —— 只能走 `publish()` 那条专门的接口。
 *      否则"新建时顺手传个 published"就绕过了发布权限。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Auth\Models\Admin;
use App\Modules\Content\Models\Announcement;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Html;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminAnnouncementController
{
    /** 列表每页上限 */
    private const MAX_PER_PAGE = 50;

    /**
     * 公告列表（后台）。
     *
     * 用法：
     *   GET /api/v1/admin/announcements?status=draft&page=1
     *   200 → data: { total, items: [ …公告… ] }
     *
     * 路由权限：`notice.read`
     *
     * 边界/注意：
     *   **后台看得到全部状态**（含草稿与已下架）—— 与公开接口正相反：
     *   官网只出"已发布且在窗口内"，后台要能管那些还没发 / 已下线的。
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
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->integer('per_page', 20)));
        $status = $request->string('status')->toString();

        $query = Announcement::query()->with('author:id,name');

        if ($status !== '') {
            $query->where('status', $status);
        }

        $items = $query
            ->orderByDesc('id')
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => (clone $query)->count(),
            'items' => $items->map(fn (Announcement $item): array => $item->toPayload())->all(),
        ]);
    }

    /**
     * 公告详情（后台，带正文）。
     *
     * 用法：
     *   GET /api/v1/admin/announcements/3
     *   200 → data: { announcement: { …公告…, body_html } }
     *
     * 路由权限：`notice.read`
     *
     * 边界/注意：
     *   编辑回填**必须**能从这条接口拿到 `body_html` —— 拿不到就会
     *   空白打开编辑器，一保存就把公告正文清空（文章那边踩过这个坑，
     *   博客那边也踩过一次，所以这里一开始就带上）。
     *
     * @param  \App\Modules\Content\Models\Announcement  $announcement  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function show(Announcement $announcement): JsonResponse
    {
        $announcement->load('author:id,name');

        return ApiResponse::ok(['announcement' => $announcement->toPayload(withBody: true)]);
    }

    /**
     * 新建公告（**固定落为草稿**）。
     *
     * 用法：
     *   POST /api/v1/admin/announcements
     *   { title, body_html, level?, starts_at?, ends_at? }
     *   200 → data: { announcement: { … } }
     *
     * 路由权限：`notice.create`
     *
     * 边界/注意：
     *   1. **新建一律是草稿**：想让它上线，得再调 `publish`（那里要 `notice.publish`）。
     *      这样"能写公告"和"能让公告上线"是两道门。
     *   2. **正文空则拒**（422）：用 `Html::isEmpty()` 判 —— 只判 `=== ''`
     *      会让 `&nbsp;`、空 `<p></p>` 这类"看起来有内容"的空公告混过去。
     *   3. `author_id` 由服务端取当前登录管理员，**不吃请求里的值**。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  正文为空（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $body = Html::sanitize($data['body_html']);

        /*
         * ⚠️ **空正文必须在这里就拦掉** —— 光靠 `validate` 的 `string` 规则拦不住：
         *    `<p>&nbsp;</p>` 是个**合法字符串**，但业务上就是空的。
         *
         * 实测抓到的洞：原来这里只做 validate，于是"只有空白标签"的公告能存进库，
         * 草稿列表里就会出现一条点开是空白的记录（虽然发布时会被 publish() 拦住，
         * 但那已经晚了 —— 库里留了一条没人能用的数据）。
         * 用 `Html::isEmpty()`（模块 0 的判定，它把 `&nbsp;` 与空标签都算空）。
         */
        if (Html::isEmpty($body)) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '公告正文不能为空');
        }

        /** @var Admin $admin */
        $admin = $request->user('admin');

        $announcement = new Announcement;
        $announcement->title = $data['title'];
        $announcement->body_html = $body;
        $announcement->level = $data['level'] ?? Announcement::LEVEL_INFO;
        $announcement->starts_at = $data['starts_at'] ?? null;
        $announcement->ends_at = $data['ends_at'] ?? null;
        $announcement->author_id = $admin->getKey();
        // 新建一律草稿 —— 上线走 publish()（见边界第 1 条）
        $announcement->status = Announcement::STATUS_DRAFT;
        $announcement->save();

        $announcement->load('author:id,name');

        return ApiResponse::ok(['announcement' => $announcement->toPayload(withBody: true)]);
    }

    /**
     * 编辑公告（**不动 `status`**）。
     *
     * 用法：
     *   PATCH /api/v1/admin/announcements/3
     *   { title?, body_html?, level?, starts_at?, ends_at? }
     *   200 → data: { announcement: { … } }
     *
     * 路由权限：`notice.edit`
     *
     * 边界/注意：
     *   **改不了可见性** —— `status` 只由 `publish()` 动。
     *   这样"能改内容"的人改完也不会让它上线（与文章同样的边界）。
     *   窗口（`starts_at` / `ends_at`）**可以改**：它只是"什么时候展示"，
     *   不是"要不要展示"，所以属于编辑范畴。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Announcement  $announcement  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  正文为空（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function update(Request $request, Announcement $announcement): JsonResponse
    {
        /*
         * 校验规则与新建**同一套**（`validated()`），只是全部可选 ——
         * 分成两套规则必然会漏掉其中一处（文章那边也是这么处理的）。
         */
        $data = $this->validated($request, partial: true);

        if (array_key_exists('title', $data)) {
            $announcement->title = $data['title'];
        }

        if (array_key_exists('body_html', $data)) {
            $body = Html::sanitize($data['body_html']);

            /*
             * 与 `store()` 同一条规矩：**改也不能改成空的**（见那边的注释）。
             * 编辑时更要注意 —— 先清空正文、打算稍后再补的用法是存在的，
             * 但那应该走"存草稿"而不是"把已发布的公告改空"。
             */
            if (Html::isEmpty($body)) {
                throw new ApiException(ErrorCode::SYS_VALIDATION, '公告正文不能为空');
            }

            $announcement->body_html = $body;
        }

        if (array_key_exists('level', $data)) {
            $announcement->level = $data['level'];
        }

        if (array_key_exists('starts_at', $data)) {
            $announcement->starts_at = $data['starts_at'];
        }

        if (array_key_exists('ends_at', $data)) {
            $announcement->ends_at = $data['ends_at'];
        }

        $announcement->save();
        $announcement->load('author:id,name');

        return ApiResponse::ok(['announcement' => $announcement->toPayload(withBody: true)]);
    }

    /**
     * 发布 / 撤稿。
     *
     * 用法：
     *   POST /api/v1/admin/announcements/3/publish   { publish: true }
     *   200 → data: { announcement: { … } }
     *
     * 路由权限：`notice.publish`
     *
     * 边界/注意：
     *   **发布前必须有一份正文** —— 否则官网上会出现一个只有标题的空公告。
     *   撤稿（`publish: false`）走同一接口，落到 `hidden`。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Content\Models\Announcement  $announcement  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  正文为空（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function publish(Request $request, Announcement $announcement): JsonResponse
    {
        $publish = $request->boolean('publish', true);

        if ($publish && Html::isEmpty($announcement->body_html)) {
            // 空公告挂到官网上，用户点进去只看到标题 —— 拦在这里
            throw new ApiException(ErrorCode::SYS_VALIDATION, '公告正文不能为空');
        }

        $announcement->status = $publish
            ? Announcement::STATUS_PUBLISHED
            : Announcement::STATUS_HIDDEN;
        $announcement->save();
        $announcement->load('author:id,name');

        return ApiResponse::ok(['announcement' => $announcement->toPayload(withBody: true)]);
    }

    /**
     * 删除公告（**软删**）。
     *
     * 用法：
     *   DELETE /api/v1/admin/announcements/3
     *   200 → data: {}
     *
     * 路由权限：`notice.delete`
     *
     * 边界/注意：
     *   软删而不是物理删 —— 公告发出去是**对外承诺**（"我们会在几点维护"），
     *   事后要能查"当时到底写了什么"。物理删掉就永久没了。
     *
     * @param  \App\Modules\Content\Models\Announcement  $announcement  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function destroy(Announcement $announcement): JsonResponse
    {
        $announcement->delete();

        return ApiResponse::ok();
    }

    /**
     * 校验并取入参（新建与编辑**共用一套规则**）。
     *
     * 边界/注意：
     *   1. `partial: true` 时全部字段变成"可选"（编辑用）——
     *      但 `body_html` 若给了就仍要非空，否则等于"把正文改成空的"。
     *   2. **`ends_at` 必须晚于 `starts_at`**（给了的话）——
     *      否则这条公告**永远不会展示**（窗口是空的），而运营会以为已经发好了。
     *      这种"静默不生效"最难查，所以在入口就拦掉。
     *   3. `status` **不在规则里**：传了会被忽略（走 `publish()`）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  bool  $partial  是否为编辑（全部可选）
     * @return array<string, mixed>  已校验数据
     *
     * @throws \Illuminate\Validation\ValidationException  校验失败
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'title' => [$required, 'string', 'max:200'],
            'body_html' => [$required, 'string', 'max:200000'],
            'level' => ['sometimes', 'string', 'in:'.implode(',', [
                Announcement::LEVEL_INFO,
                Announcement::LEVEL_WARNING,
                Announcement::LEVEL_CRITICAL,
            ])],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
        ], [
            // 中文提示：默认英文提示对运营没有用
            'ends_at.after_or_equal' => '结束时间不能早于开始时间，否则公告永远不会展示。',
        ]);
    }
}
