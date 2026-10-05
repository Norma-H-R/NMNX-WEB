<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import Image from '@tiptap/extension-image'
import Placeholder from '@tiptap/extension-placeholder'
import TextAlign from '@tiptap/extension-text-align'
import { Highlight } from '@tiptap/extension-highlight'
import CharacterCount from '@tiptap/extension-character-count'
// ⚠️ TaskList 与 TaskItem 是**两个包**（v3 里没有从 task-list 再导出 TaskItem）
import { TaskList } from '@tiptap/extension-task-list'
import { TaskItem } from '@tiptap/extension-task-item'
import { Table, TableCell, TableHeader, TableRow } from '@tiptap/extension-table'
import { CodeBlockLowlight } from '@tiptap/extension-code-block-lowlight'
import { Color, TextStyle } from '@tiptap/extension-text-style'
import { NButton, NInput, NModal, NSelect } from 'naive-ui'
import { common, createLowlight } from 'lowlight'

/**
 * RichTextEditor —— 全功能富文本编辑器（TipTap / ProseMirror 底盘）
 *
 * 本文件属于 admin（后台管理端）。
 * 用途：后台写文章正文。产出的是一段 **HTML 字符串**，通过 `v-model` 交给调用方，
 *       由调用方提交给 `POST|PATCH /admin/posts`。
 *
 * ⚠️ **为什么用 TipTap 而不是自己写 contenteditable**（2026-10-04 定的）：
 *   光标/选区/撤销栈/粘贴清洗/IME 输入法这些坑极深，自己写会在功能一多时爆掉。
 *   TipTap 是 headless 的：**不带任何样式**，界面完全由下面这块 `<style>` 决定 ——
 *   这正是能贴合项目这套深色科技风的原因。
 *
 * ⚠️ **产出的 HTML 是"用户可控输入"，必须由服务端消毒**：
 *   本组件**不做**过滤（前端过滤一律不算数 —— 攻击者直接打 API 就绕过去了）。
 *   落库前会过 `core` 的 `Support\Html`（白名单 + 剥 script/事件属性）。
 *   所以下面工具栏里**故意不提供**任何"插入原始 HTML"的入口。
 *
 * ⚠️ **前端不做 Markdown**：正文格式是 HTML（用户 2026-10-04 定：
 *   "存最好调用的格式，也最好保存的格式"）。原来的 `body_md` 已废弃。
 *
 * 已接入的能力：
 *   标题 1-3 · 粗/斜/下划线/删除线 · 行内代码 · 高亮 · 文字颜色 · 对齐 ·
 *   有序/无序/任务列表 · 引用 · 代码块（带语法高亮）· 分割线 · 链接 · 图片（按 URL）·
 *   表格（增删行列、合并拆分）· 撤销重做 · 清除格式 · 字符数统计
 *
 * 尚未接入（**明确留白，不是漏了**）：
 *   · **图片上传**：`POST /member/uploads` 这个接口在 core 侧还没实现
 *     （`uploads` 表已建，路由没挂）。所以现在只能**贴 URL**。
 *     等上传接口落地，把"插入图片"对话框里的输入框换成 n-upload 即可，
 *     本文件其它地方一行都不用改。
 *   · 协同编辑（多人同时改同一篇）—— 需要服务端有实时通道，不在本期。
 *
 * @version 0.1.0
 * @since 2026-10-04
 * @see core/docs/modules/02-content.md
 */

const props = withDefaults(
  defineProps<{
    /** 正文 HTML（v-model） */
    modelValue: string
    /** 空内容时的占位提示 */
    placeholder?: string
    /** 是否可编辑（查看态可以传 false） */
    editable?: boolean
  }>(),
  {
    placeholder: '从这里开始写正文…',
    editable: true,
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: string]
}>()

/** 代码块语法高亮用的语法集（common 是常用语言，体积与覆盖的平衡点） */
const lowlight = createLowlight(common)

