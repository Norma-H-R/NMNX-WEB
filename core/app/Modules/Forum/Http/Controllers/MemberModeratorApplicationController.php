<?php

declare(strict_types=1);

/**
 * MemberModeratorApplicationController —— 提交版主申请（模块 11 Forum）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块。
 * 用途：官网 `/forum/moderator` 的表单提交上来后落库。
 * 谁在调：`routes/api.php` 的 `POST /api/v1/member/forum/moderator-applications`。
 *        前端调用点：`face/app/pages/forum/moderator.vue`（**此前是假提交**）。
 *
 * ## 这个接口修的是什么
 *
 *   那个页面上有完整表单（称呼、联系方式、想管的版块、经验、理由），
 *   但 `submit()` 只置了个 `sent = true` —— **填了一屏字，什么都不发生**。
 *   用户界面上还会显示"已提交"。这是最伤人的一类假功能。
 *
 * ## 与资格申请（`/member/trial-applications`）的**两处刻意不同**
 *
 *   1. **不做"重复提交就返回旧的"**：版主申请允许重复 ——
 *      被拒之后换个版块再申请是合理的。防刷靠"后台看得到全部历史"，
 *      不靠库层约束（堵死反而挡住正常用户）。
 *   2. **版块按 `slug` 收**（不是 id）：前端拿到的就是 slug
 *      （版块列表接口给的是 slug），让它先查 id 再提交是白费一趟。
 *      服务端负责把 slug 解析成 id 并**快照版块名**。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Http\Controllers;

use App\Models\User;
use App\Modules\Forum\Models\ForumBoard;
use App\Modules\Forum\Models\ModeratorApplication;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberModeratorApplicationController
{
    /**
     * 提交版主申请。
     *
     * 用法：
     *   POST /api/v1/member/forum/moderator-applications
     *   { name, contact, board_slug, experience?, reason }
     *   200 → data: { application: { … } }
     *
     * 路由权限：`auth:member`（登录即可 —— 申请是任何会员都能做的事）
     *
     * 边界/注意：
     *   1. **`status` / `reviewed_*` 不接受请求传入**（模型层也没放进 fillable）——
     *      否则申请人可以自己提交一条"已通过"；
     *   2. **版块找不到时不报错**：`board_id` 存 null、`board_name` 存原 slug ——
     *      申请本身仍然有意义（运营看得懂"他想管 xxx 版块"），
     *      而"版块不存在"多半是前端缓存了旧列表，不该因此拒掉整个申请。
     *      这比"422 版块不存在"更宽容，也更符合"申请是给人看的"这个事实；
     *   3. `reason` 至少 10 字（与前端校验一致）—— 一句话的申请没法评估。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'contact' => ['required', 'string', 'max:128'],
            'board_slug' => ['required', 'string', 'max:64'],
            'experience' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // 与前端一致：太短的理由没法评估
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'reason.min' => '申请理由至少写 10 个字，方便我们了解你的想法。',
        ]);

        /** @var User $user */
        $user = $request->user('member');

        // 版块：能解析就存 id + 真名，解析不到就留空（见边界第 2 条）
        $board = ForumBoard::query()->where('slug', $data['board_slug'])->first();

        $application = new ModeratorApplication;
        $application->user_id = $user->getKey();
        $application->name = $data['name'];
        $application->contact = $data['contact'];
        $application->board_id = $board?->getKey();
        $application->board_name = $board?->name ?? $data['board_slug'];
        $application->experience = $data['experience'] ?? null;
        $application->reason = $data['reason'];
        // status 用数据库默认值 pending —— **不接受请求传入**
        $application->save();

        // 刷新：status 是数据库默认值，create/save 后实例里没有它
        $application->refresh();

        return ApiResponse::ok(['application' => $application->toPayload()]);
    }
}
