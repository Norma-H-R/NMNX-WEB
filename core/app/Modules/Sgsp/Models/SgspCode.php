<?php

declare(strict_types=1);

/**
 * SgspCode —— SGSP 授权码的签发记录。
 *
 * ⚠️ 这张表**不是**授权状态的来源：
 *   SGSP 是 Ed25519 离线验签，码本身自带账户/到期/档位/产品；
 *   删掉这条记录不会让码失效，改这条记录也不会改变码的内容。
 *   它只用于后台查询、统计与追溯。
 *
 * @version 0.1.0
 * @since   2026-12-09
 */
namespace App\Modules\Sgsp\Models;

use Illuminate\Database\Eloquent\Model;

final class SgspCode extends Model
{
    protected $table = 'sgsp_codes';

    protected $guarded = [];

    protected $casts = [
        'login' => 'integer',
        'tier' => 'integer',
        'product' => 'integer',
        'expire_at' => 'integer',
        'demo' => 'boolean',
        'admin_id' => 'integer',
    ];
}
