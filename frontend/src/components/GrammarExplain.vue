<script setup lang="ts">
/**
 * 英文法・語法の「解説」モーダル（解答後に下部の「解説」で開く）。
 * 完成した英文（読み上げ可）・正解の詳細・注記・あなたの答え・和訳・出典・備考を表示し、
 * 整序・空所補充は自動採点が合わないときの自己判定（正解にする／不正解にする）もここでできる。
 * 「詳細解説」を押すと、教材の解説ページの該当部分の画像をさらに上の横広のモーダルで表示する（OCR の文字は出さない）。
 * どちらのモーダルも「閉じる」（または右上の ×）でだけ閉じる（背景のタップやスワイプでは閉じない）。
 * tutor を渡すと講師用（チェックシートの ○△× をタップしたとき）: 上に問題文と選択肢、下に生徒の回答履歴を出し、判定の変更はできない。
 */
import { computed, ref, watch } from 'vue'
import AuthImage from '@/components/AuthImage.vue'
import type { GrammarAnswerResult } from '@/components/GrammarQuestionCard.vue'
import { grammarApi } from '@/api/grammar'
import { speak } from '@/lib/design'
import { CIRCLED, FORMAT_INFO, answerSegments, blankHints, completedSentence, errorTokens, noText, plainText, speechText, splitBlanks, splitCorrection, splitLeadingNote, themeText, ulSegments } from '@/lib/grammar'
import type { GrammarAttemptInfo, GrammarQuestion } from '@/types'

/** 講師用の表示: 生徒の回答履歴（古い順・全回）と、シートでタップした日（YYYY-MM-DD。履歴でその日の回を強調する） */
export interface TutorExplainInfo {
  attempts: GrammarAttemptInfo[]
  date: string | null
}

/** simple: 大問まとめ出題（ファーストステップ）用。解答編の答えの画像と詳細解説だけを出す（正解・判定の行は大問カード側） */
const props = defineProps<{ question: GrammarQuestion; result: GrammarAnswerResult | null; simple?: boolean; tutor?: TutorExplainInfo | null }>()
const emit = defineEmits<{ close: []; override: [isCorrect: boolean]; unsure: [unsure: boolean] }>()

const q = computed(() => props.question)
const isTutor = computed(() => !!props.tutor)

// ---- 講師用: 問題文の表示（解答カードと同じ区切り方。空所は「(　)」・誤り指摘は ①〜 の下線部・整序は語句のチップ） ----
const fmt = computed(() => FORMAT_INFO[q.value.format])
const lead = computed(() => splitLeadingNote(q.value.question))
const pieces = computed(() => splitBlanks(lead.value.text))
const hints = computed(() => blankHints(lead.value.text))
const errTokens = computed(() => (q.value.format === 'error' ? errorTokens(q.value) : []))
/** 画像出題の ①〜（ファーストステップは ア〜）のラベル */
const choiceLabel = (i: number) => q.value.choices?.[i] ?? CIRCLED[i] ?? String(i + 1)
/** 生徒が選んだ番号（選択・誤り指摘は答えの先頭の丸数字、画像の記号選択はラベル）。分からなければ -1 */
const pickedIndex = computed(() => {
  const a = props.result?.answer ?? ''
  if (!a) return -1
  if (q.value.format === 'choice' || q.value.format === 'error') return CIRCLED.indexOf(a.charAt(0))
  if (imageChoice.value) {
    for (let i = 0; i < (q.value.choiceCount ?? 0); i++) if (choiceLabel(i) === a) return i
  }
  return -1
})
/** 選択肢の見た目（正解＝青、生徒が選んだ不正解＝赤） */
function choiceState(i: number): 'ok' | 'ng' | '' {
  if (i === q.value.answerIndex) return 'ok'
  return pickedIndex.value === i ? 'ng' : ''
}

