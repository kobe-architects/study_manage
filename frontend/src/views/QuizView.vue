<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { examplesOf } from '@/lib/vocabExamples'
import { useRouter } from 'vue-router'
import { leastAnsweredFirst, shuffle, speak, type OrderMode } from '@/lib/design'
import { playResultSound } from '@/lib/sound'
import SeToggle from '@/components/SeToggle.vue'
import { openVocabCheckSheet } from '@/lib/vocabSheet'
import { useAuthStore } from '@/stores/auth'
import { useVocabularyStore } from '@/stores/vocabulary'
import { useUiStore } from '@/stores/ui'
import type {
  PrintTestFormat,
  PrintTestType,
  QuizSettings,
  QuizType,
  Vocabulary,
  VocabularyLabel,
} from '@/types'
import FlashcardPlayer from '@/components/FlashcardPlayer.vue'
import HelpTip from '@/components/HelpTip.vue'
import VocabResourceSwitch from '@/components/VocabResourceSwitch.vue'
import TestSheetPrint from '@/components/TestSheetPrint.vue'
import QuizFullscreen from '@/components/QuizFullscreen.vue'
import SessionHistory from '@/components/SessionHistory.vue'
import AuthImage from '@/components/AuthImage.vue'
import VocabExplainModal from '@/components/VocabExplainModal.vue'
import { appConfirm } from '@/lib/dialog'
import { sessionsApi } from '@/api/sessions'
import { QuestionTimer } from '@/lib/quizTimer'

const router = useRouter()
const vocab = useVocabularyStore()
const ui = useUiStore()
const auth = useAuthStore()

type Phase = 'home' | 'quiz' | 'results' | 'flash'
const phase = ref<Phase>('home')

// ---- settings state ----
const secSel = ref<Record<number, boolean>>({})
const impSel = ref<number[]>([]) // 重要度絞り込み（空=全件）
const labelSel = ref<VocabularyLabel[]>([]) // ラベル絞り込み（空=全件）
const quizType = ref<QuizType>('choice')
/** 出題順: ランダム（既定。ユーザー指示 2026-12-02）／順番／少ない順（回答数の少ない単語から。同数はランダム。選定はサーバー。ユーザー指示 2026-12-07） */
const orderMode = ref<OrderMode>('random')
const ordered = computed(() => orderMode.value === 'ordered')
/** 単語の回答数（正解＋不正解） */
const answersOf = (w: Vocabulary) => (w.learningStat?.correctCount ?? 0) + (w.learningStat?.incorrectCount ?? 0)
const count = ref(10)
const incorrectOnly = ref(false)
const wq = ref('')
const wSec = ref<'all' | number>('all')

const labelChoices: { v: VocabularyLabel; t: string }[] = [
  { v: 'easy', t: '易' },
  { v: 'normal', t: '普' },
  { v: 'hard', t: '難' },
]
const impChoices: { v: number; t: string }[] = [
  { v: 0, t: '無印' },
  { v: 1, t: '★' },
  { v: 2, t: '★★' },
]
function toggleImp(v: number) {
  impSel.value = impSel.value.includes(v) ? impSel.value.filter((x) => x !== v) : [...impSel.value, v]
}
function toggleLabel(v: VocabularyLabel) {
  labelSel.value = labelSel.value.includes(v)
    ? labelSel.value.filter((x) => x !== v)
    : [...labelSel.value, v]
}

// ---- print (小テスト) ----
const printOpen = ref(false)
const printType = ref<PrintTestType>('meaning')
const printFormat = ref<PrintTestFormat>('free')
/** 小テスト印刷の番号範囲指定（単語帳の通し番号 No.）。指定時はセクション選択より優先 */
const printRange = reactive<{ from: number | null; to: number | null }>({ from: null, to: null })
const rangeActive = computed(() => {
  const f = Number(printRange.from)
  const t = Number(printRange.to)
  return Number.isInteger(f) && Number.isInteger(t) && f >= 1 && t >= f
})
function clearRange() {
  printRange.from = null
  printRange.to = null
}
// 番号範囲を指定したら、その語数（差分）を問題数に自動設定する
watch(
  () => [printRange.from, printRange.to],
  () => {
    if (rangeActive.value) count.value = Number(printRange.to) - Number(printRange.from) + 1
  },
)
const printWords = computed(() => {
  // vocab.items はセクション順・並び順で取得されるため、配列位置 = 単語帳の通し番号
  const base = rangeActive.value
    ? vocab.items.slice(Number(printRange.from) - 1, Number(printRange.to))
    : vocab.items.filter((w) => secSel.value[w.sectionId])
  return base.filter(
    (w) =>
      (!impSel.value.length || impSel.value.includes(w.importance)) &&
      (!labelSel.value.length || labelSel.value.includes(w.label)),
  )
})
// 小テストの出題：クイズ設定（セクション/番号範囲/重要度/ラベル/出題順/問題数）を反映
const printSelection = computed(() => {
  const base = printWords.value.slice()
  const ordered2 = ordered.value
    ? [...base].sort((a, b) => a.sectionId - b.sectionId || a.sortOrder - b.sortOrder)
    : orderMode.value === 'least'
      ? leastAnsweredFirst(base, answersOf)
      : shuffle(base)
  return wantCount.value > 0 ? ordered2.slice(0, wantCount.value) : ordered2
})
/** フラッシュカードの単語（少ない順なら回答数の少ない単語から。ランダムはプレーヤー側で混ぜる） */
const flashWords = computed(() => (orderMode.value === 'least' ? leastAnsweredFirst(printWords.value, answersOf) : printWords.value))
function openPrint() {
  if (!printWords.value.length) {
    ui.notify('対象の単語がありません')
    return
  }
  printOpen.value = true
}

// ---- チェックシート（解いた日を単語ごとに一覧。選択中のセクション／番号範囲、未選択なら全単語） ----
const sheetBusy = ref(false)
async function openSheet() {
  if (sheetBusy.value || !resourceId.value) return
  sheetBusy.value = true
  try {
    const marks = await vocab.fetchChecksheet(resourceId.value)
    const targets = printWords.value.length ? new Set(printWords.value.map((w) => w.id)) : null
    const d = new Date()
    const ok = openVocabCheckSheet(
      vocab.resource?.name ?? '英単語',
      sections.value,
      vocab.items,
      targets,
      marks,
      auth.user?.name ?? '',
      `${d.getFullYear()}/${d.getMonth() + 1}/${d.getDate()}`,
    )
    if (!ok) ui.notify('ポップアップがブロックされました。ブラウザ設定で許可してください。')
  } catch {
    ui.notify('チェックシートの作成に失敗しました')
  } finally {
    sheetBusy.value = false
  }
}

const resourceId = computed(() => vocab.resource?.id ?? 0)
const sections = computed(() => vocab.resource?.sections ?? [])
/** セクション名「Part 1 / Week 1（1〜40）」の「/」より前でグループ化（Part ごと一括選択用） */
const secGroups = computed(() => {
  const m = new Map<string, number[]>()
  for (const s of sections.value) {
    if (!s.name.includes(' / ')) continue
    const key = s.name.split(' / ')[0]!
    if (!m.has(key)) m.set(key, [])
    m.get(key)!.push(s.id)
  }
  return Array.from(m.entries()).map(([name, ids]) => ({ name, ids }))
})
function toggleSecGroup(ids: number[]) {
  const all = ids.every((id) => secSel.value[id])
  const next = { ...secSel.value }
  ids.forEach((id) => (next[id] = !all))
  secSel.value = next
}
// ---- 出題セクションの保持（単語帳ごとに最後の選択を localStorage に記憶。デフォルトは全解除） ----
const SEC_KEY = (rid: number) => `sm_quiz_secsel_${rid}`
function loadSecSel() {
  let saved: number[] = []
  try {
    const raw = localStorage.getItem(SEC_KEY(resourceId.value))
    if (raw) saved = JSON.parse(raw)
  } catch {
    saved = []
  }
  const savedSet = new Set(Array.isArray(saved) ? saved : [])
  const sel: Record<number, boolean> = {}
  sections.value.forEach((s) => (sel[s.id] = savedSet.has(s.id)))
  secSel.value = sel
}
watch(
  secSel,
  () => {
    if (!resourceId.value) return
    try {
      const ids = sections.value.filter((s) => secSel.value[s.id]).map((s) => s.id)
      localStorage.setItem(SEC_KEY(resourceId.value), JSON.stringify(ids))
    } catch {
      // 保存できない環境では単に記憶しない
    }
  },
  { deep: true },
)

