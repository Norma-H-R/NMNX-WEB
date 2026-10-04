<?php

declare(strict_types=1);

/**
 * ForumService —— 论坛的业务规则层（模块 11）
 *
 * 本文件属于 core（纯 API 后端）的 Forum 模块，按 `docs/modules/11-forum.md` 实现。
 * 用途：版块与帖子的读写规则全在这里。Controller 只做参数转发。
 * 谁在调：PublicForumController、AdminForumController。
 *
 * 三处与博客**有意不同**（规格定的，别照搬博客的写法）：
 *   1. **列表排序固定**：置顶在前，其余按 `last_reply_at` 倒序。
 *      ⚠️ 不是按发帖时间 —— 一篇半年前的帖被回复后要浮上来，
 *      否则论坛就退化成"信息流"，讨论会断掉。
 *   2. **`is_pinned` 不经 `fillable`**（模型里刻意排除），
 *      所以置顶只能靠这里的 `forceFill()`。让发帖接口能直接置顶，
 *      等于给普通会员一个版主能力。
 *   3. **评论与互动不在这个文件里**：它们走通用层
 *      （`CommentService` / `ReactionService`），`target_type = 'forum_post'`。
 *      **本文件里搜不到"评论树""点赞"这类实现** —— 那正是当初把评论做成通用多态的目的。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/11-forum.md
 */

namespace App\Modules\Forum\Services;

