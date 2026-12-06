<script setup lang="ts">
/**
 * 間違いノートのページ編集。問題の写真・説明用の画像を動かす／大きさを変える、文字を入力する、ペンで手書きする。
 * 道具は親のヘッダー中央に横並びで出す（toolbarTo に Teleport。はみ出す分は横スクロール）。残り全部がキャンバス。
 * キャンバス右上の南京錠で拡縮・移動をロックできる（ロック中はホイール・ピンチ・ドラッグでの拡縮・移動をしない。書く・動かすはできる）。
 * ペンの種類（ペン・平型・マーカー・鉛筆）は lib/inkRender.ts。線の width は種類の倍率を掛けた実際の太さで保存する。
 * 方眼の下敷き（SVG のパターン）は画面に固定し、置いたものだけを拡縮・移動して見る。
 * 置ける範囲に壁はなく（ページの外でもよい）、印刷・閲覧のときに全体がページ（NOTE_W × NOTE_H）に収まるよう自動で調整する。
 * - 拡縮: マウスホイール（カーソル位置を中心・1 目盛り約 5%）、ピンチ、「−」「＋」（10% ずつ）「全体」「幅」
 * - 移動: ホイールボタン（中ボタン）のドラッグ、指 1 本（書く設定でないとき。画像・文字の枠の上ならその枠だけを動かす）／指 2 本のドラッグ
 * - トリミング: 画像を選んで「トリミング」→ ImageCropper で見せる範囲を決める（layout の crop に割合で保存。元の画像はそのまま）
 * - 選択: 画像・文字の枠をドラッグで移動、右下のつまみで大きさ変更。
 *   iPad: 枠を選んでから（タップ）、その枠の上で 2 本指のピンチをするとその枠だけを拡縮（＋移動）できる。選んでいない所のピンチはキャンバスの拡縮
 * - ペン / 消しゴム: Apple Pencil・マウスで書く。指は既定では移動（「指で書く」を ON にすると指でも書ける）
 *   パームリジェクション: Pencil が触れている間と離して 0.8 秒以内は指（手のひら）のタッチを無視する（親の installInkTouchGuard と併用）
 *   線を引いたまま少し止める（ホールド）と直線・円／楕円・長方形に整える（図形補正。lib/inkShapes.ts。「図形補正」で OFF にできる）
 * - 長押し（指）／右クリック: 画像・文字の枠の上で長押しするとその枠のメニュー（トリミング・問題に・解答に・前面へ・背面へ・削除）。
 *   スマホでは道具列の「削除」まで横スクロールしなくても画像を消せる（ユーザー指示 2026-12-01）
 * - 戻す / 進む: 道具の一番上。Ctrl+Z / Ctrl+Shift+Z（Ctrl+Y）
 * - 消しゴム: ピクセル消し（なぞった所だけ消す）／オブジェクト消し（触れた線をまるごと消す）を切り替えられる。
 *   消える範囲は小テストの添削と同じ赤い円で表示（画面上で一定の大きさ。拡大するほど細かく消せる。lib/inkErase.ts）
 * - 文字: 空いている所をクリック（タップ）するとその位置に文字の枠ができ、枠の中で入力。枠の縁をつまむと入力中でも移動できる。
 *   何も入力しないまま枠から離れると、その枠は自動で消える。選択の道具では枠ごとドラッグで移動、ダブルクリック（長押しメニューの「文字を編集」）で入力に戻る。
 *   文字の枠を選ぶと（文字の道具では未選択でも）大きさ（スライダー・A−/A+）・太字・文字の色・背景色を変えられる（ユーザー指示 2026-12-07）。
 *   最後に使った見た目は端末に記憶し（sm_mn_text）、次に作る枠の既定にする。入りきらないときは枠の高さを自動で伸ばす
 * 変更はひとまとまりごとに update:layout で親へ渡す（親が自動保存する）。写真の登録・画像の追加は親に頼む（requestProblem / requestExtra）。
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import ImageCropper from '@/components/ImageCropper.vue'
import { DEFAULT_FONT, FONT_MAX, FONT_MIN, LINE_HEIGHT, NOTE_H, NOTE_W, PEN_COLORS, PEN_WIDTHS, TEXT_BGS, TEXT_COLORS, TEXT_INK, contentBox, loadTextStyle, newItemId, saveTextStyle, textStyleProps, type TextStyle } from '@/lib/mistake'
import { clipStroke, strokeHits } from '@/lib/inkErase'
import { STROKE_KINDS, kindOf, svgPathAttrs } from '@/lib/inkRender'
import { recognizeShape, straightLine, type InkShape } from '@/lib/inkShapes'
import { haptic, isTouch } from '@/lib/native'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import type { ImageCrop, MistakeLayout, MistakeLayoutItem, MistakeStroke, StrokeKind } from '@/types'

type Tool = 'select' | 'pen' | 'eraser' | 'text'

const props = defineProps<{ layout: MistakeLayout; urls: Record<number, string>; hasProblem: boolean; busy?: boolean; canAddProblem?: boolean; toolbarTo?: HTMLElement | null }>()
const emit = defineEmits<{ 'update:layout': [layout: MistakeLayout]; removeImage: [imageId: number]; requestProblem: []; requestExtra: []; requestAnswer: []; requestPaste: []; makeProblem: [imageId: number]; makeAnswer: [imageId: number] }>()

const ui = useUiStore()
const gid = newItemId('g') // 方眼パターンの id（画面内で一意に）

// ---- 道具 ----
const tool = ref<Tool>(isTouch ? 'pen' : 'select')
/** ペンの太さ・種類・色は端末（localStorage）とユーザー設定（prefs.mistakePen。別の端末でも同じになる）の両方に保存する。
 *  端末に記憶がなければサーバーの設定、それもなければ既定（細字・ペン・黒） */
const auth = useAuthStore()
const serverPen = auth.settings?.prefs?.mistakePen
const color = ref(localStorage.getItem('sm_mn_color') ?? serverPen?.color ?? PEN_COLORS[0]!)
const WIDTH_MIN = 1
const WIDTH_MAX = 14
const savedWidth = Number(localStorage.getItem('sm_mn_width') ?? serverPen?.width ?? PEN_WIDTHS[0]!.width)
const width = ref(Number.isFinite(savedWidth) && savedWidth > 0 ? Math.min(WIDTH_MAX, Math.max(WIDTH_MIN, savedWidth)) : PEN_WIDTHS[0]!.width)
const fingerDraw = ref(localStorage.getItem('sm_mn_finger') === '1')
watch(color, (c) => localStorage.setItem('sm_mn_color', c))
watch(width, (w) => localStorage.setItem('sm_mn_width', String(w)))
watch(fingerDraw, (f) => localStorage.setItem('sm_mn_finger', f ? '1' : '0'))
/** 図形補正（線を引いたまま止めると直線・円／楕円・長方形に整える）。既定は ON */
const shapeSnap = ref(localStorage.getItem('sm_mn_shape') !== '0')
watch(shapeSnap, (s) => localStorage.setItem('sm_mn_shape', s ? '1' : '0'))
/** 消しゴム: pixel = なぞった所だけ消す、stroke = 触れた線をまるごと消す（オブジェクト消し） */
const eraseMode = ref<'pixel' | 'stroke'>(localStorage.getItem('sm_mn_erase') === 'stroke' ? 'stroke' : 'pixel')
watch(eraseMode, (m) => localStorage.setItem('sm_mn_erase', m))
/** ペンの種類（ペン・平型・マーカー・鉛筆） */
const savedKind = localStorage.getItem('sm_mn_kind') ?? serverPen?.kind ?? null
const penKind = ref<StrokeKind>(STROKE_KINDS.some((k) => k.kind === savedKind) ? (savedKind as StrokeKind) : 'pen')
watch(penKind, (k) => localStorage.setItem('sm_mn_kind', k))
// サーバーのユーザー設定にも保存（少し待ってまとめて送る。失敗しても端末の記憶は残る）
let penSaveTimer: ReturnType<typeof setTimeout> | undefined
watch([width, penKind, color], () => {
  clearTimeout(penSaveTimer)
  penSaveTimer = setTimeout(() => {
    auth.updateSettings({ prefs: { mistakePen: { width: width.value, kind: penKind.value, color: color.value } } }).catch(() => {})
  }, 800)
})
/** ロック: ON の間はホイール・ピンチ・ドラッグでの拡縮・移動をしない（書く・動かすはできる） */
const locked = ref(localStorage.getItem('sm_mn_lock') === '1')
watch(locked, (l) => localStorage.setItem('sm_mn_lock', l ? '1' : '0'))
const selectedId = ref<string | null>(null)
const selected = computed(() => props.layout.items.find((i) => i.id === selectedId.value) ?? null)
const canDelete = computed(() => !!selected.value && !(selected.value.type === 'image' && selected.value.role === 'problem'))
/** 選択中の説明用の画像を「問題」にできるか */
const canMakeProblem = computed(() => !!selected.value && selected.value.type === 'image' && selected.value.role !== 'problem' && !!selected.value.imageId)
/** 選択中の説明用の画像を「解答の画像」にできる（問題解答モードで「解答を表示」に使う） */
const canMakeAnswer = computed(() => !!selected.value && selected.value.type === 'image' && !selected.value.role && !!selected.value.imageId)
const hasAnswer = computed(() => props.layout.items.some((i) => i.role === 'answer'))

// ---- ステージ（表示枠）と拡大縮小・移動 ----
const stage = ref<HTMLElement | null>(null)
const stageW = ref(800)
const stageH = ref(600)
const z = ref(0.5)
const tx = ref(0)
const ty = ref(0)
const Z_MIN = 0.1
const Z_MAX = 6
let fitted = false
let ro: ResizeObserver | null = null

