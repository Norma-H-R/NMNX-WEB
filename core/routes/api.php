<?php

declare(strict_types=1);

use App\Modules\Audit\Http\Controllers\AdminAuditController;
use App\Modules\Auth\Http\Controllers\AdminAccountController;
use App\Modules\Auth\Http\Controllers\AdminAuthController;
use App\Modules\Blog\Http\Controllers\AdminBlogController;
use App\Modules\Blog\Http\Controllers\CommentController;
use App\Modules\Blog\Http\Controllers\MemberBlogController;
use App\Modules\Blog\Http\Controllers\PublicAuthorController;
use App\Modules\Blog\Http\Controllers\PublicBlogController;
use App\Modules\Client\Http\Controllers\AdminClientMonitorController;
use App\Modules\Client\Http\Controllers\ClientReportController;
use App\Modules\Client\Http\Controllers\ClientVerifyController;
use App\Modules\Content\Http\Controllers\AdminAnnouncementController;
use App\Modules\Content\Http\Controllers\AdminMomentController;
use App\Modules\Content\Http\Controllers\AdminPostController;
use App\Modules\Content\Http\Controllers\PublicAnnouncementController;
use App\Modules\Content\Http\Controllers\PublicMomentController;
use App\Modules\Content\Http\Controllers\PublicPostController;
use App\Modules\Content\Http\Controllers\PublicReportController;
use App\Modules\Forum\Http\Controllers\AdminForumController;
use App\Modules\Forum\Http\Controllers\AdminModeratorApplicationController;
use App\Modules\Forum\Http\Controllers\MemberForumController;
use App\Modules\Forum\Http\Controllers\MemberModeratorApplicationController;
use App\Modules\Forum\Http\Controllers\PublicForumController;
use App\Modules\License\Http\Controllers\AdminLicenseController;
use App\Modules\License\Http\Controllers\MemberLicenseController;
use App\Modules\Sgsp\Http\Controllers\SgspController;
use App\Modules\Media\Http\Controllers\AdminFileController;
use App\Modules\Media\Http\Controllers\AdminMediaAccountController;
use App\Modules\Media\Http\Controllers\MemberUploadController;
use App\Modules\Member\Http\Controllers\AdminPointProductController;
use App\Modules\Member\Http\Controllers\AdminUserController;
use App\Modules\Member\Http\Controllers\MemberAuthController;
use App\Modules\Member\Http\Controllers\MemberNotificationController;
use App\Modules\Member\Http\Controllers\MemberPointController;
use App\Modules\Member\Http\Controllers\MemberProfileController;
use App\Modules\Product\Http\Controllers\AdminProductController;
use App\Modules\Product\Http\Controllers\AdminProductGrantController;
use App\Modules\Product\Http\Controllers\AdminTrialApplicationController;
use App\Modules\Product\Http\Controllers\MemberProductController;
use App\Modules\Product\Http\Controllers\MemberTrialApplicationController;
use App\Modules\Product\Http\Controllers\PublicProductController;
use App\Modules\Rbac\Http\Controllers\PermissionController;
use App\Modules\Rbac\Http\Controllers\RoleController;
use App\Modules\Support\Http\ApiResponse;
use App\Modules\Support\Http\Controllers\AdminOverviewController;
use App\Modules\Support\Http\Controllers\AdminTaxonomyController;
use App\Modules\Support\Http\Controllers\PublicTaxonomyController;
use Illuminate\Support\Facades\Route;

/**
 * API 路由
 *
 * 本文件定义 core（纯 API 后端）的全部对外入口边界。
 *
 * 四层守卫 —— 以后加接口一律往对应组里加，**不要在别处另开入口**：
 *
 *   /api/v1/public   任何人（含爬虫）读公开数据，无鉴权
 *   /api/v1/member   已登录的前台会员（**`auth:member`**，绑定 users 总表）
 *   /api/v1/admin    后台管理者（**`auth:admin`**，绑定 admins 表）
 *   /api/v1/client   EA 客户端，签名 + 授权码 + 幂等
 *
 * ⚠️ 除了 public，每一层都必须写**带 provider 的守卫**（`auth:member` / `auth:admin`），
 *    不能写 `auth:sanctum` —— 后者的 provider 是 null，会放行任何令牌（越权）。
 *
 * 出参规范：所有响应必须经 ApiResponse 构造（见 docs/standards.md 第 2.4 节）。
 *
 * @version 0.4.0
 *
 * @since   2026-10-03
 * @see     docs/README.md
 */