use App\Models\User;
use App\Modules\Forum\Models\ForumBoard;
use App\Modules\Forum\Models\ForumPost;
use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ForumService
{
    /** 列表每页条数 */
    private const PER_PAGE = 20;

    /** slug 生成时最多尝试的序号（`t-{board}-{n}` 的 n 上限） */
    private const SLUG_MAX_TRY = 500;

    /** 摘要自动截取的字数 */
    private const EXCERPT_LENGTH = 120;

    /**
     * 版块列表（公开）。
     *
     * 用法：
     *   $boards = $forumService->boards();
     *
     * 边界/注意：
     *   按 `sort` 排，同序按 `id` —— `sort` 是运营手工排的，
     *   同序若不指定次级排序，不同数据库返回的顺序会不一样。
     *   出参里的 `post_count` / `reply_count` / `last_reply_at` 都是**冗余列**，
     *   直接读，不要在这里 COUNT（版块列表每次都 COUNT 会拖垮首页）。
     *
     * @return Collection<int, ForumBoard>  版块集合
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function boards(): Collection
    {
        return ForumBoard::query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
    }

    /**
     * 帖子列表（公开）。
     *
     * 用法：
     *   $page = $forumService->publicList(['board' => 'strategy', 'keyword' => '止盈']);
     *
     * 边界/注意：
     *   1. **排序规则是规格里定死的**：`is_pinned desc` 然后 `last_reply_at desc`。
     *      两级排序缺一不可 —— 只按 `last_reply_at` 排，置顶帖会沉下去；
     *      只按 `is_pinned` 排，置顶帖之间、普通帖之间的顺序就是随机的。
     *   2. 只出 `status = normal`（已下架的不该被公众看到）。
     *   3. `last_reply_at` 可能为 null（**还没人回复的新帖**）。
     *      排序时 null 要按"最久远"处理，否则新帖会因为 null 排到最前而压住热帖 ——
     *      MySQL 的 `DESC` 里 null 排最后，正好是我们想要的，但**别依赖这个默认**，
     *      显式写成"按创建时间兜底"更稳。
     *
     * @param  array{board?: string|null, keyword?: string|null}  $filters  筛选条件
     * @return LengthAwarePaginator  分页结果
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function publicList(array $filters = []): LengthAwarePaginator
    {
        $query = ForumPost::query()
            ->with(['author:id,name,public_id', 'board:id,slug,name,hue'])
            ->where('status', ForumPost::STATUS_NORMAL);

        if (! empty($filters['board'])) {
            $boardId = ForumBoard::query()->where('slug', $filters['board'])->value('id');

            // 版块不存在就直接给空结果，而不是忽略这个筛选条件 ——
            // 忽略的话用户会以为"这个版块有这些帖"，实际是全站的帖
            $query->where('board_id', $boardId ?? 0);
        }

        if (! empty($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('title', 'like', "%{$keyword}%")
                    ->orWhere('excerpt', 'like', "%{$keyword}%");
            });
        }

        /*
         * 每页条数：**可配，但必须夹上限**。
         *
         * 原来这里写死 `self::PER_PAGE`（20），于是前端传 `?per_page=50` 也不认 ——
         * 官网列表只显示 20 条（库里 45 条），**看起来像"数据丢了"**，
         * 而且前端完全无法察觉（它以为自己要了 50，拿回来 20，不报错）。
         *
         * 上限 50 的道理和别处一样：不限的话一个请求就能把库拖死。
         */
        $perPage = min(50, max(1, (int) ($filters['per_page'] ?? self::PER_PAGE)));

        return $query
            ->orderByDesc('is_pinned')
            ->orderByRaw('COALESCE(last_reply_at, created_at) DESC')
            ->paginate($perPage);
    }

    /**
     * 按 slug 取帖子详情（公开）。
     *
     * 用法：
     *   $post = $forumService->findPublicBySlug('t-strategy-12');
     *
     * 边界/注意：
     *   已下架的帖子抛 `SYS_NOT_FOUND`（不是 403）—— 403 等于确认"这里有一篇隐藏帖"。
     *
     * @param  string  $slug  对外标识
     * @return ForumPost 详情（已带作者与版块）
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function findPublicBySlug(string $slug): ForumPost
    {
        $post = ForumPost::query()
            ->with(['author:id,name,public_id', 'board:id,slug,name,hue'])
            ->where('slug', $slug)
            ->where('status', ForumPost::STATUS_NORMAL)
            ->first();

        if ($post === null) {
            throw new ApiException(ErrorCode::SYS_NOT_FOUND);
        }

        return $post;
    }

    /**
     * 后台列表（跨版块，含已下架）。
     *
     * 用法：
     *   $page = $forumService->adminList(['keyword' => '止盈', 'board' => 'strategy']);
     *
     * 边界/注意：
     *   与公开列表的区别：**不筛 `status`**（后台要看得到已下架的），
     *   排序改成 `created_at` 倒序 —— 后台关心的是"最近提交了什么"，
     *   而不是"哪个帖子最热"。置顶帖在后台也不该被顶到最前。
     *
     * @param  array{board?: string|null, keyword?: string|null}  $filters  筛选条件
     * @return LengthAwarePaginator  分页结果
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    按状态筛（等后台需求）
     */
    public function adminList(array $filters = []): LengthAwarePaginator
    {
        $query = ForumPost::query()
            ->with(['author:id,name,public_id', 'board:id,slug,name,hue']);

        if (! empty($filters['board'])) {
            $boardId = ForumBoard::query()->where('slug', $filters['board'])->value('id');
            $query->where('board_id', $boardId ?? 0);
        }

        if (! empty($filters['keyword'])) {
            $keyword = $filters['keyword'];
            $query->where(function ($sub) use ($keyword): void {
                $sub->where('title', 'like', "%{$keyword}%")
                    ->orWhere('slug', 'like', "%{$keyword}%");
            });
        }

        return $query->orderByDesc('created_at')->paginate(self::PER_PAGE);
    }

    /**
     * 发帖。
     *
     * 用法：
     *   $post = $forumService->create($user, [
     *       'board_id' => 1, 'title' => '止盈回撤怎么调', 'body_md' => '## 背景…', 'tags' => ['策略'],
     *   ]);
     *
     * 边界/注意：
     *   1. `slug` 形如 `t-{boardSlug}-{n}`（规格定的），由这里生成，不接受传入。
     *   2. **版块的 `post_count` 与 `last_reply_at` 要在同一事务里维护** ——
     *      它们都是冗余列，漏了就会出现"版块里显示 0 帖但有 45 个帖子"。
     *      ⚠️ `reply_count` 不在这里改（那条走评论层）。
     *   3. **`is_pinned` 不在这里设置**：新帖永远不置顶，即使请求里带了。
     *
     * @param  User  $user  作者
     * @param  array<string, mixed>  $data  已校验的入参
     * @return ForumPost 新建的帖子
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function create(User $user, array $data): ForumPost
    {
        return DB::transaction(function () use ($user, $data): ForumPost {
            $boardId = (int) $data['board_id'];
            $board = ForumBoard::query()->find($boardId)
                ?? throw new ApiException(ErrorCode::SYS_NOT_FOUND);

            $post = new ForumPost;
            $post->slug = $this->uniqueSlug($board);
            $post->board_id = $boardId;
            $post->user_id = $user->getKey();
            $post->title = $data['title'];
            $post->body_md = $data['body_md'];
            $post->body_html = $this->renderHtml((string) $data['body_md']);
            $post->excerpt = $data['excerpt'] ?? $this->makeExcerpt((string) $data['body_md']);
            $post->tags = $data['tags'] ?? null;
            $post->status = ForumPost::STATUS_NORMAL;
            $post->save();

            // 冗余计数：与发帖同一事务，保证不会"有帖但版块计数还是 0"
            $board->newQuery()->whereKey($board->getKey())->update([
                'post_count' => DB::raw('post_count + 1'),
                'last_reply_at' => now(),
            ]);

            return $post->load(['author:id,name,public_id', 'board:id,slug,name,hue']);
        });
    }

    /**
     * 编辑帖子（仅作者本人）。
     *
     * 用法：
     *   $post = $forumService->update($user, $post, ['title' => '新标题']);
     *
     * 边界/注意：
     *   1. **`slug` 不改**：它是对外 URL 的一部分。
     *   2. **换版块不允许**：`board_id` 刻意不在可改字段里 ——
     *      换版块要同时维护两个版块的计数，而且"帖子跑到别的版块"
     *      会让原版块的讨论上下文断掉。真要移动，那是后台的 `forum.post.move`。
     *   3. 传了 `body_md` 就必须重算 `body_html`。
     *
     * @param  User  $user  当前登录会员
     * @param  ForumPost  $post  目标帖子
     * @param  array<string, mixed>  $data  已校验的入参
     * @return ForumPost 更新后的帖子
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function update(User $user, ForumPost $post, array $data): ForumPost
    {
        $this->assertOwner($user, $post);

        if (array_key_exists('title', $data)) {
            $post->title = $data['title'];
        }

        if (array_key_exists('body_md', $data)) {
            $post->body_md = $data['body_md'];
            $post->body_html = $this->renderHtml((string) $data['body_md']);

            if (! array_key_exists('excerpt', $data)) {
                $post->excerpt = $this->makeExcerpt((string) $data['body_md']);
            }
        }

        if (array_key_exists('excerpt', $data)) {
            $post->excerpt = $data['excerpt'];
        }

        if (array_key_exists('tags', $data)) {
            $post->tags = $data['tags'];
        }

        $post->save();

        return $post->load(['author:id,name,public_id', 'board:id,slug,name,hue']);
    }

    /**
     * 软删帖子（仅作者本人）。
     *
     * 用法：
     *   $forumService->delete($user, $post);
     *
     * 边界/注意：
     *   1. **软删**（表上有 `deleted_at`）：评论和互动都指着它，
     *      物理删会留下指向不存在对象的记录。
     *   2. 版块计数要减 —— 但**只减 `post_count`**，
     *      并且加 `> 0` 条件（无符号列减到负数会直接报数据库错误）。
     *   3. **不减 `reply_count`**：那由评论层维护。这里越界修改必然对不上账。
     *
     * @param  User  $user  当前登录会员
     * @param  ForumPost  $post  目标帖子
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function delete(User $user, ForumPost $post): void
    {
        $this->assertOwner($user, $post);
        $this->deleteInternal($post);
    }

    /**
     * 后台删除帖子（软删）。
     *
     * 用法：
     *   $forumService->deleteAsAdmin($post);
     *
     * 边界/注意：
     *   与会员侧的 `delete()` 只差一件事：**跳过"是不是作者"的检查** ——
     *   后台本来就该能删任何帖，权限由路由的 `forum.post.delete` 保证
     *   （基线里 owner / admin / moderator 都有）。
     *   实际删除逻辑走同一个 `deleteInternal()`，**不各写一份**：
     *   否则将来改删除语义（比如同时清缓存）必然漏掉一边。
     *
     * @param  ForumPost  $post  目标帖子
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function deleteAsAdmin(ForumPost $post): void
    {
        $this->deleteInternal($post);
    }

    /**
     * 真正执行软删 + 维护版块计数。
     *
     * 边界/注意：
     *   1. **软删**（表上有 `deleted_at`）：评论与互动都指着它，
     *      物理删会留下一堆指向不存在对象的记录。
     *   2. 版块计数**只减 `post_count`**，并且加 `> 0` 条件 ——
     *      无符号列减到负数会直接报数据库错误。
     *   3. **不减 `reply_count`**：那由评论层维护，这里越界修改必然对不上账。
     *
     * @param  ForumPost  $post  目标帖子
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function deleteInternal(ForumPost $post): void
    {
        DB::transaction(function () use ($post): void {
            $boardId = (int) $post->board_id;

            $post->delete();

            ForumBoard::query()
                ->whereKey($boardId)
                ->where('post_count', '>', 0)
                ->update(['post_count' => DB::raw('post_count - 1')]);
        });
    }

    /**
     * 置顶 / 取消置顶（后台）。
     *
     * 用法：
     *   $post = $forumService->setPinned($post, true);
     *
     * 边界/注意：
     *   `is_pinned` **不在模型的 `fillable` 里**（刻意排除，防普通会员发帖时顺手置顶），
     *   所以这里必须用 `forceFill()` 显式赋值。
     *   权限由路由上的 `permission:forum.post.pin` 保证（版主也有这个权限）。
     *
     * @param  ForumPost  $post  目标帖子
     * @param  bool  $pinned  true 置顶 / false 取消
     * @return ForumPost 更新后的帖子
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function setPinned(ForumPost $post, bool $pinned): ForumPost
    {
        $post->forceFill(['is_pinned' => $pinned])->save();

        return $post->load(['author:id,name,public_id', 'board:id,slug,name,hue']);
    }

    /**
     * 单个帖子的出参形状。
     *
     * 用法：
     *   $payload = $forumService->toPayload($post);               // 列表
     *   $payload = $forumService->toPayload($post, withBody: true); // 详情
     *
     * 边界/注意：
     *   1. **列表不带 `body_html`**（全文）。一页 20 帖带上去会很占带宽。
     *   2. `board` 只给 `slug` / `name` / `hue` —— 前端要的是"这个帖在哪个版"，
     *      不需要版块的完整记录（更不需要它的计数）。
     *   3. 字段名用**后端的口径**（`view_count` / `is_pinned` / `comment_count`），
     *      不在这里翻成 camelCase —— 翻译是前端 import 时的事，
     *      后端两套命名会让半年后没人分得清哪个是真字段。
     *
     * @param  ForumPost  $post  帖子
     * @param  bool  $withBody  是否带 `body_html`（详情才需要）
     * @return array<string, mixed>  出参
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function toPayload(ForumPost $post, bool $withBody = false): array
    {
        $author = $post->relationLoaded('author') ? $post->author : null;
        $board = $post->relationLoaded('board') ? $post->board : null;

        $payload = [
            'id' => (int) $post->getKey(),
            'slug' => (string) $post->slug,
            'title' => (string) $post->title,
            'excerpt' => (string) $post->excerpt,
            'board' => $board === null ? null : [
                'slug' => (string) $board->slug,
                'name' => (string) $board->name,
                'hue' => (int) $board->hue,
            ],
            'author' => $author === null ? null : [
                'id' => (int) $author->getKey(),
                'public_id' => $author->public_id,
                'name' => (string) $author->name,
                // 头像属 Profile 模块，本期固定 null
                'avatar' => null,
            ],
            'tags' => $post->tags ?? [],
            'is_pinned' => (bool) $post->is_pinned,
            'status' => (string) $post->status,
            'stats' => [
                'view' => (int) $post->view_count,
                'like' => (int) $post->like_count,
                'comment' => (int) $post->comment_count,
            ],
            'created_at' => $post->created_at?->toIso8601String(),
            'last_reply_at' => $post->last_reply_at?->toIso8601String(),
        ];

        if ($withBody) {
            $payload['body_html'] = (string) $post->body_html;
            // 编辑回显要用 Markdown 源
            $payload['body_md'] = (string) $post->body_md;
        }

        return $payload;
    }

    // ------------------------------------------------------------------
    // 内部辅助
    // ------------------------------------------------------------------

    /**
     * 校验"当前用户是不是这个帖子的作者"。
     *
     * 边界/注意：
     *   用 `getKey()` 比较而不是比对象 —— Eloquent 从不同查询拿到的同一条记录
     *   是两个对象，比对象永远不相等。
     *   不是作者时抛 404 而不是 403：403 等于确认"这帖存在，只是不归你"。
     *
     * @param  User  $user  当前登录会员
     * @param  ForumPost  $post  目标帖子
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function assertOwner(User $user, ForumPost $post): void
    {
        if ((int) $post->user_id !== (int) $user->getKey()) {
            throw new ApiException(ErrorCode::SYS_NOT_FOUND);
        }
    }

    /**
     * 生成帖子的 slug，形如 `t-{boardSlug}-{n}`。
     *
     * 用法：
     *   $slug = $this->uniqueSlug($board);   // 't-strategy-46'
     *
     * 边界/注意：
     *   1. 格式是**规格定的**（`docs/modules/11-forum.md`），不要改成"标题转拼音" ——
     *      论坛帖子量大，标题转 slug 会又长又容易撞，而 `t-{版块}-{序号}` 天然不撞。
     *   2. 序号取"该版块当前帖数 + 1"起，逐个试到不撞为止；
     *      达到上限后退回随机后缀（宁可 slug 难看，也不要死循环卡住发帖）。
     *   3. 用 `withTrashed()` 查重：软删的帖子若被恢复，slug 不能已经被占用。
     *
     * @param  ForumBoard  $board  所属版块
     * @return string 唯一 slug
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function uniqueSlug(ForumBoard $board): string
    {
        $prefix = 't-'.$board->slug.'-';
        $start = max(1, (int) $board->post_count + 1);

        for ($i = $start; $i < $start + self::SLUG_MAX_TRY; $i++) {
            $candidate = $prefix.$i;

            if (! ForumPost::withTrashed()->where('slug', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix.Str::lower(Str::random(6));
    }

    /**
     * 把 Markdown 源渲染成 HTML。
     *
     * 边界/注意：
     *   参数与博客一致（`html_input = strip` + `allow_unsafe_links = false`）：
     *   论坛是**任何人都能发帖**的地方，如果这里不剥 HTML，
     *   等于给每个会员开了一个脚本注入的口子 —— 比博客更危险。
     *
     * @param  string  $markdown  Markdown 源
     * @return string 渲染好的 HTML
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function renderHtml(string $markdown): string
    {
        return (string) Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    /**
     * 从正文生成摘要。
     *
     * 边界/注意：
     *   先剥掉 Markdown 记号与标签再截，否则摘要里会出现 `##`、`![](…)`，
     *   列表卡片上看起来像坏数据。
     *
     * @param  string  $markdown  Markdown 源
     * @return string 纯文本摘要
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function makeExcerpt(string $markdown): string
    {
        $plain = strip_tags((string) Str::markdown($markdown));

        return Str::limit(trim(preg_replace('/\s+/u', ' ', $plain) ?? ''), self::EXCERPT_LENGTH, '');
    }
}
