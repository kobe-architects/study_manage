<script setup lang="ts">
/**
 * 英文法・語法の 1 問を形式ごとに表示して解答させるカード（全画面出題 QuizFullscreen の中で使う）。
 * 問題文はカード（本体）に、選択肢・番号・語句のチップは画面下部の固定領域（#qf-fixed に Teleport）に出す。
 *   選択（choice）   … 下部固定の選択肢をタップで即採点。PC は 1〜5 キー
 *   誤り指摘（error） … 文中の ①〜⑤ の下線部をそのままタップ。下部固定に番号ボタンも並べる
 *   語句整序（order） … 下部固定の語句チップを順にタップして文中の空所に並べる。並べた語句はタップで戻す・ドラッグで前後に移動。
 *                        不足語は入力して追加。「解答」は下部のボタン（親が submit() を呼ぶ）
 *   空所補充（fill）  … 空所がそのまま入力欄（空所と正答の数が合わないときは下に入力欄）。Enter で次の欄・解答
 *   画像（image）    … 語い以降の Part・ファーストステップ。教材の問題を画像で表示。選択肢の数と正解が分かる問題は下部固定の①〜
 *                        （choices があれば ア〜）で解答、answers がある問題（ファーストステップの記入）は画像の下の入力欄に答えて「解答」、
 *                        どちらも無い問題は「答えを見る」で解答欄の画像を見て ○／× を自分で付ける（自己判定）
 * 解答後は正誤と正解だけを簡潔に表示する（和訳・出典などの解説は親の「解説」モーダル）。
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AuthImage from '@/components/AuthImage.vue'
import { grammarApi } from '@/api/grammar'
import {
  CIRCLED,
  FORMAT_INFO,
  answerSegments,
  blankCount,
  blankHints,
  choiceFillParts,
  errorTokens,
  fillAnswerParts,
  fillInline,
  fillInputCount,
  gradeFill,
  gradeOrder,
  orderSlot,
  splitBlanks,
  splitCorrection,
  splitLeadingNote,
  ulSegments,
} from '@/lib/grammar'
import { haptic } from '@/lib/native'
import type { GrammarQuestion } from '@/types'

export interface GrammarAnswerResult {
  isCorrect: boolean
  /** 生徒の答え（表示用） */
  answer: string | null
  /** 自己判定で変更した */
  overridden: boolean
  /** 「あいまい」（正解だったが自信がない）を付けた。チェックシートでは青の日付になる */
  unsure: boolean
}

const props = defineProps<{
  question: GrammarQuestion
  result: GrammarAnswerResult | null
}>()
const emit = defineEmits<{
  answer: [payload: { isCorrect: boolean; answer: string | null }]
  /** 「解答」ボタンを押せる状態か（整序・空所補充） */
  canSubmit: [ok: boolean]
  /** 正解のときの「あいまい」の付け外し */
  unsure: [unsure: boolean]
}>()

const q = computed(() => props.question)
const revealed = computed(() => !!props.result)
const fmt = computed(() => FORMAT_INFO[q.value.format])
/** 問題文の先頭の〔指示〕は指示欄に出し、英文だけを大きく表示する */
const lead = computed(() => splitLeadingNote(q.value.question))
const sentenceText = computed(() => lead.value.text)
/** 画像出題で ①〜 のボタンで解答できるか（選択肢の数と正解が分かっている） */
const imageChoice = computed(() => q.value.format === 'image' && !!q.value.choiceCount && q.value.answerIndex !== null)
/** 画像出題で答えを入力して自動採点できるか（ファーストステップの記入） */
const imageTyped = computed(() => q.value.format === 'image' && !imageChoice.value && !!q.value.answers?.length)
/** 画像出題の ①〜 のボタンの表示（ファーストステップは ア〜エ） */
const choiceLabel = (i: number) => q.value.choices?.[i] ?? CIRCLED[i] ?? String(i + 1)
/** 画像出題の解答欄の見出し（ファーストステップは大問の答えの行なので、どの番号を見るかを示す） */
const answerImageLabel = computed(() => (q.value.book === 'first_step' ? `解答欄（${(q.value.source ?? '').split('・')[1] ?? ''} の答えを見てください）` : `解答欄（No.${q.value.no} の行を見てください）`))
const peeked = ref(false) // 画像出題（自己判定）: 答えを見た

// ---- 形式ごとの入力状態 ----
const selected = ref<number | null>(null) // choice / error（-1 = わからない）
const chosen = ref<{ text: string; from: number | null }[]>([]) // order（from = チップ番号、null = 入力した語）
const extraWord = ref('')
const inputs = ref<string[]>([]) // fill
const blankEls = ref<HTMLInputElement[]>([])

