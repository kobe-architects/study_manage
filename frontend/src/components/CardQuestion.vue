<script setup lang="ts">
/**
 * 学習カード 1 枚を形式ごとに表示して解答させるカード（全画面出題 QuizFullscreen の中で使う）。
 * 原則 4 択（lib/cardChoices.ts で組み立てる。小問が複数あるカードはまとめて答えて「解答」）:
 *   和訳（translate）    … 英文を見て、正しい和訳を 4 つから選ぶ
 *   空所補充（fill）     … 和訳と、太字の語を空所にした英文。空所ごとに入る語句を 4 つから選ぶ
 *   意味→表現（ja2en）  … 囲みの行ごとに、意味を見て英語の表現を 4 つから選ぶ（囲み 1 つが 1 枚のカード）
 *   表現→意味（en2ja）  … 囲みの行ごとに、表現を見て意味を 4 つから選ぶ
 *   問題（image）        … 例題の画像を見て解き、小問ごとに答えを 4 つから選ぶ。「詳細を表示」で解説の画像
 * 4 択: 左の番号ボタン（①〜④）をタップで回答（小問が 1 つならそのまま解答、複数なら全部選んで「解答」）。
 * 選択肢の本文をタップすると消去法の取り消し線（もう一度で戻る。一時的な印で記録しない）。ユーザー指示 2026-12-02
 * 全小問が正解のときだけ正解。4 択にできないカード（和訳の無い例文・表だけの囲み・答えが読めなかった問題）は
 * 従来どおり「答えを見る」→ ○／× の自己判定（○／× は画面下部の固定領域 #qf-fixed に Teleport）。
 * 数学の例題（問題）には、問題の下に手書きの計算メモ（ScratchPad。保存しない）を出す。
 *   過去問（exam。資格学習）… 既定は原本の切り抜き（選択肢の文は下に並べてア〜エで回答）。上の「文字／原本」で問題文・図表の文字表示に切り替え（端末に記憶）。
 *                            図表のある問題は原本の図も表示。解答後に正解・要点・解説・図解の画像。計算メモつき
 *   模試（exam。共テ対策）… 過去問と同じ形で選択肢は ①〜（extra.marks）。大問のリード文（原本の画像／文字）を上に出す（問1 は開いた状態）。
 *                            解説は原本の画像（文字表示のときは解説の文字）
 * AP 午後（exam_pm）は CardPmQuestion、共テ対策の模試は KyotestQuestionCard（英語学習と同じ作り）で出す。
 * 原本・解説の画像はタップで拡大表示（ピンチ・ドラッグ。ImageViewerHost）。
 */
import { computed, onMounted, ref, watch } from 'vue'
import AuthImage from '@/components/AuthImage.vue'
import CardImageEditor from '@/components/CardImageEditor.vue'
import ScratchPad from '@/components/ScratchPad.vue'
import { cardsApi, type CardImageState } from '@/api/cards'
import { blankParts, blankText, buildSubQuestions, examMarks, normalizeText, type SubQuestion } from '@/lib/cardChoices'
import { CIRCLED } from '@/lib/grammar'
import { speak } from '@/lib/design'
import { haptic } from '@/lib/native'
import type { CardItem, CardMode } from '@/types'

export interface CardAnswerResult {
  isCorrect: boolean
  answer: string | null
  overridden: boolean
  unsure: boolean
}

const props = defineProps<{ item: CardItem; mode: CardMode; result: CardAnswerResult | null; pool: CardItem[] }>()
const emit = defineEmits<{
  answer: [payload: { isCorrect: boolean; answer: string | null }]
  canSubmit: [ok: boolean]
  unsure: [unsure: boolean]
  override: [isCorrect: boolean]
  /** 「答えを見る」を押した（親のボタン表示の切替用） */
  revealed: []
  /** 解説（詳細）の画像を差し替えた・元に戻した（親がカードの hasAnswerImage / iv を更新する） */
  imageChanged: [state: CardImageState]
}>()

const it = computed(() => props.item)
const answered = computed(() => !!props.result)
const peeked = ref(false) // 答えを見た（自己判定の形式）
const gaveUp = ref(false)
const showDetail = ref(false)

/** 4 択の小問（組み立てられないときは null → 自己判定） */
const subs = computed<SubQuestion[] | null>(() => buildSubQuestions(it.value, props.mode, props.pool))
const selfJudge = computed(() => subs.value === null)

const isMath = computed(() => it.value.kind === 'problem')

