<script setup lang="ts">
/**
 * AP 試験 午後（kind=exam_pm）の 1 問を出すカード（全画面出題 QuizFullscreen の中で使う。CardQuestion と同じ親とのやりとり）。
 * 広い画面は 左=問題の本文（ここだけスクロール）／右=設問 の 2 段組み、狭い画面は本文→設問の縦並び。
 * 設問ごとに答えを書ける（任意。保存しない）。解答群のある設問は記号をタップして選ぶ。
 * 「答え合わせ」で設問ごとに解答例・解説・採点講評を出し、設問ごとに ○／× を付ける
 * （解答群の記号だけで答えが決まる設問は、選んだ記号で自動で付く。付け直せる）。
 * 全部付けたら「判定を記録」: ○ の割合が 6 割以上（合格基準）なら正解として記録する。記録の answer は「7/10 設問1 a:○ …」。
 * 解答後は要点・図解の画像・出題趣旨を表示する。
 */
import { computed, onMounted, ref, watch } from 'vue'
import AuthImage from '@/components/AuthImage.vue'
import ScratchPad from '@/components/ScratchPad.vue'
import type { CardAnswerResult } from '@/components/CardQuestion.vue'
import { cardsApi } from '@/api/cards'
import { haptic } from '@/lib/native'
import type { CardItem, CardMode, CardPmSub } from '@/types'

const props = defineProps<{ item: CardItem; mode: CardMode; result: CardAnswerResult | null; pool: CardItem[] }>()
const emit = defineEmits<{
  answer: [payload: { isCorrect: boolean; answer: string | null }]
  canSubmit: [ok: boolean]
  unsure: [unsure: boolean]
  override: [isCorrect: boolean]
  revealed: []
}>()

/** 合格基準（○ の割合） */
const PASS = 0.6

const it = computed(() => props.item)
const answered = computed(() => !!props.result)
const peeked = ref(false)
const gaveUp = ref(false)
const qs = computed<CardPmSub[]>(() => it.value.extra?.qs ?? [])

const FIELD_LABEL: Record<string, string> = { T: 'テクノロジ', M: 'マネジメント', S: 'ストラテジ' }

// ---- 本文 ----
type Block = { kind: 'head'; text: string } | { kind: 'text'; text: string } | { kind: 'fig'; caption: string; parts: ({ text: string } | { rows: string[][] })[] }
const blocks = computed<Block[]>(() => {
  const out: Block[] = []
  for (const p of it.value.extra?.paras ?? []) {
    const lines = p.split('\n')
    const first = lines[0] ?? ''
    if (/^［[^］]*(図|表)[^］]*］/.test(first) || /^［(図|表)/.test(first)) {
      const parts: ({ text: string } | { rows: string[][] })[] = []
      for (const line of lines.slice(1)) {
        if (line.includes('｜')) {
          const cells = line.split('｜').map((c) => c.trim())
          const last = parts[parts.length - 1]
          if (last && 'rows' in last) last.rows.push(cells)
          else parts.push({ rows: [cells] })
        } else {
          const last = parts[parts.length - 1]
          if (last && 'text' in last) last.text += '\n' + line
          else parts.push({ text: line })
        }
      }
      out.push({ kind: 'fig', caption: first, parts })
    } else if (/^〔[^〕]+〕$/.test(first.trim())) {
      out.push({ kind: 'head', text: first.trim() })
      if (lines.length > 1) out.push({ kind: 'text', text: lines.slice(1).join('\n') })
    } else {
      out.push({ kind: 'text', text: p })
    }
  }
  return out
})
function esc(s: string): string {
  return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
}
/** 空欄（［ア］［a］）を目立たせる。文字はエスケープしてから */
function mark(s: string): string {
  return esc(s).replace(/［([^］\n]{1,6})］/g, '<span class="pm-blank">$1</span>')
}