function reset() {
  selected.value = null
  chosen.value = []
  extraWord.value = ''
  peeked.value = false
  inputs.value = Array(fillInputCount(q.value)).fill('')
  // 回答済みの問題に戻ってきたときは選んだ番号などを復元する
  const a = props.result?.answer ?? ''
  if ((q.value.format === 'choice' || q.value.format === 'error' || imageChoice.value) && a) {
    const i = q.value.choices ? q.value.choices.indexOf(a.split(' ')[0] ?? '') : CIRCLED.indexOf(a[0] ?? '')
    selected.value = a === 'わからない' ? -1 : i >= 0 ? i : null
  }
  if ((q.value.format === 'fill' || imageTyped.value) && a && a !== 'わからない') {
    const parts = a.split(' / ')
    if (parts.length === inputs.value.length) inputs.value = parts
  }
  if (q.value.format === 'order' && a && a !== 'わからない') {
    chosen.value = a.split(' ').map((t) => ({ text: t, from: null }))
  }
  if (!revealed.value && (q.value.format === 'fill' || imageTyped.value)) focusBlank(0)
}
watch(() => q.value.id, reset)
onMounted(reset)

function focusBlank(i: number) {
  // PC だけ自動でフォーカス（スマホはキーボードが勝手に出ないようにする）
  if (window.matchMedia('(pointer: coarse)').matches) return
  nextTick(() => blankEls.value[i]?.focus())
}

// ---- 選択・誤り指摘 ----
const choices = computed(() => (q.value.format === 'image' ? Array.from({ length: q.value.choiceCount ?? 0 }, (_, i) => String(i + 1)) : (q.value.choices ?? [])))
function pick(i: number) {
  if (revealed.value) return
  selected.value = i
  haptic()
  const ok = i === q.value.answerIndex
  emit('answer', { isCorrect: ok, answer: i < 0 ? 'わからない' : q.value.format === 'image' ? choiceLabel(i) : `${CIRCLED[i]} ${choices.value[i] ?? ''}`.trim() })
}
/**
 * 選択（choice）は消去法で答える: 選択肢をタップすると取り消し線（もう一度で戻る）、残り 1 つになったら下の「回答」で解答。
 * 取り消し線は一時的な印で記録しない（ユーザー指示 2026-12-01）
 */
const struck = ref<Set<number>>(new Set())
function toggleStrike(i: number) {
  if (revealed.value) return
  const n = new Set(struck.value)
  if (n.has(i)) n.delete(i)
  else n.add(i)
  struck.value = n
  haptic()
}
/** 取り消していない選択肢の番号 */
const remainingChoices = computed(() => choices.value.map((_, i) => i).filter((i) => !struck.value.has(i)))
/** 残り 1 つになった選択肢で解答 */
function answerRemaining() {
  if (revealed.value || remainingChoices.value.length !== 1) return
  pick(remainingChoices.value[0]!)
}
watch(() => q.value.id, () => (struck.value = new Set()))
function choiceClass(i: number) {
  if (!revealed.value) return { sel: remainingChoices.value.length === 1 && remainingChoices.value[0] === i, struck: struck.value.has(i) }
  return { ok: i === q.value.answerIndex, ng: selected.value === i && i !== q.value.answerIndex, dim: i !== q.value.answerIndex && i !== selected.value }
}

// 選択: 文中の空所（正解後は答えを埋める）
const sentencePieces = computed(() => splitBlanks(sentenceText.value))
/** 空所ごとの頭文字のヒント（語い・イディオムの「(c- )」） */
const hints = computed(() => blankHints(sentenceText.value))
const choiceParts = computed(() => (revealed.value ? choiceFillParts(q.value) : null))

// 誤り指摘: 文のトークン
const errTokens = computed(() => errorTokens(q.value))
const correction = computed(() => splitCorrection(q.value.answerText))

// ---- 語句整序 ----
const slot = computed(() => orderSlot(sentenceText.value))
const slotEl = ref<HTMLElement | null>(null)
const usedChip = computed(() => new Set(chosen.value.map((c) => c.from).filter((x): x is number => x !== null)))
function addChip(i: number) {
  if (revealed.value || usedChip.value.has(i)) return
  chosen.value = [...chosen.value, { text: choices.value[i] ?? '', from: i }]
  haptic()
}
function removeChosen(i: number) {
  if (revealed.value || suppressClick) return
  chosen.value = chosen.value.filter((_, j) => j !== i)
}
function undoChip() {
  if (revealed.value || !chosen.value.length) return
  chosen.value = chosen.value.slice(0, -1)
}
function clearChips() {
  if (revealed.value) return
  chosen.value = []
}
function addExtraWord() {
  const w = extraWord.value.trim()
  if (!w || revealed.value) return
  chosen.value = [...chosen.value, { text: w, from: null }]
  extraWord.value = ''
}
const chosenText = computed(() => chosen.value.map((c) => c.text).join(' '))
function submitOrder() {
  if (revealed.value || !chosen.value.length) return
  emit('answer', { isCorrect: gradeOrder(q.value, chosen.value.map((c) => c.text)), answer: chosenText.value })
}
const orderAnswer = computed(() => answerSegments(q.value.answerText ?? ''))