// ---- 過去問（exam） ----
const isExam = computed(() => it.value.kind === 'exam')
const EXAM_VIEW_KEY = 'sm_exam_view'
/** 問題の見せ方: 文字（Excel の文字起こし）／原本（問題冊子の切り抜き）。既定は原本（ユーザー指示 2026-12-06）。端末に記憶 */
const examView = ref<'text' | 'orig'>(localStorage.getItem(EXAM_VIEW_KEY) === 'text' ? 'text' : 'orig')
function setExamView(v: 'text' | 'orig') {
  examView.value = v
  try {
    localStorage.setItem(EXAM_VIEW_KEY, v)
  } catch {
    // ignore
  }
}
/** 図表のある問題（選択肢が図の問題も）は文字の下に原本の図を出す（隠せる） */
const examHasFigure = computed(() => !!it.value.extra?.figure || !!it.value.extra?.check)
const showOrigFigure = ref(true)
const FIELD_LABEL: Record<string, string> = { T: 'テクノロジ', M: 'マネジメント', S: 'ストラテジ' }
const fieldLabel = computed(() => FIELD_LABEL[it.value.extra?.field ?? ''] ?? '')
function choiceText(letter: string): string {
  const i = examMarks(it.value).indexOf(letter)
  return i >= 0 ? (it.value.extra?.choices?.[i] ?? '') : ''
}
/** 模試: 大問のリード文（問1 は開いた状態で出す） */
const hasLead = computed(() => !!it.value.extra?.lead || !!it.value.extra?.leadImage)
const showLead = ref(false)
/** 模試: 解説の画像は原本の解説なので、文字表示のときは解説の文字だけ・原本表示のときは画像だけ */
const explainIsImage = computed(() => !!it.value.extra?.explainImage && it.value.hasAnswerImage)
const showExplainText = computed(() => !!it.value.extra?.explain && !(explainIsImage.value && examView.value === 'orig'))
const showAnswerImage = computed(() => it.value.hasAnswerImage && !(explainIsImage.value && examView.value === 'text' && !!it.value.extra?.explain))
/** 図表の文字: 「｜」で区切った行が続く部分は表、それ以外は文 */
const figureBlocks = computed(() => {
  const out: ({ text: string } | { rows: string[][] })[] = []
  for (const line of (it.value.extra?.figure ?? '').split('\n')) {
    if (line.includes('｜')) {
      const cells = line.split('｜').map((c) => c.trim())
      const last = out[out.length - 1]
      if (last && 'rows' in last) last.rows.push(cells)
      else out.push({ rows: [cells] })
    } else if (line.trim()) out.push({ text: line })
  }
  return out
})

/** 消去法: 選択肢の本文をタップすると取り消し線（小問ごと。もう一度で戻る。解答すると消える。記録はしない） */
const struck = ref<Set<string>>(new Set())
const strikeKey = (s: SubQuestion, opt: string) => `${s.key}|${opt}`
const isStruck = (s: SubQuestion, opt: string) => struck.value.has(strikeKey(s, opt))
function toggleStrike(s: SubQuestion, opt: string) {
  if (answered.value) return
  const n = new Set(struck.value)
  const k = strikeKey(s, opt)
  if (n.has(k)) n.delete(k)
  else n.add(k)
  struck.value = n
  haptic()
}
/** 小問ごとの答え（左の番号ボタンで選ぶ） */
const picked = ref<Record<string, string>>({})
/** 解説（詳細）の画像の編集（生徒ごとの差し替え） */
const editing = ref(false)
function onImageSaved(state: CardImageState) {
  emit('imageChanged', state)
}
const isBox = computed(() => it.value.kind === 'phrase' && !!subs.value)
const isFill = computed(() => it.value.kind === 'example' && props.mode === 'fill' && !!subs.value)
const isTranslate = computed(() => it.value.kind === 'example' && props.mode === 'translate' && !!subs.value)

/** 空所補充: front を「文字列 or 空所」の並びにする */
const words = computed(() => it.value.front.split(/\s+/).filter(Boolean))
const blanks = computed<[number, number][]>(() => (it.value.extra?.blanks ?? []).filter((b) => b[0] <= b[1] && b[0] < words.value.length))
const pieces = computed(() => {
  const out: { text?: string; blank?: number }[] = []
  let i = 0
  let bi = 0
  while (i < words.value.length) {
    const b = blanks.value[bi]
    if (b && b[0] === i) {
      out.push({ blank: bi })
      i = Math.min(b[1], words.value.length - 1) + 1
      bi++
    } else {
      const start = i
      while (i < words.value.length && !(blanks.value[bi] && blanks.value[bi]![0] === i)) i++
      out.push({ text: words.value.slice(start, i).join(' ') })
    }
  }
  return out
})
function blankAnswer(bi: number): string {
  const b = blanks.value[bi]
  return b ? blankText(it.value, b) : ''
}
/** 空所の前後の記号（引用符・句読点）。空所の外側に出す */
function blankLead(bi: number): string {
  const b = blanks.value[bi]
  return b ? blankParts(it.value, b).lead : ''
}
function blankTrail(bi: number): string {
  const b = blanks.value[bi]
  return b ? blankParts(it.value, b).trail : ''
}

function reset() {
  peeked.value = false
  gaveUp.value = false
  showDetail.value = false
  picked.value = {}
  struck.value = new Set()
  editing.value = false
  showOrigFigure.value = true
  showLead.value = it.value.extra?.q === 1
  emit('canSubmit', false)
}
watch(() => [it.value.id, props.mode], reset, { immediate: true })
onMounted(reset)

const allPicked = computed(() => !!subs.value && subs.value.every((s) => !!picked.value[s.key]))
watch(allPicked, (v) => emit('canSubmit', v))

/** 番号ボタン: その小問の答えにする。小問が 1 つならそのまま解答（複数なら全部選んでから「解答」） */
function pick(s: SubQuestion, opt: string) {
  if (answered.value) return
  picked.value = { ...picked.value, [s.key]: opt }
  haptic()
  if ((subs.value?.length ?? 0) === 1) submit()
}
function isRight(s: SubQuestion, opt: string): boolean {
  return normalizeText(opt) === normalizeText(s.answer)
}
function subCorrect(s: SubQuestion): boolean {
  const p = picked.value[s.key]
  return !!p && isRight(s, p)
}

