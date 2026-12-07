// ===== 共通 =====
export type StudyType = '講義' | '問題集' | '教科書'

export const STUDY_TYPES: StudyType[] = ['講義', '問題集', '教科書']

// ===== メインアプリ =====
export interface TypeStat {
  total: number // この小分類×種別に紐づく教材行の総数
  done: number // 1件以上記録のある行数
  lastDate: string | null
}

export interface StudyItemRow {
  id: number
  subjectId: number
  subjectCode: string
  subjectName: string
  group: string
  colorSoft: string
  colorVivid: string
  majorId: number
  major: string
  midId: number
  mid: string
  sub: string
  sortOrder: number
  included: boolean
  byType: Record<StudyType, TypeStat>
}

// 学習日ごとの色分け（color: 'red' | 'blue' | 'green' | null）
export type RecordColor = 'red' | 'blue' | 'green'
export interface StudyDate {
  date: string // ISO (YYYY-MM-DD)
  color: RecordColor | null
  reviewOn: string | null // 復習期限日（ISO）。null は復習不要。
}

// 復習項目一覧（トップページ）: 復習期限を持つ学習記録を1件=1復習タスクとして表示
export interface ReviewItem {
  id: number // 学習記録ID（復習タスクの単位）
  rowId: number | null // resource_book_item id
  title: string | null
  sub: string | null
  bookTitle: string | null
  type: StudyType | null
  subjectName: string | null
  colorSoft: string
  colorVivid: string
  major: string | null
  mid: string | null
  studiedOn: string
  reviewOn: string // ISO
  color: RecordColor | null
  reviewed: boolean // 復習完了済みか
  reviewedOn: string | null // 復習完了日（ISO）。未復習は null。
  overdue: boolean
}

// ===== 個別学習一覧データ（教材） =====
export interface ResourceBook {
  id: number
  type: StudyType
  title: string
  subjectId: number | null
  subjectName: string | null
  colorSoft: string
  colorVivid: string
  imageUrl: string | null
  sortOrder: number
  pinned: boolean
  /** 生徒側だけに表示する（講師の小テスト出題には出さない） */
  studentOnly?: boolean
  totalRows: number
  doneRows: number
  targetRows: number // 進捗対象（included かつ学習項目に紐づく）行数
}

export interface ResourceBookRow {
  id: number
  bookId: number
  chapter: string | null
  seqNo: string | null
  checkFlag: string | null
  title: string | null
  difficulty: string | null
  meta: Record<string, string> | null
  studyItemId: number | null
  included: boolean
  important: boolean
  subjectName: string | null
  colorSoft: string
  colorVivid: string
  major: string | null
  mid: string | null
  sub: string | null
  sortOrder: number
  recordCount: number
  lastDate: string | null
  dates: StudyDate[] // 全学習日（昇順）＋色
}

// 講義に関連する問題（同じ小分類に紐づく問題集の行）
export interface RelatedProblemRow {
  id: number
  bookTitle: string | null
  chapter: string | null
  seqNo: string | null
  checkFlag: string | null
  think: string | null
  title: string | null
  difficulty: string | null
  important: boolean
  subjectName: string | null
  colorVivid: string
  major: string | null
  mid: string | null
  sub: string | null
  recordCount: number
  dates: StudyDate[]
}

export interface RecordStats {
  week: number
  streak: number
  total: number
  heatmap: Record<string, number>
  recent: RecentRecord[]
}

export interface RecentRecord {
  id: number
  date: string
  subjectName: string
  colorSoft: string
  colorVivid: string
  major: string
  mid: string
  sub: string
  type: StudyType | '自由'
  /** 自由入力の記録の内容 */
  title?: string | null
}

/** 学習記録の出力機能（期間指定一覧）の1行 */
export interface RecordListItem {
  id: number
  date: string
  type: StudyType | '自由'
  /** 自由入力の記録の内容（教材に紐づかない学習） */
  title: string | null
  subjectName: string | null
  colorSoft: string
  colorVivid: string
  major: string | null
  mid: string | null
  sub: string | null
  bookTitle: string | null
  /** 教材行の章（親項目名） */
  chapter: string | null
  seqNo: string | null
  rowTitle: string | null
  color: RecordColor | null
  reviewOn: string | null
  reviewedOn: string | null
}

export interface Goal {
  id: number
  title: string
  subjectId: number | null
  subjectName: string | null
  colorSoft: string
  colorVivid: string
  scope: string
  rangeLabel: string
  createdOn: string // 目標作成日（ISO）。ペース按分の起点。
  deadline: string
  target: number
  done: number
  itemIds: number[] // 紐づけた個別学習データ（教材の行）ID
  linkedCount: number
  achieved: boolean | null // true=達成 / false=未達成 / null=未記録
  createdByTutor: boolean // 家庭教師が設定した目標
  parentId: number | null
  subGoals: Goal[] // 中間目標（親目標のときのみ）
}

// 目標の紐づけツリー（教材 → 章 → 行）
export interface GoalLinkRow {
  id: number
  seqNo: string | null
  title: string | null
  checkFlag: string | null
  think: string | null
}
export interface GoalLinkChapter {
  name: string
  rows: GoalLinkRow[]
}
export interface GoalLinkBook {
  id: number
  title: string
  type: StudyType
  subjectName: string | null
  colorVivid: string
  rowCount: number
  chapters: GoalLinkChapter[]
}

