// 過去問・模試の問題の見せ方（原本＝問題冊子の切り抜き／文字＝文字起こし）。既定は原本。端末に記憶（CardQuestion と共通のキー）
import { ref } from 'vue'
export type ExamView = 'orig' | 'text'

const KEY = 'sm_exam_view'

export function getExamView(): ExamView {
  try {
    return localStorage.getItem(KEY) === 'text' ? 'text' : 'orig'
  } catch {
    return 'orig'
  }
}

export function setExamView(v: ExamView) {
  try {
    localStorage.setItem(KEY, v)
  } catch {
    // ignore
  }
}

/** 共テ対策: 下部の選択肢を閉じているか。既定は開いた状態で、閉じると次の問題でもそのまま（再読み込みで開いた状態に戻る） */
export const choicesCollapsed = ref(false)
