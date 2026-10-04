<?php

declare(strict_types=1);

/**
 * MediaAccount —— 自媒体接入账号（模块 15 Media）
 *
 * 本文件属于 core（纯 API 后端）的 Media 模块。
 * 用途：存"我们要往哪个平台发内容"的凭据与配置（公众号 / 小程序）。
 * 谁在调：`AdminMediaAccountController`（后台增删改查）。
 *
 * ## ⚠️ 这个模型最重要的一条规矩：**两个密文字段永不回显**
 *
 *   `app_secret_enc`（AppSecret）与 `encoding_aes_key_enc`（EncodingAESKey）
 *   是**平台凭据**，一旦泄漏，任何人都能以我们的名义调平台接口。
 *   所以：
 *     · 它们**只进不出** —— 出参里只有 `secret_hint` / `aes_key_hint`
 *       （形如 `****7f3a` 的末 4 位），供运营核对"配没配、配的是哪个"；
 *     · 前端类型里**根本没有明文字段**（`admin` 那份契约如此设计），
 *       所以"想回显明文"这件事在类型层面就做不出来。
 *
 * ## 加密走 06 Crypto，**不是**自己写
 *
 *   `app_secret_enc` 这个名字里的 `_enc` 承诺了"里面是密文"。
 *   写入前必须过 `Encryptor::encrypt()`（AES-256-GCM，见 Crypto 模块）。
 *   **不要把明文直接赋给这两列** —— 那会让列名变成一句谎话。
 *
 * @version 0.1.0
 * @since   2026-10-05
 * @see     docs/modules/15-media.md
 */

namespace App\Modules\Media\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class MediaAccount extends Model
{
    /** 平台：微信公众号 */
    public const PLATFORM_WECHAT_OA = 'wechat_oa';

    /** 平台：微信小程序 */
    public const PLATFORM_WECHAT_MINI = 'wechat_mini';

    /** 类型：服务号 */
    public const TYPE_SERVICE = 'service';

    /** 类型：订阅号 */
    public const TYPE_SUBSCRIPTION = 'subscription';

    /** 类型：小程序 */
    public const TYPE_MINI = 'mini';

    /** 加解密方式：明文（**不推荐**，微信官方默认但最不安全） */
    public const MODE_PLAIN = 'plain';

    /** 加解密方式：兼容（明文密文共存，不推荐） */
    public const MODE_COMPATIBLE = 'compatible';

    /** 加解密方式：安全（纯密文，**微信强烈推荐，我们默认它**） */
    public const MODE_SAFE = 'safe';

    /** 状态：启用 */
    public const STATUS_ACTIVE = 'active';

    /** 状态：停用 */
    public const STATUS_DISABLED = 'disabled';

    /**
     * 可批量赋值字段。
     *
     * ⚠️ **不含 `app_secret_enc` / `encoding_aes_key_enc`** ——
     *    那两个必须由服务层**加密后**写入，不能让请求直接灌进来。
     *    放进 fillable 的话，一次 `create($request->all())` 就能把明文写进"密文列"。
     *
     * ⚠️ 也不含 `is_default` —— 它是"同平台里挑一个当默认"的决策，
     *    涉及"把同平台其它账号的 `is_default` 置否"，必须在一个事务里做，
     *    不是单字段赋值（见服务的 `setDefault()`）。
     *
     * @var list<string>
     */
    protected $fillable = [
        'platform',
        'name',
        'type',
        'app_id',
        'token',
        'encrypt_mode',
        'status',
        'remark',
        'last_ok_at',
    ];

    /**
     * 隐藏字段。
     *
     * ⚠️ **冗余的一道保险**：即使某处 `toArray()` 了模型，
     *    密文也不会进 JSON。真正的控制点在出参（`toPayload()`），
     *    这里是"万一有人直接序列化模型"时的兜底 —— 密钥这种东西，
     *    防一道不够。
     *
     * @var list<string>
     */
    protected $hidden = ['app_secret_enc', 'encoding_aes_key_enc'];

