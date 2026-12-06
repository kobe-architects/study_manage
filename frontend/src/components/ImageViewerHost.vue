<script setup lang="ts">
/**
 * 画像の拡大表示（lib/imageViewer.ts）。App.vue に 1 つだけ置き、全画面出題（QuizFullscreen）や解説モーダルより上に重ねる。
 * ピンチ（2 本指）・ホイール・＋／− で拡大縮小（1〜6 倍）、拡大中は 1 本指／マウスのドラッグで移動、ダブルタップで 1 倍 ⇔ 2.5 倍。
 * 閉じるは右上の ×・Esc。画像は認証つき API から blob で取得する（AuthImage と同じ）。
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import client from '@/api/client'
import { closeImageViewer, imageViewerState } from '@/lib/imageViewer'

const url = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)

function release() {
  if (url.value) URL.revokeObjectURL(url.value)
  url.value = null
}
async function load() {
  release()
  resetView()
  failed.value = false
  const src = imageViewerState.src
  if (!src) return
  loading.value = true
  try {
    const res = await client.get(src.replace(/^.*\/api/, ''), { responseType: 'blob' })
    url.value = URL.createObjectURL(res.data)
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
watch(
  () => [imageViewerState.open, imageViewerState.seq],
  () => {
    if (imageViewerState.open) load()
    else release()
  },
)

// ---- 拡大縮小・移動（transform: translate(tx,ty) scale(s)。原点は画像中心＝ステージ中心） ----
const MIN_S = 1
const MAX_S = 6
const view = reactive({ s: 1, tx: 0, ty: 0 })
const stage = ref<HTMLElement | null>(null)
const imgEl = ref<HTMLImageElement | null>(null)
const zoomed = computed(() => view.s > 1.01)
const pct = computed(() => Math.round(view.s * 100))

function resetView() {
  view.s = 1
  view.tx = 0
  view.ty = 0
}
/** ステージ中心からの相対座標 */
function rel(clientX: number, clientY: number): { x: number; y: number } {
  const r = stage.value!.getBoundingClientRect()
  return { x: clientX - r.left - r.width / 2, y: clientY - r.top - r.height / 2 }
}
/** 画像がステージの外へ出ていかないよう移動量を制限する */
function clamp() {
  const st = stage.value
  const im = imgEl.value
  if (!st || !im) return
  const maxX = Math.max(0, (im.offsetWidth * view.s - st.clientWidth) / 2)
  const maxY = Math.max(0, (im.offsetHeight * view.s - st.clientHeight) / 2)
  view.tx = Math.min(maxX, Math.max(-maxX, view.tx))
  view.ty = Math.min(maxY, Math.max(-maxY, view.ty))
}
/** 点 p（ステージ中心基準）を固定して倍率を変える */
function zoomAt(ns: number, p = { x: 0, y: 0 }) {
  ns = Math.min(MAX_S, Math.max(MIN_S, ns))
  const k = ns / view.s
  view.tx = p.x - (p.x - view.tx) * k
  view.ty = p.y - (p.y - view.ty) * k
  view.s = ns
  if (ns <= 1.001) resetView()
  else clamp()
}
function zoomBy(f: number) {
  zoomAt(view.s * f)
}
function onWheel(e: WheelEvent) {
  e.preventDefault()
  zoomAt(view.s * Math.exp(-e.deltaY * 0.0015), rel(e.clientX, e.clientY))
}

const pointers = new Map<number, { x: number; y: number }>()
let gesture: { kind: 'pan' | 'tap' | 'pinch'; sx: number; sy: number; tx: number; ty: number; s: number; dist: number; mid: { x: number; y: number } } | null = null
let lastTap = 0

function startGesture() {
  const pts = [...pointers.values()]
  if (pts.length >= 2) {
    const [a, b] = pts as [{ x: number; y: number }, { x: number; y: number }]
    gesture = { kind: 'pinch', sx: 0, sy: 0, tx: view.tx, ty: view.ty, s: view.s, dist: Math.hypot(a.x - b.x, a.y - b.y) || 1, mid: rel((a.x + b.x) / 2, (a.y + b.y) / 2) }
  } else if (pts.length === 1) {
    const a = pts[0]!
    gesture = { kind: zoomed.value ? 'pan' : 'tap', sx: a.x, sy: a.y, tx: view.tx, ty: view.ty, s: view.s, dist: 0, mid: { x: 0, y: 0 } }
  } else {
    gesture = null
  }
}
function onDown(e: PointerEvent) {
  if (e.pointerType === 'mouse' && e.button !== 0) return
  stage.value?.setPointerCapture(e.pointerId)
  pointers.set(e.pointerId, { x: e.clientX, y: e.clientY })
  startGesture()
}
function onMove(e: PointerEvent) {
  if (!pointers.has(e.pointerId) || !gesture) return
  pointers.set(e.pointerId, { x: e.clientX, y: e.clientY })
  if (gesture.kind === 'pinch' && pointers.size >= 2) {
    const [a, b] = [...pointers.values()] as [{ x: number; y: number }, { x: number; y: number }]
    const dist = Math.hypot(a.x - b.x, a.y - b.y) || 1
    const mid = rel((a.x + b.x) / 2, (a.y + b.y) / 2)
    const ns = Math.min(MAX_S, Math.max(MIN_S, (gesture.s * dist) / gesture.dist))
    const k = ns / gesture.s
    // 開始時の中点を指の中点に追従させながら拡大（2 本指のまま動かすと移動にもなる）
    view.tx = mid.x - (gesture.mid.x - gesture.tx) * k
    view.ty = mid.y - (gesture.mid.y - gesture.ty) * k
    view.s = ns
    clamp()
  } else if (gesture.kind === 'pan') {
    view.tx = gesture.tx + (e.clientX - gesture.sx)
    view.ty = gesture.ty + (e.clientY - gesture.sy)
    clamp()
  }
}
function onUp(e: PointerEvent) {
  if (!pointers.has(e.pointerId)) return
  const g = gesture
  pointers.delete(e.pointerId)
  if (g && g.kind !== 'pinch' && pointers.size === 0 && Math.abs(e.clientX - g.sx) < 8 && Math.abs(e.clientY - g.sy) < 8) {
    // ダブルタップ（ダブルクリック）で 1 倍 ⇔ 2.5 倍
    const now = Date.now()
    if (now - lastTap < 320) {
      if (zoomed.value) resetView()
      else zoomAt(2.5, rel(e.clientX, e.clientY))
      lastTap = 0
    } else {
      lastTap = now
    }
  }
  if (view.s <= 1.001) resetView()
  startGesture()
}