// ---- 設問（同じ設問文・解答群が続く空欄はまとめる） ----
interface Row {
  idx: number
  sub: string
  s: CardPmSub
}
interface Group {
  head: string
  q: string | null
  choices: [string, string][] | null
  rows: Row[]
}
function splitId(id: string): [string, string] {
  const m = id.match(/^(設問\s*\d+(?:\(\d+\))?)\s+(.+)$/)
  return m ? [m[1]!, m[2]!] : [id, '']
}
const groups = computed<Group[]>(() => {
  const out: Group[] = []
  qs.value.forEach((s, idx) => {
    const [head, sub] = splitId(s.id)
    const last = out[out.length - 1]
    const ch = s.choices ?? null
    if (last && last.head === head && last.q === (s.q ?? null) && JSON.stringify(last.choices) === JSON.stringify(ch) && sub) {
      last.rows.push({ idx, sub, s })
    } else {
      out.push({ head, q: s.q ?? null, choices: ch, rows: [{ idx, sub, s }] })
    }
  })
  return out
})

// ---- 自分の答え・○／× ----
const texts = ref<Record<number, string>>({})
const picks = ref<Record<number, string[]>>({})
const marks = ref<Record<number, boolean | undefined>>({})
function togglePick(r: Row, sym: string) {
  if (peeked.value || answered.value) return
  const cur = picks.value[r.idx] ?? []
  // 答えが複数の記号の設問は複数選べる。それ以外は 1 つ
  const multi = (r.s.auto?.length ?? 1) > 1
  const next = cur.includes(sym) ? cur.filter((x) => x !== sym) : multi ? [...cur, sym] : [sym]
  picks.value = { ...picks.value, [r.idx]: next }
  haptic()
}
function setMark(idx: number, ok: boolean) {
  if (answered.value) return
  marks.value = { ...marks.value, [idx]: marks.value[idx] === ok ? undefined : ok }
  haptic()
}
function markAll(ok: boolean) {
  if (answered.value) return
  const m = { ...marks.value }
  qs.value.forEach((_, i) => {
    if (m[i] === undefined) m[i] = ok
  })
  marks.value = m
}
const okCount = computed(() => qs.value.filter((_, i) => marks.value[i] === true).length)
const markedCount = computed(() => qs.value.filter((_, i) => marks.value[i] !== undefined).length)
const allMarked = computed(() => qs.value.length > 0 && markedCount.value === qs.value.length)
const ratio = computed(() => (qs.value.length ? okCount.value / qs.value.length : 0))
watch([allMarked, peeked], () => emit('canSubmit', peeked.value && allMarked.value))

function reset() {
  peeked.value = false
  gaveUp.value = false
  texts.value = {}
  picks.value = {}
  marks.value = {}
  emit('canSubmit', false)
}
watch(() => it.value.id, reset, { immediate: true })
onMounted(reset)

/** 答え合わせ: 解答例を出し、記号で決まる設問は ○／× を自動で付ける */
function reveal() {
  if (peeked.value || answered.value) return
  const m: Record<number, boolean | undefined> = {}
  qs.value.forEach((s, i) => {
    const p = picks.value[i]
    if (s.auto?.length && p?.length) m[i] = p.length === s.auto.length && s.auto.every((x) => p.includes(x))
  })
  marks.value = m
  peeked.value = true
  haptic()
  emit('revealed')
}
/** 親の主ボタン: 答え合わせ → （全部付けたら）判定を記録 */
function submit() {
  if (answered.value) return
  if (!peeked.value) {
    reveal()
    return
  }
  if (!allMarked.value) return
  const list = qs.value.map((s, i) => `${s.id}:${marks.value[i] ? '○' : '×'}`).join(' ')
  emit('answer', { isCorrect: ratio.value >= PASS, answer: `${okCount.value}/${qs.value.length} ${list}`.slice(0, 2000) })
}
/** わからない: 解答例を出して不正解として記録 */
function giveUp() {
  if (answered.value) return
  if (!peeked.value) reveal()
  gaveUp.value = true
  const m = { ...marks.value }
  qs.value.forEach((_, i) => {
    if (m[i] === undefined) m[i] = false
  })
  marks.value = m
  emit('answer', { isCorrect: false, answer: 'わからない' })
}
defineExpose({ submit, giveUp, reveal, peeked })

const pct = computed(() => Math.round(ratio.value * 100))
const figs = computed(() => it.value.extra?.figs ?? [])
const showAim = ref(false)
/** 狭い画面で本文を畳む */
const bodyOpen = ref(true)
</script>

