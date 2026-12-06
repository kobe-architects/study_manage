<script setup lang="ts">
/**
 * 共テ対策（subject=kyotest・kind=exam）の 1 問。英語学習（GrammarQuestionCard）と同じ作り（ユーザー指示 2026-12-06）:
 *   カード（本体）には問題（既定は原本の切り抜き。「原本／文字」で文字起こしに切り替え・端末に記憶）と、大問のリード文（開閉。問1 は開いた状態）。
 *   選択肢は画面下部の固定領域（#qf-fixed に Teleport）。左の ①〜 をタップでそのまま解答、選択肢の文をタップで消去法の取り消し線。キーボードは 1〜9。
 *   選択肢は「閉じる／開く」で畳める（既定は開いた状態。閉じても ①〜 の番号は 1 行に並べて解答できる。ユーザー指示 2026-12-07）。
 *   解答後はカードに正誤・「あいまい」・正解だけを出し、解説は親の下部「解説」から KyotestExplain で開く。計算メモは出さない。
 * 原本の切り抜き・リード文の画像はタップで拡大表示（ピンチ・ドラッグ。ImageViewerHost）。
 */
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AuthImage from '@/components/AuthImage.vue'
import type { CardAnswerResult } from '@/components/CardQuestion.vue'
import { cardsApi } from '@/api/cards'
import { examMarks } from '@/lib/cardChoices'
import { choicesCollapsed, getExamView, setExamView as storeExamView, type ExamView } from '@/lib/examView'
import { haptic } from '@/lib/native'
import type { CardItem } from '@/types'

const props = defineProps<{ item: CardItem; result: CardAnswerResult | null }>()
const emit = defineEmits<{
  answer: [payload: { isCorrect: boolean; answer: string | null }]
  unsure: [unsure: boolean]
}>()

const it = computed(() => props.item)
const answered = computed(() => !!props.result)
const marks = computed(() => examMarks(it.value))
const choices = computed(() => it.value.extra?.choices ?? [])
const answer = computed(() => it.value.extra?.answer ?? '')
const answerIndex = computed(() => marks.value.indexOf(answer.value))
const choiceText = (i: number) => choices.value[i] ?? ''

/** 問題の見せ方（原本／文字）。既定は原本 */
const view = ref<ExamView>(getExamView())
function setView(v: ExamView) {
  view.value = v
  storeExamView(v)
}
const showOrig = computed(() => view.value === 'orig' && it.value.hasProblemImage)

/** 大問のリード文（問1 は開いた状態） */
const hasLead = computed(() => !!it.value.extra?.lead || !!it.value.extra?.leadImage)
const showLead = ref(false)

/** 下部の選択肢を閉じているか（既定は開いた状態。開閉は次の問題でもそのまま） */
const collapsed = ref(choicesCollapsed.value)
function toggleCollapsed() {
  collapsed.value = !collapsed.value
  choicesCollapsed.value = collapsed.value
  haptic()
}

/** 選んだ番号（わからないは -1） */
const selected = ref<number | null>(null)
/** 消去法の取り消し線（一時的な印。記録しない） */
const struck = ref<Set<number>>(new Set())

function reset() {
  selected.value = null
  struck.value = new Set()
  showLead.value = it.value.extra?.q === 1
}
watch(() => it.value.id, reset, { immediate: true })

function pick(i: number) {
  if (answered.value || i < 0 || i >= marks.value.length) return
  selected.value = i
  haptic()
  emit('answer', { isCorrect: i === answerIndex.value, answer: marks.value[i] ?? null })
}
function toggleStrike(i: number) {
  if (answered.value) return
  const n = new Set(struck.value)
  if (n.has(i)) n.delete(i)
  else n.add(i)
  struck.value = n
  haptic()
}
/** 選択肢の数（文が無い問題も記号の数だけ出す） */
const count = computed(() => Math.max(choices.value.length, answerIndex.value + 1, 2))
const rows = computed(() => marks.value.slice(0, count.value))

/** わからない: 正解を見せて不正解にする */
function giveUp() {
  if (answered.value) return
  selected.value = -1
  emit('answer', { isCorrect: false, answer: 'わからない' })
}
/** 親の主ボタン用（選択肢をタップした時点で解答済みなので何もしない） */
function submit() {}
defineExpose({ submit, giveUp })

const numClass = (i: number) => ({
  ok: answered.value && i === answerIndex.value,
  ng: answered.value && selected.value === i && i !== answerIndex.value,
})
const choiceClass = (i: number) => ({
  struck: !answered.value && struck.value.has(i),
  ok: answered.value && i === answerIndex.value,
  ng: answered.value && selected.value === i && i !== answerIndex.value,
})

