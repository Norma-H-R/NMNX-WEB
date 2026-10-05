/**
 * 文件库页的**页内死数据**（前端临时填充，不进数据库）
 *
 * ⚠️ 这里没有一条是真实上传的文件。它写在这个文件里，只为了让「文件库」页面
 *    能看见版式、筛选与分页交互。按用户 2026-10-05 的要求，本页**不做真分页、
 *    不发请求**，数据也只放在前端。
 *
 * ## 图片从哪来（用户已同意这么做）
 *
 * 用户原话："你不要生成图片，可以从百度上扒图……只需要图片大小进行占位就行"，
 * 并明确表示来源与风格都不在乎。
 * 所以图片 `url` 填的是**网络占位图直链**（按 seed 生成，同一 id 每次拿到同一张图，
 * 便于截图比对）。两个必须注意的点：
 *   1. 这些链接**随时会失效**，且**离线环境下根本加载不出来** ——
 *      页面已为此做了兜底：图片加载失败时退化成"渐变底 + 文件名"的图块，
 *      版式不会塌。
 *   2. 所有 `<img>` 都必须带 `referrerpolicy="no-referrer"`，
 *      否则图床类链接会因为防盗链返回 403（页面里已加）。
 *
 * ## 字段为什么长这样
 *
 * 刻意与真实后端的出参契约对齐（`uploads` 登记册那一套）：
 * `id` / `kind` / `name` / `size` / `mime` / `url` / `uploader` / `created_at` / `refs`。
 * 将来接上真接口时**只换数据来源，页面模板一行都不用改**。
 *
 * `refs`（被哪些内容引用）是删除确认里要列出来的东西 ——
 * 真实后端做的是"定向查已登记的引用字段"，不是全表 LIKE 扫 HTML。
 *
 * @version 0.1.0
 * @since 2026-10-05
 */

import type { ToneName } from '@/types/user'

/** 展示类型。取值与后端 `Upload::KIND_*` 一致（**由后端按 MIME 判定，不信前端**） */
export type FileKind = 'image' | 'video' | 'audio' | 'doc' | 'sheet' | 'pdf' | 'other'

/** 一条引用记录：这个文件被谁用了、用在哪一列 */
export interface FileRef {
  type: string
  id: number
  label: string
  field: string
}

export interface FileItem {
  id: string
  kind: FileKind
  name: string
  /** 字节 */
  size: number
  mime: string
  /** 图片类为外链占位图；其它类型是虚构路径（点了也下不到东西） */
  url: string
  uploader: { id: number, name: string } | null
  created_at: string
  /** 被引用的位置（空数组 = 没人用，可以放心删） */
  refs: FileRef[]
  meta: {
    width?: number
    height?: number
    /** 音视频时长（秒） */
    duration?: number
  }
}

/**
 * 类型的中文名与配色（页面上的标签用它）。
 *
 * `tone` 特意用 `ToneName` 而不是 `string` —— 类型收紧了，页面里就不用再断言，
 * 配色表也保证一定能查到（`TONE_COLORS` 与它是同一套色名）。
 */
export const KIND_META: Record<FileKind, { label: string, tone: ToneName }> = {
  image: { label: '图片', tone: 'cyan' },
  video: { label: '视频', tone: 'violet' },
  audio: { label: '音频', tone: 'violet' },
  doc: { label: '文档', tone: 'green' },
  sheet: { label: '表格', tone: 'green' },
  pdf: { label: 'PDF', tone: 'gold' },
  other: { label: '其它', tone: 'slate' },
}

// ── 生成用具 ──────────────────────────────────────────────────────────

function makeRandom(seed: number): () => number {
  let state = seed >>> 0

  return () => {
    state = (state * 1664525 + 1013904223) >>> 0

    return state / 0x1_0000_0000
  }
}

function pickNumber(list: readonly number[], rnd: () => number, fallback = 0): number {
  return list[Math.floor(rnd() * list.length)] ?? fallback
}

/** 相对今天往前推 `days` 天，落在当天某个时刻 */
function atDaysAgo(days: number, hour: number, minute: number): string {
  const date = new Date()
  date.setDate(date.getDate() - days)
  date.setHours(hour, minute, 0, 0)

  return date.toISOString()
}

// ── 素材池 ────────────────────────────────────────────────────────────

const UPLOADERS: readonly { id: number, name: string }[] = [
  { id: 1, name: 'root' },
  { id: 2, name: '林晚' },
  { id: 3, name: '周叙' },
  { id: 4, name: '陈屿' },
  { id: 5, name: '苏行' },
  { id: 6, name: '许知遥' },
  { id: 7, name: '沈砚' },
  { id: 8, name: '顾清和' },
]

