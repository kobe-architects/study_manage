<?php

use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CalendarEventController;
use App\Http\Controllers\CardController;
use App\Http\Controllers\GanttController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\GrammarController;
use App\Http\Controllers\LineWebhookController;
use App\Http\Controllers\MistakeDeckController;
use App\Http\Controllers\MistakeNoteController;
use App\Http\Controllers\QuizController;
use App\Http\Controllers\QuizSessionController;
use App\Http\Controllers\RecordController;
use App\Http\Controllers\ResourceBookController;
use App\Http\Controllers\ResourceBookPdfController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\SharedFileController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\StudyItemController;
use App\Http\Controllers\StudyResourceController;
use App\Http\Controllers\StudyTaskController;
use App\Http\Controllers\TutorAccountController;
use App\Http\Controllers\TutorInvoiceController;
use App\Http\Controllers\VocabularyController;
use App\Http\Controllers\VocabularyQuizController;
use Illuminate\Support\Facades\Route;

// ---- 認証 ----
Route::post('/login', [AuthController::class, 'login']);

// ---- LINE Messaging API Webhook（署名検証あり・公開） ----
Route::post('/line/webhook', [LineWebhookController::class, 'handle']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // ================================================================
    // 生徒（owner）のみ: 既存のメインアプリ + 家庭教師アカウント管理
    // ================================================================
    Route::middleware('role:owner')->group(function () {
        // ===== メインアプリ（学習管理） =====
        Route::get('/study-items', [StudyItemController::class, 'index']);
        Route::post('/study-items', [StudyItemController::class, 'store']);
        Route::put('/study-items/included', [StudyItemController::class, 'updateIncluded']);
        Route::put('/study-items/{studyItem}', [StudyItemController::class, 'update']);
        Route::delete('/study-items/{studyItem}', [StudyItemController::class, 'destroy']);

        Route::post('/records', [RecordController::class, 'store']);
        Route::get('/records', [RecordController::class, 'index']);
        Route::get('/records/export', [RecordController::class, 'export']);
        Route::get('/records/stats', [RecordController::class, 'stats']);
        Route::get('/records/reviews', [RecordController::class, 'reviews']);
        Route::post('/records/{record}/review-complete', [RecordController::class, 'completeReview']);
        Route::delete('/records/{record}', [RecordController::class, 'destroy']);

        // ===== 個別学習一覧データ（教材: 講義/問題集/教科書） =====
        Route::get('/resource-books/template', [ResourceBookController::class, 'template']);
        Route::get('/resource-books', [ResourceBookController::class, 'index']);
        Route::post('/resource-books', [ResourceBookController::class, 'store']);
        Route::post('/resource-books/reorder', [ResourceBookController::class, 'reorder']);
        Route::put('/resource-books/{resourceBook}', [ResourceBookController::class, 'update']);
        Route::delete('/resource-books/{resourceBook}', [ResourceBookController::class, 'destroy']);

        Route::get('/resource-books/{resourceBook}/export', [ResourceBookController::class, 'export']);
        Route::post('/resource-books/{resourceBook}/import', [ResourceBookController::class, 'import']);

        Route::get('/resource-books/{resourceBook}/image', [ResourceBookController::class, 'showImage']);
        Route::post('/resource-books/{resourceBook}/image', [ResourceBookController::class, 'uploadImage']);
        Route::delete('/resource-books/{resourceBook}/image', [ResourceBookController::class, 'deleteImage']);

        Route::get('/resource-books/{resourceBook}/related-problems', [ResourceBookController::class, 'relatedProblems']);
        Route::get('/resource-books/{resourceBook}/rows', [ResourceBookController::class, 'rowsIndex']);
        Route::post('/resource-books/{resourceBook}/rows', [ResourceBookController::class, 'rowStore']);
        Route::put('/resource-books/{resourceBook}/rows/included', [ResourceBookController::class, 'updateIncluded']);
        Route::put('/resource-book-rows/{row}', [ResourceBookController::class, 'rowUpdate']);
        Route::delete('/resource-book-rows/{row}', [ResourceBookController::class, 'rowDestroy']);
        Route::get('/resource-book-rows/{row}/records', [ResourceBookController::class, 'rowRecords']);
        Route::post('/resource-book-rows/{row}/record', [ResourceBookController::class, 'recordRow']);
        Route::post('/resource-book-rows/record-bulk', [ResourceBookController::class, 'recordRows']); // 複数行をまとめて記録（課題の範囲選択）

        Route::get('/goals/link-options', [GoalController::class, 'linkOptions']);
        Route::get('/goals', [GoalController::class, 'index']);
        Route::post('/goals', [GoalController::class, 'store']);
        Route::post('/goals/{goal}/sub-goals', [GoalController::class, 'storeSubGoal']);
        Route::get('/goals/{goal}/link-options', [GoalController::class, 'subLinkOptions']);
        Route::get('/goals/{goal}/items', [GoalController::class, 'linkedItems']);
        Route::put('/goals/{goal}/items/studied', [GoalController::class, 'setItemStudied']);
        Route::put('/goals/{goal}/items', [GoalController::class, 'updateItems']);
        Route::put('/goals/{goal}', [GoalController::class, 'update']);
        Route::delete('/goals/{goal}', [GoalController::class, 'destroy']);

        Route::get('/events', [CalendarEventController::class, 'index']);
        Route::post('/events', [CalendarEventController::class, 'store']);
        Route::put('/events/{calendarEvent}', [CalendarEventController::class, 'update']);
        Route::delete('/events/{calendarEvent}', [CalendarEventController::class, 'destroy']);

        Route::put('/settings', [SettingController::class, 'update']);

        // ===== ガントチャート（数年分の学習計画・複数管理。チャート → 行 → 区間） =====
        Route::get('/gantt-charts', [GanttController::class, 'index']);
        Route::get('/gantt-charts/tutor', [GanttController::class, 'tutorCharts']); // 講師が登録した計画表（閲覧のみ）
        Route::post('/gantt-charts', [GanttController::class, 'store']);
        Route::get('/gantt-charts/{chart}', [GanttController::class, 'show']);
        Route::put('/gantt-charts/{chart}', [GanttController::class, 'update']);
        Route::delete('/gantt-charts/{chart}', [GanttController::class, 'destroy']);
        Route::post('/gantt-charts/{chart}/duplicate', [GanttController::class, 'duplicate']);
        Route::post('/gantt-charts/{chart}/pdf', [GanttController::class, 'pdf']); // 画面で描いた画像を PDF に
        Route::get('/gantt-charts/{chart}/excel', [GanttController::class, 'excel']);
        Route::post('/gantt-charts/{chart}/rows', [GanttController::class, 'storeRow']);
        Route::put('/gantt-charts/{chart}/rows/reorder', [GanttController::class, 'reorderRows']);
        Route::put('/gantt-rows/{row}', [GanttController::class, 'updateRow']);
        Route::delete('/gantt-rows/{row}', [GanttController::class, 'destroyRow']);
        Route::post('/gantt-rows/{row}/tasks', [GanttController::class, 'storeTask']);
        Route::put('/gantt-tasks/{task}', [GanttController::class, 'updateTask']);
        Route::delete('/gantt-tasks/{task}', [GanttController::class, 'destroyTask']);

        // ===== 間違いノート（1 問 = 1 ページ。写真・手書き・入力。科目 → 分野で管理） =====
        Route::get('/mistake-notes', [MistakeNoteController::class, 'index']);
        Route::post('/mistake-notes', [MistakeNoteController::class, 'store']); // multipart（問題の写真が必須）
        Route::post('/mistake-notes/from-grammar/{question}', [MistakeNoteController::class, 'storeFromGrammar']); // スクランブルの問題から自動作成（multipart: problem / answer / explanation）
        Route::post('/mistake-notes/from-card/{item}', [MistakeNoteController::class, 'storeFromCard']); // 学習カード（数学の例題）から自動作成（同上）
        Route::put('/mistake-notes/reorder', [MistakeNoteController::class, 'reorder']);
        Route::get('/mistake-notes/{note}', [MistakeNoteController::class, 'show']);
        Route::put('/mistake-notes/{note}', [MistakeNoteController::class, 'update']);
        Route::delete('/mistake-notes/{note}', [MistakeNoteController::class, 'destroy']);
        Route::post('/mistake-notes/{note}/images', [MistakeNoteController::class, 'storeImage']);
        Route::get('/mistake-note-images/{image}', [MistakeNoteController::class, 'image']);
        Route::put('/mistake-note-images/{image}', [MistakeNoteController::class, 'updateImage']); // 役割の変更（問題 / 解答 / 説明用）
        Route::delete('/mistake-note-images/{image}', [MistakeNoteController::class, 'destroyImage']);
        Route::post('/mistake-notes/{note}/review', [MistakeNoteController::class, 'review']); // 問題解答モードの評価（もう一度／難しい／正解／簡単）
        // デッキ（本棚の「本」）
        Route::get('/mistake-decks', [MistakeDeckController::class, 'index']);
        Route::post('/mistake-decks', [MistakeDeckController::class, 'store']);
        Route::put('/mistake-decks/reorder', [MistakeDeckController::class, 'reorder']);
        Route::put('/mistake-decks/assign', [MistakeDeckController::class, 'assign']); // ページをデッキへ移す
        Route::put('/mistake-decks/{deck}', [MistakeDeckController::class, 'update']);
        Route::delete('/mistake-decks/{deck}', [MistakeDeckController::class, 'destroy']);

        // ===== タスク管理（科目ごとの「やるべきこと」を 1 日／1 週あたりの量で登録。日別・週別の展開は画面側） =====
        Route::get('/tasks', [StudyTaskController::class, 'index']);
        Route::post('/tasks', [StudyTaskController::class, 'store']);
        Route::put('/tasks/reorder', [StudyTaskController::class, 'reorder']);
        Route::get('/tasks/logs', [StudyTaskController::class, 'logs']); // 期間内の消化量
        Route::get('/tasks/day', [StudyTaskController::class, 'day']); // その日のタスク（日割り済み。iOS アプリ・ウィジェット用）
        Route::put('/tasks/{task}', [StudyTaskController::class, 'update']);
        Route::delete('/tasks/{task}', [StudyTaskController::class, 'destroy']);
        Route::put('/tasks/{task}/log', [StudyTaskController::class, 'saveLog']); // その日の消化量

        // ===== 家庭教師アカウント管理 =====
        Route::get('/tutors', [TutorAccountController::class, 'index']);
        Route::post('/tutors', [TutorAccountController::class, 'store']);
        Route::put('/tutors/{tutor}', [TutorAccountController::class, 'update']);
        Route::delete('/tutors/{tutor}', [TutorAccountController::class, 'destroy']);

        // ===== 先生からの課題（生徒側は閲覧のみ） =====
        Route::get('/assignments', [AssignmentController::class, 'index']);
        Route::get('/assignments/{assignment}/items', [AssignmentController::class, 'items']);

        // ===== 教材への PDF 紐づけ（小テスト出題元） =====
        Route::get('/resource-books/{resourceBook}/pdfs', [ResourceBookPdfController::class, 'index']);
        Route::post('/resource-books/{resourceBook}/pdfs/chunk', [ResourceBookPdfController::class, 'uploadChunk']);
        Route::post('/resource-books/{resourceBook}/pdfs', [ResourceBookPdfController::class, 'store']);
        Route::put('/resource-book-pdfs/{pdf}', [ResourceBookPdfController::class, 'update']);
        Route::delete('/resource-book-pdfs/{pdf}', [ResourceBookPdfController::class, 'destroy']);
        Route::get('/resource-book-pdfs/{pdf}/file', [ResourceBookPdfController::class, 'file']);
        Route::get('/resource-book-pdfs/{pdf}/pages/{page}', [ResourceBookPdfController::class, 'page'])->whereNumber('page');

        // ===== 講師請求管理（生徒: 稼働時間の登録・締め・仮発行・支払済み更新・PDF） =====
        Route::get('/invoices', [TutorInvoiceController::class, 'index']);
        Route::get('/invoices/{invoice}', [TutorInvoiceController::class, 'show']);
        Route::post('/invoice-entries', [TutorInvoiceController::class, 'storeEntry']);
        Route::delete('/invoice-entries/{entry}', [TutorInvoiceController::class, 'destroyEntry']);
        Route::put('/invoices/{invoice}', [TutorInvoiceController::class, 'update']);
        Route::post('/invoices/{invoice}/close', [TutorInvoiceController::class, 'close']);
        Route::post('/invoices/{invoice}/reopen', [TutorInvoiceController::class, 'reopen']);
        Route::post('/invoices/{invoice}/issue', [TutorInvoiceController::class, 'issue']);
        Route::post('/invoices/{invoice}/pay', [TutorInvoiceController::class, 'pay']);
        Route::post('/invoices/{invoice}/pdf', [TutorInvoiceController::class, 'pdf']);

        // ===== 小テスト（生徒: ダウンロード・写真提出・結果閲覧・分析） =====
        // 生徒が自分で問題 PDF を作って出力する（記録なし）。教材・行の一覧は講師の出題用と同じ
        Route::get('/quiz-books', [QuizController::class, 'books']);
        Route::get('/resource-books/{resourceBook}/quiz-rows', [QuizController::class, 'bookRows']);
        Route::post('/quizzes/print-pdf', [QuizController::class, 'printPdf']);
        Route::get('/quizzes', [QuizController::class, 'index']);
        Route::get('/quizzes/stats', [QuizController::class, 'stats']);
        Route::get('/quizzes/{quiz}', [QuizController::class, 'show']);
        Route::get('/quizzes/{quiz}/download', [QuizController::class, 'download']);
        Route::get('/quizzes/{quiz}/result-pdf', [QuizController::class, 'resultPdf']);
        Route::get('/quizzes/{quiz}/pages/{page}/answer-image', [QuizController::class, 'answerImage']);
        Route::get('/quizzes/{quiz}/pages/{page}/annotated-image', [QuizController::class, 'annotatedImage']);
        Route::get('/quizzes/{quiz}/pages/{page}/render-image', [QuizController::class, 'renderImage']);
        Route::post('/quizzes/{quiz}/pages/{page}/answer', [QuizController::class, 'uploadAnswer']);
        Route::post('/quizzes/{quiz}/submit', [QuizController::class, 'submit']);
        // 自己出題（生徒が自分で小テストを登録。講師側の一覧にも出る）と、自己出題した小テストの編集・削除・採点・添削（講師の採点と両方できる）
        Route::post('/quizzes', [QuizController::class, 'store']);
        Route::put('/quizzes/{quiz}', [QuizController::class, 'update']);
        Route::delete('/quizzes/{quiz}', [QuizController::class, 'destroy']);
        Route::get('/quizzes/{quiz}/answers-pdf', [QuizController::class, 'answersPdf']);
        Route::post('/quizzes/{quiz}/pages/{page}/annotations', [QuizController::class, 'saveAnnotations']);
        Route::put('/quizzes/{quiz}/pages/{page}/grade', [QuizController::class, 'grade']);
        Route::put('/quizzes/{quiz}/score', [QuizController::class, 'score']);
        Route::post('/quizzes/{quiz}/finish', [QuizController::class, 'finish']);
        Route::post('/quizzes/{quiz}/reopen', [QuizController::class, 'reopen']);
        Route::post('/quizzes/{quiz}/retest', [QuizController::class, 'retest']); // 再テスト（同じ出題内容で新しい小テスト。multipart）

        // ===== 英文法・語法 問題演習（スクランブル。問題は共通データ・回答履歴は生徒ごと。採点は画面側） =====
        Route::get('/grammar/books', [GrammarController::class, 'books']);
        Route::get('/grammar/questions', [GrammarController::class, 'questions']);
        Route::get('/grammar/questions/{question}/explanation', [GrammarController::class, 'explanation']);
        Route::get('/grammar/questions/{question}/image/{kind}', [GrammarController::class, 'image'])->where('kind', 'problem|answer|explanation');
        Route::post('/grammar/questions/{question}/attempt', [GrammarController::class, 'attempt']);
        Route::put('/grammar/attempts/{attempt}', [GrammarController::class, 'updateAttempt']);
        Route::get('/grammar/questions/{question}/attempts', [GrammarController::class, 'attempts']); // 1 問の回答履歴（全回）
        // チェックシート用: 文法・語法 725 問の日ごとの結果（正解・不正解・あいまい）
        Route::get('/grammar/checksheet', [GrammarController::class, 'checksheet']);
        // 問題と解答の Excel 出力（series=scramble|first_step または book=）
        Route::get('/grammar/export', [GrammarController::class, 'export']);

        // ===== 学習カード（鉄緑会 英文法の覚える表現・例文、合格る確率・合格る計算の問題。カードは共通データ・回答履歴は生徒ごと） =====
        Route::get('/cards/decks', [CardController::class, 'decks']);
        Route::get('/cards/decks/{deck}/items', [CardController::class, 'items']);
        Route::get('/cards/decks/{deck}/checksheet', [CardController::class, 'checksheet']);
        Route::get('/cards/decks/{deck}/export', [CardController::class, 'export']); // 問題と解答の Excel 出力
        Route::get('/cards/items/{item}/image/{kind}', [CardController::class, 'image'])->where('kind', 'problem|answer|lead|fig[1-9]'); // lead=リード文（共テ）・figN=図解（AP 午後）
        Route::post('/cards/items/{item}/image/{kind}', [CardController::class, 'storeImage'])->where('kind', 'problem|answer'); // 画像の差し替え（生徒ごと）
        Route::delete('/cards/items/{item}/image/{kind}', [CardController::class, 'destroyImage'])->where('kind', 'problem|answer'); // 差し替えを取り消して元の画像に戻す
        Route::get('/cards/decks/{deck}/pdfs', [CardController::class, 'pdfs']); // 対応する教材の PDF（画像の切り出し元）
        Route::post('/cards/items/{item}/attempt', [CardController::class, 'attempt']);
        Route::put('/cards/attempts/{attempt}', [CardController::class, 'updateAttempt']);

        // ===== 1 回の出題（セッション）の記録: 問題数・正解数・解答時間（スクランブル・英単語・学習カード共通） =====
        Route::get('/quiz-sessions', [QuizSessionController::class, 'index']);
        Route::post('/quiz-sessions', [QuizSessionController::class, 'store']);
        Route::post('/quiz-sessions/{session}/finish', [QuizSessionController::class, 'finish']);

        // ===== 英単語クイズ サブシステム =====
        Route::get('/study-resources', [StudyResourceController::class, 'index']);

        // 単語 CRUD・付帯機能
        Route::get('/study-resources/{studyResource}/vocabularies', [VocabularyController::class, 'indexByResource']);
        Route::post('/sections/{section}/vocabularies', [VocabularyController::class, 'store']);
        Route::put('/vocabularies/{vocabulary}', [VocabularyController::class, 'update']);
        Route::delete('/vocabularies/{vocabulary}', [VocabularyController::class, 'destroy']);
        Route::delete('/study-resources/{studyResource}/vocabularies', [VocabularyController::class, 'destroyAll']);

        Route::get('/vocabularies/template', [VocabularyController::class, 'template']);
        Route::get('/study-resources/{studyResource}/vocabularies/export', [VocabularyController::class, 'export']);
        Route::post('/study-resources/{studyResource}/vocabularies/import', [VocabularyController::class, 'import']);

        Route::get('/vocabularies/{vocabulary}/image', [VocabularyController::class, 'showImage']);
        Route::post('/vocabularies/{vocabulary}/image', [VocabularyController::class, 'uploadImage']);
        Route::delete('/vocabularies/{vocabulary}/image', [VocabularyController::class, 'deleteImage']);

        // 学習系
        Route::get('/study-resources/{studyResource}/quiz', [VocabularyQuizController::class, 'quiz']);
        Route::post('/vocabularies/{vocabulary}/attempt', [VocabularyQuizController::class, 'attempt']);
        Route::put('/vocabulary-attempts/{attempt}', [VocabularyQuizController::class, 'updateAttempt']); // 「あいまい」の付け外し
        Route::get('/study-resources/{studyResource}/vocabularies/checksheet', [VocabularyQuizController::class, 'checksheet']);
        Route::get('/study-resources/{studyResource}/vocabularies/stats', [VocabularyQuizController::class, 'stats']);
        Route::get('/study-resources/{studyResource}/vocabularies/incorrect', [VocabularyQuizController::class, 'incorrect']);

        // トップページ用: 英単語の習得進捗（全体 + セクション別）
        Route::get('/vocabulary-progress', [VocabularyQuizController::class, 'homeProgress']);

        // ===== ファイル共有（生徒と講師で学習データの PDF などを階層フォルダで共有。検索・閲覧） =====
        Route::get('/shared/browse', [SharedFileController::class, 'browse']);
        Route::get('/shared/folders', [SharedFileController::class, 'folders']);
        Route::get('/shared/search', [SharedFileController::class, 'search']);
        Route::post('/shared/folders', [SharedFileController::class, 'storeFolder']);
        Route::post('/shared/folders/ensure', [SharedFileController::class, 'ensureFolders']);
        Route::put('/shared/folders/{folder}', [SharedFileController::class, 'updateFolder']);
        Route::delete('/shared/folders/{folder}', [SharedFileController::class, 'destroyFolder']);
        Route::post('/shared/files/chunk', [SharedFileController::class, 'uploadChunk']);
        Route::post('/shared/files', [SharedFileController::class, 'storeFile']);
        Route::put('/shared/files/{file}', [SharedFileController::class, 'updateFile']);
        Route::delete('/shared/files/{file}', [SharedFileController::class, 'destroyFile']);
        Route::get('/shared/files/{file}', [SharedFileController::class, 'showFile']); // 共有リンクから開くとき（ページ指定のリンク）
        Route::get('/shared/files/{file}/file', [SharedFileController::class, 'file']);

        // ===== 質問事項（生徒 ⇄ 講師の質問スレッド。メッセージ・添付・既読・LINE 通知） =====
        Route::get('/questions', [QuestionController::class, 'index']);
        Route::get('/questions/unread-count', [QuestionController::class, 'unreadCount']);
        Route::post('/questions', [QuestionController::class, 'store']);
        Route::post('/questions/attachments/chunk', [QuestionController::class, 'uploadChunk']);
        Route::get('/questions/{thread}', [QuestionController::class, 'show']);
        Route::put('/questions/{thread}', [QuestionController::class, 'update']);
        Route::delete('/questions/{thread}', [QuestionController::class, 'destroy']);
        Route::post('/questions/{thread}/messages', [QuestionController::class, 'storeMessage']);
        Route::put('/question-messages/{message}', [QuestionController::class, 'updateMessage']);
        Route::delete('/question-messages/{message}', [QuestionController::class, 'destroyMessage']);
        Route::get('/question-attachments/{attachment}', [QuestionController::class, 'attachment']);
    });

    // ================================================================
    // 家庭教師（tutor）のみ: 担当生徒のデータを対象に読み書き
    //   各コントローラは targetUserId() により生徒スコープで動作する
    // ================================================================
    Route::middleware('role:tutor')->prefix('tutor')->group(function () {
        // トップページ用: 生徒の学習記録（期間指定）と統計
        Route::get('/records', [RecordController::class, 'index']);
        Route::get('/records/stats', [RecordController::class, 'stats']);

        // 科目別学習状況（読み取りのみ）
        Route::get('/study-items', [StudyItemController::class, 'index']);

        // カレンダー予定（生徒と共有・模試予定など）
        Route::get('/events', [CalendarEventController::class, 'index']);
        Route::post('/events', [CalendarEventController::class, 'store']);
        Route::put('/events/{calendarEvent}', [CalendarEventController::class, 'update']);
        Route::delete('/events/{calendarEvent}', [CalendarEventController::class, 'destroy']);

        // 課題の対象選択用ツリー（教材→章→行）
        Route::get('/goals/link-options', [GoalController::class, 'linkOptions']);

        // 課題設定（個別学習データから選択して期限を設定）
        Route::get('/assignments', [AssignmentController::class, 'index']);
        Route::post('/assignments', [AssignmentController::class, 'store']);
        Route::put('/assignments/{assignment}', [AssignmentController::class, 'update']);
        Route::delete('/assignments/{assignment}', [AssignmentController::class, 'destroy']);
        Route::get('/assignments/{assignment}/items', [AssignmentController::class, 'items']);

        // 教材への PDF 紐づけ（担当生徒の教材に対して操作）
        Route::get('/resource-books/{resourceBook}/pdfs', [ResourceBookPdfController::class, 'index']);
        Route::post('/resource-books/{resourceBook}/pdfs/chunk', [ResourceBookPdfController::class, 'uploadChunk']);
        Route::post('/resource-books/{resourceBook}/pdfs', [ResourceBookPdfController::class, 'store']);
        Route::put('/resource-book-pdfs/{pdf}', [ResourceBookPdfController::class, 'update']);
        Route::delete('/resource-book-pdfs/{pdf}', [ResourceBookPdfController::class, 'destroy']);
        Route::get('/resource-book-pdfs/{pdf}/file', [ResourceBookPdfController::class, 'file']);
        Route::get('/resource-book-pdfs/{pdf}/pages/{page}', [ResourceBookPdfController::class, 'page'])->whereNumber('page');

        // 請求書管理（講師: 稼働時間の登録・締め・請求内容確認・支払確認・PDF）
        Route::get('/invoices', [TutorInvoiceController::class, 'index']);
        Route::get('/invoices/{invoice}', [TutorInvoiceController::class, 'show']);
        Route::post('/invoice-entries', [TutorInvoiceController::class, 'storeEntry']);
        Route::delete('/invoice-entries/{entry}', [TutorInvoiceController::class, 'destroyEntry']);
        Route::put('/invoices/{invoice}', [TutorInvoiceController::class, 'update']);
        Route::post('/invoices/{invoice}/close', [TutorInvoiceController::class, 'close']);
        Route::post('/invoices/{invoice}/reopen', [TutorInvoiceController::class, 'reopen']);
        Route::post('/invoices/{invoice}/confirm', [TutorInvoiceController::class, 'confirm']);
        Route::post('/invoices/{invoice}/confirm-payment', [TutorInvoiceController::class, 'confirmPayment']);
        Route::post('/invoices/{invoice}/pdf', [TutorInvoiceController::class, 'pdf']);

        // 小テスト（出題・添削・採点・分析）
        Route::get('/quiz-books', [QuizController::class, 'books']);
        Route::get('/resource-books/{resourceBook}/quiz-rows', [QuizController::class, 'bookRows']);
        Route::get('/quizzes', [QuizController::class, 'index']);
        Route::get('/quizzes/stats', [QuizController::class, 'stats']);
        Route::post('/quizzes', [QuizController::class, 'store']);
        Route::get('/quizzes/{quiz}', [QuizController::class, 'show']);
        Route::put('/quizzes/{quiz}', [QuizController::class, 'update']);
        Route::delete('/quizzes/{quiz}', [QuizController::class, 'destroy']);
        Route::get('/quizzes/{quiz}/download', [QuizController::class, 'download']);
        Route::get('/quizzes/{quiz}/result-pdf', [QuizController::class, 'resultPdf']);
        Route::get('/quizzes/{quiz}/answers-pdf', [QuizController::class, 'answersPdf']);
        Route::get('/quizzes/{quiz}/pages/{page}/answer-image', [QuizController::class, 'answerImage']);
        Route::get('/quizzes/{quiz}/pages/{page}/annotated-image', [QuizController::class, 'annotatedImage']);
        Route::get('/quizzes/{quiz}/pages/{page}/render-image', [QuizController::class, 'renderImage']);
        Route::post('/quizzes/{quiz}/pages/{page}/annotations', [QuizController::class, 'saveAnnotations']); // multipart のため POST

        // 英単語テスト出題用: 担当生徒の単語帳（読み取りのみ）
        Route::get('/study-resources', [StudyResourceController::class, 'index']);
        Route::get('/study-resources/{studyResource}/vocabularies', [VocabularyController::class, 'indexByResource']);
        Route::put('/quizzes/{quiz}/pages/{page}/grade', [QuizController::class, 'grade']);
        Route::put('/quizzes/{quiz}/score', [QuizController::class, 'score']);
        Route::post('/quizzes/{quiz}/finish', [QuizController::class, 'finish']);
        Route::post('/quizzes/{quiz}/reopen', [QuizController::class, 'reopen']);
        Route::post('/quizzes/{quiz}/retest', [QuizController::class, 'retest']); // 再テスト（同じ出題内容で新しい小テスト。multipart）

        // スクランブル英文法・語法のチェックシート（担当生徒の解答結果を ○△× で画面表示）
        Route::get('/grammar/books', [GrammarController::class, 'books']);
        Route::get('/grammar/questions', [GrammarController::class, 'questions']);
        Route::get('/grammar/checksheet', [GrammarController::class, 'checksheet']);
        // シートの ○△× をタップしたときの問題と解答・解説の画像、担当生徒の回答履歴
        Route::get('/grammar/questions/{question}/image/{kind}', [GrammarController::class, 'image'])->where('kind', 'problem|answer|explanation');
        Route::get('/grammar/questions/{question}/attempts', [GrammarController::class, 'attempts']);

        // ===== ファイル共有（生徒と講師で学習データの PDF などを階層フォルダで共有。検索・閲覧） =====
        Route::get('/shared/browse', [SharedFileController::class, 'browse']);
        Route::get('/shared/folders', [SharedFileController::class, 'folders']);
        Route::get('/shared/search', [SharedFileController::class, 'search']);
        Route::post('/shared/folders', [SharedFileController::class, 'storeFolder']);
        Route::post('/shared/folders/ensure', [SharedFileController::class, 'ensureFolders']);
        Route::put('/shared/folders/{folder}', [SharedFileController::class, 'updateFolder']);
        Route::delete('/shared/folders/{folder}', [SharedFileController::class, 'destroyFolder']);
        Route::post('/shared/files/chunk', [SharedFileController::class, 'uploadChunk']);
        Route::post('/shared/files', [SharedFileController::class, 'storeFile']);
        Route::put('/shared/files/{file}', [SharedFileController::class, 'updateFile']);
        Route::delete('/shared/files/{file}', [SharedFileController::class, 'destroyFile']);
        Route::get('/shared/files/{file}', [SharedFileController::class, 'showFile']);
        Route::get('/shared/files/{file}/file', [SharedFileController::class, 'file']);

        // ===== 質問事項（生徒 ⇄ 講師の質問スレッド。メッセージ・添付・既読・LINE 通知） =====
        Route::get('/questions', [QuestionController::class, 'index']);
        Route::get('/questions/unread-count', [QuestionController::class, 'unreadCount']);
        Route::post('/questions', [QuestionController::class, 'store']);
        Route::post('/questions/attachments/chunk', [QuestionController::class, 'uploadChunk']);
        Route::get('/questions/{thread}', [QuestionController::class, 'show']);
        Route::put('/questions/{thread}', [QuestionController::class, 'update']);
        Route::delete('/questions/{thread}', [QuestionController::class, 'destroy']);
        Route::post('/questions/{thread}/messages', [QuestionController::class, 'storeMessage']);
        Route::put('/question-messages/{message}', [QuestionController::class, 'updateMessage']);
        Route::delete('/question-messages/{message}', [QuestionController::class, 'destroyMessage']);
        Route::get('/question-attachments/{attachment}', [QuestionController::class, 'attachment']);

        // ===== 計画表（ガントチャート）。講師自身の計画表（tutor_id = 講師）を生徒側とは別に持つ。生徒の計画表は一覧と複製のみ =====
        Route::get('/gantt-charts', [GanttController::class, 'index']);
        Route::post('/gantt-charts', [GanttController::class, 'store']);
        Route::get('/gantt-charts/{chart}', [GanttController::class, 'show']);
        Route::put('/gantt-charts/{chart}', [GanttController::class, 'update']);
        Route::delete('/gantt-charts/{chart}', [GanttController::class, 'destroy']);
        Route::post('/gantt-charts/{chart}/duplicate', [GanttController::class, 'duplicate']);
        Route::post('/gantt-charts/{chart}/pdf', [GanttController::class, 'pdf']);
        Route::get('/gantt-charts/{chart}/excel', [GanttController::class, 'excel']);
        Route::post('/gantt-charts/{chart}/rows', [GanttController::class, 'storeRow']);
        Route::put('/gantt-charts/{chart}/rows/reorder', [GanttController::class, 'reorderRows']);
        Route::put('/gantt-rows/{row}', [GanttController::class, 'updateRow']);
        Route::delete('/gantt-rows/{row}', [GanttController::class, 'destroyRow']);
        Route::post('/gantt-rows/{row}/tasks', [GanttController::class, 'storeTask']);
        Route::put('/gantt-tasks/{task}', [GanttController::class, 'updateTask']);
        Route::delete('/gantt-tasks/{task}', [GanttController::class, 'destroyTask']);
    });
});