/** 単語帳を切り替えたら、その単語帳で最後に選択していたセクションを復元する */
function onResourceChange() {
  loadSecSel()
  wSec.value = 'all'
  clearRange()
}

onMounted(async () => {
  window.addEventListener('keydown', onQuizKey)
  if (!vocab.resource) await vocab.fetchResources()
  if (resourceId.value) {
    await Promise.all([vocab.fetchByResource(resourceId.value), vocab.fetchStats(resourceId.value)])
  }
  // 前回選択していたセクションを復元（初回は全解除）
  loadSecSel()
  // resumed quiz (e.g. from review)
  if (vocab.quizQuestions.length && !vocab.isQuizComplete) {
    quizType.value = vocab.quizType
    phase.value = 'quiz'
    primeDisplay()
  }
})

// ---- stats ----
const stats = computed(
  () => vocab.stats ?? { totalWords: 0, masteredCount: 0, learningCount: 0, newCount: 0, overallAccuracy: 0, dueForReview: 0, reviewDue: 0 },
)

// ---- 解答時間の計測と、1 回の出題（セッション）の記録 ----
const timer = new QuestionTimer()
const sessionId = ref<number | null>(null)
const history = ref<InstanceType<typeof SessionHistory> | null>(null)
const reviewMode = ref(false)
async function startSession(mode: string) {
  sessionId.value = null
  if (!resourceId.value) return
  try {
    const s = await sessionsApi.start({ kind: 'vocab', refId: resourceId.value, mode })
    sessionId.value = s.id
  } catch {
    sessionId.value = null
  }
}
function finishSession() {
  const id = sessionId.value
  sessionId.value = null
  if (id) sessionsApi.finish(id).then(() => history.value?.reload()).catch(() => {})
}
/** 今日の復習（忘却曲線で期限が来ている単語を期限の古い順に全部） */
async function startReview() {
  if (!resourceId.value) return
  const n = await vocab.startQuiz(resourceId.value, { sectionIds: [], quizType: quizType.value, count: 0, due: true })
  if (!n) {
    ui.notify('復習期限の単語はありません')
    return
  }
  session.value = null
  everIncorrect.value = []
  reviewMode.value = true
  phase.value = 'quiz'
  primeDisplay()
  startSession('review')
}
function fmtSec(ms: number | null | undefined): string {
  if (ms === null || ms === undefined) return '—'
  return ms < 10000 ? `${(ms / 1000).toFixed(1)}秒` : `${Math.round(ms / 1000)}秒`
}
const avgMs = computed(() => {
  const v = vocab.quizResults.filter((r) => r && r.elapsedMs !== undefined).map((r) => r.elapsedMs!)
  return v.length ? Math.round(v.reduce((a, b) => a + b, 0) / v.length) : null
})

const selCount = computed(() => printWords.value.length)
// 問題数の自由入力を正規化（空欄・不正値・0以下は「全件」扱い）
const wantCount = computed(() => {
  const n = Number(count.value)
  return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0
})
const secModalOpen = ref(false)
const selectedSecCount = computed(() => sections.value.filter((s) => secSel.value[s.id]).length)

// ---- word list ----
const labelMap: Record<VocabularyLabel, { t: string; bg: string; fg: string }> = {
  easy: { t: '易', bg: '#e9f5ee', fg: '#2e9d62' },
  normal: { t: '普', bg: '#eef1f6', fg: '#5b6b8c' },
  hard: { t: '難', bg: '#fdeef0', fg: '#cf5563' },
}
const profMap = { high: { t: '高', c: '#2e9d62' }, medium: { t: '中', c: '#d98a2b' }, low: { t: '低', c: '#cf5563' } }

function statusOf(w: Vocabulary): { t: string; c: string } {
  const st = w.learningStat
  if (!st) return { t: '新規', c: '#9aa1ab' }
  if (st.repetitionCount >= 3 && st.intervalDays >= 7) return { t: '習得', c: '#2e9d62' }
  return { t: '学習中', c: '#3b50cc' }
}

const wordRows = computed(() => {
  const term = wq.value.trim().toLowerCase()
  return vocab.items
    .map((w, i) => ({ w, no: i + 1 })) // 配列位置 = 単語帳の通し番号（「番号で指定」と同じ No.）
    .filter(({ w }) => (wSec.value === 'all' || w.sectionId === wSec.value) && (!term || (w.word + w.meaning).toLowerCase().includes(term)))
    .slice(0, 60)
    .map(({ w, no }) => {
      const prof = w.proficiency
      const sm = statusOf(w)
      return {
        id: w.id,
        no,
        word: w.word,
        meaning: w.meaning,
        pos: w.partOfSpeech ?? '',
        stars: '★'.repeat(w.importance) || '–',
        prof: prof ? profMap[prof].t : '—',
        profColor: prof ? profMap[prof].c : '#cdd2d9',
        status: sm.t,
        statusColor: sm.c,
      }
    })
})

const wSecOptions = computed(() => [{ val: 'all' as const, label: '全セクション' }, ...sections.value.map((s) => ({ val: s.id, label: s.name }))])

// ---- quiz running ----
const displayed = ref<{ vocab: Vocabulary; choices?: { meaning: string; isCorrect: boolean }[] } | null>(null)
const revealed = ref(false)
const selected = ref<number | null>(null)
const inputVal = ref('')
const choicesShown = ref(false) // 4択の段階表示
/** 消去法: 選択肢の本文をタップすると取り消し線（もう一度で戻る。記録しない一時的な印）。回答は左の番号ボタン（ユーザー指示 2026-12-02） */
const struck = ref<Set<number>>(new Set())
function toggleStrike(i: number) {
  if (revealed.value) return
  const n = new Set(struck.value)
  if (n.has(i)) n.delete(i)
  else n.add(i)
  struck.value = n
}
const explainOpen = ref(false) // 「解説」モーダル

function primeDisplay() {
  const q = vocab.currentQuestion
  displayed.value = q ? { vocab: q.vocabulary, choices: q.choices } : null
  const ans = vocab.currentAnswer
  revealed.value = !!ans
  selected.value = ans?.selected ?? null
  inputVal.value = ans?.input ?? ''
  choicesShown.value = !!ans // 回答済みなら選択肢を復元表示
  struck.value = new Set()
  explainOpen.value = false
  if (!ans && displayed.value) speak(displayed.value.vocab.word)
  if (!ans) timer.start()
}

// ---- 単語の画像（解答表示で見る・登録する。単語帳管理の画像と同じもの） ----
const imgInput = ref<HTMLInputElement | null>(null)
const imgBusy = ref(false)
const imgOpen = ref(false)
function pickImage() {
  imgInput.value?.click()
}
/** 大きい写真は長辺 1600px の JPEG に縮めてから送る（サーバーの上限 5MB・HEIC などの形式差を吸収） */
async function shrinkImage(file: File): Promise<File> {
  try {
    const url = URL.createObjectURL(file)
    const img = await new Promise<HTMLImageElement>((res, rej) => {
      const im = new Image()
      im.onload = () => res(im)
      im.onerror = rej
      im.src = url
    })
    const max = 1600
    const scale = Math.min(1, max / Math.max(img.naturalWidth, img.naturalHeight))
    if (scale >= 1 && file.size < 1.5 * 1024 * 1024 && /^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
      URL.revokeObjectURL(url)
      return file
    }
    const c = document.createElement('canvas')
    c.width = Math.round(img.naturalWidth * scale)
    c.height = Math.round(img.naturalHeight * scale)
    c.getContext('2d')!.drawImage(img, 0, 0, c.width, c.height)
    URL.revokeObjectURL(url)
    const blob = await new Promise<Blob | null>((r) => c.toBlob(r, 'image/jpeg', 0.86))
    return blob ? new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : file
  } catch {
    return file
  }
}
async function onImagePicked(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file || !displayed.value) return
  const id = displayed.value.vocab.id
  imgBusy.value = true
  try {
    const updated = await vocab.uploadImage(id, await shrinkImage(file))
    // 同じ URL だとブラウザが古い画像を見せるので版を付ける
    const url = updated.imageUrl ? `${updated.imageUrl}${updated.imageUrl.includes('?') ? '&' : '?'}v=${Date.now()}` : null
    vocab.updateQuizVocabulary(id, { imageUrl: url })
    if (displayed.value?.vocab.id === id) displayed.value.vocab.imageUrl = url
    ui.notify('画像を登録しました')
  } catch {
    ui.notify('画像の登録に失敗しました')
  } finally {
    imgBusy.value = false
  }
}
async function removeImage() {
  if (!displayed.value) return
  const id = displayed.value.vocab.id
  if (!(await appConfirm('この単語の画像を削除しますか？', { danger: true, okText: '削除' }))) return
  imgBusy.value = true
  try {
    await vocab.deleteImage(id)
    vocab.updateQuizVocabulary(id, { imageUrl: null })
    if (displayed.value?.vocab.id === id) displayed.value.vocab.imageUrl = null
    imgOpen.value = false
  } catch {
    ui.notify('画像の削除に失敗しました')
  } finally {
    imgBusy.value = false
  }
}