// 目標に紐づく個別学習データの明細（学習済み/未学習）
export interface GoalItemDetail {
  id: number
  bookTitle: string | null
  type: StudyType | null
  chapter: string | null
  seqNo: string | null
  title: string | null
  sub: string | null
  subjectName: string | null
  colorVivid: string
  studied: boolean
  studiedOn: string | null // 最新学習日（ISO）。未学習は null。
}

export interface CalendarEvent {
  id: number
  date: string
  title: string
  /** 模試（トップページに残り日数を表示） */
  isMock: boolean
  /** 備考 */
  note: string | null
  /** 登録したユーザー名（生徒本人または講師） */
  createdByName: string | null
}

export interface UserSettings {
  name: string
  school: string
  examDate: string | null
  defaultType: StudyType
  reminder: boolean
  weeklyReport: boolean
  hideEmpty: boolean
  startScreen: 'home' | 'record' | 'goal'
  /** 講師メニューに「小テスト」を表示するか（既定は非表示） */
  tutorQuizEnabled: boolean
  /** 講師メニューに「科目別学習状況」を表示するか（既定は表示） */
  tutorSubjectsEnabled: boolean
  /** 画面側の好み（サーバーにも保存。渡したキーだけ上書き） */
  prefs?: UserPrefs | null
}

/** 間違いノートのペン設定（端末の localStorage と両方に保存。別の端末でも同じ設定になる） */
export interface MistakePenPrefs {
  width: number
  kind: string
  color: string
}
export interface UserPrefs {
  mistakePen?: MistakePenPrefs
}

export type UserRole = 'owner' | 'tutor'

/** 家庭教師ログイン時の担当生徒情報 */
export interface StudentInfo {
  name: string
  school: string
  examDate: string | null
  /** 生徒側の設定: 講師メニューに「小テスト」を表示するか */
  tutorQuizEnabled?: boolean
  /** 生徒側の設定: 講師メニューに「科目別学習状況」を表示するか */
  tutorSubjectsEnabled?: boolean
}

export interface AuthUser {
  id: number
  name: string
  email: string
  role: UserRole
  /** LINE 通知の連携状態（このアカウントが LINE と紐づいているか） */
  lineLinked: boolean
  /** LINE 連携コード（公式アカウントのトークに送ると紐づく） */
  lineLinkCode: string
  /** 友だち追加リンク（サーバー側で設定されている場合のみ） */
  lineAddFriendUrl: string | null
  /** サーバー側の LINE 設定（チャネルトークン）が構成済みか */
  lineConfigured: boolean
  settings: UserSettings | null // tutor は null
  student: StudentInfo | null // owner は null
}

// ===== 家庭教師（tutor） =====

/** 家庭教師アカウント（owner の管理画面用） */
export interface TutorAccount {
  id: number
  name: string
  email: string
  /** 表示用パスワード（機能追加前に作成したアカウントは null。PW再設定で保存される） */
  password: string | null
  createdOn: string
  /** この講師アカウントが LINE 通知と連携済みか */
  lineLinked: boolean
  /** 講師アカウントの LINE 連携コード（講師画面には表示しない） */
  lineLinkCode: string
  /** 時給（円/時）。請求書の締め時にスナップショットされる */
  hourlyRate: number
}

/** 課題（家庭教師が個別学習データを選択して期限を設定） */
export interface Assignment {
  id: number
  title: string
  note: string | null
  createdOn: string
  dueOn: string
  target: number
  done: number
  itemIds: number[]
  achieved: boolean | null // true=達成 / false=未達成 / null=未記録
  overdue: boolean
  createdByName: string | null
}

// ===== 英単語クイズ =====
export type VocabularyLabel = 'easy' | 'normal' | 'hard'
export type QuizType = 'choice' | 'input'
export type VocabularyProficiency = 'high' | 'medium' | 'low'
export type PrintTestType = 'meaning' | 'spelling' | 'fill_spelling'
export type PrintTestFormat = 'free' | 'choice'

export interface LearningStat {
  correctCount: number
  incorrectCount: number
  lastAttemptedAt: string | null
  nextReviewAt: string | null
  easeFactor: number
  intervalDays: number
  repetitionCount: number
}

export interface VocabExample {
  label: string | null
  sentence: string
  translation: string | null
}

export interface Vocabulary {
  id: number
  sectionId: number
  word: string
  meaning: string
  meaningSupplement: string | null
  partOfSpeech: string | null
  importance: number
  label: VocabularyLabel
  proficiency: VocabularyProficiency | null
  memo: string | null
  exampleSentence: string | null
  exampleTranslation: string | null
  exampleExplanation: string | null
  /** 例文（複数可）。label は意味の番号（①②…）に対応。未設定なら exampleSentence を単独の例文として扱う */
  examples: VocabExample[] | null
  /** 参考（教材由来の語源・関連語・注意など。memo は利用者のメモ専用） */
  referenceNote: string | null
  imageUrl: string | null
  sortOrder: number
  learningStat: LearningStat | null
  createdAt?: string
  updatedAt?: string
}

export interface StudyResourceSection {
  id: number
  name: string
  sortOrder: number
  wordCount?: number
}

export interface StudyResource {
  id: number
  name: string
  wordCount?: number
  sections: StudyResourceSection[]
}

export interface QuizChoice {
  meaning: string
  isCorrect: boolean
}

export interface QuizQuestion {
  vocabulary: Vocabulary
  choices?: QuizChoice[]
}

