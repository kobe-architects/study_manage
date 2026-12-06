<script setup lang="ts">
/**
 * 間違いノートの 1 問（1 ページ）の作成・編集。
 * 対象の問題の写真（必須）を撮影／選択／貼り付け／ドロップで登録すると保存が始まり、以降の変更は自動で保存する。
 * 科目・分野・デッキ・タイトル・出典・日付と、ページの配置（MistakeCanvas）を扱う。
 * 科目「その他」（OTHER_SUBJECT）は分類（大分類〜小分類）を持たず、本棚ではデッキ別の参照のみ。
 * 解答の画像（role=answer・任意・1 枚）は問題解答モードの「解答を表示」に使う（ページ上では説明用の画像と同じように置ける）。
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import MistakeCanvas from '@/components/MistakeCanvas.vue'
import { mistakeApi } from '@/api/mistake'
import { iso } from '@/lib/design'
import { MASTERIES, OTHER_SUBJECT, OTHER_SUBJECT_COLOR, bottomOf, ensureLayout, fileToJpeg, fitExtra, fitProblem, forgetImageUrl, imageObjectUrl, masteryInfo, newItemId, registerImageUrl } from '@/lib/mistake'
import { blockDoubleTapZoom, blockUiTextSelection, installInkTouchGuard, isTouch } from '@/lib/native'
import { useResourceStore } from '@/stores/resource'
import { useStudyStore } from '@/stores/study'
import { useUiStore } from '@/stores/ui'
import type { MistakeDeck, MistakeLayout, MistakeLayoutItem, MistakeMastery, MistakeNoteDetail } from '@/types'

const route = useRoute()
/** 一覧（MistakesView）で開いていた本のキー。戻るときに同じ本の一覧へ戻す */
function listQuery(): Record<string, string> {
  return typeof route.query.book === 'string' && route.query.book ? { book: route.query.book } : {}
}
const router = useRouter()
const ui = useUiStore()
const study = useStudyStore()
const resource = useResourceStore()

const noteId = computed(() => (route.name === 'mistake-edit' ? Number(route.params.id) : null))
const note = ref<MistakeNoteDetail | null>(null)
const layout = ref<MistakeLayout>(ensureLayout())
const urls = reactive<Record<number, string>>({})
const meta = reactive({ subjectId: 0, majorId: 0, midId: 0, studyItemId: 0, resourceBookId: 0, deckId: 0, title: '', notedOn: iso(new Date()), mastery: '' as '' | MistakeMastery })
/** 科目「その他」（分類なし。デッキ別の参照のみ） */
const isOther = computed(() => meta.subjectId === OTHER_SUBJECT)
/** 科目・大分類・中分類が選ばれている（登録・保存の条件）。「その他」は科目だけでよい */
const categoriesReady = computed(() => isOther.value || (meta.subjectId > 0 && meta.majorId > 0 && meta.midId > 0))
/** デッキ（本棚の本・任意） */
const decks = ref<MistakeDeck[]>([])
const newDeckName = ref('')
const creatingDeck = ref(false)
const loading = ref(true)
const busy = ref(false)
const saveState = ref<'none' | 'dirty' | 'saving' | 'saved' | 'error'>('none')
const hasProblem = computed(() => layout.value.items.some((i) => i.role === 'problem'))
const hasAnswer = computed(() => layout.value.items.some((i) => i.role === 'answer'))

// ---- 科目 → 大分類 → 中分類 → 小分類 の候補（学習項目データから） ----
const subjects = computed(() => {
  const m = new Map<number, { id: number; name: string; color: string }>()
  for (const it of study.items) if (!m.has(it.subjectId)) m.set(it.subjectId, { id: it.subjectId, name: it.subjectName, color: ui.colorOf(it.colorSoft, it.colorVivid) })
  // 「その他」: 分類を持たない科目（本棚ではデッキ別の参照のみ）
  return [...m.values(), { id: OTHER_SUBJECT, name: 'その他', color: OTHER_SUBJECT_COLOR }]
})
const majors = computed(() => {
  const m = new Map<number, { id: number; name: string }>()
  for (const it of study.items) if (it.subjectId === meta.subjectId && !m.has(it.majorId)) m.set(it.majorId, { id: it.majorId, name: it.major })
  return Array.from(m.values())
})
const mids = computed(() => {
  const m = new Map<number, { id: number; name: string }>()
  for (const it of study.items) if (it.majorId === meta.majorId && !m.has(it.midId)) m.set(it.midId, { id: it.midId, name: it.mid })
  return Array.from(m.values())
})
const subs = computed(() => study.items.filter((it) => it.midId === meta.midId).map((it) => ({ id: it.id, name: it.sub })))
const subjectColor = computed(() => subjects.value.find((s) => s.id === meta.subjectId)?.color)