// ---- メモのその場編集 ----
const memoOpen = ref(false)
const memoText = ref('')
function openMemo() {
  if (!displayed.value) return
  memoText.value = displayed.value.vocab.memo ?? ''
  memoOpen.value = true
}
async function saveMemo() {
  if (!displayed.value) return
  const id = displayed.value.vocab.id
  const memo = memoText.value.trim() || null
  await vocab.update(id, { memo })
  vocab.updateQuizVocabulary(id, { memo })
  displayed.value.vocab.memo = memo
  memoOpen.value = false
  ui.notify('メモを更新しました')
}

function settingsObj(extra?: Partial<QuizSettings>): QuizSettings {
  // 番号範囲の指定があればセクション選択より優先（クイズも小テストも同じ対象）
  const sectionIds = rangeActive.value ? [] : sections.value.filter((s) => secSel.value[s.id]).map((s) => s.id)
  return {
    sectionIds,
    range: rangeActive.value ? { from: Number(printRange.from), to: Number(printRange.to) } : undefined,
    quizType: quizType.value,
    count: wantCount.value,
    ordered: ordered.value,
    leastAnswered: orderMode.value === 'least',
    importances: impSel.value.length ? impSel.value : undefined,
    labels: labelSel.value.length ? labelSel.value : undefined,
    ...extra,
  }
}

// ---- 「順番」×問題数指定の連続モード（10問ずつ最後まで進める） ----
const session = ref<{ offset: number; size: number; total: number } | null>(null)
const everIncorrect = ref<Vocabulary[]>([]) // 連続モード中に一度でも誤答した単語（重複なし）

const sessionHasMore = computed(
  () => !!session.value && session.value.offset + session.value.size < session.value.total,
)
// 続けるボタン：今回のラウンドが全問正解（誤答の再挑戦も含めクリア）かつ続きがある場合のみ
const canContinue = computed(
  () => !!session.value && !vocab.incorrectResults.length && sessionHasMore.value,
)
// 連続モード完走：最終バッチまで到達し、誤答もすべて正答済み
const sessionFinished = computed(
  () => !!session.value && !vocab.incorrectResults.length && !sessionHasMore.value,
)
const nextBatchSize = computed(() =>
  session.value
    ? Math.min(session.value.size, session.value.total - (session.value.offset + session.value.size))
    : 0,
)
const sessionRangeEnd = computed(() =>
  session.value ? Math.min(session.value.offset + session.value.size, session.value.total) : 0,
)

async function startQuiz(vocabularyIds?: number[]) {
  const extra: Partial<QuizSettings> = {}
  if (vocabularyIds) extra.vocabularyIds = vocabularyIds
  if (incorrectOnly.value && !vocabularyIds) {
    // 誤答した単語のみ：直近1ヶ月の誤答を対象
    const since = new Date()
    since.setMonth(since.getMonth() - 1)
    const { words } = await vocab.fetchIncorrect(resourceId.value, since.toISOString().slice(0, 10))
    if (!words.length) {
      ui.notify('誤答した単語がありません')
      return
    }
    extra.vocabularyIds = words.map((w) => w.id)
  }
  const n = await vocab.startQuiz(resourceId.value, settingsObj(extra))
  if (!n) {
    ui.notify('対象の単語がありません')
    return
  }
  if (!vocabularyIds) {
    // 新規スタート時のみ連続モードを初期化（誤答再挑戦では維持する）
    if (!incorrectOnly.value && ordered.value && wantCount.value > 0 && wantCount.value < selCount.value) {
      session.value = { offset: 0, size: wantCount.value, total: selCount.value }
    } else {
      session.value = null
    }
    everIncorrect.value = []
  }
  reviewMode.value = false
  phase.value = 'quiz'
  primeDisplay()
  startSession(vocabularyIds ? 'retry' : incorrectOnly.value ? 'incorrect' : quizType.value)
}

async function continueSession() {
  if (!session.value) return
  const next = session.value.offset + session.value.size
  const n = await vocab.startQuiz(resourceId.value, settingsObj({ offset: next }))
  if (!n) {
    ui.notify('続きの単語がありません')
    return
  }
  session.value = { ...session.value, offset: next }
  phase.value = 'quiz'
  primeDisplay()
  startSession(quizType.value)
}

async function startFlash() {
  const sectionIds = sections.value.filter((s) => secSel.value[s.id]).map((s) => s.id)
  if (!sectionIds.length) {
    ui.notify('セクションを選択してください')
    return
  }
  phase.value = 'flash'
}

// quiz interactions
function answerChoice(i: number) {
  if (revealed.value || !displayed.value?.choices) return
  const ok = displayed.value.choices[i].isCorrect
  selected.value = i
  revealed.value = true
  vocab.submitAnswer({ isCorrect: ok, selected: i, elapsedMs: timer.stop() ?? undefined }, sessionId.value)
  playResultSound(ok)
  // 効果音とかぶらないよう少し待ってから発音
  if (!ok) {
    const word = displayed.value.vocab.word
    setTimeout(() => speak(word), 700)
  }
}
function dontKnow() {
  if (revealed.value) return
  selected.value = -1
  revealed.value = true
  const ms = timer.stop() ?? undefined
  vocab.submitAnswer(quizType.value === 'choice' ? { isCorrect: false, selected: -1, elapsedMs: ms } : { isCorrect: false, input: inputVal.value, elapsedMs: ms }, sessionId.value)
  playResultSound(false)
}
function submitInput() {
  if (revealed.value || !displayed.value) return
  const ok = inputVal.value.trim().toLowerCase() === displayed.value.vocab.word.toLowerCase()
  revealed.value = true
  vocab.submitAnswer({ isCorrect: ok, input: inputVal.value, elapsedMs: timer.stop() ?? undefined }, sessionId.value)
  playResultSound(ok)
}
function nextQ() {
  vocab.advanceQuiz()
  if (vocab.isQuizComplete) {
    if (session.value) {
      // 連続モード：このラウンドの誤答を累積（重複なし）
      const seen = new Set(everIncorrect.value.map((w) => w.id))
      for (const w of vocab.incorrectResults) {
        if (!seen.has(w.id)) everIncorrect.value.push(w)
      }
    }
    finishSession()
    phase.value = 'results'
    return
  }
  primeDisplay()
}
function prevQ() {
  vocab.goBackQuiz()
  primeDisplay()
}
async function setProf(p: 'high' | 'medium' | 'low') {
  if (!displayed.value) return
  const id = displayed.value.vocab.id
  await vocab.update(id, { proficiency: p })
  vocab.updateQuizVocabulary(id, { proficiency: p })
  displayed.value.vocab.proficiency = p
  ui.notify('習熟度を更新しました')
}

function exitQuiz() {
  finishSession()
  vocab.resetQuiz()
  session.value = null
  everIncorrect.value = []
  reviewMode.value = false
  phase.value = 'home'
  if (resourceId.value) vocab.fetchStats(resourceId.value)
}
function retryIncorrect() {
  const ids = vocab.incorrectResults.map((w) => w.id)
  startQuiz(ids)
}

// derived display for current question
const examples = computed(() => examplesOf(displayed.value?.vocab))