function measure() {
  const el = stage.value
  if (!el) return
  stageH.value = el.clientHeight
  stageW.value = el.clientWidth
  if (!fitted && stageW.value > 0 && stageH.value > 0) {
    fitted = true
    fitAll()
  }
}
/** 置いたもの全体（とページ 1 枚分の広さ）が収まる倍率に */
function fitAll() {
  const b = contentBox(props.layout)
  const x1 = Math.min(0, b?.x ?? 0)
  const y1 = Math.min(0, b?.y ?? 0)
  const x2 = Math.max(NOTE_W, b ? b.x + b.w : 0)
  const y2 = Math.max(NOTE_H, b ? b.y + b.h : 0)
  const nz = Math.min((stageW.value - 32) / (x2 - x1), (stageH.value - 32) / (y2 - y1))
  z.value = clamp(nz, Z_MIN, Z_MAX)
  tx.value = Math.round((stageW.value - (x2 - x1) * z.value) / 2 - x1 * z.value)
  ty.value = Math.round((stageH.value - (y2 - y1) * z.value) / 2 - y1 * z.value)
}
/** 幅いっぱいに */
function fitWidth() {
  z.value = clamp((stageW.value - 32) / NOTE_W, Z_MIN, Z_MAX)
  tx.value = 16
  ty.value = 16
}
/** (cx, cy)（ステージ内の座標）を中心に factor 倍 */
function zoomAt(factor: number, cx: number, cy: number) {
  const nz = clamp(z.value * factor, Z_MIN, Z_MAX)
  tx.value = cx - ((cx - tx.value) * nz) / z.value
  ty.value = cy - ((cy - ty.value) * nz) / z.value
  z.value = nz
}
function zoomStep(dir: 1 | -1) {
  zoomAt(dir > 0 ? 1.1 : 1 / 1.1, stageW.value / 2, stageH.value / 2)
}
function onWheel(e: WheelEvent) {
  if (locked.value) return
  const r = stage.value!.getBoundingClientRect()
  // 1 目盛り（deltaY 100）でおよそ 5%。トラックパッドのピンチ（ctrlKey）は少し強めに
  const factor = Math.exp(-e.deltaY * (e.ctrlKey ? 0.002 : 0.0005))
  zoomAt(factor, e.clientX - r.left, e.clientY - r.top)
}
const pageStyle = computed(() => ({
  width: NOTE_W + 'px',
  height: NOTE_H + 'px',
  transform: `translate(${tx.value}px, ${ty.value}px) scale(${z.value})`,
  '--inv': String(1 / z.value),
}))

// ---- 戻す・進む ----
const undoStack = ref<MistakeLayout[]>([])
const redoStack = ref<MistakeLayout[]>([])
const clone = (l: MistakeLayout): MistakeLayout => JSON.parse(JSON.stringify(l))
/** 変更の前に呼ぶ（新しい変更をすると「進む」の履歴は消える） */
function snapshot() {
  undoStack.value.push(clone(props.layout))
  if (undoStack.value.length > 40) undoStack.value.shift()
  redoStack.value = []
}
function undo() {
  const prev = undoStack.value.pop()
  if (!prev) return
  redoStack.value.push(clone(props.layout))
  textSnapshotFor = null
  emit('update:layout', prev)
}
function redo() {
  const next = redoStack.value.pop()
  if (!next) return
  undoStack.value.push(clone(props.layout))
  if (undoStack.value.length > 40) undoStack.value.shift()
  textSnapshotFor = null
  emit('update:layout', next)
}
function commit(next: MistakeLayout) {
  snapshot()
  emit('update:layout', next)
}

// ---- ドラッグ（移動・大きさ・ペン・消しゴム・ステージの移動）とピンチ ----
interface Drag {
  kind: 'move' | 'resize' | 'stroke' | 'erase' | 'pan'
  id: string
  pointerId: number
  x0: number
  y0: number
  ox: number
  oy: number
  ow: number
  oh: number
  aspect: number
  moved: boolean
  lastX: number
  lastY: number
  startX: number
  startY: number
  /** 文字モードで空いている所を押した位置（動かさずに離したら文字の枠を作る） */
  textAt?: { x: number; y: number }
  /** ペンの線をホールドで図形に整えた後（直線は終点だけペンに追わせる。閉じた図形はそのまま） */
  snap?: InkShape
}
let drag: Drag | null = null
const preview = ref<{ id: string; x: number; y: number; w: number; h: number } | null>(null)
const live = ref<MistakeStroke | null>(null)
/** 消している最中の線（消した結果を順に反映。離したときに確定する） */
const eraseInk = ref<MistakeStroke[] | null>(null)
const shownInk = computed(() => eraseInk.value ?? props.layout.ink)
/** 消しゴムの範囲表示用のポインタ位置（ステージ内の座標） */
const hover = ref<{ x: number; y: number } | null>(null)
const panning = ref(false)

/** タッチ中の指（ピンチ用） */
const touches = new Map<number, { x: number; y: number }>()
/** 2 本指のピンチ: view = キャンバスの拡縮・移動、item = 選択中の枠だけの拡縮（＋移動） */
type Pinch =
  | { kind: 'view'; d0: number; z0: number; px: number; py: number }
  | { kind: 'item'; id: string; d0: number; ox: number; oy: number; ow: number; oh: number; mx: number; my: number; aspect: number; text: boolean }
let pinch: Pinch | null = null
/** 1 本目の指を置いた時点で選ばれていた枠（その枠の上で 2 本目を置くと、枠のピンチになる） */
let pinchTarget: string | null = null
/** パームリジェクション: Pencil が触れている間と離して少しの間は、指（手のひら）のタッチを無視する */
let penDown = false
let penUpAt = 0
const palmRejected = (e: PointerEvent) => e.pointerType === 'touch' && (penDown || performance.now() - penUpAt < 800)

function stageXY(e: PointerEvent): { x: number; y: number } {
  const r = stage.value!.getBoundingClientRect()
  return { x: e.clientX - r.left, y: e.clientY - r.top }
}
function toPage(e: PointerEvent): { x: number; y: number } {
  const s = stageXY(e)
  return { x: (s.x - tx.value) / z.value, y: (s.y - ty.value) / z.value }
}
function baseDrag(e: PointerEvent, p: { x: number; y: number }) {
  return { pointerId: e.pointerId, x0: p.x, y0: p.y, ox: 0, oy: 0, ow: 0, oh: 0, aspect: 1, moved: false, lastX: e.clientX, lastY: e.clientY, startX: e.clientX, startY: e.clientY }
}
function startPan(e: PointerEvent, textAt?: { x: number; y: number }) {
  stage.value!.setPointerCapture(e.pointerId)
  drag = { kind: 'pan', id: '', ...baseDrag(e, { x: 0, y: 0 }), textAt }
  panning.value = !locked.value
}
/** 画像・文字の枠の移動（handle = 右下のつまみなら大きさ変更）を始める */
function startMove(e: PointerEvent, p: { x: number; y: number }, it: MistakeLayoutItem, handle = false) {
  selectedId.value = it.id
  stage.value!.setPointerCapture(e.pointerId)
  drag = { kind: handle ? 'resize' : 'move', id: it.id, ...baseDrag(e, p), ox: it.x, oy: it.y, ow: it.w, oh: it.h, aspect: it.h > 0 ? it.w / it.h : 1 }
  preview.value = { id: it.id, x: it.x, y: it.y, w: it.w, h: it.h }
}
/** ページ座標 p にある一番上の画像・文字の枠（ペン・消しゴムのときは枠がポインタを受けないので座標で探す） */
function itemAt(p: { x: number; y: number }): MistakeLayoutItem | undefined {
  const items = props.layout.items
  for (let i = items.length - 1; i >= 0; i--) {
    const it = items[i]!
    if (inItem(p, it)) return it
  }
  return undefined
}
function inItem(p: { x: number; y: number }, it: MistakeLayoutItem): boolean {
  return p.x >= it.x && p.x <= it.x + it.w && p.y >= it.y && p.y <= it.y + it.h
}
/** ポインタが枠の右下のつまみ（画面上で半径 24px）の上にあるか */
function nearHandle(e: PointerEvent, it: MistakeLayoutItem): boolean {
  const s = stageXY(e)
  return Math.hypot(s.x - (tx.value + (it.x + it.w) * z.value), s.y - (ty.value + (it.y + it.h) * z.value)) <= 24
}
/** 動かしている最中の枠（preview）を確定する */
function commitPreview() {
  const pv = preview.value
  preview.value = null
  if (!pv) return
  const it = props.layout.items.find((x) => x.id === pv.id)
  if (!it || (it.x === pv.x && it.y === pv.y && it.w === pv.w && it.h === pv.h)) return
  commit({
    items: props.layout.items.map((x) => (x.id === pv.id ? { ...x, x: round(pv.x), y: round(pv.y), w: round(pv.w), h: round(pv.h) } : x)),
    ink: props.layout.ink,
  })
}
function cancelDrag() {
  clearHold()
  drag = null
  live.value = null
  eraseInk.value = null
  eraseLast = null
  preview.value = null
  panning.value = false
}

