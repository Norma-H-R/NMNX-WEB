<?php

declare(strict_types=1);

/**
 * MemberProfileController —— 个人空间装修（模块 07 Member）
 *
 * 本文件属于 core（纯 API 后端）的 Member 模块。
 * 用途：读写"顶图 / 头像 / 简介 / 主题色相" —— 官网 `/u/{id}` 那套装修。
 *       它此前存在 **localStorage** 里（换台机器就没了，别人也看不到）。
 * 谁在调：`routes/api.php` 的 `/api/v1/member/profile/decor`。
 *
 * ## ⚠️ 图片存的是 **URL**，不是 data URL
 *
 *   前端以前用 `FileReader` 把图转成 base64 直接存本地 ——
 *   那东西一条几十上百 KB。**绝不能照搬进数据库**：
 *     · 行变胖 → 每次查用户都拖着这几百 KB（而列表页一次查几十个用户）
 *     · 备份与主从复制跟着变大
 *   所以接真接口时要改成"**先上传拿 URL，再存 URL**"：
 *   上传走已有的 `POST /api/v1/member/uploads`（返回 `url`）。
 *
 *   本控制器**只存 URL 字符串**，不管文件本身 —— 文件在盘上 / 对象存储里。
 *
 * ## 色相的边界
 *
 *   `hue` 是色相环角度，合法范围 **0~359**。
 *   越界值在 CSS 里会被**静默忽略**（`hsl(400 …)` 不报错但也不生效），
 *   表现为"设了但看不出变化" —— 那种问题很难查，所以在入口就限制住。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     face/app/composables/useProfileDecor.ts
 */

namespace App\Modules\Member\Http\Controllers;

use App\Models\User;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberProfileController
{
    /**
     * 读我的装修。
     *
     * 用法：
     *   GET /api/v1/member/profile/decor
     *   200 → data: { banner, avatar, bio, hue }
     *
     * 边界/注意：
     *   `hue` 为 **null** 表示"没设过，请按用户 id 派生一个" ——
     *   这与"设成了 0（正红）"是两件事，所以不能用 0 当默认值。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user('member');

        return ApiResponse::ok($this->payloadOf($user));
    }

    /**
     * 改装修（**部分更新**）。
     *
     * 用法：
     *   PATCH /api/v1/member/profile/decor
     *   { banner?: 'https://…', avatar?: 'https://…', bio?: '…', hue?: 200 }
     *   200 → data: { …四项… }
     *
     * 边界/注意：
     *   1. **只改传了的字段** —— 没传的保持原值。理由：装修面板是分块保存的
     *      （换头像不该顺手把简介清空）；而且这与自媒体那个表单是同一个坑：
     *      "键不存在"与"传空串"含义不同，前者保持、后者清空；
     *   2. **URL 必须是我们自己的上传地址或 https** ——
     *      直接存一个任意的外链，会在页面上形成"服务端可控的跳转/加载"，
     *      而且外链随时会失效（表现为大量裂图）。这里只校验
     *      "协议是 http/https"，不强制同域（将来上对象存储/CDN 就是跨域）；
     *   3. `bio` 限 255 字（与列宽一致，超了会被数据库截断 —— 而 MySQL 严格模式下
     *      是直接报错，那种 500 对用户毫无意义，所以在入口拦掉）。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'banner' => ['sometimes', 'nullable', 'string', 'max:500', 'url'],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:500', 'url'],
            // 简介允许传空串（清空），所以**不加 nullable 之外的语义**
            'bio' => ['sometimes', 'string', 'max:255'],
            'hue' => ['sometimes', 'nullable', 'integer', 'between:0,359'],
        ], [
            'hue.between' => '色相要在 0 到 359 之间（越界的话浏览器会静默忽略，你也看不出变化）。',
            'banner.url' => '顶图地址必须是完整 URL（请先用上传接口传图，再把返回的地址填进来）。',
            'avatar.url' => '头像地址必须是完整 URL（请先用上传接口传图，再把返回的地址填进来）。',
        ]);

        /** @var User $user */
        $user = $request->user('member');

        // ① 图片：传 null 或空串都表示"清掉"
        if (array_key_exists('banner', $data)) {
            $user->banner_url = ($data['banner'] === null || $data['banner'] === '') ? null : $data['banner'];
        }

        if (array_key_exists('avatar', $data)) {
            $user->avatar_url = ($data['avatar'] === null || $data['avatar'] === '') ? null : $data['avatar'];
        }

        if (array_key_exists('bio', $data)) {
            $user->bio = $data['bio'];
        }

        if (array_key_exists('hue', $data)) {
            $user->hue = $data['hue'];
        }

        $user->save();

        return ApiResponse::ok($this->payloadOf($user));
    }

    /**
     * 装修的出参形状（与前端 `Decor` 契约逐字对齐）。
     *
     * ⚠️ 字段名用 `banner` / `avatar` 而不是表里的 `banner_url` / `avatar_url`：
     *    前端那个 composable 用的是前者，而**改数据层比改页面安全**
     *    （页面模板是别人写的，动了容易连带坏）。
     *
     * @param  \App\Models\User  $user  用户
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function payloadOf(User $user): array
    {
        return [
            'banner' => $user->banner_url,
            'avatar' => $user->avatar_url,
            'bio' => (string) ($user->bio ?? ''),
            // null 表示"没设过，前端按 id 派生"（见 show 的边界）
            'hue' => $user->hue === null ? null : (int) $user->hue,
        ];
    }
}
