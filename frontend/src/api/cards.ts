import client from '@/api/client'
import type { SheetMarks } from '@/lib/checkSheet'
import type { CardDeck, CardItem, CardMode, CardStat, CardSubject } from '@/types'

/** 束に対応する教材の PDF（画像の切り出し元） */
export interface CardPdf {
  id: number
  title: string
  pageCount: number
}
/** 画像の差し替え後のカードの画像の状態（画面のカードに反映する） */
export interface CardImageState {
  hasProblemImage: boolean
  hasAnswerImage: boolean
  iv: string
  customImages: ('problem' | 'answer')[]
}

/** 学習カード（鉄緑会 英文法・合格る確率・合格る計算）の API。生徒専用 */
export const cardsApi = {
  async decks(subject?: CardSubject): Promise<CardDeck[]> {
    const { data } = await client.get('/cards/decks', { params: subject ? { subject } : undefined })
    return data.data
  },

  /** 束の全カード（絞り込み・出題順は画面側） */
  async items(deckId: number): Promise<CardItem[]> {
    const { data } = await client.get(`/cards/decks/${deckId}/items`)
    return data.data
  },

  /** 問題・解答の画像 URL（要 Bearer。AuthImage で表示）。iv は画像の版（差し替え時のキャッシュ避け） */
  imageUrl(itemId: number, kind: 'problem' | 'answer' | 'lead' | `fig${number}`, iv?: string): string {
    return `/cards/items/${itemId}/image/${kind}${iv ? `?v=${iv}` : ''}`
  },

  /** 束に対応する個別学習データの教材の PDF 一覧（「解説の画像を編集」で教材のページから切り出すため） */
  async pdfs(deckId: number): Promise<{ bookId: number | null; pdfs: CardPdf[] }> {
    const { data } = await client.get(`/cards/decks/${deckId}/pdfs`)
    return data.data
  },

  /** 画像の差し替え（生徒ごと。元のカードの画像は変わらない） */
  async uploadImage(itemId: number, kind: 'problem' | 'answer', image: Blob): Promise<CardImageState> {
    const fd = new FormData()
    fd.append('image', image, 'image.jpg')
    const { data } = await client.post(`/cards/items/${itemId}/image/${kind}`, fd)
    return data.data
  },

  /** 差し替えを取り消して元の画像に戻す */
  async resetImage(itemId: number, kind: 'problem' | 'answer'): Promise<CardImageState> {
    const { data } = await client.delete(`/cards/items/${itemId}/image/${kind}`)
    return data.data
  },

  async attempt(
    itemId: number,
    payload: { mode: CardMode; isCorrect: boolean; isUnsure?: boolean; answer?: string | null; elapsedMs?: number | null; sessionId?: number | null },
  ): Promise<{ attemptId: number; stat: CardStat }> {
    const { data } = await client.post(`/cards/items/${itemId}/attempt`, payload)
    return data.data
  },

  /** 回答を変更する（isCorrect: 自己判定の変更 / isUnsure: 「あいまい」の付け外し） */
  async updateAttempt(attemptId: number, payload: { isCorrect?: boolean; isUnsure?: boolean }): Promise<{ attemptId: number; stat: CardStat }> {
    const { data } = await client.put(`/cards/attempts/${attemptId}`, payload)
    return data.data
  },

  /**
   * チェックシート用: カードの no → [[日付, 0=不正解|1=正解|2=あいまい], ...]（個別学習データの同じ教材の学習記録を含む）。
   * chapterMarks は章・週単位で登録された学習記録（章番号 →）、recordBook は重ねた教材名
   */
  async checksheet(deckId: number): Promise<SheetMarks> {
    const { data } = await client.get(`/cards/decks/${deckId}/checksheet`, { params: { tz: -new Date().getTimezoneOffset() } })
    return { marks: data.data.marks ?? {}, chapterMarks: data.data.chapterMarks ?? {}, recordBook: data.data.recordBook ?? null }
  },
}
