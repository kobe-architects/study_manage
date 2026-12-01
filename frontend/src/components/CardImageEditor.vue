<script setup lang="ts">
/**
 * 学習カード（英語学習・数学学習）の解説（詳細）の画像を編集する。生徒ごとの差し替えで、カードの元の画像は変わらない。
 * 切り出し元を 3 つから選ぶ: 今の画像（トリミングし直す）／教材のページ（PDF を描いて範囲を切り出す）／写真・ファイル。
 * 範囲は ImageCropper（間違いノートと同じ）で決め、canvas で切り出した JPEG を POST /cards/items/{id}/image/answer に送る。
 * 「元の画像に戻す」で差し替えを取り消す。
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import ImageCropper from '@/components/ImageCropper.vue'
import client from '@/api/client'
import { cardsApi, type CardImageState, type CardPdf } from '@/api/cards'
import { quizApi } from '@/api/quiz'
import { appConfirm } from '@/lib/dialog'
import { renderPage } from '@/lib/pdf'
import { useUiStore } from '@/stores/ui'
import type { CardItem, ImageCrop } from '@/types'

const props = defineProps<{ item: CardItem; kind: 'problem' | 'answer' }>()
const emit = defineEmits<{ close: []; saved: [state: CardImageState] }>()
const ui = useUiStore()

type Source = 'current' | 'pdf' | 'file'
const hasCurrent = computed(() => (props.kind === 'answer' ? props.item.hasAnswerImage : props.item.hasProblemImage))
const isCustom = computed(() => (props.item.customImages ?? []).includes(props.kind))
const source = ref<Source>(hasCurrent.value ? 'current' : 'pdf')
const kindLabel = computed(() => (props.kind === 'answer' ? '解説' : '問題'))

/** 表示中の元画像（ObjectURL / DataURL） */
const src = ref<string | null>(null)
const loading = ref(false)
const error = ref<string | null>(null)
let objectUrl: string | null = null
function setSrc(url: string | null, isObject = false) {
  if (objectUrl) URL.revokeObjectURL(objectUrl)
  objectUrl = isObject ? url : null
  src.value = url
}
onBeforeUnmount(() => setSrc(null))

// ---- 今の画像
async function loadCurrent() {
  if (!hasCurrent.value) {
    setSrc(null)
    return
  }
  loading.value = true
  error.value = null
  try {
    const res = await client.get(cardsApi.imageUrl(props.item.id, props.kind, props.item.iv), { responseType: 'blob' })
    setSrc(URL.createObjectURL(res.data as Blob), true)
  } catch {
    error.value = '画像を読み込めませんでした'
  } finally {
    loading.value = false
  }
}

// ---- 教材のページ
const pdfs = ref<CardPdf[]>([])
const pdfId = ref<number | null>(null)
const pageNo = ref(1)
const pdf = computed(() => pdfs.value.find((p) => p.id === pdfId.value) ?? null)
async function loadPdfs() {
  try {
    const r = await cardsApi.pdfs(props.item.deckId)
    pdfs.value = r.pdfs
  } catch {
    pdfs.value = []
  }
  if (!pdfs.value.length) return
  // 既定: 解説なら「解答」を含む PDF と extra.answerPages の先頭、無ければ最初の PDF とカードのページ
  const pages = props.kind === 'answer' ? props.item.extra?.answerPages : props.item.extra?.problemPages
  const ans = props.kind === 'answer' ? pdfs.value.find((p) => /解答/.test(p.title)) : null
  const first = ans && pages?.length ? ans : pdfs.value.find((p) => !/解答/.test(p.title)) ?? pdfs.value[0]!
  pdfId.value = first.id
  pageNo.value = Math.min(Math.max(1, pages?.[0] ?? props.item.page ?? 1), first.pageCount)
}
async function loadPage() {
  if (!pdf.value) {
    setSrc(null)
    return
  }
  loading.value = true
  error.value = null
  const id = pdf.value.id
  const n = pageNo.value
  try {
    const url = await renderPage(quizApi.pdfPageUrl(id, n), 1600)
    if (source.value === 'pdf' && pdfId.value === id && pageNo.value === n) setSrc(url)
  } catch {
    error.value = 'ページを描けませんでした'
  } finally {
    loading.value = false
  }
}
function stepPage(d: number) {
  if (!pdf.value) return
  pageNo.value = Math.min(pdf.value.pageCount, Math.max(1, pageNo.value + d))
}
watch([pdfId, pageNo], () => {
  if (source.value === 'pdf') loadPage()
})

// ---- 写真・ファイル
const fileInput = ref<HTMLInputElement | null>(null)
function onFile(e: Event) {
  const input = e.target as HTMLInputElement
  const f = input.files?.[0]
  input.value = ''
  if (!f) return
  error.value = null
  setSrc(URL.createObjectURL(f), true)
}

