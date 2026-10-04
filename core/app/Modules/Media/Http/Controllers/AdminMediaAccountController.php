<?php

declare(strict_types=1);

/**
 * AdminMediaAccountController —— 自媒体账号管理（模块 15 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：后台管理"往哪些平台发内容"的接入账号（公众号 / 小程序）。
 *       此前后台两个页面（账号管理、新增账号）都是**页内死数据**。
 * 谁在调：`routes/api.php` 的 `/api/v1/admin/media/accounts*`。
 *
 * ## ⚠️ 名字别再搞混（页面里踩过）
 *
 *   · **自媒体**（本控制器，表 `media_*`）＝ 公众号 / 小程序接入；
 *   · **文件库**（`AdminFileController`，表 `uploads`）＝ 上传文件的登记册。
 *   两者曾经共用一个入口（都叫 Media），现已拆开、各有各的接口。
 *
 * ## 本轮的边界（**刻意不做**，不是漏了）
 *
 *   规格文档的待办里还有一大串：`MediaDriver` 接口 + 微信驱动、
 *   回调验签、消息幂等入库、自定义菜单下发、三种绑定方式……
 *   那些是"真的对接微信"的部分，**本轮不做** ——
 *   本轮的目标是"把死数据变成真数据"，即：账号能增删改查、凭据能加密存、
 *   列表能看。**对接微信要另起一轮**（那需要真实的 AppID 才能联调）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md
 */

namespace App\Modules\Media\Http\Controllers;