export interface QuizSettings {
  sectionIds: number[]
  quizType: QuizType
  count: number
  importances?: number[]
  labels?: VocabularyLabel[]
  ordered?: boolean
  /** 回答数の少ない単語から（同数はランダム） */
  leastAnswered?: boolean
  offset?: number
  vocabularyIds?: number[]
  /** 単語帳の通し番号（No.）で範囲指定。指定時はセクション選択より優先 */
  range?: { from: number; to: number }
  /** 忘却曲線の復習（期限が来ている単語だけ・期限の古い順） */
  due?: boolean
}

export interface FlashcardSettings {
  wordDuration: number
  meaningDuration: number
}

export interface VocabularyStats {
  totalWords: number
  masteredCount: number
  learningCount: number
  newCount: number
  overallAccuracy: number
  dueForReview: number
  /** 忘却曲線（review_states）で復習期限が来ている単語数（「今日の復習」） */
  reviewDue?: number
}

// ===== 忘却曲線の復習・出題セッション（スクランブル・英単語・学習カード共通） =====
/** 1 問の復習状態（サーバーの review_states）。isDue = 期限が来ている */
export interface ReviewInfo {
  interval: number
  intervalLabel: string
  ease: number
  reps: number
  lapses: number
  dueAt: string | null
  lastAt: string | null
  lastGrade: 'again' | 'hard' | 'good' | 'easy' | null
  isDue: boolean
}
export type SessionKind = 'grammar' | 'vocab' | 'card'
/** 1 回の出題（開始〜終了）の記録。avgMs = 1 問あたりの解答時間 */
export interface QuizSessionInfo {
  id: number
  kind: SessionKind
  refId: number | null
  refKey: string | null
  mode: string | null
  startedAt: string
  finishedAt: string | null
  total: number
  correct: number
  unsure: number
  elapsedMs: number
  avgMs: number | null
}

// トップページ用: 英単語の習得進捗（全体 + セクション別）
export interface VocabSectionProgress {
  id: number
  name: string
  totalWords: number
  masteredCount: number
}
export interface VocabProgress {
  id: number
  name: string
  totalWords: number
  masteredCount: number
  sections: VocabSectionProgress[]
}

export interface QuizAnswerRecord {
  isCorrect: boolean
  selected?: number | null
  input?: string
  /** 「あいまい」（正解だったが自信がない）を付けた */
  unsure?: boolean
  /** サーバーに記録した回答の ID（記録が終わるまで undefined、失敗なら null） */
  attemptId?: number | null
  /** 解答までの時間（ミリ秒） */
  elapsedMs?: number
  /** 記録後の復習状態（次回までの間隔の表示用） */
  review?: ReviewInfo | null
}

// ===== 講師請求管理 =====

/** 請求書のステータス。open→closed→issued→confirmed→paid→done */
export type InvoiceStatus = 'open' | 'closed' | 'issued' | 'confirmed' | 'paid' | 'done'

export interface InvoiceEntry {
  id: number
  workOn: string
  startMin: number
  endMin: number
  minutes: number
  note: string | null
}

export interface InvoiceSummary {
  id: number
  year: number
  month: number
  tutorId: number
  tutorName: string | null
  studentName: string | null
  hourlyRate: number
  status: InvoiceStatus
  note: string | null
  entryCount: number
  totalMinutes: number
  amount: number
  closedAt: string | null
  issuedAt: string | null
  confirmedAt: string | null
  paidAt: string | null
  doneAt: string | null
}

export interface InvoiceDetail extends InvoiceSummary {
  entries: InvoiceEntry[]
}

// ===== 小テスト =====

/** 教材に紐づく PDF。pageMap=seq: 行の番号 + pageOffset = PDF ページ / none: 手動選択 */
export type PdfPageMap = 'seq' | 'none'
export interface BookPdf {
  id: number
  bookId: number
  title: string
  pageCount: number
  sizeBytes: number
  pageMap: PdfPageMap
  pageOffset: number
  sortOrder: number
  createdOn: string | null
}

/** 出題対象の教材（PDF 紐づけ数付き） */
export interface QuizBook {
  id: number
  type: StudyType
  title: string
  subjectName: string | null
  colorVivid: string
  pdfCount: number
  rowCount: number
}

/** assigned: 未提出 / partial: 分割提出中（一部のページだけ提出済み） / submitted: 全ページ提出済み / graded: 採点・添削済み */
export type QuizStatus = 'assigned' | 'partial' | 'submitted' | 'graded'

/** 出題ページ選択用の教材行（章行の quiz_pages 展開により同じ id が複数行になりうる） */
export interface QuizRow {
  id: number
  /** 一覧表示用の一意キー */
  key: string
  chapter: string | null
  /** 一覧の見出しに使うグループ（スタディサプリの「第N講 …」など）。なければ章 */
  group: string | null
  seqNo: string | null
  title: string | null
  difficulty: string | null
  checkFlag: string | null
  important: boolean
  recordCount: number
  lastDate: string | null
  quizCount: number
  /** 最後に採点された小テストの得点率（%） */
  lastRate: number | null
  /** PDF ID → 対応ページ（番号=ページ対応の PDF のみ） */
  pages: Record<string, number>
  /** 目安時間（分）。教材の目標時間（meta.目標時間）か ★×5分。複数ページに展開される行は先頭ページだけ */
  guideMinutes: number | null
}