// 並べた語句のドラッグ移動（ポインタ操作。少し動かすとドラッグ開始、動かさずに離せばタップ＝戻す）
let drag: { index: number; x0: number; y0: number; active: boolean } | null = null
let suppressClick = false
const dragIndex = ref(-1)
function onChipDown(e: PointerEvent, i: number) {
  if (revealed.value) return
  drag = { index: i, x0: e.clientX, y0: e.clientY, active: false }
  ;(e.currentTarget as HTMLElement).setPointerCapture(e.pointerId)
}
function onChipMove(e: PointerEvent) {
  if (!drag) return
  if (!drag.active) {
    if (Math.hypot(e.clientX - drag.x0, e.clientY - drag.y0) < 6) return
    drag.active = true
    dragIndex.value = drag.index
    haptic()
  }
  e.preventDefault()
  const target = insertIndexAt(e.clientX, e.clientY, drag.index)
  if (target !== drag.index) {
    const list = chosen.value.slice()
    const [item] = list.splice(drag.index, 1)
    list.splice(target, 0, item!)
    chosen.value = list
    drag.index = target
    dragIndex.value = target
  }
}
function onChipUp() {
  if (!drag) return
  const wasActive = drag.active
  drag = null
  dragIndex.value = -1
  if (wasActive) {
    // ドラッグ直後の click で語句が戻らないようにする
    suppressClick = true
    setTimeout(() => (suppressClick = false), 0)
  }
}
/** ポインタ位置（読む順: 上の行が先、同じ行は左が先）から、ドラッグ中の語句を入れる位置を求める */
function insertIndexAt(x: number, y: number, from: number): number {
  const els = Array.from(slotEl.value?.querySelectorAll<HTMLElement>('.slot-chip') ?? [])
  const others = els.map((el, idx) => ({ r: el.getBoundingClientRect(), idx })).filter((o) => o.idx !== from)
  let p = others.length
  for (let k = 0; k < others.length; k++) {
    const r = others[k]!.r
    if (y < r.top || (y <= r.bottom && x < r.left + r.width / 2)) {
      p = k
      break
    }
  }
  return p
}

// ---- 空所補充 ----
const inline = computed(() => fillInline(q.value))
const fillCount = computed(() => fillInputCount(q.value))
const fillParts = computed(() => (revealed.value ? fillAnswerParts(q.value) : null))
const filled = computed(() => inputs.value.length > 0 && inputs.value.every((v) => v.trim() !== ''))
function onBlankEnter(i: number) {
  if (revealed.value) return
  // 空の欄があればそこへ移動、全部埋まっていれば解答
  const empty = inputs.value.findIndex((v, j) => j !== i && v.trim() === '')
  if (empty >= 0) {
    blankEls.value[empty]?.focus()
    return
  }
  submitFill()
}
function submitFill() {
  if (revealed.value || !filled.value) return
  emit('answer', { isCorrect: gradeFill(q.value, inputs.value), answer: inputs.value.map((v) => v.trim()).join(' / ') })
  blankEls.value.forEach((el) => el?.blur())
}
const fillAnswerLabel = computed(() => (q.value.answers ?? []).map((alts) => alts.join(' / ')).join('，'))

// ---- 親（下部の固定ボタン）から呼ぶ ----
const canSubmit = computed(() => {
  if (revealed.value) return false
  if (q.value.format === 'order') return chosen.value.length > 0
  if (q.value.format === 'choice') return remainingChoices.value.length === 1
  if (q.value.format === 'fill' || imageTyped.value) return filled.value
  if (q.value.format === 'image' && !imageChoice.value) return !peeked.value // 「答えを見る」
  return false
})
watch(canSubmit, (v) => emit('canSubmit', v), { immediate: true })
function submit() {
  if (q.value.format === 'order') submitOrder()
  else if (q.value.format === 'choice') answerRemaining()
  else if (q.value.format === 'fill' || imageTyped.value) submitFill()
  else if (q.value.format === 'image' && !imageChoice.value) peeked.value = true
}
/** 画像出題（自己判定）: 答えを見てから ○／× を付ける */
function judge(ok: boolean) {
  if (revealed.value) return
  haptic()
  emit('answer', { isCorrect: ok, answer: ok ? '○（自己判定）' : '×（自己判定）' })
}
function giveUp() {
  if (revealed.value) return
  if (q.value.format === 'choice' || q.value.format === 'error' || imageChoice.value) selected.value = -1
  emit('answer', { isCorrect: false, answer: 'わからない' })
}
defineExpose({ submit, giveUp })

