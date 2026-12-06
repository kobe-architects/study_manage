// 間違いノート共通: ページの寸法・既定の配置・画像の読み込み・並び
import { mistakeApi } from '@/api/mistake'
import type { MistakeLayout, MistakeLayoutItem, MistakeMastery, MistakeNoteSummary } from '@/types'

/**
 * ページの寸法（px、6px = 1mm）。
 * 印刷は A4（1260×1782）で、とじ側 25mm・外側 10mm・上下 12mm の余白を取り、
 * 残りの 1050×1638 に見出し（56）＋間（12）＋ノート本体（1570）を置く。
 * 編集画面と画面表示はノート本体（NOTE_W × NOTE_H）の座標で扱う。
 */
export const NOTE_W = 1050
export const NOTE_H = 1570
export const PAGE_W = 1260
export const PAGE_H = 1782
export const GUTTER = 150 // とじ側（パンチ穴）の余白 25mm
export const OUTER = 60 // 外側の余白 10mm
export const PAGE_TOP = 72
export const HEADER_H = 56
export const HEADER_GAP = 12

/** 科目「その他」の subjectId（API と共通。分類を持たず、本棚ではデッキ別の参照のみ） */
export const OTHER_SUBJECT = -1
export const OTHER_SUBJECT_COLOR = '#6b7280'

/** 定着度（手動で付ける。閲覧・出題の絞り込みに使う） */
export const MASTERIES: { key: MistakeMastery; label: string; color: string; bg: string }[] = [
  { key: 'mastered', label: '定着', color: '#1f7a45', bg: '#e6f5ec' },
  { key: 'unsure', label: 'あいまい', color: '#2f5fc4', bg: '#e8effb' },
  { key: 'unmastered', label: '未定着', color: '#c0444f', bg: '#fdeef0' },
]
export function masteryInfo(m: MistakeMastery | null | undefined): { key: MistakeMastery | 'none'; label: string; color: string; bg: string } {
  return MASTERIES.find((x) => x.key === m) ?? { key: 'none', label: '未設定', color: '#6b7280', bg: '#f1f2f4' }
}
/** 定着度の絞り込み（'all' = 絞らない、'none' = 未設定だけ） */
export type MasteryFilter = 'all' | MistakeMastery | 'none'
export function matchMastery(n: { mastery: MistakeMastery | null }, f: MasteryFilter): boolean {
  if (f === 'all') return true
  if (f === 'none') return !n.mastery
  return n.mastery === f
}

/** デッキ（本）の色の候補 */
export const DECK_COLORS = ['#3b50cc', '#e0533d', '#2e9d62', '#d98a2b', '#8b5cf6', '#0ea5a4', '#be185d', '#6b7280', '#92400e', '#1c2024']

/** ペンの色・太さ */
export const PEN_COLORS = ['#1c2024', '#e0533d', '#3b50cc', '#2e9d62']
export const PEN_WIDTHS: { label: string; width: number }[] = [
  { label: '細', width: 3 },
  { label: '中', width: 5 },
  { label: '太', width: 9 },
]
/** 文字の大きさ（ページ座標の px） */
export const FONT_SIZES: { label: string; size: number }[] = [
  { label: '小', size: 24 },
  { label: '中', size: 30 },
  { label: '大', size: 38 },
]
export const DEFAULT_FONT = 30
export const LINE_HEIGHT = 1.5
/** 文字の大きさのスライダーの範囲（ページ座標の px） */
export const FONT_MIN = 16
export const FONT_MAX = 96
/** 文字の色（先頭が既定の黒） */
export const TEXT_COLORS = ['#1c2024', '#e0533d', '#3b50cc', '#2e9d62', '#e08a00', '#8a4fd1', '#8a9099']
export const TEXT_INK = TEXT_COLORS[0]!
/** 文字の枠の背景（'' = なし）。蛍光ペンのような淡い色 */
export const TEXT_BGS = ['', '#fff3a3', '#ffdbe2', '#d9e8ff', '#d8f3e0', '#eceef1']

