import client from '@/api/client'
import type { SheetMarks } from '@/lib/checkSheet'
import type { GrammarAttemptInfo, GrammarBook, GrammarBookKey, GrammarQuestion, GrammarStat } from '@/types'

/** 画像ファイルの版（storage/app/private/grammar の画像を差し替えたら上げる。2026-12-02: スクランブルの解説画像を元画質に） */
const IMAGE_REV = '261202b'

/** API プレフィックス。講師ログイン時は /tutor 配下（担当生徒の結果を読むだけ: books / questions / checksheet / image / attempts） */
function p(): string {
  return localStorage.getItem('sm_role') === 'tutor' ? '/tutor' : ''
}

/** 英文法・語法 問題演習（スクランブル）の API。回答の記録は生徒専用、一覧とチェックシートは講師も読める */
export const grammarApi = {
  async books(): Promise<GrammarBook[]> {
    const { data } = await client.get(`${p()}/grammar/books`)
    return data.data
  },

  /** 1 冊分の問題を全件取得（絞り込みは画面側） */
  async questions(book: GrammarBookKey): Promise<GrammarQuestion[]> {
    const { data } = await client.get(`${p()}/grammar/questions`, { params: { book } })
    return data.data
  },

  /**
   * 問題・解答欄・解説の画像 URL（要 Bearer。AuthImage で表示）。
   * 画像はブラウザに 1 日キャッシュされるので、画像ファイルを差し替えたら IMAGE_REV を変えて古い画像が出ないようにする
   */
  imageUrl(questionId: number, kind: 'problem' | 'answer' | 'explanation'): string {
    return `${p()}/grammar/questions/${questionId}/image/${kind}?v=${IMAGE_REV}`
  },

  /** 教材の解説ページの文章（詳細解説） */
  async explanation(questionId: number): Promise<{ id: number; explanation: string | null; explanationPage: number | null }> {
    const { data } = await client.get(`/grammar/questions/${questionId}/explanation`)
    return data.data
  },

  async attempt(questionId: number, payload: { isCorrect: boolean; answer: string | null; isUnsure?: boolean; elapsedMs?: number | null; sessionId?: number | null }): Promise<{ attemptId: number; stat: GrammarStat }> {
    const { data } = await client.post(`/grammar/questions/${questionId}/attempt`, payload)
    return data.data
  },

  /** 回答を変更する（isCorrect: 自己判定で正誤を変更 / isUnsure: 「あいまい」の付け外し） */
  async updateAttempt(attemptId: number, payload: { isCorrect?: boolean; isUnsure?: boolean }): Promise<{ attemptId: number; stat: GrammarStat }> {
    const { data } = await client.put(`/grammar/attempts/${attemptId}`, payload)
    return data.data
  },

  /** 1 問の回答履歴（古い順・全回）。講師は担当生徒の分 */
  async attempts(questionId: number): Promise<GrammarAttemptInfo[]> {
    const { data } = await client.get(`${p()}/grammar/questions/${questionId}/attempts`)
    return data.data
  },

  /** チェックシート用: 文法・語法 725 問（book 未指定・grammar・usage）または他の問題集（book=vocab / idiom / … / first_step）の日ごとの結果（連番 → [[日付, 0=不正解|1=正解|2=あいまい], ...]） */
  async checksheet(book?: GrammarBookKey): Promise<SheetMarks> {
    const { data } = await client.get(`${p()}/grammar/checksheet`, { params: { tz: -new Date().getTimezoneOffset(), ...(book ? { book } : {}) } })
    // marks には個別学習データの同じ教材（スクランブル／ファーストステップ）の学習記録も合わせてある。chapterMarks は章単位の記録（章番号 →）
    return { marks: data.data.marks ?? {}, chapterMarks: data.data.chapterMarks ?? {}, recordBook: data.data.recordBook ?? null }
  },
}