// セクションID→名称
const sectionNameMap = computed(() => {
  const m: Record<number, string> = {}
  sections.value.forEach((s) => (m[s.id] = s.name))
  return m
})
// 英単語一覧（vocab.items）を単語（小文字）で引ける索引。同語は先頭を採用。
const wordIndex = computed(() => {
  const m: Record<string, Vocabulary> = {}
  for (const v of vocab.items) {
    const key = v.word.trim().toLowerCase()
    if (key && !(key in m)) m[key] = v
  }
  return m
})
// 例文中に登場する単語のうち、英単語一覧に登録されているもの（現在の出題語は除く）
const exampleMatches = computed(() => {
  const w = displayed.value?.vocab
  if (!w || !examples.value.length) return []
  const idx = wordIndex.value
  const seen = new Set<number>()
  const results: {
    id: number
    word: string
    section: string
    meaning: string
    supplement: string | null
  }[] = []
  const tokens = examples.value.map((e) => e.sentence).join(' ').toLowerCase().match(/[a-z']+/g) ?? []
  for (const t of tokens) {
    const hit = idx[t]
    if (hit && hit.id !== w.id && !seen.has(hit.id)) {
      seen.add(hit.id)
      results.push({
        id: hit.id,
        word: hit.word,
        section: sectionNameMap.value[hit.sectionId] ?? '',
        meaning: hit.meaning,
        supplement: hit.meaningSupplement,
      })
    }
  }
  return results
})

const progress = computed(() => {
  const total = vocab.quizQuestions.length
  return total ? Math.round(((vocab.quizIndex + 1) / total) * 100) : 0
})
const score = computed(() => vocab.quizScore)
const resultPct = computed(() => (score.value.total ? Math.round((score.value.correct / score.value.total) * 1000) / 10 : 0))
const resultColor = computed(() => (resultPct.value >= 80 ? '#2e9d62' : resultPct.value >= 50 ? '#d98a2b' : '#cf5563'))
const showResultMeaning = ref(true) // 誤答一覧の意味表示トグル

const curLabel = computed(() => (displayed.value ? labelMap[displayed.value.vocab.label] : labelMap.normal))
const feedback = computed(() => {
  const ans = vocab.currentAnswer
  if (!ans) return { text: '', color: '', bg: '' }
  return ans.isCorrect
    ? ans.unsure
      ? { text: '正解（あいまい）', color: '#2f5fc4', bg: '#e8effb' }
      : { text: '正解！', color: '#1f7a45', bg: '#eaf7ef' }
    : { text: '不正解', color: '#c0444f', bg: '#fdeef0' }
})
/** 正解のときの「あいまい」（自信がない）の付け外し。チェックシートでは青の日付になる */
function toggleUnsure() {
  const ans = vocab.currentAnswer
  if (!ans || !ans.isCorrect) return
  vocab.setUnsure(!ans.unsure)
}

// ---- 全画面出題の下部ボタン（前へ・わからない／解説・解答／次の問題へ） ----
const isLastQ = computed(() => vocab.quizIndex + 1 >= vocab.quizQuestions.length)
const primaryLabel = computed(() => (revealed.value ? (isLastQ.value ? '結果を見る' : '次の問題へ') : quizType.value === 'input' ? '解答' : '次の問題へ'))
const primaryDisabled = computed(() => (revealed.value ? false : quizType.value === 'input' ? !inputVal.value.trim() : true))
function primary() {
  if (revealed.value) nextQ()
  else if (quizType.value === 'input') submitInput()
}
/** キーボード（PC）: 1〜4 で選択（選択肢が隠れていれば表示）、解答後は Enter／→ で次へ、← で前へ、Esc で解説を閉じる */
function onQuizKey(e: KeyboardEvent) {
  if (phase.value !== 'quiz' || !displayed.value) return
  const t = e.target as HTMLElement | null
  if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA')) return
  if (explainOpen.value || memoOpen.value) {
    if (e.key === 'Escape' || (e.key === 'Enter' && !memoOpen.value)) {
      e.preventDefault()
      explainOpen.value = false
    }
    return
  }
  if (e.key === 'ArrowLeft') {
    if (vocab.quizIndex > 0) prevQ()
  } else if (revealed.value && (e.key === 'Enter' || e.key === 'ArrowRight')) {
    e.preventDefault()
    nextQ()
  } else if (!revealed.value && quizType.value === 'choice' && /^[1-5]$/.test(e.key)) {
    if (!choicesShown.value) choicesShown.value = true
    else answerChoice(Number(e.key) - 1)
  }
}
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onQuizKey)
  timer.dispose()
})

function allSec() {
  const sel: Record<number, boolean> = {}
  sections.value.forEach((s) => (sel[s.id] = true))
  secSel.value = sel
}
function clearSec() {
  secSel.value = {}
}
function toggleSec(id: number) {
  secSel.value = { ...secSel.value, [id]: !secSel.value[id] }
}
</script>

