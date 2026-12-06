<script setup lang="ts">
/**
 * 共テ対策の「解説」モーダル（解答後に下部の「解説」で開く。英語学習の GrammarExplain と同じ作り）。
 * 正解・判定（あいまい）・あなたの答え・解説を表示する。解説は「原本」（解答・解説冊子の切り抜き。タップで拡大・ピンチ・ドラッグ）か
 * 「文字」（文字起こし）。初期表示は問題の表示（原本／文字）に合わせる。「閉じる」（または右上の ×）でだけ閉じる。
 */
import { computed, ref, watch } from 'vue'
import AuthImage from '@/components/AuthImage.vue'
import type { CardAnswerResult } from '@/components/CardQuestion.vue'
import { cardsApi } from '@/api/cards'
import { examMarks } from '@/lib/cardChoices'
import { getExamView, type ExamView } from '@/lib/examView'
import type { CardItem } from '@/types'

const props = defineProps<{ item: CardItem; result: CardAnswerResult | null }>()
const emit = defineEmits<{ close: []; unsure: [unsure: boolean] }>()

const it = computed(() => props.item)
const marks = computed(() => examMarks(it.value))
const answer = computed(() => it.value.extra?.answer ?? '')
const choiceOf = (m: string) => {
  const i = marks.value.indexOf(m)
  return i >= 0 ? (it.value.extra?.choices?.[i] ?? '') : ''
}
const hasImage = computed(() => it.value.hasAnswerImage)
const hasText = computed(() => !!it.value.extra?.explain)
const view = ref<ExamView>('orig')
function resetView() {
  const v = getExamView()
  view.value = v === 'text' ? (hasText.value ? 'text' : 'orig') : hasImage.value ? 'orig' : 'text'
}
watch(() => it.value.id, resetView, { immediate: true })
const showMine = computed(() => !!props.result && !props.result.isCorrect && !!props.result.answer && props.result.answer !== 'わからない')
</script>

<template>
  <div class="overlay ui-overlay ui-sheet">
    <div class="ex-modal ui-panel">
      <div class="ex-head">
        <span class="ex-title">解説</span>
        <span class="ex-no">{{ it.extra?.label }}</span>
        <span class="ex-ch">{{ it.chapter }}<template v-if="it.section"> ／ {{ it.section }}</template></span>
        <button class="ex-x" aria-label="閉じる" @click="emit('close')">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
        </button>
      </div>
      <div class="ex-body">
        <!-- 正解 -->
        <div class="ex-row" style="margin-top: 0">
          <span class="ex-lab">正解</span>
          <span class="ex-strong">{{ answer }}</span>
          <span v-if="choiceOf(answer)" class="ex-ctext">{{ choiceOf(answer) }}</span>
        </div>
        <!-- 判定 -->
        <div v-if="result" class="ex-row">
          <span class="ex-lab">判定</span>
          <span class="ex-badge" :class="result.isCorrect ? (result.unsure ? 'un' : 'ok') : 'ng'">{{ result.isCorrect ? (result.unsure ? '正解（あいまい）' : '正解') : result.answer === 'わからない' ? '不正解（わからない）' : '不正解' }}</span>
          <button v-if="result.isCorrect" class="ex-judge" :class="{ un: result.unsure }" @click="emit('unsure', !result.unsure)">{{ result.unsure ? 'あいまいを外す' : 'あいまい' }}</button>
          <span v-if="it.extra?.points" class="ex-pt">配点 {{ it.extra.points }}</span>
        </div>
        <div v-if="showMine && result" class="ex-mine">
          <span class="ex-lab">あなたの答え</span><b>{{ result.answer }}</b><span class="ex-ctext">{{ choiceOf(result.answer ?? '') }}</span>
        </div>

        <!-- 解説（原本の切り抜き／文字） -->
        <div class="ex-exh">
          <span class="ex-exh-t">解説</span>
          <div v-if="hasImage && hasText" v-seg class="ex-view" role="tablist" aria-label="解説の表示">
            <button :class="{ on: view === 'orig' }" @click="view = 'orig'">原本</button>
            <button :class="{ on: view === 'text' }" @click="view = 'text'">文字</button>
          </div>
        </div>
        <AuthImage v-if="view === 'orig' && hasImage" zoom :src="cardsApi.imageUrl(it.id, 'answer', it.iv)" class="ex-img" :alt="`${it.chapter} ${it.section ?? ''} ${it.extra?.label ?? ''} 解説`" />
        <p v-else-if="hasText" class="ex-text">{{ it.extra?.explain }}</p>
        <p v-else class="ex-none">この問題の解説はありません</p>
        <p v-if="it.extra?.check" class="ex-check">※ 文字起こしのメモ: {{ it.extra.check }}</p>
      </div>
      <div class="ex-btns">
        <button class="ex-close" @click="emit('close')">閉じる</button>
      </div>
    </div>
  </div>