// ---- キーボード（PC）: 1〜5 で選択、Enter で解答、Backspace で整序を 1 つ戻す（次へ・前へは親） ----
function onKey(e: KeyboardEvent) {
  if (revealed.value) return
  const t = e.target as HTMLElement | null
  if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA')) return
  if (/^[1-9]$/.test(e.key) && (q.value.format === 'choice' || q.value.format === 'error' || imageChoice.value)) {
    const i = Number(e.key) - 1
    // 選択（4 択）は数字キーで取り消し線の付け外し、Enter で回答。誤り指摘・画像の番号選択は従来どおり即解答
    if (i < choices.value.length) (q.value.format === 'choice' ? toggleStrike : pick)(i)
  } else if (e.key === 'Enter' && canSubmit.value) {
    e.preventDefault()
    submit()
  } else if (e.key === 'Backspace' && q.value.format === 'order') {
    e.preventDefault()
    undoChip()
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <div class="gq card">
    <!-- 見出し: 番号・章・Theme・形式・重要度 -->
    <div class="gq-meta">
      <span class="dm gq-no">No.{{ q.no }}</span>
      <span class="gq-ch">{{ q.chapter }}</span>
      <span class="gq-th">{{ q.book === 'first_step' ? q.source : `Theme ${q.theme}` }}</span>
      <span class="gq-fmt" :style="{ background: fmt.bg, color: fmt.fg }">{{ q.formatLabel }}</span>
      <span v-if="q.importance" class="gq-imp">{{ q.importance }}</span>
    </div>

    <!-- 日本文・指示 -->
    <!-- ファーストステップは指示が問題画像に含まれているので文字では出さない（OCR の文字は検索用） -->
    <div v-if="(q.instruction && q.book !== 'first_step') || lead.note || q.format === 'error'" class="gq-inst">
      <div v-if="lead.note">〔{{ lead.note }}〕</div>
      <div v-if="q.instruction">{{ q.instruction }}</div>
      <div v-else-if="q.format === 'error'">誤りを含む下線部を選べ</div>
    </div>

    <!-- 発音・アクセント: 文字に起こした選択肢に加えて教材の切り抜き（下線の位置がわかる）も見せる -->
    <AuthImage v-if="q.format === 'choice' && q.book === 'pronunciation' && q.hasProblemImage" :src="grammarApi.imageUrl(q.id, 'problem')" class="gq-img" alt="問題" />
    <!-- ============ 選択: 文（空所は正解後に埋まる）。発音問題のように文が無いときは出さない ============ -->
    <p v-if="q.format === 'choice' && sentenceText" class="gq-sent dm">
      <template v-for="(piece, i) in sentencePieces" :key="i"><template v-for="(s, k) in ulSegments(piece)" :key="k"><u v-if="s.u">{{ s.t }}</u><template v-else>{{ s.t }}</template></template><span v-if="i < sentencePieces.length - 1" class="blank" :class="{ filled: !!choiceParts }">{{ choiceParts ? choiceParts[i] : (hints[i] ?? '') }}</span></template>
    </p>

    <!-- ============ 誤り指摘: 文中の下線部をタップ ============ -->
    <p v-else-if="q.format === 'error'" class="gq-sent dm">
      <template v-for="(t, i) in errTokens" :key="i">
        <template v-if="t.kind === 'text'">{{ t.text }}</template>
        <template v-else>
          <button class="seg" :class="choiceClass(t.idx)" :disabled="revealed" @click="pick(t.idx)"><span class="seg-n">{{ CIRCLED[t.idx] }}</span><span class="seg-t">{{ t.text }}</span></button>{{ t.rest }}
        </template>
      </template>
    </p>

    <!-- ============ 語句整序: 文中の空所に並べる ============ -->
    <template v-else-if="q.format === 'order'">
      <p class="gq-sent dm">
        <template v-if="slot">{{ slot.before }}<span ref="slotEl" class="slot" :class="{ empty: !chosen.length }">
          <template v-if="chosen.length"><button v-for="(c, i) in chosen" :key="i" class="slot-chip" :class="{ extra: c.from === null, drag: dragIndex === i }" :disabled="revealed" @pointerdown="onChipDown($event, i)" @pointermove="onChipMove" @pointerup="onChipUp" @pointercancel="onChipUp" @click="removeChosen(i)">{{ c.text }}</button></template>
          <span v-else class="slot-ph">下の語句をタップして並べる</span>
        </span>{{ slot.after }}</template>
        <template v-else>{{ sentenceText }}</template>
      </p>
      <div v-if="!slot" ref="slotEl" class="slot-row" :class="{ empty: !chosen.length }">
        <template v-if="chosen.length"><button v-for="(c, i) in chosen" :key="i" class="slot-chip" :class="{ extra: c.from === null, drag: dragIndex === i }" :disabled="revealed" @pointerdown="onChipDown($event, i)" @pointermove="onChipMove" @pointerup="onChipUp" @pointercancel="onChipUp" @click="removeChosen(i)">{{ c.text }}</button></template>
        <span v-else class="slot-ph">下の語句をタップして並べる</span>
      </div>
      <div v-if="!revealed && chosen.length" class="gq-hint">語句をタップで戻す・ドラッグで前後に移動</div>
    </template>

    <!-- ============ 画像出題（語い以降の Part） ============ -->
    <template v-else-if="q.format === 'image'">
      <AuthImage v-if="q.hasProblemImage" :src="grammarApi.imageUrl(q.id, 'problem')" class="gq-img" alt="問題" />
      <p v-else class="gq-sent dm">{{ sentenceText }}</p>
      <!-- 記入（ファーストステップ）: 画像の下の入力欄に答える。空所が複数なら (1)(2)… -->
      <div v-if="imageTyped && !revealed" class="gq-fill-row">
        <template v-for="i in fillCount" :key="i">
          <span v-if="fillCount > 1" class="fill-n">({{ i }})</span>
          <input :ref="(el) => { if (el) blankEls[i - 1] = el as HTMLInputElement }" v-model="inputs[i - 1]" class="gq-blank dm wide" placeholder="答えを入力" autocapitalize="off" autocorrect="off" autocomplete="off" spellcheck="false" :enterkeyhint="i === fillCount ? 'done' : 'next'" @keydown.enter.prevent="onBlankEnter(i - 1)" />
        </template>
      </div>
      <div v-if="(peeked || (revealed && !imageTyped && !imageChoice)) && q.hasAnswerImage" class="gq-ansimg">
        <div class="gq-anslab">{{ answerImageLabel }}</div>
        <AuthImage :src="grammarApi.imageUrl(q.id, 'answer')" class="gq-img" alt="解答" />
      </div>
    </template>

    <!-- ============ 空所補充: 空所がそのまま入力欄 ============ -->
    <template v-else>
      <p class="gq-sent dm">
        <template v-if="inline">
          <template v-for="(piece, i) in sentencePieces" :key="i">{{ piece }}<template v-if="i < sentencePieces.length - 1">
            <span v-if="revealed" class="blank filled" :class="{ ng: !result?.isCorrect }">{{ fillParts ? fillParts[i] : '' }}</span>
            <input v-else :ref="(el) => { if (el) blankEls[i] = el as HTMLInputElement }" v-model="inputs[i]" class="gq-blank dm" :placeholder="hints[i] ?? (fillCount > 1 ? `(${i + 1})` : '')" autocapitalize="off" autocorrect="off" autocomplete="off" spellcheck="false" :enterkeyhint="i === fillCount - 1 ? 'done' : 'next'" @keydown.enter.prevent="onBlankEnter(i)" />
          </template></template>
        </template>
        <template v-else>{{ sentenceText }}</template>
      </p>
      <div v-if="!inline && !revealed" class="gq-fill-row">
        <template v-for="i in fillCount" :key="i">
          <span v-if="fillCount > 1" class="fill-n">({{ i }})</span>
          <input :ref="(el) => { if (el) blankEls[i - 1] = el as HTMLInputElement }" v-model="inputs[i - 1]" class="gq-blank dm wide" :placeholder="blankCount(q.question) > 1 && fillCount === 1 ? '共通の 1 語' : '答えを入力'" autocapitalize="off" autocorrect="off" autocomplete="off" spellcheck="false" :enterkeyhint="i === fillCount ? 'done' : 'next'" @keydown.enter.prevent="onBlankEnter(i - 1)" />
        </template>
      </div>
    </template>

    <!-- ============ 解答後（正誤と正解だけ。解説は下の「解説」） ============ -->
    <div v-if="revealed && result" class="gq-reveal">
      <div class="rv-top">
        <span class="rv-badge" :class="result.isCorrect ? (result.unsure ? 'un' : 'ok') : 'ng'">{{ result.isCorrect ? (result.unsure ? '正解（あいまい）' : '正解！') : '不正解' }}</span>
        <!-- 正解のときだけ: 自信がなければ「あいまい」を付ける（チェックシートで青の日付になる） -->
        <button v-if="result.isCorrect" class="rv-unsure" :class="{ on: result.unsure }" :aria-pressed="result.unsure" @click="emit('unsure', !result.unsure)">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l9 18H3z" /></svg>
          あいまい
        </button>
      </div>
      <div class="rv-ans">
        <span class="rv-lab">正解</span>
        <template v-if="q.format === 'choice'"><span class="dm rv-strong">{{ CIRCLED[q.answerIndex ?? 0] }} <template v-for="(s, k) in ulSegments(q.answerText ?? '')" :key="k"><u v-if="s.u" class="ul">{{ s.t }}</u><template v-else>{{ s.t }}</template></template></span></template>
        <template v-else-if="q.format === 'error'">
          <span class="dm rv-strong">{{ CIRCLED[q.answerIndex ?? 0] }} {{ correction ? correction.from : q.answerText }}</span>
          <span v-if="correction" class="dm rv-fix">→ {{ correction.to }}</span>
        </template>
        <template v-else-if="q.format === 'order'">
          <span class="dm"><template v-for="(s, i) in orderAnswer" :key="i"><span :class="{ 'rv-strong': s.hl }">{{ s.text }}</span></template></span>
        </template>
        <template v-else-if="q.format === 'image'">
          <span v-if="imageChoice" class="dm rv-strong">{{ choiceLabel(q.answerIndex ?? 0) }}</span>
          <span v-else-if="imageTyped" class="dm rv-strong">{{ fillAnswerLabel }}</span>
          <span v-else class="dm">{{ q.answerText || '上の解答欄を見てください' }}</span>
        </template>
        <template v-else><span class="dm rv-strong">{{ fillAnswerLabel }}</span></template>
      </div>
      <div v-if="q.answerNote" class="rv-note">〔{{ q.answerNote }}〕</div>
    </div>

    <!-- ============ 下部固定: 選択肢・番号・語句チップ ============ -->
    <Teleport v-if="q.format !== 'fill' && !imageTyped" defer to="#qf-fixed">
      <div class="gq-fixed">
        <div v-if="q.format === 'image' && imageChoice" class="gq-nums">
          <button v-for="(_, i) in choices" :key="i" class="num" :class="choiceClass(i)" :disabled="revealed" @click="pick(i)">{{ choiceLabel(i) }}</button>
          <span class="gq-nums-hint">問題の{{ q.choices ? 'ア〜' : '①〜' }}から選んでください</span>
        </div>
        <div v-else-if="q.format === 'image'" class="gq-judge">
          <template v-if="peeked && !revealed">
            <button class="judge ok" @click="judge(true)">○ 正解だった</button>
            <button class="judge ng" @click="judge(false)">× 間違えた</button>
          </template>
          <span v-else-if="!revealed" class="gq-nums-hint">答えを考えてから、下の「答えを見る」で解答欄を表示して ○／× を付けてください</span>
        </div>
        <div v-else-if="q.format === 'choice'" class="gq-choices">
          <!-- 消去法: タップで取り消し線（もう一度で戻る）。残り 1 つになったら下の「回答」 -->
          <button v-for="(c, i) in choices" :key="i" class="gq-choice" :class="choiceClass(i)" :disabled="revealed" @click="toggleStrike(i)">
            <span class="n dm">{{ CIRCLED[i] }}</span>
            <span class="t dm"><template v-for="(s, k) in ulSegments(c)" :key="k"><u v-if="s.u" class="ul">{{ s.t }}</u><template v-else>{{ s.t }}</template></template></span>
            <span class="mk">{{ revealed ? (i === q.answerIndex ? '○' : selected === i ? '×' : '') : '' }}</span>
          </button>
          <div v-if="!revealed" class="gq-answer-row">
            <span class="gq-answer-hint">{{ remainingChoices.length === 1 ? '残った選択肢で回答します' : '違うと思う選択肢をタップして消していき、残り 1 つにしてください' }}</span>
            <button type="button" class="gq-answer" :disabled="remainingChoices.length !== 1" @click="answerRemaining">回答</button>
          </div>
        </div>
        <div v-else-if="q.format === 'error'" class="gq-nums">
          <button v-for="(c, i) in choices" :key="i" class="num" :class="choiceClass(i)" :disabled="revealed" :title="c" @click="pick(i)">{{ CIRCLED[i] }}</button>
          <span class="gq-nums-hint">文中の下線部をタップしても選べます</span>
        </div>
        <template v-else-if="q.format === 'order'">
          <div class="gq-chips">
            <button v-for="(c, i) in choices" :key="i" class="chip dm" :class="{ used: usedChip.has(i) }" :disabled="revealed || usedChip.has(i)" @click="addChip(i)">{{ c }}</button>
          </div>
          <div v-if="!revealed" class="gq-tools">
            <input v-if="q.missing.length" v-model="extraWord" class="gq-extra dm" placeholder="不足している語を入力して追加" autocapitalize="off" autocorrect="off" autocomplete="off" spellcheck="false" enterkeyhint="done" @keydown.enter.prevent="addExtraWord" />
            <button v-if="q.missing.length" class="tool-btn" :disabled="!extraWord.trim()" @click="addExtraWord">追加</button>
            <span style="flex: 1"></span>
            <button class="tool-btn" :disabled="!chosen.length" @click="undoChip">1つ戻す</button>
            <button class="tool-btn" :disabled="!chosen.length" @click="clearChips">クリア</button>
          </div>
        </template>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.gq {
  padding: 20px 22px 22px;
  border-radius: 18px;
}
.gq-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 12px;
  font-size: 12px;
  color: var(--faint);
}
.gq-no {
  font-weight: 700;
  color: var(--ink);
  font-size: 13px;
}
.gq-fmt,
.gq-imp {
  font-size: 11px;
  font-weight: 600;
  padding: 2px 8px;
  border-radius: 99px;
}
.gq-imp {
  background: #fff4e5;
  color: #b7681a;
}
.gq-inst {
  font-size: 14px;
  color: #4b5563;
  background: #f8f9fb;
  border-radius: 10px;
  padding: 9px 13px;
  margin-bottom: 12px;
  line-height: 1.6;
}
.gq-sent {
  margin: 0;
  font-size: 18px;
  line-height: 1.9;
  color: var(--ink);
  word-break: normal;
  overflow-wrap: anywhere;
}
.gq-hint {
  margin-top: 8px;
  font-size: 11.5px;
  color: var(--faint);
}
/* 空所 */
.blank {
  display: inline-block;
  min-width: 64px;
  margin: 0 3px;
  padding: 0 6px;
  border-bottom: 2px solid #9aa1ab;
  line-height: 1.4;
  vertical-align: baseline;
  text-align: center;
}
.blank.filled {
  color: var(--primary);
  font-weight: 700;
  border-bottom-color: var(--primary);
}
.blank.filled.ng {
  color: #2e9d62;
  border-bottom-color: #2e9d62;
}
.gq-blank {
  width: clamp(96px, 8.5em, 190px);
  margin: 0 3px;
  padding: 4px 8px;
  border: none;
  border-bottom: 2px solid #3b50cc;
  border-radius: 6px 6px 0 0;
  background: #f1f3fb;
  font-size: 17px;
  text-align: center;
  outline: none;
  vertical-align: baseline;
}
.gq-blank.wide {
  width: min(100%, 260px);
  margin: 0;
}
.gq-blank:focus {
  background: #e8ecfb;
}
.gq-fill-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-top: 14px;
}
.fill-n {
  font-size: 13px;
  color: var(--mut);
}

