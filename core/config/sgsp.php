<?php

declare(strict_types=1);

/**
 * SGSP 授权服务（Rust 短钥签票服务）的连接配置。
 *
 * 为什么单独一个 config 文件：
 *   这套授权与现有的 NMNX License 模块（licenses 表 / 发码 / 吊销）**完全独立**，
 *   走的是独立的本地 HTTP 服务，不共用数据库与业务逻辑。混在 license.php 里
 *   以后很容易有人误以为它们是同一套。
 *
 * `base_url` 与 `token` 都只放在 `.env`：
 *   SGSP_BASE_URL=http://127.0.0.1:18080/x-xxxx
 *   SGSP_TOKEN=…
 * 端点只监听 127.0.0.1，不经过公网；token 不进代码仓库、不进日志。
 *
 * @version 0.1.0
 * @since   2026-12-09
 */
return [
    // 本地 Rust 服务的地址（含随机前缀），例如 http://127.0.0.1:18080/x-4bc0f64d0d847a9a
    'base_url' => env('SGSP_BASE_URL', ''),

    // 调用本地服务用的 Bearer 令牌；为空时服务层直接报"未配置"
    'token' => env('SGSP_TOKEN', ''),

    // 超时（秒）。本机调用，正常应在毫秒级；给 5 秒是兜底。
    'timeout' => (int) env('SGSP_TIMEOUT', 5),
];