function onKey(e: KeyboardEvent) {
  if (!imageViewerState.open) return
  if (e.key === 'Escape') closeImageViewer()
  else if (e.key === '+' || e.key === '=') zoomBy(1.25)
  else if (e.key === '-') zoomBy(1 / 1.25)
  else if (e.key === '0') resetView()
  else return
  e.preventDefault()
  e.stopPropagation()
}
onMounted(() => window.addEventListener('keydown', onKey, true))
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKey, true)
  release()
})
</script>

<template>
  <Teleport to="body">
    <Transition name="ui-modal">
      <div v-if="imageViewerState.open" class="iv ui-fullscreen no-gesture" role="dialog" aria-modal="true" :aria-label="imageViewerState.alt || '画像の拡大表示'">
        <header class="iv-head">
          <span class="iv-title">{{ imageViewerState.alt }}</span>
          <div class="iv-tools">
            <button class="iv-btn" aria-label="縮小" :disabled="!zoomed" @click="zoomBy(1 / 1.25)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 12h12" /></svg>
            </button>
            <button class="iv-pct dm" title="元の大きさに戻す" @click="resetView">{{ pct }}%</button>
            <button class="iv-btn" aria-label="拡大" :disabled="view.s >= MAX_S" @click="zoomBy(1.25)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 12h12M12 6v12" /></svg>
            </button>
            <button class="iv-btn iv-x" aria-label="閉じる" @click="closeImageViewer">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
            </button>
          </div>
        </header>
        <div ref="stage" class="iv-stage" :class="{ zoomed }" @pointerdown="onDown" @pointermove="onMove" @pointerup="onUp" @pointercancel="onUp" @wheel="onWheel">
          <img v-if="url" ref="imgEl" :src="url" :alt="imageViewerState.alt" class="iv-img" draggable="false" :style="{ transform: `translate(${view.tx}px, ${view.ty}px) scale(${view.s})` }" />
          <div v-else-if="loading" class="iv-msg">読み込み中…</div>
          <div v-else-if="failed" class="iv-msg">画像を読み込めませんでした</div>
        </div>
        <div class="iv-hint">ピンチ・ダブルタップで拡大、拡大中はドラッグで移動</div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.iv {
  position: fixed;
  inset: 0;
  z-index: 400;
  display: flex;
  flex-direction: column;
  background: rgba(16, 18, 22, 0.96);
  color: #fff;
}
.iv-head {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
  height: calc(54px + env(safe-area-inset-top));
  padding: env(safe-area-inset-top) max(12px, env(safe-area-inset-right)) 0 max(16px, env(safe-area-inset-left));
}
.iv-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13.5px;
  font-weight: 700;
  color: #e5e7eb;
}
.iv-tools {
  display: flex;
  align-items: center;
  gap: 6px;
}
.iv-btn {
  width: 40px;
  height: 40px;
  border: none;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.1);
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
}
.iv-btn:disabled {
  opacity: 0.35;
  cursor: default;
}
.iv-x {
  margin-left: 6px;
  background: rgba(255, 255, 255, 0.18);
}
.iv-pct {
  min-width: 58px;
  height: 40px;
  border: none;
  border-radius: 12px;
  background: transparent;
  color: #d1d5db;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}
.iv-stage {
  position: relative;
  flex: 1;
  min-height: 0;
  overflow: hidden;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 8px;
  touch-action: none;
  cursor: zoom-in;
  -webkit-user-select: none;
  user-select: none;
}
.iv-stage.zoomed {
  cursor: grab;
}
.iv-img {
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
  background: #fff;
  border-radius: 4px;
  transform-origin: center center;
  will-change: transform;
  pointer-events: none;
}
.iv-msg {
  font-size: 13px;
  color: #9ca3af;
}
.iv-hint {
  flex-shrink: 0;
  padding: 6px 16px calc(10px + env(safe-area-inset-bottom));
  text-align: center;
  font-size: 11.5px;
  color: #9ca3af;
}
</style>
