<?php

declare(strict_types=1);

/**
 * TaxonomyService —— 全局分类与标签的业务规则（横切能力）
 *
 * 本文件属于 core（纯 API 后端）的 **Support 模块**。
 * 用途：分类/标签的增删改查，以及**给任意内容挂载/摘除它们**（本文件最重要的一段）。
 * 谁在调：TaxonomyController（后台维护字典）、各内容模块的写接口
 *        （文章 / 博客 / 论坛在保存时调 `syncTags()` / `syncCategories()`）。
 *
 * 三个必须守住的规则：
 *   1. **`is_private` 是真边界，不是显示开关。**
 *      `$allowPrivate = false` 时（会员侧），私有分类/标签**既不可见、也不能挂**。
 *      只在列表里过滤掉是不够的 —— 恶意请求可以直接传 id。
 *   2. **`use_count` 只能在这里改**，且必须与关联行的增删在**同一事务**里。
 *      漏掉事务就会出现"标签挂了但计数没加"，之后永远对不上。
 *   3. **`sync*` 是"整组替换"语义**，不是追加。调用方传什么就是什么 ——
 *      这与"把当前选中的标签列表保存下来"的心智一致。
 *
 * ⚠️ 本服务**不认识**"文章/博客/帖子"这些概念：它只认 `Model` + `$type`。
 *    这正是它能被三个模块共用的原因 —— 加第四种内容时这里一行都不用改。
 *
 * @version 0.1.0
 * @since   2026-10-04
 * @see     docs/modules/02-content.md
 */

namespace App\Modules\Support\Services;