</template>

<style scoped>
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
.ex-modal {
  background: #fff;
  border-radius: 16px;
  padding: 18px 22px 20px;
  width: 100%;
  max-width: 760px;
  max-height: 88vh;
  display: flex;
  flex-direction: column;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.2);
}
.ex-head {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
  flex-wrap: wrap;
}
.ex-title {
  font-size: 15px;
  font-weight: 700;
}
.ex-no {
  font-size: 12.5px;
  font-weight: 700;
  color: #9aa1ab;
}
.ex-ch {
  font-size: 11.5px;
  color: var(--faint);
}
.ex-x {
  margin-left: auto;
  width: 32px;
  height: 32px;
  border: none;
  border-radius: 50%;
  background: #f2f3f5;
  color: #6b7280;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  flex-shrink: 0;
}
.ex-body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
}
.ex-row {
  display: flex;
  align-items: baseline;
  gap: 10px;
  flex-wrap: wrap;
  margin-top: 12px;
  font-size: 15px;
  line-height: 1.7;
}
.ex-lab {
  flex-shrink: 0;
  font-size: 11px;
  font-weight: 700;
  color: #5b6b8c;
  background: #eef1f6;
  padding: 1px 8px;
  border-radius: 99px;
  align-self: center;
}
.ex-strong {
  font-weight: 700;
  font-size: 18px;
  color: var(--primary);
}
.ex-ctext {
  flex: 1 1 260px;
  min-width: 0;
  white-space: pre-wrap;
  word-break: break-word;
}
.ex-badge {
  display: inline-flex;
  padding: 3px 11px;
  border-radius: 99px;
  font-size: 12.5px;
  font-weight: 700;
  align-self: center;
}
.ex-badge.ok {
  background: #eaf7ef;
  color: #1f7a45;
}
.ex-badge.ng {
  background: #fdeef0;
  color: #c0444f;
}
.ex-badge.un {
  background: #e8effb;
  color: #2f5fc4;
}
.ex-judge {
  border: 1px solid #e3e6ea;
  background: #fff;
  border-radius: 8px;
  padding: 5px 10px;
  font-size: 12px;
  font-weight: 600;
  color: #4b5563;
  cursor: pointer;
  align-self: center;
}
.ex-judge.un {
  border-color: #2f5fc4;
  color: #2f5fc4;
}
.ex-pt {
  align-self: center;
  font-size: 12px;
  font-weight: 700;
  color: #b7681a;
}
.ex-mine {
  display: flex;
  align-items: baseline;
  gap: 10px;
  flex-wrap: wrap;
  margin-top: 8px;
  font-size: 14px;
  color: #c0444f;
}
.ex-exh {
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 18px 0 8px;
  padding-top: 12px;
  border-top: 1px solid #f0f1f3;
}
.ex-exh-t {
  font-size: 13px;
  font-weight: 700;
  color: #4b5563;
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
.ex-img {
  display: block;
  width: 100%;
  height: auto;
  border-radius: 8px;
  border: 1px solid #eceef1;
}
.ex-text {
  margin: 0;
  font-size: 14.5px;
  line-height: 1.85;
  color: #1c2024;
  white-space: pre-wrap;
  word-break: break-word;
}
.ex-none {
  margin: 0;
  font-size: 13px;
  color: var(--faint);
}
.ex-check {
  margin: 10px 0 0;
  font-size: 12px;
  color: #b7681a;
}
.ex-btns {
  display: flex;
  gap: 10px;
  margin-top: 16px;
}
.ex-close {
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
</style>