function onDown(e: PointerEvent) {
  if (e.pointerType === 'pen') penDown = true
  else if (palmRejected(e)) return
  if (e.pointerType === 'touch') {
    touches.set(e.pointerId, { x: e.clientX, y: e.clientY })
    if (touches.size === 1) pinchTarget = selectedId.value
    if (touches.size === 2) {
      // 2 本目の指: 書きかけ・動かしかけは捨ててピンチにする
      cancelDrag()
      clearLongPress()
      stage.value!.setPointerCapture(e.pointerId)
      const [a, b] = Array.from(touches.values())
      const r = stage.value!.getBoundingClientRect()
      const cx = (a!.x + b!.x) / 2 - r.left
      const cy = (a!.y + b!.y) / 2 - r.top
      const d0 = Math.max(1, Math.hypot(a!.x - b!.x, a!.y - b!.y))
      const mx = (cx - tx.value) / z.value
      const my = (cy - ty.value) / z.value
      // 選択中の枠の上で 2 本指を置いたら、その枠だけを拡縮（＋移動）する
      const it = pinchTarget ? props.layout.items.find((x) => x.id === pinchTarget) : undefined
      if (it && inItem({ x: mx, y: my }, it)) {
        selectedId.value = it.id
        pinch = { kind: 'item', id: it.id, d0, ox: it.x, oy: it.y, ow: it.w, oh: it.h, mx, my, aspect: it.h > 0 ? it.w / it.h : 1, text: it.type === 'text' }
        preview.value = { id: it.id, x: it.x, y: it.y, w: it.w, h: it.h }
        return
      }
      if (locked.value) return // ロック中はキャンバスの拡縮・移動はしない
      pinch = { kind: 'view', d0, z0: z.value, px: mx, py: my }
      return
    }
  }
  if (pinch) return
  if (e.button === 1) {
    // ホイールボタンのドラッグで移動
    e.preventDefault()
    startPan(e)
    return
  }
  if (e.pointerType === 'mouse' && e.button !== 0) return
  const target = e.target as HTMLElement
  if (tool.value === 'text' && target.closest('textarea')) return // 入力中
  const finger = e.pointerType === 'touch'
  const p = toPage(e)

  if (tool.value === 'pen' || tool.value === 'eraser') {
    if (finger && !fingerDraw.value) {
      // 指は動かす役: 選択中の枠の右下のつまみなら大きさ変更、画像・文字の枠の上ならその枠だけを、空いている所ならページ全体を動かす
      const sel = selected.value
      if (sel && nearHandle(e, sel)) {
        startMove(e, p, sel, true)
        return
      }
      const it = itemAt(p)
      if (it) {
        startMove(e, p, it)
        armLongPress(e, it)
      } else startPan(e)
      return
    }
    stage.value!.setPointerCapture(e.pointerId)
    if (tool.value === 'pen') {
      live.value = { color: color.value, width: round(width.value * kindOf({ kind: penKind.value }).scale), kind: penKind.value, points: [round(p.x), round(p.y)] }
      drag = { kind: 'stroke', id: '', ...baseDrag(e, p) }
      armHold(e)
    } else {
      eraseInk.value = props.layout.ink
      eraseChanged = false
      eraseLast = null
      drag = { kind: 'erase', id: '', ...baseDrag(e, p) }
      eraseAt(p)
    }
    return
  }

  // 選択・文字: 枠の操作（文字モードでは枠の縁 [data-move] をつまむと移動）
  const handle = target.closest<HTMLElement>('[data-handle]')
  const itemEl = target.closest<HTMLElement>('[data-item]')
  const id = (handle ?? itemEl)?.dataset.item
  const it = id ? props.layout.items.find((x) => x.id === id) : undefined
  if (it && id) {
    startMove(e, p, it, !!handle)
    if (!handle) armLongPress(e, it)
    return
  }
  selectedId.value = null
  // 空いている所: 文字モードならクリック（タップ）で文字の枠を作る。動かした場合はページの移動
  if (tool.value === 'text') {
    startPan(e, p)
    return
  }
  if (finger) startPan(e) // 指で空いている所を動かすとページが動く
}

function onMove(e: PointerEvent) {
  if (e.pointerType === 'touch' && touches.has(e.pointerId)) touches.set(e.pointerId, { x: e.clientX, y: e.clientY })
  if (lp && lp.pointerId === e.pointerId && Math.hypot(e.clientX - lp.x, e.clientY - lp.y) > 8) clearLongPress()
  // 消しゴムの範囲はポインタ（ホバー中・消している最中とも）に追従して表示する。指で動かすだけのときは出さない
  if (tool.value === 'eraser' && !pinch && (e.pointerType !== 'touch' || fingerDraw.value)) hover.value = stageXY(e)
  if (pinch) {
    if (touches.size < 2) return
    const [a, b] = Array.from(touches.values())
    const r = stage.value!.getBoundingClientRect()
    const cx = (a!.x + b!.x) / 2 - r.left
    const cy = (a!.y + b!.y) / 2 - r.top
    const d = Math.max(1, Math.hypot(a!.x - b!.x, a!.y - b!.y))
    if (pinch.kind === 'item') {
      // 枠の拡縮: 最初に指の間にあった点が、今の指の間に来るように位置も動かす
      const s = d / pinch.d0
      const w = pinch.text ? Math.max(140, pinch.ow * s) : Math.max(60, Math.min(NOTE_W * 1.5, pinch.ow * s))
      const h = pinch.text ? Math.max(60, pinch.oh * s) : w / pinch.aspect
      const k = w / pinch.ow
      const mx = (cx - tx.value) / z.value
      const my = (cy - ty.value) / z.value
      preview.value = { id: pinch.id, x: mx - (pinch.mx - pinch.ox) * k, y: my - (pinch.my - pinch.oy) * k, w, h }
      return
    }
    const nz = clamp((pinch.z0 * d) / pinch.d0, Z_MIN, Z_MAX)
    z.value = nz
    tx.value = cx - pinch.px * nz
    ty.value = cy - pinch.py * nz
    return
  }
  if (!drag || drag.pointerId !== e.pointerId) return
  if (drag.kind === 'pan') {
    if (!drag.moved && Math.hypot(e.clientX - drag.startX, e.clientY - drag.startY) < 6) return
    drag.moved = true
    if (locked.value) return // ロック中はページを動かさない（動かした判定だけ残し、離しても文字の枠は作らない）
    tx.value += e.clientX - drag.lastX
    ty.value += e.clientY - drag.lastY
    drag.lastX = e.clientX
    drag.lastY = e.clientY
    return
  }
  const p = toPage(e)
  const dx = p.x - drag.x0
  const dy = p.y - drag.y0
  if (!drag.moved && Math.abs(dx) * z.value < 2 && Math.abs(dy) * z.value < 2) return
  drag.moved = true
  if (drag.kind === 'stroke' && live.value) {
    if (drag.snap) {
      if (drag.snap === 'line') live.value.points = straightLine({ x: live.value.points[0]!, y: live.value.points[1]! }, p)
      return
    }
    const pts = live.value.points
    const lx = pts[pts.length - 2]!
    const ly = pts[pts.length - 1]!
    if (Math.hypot(p.x - lx, p.y - ly) >= 1.5) pts.push(round(p.x), round(p.y))
    // 画面上で 5px 以上動いたら「止まっている」時間を測り直す（Pencil のわずかな揺れでは測り直さない）
    if (Math.hypot(e.clientX - holdAt.x, e.clientY - holdAt.y) > 5) armHold(e)
  } else if (drag.kind === 'erase') {
    eraseAt(p)
  } else if (drag.kind === 'move') {
    // 置ける範囲に壁は設けない（印刷・閲覧のときに全体がページに収まるよう自動で調整する）
    preview.value = { id: drag.id, x: drag.ox + dx, y: drag.oy + dy, w: drag.ow, h: drag.oh }
  } else if (drag.kind === 'resize') {
    const it = props.layout.items.find((x) => x.id === drag!.id)
    if (!it) return
    if (it.type === 'image') {
      const w = Math.max(60, Math.min(NOTE_W * 1.5, drag.ow + dx))
      preview.value = { id: drag.id, x: drag.ox, y: drag.oy, w, h: w / drag.aspect }
    } else {
      preview.value = { id: drag.id, x: drag.ox, y: drag.oy, w: Math.max(140, drag.ow + dx), h: Math.max(60, drag.oh + dy) }
    }
  }
}

function onUp(e: PointerEvent) {
  if (lp?.pointerId === e.pointerId) clearLongPress()
  if (e.pointerType === 'pen') {
    penDown = false
    penUpAt = performance.now()
  }
  if (e.pointerType === 'touch') {
    touches.delete(e.pointerId)
    if (pinch && touches.size < 2) {
      if (pinch.kind === 'item') commitPreview()
      pinch = null
    }
    if (!touches.size) pinchTarget = null
  }
  if (e.pointerType !== 'mouse') hover.value = null // ペン・指はホバーがないので離したら消す
  if (!drag || drag.pointerId !== e.pointerId) return
  const d = drag
  drag = null
  panning.value = false
  if (d.kind === 'pan') {
    if (!d.moved && d.textAt && e.type === 'pointerup') createTextAt(d.textAt.x, d.textAt.y)
    return
  }
  if (d.kind === 'stroke') {
    clearHold()
    const st = live.value
    live.value = null
    if (!st) return
    if (st.points.length === 2) st.points.push(st.points[0]!, st.points[1]!) // 点
    commit({ items: props.layout.items, ink: [...props.layout.ink, st] })
    return
  }
  if (d.kind === 'erase') {
    const ink = eraseInk.value
    eraseInk.value = null
    eraseLast = null
    if (ink && eraseChanged) commit({ items: props.layout.items, ink })
    return
  }
  if (!d.moved) {
    preview.value = null
    return
  }
  commitPreview()
}

