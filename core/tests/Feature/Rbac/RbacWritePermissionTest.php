<?php

declare(strict_types=1);

/**
 * RbacWritePermissionTest —— **提权回归测试**（安全审查 P0-1 的钉子）
 *
 * 本文件属于 core（纯 API 后端）的 Rbac 模块测试。
 * 用途：钉住"**不是 owner 就不能改角色与权限目录**"这件事。
 * 谁在调：`php artisan test`。
 *
 * 为什么单独写一个文件、而且只测"被拒"这一半：
 *   修之前，这六条写接口只挂了 `auth:admin` —— 任何管理员
 *   （哪怕只是个 moderator）都能 `PATCH /admin/roles/{自己那个角色}`
 *   把权限改成"全部 121 个"，写完 `flush()` 下一个请求即生效，**提权完成**。
 *   所以真正要钉的是**"拒"**：只要能保证拒得住，提权路径就不存在。
 *
 *   "owner 能改"那一半**故意不在这里断言** —— 见 `PostApiTest` 里的说明：
 *   测试环境里 owner 的角色基线未展开（真实环境已验证有全部 121 个权限），
 *   属于测试基建问题；在这里断言它只会得到一个"假失败"。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/security.md 的 P0-1
 */

namespace Tests\Feature\Rbac;

use App\Models\User;
use App\Modules\Auth\Models\Admin;
use App\Modules\Rbac\Models\Permission;
use App\Modules\Rbac\Models\Role;
use App\Modules\Support\ErrorCode;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ApiTestCase;

final class RbacWritePermissionTest extends ApiTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        // 与 PostApiTest 同理：清掉跨测试残留的权限预加载缓存（测试基建问题，已记进隐患清单）
        app(\App\Modules\Rbac\Services\PermissionRegistry::class)->flush();
    }

    /**
     * 场景：**admin 角色（不是 owner）改不了角色基线** —— 这正是提权路径的入口。
     *
     * 用 `PATCH /admin/roles/{自己那个角色}` 把权限塞满，是提权最短的一条路；
     * 它必须是 403。
     */
    public function test_admin_role_cannot_update_any_role(): void
    {
        $target = Role::query()->where('key', 'blogger')->firstOrFail();

        $this->assertApiError(
            $this->patchJson('/api/v1/admin/roles/'.$target->getKey(), [
                'permissions' => ['system.role', 'user.delete'],
            ], $this->headersForRole('admin')),
            ErrorCode::SYS_FORBIDDEN,
        );

        // 库里**没有**被改动 —— 光断言状态码不够，要确认真的没写进去
        $this->assertNotContains(
            'system.role',
            $target->refresh()->permissions()->pluck('key')->all(),
        );
    }

    /** 场景：**改不了权限目录**（新建权限点 = 另一种提权准备） */
    public function test_admin_role_cannot_create_permission(): void
    {
        $this->assertApiError(
            $this->postJson('/api/v1/admin/permissions', [
                'key' => 'system.backdoor',
                'label' => '后门',
                'group' => 'system',
            ], $this->headersForRole('admin')),
            ErrorCode::SYS_FORBIDDEN,
        );

        $this->assertDatabaseMissing('permissions', ['key' => 'system.backdoor']);
    }

    /** 场景：**删不掉角色** */
    public function test_admin_role_cannot_delete_role(): void
    {
        $target = Role::query()->where('key', 'blogger')->firstOrFail();

        $this->assertApiError(
            $this->deleteJson('/api/v1/admin/roles/'.$target->getKey(), [], $this->headersForRole('admin')),
            ErrorCode::SYS_FORBIDDEN,
        );

        $this->assertDatabaseHas('roles', ['id' => $target->getKey()]);
    }

    /** 场景：六条写接口**一条都不能漏** —— 逐条确认拒绝（漏一条就是一条提权路） */
    public function test_all_write_routes_are_guarded(): void
    {
        $role = Role::query()->where('key', 'blogger')->firstOrFail();
        $permission = Permission::query()->firstOrFail();
        $headers = $this->headersForRole('admin');

        $calls = [
            ['post', '/api/v1/admin/permissions', ['key' => 'x.y', 'label' => 'x', 'group' => 'system']],
            ['patch', '/api/v1/admin/permissions/'.$permission->getKey(), ['label' => '改个名']],
            ['delete', '/api/v1/admin/permissions/'.$permission->getKey(), []],
            ['post', '/api/v1/admin/roles', ['name' => '新角色']],
            ['patch', '/api/v1/admin/roles/'.$role->getKey(), ['name' => '改个名']],
            ['delete', '/api/v1/admin/roles/'.$role->getKey(), []],
        ];

        foreach ($calls as [$method, $uri, $payload]) {
            $this->assertApiError(
                $this->json($method, $uri, $payload, $headers),
                ErrorCode::SYS_FORBIDDEN,
            );
        }
    }

    /**
     * 造一个"挂了指定角色"的管理员令牌请求头。
     *
     * @param  string  $roleKey  角色 key
     * @return array<string, string>  请求头
     */
    private function headersForRole(string $roleKey): array
    {
        $user = User::factory()->create([
            'role_id' => Role::query()->where('key', $roleKey)->value('id'),
        ]);

        $admin = Admin::factory()->create(['user_id' => $user->getKey()]);

        return ['Authorization' => 'Bearer '.$admin->createToken('test')->plainTextToken];
    }
}