const editor = useEditor({
  content: props.modelValue,
  editable: props.editable,
  extensions: [
    StarterKit.configure({
      /*
       * ⚠️ 关掉 StarterKit 自带的 codeBlock，换成带语法高亮的那个 ——
       *   两个同名扩展同时注册会报 "Duplicate extension names found: ['codeBlock']"，
       *   而且规则会互相覆盖。
       *   `link` / `underline` 反过来：**用 StarterKit 自带的**，
       *   不要再 import 同名扩展（上面装的那两个包因此不 import）。
       */
      codeBlock: false,
      link: {
        openOnClick: false,
        autolink: true,
        // 新窗口打开由后端消毒时保留的 rel 兜底；这里只给个默认
        HTMLAttributes: { rel: 'noopener noreferrer nofollow', target: '_blank' },
      },
      heading: { levels: [1, 2, 3] },
    }),
    CodeBlockLowlight.configure({ lowlight, defaultLanguage: 'plaintext' }),
    Image.configure({ inline: false, allowBase64: false }),
    Placeholder.configure({ placeholder: () => props.placeholder }),
    TextAlign.configure({ types: ['heading', 'paragraph'] }),
    // multicolor：高亮要有颜色，否则"高亮"和"加粗"在视觉上分不开
    Highlight.configure({ multicolor: true }),
    TextStyle,
    Color,
    TaskList,
    TaskItem.configure({ nested: true }),
    Table.configure({ resizable: true }),
    TableRow,
    TableHeader,
    TableCell,
    CharacterCount,
  ],
  onUpdate: ({ editor: instance }) => {
    emit('update:modelValue', instance.getHTML())
  },
})

/**
 * 外部内容变化 → 灌进编辑器。
 *
 * 边界/注意：
 *   1. **必须比对当前 HTML**：不比对的话，`onUpdate` 发出去的值又会流回来，
 *      光标会被顶到文首（每打一个字跳一次），而且撤销栈会被清空。
 *   2. `emitUpdate: false`：这次设值**不是用户编辑**，不该再往外发一遍。
 *   3. 编辑页是"先打开、再异步拉详情"，所以这个 watch 是必须的 ——
 *      没有它，详情回来后编辑器里还是空的，用户一保存就把正文清空。
 */
watch(
  () => props.modelValue,
  (value) => {
    const instance = editor.value
    if (!instance) return
    if (instance.getHTML() === value) return

    instance.commands.setContent(value || '', { emitUpdate: false })
  },
)

watch(
  () => props.editable,
  (value) => {
    editor.value?.setEditable(value)
  },
)

onBeforeUnmount(() => {
  // TipTap 的编辑器实例持有 DOM 事件与插件状态，不解绑会在切换路由后泄漏
  editor.value?.destroy()
})

/** 字符数（不含空白算一份、含空白算一份，两个都显示更有参考价值） */
const characterCount = computed(() => editor.value?.storage.characterCount as
  | { characters: () => number, words: () => number }
  | undefined)

const charCount = computed(() => {
  // 依赖 editor 的就绪状态：`useEditor` 是异步的，第一帧拿不到
  void editor.value
  return characterCount.value?.characters?.() ?? 0
})

const wordCount = computed(() => {
  void editor.value
  return characterCount.value?.words?.() ?? 0
})

/** 当前块级类型（给下拉框回显用） */
const blockType = computed<string>(() => {
  const instance = editor.value
  if (!instance) return 'paragraph'

  for (const level of [1, 2, 3] as const) {
    if (instance.isActive('heading', { level })) return `h${level}`
  }

  return 'paragraph'
})

const BLOCK_OPTIONS = [
  { label: '正文', value: 'paragraph' },
  { label: '标题 1', value: 'h1' },
  { label: '标题 2', value: 'h2' },
  { label: '标题 3', value: 'h3' },
]

function setBlock(value: string): void {
  const instance = editor.value
  if (!instance) return

  const chain = instance.chain().focus()

  if (value === 'paragraph') {
    chain.setParagraph().run()
    return
  }

  const level = Number(value.slice(1)) as 1 | 2 | 3
  chain.toggleHeading({ level }).run()
}

/** 编辑器当前是否在某个节点/标记里（工具栏按下的高亮状态） */
function active(name: string, attrs?: Record<string, unknown>): boolean {
  void editor.value
  return editor.value?.isActive(name, attrs) ?? false
}

const inTable = computed(() => active('table'))

// ─────────────────────────── 链接 ───────────────────────────

const linkOpen = ref(false)
const linkHref = ref('')
const linkText = ref('')

function openLinkDialog(): void {
  const instance = editor.value
  if (!instance) return

  linkHref.value = (instance.getAttributes('link').href as string | undefined) ?? ''
  linkText.value = ''
  linkOpen.value = true
}