/** 消しゴムの半径（画面 px）。ページ上の半径は倍率で割る（拡大するほど細かく消せる） */
const ERASE_PX = 16
let eraseLast: { x: number; y: number } | null = null
let eraseChanged = false
function eraseAt(p: { x: number; y: number }) {
  const ink = eraseInk.value
  if (!ink) return
  const r = ERASE_PX / z.value
  // 速く動かしても途切れないよう、前回の位置から r 間隔で円を置いていく
  const from = eraseLast ?? p
  const steps = Math.max(1, Math.ceil(Math.hypot(p.x - from.x, p.y - from.y) / r))
  let cur = ink
  let changed = false
  for (let s = 1; s <= steps; s++) {
    const cx = from.x + ((p.x - from.x) * s) / steps
    const cy = from.y + ((p.y - from.y) * s) / steps
    const next: MistakeStroke[] = []
    for (const st of cur) {
      const tol = r + st.width / 2 // 線の太さの分だけ広く（円に触れた所が消える）
      if (eraseMode.value === 'stroke') {
        if (strokeHits(st.points, cx, cy, tol)) changed = true
        else next.push(st)
      } else {
        const pieces = clipStroke(st.points, cx, cy, tol)
        if (!pieces) next.push(st)
        else {
          changed = true
          for (const points of pieces) next.push({ ...st, points })
        }
      }
    }
    cur = next
  }
  eraseLast = p
  if (changed) {
    eraseInk.value = cur
    eraseChanged = true
  }
}

const round = (n: number) => Math.round(n * 10) / 10
const clamp = (v: number, lo: number, hi: number) => Math.max(lo, Math.min(hi, v))

// ---- 図形補正: ペンを止めたまま HOLD_MS 経つと、書きかけの線を直線・円／楕円・長方形に整える ----
const HOLD_MS = 600
let holdTimer: number | undefined
let holdAt = { x: 0, y: 0 }
function armHold(e: PointerEvent) {
  holdAt = { x: e.clientX, y: e.clientY }
  window.clearTimeout(holdTimer)
  holdTimer = shapeSnap.value ? window.setTimeout(snapLiveStroke, HOLD_MS) : undefined
}
function clearHold() {
  window.clearTimeout(holdTimer)
  holdTimer = undefined
}
function snapLiveStroke() {
  holdTimer = undefined
  const st = live.value
  if (!drag || drag.kind !== 'stroke' || drag.snap || !st) return
  const shape = recognizeShape(st.points)
  if (!shape) return
  st.points = shape.points
  drag.snap = shape.kind
  haptic()
}

// ---- 文字 ----
const TEXT_W = 560
const TEXT_H = 220
let textSnapshotFor: string | null = null
function onTextFocus(it: MistakeLayoutItem) {
  selectedId.value = it.id
  if (textSnapshotFor !== it.id) {
    snapshot()
    textSnapshotFor = it.id
  }
}
/** 何も入力されないまま枠から離れたら、その枠は残さず消す（動かしている最中は消さない） */
function onTextBlur(it: MistakeLayoutItem) {
  window.setTimeout(() => discardIfEmpty(it.id), 150)
}
function discardIfEmpty(id: string) {
  if (drag?.id === id) return
  const cur = props.layout.items.find((x) => x.id === id)
  if (!cur || cur.type !== 'text' || (cur.text ?? '').trim()) return
  const ta = stage.value?.querySelector<HTMLTextAreaElement>(`[data-item="${id}"] textarea`)
  if (ta && document.activeElement === ta) return
  // 見た目のスライダーを触っている間は消さない（文字の道具を離れる・次にフォーカスが外れるときに片づける）
  if (selectedId.value === id && toolsEl.value?.contains(document.activeElement)) return
  emit('update:layout', { items: props.layout.items.filter((x) => x.id !== id), ink: props.layout.ink })
  if (selectedId.value === id) selectedId.value = null
}
// 文字モードを離れるときも、空の枠は片づける
watch(tool, (t, prev) => {
  if (prev === 'text' && t !== 'text') {
    for (const it of props.layout.items) if (it.type === 'text') discardIfEmpty(it.id)
  }
})
function onTextInput(it: MistakeLayoutItem, e: Event) {
  const text = (e.target as HTMLTextAreaElement).value
  emit('update:layout', { items: props.layout.items.map((x) => (x.id === it.id ? { ...x, text } : x)), ink: props.layout.ink })
  autoGrow(it.id)
}

// ---- 文字の見た目（大きさ・太字・色・背景） ----
/** 次に作る文字の枠の見た目（最後に使ったもの。端末に記憶） */
const textStyle = ref<TextStyle>(loadTextStyle())
const selectedText = computed(() => (selected.value?.type === 'text' ? selected.value : null))
/** 文字の見た目の道具を出すか（文字の枠を選んでいる、または文字の道具） */
const showTextTools = computed(() => !!selectedText.value || tool.value === 'text')
/** 道具ごとの設定（ペン・消しゴム・文字の見た目）があるか。スマホではこれを 2 行目に出す */
const hasSub = computed(() => tool.value === 'pen' || tool.value === 'eraser' || showTextTools.value)
/** 道具に表示する見た目（選んでいる枠があればその枠、無ければ次に作る枠の既定） */
const curStyle = computed<TextStyle>(() => {
  const it = selectedText.value
  if (!it) return textStyle.value
  return { fontSize: it.fontSize ?? DEFAULT_FONT, color: it.color || TEXT_INK, bold: !!it.bold, bg: it.bg ?? '' }
})
function styledItem(x: MistakeLayoutItem, patch: Partial<TextStyle>): MistakeLayoutItem {
  const next = { ...x }
  if (patch.fontSize !== undefined) next.fontSize = patch.fontSize
  if (patch.color !== undefined) {
    if (patch.color && patch.color !== TEXT_INK) next.color = patch.color
    else delete next.color
  }
  if (patch.bold !== undefined) {
    if (patch.bold) next.bold = true
    else delete next.bold
  }
  if (patch.bg !== undefined) {
    if (patch.bg) next.bg = patch.bg
    else delete next.bg
  }
  return next
}
/** 見た目を変える: 選んでいる枠に反映し、次に作る枠の既定としても記憶する。
 *  live = スライダーを動かしている最中（戻すの履歴は動かし始めの 1 回だけ積む） */
let styleLiveFor: string | null = null
function setTextStyle(patch: Partial<TextStyle>, live = false) {
  textStyle.value = { ...curStyle.value, ...patch }
  saveTextStyle(textStyle.value)
  const it = selectedText.value
  if (!it) return
  const next = { items: props.layout.items.map((x) => (x.id === it.id ? styledItem(x, patch) : x)), ink: props.layout.ink }
  textSnapshotFor = null // 続けて入力したら、入力の分は別の履歴にする
  if (live) {
    if (styleLiveFor !== it.id) {
      snapshot()
      styleLiveFor = it.id
    }
    emit('update:layout', next)
  } else {
    styleLiveFor = null
    commit(next)
  }
  autoGrow(it.id)
}
function bumpFont(d: number) {
  setTextStyle({ fontSize: clamp(curStyle.value.fontSize + d, FONT_MIN, FONT_MAX) })
}
function onFontInput(e: Event) {
  setTextStyle({ fontSize: clamp(Number((e.target as HTMLInputElement).value), FONT_MIN, FONT_MAX) }, true)
}
/** 文字が枠に入りきらないときは枠の高さを伸ばす（縮めはしない） */
function autoGrow(id: string) {
  nextTick(() => {
    const ta = stage.value?.querySelector<HTMLTextAreaElement>(`[data-item="${id}"] textarea`)
    const it = props.layout.items.find((x) => x.id === id)
    if (!ta || !it) return
    const need = ta.scrollHeight + (ta.offsetHeight - ta.clientHeight)
    if (need <= it.h + 1) return
    emit('update:layout', { items: props.layout.items.map((x) => (x.id === id ? { ...x, h: round(need) } : x)), ink: props.layout.ink })
  })
}
/** 選択の道具で文字の枠をダブルクリックしたら入力に戻る（枠の操作中はステージがポインタを捕まえているので、座標で探す） */
function onDblClick(e: MouseEvent) {
  if (tool.value !== 'select') return
  const it = itemAt(toPage(e as unknown as PointerEvent))
  if (it?.type === 'text') editText(it)
}
/** 見た目の道具を押しても入力中の文字の枠からフォーカスを外さない（空の枠が消えない・続けて入力できる）。スライダーは除く */
function keepTextFocus(e: MouseEvent) {
  if (!(e.target as HTMLElement).closest('input')) e.preventDefault()
}
/** 文字の枠を入力できる状態にする（選択の道具でダブルクリック・長押しメニューの「文字を編集」） */
function editText(it: MistakeLayoutItem) {
  if (it.type !== 'text') return
  selectedId.value = it.id
  tool.value = 'text'
  nextTick(() => {
    const ta = stage.value?.querySelector<HTMLTextAreaElement>(`[data-item="${it.id}"] textarea`)
    if (!ta) return
    ta.focus()
    ta.setSelectionRange(ta.value.length, ta.value.length)
  })
}
function textBoxStyle(it: MistakeLayoutItem) {
  const st: Record<string, string> = {
    fontSize: (it.fontSize ?? DEFAULT_FONT) + 'px',
    lineHeight: String(LINE_HEIGHT),
    color: it.color || TEXT_INK,
    fontWeight: it.bold ? '700' : '400',
  }
  if (it.bg) st.background = it.bg
  return st
}