<template>
  <div class="pm">
    <div class="pm-top card">
      <div class="pm-meta">
        <span class="pm-kind">午後</span>
        <span class="pm-no dm">No.{{ it.no }}</span>
        <span class="pm-ch">{{ it.chapter }}</span>
      </div>
      <div class="pm-title">
        <span class="pm-label">{{ it.extra?.label }}</span>
        <span v-if="it.section" class="pm-field" :class="it.extra?.field" :title="FIELD_LABEL[it.extra?.field ?? '']">{{ it.section }}</span>
        <h2>{{ it.front }}</h2>
      </div>
    </div>

    <div class="pm-cols">
      <!-- ============ 本文 ============ -->
      <section class="pm-body card" :class="{ closed: !bodyOpen }">
        <button class="pm-fold" :aria-expanded="bodyOpen" @click="bodyOpen = !bodyOpen">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" :style="{ transform: bodyOpen ? 'rotate(90deg)' : '' }"><path d="M9 6l6 6-6 6" /></svg>
          問題文
        </button>
        <div v-show="bodyOpen" class="pm-text">
          <template v-for="(b, bi) in blocks" :key="bi">
            <h3 v-if="b.kind === 'head'" class="pm-h">{{ b.text }}</h3>
            <!-- eslint-disable-next-line vue/no-v-html -->
            <p v-else-if="b.kind === 'text'" class="pm-p" v-html="mark(b.text)"></p>
            <figure v-else class="pm-fig">
              <figcaption>{{ b.caption }}</figcaption>
              <template v-for="(part, pi) in b.parts" :key="pi">
                <!-- eslint-disable-next-line vue/no-v-html -->
                <div v-if="'text' in part" class="pm-fig-t" v-html="mark(part.text)"></div>
                <div v-else class="pm-fig-tbl">
                  <table>
                    <tr v-for="(r, ri) in part.rows" :key="ri">
                      <!-- eslint-disable-next-line vue/no-v-html -->
                      <td v-for="(c, ci) in r" :key="ci" v-html="mark(c)"></td>
                    </tr>
                  </table>
                </div>
              </template>
            </figure>
          </template>
        </div>
      </section>

      <!-- ============ 設問 ============ -->
      <section class="pm-qs">
        <div v-for="(g, gi) in groups" :key="gi" class="pm-g card">
          <div class="pm-g-head">
            <span class="pm-g-lab">{{ g.head }}</span>
            <!-- eslint-disable-next-line vue/no-v-html -->
            <span v-if="g.q" class="pm-g-q" v-html="mark(g.q)"></span>
          </div>
          <div v-if="g.choices" class="pm-choices">
            <span v-for="c in g.choices" :key="c[0]" class="pm-choice"><b>{{ c[0] }}</b> {{ c[1] }}</span>
          </div>
          <div v-for="(r, ri) in g.rows" :key="r.idx" class="pm-row" :class="{ first: ri === 0, ok: peeked && marks[r.idx] === true, ng: peeked && marks[r.idx] === false }">
            <div class="pm-row-main">
              <span v-if="r.sub" class="pm-sub">{{ r.sub }}</span>
              <div v-if="g.choices" class="pm-syms">
                <button v-for="c in g.choices" :key="c[0]" type="button" class="pm-sym" :class="{ on: (picks[r.idx] ?? []).includes(c[0]), right: peeked && (r.s.auto ?? []).includes(c[0]) }" :disabled="peeked || answered" @click="togglePick(r, c[0])">{{ c[0] }}</button>
              </div>
              <textarea v-else-if="!peeked || texts[r.idx]" v-model="texts[r.idx]" class="pm-input" rows="1" :readonly="peeked || answered" :placeholder="peeked ? '' : '自分の答え（任意・保存しません）'" />
            </div>
            <div v-if="peeked" class="pm-ans">
              <div class="pm-ans-top">
                <span class="pm-anslab">解答例</span>
                <b class="pm-ans-text">{{ r.s.answer }}</b>
                <span class="pm-judge">
                  <button type="button" class="pm-j ok" :class="{ on: marks[r.idx] === true }" :disabled="answered" aria-label="正解" @click="setMark(r.idx, true)">○</button>
                  <button type="button" class="pm-j ng" :class="{ on: marks[r.idx] === false }" :disabled="answered" aria-label="不正解" @click="setMark(r.idx, false)">×</button>
                </span>
              </div>
              <div v-if="r.s.explain" class="pm-explain">{{ r.s.explain }}</div>
              <div v-if="r.s.review" class="pm-review"><span class="pm-anslab gray">採点講評</span>{{ r.s.review }}</div>
            </div>
          </div>
        </div>

        <!-- ============ 判定 ============ -->
        <div v-if="peeked && !answered" class="pm-tally card">
          <div class="pm-tally-n">
            <b class="dm">{{ okCount }}</b> / {{ qs.length }} 設問 ○<span class="pm-tally-rest">（判定済み {{ markedCount }} / {{ qs.length }}）</span>
          </div>
          <div class="pm-tally-btns">
            <button class="pm-all" :disabled="allMarked" @click="markAll(true)">残りをすべて ○</button>
            <button class="pm-all" :disabled="allMarked" @click="markAll(false)">残りをすべて ×</button>
          </div>
          <p class="pm-hint">設問ごとに ○／× を付けて、下の「判定を記録」。○ が 6 割以上なら正解として記録します（解答群の記号を選んだ設問は自動で付いています）。</p>
        </div>
        <div v-if="answered && result" class="pm-tally card">
          <div class="rv-top">
            <span class="rv-badge" :class="result.isCorrect ? (result.unsure ? 'un' : 'ok') : 'ng'">{{ result.isCorrect ? (result.unsure ? '正解（あいまい）' : '正解') : gaveUp ? '不正解（わからない）' : '不正解' }}</span>
            <span v-if="!gaveUp" class="pm-score dm">{{ okCount }} / {{ qs.length }} 設問（{{ pct }}%）</span>
            <button v-if="result.isCorrect" class="rv-unsure" :class="{ on: result.unsure }" :aria-pressed="result.unsure" @click="emit('unsure', !result.unsure)">あいまい</button>
            <button v-if="!gaveUp" class="rv-judge" @click="emit('override', !result.isCorrect)">{{ result.isCorrect ? '不正解にする' : '正解にする' }}</button>
          </div>
        </div>

        <!-- ============ 解答後: 要点・図解・出題趣旨 ============ -->
        <div v-if="peeked" class="pm-after card">
          <div v-if="it.extra?.point" class="pm-point"><span class="pm-anslab orange">要点</span>{{ it.extra.point }}</div>
          <AuthImage zoom v-for="(f, fi) in figs" :key="f" :src="cardsApi.imageUrl(it.id, `fig${fi + 1}`, it.iv)" class="pm-img" :alt="`図解 ${fi + 1}`" />
          <div v-if="it.extra?.summary" class="pm-sum"><span class="pm-anslab gray">問題の概要</span>{{ it.extra.summary }}</div>
          <button v-if="it.extra?.aim" class="rv-judge" style="margin-top: 10px" @click="showAim = !showAim">{{ showAim ? '出題趣旨を隠す' : '出題趣旨を表示' }}</button>
          <div v-if="showAim" class="pm-sum">{{ it.extra?.aim }}</div>
          <p v-if="it.extra?.check" class="pm-hint">※ 文字起こしのメモ: {{ it.extra.check }}</p>
        </div>

        <!-- 計算・メモ用の書き込み欄（保存しない） -->
        <ScratchPad :pad-key="`card-${it.id}`" />
      </section>
    </div>
  </div>
