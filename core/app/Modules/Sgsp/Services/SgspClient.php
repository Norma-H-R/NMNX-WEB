<?php

declare(strict_types=1);

/**
 * SgspClient —— 本地 SGSP 授权服务的 PHP 客户端。
 *
 * 本文件属于 core 的 **SGSP 授权模块**，与 `App\Modules\License`（NMNX 授权码）
 * 是两套完全独立的体系：
 *   - License 模块：数据库存码、查库判定、机器绑定、吊销；
 *   - SGSP：Ed25519 签名码 + 短周期心跳口令，签名与验签都在 Rust 服务里完成。
 *
 * 为什么走 HTTP 而不是执行本地程序：
 *   PHP-FPM 的 `disable_functions` 禁用了 exec / system / proc_open / shell_exec，
 *   所以 PHP 进程无法直接调用命令行签发工具；只能通过本机 127.0.0.1 的 HTTP 服务。
 *
 * 安全边界：
 *   1. 只允许连回环地址（由配置与 Rust 服务双重约束）；
 *   2. 令牌只从 config 读取，不写日志、不返回给调用方；
 *   3. Rust 服务返回的 4xx/5xx 统一转成 ApiException，不把内部细节原样抛给客户端。
 *
 * @version 0.1.0
 * @since   2026-12-09
 */
namespace App\Modules\Sgsp\Services;

use App\Modules\Support\ApiException;
use App\Modules\Support\ErrorCode;
use Illuminate\Support\Facades\Http;

final class SgspClient
{
    /**
     * 签发一枚 v2 初始授权码（长钥在签发机上签，服务端只转发）。
     *
     * 用法：
     *   $result = $client->issue(['login' => 51234567, 'days' => 30, 'tier' => 'pro']);
     *   $result['code'];      // 128 字符授权码
     *   $result['license'];   // 解析后的字段
     *
     * @param  array<string, mixed>  $payload  与 sgsp-keygen issue 相同的参数
     * @return array<string, mixed>
     *
     * @throws ApiException 授权服务未配置 / 不可用 / 返回错误
     */
    public function issue(array $payload): array
    {
        return $this->post('/issue', $payload);
    }

    /**
     * 为一张初始码签发短周期心跳口令（短钥，TTL 由服务端配置，默认 60 秒）。
     *
     * 用法：
     *   $result = $client->token($code);
     *   $result['token'];       // v3 口令（128 字符）
     *   $result['expires_at'];  // Unix 秒
     *
     * @param  string  $code  用户手里的 v2 初始授权码
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function token(string $code): array
    {
        return $this->post('/token', ['code' => $code]);
    }

    /**
     * 校验初始码或心跳口令。
     *
     * 用法：
     *   $result = $client->verify([
     *       'code' => $code,
     *       'token' => $token,
     *       'login' => 51234567,
     *       'company' => 'ICMarketsSC Ltd',
     *       'product' => 1,
     *       'tier' => 2,
     *   ]);
     *   $result['ok'];        // bool
     *   $result['reason'];    // 中文原因
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function verify(array $payload): array
    {
        return $this->post('/verify', $payload);
    }

    /**
     * 统一 POST：拼 URL、带令牌、做错误映射。
     *
     * @param  string  $path  /issue | /token | /verify
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function post(string $path, array $payload): array
    {
        $base = rtrim((string) config('sgsp.base_url'), '/');
        $token = (string) config('sgsp.token');

        if ($base === '' || $token === '') {
            throw new ApiException(ErrorCode::SYS_INTERNAL, 'SGSP 授权服务未配置');
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout((int) config('sgsp.timeout', 5))
                ->post($base.$path, $payload);
        } catch (\Throwable $e) {
            // 不把底层异常（可能含地址/栈）返回给调用方，只记一条业务错误。
            throw new ApiException(ErrorCode::SYS_INTERNAL, 'SGSP 授权服务不可用');
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            $message = is_array($body) && isset($body['error']) && is_string($body['error'])
                ? $body['error']
                : 'SGSP 授权服务返回错误';

            throw new ApiException(ErrorCode::SYS_INTERNAL, $message, [
                'upstream_status' => $response->status(),
            ]);
        }

        return $body;
    }
}