/** 出典の候補: 個別学習一覧データ（教材）。選んだ科目の教材を種別（講義・問題集・教科書）ごとに。科目の教材が無ければ全部 */
const bookGroups = computed(() => {
  const all = resource.books
  const mine = all.filter((b) => b.subjectId === meta.subjectId)
  const list = mine.length ? mine : all
  const groups: { type: string; books: typeof list }[] = []
  for (const b of list) {
    let g = groups.find((x) => x.type === b.type)
    if (!g) {
      g = { type: b.type, books: [] }
      groups.push(g)
    }
    g.books.push(b)
  }
  return groups
})

// 上の階層を変えたら下の階層を選び直す
watch(
  () => meta.subjectId,
  () => {
    if (loading.value) return
    if (isOther.value) {
      meta.majorId = 0
      meta.midId = 0
      meta.studyItemId = 0
      return
    }
    if (!majors.value.some((m) => m.id === meta.majorId)) {
      meta.majorId = 0
      meta.midId = 0
      meta.studyItemId = 0
    }
  },
)
watch(
  () => meta.majorId,
  () => {
    if (loading.value) return
    if (!mids.value.some((m) => m.id === meta.midId)) {
      meta.midId = 0
      meta.studyItemId = 0
    }
  },
)
watch(
  () => meta.midId,
  () => {
    if (loading.value) return
    if (!subs.value.some((s) => s.id === meta.studyItemId)) meta.studyItemId = 0
  },
)

