// デザイン共通ユーティリティ

export function hexA(hex: string, a: number): string {
  const h = (hex || '#475569').replace('#', '')
  return `rgba(${parseInt(h.slice(0, 2), 16)},${parseInt(h.slice(2, 4), 16)},${parseInt(h.slice(4, 6), 16)},${a})`
}

export function pct(a: number, b: number): number {
  return b ? Math.round((a / b) * 1000) / 10 : 0
}

export function iso(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

export function fmtMd(d: Date): string {
  return `${d.getMonth() + 1}/${d.getDate()}`
}

export function parseDate(s: string): Date {
  return new Date(s + 'T00:00:00')
}

export function daysBetween(from: Date, to: Date): number {
  return Math.round((to.getTime() - from.getTime()) / 86400000)
}

// 復習期限の選択肢。kind: 'none'=復習不要 / 'days'=studied_on + days / 'month'=1ヶ月後 / 'custom'=整数入力
export interface ReviewOption {
  label: string
  kind: 'none' | 'days' | 'month' | 'custom'
  days?: number
}
export const REVIEW_OPTIONS: ReviewOption[] = [
  { label: '復習不要', kind: 'none' },
  { label: '2日後', kind: 'days', days: 2 },
  { label: '5日後', kind: 'days', days: 5 },
  { label: '7日後', kind: 'days', days: 7 },
  { label: '14日後', kind: 'days', days: 14 },
  { label: '1ヶ月後', kind: 'month' },
  { label: 'カスタム', kind: 'custom' },
]

/**
 * 学習日（ISO）と復習選択肢から復習期限日（ISO）を求める。
 * 復習不要・不正なカスタム値のときは null。
 */
export function computeReviewOn(studiedOn: string, opt: ReviewOption, customDays?: number | null): string | null {
  if (opt.kind === 'none') return null
  const d = parseDate(studiedOn)
  if (opt.kind === 'month') {
    d.setMonth(d.getMonth() + 1)
  } else {
    const n = opt.kind === 'custom' ? Number(customDays) : (opt.days ?? 0)
    if (!Number.isFinite(n) || n <= 0) return null
    d.setDate(d.getDate() + Math.floor(n))
  }
  return iso(d)
}

/** 教材行の難易度（'***' や '★★★'）から目安時間（分）を求める。★1つ = 5分。★が無ければ null */
export function guideMinutesOf(difficulty: string | null | undefined): number | null {
  if (!difficulty) return null
  const stars = (difficulty.match(/[*★]/g) ?? []).length
  return stars > 0 ? stars * 5 : null
}

/** 出題ページの目安時間（分）。行の目標時間（サーバーが meta.目標時間から求めた値）があればそれ、なければ ★×5分 */
export function pageGuideMinutes(p: { guideMinutes?: number | null; difficulty?: string | null }): number | null {
  return p.guideMinutes ?? guideMinutesOf(p.difficulty)
}

/** 課題の表示タイトル。未設定（空）の場合は期限をタイトルにする */
export function assignmentTitle(title: string | null, dueOn: string): string {
  if (title && title.trim()) return title
  const d = parseDate(dueOn)
  return `${d.getMonth() + 1}/${d.getDate()}までの課題`
}

// ナビ項目アイコン（SVG path 群）
export const ICONS: Record<string, string[]> = {
  home: ['M3 10.5 12 4l9 6.5', 'M5 9.5V20h14V9.5', 'M9.5 20v-5h5v5'],
  data: ['M4 5.5h16v14H4z', 'M4 10h16', 'M9.5 10v9.5'],
  record: ['M4 6h16v14H4z', 'M4 10h16', 'M8 4v3.5', 'M16 4v3.5', 'M8.5 15l2.2 2.2L15 13'],
  goal: [
    'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z',
    'M12 16.5a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9z',
    'M12 13.2a1.2 1.2 0 1 0 0-2.4 1.2 1.2 0 0 0 0 2.4z',
  ],
  gantt: ['M4 5h16v14H4z', 'M7 9h6', 'M10 12h8', 'M7 15h4', 'M4 9h16'],
  mistake: ['M6 3.5h12a1 1 0 0 1 1 1v15a1 1 0 0 1-1 1H6z', 'M6 8h-1.5', 'M6 12h-1.5', 'M6 16h-1.5', 'M9.5 8.5h6', 'M9.5 12l2 2 3.5-3.5', 'M9.5 16.5h6'],
  settings: ['M4 7h9', 'M17 7h3', 'M14 5v4', 'M4 12h3', 'M11 12h9', 'M8 10v4', 'M4 17h11', 'M19 17h1', 'M16 15v4'],
  quiz: ['M4 5.5h13a1.5 1.5 0 0 1 1.5 1.5v12.5H5.5A1.5 1.5 0 0 1 4 18z', 'M18.5 7v12.5', 'M8 9.5h7', 'M8 13h5'],
  grammar: ['M4 5h16v14H4z', 'M7.5 9h3', 'M13.5 9h3', 'M7.5 12.5h9', 'M7.5 16h5', 'M15.5 15l1.5 1.5 2.5-3'],
  english: ['M4 5.5h13a1.5 1.5 0 0 1 1.5 1.5v12.5H5.5A1.5 1.5 0 0 1 4 18z', 'M18.5 7v12.5', 'M8 9.5l2.5 5.5', 'M13 9.5l-2.5 5.5', 'M8.8 13.3h3.4'],
  math: ['M4 5h16v14H4z', 'M4 12h16', 'M12 5v14', 'M6.5 8.5h3', 'M8 7v3', 'M14.5 8.5h3', 'M6.5 15.5h3', 'M14.5 14.5l3 2', 'M17.5 14.5l-3 2'],
  cert: ['M5 4.5h14v10H5z', 'M8.5 8h7', 'M8.5 11h4.5', 'M9.5 14.5v5l2.5-1.6 2.5 1.6v-5'],
  kyotest: ['M6 3.5h9l3 3v14H6z', 'M15 3.5v3h3', 'M9 11l2 2 4-4.5', 'M9 16.5h6'],
  resource: ['M4 5h7v15H4z', 'M13 5h7v15h-7z', 'M7 9h1.5', 'M16 9h1.5', 'M7 13h1.5', 'M16 13h1.5'],
  test: ['M6 3.5h9l4 4v13H6z', 'M15 3.5v4h4', 'M9 11h6', 'M9 14.5h6', 'M9 18h3'],
  task: ['M5 4.5h14v15H5z', 'M8.5 9.5l1.5 1.5 3-3', 'M15 10h1.5', 'M8.5 15l1.5 1.5 3-3', 'M15 15.5h1.5'],
  invoice: ['M6 3.5h12V20.5l-2.4-1.6-1.8 1.6-1.8-1.6-1.8 1.6-1.8-1.6L6 20.5z', 'M9.5 8l2.5 3.2L14.5 8', 'M12 11.2v4.3', 'M10 12.8h4', 'M10 14.8h4'],
  files: ['M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', 'M3 11h18'],
  sheet: ['M5 3.5h14v17H5z', 'M8.5 8.5h7', 'M8.5 12h7', 'M8.5 15.5h4', 'M15 15l1.2 1.2 2.3-2.5'],
  questions: ['M4 5h16v11H9l-5 4z', 'M8 9.5h8', 'M8 12.5h5'],
}

export interface NavDef {
  key: string
  route: string
  label: string
  short: string
}

export const NAV: NavDef[] = [
  { key: 'home', route: 'home', label: 'トップページ', short: 'トップ' },
  { key: 'task', route: 'tasks', label: 'タスク管理', short: 'タスク' },
  { key: 'resource', route: 'resource', label: '個別学習一覧データ', short: '一覧' },
  { key: 'record', route: 'record', label: '学習記録', short: '記録' },
  { key: 'english', route: 'english', label: '英語学習', short: '英語' },
  { key: 'math', route: 'math', label: '数学学習', short: '数学' },
  { key: 'cert', route: 'cert', label: '資格学習', short: '資格' },
  { key: 'kyotest', route: 'kyotest', label: '共テ対策', short: '共テ' },
  { key: 'test', route: 'quizzes', label: '小テスト', short: '小テスト' },
  { key: 'files', route: 'files', label: 'ファイル共有', short: 'ファイル' },
  { key: 'questions', route: 'questions', label: '質問事項', short: '質問' },
  { key: 'goal', route: 'goals', label: '目標設定', short: '目標' },
  { key: 'gantt', route: 'gantt', label: '計画表', short: '計画表' },
  { key: 'mistake', route: 'mistakes', label: '間違いノート', short: 'ノート' },
  { key: 'data', route: 'data', label: '学習項目データ', short: '項目' },
  { key: 'invoice', route: 'invoices', label: '講師請求管理', short: '請求' },
  { key: 'settings', route: 'settings', label: 'システム設定', short: '設定' },
]

// 種別バッジの配色
export const TYPE_BADGE = {
  講義: { bg: '#eef1f6', fg: '#5b6b8c' },
  問題集: { bg: '#fdeef4', fg: '#b85188' },
  教科書: { bg: '#eef7f0', fg: '#3a8a5c' },
  自由: { bg: '#fff4e5', fg: '#b7681a' },
} as const

// TTS（女性音声優先）
export function speak(text: string, lang = 'en-US') {
  try {
    if (typeof window !== 'undefined' && window.speechSynthesis) {
      const u = new SpeechSynthesisUtterance(text)
      u.lang = lang
      u.rate = 0.95
      const vs = window.speechSynthesis.getVoices()
      const f = vs.find((v) => /female|samantha|google us english|zira/i.test(v.name))
      if (f) u.voice = f
      window.speechSynthesis.cancel()
      window.speechSynthesis.speak(u)
    }
  } catch {
    // ignore
  }
}

export function shuffle<T>(arr: T[]): T[] {
  const a = arr.slice()
  for (let i = a.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1))
    ;[a[i], a[j]] = [a[j], a[i]]
  }
  return a
}

/** 出題順（順番／ランダム／回答数の少ない順） */
export type OrderMode = 'ordered' | 'random' | 'least'
/**
 * 回答数の少ない順（ユーザー指示 2026-12-07）: answers が小さいものから。同じ回答数どうしはランダム
 * （先に混ぜてから安定ソートする。未回答 → 1 回 → 2 回 … の順に、まだあまり解いていない問題から出る）
 */
export function leastAnsweredFirst<T>(arr: T[], answers: (x: T) => number): T[] {
  return shuffle(arr)
    .map((x, i) => ({ x, i, n: answers(x) }))
    .sort((a, b) => a.n - b.n || a.i - b.i)
    .map((o) => o.x)
}