<template>
  <div>
    <!-- ============ HOME（出題中は全画面の下に残しておく） ============ -->
    <template v-if="phase === 'home' || phase === 'quiz'">
      <!-- stats -->
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(108px, 1fr)); gap: 12px; margin-bottom: 18px">
        <div class="card vstat"><div class="vstat-l">総単語数</div><div class="dm vstat-n">{{ stats.totalWords }}</div></div>
        <div class="card vstat"><div class="vstat-l">習得</div><div class="dm vstat-n" style="color: #2e9d62">{{ stats.masteredCount }}</div></div>
        <div class="card vstat"><div class="vstat-l">学習中</div><div class="dm vstat-n" style="color: #3b50cc">{{ stats.learningCount }}</div></div>
        <div class="card vstat"><div class="vstat-l">新規</div><div class="dm vstat-n" style="color: #9aa1ab">{{ stats.newCount }}</div></div>
        <div class="card vstat"><div class="vstat-l">正答率</div><div class="dm vstat-n">{{ stats.overallAccuracy }}<span style="font-size: 12px">%</span></div></div>
        <button class="card vstat due" :disabled="!stats.reviewDue" @click="startReview">
          <div class="vstat-l">今日の復習</div>
          <div class="dm vstat-n" style="color: #d98a2b">{{ stats.reviewDue ?? 0 }}</div>
          <div class="due-go">{{ stats.reviewDue ? '始める ›' : '期限なし' }}</div>
        </button>
      </div>

      <div style="display: grid; grid-template-columns: minmax(0, 380px) minmax(0, 1fr); gap: 18px; align-items: start" class="vq-grid">
        <!-- settings -->
        <div class="card" style="padding: 20px">
          <div class="row-between" style="margin-bottom: 2px">
            <div style="font-size: 15px; font-weight: 700">クイズ設定</div>
            <div style="display: flex; gap: 8px">
              <button class="link-btn" @click="router.push({ name: 'vocabulary' })">単語管理</button>
              <button class="link-btn" @click="router.push({ name: 'review' })">復習</button>
            </div>
          </div>
          <div style="margin-bottom: 16px"><VocabResourceSwitch @change="onResourceChange" /></div>

          <div class="lab">出題セクション</div>
          <button class="sec-open" :style="rangeActive ? 'opacity:.5' : ''" @click="secModalOpen = true">
            <span>{{ selectedSecCount === sections.length ? 'すべて' : selectedSecCount === 0 ? '未選択' : selectedSecCount + ' セクション' }}<span style="color: var(--faint); font-weight: 400">（{{ selectedSecCount }}/{{ sections.length }}）</span></span>
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#9aa1ab" stroke-width="2"><path d="M9 6l6 6-6 6" /></svg>
          </button>

          <div class="lab" style="margin-top: 12px">番号で指定（小テスト印刷用・任意）</div>
          <div class="range-row">
            <span style="color: var(--mut)">No.</span>
            <input v-model.number="printRange.from" type="number" inputmode="numeric" min="1" :max="vocab.items.length" class="rng" />
            <span style="color: var(--mut)">〜</span>
            <input v-model.number="printRange.to" type="number" inputmode="numeric" min="1" :max="vocab.items.length" class="rng" />
            <button v-if="printRange.from !== null || printRange.to !== null" class="link-btn" style="color: #9aa1ab" @click="clearRange">クリア</button>
          </div>
          <div v-if="rangeActive" class="range-note">
            No.{{ printRange.from }}〜{{ printRange.to }} の {{ printWords.length }}語がクイズ・小テストの対象になります（セクション選択より優先）。
            出題順「ランダム」でシャッフルされます。
          </div>

          <div style="margin-bottom: 14px">
            <div class="lab">重要度</div>
            <div style="display: flex; gap: 7px; flex-wrap: wrap">
              <button
                v-for="im in impChoices"
                :key="im.v"
                class="chip"
                :style="{
                  border: '1px solid ' + (impSel.includes(im.v) ? '#1c2024' : '#e3e6ea'),
                  background: impSel.includes(im.v) ? '#1c2024' : '#fff',
                  color: impSel.includes(im.v) ? '#fff' : '#6b7280',
                }"
                @click="toggleImp(im.v)"
              >{{ im.t }}</button>
            </div>
          </div>

          <div style="margin-bottom: 14px">
            <div class="lab">ラベル</div>
            <div style="display: flex; gap: 7px; flex-wrap: wrap">
              <button
                v-for="lb in labelChoices"
                :key="lb.v"
                class="chip"
                :style="{
                  border: '1px solid ' + (labelSel.includes(lb.v) ? '#1c2024' : '#e3e6ea'),
                  background: labelSel.includes(lb.v) ? '#1c2024' : '#fff',
                  color: labelSel.includes(lb.v) ? '#fff' : '#6b7280',
                }"
                @click="toggleLabel(lb.v)"
              >{{ lb.t }}</button>
            </div>
          </div>

          <div style="display: flex; flex-wrap: wrap; gap: 12px 14px; margin-bottom: 14px">
            <div style="flex: 1">
              <div class="lab">出題形式</div>
              <div v-seg class="seg2">
                <button :class="{ on: quizType === 'choice' }" @click="quizType = 'choice'">4択</button>
                <button :class="{ on: quizType === 'input' }" @click="quizType = 'input'">入力</button>
              </div>
            </div>
            <!-- 出題順は 3 択（ランダム・順番・少ない順）なので 1 行に -->
            <div style="flex: 1 1 100%">
              <div class="lab">出題順</div>
              <div v-seg class="seg2">
                <button :class="{ on: orderMode === 'random' }" @click="orderMode = 'random'">ランダム</button>
                <button :class="{ on: orderMode === 'ordered' }" @click="orderMode = 'ordered'">順番</button>
                <button :class="{ on: orderMode === 'least' }" title="回答した回数の少ない単語から出題（同じ回数どうしはランダム）" @click="orderMode = 'least'">少ない順</button>
              </div>
            </div>
          </div>

          <div class="row-between" style="margin-bottom: 14px">
            <span style="font-size: 12px; color: var(--mut); font-weight: 500">問題数</span>
            <div style="display: flex; align-items: center; gap: 8px">
              <button class="all-btn" :class="{ on: wantCount === 0 }" @click="count = 0">すべて</button>
              <input v-model.number="count" type="number" inputmode="numeric" min="1" :max="selCount || undefined" class="num-input" @focus="count === 0 && (count = Math.min(10, selCount) || 1)" />
              <span style="font-size: 11px; color: var(--faint)">問</span>
            </div>
          </div>

          <div class="row-between" style="margin-bottom: 18px">
            <div><div style="font-size: 13px; font-weight: 500">誤答した単語のみ</div><div style="font-size: 11px; color: var(--faint)">復習モード</div></div>
            <button class="toggle" :class="{ on: incorrectOnly }" @click="incorrectOnly = !incorrectOnly"><span></span></button>
          </div>

          <SeToggle />

          <div style="display: flex; gap: 10px">
            <button class="start-btn" @click="startQuiz()">クイズ開始（{{ wantCount === 0 ? selCount : Math.min(wantCount, selCount) }}語）</button>
            <button class="fc-btn" title="フラッシュカード" @click="startFlash">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="5" width="18" height="14" rx="2" /><path d="M3 10h18" /></svg>FC
            </button>
          </div>
          <button class="print-btn" @click="openPrint">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z" /></svg>
            小テスト印刷
          </button>
          <div style="display: flex; align-items: center; gap: 8px; margin-top: 10px">
            <button class="print-btn" style="margin-top: 0; flex: 1" :disabled="sheetBusy" @click="openSheet">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3h14v18H5z" /><path d="M9 8h6M9 12h6M9 16h4" /></svg>
              チェックシート
            </button>
            <HelpTip text="解いた日を単語ごとに一覧にして印刷用に出力します（セクション・番号範囲で選んだ単語。未選択なら全単語）。A4 横で過去 30 回ぶんの欄があります。&#10;黒=正解、赤=不正解、青=あいまい（正解だったが自信がないとき、解答後に「あいまい」を付けた単語）。&#10;同じ日に何度か解いたときは 1 日 1 つにまとめ、1 度でも不正解なら赤になります。" />
          </div>
          <SessionHistory v-if="resourceId" ref="history" kind="vocab" :ref-id="resourceId" :mode-label="(m) => ({ choice: '4択', input: '入力', review: '復習', retry: '再挑戦', incorrect: '誤答のみ' } as Record<string, string>)[m ?? ''] ?? (m ?? '')" style="margin-top: 14px" />
        </div>

        <!-- word list -->
        <div class="card" style="padding: 18px 20px; min-width: 0">
          <div style="display: flex; gap: 10px; margin-bottom: 14px; flex-wrap: wrap">
            <div style="position: relative; flex: 1; min-width: 150px">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#9aa1ab" stroke-width="2" style="position: absolute; left: 11px; top: 50%; transform: translateY(-50%)"><circle cx="11" cy="11" r="7" /><path d="M21 21l-4-4" /></svg>
              <input v-model="wq" placeholder="単語・意味で検索" enterkeyhint="search" style="width: 100%; padding: 8px 11px 8px 34px; border: 1px solid #e3e6ea; border-radius: 9px; font-size: 13px; outline: none" />
            </div>
            <select v-model="wSec" class="mini-select">
              <option v-for="o in wSecOptions" :key="o.val" :value="o.val">{{ o.label }}</option>
            </select>
          </div>
          <div style="overflow-x: auto">
            <table class="wtbl">
              <thead><tr><th style="width: 44px">No</th><th>単語</th><th>意味</th><th style="width: 42px">品詞</th><th style="width: 54px">重要度</th><th style="width: 46px">習熟</th><th style="width: 60px">状態</th></tr></thead>
              <tbody>
                <tr v-for="r in wordRows" :key="r.id">
                  <td style="color: #9aa1ab; font-size: 12px">{{ r.no }}</td>
                  <td><button class="bare dm" style="font-size: 13.5px; font-weight: 700; color: #1c2024" @click="speak(r.word)">{{ r.word }}</button></td>
                  <td style="color: #4b5563">{{ r.meaning }}</td>
                  <td style="color: #9aa1ab">{{ r.pos }}</td>
                  <td style="color: #e0a93b; font-size: 11px">{{ r.stars }}</td>
                  <td :style="{ fontWeight: 700, color: r.profColor }">{{ r.prof }}</td>
                  <td><span :style="{ fontSize: '10.5px', fontWeight: 600, color: r.statusColor }">{{ r.status }}</span></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </template>

    <!-- ============ QUIZ（全画面。上: 進み具合 / 中: 単語 / 下: 固定の選択肢とボタン） ============ -->
    <Transition name="ui-modal">
      <QuizFullscreen
        v-if="phase === 'quiz' && displayed"
        :progress="progress"
        :counter="`${vocab.quizIndex + 1}/${vocab.quizQuestions.length}`"
        :fixed="quizType === 'choice'"
        @close="exitQuiz"
      >
        <div class="card" style="padding: 24px 24px 26px; border-radius: 18px">
          <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 16px; flex-wrap: wrap">
            <span style="font-size: 11px; font-weight: 600; color: #5b6b8c; background: #eef1f6; padding: 2px 8px; border-radius: 99px">{{ displayed.vocab.partOfSpeech }}</span>
            <span style="font-size: 12px; color: #e0a93b">{{ '★'.repeat(displayed.vocab.importance) }}</span>
            <span :style="{ fontSize: '11px', fontWeight: 600, color: curLabel.fg, background: curLabel.bg, padding: '2px 8px', borderRadius: '99px' }">{{ curLabel.t }}</span>
          </div>

          <!-- choice: 単語（選択肢は下部固定） -->
          <template v-if="quizType === 'choice'">
            <div style="display: flex; align-items: center; gap: 10px">
              <button class="bare dm word-tap" style="font-size: 36px; font-weight: 700" title="タップで発音" @click="speak(displayed.vocab.word)">{{ displayed.vocab.word }}</button>
              <button class="sq-btn" title="発音" @click="speak(displayed.vocab.word)">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M11 5L6 9H3v6h3l5 4z" /><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13" /></svg>
              </button>
            </div>
          </template>

          <!-- input: 意味 → 英単語を入力（「解答」は下部のボタン） -->
          <template v-else>
            <div style="font-size: 22px; font-weight: 700; margin-bottom: 6px">{{ displayed.vocab.meaning }}</div>
            <div style="font-size: 12px; color: var(--faint); margin-bottom: 14px">意味に合う英単語を入力してください</div>
            <input
              v-model="inputVal"
              placeholder="英単語を入力"
              autocapitalize="off" autocorrect="off" autocomplete="off" spellcheck="false"
              enterkeyhint="done"
              :disabled="revealed"
              class="dm"
              :style="{
                width: '100%',
                padding: '12px 14px',
                border: '1.5px solid ' + (revealed ? (vocab.currentAnswer?.isCorrect ? '#9ed4b3' : '#f0b8be') : '#d8dce1'),
                borderRadius: '11px',
                fontSize: '16px',
                outline: 'none',
              }"
              @keydown.enter="submitInput"
            />
          </template>

          <!-- 解答後: 正誤と単語・意味だけ（例文などは下の「解説」） -->
          <div v-if="revealed" style="margin-top: 18px; padding-top: 16px; border-top: 1px solid #f0f1f3">
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 10px">
              <div :style="{ display: 'inline-flex', alignItems: 'center', gap: '7px', padding: '5px 12px', borderRadius: '99px', background: feedback.bg, color: feedback.color, fontSize: '13px', fontWeight: 700 }">{{ feedback.text }}</div>
              <!-- 正解のときだけ: 自信がなければ「あいまい」を付ける（チェックシートで青の日付になる） -->
              <button v-if="vocab.currentAnswer?.isCorrect" class="unsure-btn" :class="{ on: vocab.currentAnswer?.unsure }" :aria-pressed="!!vocab.currentAnswer?.unsure" @click="toggleUnsure">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l9 18H3z" /></svg>
                あいまい
              </button>
            </div>
            <div style="display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap">
              <button class="bare dm word-tap" style="font-size: 22px; font-weight: 700" title="タップで発音" @click="speak(displayed.vocab.word)">{{ displayed.vocab.word }}</button>
              <span style="font-size: 14px; color: #4b5563">{{ displayed.vocab.meaning }}</span>
              <span v-if="displayed.vocab.meaningSupplement" style="font-size: 12.5px; color: #9aa1ab">{{ displayed.vocab.meaningSupplement }}</span>
            </div>
            <div v-if="examples.length" class="dm" style="margin-top: 8px; font-size: 13.5px; color: #4b5563; line-height: 1.6">{{ examples[0]?.sentence }}</div>
            <!-- 単語の画像: 登録してあれば表示（タップで拡大）、ここから登録・差し替え・削除もできる -->
            <div class="vimg-row">
              <button v-if="displayed.vocab.imageUrl" class="vimg-btn" title="タップで拡大" @click="imgOpen = true">
                <AuthImage :key="displayed.vocab.imageUrl" :src="displayed.vocab.imageUrl" class="vimg" alt="単語の画像" />
              </button>
              <div class="vimg-acts">
                <button class="vimg-act" :disabled="imgBusy" @click="pickImage">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2" /><circle cx="9" cy="10" r="2" /><path d="M21 15l-5-4-9 8" /></svg>
                  {{ imgBusy ? '送信中…' : displayed.vocab.imageUrl ? '画像を差し替え' : '画像を登録' }}
                </button>
                <button v-if="displayed.vocab.imageUrl" class="vimg-act" :disabled="imgBusy" @click="removeImage">削除</button>
              </div>
              <input ref="imgInput" type="file" accept="image/*" style="display: none" @change="onImagePicked" />
            </div>
            <div v-if="vocab.currentAnswer?.review || vocab.currentAnswer?.elapsedMs !== undefined" style="margin-top: 10px; font-size: 12px; color: var(--faint)">
              <span v-if="vocab.currentAnswer?.review">次の復習: {{ vocab.currentAnswer.review.intervalLabel }}後</span>
              <span v-if="vocab.currentAnswer?.elapsedMs !== undefined">　・　解答 {{ fmtSec(vocab.currentAnswer.elapsedMs) }}</span>
            </div>
          </div>
        </div>

        <!-- 下部固定: 4択の選択肢 -->
        <template #fixed>
          <template v-if="quizType === 'choice'">
            <button v-if="!choicesShown" class="reveal-btn" @click="choicesShown = true">選択肢を表示</button>
            <div v-else style="display: flex; flex-direction: column; gap: 8px">
              <!-- 左の番号ボタンで回答、選択肢の本文をタップで取り消し線（消去法） -->
              <div v-for="(c, i) in displayed.choices" :key="i" class="choice-row">
                <button type="button" class="choice-num" :class="{ ok: revealed && c.isCorrect, ng: revealed && !c.isCorrect && i === selected }" :disabled="revealed" :aria-label="`${'①②③④⑤'[i]} で回答`" @click="answerChoice(i)">{{ '①②③④⑤'[i] }}</button>
                <button
                  type="button"
                  class="choice"
                  :class="{ struck: !revealed && struck.has(i) }"
                  :style="{
                    border: '1.5px solid ' + (revealed ? (c.isCorrect ? '#9ed4b3' : i === selected ? '#f0b8be' : '#e3e6ea') : '#e3e6ea'),
                    background: revealed ? (c.isCorrect ? '#eaf7ef' : i === selected ? '#fdeef0' : '#fff') : struck.has(i) ? '#f6f7f9' : '#fff',
                    color: (revealed && !c.isCorrect && i !== selected) || (!revealed && struck.has(i)) ? '#9aa1ab' : '#1c2024',
                  }"
                  :title="revealed ? undefined : 'タップで取り消し線（消去法）'"
                  @click="revealed ? undefined : toggleStrike(i)"
                >
                  <span class="choice-text" style="flex: 1">{{ c.meaning }}</span>
                  <span style="font-weight: 700">{{ revealed ? (c.isCorrect ? '○' : i === selected ? '×' : '') : '' }}</span>
                </button>
              </div>
            </div>
          </template>
        </template>

        <!-- 下部固定: ボタン -->
        <template #footer>
          <button class="qf-ghost" :disabled="vocab.quizIndex === 0" @click="prevQ">前へ</button>
          <button v-if="revealed" class="qf-ghost" @click="explainOpen = true">解説</button>
          <button v-else class="qf-ghost" @click="dontKnow">わからない</button>
          <button class="qf-main" :disabled="primaryDisabled" @click="primary">{{ primaryLabel }}</button>
        </template>

        <template #modals>
          <Transition name="ui-modal">
            <VocabExplainModal v-if="explainOpen" :vocab="displayed.vocab" :matches="exampleMatches" @close="explainOpen = false" @prof="setProf" @memo="openMemo" />
          </Transition>
          <!-- 単語の画像の拡大表示 -->
          <Transition name="ui-modal">
            <div v-if="imgOpen && displayed.vocab.imageUrl" class="overlay ui-overlay">
              <div class="vimg-modal ui-panel" @click.stop>
                <AuthImage :key="displayed.vocab.imageUrl" :src="displayed.vocab.imageUrl" class="vimg-large" alt="単語の画像" />
                <div style="display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px">
                  <button class="prev-btn" :disabled="imgBusy" @click="pickImage">差し替え</button>
                  <button class="prev-btn" style="color: #cf5563" :disabled="imgBusy" @click="removeImage">削除</button>
                  <button class="answer-btn" @click="imgOpen = false">閉じる</button>
                </div>
              </div>
            </div>
          </Transition>
          <!-- メモ編集モーダル -->
          <Transition name="ui-modal">
            <div v-if="memoOpen" class="overlay ui-overlay ui-sheet">
              <div class="memo-modal ui-panel" @click.stop>
                <div style="font-size: 14px; font-weight: 700; margin-bottom: 12px">メモを編集</div>
                <textarea v-model="memoText" rows="4" class="memo-area" placeholder="覚え方・補足など"></textarea>
                <div style="display: flex; gap: 10px; justify-content: flex-end; margin-top: 14px">
                  <button class="prev-btn" @click="memoOpen = false">キャンセル</button>
                  <button class="answer-btn" @click="saveMemo">保存</button>
                </div>
              </div>
            </div>
          </Transition>
        </template>
      </QuizFullscreen>
    </Transition>

    <!-- ============ RESULTS ============ -->
    <template v-if="phase === 'results'">
      <div style="max-width: 520px; margin: 0 auto">
        <div class="card" style="padding: 30px 26px; text-align: center; margin-bottom: 16px; border-radius: 18px">
          <div style="font-size: 13px; color: var(--faint); margin-bottom: 8px">{{ reviewMode ? '今日の復習 結果' : 'クイズ結果' }}</div>
          <div class="dm" :style="{ fontSize: '48px', fontWeight: 700, color: resultColor, lineHeight: 1 }">{{ resultPct }}<span style="font-size: 22px">%</span></div>
          <div style="font-size: 14px; color: var(--mut); margin-top: 6px">{{ score.correct }} / {{ score.total }} 問 正解<span v-if="avgMs !== null">　・　1問あたり {{ fmtSec(avgMs) }}</span></div>
          <div v-if="session" style="font-size: 12px; color: var(--faint); margin-top: 8px">
            {{ session.offset + 1 }}〜{{ sessionRangeEnd }}語目 / 全{{ session.total }}語
          </div>
        </div>

        <!-- 連続モード完走：一度でも誤答した単語の一覧 -->
        <div v-if="sessionFinished" class="card" style="padding: 18px 20px; margin-bottom: 16px; border: 1.5px solid #9ed4b3">
          <div style="font-size: 14px; font-weight: 700; color: #1f7a45; margin-bottom: 6px">🎉 最後まで完了しました！</div>
          <template v-if="everIncorrect.length">
            <div style="font-size: 12.5px; color: var(--mut); margin-bottom: 10px">一度でも不正解になった単語（{{ everIncorrect.length }}）</div>
            <div style="display: flex; flex-direction: column">
              <div v-for="w in everIncorrect" :key="w.id" style="display: flex; align-items: baseline; gap: 10px; padding: 8px 0; border-top: 1px solid #f4f5f7">
                <button class="bare dm word-tap" style="font-size: 14px; font-weight: 700; min-width: 120px; text-align: left" title="タップで発音" @click="speak(w.word)">{{ w.word }}</button>
                <span style="font-size: 13px; color: var(--mut)">{{ w.meaning }}<span v-if="w.meaningSupplement" style="color: #9aa1ab; margin-left: 6px">{{ w.meaningSupplement }}</span></span>
              </div>
            </div>
          </template>
          <div v-else style="font-size: 12.5px; color: var(--mut)">すべて一度で正解でした。素晴らしい！</div>
        </div>
        <div v-if="vocab.incorrectResults.length" class="card" style="padding: 18px 20px; margin-bottom: 16px">
          <div class="row-between" style="margin-bottom: 10px">
            <div style="font-size: 13px; font-weight: 700">誤答した単語（{{ vocab.incorrectResults.length }}）</div>
            <button class="ans-toggle" @click="showResultMeaning = !showResultMeaning">
              答え {{ showResultMeaning ? 'ON' : 'OFF' }}
            </button>
          </div>
          <div style="display: flex; flex-direction: column">
            <div v-for="w in vocab.incorrectResults" :key="w.id" style="display: flex; align-items: baseline; gap: 10px; padding: 8px 0; border-top: 1px solid #f4f5f7">
              <span class="dm" style="font-size: 14px; font-weight: 700; min-width: 120px">{{ w.word }}</span>
              <span v-if="showResultMeaning" style="font-size: 13px; color: var(--mut)">{{ w.meaning }}<span v-if="w.meaningSupplement" style="color: #9aa1ab; margin-left: 6px">{{ w.meaningSupplement }}</span></span>
              <span v-else style="font-size: 13px; color: #cdd2d9">･････</span>
            </div>
          </div>
        </div>
        <div v-if="session && vocab.incorrectResults.length" style="font-size: 12px; color: var(--faint); text-align: center; margin-bottom: 10px">
          誤答をすべて正解すると「続ける」が表示されます
        </div>
        <div style="display: flex; gap: 10px">
          <button v-if="vocab.incorrectResults.length" class="next-btn" @click="retryIncorrect">誤答だけ再挑戦</button>
          <button v-else-if="canContinue" class="next-btn" @click="continueSession">続ける（次の{{ nextBatchSize }}問）</button>
          <button class="prev-btn" style="flex: 1" @click="exitQuiz">設定に戻る</button>
        </div>
      </div>
    </template>

    <!-- ============ FLASHCARD ============ -->
    <template v-if="phase === 'flash'">
      <FlashcardPlayer
        :words="flashWords"
        :ordered="orderMode !== 'random'"
        @exit="phase = 'home'"
      />
    </template>

    <!-- 出題セクション選択モーダル -->
    <Transition name="ui-modal">
      <div v-if="secModalOpen" class="overlay ui-overlay ui-sheet">
        <div class="sec-modal ui-panel" @click.stop>
          <div class="row-between" style="margin-bottom: 14px">
            <div style="font-size: 15px; font-weight: 700">出題セクション</div>
            <span style="display: flex; gap: 12px">
              <button class="link-btn" @click="allSec">全選択</button>
              <button class="link-btn" style="color: #9aa1ab" @click="clearSec">解除</button>
            </span>
          </div>
          <div v-if="secGroups.length" class="sec-groups">
            <button v-for="g in secGroups" :key="g.name" class="grp" :class="{ on: g.ids.every((id) => secSel[id]) }" @click="toggleSecGroup(g.ids)">{{ g.name }}<span class="grp-n">{{ g.ids.length }}</span></button>
          </div>
          <div class="sec-chips">
            <button
              v-for="s in sections"
              :key="s.id"
              class="chip"
              :style="{
                border: '1px solid ' + (secSel[s.id] ? '#1c2024' : '#e3e6ea'),
                background: secSel[s.id] ? '#1c2024' : '#fff',
                color: secSel[s.id] ? '#fff' : '#6b7280',
              }"
              @click="toggleSec(s.id)"
            >{{ s.name }}</button>
          </div>
          <button class="next-btn" style="margin-top: 16px" @click="secModalOpen = false">決定（{{ selectedSecCount }} / {{ sections.length }}）</button>
        </div>
      </div>
    </Transition>


    <!-- 小テスト印刷 -->
    <Transition name="ui-modal">
      <TestSheetPrint
        v-if="printOpen"
        :words="printSelection"
        :all-words="vocab.items"
        :resource-name="vocab.resource?.name ?? ''"
        v-model:test-type="printType"
        v-model:test-format="printFormat"
        @close="printOpen = false"
      />
    </Transition>
  </div>