/** (x, y)（ページ座標）を左上にして文字の枠を作り、入力できる状態にする（見た目は最後に使ったもの） */
function createTextAt(x: number, y: number) {
  const it: MistakeLayoutItem = { id: newItemId('t'), type: 'text', text: '', ...textStyleProps(textStyle.value), x: round(x), y: round(y), w: TEXT_W, h: TEXT_H }
  commit({ items: [...props.layout.items, it], ink: props.layout.ink })
  selectedId.value = it.id
  tool.value = 'text'
  nextTick(() => stage.value?.querySelector<HTMLTextAreaElement>(`[data-item="${it.id}"] textarea`)?.focus())
}
/** 「＋ 文字の枠」: 今見えている範囲の真ん中に作る */
function addTextBox() {
  const cx = (stageW.value / 2 - tx.value) / z.value - TEXT_W / 2
  const cy = (stageH.value / 2 - ty.value) / z.value - TEXT_H / 2
  createTextAt(cx, cy)
}
// ---- 道具の横スクロール（iPad ではタッチの既定動作を止めているので、指・Pencil のドラッグで自前でスクロールする） ----
const toolsEl = ref<HTMLElement | null>(null)
let tscroll: { id: number; x: number; left: number; el: HTMLElement } | null = null
function onToolsDown(e: PointerEvent) {
  if (e.pointerType === 'mouse' || !toolsEl.value) return
  // スライダー・チェックボックスの操作は横スクロールにしない
  if ((e.target as HTMLElement).closest('input, label')) return
  // スマホは行ごとに横スクロール（.trow）、それ以外は道具全体
  const row = (e.target as HTMLElement).closest<HTMLElement>('.trow')
  const el = row && row.scrollWidth > row.clientWidth ? row : toolsEl.value
  tscroll = { id: e.pointerId, x: e.clientX, left: el.scrollLeft, el }
  el.setPointerCapture(e.pointerId)
}
function onToolsMove(e: PointerEvent) {
  if (!tscroll || tscroll.id !== e.pointerId) return
  tscroll.el.scrollLeft = tscroll.left - (e.clientX - tscroll.x)
}
function onToolsUp(e: PointerEvent) {
  if (tscroll?.id === e.pointerId) tscroll = null
}

// ---- 画像のトリミング（元の画像は残し、見せる範囲を枠に持たせる。枠の縦横比は範囲に合わせる） ----
const cropping = ref<MistakeLayoutItem | null>(null)
function applyCrop(crop: ImageCrop | null, nat: { w: number; h: number }) {
  const it = cropping.value
  cropping.value = null
  if (!it) return
  const cw = (crop?.w ?? 1) * nat.w
  const ch = (crop?.h ?? 1) * nat.h
  const h = cw > 0 ? round((it.w * ch) / cw) : it.h
  commit({
    items: props.layout.items.map((x) => {
      if (x.id !== it.id) return x
      const { crop: _old, ...rest } = x
      return crop ? { ...rest, crop, h } : { ...rest, h }
    }),
    ink: props.layout.ink,
  })
}
/** トリミングした画像: 枠の中に元の画像全体を拡大して置き、見せる範囲だけが枠に収まるようにずらす */
function imgStyle(it: MistakeLayoutItem) {
  const c = it.crop
  if (!c) return undefined
  return { left: `${(-c.x / c.w) * 100}%`, top: `${(-c.y / c.h) * 100}%`, width: `${100 / c.w}%`, height: `${100 / c.h}%` }
}

// ---- 長押し（指）／右クリックのメニュー: 枠に対する操作（スマホでは道具列の削除ボタンが遠いため。ユーザー指示 2026-12-01） ----
const LP_MS = 550
const ctxMenu = ref<{ id: string; x: number; y: number } | null>(null)
let lp: { pointerId: number; x: number; y: number; timer: number } | null = null
/** 指で枠を押さえたまま LP_MS 動かさなければ、その枠のメニューを開く（Pencil・マウスは対象外） */
function armLongPress(e: PointerEvent, it: MistakeLayoutItem) {
  clearLongPress()
  if (e.pointerType !== 'touch') return
  const pointerId = e.pointerId
  const x = e.clientX
  const y = e.clientY
  lp = {
    pointerId,
    x,
    y,
    timer: window.setTimeout(() => {
      lp = null
      // 動かしている最中の判定を取り消してメニューを出す
      if (drag?.pointerId === pointerId) {
        drag = null
        preview.value = null
        panning.value = false
        try {
          stage.value?.releasePointerCapture(pointerId)
        } catch {
          /* 既に離されている */
        }
      }
      haptic()
      openCtxMenu(it, x, y)
    }, LP_MS),
  }
}
function clearLongPress() {
  if (lp) window.clearTimeout(lp.timer)
  lp = null
}
function openCtxMenu(it: MistakeLayoutItem, x: number, y: number) {
  selectedId.value = it.id
  const w = 190
  const h = 44 * 6
  ctxMenu.value = { id: it.id, x: Math.max(8, Math.min(x, window.innerWidth - w - 8)), y: Math.max(8, Math.min(y, window.innerHeight - h - 8)) }
  window.setTimeout(() => {
    document.addEventListener('pointerdown', onCtxDocDown, true)
    window.addEventListener('keydown', onCtxKey)
  })
}
function closeCtxMenu() {
  ctxMenu.value = null
  document.removeEventListener('pointerdown', onCtxDocDown, true)
  window.removeEventListener('keydown', onCtxKey)
}
function onCtxDocDown(e: Event) {
  if (!(e.target as HTMLElement).closest('.cm-pop')) closeCtxMenu()
}
function onCtxKey(e: KeyboardEvent) {
  if (e.key === 'Escape') closeCtxMenu()
}
/** PC の右クリック: 枠の上ならその枠のメニュー */
function onContextMenu(e: MouseEvent) {
  const el = (e.target as HTMLElement).closest<HTMLElement>('[data-item]')
  const id = el?.dataset.item
  let it = id ? props.layout.items.find((x) => x.id === id) : undefined
  if (!it) it = itemAt(toPage(e as unknown as PointerEvent))
  if (it) openCtxMenu(it, e.clientX, e.clientY)
}
const ctxItem = computed(() => (ctxMenu.value ? props.layout.items.find((x) => x.id === ctxMenu.value!.id) ?? null : null))
type CtxKey = 'edit' | 'crop' | 'problem' | 'answer' | 'replace' | 'front' | 'back' | 'delete'
const ctxActions = computed<{ key: CtxKey; label: string; danger?: boolean }[]>(() => {
  const it = ctxItem.value
  if (!it) return []
  const list: { key: CtxKey; label: string; danger?: boolean }[] = []
  if (it.type === 'text') list.push({ key: 'edit', label: '文字を編集' })
  if (it.type === 'image' && it.imageId) {
    list.push({ key: 'crop', label: 'トリミング' })
    if (it.role === 'problem') list.push({ key: 'replace', label: '問題の写真を差し替え' })
    else {
      list.push({ key: 'problem', label: '問題の写真にする' })
      if (!it.role) list.push({ key: 'answer', label: '解答の画像にする' })
    }
  }
  list.push({ key: 'front', label: '前面へ' }, { key: 'back', label: '背面へ' })
  if (!(it.type === 'image' && it.role === 'problem')) list.push({ key: 'delete', label: it.type === 'text' ? '文字の枠を削除' : '画像を削除', danger: true })
  return list
})
function ctxAction(key: CtxKey) {
  const it = ctxItem.value
  closeCtxMenu()
  if (!it) return
  selectedId.value = it.id
  if (key === 'edit') editText(it)
  else if (key === 'crop') cropping.value = it
  else if (key === 'problem' && it.imageId) emit('makeProblem', it.imageId)
  else if (key === 'answer' && it.imageId) emit('makeAnswer', it.imageId)
  else if (key === 'replace') emit('requestProblem')
  else if (key === 'front' || key === 'back') {
    const rest = props.layout.items.filter((x) => x.id !== it.id)
    commit({ items: key === 'front' ? [...rest, it] : [it, ...rest], ink: props.layout.ink })
  } else if (key === 'delete') deleteSelected()
}

function deleteSelected() {
  const it = selected.value
  if (!it || !canDelete.value) return
  if (it.type === 'image' && it.imageId) emit('removeImage', it.imageId)
  commit({ items: props.layout.items.filter((x) => x.id !== it.id), ink: props.layout.ink })
  selectedId.value = null
}
function clearInk() {
  if (!props.layout.ink.length) return
  commit({ items: props.layout.items, ink: [] })
  ui.notify('手書きを消しました（取り消しで戻せます）')
}

// ---- 表示 ----
function box(it: MistakeLayoutItem) {
  const b = preview.value?.id === it.id ? preview.value : it
  return { left: b.x + 'px', top: b.y + 'px', width: b.w + 'px', height: b.h + 'px' }
}
const cursor = computed(() => (panning.value ? 'grabbing' : { select: 'default', pen: 'crosshair', eraser: 'cell', text: 'text' }[tool.value]))
const zoomLabel = computed(() => `${Math.round(z.value * 100)}%`)

// ---- キーボード ----
function onKey(e: KeyboardEvent) {
  const tag = (e.target as HTMLElement)?.tagName
  const typing = tag === 'TEXTAREA' || tag === 'INPUT' || tag === 'SELECT'
  if (typing) return
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {
    e.preventDefault()
    if (e.shiftKey) redo()
    else undo()
  } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'y') {
    e.preventDefault()
    redo()
  } else if ((e.key === 'Delete' || e.key === 'Backspace') && selected.value) {
    e.preventDefault()
    deleteSelected()
  } else if (e.key === 'Escape') {
    selectedId.value = null
  } else if (e.key === '+' || e.key === '=') {
    zoomStep(1)
  } else if (e.key === '-') {
    zoomStep(-1)
  } else if (e.key === '0' && (e.ctrlKey || e.metaKey)) {
    e.preventDefault()
    fitAll()
  }
}

onMounted(() => {
  measure()
  if (stage.value && typeof ResizeObserver !== 'undefined') {
    ro = new ResizeObserver(measure)
    ro.observe(stage.value)
  }
  window.addEventListener('resize', measure)
  window.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  ro?.disconnect()
  window.removeEventListener('resize', measure)
  window.removeEventListener('keydown', onKey)
  clearLongPress()
  closeCtxMenu()
})
</script>