function applyLink(): void {
  const instance = editor.value
  if (!instance) return

  const href = linkHref.value.trim()

  if (href === '') {
    instance.chain().focus().extendMarkRange('link').unsetLink().run()
    linkOpen.value = false
    return
  }

  const chain = instance.chain().focus().extendMarkRange('link')

  if (linkText.value.trim() !== '') {
    // 有文字 = 插入一段新链接；没有 = 给当前选区加链接
    chain.insertContent({ type: 'text', text: linkText.value.trim(), marks: [{ type: 'link', attrs: { href } }] }).run()
  } else {
    chain.setLink({ href }).run()
  }

  linkOpen.value = false
}

function removeLink(): void {
  editor.value?.chain().focus().extendMarkRange('link').unsetLink().run()
  linkOpen.value = false
}

// ─────────────────────────── 图片 ───────────────────────────

const imageOpen = ref(false)
const imageSrc = ref('')
const imageAlt = ref('')

function openImageDialog(): void {
  imageSrc.value = ''
  imageAlt.value = ''
  imageOpen.value = true
}

function applyImage(): void {
  const src = imageSrc.value.trim()
  if (src === '') return

  editor.value?.chain().focus().setImage({ src, alt: imageAlt.value.trim() }).run()
  imageOpen.value = false
}

// ─────────────────────────── 表格 ───────────────────────────

function insertTable(): void {
  editor.value?.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()
}

// ─────────────────────────── 颜色 ───────────────────────────

const colorOpen = ref(false)
const textColor = ref('#6ee7ff')

const COLOR_PRESETS = ['#e9ecf5', '#6ee7ff', '#a78bfa', '#f2d18d', '#5ee6a8', '#ff8f8f', '#7c849b']

function applyColor(value: string): void {
  textColor.value = value
  editor.value?.chain().focus().setColor(value).run()
}

function clearColor(): void {
  editor.value?.chain().focus().unsetColor().run()
}

function unsetHighlight(): void {
  editor.value?.chain().focus().unsetHighlight().run()
}
</script>