watch(source, async (s) => {
  error.value = null
  if (s === 'current') await loadCurrent()
  else if (s === 'pdf') {
    if (!pdfs.value.length) await loadPdfs()
    await loadPage()
  } else setSrc(null)
})
onMounted(() => {
  if (source.value === 'current') loadCurrent()
  else loadPdfs().then(loadPage)
})

// ---- 切り出し → 保存
const cropping = ref(false)
const saving = ref(false)
/** 範囲（割合）で切り出して JPEG にする */
async function cropToBlob(url: string, crop: ImageCrop | null): Promise<Blob> {
  const img = new Image()
  await new Promise<void>((ok, ng) => {
    img.onload = () => ok()
    img.onerror = () => ng(new Error('image'))
    img.src = url
  })
  const sx = Math.round((crop?.x ?? 0) * img.naturalWidth)
  const sy = Math.round((crop?.y ?? 0) * img.naturalHeight)
  const sw = Math.max(1, Math.round((crop?.w ?? 1) * img.naturalWidth))
  const sh = Math.max(1, Math.round((crop?.h ?? 1) * img.naturalHeight))
  const scale = Math.min(1, 2000 / Math.max(sw, sh))
  const c = document.createElement('canvas')
  c.width = Math.max(1, Math.round(sw * scale))
  c.height = Math.max(1, Math.round(sh * scale))
  const ctx = c.getContext('2d')!
  ctx.fillStyle = '#fff'
  ctx.fillRect(0, 0, c.width, c.height)
  ctx.drawImage(img, sx, sy, sw, sh, 0, 0, c.width, c.height)
  return new Promise((ok, ng) => c.toBlob((b) => (b ? ok(b) : ng(new Error('blob'))), 'image/jpeg', 0.9))
}
async function save(crop: ImageCrop | null) {
  cropping.value = false
  if (!src.value || saving.value) return
  saving.value = true
  try {
    const blob = await cropToBlob(src.value, crop)
    const state = await cardsApi.uploadImage(props.item.id, props.kind, blob)
    ui.notify(`${kindLabel.value}の画像を保存しました`)
    emit('saved', state)
    emit('close')
  } catch (e: unknown) {
    const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message
    ui.notify(msg || '画像の保存に失敗しました')
  } finally {
    saving.value = false
  }
}
async function revert() {
  if (!(await appConfirm('差し替えた画像を削除して、教材の元の画像に戻します。', { title: '元の画像に戻しますか？', okText: '元に戻す', danger: true }))) return
  saving.value = true
  try {
    const state = await cardsApi.resetImage(props.item.id, props.kind)
    ui.notify('元の画像に戻しました')
    emit('saved', state)
    emit('close')
  } catch {
    ui.notify('元に戻せませんでした')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="overlay ui-overlay ui-sheet">
    <div class="dlg ui-panel ui-flush">
      <div class="head">
        <div style="min-width: 0">
          <b style="font-size: 15px">{{ kindLabel }}の画像を編集</b>
          <div class="sub">{{ item.chapter }}<template v-if="item.section"> ／ {{ item.section }}</template>　{{ item.extra?.label ?? `No.${item.no}` }}</div>
        </div>
        <button class="x" aria-label="閉じる" @click="emit('close')">×</button>
      </div>

      <div class="body">
        <div v-seg class="seg">
          <button :class="{ on: source === 'current' }" :disabled="!hasCurrent" @click="source = 'current'">今の画像</button>
          <button :class="{ on: source === 'pdf' }" @click="source = 'pdf'">教材のページ</button>
          <button :class="{ on: source === 'file' }" @click="source = 'file'">写真・ファイル</button>
        </div>

        <!-- 教材のページ: PDF とページの選択 -->
        <div v-if="source === 'pdf'" class="pdfbar">
          <template v-if="pdfs.length">
            <select v-model="pdfId" class="sel">
              <option v-for="p in pdfs" :key="p.id" :value="p.id">{{ p.title }}（{{ p.pageCount }}p）</option>
            </select>
            <div class="pager">
              <button class="mini" type="button" :disabled="pageNo <= 1" @click="stepPage(-1)">‹</button>
              <input v-model.number="pageNo" type="number" inputmode="numeric" :min="1" :max="pdf?.pageCount ?? 1" class="pg" />
              <span class="pgmax">/ {{ pdf?.pageCount ?? '–' }}</span>
              <button class="mini" type="button" :disabled="!pdf || pageNo >= pdf.pageCount" @click="stepPage(1)">›</button>
            </div>
          </template>
          <div v-else class="hint">この教材の PDF は登録されていません（個別学習データの教材に PDF を紐づけると、ここから切り出せます）</div>
        </div>
        <div v-else-if="source === 'file'" class="pdfbar">
          <input ref="fileInput" type="file" accept="image/*" hidden @change="onFile" />
          <button class="mini" type="button" @click="fileInput?.click()">{{ src ? '別の写真・ファイルを選ぶ' : '写真・ファイルを選ぶ' }}</button>
          <span class="hint">撮影した写真やスクリーンショットを選びます</span>
        </div>

        <!-- プレビュー -->
        <div class="preview">
          <img v-if="src" :src="src" alt="" />
          <div v-else-if="loading" class="ph">読み込み中…</div>
          <div v-else-if="error" class="ph">{{ error }}</div>
          <div v-else class="ph">{{ source === 'file' ? '写真・ファイルを選んでください' : '画像がありません' }}</div>
        </div>
        <div class="hint">「範囲を選んで保存」で切り出す範囲を決めます（全体のままでも保存できます）。保存した画像はこの端末だけでなく自分のアカウントで共通です。</div>
      </div>

      <div class="foot">
        <button v-if="isCustom" class="btn danger" :disabled="saving" @click="revert">元の画像に戻す</button>
        <span style="flex: 1"></span>
        <button class="btn" :disabled="saving" @click="emit('close')">キャンセル</button>
        <button class="btn primary" :disabled="!src || saving || loading" @click="cropping = true">{{ saving ? '保存中…' : '範囲を選んで保存' }}</button>
      </div>
    </div>
    <ImageCropper v-if="cropping && src" :src="src" :crop="null" @done="save($event)" @cancel="cropping = false" />
  </div>
</template>

<style scoped>
.overlay {
  position: fixed;
  inset: 0;
  background: rgba(20, 24, 32, 0.45);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 2600;
  padding: 12px;
}
.dlg {
  background: #fff;
  border-radius: 16px;
  width: min(760px, 100%);
  max-height: 94vh;
  display: flex;
  flex-direction: column;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.2);
  overflow: hidden;
}
.head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
  padding: 14px 18px 10px;
  border-bottom: 1px solid var(--line);
}
.sub {
  font-size: 11.5px;
  color: var(--mut);
  margin-top: 2px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.x {
  border: none;
  background: transparent;
  font-size: 22px;
  line-height: 1;
  color: var(--mut);
  cursor: pointer;
  padding: 0 4px;
  flex-shrink: 0;
}
.body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 12px 18px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.seg {
  display: inline-flex;
  position: relative;
  gap: 2px;
  padding: 3px;
  border-radius: 11px;
  background: #f0f1f3;
  align-self: flex-start;
}
.seg button {
  position: relative;
  z-index: 1;
  padding: 7px 12px;
  border: none;
  border-radius: 9px;
  background: transparent;
  font-size: 12.5px;
  font-weight: 600;
  color: var(--mut);
  cursor: pointer;
}
.seg button.on {
  color: var(--ink);
}
.seg button:disabled {
  opacity: 0.4;
  cursor: default;
}
.pdfbar {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.sel {
  flex: 1;
  min-width: 160px;
  padding: 7px 9px;
  border: 1px solid var(--line);
  border-radius: 9px;
  font-size: 13px;
  color: var(--ink);
  background: #fff;
}
.pager {
  display: flex;
  align-items: center;
  gap: 4px;
}
.pg {
  width: 62px;
  padding: 6px 6px;
  border: 1px solid var(--line);
  border-radius: 8px;
  text-align: center;
  font-size: 13px;
}
.pgmax {
  font-size: 12px;
  color: var(--mut);
}
.mini {
  padding: 7px 11px;
  border: 1px solid var(--line);
  border-radius: 9px;
  background: #fff;
  font-size: 12.5px;
  color: var(--ink);
  cursor: pointer;
  white-space: nowrap;
}
.mini:disabled {
  opacity: 0.4;
  cursor: default;
}
.hint {
  font-size: 11.5px;
  color: var(--faint);
  line-height: 1.5;
}
.preview {
  min-height: 220px;
  max-height: 52vh;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: #f6f7f9;
  overflow: auto;
}
.preview img {
  max-width: 100%;
  max-height: 52vh;
  display: block;
}
.ph {
  padding: 30px;
  font-size: 13px;
  color: var(--faint);
}
.foot {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 18px 14px;
  border-top: 1px solid var(--line);
}
.btn {
  padding: 9px 14px;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: #fff;
  font-size: 13px;
  font-weight: 600;
  color: var(--ink);
  cursor: pointer;
}
.btn.primary {
  background: #1c2024;
  border-color: #1c2024;
  color: #fff;
}
.btn.danger {
  color: #c0444f;
  border-color: #f0b8be;
}
.btn:disabled {
  opacity: 0.55;
  cursor: default;
}
</style>