use App\Modules\Support\ErrorCode;
use App\Modules\Support\Exceptions\ApiException;
use App\Modules\Support\Models\Category;
use App\Modules\Support\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TaxonomyService
{
    /** 标签列表一次最多返回多少（避免"全站标签"把响应撑大） */
    private const TAG_LIMIT = 200;

    // ------------------------------------------------------------------
    // 读：字典列表
    // ------------------------------------------------------------------

    /**
     * 分类列表。
     *
     * 用法：
     *   $service->categories();            // 公开：不含私有
     *   $service->categories(true);        // 后台：含私有
     *
     * 边界/注意：
     *   过滤**在 SQL 里做**（`where('is_private', false)`），不是拿回来再 filter ——
     *   后者会让私有分类进入内存与日志，而且分页时数量会算错。
     *
     * @param  bool  $includePrivate  是否包含私有（**只有后台该传 true**）
     * @return Collection<int, Category>  分类集合
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function categories(bool $includePrivate = false): Collection
    {
        $query = Category::query();

        if (! $includePrivate) {
            $query->where('is_private', false);
        }

        return $query->orderBy('sort')->orderBy('id')->get();
    }

    /**
     * 标签列表。
     *
     * 用法：
     *   $service->tags();            // 公开
     *   $service->tags(true);        // 后台
     *
     * 边界/注意：
     *   默认按 `use_count` 倒序（**常用的排前面**）—— 用户选标签时
     *   最可能选的就是热门的那几个，按创建时间排等于每次都要翻。
     *
     * @param  bool  $includePrivate  是否包含私有
     * @return Collection<int, Tag>  标签集合
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function tags(bool $includePrivate = false): Collection
    {
        $query = Tag::query();

        if (! $includePrivate) {
            $query->where('is_private', false);
        }

        return $query
            ->orderByDesc('use_count')
            ->orderBy('sort')
            ->limit(self::TAG_LIMIT)
            ->get();
    }

    // ------------------------------------------------------------------
    // 写：字典维护（后台）
    // ------------------------------------------------------------------

    /**
     * 新建分类。
     *
     * 边界/注意：
     *   `slug` 可由调用方给（要有意义、可读），留空则从 `name` 生成；
     *   中文名生成不出可读 slug，会退回 `cat-{随机}` 兜底 ——
     *   `slug` 是唯一键，**空串第二次插入就撞车**。
     *
     * @param  array{name: string, slug?: string|null, description?: string|null, hue?: int|null, is_private?: bool|null, sort?: int|null}  $data  入参
     * @return Category 新建的分类
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function createCategory(array $data): Category
    {
        $category = new Category;
        $category->name = $data['name'];
        $category->slug = $this->uniqueSlug(Category::class, $data['slug'] ?? null, 'cat', $data['name']);
        $category->description = $data['description'] ?? '';
        $category->hue = (int) ($data['hue'] ?? 200);
        $category->is_private = (bool) ($data['is_private'] ?? false);
        $category->sort = (int) ($data['sort'] ?? 0);
        $category->save();

        return $category;
    }

    /**
     * 新建标签。
     *
     * @param  array{name: string, slug?: string|null, is_private?: bool|null, sort?: int|null}  $data  入参
     * @return Tag 新建的标签
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function createTag(array $data): Tag
    {
        $tag = new Tag;
        $tag->name = $data['name'];
        $tag->slug = $this->uniqueSlug(Tag::class, $data['slug'] ?? null, 'tag', $data['name']);
        $tag->is_private = (bool) ($data['is_private'] ?? false);
        $tag->sort = (int) ($data['sort'] ?? 0);
        $tag->save();

        return $tag;
    }

    /**
     * 修改分类。
     *
     * 边界/注意：
     *   **`slug` 允许改**（与文章/产品的 slug 不同）—— 分类是内部字典，
     *   改 slug 只影响筛选参数，不涉及已发布内容的链接。
     *   但改了要重新查唯一性。
     *
     * @param  Category  $category  目标分类
     * @param  array<string, mixed>  $data  只处理出现过的键
     * @return Category 更新后的分类
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function updateCategory(Category $category, array $data): Category
    {
        foreach (['name', 'description'] as $field) {
            if (array_key_exists($field, $data)) {
                $category->{$field} = $data[$field];
            }
        }

        if (array_key_exists('slug', $data) && $data['slug'] !== null && $data['slug'] !== $category->slug) {
            $category->slug = $this->uniqueSlug(Category::class, $data['slug'], 'cat', $category->name, $category->getKey());
        }

        if (array_key_exists('hue', $data)) {
            $category->hue = (int) $data['hue'];
        }

        if (array_key_exists('is_private', $data)) {
            $category->is_private = (bool) $data['is_private'];
        }

        if (array_key_exists('sort', $data)) {
            $category->sort = (int) $data['sort'];
        }

        $category->save();

        return $category;
    }

    /**
     * 修改标签。
     *
     * @param  Tag  $tag  目标标签
     * @param  array<string, mixed>  $data  只处理出现过的键
     * @return Tag 更新后的标签
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function updateTag(Tag $tag, array $data): Tag
    {
        if (array_key_exists('name', $data)) {
            $tag->name = $data['name'];
        }

        if (array_key_exists('slug', $data) && $data['slug'] !== null && $data['slug'] !== $tag->slug) {
            $tag->slug = $this->uniqueSlug(Tag::class, $data['slug'], 'tag', $tag->name, $tag->getKey());
        }

        if (array_key_exists('is_private', $data)) {
            $tag->is_private = (bool) $data['is_private'];
        }

        if (array_key_exists('sort', $data)) {
            $tag->sort = (int) $data['sort'];
        }

        $tag->save();

        return $tag;
    }

    /**
     * 删除分类。
     *
     * 边界/注意：
     *   关联行由外键 `cascadeOnDelete` 自动清掉，**但"是否允许删"要在这里判**：
     *   已经被内容使用的分类直接删掉，会让那些内容突然少了一个分类，
     *   而使用者（编辑文章的人）根本不知道发生了什么。
     *   所以**有引用就不让删**，先把引用清掉再删 —— 这是可控的。
     *
     * @param  Category  $category  目标分类
     * @return void
     *
     * @throws ApiException  仍被内容引用时
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function deleteCategory(Category $category): void
    {
        $used = DB::table('categorizables')->where('category_id', $category->getKey())->exists();

        if ($used) {
            throw new ApiException(ErrorCode::SYS_VALIDATION, '该分类还有内容在用，请先取消引用');
        }

        $category->delete();
    }

    /**
     * 删除标签。
     *
     * 边界/注意：
     *   与分类不同，标签**允许被引用时删除** —— 标签是轻量的、数量多的，
     *   要求"先把所有引用清掉"在实际使用中不可能做到。
     *   关联行随外键级联删除，`use_count` 随之归零（记录本身没了，计数无意义）。
     *   要保留标签但让它不再出现在选择列表里，应当用 `is_private` 或 `sort`，
     *   而不是删它。
     *
     * @param  Tag  $tag  目标标签
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function deleteTag(Tag $tag): void
    {
        $tag->delete();
    }

    // ------------------------------------------------------------------
    // 挂载 / 摘除（本服务最核心的一段）
    // ------------------------------------------------------------------

    /**
     * 同步某条内容的分类（**整组替换**）。
     *
     * 用法：
     *   $service->syncCategories($post, [1, 3], allowPrivate: true);    // 后台
     *   $service->syncCategories($blog, [2], allowPrivate: false);      // 会员侧
     *
     * 边界/注意：
     *   1. **传空数组 = 清空**，不是"不改"。调用方要表达"不改"就别调这个方法。
     *   2. `$allowPrivate = false` 时**碰到私有分类直接抛错**（而不是静默忽略）：
     *      静默忽略会让调用方以为保存成功了，实际上少了一个分类 ——
     *      而且如果是恶意请求，静默忽略等于把它当成了合法操作。
     *   3. 传了**不存在的 id** 同样抛错：忽略的话，前端选中项和实际保存结果不一致，
     *      用户下次打开会发现"我选的少了一个"。
     *
     * @param  Model  $content  任意内容模型（文章 / 博客 / 帖子）
     * @param  list<int>  $categoryIds  目标分类 id 列表（空数组 = 清空）
     * @param  bool  $allowPrivate  是否允许挂私有分类（只有后台该传 true）
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function syncCategories(Model $content, array $categoryIds, bool $allowPrivate = false): void
    {
        $ids = array_values(array_unique(array_map('intval', $categoryIds)));

        $query = Category::query()->whereIn('id', $ids);

        if (! $allowPrivate) {
            $query->where('is_private', false);
        }

        $found = $query->pluck('id')->all();

        if (count($found) !== count($ids)) {
            throw new ApiException(
                ErrorCode::SYS_VALIDATION,
                $allowPrivate ? '有分类不存在' : '有分类不存在，或你没有使用该分类的权限',
            );
        }

        $this->syncLinks('categorizables', 'category_id', 'categorizable', $content, $found);
    }

    /**
     * 同步某条内容的标签（**整组替换**）。
     *
     * 用法：
     *   $service->syncTags($post, [5, 8], allowPrivate: true);
     *
     * 边界/注意：
     *   与 `syncCategories` 的差别在于**它还要维护 `use_count`**：
     *   摘掉的要减、新增的要加，且都与关联行的增删在同一事务里。
     *   减计数时加 `use_count > 0` 条件 —— 那是无符号列，减到负数会直接报数据库错误。
     *
     * @param  Model  $content  任意内容模型
     * @param  list<int>  $tagIds  目标标签 id 列表（空数组 = 清空）
     * @param  bool  $allowPrivate  是否允许挂私有标签（只有后台该传 true）
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function syncTags(Model $content, array $tagIds, bool $allowPrivate = false): void
    {
        $ids = array_values(array_unique(array_map('intval', $tagIds)));

        $query = Tag::query()->whereIn('id', $ids);

        if (! $allowPrivate) {
            $query->where('is_private', false);
        }

        $found = $query->pluck('id')->all();

        if (count($found) !== count($ids)) {
            throw new ApiException(
                ErrorCode::SYS_VALIDATION,
                $allowPrivate ? '有标签不存在' : '有标签不存在，或你没有使用该标签的权限',
            );
        }

        $this->syncLinks('taggables', 'tag_id', 'taggable', $content, $found, withCount: true);
    }

    /**
     * 读某条内容的分类。
     *
     * @param  Model  $content  内容
     * @return Collection<int, Category>  分类集合
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function categoriesOf(Model $content): Collection
    {
        return Category::query()
            ->whereIn('id', $this->linkIds('categorizables', 'category_id', $content))
            ->orderBy('sort')
            ->get();
    }

    /**
     * 读某条内容的标签。
     *
     * 边界/注意：
     *   **这里不过滤 `is_private`**：内容上已经挂着的东西就要能读出来 ——
     *   过滤掉的话，后台给文章挂的私有标签会在编辑时"消失"，
     *   用户一保存就把它摘掉了。
     *
     * @param  Model  $content  内容
     * @return Collection<int, Tag>  标签集合
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function tagsOf(Model $content): Collection
    {
        return Tag::query()
            ->whereIn('id', $this->linkIds('taggables', 'tag_id', $content))
            ->orderByDesc('use_count')
            ->get();
    }

    /**
     * 批量读多条内容的标签（列表页用）。
     *
     * 用法：
     *   $map = $service->tagsOfMany(Post::class, [1, 2, 3]);
     *   // [1 => [Tag, Tag], 2 => [...], ...]
     *
     * 边界/注意：
     *   列表页一页 20 条，必须**一次查完**再按内容分组 ——
     *   逐条查就是 20 次查询，列表接口会因此慢一个数量级。
     *
     * @param  string  $type  内容模型类名
     * @param  list<int>  $contentIds  内容 id 列表
     * @return array<int, list<array<string, mixed>>>  内容 id => 标签出参列表
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function tagsOfMany(string $type, array $contentIds): array
    {
        return $this->linksOfMany('taggables', 'tag_id', $type, $contentIds, Tag::class);
    }

    /**
     * 批量读多条内容的分类（列表页用）。
     *
     * @param  string  $type  内容模型类名
     * @param  list<int>  $contentIds  内容 id 列表
     * @return array<int, list<array<string, mixed>>>  内容 id => 分类出参列表
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    public function categoriesOfMany(string $type, array $contentIds): array
    {
        return $this->linksOfMany('categorizables', 'category_id', $type, $contentIds, Category::class);
    }

    // ------------------------------------------------------------------
    // 内部辅助
    // ------------------------------------------------------------------

    /**
     * 同步关联行（`categorizables` / `taggables` 共用）。
     *
     * 边界/注意：
     *   1. 先算出"要加的"和"要摘的"，**只对差异部分操作** ——
     *      全部删掉再全部重插更简单，但会让 `use_count` 反复 ±1，
     *      也会让 `id` 一直涨（关联表也是有主键的），而且并发下更容易冲突。
     *   2. 用 `DB::table()` 而不是 Eloquent：这两张表是纯关联表，
     *      没有模型也不需要有 —— 给它建模型只是多一层要维护的东西。
     *
     * @param  string  $table  关联表名
     * @param  string  $foreignKey  指向字典表的列名（`category_id` / `tag_id`）
     * @param  string  $morphName  多态前缀（`categorizable` / `taggable`）
     * @param  Model  $content  内容
     * @param  list<int>  $targetIds  目标 id 列表
     * @param  bool  $withCount  是否维护字典表上的冗余计数（标签才有）
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function syncLinks(
        string $table,
        string $foreignKey,
        string $morphName,
        Model $content,
        array $targetIds,
        bool $withCount = false,
    ): void {
        $type = $content::class;
        $id = (int) $content->getKey();

        DB::transaction(function () use ($table, $foreignKey, $morphName, $type, $id, $targetIds, $withCount): void {
            $existing = DB::table($table)
                ->where($morphName.'_type', $type)
                ->where($morphName.'_id', $id)
                ->pluck($foreignKey)
                ->map(static fn ($v): int => (int) $v)
                ->all();

            $toAdd = array_values(array_diff($targetIds, $existing));
            $toRemove = array_values(array_diff($existing, $targetIds));

            if ($toRemove !== []) {
                DB::table($table)
                    ->where($morphName.'_type', $type)
                    ->where($morphName.'_id', $id)
                    ->whereIn($foreignKey, $toRemove)
                    ->delete();

                if ($withCount) {
                    $this->changeUseCount($foreignKey, $toRemove, -1);
                }
            }

            if ($toAdd !== []) {
                $now = now();

                DB::table($table)->insert(array_map(
                    static fn (int $targetId): array => [
                        $foreignKey => $targetId,
                        $morphName.'_type' => $type,
                        $morphName.'_id' => $id,
                        'created_at' => $now,
                    ],
                    $toAdd,
                ));

                if ($withCount) {
                    $this->changeUseCount($foreignKey, $toAdd, 1);
                }
            }
        });
    }

    /**
     * 增减标签上的 `use_count`。
     *
     * 边界/注意：
     *   用 SQL 表达式 `use_count = use_count + 1`，不是"读出来加一再写回"——
     *   后者在并发下会丢更新。减的时候加 `use_count > 0`：
     *   那是无符号列，减到 -1 会直接报数据库错误。
     *
     * @param  string  $foreignKey  列名（只为可读性传入，目前只支持 `tag_id`）
     * @param  list<int>  $tagIds  受影响的标签
     * @param  int  $delta  +1 / -1
     * @return void
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function changeUseCount(string $foreignKey, array $tagIds, int $delta): void
    {
        // 目前只有标签有 use_count；分类没有（见 Category 的类注释）
        if ($foreignKey !== 'tag_id') {
            return;
        }

        $query = Tag::query()->whereIn('id', $tagIds);

        if ($delta < 0) {
            $query->where('use_count', '>', 0);
        }

        $query->update(['use_count' => DB::raw("use_count + ({$delta})")]);
    }

    /**
     * 取某条内容挂载的字典 id 列表。
     *
     * @param  string  $table  关联表
     * @param  string  $foreignKey  字典列
     * @param  Model  $content  内容
     * @return list<int>  id 列表
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function linkIds(string $table, string $foreignKey, Model $content): array
    {
        $morphName = $table === 'taggables' ? 'taggable' : 'categorizable';

        return DB::table($table)
            ->where($morphName.'_type', $content::class)
            ->where($morphName.'_id', (int) $content->getKey())
            ->pluck($foreignKey)
            ->map(static fn ($v): int => (int) $v)
            ->all();
    }

    /**
     * 批量取多条内容的字典项（列表页用）。
     *
     * @param  string  $table  关联表
     * @param  string  $foreignKey  字典列
     * @param  string  $type  内容模型类名
     * @param  list<int>  $contentIds  内容 id 列表
     * @param  class-string  $dictClass  字典模型类（Tag / Category）
     * @return array<int, list<array<string, mixed>>>  内容 id => 出参列表
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function linksOfMany(
        string $table,
        string $foreignKey,
        string $type,
        array $contentIds,
        string $dictClass,
    ): array {
        $ids = array_values(array_map('intval', $contentIds));

        if ($ids === []) {
            return [];
        }

        $morphName = $table === 'taggables' ? 'taggable' : 'categorizable';

        // 两条查询：先拿关联行，再一次把字典项取回来（**不是**逐条查字典）
        $rows = DB::table($table)
            ->where($morphName.'_type', $type)
            ->whereIn($morphName.'_id', $ids)
            ->get([$morphName.'_id', $foreignKey]);

        if ($rows->isEmpty()) {
            return [];
        }

        $dictIds = $rows->pluck($foreignKey)->map(static fn ($v): int => (int) $v)->unique()->values()->all();

        $dict = $dictClass::query()->whereIn('id', $dictIds)->get()->keyBy(static fn ($m): int => (int) $m->getKey());

        $result = [];

        foreach ($rows as $row) {
            $contentId = (int) $row->{$morphName.'_id'};
            $dictId = (int) $row->{$foreignKey};
            $model = $dict->get($dictId);

            if ($model === null) {
                continue; // 字典项被删了但关联行还在（理论上外键会挡住，这里兜底）
            }

            /*
             * ⚠️ 这里**不要**给 `Tag::payload()` 传第二个参数 ——
             *    那个位置是 `$withPrivateFlag`（是否吐露 `is_private`），
             *    是**后台**用的开关。列表出参给公开侧看，不该带私有标记。
             *    （写这段时先传错了，类型上恰好都是 bool 不会报错，
             *     靠读注释才发现 —— 这类"能跑但语义错"的 bug 最需要注释拦一下。）
             */
            $result[$contentId][] = $dictClass === Tag::class
                ? Tag::payload($model)
                : Category::payload($model);
        }

        return $result;
    }

    /**
     * 生成唯一 slug。
     *
     * 用法：
     *   $slug = $this->uniqueSlug(Tag::class, '性能', 'tag', '性能');
     *   // 中文转不出可读 slug → 'tag-20261004...'
     *
     * 边界/注意：
     *   1. 调用方给了 slug 就用它；但**仍要查重** —— 唯一索引会拦，
     *      报出来是数据库错误（500）而不是友好的 422。
     *   2. 中文名用 `Str::slug()` 会得到空串，所以**必须有兜底**，
     *      否则第一次存进去是空串，第二次就撞唯一键。
     *   3. `$ignoreId` 用于更新场景：改自己的记录时不该把自己当成"已占用"。
     *
     * @param  class-string  $modelClass  模型类
     * @param  string|null  $slug  调用方给的 slug
     * @param  string  $prefix  兜底前缀（`tag` / `cat`）
     * @param  string  $name  名称（用于从名字生成）
     * @param  int|null  $ignoreId  更新时忽略自己的 id
     * @return string 唯一 slug
     *
     * @version 0.1.0
     * @since   2026-10-04
     * @todo    无
     */
    private function uniqueSlug(
        string $modelClass,
        ?string $slug,
        string $prefix,
        string $name,
        ?int $ignoreId = null,
    ): string {
        $base = trim((string) $slug);

        if ($base === '') {
            $base = Str::slug($name, '-', 'zh');
        }

        if ($base === '') {
            $base = $prefix.'-'.now()->format('YmdHis');
        }

        $base = Str::limit($base, 48, '');
        $candidate = $base;
        $i = 1;

        while (true) {
            $query = $modelClass::query()->where('slug', $candidate);

            if ($ignoreId !== null) {
                $query->whereKeyNot($ignoreId);
            }

            if (! $query->exists()) {
                return $candidate;
            }

            $i++;
            $candidate = $base.'-'.$i;

            if ($i > 100) {
                return $base.'-'.Str::lower(Str::random(6));
            }
        }
    }
}
