<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useNotices } from '~/composables/useNotices'

/**
 * 顶部公告横幅（**全站公告**，`audience = 'site'`）。
 *
 * 位置：`SiteHeader` 里，**top bar 之上** —— 页面最顶部那一条。
 * 行为（用户明确要求的）：**文字无限滚动**；右侧一个 ×；
 *   · **不点 × 就一直存在，刷新也在**
 *   · 点了 × 才永久消失（关闭状态记在本地）
 *
 * ---------------------------------------------------------------------------
 * 两个必须防的坑（跑马灯的经典问题，写之前先想清楚）
 *
 * 【坑 1】内容不够一屏时露馅
 *   如果文字比屏幕窄，滚起来会看到右边一大片空白。
 *   解法：文案**复制两份**首尾相接，并让容器 `min-width: 100%` 铺满。
 *
 * 【坑 2】首尾接缝处跳动
 *   动画位移的距离必须**精确等于一份内容的宽度**。
 *   解法：两份副本放在同一个 flex 里，动画平移 `-50%` —— 因为总宽正好是两份，
 *   所以 -50% 就是一份的宽度。这样第二份的开头会无缝接上第一份的开头，
 *   循环时看不出接缝。**别用固定 px 值**，文案长度一变就跳。
 *
 * ---------------------------------------------------------------------------
 * 为什么用纯 CSS 动画而不是 JS 逐帧写 style：
 *   跑马灯是匀速线性运动，`@keyframes` + `transform` 天然走 GPU 合成层，
 *   零 JS 开销。而页头（`SiteHeader`）已经有一套逐帧写 CSS 变量的滚动逻辑，
 *   再用 JS 驱动这个横幅会跟它抢主线程。
 *
 * ---------------------------------------------------------------------------
 * SSR 安全：关闭状态存在 localStorage，服务端读不到 ——
 * 所以 `ready` 起步为 false（此时不渲染），等 onMounted 读完再决定。
 * 直接按"未关闭"渲染会跟客户端的"已关闭"不一致，撞 hydration。
 */

const { bannerNotice, markRead } = useNotices()

/** 关闭状态在客户端才能读，读完之前什么都不渲染（也顺便不占高度） */
const ready = ref(false)

/** 被关掉过的那条公告的 id（从 localStorage 读出来） */
const closedId = ref<string | null>(null)

const CLOSE_KEY = 'nmnx:notice.bar-closed'

onMounted(() => {
  /*
   * 关闭记录按**公告 id** 存。
   *
   * 这样后台发了新的公告，旧 id 的关闭记录不会误伤它 —— 新公告照常显示。
   * （用户说"同一时间只会有一条全站公告，发新的旧的自动失效"，
   *  所以这里存单个 id 就够，不需要存一堆。）
   */
  try {
    closedId.value = localStorage.getItem(CLOSE_KEY)
  } catch {
    closedId.value = null
  }

  ready.value = true
})

const notice = computed(() => bannerNotice.value)

/** 当前这条公告是不是被关过了 */
const closed = computed(
  () => !!notice.value && closedId.value === String(notice.value.id),
)

/**
 * 到底显不显示。
 *
 * ⚠️ `ready` 这个闸门是**给 SSR 用的**，不是给数据用的：
 *    - 数据（`notice`）在 SSR 阶段就已经有了（走接口，服务端能取）
 *    - 但"关没关过"读的是 localStorage，**服务端读不到**
 *   所以服务端渲染时 `ready=false`（不画），客户端 `onMounted` 之后才决定。
 *
 *    直接按"没关过"渲染会撞 hydration：服务端画出横幅、客户端发现关过了要拿掉，
 *    两边对不上。这是拿"首屏少一条横幅"换"不报错"，值得。
 */
const shown = computed(() => ready.value && !closed.value && !!notice.value)

/**
 * 滚动文字。
 *
 * ⚠️ 这里刻意**只用标题**，不带正文摘要 ——
 *    列表接口不带正文（省流量），而标题本身就是一句话，够读了。
 *    等后端给了「摘要」字段再考虑拼上去。
 */
const text = computed(() => notice.value?.title ?? '')

/**
 * 级别 → 配色。
 *
 * `level` 是**严重程度**（决定颜色），跟"给谁看"（`audience`）是两件事 ——
 * 别把这两个概念混在一起。
 */
const tone = computed(() => {
  const lv = notice.value?.level

  if (lv === 'critical') return 'is-critical'
  if (lv === 'warn') return 'is-warn'

  return 'is-info'
})

function close() {
  const id = String(notice.value?.id ?? '')

  closedId.value = id

  try {
    localStorage.setItem(CLOSE_KEY, id)
  } catch {
    // 存不进去就算了，本次会话内还是关掉了
  }

  // 顺手标记已读：横幅是"全站公告"那条通道，标记它不影响弹窗那边
  if (notice.value) markRead(notice.value.id)
}
</script>