// ---- 読み込み ----
async function load() {
  loading.value = true
  try {
    await Promise.all([
      study.items.length ? Promise.resolve() : study.fetchItems().catch(() => {}),
      resource.books.length ? Promise.resolve() : resource.fetchBooks().catch(() => {}),
      mistakeApi
        .decks()
        .then((d) => (decks.value = d))
        .catch(() => {}),
    ])
    if (noteId.value) {
      const d = await mistakeApi.show(noteId.value)
      note.value = d
      layout.value = ensureLayout(d.layout)
      meta.subjectId = d.subjectId ?? 0
      meta.majorId = d.majorId ?? 0
      meta.midId = d.midId ?? 0
      meta.studyItemId = d.studyItemId ?? 0
      meta.resourceBookId = d.resourceBookId ?? 0
      meta.deckId = d.deckId ?? 0
      meta.title = d.title ?? ''
      meta.notedOn = d.notedOn
      meta.mastery = d.mastery ?? ''
      await Promise.all(d.images.map((im) => imageObjectUrl(im.id).then((u) => (urls[im.id] = u)).catch(() => {})))
      saveState.value = 'saved'
      showMeta.value = false
    } else {
      // 新規: 科目・分野・デッキは前回使ったもの（デッキは一覧で開いていた本があればそれ）
      try {
        const last = JSON.parse(localStorage.getItem('sm_mn_cat') ?? '{}') as { subjectId?: number; majorId?: number; midId?: number; deckId?: number }
        if (subjects.value.some((s) => s.id === last.subjectId)) {
          meta.subjectId = last.subjectId!
          if (majors.value.some((m) => m.id === last.majorId)) {
            meta.majorId = last.majorId!
            if (mids.value.some((m) => m.id === last.midId)) meta.midId = last.midId!
          }
        }
        const q = Number(route.query.deck ?? 0)
        const deckId = q || last.deckId || 0
        if (decks.value.some((d) => d.id === deckId)) meta.deckId = deckId
      } catch {
        // ignore
      }
      if (!meta.subjectId) meta.subjectId = subjects.value[0]?.id ?? 0
    }
  } catch {
    ui.notify('間違いノートが見つかりません')
    router.replace({ name: 'mistakes', query: listQuery() })
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch([categoriesReady, () => meta.deckId], ([ok]) => {
  if (ok) localStorage.setItem('sm_mn_cat', JSON.stringify({ subjectId: meta.subjectId, majorId: meta.majorId, midId: meta.midId, deckId: meta.deckId }))
})

/** デッキの選択肢で「＋ 新しいデッキ」を選んだら名前の入力欄を出す */
function onDeckPick(e: Event) {
  const v = Number((e.target as HTMLSelectElement).value)
  if (v === -1) {
    meta.deckId = 0
    creatingDeck.value = true
  }
}
async function createDeck() {
  const name = newDeckName.value.trim()
  if (!name) return
  try {
    const d = await mistakeApi.createDeck({ name })
    decks.value = [...decks.value, d]
    meta.deckId = d.id
    newDeckName.value = ''
    creatingDeck.value = false
    ui.notify(`デッキ「${d.name}」を作りました`)
  } catch (e) {
    ui.notify(errorMessage(e, 'デッキの作成に失敗しました'))
  }
}

function metaPayload() {
  return {
    subjectId: meta.subjectId || null,
    majorId: isOther.value ? null : meta.majorId || null,
    midId: isOther.value ? null : meta.midId || null,
    studyItemId: isOther.value ? null : meta.studyItemId || null,
    resourceBookId: meta.resourceBookId || null,
    deckId: meta.deckId || null,
    title: meta.title.trim() || null,
    notedOn: meta.notedOn,
    mastery: meta.mastery || null,
  }
}

// ---- 自動保存（登録後の変更を 1.2 秒まとめて保存） ----
let timer: number | undefined
let saveSeq = 0
function scheduleSave() {
  if (!note.value) return
  saveState.value = 'dirty'
  window.clearTimeout(timer)
  timer = window.setTimeout(saveNow, 1200)
}
async function saveNow() {
  if (!note.value) return
  if (!categoriesReady.value) {
    saveState.value = 'dirty'
    return // 大分類・中分類を選び直している途中は送らない
  }
  window.clearTimeout(timer)
  const seq = ++saveSeq
  saveState.value = 'saving'
  try {
    const d = await mistakeApi.update(note.value.id, { ...metaPayload(), layout: layout.value })
    if (seq === saveSeq) {
      note.value = { ...d, layout: layout.value }
      saveState.value = 'saved'
    }
  } catch {
    if (seq === saveSeq) {
      saveState.value = 'error'
      ui.notify('保存に失敗しました')
    }
  }
}
watch(meta, () => !loading.value && scheduleSave())
function onLayout(l: MistakeLayout) {
  layout.value = l
  scheduleSave()
}
function onBeforeUnload(e: BeforeUnloadEvent) {
  if (saveState.value === 'dirty' || saveState.value === 'saving') {
    e.preventDefault()
  }
}
onMounted(() => window.addEventListener('beforeunload', onBeforeUnload))
onBeforeUnmount(() => {
  window.removeEventListener('beforeunload', onBeforeUnload)
  document.removeEventListener('paste', onPaste)
  // 画面を離れるときに未保存分があれば送っておく
  if (saveState.value === 'dirty') saveNow()
})

// ---- 画像の登録 ----
const problemInput = ref<HTMLInputElement | null>(null)
const extraInput = ref<HTMLInputElement | null>(null)
const answerInput = ref<HTMLInputElement | null>(null)

/** 対象の問題の写真を登録（初回は保存の開始、2 回目以降は差し替え） */
async function setProblem(file: Blob) {
  if (busy.value) return
  if (!note.value && !categoriesReady.value) {
    ui.notify('先に科目・大分類・中分類を選んでください')
    return
  }
  busy.value = true
  try {
    const { blob, width, height } = await fileToJpeg(file)
    const fit = fitProblem(width, height)
    if (!note.value) {
      const created = await mistakeApi.create(blob, metaPayload(), layout.value)
      const img = created.images.find((i) => i.role === 'problem')
      if (!img) throw new Error('画像の登録に失敗しました')
      registerImageUrl(img.id, blob)
      // 文字の枠は最初から置かず、「文字」で好きな位置に挿入してもらう
      const rest = layout.value.items.filter((i) => i.role !== 'problem')
      const problem: MistakeLayoutItem = { id: newItemId('p'), type: 'image', imageId: img.id, role: 'problem', ...fit }
      const next: MistakeLayout = { items: [problem, ...rest], ink: layout.value.ink }
      await mistakeApi.update(created.id, { layout: next })
      ui.notify('問題を登録しました。以後の変更は自動で保存されます')
      // URL を編集画面に切り替える（保存済みの内容を読み直す）
      router.replace({ name: 'mistake-edit', params: { id: created.id }, query: listQuery() })
      return
    }
    const img = await mistakeApi.addImage(note.value.id, blob, 'problem')
    registerImageUrl(img.id, blob)
    urls[img.id] = await imageObjectUrl(img.id)
    const old = layout.value.items.find((i) => i.role === 'problem')
    if (old?.imageId) forgetImageUrl(old.imageId)
    const problem: MistakeLayoutItem = { id: old?.id ?? newItemId('p'), type: 'image', imageId: img.id, role: 'problem', ...fit }
    note.value.images = [...note.value.images.filter((i) => i.role !== 'problem'), img]
    onLayout({ items: [problem, ...layout.value.items.filter((i) => i.role !== 'problem')], ink: layout.value.ink })
    ui.notify('問題の写真を差し替えました')
  } catch (e) {
    ui.notify(errorMessage(e, '画像の登録に失敗しました'))
  } finally {
    busy.value = false
  }
}

/** 説明用の画像を追加 */
async function addExtra(file: Blob) {
  if (busy.value) return
  if (!note.value) {
    ui.notify('先に対象の問題の写真を登録してください')
    return
  }
  busy.value = true
  try {
    const { blob, width, height } = await fileToJpeg(file, 1600)
    const img = await mistakeApi.addImage(note.value.id, blob, 'extra')
    registerImageUrl(img.id, blob)
    urls[img.id] = await imageObjectUrl(img.id)
    note.value.images = [...note.value.images, img]
    const problem = layout.value.items.find((i) => i.role === 'problem')
    const item: MistakeLayoutItem = { id: newItemId('i'), type: 'image', imageId: img.id, ...fitExtra(width, height, problem ? problem.y + problem.h : bottomOf(layout.value.items)) }
    onLayout({ items: [...layout.value.items, item], ink: layout.value.ink })
  } catch (e) {
    ui.notify(errorMessage(e, '画像の追加に失敗しました'))
  } finally {
    busy.value = false
  }
}

/** 解答の画像を登録（2 回目以降は差し替え。枠の位置・大きさは前の解答の画像のまま）。問題解答モードの「解答を表示」に使う */
async function setAnswer(file: Blob) {
  if (busy.value) return
  if (!note.value) {
    ui.notify('先に対象の問題の写真を登録してください')
    return
  }
  busy.value = true
  try {
    const { blob, width, height } = await fileToJpeg(file, 1600)
    const img = await mistakeApi.addImage(note.value.id, blob, 'answer')
    registerImageUrl(img.id, blob)
    urls[img.id] = await imageObjectUrl(img.id)
    const old = layout.value.items.find((i) => i.role === 'answer')
    if (old?.imageId) forgetImageUrl(old.imageId)
    note.value.images = [...note.value.images.filter((i) => i.role !== 'answer'), img]
    const problem = layout.value.items.find((i) => i.role === 'problem')
    const box = old ? { x: old.x, y: old.y, w: old.w, h: Math.round((old.w * height) / Math.max(1, width)) } : fitExtra(width, height, problem ? problem.y + problem.h : bottomOf(layout.value.items))
    const item: MistakeLayoutItem = { id: old?.id ?? newItemId('a'), type: 'image', imageId: img.id, role: 'answer', ...box }
    const rest = layout.value.items.filter((i) => i.role !== 'answer')
    onLayout({ items: old ? layout.value.items.map((i) => (i.id === old.id ? item : i)) : [...rest, item], ink: layout.value.ink })
    ui.notify(old ? '解答の画像を差し替えました' : '解答の画像を登録しました')
  } catch (e) {
    ui.notify(errorMessage(e, '画像の登録に失敗しました'))
  } finally {
    busy.value = false
  }
}

/** 説明用の画像を解答の画像にする（前の解答の画像は説明用になる） */
async function makeAnswer(imageId: number) {
  if (!note.value || busy.value) return
  busy.value = true
  try {
    const images = await mistakeApi.setImageRole(imageId, 'answer')
    note.value.images = images
    onLayout({
      items: layout.value.items.map((it) => {
        if (it.type !== 'image') return it
        if (it.imageId === imageId) return { ...it, role: 'answer' as const }
        if (it.role === 'answer') {
          const { role: _r, ...rest } = it
          return rest
        }
        return it
      }),
      ink: layout.value.ink,
    })
    ui.notify('この画像を解答にしました')
  } catch (e) {
    ui.notify(errorMessage(e, '変更に失敗しました'))
  } finally {
    busy.value = false
  }
}

/** 説明用の画像を対象の問題の写真にする（位置・大きさはそのまま。前の問題の写真は説明用になる） */
async function makeProblem(imageId: number) {
  if (!note.value || busy.value) return
  busy.value = true
  try {
    const images = await mistakeApi.setImageRole(imageId, 'problem')
    note.value.images = images
    onLayout({
      items: layout.value.items.map((it) => {
        if (it.type !== 'image') return it
        if (it.imageId === imageId) return { ...it, role: 'problem' as const }
        if (it.role === 'problem') {
          const { role: _r, ...rest } = it
          return rest
        }
        return it
      }),
      ink: layout.value.ink,
    })
    ui.notify('この画像を対象の問題にしました')
  } catch (e) {
    ui.notify(errorMessage(e, '変更に失敗しました'))
  } finally {
    busy.value = false
  }
}

async function removeImage(imageId: number) {
  try {
    await mistakeApi.removeImage(imageId)
    forgetImageUrl(imageId)
    if (note.value) note.value.images = note.value.images.filter((i) => i.id !== imageId)
  } catch {
    ui.notify('画像の削除に失敗しました')
  }
}

function onFile(e: Event, kind: 'problem' | 'extra' | 'answer') {
  const input = e.target as HTMLInputElement
  const f = input.files?.[0]
  input.value = ''
  if (!f) return
  if (kind === 'problem') setProblem(f)
  else if (kind === 'answer') setAnswer(f)
  else addExtra(f)
}
/** タッチ端末で、カメラではなく写真ライブラリから対象の問題を選ぶ */
function pickProblemFromLibrary() {
  const el = document.createElement('input')
  el.type = 'file'
  el.accept = 'image/*'
  el.onchange = (ev) => onFile(ev, 'problem')
  el.click()
}
function onPaste(e: ClipboardEvent) {
  const items = Array.from(e.clipboardData?.items ?? [])
  const it = items.find((x) => x.type.startsWith('image/'))
  const f = it?.getAsFile()
  if (!f) return
  e.preventDefault()
  if (!hasProblem.value) setProblem(f)
  else addExtra(f)
}
/** 「貼り付け」ボタン: クリップボードの画像を登録する（iPad・iPhone は Ctrl+V が使えないのでこれで。PC でも使える）。
 *  iOS では初回に「ペースト」の許可が出るので、ボタンの操作の中ですぐ読む */
async function pasteFromClipboard() {
  if (busy.value) return
  if (!navigator.clipboard?.read) {
    ui.notify('この端末のブラウザはクリップボードの読み取りに対応していません')
    return
  }
  let items: ClipboardItem[]
  try {
    items = await navigator.clipboard.read()
  } catch {
    ui.notify('貼り付けが許可されませんでした。画像をコピーしてからもう一度お試しください')
    return
  }
  for (const item of items) {
    const type = item.types.find((t) => t.startsWith('image/'))
    if (!type) continue
    try {
      const blob = await item.getType(type)
      if (!hasProblem.value) await setProblem(blob)
      else await addExtra(blob)
    } catch (e) {
      ui.notify(errorMessage(e, '画像の読み取りに失敗しました'))
    }
    return
  }
  ui.notify('クリップボードに画像がありません')
}
function onDrop(e: DragEvent) {
  e.preventDefault()
  const f = Array.from(e.dataTransfer?.files ?? []).find((x) => x.type.startsWith('image/'))
  if (!f) return
  if (!hasProblem.value) setProblem(f)
  else addExtra(f)
}
onMounted(() => document.addEventListener('paste', onPaste))

function errorMessage(e: unknown, fallback: string): string {
  const r = (e as { response?: { data?: { message?: string } } })?.response
  return r?.data?.message || (e instanceof Error && e.message) || fallback
}

// ---- 全画面（編集画面は画面全体に表示） ----
// 科目などの欄は、写真を登録するまで（新規）は表示、それ以外は畳んでキャンバスを最大にする
const showMeta = ref(true)
/** 道具（MistakeCanvas が Teleport で出す）の置き場所: ヘッダーの中央 */
const toolsEl = ref<HTMLElement | null>(null)

// iPad: ダブルタップで画面が拡大されない・書いている最中に UI の文字が選択されない・手のひらのタッチを無視する（CSS に加えての保険）
const root = ref<HTMLElement | null>(null)
const unblock: (() => void)[] = []
onMounted(() => {
  if (!root.value) return
  unblock.push(blockUiTextSelection(root.value))
  if (isTouch) unblock.push(blockDoubleTapZoom(root.value), installInkTouchGuard(root.value))
})
onBeforeUnmount(() => unblock.forEach((f) => f()))

</script>

<template>
  <div ref="root" class="ed ui-fullscreen">
    <div v-if="loading" class="hint" style="text-align: center; margin: 40px">読み込み中…</div>
    <template v-else>
      <!-- ヘッダー: 左端に一覧、中央に道具（MistakeCanvas が Teleport で出す。はみ出す分は横スクロール）、右端に項目の表示切替 -->
      <div class="top">
        <button class="back" @click="router.push({ name: 'mistakes', query: listQuery() })">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7" /></svg>一覧
        </button>
        <div ref="toolsEl" class="tools-slot"></div>
        <button class="btn-ghost" :title="showMeta ? '科目・タイトルなどの欄を隠してキャンバスを広くする' : '科目・タイトルなどの欄を表示する'" @click="showMeta = !showMeta">{{ showMeta ? '項目を隠す' : '項目を表示' }}</button>
      </div>

      <!-- 科目・分野・タイトルなど -->
      <div v-show="showMeta" class="meta card">
        <label class="fld">
          <span>科目<b class="req">必須</b></span>
          <select v-model.number="meta.subjectId" :style="{ color: subjectColor, fontWeight: subjectColor ? 700 : undefined }">
            <option :value="0">選択してください</option>
            <option v-for="s in subjects" :key="s.id" :value="s.id">{{ s.name }}</option>
          </select>
        </label>
        <template v-if="!isOther">
          <label class="fld">
            <span>大分類<b class="req">必須</b></span>
            <select v-model.number="meta.majorId" :class="{ empty: !meta.majorId }">
              <option :value="0">選択してください</option>
              <option v-for="m in majors" :key="m.id" :value="m.id">{{ m.name }}</option>
            </select>
          </label>
          <label class="fld">
            <span>中分類<b class="req">必須</b></span>
            <select v-model.number="meta.midId" :class="{ empty: !meta.midId }" :disabled="!meta.majorId">
              <option :value="0">選択してください</option>
              <option v-for="m in mids" :key="m.id" :value="m.id">{{ m.name }}</option>
            </select>
          </label>
          <label class="fld">
            <span>小分類（任意）</span>
            <select v-model.number="meta.studyItemId" :disabled="!meta.midId">
              <option :value="0">指定しない</option>
              <option v-for="s in subs" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
          </label>
        </template>
        <span v-else class="fld other-note"><span>分類</span><em>「その他」は分類を持たず、本棚ではデッキ別にだけ表示されます</em></span>
        <label class="fld">
          <span>デッキ（本棚の本・任意）</span>
          <select v-model.number="meta.deckId" @change="onDeckPick">
            <option :value="0">指定しない</option>
            <option v-for="d in decks" :key="d.id" :value="d.id">{{ d.name }}</option>
            <option :value="-1">＋ 新しいデッキ…</option>
          </select>
        </label>
        <label v-if="creatingDeck" class="fld">
          <span>新しいデッキの名前</span>
          <span class="deck-new">
            <input v-model="newDeckName" placeholder="例: 数学 定期テスト対策" @keydown.enter.prevent="createDeck" />
            <button class="btn-dark" :disabled="!newDeckName.trim()" @click="createDeck">作成</button>
            <button class="btn-ghost" @click="creatingDeck = false">取消</button>
          </span>
        </label>
        <label class="fld grow">
          <span>タイトル（任意）</span>
          <input v-model="meta.title" placeholder="例: 例題12 判別式の利用" />
        </label>
        <label class="fld grow">
          <span>出典（個別学習一覧データ・任意）</span>
          <select v-model.number="meta.resourceBookId">
            <option :value="0">指定しない</option>
            <optgroup v-for="g in bookGroups" :key="g.type" :label="g.type">
              <option v-for="b in g.books" :key="b.id" :value="b.id">{{ b.title }}</option>
            </optgroup>
          </select>
        </label>
        <label class="fld">
          <span>日付</span>
          <input v-model="meta.notedOn" type="date" />
        </label>
        <label class="fld">
          <span>定着度</span>
          <select v-model="meta.mastery" :style="{ color: masteryInfo(meta.mastery || null).color, fontWeight: meta.mastery ? 700 : undefined }">
            <option value="">未設定</option>
            <option v-for="m in MASTERIES" :key="m.key" :value="m.key">{{ m.label }}</option>
          </select>
        </label>
      </div>

      <input ref="problemInput" type="file" accept="image/*" :capture="isTouch ? 'environment' : undefined" hidden @change="onFile($event, 'problem')" />
      <input ref="extraInput" type="file" accept="image/*" hidden @change="onFile($event, 'extra')" />
      <input ref="answerInput" type="file" accept="image/*" hidden @change="onFile($event, 'answer')" />
      <!-- 画像の登録（項目の欄と一緒に表示。キャンバス左の道具からも同じ操作ができる） -->
      <div v-show="showMeta" class="imgbar">
        <span class="imgbar-label">対象の問題の写真<span v-if="!hasProblem" style="color: #cf5563">（必須）</span></span>
        <span v-if="!note && !categoriesReady" class="paste-hint" style="color: #cf5563">先に科目・大分類・中分類を選んでください</span>
        <button class="btn-dark" :disabled="busy || (!note && !categoriesReady)" @click="problemInput?.click()">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 8h3l2-3h6l2 3h3v11H4z" /><circle cx="12" cy="13" r="3.2" /></svg>
          {{ isTouch ? (hasProblem ? '撮り直す' : '撮影する') : hasProblem ? '画像を差し替え' : '画像を選ぶ' }}
        </button>
        <button v-if="isTouch" class="btn-ghost" :disabled="busy || (!note && !categoriesReady)" @click="pickProblemFromLibrary">写真から選ぶ</button>
        <span class="sep"></span>
        <button class="btn-ghost" :disabled="busy || !hasProblem" :title="hasAnswer ? '解答の画像を差し替える（問題解答モードで「解答を表示」に使います）' : '解答の画像を登録する（問題解答モードで「解答を表示」に使います）'" @click="answerInput?.click()">{{ hasAnswer ? '解答の画像を差し替え' : '＋ 解答の画像' }}</button>
        <button class="btn-ghost" :disabled="busy || !hasProblem" @click="extraInput?.click()">＋ 説明用の画像を追加</button>
        <button class="btn-ghost" :disabled="busy || (!hasProblem && !note && !categoriesReady)" title="コピーした画像を登録（最初は対象の問題の写真、以降は説明用の画像）" @click="pasteFromClipboard">貼り付け</button>
        <span class="paste-hint">{{ isTouch ? 'コピーした画像は「貼り付け」で登録できます' : '画像をコピーして「貼り付け」か Ctrl+V、またはページへドラッグ＆ドロップでも登録できます' }}</span>
        <span v-if="busy" class="paste-hint">画像を処理中…</span>
      </div>

      <div class="canvas-wrap" @dragover.prevent @drop="onDrop">
        <MistakeCanvas
          :layout="layout"
          :urls="urls"
          :has-problem="hasProblem"
          :busy="busy"
          :can-add-problem="!!note || categoriesReady"
          :toolbar-to="toolsEl"
          @update:layout="onLayout"
          @remove-image="removeImage"
          @request-problem="problemInput?.click()"
          @request-extra="extraInput?.click()"
          @request-answer="answerInput?.click()"
          @request-paste="pasteFromClipboard"
          @make-problem="makeProblem"
          @make-answer="makeAnswer"
        />
      </div>
    </template>
  </div>
</template>

<style scoped>
/* 編集画面は画面全体に表示（ナビやページの余白を使わずキャンバスを広く取る） */
.ed {
  position: fixed;
  inset: 0;
  z-index: 150;
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: calc(6px + env(safe-area-inset-top)) max(8px, env(safe-area-inset-right)) max(6px, env(safe-area-inset-bottom)) max(8px, env(safe-area-inset-left));
  background: var(--bg);
  overflow: hidden;
  /* iPad: 長押しで文字が選択されたりメニューが出たりしない・ダブルタップで拡大しない（入力欄は除く） */
  -webkit-user-select: none;
  user-select: none;
  -webkit-touch-callout: none;
  touch-action: manipulation;
}
.ed :is(input, textarea) {
  -webkit-user-select: text;
  user-select: text;
}
.canvas-wrap {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}
.canvas-wrap > :deep(.mc) {
  flex: 1;
  min-height: 0;
}
.top {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
  min-height: 48px;
}
/* 道具の置き場所（中身は MistakeCanvas が出す。横スクロールは中身側） */
.tools-slot {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
}
.top > .back,
.top > .btn-ghost {
  flex-shrink: 0;
  white-space: nowrap;
}
/* スマホ: 道具は幅が足りず「文字」などが右に隠れるため、1 行目は「一覧」と「項目」、道具はその下に幅いっぱいで出す（ユーザー指摘 2026-12-07） */
@media (max-width: 640px) {
  .top {
    flex-wrap: wrap;
    justify-content: space-between;
    row-gap: 4px;
  }
  .tools-slot {
    order: 3;
    flex: 1 1 100%;
  }
}
.back {
  display: flex;
  align-items: center;
  gap: 2px;
  padding: 7px 10px 7px 6px;
  border: 1px solid #e3e6ea;
  border-radius: 9px;
  background: #fff;
  color: var(--mut);
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
}
.meta {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 12px;
  padding: 8px 14px;
  flex-shrink: 0;
}
.fld {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 140px;
}
.fld.grow {
  flex: 1;
  min-width: 180px;
}
.fld span {
  font-size: 11.5px;
  color: var(--mut);
  font-weight: 500;
}
.fld input,
.fld select {
  padding: 8px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 9px;
  font-size: 13px;
  outline: none;
  background: #fff;
}
.fld input:focus,
.fld select:focus {
  border-color: #b9c2f2;
}
.fld select.empty {
  border-color: #f0b8be;
  background: #fdf3f4;
}
.fld select:disabled {
  opacity: 0.5;
}
.other-note em {
  font-style: normal;
  font-size: 12px;
  color: var(--faint);
  padding: 9px 0;
}
.deck-new {
  display: flex;
  gap: 6px;
  align-items: center;
}
.deck-new input {
  min-width: 180px;
}
.req {
  margin-left: 5px;
  font-size: 10px;
  font-weight: 700;
  color: #cf5563;
}
.imgbar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  flex-shrink: 0;
}
.imgbar-label {
  font-size: 12.5px;
  font-weight: 700;
  color: var(--mut);
}
.sep {
  width: 1px;
  height: 22px;
  background: #e3e6ea;
  margin: 0 4px;
}
.paste-hint {
  font-size: 11.5px;
  color: var(--faint);
}
.btn-dark {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border: none;
  border-radius: 9px;
  background: #1c2024;
  color: #fff;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
}
.btn-dark:disabled {
  opacity: 0.4;
  cursor: default;
}
.btn-ghost {
  padding: 8px 14px;
  border: 1px solid #e3e6ea;
  border-radius: 9px;
  background: #fff;
  cursor: pointer;
  font-size: 12.5px;
  font-weight: 600;
  color: var(--mut);
}
.btn-ghost:disabled {
  opacity: 0.4;
  cursor: default;
}
.hint {
  background: #f8f9fb;
  border: 1px dashed #d8dce1;
  border-radius: 14px;
  padding: 18px;
  font-size: 12.5px;
  color: var(--faint);
}
</style>
