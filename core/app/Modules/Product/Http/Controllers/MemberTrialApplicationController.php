<?php

declare(strict_types=1);

/**
 * MemberTrialApplicationController —— 会员提交资格申请
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块。
 * 用途：官网 `/apply` 那张表提交上来之后落库。
 * 谁在调：`routes/api.php` 的 `POST /api/v1/member/trial-applications`。
 *        前端调用点：`face/app/pages/apply.vue`（此前是假提交）。
 *
 * ⚠️ **必须登录**（`auth:member`）：页面明确写了"没注册不能申请"——
 *    没有账号的人提交上来，运营连"他是谁"都不知道，处理不了。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     face/app/pages/apply.vue
 */

namespace App\Modules\Product\Http\Controllers;

use App\Models\User;
use App\Modules\Product\Models\TrialApplication;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MemberTrialApplicationController
{
    /**
     * 提交申请。
     *
     * 用法：
     *   POST /api/v1/member/trial-applications
     *   { name, phone, email, platform, scale?, kind, note? }
     *   200 → data: { application: { … }, duplicated: false }
     *
     * 路由权限：`auth:member`（登录即可 —— 申请是任何会员都能做的事）
     *
     * 边界/注意：
     *   1. **同一个人已有待处理申请时，不重复落库**，直接把那一条返回
     *      （`duplicated: true`）。理由：申请是"运营要联系他"的排队凭证，
     *      同一人排两个队只会让运营重复联系；而前端拿到 `duplicated` 也
     *      可以给出"你已经提交过了"的提示，比默默插一条更有用。
     *      注意**只挡待处理的** —— 上次被拒之后再申请是合理的。
     *   2. `status` / `reviewed_*` **不接受请求传入**（模型层也没放进 fillable）——
     *      否则申请人可以自己提交一条"已通过"。
     *   3. 联系信息按表单原样存，**不从账号补全** —— 页面已说明原因：
     *      要的是"能联系上他"的那个号，跟登录账号未必同一个。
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
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'phone' => ['required', 'string', 'max:32'],
            'email' => ['required', 'email', 'max:128'],
            'platform' => ['required', 'string', 'max:16'],
            'scale' => ['sometimes', 'nullable', 'string', 'max:32'],
            'kind' => ['required', 'in:'.TrialApplication::KIND_TEST.','.TrialApplication::KIND_WATCH],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        /** @var User $user */
        $user = $request->user('member');

        /*
         * ⚠️ `refresh()` 不能省：`status` 用的是**数据库默认值**（`pending`），
         *    `create()` 之后实例里并没有它 —— 库是对的，但**返回给前端的是空**。
         *    实测抓到的就是这个：提交接口返回 `status: ""`，
         *    而同一行在后台列表里是 `"status":"pending"`。
         *
         * （位置在下面，这里只是把原因写在最靠近的地方；实际调用见 create 之后。）
         */

        // 已经排着队了 → 不重复落库，把那条还给他（见边界第 1 条）
        $existing = TrialApplication::query()->pending()->where('user_id', $user->getKey())->first();

        if ($existing !== null) {
            return ApiResponse::ok([
                'application' => $existing->toPayload(),
                'duplicated' => true,
            ]);
        }

        $application = TrialApplication::query()->create([
            'user_id' => $user->getKey(),
            'name' => $data['name'],
            'phone' => $data['phone'],
            'email' => $data['email'],
            'platform' => $data['platform'],
            'scale' => $data['scale'] ?? '',
            'kind' => $data['kind'],
            'note' => $data['note'] ?? null,
            // status 用数据库默认值 pending —— **不接受请求传入**
        ]);

        // ⚠️ 必须刷新：`status` 是数据库默认值，`create()` 后实例里没有它（见上面的注释）
        $application->refresh();

        return ApiResponse::ok([
            'application' => $application->toPayload(),
            'duplicated' => false,
        ]);
    }
}