export interface QuizSummary {
  id: number
  title: string
  /** 同じ「箱」（1回の出題）としてまとめて表示するキー。教材ごとに行が分かれる */
  groupKey: string | null
  note: string | null
  dueOn: string | null
  createdOn: string
  status: QuizStatus
  pageCount: number
  answeredCount: number
  /** 講師へ提出済みのページ数（分割提出中は pageCount 未満。撮影だけで未提出のページは含まない） */
  submittedPageCount: number
  maxScorePerPage: number
  /** 満点（講師が採点時に入力。未入力ならページ満点の合計） */
  maxScore: number
  /** ページ満点の合計（満点の既定値） */
  defaultMaxScore: number
  /** 得点（採点・添削済みのときのみ） */
  score: number | null
  rate: number | null
  /** 生徒が提出時に自己採点したもの（得点は生徒の入力。講師が採点・添削を完了すると false に戻る） */
  selfGraded: boolean
  /** 自己採点つきの提出で「先生に添削をお願いする」を付けたもの。採点・添削済みのままだが講師側では添削対象（添削依頼）として出す。講師が完了すると false */
  reviewRequested: boolean
  /** 提出時の生徒からの一言（任意。講師への LINE 通知に含まれる） */
  submitNote: string | null
  /** 採点（得点・満点）が入力済みか。enteredScore / enteredMaxScore は入力値そのもの（講師の採点画面用） */
  scoreEntered: boolean
  enteredScore: number | null
  enteredMaxScore: number | null
  submittedAt: string | null
  gradedAt: string | null
  bookId: number | null
  bookTitle: string | null
  /** 科目名と並び順（一覧で科目ごとにテーブルを分ける。英単語テストは「英語」） */
  subjectName: string
  subjectOrder: number
  /** 科目のイメージ色（科目見出しの背景に使う） */
  subjectColor: string
  /** 生徒の表示名（一覧の「一言」に（姓）を付けるため） */
  studentName: string
  createdByName: string | null
  /** 生徒が自分で出題した小テスト（講師の採点・添削のほか、生徒自身でも採点・添削できる） */
  selfCreated: boolean
  /** 再テスト: 元の小テストの id と前回の得点（元が削除されていれば null）。retestCount はこの小テストから作った再テストの数 */
  retestOfId: number | null
  retestPrev: { score: number; maxScore: number; rate: number } | null
  retestCount: number
  overdue: boolean
}

/** 添削注釈（画像ピクセル座標） */
export type AnnotationShape = 'circle' | 'cross' | 'triangle' | 'check' | 'line' | 'rect'
export type AnnotationItem =
  | { id: string; type: 'pen'; color: string; width: number; points: number[] }
  | { id: string; type: AnnotationShape; color: string; width: number; x1: number; y1: number; x2: number; y2: number }
  | { id: string; type: 'text'; color: string; size: number; x: number; y: number; text: string }
export interface AnnotationDoc {
  version: 1
  width: number
  height: number
  items: AnnotationItem[]
}

export interface QuizPageDetail {
  id: number
  pageNo: number
  kind: QuizPageKind
  /** 採点・添削時に表示する解答ページ（出題時の指定、または同教材の「解答つき」PDF の同ページ） */
  ansPdfId: number | null
  ansPage: number | null
  ansPdfTitle: string | null
  /** 解答 PDF のページ数（解答ページの前後に移動できる範囲） */
  ansPdfPageCount: number | null
  label: string | null
  pdfId: number | null
  pdfTitle: string | null
  pdfPage: number | null
  itemId: number | null
  chapter: string | null
  seqNo: string | null
  itemTitle: string | null
  difficulty: string | null
  refPdfId: number | null
  refPdfTitle: string | null
  refPage: number | null
  /** 英単語テストの設定（kind=vocab） */
  vocabSpec: { resourceId: number; resourceName: string; sectionNames: string[]; testType: PrintTestType; testFormat: PrintTestFormat; count: number } | null
  /** 出題語と解答（講師、または添削済みの場合のみ） */
  vocabWords: VocabTestWord[] | null
  /** 目安時間（分）。教材行の★の数 × 5 分。★が無い行・英単語テストは null */
  guideMinutes: number | null
  /** 生徒が提出時に登録した回答にかかった時間（分） */
  answerMinutes: number | null
  hasRender: boolean
  hasAnswer: boolean
  /** 講師へ提出済みか（分割提出では撮影・アップロードだけのページは false。講師の採点・添削はこのページだけ） */
  submitted: boolean
  submittedAt: string | null
  answerUploadedAt: string | null
  answerVersion: number | null
  annotations: AnnotationDoc | null
  hasAnnotated: boolean
  annotatedVersion: number | null
  /** ページ満点（英単語テストは出題数、教材ページは小テストの既定値） */
  maxScore: number
  comment: string | null
}

export interface QuizDetail extends QuizSummary {
  pages: QuizPageDetail[]
}

/** 英単語テストの1問（問題文・解答・4択の選択肢） */
export interface VocabTestWord {
  id: number
  question: string
  answer: string
  choices?: string[]
  extra?: string | null
}

/** 英単語テストページの出題設定 */
export interface VocabPageSpec {
  resourceId: number
  resourceName: string
  sectionNames: string[]
  testType: PrintTestType
  testFormat: PrintTestFormat
  words: VocabTestWord[]
}

export type QuizPageKind = 'pdf' | 'vocab'

/** 出題時のページ指定（教材 PDF のページ、または英単語テスト） */
export interface QuizPageSpec {
  kind?: QuizPageKind
  pdfId?: number | null
  page?: number | null
  itemId?: number | null
  label?: string | null
  refPdfId?: number | null
  refPage?: number | null
  vocab?: VocabPageSpec | null
}

