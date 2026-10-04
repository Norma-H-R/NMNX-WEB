<?php

declare(strict_types=1);

/**
 * MediaAccountSeeder —— 自媒体接入账号的演示数据（模块 15 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：给后台的账号管理页灌几条能看的真数据（此前是页内死数据）。
 * 谁在调：`php artisan db:seed --class=MediaAccountSeeder`（**不进 DatabaseSeeder**，
 *        因为它属于"演示数据"，真实环境不该跑 —— 与 DemoDataSeeder 同一个规矩）。
 *
 * ## ⚠️ 凭据是**真加密**的，不是随便塞字符串
 *
 *   演示用的 AppSecret / EncodingAESKey 是**假值**（谁也用不了），
 *   但它们**照样走 `Encryptor`** 写入 —— 理由有两条：
 *     1. 演示数据要能**完整跑通界面**：只显示"已配置 + 末 4 位"，
 *        而提示串必须由**明文**算出来，所以必须加密存、读时解密；
 *     2. 更重要的是：**如果 seed 里的明文绕过了加密**，
 *        那么"这两列是密文"这个前提在开发环境就被破坏了 ——
 *        等到线上才发现"有的能解、有的解不开"，而那时已经分不清哪些是明文。
 *        宁可 seed 多一步，也不要留一个"开发环境本就如此"的口子。
 *
 * ## 一个前置条件
 *
 *   ⚠️ 需要 `CRYPTO_DRIVER=aes-gcm`（否则服务层会拒绝存凭据）。
 *   seed 里若加密未启用，**跳过凭据、只灌明文部分**并给出提示 ——
 *   不静默写明文（那正是要防的事）。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md
 */

namespace Database\Seeders;

use App\Modules\Crypto\Contracts\Encryptor;
use App\Modules\Media\Models\MediaAccount;
use Illuminate\Database\Seeder;

final class MediaAccountSeeder extends Seeder
{
    /**
     * 演示账号定义。
     *
     * @var list<array<string, mixed>>
     */
    private const ACCOUNTS = [
        [
            'platform' => MediaAccount::PLATFORM_WECHAT_OA,
            'name' => '南门拈星服务号',
            'type' => MediaAccount::TYPE_SERVICE,
            'app_id' => 'wx8f2a1c4e6b9d0f37',
            'token' => 'nmnx_service_token_2026',
            'encrypt_mode' => MediaAccount::MODE_SAFE,
            'remark' => '主服务号：推送版本发布与官方文章',
        ],
        [
            'platform' => MediaAccount::PLATFORM_WECHAT_OA,
            'name' => '南门拈星订阅号',
            'type' => MediaAccount::TYPE_SUBSCRIPTION,
            'app_id' => 'wx1b7c3d9e2f5a8046',
            'token' => 'nmnx_sub_token_2026',
            'encrypt_mode' => MediaAccount::MODE_COMPATIBLE,
            'remark' => '订阅号：日常动态与短内容',
        ],
        [
            'platform' => MediaAccount::PLATFORM_WECHAT_MINI,
            'name' => '南门拈星小程序',
            'type' => MediaAccount::TYPE_MINI,
            'app_id' => 'wxmini9a4e1f7c2b8d5306',
            'token' => 'nmnx_mini_token_2026',
            'encrypt_mode' => MediaAccount::MODE_SAFE,
            'remark' => '小程序：授权查询与设备管理入口',
        ],
    ];

    /**
     * 执行灌数。
     *
     * 用法：
     *   php artisan db:seed --class=MediaAccountSeeder
     *
     * 边界/注意：
     *   1. **幂等**：按 `platform + app_id`（表上的唯一键）判断已存在就跳过 ——
     *      重复跑不会造出重复账号（否则再跑一次就报唯一键冲突，看起来像坏了）；
     *   2. 第一条同平台账号设为默认（与服务的规则一致）。
     *
     * @param  \App\Modules\Crypto\Contracts\Encryptor  $encryptor  加密器（Laravel 自动注入）
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function run(Encryptor $encryptor): void
    {
        $canEncrypt = $encryptor->isEnabled();

        if (! $canEncrypt) {
            $this->command?->warn(
                '⚠️ 加密未启用（CRYPTO_DRIVER=null）：凭据将**不写入**（以免明文落进 _enc 列）。'
                .' 需要完整数据请先配置 CRYPTO_DRIVER=aes-gcm 与 CRYPTO_SECRET。'
            );
        }

        $created = 0;

        foreach (self::ACCOUNTS as $index => $row) {
            $exists = MediaAccount::query()
                ->where('platform', $row['platform'])
                ->where('app_id', $row['app_id'])
                ->exists();

            if ($exists) {
                continue;
            }

            $account = new MediaAccount;

            $account->fill([
                'platform' => $row['platform'],
                'name' => $row['name'],
                'type' => $row['type'],
                'app_id' => $row['app_id'],
                'token' => $row['token'],
                'encrypt_mode' => $row['encrypt_mode'],
                'status' => MediaAccount::STATUS_ACTIVE,
                'remark' => $row['remark'],
            ]);

            /*
             * 凭据：**走真加密**（见文件头）。加密没开就不写 ——
             * 那样界面会显示"未配置"，这是**诚实**的（它确实没配成）。
             */
            if ($canEncrypt) {
                $account->setAttribute('app_secret_enc', $encryptor->encrypt('demo-secret-'.$index.'-'.bin2hex(random_bytes(4))));
                $account->setAttribute('encoding_aes_key_enc', $encryptor->encrypt('demo-aeskey-'.$index.'-'.bin2hex(random_bytes(8))));
            }

            // 同平台第一条设为默认（与服务的规则保持一致）
            $account->is_default = ! MediaAccount::query()
                ->where('platform', $row['platform'])
                ->where('is_default', true)
                ->exists();

            $account->save();
            $created++;
        }

        $this->command?->info('自媒体账号：新增 '.$created.' 条（已存在的跳过）。');
    }
}
