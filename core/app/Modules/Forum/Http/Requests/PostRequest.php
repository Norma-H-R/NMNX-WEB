<?php

declare(strict_types=1);

/**
 * PostRequest —— 发帖 / 编辑的入参校验（模块 11）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块，按 `docs/modules/11-forum.md` 实现。
 * 用途：校验会员提交的帖子，并提供 `toPostData()`。
 * 谁在调：MemberForumController::store() / update()。
 *
 * 两个要点：
 *   1. **新建与编辑共用一份规则**，靠 `$this->isMethod('POST')` 区分"必填"与"可选"。
 *      拆成两个类的话，两边的字段清单会立刻开始漂移。
 *   2. **`board_id` 在编辑时是 `prohibited`（传了就报错），不是忽略** ——
 *      换版块要同时维护两个版块的计数，而且"帖子跑到别的版块"会让原版块的
 *      讨论上下文断掉。真要移动帖子，那是后台的 `forum.post.move` 权限。
 *      用 `prohibited` 而不是默默忽略：默默忽略会让调用方以为换成功了。
 *
 * ⚠️ `slug` / `is_pinned` / `status` **都不在规则里**：
 *   slug 由后端生成；置顶与下架是后台动作，会员发帖不能碰。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PostRequest extends FormRequest
{
    /** 一个帖子最多允许的标签数 */
    private const MAX_TAGS = 10;

    /**
     * 是否允许本次请求。
     *
     * 边界/注意：
     *   恒为 true —— 会员身份由路由的 `auth:member` 保证，
     *   "这帖是不是我的"由 ForumService 判（返回 404 而不是 403）。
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
     *   POST /api/v1/member/forum/posts            { "board_id":1, "title":"…", "body_md":"…" }
     *   PUT  /api/v1/member/forum/posts/12         { "title":"新标题" }
     *
     * 边界/注意：
     *   1. `board_id` 用 `exists:forum_boards,id` 校验存在性 ——
     *      不校验的话会撞外键约束，报出来的是数据库错误（500）而不是友好的 422。
     *   2. 编辑时 `board_id` 是 `prohibited`，见类注释第 2 条。
     *   3. `body_md` 上限 20 万字符：够长（约 200KB 纯文本），
     *      但能挡住"把文件塞进正文"这种误用。
     *
     * @return array<string, mixed>  校验规则
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function rules(): array
    {
        $isCreate = $this->isMethod('POST');

        return [
            'board_id' => $isCreate
                ? ['required', 'integer', 'exists:forum_boards,id']
                // 编辑时**传了就报错**：换版块要走后台的 move 权限
                : ['prohibited'],
            'title' => [$isCreate ? 'required' : 'sometimes', 'string', 'max:160'],
            'body_md' => [$isCreate ? 'required' : 'sometimes', 'string', 'max:200000'],
            'excerpt' => ['sometimes', 'nullable', 'string', 'max:500'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_TAGS],
            'tags.*' => ['string', 'max:32'],
        ];
    }

    /**
     * 取本次请求真正提交的字段。
     *
     * 边界/注意：
     *   只放**请求里出现过的键** —— 编辑是部分更新，
     *   "只改标题"的请求不能把正文清空。
     *
     * @return array<string, mixed>  可交给 ForumService 的数据
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toPostData(): array
    {
        $data = [];

        if ($this->has('board_id')) {
            $data['board_id'] = (int) $this->input('board_id');
        }

        foreach (['title', 'body_md', 'excerpt'] as $field) {
            if ($this->has($field)) {
                $data[$field] = $this->input($field);
            }
        }

        if ($this->has('tags')) {
            $data['tags'] = array_values((array) $this->input('tags', []));
        }

        return $data;
    }
}