// ---- 講師用: 回答履歴（端末の時刻で表示。シートでタップした日の回を強調） ----
function localDate(iso: string | null): string {
  if (!iso) return ''
  const d = new Date(iso)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
const history = computed(() =>
  (props.tutor?.attempts ?? []).map((a) => {
    const d = a.answeredAt ? new Date(a.answeredAt) : null
    return {
      id: a.id,
      when: d ? `${d.getFullYear()}/${d.getMonth() + 1}/${d.getDate()} ${d.getHours()}:${String(d.getMinutes()).padStart(2, '0')}` : '',
      status: a.isCorrect ? (a.isUnsure ? 'un' : 'ok') : 'ng',
      label: a.isCorrect ? (a.isUnsure ? '△ あいまい' : '○ 正解') : '× 不正解',
      answer: a.answer,
      secs: a.elapsedMs !== null ? `${Math.round(a.elapsedMs / 100) / 10}秒` : '',
      hit: !!props.tutor?.date && localDate(a.answeredAt) === props.tutor.date,
    }
  }),
)
const tappedLabel = computed(() => {
  const d = props.tutor?.date
  if (!d) return ''
  const m = d.match(/^(\d{4})-(\d{2})-(\d{2})/)
  return m ? `${Number(m[1])}/${Number(m[2])}/${Number(m[3])}` : d
})
const sentence = computed(() => plainText(completedSentence(q.value)))
const correction = computed(() => splitCorrection(q.value.answerText))
const orderAnswer = computed(() => answerSegments(q.value.answerText ?? ''))
const fillAnswerLabel = computed(() => (q.value.answers ?? []).map((alts) => alts.join(' / ')).join('，'))
/** 画像出題の種類（ファーストステップ）: 記号選択 / 記入（自動採点） */
const imageChoice = computed(() => q.value.format === 'image' && !!q.value.choiceCount && q.value.answerIndex !== null)
const imageTyped = computed(() => q.value.format === 'image' && !imageChoice.value && !!q.value.answers?.length)
const canOverride = computed(() => q.value.format === 'order' || q.value.format === 'fill' || imageTyped.value)
const showMyAnswer = computed(
  () => !!props.result && !props.result.isCorrect && !!props.result.answer && props.result.answer !== 'わからない' && (q.value.format === 'order' || q.value.format === 'fill' || imageTyped.value),
)
/** 見出しの場所（ファーストステップはページ・大問・番号、スクランブルは章と Theme） */
const where = computed(() => (q.value.book === 'first_step' ? q.value.source : `${q.value.chapter} / ${themeText(q.value)}`))

// ---- 詳細解説（教材の解説ページの画像） ----
const detailOpen = ref(false)
watch(() => q.value.id, () => {
  detailOpen.value = false
})
</script>

<template>
  <div class="overlay ui-overlay ui-sheet">
    <div class="ex-modal ui-panel">
      <div class="ex-head">
        <span class="ex-title">{{ isTutor ? '問題と解答' : '解説' }}</span>
        <span class="ex-no dm">No.{{ noText(q) }}</span>
        <span class="ex-ch">{{ where }}</span>
        <button class="ex-x" aria-label="閉じる" @click="emit('close')">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
        </button>
      </div>

      <div class="ex-body">
        <!-- 講師用: 問題（解答カードと同じ見せ方。入力はできない） -->
        <div v-if="isTutor" class="tq">
          <div class="tq-meta">
            <span class="tq-fmt" :style="{ background: fmt.bg, color: fmt.fg }">{{ q.formatLabel }}</span>
            <span v-if="q.importance" class="tq-imp">{{ q.importance }}</span>
          </div>
          <div v-if="lead.note || q.instruction || q.format === 'error'" class="tq-inst">
            <div v-if="lead.note">〔{{ lead.note }}〕</div>
            <div v-if="q.instruction">{{ q.instruction }}</div>
            <div v-else-if="q.format === 'error'">誤りを含む下線部を選ぶ</div>
          </div>
          <!-- 発音・アクセント: 教材の切り抜き（下線の位置がわかる） -->
          <AuthImage v-if="q.format === 'choice' && q.book === 'pronunciation' && q.hasProblemImage" :src="grammarApi.imageUrl(q.id, 'problem')" class="ex-img tq-img" alt="問題" />
          <!-- 選択・空所補充: 空所は (　) のまま -->
          <p v-if="(q.format === 'choice' || q.format === 'fill') && lead.text" class="tq-sent dm">
            <template v-for="(piece, i) in pieces" :key="i"><template v-for="(s, k) in ulSegments(piece)" :key="k"><u v-if="s.u" class="ul">{{ s.t }}</u><template v-else>{{ s.t }}</template></template><span v-if="i < pieces.length - 1" class="tq-blank">{{ hints[i] ?? '' }}</span></template>
          </p>
          <!-- 誤り指摘: ①〜 の下線部（正解＝青・生徒が選んだ誤り＝赤） -->
          <p v-else-if="q.format === 'error'" class="tq-sent dm">
            <template v-for="(t, i) in errTokens" :key="i">
              <template v-if="t.kind === 'text'">{{ t.text }}</template>
              <template v-else><span class="tq-seg" :class="choiceState(t.idx)"><span class="tq-seg-n">{{ CIRCLED[t.idx] }}</span>{{ t.text }}</span>{{ t.rest }}</template>
            </template>
          </p>
          <!-- 整序: 問題文（括弧の中を並べる） -->
          <p v-else-if="q.format === 'order'" class="tq-sent dm">{{ plainText(q.question) }}</p>
          <!-- 画像出題: 教材の問題 -->
          <template v-else-if="q.format === 'image'">
            <AuthImage v-if="q.hasProblemImage" :src="grammarApi.imageUrl(q.id, 'problem')" class="ex-img tq-img" alt="問題" />
            <p v-else class="tq-sent dm">{{ lead.text }}</p>
          </template>
          <!-- 選択肢（選択＝①〜の語句、整序＝語句、画像の記号選択＝ラベル） -->
          <ol v-if="q.format === 'choice' && q.choices?.length" class="tq-choices">
            <li v-for="(c, i) in q.choices" :key="i" :class="choiceState(i)">
              <span class="tq-n dm">{{ CIRCLED[i] }}</span>
              <span class="dm"><template v-for="(s, k) in ulSegments(c)" :key="k"><u v-if="s.u" class="ul">{{ s.t }}</u><template v-else>{{ s.t }}</template></template></span>
              <span class="tq-mk">{{ choiceState(i) === 'ok' ? '○' : choiceState(i) === 'ng' ? '×' : '' }}</span>
            </li>
          </ol>
          <div v-else-if="q.format === 'order' && q.choices?.length" class="tq-chips">
            <span v-for="(c, i) in q.choices" :key="i" class="tq-chip dm">{{ c }}</span>
          </div>
          <div v-else-if="imageChoice" class="tq-chips">
            <span v-for="i in q.choiceCount ?? 0" :key="i" class="tq-chip num dm" :class="choiceState(i - 1)">{{ choiceLabel(i - 1) }}</span>
          </div>
          <div class="tq-ans-h">解答</div>
        </div>

        <!-- 画像出題: 解答欄の画像 -->
        <div v-if="q.format === 'image' && q.hasAnswerImage" class="ex-imgbox">
          <div class="ex-imglab">{{ q.book === 'first_step' ? `解答欄（${(q.source ?? '').split('・')[1] ?? ''} の答え）` : `解答欄（No.${noText(q)} の行）` }}</div>
          <AuthImage :src="grammarApi.imageUrl(q.id, 'answer')" class="ex-img" alt="解答" />
        </div>
        <!-- 完成文（タップで読み上げ）。発音問題のように文が無いときは出さない -->
        <div v-if="q.format !== 'image' && sentence" class="ex-sent dm" title="タップで読み上げ" @click="speak(speechText(sentence))">
          {{ sentence }}
          <button class="bare ex-spk" aria-label="読み上げ" @click.stop="speak(speechText(sentence))">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M11 5L6 9H3v6h3l5 4z" /><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13" /></svg>
          </button>
        </div>
        <div v-if="q.translation" class="ex-trans">{{ q.translation }}</div>
        <div v-else-if="q.instruction && q.format === 'order'" class="ex-trans">{{ q.instruction.replace(/〔.*?〕/g, '').trim() }}</div>

        <!-- 正解 -->
        <div v-if="!simple && (q.format !== 'image' || q.answerText || (q.choiceCount && q.answerIndex !== null))" class="ex-row">
          <span class="ex-lab">正解</span>
          <template v-if="q.format === 'choice'"><span class="dm ex-strong">{{ CIRCLED[q.answerIndex ?? 0] }} <template v-for="(s, k) in ulSegments(q.answerText ?? '')" :key="k"><u v-if="s.u" class="ul">{{ s.t }}</u><template v-else>{{ s.t }}</template></template></span></template>
          <template v-else-if="q.format === 'error'">
            <span class="dm ex-strong">{{ CIRCLED[q.answerIndex ?? 0] }} {{ correction ? correction.from : q.answerText }}</span>
            <span v-if="correction" class="dm ex-fix">→ {{ correction.to }}</span>
          </template>
          <template v-else-if="q.format === 'order'">
            <span class="dm"><template v-for="(s, i) in orderAnswer" :key="i"><span :class="{ 'ex-strong': s.hl }">{{ s.text }}</span></template></span>
          </template>
          <template v-else-if="q.format === 'image'"><span class="dm ex-strong">{{ imageChoice ? (q.choices?.[q.answerIndex ?? 0] ?? CIRCLED[q.answerIndex ?? 0]) : imageTyped ? fillAnswerLabel : q.answerText }}</span></template>
          <template v-else><span class="dm ex-strong">{{ fillAnswerLabel }}</span></template>
        </div>
        <div v-if="q.answerNote" class="ex-note">〔{{ q.answerNote }}〕</div>
        <div v-if="q.format === 'order' && q.unneeded.length" class="ex-sub">不要な語句: <span class="dm">{{ q.unneeded.join(' / ') }}</span></div>
        <div v-if="q.format === 'order' && q.missing.length" class="ex-sub">不足している語: <span class="dm">{{ q.missing.join(' / ') }}</span></div>
        <div v-if="(q.format === 'fill' || imageTyped) && (q.answers ?? []).some((a) => a.length > 1)" class="ex-sub">[ ] 内は別解。どちらでも正解です</div>

        <!-- あなたの答え・判定 -->
        <div v-if="result && !simple" class="ex-row" style="margin-top: 12px">
          <span class="ex-lab">{{ isTutor ? `判定（${tappedLabel}）` : '判定' }}</span>
          <span class="ex-badge" :class="result.isCorrect ? (result.unsure ? 'un' : 'ok') : 'ng'">{{ result.isCorrect ? (result.unsure ? '正解（あいまい）' : '正解') : '不正解' }}</span>
          <template v-if="!isTutor">
            <button v-if="canOverride" class="ex-judge" @click="emit('override', !result.isCorrect)">{{ result.isCorrect ? '不正解にする' : '正解にする' }}</button>
            <button v-if="result.isCorrect" class="ex-judge" :class="{ un: result.unsure }" @click="emit('unsure', !result.unsure)">{{ result.unsure ? 'あいまいを外す' : 'あいまい' }}</button>
          </template>
        </div>
        <!-- 生徒の答え（発音問題の「thr⟨ea⟩t」は下線で表す） -->
        <div v-if="isTutor && result?.answer" class="ex-mine" :class="{ ok: result.isCorrect }"><span class="ex-lab">生徒の答え</span><span class="dm"><template v-for="(s, k) in ulSegments(result.answer)" :key="k"><u v-if="s.u" class="ul">{{ s.t }}</u><template v-else>{{ s.t }}</template></template></span></div>
        <div v-else-if="showMyAnswer && result" class="ex-mine"><span class="ex-lab">あなたの答え</span><span class="dm">{{ result.answer }}</span></div>

        <div class="ex-foot">
          <span v-if="q.source && q.book !== 'first_step'">出典: {{ q.source }}</span>
          <span v-if="q.importance && !isTutor">{{ q.book === 'first_step' ? '区分' : '重要度' }}: {{ q.importance }}</span>
          <span v-if="q.note" class="ex-remark">{{ q.note }}</span>
        </div>

        <!-- 講師用: 生徒の回答履歴（全回。シートでタップした日の回を強調） -->
        <div v-if="isTutor" class="th">
          <div class="th-h">回答履歴 <span class="th-n">{{ history.length }}回</span></div>
          <div v-if="!history.length" class="th-empty">この問題の回答はありません（個別学習データの学習記録のみ）</div>
          <table v-else class="th-t">
            <tbody>
              <tr v-for="h in history" :key="h.id" :class="{ hit: h.hit }">
                <td class="th-when">{{ h.when }}</td>
                <td class="th-st" :class="h.status">{{ h.label }}</td>
                <td class="th-ans dm"><template v-for="(s, k) in ulSegments(h.answer ?? '')" :key="k"><u v-if="s.u" class="ul">{{ s.t }}</u><template v-else>{{ s.t }}</template></template></td>
                <td class="th-sec">{{ h.secs }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="ex-btns">
        <button v-if="q.hasExplanationImage" class="ex-detail" @click="detailOpen = true">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5h13a1.5 1.5 0 0 1 1.5 1.5v12.5H5.5A1.5 1.5 0 0 1 4 18z" /><path d="M8 9.5h7M8 13h5" /></svg>
          詳細解説
        </button>
        <button class="ex-close" @click="emit('close')">閉じる</button>
      </div>
    </div>

    <!-- 詳細解説（教材の解説ページ）。解説モーダルのさらに上に重ねる -->
    <Transition name="ui-modal">
      <div v-if="detailOpen" class="overlay overlay-top ui-overlay ui-sheet">
        <div class="ex-modal wide ui-panel">
          <div class="ex-head">
            <span class="ex-title">詳細解説</span>
            <span class="ex-no dm">No.{{ noText(q) }}</span>
            <span class="ex-ch">{{ where }}</span>
            <button class="ex-x" aria-label="閉じる" @click="detailOpen = false">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
            </button>
          </div>
          <div class="ex-body">
            <!-- 文字に起こした問題（語い以降）: 教材の問題と解答欄の切り抜きも見られるようにする（読み取りの確認用） -->
            <div v-if="q.format !== 'image' && q.hasProblemImage" class="ex-imgbox">
              <div class="ex-imglab">教材の問題（No.{{ noText(q) }}）</div>
              <AuthImage :src="grammarApi.imageUrl(q.id, 'problem')" class="ex-img" alt="教材の問題" />
            </div>
            <div v-if="q.format !== 'image' && q.hasAnswerImage" class="ex-imgbox">
              <div class="ex-imglab">教材の解答欄（No.{{ noText(q) }} の行）</div>
              <AuthImage :src="grammarApi.imageUrl(q.id, 'answer')" class="ex-img" alt="教材の解答欄" />
            </div>
            <!-- 教材の解説ページの該当部分（画像） -->
            <div v-if="q.hasExplanationImage" class="ex-imgbox big">
              <AuthImage :src="grammarApi.imageUrl(q.id, 'explanation')" class="ex-img" alt="解説" />
            </div>
            <div v-else class="dt-msg">この問題の解説画像はありません</div>
          </div>
          <div class="ex-btns">
            <button class="ex-close" @click="detailOpen = false">閉じる</button>
          </div>
        </div>
      </div>
    </Transition>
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
.overlay-top {
  z-index: 60;
  background: rgba(20, 24, 32, 0.45);
}
.ex-modal {
  background: #fff;
  border-radius: 16px;
  padding: 18px 22px 20px;
  width: 100%;
  max-width: 560px;
  max-height: 86vh;
  display: flex;
  flex-direction: column;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.2);
}
/* 詳細解説: 画像を大きく見せるため横に広げる（画面幅いっぱい近くまで） */
.ex-modal.wide {
  max-width: min(1240px, 96vw);
  max-height: 94vh;
  padding: 14px 18px 16px;
}
.overlay-top {
  padding: 12px;
}
.ex-imgbox.big {
  margin-bottom: 0;
}
.ul {
  text-decoration: underline;
  text-decoration-thickness: 2px;
  text-underline-offset: 3px;
  color: #cf5563;
}
.ex-imgbox.big .ex-img {
  border-radius: 6px;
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
.ex-sent {
  font-size: 17px;
  line-height: 1.8;
  color: var(--ink);
  cursor: pointer;
  border-radius: 8px;
  -webkit-tap-highlight-color: rgba(59, 80, 204, 0.15);
}
.ex-sent:active {
  background: rgba(59, 80, 204, 0.06);
}
.ex-spk {
  color: #9aa1ab;
  vertical-align: middle;
  margin-left: 4px;
}
.ex-trans {
  margin-top: 6px;
  font-size: 14px;
  color: #4b5563;
  line-height: 1.7;
}
.ex-row {
  display: flex;
  align-items: baseline;
  gap: 10px;
  flex-wrap: wrap;
  margin-top: 14px;
  font-size: 16px;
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
  color: var(--primary);
}
.ex-fix {
  font-weight: 700;
  color: #1f7a45;
}
.ex-note {
  margin-top: 4px;
  font-size: 12.5px;
  color: #b7681a;
}
.ex-sub {
  margin-top: 4px;
  font-size: 12.5px;
  color: var(--mut);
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
.ex-judge.un {
  border-color: #2f5fc4;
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
.ex-mine {
  display: flex;
  align-items: baseline;
  gap: 10px;
  margin-top: 8px;
  font-size: 14px;
  color: #c0444f;
}
.ex-foot {
  display: flex;
  gap: 14px;
  flex-wrap: wrap;
  margin-top: 14px;
  font-size: 12px;
  color: var(--faint);
}
.ex-remark {
  color: #b7681a;
}
.ex-btns {
  display: flex;
  gap: 10px;
  margin-top: 16px;
}
.ex-detail {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  flex: 1;
  padding: 12px;
  border: 1.5px solid #3b50cc;
  border-radius: 11px;
  background: #fff;
  color: #3b50cc;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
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
.ex-imgbox {
  margin-bottom: 12px;
}
.ex-imglab {
  font-size: 11.5px;
  color: var(--mut);
  margin-bottom: 6px;
}
.ex-img {
  display: block;
  width: 100%;
  height: auto;
  border-radius: 8px;
  border: 1px solid #eceef1;
}
.dt-msg {
  padding: 24px 0;
  text-align: center;
  color: var(--faint);
  font-size: 13px;
}

/* ---- 講師用: 問題 ---- */
.tq {
  padding-bottom: 12px;
  margin-bottom: 12px;
  border-bottom: 1px dashed #e3e6ea;
}
.tq-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}
.tq-fmt {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 99px;
}
.tq-imp {
  font-size: 11.5px;
  color: var(--mut);
}
.tq-inst {
  font-size: 13.5px;
  color: #4b5563;
  line-height: 1.6;
  margin-bottom: 6px;
}
.tq-img {
  margin-bottom: 8px;
}
.tq-sent {
  margin: 0;
  font-size: 17px;
  line-height: 1.9;
  color: var(--ink);
}
.tq-blank {
  display: inline-block;
  min-width: 2.6em;
  margin: 0 2px;
  padding: 0 6px;
  border-bottom: 2px solid #9aa1ab;
  text-align: center;
  font-size: 13px;
  color: #9aa1ab;
  line-height: 1.4;
}
.tq-seg {
  display: inline;
  padding: 0 2px;
  border-bottom: 2px solid #6b7280;
}
.tq-seg-n {
  font-size: 12px;
  color: #6b7280;
  margin-right: 1px;
}
.tq-seg.ok {
  color: var(--primary);
  border-color: var(--primary);
  font-weight: 700;
}
.tq-seg.ng {
  color: #c0444f;
  border-color: #c0444f;
  background: #fdeef0;
}
.tq-choices {
  list-style: none;
  margin: 8px 0 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.tq-choices li {
  display: flex;
  align-items: baseline;
  gap: 8px;
  padding: 5px 10px;
  border: 1px solid #eceef1;
  border-radius: 9px;
  font-size: 15px;
  line-height: 1.5;
}
.tq-choices li.ok {
  border-color: var(--primary);
  background: #f1f3fb;
  color: var(--primary);
  font-weight: 700;
}
.tq-choices li.ng {
  border-color: #e6a7ae;
  background: #fdeef0;
  color: #c0444f;
}
.tq-n {
  flex-shrink: 0;
  color: #6b7280;
}
.tq-choices li.ok .tq-n {
  color: var(--primary);
}
.tq-choices li.ng .tq-n {
  color: #c0444f;
}
.tq-mk {
  margin-left: auto;
  font-weight: 700;
}
.tq-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 8px;
}
.tq-chip {
  padding: 3px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 99px;
  background: #fafbfc;
  font-size: 14px;
}
.tq-chip.num {
  min-width: 36px;
  text-align: center;
}
.tq-chip.num.ok {
  border-color: var(--primary);
  background: #f1f3fb;
  color: var(--primary);
  font-weight: 700;
}
.tq-chip.num.ng {
  border-color: #e6a7ae;
  background: #fdeef0;
  color: #c0444f;
}
.tq-ans-h {
  margin-top: 14px;
  font-size: 11px;
  font-weight: 700;
  color: #9aa1ab;
  letter-spacing: 0.08em;
}
.ex-mine.ok {
  color: #1f7a45;
}

/* ---- 講師用: 回答履歴 ---- */
.th {
  margin-top: 16px;
  padding-top: 12px;
  border-top: 1px dashed #e3e6ea;
}
.th-h {
  font-size: 12.5px;
  font-weight: 700;
  color: #5b6b8c;
  margin-bottom: 6px;
}
.th-n {
  font-weight: 600;
  color: #9aa1ab;
  margin-left: 4px;
}
.th-empty {
  font-size: 12.5px;
  color: var(--faint);
}
.th-t {
  width: 100%;
  border-collapse: collapse;
  font-size: 12.5px;
}
.th-t td {
  padding: 5px 6px;
  border-bottom: 1px solid #f0f2f5;
  vertical-align: top;
  line-height: 1.5;
}
.th-t tr.hit td {
  background: #fff8e1;
}
.th-when {
  white-space: nowrap;
  color: var(--mut);
}
.th-st {
  white-space: nowrap;
  font-weight: 700;
}
.th-st.ok {
  color: #1c2024;
}
.th-st.un {
  color: #1f5fd0;
}
.th-st.ng {
  color: #d8232a;
}
.th-ans {
  width: 100%;
  word-break: break-word;
  color: #4b5563;
}
.th-sec {
  white-space: nowrap;
  text-align: right;
  color: var(--faint);
}
</style>
