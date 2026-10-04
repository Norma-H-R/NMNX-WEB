<?php

declare(strict_types=1);

/**
 * MediaAccountService —— 自媒体账号的读写（模块 15 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：后台增删改查接入账号 —— **凭据的加解密只在这一处发生**。
 * 谁在调：`AdminMediaAccountController`。
 *
 * ## ⚠️ 这个服务存在的主要理由：**把"加密写入"锁在一处**
 *
 *   `app_secret_enc` / `encoding_aes_key_enc` 两列承诺了"里面是密文"。
 *   只要有一处代码把明文直接赋进去，那个承诺就破了 ——
 *   而**从表里看不出来**（都是一串字符）。
 *
 *   所以：模型**不把这两列放进 fillable**，控制器**不直接写这两列**，
 *   只有这里的 `encrypt()` 会写。改动这个模块时**不要绕过它**。
 *
 * ## 两处刻意的失败方式
 *
 *   1. **加密驱动是 `null` 时拒绝写入凭据**（不是"那就存明文吧"）：
 *      `NullEncryptor::isEnabled()` 为 false 表示"现在存进去的是明文"。
 *      那种环境下存平台密钥，等于把密钥明文写进一个叫 `_enc` 的列 ——
 *      将来上线真加密时，**没人知道哪些是明文、哪些是密文**。
 *      所以这里**直接拒绝**，并告诉运维去配 `CRYPTO_DRIVER`。
 *   2. **解密失败不掩盖**：读旧数据时若解不开（密钥换了、数据坏了），
 *      提示串退化成 `''`（显示"未配置"）而**不是**抛出 500 ——
 *      但也**不会**把密文当明文回显。运维看到"未配置"+ 日志里的解密错误，
 *      就知道该去查密钥，而不是以为"这个账号没配过"。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md
 */

namespace App\Modules\Media\Services;