export interface QuizStatGroup {
  key: string
  label: string
  sub: string | null
  pages: number
  /** 集計に含まれる小テスト数 */
  quizCount: number
  rate: number | null
  score: number
  max: number
}
export interface QuizStatQuiz {
  id: number
  title: string
  gradedOn: string | null
  score: number
  max: number
  rate: number
  selfGraded: boolean
}
export interface QuizStatBook {
  bookId: number | null
  title: string
  quizCount: number
  score: number
  max: number
  rate: number | null
  /** 新しい順 */
  quizzes: QuizStatQuiz[]
  /** この教材の章別（英単語テストは単語帳別）の得点率 */
  chapters: QuizStatGroup[]
}
export interface QuizStatSubject {
  name: string
  color: string
  quizCount: number
  score: number
  max: number
  rate: number | null
  books: QuizStatBook[]
}
export interface QuizWeakItem {
  itemId: number | null
  label: string | null
  chapter: string | null
  seqNo: string | null
  title: string | null
  difficulty: string | null
  attempts: number
  /** 最後に出題された小テストの得点率（%） */
  lastRate: number | null
  lastOn: string | null
  rate: number | null
  score: number
  max: number
}
export interface QuizStats {
  summary: {
    quizCount: number
    assignedCount: number
    /** 分割提出中 */
    partialCount: number
    submittedCount: number
    /** 自己採点つきで提出され、先生の添削を待っているもの（添削依頼） */
    reviewCount: number
    gradedCount: number
    pageCount: number
    score: number
    max: number
    /** 合計得点率（総得点 ÷ 総満点） */
    avgRate: number | null
    /** 小テストごとの得点率の平均 */
    avgQuizRate: number | null
    bestRate: number | null
    lastRate: number | null
  }
  timeline: { id: number; title: string; gradedOn: string | null; score: number; max: number; rate: number }[]
  /** 科目ごと → 教材ごとの採点済みデータ */
  bySubject: QuizStatSubject[]
  byChapter: QuizStatGroup[]
  byMid: QuizStatGroup[]
  byDifficulty: QuizStatGroup[]
  weak: QuizWeakItem[]
}


// ===== 計画表（ガントチャート。数年分の学習計画。生徒側・講師側それぞれが持つ） =====
export type GanttTaskKind = 'task' | 'milestone'

/** 行の中の区間（期間のバー）または節目（1日・ひし形） */
export interface GanttTask {
  id: number
  rowId: number
  title: string // 区間の名前（範囲学習・復習・演習・過去問 など）
  /** task=期間のバー / milestone=1日の節目（ひし形） */
  kind: GanttTaskKind
  startOn: string // ISO
  endOn: string // ISO（節目は startOn と同じ）
  color: string // #rrggbb
  progress: number // 0-100
  note: string | null
  sortOrder: number
}

/** 行（科目・学習分野）。区間を複数持つ */
export interface GanttRow {
  id: number
  title: string
  /** 科目のまとまり（数学・英語など）。変わる所に太い区切り線が入る */
  group: string | null
  /** 行の科目（名前の文字色にイメージカラーを使う）。未設定は null */
  subjectId: number | null
  subjectName: string | null
  colorSoft: string | null
  colorVivid: string | null
  sortOrder: number
  tasks: GanttTask[]
}

export interface GanttChart {
  id: number
  title: string
  note: string | null
  /** 表示期間の開始・終了（ISO） */
  startOn: string
  endOn: string
  rowCount: number
  taskCount: number
  updatedAt: string | null
  /** 講師側の計画表のときの講師（生徒側の計画表は null）。生徒が講師の計画表を開くときは閲覧のみ */
  tutorId: number | null
  tutorName: string | null
  /** 詳細取得（show）のときのみ */
  rows?: GanttRow[]
}

// ===== 間違いノート =====
/** problem=対象の問題の写真（必ず 1 枚）/ answer=解答の画像（任意・1 枚。問題解答モードで「解答を表示」に使う）/ extra=説明用 */
export type MistakeImageRole = 'problem' | 'extra' | 'answer'

/** 定着度（手動で付ける）: mastered=定着 / unsure=あいまい / unmastered=未定着。未設定は null */
export type MistakeMastery = 'mastered' | 'unsure' | 'unmastered'

export interface MistakeImage {
  id: number
  role: MistakeImageRole
  width: number
  height: number
  url: string
  thumbUrl: string
}

/** 画像のトリミング範囲（元の画像に対する割合 0〜1） */
export interface ImageCrop {
  x: number
  y: number
  w: number
  h: number
}

/** ページ内に置くもの（問題の写真・説明用の画像・文字）。座標はページ内容の座標系（NOTE_W × NOTE_H） */
export interface MistakeLayoutItem {
  id: string
  type: 'image' | 'text'
  /** type=image のとき */
  imageId?: number
  /** 対象の問題の写真 / 解答の画像 */
  role?: 'problem' | 'answer'
  /** 画像の見せる範囲（元の画像に対する割合 0〜1。無ければ全体）。枠の縦横比はこの範囲に合わせる */
  crop?: ImageCrop
  /** type=text のとき */
  text?: string
  fontSize?: number
  /** 文字の色（無ければ黒 #1c2024） */
  color?: string
  /** 太字 */
  bold?: boolean
  /** 枠の背景色（無ければ透明） */
  bg?: string
  x: number
  y: number
  w: number
  h: number
}

