<?php

declare(strict_types=1);

/**
 * SgspClient —— 本地 SGSP 授权服务的 PHP 客户端。
 *
 * 本文件属于 core 的 **SGSP 授权模块**，与 `App\Modules\License`（NMNX 授权码）
 * 是两套完全独立的体系。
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
 * @version 0.2.0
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
     * @param  array<string, mixed>  $payload  与 sgsp-keygen issue 相同的参数
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function issue(array $payload): array
    {
        return $this->request('POST', '/issue', $payload);
    }

    /**
     * 为一张初始码签发短周期心跳口令（短钥，TTL 由服务端配置，默认 60 秒）。
     *
     * @param  string  $code
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function token(string $code): array
    {
        return $this->request('POST', '/token', ['code' => $code]);
    }

    /**
     * 校验初始码或心跳口令。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function verify(array $payload): array
    {
        return $this->request('POST', '/verify', $payload);
    }

    /**
     * 短钥服务状态：健康检查 + 叶子证书（证书到期时间与长公钥）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function status(): array
    {
        $health = $this->request('GET', '/health');
        $leaf = $this->request('GET', '/leaf');

        return [
            'ok' => (bool) ($health['ok'] ?? false),
            'leaf_exp' => $health['leaf_exp'] ?? null,
            'token_ttl' => $health['token_ttl'] ?? null,
            'long_pub' => $leaf['long_pub'] ?? null,
            'cert' => $leaf['cert'] ?? null,
        ];
    }

    /**
     * 统一请求：拼 URL、带令牌、做错误映射。
     *
     * @param  string  $method  GET | POST
     * @param  string  $path    /issue | /token | /verify | /health | /leaf
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function request(string $method, string $path, array $payload = []): array
    {
        $base = rtrim((string) config('sgsp.base_url'), '/');
        $token = (string) config('sgsp.token');

        if ($base === '' || $token === '') {
            throw new ApiException(ErrorCode::SYS_INTERNAL, 'SGSP 授权服务未配置');
        }

        try {
            $pending = Http::withToken($token)
                ->acceptJson()
                ->timeout((int) config('sgsp.timeout', 5));

            $response = $method === 'GET'
                ? $pending->get($base.$path)
                : $pending->post($base.$path, $payload);
        } catch (\Throwable $e) {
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