/** 文字の見た目（新しく作る文字の枠の既定。端末に記憶） */
export interface TextStyle {
  fontSize: number
  color: string
  bold: boolean
  bg: string
}
const TEXT_STYLE_KEY = 'sm_mn_text'
export function loadTextStyle(): TextStyle {
  const d: TextStyle = { fontSize: DEFAULT_FONT, color: TEXT_INK, bold: false, bg: '' }
  try {
    const s = JSON.parse(localStorage.getItem(TEXT_STYLE_KEY) ?? 'null') as Partial<TextStyle> | null
    if (!s) return d
    const fs = Number(s.fontSize)
    return {
      fontSize: Number.isFinite(fs) ? Math.min(FONT_MAX, Math.max(FONT_MIN, fs)) : d.fontSize,
      color: typeof s.color === 'string' && s.color ? s.color : d.color,
      bold: !!s.bold,
      bg: typeof s.bg === 'string' ? s.bg : '',
    }
  } catch {
    return d
  }
}
export function saveTextStyle(s: TextStyle) {
  localStorage.setItem(TEXT_STYLE_KEY, JSON.stringify(s))
}
/** 文字の枠に持たせる見た目（既定の値は持たせず、layout を小さく保つ） */
export function textStyleProps(s: TextStyle): Partial<MistakeLayoutItem> {
  const p: Partial<MistakeLayoutItem> = { fontSize: s.fontSize }
  if (s.color && s.color !== TEXT_INK) p.color = s.color
  if (s.bold) p.bold = true
  if (s.bg) p.bg = s.bg
  return p
}

let seq = 0
export function newItemId(prefix = 'i'): string {
  seq += 1
  return `${prefix}${Date.now().toString(36)}${seq}`
}

export function ensureLayout(l?: Partial<MistakeLayout> | null): MistakeLayout {
  return { items: Array.isArray(l?.items) ? l!.items! : [], ink: Array.isArray(l?.ink) ? l!.ink! : [] }
}

/** 対象の問題の写真の既定の大きさ（幅いっぱい・高さは最大 720） */
export function fitProblem(w: number, h: number): { x: number; y: number; w: number; h: number } {
  const maxH = 720
  let fw = NOTE_W
  let fh = h > 0 && w > 0 ? Math.round((NOTE_W * h) / w) : 600
  if (fh > maxH) {
    fh = maxH
    fw = Math.round((maxH * w) / h)
  }
  return { x: Math.round((NOTE_W - fw) / 2), y: 0, w: fw, h: fh }
}

/** 説明用の画像の既定の大きさ（幅 420） */
export function fitExtra(w: number, h: number, below: number): { x: number; y: number; w: number; h: number } {
  const fw = 420
  const fh = h > 0 && w > 0 ? Math.round((fw * h) / w) : 300
  return { x: NOTE_W - fw - 20, y: Math.min(NOTE_H - fh - 20, below + 40), w: fw, h: fh }
}

/** 文字の枠の既定（問題の写真の下、ページの下端まで） */
export function defaultTextItem(below: number): MistakeLayoutItem {
  const y = below + 28
  return { id: newItemId('t'), type: 'text', text: '', fontSize: DEFAULT_FONT, x: 0, y, w: NOTE_W, h: Math.max(320, NOTE_H - y) }
}

/** 配置の一番下（文字の枠を置く位置の目安） */
export function bottomOf(items: MistakeLayoutItem[]): number {
  return items.reduce((m, it) => Math.max(m, it.y + it.h), 0)
}

/**
 * 置いたもの（画像・文字・手書き）全体を囲む矩形。何も無ければ null。
 * 編集画面はページの外にも自由に置けるので、印刷・閲覧ではこの矩形をページに収めて描く。
 */