/** ペンの種類（lib/inkRender.ts）。無ければ pen */
export type StrokeKind = 'pen' | 'flat' | 'marker' | 'pencil'

/** ペンの線。points は [x0, y0, x1, y1, ...]、width は実際に描く太さ */
export interface MistakeStroke {
  color: string
  width: number
  kind?: StrokeKind
  points: number[]
}

export interface MistakeLayout {
  items: MistakeLayoutItem[]
  ink: MistakeStroke[]
}

/** 問題解答モードの評価（左から順に定着していない） */
export type MistakeGrade = 'again' | 'hard' | 'good' | 'easy'

/** 復習（間隔反復）の状態 */
export interface MistakeReviewState {
  /** 間隔（日）。0 = 未学習 or もう一度 */
  interval: number
  ease: number
  reps: number
  lapses: number
  dueAt: string | null
  lastAt: string | null
  lastGrade: MistakeGrade | null
  /** 未学習 */
  isNew: boolean
  /** 出題の期限が来ている */
  isDue: boolean
  /** 各評価を選んだときの次回までの間隔（表示用。「10分」「3日」など） */
  preview: Record<MistakeGrade, string>
}

/** デッキ（本棚の「本」） */
export interface MistakeDeck {
  id: number
  name: string
  color: string | null
  sortOrder: number
  /** 属するページ数 */
  count: number
}

export interface MistakeNoteSummary {
  id: number
  /** 科目。「その他」は OTHER_SUBJECT（-1、lib/mistake.ts）で分類なし */
  subjectId: number | null
  subjectName: string | null
  colorSoft: string | null
  colorVivid: string | null
  deckId: number | null
  deckName: string | null
  deckColor: string | null
  /** 分野: 大分類（必須）→ 中分類（必須）→ 小分類（任意）。学習項目データの構造を使う */
  majorId: number | null
  majorName: string | null
  midId: number | null
  midName: string | null
  studyItemId: number | null
  studyItemName: string | null
  /** 表示用「大分類 ／ 中分類」 */
  field: string | null
  title: string | null
  /** 出典の教材（個別学習一覧データ）。未選択は null */
  resourceBookId: number | null
  /** 出典の表示（教材名。教材が未選択なら旧来の自由入力） */
  source: string | null
  notedOn: string // ISO
  hidden: boolean
  /** 定着度（手動。未設定は null） */
  mastery: MistakeMastery | null
  /** スクランブルの問題から自動で作ったページの元の問題（それ以外は null） */
  grammarQuestionId: number | null
  /** 学習カード（数学学習の例題）から自動で作ったページの元のカード（それ以外は null） */
  cardItemId: number | null
  sortOrder: number
  problemImageId: number | null
  problemThumbUrl: string | null
  /** 解答の画像（無ければ null。問題解答モードではページ全体を解答として見せる） */
  answerImageId: number | null
  imageCount: number
  review: MistakeReviewState
  /** 置いたもの全体の大きさ（ページ座標）。ページ割りの判定に使う。空なら 0 */
  contentW: number
  contentH: number
  updatedAt: string | null
}

export interface MistakeNoteDetail extends MistakeNoteSummary {
  layout: MistakeLayout
  images: MistakeImage[]
}

// ===== 英文法・語法 問題演習（スクランブル英文法・語法） =====
/** スクランブルの 7 冊と、高校リード問題集 英文法ファーストステップ（first_step） */
export type GrammarBookKey = 'grammar' | 'usage' | 'vocab' | 'idiom' | 'conversation' | 'pronunciation' | 'special' | 'first_step'
/** choice=選択（不適切選択・同意語選択を含む） / error=誤り指摘 / order=語句整序・並べ替え / fill=空所補充・共通語補充 / image=画像で出題（語い以降の Part。PDF の切り抜き） */
export type GrammarFormat = 'choice' | 'error' | 'order' | 'fill' | 'image'

export interface GrammarStat {
  correct: number
  incorrect: number
  /** 最新の回答の正誤（未回答は null） */
  last: boolean | null
  /** 最新の回答が「あいまい」（正解だったが自信がない） */
  lastUnsure: boolean
  lastAt: string | null
  lastAnswer: string | null
  /** 忘却曲線の復習状態（未回答なら null） */
  review?: ReviewInfo | null
}

/** 英文法・語法の 1 回の回答（回答履歴。講師がチェックシートから見る） */
export interface GrammarAttemptInfo {
  id: number
  isCorrect: boolean
  isUnsure: boolean
  /** 生徒の答え（表示用の文字列。選択は「① 語句」、自己判定は「○（自己判定）」など） */
  answer: string | null
  /** UTC の ISO 8601 */
  answeredAt: string | null
  elapsedMs: number | null
}