// ---- キーボード（PC）: 1〜9 で回答（次へ・前へは親） ----
function onKey(e: KeyboardEvent) {
  if (answered.value) return
  const t = e.target as HTMLElement | null
  if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA')) return
  if (/^[1-9]$/.test(e.key)) {
    const i = Number(e.key) - 1
    if (i < rows.value.length) {
      e.preventDefault()
      pick(i)
    }
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <div class="kq card">
    <div class="kq-meta">
      <span class="kq-kind">{{ it.extra?.kindLabel ?? '模試' }}</span>
      <span class="kq-no">{{ it.extra?.label }}</span>
      <span class="kq-ch">{{ it.chapter }}<template v-if="it.section"> ／ {{ it.section }}</template></span>
      <span v-if="it.extra?.points" class="kq-pt">配点 {{ it.extra.points }}</span>
      <div v-if="it.hasProblemImage" v-seg class="kq-view" role="tablist" aria-label="問題の表示">
        <button :class="{ on: view === 'orig' }" @click="setView('orig')">原本</button>
        <button :class="{ on: view === 'text' }" @click="setView('text')">文字</button>
      </div>
    </div>

    <!-- 大問のリード文（開閉） -->
    <div v-if="hasLead" class="kq-lead" :class="{ open: showLead }">
      <button class="kq-lead-btn" :aria-expanded="showLead" @click="showLead = !showLead">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" :style="{ transform: showLead ? 'rotate(90deg)' : '' }"><path d="M9 6l6 6-6 6" /></svg>
        {{ it.section }} のリード文
      </button>
      <template v-if="showLead">
        <AuthImage v-if="view === 'orig' && it.extra?.leadImage" zoom :src="cardsApi.imageUrl(it.id, 'lead', it.iv)" class="kq-img" :alt="`${it.chapter} ${it.section ?? ''} リード文`" />
        <p v-else class="kq-q kq-leadtext">{{ it.extra?.lead }}</p>
      </template>
    </div>

    <!-- 問題（原本の切り抜きはタップで拡大） -->
    <AuthImage v-if="showOrig" zoom :src="cardsApi.imageUrl(it.id, 'problem', it.iv)" class="kq-img" :alt="`${it.chapter} ${it.section ?? ''} ${it.extra?.label ?? ''}`" />
    <p v-else class="kq-q">{{ it.front }}</p>

    <!-- ============ 解答後（正誤と正解だけ。解説は下の「解説」） ============ -->
    <div v-if="answered && result" class="kq-reveal">
      <div class="rv-top">
        <span class="rv-badge" :class="result.isCorrect ? (result.unsure ? 'un' : 'ok') : 'ng'">{{ result.isCorrect ? (result.unsure ? '正解（あいまい）' : '正解！') : selected === -1 || result.answer === 'わからない' ? '不正解（わからない）' : '不正解' }}</span>
        <!-- 正解のときだけ: 自信がなければ「あいまい」を付ける（チェックシートで青の日付になる） -->
        <button v-if="result.isCorrect" class="rv-unsure" :class="{ on: result.unsure }" :aria-pressed="result.unsure" @click="emit('unsure', !result.unsure)">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l9 18H3z" /></svg>
          あいまい
        </button>
      </div>
      <div class="rv-ans">
        <span class="rv-lab">正解</span>
        <span class="rv-strong">{{ answer }}</span>
        <span v-if="choiceText(answerIndex)" class="rv-text">{{ choiceText(answerIndex) }}</span>
      </div>
    </div>

    <!-- ============ 下部固定: 選択肢（左の番号で回答、本文タップで消去法） ============ -->
    <Teleport defer to="#qf-fixed">
      <!-- 選択肢の開閉（閉じても ①〜 の番号だけは並べて、そのまま解答できる） -->
      <div class="kq-bar" :class="{ closed: collapsed }">
        <span v-if="!collapsed" class="kq-bar-t">選択肢</span>
        <div v-if="collapsed" class="kq-mini">
          <button v-for="(m, i) in rows" :key="m" type="button" class="kq-num sm" :class="numClass(i)" :disabled="answered" :aria-label="`${m} で回答`" @click="pick(i)">{{ m }}</button>
        </div>
        <button type="button" class="kq-fold" :aria-expanded="!collapsed" @click="toggleCollapsed">
          {{ collapsed ? '開く' : '閉じる' }}
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" :style="{ transform: collapsed ? 'rotate(180deg)' : '' }"><path d="M6 9l6 6 6-6" /></svg>
        </button>
      </div>
      <div v-if="!collapsed" class="kq-choices">
        <div v-for="(m, i) in rows" :key="m" class="kq-row">
          <button type="button" class="kq-num" :class="numClass(i)" :disabled="answered" :aria-label="`${m} で回答`" @click="pick(i)">{{ m }}</button>
          <button type="button" class="kq-choice" :class="choiceClass(i)" :disabled="answered" :title="answered ? undefined : 'タップで取り消し線（消去法）'" @click="toggleStrike(i)">
            <span class="t">{{ choiceText(i) || '（問題の選択肢を見てください）' }}</span>
            <span class="mk">{{ answered ? (i === answerIndex ? '○' : selected === i ? '×' : '') : '' }}</span>
          </button>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.kq {
  padding: 18px 20px 20px;
  border-radius: 18px;
}
.kq-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 12px;
  font-size: 12px;
  color: var(--faint);
}
.kq-kind {
  padding: 2px 8px;
  border-radius: 99px;
  font-size: 11px;
  font-weight: 700;
  background: #eaf3fb;
  color: #2f6fa8;
}
.kq-no {
  font-weight: 700;
  color: var(--ink);
  font-size: 13px;
}
.kq-pt {
  padding: 2px 8px;
  border-radius: 99px;
  font-size: 11px;
  font-weight: 700;
  background: #fff4e5;
  color: #b7681a;
}
.kq-view {
  display: flex;
  margin-left: auto;
  border: 1px solid #e3e6ea;
  border-radius: 9px;
  overflow: hidden;
}
.kq-view button {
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
.kq-view button.on {
  background: #1c2024;
  color: #fff;
}
.kq-img {
  display: block;
  width: 100%;
  height: auto;
  border-radius: 8px;
  border: 1px solid #eceef1;
}
.kq-q {
  margin: 0;
  font-size: 16px;
  line-height: 1.8;
  color: #1c2024;
  white-space: pre-wrap;
  word-break: break-word;
}
.kq-lead {
  margin-bottom: 12px;
  padding: 8px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 12px;
  background: #fafbfc;
}
.kq-lead.open {
  background: #fff;
}
.kq-lead .kq-img,
.kq-lead .kq-q {
  margin-top: 8px;
}
.kq-lead-btn {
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
.kq-lead-btn svg {
  transition: transform 0.15s;
}
.kq-leadtext {
  font-size: 15px;
}

/* 選択肢の開閉バー */
.kq-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}
.kq-bar.closed {
  margin-bottom: 0;
}
.kq-bar-t {
  flex-shrink: 0;
  font-size: 11.5px;
  font-weight: 700;
  color: var(--faint);
}
.kq-mini {
  flex: 1;
  min-width: 0;
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}
.kq-num.sm {
  width: 40px;
  min-height: 40px;
  font-size: 17px;
}
.kq-fold {
  flex-shrink: 0;
  margin-left: auto;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-height: 32px;
  padding: 4px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 99px;
  background: #fff;
  color: #4b5563;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.kq-fold svg {
  transition: transform 0.15s;
}
/* 下部固定の選択肢（英語学習と同じ見た目） */
.kq-choices {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.kq-row {
  display: flex;
  align-items: stretch;
  gap: 6px;
  min-width: 0;
}
.kq-num {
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
.kq-num.ok {
  background: #eaf7ef;
  border-color: #9ed4b3;
  color: #1f7a45;
}
.kq-num.ng {
  background: #fdeef0;
  border-color: #f0b8be;
  color: #c0444f;
}
.kq-num:disabled {
  cursor: default;
}
.kq-num:not(.ok):not(.ng):disabled {
  background: #fff;
  border-color: #e3e6ea;
  color: #b4bac3;
}
.kq-choice {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 12px;
  min-height: 46px;
  padding: 9px 14px;
  border: 1.5px solid #e3e6ea;
  border-radius: 12px;
  background: #fff;
  font-size: 14.5px;
  text-align: left;
  color: var(--ink);
  cursor: pointer;
  font-family: inherit;
}
.kq-choice .t {
  flex: 1;
  line-height: 1.55;
  white-space: pre-wrap;
  word-break: break-word;
}
.kq-choice .mk {
  font-weight: 700;
  min-width: 16px;
  text-align: right;
}
.kq-choice:disabled {
  cursor: default;
}
.kq-choice.struck {
  color: #9aa1ab;
  background: #f6f7f9;
}
.kq-choice.struck .t {
  text-decoration: line-through;
  text-decoration-thickness: 2px;
  text-decoration-color: #c0444f;
}
.kq-choice.ok {
  border-color: #9ed4b3;
  background: #eaf7ef;
  color: #1f7a45;
}
.kq-choice.ng {
  border-color: #f0b8be;
  background: #fdeef0;
  color: #c0444f;
}

/* 解答後 */
.kq-reveal {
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
  font-size: 15.5px;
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
  font-size: 18px;
  color: var(--primary);
}
.rv-text {
  flex: 1 1 260px;
  min-width: 0;
  white-space: pre-wrap;
  word-break: break-word;
}

/* 指で操作する端末は押しやすい大きさに */
@media (max-width: 420px) {
  .kq-num.sm {
    width: 37px;
    min-height: 40px;
  }
  .kq-mini {
    gap: 5px;
  }
}
@media (pointer: coarse) {
  .kq-choice {
    min-height: 52px;
  }
  .kq-num {
    width: 52px;
    min-height: 52px;
  }
}
</style>
