<script setup lang="ts">
import { transitionTo } from '~/composables/usePageVeil'

/**
 * 「申请测试」悬浮条 —— 钉在**屏幕右侧偏下**，鼠标经过展开。
 *
 * 和 `BackFab`（返回）同一套交互语言，但这位是**要人点**的行动号召，
 * 所以：位置错开（它在右侧中间，这条在偏下）、配色更亮（青→紫渐变实底）。
 *
 * 为什么不做成页内的一块：用户要求"悬浮在屏幕右侧，鼠标经过就可以看到"——
 * 产品列表可能很长，滚到哪儿都能看见才好使。
 */

const emit = defineEmits<{ (e: 'click'): void }>()

function go() {
  emit('click')
  transitionTo(() => navigateTo('/apply'))
}
</script>

<template>
  <button type="button" class="fab" @click="go">
    <span class="fab__arrow" aria-hidden="true">
      <svg viewBox="0 0 24 24" width="15" height="15" fill="none">
        <path
          d="M9 5l7 7-7 7"
          stroke="currentColor"
          stroke-width="1.9"
          stroke-linecap="round"
          stroke-linejoin="round"
        />
      </svg>
    </span>

    <span class="fab__text">申请测试</span>

    <!-- 呼吸光点：静态时也提醒这儿有个可点的东西 -->
    <span class="fab__dot" aria-hidden="true" />
  </button>
</template>

<style scoped>
.fab {
  position: fixed;
  /*
   * 右侧、垂直偏下（BackFab 占了正中间那一段）。
   * 单独出现在列表页时不别扭，哪天真和返回键同页也不会打架。
   */
  top: 62%;
  right: 0;
  transform: translateY(-50%);
  z-index: 43;

  display: flex;
  align-items: center;
  gap: 0;
  padding: 13px 14px 13px 12px;
  border: 0;
  border-radius: 14px 0 0 14px;
  background: var(--grad);
  color: #06070d;
  font: inherit;
  cursor: pointer;
  box-shadow: -14px 8px 44px -16px rgba(110, 231, 255, 0.5);
  transition:
    transform 0.45s var(--ease),
    box-shadow 0.45s var(--ease),
    filter 0.35s var(--ease);
}

.fab__arrow {
  display: grid;
  place-items: center;
  flex: none;
  width: 20px;
  height: 20px;
}

/* 文字平时收起来 —— 过渡 max-width 比切 display 顺，鼠标扫过不闪 */
.fab__text {
  max-width: 0;
  overflow: hidden;
  white-space: nowrap;
  font-size: 14px;
  font-weight: 600;
  letter-spacing: 0.04em;
  opacity: 0;
  transition:
    max-width 0.45s var(--ease),
    opacity 0.3s var(--ease),
    margin-left 0.45s var(--ease);
}

.fab__dot {
  position: absolute;
  top: 8px;
  right: 8px;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #06070d;
  opacity: 0.55;
  animation: fabPulse 2.4s ease-in-out infinite;
}

@keyframes fabPulse {
  50% {
    opacity: 0.18;
    transform: scale(0.7);
  }
}

/* 悬停：整条向左滑出、文字带出来、光晕更亮 */
.fab:hover,
.fab:focus-visible {
  transform: translateY(-50%) translateX(-6px);
  filter: brightness(1.08);
  box-shadow: -20px 8px 52px -14px rgba(110, 231, 255, 0.7);
  outline: none;
}

.fab:hover .fab__text,
.fab:focus-visible .fab__text {
  max-width: 140px;
  margin-left: 9px;
  opacity: 1;
}

/* 触屏没有 hover，直接把文字摊开 */
@media (hover: none) {
  .fab__text {
    max-width: 140px;
    margin-left: 9px;
    opacity: 1;
  }
}

@media (max-width: 520px) {
  .fab {
    padding: 11px 11px 11px 10px;
  }

  .fab__text {
    max-width: 120px;
    margin-left: 7px;
    opacity: 1;
    font-size: 13px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .fab,
  .fab__text {
    transition: none;
  }

  .fab__dot {
    animation: none;
  }
}
</style>