/* 下部固定: 選択肢 */
.ul {
  text-decoration: underline;
  text-decoration-thickness: 2px;
  text-underline-offset: 3px;
  color: #cf5563;
}
.gq-choices {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.gq-answer-row {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 6px;
}
.gq-answer-hint {
  flex: 1;
  font-size: 11.5px;
  color: var(--faint);
  line-height: 1.4;
}
.gq-answer {
  min-width: 120px;
  padding: 11px 22px;
  border: none;
  border-radius: 12px;
  background: #1c2024;
  color: #fff;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.gq-answer:disabled {
  background: #e3e6ea;
  color: #9aa1ab;
  cursor: default;
}
.gq-choice.struck {
  color: #9aa1ab;
  background: #f6f7f9;
}
.gq-choice.struck .t {
  text-decoration: line-through;
  text-decoration-thickness: 2px;
  text-decoration-color: #c0444f;
}
.gq-choice {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  min-height: 46px;
  padding: 10px 15px;
  border: 1.5px solid #e3e6ea;
  border-radius: 12px;
  background: #fff;
  font-size: 15.5px;
  text-align: left;
  color: var(--ink);
  cursor: pointer;
}
.gq-choice .n {
  font-weight: 700;
  color: #9aa1ab;
  flex-shrink: 0;
}
.gq-choice .t {
  flex: 1;
  line-height: 1.5;
}
.gq-choice .mk {
  font-weight: 700;
  min-width: 16px;
  text-align: right;
}
.gq-choice:disabled {
  cursor: default;
}
.gq-choice.sel {
  border-color: #1c2024;
}
.gq-choice.ok,
.seg.ok,
.num.ok {
  border-color: #9ed4b3;
  background: #eaf7ef;
  color: #1f7a45;
}
.gq-choice.ok .n,
.gq-choice.ok .mk {
  color: #1f7a45;
}
.gq-choice.ng,
.seg.ng,
.num.ng {
  border-color: #f0b8be;
  background: #fdeef0;
  color: #c0444f;
}
.gq-choice.ng .mk {
  color: #c0444f;
}
.gq-choice.dim,
.num.dim {
  color: #9aa1ab;
}

/* 誤り指摘: 文中の下線部 */
.seg {
  display: inline;
  margin: 0 1px;
  padding: 3px 4px 1px;
  border: none;
  border-bottom: 2px solid #9aa1ab;
  border-radius: 6px 6px 0 0;
  background: transparent;
  font: inherit;
  color: inherit;
  cursor: pointer;
  line-height: inherit;
  -webkit-tap-highlight-color: rgba(59, 80, 204, 0.15);
}
.seg .seg-n {
  font-size: 0.8em;
  color: #3b50cc;
  margin-right: 2px;
  vertical-align: super;
}
.seg.sel {
  background: #e8ecfb;
  border-bottom-color: #3b50cc;
}
.seg.ok {
  border-bottom-color: #2e9d62;
}
.seg.ng {
  border-bottom-color: #cf5563;
  text-decoration: line-through;
  text-decoration-color: #cf5563;
}
.seg:disabled {
  cursor: default;
}
.gq-nums {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.gq-nums-hint {
  font-size: 11.5px;
  color: var(--faint);
}
.num {
  width: 48px;
  height: 48px;
  border: 1.5px solid #e3e6ea;
  border-radius: 50%;
  background: #fff;
  font-size: 20px;
  cursor: pointer;
  color: var(--ink);
}
.num.sel {
  border-color: #1c2024;
  background: #1c2024;
  color: #fff;
}
.num:disabled {
  cursor: default;
}

/* 語句整序: 文中の空所 */
.slot {
  display: inline;
  padding: 2px 6px;
  border-bottom: 2px solid #3b50cc;
  border-radius: 6px 6px 0 0;
  background: #f1f3fb;
  box-decoration-break: clone;
  -webkit-box-decoration-break: clone;
  line-height: 2.2;
}
.slot.empty {
  padding: 2px 10px;
}
.slot-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  min-height: 44px;
  align-items: center;
  padding: 6px 10px;
  margin-top: 12px;
  border-radius: 10px;
  background: #f1f3fb;
  border-bottom: 2px solid #3b50cc;
}
.slot-ph {
  font-size: 13px;
  color: #8a93b4;
}
.slot-chip {
  display: inline-block;
  margin: 0 3px 2px 0;
  padding: 2px 9px;
  border: none;
  border-radius: 8px;
  background: #3b50cc;
  color: #fff;
  font: inherit;
  font-size: 0.92em;
  line-height: 1.6;
  cursor: grab;
  touch-action: none;
  -webkit-user-select: none;
  user-select: none;
}
.slot-chip.extra {
  background: #d98a2b;
}
.slot-chip.drag {
  transform: scale(1.06);
  box-shadow: 0 6px 16px rgba(59, 80, 204, 0.35);
  opacity: 0.92;
  cursor: grabbing;
}
.slot-chip:disabled {
  cursor: default;
}

/* 下部固定: 語句チップと道具 */
.gq-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.chip {
  min-height: 42px;
  padding: 8px 15px;
  border: 1.5px solid #d8dce1;
  border-radius: 99px;
  background: #fff;
  font-size: 15.5px;
  color: var(--ink);
  cursor: pointer;
}
.chip.used {
  opacity: 0.28;
  cursor: default;
}
.gq-tools {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 10px;
  flex-wrap: wrap;
}
.gq-extra {
  flex: 1 1 180px;
  min-width: 0;
  padding: 9px 12px;
  border: 1.5px solid #e3e6ea;
  border-radius: 10px;
  font-size: 16px;
  outline: none;
}
.gq-extra:focus {
  border-color: #3b50cc;
}
.tool-btn {
  padding: 9px 13px;
  border: 1px solid #e3e6ea;
  border-radius: 10px;
  background: #fff;
  color: #6b7280;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
}
.tool-btn:disabled {
  opacity: 0.45;
  cursor: default;
}

/* 画像出題 */
.gq-img {
  display: block;
  width: 100%;
  height: auto;
  border-radius: 8px;
  border: 1px solid #eceef1;
}
.gq-ansimg {
  margin-top: 14px;
}
.gq-anslab {
  font-size: 11.5px;
  color: var(--mut);
  margin-bottom: 6px;
}
.gq-judge {
  display: flex;
  gap: 10px;
  align-items: center;
  flex-wrap: wrap;
}
.judge {
  flex: 1;
  min-height: 50px;
  padding: 10px 16px;
  border: 1.5px solid #e3e6ea;
  border-radius: 12px;
  background: #fff;
  font-size: 16px;
  font-weight: 700;
  cursor: pointer;
}
.judge.ok {
  color: #1f7a45;
  border-color: #9ed4b3;
}
.judge.ng {
  color: #c0444f;
  border-color: #f0b8be;
}

/* 解答後 */
.gq-reveal {
  margin-top: 16px;
  padding-top: 14px;
  border-top: 1px solid #f0f1f3;
}
.rv-top {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 10px;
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
/* 「あいまい」切替（正解のときだけ） */
.rv-unsure {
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
.rv-unsure.on {
  background: #2f5fc4;
  border-color: #2f5fc4;
  color: #fff;
}
.rv-ans {
  display: flex;
  align-items: baseline;
  gap: 10px;
  flex-wrap: wrap;
  font-size: 16px;
  line-height: 1.7;
}
.rv-lab {
  flex-shrink: 0;
  font-size: 11px;
  font-weight: 700;
  color: #5b6b8c;
  background: #eef1f6;
  padding: 1px 8px;
  border-radius: 99px;
  align-self: center;
}
.rv-strong {
  font-weight: 700;
  color: var(--primary);
}
.rv-fix {
  font-weight: 700;
  color: #1f7a45;
}
.rv-note {
  margin-top: 4px;
  font-size: 12.5px;
  color: #b7681a;
}

/* 指で操作する端末は押しやすい大きさに */
@media (pointer: coarse) {
  .gq-choice {
    min-height: 52px;
    font-size: 16px;
  }
  .chip {
    min-height: 46px;
    font-size: 16px;
  }
  .num {
    width: 52px;
    height: 52px;
  }
  .seg {
    padding: 5px 6px 3px;
  }
  .slot-chip {
    padding: 4px 11px;
  }
  .tool-btn {
    min-height: 42px;
  }
}
@media (max-width: 600px) {
  .gq {
    padding: 16px 16px 18px;
  }
  .gq-sent {
    font-size: 17px;
  }
  .gq-choice {
    padding: 9px 13px;
  }
}
</style>