Route::prefix('v1')->group(function () {

    /*
    | 探针：确认 api 层挂载正常、时区与版本正确。
    | 出参里的 server_time 是给客户端对时用的（EA 侧不允许信任本机时钟）。
    */
    Route::get('/health', fn () => ApiResponse::ok([
        'service' => 'nmnx-core',
        'api' => 'v1',
        'server_time' => now()->toIso8601String(),
    ]));

    /*
    | 官网：公开只读，无鉴权。
    | 公开内容**必须**保持无鉴权 —— 官网是 SSR + SEO 的，加鉴权爬虫就拿不到数据。
    */
    Route::prefix('public')->group(function () {
        Route::get('/ping', fn () => ApiResponse::ok(['guard' => 'public']));

        /*
        | 博客公开读（模块 10 R12）。
        |
        | 详情用 **slug** 而不是自增 id：详情页要做静态预渲染，可读的 URL 才有意义
        | （`/blogs/dianzhen-yanshi-3ms` 而不是 `/blogs/12`）。
        | `related` 要放在 `{slug}` **之后**没问题 —— 路径段数不同，不会打架。
        */
        Route::get('/blogs', [PublicBlogController::class, 'index']);
        Route::get('/blogs/{slug}', [PublicBlogController::class, 'show']);
        Route::get('/blogs/{slug}/related', [PublicBlogController::class, 'related']);

        /*
        | 产品展示（模块 14 R16）。
        |
        | **不分页**：官网的产品是精选展示，量级几十个以内，
        | 分页会让"我们有哪些产品"看不全，而那是产品页最重要的信息。
        */
        Route::get('/products', [PublicProductController::class, 'index']);
        Route::get('/products/{slug}', [PublicProductController::class, 'show']);

        /*
        | 论坛（模块 11 R13）。
        |
        | 列表**排序固定**（置顶在前、其余按最后回复倒序），不接受前端传 sort ——
        | 论坛的排序是产品决定，不是用户偏好。
        |
        | 帖子的**评论与互动不在这里**：走通用接口 `/api/v1/comments`
        | （`target_type=forum_post`）。这是"把评论做成通用多态"的直接收益 ——
        | 论坛落地一行新接口都没加。
        */
        Route::prefix('forum')->group(function () {
            Route::get('/boards', [PublicForumController::class, 'boards']);
            Route::get('/posts', [PublicForumController::class, 'posts']);
            Route::get('/posts/{slug}', [PublicForumController::class, 'show']);
        });

        /*
        | 官方文章（模块 02 Content R10/R18）—— 公开读，无需登录。
        |
        | ⚠️ **文章 / 公告 / 动态是三个东西、三张表、三套接口**
        |    （用户 2026-10-05 定调："公告是公告，文章是文章"）。
        |    这里曾经写着"文章 = 官方发布的通用内容（公告/说明/长文都用它）"，
        |    那条**已作废** —— 公告借文章的分类来做，会拿不到"展示窗口"与"级别"两个能力。
        |
        |    · 文章 `posts`              → 本组（`/posts`）
        |    · 公告 `announcements`      → `/announcements`（有展示窗口与级别）
        |    · 动态 `moments`            → `/moments`（短内容，没有详情页）
        |    · 博客 `blogs`（会员投稿）→ 模块 10；论坛 → 模块 11
        |
        | 只出 `status = published`；草稿与已下架一律 **404**（不是 403 —— 不泄漏"存在但你看不到"）。
        | 这是"**后端编辑文章 → 前端能看到**"那条链的读出口，写入口在 `/admin/posts`。
        */
        Route::get('/posts', [PublicPostController::class, 'index']);
        Route::get('/posts/{slug}', [PublicPostController::class, 'show']);

        /*
        | 公告与动态（模块 02 Content 的另外两块）—— 公开读，无需登录。
        |
        | ⚠️ **两条都要走模型上的 `visible()` scope**：
        |    公告的"已发布 + 在展示窗口内"只在那一个地方实现。
        |    两边各写一遍的话，迟早出现"列表里点得进去、详情却 404"，
        |    或者更糟：**过期的公告还能被直接访问**（有人存了链接）。
        */
        Route::get('/announcements', [PublicAnnouncementController::class, 'index']);
        Route::get('/announcements/{id}', [PublicAnnouncementController::class, 'show'])->whereNumber('id');

        // 动态**没有详情接口** —— 它一两句话，列表里已经全给了（硬做只会多一个重复页面）
        Route::get('/moments', [PublicMomentController::class, 'index']);

        /*
        | 回测报告（模块 02 Content）—— 公开读，无需登录。
        |
        | 官网 /reports 那 12 份此前是**前端用固定种子现造出来的**
        | （`useReports.ts` 里一段 `seeded()` 逻辑）。现在改成读这里。
        |
        | ⚠️ 列表一并给 `strategies` / `symbols` 两个筛选清单，
        |    而且它们**从已发布数据里现取**（不是写死常量）——
        |    前台那两个下拉与内容永远一致，后台加了新品种筛选里立刻就有。
        */
        Route::get('/reports', [PublicReportController::class, 'index']);
        Route::get('/reports/{slug}', [PublicReportController::class, 'show']);

        /*
        | 分类与标签（**全局字典**，横切能力 —— 文章 / 博客 / 论坛共用同一套）。
        |
        | ⚠️ 这一组只返回**可见项**：`is_private = true` 的不会出现
        |    （过滤在 TaxonomyService 里用 SQL 做，不是拿回来再 filter）。
        |    前端选分类/标签**只能用这个来源**，自己维护一份必然和后端漂移。
        |
        | "某个标签下有哪些内容"不在这里 —— 那要按内容类型分别查，
        | 属于各内容模块的列表接口（`?tag=xxx`）。本组只管字典本身。
        */
        Route::prefix('taxonomy')->group(function () {
            Route::get('/categories', [PublicTaxonomyController::class, 'categories']);
            Route::get('/tags', [PublicTaxonomyController::class, 'tags']);
        });

        /*
        | 作者公开资料（补上的缺口）。
        |
        | 前端 `useBlog.ts` 里的 `fetchAuthor` / `fetchAuthorBlogs` 一直调着这两个路径，
        | 但后端从来没实现 —— 所以作者主页 `/u/{id}` 与博客详情页左侧那张作者卡
        | 看到的都是本地假数据编出来的人。
        |
        | ⚠️ `whereNumber` 不能省：控制器的方法签名是 `int $id`，
        |    不约束的话 `/authors/abc` 会在传参时抛类型错误变成 500（而不是干净的 404）。
        */
        Route::get('/authors/{id}', [PublicAuthorController::class, 'show'])->whereNumber('id');
        Route::get('/authors/{id}/blogs', [PublicAuthorController::class, 'blogs'])->whereNumber('id');
    });

    /*
    | 通用评论（模块 10）。
    |
    | ⚠️ 路径里**没有 `blog`** —— 评论是独立系统（模块文档决策 9），
    |    论坛落地时只需换一个 `target_type`，接口一个都不用新增。
    | 读公开（详情页的评论也要能被爬虫看到），写要登录。
    */
    Route::get('/comments', [CommentController::class, 'index']);

    Route::middleware('auth:member')->group(function () {
        Route::post('/comments', [CommentController::class, 'store']);
        Route::delete('/comments/{comment}', [CommentController::class, 'destroy']);
        Route::post('/comments/{comment}/reactions', [CommentController::class, 'react']);
        Route::delete('/comments/{comment}/reactions', [CommentController::class, 'unreact']);
    });

    /*
    | 会员端。
    |
    | 守卫是 **member**（provider = users 总表），与管理者的 admins 表分开。
    | 注册 / 登录这两个接口本身**不挂守卫**（给未登录的人用），但要限流防刷。
    */
    Route::prefix('member')->group(function () {

        Route::post('/register', [MemberAuthController::class, 'register'])
            ->middleware('throttle:member-register');

        Route::post('/login', [MemberAuthController::class, 'login'])
            ->middleware('throttle:member-login');

        Route::middleware('auth:member')->group(function () {
            Route::get('/me', [MemberAuthController::class, 'me']);
            Route::post('/logout', [MemberAuthController::class, 'logout']);

            /*
            | 我的博客（模块 10 R12）。
            |
            | 路由参数用数字 id（`{blog}`），不是 slug —— 这是**写接口**，
            | 目标一定是"我自己那篇"，用 id 更直接；而已发布的 slug 允许为空段落。
            | ⚠️ `/blogs/stats` 必须在 `/blogs/{blog}` 之前注册吗？不需要 ——
            |    本组里没有 `GET /blogs/{blog}`（详情是 public 的），所以不冲突。
            |    但将来若要加"按 id 看自己的某一篇"，记得把它放到 stats 后面。
            */
            Route::get('/blogs', [MemberBlogController::class, 'index']);
            Route::get('/blogs/stats', [MemberBlogController::class, 'stats']);

            /*
            | ⚠️ 这条（"按 id 看自己的某一篇"）**必须放在 `/blogs/stats` 之后** ——
            |    上面两行的注释早就点明了这件事：`stats` 是固定段，
            |    若 `{blog}` 排在它前面，`/blogs/stats` 会被当成"id 为 stats 的博客"。
            |    （Laravel 按注册顺序匹配，先命中先赢。）
            |
            | 它是**编辑回填的唯一来源**：列表接口刻意不带 `body_md`，
            | 没有这条的话编辑器只能空白打开，用户一保存就把正文清空 —— 丢数据。
            | 前端调用点：`face/app/components/BlogEditor.vue`。
            */
            Route::get('/blogs/{blog}', [MemberBlogController::class, 'show']);

            Route::post('/blogs', [MemberBlogController::class, 'store']);
            Route::put('/blogs/{blog}', [MemberBlogController::class, 'update']);
            Route::delete('/blogs/{blog}', [MemberBlogController::class, 'destroy']);
            Route::post('/blogs/{blog}/publish', [MemberBlogController::class, 'publish']);

            // 互动：`type` 走 body（POST）/ query（DELETE），理由见控制器注释
            Route::post('/blogs/{blog}/reactions', [MemberBlogController::class, 'react']);
            Route::delete('/blogs/{blog}/reactions', [MemberBlogController::class, 'unreact']);

            /*
            | 论坛发帖（模块 11 R13）。
            |
            | ⚠️ 编辑时 `board_id` 是 **prohibited**（传了就 422）：
            |    换版块要同时维护两个版块的计数，而且"帖子跑到别的版块"
            |    会让原版块的讨论上下文断掉。真要移动是后台的 `forum.post.move`。
            */
            Route::prefix('forum')->group(function () {
                // 我发过的帖子（用户中心"我的论坛"）—— **含已下架的**，
                // 作者有权知道"我那篇被下架了"，过滤掉会让他以为帖子丢了。
                Route::get('/posts', [MemberForumController::class, 'index']);

                Route::post('/posts', [MemberForumController::class, 'store']);
                Route::put('/posts/{post}', [MemberForumController::class, 'update']);
                Route::delete('/posts/{post}', [MemberForumController::class, 'destroy']);
            });

            /*
            | 产品试用资格 —— 会员自助部分。
            |
            | ⚠️ **不挂 `permission:`**：那些 key 描述的是后台管理动作，
            |    而"领一个产品试用"是任何登录会员都有的普通能力。
            |    身份由 `auth:member` 保证就够了。
            */
            Route::get('/product-grants', [MemberProductController::class, 'index']);
            Route::post('/product-grants', [MemberProductController::class, 'claim']);

            /*
            | 积分（模块 07）—— 用户中心里"积分 / 商城"那一块。
            |
            | ⚠️ **不挂 `permission:`**，理由与上面那组完全一样：这是"看自己的分、
            |    换自己的分"，不是后台管理动作。身份由 `auth:member` 保证就够了。
            |
            | ⚠️ **越权在这里不可能发生**：三个动作全部只认令牌里的那个人，
            |    没有任何"看某个别人"的入参 —— 从接口设计上堵死，而不是靠记得加 where。
            |
            | ⚠️ 兑换**刻意不做幂等**：它是消费，用户真的点了两次就该扣两次分
            |    （用户确实想换两份）。防连点靠前端按钮 loading。
            */
            Route::get('/points', [MemberPointController::class, 'index']);
            Route::get('/points/products', [MemberPointController::class, 'products']);
            Route::post('/points/redeem', [MemberPointController::class, 'redeem']);

            /*
            | 我的授权码（模块 03 + 13）—— 用户中心里"授权 / 设备"那一块。
            |
            | ⚠️ **只看自己的**：收件人从**令牌**取，不接受任何传入的 user_id
            |    （与 `/member/blogs`、`/member/notifications` 同一个规矩）。
            |
            | ⚠️ 这里**没有 `permission:`** —— 它不是后台管理动作，
            |    而是"看自己的东西"，身份由 `auth:member` 保证就够了。
            |
            | ⚠️ 参数用**数字 id**（`{license}`）而不是 license_key：
            |    会员列表里本来就带 id；而 key 含连字符与大小写，放 URL 容易被中间层改写。
            */
            Route::get('/licenses', [MemberLicenseController::class, 'index']);
            Route::get('/licenses/{license}', [MemberLicenseController::class, 'show']);

            // 解绑设备（换机腾名额）：控制器里会做"码是我的 + 绑定属于这张码"两重校验
            Route::post('/licenses/{license}/activations/{activation}/unbind', [MemberLicenseController::class, 'unbind']);

            /*
            | 附件上传（模块 15 Media 的公共部分）。
            |
            | 前端 `BlogEditor.vue` 一直等着这个接口 —— 投稿的封面与附件都靠它。
            | 只挂 `auth:member`（登录即可）：上传是会员的基本能力，不额外要权限点。
            |
            | 落到哪个盘由 `config/upload.php` 的 `UPLOAD_DISK` 决定（public 本机 / s3 对象存储）——
            | 业务代码不知道也不关心，所以"以后引入对象存储"是一次**配置变更**而不是代码改造。
            | 请求字段名固定 `file`，一次一个；返回 `{ id, kind, name, size, mime, url }`。
            */
            Route::post('/uploads', [MemberUploadController::class, 'store']);

            /*
            | 测试 / 观摩资格申请。
            |
            | 前端 `face/app/pages/apply.vue` 早就画好了（此前是假提交）。
            | 页面明确要求"**必须先注册**"才看得到表 —— 没有账号的人提交上来，
            | 运营连"他是谁"都不知道，处理不了。所以挂 `auth:member`。
            |
            | 同一个人已有待处理申请时不会重复落库，接口会回 `duplicated: true`
            | 并把那一条还回来（排队凭证不该排两次）。
            */
            Route::post('/trial-applications', [MemberTrialApplicationController::class, 'store']);

            /*
            | 版主申请。
            |
            | 前端 `/forum/moderator` 有完整的申请表单，但此前是**假提交**
            | （只置了个 sent = true）—— 用户填了一屏字，什么都不发生，
            | 界面上还显示"已提交"。这是最伤人的一类假功能。
            |
            | ⚠️ 与资格申请**刻意不同**：这里**不做"重复提交返回旧的"** ——
            |    被拒之后换个版块再申请是合理的；防刷靠后台看得到全部历史。
            */
            Route::post('/forum/moderator-applications', [MemberModeratorApplicationController::class, 'store']);

            /*
            | 我的通知（模块 07）—— 官网 /notices 那一栏"回复通知"。
            |
            | 此前那三条是**写死的**，因为"我收到的回复"是**用户维度**的数据
            | （公告是公开数据所以能先接）。
            |
            | ⚠️ **只看自己的**：收件人从令牌取，不接受传入。
            | ⚠️ 通知的**产生**（"有人回复了你的评论"那一刻写一条）**还没接** ——
            |    那要跨越评论模块，规则（要不要给自己发、重复触发怎么办）
            |    要和通知中心一起设计，见 MemberNotification 的类注释。
            |    所以现在列表可能是空的：那是**诚实**的（确实没有通知）。
            */
            Route::get('/notifications', [MemberNotificationController::class, 'index']);
            // ⚠️ read-all 必须放在 {id} 之前 —— 否则它会去匹配"id 为 read-all 的通知"
            Route::post('/notifications/read-all', [MemberNotificationController::class, 'markAllRead']);
            Route::post('/notifications/{id}/read', [MemberNotificationController::class, 'markRead'])
                ->whereNumber('id');

            /*
            | 个人空间装修（模块 07）—— 顶图 / 头像 / 简介 / 主题色相。
            |
            | 此前存在 **localStorage**（换台机器就没了，别人也看不到）。
            |
            | ⚠️ 图片存的是**上传接口返回的 URL**，不是 data URL ——
            |    base64 一条几十上百 KB，塞进数据库会让行变胖、
            |    而列表页一次要查几十个用户。前端要改成"先上传拿 URL 再存"。
            */
            Route::get('/profile/decor', [MemberProfileController::class, 'show']);
            Route::patch('/profile/decor', [MemberProfileController::class, 'update']);
        });

    });

    /*
    | 管理端。
    |
    | 守卫是 **admin**（不是默认的 sanctum）：它绑定 admins 表，与前台会员的 users 表
    | 分开，避免会员令牌穿过这一层（需求 D1）。细节见 docs/modules/01-auth.md。
    */
    Route::prefix('admin')->group(function () {

        /*
        | 登录：**不能**挂 auth:admin（它本来就是给未登录的人用的），
        | 但必须挂限流 —— 否则就是一个可以无限次试密码的接口。
        | 限流规则定义在 AppServiceProvider::boot()，key 是"账号 + IP"。
        */
        Route::post('/login', [AdminAuthController::class, 'login'])
            ->middleware('throttle:admin-login');

        // 以下都要 Bearer 令牌
        Route::middleware('auth:admin')->group(function () {
            Route::get('/me', [AdminAuthController::class, 'me']);

            // 只取"我自己的权限列表"：前端刷新页面时用它补，收到 403 后用它重拉
            Route::get('/me/permissions', [AdminAuthController::class, 'permissions']);

            Route::post('/logout', [AdminAuthController::class, 'logout']);

            /*
            | 权限（模块 08 Rbac）。
            |
            | 路由参数一律用**数字 id**，不用权限点的 key —— key 允许改名，
            | 一改 URL 就全变了（这正是 pivot 存 ID 的同一个理由）。
            | 读接口走预加载层（不查业务表），写接口内部会 flush 缓存。
            */
            Route::get('/permissions', [PermissionController::class, 'index']);

            /*
             * ⚠️⚠️ **这六条必须挂 `permission:system.role`，一个都不能少。**
             *
             * 为什么（安全审查里它是唯一的 P0-1）：
             *   只挂 `auth:admin` 的话，**任何**拿到管理员令牌的人
             *   （哪怕只是个 moderator）都能：
             *     PATCH /admin/roles/{自己那个角色} { permissions: [全部 121 个] }
             *   而 `RbacService::updateRole` 只挡 `grants_all` 的 owner、其余角色随便改，
             *   写完 `flush()` **下一个请求就生效** —— 提权完成。
             *
             * 为什么读接口（上面那两条 GET）**刻意不挂**：
             *   后台很多页面都要显示角色名/权限目录（比如博客页要显示作者身份），
             *   给读加权限会连带把那些页面一起锁死；
             *   而"能看见权限目录"本身不构成提权 —— **能改**才是。
             */
            Route::post('/permissions', [PermissionController::class, 'store'])->middleware('permission:system.role');
            Route::patch('/permissions/{permission}', [PermissionController::class, 'update'])->middleware('permission:system.role');
            Route::delete('/permissions/{permission}', [PermissionController::class, 'destroy'])->middleware('permission:system.role');

            Route::get('/roles', [RoleController::class, 'index']);
            Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:system.role');
            Route::patch('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:system.role');
            Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:system.role');

            /*
            | 管理员账号（2026-10-09 补）——「管理员设置」页的增删改。
            |
            | ⚠️ 权限用 `system.admin`（"指定谁是管理员并分配权限"），语义正好 ——
            |    不必为它另造一个键。四条全挂它，因为**它们干的是同一件事**：
            |    谁能进后台、以什么身份进。把"添加"和"移除"拆成两个键会出现
            |    "能加不能删"这种没人想要的中间态（加错了还得找别人来收拾）。
            |
            | ⚠️ 路由参数是**总表用户 id**（`{user}`）而不是 `admins.id`：
            |    界面按人操作，而 `admins.id` 对运营是个没有意义的内部编号。
            |    找不到对应的 `admins` 行时，服务层会给出人话错误（不是 404）。
            |
            | ⚠️ 三个写操作都要求请求体带 `confirm`（服务端二次确认）——
            |    它们会**发/收回后台权限**，是本项目最敏感的一类动作。
            */
            Route::get('/admins', [AdminAccountController::class, 'index'])
                ->middleware('permission:system.admin');

            Route::post('/admins', [AdminAccountController::class, 'store'])
                ->middleware('permission:system.admin');

            Route::patch('/admins/{user}', [AdminAccountController::class, 'update'])
                ->middleware('permission:system.admin');

            Route::delete('/admins/{user}', [AdminAccountController::class, 'destroy'])
                ->middleware('permission:system.admin');

            /*
            | 官方文章（模块 02）—— 后台增删改。
            |
            | ⚠️ **每条都挂 `permission:`**，控制器里不再写 `if (! can())`：
            |    散落判断必漏，而且漏掉的那个从路由上看不出来（permissions-model.md 第 1 节）。
            |
            | ⚠️ 权限**刻意分档**（角色基线见 docs/permissions.md 的矩阵）：
            |       read / create / edit  → owner + admin 都有
            |       publish / delete      → **只有 owner**
            |    写文章和"让它上线/让它消失"是两件事，权限不该一样。
            */
            Route::get('/posts', [AdminPostController::class, 'index'])->middleware('permission:article.read');

            /*
             * ⚠️ **编辑回填专用**，没有它编辑器一保存就会**清空正文**。
             * 列表接口刻意不带 `body_md`（省流量），所以前端打开一篇文章时只能从这里拿。
             * 前端调用点：`admin/src/api/posts.ts::fetchPost()`。
             */
            Route::get('/posts/{post}', [AdminPostController::class, 'show'])->middleware('permission:article.read');

            /*
             * ⚠️ 这条 `GET /posts/{post}` 曾经被**注册了两次** —— 两条并行工具链各补了一遍
             *    （都发现了"缺它会清空正文"这个缺口，都去补了）。
             *    Laravel 里重复注册不报错、后者生效，但它会让"这条路由到底走哪个方法"
             *    变成靠猜，所以去重保留了上面那一条。
             */

            Route::post('/posts', [AdminPostController::class, 'store'])->middleware('permission:article.create');
            Route::patch('/posts/{post}', [AdminPostController::class, 'update'])->middleware('permission:article.edit');
            Route::post('/posts/{post}/publish', [AdminPostController::class, 'publish'])->middleware('permission:article.publish');
            Route::delete('/posts/{post}', [AdminPostController::class, 'destroy'])->middleware('permission:article.delete');

            /*
            | 公告（模块 02，独立于文章 —— 见公开读那组的说明）。
            |
            | ⚠️ 权限点用现成的 **`notice.*`**，不是 `article.*`：
            |    权限字典里本来就有一组「公告」（还带 `notice.push` 弹窗推送、
            |    `notice.target` 定向推送两个文章没有的能力），
            |    ——那组就是为它准备的，不必另造一套。
            |
            | ⚠️ 权限**分档**：读 / 写 / 发布 / 删除各自一个键。
            |    "能写公告"和"能让公告上线"是两件事：前者是干活，后者是对外承诺。
            */
            Route::get('/announcements', [AdminAnnouncementController::class, 'index'])
                ->middleware('permission:notice.read');

            /*
             * ⚠️ 详情**必须带正文**：编辑回填靠它。没有它编辑器只能空白打开，
             *    运营一保存就把公告正文清空 —— 文章与博客都踩过这个坑。
             */
            Route::get('/announcements/{announcement}', [AdminAnnouncementController::class, 'show'])
                ->middleware('permission:notice.read');

            Route::post('/announcements', [AdminAnnouncementController::class, 'store'])
                ->middleware('permission:notice.create');

            Route::patch('/announcements/{announcement}', [AdminAnnouncementController::class, 'update'])
                ->middleware('permission:notice.edit');

            Route::post('/announcements/{announcement}/publish', [AdminAnnouncementController::class, 'publish'])
                ->middleware('permission:notice.publish');

            Route::delete('/announcements/{announcement}', [AdminAnnouncementController::class, 'destroy'])
                ->middleware('permission:notice.delete');

            /*
            | 动态（模块 02）—— 短内容，字段只有正文与置顶。
            |
            | ⚠️ 发布用 `moment.edit` 而不是单列一个键，这是**刻意的**：
            |    公告的发布是"对外承诺"（还带窗口与推送），动态只是一句话。
            |    权限粒度应当与风险相称，不该为了"看起来整齐"把小动作也升级成大权限。
            */
            Route::get('/moments', [AdminMomentController::class, 'index'])
                ->middleware('permission:moment.read');

            Route::post('/moments', [AdminMomentController::class, 'store'])
                ->middleware('permission:moment.create');

            Route::patch('/moments/{moment}', [AdminMomentController::class, 'update'])
                ->middleware('permission:moment.edit');

            Route::post('/moments/{moment}/publish', [AdminMomentController::class, 'publish'])
                ->middleware('permission:moment.edit');

            // 置顶单列一个动作（见控制器注释：它是编辑决策，且天然可审计）
            Route::post('/moments/{moment}/pin', [AdminMomentController::class, 'pin'])
                ->middleware('permission:moment.edit');

            Route::delete('/moments/{moment}', [AdminMomentController::class, 'destroy'])
                ->middleware('permission:moment.delete');

            /*
            | 文件库（模块 15 Media）—— 全站上传文件的登记册（表 `uploads`）。
            |
            | ⚠️ **与「自媒体」不是一回事**：这里管"上传了哪些文件"，
            |    自媒体管"把内容发到哪些平台"（`media_*` 四张表，另一组接口）。
            |    两者曾经共用一个入口（都叫 Media），现已拆开。
            |
            | 权限复用 `media.read` / `media.delete`（媒体域）：
            |   文件库与自媒体同属媒体域，共用一个前缀。
            |
            | ⚠️ 删除**只是软删登记**，不删盘上的文件 ——
            |    盘上文件可能正被内容引用（封面、附件），物理删会让那些页面裂图。
            |    清盘由单独的清理任务做。
            */
            Route::get('/files', [AdminFileController::class, 'index'])
                ->middleware('permission:media.read');

            // 详情带 `refs`（被谁引用）—— 前端在删除确认时才调，正好是需要的时机
            Route::get('/files/{file}', [AdminFileController::class, 'show'])
                ->middleware('permission:media.read');

            Route::delete('/files/{file}', [AdminFileController::class, 'destroy'])
                ->middleware('permission:media.delete');

            /*
            | 自媒体账号（模块 15）—— **与文件库不是一回事**：
            |   文件库管"上传了哪些文件"（`uploads`），自媒体管"往哪些平台发内容"（`media_*`）。
            |
            | ⚠️ 凭据（AppSecret / EncodingAESKey）**永不回显**：
            |    出参里只有末 4 位提示串。详情也不给明文 ——
            |    前端拿不到明文，也就不可能泄漏它。
            |
            | ⚠️ 本轮**不做真的对接微信**（driver、回调验签、消息入库、菜单下发）——
            |    那些要真实 AppID 才能联调，见 docs/modules/15-media.md 的待办。
            |    本轮只把"死数据"变成"真能增删改查的数据"。
            */
            Route::get('/media/accounts', [AdminMediaAccountController::class, 'index'])
                ->middleware('permission:media.read');

            Route::get('/media/accounts/{account}', [AdminMediaAccountController::class, 'show'])
                ->middleware('permission:media.read');

            Route::post('/media/accounts', [AdminMediaAccountController::class, 'store'])
                ->middleware('permission:media.channel');

            Route::patch('/media/accounts/{account}', [AdminMediaAccountController::class, 'update'])
                ->middleware('permission:media.channel');

            // 设为默认**单列一个动作** —— 它会影响同平台的其它行（见控制器注释）
            Route::post('/media/accounts/{account}/default', [AdminMediaAccountController::class, 'setDefault'])
                ->middleware('permission:media.channel');

            Route::delete('/media/accounts/{account}', [AdminMediaAccountController::class, 'destroy'])
                ->middleware('permission:media.channel');

            /*
            | 积分商品（模块 07）—— 官网积分商城里"攒分能换什么"。
            |
            | ⚠️ 权限**分两档**：看清单（`point.product.read`）与改价/上下架/删除
            |    （`point.product.manage`）。合并的话，"能看一眼"就等于"能改价"——
            |    而改价是对外承诺（首页商城的价格立刻变）。
            |
            | ⚠️ 三条写操作都要求请求体带 `confirm`（改价与下架影响对外展示，
            |    不该被一次误触或一个脚本改掉）。
            |
            | ⚠️ 删除是**物理删除**，但历史兑换记录不会丢（关联置空 + 名字与分数快照）。
            |    返回里的 `redemptions_kept` 告诉运营有多少条记录受这次删除影响 ——
            |    这个数字让他能自己判断"要不要改成下架"。界面上也要这么提示。
            */
            Route::get('/point-products', [AdminPointProductController::class, 'index'])
                ->middleware('permission:point.product.read');

            Route::post('/point-products', [AdminPointProductController::class, 'store'])
                ->middleware('permission:point.product.manage');

            Route::patch('/point-products/{product}', [AdminPointProductController::class, 'update'])
                ->middleware('permission:point.product.manage');

            Route::delete('/point-products/{product}', [AdminPointProductController::class, 'destroy'])
                ->middleware('permission:point.product.manage');

            /*
            | 版主申请（模块 11）—— 读 + 通过/拒绝（2026-10-09 补齐）。
            |
            | ⚠️ 权限**刻意分两档**，别图省事合并：
            |     `forum.read`       看列表（每个能看论坛的人都有）
            |     `forum.moderator`  通过 / 拒绝（**发权限**的动作）
            |   合并的话，"能看申请"就等于"能给人挂版主"。
            |   也**不用** `user.role`：那是 owner 才有的全局改身份键，
            |   让论坛运营去要它，等于顺手把改超管的钥匙也给了。
            |
            | ⚠️ 通过挂的是**全站版主**（角色 moderator），不是"只管他申请的那个版块" ——
            |    本项目没有"版块 × 版主"的关联表，申请里的 board_id 是**意向记录**。
            */
            Route::get('/moderator-applications', [AdminModeratorApplicationController::class, 'index'])
                ->middleware('permission:forum.read');

            Route::post('/moderator-applications/{application}/approve', [AdminModeratorApplicationController::class, 'approve'])
                ->middleware('permission:forum.moderator');

            Route::post('/moderator-applications/{application}/reject', [AdminModeratorApplicationController::class, 'reject'])
                ->middleware('permission:forum.moderator');

            /*
            | 审计日志（模块 05）—— 后台审计页此前是**整页死数据**。
            |
            | ⚠️ **只有读**（没有 update / delete）：审计记录写入后不该被改、也不该被删，
            |    那是它的全部意义 —— 一个能被管理员删掉的审计日志，
            |    在追责时是没有证明力的。
            |
            | 出参里的 `today` 就是用户要的"沉默提醒"那行字的数据来源：
            | "今天有 N 处修改、M 处删除"。它**不受任何筛选影响** ——
            | 切了筛选就变的话它就不是"今天的总况"了。
            */
            Route::get('/audit-logs', [AdminAuditController::class, 'index'])
                ->middleware('permission:audit.read');

            /*
            | 后台首页概览（横跨各模块的统计）。
            |
            | 放在 admin 组的最前面**没有实际意义**（路由顺序不影响匹配，
            | 路径是固定的），但读起来像"首页第一件事"，就这么排了。
            |
            | 权限用 `system.read`（新加的一个低门槛 key）——
            | 不能复用 `system.admin` 那些，它们全是只有 owner 有的高危动作，
            | 让"看一眼首页"要求那种权限会把首页对所有人关掉。
            */
            Route::get('/overview', [AdminOverviewController::class, 'index'])
                ->middleware('permission:system.read');

            /*
            | 用户管理（统筹盘点缺口 #1 的**读**接口）。
            |
            | 之前后台的「用户管理」页与「用户详情」抽屉**完全停在 mock/users.ts** ——
            | users 表早在库里、权限体系也是真的，唯独没有任何后台读取入口。
            |
            | ⚠️ 权限刻意分两档（照 RbacSeeder 的语义）：
            |      `user.read`   → 列表（浏览用户）
            |      `user.detail` → 详情（"查看完整资料与业务数据"，含邮箱手机授权轨迹）
            |
            | ⚠️ **写接口（2026-10-09 补齐）**：此前刻意留白，因为"给他人授予权限"是
            |    提权最敏感的入口。现在按"安全统一设计"补齐，每个动作一个独立权限点，
            |    服务端二次确认（请求体要带 confirm），并且全部写审计：
            |      · 改资料     `user.edit`        —— 只动昵称/邮箱/简介，**动不了**状态与身份
            |      · 禁言/解除  `user.mute`        —— active ↔ muted（被封禁的人要先解封）
            |      · 封禁/解封  `user.ban`         —— active ↔ banned（封了立刻登不进来）
            |      · 改身份     `user.role`        —— **不许改自己、不许改 owner、不许指派 owner**
            |      · 配个人权限 `user.permission`  —— 传**最终生效全集**，差集由服务端算
            |
            |    ⚠️ `user.status`（禁用 / 恢复）**刻意没有对应的独立路由**：
            |      `MemberStatus` 只有三态，而"禁用"与"禁言"在这个状态机里是同一个值，
            |      再开一条路由只是同一件事换个名字（详见 AdminUserController 的类注释）。
            */
            Route::get('/users', [AdminUserController::class, 'index'])->middleware('permission:user.read');
            Route::get('/users/{user}', [AdminUserController::class, 'show'])->middleware('permission:user.detail');

            Route::patch('/users/{user}', [AdminUserController::class, 'update'])
                ->middleware('permission:user.edit');

            Route::post('/users/{user}/mute', [AdminUserController::class, 'mute'])
                ->middleware('permission:user.mute');

            Route::post('/users/{user}/ban', [AdminUserController::class, 'ban'])
                ->middleware('permission:user.ban');

            Route::post('/users/{user}/role', [AdminUserController::class, 'role'])
                ->middleware('permission:user.role');

            Route::put('/users/{user}/permissions', [AdminUserController::class, 'permissions'])
                ->middleware('permission:user.permission');

            /*
            | 资格申请（用户要的"试用申请在后台做好通知"）。
            |
            | 返回里的 `pending_count` **就是后台那个红点**，它恒等于"待处理申请数"
            | （不受 status 筛选影响）—— 刻意不建 notifications 表：
            | 能算出来的东西不存第二份，否则迟早漂成"红点 3、实际 5"。
            |
            | ⚠️ 通过 / 拒绝（2026-10-09 补齐）挂 `product.grant`（"发放资格"）——
            |    与看列表的 `product.read` **分开**：看申请清单只是浏览别人的表单，
            |    而通过会**真的发一份权益出去**。共用一个键会出现
            |    "只是来看看的人也能一键发资格"。
            |
            | ⚠️ 两条路由都是 POST + `{id}/动作` 的形式，**不用 PATCH 改 status**：
            |    通过要联动发资格（两件事必须原子），它不是"改一个字段"。
            */
            Route::get('/trial-applications', [AdminTrialApplicationController::class, 'index'])
                ->middleware('permission:product.read');

            Route::post('/trial-applications/{application}/approve', [AdminTrialApplicationController::class, 'approve'])
                ->middleware('permission:product.grant');

            Route::post('/trial-applications/{application}/reject', [AdminTrialApplicationController::class, 'reject'])
                ->middleware('permission:product.grant');

            /*
            | 博客管理（模块 10 R19）。
            |
            | 两条路由的权限**刻意不同**，别图省事合并：
            |   `blog.read`    看列表 —— owner / admin / moderator / blogger 都有
            |   `blog.publish` 下架/恢复 —— **只有 owner 有**
            | 这是设计意图（见 docs/permissions.md 的角色基线表）。
            | 把下架也挂到 `blog.read` 上，等于让任何管理员都能下架别人的内容。
            */
            Route::get('/blogs', [AdminBlogController::class, 'index'])
                ->middleware('permission:blog.read');

            Route::post('/blogs/{blog}/hide', [AdminBlogController::class, 'hide'])
                ->middleware('permission:blog.publish');

            /*
            | 授权码（模块 03）—— 后台的签发与回收。
            |
            | ⚠️ 权限**分得很细**，用的是 `RbacSeeder` 里早就登记好的那组 `license.*`：
            |     license.read      列表 / 详情 / 产品下拉（只是浏览）
            |     license.create    发码（会造出一张客户**能真正跑起来**的凭证）
            |     license.extend    续期（真金白银的权益）
            |     license.transfer  解绑设备（客户换机器时能不能继续用就看它）
            |     license.revoke    吊销（**立刻断掉**客户的交易主机）
            |   别图省事全挂 license.read —— 那等于"能看一眼"就等于"能发能撤"。
            |
            | ⚠️ 路由参数用**数字 id**（`{license}`）而不是 license_key：
            |   key 里含连字符与大小写，放 URL 里容易被中间层改写；后台列表本来就带 id。
            |
            | ⚠️ `/licenses/options` **必须在 `/licenses/{license}` 之前**注册：
            |   Laravel 按注册顺序匹配、先命中先赢；反了的话 `options` 会被当成一个 id，
            |   然后返回"授权码不存在"这种让人摸不着头脑的 404。
            */
            Route::get('/licenses', [AdminLicenseController::class, 'index'])
                ->middleware('permission:license.read');

            Route::post('/licenses', [AdminLicenseController::class, 'store'])
                ->middleware('permission:license.create');

            // 发码表单的下拉：认识哪些产品（由 DriverManager 提供，不是前端写死的字典）
            Route::get('/licenses/options', [AdminLicenseController::class, 'options'])
                ->middleware('permission:license.read');

            Route::get('/licenses/{license}', [AdminLicenseController::class, 'show'])
                ->middleware('permission:license.read');

            Route::post('/licenses/{license}/extend', [AdminLicenseController::class, 'extend'])
                ->middleware('permission:license.extend');

            Route::post('/licenses/{license}/revoke', [AdminLicenseController::class, 'revoke'])
                ->middleware('permission:license.revoke');

            // 解绑某台设备（换机器）：控制器里还会校验这个绑定属于这张码
            Route::post('/licenses/{license}/activations/{activation}/unbind', [AdminLicenseController::class, 'unbind'])
                ->middleware('permission:license.transfer');

            /*
            | SGSP 授权（独立通道，与上面的 NMNX License 模块无关）。
            |   发码：长钥在签发机上签，服务端只转发；
            |   心跳：短钥在服务器签，TTL 默认 60 秒。
            | 权限沿用 license.create，与现有发码动作保持一致。
            */
            Route::post('/sgsp/issue', [SgspController::class, 'issue'])
                ->middleware('permission:license.create');

            // 只读校验：客服核对客户手里的码 / 口令，不消耗、不写库
            Route::post('/sgsp/verify', [SgspController::class, 'verify'])
                ->middleware('permission:license.read');

            // 签发历史 / 测试口令 / 短钥服务状态
            Route::get('/sgsp/codes', [SgspController::class, 'codes'])
                ->middleware('permission:license.read');

            Route::get('/sgsp/products', [SgspController::class, 'products'])
                ->middleware('permission:license.read');

            Route::post('/sgsp/token', [SgspController::class, 'token'])
                ->middleware('permission:license.read');

            Route::get('/sgsp/status', [SgspController::class, 'status'])
                ->middleware('permission:license.read');

            /*
            | 客户端检测（模块 18）。
            |
            | 后台只看"哪台客户端活着、上面有哪些账户"，以及**下发通知**。
            |
            | ⚠️ 权限分两档：`client.read` 看，`client.notify` 发（封禁 / 到期 / 解封）。
            |    "能看"不等于"能封" —— 封禁是对客户的强制动作，要单独一个键。
            |
            | ⚠️ `/{device}` 的绑定键是**主键 id**，不是 `client_uid`：
            |    uid 是客户端自己生成的，长且不可读；后台列表本来就带 id。
            */
            Route::get('/client-devices', [AdminClientMonitorController::class, 'index'])
                ->middleware('permission:client.read');

            Route::get('/client-devices/{device}', [AdminClientMonitorController::class, 'show'])
                ->middleware('permission:client.read');

            // 通知历史（分页）：详情接口只给最近 20 条，查历史走这条
            Route::get('/client-devices/{device}/notices', [AdminClientMonitorController::class, 'notices'])
                ->middleware('permission:client.read');

            /*
             * 下发通知（**唯一入口**）：`type` 只有 ban / unban / expire 三种。
             *
             * ⚠️ 原来还有一条 `POST /{device}/unban`，2026-11-22 **合并进来了**：
             *    解封既要把状态改回 `none`，也要给客户端发一条"已解封"——
             *    两件事分开做时，解封那条只有状态变化、没有消息，
             *    客户端界面上的封禁提示就永远收不起来。
             */
            Route::post('/client-devices/{device}/notices', [AdminClientMonitorController::class, 'notify'])
                ->middleware('permission:client.notify');

            /*
            | 产品管理（模块 14 R16）。
            |
            | 与博客/论坛后台最大的不同：这里是**完整 CRUD**。
            | 博客/论坛是 UGC，后台只做审核 + 下架；产品是**官方内容**，
            | 本来就只有后台在维护，所以增删改都得有。
            |
            | ⚠️ 权限基线里**只有 owner 有 `product.*`**（见 docs/permissions.md 第 308-313 行）——
            | 产品不开放给普通管理员维护。这是设计意图，不要因为"admin 看不到菜单"就放宽。
            |
            | 注意权限键名是 `product.edit` 而**不是** `product.update`。
            */
            Route::get('/products', [AdminProductController::class, 'index'])
                ->middleware('permission:product.read');

            Route::post('/products', [AdminProductController::class, 'store'])
                ->middleware('permission:product.create');

            Route::get('/products/{product}', [AdminProductController::class, 'show'])
                ->middleware('permission:product.read');

            Route::put('/products/{product}', [AdminProductController::class, 'update'])
                ->middleware('permission:product.edit');

            // ⚠️ 物理删除，删完不可恢复（产品表没有 deleted_at）—— 前端必须二次确认
            Route::delete('/products/{product}', [AdminProductController::class, 'destroy'])
                ->middleware('permission:product.delete');

            /*
            | 产品试用资格（模块 14 的延伸）—— **刻意不做成侧栏菜单**，
            | 而是挂在产品的详情/列表里作为该产品的一个入口（用户要求）。
            |
            | 权限沿用 product.read / product.edit：`product.*` 里没有专门的
            | "发放资格"权限点，语义上它属于"维护这个产品的用户权益"。
            | 将来若要拆成独立权限，按规矩只在 PermissionRegistry 登记新 key。
            |
            | ⚠️ 撤销用 `POST .../revoke` 而不是 `DELETE`：
            |    撤销是"收回权益"，记录要留着（审计要回答"他曾经有过吗"）。
            */
            Route::get('/products/{product}/grants', [AdminProductGrantController::class, 'index'])
                ->middleware('permission:product.read');

            Route::post('/products/{product}/grants', [AdminProductGrantController::class, 'store'])
                ->middleware('permission:product.edit');

            Route::post('/product-grants/{grant}/revoke', [AdminProductGrantController::class, 'revoke'])
                ->middleware('permission:product.edit');

            /*
            | 分类与标签的后台维护（**全局字典**）。
            |
            | ⚠️ 权限统一用 `article.category`，理由：
            |    permissions.md 里没有"全局分类标签"这一项，但有两个语义相近的
            |    （`article.category` / `blog.category`）。字典是**全局唯一**的，
            |    用两个 key 管同一份数据必然打架（一个人能改文章分类却改不了全局字典，说不通）。
            |    将来要拆成独立的 `taxonomy.*`，按规矩只在 PermissionRegistry 登记新 key。
            |
            | ⚠️ 后台列表**返回 `is_private`**（公开列表不返回）—— 后台要能看见并编辑它。
            */
            Route::prefix('taxonomy')->group(function () {
                Route::get('/categories', [AdminTaxonomyController::class, 'categories'])
                    ->middleware('permission:article.category');
                Route::post('/categories', [AdminTaxonomyController::class, 'storeCategory'])
                    ->middleware('permission:article.category');
                Route::patch('/categories/{category}', [AdminTaxonomyController::class, 'updateCategory'])
                    ->middleware('permission:article.category');
                Route::delete('/categories/{category}', [AdminTaxonomyController::class, 'destroyCategory'])
                    ->middleware('permission:article.category');

                Route::get('/tags', [AdminTaxonomyController::class, 'tags'])
                    ->middleware('permission:article.category');
                Route::post('/tags', [AdminTaxonomyController::class, 'storeTag'])
                    ->middleware('permission:article.category');
                Route::patch('/tags/{tag}', [AdminTaxonomyController::class, 'updateTag'])
                    ->middleware('permission:article.category');
                Route::delete('/tags/{tag}', [AdminTaxonomyController::class, 'destroyTag'])
                    ->middleware('permission:article.category');
            });

            /*
            | 论坛管理（模块 11 R19）。
            |
            | ⚠️ **没有"下架"接口**（刻意留白，不是漏了）：
            |    `forum_posts.status` 有 `normal` / `hidden`，但权限目录里
            |    **没有对应的 key**（只有 lock / move / delete 这类）。
            |    拿 `forum.post.edit` 顶替不行 —— 那个基线只有 owner 有，admin 会 403。
            |    要开这个功能，先在 `PermissionRegistry` 登记 `forum.post.hide`。
            |
            | 权限的分工：`forum.post.pin` 版主也有（置顶是版主日常），
            | `forum.post.delete` 是 owner / admin / moderator（删除更慎重）。
            */
            Route::prefix('forum')->group(function () {
                Route::get('/posts', [AdminForumController::class, 'index'])
                    ->middleware('permission:forum.read');

                Route::get('/posts/{post}', [AdminForumController::class, 'show'])
                    ->middleware('permission:forum.read');

                Route::post('/posts/{post}/pin', [AdminForumController::class, 'pin'])
                    ->middleware('permission:forum.post.pin');

                Route::delete('/posts/{post}', [AdminForumController::class, 'destroy'])
                    ->middleware('permission:forum.post.delete');
            });
        });

    });

    /*
    | EA 客户端（模块 04）：签名 + 授权码 + 幂等。
    |
    | 两个入口，**同一个控制器方法**（别名路由不是第二套实现）：
    |   POST /client/ea/verify                    统一入口
    |   POST /client/ea/{product_code}/verify     别名：把产品写在 URL 上
    |
    | ⚠️ 别名路由是「每个 EA 有自己的 URL」这个直觉诉求的满足方式。
    |    **新增 EA 产品时不要再加第三个端点** —— 加一个 Driver 即可
    |    （`app/Modules/License/Drivers`，见 03-license.md 的驱动体系）。
    |
    | ⚠️ 这一组**不挂 auth**：身份由 HMAC 签名证明（EA 不是用户，没有令牌）。
    |    也没有 `permission:`（EA 不是后台角色）。
    |    真正的闸是中间件链：client.sign → client.replay → throttle:ea-verify。
    |
    | ⚠️ 响应**不套 `{code,message,data,meta}` 信封**（MQL 解析越简单越好）：
    |    成功与业务拒绝都是顶层 `{ active, grace_until, expires_at, server_time, sign, reason }`；
    |    只有**协议层错误**（签名 / 时间窗 / nonce）才用信封，方便 EA 侧按 `code` 区分。
    */
    Route::prefix('client')->group(function () {
        Route::post('/ea/verify', [ClientVerifyController::class, 'verify'])
            ->middleware(['client.sign', 'client.replay', 'throttle:ea-verify']);

        Route::post('/ea/{product_code}/verify', [ClientVerifyController::class, 'verify'])
            ->middleware(['client.sign', 'client.replay', 'throttle:ea-verify']);

        /*
        | SGSP 授权（独立通道）：5 秒心跳口令 + 验签。
        | 与 /ea/verify 共用客户端签名中间件，但业务完全独立；
        | 120 次/分钟是给"整间办公室共用一个出口 IP"留的余量。
        */
        Route::post('/sgsp/token', [SgspController::class, 'token'])
            ->middleware(['client.sign', 'client.replay', 'throttle:120,1']);

        Route::post('/sgsp/verify', [SgspController::class, 'verify'])
            ->middleware(['client.sign', 'client.replay', 'throttle:120,1']);

        /*
        | 客户端检测（模块 18）：状态上报 + 通知领取。
        |
        | 与上面的 `ea/verify` 是**两条通道**，共用一把 app 密钥（`client_apps`），
        | 但待签串不同（上报里没有 license_key，一台客户端管多个账户）。
        |
        | ⚠️ 同样不挂 `auth` / `permission:`：客户端不是后台角色，身份靠 HMAC 证明。
        | ⚠️ `throttle:120,1` 按 IP 限流（每分钟 120 次）。**别按 client_uid 限** ——
        |    一台机器重装后 UID 会变，按 UID 限流等于没有限流。
        |    120 是因为可能有整间办公室共用一个出口 IP。
        | ⚠️ 别名路由 `/reports/{product_code}` 与统一入口**是同一个控制器方法**，
        |    不要再写第二套实现（产品写在 URL 上只是"看着更像专属接口"）。
        */
        Route::post('/reports', [ClientReportController::class, 'store'])
            ->middleware(['client.report', 'throttle:120,1']);

        Route::post('/reports/{product_code}', [ClientReportController::class, 'store'])
            ->middleware(['client.report', 'throttle:120,1']);

        // 只拉通知（不上报状态时用）：不标记已下发，标记靠下面的 ack
        Route::get('/notices', [ClientReportController::class, 'notices'])
            ->middleware(['client.report', 'throttle:120,1']);

        // 客户端确认收到：幂等，重复 ack 不报错
        Route::post('/notices/ack', [ClientReportController::class, 'ack'])
            ->middleware(['client.report', 'throttle:120,1']);
    });

});