export function contentBox(layout: MistakeLayout): { x: number; y: number; w: number; h: number } | null {
  let x1 = Infinity
  let y1 = Infinity
  let x2 = -Infinity
  let y2 = -Infinity
  for (const it of layout.items) {
    if (it.type === 'text' && !(it.text ?? '').trim()) continue
    x1 = Math.min(x1, it.x)
    y1 = Math.min(y1, it.y)
    x2 = Math.max(x2, it.x + it.w)
    y2 = Math.max(y2, it.y + it.h)
  }
  for (const st of layout.ink) {
    const r = st.width / 2
    for (let i = 0; i + 1 < st.points.length; i += 2) {
      x1 = Math.min(x1, st.points[i]! - r)
      y1 = Math.min(y1, st.points[i + 1]! - r)
      x2 = Math.max(x2, st.points[i]! + r)
      y2 = Math.max(y2, st.points[i + 1]! + r)
    }
  }
  if (!Number.isFinite(x1) || !Number.isFinite(y1)) return null
  return { x: x1, y: y1, w: Math.max(1, x2 - x1), h: Math.max(1, y2 - y1) }
}

/**
 * 印刷・閲覧で使う変換: 置いたもの全体の左上をページの左上に合わせ、ページより大きければ収まるように縮小する
 * （ページより小さいときは等倍のまま）。
 */
export function fitToPage(layout: MistakeLayout): { scale: number; dx: number; dy: number } {
  const b = contentBox(layout)
  if (!b) return { scale: 1, dx: 0, dy: 0 }
  const scale = Math.min(1, NOTE_W / b.w, NOTE_H / b.h)
  return { scale, dx: -b.x, dy: -b.y }
}

// ---- ページ割り（1 ページに複数の問題を収める） ----

/** 問題ごとの見出し行の高さ（分野・タイトル・出典・日付） */
export const ENTRY_HEAD = 46
/** 問題と問題の間（真ん中に罫線を引く）。上下に十分な余白を取る */
export const ENTRY_GAP = 64

export interface PageEntry {
  note: MistakeNoteSummary
  /** ノート本体の中での位置（見出し行の上端） */
  y: number
  /** 見出し行を含む高さ */
  h: number
  /** 描画の倍率（幅がページに収まるように。1 問でページに収まらないときはさらに縮小） */
  scale: number
  /** 描画部分の高さ（倍率を掛けた後） */
  contentH: number
}

export interface BinderPage {
  index: number
  subjectId: number | null
  subjectName: string
  color: string | null
  entries: PageEntry[]
}

/**
 * ノート（バインダー順）をページに割り付ける。
 * 置いたもの全体の大きさ（contentW/H）から高さを決め、ページに収まるうちは同じページに続けて置く。
 * 科目が変わるところでページを改める。1 問だけでページに収まらないときはその問題を縮小して 1 ページに収める。
 */
export function paginate(notes: MistakeNoteSummary[]): BinderPage[] {
  const pages: BinderPage[] = []
  let cur: BinderPage | null = null
  let y = 0
  for (const n of notes) {
    const cw = n.contentW > 0 ? n.contentW : NOTE_W
    const ch = n.contentH > 0 ? n.contentH : 400
    let scale = Math.min(1, NOTE_W / cw)
    let h = ENTRY_HEAD + ch * scale
    if (h > NOTE_H) {
      scale = (NOTE_H - ENTRY_HEAD) / ch
      h = NOTE_H
    }
    if (!cur || (cur.subjectId ?? 0) !== (n.subjectId ?? 0) || (cur.entries.length > 0 && y + h > NOTE_H)) {
      cur = { index: pages.length, subjectId: n.subjectId, subjectName: n.subjectName ?? '科目なし', color: n.colorSoft, entries: [] }
      pages.push(cur)
      y = 0
    }
    cur.entries.push({ note: n, y, h, scale, contentH: ch * scale })
    y += h + ENTRY_GAP
  }
  return pages
}

/** その問題が載っているページ（0 始まり）。無ければ -1 */
export function pageIndexOf(pages: BinderPage[], noteId: number): number {
  return pages.findIndex((p) => p.entries.some((e) => e.note.id === noteId))
}

/**
 * 撮影した写真・貼り付けた画像を、向きを直して長辺 maxSide px の JPEG にする（アップロード容量を抑える）。
 */
