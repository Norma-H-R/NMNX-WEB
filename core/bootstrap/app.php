<?php

declare(strict_types=1);

use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 应用引导
 *
 * 本文件是 core（纯 API 后端）的装配中心，管三件事：
 *   1. `withRouting()`   —— 挂载 web / api 路由、命令、健康检查
 *   2. `withMiddleware()` —— 中间件全局策略（**含那个不能删的 redirectGuestsTo**）
 *   3. `withExceptions()` —— 把框架异常统一转成 ApiResponse 的结构
 *
 * @version 0.2.0
 *
 * @since   2026-10-03
 * @see     docs/README.md
 */
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // 之前没注册 api:，所以 /api/* 一直是 404。纯 API 后端必须挂上。
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
         * 这一行是纯 API 后端的必需品，删掉就会 500。
         *
         * Laravel 13 在 ApplicationBuilder::withMiddleware() 里默认写死了：
         *     (new Middleware)->redirectGuestsTo(fn () => route('login'))
         *
         * 未认证时 Illuminate\Auth\Middleware\Authenticate 会执行：
         *     $request->expectsJson() ? null : $this->redirectTo($request)
         * 于是触发上面那个闭包 -> route('login')。我们根本没有 login 路由，
         * 这里直接抛 RouteNotFoundException，客户端拿到 500，而且这个异常发生在
         * 进入异常处理器之前，所以 shouldRenderJsonWhen / 自定义 render 都拦不住。
         *
         * 换成 null：redirectTo() 返回 null -> 抛出不带重定向目标的
         * AuthenticationException -> 由下面的 render 统一转成 401 统一响应体。
         */
        $middleware->redirectGuestsTo(fn () => null);

        /*
         * 纯 API 后端**不加密 Cookie**：把 EncryptCookies 从 web 组里拿掉。
         *
         * 为什么拿得掉：项目只用 Bearer 令牌鉴权（Sanctum），没有任何 Cookie 需要加密。
         * 而 web 组里的 EncryptCookies **每次响应**都会调 `openssl_encrypt` 去加密 Cookie。
         *
         * 这条是 2026-10-03 排查"`http://127.0.0.1:8000/` 返回 500"时加的。当时的报错：
         *     ArgumentCountError: mysqli_num_rows() expects exactly 1 argument, 6 given
         *   堆栈落在 `Encrypter.php:108` —— 那一行明明是 `\openssl_encrypt(...)`（正好 6 个参数），
         *   却被派发到了 `mysqli_num_rows`。即**服务器进程内部的函数表错位了**。
         *   已证实**不是 PHP 安装的问题**：新进程里直接调 `openssl_encrypt` 完全正常。
         *   拿掉这条中间件后，根地址不再碰 openssl，500 消失。
         *
         * ⚠️ 这是**绕开**，不是**根治**：那个进程仍然处于错乱状态，
         *    任何真正用到 openssl 的地方（`Crypt::encrypt()`、将来 06 加密模块）照样会炸。
         *    **根治办法是重启后端进程**：Ctrl+C 之后重新 `php artisan serve`。
         */
        $middleware->web(remove: [
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
        ]);

        /*
         * ⚠️ **Markdown 源字段不许被 trim**（含博客正文与文章正文）。
         *
         * 后台事实：Laravel 的 `TrimStrings` 默认在**全局中间件栈**里，
         * 它会把每个字符串字段的**首尾空白**裁掉 —— 这对"标题""邮箱"是对的，
         * 但对 **Markdown 正文是错的**：末尾换行在 Markdown 里**有语义**
         * （决定最后一行是否算一个独立块），被裁掉之后：
         *   编辑页回填 → 再保存 → 末尾换行又少一个 …… 反复编辑会持续丢格式。
         *
         * 怎么定位到的（记下来，免得以后重复查）：
         *   发一段 `"…正文。\n"`（21 字节）→ 直接读库是 **20 字节**（末尾 `\n` 没了）
         *   → 裁剪发生在**落库前**；而 `toBlogData()` 取的是**原样** `input()`，
         *     说明不是业务代码裁的，只剩框架的 `TrimStrings`。
         *
         * 为什么用 `except()` 而不是把整个中间件删掉：
         *   「标题首尾空格」「邮箱首尾空格」仍然需要被裁 ——
         *   一刀切掉会让 `" 标题 "` 这种脏数据进库。**只给正文开豁免**。
         *
         * ⚠️ 通配符是 `*`（`Str::is` 语义）：`*.body_md` 能同时匹配
         *    博客的 `body_md`、文章的 `body_md`；将来正文改用别的字段名时记得加上。
         */
        \Illuminate\Foundation\Http\Middleware\TrimStrings::except([
            'body_md',
            '*.body_md',
        ]);

        /*
         * ⚠️ **换成"保留指定空串"的那一版**（与上面那条是同一类坑，但后果更重）。
         *
         * 框架默认把请求里**所有**空串转成 null。对大多数字段没问题，
         * 但**"清空某个字段"这个语义会被它破坏**：
         *   运营清空密钥输入框并保存（意图是删掉凭据），
         *   请求体是 `{"app_secret": ""}`，到校验层却成了 null，
         *   于是 `string` 规则拒绝 → 422「app_secret 必须是字符串」——
         *   而运营什么都没填错。**"清空凭据"从此做不成**，只能删号重建。
         *
         * ⚠️ 注意这里**不是** `ConvertEmptyStringsToNull::except([...])` ——
         *    **那个方法根本不存在**（`TrimStrings` 有 `except()`，它没有）。
         *    第一次我以为有、直接这么写，结果**整个应用起不来**：
         *    `Call to undefined method ConvertEmptyStringsToNull::except()`。
         *    它只提供 `skipWhen()`（跳过整个中间件，粒度太粗）与
         *    受保护的 `transform()` —— 所以正确做法是**继承并覆盖 transform**，
         *    见 `App\Modules\Support\Http\Middleware\KeepEmptyStrings`。
         *
         * 用 `replace()` 而不是再 `append()` 一个：同时挂两个的话，
         * 后一个只会看到前一个的产物，行为取决于顺序 —— 那种"看起来生效了"的
         * 写法出问题时极难查，不如**换掉**、只留一个。
         */
        $middleware->replace(
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
            \App\Modules\Support\Http\Middleware\KeepEmptyStrings::class,
        );

        /*
         * 鉴权通道的别名 —— **全项目唯一的权限判定入口**。
         *
         * 用法（路由上声明式）：
         *   Route::delete('/posts/{post}', ...)->middleware('permission:forum.post.delete');
         *
         * 为什么不直接用 Laravel 的 `can:`：
         *   `can:` 走 Gate，而 Gate 解析"当前用户"用的是**默认守卫**。
         *   我们这个项目是多守卫（admin / member），默认守卫取不到人就一律 403 ——
         *   会变成"明明有权限却过不去"这种最难查的故障。
         *   自己的中间件能显式按 admin → member 的顺序取主体，行为可预测。
         *
         * 为什么必须**只有这一个**入口：
         *   散落的 `if (! can(...))` 必然漏；漏掉的那个接口就是裸奔的，
         *   而且从代码上完全看不出来。声明在路由上，一眼可查。
         */
        $middleware->alias([
            'permission' => \App\Modules\Rbac\Http\Middleware\EnsurePermission::class,
        ]);

        /*
         * 安全模块（模块 0 Security）的中间件别名。
         *
         * ⚠️⚠️ **这里只注册别名，默认不挂到任何路由上** —— 这是刻意的。
         *
         *    这些中间件里有一条（`security.input`）会对**正常请求做正则匹配**，
         *    贸然全局挂上去有把正常业务拦掉的风险（比如技术文章正文里的
         *    代码示例带 `<script>` 字样）。所以启用顺序必须是：
         *
         *      ① 先按 `docs/security-module.md` 的清单逐条评估；
         *      ② `security.headers` 最安全，可以最先全局启用；
         *      ③ `security.input` 先只开日志观察一段时间，确认不误伤再真拦；
         *      ④ `security.body` **绝不要挂在上传路由上**（附件走 20MB 上限，
         *         这条是 2MB，会把上传全挡掉）；
         *      ⑤ `security.bruteforce` 挂上之后**必须**在登录控制器里调
         *         `SecurityService::recordLoginFailure()`，否则它永远不会锁
         *         （详见那个方法的注释 —— 这是"挂上了却完全不生效"的典型）。
         *
         * 用法（启用时）：
         *   Route::post('/login', ...)->middleware(['throttle:admin-login', 'security.bruteforce:admin']);
         *   Route::middleware('security.input')->group(function () { …写接口… });
         */
        $middleware->alias([
            'permission' => \App\Modules\Rbac\Http\Middleware\EnsurePermission::class,

            // 安全响应头（最安全，可全局启用）
            'security.headers' => \App\Modules\Security\Http\Middleware\SecurityHeaders::class,
            // 请求体大小上限（**不要挂上传路由**）
            'security.body' => \App\Modules\Security\Http\Middleware\EnforceBodySizeLimit::class,
            // 可疑输入拦截（**启用前先只开日志观察**）
            'security.input' => \App\Modules\Security\Http\Middleware\BlockSuspiciousInput::class,
            // 恶意 UA（建议只挂写接口）
            'security.ua' => \App\Modules\Security\Http\Middleware\BlockMaliciousUserAgent::class,
            // 登录爆破检测（挂上后必须配套记失败，见上）
            'security.bruteforce' => \App\Modules\Security\Http\Middleware\DetectBruteforce::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // api/* 一律渲染 JSON，绝不返回 HTML 错误页，也绝不重定向。
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
         * 业务异常 —— Support 模块的 ApiException 携带错误码，
         * HTTP 状态码由 ErrorCode::httpStatus() 反查，对应关系只在 ErrorCode 维护。
         */
        $exceptions->render(function (ApiException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::fail($e->errorCode(), $e->meta(), $e->getMessage());
            }
        });

        // 表单校验失败 —— 统一成 SYS_VALIDATION，明细放 meta.errors。
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::fail(ErrorCode::SYS_VALIDATION, ['errors' => $e->errors()]);
            }
        });

        // 未认证 —— 统一成 SYS_UNAUTHENTICATED（401）。
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::fail(ErrorCode::SYS_UNAUTHENTICATED);
            }
        });

        // 路由找不到 —— 统一成 SYS_NOT_FOUND。
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::fail(ErrorCode::SYS_NOT_FOUND);
            }
        });

        /*
         * 其它 HTTP 异常（405 / 429 等）—— 按状态码映射到对应错误码。
         * 映射表在这里就地维护：它是"框架状态码 → 我们的错误码"的桥，
         * 不属于 ErrorCode（那边只认自己的常量）。
         */
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $code = match ($e->getStatusCode()) {
                405 => ErrorCode::SYS_METHOD_NOT_ALLOWED,
                429 => ErrorCode::SYS_RATE_LIMITED,
                403 => ErrorCode::SYS_FORBIDDEN,
                default => ErrorCode::SYS_INTERNAL,
            };

            return ApiResponse::fail($code);
        });
    })->create();
