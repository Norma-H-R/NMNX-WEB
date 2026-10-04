<?php

declare(strict_types=1);

/**
 * Upload —— 全站文件的**登记册**（一行 = 一个文件）
 *
 * 本文件属于 core（纯 API 后端）。
 * 用途：任何上传进来的文件先在这里登记，业务表（`blog_attachments`、封面、产品图…）
 *      引用 `uploads.id` 就能知道"这份文件在哪、是什么、多大"。
 * 谁在调：`UploadService`（写入）、各模块的出参整形（读取 URL）。
 *
 * ## 这个模型最要紧的一件事：`url()` 是**算出来的**，不是存出来的
 *
 * 库里只存 `disk` + `path`（"在哪个盘、盘里的什么路径"）。
 * 对外 URL 由 `url()` 按**当前配置**实时算 —— 这是"本地存储 → 对象存储"能平滑切换的关键：
 *
 *   | 情况 | 库里存 | 对外给的 URL |
 *   |---|---|---|
 *   | 存在本机 public 盘 | disk=public, path=uploads/2026/10/a.png | {APP_URL}/storage/uploads/… |
 *   | 存在对象存储 | disk=s3, path=uploads/2026/10/a.png | {CDN 或 bucket 域名}/uploads/… |
 *
 * **换存储只影响新文件** —— 老文件带着自己的 `disk`，`url()` 照旧能从原来的盘取到。
 * 所以切 CDN 不用改数据、不用搬文件。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     config/upload.php
 */

namespace App\Modules\Media\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

final class Upload extends Model
{
    use SoftDeletes;

    /** 展示类型：图片 */
    public const KIND_IMAGE = 'image';

    /** 展示类型：音频 */
    public const KIND_AUDIO = 'audio';

    /** 展示类型：视频 */
    public const KIND_VIDEO = 'video';

    /** 展示类型：文档 */
    public const KIND_DOC = 'doc';

    /** 展示类型：表格 */
    public const KIND_SHEET = 'sheet';

    /** 展示类型：PDF */
    public const KIND_PDF = 'pdf';

    /** 展示类型：认不出来的（**给下载，不给内联展示**） */
    public const KIND_OTHER = 'other';

    /**
     * 按 MIME 判定展示类型。
     *
     * 用法：
     *   Upload::kindFromMime('image/webp');               // 'image'
     *   Upload::kindFromMime('application/pdf');          // 'pdf'
     *   Upload::kindFromMime('application/x-msdownload'); // 'other'
     *
     * 边界/注意：
     *   1. **判不出来一律归 `other`**（给下载），绝不"猜成图片" ——
     *      猜错等于把一个 HTML 文件当图片铺进页面（那就是自我 XSS）。
     *   2. ⚠️ 取值必须与 `BlogAttachment::KIND_*` **完全一致** ——
     *      前端同一个卡片组件要同时渲染两者。两边各写一份是**有意的权宜**：
     *      更干净的做法是把这段挪到本模块、让 `BlogAttachment::kindFromMime()`
     *      委托过来（Blog → Media 的依赖方向才对）。**已记为待办**，没顺手改是因为
     *      Blog 那边我还没通读，改别人没读过的文件已经栽过三次。
     *
     * @param  string  $mime  MIME 原文
     * @return string  展示类型常量
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    把 `BlogAttachment::kindFromMime()` 改为委托到本方法，消掉重复
     */
    public static function kindFromMime(string $mime): string
    {
        $mime = strtolower(trim($mime));

        return match (true) {
            str_starts_with($mime, 'image/') => self::KIND_IMAGE,
            str_starts_with($mime, 'audio/') => self::KIND_AUDIO,
            str_starts_with($mime, 'video/') => self::KIND_VIDEO,
            $mime === 'application/pdf' => self::KIND_PDF,
            str_contains($mime, 'spreadsheet') || str_contains($mime, 'excel') => self::KIND_SHEET,
            str_contains($mime, 'word') || str_contains($mime, 'text/plain') => self::KIND_DOC,
            default => self::KIND_OTHER,
        };
    }

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `user_id` 之外的任何"归属"字段**：登记册是**可信写入方**（服务层）才写的，
     *    不该让请求直接决定"这个文件在哪个盘" —— 那等于让调用方指定运行环境。
     *    `disk` 出现在这里是因为服务层按配置填它；控制器**不要**透传请求里的 disk。
     *
     * @var list<string>
     */
    protected $fillable = ['user_id', 'disk', 'path', 'original_name', 'mime', 'kind', 'size', 'sha256', 'meta'];

    /**
     * 取字段的类型转换表。
     *
     * @return array<string, string>  字段 => cast 规则
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'size' => 'integer',
        ];
    }

    /**
     * 上传者（可空 —— 系统/后台也能造文件）。
     *
     * @return BelongsTo<User, $this>  上传者
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * 取这个文件的对外 URL（**按当前配置实时算**）。
     *
     * 用法：
     *   $upload->url();     // 本机 public 盘 → http://站点/storage/uploads/…；s3 → 桶域名/uploads/…
     *
     * 边界/注意：
     *   1. **用 `Storage::disk($this->disk)`**，不是默认盘 —— 一定要用**文件自己那个盘**，
     *      否则切了默认盘之后，老文件会算出错误地址。
     *   2. 盘上文件真的不在了（比如手工删过）时 `url()` 仍会返回一个字符串，
     *      它只是拼地址、不检查存在性。要判断存在请用 `exists()`。
     *
     * @return string  对外可访问地址（**不保证文件真实存在**）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function url(): string
    {
        return Storage::disk($this->disk)->url($this->path);
    }

    /**
     * 文件是否真的还在盘上。
     *
     * 用法：
     *   if (! $upload->exists()) { /* 盘上没了，考虑标记失效 *\/ }
     *
     * 边界/注意：
     *   每个文件会各查一次盘 —— **不要放进列表循环里**（S3 上一次 `exists` 就是一次网络请求，
     *   一屏 20 个附件就是 20 次）。列表里直接用 `url()` 即可。
     *
     * @return bool  在盘上返回 true
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function exists(): bool
    {
        return Storage::disk($this->disk)->exists($this->path);
    }

    /**
     * 出参整形（对外结构统一从这里出，避免各控制器各写一份）。
     *
     * @param  bool  $withUrl  是否带上 URL（默认带；列表里若不需要可传 false）
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toPayload(bool $withUrl = true): array
    {
        $payload = [
            'id' => (string) $this->getKey(),
            'kind' => $this->kind,
            'name' => $this->original_name,
            'size' => $this->size,
            'mime' => $this->mime,
        ];

        if ($withUrl) {
            $payload['url'] = $this->url();
        }

        return $payload;
    }
}