export interface GrammarQuestion {
  id: number
  book: GrammarBookKey
  no: number
  /** 教材上の番号の表記（発音・アクセントの「発音-1」など。無ければ no を出す） */
  noLabel: string | null
  chapterNo: number
  chapter: string
  theme: number
  /** Theme 名（発音の「Point 1」・特別編の「特別編1 基本5文型」など。無ければ「Theme n」） */
  themeLabel: string | null
  format: GrammarFormat
  formatLabel: string
  importance: string | null
  /** 日本文・指示（整序は和文、選択は〔同じ用法のものを選べ〕など） */
  instruction: string | null
  question: string
  /** choice: 選択肢 / error: 下線部の語句 / order: 並べる語句 */
  choices: string[] | null
  answerIndex: number | null
  /** choice: 正解の語句 / error: 訂正（a → b） / order: 完成文 / fill: 正解（生の表記） */
  answerText: string | null
  /** 教材どおりの完成文（発音・アクセントは発音記号つきの語。無ければ問題文と正解から組む） */
  completed: string | null
  /** fill: 空所ごとの正答候補 / order: [[括弧内を並べた正答]] */
  answers: string[][] | null
  answerNote: string | null
  missing: string[]
  unneeded: string[]
  translation: string | null
  source: string | null
  note: string | null
  /** 教材の解説ページの文章（詳細解説）があるか。本文は別 API で取得 */
  hasExplanation: boolean
  /** 画像出題（format=image）で選択肢の数が分かるとき（①〜（choices があればア〜）のボタンで解答。null で answers があれば記入、どちらも無ければ答えを見て自己判定） */
  choiceCount: number | null
  hasProblemImage: boolean
  hasAnswerImage: boolean
  hasExplanationImage: boolean
  /** この問題から作った間違いノートのページ（無ければ null） */
  noteId: number | null
  stat: GrammarStat | null
}

export interface GrammarBook {
  key: GrammarBookKey
  name: string
  total: number
  correct: number
  incorrect: number
  unanswered: number
  /** 復習期限が来ている問題数 */
  due?: number
}

// ===== 学習カード（鉄緑会 英文法の覚える表現・例文、合格る確率・合格る計算の問題、資格試験の過去問） =====
/**
 * phrase=囲みの中の覚える表現 / example=例文 / problem=画像の問題 / exam=資格試験の過去問・共テの模試（ア〜エ／①〜の択一。問題文・選択肢は文字、原本の切り抜きつき）
 * exam_pm=AP 午後（1 問 = 1 枚。本文と設問、設問ごとに解答例を見て ○／×）
 */
export type CardKind = 'phrase' | 'example' | 'problem' | 'exam' | 'exam_pm'
/** 出題形式: translate=和訳（4 択） / fill=空所補充（空所ごとに 4 択） / ja2en=意味→表現 / en2ja=表現→意味（囲みの行ごとに 4 択） / image=問題画像→答えを 4 択（読めない問題は解説画像で自己判定） / exam=過去問（ア〜エ） */
export type CardMode = 'translate' | 'fill' | 'ja2en' | 'en2ja' | 'image' | 'exam' | 'exam_pm'
/** 学習カードの教科: english=英語学習 / math=数学学習 / cert=資格学習 / kyotest=共テ対策 */
export type CardSubject = 'english' | 'math' | 'cert' | 'kyotest'

/** AP 午後の設問 1 つ（設問1 a など。同じ設問文の空欄が続くことがある） */
export interface CardPmSub {
  /** 設問1 a / 設問2(1) */
  id: string
  q?: string
  /** 解答群 [[記号, 文], ...] */
  choices?: [string, string][]
  /** 解答例 */
  answer: string
  /** 解答群の記号だけで答えが決まるとき、その記号（複数なら全部。選んだ記号で自動の ○／×） */
  auto?: string[]
  explain?: string
  /** 採点講評 */
  review?: string
}

export interface CardDeck {
  id: number
  key: string
  subject: CardSubject
  name: string
  shortName: string
  studentOnly: boolean
  resourceBookTitle: string | null
  /** 章の一覧 [[章番号, 章名, 先頭 no, 末尾 no], ...] */
  structure: [number, string, number, number][] | null
  total: number
  correct: number
  incorrect: number
  unanswered: number
  due: number
}

export interface CardStat {
  correct: number
  incorrect: number
  last: boolean | null
  lastUnsure: boolean
  lastAt: string | null
  lastMode: string | null
  review: ReviewInfo | null
}

export interface CardItem {
  id: number
  /** このカードから作った間違いノートのページ（無ければ null） */
  noteId: number | null
  deckId: number
  no: number
  chapterNo: number
  chapter: string
  section: string | null
  kind: CardKind
  /** 例文の英文 / 表現 / 問題の見出し */
  front: string
  /** 和訳 / 意味 */
  back: string | null
  /**
   * blanks = 空所にする語（front を空白で分けた語のインデックス範囲 [開始, 終了]）、table = 表（画像だけ）、ex = 教材の Ex. 番号、
   * rows = 囲みの行（英語の表現と意味。囲み 1 つが 1 枚）、subs = 問題（合格る）の小問ごとの答えと誤答（4 択）、
   * partial = 一部の小問だけ 4 択、label = 問題の見出し（例題 12A）
   */
  extra: {
    blanks?: [number, number][]
    table?: boolean
    ex?: number
    /** 例文の補足（原本で例文に添えられた × の誤文・= / ⇔ の書き換え・別の言い方）。解答後に表示 */
    notes?: string[]
    /** 補足の和訳（⇔ の書き換えの訳など） */
    notesJa?: string[]
    /** セクション内の小見出し（①予定 など） */
    sub?: string
    rows?: { en: string; ja: string | null }[]
    subs?: { label: string | null; answer: string; options: string[] }[]
    partial?: boolean
    label?: string
    problemPages?: number[]
    answerPages?: number[]
    /** 過去問（exam）: 問番号 */
    q?: number
    /** 過去問: 分野 T=テクノロジ / M=マネジメント / S=ストラテジ */
    field?: 'T' | 'M' | 'S'
    /** 過去問: 問題中の図表を文字にしたもの（｜区切りの行は表） */
    figure?: string
    /** 過去問: 選択肢 ア・イ・ウ・エ の順 */
    choices?: string[]
    /** 過去問: 正解（ア〜エ） */
    answer?: string
    /** 過去問: 要点 */
    point?: string
    /** 過去問: 解説 */
    explain?: string
    /** 過去問: 文字起こしの要確認メモ（選択肢が図のときなど） */
    check?: string
    /** 模試: 選択肢の記号（①②…。無ければ ア〜エ） */
    marks?: string[]
    /** 種類の表示名（模試）。無ければ kind の名前 */
    kindLabel?: string
    /** 模試: 大問の番号・解答番号・配点 */
    big?: number
    ansNo?: number
    points?: number
    /** 模試: 大問のリード文（文字）。画像は extra.leadImage（API の kind=lead） */
    lead?: string
    leadImage?: string
    /** 模試: 解答画像が原本の解説（文字／原本の切替に合わせて出す） */
    explainImage?: boolean
    /** AP 午後: 出題趣旨・問題の概要・本文の段落・設問・図解（API の kind=fig1〜） */
    aim?: string
    summary?: string
    paras?: string[]
    qs?: CardPmSub[]
    figs?: string[]
  } | null
  page: number | null
  bookPage: string | null
  hasProblemImage: boolean
  hasAnswerImage: boolean
  /** 画像の版（画像が差し替わったときにキャッシュを避ける） */
  iv?: string
  /** 生徒が差し替えた画像の種類（problem / answer）。元の画像に戻せる */
  customImages?: ('problem' | 'answer')[]
  stat: CardStat | null
}