/** 图片主题（决定文件名与尺寸，看起来才像真的一批宣传素材） */
const IMAGE_TOPICS: readonly { name: string, width: number, height: number }[] = [
  { name: '首页主视觉', width: 1920, height: 1080 },
  { name: '产品截图-主控面板', width: 1600, height: 900 },
  { name: '产品截图-跟随端', width: 1600, height: 900 },
  { name: '延迟实测曲线', width: 1200, height: 720 },
  { name: '架构示意图', width: 1400, height: 800 },
  { name: '授权流程示意图', width: 1200, height: 675 },
  { name: '文章封面-快速上手', width: 800, height: 450 },
  { name: '文章封面-版本发布', width: 800, height: 450 },
  { name: '论坛版块头图', width: 1280, height: 360 },
  { name: '会员头像默认图', width: 256, height: 256 },
  { name: '公众号二维码', width: 430, height: 430 },
  { name: '回测报告折线图', width: 1200, height: 720 },
  { name: '配色规范-深色', width: 1440, height: 900 },
  { name: '登录页视觉图', width: 1200, height: 1500 },
  { name: '页脚字标', width: 360, height: 120 },
  { name: '公告横幅-维护通知', width: 1040, height: 300 },
]

const VIDEO_TOPICS: readonly string[] = [
  '主控 EA 安装演示', '跟随端部署演示', '授权码激活演示', '回测报告解读',
  '命名管道链路讲解', '风控模块走查',
]

const DOC_TOPICS: readonly string[] = [
  '产品需求文档', '接口对接说明', '运维手册', '发布检查清单',
  '风险揭示书模板', '用户协议草稿',
]

const SHEET_TOPICS: readonly string[] = [
  '延迟实测原始数据', '产品清单', '会员导出', '许可发放记录', '回测结果汇总',
]

const PDF_TOPICS: readonly string[] = [
  '延迟测试报告', '安全审查结论', '月度运营报告', '第三方组件清单',
]

const AUDIO_TOPICS: readonly string[] = ['公告语音提示', '客服引导语', '培训录音-上', '培训录音-下']

const OTHER_TOPICS: readonly string[] = ['设计源文件', '字体子集包', '构建产物', '日志归档']

/** 图片的占位图地址：按 seed 取，同一 id 永远是同一张 */
function placeholderImage(seed: number): string {
  return `https://picsum.photos/seed/nmnx-${seed}/800/600`
}

// ── 引用池（只有一部分文件被引用，删起来才有"能不能删"的区别） ──

const REF_POOL: readonly FileRef[] = [
  { type: '文章', id: 12, label: '主控 EA 快速上手', field: 'body_html' },
  { type: '文章', id: 18, label: '跟随端延迟实测报告', field: 'body_html' },
  { type: '文章', id: 24, label: '10 月 5 日凌晨授权服务维护', field: 'body_html' },
  { type: '博客', id: 87, label: '命名管道直驱的三个坑', field: 'cover_url' },
  { type: '博客', id: 91, label: '一次失败的网格复盘', field: 'blog_attachments.upload_id' },
  { type: '产品', id: 3, label: 'NMNX 跟随端 Pro', field: 'cover_url' },
  { type: '产品', id: 1, label: 'NMNX 主控 EA', field: 'gallery' },
  { type: '论坛帖', id: 402, label: '如何看懂回测报告', field: 'body_html' },
]

// ── 生成 ──────────────────────────────────────────────────────────────

const TOTAL = 126

/** 各类型的配比：图片为主（宣传素材最多），其余少量点缀 */
function kindAt(index: number): FileKind {
  const bucket = index % 21

  if (bucket < 12) return 'image' // 12/21 ≈ 57%
  if (bucket < 14) return 'video'
  if (bucket < 16) return 'doc'
  if (bucket < 17) return 'pdf'
  if (bucket < 18) return 'sheet'
  if (bucket < 19) return 'audio'

  return 'other'
}