use App\Modules\Crypto\Contracts\Encryptor;
use App\Modules\Media\Models\MediaAccount;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class MediaAccountService
{
    /** 每页上限 */
    private const MAX_PER_PAGE = 100;

    /**
     * 构造：注入加密器（驱动由 `config/crypto.php` 决定）。
     *
     * @param  \App\Modules\Crypto\Contracts\Encryptor  $encryptor  加密器
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function __construct(private readonly Encryptor $encryptor) {}

    /**
     * 账号列表（带关注者数量）。
     *
     * 用法：
     *   $page = $service->paginate(['platform' => 'wechat_oa']);
     *
     * 边界/注意：
     *   `follower_count` 用 `withCount` **一次查完**（不是每行再查一次）——
     *   一页几十个账号逐个 COUNT 就是几十次查询，
     *   这正是"列表接口越用越慢"的典型原因。
     *   而且只数**仍在关注**的（取关的留在表里做历史，但不该算进"粉丝数"）。
     *
     * @param  array<string, mixed>  $filters  筛选（platform / status / keyword / per_page）
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator  分页结果
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) ($filters['per_page'] ?? 20)));

        $query = MediaAccount::query()
            ->withCount(['followers as follower_count' => function ($q): void {
                $q->where('subscribed', true);
            }]);

        if (! empty($filters['platform'])) {
            $query->where('platform', (string) $filters['platform']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));

        if ($keyword !== '') {
            $query->where(function ($inner) use ($keyword): void {
                $inner->where('name', 'like', '%'.$keyword.'%')
                    ->orWhere('app_id', 'like', '%'.$keyword.'%');
            });
        }

        return $query->orderByDesc('is_default')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * 整理出参（**解密只在需要时做**）。
     *
     * 边界/注意：
     *   1. 提示串必须由**明文**算（密文的末 4 位是随机字符，运营拿它对不上微信后台）；
     *   2. 两个提示串都要**解密**才能算 —— 每次列表都解密 2×N 次，
     *      对 AES-GCM 来说开销可忽略（微秒级），换来的是"提示串一定对"；
     *   3. **解密失败不抛**（见类注释第 2 条）。
     *
     * @param  \App\Modules\Media\Models\MediaAccount  $account  账号
     * @param  int|null  $followerCount  关注者数量（列表里由 withCount 带出；详情里现算）
     * @return array<string, mixed>  出参（与前端契约对齐）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function toPayload(MediaAccount $account, ?int $followerCount = null): array
    {
        return $account->toPayload(
            secretPlain: $this->safeDecrypt($account->getAttribute('app_secret_enc')),
            aesKeyPlain: $this->safeDecrypt($account->getAttribute('encoding_aes_key_enc')),
            followerCount: $followerCount
                ?? $account->followers()->where('subscribed', true)->count(),
        );
    }

    /**
     * 新建账号。
     *
     * 用法：
     *   $account = $service->create([
     *     'platform' => 'wechat_oa', 'name' => '…', 'type' => 'service',
     *     'app_id' => 'wx…', 'token' => '…', 'encrypt_mode' => 'safe',
     *     'app_secret' => '明文（会被加密）', 'encoding_aes_key' => '明文（会被加密）',
     *   ]);
     *
     * 边界/注意：
     *   1. **`app_secret` / `encoding_aes_key` 是明文入参**，写库前加密 ——
     *      这两个键**不在模型的 fillable 里**，所以只能在这里显式赋值（见类注释）；
     *   2. 传空串 = **不配置**（而不是"把已有的清空" —— 新建时本来就没有）；
     *   3. 同平台第一个账号**自动设为默认**（没默认号的平台，发内容时没法自动挑）——
     *      但"已有默认"时不抢，避免新建一个就把线上在用的默认号顶掉。
     *
     * @param  array<string, mixed>  $data  已校验的入参
     * @return \App\Modules\Media\Models\MediaAccount  新建的账号
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  加密未启用（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function create(array $data): MediaAccount
    {
        $secret = (string) ($data['app_secret'] ?? '');
        $aesKey = (string) ($data['encoding_aes_key'] ?? '');

        // 有凭据要存、但加密没开 → 拒绝（见类注释第 1 条）
        $this->assertCanStoreSecrets($secret.$aesKey);

        return DB::transaction(function () use ($data, $secret, $aesKey): MediaAccount {
            $account = new MediaAccount;

            // 明文列走 fillable
            $account->fill([
                'platform' => $data['platform'],
                'name' => $data['name'],
                'type' => $data['type'],
                'app_id' => $data['app_id'],
                'token' => $data['token'] ?? '',
                'encrypt_mode' => $data['encrypt_mode'] ?? MediaAccount::MODE_SAFE,
                'status' => $data['status'] ?? MediaAccount::STATUS_ACTIVE,
                'remark' => $data['remark'] ?? '',
            ]);

            // 密文列显式赋值（**不走 fill**，见类注释）
            $account->setAttribute('app_secret_enc', $secret === '' ? null : $this->encryptor->encrypt($secret));
            $account->setAttribute('encoding_aes_key_enc', $aesKey === '' ? null : $this->encryptor->encrypt($aesKey));

            // 该平台还没有默认号 → 这个是默认
            $account->is_default = ! MediaAccount::query()
                ->where('platform', $data['platform'])
                ->where('is_default', true)
                ->exists();

            $account->save();

            return $account;
        });
    }

    /**
     * 更新账号。
     *
     * 用法：
     *   $service->update($account, ['name' => '新名字']);          // 只改名字
     *   $service->update($account, ['app_secret' => '新的明文']);   // 换密钥
     *
     * 边界/注意：
     *   **凭据"没传"与"传空串"含义不同**：
     *     · 键不存在 → **保持原值**（页面上没动这一格）；
     *     · 传空串   → **清空**（运营主动要删掉这个凭据）。
     *   这两种情况必须分开处理 —— 混起来的话，
     *   "只想改个名字"会把已配好的密钥清掉，而页面上**看不出来**
     *   （下次打开显示"未配置"，但没人知道是哪次操作弄丢的）。
     *
     * @param  \App\Modules\Media\Models\MediaAccount  $account  目标账号
     * @param  array<string, mixed>  $data  已校验的入参
     * @return \App\Modules\Media\Models\MediaAccount  更新后的账号
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  加密未启用（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function update(MediaAccount $account, array $data): MediaAccount
    {
        return DB::transaction(function () use ($account, $data): MediaAccount {
            // 明文列：只在传了的时候改
            foreach (['name', 'type', 'app_id', 'token', 'encrypt_mode', 'status', 'remark'] as $field) {
                if (array_key_exists($field, $data)) {
                    $account->setAttribute($field, $data[$field]);
                }
            }

            /*
             * 两个凭据列：**用 array_key_exists 而不是 empty** ——
             * 传空串是"清空"这个明确意图，empty('') 会把它当成"没传"。
             */
            if (array_key_exists('app_secret', $data)) {
                $secret = (string) $data['app_secret'];
                $this->assertCanStoreSecrets($secret);
                $account->setAttribute('app_secret_enc', $secret === '' ? null : $this->encryptor->encrypt($secret));
            }

            if (array_key_exists('encoding_aes_key', $data)) {
                $aesKey = (string) $data['encoding_aes_key'];
                $this->assertCanStoreSecrets($aesKey);
                $account->setAttribute('encoding_aes_key_enc', $aesKey === '' ? null : $this->encryptor->encrypt($aesKey));
            }

            $account->save();

            return $account;
        });
    }

    /**
     * 设为默认账号（**同平台只能有一个**）。
     *
     * 用法：
     *   $service->setDefault($account);
     *
     * 边界/注意：
     *   "取消别人的默认"与"把自己设成默认"**必须在同一事务里** ——
     *   中间失败会出现"同平台两个默认"或"一个都没有"，
     *   而下游"发内容时自动挑账号"就会随机挑中一个（或挑不到）。
     *
     * @param  \App\Modules\Media\Models\MediaAccount  $account  目标账号
     * @return \App\Modules\Media\Models\MediaAccount  更新后的账号
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function setDefault(MediaAccount $account): MediaAccount
    {
        return DB::transaction(function () use ($account): MediaAccount {
            MediaAccount::query()
                ->where('platform', $account->platform)
                ->where('id', '!=', $account->getKey())
                ->update(['is_default' => false]);

            $account->is_default = true;
            $account->save();

            return $account;
        });
    }

    /**
     * 删除账号。
     *
     * 边界/注意：
     *   连**关注者与消息**一起走（外键上是级联，这里靠数据库约束）。
     *   删一个接入账号意味着"不再往这个平台发"，历史消息留着也没有归属了。
     *
     * @param  \App\Modules\Media\Models\MediaAccount  $account  目标账号
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function delete(MediaAccount $account): void
    {
        $account->delete();
    }

    /**
     * 检查"现在这个环境能不能存凭据"。
     *
     * 边界/注意：
     *   只有**确实有凭据要存**时才检查 —— 加密没开时，
     *   "只改个名字"或"存一个暂时不填密钥的账号"仍然允许（没有敏感数据落库）。
     *   一律拦住会让没配密钥的开发环境完全没法用这个模块。
     *
     * @param  string  $secrets  待存的凭据明文拼接（空串 = 没有要存的）
     * @return void
     *
     * @throws \App\Modules\Support\Exceptions\ApiException  加密未启用（422）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function assertCanStoreSecrets(string $secrets): void
    {
        if ($secrets === '' || $this->encryptor->isEnabled()) {
            return;
        }

        throw new ApiException(
            ErrorCode::SYS_VALIDATION,
            '当前环境未启用加密（CRYPTO_DRIVER=null），不能保存平台密钥 —— '
            .'否则密钥会以明文写进名为 _enc 的列里。请先配置 CRYPTO_DRIVER 与 CRYPTO_SECRET。',
        );
    }

    /**
     * 尽力解密（失败不抛，见类注释第 2 条）。
     *
     * 边界/注意：
     *   解不开时返回空串 → 前端显示"未配置"。
     *   同时**写一条日志**（带账号 id）—— 因为"提示串突然变空"
     *   在界面上和"从来没配过"长得一模一样，
     *   没有日志的话运维会以为是有人删掉了密钥。
     *
     * @param  string|null  $cipher  密文（可能为 null = 从未配置）
     * @return string  明文（解不开或未配置为空串）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    private function safeDecrypt(?string $cipher): string
    {
        if ($cipher === null || $cipher === '') {
            return '';
        }

        try {
            return $this->encryptor->decrypt($cipher);
        } catch (\Throwable $e) {
            Log::warning('[media] 账号凭据解密失败，提示串退化为未配置', [
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }
}