// ===== タスク管理（科目ごとの「やるべきこと」。1 日／1 週あたりの量で登録し、日別・週別に展開） =====
export type TaskPeriod = 'day' | 'week'

export interface TaskSubject {
  id: number
  name: string
  colorSoft: string
  colorVivid: string
}

export interface StudyTask {
  id: number
  subjectId: number | null
  subjectName: string | null
  colorSoft: string
  colorVivid: string
  title: string // 例: 英単語 LEAP basic
  amount: number // 期間あたりの量（例: 140）
  unit: string // 単位（例: words / 単元）
  period: TaskPeriod // day=1 日あたり / week=1 週あたり
  weekdays: number[] | null // 取り組む曜日（0=日〜6=土）。null は毎日
  startOn: string // ISO
  endOn: string | null // ISO。null は無期限
  note: string | null
  isActive: boolean
  sortOrder: number
}

export interface StudyTaskInput {
  title: string
  subjectId: number | null
  amount: number
  unit: string
  period: TaskPeriod
  weekdays: number[] | null
  startOn: string
  endOn: string | null
  note: string | null
  isActive?: boolean
}

/** タスクの 1 日の消化量 */
export interface StudyTaskLog {
  taskId: number
  date: string
  amount: number
}

// ===== ファイル共有（生徒と講師で学習データの PDF などを階層フォルダで共有） =====
export interface SharedFolder {
  id: number
  parentId: number | null
  name: string
  folderCount: number
  fileCount: number
  updatedAt: string | null
  /** 検索結果のとき: ルートからの親フォルダの道 */
  path?: { id: number; name: string }[]
}
export interface SharedFile {
  id: number
  folderId: number | null
  name: string
  mime: string | null
  isPdf: boolean
  sizeBytes: number
  pageCount: number | null
  note: string | null
  /** 本文（PDF の文字）で検索できるか */
  hasText: boolean
  createdByName: string | null
  createdAt: string | null
  updatedAt: string | null
  /** 検索結果のとき: ルートからのフォルダの道と、本文のヒット箇所 */
  path?: { id: number; name: string }[]
  snippet?: string | null
}
export interface SharedBrowse {
  folder: { id: number; name: string; parentId: number | null } | null
  breadcrumbs: { id: number; name: string }[]
  folders: SharedFolder[]
  files: SharedFile[]
  /** 容量: 使用量・生徒ごとの上限・1 ファイルの上限 */
  usage: { usedBytes: number; quotaBytes: number; maxFileBytes: number }
}

// ===== 質問事項（生徒 ⇄ 講師の質問スレッド） =====
export type QuestionStatus = 'open' | 'resolved'
export interface QuestionAttachment {
  id: number
  kind: 'image' | 'file'
  name: string
  mime: string | null
  sizeBytes: number
  width: number | null
  height: number | null
}
export interface QuestionMessage {
  id: number
  threadId: number
  userId: number
  userName: string | null
  userRole: UserRole | null
  /** 簡易タグ付きの本文（lib/richText.ts で描く） */
  body: string
  lineNotified: boolean
  createdAt: string | null
  /** 本人が本文を編集した日時（表示に「編集済み」） */
  editedAt: string | null
  attachments: QuestionAttachment[]
}
export interface QuestionThread {
  id: number
  title: string | null
  subjectId: number | null
  subjectName: string | null
  majorId: number | null
  majorName: string | null
  midId: number | null
  midName: string | null
  status: QuestionStatus
  createdBy: number
  createdByName: string | null
  createdAt: string | null
  lastMessageAt: string | null
  messageCount: number
  /** 自分の未読メッセージ数 */
  unreadCount: number
  lastMessage: { excerpt: string; userName: string | null; userId: number; hasAttachment: boolean } | null
}
export interface QuestionThreadDetail extends QuestionThread {
  messages: QuestionMessage[]
  canChangeStatus: boolean
  canDelete: boolean
}