<template>
  <div v-if="shown" class="bar" :class="tone" role="region" aria-label="全站公告">
    <!--
      滚动区。
      `overflow: hidden` 裁掉超出的部分；两份副本首尾相接，
      动画平移 -50% 正好是一份的宽度 —— 无缝循环。
    -->
    <div class="bar__view">
      <div class="bar__track">
        <!-- 第一份 -->
        <span class="bar__seg">
          <span class="bar__dot" aria-hidden="true" />
          <span class="bar__text">{{ text }}</span>
        </span>

        <!--
          第二份：**必须和第一份逐字相同**（下面用 aria-hidden 让读屏忽略它）。
          它是用来接缝的 —— 少一份就会在循环时看到空白。
        -->
        <span class="bar__seg" aria-hidden="true">
          <span class="bar__dot" aria-hidden="true" />
          <span class="bar__text">{{ text }}</span>
        </span>
      </div>
    </div>

    <!-- 关闭：不点就一直在，点了才永久消失 -->
    <button type="button" class="bar__close" aria-label="关闭公告" @click="close">
      <svg viewBox="0 0 24 24" width="13" height="13" fill="none">
        <path
          d="M6 6l12 12M18 6L6 18"
          stroke="currentColor"
          stroke-width="2.1"
          stroke-linecap="round"
        />
      </svg>
    </button>
  </div>
</template>

<style scoped>
.bar {
  position: relative;
  display: flex;
  align-items: center;
  height: 34px;
  /* 比页头窄一档的左右内边距：这条是"贴边"的横幅，不需要跟内容对齐 */
  padding-left: var(--gutter);
  overflow: hidden;
  border-bottom: 1px solid var(--line);
  font-size: 12.5px;
}

/* 三种级别只差颜色 —— 严重程度是展示层的事，后端只存值 */
.bar.is-info {
  background: linear-gradient(90deg, rgba(110, 231, 255, 0.1), rgba(110, 231, 255, 0.03));
  color: var(--text-dim);
}

.bar.is-warn {
  background: linear-gradient(90deg, rgba(248, 184, 3, 0.14), rgba(248, 184, 3, 0.04));
  color: #f4d488;
}

.bar.is-critical {
  background: linear-gradient(90deg, rgba(255, 118, 118, 0.16), rgba(255, 118, 118, 0.05));
  color: #ffb4b4;
}

/* 滚动视口 */
.bar__view {
  flex: 1;
  min-width: 0;
  overflow: hidden;
}

/*
 * 轨道：两份副本横向排开。
 *
 * `width: max-content` 让它按内容撑开（不被父级宽度约束），
 * 这样 -50% 才等于"一份的宽度"。
 */
.bar__track {
  display: flex;
  align-items: center;
  width: max-content;
  /*
   * min-width: 100% 的两个作用：
   *   1. 内容比屏幕短时，两份副本仍能铺满整条，不留空白
   *   2. 与 space-around 配合，让两份副本在超宽屏上也能均匀分布
   * 注意这两个属性是配套的，去掉任何一个都会在某个屏宽下露馅。
   */
  min-width: 100%;
  justify-content: space-around;
  animation: barScroll 26s linear infinite;
}

/* 悬停暂停：让人能看清、也方便点里面的链接 */
.bar:hover .bar__track,
.bar:focus-within .bar__track {
  animation-play-state: paused;
}

/*
 * 平移 -50%。
 * 总宽 = 两份，所以 -50% = 一份 —— 第一份完全移出时，
 * 第二份正好占据第一份原来的位置，循环回去看不出接缝。
 * **改文案长度不用改这个值**，这正是用百分比而不是 px 的原因。
 */
@keyframes barScroll {
  from {
    transform: translate3d(0, 0, 0);
  }

  to {
    transform: translate3d(-50%, 0, 0);
  }
}

/* 一份文案。左内边距就是两份之间的间距 */
.bar__seg {
  display: inline-flex;
  align-items: center;
  gap: 9px;
  padding-right: clamp(48px, 8vw, 120px);
  white-space: nowrap;
}

/* 前面那个小圆点：级别不同颜色不同 */
.bar__dot {
  flex: none;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
  opacity: 0.75;
}

.bar__text {
  letter-spacing: 0.01em;
}

/* 关闭按钮 */
.bar__close {
  flex: none;
  display: grid;
  place-items: center;
  width: 34px;
  height: 34px;
  border: 0;
  background: transparent;
  color: currentColor;
  opacity: 0.6;
  cursor: pointer;
  transition: opacity 0.25s var(--ease);
}

.bar__close:hover {
  opacity: 1;
}

@media (prefers-reduced-motion: reduce) {
  /*
   * 关掉动效的用户：不滚。
   * 但**不能就这么让它停住** —— 停住之后超出的文字就永远看不到了。
   * 所以改成允许横向拖动/滚动（overflow-x: auto），内容仍然可达。
   */
  .bar__track {
    animation: none;
    justify-content: flex-start;
  }

  .bar__view {
    overflow-x: auto;
  }
}
</style>