use App\Modules\Media\Models\MediaAccount;
use App\Modules\Media\Services\MediaAccountService;
use App\Modules\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminMediaAccountController
{
    /**
     * 构造。
     *
     * @param  \App\Modules\Media\Services\MediaAccountService  $accounts  账号服务（**加密只在这里发生**）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function __construct(private readonly MediaAccountService $accounts) {}

    /**
     * 账号列表。
     *
     * 用法：
     *   GET /api/v1/admin/media/accounts?platform=wechat_oa&keyword=服务号
     *   200 → data: { items, total, page, per_page }
     *
     * 路由权限：`media.read`
     *
     * 边界/注意：
     *   出参里**只有 `secret_hint` / `aes_key_hint`**（末 4 位提示串），
     *   **永远没有明文** —— 见 `MediaAccountService::toPayload()`。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function index(Request $request): JsonResponse
    {
        $page = $this->accounts->paginate([
            'platform' => $request->string('platform')->toString(),
            'status' => $request->string('status')->toString(),
            'keyword' => $request->string('keyword')->toString(),
            'per_page' => $request->integer('per_page', 20),
        ]);

        return ApiResponse::ok([
            'items' => collect($page->items())
                ->map(fn (MediaAccount $account): array => $this->accounts->toPayload(
                    $account,
                    (int) $account->getAttribute('follower_count'),
                ))
                ->all(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
        ]);
    }

    /**
     * 账号详情。
     *
     * 用法：
     *   GET /api/v1/admin/media/accounts/3
     *   200 → data: { …字段… }
     *
     * 路由权限：`media.read`
     *
     * 边界/注意：
     *   详情**同样不返回明文凭据** —— 编辑页上密钥输入框是空的，
     *   留空表示"不修改"（见 `update` 的边界说明）。
     *   这是标准做法：**前端拿不到明文，也就不可能泄漏它**。
     *
     * @param  \App\Modules\Media\Models\MediaAccount  $account  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function show(MediaAccount $account): JsonResponse
    {
        return ApiResponse::ok($this->accounts->toPayload($account));
    }

    /**
     * 新建账号。
     *
     * 用法：
     *   POST /api/v1/admin/media/accounts
     *   { platform, name, type, app_id, token, encrypt_mode?,
     *     app_secret?, encoding_aes_key?, status?, remark? }
     *   200 → data: { …账号… }
     *
     * 路由权限：`media.channel`
     *
     * 边界/注意：
     *   `app_secret` / `encoding_aes_key` 是**明文入参**，服务层负责加密后落库；
     *   出参里它们**不会**回来（只回提示串）。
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
        $data = $this->validated($request);
        $account = $this->accounts->create($data);

        return ApiResponse::ok($this->accounts->toPayload($account));
    }

    /**
     * 更新账号。
     *
     * 用法：
     *   PATCH /api/v1/admin/media/accounts/3   { name: '新名字' }
     *   200 → data: { …账号… }
     *
     * 路由权限：`media.channel`
     *
     * 边界/注意（**这一条最容易出错**）：
     *   **凭据字段"不传"与"传空串"含义不同**：
     *     · 不传键 → 保持原值（页面上没动这一格）；
     *     · 传空串 → 清空（运营主动要删掉凭据）。
     *   所以这里用 `sometimes` 规则，并且规则**不含 `nullable` 的相对语义混淆** ——
     *   服务层用 `array_key_exists` 区分，不会"只改名字却把密钥清掉"。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  \App\Modules\Media\Models\MediaAccount  $account  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function update(Request $request, MediaAccount $account): JsonResponse
    {
        $data = $this->validated($request, partial: true);
        $updated = $this->accounts->update($account, $data);

        return ApiResponse::ok($this->accounts->toPayload($updated));
    }

    /**
     * 设为默认账号。
     *
     * 用法：
     *   POST /api/v1/admin/media/accounts/3/default
     *   200 → data: { …账号… }
     *
     * 路由权限：`media.channel`
     *
     * 边界/注意：
     *   **单列一个动作**而不是 `PATCH { is_default: true }` ——
     *   它要"把同平台其它账号的默认取消"，是一个**会影响多行**的操作，
     *   与"改个名字"不该是同一个请求（后者只影响一行）。
     *
     * @param  \App\Modules\Media\Models\MediaAccount  $account  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function setDefault(MediaAccount $account): JsonResponse
    {
        return ApiResponse::ok($this->accounts->toPayload($this->accounts->setDefault($account)));
    }

    /**
     * 删除账号。
     *
     * 用法：
     *   DELETE /api/v1/admin/media/accounts/3
     *   200 → data: {}
     *
     * 路由权限：`media.channel`
     *
     * 边界/注意：
     *   删掉意味着**不再往这个平台发**，历史关注者与消息随外键级联清理。
     *   这类操作在后台页面应当有二次确认（前端的事）。
     *
     * @param  \App\Modules\Media\Models\MediaAccount  $account  路由模型绑定
     * @return \Illuminate\Http\JsonResponse  统一响应体
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function destroy(MediaAccount $account): JsonResponse
    {
        $this->accounts->delete($account);

        return ApiResponse::ok();
    }

    /**
     * 校验入参（新建与编辑**共用一套**）。
     *
     * 边界/注意：
     *   1. `partial: true` 时全部字段变成 `sometimes`（编辑用）；
     *   2. **凭据字段不加 `nullable`** —— `nullable` 会把"传空串"转成 null，
     *      而我们**需要区分"空串（清空）"与"没传（保持）"**。
     *      所以这里只要求"是字符串"，空串照样通过，由服务层判断意图；
     *   3. `platform` / `type` / `encrypt_mode` / `status` 都**限定取值**：
     *      平台短键是代码里认的（用来挑 driver），写错会在"发内容时找不到 driver"，
     *      而那时错误信息离现场很远 —— 所以在入口就拦掉。
     *
     * @param  \Illuminate\Http\Request  $request  请求
     * @param  bool  $partial  是否为编辑（全部可选）
     * @return array<string, mixed>  已校验数据
     *
     * @throws \Illuminate\Validation\ValidationException  校验失败
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'platform' => [$req, 'string', 'in:'.implode(',', [
                MediaAccount::PLATFORM_WECHAT_OA,
                MediaAccount::PLATFORM_WECHAT_MINI,
            ])],
            'name' => [$req, 'string', 'max:64'],
            'type' => [$req, 'string', 'in:'.implode(',', [
                MediaAccount::TYPE_SERVICE,
                MediaAccount::TYPE_SUBSCRIPTION,
                MediaAccount::TYPE_MINI,
            ])],
            'app_id' => [$req, 'string', 'max:128'],
            // Token 是验签用的共享密钥（微信要求明文配置），长度 3~32
            'token' => ['sometimes', 'string', 'max:128'],
            // ⚠️ 这三个**不加 nullable**（见边界第 2 条）
            'app_secret' => ['sometimes', 'string', 'max:512'],
            'encoding_aes_key' => ['sometimes', 'string', 'max:512'],
            'encrypt_mode' => ['sometimes', 'string', 'in:'.implode(',', [
                MediaAccount::MODE_PLAIN,
                MediaAccount::MODE_COMPATIBLE,
                MediaAccount::MODE_SAFE,
            ])],
            'status' => ['sometimes', 'string', 'in:'.implode(',', [
                MediaAccount::STATUS_ACTIVE,
                MediaAccount::STATUS_DISABLED,
            ])],
            'remark' => ['sometimes', 'string', 'max:255'],
        ]);
    }
}
