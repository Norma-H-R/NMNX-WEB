<?php

declare(strict_types=1);

/**
 * UploadService —— 文件落盘 + 登记（模块 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：把"上传上来的文件"变成一行 `uploads` 记录 —— 落盘、判定类型、算哈希、登记。
 * 谁在调：`MemberUploadController`（会员上传附件），以后后台的素材上传也走它。
 *
 * ## 支持两个驱动，而且**业务代码不需要知道是哪个**
 *
 * 落到哪个盘由 `config('upload.disk')` 决定（`public` 本机 / `s3` 对象存储）。
 * 调用方既不传 disk、也不关心 —— 所以"以后引入对象存储"是一次**配置变更**，
 * 不是一次代码改造。记录里带着 `disk`，老文件照旧从原来的盘取得到。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     config/upload.php
 */

namespace App\Modules\Media\Services;

use App\Models\User;
use App\Modules\Media\Models\Upload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

final class UploadService
{
    /**
     * 保存一个上传文件并登记。
     *
     * 用法：
     *   $upload = $uploadService->store($request->file('file'), $request->user('member'));
     *   $upload->toPayload();   // ['id','kind','name','size','mime','url']
     *
     * 边界/注意：
     *   1. **先校验后落盘**：MIME 与大小由控制器按 `config/upload.php` 校验，
     *      走到这里就是可信的。这里**再做一次 kind 判定** ——
     *      kind 一律**由后端按 MIME 算**，不采用前端说的类型（它可能撒谎）。
     *   2. **同内容去重**：同一个人重复上传同一份文件（同一个 sha256）时，
     *      **直接复用已有记录**、不再落盘 —— 用户点两次上传不该占两份空间。
     *      去重的范围限定在**同一个人**：跨用户复用会让"删除自己的文件"影响别人。
     *   3. `sha256` 算的是**临时文件的内容**，落盘前就算好 ——
     *      算完再存，就不会出现"盘上有了、但没登记"的半截状态。
     *
     * @param  \Illuminate\Http\UploadedFile  $file  上传的文件
     * @param  \App\Models\User|null  $user  上传者（可空：系统/后台也能造文件）
     * @return \App\Modules\Media\Models\Upload  登记记录
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    大文件可以先不算 sha256（现在一律算，几十 MB 也能接受）
     */
    public function store(UploadedFile $file, ?User $user = null): Upload
    {
        $mime = (string) ($file->getMimeType() ?: 'application/octet-stream');
        $size = (int) ($file->getSize() ?: 0);
        $hash = hash_file('sha256', $file->getRealPath() ?: '') ?: null;

        // ① 去重：同一个人、同一份内容 → 直接复用（不重复占盘）
        if ($hash !== null) {
            $existing = Upload::query()
                ->where('user_id', $user?->getKey())
                ->where('sha256', $hash)
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        // ② 落盘（盘与目录都来自配置，业务代码不写死）
        $disk = (string) config('upload.disk', 'public');
        $prefix = trim((string) config('upload.prefix', 'uploads'), '/');
        $directory = $prefix.'/'.date('Y/m');

        /** @var \Illuminate\Filesystem\FilesystemAdapter $filesystem */
        $filesystem = Storage::disk($disk);
        $path = (string) $file->store($directory, $disk);

        // ③ 登记
        return Upload::query()->create([
            'user_id' => $user?->getKey(),
            'disk' => $disk,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $mime,
            // kind **由后端按 MIME 判定**，不用前端说的
            'kind' => Upload::kindFromMime($mime),
            'size' => $size,
            'sha256' => $hash,
            'meta' => $this->metaFor($filesystem, $path),
        ]);
    }

    /**
     * 收集驱动相关的补充信息。
     *
     * 边界/注意：
     *   现在只存对象的 ETag（对象存储用得上，本机盘没有就返回空数组）。
     *   **图片宽高之类的东西将来也放这里** —— 所以用 JSON 列而不是逐项加列：
     *   换驱动、加信息都不该动表结构。
     *
     * @param  \Illuminate\Filesystem\FilesystemAdapter  $filesystem  目标盘
     * @param  string  $path  盘内路径
     * @return array<string, mixed>  补充信息（可能为空）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    图片走 getimagesize 补 width/height（要先确认不是每张图都值得读一遍）
     */
    private function metaFor(mixed $filesystem, string $path): array
    {
        try {
            $etag = $filesystem->getMetadata($path)['etag'] ?? null;
        } catch (\Throwable) {
            // 取不到就算了 —— meta 是补充信息，不该因为它把上传整个搞失败
            $etag = null;
        }

        return $etag === null ? [] : ['etag' => $etag];
    }
}