    /**
     * 取字段的类型转换表。
     *
     * @return array<string, string>  字段 => cast 规则
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'last_ok_at' => 'datetime',
        ];
    }

    /**
     * 这个账号下的关注者。
     *
     * 用途：前端契约里的 `follower_count` 由它 COUNT 出来
     * （**不存冗余列** —— 存了就要在关注/取关两处同时维护，迟早漂）。
     *
     * @return HasMany<\App\Modules\Media\Models\MediaFollower, $this>  关注者
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function followers(): HasMany
    {
        return $this->hasMany(MediaFollower::class, 'account_id');
    }

    /**
     * 只取可用的账号（用于"发内容时挑账号"）。
     *
     * @param  Builder<MediaAccount>  $query  查询
     * @return Builder<MediaAccount>  过滤后的查询
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * 生成"提示串"（**末 4 位**，形如 `****7f3a`）。
     *
     * 用法：
     *   $hint = MediaAccount::hintOf('some-app-secret-7f3a');   // '****7f3a'
     *   $hint = MediaAccount::hintOf('');                       // ''（还没配）
     *
     * 边界/注意：
     *   1. **入参是明文** —— 这个方法只在"刚拿到明文、要写库并回显提示"时用；
     *      从库里读出来的是**密文**，密文的末 4 位**毫无意义**（它是随机的），
     *      所以**不能**拿密文来算提示串 ✗。
     *      要显示提示串，得先 `decrypt()` 再取末 4 位 —— 那是服务层的事
     *      （`toPayload()` 里做，且只在需要时）。
     *   2. 短于 4 位时**全部打码**（`****`）—— 3 位的密钥末 4 位就等于全暴露了。
     *
     * @param  string  $plain  明文凭据
     * @return string  提示串（空串表示未配置）
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public static function hintOf(string $plain): string
    {
        if ($plain === '') {
            return '';
        }

        return mb_strlen($plain) <= 4 ? '****' : '****'.mb_substr($plain, -4);
    }

    /**
     * 出参整形（**与前端 `MediaAccount` 契约逐字对齐**）。
     *
     * ⚠️ **这个方法必须拿到"已解密"的明文才能算提示串** ——
     *    所以调用方（服务层）负责先解密再传进来，见 `$secretPlain` / `$aesKeyPlain`。
     *    不这么做的话，提示串会是"密文的末 4 位"，那串字符毫无意义 ——
     *    运营拿它去和微信后台比对，会发现**怎么都对不上**（而且很难查为什么）。
     *
     * @param  string  $secretPlain  AppSecret 明文（未配置传空串；**仅用于生成提示串**）
     * @param  string  $aesKeyPlain  EncodingAESKey 明文（同上）
     * @param  int  $followerCount  关注者数量（由调用方 COUNT 出来）
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-05
     * @todo    无
     */
    public function toPayload(string $secretPlain = '', string $aesKeyPlain = '', int $followerCount = 0): array
    {
        return [
            'id' => (int) $this->getKey(),
            'platform' => (string) $this->platform,
            'name' => (string) $this->name,
            'type' => (string) $this->type,
            'app_id' => (string) $this->app_id,
            // ⚠️ 只给提示串，**永不回显明文**
            'secret_hint' => self::hintOf($secretPlain),
            // Token 是**验签用的共享密钥，不是口令** —— 微信官方要求明文配置，
            // 页面上要显示给他复制到微信后台，所以这里明文给（见规格文档）
            'token' => (string) $this->token,
            'aes_key_hint' => self::hintOf($aesKeyPlain),
            'encrypt_mode' => (string) $this->encrypt_mode,
            'is_default' => (bool) $this->is_default,
            'status' => (string) $this->status,
            'follower_count' => $followerCount,
            'last_ok_at' => $this->last_ok_at?->toIso8601String(),
            'remark' => (string) $this->remark,
        ];
    }
}