<template>
  <div class="rich-editor" :class="{ 'is-readonly': !editable }">
    <!-- ── 工具栏 ────────────────────────────────────────────── -->
    <div v-if="editable" class="toolbar">
      <div class="group">
        <button class="tb" title="撤销 (Ctrl+Z)" @click="editor?.chain().focus().undo().run()">↶</button>
        <button class="tb" title="重做 (Ctrl+Shift+Z)" @click="editor?.chain().focus().redo().run()">↷</button>
      </div>

      <div class="group">
        <n-select
          class="block-select"
          size="small"
          :value="blockType"
          :options="BLOCK_OPTIONS"
          :consistent-menu-width="false"
          @update:value="setBlock"
        />
      </div>

      <div class="group">
        <button
          class="tb strong" title="加粗 (Ctrl+B)"
          :class="{ on: active('bold') }"
          @click="editor?.chain().focus().toggleBold().run()"
        >B</button>
        <button
          class="tb italic" title="斜体 (Ctrl+I)"
          :class="{ on: active('italic') }"
          @click="editor?.chain().focus().toggleItalic().run()"
        >I</button>
        <button
          class="tb underline" title="下划线 (Ctrl+U)"
          :class="{ on: active('underline') }"
          @click="editor?.chain().focus().toggleUnderline().run()"
        >U</button>
        <button
          class="tb strike" title="删除线"
          :class="{ on: active('strike') }"
          @click="editor?.chain().focus().toggleStrike().run()"
        >S</button>
        <button
          class="tb mono" title="行内代码"
          :class="{ on: active('code') }"
          @click="editor?.chain().focus().toggleCode().run()"
        >&lt;/&gt;</button>
        <button
          class="tb" title="高亮"
          :class="{ on: active('highlight') }"
          @click="editor?.chain().focus().toggleHighlight({ color: '#f2d18d55' }).run()"
        >▨</button>
        <button class="tb" title="去掉高亮" @click="unsetHighlight">▢</button>
      </div>

      <div class="group color-group">
        <button
          class="tb" title="文字颜色"
          :class="{ on: active('textStyle') && !!editor?.getAttributes('textStyle').color }"
          @click="colorOpen = !colorOpen"
        >
          <span class="dot" :style="{ background: textColor }" />A
        </button>
        <div v-if="colorOpen" class="color-pop">
          <button
            v-for="color in COLOR_PRESETS" :key="color"
            class="swatch" :style="{ background: color }" :title="color"
            @click="applyColor(color)"
          />
          <button class="swatch reset" title="恢复默认颜色" @click="clearColor">✕</button>
        </div>
      </div>

      <div class="group">
        <button
          class="tb" title="无序列表"
          :class="{ on: active('bulletList') }"
          @click="editor?.chain().focus().toggleBulletList().run()"
        >•≡</button>
        <button
          class="tb" title="有序列表"
          :class="{ on: active('orderedList') }"
          @click="editor?.chain().focus().toggleOrderedList().run()"
        >1.</button>
        <button
          class="tb" title="任务清单"
          :class="{ on: active('taskList') }"
          @click="editor?.chain().focus().toggleTaskList().run()"
        >☑</button>
      </div>

      <div class="group">
        <button
          class="tb" title="引用"
          :class="{ on: active('blockquote') }"
          @click="editor?.chain().focus().toggleBlockquote().run()"
        >❝</button>
        <button
          class="tb mono" title="代码块"
          :class="{ on: active('codeBlock') }"
          @click="editor?.chain().focus().toggleCodeBlock().run()"
        >{ }</button>
        <button class="tb" title="分割线" @click="editor?.chain().focus().setHorizontalRule().run()">—</button>
      </div>

      <div class="group">
        <button
          class="tb" title="左对齐"
          :class="{ on: active('paragraph', { textAlign: 'left' }) }"
          @click="editor?.chain().focus().setTextAlign('left').run()"
        >⇤</button>
        <button
          class="tb" title="居中"
          :class="{ on: active('paragraph', { textAlign: 'center' }) }"
          @click="editor?.chain().focus().setTextAlign('center').run()"
        >⇔</button>
        <button
          class="tb" title="右对齐"
          :class="{ on: active('paragraph', { textAlign: 'right' }) }"
          @click="editor?.chain().focus().setTextAlign('right').run()"
        >⇥</button>
      </div>

      <div class="group">
        <button class="tb" title="插入链接" :class="{ on: active('link') }" @click="openLinkDialog">🔗</button>
        <button class="tb" title="插入图片（按 URL）" @click="openImageDialog">🖼</button>
        <button class="tb" title="插入表格" @click="insertTable">▦</button>
      </div>

      <div class="group">
        <button
          class="tb" title="清除格式"
          @click="editor?.chain().focus().unsetAllMarks().clearNodes().run()"
        >⌫</button>
      </div>
    </div>

    <!-- ── 表格操作条（只在光标位于表格内时出现） ─────────────── -->
    <div v-if="editable && inTable" class="toolbar table-bar">
      <span class="hint">表格：</span>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().addColumnBefore().run()">列前插入</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().addColumnAfter().run()">列后插入</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().deleteColumn().run()">删列</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().addRowBefore().run()">行前插入</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().addRowAfter().run()">行后插入</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().deleteRow().run()">删行</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().mergeCells().run()">合并</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().splitCell().run()">拆分</n-button>
      <n-button size="tiny" quaternary @click="editor?.chain().focus().toggleHeaderRow().run()">表头行</n-button>
      <n-button size="tiny" quaternary type="error" @click="editor?.chain().focus().deleteTable().run()">删表格</n-button>
    </div>

    <!-- ── 正文区 ────────────────────────────────────────────── -->
    <EditorContent class="canvas" :editor="editor" />

    <div v-if="editable" class="status">
      <span>{{ charCount }} 字符 · {{ wordCount }} 词</span>
      <span class="status-hint">正文以 HTML 保存，提交时由服务端消毒</span>
    </div>

    <!-- ── 链接对话框 ────────────────────────────────────────── -->
    <n-modal
      v-model:show="linkOpen"
      preset="card"
      title="插入 / 编辑链接"
      :style="{ width: '420px' }"
    >
      <div class="dialog-form">
        <n-input v-model:value="linkHref" size="small" placeholder="https://example.com" />
        <n-input
          v-model:value="linkText"
          size="small"
          placeholder="显示文字（留空 = 给选中内容加链接）"
        />
        <p class="dialog-tip">
          留空"显示文字"时，链接会加在当前选中的文字上；没选中任何文字则不会插入。
        </p>
      </div>
      <template #footer>
        <div class="dialog-footer">
          <n-button v-if="active('link')" size="small" quaternary type="error" @click="removeLink">
            移除链接
          </n-button>
          <span class="spacer" />
          <n-button size="small" @click="linkOpen = false">取消</n-button>
          <n-button size="small" type="primary" @click="applyLink">确定</n-button>
        </div>
      </template>
    </n-modal>

    <!-- ── 图片对话框 ────────────────────────────────────────── -->
    <n-modal
      v-model:show="imageOpen"
      preset="card"
      title="插入图片"
      :style="{ width: '420px' }"
    >
      <div class="dialog-form">
        <n-input v-model:value="imageSrc" size="small" placeholder="图片地址 https://… 或 /uploads/…" />
        <n-input v-model:value="imageAlt" size="small" placeholder="替代文字（alt，无障碍与 SEO 都用它）" />
        <p class="dialog-tip">
          上传功能等 core 的 <code>POST /member/uploads</code> 落地后再接；
          现在先支持贴**已在用的**图片地址。
        </p>
      </div>
      <template #footer>
        <div class="dialog-footer">
          <span class="spacer" />
          <n-button size="small" @click="imageOpen = false">取消</n-button>
          <n-button size="small" type="primary" @click="applyImage">插入</n-button>
        </div>
      </template>
    </n-modal>
  </div>
