<?php

declare(strict_types=1);

/**
 * AesGcmEncryptor —— AES-256-GCM 对称加密（模块 06 Crypto）
 *
 * 本文件属于 core（纯 API 后端）的 Crypto 模块。
 * 用途：需要"存起来但不想让人直接读到"的敏感字段 ——
 *       典型的就是自媒体平台的 `app_secret` / `encoding_aes_key`
 *       （那两张列的名字就叫 `*_enc`，**承诺了里面是密文**）。
 * 谁在调：业务侧只依赖 `Encryptor` 接口（`app(Encryptor::class)`），
 *       由 `CryptoServiceProvider` 按 `config/crypto.php` 的 driver 绑定。
 *
 * ## 为什么用 GCM 而不是 CBC
 *
 *   GCM 是**带认证的**加密（AEAD）：除了保密，还能发现密文/附加数据被改过一块。
 *   CBC 只保证保密 —— 攻击者改了密文，解密出来是垃圾，但**你发现不了**，
 *   于是"改了密文导致业务按垃圾数据走"这种问题会一路跑到很远才暴露。
 *
 * ## 载荷格式（**自带密钥标识，这是密钥轮换的前提**）
 *
 *   密文里带 `key_id`，所以**换密钥之后旧数据仍能解开**：
 *     解密时按载荷里记的 key_id 去密钥环取对应密钥，
 *     而不是一律用"当前密钥" —— 后者会让轮换当天所有旧密文全部报废。
 *
 *   拼装形式（点号分隔的 base64url 串）：
 *     `v1.<key_id>.<base64url(nonce)>.<base64url(tag)>.<base64url(ciphertext)>`
 *
 *   第一段是**格式版本号**：将来要换算法（比如上公钥体系）时，
 *   老密文还能按 v1 的规则解，新的写 v2 —— 不至于"一改算法，历史数据全废"。
 *
 * ## 两个必须守住的点
 *
 *   1. **nonce 必须每次随机且不重复**：GCM 下**同一密钥 + 重复 nonce**
 *      会直接泄漏明文异或结果（这是 GCM 被误用时最惨的失败模式）。
 *      所以这里每次 `random_bytes(12)`，**绝不复用**。
 *      12 字节是 GCM 的标准 nonce 长度，换来最好的性能与兼容性。
 *   2. **密钥来自配置，不写在代码里**：`KeyRing` 从 `config/crypto.php` 读，
 *      而那里读的是 `.env`。**密钥进版本库等于没有密钥。**
 *
 * @version 1.0.0
 * @since   2026-10-05
 * @see     docs/modules/06-crypto.md、config/crypto.php
 */

namespace App\Modules\Crypto\Encryptors;

use App\Modules\Crypto\Contracts\Encryptor;
use App\Modules\Crypto\KeyRing;
use RuntimeException;

final class AesGcmEncryptor implements Encryptor
{
    /** 载荷格式版本（写进第一段，供将来换算法） */
    private const VERSION = 'v1';

    /** 算法。**256 位密钥 + GCM** */
    private const CIPHER = 'aes-256-gcm';

    /** nonce 长度（GCM 标准 12 字节） */
    private const NONCE_BYTES = 12;

    /** 认证标签长度（16 字节是 GCM 的推荐值，安全余量最足） */
    private const TAG_BYTES = 16;