<template>
  <div class="mc">
    <!-- 道具（親のヘッダー中央へ Teleport。横に並べ、はみ出す分は横スクロール） -->
    <Teleport v-if="toolbarTo" :to="toolbarTo">
      <div ref="toolsEl" class="tools" @pointerdown="onToolsDown" @pointermove="onToolsMove" @pointerup="onToolsUp" @pointercancel="onToolsUp">
        <!-- PC・iPad は 1 列（.trow は display: contents で並び順は order）。スマホは「道具」と「道具ごとの設定」を別の行にする（文字などが隠れないように） -->
        <div class="trow tmain">
        <div class="tg g-undo">
          <button class="tb" :disabled="!undoStack.length" title="戻す（Ctrl+Z）" @click="undo">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14l-4-4 4-4" /><path d="M5 10h9a5 5 0 0 1 0 10h-3" /></svg><span>戻す</span>
          </button>
          <button class="tb" :disabled="!redoStack.length" title="進む（Ctrl+Shift+Z）" @click="redo">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 14l4-4-4-4" /><path d="M19 10h-9a5 5 0 0 0 0 10h3" /></svg><span>進む</span>
          </button>
        </div>

        <div class="tg g-tools">
          <button class="tb" :class="{ on: tool === 'select' }" title="選択・移動" @click="tool = 'select'">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M5 3l14 8-6 2-3 6z" /></svg><span>選択</span>
          </button>
          <button class="tb" :class="{ on: tool === 'pen' }" title="ペン" @click="tool = 'pen'">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9" /><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z" /></svg><span>ペン</span>
          </button>
          <button class="tb" :class="{ on: tool === 'eraser' }" title="消しゴム（手書きを消す）" @click="tool = 'eraser'">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M7 20l-4-4 10-10 6 6-8 8z" /><path d="M9 20h12" /></svg><span>消す</span>
          </button>
          <button class="tb" :class="{ on: tool === 'text' }" title="文字の挿入: 空いている所をクリックすると文字の枠ができます" @click="tool = 'text'">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M5 6h14M12 6v13M9 19h6" /></svg><span>文字</span>
          </button>
        </div>

        <div class="tg g-media">
          <button class="tb" :disabled="busy || (!hasProblem && !canAddProblem)" :title="hasProblem ? '問題の写真を差し替える' : '問題の写真を登録する'" @click="emit('requestProblem')">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 8h3l2-3h6l2 3h3v11H4z" /><circle cx="12" cy="13" r="3.2" /></svg><span>{{ hasProblem ? '写真' : '問題' }}</span>
          </button>
          <button class="tb" :disabled="busy || !hasProblem" title="説明用の画像を追加" @click="emit('requestExtra')">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M3 16l5-5 4 4 3-3 6 6" /><circle cx="16" cy="9" r="1.5" /></svg><span>画像</span>
          </button>
          <button class="tb" :disabled="busy || !hasProblem" :title="hasAnswer ? '解答の画像を差し替える（問題解答モードで「解答を表示」に使います）' : '解答の画像を登録する（問題解答モードで「解答を表示」に使います）'" @click="emit('requestAnswer')">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M8 12l3 3 5-6" /></svg><span>解答</span>
          </button>
          <button class="tb" :disabled="busy || (!hasProblem && !canAddProblem)" title="コピーした画像を貼り付ける（最初は対象の問題の写真、以降は説明用の画像）" @click="emit('requestPaste')">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2.5" width="8" height="3.5" rx="1" /><path d="M16 4.5h2.5a1.5 1.5 0 0 1 1.5 1.5v14a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 20V6a1.5 1.5 0 0 1 1.5-1.5H8" /><path d="M9 12h6M9 16h4" /></svg><span>貼り付け</span>
          </button>
          <button class="tb" title="見えている範囲の真ん中に文字の枠を作る" @click="addTextBox">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h10M9 6v12M6 18h6" /><path d="M18 10v8M14 14h8" /></svg><span>文字枠</span>
          </button>
          <button v-if="selected?.type === 'image' && selected.imageId" class="tb" title="画像をトリミング（元の画像は残り、何度でも変えられます）" @click="cropping = selected">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2v14a2 2 0 0 0 2 2h14" /><path d="M18 22V8a2 2 0 0 0-2-2H2" /></svg><span>トリミング</span>
          </button>
          <button v-if="canMakeProblem" class="tb accent" :disabled="busy" title="選択中の画像を対象の問題の写真にする（今の問題の写真は説明用になります）" @click="emit('makeProblem', selected!.imageId!)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.4 6.8 19.1l1-5.8L3.5 9.2l5.9-.9z" /></svg><span>問題に</span>
          </button>
          <button v-if="canMakeAnswer" class="tb accent" :disabled="busy" title="選択中の画像を解答の画像にする（問題解答モードで「解答を表示」に使います。今の解答の画像は説明用になります）" @click="emit('makeAnswer', selected!.imageId!)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M8 12l3 3 5-6" /></svg><span>解答に</span>
          </button>
          <button class="tb danger" :disabled="!canDelete" :title="selected?.type === 'text' ? '文字の枠を削除' : '画像を削除'" @click="deleteSelected">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6" /></svg><span>削除</span>
          </button>
        </div>

        <div class="tg g-zoom" title="ホイールで拡縮（約 5% ずつ）、ホイールボタンのドラッグで移動">
          <button class="tb" aria-label="拡大" @click="zoomStep(1)"><span class="big">＋</span></button>
          <span class="zl dm">{{ zoomLabel }}</span>
          <button class="tb" aria-label="縮小" @click="zoomStep(-1)"><span class="big">−</span></button>
          <button class="tb txt" @click="fitAll"><span>全体</span></button>
          <button class="tb txt" @click="fitWidth"><span>幅</span></button>
        </div>
        </div>
        <div v-if="hasSub" class="trow tsub">
        <!-- 道具ごとの設定 -->
        <div v-if="tool === 'pen'" class="tg sub">
          <button v-for="k in STROKE_KINDS" :key="k.kind" class="tb" :class="{ on: penKind === k.kind }" :title="k.label" @click="penKind = k.kind">
            <svg width="22" height="18" viewBox="0 0 24 20" fill="none" stroke="currentColor" stroke-linejoin="round">
              <path v-if="k.kind === 'pen'" d="M3 14c4-9 8 9 12 0s4-4 6-2" stroke-width="2" stroke-linecap="round" />
              <path v-else-if="k.kind === 'flat'" d="M6 17L18 3" stroke-width="6" stroke-linecap="butt" />
              <path v-else-if="k.kind === 'marker'" d="M4 10h16" stroke-width="9" stroke-linecap="square" opacity="0.45" />
              <path v-else d="M3 15c5-7 10 6 18-5" stroke-width="1.6" stroke-linecap="round" opacity="0.75" />
            </svg>
            <span>{{ k.label }}</span>
          </button>
          <div class="colors">
            <button v-for="c in PEN_COLORS" :key="c" class="sw" :class="{ on: color === c }" :style="{ '--c': c }" :aria-label="c" @click="color = c"></button>
          </div>
          <div class="wslider" title="ペンの太さ（スライダーで細かく調整。設定は記憶されます）">
            <span class="wlab">細</span>
            <input v-model.number="width" type="range" :min="WIDTH_MIN" :max="WIDTH_MAX" step="0.5" aria-label="ペンの太さ" />
            <span class="wlab">太</span>
            <span class="wprev"><span class="dotw" :style="{ width: Math.min(14, Math.max(2, width)) + 'px', height: Math.min(14, Math.max(2, width)) + 'px', background: color }"></span></span>
            <span class="wval dm">{{ width }}</span>
          </div>
          <label v-if="isTouch" class="chk" title="OFF のときは指で動かし、Apple Pencil で書きます"><input v-model="fingerDraw" type="checkbox" /><span>指で書く</span></label>
          <label class="chk" title="線を引いたまま少し止めると、直線・円／楕円・長方形に整えます"><input v-model="shapeSnap" type="checkbox" /><span>図形補正</span></label>
        </div>
        <div v-else-if="tool === 'eraser'" class="tg sub">
          <button class="tb txt" :class="{ on: eraseMode === 'pixel' }" title="ピクセル消し: なぞった所だけ消す" @click="eraseMode = 'pixel'"><span>ピクセル</span></button>
          <button class="tb txt" :class="{ on: eraseMode === 'stroke' }" title="オブジェクト消し: 触れた線をまるごと消す" @click="eraseMode = 'stroke'"><span>線ごと</span></button>
          <button class="tb txt" :disabled="!layout.ink.length" @click="clearInk"><span>全部消す</span></button>
          <label v-if="isTouch" class="chk"><input v-model="fingerDraw" type="checkbox" /><span>指で消す</span></label>
        </div>
        <!-- 文字の見た目（選んでいる枠に反映。未選択なら次に作る枠の既定） -->
        <div v-else-if="showTextTools" class="tg sub ttools" @mousedown="keepTextFocus">
          <span class="tnote dm">{{ selectedText ? '選択中の文字' : '次の文字' }}</span>
          <div class="wslider" title="文字の大きさ">
            <button class="tb mini" aria-label="文字を小さく" :disabled="curStyle.fontSize <= FONT_MIN" @click="bumpFont(-2)"><span class="aa s">A</span></button>
            <input :value="curStyle.fontSize" type="range" :min="FONT_MIN" :max="FONT_MAX" step="1" aria-label="文字の大きさ" @input="onFontInput" @change="styleLiveFor = null" />
            <button class="tb mini" aria-label="文字を大きく" :disabled="curStyle.fontSize >= FONT_MAX" @click="bumpFont(2)"><span class="aa l">A</span></button>
            <span class="wval dm">{{ curStyle.fontSize }}</span>
          </div>
          <button class="tb txt" :class="{ on: curStyle.bold }" title="太字" aria-label="太字" @click="setTextStyle({ bold: !curStyle.bold })"><b class="bb">B</b><span>太字</span></button>
          <div class="colors" role="group" aria-label="文字の色">
            <span class="wlab">色</span>
            <button v-for="c in TEXT_COLORS" :key="c" class="sw" :class="{ on: curStyle.color === c }" :style="{ '--c': c }" :aria-label="'文字の色 ' + c" @click="setTextStyle({ color: c })"></button>
          </div>
          <div class="colors" role="group" aria-label="背景の色">
            <span class="wlab">背景</span>
            <button
              v-for="c in TEXT_BGS"
              :key="c || 'none'"
              class="sw bgsw"
              :class="{ on: curStyle.bg === c, none: !c }"
              :style="{ '--c': c || '#ffffff' }"
              :aria-label="c ? '背景の色 ' + c : '背景なし'"
              :title="c ? '' : '背景なし'"
              @click="setTextStyle({ bg: c })"
            ></button>
          </div>
        </div>

        </div>
      </div>
    </Teleport>

    <!-- ステージ（方眼は固定。中のページだけを拡縮・移動） -->
    <div
      ref="stage"
      class="stage no-gesture"
      :class="{ ['tool-' + tool]: true }"
      :style="{ cursor }"
      @wheel.prevent="onWheel"
      @pointerdown="onDown"
      @pointermove="onMove"
      @pointerup="onUp"
      @pointercancel="onUp"
      @pointerleave="hover = null"
      @contextmenu.prevent="onContextMenu"
      @dblclick="onDblClick"
    >
      <!-- 方眼の下敷き（SVG のパターン。画面に固定） -->
      <svg class="grid" aria-hidden="true">
        <defs>
          <pattern :id="gid + 's'" width="32" height="32" patternUnits="userSpaceOnUse">
            <path d="M32 0H0V32" fill="none" stroke="#dfe3e8" stroke-width="1" />
          </pattern>
          <pattern :id="gid + 'l'" width="160" height="160" patternUnits="userSpaceOnUse">
            <rect width="160" height="160" :fill="`url(#${gid}s)`" />
            <path d="M160 0H0V160" fill="none" stroke="#c3c8d0" stroke-width="1" />
          </pattern>
        </defs>
        <rect width="100%" height="100%" :fill="`url(#${gid}l)`" />
      </svg>

      <div class="mpage" :style="pageStyle">
        <div v-if="!hasProblem" class="placeholder">
          <div>まず対象の問題の写真を登録してください</div>
          <div class="ph-sub">上の「問題」で撮影・選択するか、コピーした画像を「貼り付け」（PC は Ctrl+V・ドラッグ＆ドロップでも）</div>
        </div>

        <div
          v-for="it in layout.items"
          :key="it.id"
          class="item"
          :class="{ sel: selectedId === it.id, text: it.type === 'text', problem: it.role === 'problem', answer: it.role === 'answer' }"
          :data-item="it.id"
          :style="box(it)"
        >
          <div v-if="it.type === 'image'" class="imgbox">
            <img :src="urls[it.imageId ?? 0]" draggable="false" alt="" :style="imgStyle(it)" />
          </div>
          <textarea
            v-else
            :value="it.text ?? ''"
            :readonly="tool !== 'text'"
            :placeholder="tool === 'text' ? '文字を入力' : ''"
            :style="textBoxStyle(it)"
            spellcheck="false"
            @focus="onTextFocus(it)"
            @blur="onTextBlur(it)"
            @input="onTextInput(it, $event)"
          ></textarea>
          <!-- 文字モードでも枠の縁をつまんで動かせるようにする（上下左右の帯） -->
          <template v-if="it.type === 'text' && tool === 'text'">
            <span class="mv t" data-move :data-item="it.id"></span>
            <span class="mv b" data-move :data-item="it.id"></span>
            <span class="mv l" data-move :data-item="it.id"></span>
            <span class="mv r" data-move :data-item="it.id"></span>
          </template>
          <span v-if="it.role === 'problem'" class="tag">問題</span>
          <span v-else-if="it.role === 'answer'" class="tag answer">解答</span>
          <span v-if="selectedId === it.id" class="hdl" data-handle="se" :data-item="it.id"></span>
        </div>

        <svg class="ink" :viewBox="`0 0 ${NOTE_W} ${NOTE_H}`" preserveAspectRatio="none">
          <path v-for="(st, i) in shownInk" :key="i" v-bind="svgPathAttrs(st)" />
          <path v-if="live" v-bind="svgPathAttrs(live)" />
        </svg>
      </div>
      <!-- 消しゴムの範囲（画面上で一定の大きさ） -->
      <div
        v-if="tool === 'eraser' && hover"
        class="ecur"
        :style="{ left: hover.x - ERASE_PX + 'px', top: hover.y - ERASE_PX + 'px', width: ERASE_PX * 2 + 'px', height: ERASE_PX * 2 + 'px' }"
      ></div>
      <ImageCropper v-if="cropping" :src="urls[cropping.imageId ?? 0]" :crop="cropping.crop ?? null" @done="applyCrop" @cancel="cropping = null" />
      <!-- 長押し／右クリックのメニュー（枠に対する操作。body 直下に出す） -->
      <Teleport to="body">
        <Transition name="cm">
          <div v-if="ctxMenu && ctxActions.length" class="cm-pop" role="menu" :style="{ top: ctxMenu.y + 'px', left: ctxMenu.x + 'px' }" @pointerdown.stop @contextmenu.prevent>
            <button v-for="(a, i) in ctxActions" :key="a.key" type="button" class="cm-item" :class="{ danger: a.danger }" :style="{ '--i': i }" role="menuitem" :disabled="busy && (a.key === 'problem' || a.key === 'answer' || a.key === 'replace')" @click="ctxAction(a.key)">{{ a.label }}</button>
          </div>
        </Transition>
      </Teleport>
      <!-- ロック（拡縮・移動を止める）。文字は出さず南京錠だけ -->
      <button
        class="lock"
        :class="{ on: locked }"
        :title="locked ? '拡縮・移動のロックを解除' : '拡縮・移動をロック'"
        :aria-label="locked ? 'ロック解除' : 'ロック'"
        @pointerdown.stop
        @pointerup.stop
        @pointercancel.stop
        @click="locked = !locked"
      >
        <svg v-if="locked" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="11" width="14" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 8 0v4" /></svg>
        <svg v-else width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="11" width="14" height="10" rx="2" /><path d="M8 11V7a4 4 0 0 1 7.6-1.8" /></svg>
      </button>
    </div>
  </div>
