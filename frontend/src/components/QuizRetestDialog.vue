<script setup lang="ts">
/**
 * 再テストの出題ダイアログ（講師・自己出題した生徒）。
 * 採点・添削済みの小テストと同じ出題内容（ページ・英単語テストの問題用紙）で新しい小テストを作る。回答・添削は引き継がない。
 * 題名（既定は「○○（再テスト）」）・期限・メモを入力し、表紙は新しい題名で描き直して送る（lib/pdfCover）。
 */
import { computed, onMounted, reactive, ref } from 'vue'
import { quizApi } from '@/api/quiz'
import { iso } from '@/lib/design'
import { renderQuizCover } from '@/lib/pdfCover'
import { useUiStore } from '@/stores/ui'
import type { QuizSummary } from '@/types'

const props = defineProps<{ quiz: QuizSummary }>()
const emit = defineEmits<{ close: []; created: [id: number] }>()
const ui = useUiStore()

/** 「○○」→「○○（再テスト）」→「○○（再テスト2）」… */
function retestTitle(title: string): string {
  const m = /^(.*?)（再テスト(\d*)）$/u.exec(title)
  if (m) return `${m[1]}（再テスト${m[2] === '' ? 2 : Number(m[2]) + 1}）`
  return `${title}（再テスト）`
}

const form = reactive({ title: retestTitle(props.quiz.title), dueOn: '', note: props.quiz.note ?? '' })
const saving = ref(false)
const totalMinutes = ref<number | null>(null)
const prev = computed(() => (props.quiz.score !== null ? `${props.quiz.score} / ${props.quiz.maxScore}点（${props.quiz.rate ?? '–'}%）` : null))

function setDueIn(days: number) {
  const d = new Date()
  d.setDate(d.getDate() + days)
  form.dueOn = iso(d)
}

onMounted(async () => {
  // 表紙の目安時間（ページの目安時間の合計）
  try {
    const d = await quizApi.show(props.quiz.id)
    let sum = 0
    let any = false
    for (const p of d.pages) {
      if (p.guideMinutes !== null) {
        sum += p.guideMinutes
        any = true
      }
    }
    totalMinutes.value = any ? sum : null
  } catch {
    totalMinutes.value = null
  }
})

async function submit() {
  if (saving.value) return
  saving.value = true
  try {
    const title = form.title.trim() || retestTitle(props.quiz.title)
    let cover: Blob | null = null
    try {
      cover = await renderQuizCover({ subject: props.quiz.subjectName || '－', color: props.quiz.subjectColor, quizTitle: title, bookTitle: props.quiz.bookTitle ?? '英単語テスト', totalMinutes: totalMinutes.value })
    } catch {
      cover = null // 表紙が描けなければ元の表紙をサーバーが使う
    }
    const id = await quizApi.retest(props.quiz.id, { title, dueOn: form.dueOn || null, note: form.note.trim() || null }, cover)
    ui.notify('再テストを出題しました')
    emit('created', id)
  } catch (e: unknown) {
    const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message
    ui.notify(msg || '再テストの作成に失敗しました')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="overlay ui-overlay ui-sheet">
    <div class="dlg ui-panel ui-flush">
      <div class="head">
        <b style="font-size: 15px">再テストを出題</b>
        <button class="x" aria-label="閉じる" @click="emit('close')">×</button>
      </div>
      <div class="body">
        <div class="src">
          <div class="src-title">{{ quiz.title }}</div>
          <div class="src-meta">
            <span>{{ quiz.bookTitle ?? '英単語テスト' }}</span>
            <span>{{ quiz.pageCount }}ページ</span>
            <span v-if="prev">前回 {{ prev }}</span>
          </div>
          <div class="src-hint">同じ問題（ページ・英単語テストの問題用紙）で新しい小テストを作ります。前回の回答・採点・添削は引き継ぎません。</div>
        </div>
        <label class="fld"><span>タイトル</span><input v-model="form.title" :placeholder="retestTitle(quiz.title)" /></label>
        <label class="fld">
          <span>期限（任意）</span>
          <div style="display: flex; gap: 6px; align-items: center">
            <input v-model="form.dueOn" type="date" style="flex: 1; min-width: 0" />
            <button class="mini" type="button" @click="setDueIn(3)">3日後</button>
            <button class="mini" type="button" @click="setDueIn(7)">1週間後</button>
          </div>
        </label>
        <label class="fld"><span>メモ（任意）</span><input v-model="form.note" placeholder="例: 前回間違えた問題を中心に" /></label>
      </div>
      <div class="foot">
        <button class="btn" :disabled="saving" @click="emit('close')">キャンセル</button>
        <button class="btn primary" :disabled="saving" @click="submit">{{ saving ? '作成中…' : '再テストを出題する' }}</button>
      </div>
    </div>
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
  z-index: 80;
  padding: 12px;
}
.dlg {
  background: #fff;
  border-radius: 16px;
  width: min(520px, 100%);
  max-height: 94vh;
  display: flex;
  flex-direction: column;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.2);
  overflow: hidden;
}
.head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 14px 18px 10px;
  border-bottom: 1px solid var(--line);
}
.x {
  border: none;
  background: transparent;
  font-size: 22px;
  line-height: 1;
  color: var(--mut);
  cursor: pointer;
  padding: 0 4px;
}
.body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 14px 18px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.src {
  padding: 10px 12px;
  border-radius: 12px;
  background: #f6f7f9;
}
.src-title {
  font-weight: 700;
  font-size: 14px;
}
.src-meta {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  margin-top: 3px;
  font-size: 12px;
  color: var(--mut);
}
.src-hint {
  margin-top: 6px;
  font-size: 11.5px;
  color: var(--faint);
  line-height: 1.5;
}
.fld {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 12px;
  color: var(--mut);
}
.fld input {
  width: 100%;
  padding: 8px 10px;
  border: 1px solid var(--line);
  border-radius: 10px;
  font-size: 14px;
  color: var(--ink);
  font-family: inherit;
}
.mini {
  padding: 7px 10px;
  border: 1px solid var(--line);
  border-radius: 9px;
  background: #fff;
  font-size: 12px;
  color: var(--ink);
  cursor: pointer;
  white-space: nowrap;
}
.foot {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 10px 18px 14px;
  border-top: 1px solid var(--line);
}
.btn {
  padding: 9px 16px;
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
.btn:disabled {
  opacity: 0.55;
  cursor: default;
}
</style>