export const FILE_ITEMS: FileItem[] = (() => {
  const rnd = makeRandom(20261006)
  const list: FileItem[] = []
  /** 每个类型的序号，让文件名带 -01 / -02 这种号 */
  const counters: Record<string, number> = {}

  const nextNo = (kind: string): string => {
    counters[kind] = (counters[kind] ?? 0) + 1

    return String(counters[kind]).padStart(2, '0')
  }

  for (let index = 0; index < TOTAL; index++) {
    const kind = kindAt(index)
    const no = nextNo(kind)
    const daysBack = Math.floor(index / 3) + (index % 3)

    let name = ''
    let mime = ''
    let size = 0
    let url = ''
    const meta: FileItem['meta'] = {}

    if (kind === 'image') {
      const topic = IMAGE_TOPICS[index % IMAGE_TOPICS.length] ?? IMAGE_TOPICS[0]
      if (!topic) continue

      const ext = index % 4 === 0 ? 'webp' : 'png'
      name = `${topic.name}-${no}.${ext}`
      mime = ext === 'webp' ? 'image/webp' : 'image/png'
      size = pickNumber([86_400, 152_300, 248_900, 431_700, 620_400, 1_240_800], rnd, 220_000)
      url = placeholderImage(index + 1)
      meta.width = topic.width
      meta.height = topic.height
    } else if (kind === 'video') {
      const topic = VIDEO_TOPICS[index % VIDEO_TOPICS.length] ?? '演示视频'
      name = `${topic}-${no}.mp4`
      mime = 'video/mp4'
      size = pickNumber([8_400_000, 18_600_000, 42_300_000, 96_800_000], rnd, 20_000_000)
      url = `/storage/uploads/2026/10/${kind}/${no}.mp4`
      meta.duration = pickNumber([48, 126, 215, 384, 620], rnd, 120)
    } else if (kind === 'doc') {
      const topic = DOC_TOPICS[index % DOC_TOPICS.length] ?? '说明文档'
      name = `${topic}-${no}.docx`
      mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
      size = pickNumber([42_000, 96_500, 184_200, 362_000], rnd, 120_000)
      url = `/storage/uploads/2026/10/${kind}/${no}.docx`
    } else if (kind === 'pdf') {
      const topic = PDF_TOPICS[index % PDF_TOPICS.length] ?? '报告'
      name = `${topic}-${no}.pdf`
      mime = 'application/pdf'
      size = pickNumber([186_000, 524_000, 1_860_000, 4_320_000], rnd, 800_000)
      url = `/storage/uploads/2026/10/${kind}/${no}.pdf`
    } else if (kind === 'sheet') {
      const topic = SHEET_TOPICS[index % SHEET_TOPICS.length] ?? '数据表'
      name = `${topic}-${no}.xlsx`
      mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
      size = pickNumber([24_600, 68_300, 142_800, 386_100], rnd, 90_000)
      url = `/storage/uploads/2026/10/${kind}/${no}.xlsx`
    } else if (kind === 'audio') {
      const topic = AUDIO_TOPICS[index % AUDIO_TOPICS.length] ?? '录音'
      name = `${topic}-${no}.mp3`
      mime = 'audio/mpeg'
      size = pickNumber([1_240_000, 3_680_000, 8_420_000], rnd, 3_000_000)
      url = `/storage/uploads/2026/10/${kind}/${no}.mp3`
      meta.duration = pickNumber([36, 92, 168, 246], rnd, 90)
    } else {
      const topic = OTHER_TOPICS[index % OTHER_TOPICS.length] ?? '归档'
      name = `${topic}-${no}.zip`
      mime = 'application/zip'
      size = pickNumber([2_460_000, 12_800_000, 48_600_000], rnd, 8_000_000)
      url = `/storage/uploads/2026/10/${kind}/${no}.zip`
    }

    // 约 1/3 的文件被内容引用过 —— 这样删除确认里"能不能删"才有两种情况可看
    const refCount = index % 3 === 0 ? 1 + (index % 2) : 0
    const refs: FileRef[] = []
    for (let r = 0; r < refCount; r++) {
      const ref = REF_POOL[(index + r) % REF_POOL.length]
      if (ref) refs.push(ref)
    }

    list.push({
      id: `up_${String(1000 + index)}`,
      kind,
      name,
      size,
      mime,
      url,
      // 每 17 个里有 1 个没有上传者（系统生成的，如批量导入的素材）
      uploader: index % 17 === 0 ? null : (UPLOADERS[index % UPLOADERS.length] ?? null),
      created_at: atDaysAgo(daysBack, 9 + (index % 10), (index * 7) % 60),
      refs,
      meta,
    })
  }

  return list
})()

/** 类型筛选项（页面工具条用） */
export const KIND_OPTIONS: readonly { label: string, value: FileKind }[] = [
  { label: '图片', value: 'image' },
  { label: '视频', value: 'video' },
  { label: '音频', value: 'audio' },
  { label: '文档', value: 'doc' },
  { label: '表格', value: 'sheet' },
  { label: 'PDF', value: 'pdf' },
  { label: '其它', value: 'other' },
]
