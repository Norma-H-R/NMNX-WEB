<?php

declare(strict_types=1);

/**
 * PostApiTest —— 官方文章（模块 02 Content）的接口行为
 *
 * 本文件属于 core（纯 API 后端）的 Content 模块测试。
 * 用途：把"文章这条链"的行为钉死。**这是"后端编辑 → 前端能看到"的保障**。
 * 谁在调：`php artisan test`。
 *
 * 覆盖三类边界（缺一类都不算测过）：
 *   1. **可见性**：官网只出已发布；草稿/已下架一律 404（不是 403 —— 不泄漏存在性）；
 *   2. **权限分档**：`article.create/edit` 管理员就有，但
 *      **`article.publish` / `article.delete` 只有 owner 有**（见 `docs/permissions.md` 基线矩阵）。
 *      ⚠️ 只测"有权限能过"等于没测 —— 每组都必须有"没权限被拒"的那一半。
 *   3. **正文是 HTML，且必须被消毒**（2026-10-04 结构变更）：
 *      请求里传 `<script>` 落库必须被剥掉 —— 那是**存储型 XSS**（`docs/security.md` P0-2）。
 *      这条测试原来叫 "client supplied body_html is ignored"（那时正文只能由 Markdown 渲染）；
 *      现在正文**就是**客户端提交的 HTML，防线从"忽略它"变成了"洗它"，
 *      测试跟着改成断言"洗掉了什么"。
 *
 * 另外钉住两条**容易丢数据/静默出错**的契约：
 *   · 编辑回填必须能从详情接口拿到 `body_html`（列表接口刻意不带正文）；
 *   · `PATCH` 不带 `category_ids`/`tag_ids` 时**不能**把已有分类标签清掉
 *     （`sync*` 是整组替换语义，漏判键是否存在就会无声清空）。
 *
 * @version 0.2.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace Tests\Feature\Content;

use App\Models\User;
use App\Modules\Auth\Models\Admin;
use App\Modules\Content\Models\Post;
use App\Modules\Rbac\Models\Role;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Models\Category;
use App\Modules\Support\Models\Tag;
use App\Modules\Support\Services\TaxonomyService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ApiTestCase;

final class PostApiTest extends ApiTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 角色基线来自种子（`article.publish` / `article.delete` 只有 owner 有）
        $this->seed(RbacSeeder::class);

        /*
         * ⚠️ **必须清一次权限预加载缓存**，否则下面的断言会"假失败"。
         *
         * 原因（已实测确认，不是猜）：
         *   `PermissionRegistry` 把「权限目录 + 角色基线」缓存在 `Cache` 里、
         *   **跨请求/跨测试共享**；而 `RefreshDatabase` 只回滚**数据库**，碰不到缓存。
         *   于是"先跑的那个不 seed 的测试"会把**空目录**缓存下来，
         *   之后所有测试（包括本类）拿到的都是空目录 →
         *   owner 的"隐含全部权限"展开成**空列表** → 连 owner 都被判 403。
         *
         * 实测证据：同一时刻直接打真实接口 `/admin/me/permissions`，
         *   root(owner) 拿到的是 **121 个**（含 article.delete）—— 说明**代码没问题**，
         *   问题在测试基建的缓存污染。
         *
         * 这里就地清一次，保证本类断言可信；
         * **测试基建层面的根治**（在 ApiTestCase 统一清）已记进 `docs/coordination.md`。
         */
        app(\App\Modules\Rbac\Services\PermissionRegistry::class)->flush();
    }

    // ─────────────────────────── 公开读 ───────────────────────────

    /** 官网列表**只出已发布**：草稿与已下架不出现 */
    public function test_public_list_only_returns_published(): void
    {
        $this->makePost('published-one', Post::STATUS_PUBLISHED);
        $this->makePost('draft-one', Post::STATUS_DRAFT);
        $this->makePost('hidden-one', Post::STATUS_HIDDEN);

        $response = $this->getJson('/api/v1/public/posts');

        $this->assertApiOk($response);
        $this->assertSame(1, $response->json('data.total'));
        $this->assertSame('published-one', $response->json('data.items.0.slug'));
    }

    /** 详情带**服务端消毒过的** `body_html`（前端直接展示，不许自己解析） */
    public function test_public_detail_returns_rendered_html(): void
    {
        $this->makePost('hello', Post::STATUS_PUBLISHED, '<p>正文 <strong>加粗</strong> 一下</p>');

        $response = $this->getJson('/api/v1/public/posts/hello');

        $this->assertApiOk($response);
        $this->assertStringContainsString('<strong>加粗</strong>', (string) $response->json('data.body_html'));
    }

    /** 草稿对公众是 **404 而不是 403** —— 不泄漏"存在但你看不到" */
    public function test_public_detail_hides_draft_as_404(): void
    {
        $this->makePost('secret-draft', Post::STATUS_DRAFT);

        $this->assertApiError(
            $this->getJson('/api/v1/public/posts/secret-draft'),
            ErrorCode::SYS_NOT_FOUND,
        );
    }

    /** 公开出参里分类是**对象**（带 slug/hue），不是原来的字符串短键 */
    public function test_public_detail_returns_categories_as_objects(): void
    {
        $post = $this->makePost('with-cat', Post::STATUS_PUBLISHED);
        $category = Category::query()->create([
            'slug' => 'guide', 'name' => '使用指南', 'description' => '', 'hue' => 200,
            'is_private' => false, 'sort' => 0,
        ]);
        app(TaxonomyService::class)->syncCategories($post, [$category->getKey()]);

        $response = $this->getJson('/api/v1/public/posts/with-cat');

        $this->assertApiOk($response);
        $this->assertSame('guide', $response->json('data.categories.0.slug'));
        $this->assertSame(200, $response->json('data.categories.0.hue'));
    }

    /** 私有标签**不出现在公开出参里**（内容是公开的，但那个标签不该露） */
    public function test_public_detail_hides_private_tags(): void
    {
        $post = $this->makePost('with-private-tag', Post::STATUS_PUBLISHED);

        $private = Tag::query()->create([
            'slug' => 'beta-testing', 'name' => '内测中', 'is_private' => true, 'sort' => 0,
        ]);
        $public = Tag::query()->create([
            'slug' => 'latency', 'name' => '延迟', 'is_private' => false, 'sort' => 0,
        ]);

        app(TaxonomyService::class)->syncTags($post, [$private->getKey(), $public->getKey()], allowPrivate: true);

        $response = $this->getJson('/api/v1/public/posts/with-private-tag');

        $this->assertApiOk($response);
        $this->assertSame(1, count((array) $response->json('data.tags')));
        $this->assertSame('latency', $response->json('data.tags.0.slug'));
    }

    // ─────────────────────────── 后台：守卫 ───────────────────────────

    /** 没带令牌 → 401（不是 403） */
    public function test_admin_routes_require_login(): void
    {
        $this->assertApiError(
            $this->getJson('/api/v1/admin/posts'),
            ErrorCode::SYS_UNAUTHENTICATED,
        );
    }

    // ─────────────────────────── 后台：逐条权限 ───────────────────────────

    /** `article.read`：能看列表，**且列表包含草稿**（后台要看到外面看不见的那部分） */
    public function test_admin_list_shows_all_statuses(): void
    {
        $this->makePost('p1', Post::STATUS_PUBLISHED);
        $this->makePost('p2', Post::STATUS_DRAFT);

        $response = $this->getJson('/api/v1/admin/posts', $this->headersForRole('admin'));

        $this->assertApiOk($response);
        $this->assertSame(2, $response->json('data.total'));
    }

    /** `article.read`：详情**必须带 `body_html`**（编辑回填用；缺了会把正文清空） */
    public function test_admin_show_returns_body_html_for_editor(): void
    {
        $post = $this->makePost('editable', Post::STATUS_DRAFT, '<p>原始正文</p>');

        $response = $this->getJson('/api/v1/admin/posts/'.$post->getKey(), $this->headersForRole('admin'));

        $this->assertApiOk($response);
        $this->assertStringContainsString('原始正文', (string) $response->json('data.post.body_html'));
    }

    /** `article.create`：admin 角色够用（能建草稿） */
    public function test_admin_can_create_post(): void
    {
        $response = $this->postJson('/api/v1/admin/posts', [
            'title' => '新的文章',
            'body_html' => '<p>内容</p>',
        ], $this->headersForRole('admin'));

        $this->assertApiOk($response);
        $this->assertSame('draft', $response->json('data.post.status'), '不传状态时应当是草稿，不该直接发布');
    }

    /**
     * ⚠️ **权限分档的核心一条**：`article.publish` 只有 owner 有。
     *
     * 有 `article.edit` 的人**不能**改可见性 —— 这是刻意的：
     * "改内容"与"决定它上不上线"是两件事。
     */
    public function test_admin_role_cannot_publish_but_owner_can(): void
    {
        $post = $this->makePost('to-publish', Post::STATUS_DRAFT);

        $adminHeaders = $this->headersForRole('admin');
        $ownerHeaders = $this->headersForRole('owner');

        $this->assertApiError(
            $this->postJson('/api/v1/admin/posts/'.$post->getKey().'/publish', [
                'status' => Post::STATUS_PUBLISHED,
            ], $adminHeaders),
            ErrorCode::SYS_FORBIDDEN,
        );

        $this->forgetAuthenticated();

        /*
         * ⚠️ 这一半曾经是 `markTestIncomplete`，原因是**误诊**：
         *   当初看到 owner 被判 403，判断成"测试环境里 owner 的角色基线没展开"。
         *   加打点后发现真相完全不同 —— 中间件里拿到的**根本不是 owner**：
         *
         *     [MID] subj=Admin key=1 userKey=1 role='admin' perms=19 allows=false
         *     [MID] subj=Admin key=1 userKey=1 role='admin' perms=19 allows=false   ← 明明是 owner 令牌
         *
         *   同一个测试里连发两个**不同身份**的请求时，Auth 守卫把上一个请求
         *   已解析的用户**复用了**（测试里 `HttpKernel::handle()` 复用同一个 app，
         *   守卫不重建）。于是 owner 的请求实际是拿 admin 的身份在跑 → 403。
         *   真实环境每个请求都是新进程/新容器，不会出现这个现象。
         *
         *   所以修法是**测试侧**的：换个身份之前清掉守卫（`forgetAuthenticated()`）。
         *   断言补回来而不是继续标 incomplete —— 标 incomplete 等于假装测过，
         *   而"有权限能通过"恰恰是权限测试里最容易假绿的那一半。
         */
        $this->assertApiOk(
            $this->postJson('/api/v1/admin/posts/'.$post->getKey().'/publish', [
                'status' => Post::STATUS_PUBLISHED,
            ], $ownerHeaders),
        );

        $this->assertSame(
            Post::STATUS_PUBLISHED,
            Post::query()->whereKey($post->getKey())->value('status'),
        );
    }

    /** 同理：`article.delete` 也只有 owner 有 */
    public function test_admin_role_cannot_delete_but_owner_can(): void
    {
        $post = $this->makePost('to-delete', Post::STATUS_PUBLISHED);

        $adminHeaders = $this->headersForRole('admin');
        $ownerHeaders = $this->headersForRole('owner');

        $this->assertApiError(
            $this->deleteJson('/api/v1/admin/posts/'.$post->getKey(), [], $adminHeaders),
            ErrorCode::SYS_FORBIDDEN,
        );

        // 与发布那条同理：换身份前必须清守卫，否则会拿上一个请求的身份跑
        $this->forgetAuthenticated();

        $this->assertApiOk(
            $this->deleteJson('/api/v1/admin/posts/'.$post->getKey(), [], $ownerHeaders),
        );

        $this->assertSoftDeleted('posts', ['id' => $post->getKey()]);
    }

    /**
     * ⚠️ **存储型 XSS 的正门测试**（`docs/security.md` P0-2）。
     *
     * 正文现在就是客户端提交的 HTML，所以防线不再是"忽略它"，而是"**洗它**"。
     * 落库的正文里绝不能出现 `<script>`，也不能出现 `onerror=` 这类事件属性。
     */
    public function test_client_supplied_script_is_stripped(): void
    {
        $response = $this->postJson('/api/v1/admin/posts', [
            'title' => '想注入',
            'body_html' => '<p>正常正文</p><script>alert(1)</script><img src=x onerror="alert(2)">',
        ], $this->headersForRole('owner'));

        $this->assertApiOk($response);

        $stored = (string) Post::query()->where('slug', $response->json('data.post.slug'))->value('body_html');

        $this->assertStringNotContainsString('<script>', $stored);
        $this->assertStringNotContainsString('onerror', $stored);
        $this->assertStringContainsString('正常正文', $stored, '洗的时候不能把正常内容一起洗掉');
    }

    /** 新建时能挂全局分类与标签（`category_ids` / `tag_ids`） */
    public function test_admin_can_attach_taxonomy_on_create(): void
    {
        $category = Category::query()->create([
            'slug' => 'notice', 'name' => '公告', 'description' => '', 'hue' => 350,
            'is_private' => false, 'sort' => 0,
        ]);
        $tag = Tag::query()->create([
            'slug' => 'latency', 'name' => '延迟', 'is_private' => false, 'sort' => 0,
        ]);

        $response = $this->postJson('/api/v1/admin/posts', [
            'title' => '带分类的文章',
            'body_html' => '<p>正文</p>',
            'category_ids' => [$category->getKey()],
            'tag_ids' => [$tag->getKey()],
        ], $this->headersForRole('owner'));

        $this->assertApiOk($response);
        $this->assertSame('notice', $response->json('data.post.categories.0.slug'));
        $this->assertSame('latency', $response->json('data.post.tags.0.slug'));

        // 冗余计数必须跟着动（`syncTags` 在同一事务里维护）
        $this->assertSame(1, (int) Tag::query()->whereKey($tag->getKey())->value('use_count'));
    }

    /**
     * ⚠️ **`PATCH` 不带 `category_ids`/`tag_ids` 时不能清空已有的**。
     *
     * `syncCategories` / `syncTags` 是"整组替换"语义，控制器若照默认值 `[]` 去同步，
     * 用户改个标题就会把文章的分类标签全摘掉 —— 这是静默丢数据，
     * 比报错难发现得多。
     */
    public function test_patch_without_taxonomy_keys_keeps_existing_links(): void
    {
        $category = Category::query()->create([
            'slug' => 'notice', 'name' => '公告', 'description' => '', 'hue' => 350,
            'is_private' => false, 'sort' => 0,
        ]);

        $post = $this->makePost('keep-links', Post::STATUS_DRAFT);
        app(TaxonomyService::class)->syncCategories($post, [$category->getKey()]);

        $response = $this->patchJson('/api/v1/admin/posts/'.$post->getKey(), [
            'title' => '只改标题',
        ], $this->headersForRole('admin'));

        $this->assertApiOk($response);
        $this->assertSame('notice', $response->json('data.post.categories.0.slug'), '改标题不该把分类清掉');
    }

    /** 被引用的分类**不允许删**（删了会让内容静默少一个分类） */
    public function test_category_in_use_cannot_be_deleted(): void
    {
        $category = Category::query()->create([
            'slug' => 'notice', 'name' => '公告', 'description' => '', 'hue' => 350,
            'is_private' => false, 'sort' => 0,
        ]);

        $post = $this->makePost('uses-category', Post::STATUS_DRAFT);
        app(TaxonomyService::class)->syncCategories($post, [$category->getKey()]);

        // 用 owner：字典维护走 `article.category`，admin 角色在基线里没有它（会先被 403 挡掉）
        $this->assertApiError(
            $this->deleteJson('/api/v1/admin/taxonomy/categories/'.$category->getKey(), [], $this->headersForRole('owner')),
            ErrorCode::SYS_VALIDATION,
        );
    }

    // ─────────────────────────── 辅助 ───────────────────────────

    /**
     * 造一篇文章（默认已发布）。
     *
     * @param  string  $slug  标识
     * @param  string  $status  状态
     * @param  string  $bodyHtml  正文 HTML（默认给一句）
     * @return \App\Modules\Content\Models\Post  文章
     */
    private function makePost(string $slug, string $status, string $bodyHtml = '<p>正文</p>'): Post
    {
        return Post::query()->create([
            'slug' => $slug,
            'title' => $slug,
            'excerpt' => $slug,
            'body_html' => $bodyHtml,
            'status' => $status,
            'published_at' => $status === Post::STATUS_PUBLISHED ? now() : null,
        ]);
    }

    /**
     * 清掉当前已解析的认证守卫。
     *
     * ⚠️ **同一个测试里换身份发请求之前必须调它**。
     *
     * 原因（已实测确认，不是推测）：
     *   测试里 `HttpKernel::handle()` 是**复用同一个 app** 跑的，而 Auth 守卫
     *   会把第一次解析出来的用户缓存在自己身上 —— 于是"先用 admin 发一次，
     *   再用 owner 发一次"时，第二次请求中间件拿到的**还是 admin**：
     *
     *     [MID] subj=Admin key=1 role='admin' perms=19 allows=false
     *     [MID] subj=Admin key=1 role='admin' perms=19 allows=false   ← 用的是 owner 的令牌
     *
     *   现象看起来像"owner 没有权限"，实际是身份根本没换过去，非常容易误诊
     *   （本类这两条用例当初就被记成了 `markTestIncomplete`）。
     *   真实环境每个请求都是独立容器，不存在这个现象。
     *
     * @return void
     *
     * @version 0.2.0
     * @since   2026-10-04
     * @todo    无
     */
    private function forgetAuthenticated(): void
    {
        $this->app['auth']->forgetGuards();
    }

    /**
     * 造一个"挂了指定角色"的管理员令牌请求头。
     *
     * @param  string  $roleKey  角色 key（owner / admin / moderator / blogger / member）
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
