<?php

declare(strict_types=1);

/**
 * CommentRequest —— 发表评论的入参校验（模块 10）
 *
 * 本文件属于 core（纯 API 后端）的 Blog 模块，按 `docs/modules/10-blog.md` 实现。
 * 用途：校验评论的载体（`target_type` / `target_id`）、父评论与正文。
 * 谁在调：CommentController::store()。
 *
 * ⚠️ `target_type` **允许 `blog` 与 `forum_post`**（原来只有 `blog`）。
 *    这条白名单是"能不能往某个对象上发评论"的唯一开关 ——
 *    漏加一种类型，表现是"**读得到、写不了**"：读接口不校验它，
 *    所以列表能正常返回，而发评论一律 422。这种半通状态很难一眼看出来。
 *
 * @version 0.2.0
 * @since   2026-10-04
 * @see     docs/modules/10-blog.md
 */

namespace App\Modules\Blog\Http\Requests;

use App\Modules\Blog\Models\Reaction;
use App\Modules\Blog\Services\ReactionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CommentRequest extends FormRequest
{
    /** 单条评论的最大字数 */
    private const MAX_BODY = 2000;

    /**
     * 是否允许本次请求。
     *
     * 用法：
     *   // 由框架在进控制器前调用
     *
     * 边界/注意：
     *   恒为 true —— 鉴权在路由中间件（`auth:member`）。
     *   "父评论是否属于同一个目标"这类**业务**校验放在 CommentService，
     *   因为它要用到数据库里的实际数据，而这里只该管"形状对不对"。
     *
     * @return bool 恒为 true
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * 校验规则。
     *
     * 用法：
     *   POST /api/v1/comments
     *   { "target_type":"blog", "target_id":12, "parent_id":451, "body":"…" }
     *
     * 边界/注意：
     *   1. `parent_id` 是**可选**的：不传就是顶层评论。
     *   2. 正文是纯文本，**不支持 Markdown**（模块文档决策 9 明说了）——
     *      评论再开一套渲染面，等于把一个 XSS 风险点复制一遍。
     *   3. `target_id` 只校验"是正整数"，**不在这里查它存不存在**：
     *      那样会多一次查询，而 CommentService 拼树时本来就要读目标。
     *
     * @return array<string, mixed>  校验规则
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function rules(): array
    {
        return [
            /*
             * ⚠️ **必须同时带上论坛**（原来只有 `TARGET_BLOG`）。
             *
             * 这里原先的 @todo 写着"论坛落地时把 forum_post 加进来"，但一直没加 ——
             * 而论坛**已经在跑**（公开读、发帖、后台管理都通了，库里也已有评论数据）。
             * 后果很隐蔽：**读得到、写不了** —— `GET /comments?target_type=forum_post`
             * 正常返回，但 `POST /comments` 一律 422「所选的 target type 无效」。
             * 前端接上评论框之后，用户在论坛帖下发评论会直接失败。
             *
             * 这个白名单是**白名单**：只放行"我们确实支持的对象类型"，
             * 加类型时要连 CommentService::bumpTargetCommentCount() 的分支一起加，
             * 否则会出现"评论落库了、但帖子上的评论数永远是 0"。
             */
            /*
             * ⚠️ 用 `Reaction::TARGET_FORUM_POST`（**模型**上的常量）而不是 `ReactionService` ——
             *    两个类各有一套目标类型常量，而 `forum_post` **只在 `Reaction` 模型上有**。
             *    写错会在运行时报 "Undefined constant"，而不是编译期报错，
             *    也就是说**只有真发一条论坛评论才会发现**。
             */
            'target_type' => ['required', 'string', Rule::in([
                ReactionService::TARGET_BLOG,
                Reaction::TARGET_FORUM_POST,
            ])],
            'target_id' => ['required', 'integer', 'min:1'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'body' => ['required', 'string', 'max:'.self::MAX_BODY],
        ];
    }

    /**
     * 取可交给 CommentService 的数据。
     *
     * 用法：
     *   $comment = $commentService->create($user, $request->toCommentData());
     *
     * 边界/注意：
     *   `parent_id` **只在请求里出现时才带键**。带上 `null` 和不带键
     *   在服务层是两种含义（前者被拒绝、后者是顶层），别把它们统一掉。
     *
     * @return array<string, mixed>  可交给 CommentService 的数据
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toCommentData(): array
    {
        $data = [
            'target_type' => (string) $this->string('target_type'),
            'target_id' => (int) $this->input('target_id'),
            'body' => (string) $this->string('body'),
        ];

        if ($this->filled('parent_id')) {
            $data['parent_id'] = (int) $this->input('parent_id');
        }

        return $data;
    }
}
