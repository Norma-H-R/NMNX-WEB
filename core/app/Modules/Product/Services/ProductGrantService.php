<?php

declare(strict_types=1);

/**
 * ProductGrantService —— 产品试用资格的业务规则（模块 14 的延伸）
 *
 * 本文件属于 core（纯 API 后端）的 Product 模块，按 `docs/modules/14-product.md` 实现。
 * 用途：资格的发放（后台 / 用户自助）、撤销、查询。规则全在这里，Controller 只做转发。
 * 谁在调：AdminProductController（发放/撤销/列表）、MemberProductController（自助领取/我的）。
 *
 * 三条业务规则（都在下面各方法的注释里写清了理由）：
 *   1. **一个用户对一个产品只有一条资格记录** —— 重复发放/领取是**续期**，不是新增。
 *      表上的唯一索引 `(product_id, user_id)` 兜住这件事。
 *   2. **自称领取是幂等的**：已经有有效资格就原样返回，不报错也不重复发。
 *      用户连点两次按钮、网络重试，都不该看到报错。
 *   3. **`planned`（规划中）的产品不能领** —— 还没做出来的东西没有"试用"可言，
 *      让它可领只会产出一堆指向空产品的资格记录。
 *
 * ⚠️ 与 License 模块（模块 03）无关：那边是 **EA 客户端 + 机器维度 + license_key**，
 *    这里是 **站内会员 + 用户维度**。两者名字相似但用途完全不同，见模型的注释。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/14-product.md
 */

namespace App\Modules\Product\Services;