</template>

<style scoped>
.rich-editor {
  display: flex;
  flex-direction: column;
  min-height: 0;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #0a0c15;
  overflow: hidden;
}

/* ── 工具栏 ─────────────────────────────────────────────── */

.toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  padding: 6px 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
  background: #0e1120;
}

.group {
  display: flex;
  align-items: center;
  gap: 2px;
  padding: 0 4px;
  border-right: 1px solid rgba(255, 255, 255, 0.06);
}

.group:last-child {
  border-right: none;
}

.tb {
  min-width: 26px;
  height: 26px;
  padding: 0 5px;
  border: 1px solid transparent;
  border-radius: 5px;
  background: transparent;
  color: #a9b1c6;
  font-size: 12px;
  line-height: 1;
  cursor: pointer;
  transition: background 0.15s, color 0.15s, border-color 0.15s;
}

.tb:hover {
  background: rgba(110, 231, 255, 0.08);
  color: #e9ecf5;
}

.tb.on {
  background: rgba(110, 231, 255, 0.16);
  border-color: rgba(110, 231, 255, 0.45);
  color: #6ee7ff;
}

.tb.strong { font-weight: 700; }
.tb.italic { font-style: italic; }
.tb.underline { text-decoration: underline; }
.tb.strike { text-decoration: line-through; }
.tb.mono { font-family: ui-monospace, Consolas, monospace; }

.block-select {
  width: 106px;
}

.color-group {
  position: relative;
}

.dot {
  display: inline-block;
  width: 9px;
  height: 9px;
  margin-right: 3px;
  border-radius: 2px;
  vertical-align: -1px;
}

.color-pop {
  position: absolute;
  z-index: 20;
  top: 30px;
  left: 0;
  display: grid;
  grid-template-columns: repeat(4, 22px);
  gap: 5px;
  padding: 8px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 8px;
  background: #12162a;
  box-shadow: 0 12px 30px rgba(0, 0, 0, 0.5);
}

.swatch {
  width: 22px;
  height: 22px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 4px;
  cursor: pointer;
}

.swatch.reset {
  background: transparent;
  color: #7c849b;
  font-size: 11px;
}

.table-bar {
  background: #0c1020;
  gap: 2px;
}

.hint {
  margin-right: 6px;
  font-size: 12px;
  color: #7c849b;
}

/* ── 编辑区 ─────────────────────────────────────────────── */

.canvas {
  flex: 1;
  min-height: 380px;
  max-height: 62vh;
  overflow: auto;
}

.status {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 5px 10px;
  border-top: 1px solid rgba(255, 255, 255, 0.07);
  background: #0e1120;
  font-size: 11px;
  color: #7c849b;
}

.status-hint {
  color: #5d6478;
}

/* ── 对话框 ─────────────────────────────────────────────── */

.dialog-form {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.dialog-tip {
  margin: 0;
  font-size: 11px;
  line-height: 1.7;
  color: #7c849b;
}

.dialog-tip code {
  padding: 1px 4px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.06);
  font-family: ui-monospace, Consolas, monospace;
}

.dialog-footer {
  display: flex;
  align-items: center;
  gap: 8px;
}

.spacer {
  flex: 1;
}