</template>

<style scoped>
.pm-top {
  padding: 14px 18px;
  border-radius: 16px;
  margin-bottom: 12px;
}
.pm-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 11.5px;
  color: var(--faint);
  margin-bottom: 6px;
}
.pm-kind {
  padding: 2px 8px;
  border-radius: 99px;
  font-size: 11px;
  font-weight: 700;
  background: #f3eefb;
  color: #6b4fb0;
}
.pm-no {
  font-weight: 700;
  color: #9aa1ab;
}
.pm-title {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.pm-title h2 {
  margin: 0;
  font-size: 16.5px;
  font-weight: 700;
  line-height: 1.5;
  color: #1c2024;
  flex-basis: 100%;
}
@media (min-width: 700px) {
  .pm-title h2 {
    flex-basis: auto;
    flex: 1;
    min-width: 0;
  }
}
.pm-label {
  padding: 2px 10px;
  border-radius: 99px;
  background: #fdeef0;
  color: #c0444f;
  font-size: 12px;
  font-weight: 700;
}
.pm-field {
  padding: 2px 9px;
  border-radius: 99px;
  font-size: 11px;
  font-weight: 700;
  background: #eaf3fb;
  color: #2f6fa8;
}
.pm-field.M {
  background: #eef7f0;
  color: #3a8a5c;
}
.pm-field.S {
  background: #fff4e5;
  color: #b7681a;
}
/* ---- 2 段組み ---- */
.pm-cols {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  align-items: start;
}
@media (min-width: 1100px) {
  .pm-cols {
    grid-template-columns: minmax(0, 1.08fr) minmax(0, 1fr);
  }
  .pm-body {
    position: sticky;
    top: 0;
    max-height: calc(100dvh - 54px - 76px - 52px - env(safe-area-inset-top) - env(safe-area-inset-bottom));
    overflow-y: auto;
    overscroll-behavior: contain;
  }
  .pm-fold {
    display: none !important;
  }
}
.pm-body {
  padding: 12px 18px 18px;
  border-radius: 16px;
}
.pm-body.closed {
  padding-bottom: 10px;
}
.pm-fold {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 34px;
  padding: 2px 4px;
  border: none;
  background: none;
  color: #2f6fa8;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.pm-text {
  font-size: 15px;
  line-height: 1.85;
  color: #1c2024;
}
.pm-p {
  margin: 0 0 10px;
  white-space: pre-wrap;
  word-break: break-word;
}
.pm-h {
  margin: 16px 0 6px;
  font-size: 15px;
  font-weight: 700;
  color: #1c2024;
}
.pm-fig {
  margin: 10px 0 14px;
  padding: 10px 12px;
  border: 1px solid #eceef1;
  border-radius: 10px;
  background: #f8f9fb;
  font-size: 13.5px;
  line-height: 1.65;
  color: #374151;
  overflow-x: auto;
}
.pm-fig figcaption {
  margin-bottom: 6px;
  font-weight: 700;
  color: #1c2024;
}
.pm-fig-t {
  white-space: pre-wrap;
  word-break: break-word;
}
.pm-fig-tbl table {
  border-collapse: collapse;
  margin: 4px 0;
}
.pm-fig-tbl td {
  padding: 3px 9px;
  border: 1px solid #d8dce1;
  background: #fff;
  vertical-align: top;
}
.pm-text :deep(.pm-blank),
.pm-g-q :deep(.pm-blank) {
  display: inline-block;
  min-width: 1.8em;
  margin: 0 2px;
  padding: 0 5px;
  border: 1.5px solid #3b50cc;
  border-radius: 4px;
  color: #3b50cc;
  font-weight: 700;
  line-height: 1.4;
  text-align: center;
}
/* ---- 設問 ---- */
.pm-qs {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;
}
.pm-g {
  padding: 14px 16px;
  border-radius: 16px;
}
.pm-g-head {
  display: flex;
  gap: 8px;
  align-items: baseline;
  font-size: 14.5px;
  line-height: 1.7;
  color: #1c2024;
}
.pm-g-lab {
  flex-shrink: 0;
  font-weight: 700;
  color: #3b50cc;
}
.pm-g-q {
  white-space: pre-wrap;
  word-break: break-word;
}
.pm-choices {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  margin-top: 8px;
  padding: 8px 10px;
  border-radius: 10px;
  background: #f8f9fb;
  font-size: 13px;
  line-height: 1.6;
  color: #374151;
}
.pm-choice b {
  color: #2b3fb0;
}
.pm-row {
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px dashed #e3e6ea;
}
.pm-row.first {
  border-top: none;
  padding-top: 0;
}
.pm-row-main {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}
.pm-sub {
  flex-shrink: 0;
  min-width: 28px;
  padding-top: 7px;
  font-size: 14px;
  font-weight: 700;
  color: #1c2024;
}
.pm-syms {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.pm-sym {
  min-width: 42px;
  min-height: 40px;
  padding: 4px 8px;
  border: 1.5px solid #c9d2e6;
  border-radius: 10px;
  background: #f3f6fd;
  color: #2b3fb0;
  font-size: 15px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.pm-sym.on {
  background: #3b50cc;
  border-color: #3b50cc;
  color: #fff;
}
.pm-sym.right {
  box-shadow: 0 0 0 2.5px #2e9d62;
}
.pm-sym:disabled {
  cursor: default;
}
.pm-input {
  flex: 1;
  min-width: 0;
  min-height: 40px;
  padding: 8px 10px;
  border: 1px solid #e3e6ea;
  border-radius: 10px;
  font-size: 14px;
  line-height: 1.5;
  resize: vertical;
  font-family: inherit;
  field-sizing: content;
}
.pm-input:read-only {
  background: #fafbfc;
}
.pm-ans {
  margin-top: 8px;
  padding: 9px 12px;
  border-radius: 10px;
  background: #f6f8fd;
}
.pm-row.ok .pm-ans {
  background: #f1faf4;
}
.pm-row.ng .pm-ans {
  background: #fef4f5;
}
.pm-ans-top {
  display: flex;
  align-items: center;
  gap: 8px;
}
.pm-ans-text {
  flex: 1;
  min-width: 0;
  font-size: 15px;
  color: #2b3fb0;
  line-height: 1.6;
  word-break: break-word;
}
.pm-anslab {
  display: inline-block;
  flex-shrink: 0;
  margin-right: 8px;
  padding: 1px 8px;
  border-radius: 6px;
  background: #eef0f9;
  color: #3b50cc;
  font-size: 11px;
  font-weight: 700;
}
.pm-anslab.gray {
  background: #eef0f3;
  color: #6b7280;
}
.pm-anslab.orange {
  background: #fdebd0;
  color: #b7681a;
}
.pm-judge {
  display: flex;
  gap: 6px;
  flex-shrink: 0;
}
.pm-j {
  width: 42px;
  height: 38px;
  border: 1.5px solid #e3e6ea;
  border-radius: 10px;
  background: #fff;
  font-size: 18px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.pm-j.ok {
  color: #1f7a45;
}
.pm-j.ng {
  color: #c0444f;
}
.pm-j.ok.on {
  background: #2e9d62;
  border-color: #2e9d62;
  color: #fff;
}
.pm-j.ng.on {
  background: #cf5563;
  border-color: #cf5563;
  color: #fff;
}
.pm-j:disabled {
  cursor: default;
}
.pm-j:disabled:not(.on) {
  opacity: 0.4;
}
.pm-explain {
  margin-top: 6px;
  font-size: 13.5px;
  line-height: 1.8;
  color: #374151;
  white-space: pre-wrap;
  word-break: break-word;
}
.pm-review {
  margin-top: 6px;
  font-size: 12.5px;
  line-height: 1.7;
  color: #6b7280;
}
.pm-tally {
  padding: 14px 16px;
  border-radius: 16px;
}
.pm-tally-n {
  font-size: 14px;
  color: #374151;
}
.pm-tally-n b {
  font-size: 22px;
  color: #1f7a45;
}
.pm-tally-rest {
  margin-left: 6px;
  font-size: 12px;
  color: var(--faint);
}
.pm-tally-btns {
  display: flex;
  gap: 8px;
  margin-top: 8px;
  flex-wrap: wrap;
}
.pm-all {
  min-height: 34px;
  padding: 5px 12px;
  border: 1.5px solid #e3e6ea;
  border-radius: 99px;
  background: #fff;
  color: #4b5563;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  font-family: inherit;
}
.pm-all:disabled {
  opacity: 0.45;
  cursor: default;
}
.pm-hint {
  margin: 8px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--faint);
}
.pm-score {
  font-size: 14px;
  font-weight: 700;
  color: #374151;
}
.pm-after {
  padding: 14px 16px;
  border-radius: 16px;
}
.pm-point {
  padding: 8px 12px;
  border-left: 3px solid #f0b45a;
  border-radius: 0 8px 8px 0;
  background: #fffaf2;
  font-size: 13.5px;
  font-weight: 600;
  line-height: 1.75;
  color: #5a4520;
  white-space: pre-wrap;
}
.pm-img {
  display: block;
  width: 100%;
  max-width: 760px;
  height: auto;
  margin-top: 12px;
  border-radius: 8px;
  border: 1px solid #eceef1;
}
.pm-sum {
  margin-top: 10px;
  font-size: 13px;
  line-height: 1.75;
  color: #4b5563;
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
</style>