</template>

<style scoped>
.row-between {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
/* クイズの英単語自体をタップ→発音（スマホで押しやすいよう余白と下線ヒント） */
.word-tap {
  color: #1c2024;
  text-align: left;
  border-radius: 6px;
  text-decoration: underline;
  text-decoration-color: #d8dce1;
  text-underline-offset: 4px;
  -webkit-tap-highlight-color: rgba(59, 80, 204, 0.15);
}
.word-tap:active {
  color: #3b50cc;
}
/* 例文タップ→読み上げ */
.ex-tap {
  cursor: pointer;
  border-radius: 6px;
  -webkit-tap-highlight-color: rgba(59, 80, 204, 0.15);
}
.ex-tap:active {
  background: rgba(59, 80, 204, 0.06);
}
.vstat {
  padding: 13px 15px;
}
.vstat-l {
  font-size: 11px;
  color: var(--faint);
  margin-bottom: 3px;
}
.vstat-n {
  font-size: 22px;
  font-weight: 700;
}
button.vstat.due {
  cursor: pointer;
  border-color: #f0d0a8;
  background: #fffaf3;
  text-align: left;
  font-family: inherit;
}
button.vstat.due:disabled {
  cursor: default;
  border-color: var(--line);
  background: #fff;
}
.due-go {
  font-size: 11px;
  font-weight: 700;
  color: #d98a2b;
  margin-top: 2px;
}
button.vstat.due:disabled .due-go {
  color: var(--faint);
  font-weight: 500;
}
.link-btn {
  border: none;
  background: none;
  color: #3b50cc;
  font-size: 11px;
  cursor: pointer;
  font-weight: 600;
}
.chip {
  padding: 6px 11px;
  border-radius: 99px;
  font-size: 12px;
  font-weight: 500;
  cursor: pointer;
}
.lab {
  font-size: 12px;
  color: var(--mut);
  font-weight: 500;
  margin-bottom: 6px;
}
.seg2 {
  display: flex;
  background: #f1f3f5;
  border-radius: 9px;
  padding: 3px;
}
.seg2 button {
  flex: 1;
  white-space: nowrap;
  padding: 7px;
  border: none;
  border-radius: 7px;
  cursor: pointer;
  font-size: 12.5px;
  font-weight: 600;
  background: transparent;
  color: var(--mut);
}
.seg2 button.on {
  background: #fff;
  color: var(--ink);
}
.mini-select {
  padding: 7px 12px;
  border: 1px solid #e3e6ea;
  border-radius: 8px;
  font-size: 12.5px;
  cursor: pointer;
  outline: none;
  background: #fff;
}
.toggle {
  width: 42px;
  height: 24px;
  border-radius: 99px;
  border: none;
  cursor: pointer;
  background: #d3d7dd;
  position: relative;
}
.toggle.on {
  background: #1c2024;
}
.toggle span {
  position: absolute;
  top: 2px;
  left: 2px;
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2);
}
.toggle.on span {
  left: 20px;
}
.start-btn {
  flex: 1;
  padding: 12px;
  border: none;
  border-radius: 11px;
  background: #1c2024;
  color: #fff;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
}
.fc-btn {
  padding: 12px 15px;
  border: 1px solid #e3e6ea;
  border-radius: 11px;
  background: #fff;
  color: #1c2024;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  display: flex;
  align-items: center;
  gap: 6px;
}
.wtbl {
  width: 100%;
  border-collapse: collapse;
  font-size: 12.5px;
  min-width: 480px;
}
.wtbl thead tr {
  background: #f8f9fb;
  color: var(--faint);
  font-size: 11px;
  text-align: left;
}
.wtbl th {
  padding: 9px 8px;
  font-weight: 600;
}
.wtbl th:first-child {
  padding-left: 12px;
}
.wtbl td {
  padding: 9px 8px;
  border-top: 1px solid #f0f1f3;
}
.wtbl td:first-child {
  padding-left: 12px;
}
.track {
  background: #eef0f3;
  border-radius: 99px;
  overflow: hidden;
}
.sq-btn {
  border: 1px solid #e3e6ea;
  background: #fff;
  border-radius: 9px;
  width: 30px;
  height: 30px;
  cursor: pointer;
  color: #6b7280;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.choice {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 13px 16px;
  border-radius: 12px;
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
  text-align: left;
}
/* 選択肢の行: 左の番号ボタン（タップで回答）＋選択肢の本文（タップで取り消し線）。ユーザー指示 2026-12-02 */
.choice-row {
  display: flex;
  align-items: stretch;
  gap: 6px;
  min-width: 0;
}
.choice-num {
  flex-shrink: 0;
  width: 46px;
  min-height: 46px;
  border: 1.5px solid #c9d2e6;
  border-radius: 12px;
  background: #f3f6fd;
  color: #2b3fb0;
  font-size: 19px;
  font-weight: 700;
  line-height: 1;
  cursor: pointer;
  font-family: inherit;
  display: flex;
  align-items: center;
  justify-content: center;
}
.choice-num.on {
  background: #3b50cc;
  border-color: #3b50cc;
  color: #fff;
}
.choice-num.ok {
  background: #eaf7ef;
  border-color: #9ed4b3;
  color: #1f7a45;
}
.choice-num.ng {
  background: #fdeef0;
  border-color: #f0b8be;
  color: #c0444f;
}
.choice-num:disabled {
  cursor: default;
}
.choice-num:not(.ok):not(.ng):disabled {
  background: #fff;
  border-color: #e3e6ea;
  color: #b4bac3;
}
.choice-row .choice {
  flex: 1;
  min-width: 0;
}
.choice.struck .choice-text {
  text-decoration: line-through;
  text-decoration-thickness: 2px;
  text-decoration-color: #c0444f;
}
.dont-know {
  width: 100%;
  margin-top: 12px;
  padding: 9px;
  border: none;
  background: transparent;
  color: #9aa1ab;
  font-size: 12.5px;
  cursor: pointer;
  font-weight: 500;
}
.answer-btn {
  padding: 12px 20px;
  border: none;
  border-radius: 11px;
  background: #1c2024;
  color: #fff;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
}
.prof-btn {
  padding: 5px 12px;
  border: 1px solid #e3e6ea;
  border-radius: 8px;
  background: #fff;
  font-size: 12px;
  cursor: pointer;
  font-weight: 600;
}
.prev-btn {
  padding: 11px 16px;
  border: 1px solid #e3e6ea;
  border-radius: 11px;
  background: #fff;
  color: #6b7280;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}
.prev-btn:disabled {
  opacity: 0.5;
}
.next-btn {
  flex: 1;
  padding: 11px;
  border: none;
  border-radius: 11px;
  background: #1c2024;
  color: #fff;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
}
.ans-toggle {
  border: 1px solid #e3e6ea;
  background: #fff;
  border-radius: 8px;
  padding: 5px 12px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  color: #4b5563;
}
.print-btn {
  width: 100%;
  margin-top: 10px;
  padding: 11px;
  border: 1px solid #e3e6ea;
  border-radius: 11px;
  background: #fff;
  color: #1c2024;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 7px;
}
.print-btn:disabled {
  opacity: 0.5;
  cursor: default;
}
/* 「あいまい」切替（正解のときだけ） */
.unsure-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-height: 34px;
  padding: 5px 12px;
  border: 1.5px solid #c9d6f2;
  border-radius: 99px;
  background: #fff;
  color: #2f5fc4;
  font-size: 12.5px;
  font-weight: 700;
  cursor: pointer;
}
.unsure-btn.on {
  background: #2f5fc4;
  border-color: #2f5fc4;
  color: #fff;
}
.reveal-btn {
  width: 100%;
  padding: 14px;
  border: 1.5px dashed #c8cdd4;
  border-radius: 12px;
  background: #fff;
  color: #3b50cc;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
}
.mini-link {
  border: none;
  background: none;
  color: #3b50cc;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  padding: 4px 0 0;
}
.ex-label {
  display: inline-block;
  font-weight: 700;
  color: #3b50cc;
  margin-right: 4px;
}
.ref-tag {
  display: inline-block;
  font-size: 10.5px;
  font-weight: 700;
  color: #5b6b8c;
  background: #eef1f6;
  padding: 1px 7px;
  border-radius: 99px;
  margin-right: 6px;
  vertical-align: middle;
}
.memo-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  max-width: 100%;
  padding: 7px 12px;
  border: 1px solid #e3e6ea;
  border-radius: 99px;
  background: #fff;
  color: #4b5563;
  font-size: 12.5px;
  cursor: pointer;
  text-align: left;
}
.overlay {
  position: fixed;
  inset: 0;
  background: rgba(20, 24, 32, 0.4);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 50;
  padding: 20px;
}
.memo-modal {
  background: #fff;
  border-radius: 16px;
  padding: 22px;
  width: 100%;
  max-width: 420px;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.2);
}
.memo-area {
  width: 100%;
  padding: 10px 12px;
  border: 1px solid #e3e6ea;
  border-radius: 10px;
  font-size: 13px;
  font-family: inherit;
  outline: none;
  resize: vertical;
}
.range-row {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12.5px;
  margin-bottom: 6px;
}
.rng {
  width: 78px;
  padding: 8px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 9px;
  font-size: 13px;
  text-align: right;
  background: #fff;
}
.range-note {
  font-size: 11.5px;
  color: #2f7a4f;
  background: #f1faf5;
  border: 1px solid #cfe8da;
  border-radius: 8px;
  padding: 6px 10px;
  margin-bottom: 8px;
  line-height: 1.6;
}
.sec-open {
  width: 100%;
  margin-bottom: 16px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 13px;
  border: 1px solid #e3e6ea;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
  font-size: 13px;
  font-weight: 600;
  color: #1c2024;
}
.sec-modal {
  background: #fff;
  border-radius: 16px;
  padding: 22px;
  width: 100%;
  max-width: 460px;
  max-height: 80vh;
  display: flex;
  flex-direction: column;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.2);
}
.sec-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 7px;
  overflow-y: auto;
  padding: 2px;
}
.num-input {
  width: 72px;
  padding: 7px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 8px;
  font-size: 13px;
  text-align: right;
  outline: none;
}
.all-btn {
  padding: 7px 12px;
  border: 1px solid #e3e6ea;
  border-radius: 8px;
  background: #fff;
  color: #6b7280;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
}
.all-btn.on {
  background: #1c2024;
  border-color: #1c2024;
  color: #fff;
}
.vq-grid {
  grid-template-columns: minmax(0, 380px) minmax(0, 1fr);
}
@media (max-width: 860px) {
  .vq-grid {
    grid-template-columns: minmax(0, 1fr) !important;
  }
}
.sec-groups {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}
.grp {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 6px 12px;
  border: 1px solid #e3e6ea;
  border-radius: 8px;
  background: #f6f7f9;
  font-size: 12px;
  font-weight: 700;
  color: var(--mut);
  cursor: pointer;
}
.grp.on {
  background: #1c2024;
  border-color: #1c2024;
  color: #fff;
}
.grp-n {
  font-size: 10px;
  font-weight: 500;
  opacity: 0.7;
}
/* 解答表示の単語画像 */
.vimg-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-top: 10px;
}
.vimg-btn {
  padding: 0;
  border: none;
  background: transparent;
  cursor: zoom-in;
  line-height: 0;
}
.vimg-row :deep(.vimg) {
  width: 84px;
  height: 84px;
  object-fit: cover;
  border-radius: 10px;
  border: 1px solid #e3e6ea;
}
.vimg-acts {
  display: flex;
  gap: 6px;
}
.vimg-act {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 6px 11px;
  border: 1px solid #e3e6ea;
  border-radius: 8px;
  background: #fff;
  color: #4b5563;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}
.vimg-act:disabled {
  opacity: 0.5;
}
.vimg-modal {
  background: #fff;
  border-radius: 16px;
  padding: 14px;
  width: min(640px, 100%);
  max-height: 90vh;
  display: flex;
  flex-direction: column;
}
.vimg-modal :deep(.vimg-large) {
  max-width: 100%;
  max-height: 70vh;
  object-fit: contain;
  border-radius: 10px;
  margin: 0 auto;
}
</style>