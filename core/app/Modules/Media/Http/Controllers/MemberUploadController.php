<?php

declare(strict_types=1);

/**
 * MemberUploadController —— 会员上传附件（模块 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：投稿时的封面、正文里的图片、附件 —— 前端先把文件传到这里拿到 `id` 与 `url`，
 *      再把附件列表随正文一起提交（`blog_attachments.upload_id` 指向本接口返回的 `id`）。
 * 谁在调：`routes/api.php` 的 `POST /api/v1/member/uploads`。
 *        前端调用点：`face/app/components/BlogEditor.vue`（它一直等着这个接口）。
 *
 * ## 两个校验细节（都不是随手写的）
 *
 *   1. **用 `mimetypes:` 而不是 `mimes:`** ——
 *      `mimes:png` 只看**扩展名**（把一个 `evil.php` 改名成 `.png` 就骗过去了），
 *      而 `mimetypes:image/png` 查的是**文件真实内容**。白名单也一样：宁可拒绝，
 *      也不让"看起来像图片的东西"进来。
 *   2. **上限读配置**（`config/upload.php` 的 `max_kb`）——
 *      不写死在规则里，是为了和 `php.ini` 的 `upload_max_filesize` 一起调。
 *      写死的话，改 PHP 配置时一定会漏掉这里。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     config/upload.php
 */

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Media\Services\UploadService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberUploadController
{
    /**
     * 构造。
     *
     * @param  \App\Modules\Media\Services\UploadService  $uploads  上传服务
     */
    public function __construct(private readonly UploadService $uploads) {}

    /**
     * 上传一个文件。
     *
     * 用法：
     *   POST /api/v1/member/uploads      （multipart，字段名 **file**）
     *   200 → data: { upload: { id, kind, name, size, mime, url } }
     *
     * 路由权限：`auth:member`（登录即可 —— 上传是会员的基本能力，不额外要权限点）
     *
     * 边界/注意：
     *   1. 请求字段名固定为 **`file`**（单个文件）。多文件由前端循环调用 ——
     *      一次传一个的好处是"其中一个失败不影响其它"，也便于显示逐个进度。
     *   2. 返回的 `id` 是**字符串**（前端附件列表里就按字符串存）——
     *      和 `BlogAttachment` 的出参保持一致，前端不用区分两种类型。
     *   3. 失败一律走 Laravel 的 422（校验）或统一异常体，前端只需 catch 一种形状。
     *
     * @param  \Illuminate\Http\Request  $request  请求（multipart，含 `file`）
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function store(Request $request): JsonResponse
    {
        $maxKb = (int) config('upload.max_kb', 20480);
        /** @var list<string> $mimes */
        $mimes = (array) config('upload.mimes', []);

        $request->validate(
            [
                'file' => ['required', 'file', 'max:'.$maxKb, 'mimetypes:'.implode(',', $mimes)],
            ],
            [
                // 自定义提示：默认英文提示对用户没用（"The file field must be a file of type…"）
                'file.required' => '没有收到文件。',
                'file.mimetypes' => '这个类型的文件不能上传。',
                'file.max' => '文件太大了，上限 '.round($maxKb / 1024).' MB。',
            ],
        );

        $upload = $this->uploads->store($request->file('file'), $request->user('member'));

        return ApiResponse::ok(['upload' => $upload->toPayload()]);
    }
}