    /**
     * 构造。
     *
     * @param  \App\Modules\Crypto\KeyRing  $ring  密钥环（从配置里读，支持多密钥并存）
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    public function __construct(private readonly KeyRing $ring) {}

    /**
     * 当前密钥标识。
     *
     * @return string  形如 `k1`
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    public function keyId(): string
    {
        return $this->ring->currentKeyId();
    }

    /**
     * 当前加密是否真正生效。
     *
     * 边界/注意：
     *   这里恒为 **true** —— 能构造出这个对象，就说明用的是真算法。
     *   调用方用它来区分"现在存进去的是真密文"还是"透传的明文"，
     *   从而决定"要不要在界面上告诉用户这是敏感操作"。
     *
     * @return bool  恒为 true
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * 加密。
     *
     * 用法：
     *   $cipher = app(Encryptor::class)->encrypt('平台的 AppSecret');
     *   // 形如：v1.k1.8fJ...==.Qm9...==.xT2...==
     *
     * 边界/注意：
     *   **同样的明文两次加密结果不同**（每次随机 nonce）——
     *   这是**有意的**：如果两次结果一样，攻击者就能靠"密文相同"判断
     *   "这两个字段的值相同"（比如两个账号用了同一个密码）。
     *   所以**不要拿密文当去重键或做等值查询** —— 它不能这么用。
     *
     * @param  string  $plain  明文
     * @return string  载荷（自描述格式，内含 key_id）
     *
     * @throws \RuntimeException  系统不支持 aes-256-gcm，或加密失败
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    public function encrypt(string $plain): string
    {
        $keyId = $this->ring->currentKeyId();
        $key = $this->rawKey($this->ring->secret($keyId));

        // ⚠️ 每次都要新的随机 nonce（见类注释第 1 条）
        $nonce = random_bytes(self::NONCE_BYTES);

        $tag = '';

        $ciphertext = openssl_encrypt(
            $plain,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            self::TAG_BYTES,
        );

        if ($ciphertext === false) {
            throw new RuntimeException('加密失败：openssl_encrypt 返回 false。');
        }

        return implode('.', [
            self::VERSION,
            $keyId,
            $this->b64($nonce),
            $this->b64($tag),
            $this->b64($ciphertext),
        ]);
    }

    /**
     * 解密。
     *
     * 用法：
     *   $plain = app(Encryptor::class)->decrypt($payload);
     *
     * 边界/注意：
     *   1. **按载荷里的 key_id 取密钥**，不是用"当前密钥" ——
     *      这是密钥轮换后旧数据仍可解的唯一原因（见类注释）；
     *   2. 密文被改过、或换了密钥、或格式不对，一律**抛异常**而不是返回空串：
     *      返回空串会让业务把"解密失败"当成"这个字段本来就是空的"，
     *      于是静默地用一个空密钥去调平台接口 —— 那种故障很难查；
     *   3. 不做"猜格式"的兼容：不认识的第一段直接拒（宁可拒绝，不要猜错）。
     *
     * @param  string  $payload  encrypt() 产出的载荷
     * @return string  明文
     *
     * @throws \RuntimeException  载荷格式不对、密钥缺失、认证失败（被篡改）
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    public function decrypt(string $payload): string
    {
        $parts = explode('.', $payload);

        if (count($parts) !== 5) {
            throw new RuntimeException('密文格式不正确：应当是 5 段（版本、密钥标识、nonce、认证标签、密文）。');
        }

        [$version, $keyId, $nonceB64, $tagB64, $cipherB64] = $parts;

        if ($version !== self::VERSION) {
            throw new RuntimeException("不支持的密文版本 [{$version}]。");
        }

        if (! $this->ring->has($keyId)) {
            // 密钥环里没有这把 —— 多半是 .env 里删掉了旧密钥，而旧数据还在
            throw new RuntimeException("密钥环里没有 [{$keyId}]：可能是配置里删掉了仍在使用的旧密钥。");
        }

        $key = $this->rawKey($this->ring->secret($keyId));
        $nonce = $this->unb64($nonceB64);
        $tag = $this->unb64($tagB64);
        $ciphertext = $this->unb64($cipherB64);

        $plain = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
        );

        if ($plain === false) {
            /*
             * ⚠️ **不要把 openssl 的详细错误回给调用方/用户** ——
             *    那会把"密文被篡改"与"密钥不对"这类信息透露出去。
             *    真正的原因进日志（调用方按需记录），对外只有这一句。
             */
            throw new RuntimeException('解密失败：密文可能被篡改，或密钥不匹配。');
        }

        return $plain;
    }

    /**
     * 把配置里的密钥串规整成算法要的字节长度。
     *
     * 边界/注意：
     *   AES-256 要 **32 字节**密钥。配置里可能给：
     *     · 恰好 32 字节的原始串 → 直接用；
     *     · base64（`.env` 里最常见，因为二进制没法直接写）→ 解出来若正好 32 字节就用它；
     *     · 别的长度 → **用 SHA-256 派生**（哈希天然出 32 字节）。
     *   `hash(..., true)` 得到二进制摘要，**不是**十六进制字符串 ——
     *   后者是 64 字节，喂给 AES-256 会被 openssl 静默截断，等于把密钥强度砍半。
     *
     * @param  string  $secret  配置里的密钥串
     * @return string  32 字节原始密钥
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    private function rawKey(string $secret): string
    {
        if (strlen($secret) === 32) {
            return $secret;
        }

        $decoded = base64_decode($secret, true);

        if ($decoded !== false && strlen($decoded) === 32) {
            return $decoded;
        }

        // 兜底：哈希派生（也能让"人类可读的密钥"变成合规长度）
        return hash('sha256', $secret, true);
    }

    /**
     * base64url 编码（去掉 `+ / =`，便于放进 JSON 与 URL）。
     *
     * @param  string  $raw  原始字节
     * @return string  base64url 串
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * base64url 解码。
     *
     * 边界/注意：
     *   严格模式（第二个参数 true）—— 传进来的串一定是本类自己产出的，
     *   合法字符之外的内容说明数据被改过，**要让 base64 解码失败**，
     *   而不是尽量解出点东西来。
     *
     * @param  string  $encoded  base64url 串
     * @return string  原始字节
     *
     * @throws \RuntimeException  串不合法
     *
     * @version 1.0.0
     * @since   2026-10-05
     * @todo    无
     */
    private function unb64(string $encoded): string
    {
        // 补回被去掉的填充（base64url 惯例）
        $padded = strtr($encoded, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);

        $raw = base64_decode($padded, true);

        if ($raw === false) {
            throw new RuntimeException('密文分段不是合法的 base64。');
        }

        return $raw;
    }
}