/* ── 正文排版（ProseMirror 内部，scoped 命中不到，必须 :deep） ── */

.rich-editor :deep(.ProseMirror) {
  min-height: 380px;
  padding: 16px 18px;
  outline: none;
  color: #d5dbe8;
  font-size: 14px;
  line-height: 1.85;
}

.rich-editor :deep(.ProseMirror p) {
  margin: 0 0 12px;
}

.rich-editor :deep(.ProseMirror h1),
.rich-editor :deep(.ProseMirror h2),
.rich-editor :deep(.ProseMirror h3) {
  margin: 22px 0 10px;
  color: #e9ecf5;
  font-weight: 600;
  line-height: 1.35;
}

.rich-editor :deep(.ProseMirror h1) { font-size: 24px; }
.rich-editor :deep(.ProseMirror h2) { font-size: 19px; }
.rich-editor :deep(.ProseMirror h3) { font-size: 16px; }

.rich-editor :deep(.ProseMirror ul),
.rich-editor :deep(.ProseMirror ol) {
  margin: 0 0 12px;
  padding-left: 22px;
}

.rich-editor :deep(.ProseMirror li) {
  margin: 3px 0;
}

.rich-editor :deep(.ProseMirror blockquote) {
  margin: 14px 0;
  padding: 6px 14px;
  border-left: 2px solid rgba(110, 231, 255, 0.5);
  background: rgba(110, 231, 255, 0.05);
  color: #a9b1c6;
}

.rich-editor :deep(.ProseMirror code) {
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.08);
  color: #f2d18d;
  font-family: ui-monospace, Consolas, monospace;
  font-size: 12.5px;
}

.rich-editor :deep(.ProseMirror pre) {
  margin: 14px 0;
  padding: 12px 14px;
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  background: #06070d;
  overflow-x: auto;
}

.rich-editor :deep(.ProseMirror pre code) {
  padding: 0;
  background: none;
  color: #d5dbe8;
}

.rich-editor :deep(.ProseMirror hr) {
  margin: 20px 0;
  border: none;
  border-top: 1px solid rgba(255, 255, 255, 0.12);
}

.rich-editor :deep(.ProseMirror a) {
  color: #6ee7ff;
  text-decoration: underline;
  text-underline-offset: 3px;
}

.rich-editor :deep(.ProseMirror img) {
  max-width: 100%;
  border-radius: 8px;
}

.rich-editor :deep(.ProseMirror mark) {
  padding: 1px 2px;
  border-radius: 3px;
  color: inherit;
}

.rich-editor :deep(.ProseMirror table) {
  width: 100%;
  margin: 14px 0;
  border-collapse: collapse;
  table-layout: fixed;
}

.rich-editor :deep(.ProseMirror th),
.rich-editor :deep(.ProseMirror td) {
  padding: 6px 9px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  vertical-align: top;
}

.rich-editor :deep(.ProseMirror th) {
  background: rgba(255, 255, 255, 0.05);
  color: #e9ecf5;
  font-weight: 600;
}

/* 表格被选中的单元格（合并/拆分时要看得见选了什么） */
.rich-editor :deep(.ProseMirror .selectedCell::after) {
  position: absolute;
  z-index: 2;
  inset: 0;
  background: rgba(110, 231, 255, 0.16);
  content: '';
  pointer-events: none;
}

.rich-editor :deep(.ProseMirror .column-resize-handle) {
  position: absolute;
  top: 0;
  bottom: -2px;
  width: 3px;
  background: #6ee7ff;
  pointer-events: none;
}

/* 任务清单 */
.rich-editor :deep(.ProseMirror ul[data-type='taskList']) {
  padding-left: 4px;
  list-style: none;
}

.rich-editor :deep(.ProseMirror ul[data-type='taskList'] li) {
  display: flex;
  gap: 8px;
  align-items: flex-start;
}

.rich-editor :deep(.ProseMirror ul[data-type='taskList'] li > label) {
  flex: none;
  margin-top: 3px;
}

.rich-editor :deep(.ProseMirror ul[data-type='taskList'] li > div) {
  flex: 1;
  min-width: 0;
}

/* 空内容提示（Placeholder 扩展加的 data-placeholder） */
.rich-editor :deep(.ProseMirror p.is-editor-empty:first-child::before) {
  float: left;
  height: 0;
  color: #5d6478;
  content: attr(data-placeholder);
  pointer-events: none;
}
</style>