/** 「解答」（4 択）／「答えを見る」（自己判定）。親の主ボタンから呼ぶ */
function submit() {
  if (answered.value) return
  if (subs.value) {
    if (!allPicked.value) return
    const ok = subs.value.every((s) => subCorrect(s))
    const ans = subs.value.map((s) => (s.label ? `${s.label} ${picked.value[s.key]}` : picked.value[s.key])).join(' / ')
    emit('answer', { isCorrect: ok, answer: ans })
    return
  }
  reveal()
}
function reveal() {
  if (peeked.value || answered.value) return
  peeked.value = true
  haptic()
  emit('revealed')
}
/** わからない: 答えを見せて不正解にする */
function giveUp() {
  if (answered.value) return
  peeked.value = true
  gaveUp.value = true
  emit('answer', { isCorrect: false, answer: 'わからない' })
}
function judge(ok: boolean) {
  if (answered.value || !peeked.value) return
  emit('answer', { isCorrect: ok, answer: null })
}
defineExpose({ submit, giveUp, reveal, peeked })

const kindLabel = computed(() => it.value.extra?.kindLabel ?? { phrase: '表現', example: '例文', problem: '問題', exam: '過去問', exam_pm: '午後' }[it.value.kind])
const showAnswer = computed(() => peeked.value || answered.value)
/** 自己判定の形式で表に出す文字 */
const frontText = computed(() => (props.mode === 'ja2en' ? (it.value.back ?? it.value.front) : it.value.front))
const backText = computed(() => (props.mode === 'ja2en' ? (it.value.back ? it.value.front : null) : it.value.back))
const isEnglishFront = computed(() => props.mode !== 'ja2en' || !it.value.back)
/** 例文の補足（解答後に表示） */
const notes = computed(() => (it.value.kind === 'example' ? (it.value.extra?.notes ?? []) : []))
const notesJa = computed(() => (it.value.kind === 'example' ? (it.value.extra?.notesJa ?? []) : []))
/** 囲みの見出し（セクション名から番号を除く） */
const boxTitle = computed(() => (it.value.section ?? '').replace(/^\d+\.\d+\s*/, ''))
/** 番号ボタンの色（選択中・正解・不正解） */
const numClass = (s: SubQuestion, opt: string) => ({
  on: !answered.value && picked.value[s.key] === opt,
  ok: answered.value && isRight(s, opt),
  ng: answered.value && picked.value[s.key] === opt && !isRight(s, opt),
})
const optionClass = (s: SubQuestion, opt: string) => ({
  on: false,
  struck: !answered.value && isStruck(s, opt),
  ok: answered.value && isRight(s, opt),
  ng: answered.value && picked.value[s.key] === opt && !isRight(s, opt),
  en: props.mode === 'ja2en' || isFill.value,
})
/** 選択肢が長い（和訳など）ときは 1 列に */
function longOptions(s: SubQuestion): boolean {
  return s.options.some((o) => o.length > 18)
}
</script>