export async function fileToJpeg(file: Blob, maxSide = 1800, quality = 0.88): Promise<{ blob: Blob; width: number; height: number }> {
  let bmp: ImageBitmap | HTMLImageElement
  try {
    bmp = await createImageBitmap(file, { imageOrientation: 'from-image' })
  } catch {
    bmp = await loadFromBlob(file)
  }
  const w = 'width' in bmp ? bmp.width : 0
  const h = 'height' in bmp ? bmp.height : 0
  const scale = Math.min(1, maxSide / Math.max(w, h))
  const c = document.createElement('canvas')
  c.width = Math.max(1, Math.round(w * scale))
  c.height = Math.max(1, Math.round(h * scale))
  const ctx = c.getContext('2d')!
  ctx.fillStyle = '#fff'
  ctx.fillRect(0, 0, c.width, c.height)
  ctx.drawImage(bmp, 0, 0, c.width, c.height)
  if ('close' in bmp) bmp.close()
  const blob = await new Promise<Blob>((resolve, reject) => c.toBlob((b) => (b ? resolve(b) : reject(new Error('画像の変換に失敗しました'))), 'image/jpeg', quality))
  return { blob, width: c.width, height: c.height }
}

function loadFromBlob(blob: Blob): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(blob)
    const img = new Image()
    img.onload = () => {
      URL.revokeObjectURL(url)
      resolve(img)
    }
    img.onerror = () => {
      URL.revokeObjectURL(url)
      reject(new Error('画像を読み込めません'))
    }
    img.src = url
  })
}

// ---- 認証つき画像の object URL（画面表示・描画で共有。アプリを閉じるまで保持） ----
const urlCache = new Map<string, Promise<string>>()

export function imageObjectUrl(imageId: number, thumb = false): Promise<string> {
  const key = `${imageId}:${thumb ? 't' : 'f'}`
  let p = urlCache.get(key)
  if (!p) {
    p = mistakeApi.imageBlob(imageId, thumb).then((b) => URL.createObjectURL(b))
    p.catch(() => urlCache.delete(key))
    urlCache.set(key, p)
  }
  return p
}

/** 画像の差し替え・削除のときにキャッシュを捨てる */
export function forgetImageUrl(imageId: number) {
  for (const t of ['t', 'f']) {
    const key = `${imageId}:${t}`
    const p = urlCache.get(key)
    if (p) {
      p.then((u) => URL.revokeObjectURL(u)).catch(() => {})
      urlCache.delete(key)
    }
  }
}

/** ローカルで作った画像（アップロード直後の表示用）を登録する */
export function registerImageUrl(imageId: number, blob: Blob) {
  const url = URL.createObjectURL(blob)
  urlCache.set(`${imageId}:f`, Promise.resolve(url))
  urlCache.set(`${imageId}:t`, Promise.resolve(url))
}

export async function loadImageEl(imageId: number): Promise<HTMLImageElement> {
  const url = await imageObjectUrl(imageId)
  return new Promise((resolve, reject) => {
    const img = new Image()
    img.onload = () => resolve(img)
    img.onerror = () => reject(new Error('画像を読み込めません'))
    img.src = url
  })
}

/** 科目 → 分野（大分類 ／ 中分類）のグループ（一覧・インデックス用）。順番は API の並び（バインダーのページ順）のまま */
export interface MistakeGroup {
  key: string
  subjectId: number | null
  subjectName: string
  color: string | null
  field: string
  notes: MistakeNoteSummary[]
}

/** グループのキー（科目・大分類・中分類） */
export function groupKeyOf(n: { subjectId: number | null; majorId: number | null; midId: number | null }): string {
  return `${n.subjectId ?? 0}|${n.majorId ?? 0}|${n.midId ?? 0}`
}

export function groupNotes(notes: MistakeNoteSummary[]): MistakeGroup[] {
  const out: MistakeGroup[] = []
  for (const n of notes) {
    const key = groupKeyOf(n)
    let g = out.find((x) => x.key === key)
    if (!g) {
      g = { key, subjectId: n.subjectId, subjectName: n.subjectName ?? '科目なし', color: n.colorSoft, field: n.field ?? '', notes: [] }
      out.push(g)
    }
    g.notes.push(n)
  }
  return out
}

export function fmtDate(iso: string): string {
  const [y, m, d] = iso.split('-').map(Number)
  return `${y}/${m}/${d}`
}
