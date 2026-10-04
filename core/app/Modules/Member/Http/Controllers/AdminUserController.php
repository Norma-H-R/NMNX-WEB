<?php

declare(strict_types=1);

/**
 * AdminUserController —— 后台的**用户读取**（统筹盘点里缺口 #1 的前半）
 *
 * 本文件属于 core（纯 API 后端）的 Member 模块。
 * 用途：给后台 `admin/` 的「用户管理」页（列表）与「用户详情」抽屉供数 ——
 *      这两个页面此前**完全停在 `mock/users.ts`**：`users` 表早在库里、
 *      权限体系也是真的，唯独没有任何后台读取入口。
 * 谁在调：`routes/api.php` 的 `/api/v1/admin/users` 与 `/users/{user}`。
 *
 * ⚠️ **本文件刻意只做"读"，不包含任何写操作**（改身份 / 配权限 / 封禁都不在这里）。
 *    原因不是偷懒：写这件事里**"给他人授予权限"是提权最敏感的入口**，
 *    而全项目至今**没有任何写 `user_permissions` 的代码**（见 `docs/security.md` 的 P1-3）。
 *    照 `user.*` 的权限点设计，它至少要同时满足：
 *      · 路由挂 `user.role` / `user.permission` 这类**独立**的键（不能和 `user.edit` 混用）；
 *      · **不许改自己的角色**、**不许改 owner**（否则等于自己给自己发超管）；
 *      · 在服务层再校验一次"调用者够不够格动这个角色"，而不是只靠路由中间件。
 *    这些要专门做一轮，不适合顺手写进这里。
 *
 * ⚠️ **权限点刻意分两个**（照着 `RbacSeeder` 的语义，不是我随手挑的）：
 *      `user.read`   → 只给**列表**（浏览用户）
 *      `user.detail` → 才给**详情**（"查看完整资料与业务数据"）
 *    详情里有邮箱、手机、授权、活动轨迹 —— 比列表敏感一档，不该一个键通吃。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/coordination.md（统筹盘点：缺口 #1）
 * @todo    写接口（改身份 / 配权限 / 封禁 / 禁言）—— 单独一轮，含提权防护
 */

namespace App\Modules\Member\Http\Controllers;

use App\Models\User;
use App\Modules\Rbac\Services\PermissionRegistry;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminUserController
{
    /** 列表每页上限（不许 `?per_page=100000` 把库拖死） */
    private const MAX_PER_PAGE = 50;

    /**
     * 用户列表。
     *
     * 用法：
     *   GET /api/v1/admin/users?keyword=张&role=blogger&status=active&page=1&per_page=20
     *   200 → data: { total, page, per_page, items: [ …用户… ] }
     *
     * 路由权限：`user.read`
     *
     * 边界/注意：
     *   1. `keyword` 同时匹配**昵称 / 邮箱 / 公开 ID** —— 后台找人时手上可能只有其中任一个，
     *      分成三个参数只会让人猜该填哪个。
     *   2. 列表**不带**手机号（那是详情才给的）—— 一屏 20 条手机号没必要，
     *      真要看的人去点详情（他有 `user.detail` 才行）。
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
        $keyword = trim($request->string('keyword')->toString());
        $roleKey = $request->string('role')->toString();
        $status = $request->string('status')->toString();

        $query = User::query()->with('role:id,key,name,tone');

        if ($keyword !== '') {
            $query->where(function (Builder $inner) use ($keyword): void {
                $inner->where('name', 'like', '%'.$keyword.'%')
                    ->orWhere('email', 'like', '%'.$keyword.'%')
                    ->orWhere('public_id', 'like', '%'.$keyword.'%');
            });
        }

        if ($roleKey !== '') {
            // 按角色的 key 过滤（前端传的是 key，不是 id —— 它自己也不知道 id）
            $query->whereHas('role', fn (Builder $inner) => $inner->where('key', $roleKey));
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        $total = (clone $query)->count();

        $users = $query->orderByDesc('id')
            ->forPage((int) $request->integer('page', 1), $perPage)
            ->get();

        return ApiResponse::ok([
            'total' => $total,
            'page' => (int) $request->integer('page', 1),
            'per_page' => $perPage,
            'items' => $users->map(fn (User $user): array => $this->presentListItem($user))->all(),
        ]);
    }

    /**
     * 用户详情（含完整资料与业务数据）。
     *
     * 用法：
     *   GET /api/v1/admin/users/17
     *   200 → data: { …列表字段…, phone, bio, permissions[], licenses[], activity[] }
     *
     * 路由权限：`user.detail`
     *
     * 边界/注意：
     *   1. **`licenses` 与 `activity` 现在恒为空数组** —— 不是忘了写：
     *      · 授权明细要么等 License 模块（03）落地，要么把产品授权的字段与前端契约对齐后再接；
     *      · 活动轨迹要么等审计模块（05）落地。
     *      **宁可返回空数组，也不按 id 编造授权码和 IP** —— 后台看到假数据是最糟的情况，
     *      它会让人以为"这个人真的有这张授权"。
     *   2. `permissions` 给的是**生效权限**（角色基线 ± 个人增减，走预加载层算），
     *      和 `/me/permissions` 是同一个来源 —— 后台看到的必须和"他实际能做什么"一致。
     *
     * @param  \App\Models\User  $user  用户（路由模型绑定）
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  找不到（404）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    licenses / activity 待 License、Audit 模块落地后接上
     */
    public function show(User $user): JsonResponse
    {
        $registry = app(PermissionRegistry::class);

        return ApiResponse::ok([
            ...$this->presentListItem($user),
            'phone' => (string) ($user->getAttribute('phone') ?? ''),
            'bio' => (string) ($user->getAttribute('bio') ?? ''),
            'permissions' => $registry->permissionsOf($user),
            'licenses' => [],
            'activity' => [],
        ]);
    }

    /**
     * 整理列表用的用户结构。
     *
     * 边界/注意：
     *   1. **对外字段名用 snake_case**（`public_id` / `last_seen_at`）——
     *      与 `/admin/posts`、`/admin/roles` 一致；前端那套 camelCase 由它的数据层映射。
     *   2. `nickname` 取自 `users.name`：库里叫 `name`，前端契约叫 `nickname` ✓
     *      —— 这层映射放在后端出口，页面就不用记两套名字。
     *   3. `status` 用 `->value ?? (string)` 取：好兼容"有枚举 cast"和"就是字符串"两种情况，
     *      不让一个可选 cast 把接口打成 500。
     *
     * @param  \App\Models\User  $user  用户
     * @return array<string, mixed>  对外结构
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function presentListItem(User $user): array
    {
        $status = $user->getAttribute('status');

        return [
            'id' => $user->getKey(),
            'public_id' => $user->public_id,
            'nickname' => $user->name,
            'email' => (string) ($user->email ?? ''),
            // 角色给 **key**（前端自己拿 /admin/roles 的结果渲染名字与配色，不必后端重复给）
            'role' => $user->role?->key,
            'role_id' => $user->role_id,
            'status' => $status instanceof \BackedEnum ? $status->value : (string) $status,
            'registered_at' => $user->created_at?->toIso8601String(),
            // 库里这列叫 last_login_at：对外沿用契约里的名字
            'last_seen_at' => $user->getAttribute('last_login_at'),
        ];
    }
}