</template>

<style>
/* 長押し／右クリックのメニュー（body 直下に出すためグローバル） */
.cm-pop {
  position: fixed;
  z-index: 1300;
  min-width: 170px;
  padding: 6px;
  border-radius: 14px;
  background: #fff;
  border: 1px solid #e3e6ea;
  box-shadow: 0 14px 36px rgba(15, 20, 30, 0.22);
  display: flex;
  flex-direction: column;
  gap: 2px;
  transform-origin: top left;
  -webkit-user-select: none;
  user-select: none;
}
.cm-item {
  display: block;
  width: 100%;
  padding: 11px 14px;
  border: none;
  border-radius: 9px;
  background: transparent;
  font-size: 14px;
  font-weight: 600;
  color: var(--ink);
  text-align: left;
  cursor: pointer;
  white-space: nowrap;
  font-family: inherit;
}
.cm-item:active {
  background: #f1f2f4;
}
.cm-item:disabled {
  opacity: 0.45;
  cursor: default;
}
.cm-item.danger {
  color: #c0444f;
}
.cm-enter-active {
  animation: cmPop 0.26s cubic-bezier(0.34, 1.4, 0.64, 1);
}
.cm-leave-active {
  transition: opacity 0.1s ease;
}
.cm-leave-to {
  opacity: 0;
}
@keyframes cmPop {
  from {
    opacity: 0;
    transform: scale(0.7);
  }
}
</style>