<template>
  <div class="cq card">
    <div class="cq-top">
      <span class="cq-kind" :class="it.kind">{{ kindLabel }}</span>
      <span class="cq-no dm">No.{{ it.no }}</span>
      <span class="cq-ch">{{ it.chapter }}<template v-if="it.section"> ／ {{ it.section }}</template><template v-if="it.extra?.sub"> ／ {{ it.extra.sub }}</template></span>
      <span v-if="it.bookPage" class="cq-pg">p.{{ it.bookPage }}</span>
    </div>

    <!-- ============ 過去問（資格学習）: ア〜エ ============ -->
    <template v-if="isExam && subs">
      <div class="ex-head">
        <span class="cq-label">{{ it.extra?.label }}</span>
        <span v-if="fieldLabel" class="ex-field" :class="it.extra?.field">{{ fieldLabel }}</span>
        <span v-if="it.extra?.points" class="ex-field">配点 {{ it.extra.points }}</span>
        <div v-if="it.hasProblemImage" v-seg class="ex-view" role="tablist" aria-label="問題の表示">
          <button :class="{ on: examView === 'orig' }" @click="setExamView('orig')">原本</button>
          <button :class="{ on: examView === 'text' }" @click="setExamView('text')">文字</button>
        </div>
      </div>
      <div v-if="hasLead" class="ex-lead" :class="{ open: showLead }">
        <button class="ex-lead-btn" :aria-expanded="showLead" @click="showLead = !showLead">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" :style="{ transform: showLead ? 'rotate(90deg)' : '' }"><path d="M9 6l6 6-6 6" /></svg>
          {{ it.section }} のリード文
        </button>
        <template v-if="showLead">
          <AuthImage zoom v-if="examView === 'orig' && it.extra?.leadImage" :src="cardsApi.imageUrl(it.id, 'lead', it.iv)" class="cq-img ex-orig" alt="リード文（原本）" />
          <p v-else class="ex-q ex-leadtext">{{ it.extra?.lead }}</p>
        </template>
      </div>
      <AuthImage zoom v-if="examView === 'orig' && it.hasProblemImage" :src="cardsApi.imageUrl(it.id, 'problem', it.iv)" class="cq-img ex-orig" alt="問題（原本）" />
      <template v-else>
        <p class="ex-q">{{ it.front }}</p>
        <div v-if="figureBlocks.length" class="ex-fig">
          <template v-for="(b, bi) in figureBlocks" :key="bi">
            <div v-if="'text' in b" class="ex-fig-t">{{ b.text }}</div>
            <div v-else class="ex-fig-tbl">
              <table>
                <tr v-for="(r, ri) in b.rows" :key="ri">
                  <td v-for="(c, ci) in r" :key="ci">{{ c }}</td>
                </tr>
              </table>
            </div>
          </template>
        </div>
        <div v-if="examHasFigure && it.hasProblemImage" class="ex-origfig">
          <button class="rv-judge" @click="showOrigFigure = !showOrigFigure">{{ showOrigFigure ? '原本の図を隠す' : '原本の図を表示' }}</button>
          <AuthImage zoom v-if="showOrigFigure" :src="cardsApi.imageUrl(it.id, 'problem', it.iv)" class="cq-img ex-orig" alt="問題（原本）" />
        </div>
      </template>
      <div class="cq-opts one ex-opts">
        <div v-for="o in subs[0]!.options" :key="o" class="cq-row">
          <button type="button" class="cq-num ex-num" :class="numClass(subs[0]!, o)" :disabled="answered" :aria-label="`${o} で回答`" @click="pick(subs[0]!, o)">{{ o }}</button>
          <button type="button" class="cq-opt" :class="optionClass(subs[0]!, o)" :disabled="answered" :title="answered ? undefined : 'タップで取り消し線（消去法）'" @click="toggleStrike(subs[0]!, o)">{{ choiceText(o) }}</button>
        </div>
      </div>
      <div v-if="answered" class="cq-ansbox ex-ans">
        <div class="ex-correct">
          <span class="ex-anslab">正解</span><b class="ex-ansletter">{{ subs[0]!.answer }}</b><span>{{ choiceText(subs[0]!.answer) }}</span>
        </div>
        <div v-if="it.extra?.point" class="ex-point"><span class="ex-anslab">要点</span>{{ it.extra.point }}</div>
        <div v-if="showExplainText" class="ex-explain">{{ it.extra?.explain }}</div>
        <AuthImage zoom v-if="showAnswerImage" :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="cq-img ex-zukai" :class="{ orig: explainIsImage }" :alt="explainIsImage ? '解説（原本）' : '図解'" />
        <p v-if="it.extra?.check" class="cq-hint">※ 文字起こしのメモ: {{ it.extra.check }}</p>
      </div>
      <!-- 計算用の書き込み欄（保存しない。解答後は正解・解説の下） -->
      <ScratchPad :pad-key="`card-${it.id}`" />
    </template>

    <!-- ============ 問題（画像）: 4 択 or 自己判定 ============ -->
    <template v-else-if="isMath || mode === 'image'">
      <div v-if="it.extra?.label" class="cq-label">{{ it.extra.label }}</div>
      <AuthImage zoom v-if="it.hasProblemImage" :src="cardsApi.imageUrl(it.id, 'problem', it.iv)" class="cq-img" alt="問題" />
      <p v-else class="cq-sent">{{ it.front }}</p>
      <!-- 計算用の書き込み欄（余白に手書き。保存しない） -->
      <ScratchPad v-if="isMath" :pad-key="`card-${it.id}`" />
      <template v-if="subs">
        <div v-for="s in subs" :key="s.key" class="cq-sub">
          <div class="cq-sub-head"><span v-if="s.label" class="cq-sub-lab dm">{{ s.label }}</span><span class="cq-sub-q">答えを選んでください</span></div>
          <div class="cq-opts" :class="{ one: longOptions(s) }">
            <div v-for="(o, oi) in s.options" :key="o" class="cq-row">
              <button type="button" class="cq-num" :class="numClass(s, o)" :disabled="answered" :aria-label="`${CIRCLED[oi]} で回答`" @click="pick(s, o)">{{ CIRCLED[oi] }}</button>
              <button type="button" class="cq-opt dm" :class="optionClass(s, o)" :disabled="answered" :title="answered ? undefined : 'タップで取り消し線（消去法）'" @click="toggleStrike(s, o)">{{ o }}</button>
            </div>
          </div>
        </div>
        <p v-if="it.extra?.partial" class="cq-hint">※ 読み取れた小問だけ 4 択です。残りの小問は「詳細を表示」の解説で確認してください。</p>
        <div v-if="answered" class="cq-detail">
          <button class="rv-judge" @click="showDetail = !showDetail">{{ showDetail ? '詳細を隠す' : '詳細を表示' }}</button>
          <div v-if="showDetail" class="cq-ansbox">
            <div class="cq-anslab">解説</div>
            <AuthImage zoom v-if="it.hasAnswerImage" :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="cq-img" alt="解説" />
            <p v-else class="cq-sent">（解説の画像はありません）</p>
          </div>
        </div>
      </template>
      <div v-else-if="showAnswer" class="cq-ansbox">
        <div class="cq-anslab">解答・解説</div>
        <AuthImage zoom v-if="it.hasAnswerImage" :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="cq-img" alt="解答" />
        <p v-else class="cq-sent">{{ it.back ?? '解答の画像はありません' }}</p>
      </div>
      <p v-else class="cq-hint">答えを考えてから「答えを見る」で解説を表示し、○／× を付けてください（この問題は答えを読み取れなかったので 4 択ではありません）</p>
    </template>

    <!-- ============ 囲み（表現）: 行ごとに 4 択 ============ -->
    <template v-else-if="isBox && subs">
      <div v-if="boxTitle" class="cq-boxtitle">{{ boxTitle }}</div>
      <div v-for="s in subs" :key="s.key" class="cq-sub">
        <div class="cq-sub-head">
          <span v-if="s.label" class="cq-sub-lab dm">{{ s.label }}</span>
          <span class="cq-sub-q" :class="{ dm: mode === 'en2ja' }" @click="mode === 'en2ja' && speak(s.prompt ?? '')">{{ s.prompt }}</span>
        </div>
        <div class="cq-opts" :class="{ one: longOptions(s) }">
          <div v-for="(o, oi) in s.options" :key="o" class="cq-row">
              <button type="button" class="cq-num" :class="numClass(s, o)" :disabled="answered" :aria-label="`${CIRCLED[oi]} で回答`" @click="pick(s, o)">{{ CIRCLED[oi] }}</button>
              <button type="button" class="cq-opt" :class="optionClass(s, o)" :disabled="answered" :title="answered ? undefined : 'タップで取り消し線（消去法）'" @click="toggleStrike(s, o)">{{ o }}</button>
            </div>
        </div>
      </div>
      <div v-if="answered" class="cq-ansbox">
        <div class="cq-anslab">囲みの内容</div>
        <table class="cq-rows">
          <tr v-for="(r, i) in it.extra?.rows ?? []" :key="i">
            <td class="dm" @click="speak(r.en)">{{ r.en }}</td>
            <td>{{ r.ja ?? '' }}</td>
          </tr>
        </table>
        <AuthImage v-if="it.hasAnswerImage" :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="cq-img sm" alt="教材" />
      </div>
    </template>

    <!-- ============ 例文・空所補充: 空所ごとに 4 択 ============ -->
    <template v-else-if="isFill && subs">
      <p v-if="it.back" class="cq-ja">{{ it.back }}</p>
      <p class="cq-sent dm">
        <template v-for="(p, i) in pieces" :key="i">
          <template v-if="p.text !== undefined">{{ p.text }}{{ ' ' }}</template>
          <template v-else>
{{ blankLead(p.blank!) }}<span v-if="answered" class="blank filled" :class="{ ng: !subCorrect(subs[p.blank!]!) }">{{ blankAnswer(p.blank!) }}</span><span v-else class="blank hole">{{ blanks.length > 1 ? `(${p.blank! + 1})` : '' }}{{ picked[subs[p.blank!]!.key] ?? '＿＿＿' }}</span>{{ blankTrail(p.blank!) }}{{ ' ' }}
          </template>
        </template>
        <button class="bare cq-spk" aria-label="読み上げ" title="読み上げ" @click="speak(it.front)">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M11 5L6 9H3v6h3l5 4z" /><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13" /></svg>
        </button>
      </p>
      <div v-for="s in subs" :key="s.key" class="cq-sub">
        <div v-if="s.label" class="cq-sub-head"><span class="cq-sub-lab dm">{{ s.label }}</span><span class="cq-sub-q">に入る語句</span></div>
        <div class="cq-opts" :class="{ one: longOptions(s) }">
          <div v-for="(o, oi) in s.options" :key="o" class="cq-row">
              <button type="button" class="cq-num" :class="numClass(s, o)" :disabled="answered" :aria-label="`${CIRCLED[oi]} で回答`" @click="pick(s, o)">{{ CIRCLED[oi] }}</button>
              <button type="button" class="cq-opt dm" :class="optionClass(s, o)" :disabled="answered" :title="answered ? undefined : 'タップで取り消し線（消去法）'" @click="toggleStrike(s, o)">{{ o }}</button>
            </div>
        </div>
      </div>
      <AuthImage v-if="answered && it.hasAnswerImage" :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="cq-img sm" alt="教材" />
    </template>

    <!-- ============ 例文・和訳: 4 択 ============ -->
    <template v-else-if="isTranslate && subs">
      <p class="cq-sent dm" title="タップで読み上げ" @click="speak(it.front)">
        {{ it.front }}
        <button class="bare cq-spk" aria-label="読み上げ" @click.stop="speak(it.front)">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M11 5L6 9H3v6h3l5 4z" /><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13" /></svg>
        </button>
      </p>
      <div v-for="s in subs" :key="s.key" class="cq-sub">
        <div class="cq-sub-head"><span class="cq-sub-q">正しい和訳を選んでください</span></div>
        <div class="cq-opts one">
          <div v-for="(o, oi) in s.options" :key="o" class="cq-row">
              <button type="button" class="cq-num" :class="numClass(s, o)" :disabled="answered" :aria-label="`${CIRCLED[oi]} で回答`" @click="pick(s, o)">{{ CIRCLED[oi] }}</button>
              <button type="button" class="cq-opt" :class="optionClass(s, o)" :disabled="answered" :title="answered ? undefined : 'タップで取り消し線（消去法）'" @click="toggleStrike(s, o)">{{ o }}</button>
            </div>
        </div>
      </div>
      <AuthImage v-if="answered && it.hasAnswerImage" :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="cq-img sm" alt="教材" />
    </template>

    <!-- ============ 自己判定（4 択にできないカード） ============ -->
    <template v-else>
      <p class="cq-sent" :class="{ dm: isEnglishFront, big: !isEnglishFront }" :title="isEnglishFront ? 'タップで読み上げ' : ''" @click="isEnglishFront && speak(frontText)">
        {{ frontText }}
        <button v-if="isEnglishFront" class="bare cq-spk" aria-label="読み上げ" @click.stop="speak(frontText)">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M11 5L6 9H3v6h3l5 4z" /><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13" /></svg>
        </button>
      </p>
      <p v-if="!showAnswer" class="cq-hint">{{ it.kind === 'example' ? (mode === 'fill' ? '空所にする語の無い例文です。和訳を考えてから「答えを見る」' : '和訳を考えてから「答えを見る」') : mode === 'ja2en' ? '英語の表現を思い出してから「答えを見る」' : '意味を思い出してから「答えを見る」' }}（この項目は 4 択にできないので自己判定です）</p>
      <div v-if="showAnswer" class="cq-ansbox">
        <div class="cq-anslab">答え</div>
        <p v-if="backText" class="cq-ans" :class="{ dm: mode === 'ja2en' }" @click="mode === 'ja2en' && speak(backText)">{{ backText }}</p>
        <p v-else-if="!it.hasAnswerImage" class="cq-ans faint">（文字の答えはありません。教材で確認してください）</p>
        <AuthImage v-if="it.hasAnswerImage" :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="cq-img sm" alt="教材" />
      </div>
    </template>

    <!-- ============ 解答後 ============ -->
    <div v-if="answered && result" class="cq-reveal">
      <div class="rv-top">
        <span class="rv-badge" :class="result.isCorrect ? (result.unsure ? 'un' : 'ok') : 'ng'">{{ result.isCorrect ? (result.unsure ? '正解（あいまい）' : '正解！') : gaveUp ? '不正解（わからない）' : '不正解' }}</span>
        <button v-if="result.isCorrect" class="rv-unsure" :class="{ on: result.unsure }" :aria-pressed="result.unsure" @click="emit('unsure', !result.unsure)">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l9 18H3z" /></svg>
          あいまい
        </button>
        <button v-if="subs && !gaveUp && !isExam" class="rv-judge" :title="isMath ? '読み取った答えが違っていたときなどに' : ''" @click="emit('override', !result.isCorrect)">{{ result.isCorrect ? '不正解にする' : '正解にする' }}</button>
      </div>
      <!-- 解説（詳細）の画像の編集（生徒ごとの差し替え。教材のページから切り出す／写真から／トリミング） -->
      <div class="cq-imgedit">
        <button class="rv-judge" :title="it.hasAnswerImage ? '解説の画像を差し替える（教材のページから切り出し・写真・トリミング）' : '解説の画像を追加する'" @click="editing = true">{{ it.hasAnswerImage ? (isExam ? (explainIsImage ? '解説の画像を編集' : '図解の画像を編集') : isMath ? '解説の画像を編集' : '教材の画像を編集') : '解説の画像を追加' }}</button>
        <span v-if="it.customImages?.includes('answer')" class="cq-custom">差し替え済み</span>
      </div>
      <div v-if="isMath && subs" class="cq-ja2">
        正解: <template v-for="(s, i) in subs" :key="s.key"><span v-if="i" class="sep">　</span><span v-if="s.label" class="dm">{{ s.label }} </span><span class="dm" style="font-weight: 700">{{ s.answer }}</span></template>
      </div>
      <div v-if="isFill && it.back" class="cq-ja2">{{ it.back }}</div>
      <!-- 例文の補足（× の誤文・書き換え・別の言い方） -->
      <div v-if="notes.length || notesJa.length" class="cq-notes">
        <div v-for="(n, i) in notes" :key="'n' + i" class="dm" :class="{ wrong: /^[×△]/.test(n) }">{{ n }}</div>
        <div v-for="(n, i) in notesJa" :key="'j' + i" class="ja">{{ n }}</div>
      </div>
    </div>

    <Teleport to="body">
      <Transition name="ui-modal">
        <CardImageEditor v-if="editing" :item="it" kind="answer" @close="editing = false" @saved="onImageSaved" />
      </Transition>
    </Teleport>

    <!-- ============ 下部固定: ○／×（自己判定のときだけ） ============ -->
    <Teleport v-if="selfJudge" defer to="#qf-fixed">
      <div class="cq-judge">
        <template v-if="peeked && !answered">
          <button class="judge ok" @click="judge(true)">○ 正解だった</button>
          <button class="judge ng" @click="judge(false)">× 間違えた</button>
        </template>
        <span v-else-if="!answered" class="cq-judge-hint">答えを考えてから、下の「答えを見る」で答えを表示して ○／× を付けてください</span>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.cq {
  padding: 22px 22px 24px;
  border-radius: 18px;
}
.cq-top {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 14px;
  font-size: 11.5px;
  color: var(--faint);
}
.cq-kind {
  padding: 2px 8px;
  border-radius: 99px;
  font-size: 11px;
  font-weight: 700;
  background: #eef1f6;
  color: #5b6b8c;
}
.cq-kind.example {
  background: #eef7f0;
  color: #3a8a5c;
}
.cq-kind.problem {
  background: #fff4e5;
  color: #b7681a;
}
.cq-no {
  font-weight: 700;
  color: #9aa1ab;
}
.cq-ch {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  max-width: 100%;
}
.cq-pg {
  margin-left: auto;
}
.cq-label {
  display: inline-block;
  margin-bottom: 8px;
  padding: 2px 10px;
  border-radius: 99px;
  background: #fdeef0;
  color: #c0444f;
  font-size: 12px;
  font-weight: 700;
}
.cq-boxtitle {
  margin: 0 0 10px;
  font-size: 14px;
  font-weight: 700;
  color: #4b5563;
}
.cq-sent {
  margin: 0;
  font-size: 19px;
  line-height: 1.75;
  color: #1c2024;
  word-break: break-word;
}
.cq-sent.big {
  font-size: 20px;
  font-weight: 600;
}
.cq-ja {
  margin: 0 0 10px;
  font-size: 15px;
  line-height: 1.7;
  color: #4b5563;
}
.cq-ja2 {
  margin-top: 8px;
  font-size: 14px;
  color: #4b5563;
  line-height: 1.6;
}
.cq-notes {
  margin-top: 10px;
  padding: 9px 12px;
  border-left: 3px solid #d8dce1;
  background: #f8f9fb;
  border-radius: 0 8px 8px 0;
  font-size: 13.5px;
  line-height: 1.6;
  color: #374151;
}
.cq-notes .wrong {
  color: #b4434f;
}
.cq-notes .ja {
  font-size: 12.5px;
  color: #6b7280;
}
.cq-hint {
  margin: 12px 0 0;
  font-size: 12px;
  color: var(--faint);
}
.cq-spk {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  margin-left: 4px;
  border-radius: 8px;
  color: #6b7280;
  vertical-align: middle;
}
.cq-spk:active {
  background: #f1f2f4;
}
.blank {
  display: inline-block;
  padding: 0 6px;
  margin: 0 2px;
  border-radius: 6px;
  font-weight: 700;
}
.blank.hole {
  min-width: 60px;
  border-bottom: 2px solid #3b50cc;
  border-radius: 6px 6px 0 0;
  background: #f4f6fb;
  color: #3b50cc;
  text-align: center;
}
.blank.filled {
  background: #eaf7ef;
  color: #1f7a45;
}
.blank.filled.ng {
  background: #fdeef0;
  color: #c0444f;
}
/* ---- 小問と選択肢 ---- */
.cq-sub {
  margin-top: 16px;
}
.cq-sub-head {
  display: flex;
  align-items: baseline;
  gap: 8px;
  margin-bottom: 8px;
  font-size: 15px;
  line-height: 1.6;
  color: #1c2024;
}
.cq-sub-lab {
  font-weight: 700;
  color: #3b50cc;
  flex-shrink: 0;
}
.cq-sub-q {
  font-weight: 600;
}
.cq-sub-q.dm {
  font-size: 17px;
}
.cq-opts {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}
.cq-opts.one {
  grid-template-columns: minmax(0, 1fr);
}
@media (max-width: 480px) {
  .cq-opts {
    grid-template-columns: minmax(0, 1fr);
  }
}
.cq-opt {
  min-height: 46px;
  padding: 9px 12px;
  border: 1.5px solid #e3e6ea;
  border-radius: 12px;
  background: #fff;
  color: #1c2024;
  font-size: 15px;
  line-height: 1.5;
  text-align: left;
  cursor: pointer;
  word-break: break-word;
  font-family: inherit;
}
.cq-opt.en {
  font-size: 16px;
}
.cq-opt.on {
  border-color: #3b50cc;
  background: #eef1fb;
  color: #2b3fb0;
  font-weight: 700;
}
.cq-opt.ok {
  border-color: #9ed4b3;
  background: #eaf7ef;
  color: #1f7a45;
  font-weight: 700;
}
.cq-opt.ng {
  border-color: #f0b8be;
  background: #fdeef0;
  color: #c0444f;
}
.cq-opt:disabled {
  cursor: default;
}
/* 消去法: タップで取り消し線（解答すると消える） */
.cq-opt.struck {
  text-decoration: line-through;
  text-decoration-thickness: 2px;
  text-decoration-color: #c0444f;
  color: #9aa1ab;
  background: #f6f7f9;
  border-color: #e3e6ea;
  font-weight: 400;
}
/* 選択肢の行: 左の番号ボタン（タップで回答）＋選択肢の本文（タップで取り消し線）。ユーザー指示 2026-12-02 */
.cq-row {
  display: flex;
  align-items: stretch;
  gap: 6px;
  min-width: 0;
}
.cq-num {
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
.cq-num.on {
  background: #3b50cc;
  border-color: #3b50cc;
  color: #fff;
}
.cq-num.ok {
  background: #eaf7ef;
  border-color: #9ed4b3;
  color: #1f7a45;
}
.cq-num.ng {
  background: #fdeef0;
  border-color: #f0b8be;
  color: #c0444f;
}
.cq-num:disabled {
  cursor: default;
}
.cq-num:not(.ok):not(.ng):disabled {
  background: #fff;
  border-color: #e3e6ea;
  color: #b4bac3;
}
.cq-row .cq-opt {
  flex: 1;
  min-width: 0;
}
.cq-imgedit {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 10px;
}
.cq-custom {
  font-size: 11px;
  color: #b7681a;
  background: #fff4e5;
  border-radius: 6px;
  padding: 2px 7px;
}
.cq-detail {
  margin-top: 14px;
}
.cq-rows {
  width: 100%;
  border-collapse: collapse;
  font-size: 14px;
}
.cq-rows td {
  padding: 5px 6px;
  border-top: 1px solid #f0f1f3;
  vertical-align: top;
  line-height: 1.5;
}
.cq-rows td:first-child {
  width: 45%;
  font-weight: 600;
}
.cq-ansbox {
  margin-top: 16px;
  padding-top: 14px;
  border-top: 1px dashed #e3e6ea;
}
.cq-anslab {
  font-size: 11px;
  font-weight: 700;
  color: #9aa1ab;
  margin-bottom: 6px;
}
.cq-ans {
  margin: 0 0 10px;
  font-size: 17px;
  line-height: 1.7;
  color: #1c2024;
  font-weight: 600;
}
.cq-ans.faint {
  color: var(--faint);
  font-weight: 400;
  font-size: 13px;
}
.cq-img {
  display: block;
  width: 100%;
  height: auto;
  border-radius: 8px;
  border: 1px solid #eceef1;
}
.cq-img.sm {
  margin-top: 6px;
}
.cq-reveal {
  margin-top: 16px;
  padding-top: 14px;
  border-top: 1px solid #f0f1f3;
}
.rv-top {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.rv-badge {
  display: inline-flex;
  align-items: center;
  padding: 5px 13px;
  border-radius: 99px;
  font-size: 13px;
  font-weight: 700;
}
.rv-badge.ok {
  background: #eaf7ef;
  color: #1f7a45;
}
.rv-badge.ng {
  background: #fdeef0;
  color: #c0444f;
}
.rv-badge.un {
  background: #e8effb;
  color: #2f5fc4;
}
.rv-unsure,
.rv-judge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  min-height: 34px;
  padding: 5px 12px;
  border: 1.5px solid #c9d6f2;
  border-radius: 99px;
  background: #fff;
  color: #2f5fc4;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.rv-unsure.on {
  background: #2f5fc4;
  border-color: #2f5fc4;
  color: #fff;
}
.rv-judge {
  border-color: #e3e6ea;
  color: #4b5563;
}
.cq-judge {
  display: flex;
  gap: 10px;
  align-items: center;
  flex-wrap: wrap;
}
.cq-judge-hint {
  font-size: 11.5px;
  color: var(--faint);
}
.judge {
  flex: 1;
  min-height: 50px;
  border: 1.5px solid #e3e6ea;
  border-radius: 12px;
  background: #fff;
  font-size: 15px;
  font-weight: 700;
  cursor: pointer;
}
.judge.ok {
  border-color: #9ed4b3;
  color: #1f7a45;
  background: #f3faf6;
}
.judge.ng {
  border-color: #f0b8be;
  color: #c0444f;
  background: #fef6f7;
}
/* ---- 過去問（資格学習） ---- */
.cq-kind.exam {
  background: #eaf3fb;
  color: #2f6fa8;
}
.ex-head {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}
.ex-head .cq-label {
  margin: 0;
}
.ex-field {
  padding: 2px 9px;
  border-radius: 99px;
  font-size: 11px;
  font-weight: 700;
  background: #eef1f6;
  color: #5b6b8c;
}
.ex-field.T {
  background: #eaf3fb;
  color: #2f6fa8;
}
.ex-field.M {
  background: #eef7f0;
  color: #3a8a5c;
}
.ex-field.S {
  background: #fff4e5;
  color: #b7681a;
}
.ex-view {
  display: flex;
  margin-left: auto;
  border: 1px solid #e3e6ea;
  border-radius: 9px;
  overflow: hidden;
}
.ex-view button {
  min-height: 30px;
  padding: 4px 12px;
  border: none;
  background: #fff;
  color: var(--mut);
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.ex-view button.on {
  background: #1c2024;
  color: #fff;
}
.ex-q {
  margin: 0;
  font-size: 16.5px;
  line-height: 1.8;
  color: #1c2024;
  white-space: pre-wrap;
  word-break: break-word;
}
.ex-fig {
  margin-top: 12px;
  padding: 10px 12px;
  border-radius: 10px;
  background: #f8f9fb;
  border: 1px solid #eceef1;
  font-size: 14px;
  line-height: 1.7;
  color: #374151;
  overflow-x: auto;
}
.ex-fig-t {
  white-space: pre-wrap;
  word-break: break-word;
}
.ex-fig-tbl table {
  border-collapse: collapse;
  margin: 4px 0;
}
.ex-fig-tbl td {
  padding: 3px 10px;
  border: 1px solid #d8dce1;
  background: #fff;
  white-space: nowrap;
}
.ex-origfig {
  margin-top: 10px;
}
.ex-origfig .cq-img {
  margin-top: 8px;
}
.cq-img.ex-orig {
  max-width: 860px;
}
.ex-opts {
  margin-top: 16px;
}
.ex-num {
  font-size: 15px;
}
.ex-opts .cq-opt {
  text-align: left;
  white-space: pre-wrap;
  line-height: 1.6;
}
.ex-ans {
  margin-top: 16px;
}
.ex-correct {
  display: flex;
  align-items: baseline;
  gap: 8px;
  flex-wrap: wrap;
  font-size: 15px;
  color: #1c2024;
}
.ex-anslab {
  display: inline-block;
  margin-right: 8px;
  padding: 1px 8px;
  border-radius: 6px;
  background: #eef0f9;
  color: #3b50cc;
  font-size: 11.5px;
  font-weight: 700;
  vertical-align: 2px;
}
.ex-ansletter {
  font-size: 20px;
  color: #3b50cc;
}
.ex-point {
  margin-top: 10px;
  padding: 8px 12px;
  border-left: 3px solid #f0b45a;
  border-radius: 0 8px 8px 0;
  background: #fffaf2;
  font-size: 14px;
  font-weight: 600;
  line-height: 1.65;
  color: #5a4520;
}
.ex-point .ex-anslab {
  background: #fdebd0;
  color: #b7681a;
}
.ex-explain {
  margin-top: 10px;
  font-size: 14px;
  line-height: 1.85;
  color: #374151;
  white-space: pre-wrap;
  word-break: break-word;
}
.cq-img.ex-zukai {
  margin-top: 12px;
  max-width: 640px;
}
.cq-img.ex-zukai.orig {
  width: auto;
  max-width: 100%;
}
/* 模試: 大問のリード文 */
.ex-lead {
  margin-bottom: 12px;
  padding: 8px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 12px;
  background: #fafbfc;
}
.ex-lead.open {
  background: #fff;
}
.ex-lead .cq-img,
.ex-lead .ex-q {
  margin-top: 8px;
}
.ex-lead-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 34px;
  padding: 4px 6px;
  border: none;
  background: none;
  color: #2f6fa8;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.ex-lead-btn svg {
  transition: transform 0.15s;
}
.ex-leadtext {
  font-size: 15px;
}
</style>