use App\Models\User;
use App\Modules\Product\Models\Product;
use App\Modules\Product\Models\ProductGrant;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ProductGrantService
{
    /** 资格列表每页条数 */
    private const PER_PAGE = 20;

    /**
     * 后台发放时的默认有效期（天）。传 null 表示永久。
     *
     * ⚠️ 刻意是 `public`：控制器要拿它做"没传 days 时用默认值"的判断，
     *    写成 private 就得在控制器里再抄一遍 30 —— 两处迟早不一致。
     */
    public const DEFAULT_DAYS = 30;

    /** 用户自助领取的有效期（天）—— 比后台发的短，因为它是不经审核的 */
    private const SELF_CLAIM_DAYS = 7;

    /** 单次发放允许的最大天数（挡住"发一万年"这种误操作） */
    private const MAX_DAYS = 3650;

    /**
     * 某个产品的资格列表（后台）。
     *
     * 用法：
     *   $page = $grantService->listForProduct($product, ['status' => 'active']);
     *
     * 边界/注意：
     *   1. **带出用户信息**（`with('user')`）—— 列表要显示"谁领了"，
     *      不预加载的话 20 行就是 20 次查询。
     *   2. `status` 只筛 `active` / `revoked`；**"已过期"不是筛选项** ——
     *      它是算出来的，筛它得写成 `where('expires_at', '<', now())`。
     *      调用方要"只看有效的"应当用 `effective` 参数（下面处理）。
     *
     * @param  Product  $product  目标产品
     * @param  array{status?: string|null, effective?: bool|null}  $filters  筛选
     * @return LengthAwarePaginator  分页结果
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function listForProduct(Product $product, array $filters = []): LengthAwarePaginator
    {
        $query = ProductGrant::query()
            ->with(['user:id,name,public_id'])
            ->where('product_id', $product->getKey());

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // "只看现在有效的"：status 是 active 且（永不过期 或 还没到期）
        if (! empty($filters['effective'])) {
            $query->where('status', ProductGrant::STATUS_ACTIVE)
                ->where(function ($sub): void {
                    $sub->whereNull('expires_at')->orWhere('expires_at', '>', now());
                });
        }

        return $query->orderByDesc('granted_at')->paginate(self::PER_PAGE);
    }

    /**
     * 我的资格列表（用户侧）。
     *
     * 用法：
     *   $grants = $grantService->listMine($user);
     *
     * 边界/注意：
     *   带上产品（`with('product')`）—— 用户要看的是"我有哪些产品的资格"，
     *   只给 product_id 还得让前端再查一遍。
     *   不分页（一个用户的资格数量级很小），但按领取时间倒序。
     *
     * @param  User  $user  当前登录会员
     * @return Collection<int, ProductGrant>  资格集合
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function listMine(User $user): Collection
    {
        return ProductGrant::query()
            ->with(['product:id,slug,name,version,status,hue'])
            ->where('user_id', $user->getKey())
            ->orderByDesc('granted_at')
            ->get();
    }

    /**
     * 我有没有某个产品的有效资格。
     *
     * 用法：
     *   $grant = $grantService->findEffective($user, $product);   // 没有则 null
     *
     * 边界/注意：
     *   `expires_at` 为 null 的记录**算有效**（永久资格）——
     *   这个判断写在模型的 `isEffective()` 里，这里不再重复写一遍，
     *   否则两处迟早会不一致（一处加了 null 判断、另一处忘了）。
     *
     * @param  User  $user  当前登录会员
     * @param  Product  $product  目标产品
     * @return ProductGrant|null  有效资格，没有则 null
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function findEffective(User $user, Product $product): ?ProductGrant
    {
        $grant = ProductGrant::query()
            ->where('product_id', $product->getKey())
            ->where('user_id', $user->getKey())
            ->first();

        return ($grant !== null && $grant->isEffective()) ? $grant : null;
    }

    /**
     * 发放资格（后台）。
     *
     * 用法：
     *   $grant = $grantService->grant($product, $user, 30, '内测用户');
     *   $grant = $grantService->grant($product, $user, null);   // 永久
     *
     * 边界/注意：
     *   1. **`updateOrCreate` 而不是 `create`**：表上有 `(product_id, user_id)` 唯一索引，
     *      直接 create 在重复发放时会撞唯一约束报 500。这里的语义是"续期"——
     *      覆盖 `granted_at` / `expires_at`，并把状态重新置回 `active`
     *      （一个人被撤销过再被发放，应当恢复有效，而不是继续 revoked）。
     *   2. `days` 传 null 表示**永久**（`expires_at = null`），不是"0 天"。
     *   3. `days` 上限 3650（约 10 年）：挡住把 100000 这种数字误填进去 ——
     *      那种记录在界面上会显示成一串看不懂的日期。
     *
     * @param  Product  $product  目标产品
     * @param  User  $user  被授权的会员
     * @param  int|null  $days  有效天数；传 null 表示永久
     * @param  string  $note  备注
     * @param  string  $source  来源（admin / self）
     * @return ProductGrant 发放后的资格记录
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function grant(
        Product $product,
        User $user,
        ?int $days = self::DEFAULT_DAYS,
        string $note = '',
        string $source = ProductGrant::SOURCE_ADMIN,
    ): ProductGrant {
        if ($days !== null && ($days < 1 || $days > self::MAX_DAYS)) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '有效期必须在 1~'.self::MAX_DAYS.' 天之间');
        }

        return DB::transaction(function () use ($product, $user, $days, $note, $source): ProductGrant {
            $grant = ProductGrant::query()
                ->where('product_id', $product->getKey())
                ->where('user_id', $user->getKey())
                ->first() ?? new ProductGrant;

            $grant->product_id = $product->getKey();
            $grant->user_id = $user->getKey();
            $grant->status = ProductGrant::STATUS_ACTIVE;
            $grant->source = $source;
            $grant->granted_at = now();
            // null = 永久。刻意不把"永久"算成一个很大的日期，见模型注释
            $grant->expires_at = $days === null ? null : now()->addDays($days);
            // 重新发放时把撤销痕迹清掉：这条路走完它就是一条有效记录
            $grant->revoked_at = null;

            if ($note !== '') {
                $grant->note = $note;
            }

            $grant->save();

            return $grant->load(['user:id,name,public_id', 'product:id,slug,name,version,status,hue']);
        });
    }

    /**
     * 用户自助领取。
     *
     * 用法：
     *   $grant = $grantService->claim($product, $user);
     *
     * 边界/注意：
     *   1. **幂等**：已经有有效资格就**原样返回那一条**，不报错、不重复发。
     *      用户连点两下按钮、网络重试，都不该看到报错 —— 那是最容易被投诉的体验问题。
     *   2. **`planned` 的产品不能领**：还没做出来的东西没有"试用"可言。
     *      让它可领就会产出一堆指向空产品的资格记录，后台列表也会变脏。
     *   3. 已过期/已撤销的**可以重新领**（走上面 `grant()` 的续期逻辑）。
     *   4. 自助领取的有效期比后台发的短（7 天 vs 30 天），因为它不经审核。
     *
     * @param  Product  $product  目标产品
     * @param  User  $user  当前登录会员
     * @return ProductGrant 资格记录（可能是已有的那条）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function claim(Product $product, User $user): ProductGrant
    {
        if ($product->status === Product::STATUS_PLANNED) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '该产品还在规划中，暂不开放试用');
        }

        $existing = $this->findEffective($user, $product);

        if ($existing !== null) {
            // 已经有有效资格 —— 原样返回，不续期。
            // 若在这里"顺便续期"，用户每次点按钮都能把有效期往后推，等于无限试用
            return $existing->load(['product:id,slug,name,version,status,hue']);
        }

        return $this->grant(
            $product,
            $user,
            self::SELF_CLAIM_DAYS,
            '',
            ProductGrant::SOURCE_SELF,
        );
    }

    /**
     * 撤销资格（后台）。
     *
     * 用法：
     *   $grant = $grantService->revoke($grant);
     *
     * 边界/注意：
     *   1. **撤销不是删除**：记录留着，`status` 改 `revoked` 并记 `revoked_at`。
     *      删掉的话，"这个人曾经有过资格吗"就查不到了，而那是审计要回答的问题。
     *   2. 撤销后用户**可以再次领取**（`claim()` 会走续期）——
     *      如果需要"禁止某人再领"，那是另一个功能（黑名单），不要拿撤销当封禁。
     *
     * @param  ProductGrant  $grant  目标资格记录
     * @return ProductGrant 更新后的记录
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function revoke(ProductGrant $grant): ProductGrant
    {
        $grant->status = ProductGrant::STATUS_REVOKED;
        $grant->revoked_at = now();
        $grant->save();

        return $grant->load(['user:id,name,public_id', 'product:id,slug,name,version,status,hue']);
    }

    /**
     * 单条资格的出参形状。
     *
     * 用法：
     *   $payload = $grantService->toPayload($grant);
     *
     * 边界/注意：
     *   1. `effective` 与 `remaining_days` 是**算出来的**，不是表里的列 ——
     *      但它们必须由后端给：前端自己算的话，客户端时钟不准就会出现
     *      "界面显示还有 3 天，实际已经过期"。服务器时间才是唯一权威。
     *   2. `remaining_days` 为 **null 表示永久**，`0` 表示已过期 ——
     *      前端要按这两个不同的值分别渲染（"永久有效" vs "已过期"）。
     *
     * @param  ProductGrant  $grant  资格记录
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toPayload(ProductGrant $grant): array
    {
        $user = $grant->relationLoaded('user') ? $grant->user : null;
        $product = $grant->relationLoaded('product') ? $grant->product : null;

        return [
            'id' => (int) $grant->getKey(),
            'status' => (string) $grant->status,
            'source' => (string) $grant->source,
            /** 当前是否有效（后端算好，见上面第 1 条） */
            'effective' => $grant->isEffective(),
            /** 剩余天数：null = 永久有效，0 = 已过期 */
            'remaining_days' => $grant->remainingDays(),
            'note' => (string) $grant->note,
            'granted_at' => $grant->granted_at?->toIso8601String(),
            'expires_at' => $grant->expires_at?->toIso8601String(),
            'revoked_at' => $grant->revoked_at?->toIso8601String(),
            'user' => $user === null ? null : [
                'id' => (int) $user->getKey(),
                'public_id' => $user->public_id,
                'name' => (string) $user->name,
            ],
            'product' => $product === null ? null : [
                'id' => (int) $product->getKey(),
                'slug' => (string) $product->slug,
                'name' => (string) $product->name,
                'version' => (string) $product->version,
            ],
        ];
    }
}