<style scoped>
.mc {
  display: flex;
  flex-direction: row;
  gap: 8px;
  flex: 1;
  min-height: 0;
  min-width: 0;
  /* 長押しで文字が選択されたり iOS のメニューが出たりしないように（入力欄は除く） */
  -webkit-user-select: none;
  user-select: none;
  -webkit-touch-callout: none;
}
/* ---- 道具（親のヘッダー中央。横並び・はみ出す分は横スクロール） ---- */
.tools {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 4px;
  height: 48px;
  padding: 0 2px;
  overflow-x: auto;
  overflow-y: hidden;
  overscroll-behavior-x: contain;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: none;
  touch-action: pan-x;
}
.tools::-webkit-scrollbar,
.trow::-webkit-scrollbar {
  display: none;
}
/* PC・iPad: 1 列に並べる（行の入れ物は無いものとして扱い、並び順は order） */
.trow {
  display: contents;
}
.g-undo {
  order: 1;
}
.g-tools {
  order: 2;
}
.tsub > .tg {
  order: 3;
}
.g-media {
  order: 4;
}
.g-zoom {
  order: 5;
}
/* 横にまだ続くときは右端に影を出す（スクロールし切ると背景色で隠れる） */
.tools,
.trow {
  background:
    linear-gradient(to left, var(--bg, #f5f6f8) 40%, rgba(245, 246, 248, 0)) right center / 36px 100% no-repeat local,
    linear-gradient(to left, rgba(15, 20, 30, 0.16), rgba(15, 20, 30, 0)) right center / 16px 100% no-repeat scroll;
}
/* スマホ: 1 行目は道具（選択・ペン・消す・文字…）、2 行目は道具ごとの設定。どちらも行ごとに横スクロール */
@media (max-width: 640px) {
  .tools {
    flex-direction: column;
    align-items: stretch;
    height: auto;
    gap: 4px;
    overflow: visible;
    background: none;
  }
  .trow {
    display: flex;
    align-items: center;
    gap: 4px;
    height: 46px;
    overflow-x: auto;
    overflow-y: hidden;
    overscroll-behavior-x: contain;
    scrollbar-width: none;
    touch-action: pan-x;
  }
  .tsub > .tg.sub {
    margin-right: 6px;
  }
}
.tg {
  display: flex;
  align-items: center;
  gap: 2px;
  flex-shrink: 0;
  height: 44px;
  padding: 0 5px;
  border-right: 1px solid #e3e6ea;
}
.tg:last-child {
  border-right: none;
}
.tg.sub {
  background: #f6f7f9;
  border-radius: 9px;
  border-right: none;
  padding: 0 6px;
}
.tb {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 1px;
  min-width: 42px;
  height: 42px;
  padding: 0 4px;
  border: none;
  border-radius: 8px;
  background: transparent;
  color: var(--mut);
  font-size: 9.5px;
  font-weight: 600;
  line-height: 1.1;
  white-space: nowrap;
  cursor: pointer;
  flex-shrink: 0;
}
.tb.txt {
  font-size: 11px;
}
@media (hover: hover) {
  .tb:hover {
    background: #f1f2f4;
  }
}
.tb.on {
  background: #1c2024;
  color: #fff;
}
.tb:disabled {
  opacity: 0.35;
  cursor: default;
}
.tb.danger:not(:disabled) {
  color: #c0444f;
}
.tb.accent:not(:disabled) {
  color: var(--primary);
  background: #eef0f8;
}
.tb .big {
  font-size: 16px;
  font-weight: 700;
}
.dotw {
  width: 16px;
  border-radius: 3px;
  background: currentColor;
}
/* ペンの太さのスライダー */
.wslider {
  display: flex;
  align-items: center;
  gap: 5px;
  flex-shrink: 0;
  padding: 0 6px;
}
.wslider input[type='range'] {
  width: 104px;
  margin: 0;
  accent-color: #1c2024;
  touch-action: none;
  cursor: pointer;
}
.wlab {
  font-size: 9.5px;
  font-weight: 600;
  color: var(--mut);
}
.wprev {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
}
.wprev .dotw {
  border-radius: 50%;
}
.wval {
  min-width: 24px;
  text-align: center;
  font-size: 11px;
  font-weight: 700;
  color: var(--mut);
}
.colors {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 0 6px;
}
.sw {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  border: 2px solid #fff;
  background: var(--c);
  box-shadow: 0 0 0 1px #e3e6ea;
  cursor: pointer;
  padding: 0;
  flex-shrink: 0;
}
.sw.on {
  box-shadow: 0 0 0 2px var(--c);
}
.ttools .tnote {
  font-size: 9.5px;
  font-weight: 700;
  color: var(--mut);
  white-space: nowrap;
  padding-right: 2px;
}
.ttools .wslider input[type='range'] {
  width: 96px;
}
.tb.mini {
  min-width: 30px;
  height: 34px;
  padding: 0 2px;
}
.aa {
  font-weight: 700;
  line-height: 1;
}
.aa.s {
  font-size: 11px;
}
.aa.l {
  font-size: 17px;
}
.bb {
  font-size: 15px;
  font-weight: 800;
  line-height: 1;
}
/* 背景の色: 枠の付いた四角（「なし」は斜線） */
.sw.bgsw {
  border-radius: 5px;
  box-shadow: 0 0 0 1px #c9ced6;
}
.sw.bgsw.on {
  box-shadow: 0 0 0 2px #1c2024;
}
.sw.bgsw.none {
  background: linear-gradient(to top right, transparent calc(50% - 1px), #e0533d calc(50% - 1px), #e0533d calc(50% + 1px), transparent calc(50% + 1px)), #fff;
}
.chk {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 1px;
  min-width: 44px;
  font-size: 9.5px;
  color: var(--mut);
  font-weight: 600;
  white-space: nowrap;
  cursor: pointer;
  flex-shrink: 0;
}
.chk input {
  margin: 0;
}
.zl {
  min-width: 36px;
  text-align: center;
  font-size: 11px;
  font-weight: 700;
  color: var(--mut);
}
/* ---- ステージ ---- */
.stage {
  position: relative;
  flex: 1;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
  background: #fff;
  border: 1px solid #d4d8de;
  border-radius: 12px;
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;
}
.grid {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  pointer-events: none;
}
/* 消しゴムの範囲（小テストの添削と同じ赤い破線の円） */
.ecur {
  position: absolute;
  border-radius: 50%;
  border: 1.5px dashed #e5322d;
  background: rgba(229, 50, 45, 0.12);
  pointer-events: none;
  z-index: 2;
}
/* ロック（キャンバス右上の南京錠） */
.lock {
  position: absolute;
  right: 10px;
  top: 10px;
  width: 38px;
  height: 38px;
  border: 1px solid #d4d8de;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.92);
  color: var(--mut);
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  z-index: 3;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.12);
  touch-action: none;
}
.lock.on {
  background: #1c2024;
  border-color: #1c2024;
  color: #fff;
}
/* ページ本体。枠は描かず、置いたものだけが見える（ページの外にも置ける。印刷時に全体を収める） */
.mpage {
  position: absolute;
  left: 0;
  top: 0;
  transform-origin: 0 0;
}
.placeholder {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  color: var(--faint);
  font-size: 30px;
  font-weight: 600;
  text-align: center;
  padding: 40px;
  pointer-events: none;
}
.ph-sub {
  font-size: 22px;
  font-weight: 400;
}
.item {
  position: absolute;
  box-sizing: border-box;
}
.imgbox {
  position: absolute;
  inset: 0;
  overflow: hidden;
  box-shadow: 0 0 0 1px rgba(0, 0, 0, 0.12);
  pointer-events: none;
}
.imgbox img {
  position: absolute;
  left: 0;
  top: 0;
  display: block;
  width: 100%;
  height: 100%;
  object-fit: fill;
  pointer-events: none;
}
.item textarea {
  display: block;
  width: 100%;
  height: 100%;
  padding: 6px;
  border: 2px dashed transparent;
  background: transparent;
  resize: none;
  outline: none;
  color: var(--ink);
  font-family: inherit;
  overflow: hidden;
  pointer-events: none;
  word-break: break-all;
  -webkit-user-select: text;
  user-select: text;
}
.tool-text .item textarea {
  pointer-events: auto;
  border-color: #c1c8f0;
  background: rgba(255, 255, 255, 0.5);
}
.tool-text .item textarea:focus {
  border-style: solid;
  border-color: var(--primary);
}
.tool-select .item:hover {
  outline: 2px dashed #b9c2f2;
}
/* 文字モードで枠の縁に当てたときの帯（画面上で約 14px。拡縮しても同じ太さ） */
.mv {
  position: absolute;
  pointer-events: auto;
  cursor: move;
  touch-action: none;
}
.mv.t,
.mv.b {
  left: calc(-7px * var(--inv, 1));
  right: calc(-7px * var(--inv, 1));
  height: calc(14px * var(--inv, 1));
}
.mv.t {
  top: calc(-7px * var(--inv, 1));
}
.mv.b {
  bottom: calc(-7px * var(--inv, 1));
}
.mv.l,
.mv.r {
  top: calc(-7px * var(--inv, 1));
  bottom: calc(-7px * var(--inv, 1));
  width: calc(14px * var(--inv, 1));
}
.mv.l {
  left: calc(-7px * var(--inv, 1));
}
.mv.r {
  right: calc(-7px * var(--inv, 1));
}
.item.text:has(.mv:hover) {
  outline: calc(2px * var(--inv, 1)) solid var(--primary);
}
.item.sel {
  outline: 3px solid var(--primary);
  outline-offset: -1px;
}
.tag {
  position: absolute;
  left: 8px;
  top: 8px;
  font-size: 18px;
  font-weight: 700;
  color: #fff;
  background: rgba(28, 32, 36, 0.7);
  border-radius: 6px;
  padding: 2px 10px;
  pointer-events: none;
}
.tag.answer {
  background: rgba(46, 157, 98, 0.85);
}
/* つまみは拡縮しても画面上で同じ大きさに見えるようにする（--inv = 1 / 倍率） */
.hdl {
  position: absolute;
  right: calc(-11px * var(--inv, 1));
  bottom: calc(-11px * var(--inv, 1));
  width: calc(22px * var(--inv, 1));
  height: calc(22px * var(--inv, 1));
  border-radius: 50%;
  background: var(--primary);
  border: calc(3px * var(--inv, 1)) solid #fff;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.3);
  cursor: nwse-resize;
  touch-action: none;
}
/* 指では大きめに（ペン・消しゴムのときは座標で判定するので、見た目と同じ半径で掴める） */
@media (pointer: coarse) {
  .hdl {
    right: calc(-15px * var(--inv, 1));
    bottom: calc(-15px * var(--inv, 1));
    width: calc(30px * var(--inv, 1));
    height: calc(30px * var(--inv, 1));
  }
}
.ink {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  pointer-events: none;
  /* ページの外に書いた線も見えるようにする */
  overflow: visible;
}
.tool-pen .item,
.tool-eraser .item {
  pointer-events: none;
}
</style>
