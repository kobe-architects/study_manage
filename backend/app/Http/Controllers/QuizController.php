<?php

namespace App\Http\Controllers;

use App\Models\Quiz;
use App\Models\QuizPage;
use App\Models\ResourceBook;
use App\Models\ResourceBookItem;
use App\Models\ResourceBookPdf;
use App\Models\StudyRecord;
use App\Models\StudyResource;
use App\Models\Subject;
use App\Models\User;
use App\Support\ImageTools;
use App\Support\LineNotify;
use App\Support\PdfTools;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * 小テスト。
 *   講師(tutor): 出題（教材の PDF ページ / 英単語テストを組み合わせて出題 PDF を生成）・添削・採点
 *   生徒(owner): 出題 PDF のダウンロード・回答写真の提出・結果閲覧
 *   両方: 一覧・詳細・分析
 * targetUserId により生徒スコープで動作する（公開ルートは routes/api.php で制限）。
 *
 * 英単語テストのページは、画面側（講師のブラウザ）で描画した問題用紙画像・解答用紙画像を
 * multipart（payload=JSON, renders[i], answerRenders[i]）で受け取り、出題 PDF に画像として組み込む。
 */
class QuizController extends Controller
{
    public const VOCAB_TEST_TYPES = ['meaning', 'spelling', 'fill_spelling'];

    public const VOCAB_TEST_FORMATS = ['free', 'choice'];

    // ====================== 出題用データ（講師） ======================

    /** 教材一覧（PDF 紐づけ数付き）。pdfCount > 0 の教材が出題可能 */
    public function books(Request $request): JsonResponse
    {
        $userId = $this->targetUserId($request);
        $books = ResourceBook::with('subject')
            ->withCount(['pdfs', 'items'])
            ->where('user_id', $userId)
            // 生徒側限定の教材（鉄緑会など）は講師には出さない
            ->when($request->user()->isTutor(), fn ($q) => $q->where('student_only', false))
            ->orderBy('type')
            ->orderByDesc('pinned')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $data = $books->map(fn (ResourceBook $b) => [
            'id' => $b->id,
            'type' => $b->type,
            'title' => $b->title,
            'subjectName' => $b->subject?->name,
            'colorVivid' => $b->subject?->color_vivid ?? '#475569',
            'pdfCount' => (int) $b->pdfs_count,
            'rowCount' => (int) $b->items_count,
        ]);

        return response()->json(['data' => $data]);
    }

    /** 出題ページ選択用の行一覧（学習状況・出題履歴・PDF ごとの対応ページ付き） */
    public function bookRows(Request $request, ResourceBook $resourceBook): JsonResponse
    {
        $userId = $this->targetUserId($request);
        abort_unless($resourceBook->user_id === $userId, 403);
        abort_if($request->user()->isTutor() && $resourceBook->student_only, 403, 'この教材は生徒側限定です。');

        $pdfs = $resourceBook->pdfs()->get();
        $rows = $resourceBook->items()->get();
        $ids = $rows->pluck('id');

        $records = StudyRecord::where('user_id', $userId)
            ->whereIn('resource_book_item_id', $ids)
            ->selectRaw('resource_book_item_id, COUNT(*) as c, MAX(studied_on) as last_on')
            ->groupBy('resource_book_item_id')
            ->get()
            ->keyBy('resource_book_item_id');

        // 出題履歴（過去に出題した回数と、最後に採点された小テストの得点率）
        $history = QuizPage::query()
            ->join('quizzes', 'quizzes.id', '=', 'quiz_pages.quiz_id')
            ->where('quizzes.user_id', $userId)
            ->whereIn('quiz_pages.resource_book_item_id', $ids)
            ->orderBy('quiz_pages.id')
            ->get(['quiz_pages.resource_book_item_id as item_id', 'quizzes.status as q_status', 'quizzes.score as q_score', 'quizzes.max_score as q_max'])
            ->groupBy('item_id');
        $lastRate = function ($hist): ?int {
            $g = $hist?->filter(fn ($h) => $h->q_status === Quiz::STATUS_GRADED && $h->q_score !== null && $h->q_max > 0)->last();

            return $g ? (int) round($g->q_score / $g->q_max * 100) : null;
        };

        /**
         * row_pages による行→ページ。[[pdfId => page, ...], ...]（行が複数ページなら要素が複数）。
         * ページ数が PDF ごとに違う場合は少ない方に合わせる。
         */
        $rowPagesFor = function (int $rowId) use ($pdfs): array {
            $per = [];
            foreach ($pdfs as $p) {
                $pages = $p->pagesForRow($rowId);
                if ($pages !== []) {
                    $per[(string) $p->id] = $pages;
                }
            }
            if ($per === []) {
                return [];
            }
            $n = min(array_map('count', $per));
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $out[] = array_map(fn (array $pages) => $pages[$i], $per);
            }

            return $out;
        };

        $pagesFor = function (?string $seq) use ($pdfs): object {
            $pages = [];
            foreach ($pdfs as $p) {
                $pg = $p->pageForSeq($seq);
                if ($pg !== null) {
                    $pages[(string) $p->id] = $pg;
                }
            }

            return (object) $pages;
        };

        $data = [];
        foreach ($rows as $r) {
            $rec = $records->get($r->id);
            $hist = $history->get($r->id);
            $base = [
                'id' => $r->id,
                'chapter' => $r->chapter,
                // 一覧の見出しに使うグループ（スタディサプリは「第N講 …」。なければ章）
                'group' => $r->meta['講'] ?? null,
                'difficulty' => $r->difficulty,
                'checkFlag' => $r->check_flag,
                'important' => (bool) $r->important,
                'recordCount' => (int) ($rec->c ?? 0),
                'lastDate' => $rec?->last_on,
                'quizCount' => $hist ? $hist->count() : 0,
                'lastRate' => $lastRate($hist),
            ];

            // 章行に出題用ページ（STEP① など）が定義されていれば展開する
            // meta.quiz_pages = [[冊子ページ, ラベル, 表示番号(任意)], ...]（学習記録は章単位・出題はページ単位の両立用）
            // 表示番号（「UNIT 1」など）を指定すると、一覧とラベルでは冊子ページの代わりにそれを番号として表示する
            $specs = $r->quizPageSpecs();
            if ($specs !== []) {
                foreach ($specs as $i => $spec) {
                    $seq = $spec[0];
                    $data[] = $base + [
                        'key' => $r->id.'-'.$i,
                        'seqNo' => $spec[2] ?? $seq,
                        'title' => $spec[1],
                        'pages' => $pagesFor($seq),
                        'guideMinutes' => $r->guideMinutesForQuizPage($i),
                    ];
                }
            } elseif (($rowPages = $rowPagesFor($r->id)) !== []) {
                // 行→ページの対応表（row_pages）がある PDF: 複数ページなら ①② に分けて並べる
                foreach ($rowPages as $i => $pages) {
                    $data[] = $base + [
                        'key' => count($rowPages) > 1 ? $r->id.'-'.$i : (string) $r->id,
                        'seqNo' => $r->seq_no,
                        'title' => (string) $r->title.(count($rowPages) > 1 ? ' '.mb_substr('①②③④⑤⑥⑦⑧⑨⑩', $i, 1) : ''),
                        'pages' => (object) $pages,
                        'guideMinutes' => $r->guideMinutes(),
                    ];
                }
            } else {
                $data[] = $base + [
                    'key' => (string) $r->id,
                    'seqNo' => $r->seq_no,
                    'title' => $r->title,
                    'pages' => $pagesFor($r->seq_no),
                    'guideMinutes' => $r->guideMinutes(),
                ];
            }
        }

        return response()->json(['data' => $data]);
    }

    /**
     * 生徒用: 選んだページだけの問題 PDF をその場で作って返す（小テストとしては登録せず、履歴も残さない）。
     * pages: [{type:'pdf', pdfId, page} | {type:'image', index}（images.{index} の表紙画像） | {type:'blank'}, ...]
     * （最大 200 ページ。本番実測: 40 ページで peak 23MB・1 秒未満）。multipart のため pages は JSON 文字列でも受ける。
     */
    public function printPdf(Request $request): BinaryFileResponse
    {
        $userId = $this->targetUserId($request);
        $input = $request->all();
        if (is_string($input['pages'] ?? null)) {
            $input['pages'] = json_decode($input['pages'], true);
        }
        $data = Validator::make($input, [
            'pages' => ['required', 'array', 'min:1', 'max:200'],
            'pages.*.type' => ['nullable', 'in:pdf,image,blank'],
            'pages.*.pdfId' => ['nullable', 'integer'],
            'pages.*.page' => ['nullable', 'integer', 'min:1'],
            'pages.*.index' => ['nullable', 'integer', 'min:0'],
            'pages.*.stamp' => ['nullable', 'integer', 'min:0'],
            'title' => ['nullable', 'string', 'max:100'],
        ])->validate();
        $pdfs = ResourceBookPdf::whereHas('book', fn ($q) => $q->where('user_id', $userId))->get()->keyBy('id');
        $sources = [];
        foreach ($data['pages'] as $p) {
            $type = $p['type'] ?? 'pdf';
            if ($type === 'blank') {
                $sources[] = ['blank' => true];

                continue;
            }
            if ($type === 'image') {
                $file = $request->file('images.'.(int) ($p['index'] ?? -1));
                abort_if($file === null, 422, '表紙画像がありません。');
                $sources[] = ['image' => $file->getRealPath()];

                continue;
            }
            $pdf = $pdfs->get((int) ($p['pdfId'] ?? 0));
            abort_if($pdf === null, 422, 'PDF が見つかりません。');
            abort_if((int) ($p['page'] ?? 0) > $pdf->page_count || (int) ($p['page'] ?? 0) < 1, 422, 'ページ番号が PDF の範囲外です。');
            // 目安時間のスタンプ（images[stamp]。フロントで描画した透過 PNG）
            $stamp = isset($p['stamp']) ? $request->file('images.'.(int) $p['stamp']) : null;
            $sources[] = ['path' => $pdf->absolutePath(), 'page' => (int) $p['page'], 'stamp' => $stamp?->getRealPath()];
        }
        $out = tempnam(sys_get_temp_dir(), 'quizprint').'.pdf';
        PdfTools::extractPages($sources, $out);
        $name = $this->safeName(trim((string) ($data['title'] ?? '')) ?: '小テスト_'.now()->format('Ymd'));

        return response()->file($out, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('inline', $name.'.pdf', 'quiz-print.pdf'),
        ])->deleteFileAfterSend(true);
    }

    // ====================== 小テスト CRUD ======================

    public function index(Request $request): JsonResponse
    {
        $userId = $this->targetUserId($request);
        $quizzes = Quiz::with(['creator:id,name', 'book:id,title,subject_id', 'book.subject:id,name,sort_order,color_vivid', 'retestOf:id,score,max_score,status'])
            ->withCount([
                'pages',
                'pages as answered_count' => fn ($q) => $q->whereNotNull('answer_path'),
                'pages as submitted_count' => fn ($q) => $q->whereNotNull('submitted_at'),
                'retests',
            ])
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->get();
        $scores = $this->scoreSums($quizzes->pluck('id')->all());
        $today = Carbon::today();

        return response()->json([
            'data' => $quizzes->map(fn (Quiz $q) => $this->summary($q, $scores->get($q->id), $today))->values(),
        ]);
    }

    public function show(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeQuiz($request, $quiz);
        $quiz->load(['creator:id,name', 'book:id,title,subject_id', 'book.subject:id,name,sort_order,color_vivid', 'pages.pdf:id,title,resource_book_id,page_count,page_links', 'pages.refPdf:id,title,page_count', 'pages.item', 'retestOf:id,score,max_score,status']);
        $quiz->loadCount([
            'pages',
            'pages as answered_count' => fn ($q) => $q->whereNotNull('answer_path'),
            'pages as submitted_count' => fn ($q) => $q->whereNotNull('submitted_at'),
            'retests',
        ]);

        $data = $this->summary($quiz, $this->scoreSums([$quiz->id])->get($quiz->id), Carbon::today());
        // 解答（英単語テスト）は講師・自己出題した生徒、または添削済みの場合のみ返す
        $withAnswers = $request->user()->isTutor() || $this->isSelfCreated($request, $quiz) || $quiz->status === Quiz::STATUS_GRADED;
        $data['pages'] = $quiz->pages->map(fn (QuizPage $p) => $this->pagePayload($p, $quiz, $withAnswers))->values();

        return response()->json(['data' => $data]);
    }

    /**
     * 出題: ページ指定から小テストを作成し、出題 PDF を生成する。
     * 講師（tutor）の出題のほか、生徒（owner）が自分で出題する「自己出題」にも使う（created_by が生徒自身。講師側の一覧にも出る）。
     */
    public function store(Request $request): JsonResponse
    {
        $userId = $this->targetUserId($request);
        $data = $this->validatePayload($request, true);
        // 教材は任意（英単語テストのみの小テストは教材なし）
        $book = ! empty($data['bookId']) ? ResourceBook::where('user_id', $userId)->findOrFail($data['bookId']) : null;
        $pages = $this->normalizePages($data['pages'], $userId, $request->user()->isTutor());
        $this->requireRenders($request, $pages);

        $quiz = DB::transaction(function () use ($request, $userId, $data, $book, $pages) {
            $quiz = Quiz::create([
                'user_id' => $userId,
                'created_by' => $request->user()->id,
                'group_key' => $data['groupKey'] ?? null,
                'resource_book_id' => $book?->id,
                'title' => $this->titleOf($data['title'] ?? null, $book),
                'note' => $data['note'] ?? null,
                'due_on' => $data['dueOn'] ?? null,
                'max_score_per_page' => $data['maxScore'] ?? 10,
            ]);
            $this->createPages($quiz, $pages, $request);

            return $quiz;
        });
        $this->saveCover($quiz, $request);
        $this->saveStamps($quiz, $request);
        $this->generatePdf($quiz);

        // LINE 通知（複数教材をまとめて出題した場合は最初のパートのみ）。講師の出題は生徒へ。
        // 生徒の自己出題は通知しない（ユーザー指示 2026-12-01: 自己出題の出題・提出・完了は講師へ通知しない）
        $gk = $data['groupKey'] ?? null;
        if ($request->user()->isTutor() && ($gk === null || ! Quiz::where('group_key', $gk)->where('id', '<', $quiz->id)->exists())) {
            LineNotify::push(
                $quiz->user,
                "小テストが出題されました。\n「{$quiz->title}」"
                .($quiz->due_on ? '（期限 '.$quiz->due_on->toDateString().'）' : ''),
            );
        }

        return response()->json(['data' => ['id' => $quiz->id]], 201);
    }

    public function update(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeManage($request, $quiz);
        $data = $this->validatePayload($request, false);

        $payload = [];
        if (array_key_exists('title', $data)) {
            $payload['title'] = $this->titleOf($data['title'], $quiz->book);
        }
        if (array_key_exists('note', $data)) {
            $payload['note'] = $data['note'];
        }
        if (array_key_exists('dueOn', $data)) {
            $payload['due_on'] = $data['dueOn'];
        }
        if (! empty($data['maxScore'])) {
            $payload['max_score_per_page'] = $data['maxScore'];
        }
        if ($payload !== []) {
            $quiz->update($payload);
        }

        if (array_key_exists('pages', $data)) {
            abort_unless($quiz->status === Quiz::STATUS_ASSIGNED, 422, '提出後は出題ページを変更できません。');
            $pages = $this->normalizePages($data['pages'], $quiz->user_id, $request->user()->isTutor());
            $this->requireRenders($request, $pages);
            DB::transaction(function () use ($quiz, $pages, $request) {
                Storage::disk('local')->deleteDirectory($quiz->dir().'/vocab');
                $quiz->pages()->delete();
                $this->createPages($quiz, $pages, $request);
            });
            $this->saveCover($quiz, $request);
            $this->saveStamps($quiz, $request);
            $this->generatePdf($quiz);
        } elseif ($request->hasFile('cover')) {
            // タイトルなどの変更だけでも表紙は作り直す
            $this->saveCover($quiz, $request);
            $this->generatePdf($quiz);
        }

        return response()->json(['data' => ['id' => $quiz->id]]);
    }

    public function destroy(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeManage($request, $quiz);
        $quiz->delete(); // booted() でファイル一式も削除

        return response()->json(['message' => 'deleted']);
    }

    // ====================== ファイル ======================

    /** 出題 PDF（教材ページ + 英単語テスト）。講師は ?answers=1 で英単語テストの解答用紙を末尾に付けて取得できる */
    public function download(Request $request, Quiz $quiz): BinaryFileResponse
    {
        $this->authorizeQuiz($request, $quiz);
        abort_if($quiz->file_path === null, 404);

        if ($request->boolean('answers') && ($request->user()->isTutor() || $this->isSelfCreated($request, $quiz))) {
            $withAnswers = $this->buildPdfWithAnswers($quiz);
            if ($withAnswers !== null) {
                return response()->file($withAnswers, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $this->safeName($quiz->title).'_解答つき.pdf', 'quiz-'.$quiz->id.'-answers.pdf'),
                ]);
            }
        }

        $abs = Storage::disk('local')->path($quiz->file_path);
        abort_unless(is_file($abs), 404);

        return response()->file($abs, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $this->safeName($quiz->title).'.pdf', 'quiz-'.$quiz->id.'.pdf'),
        ]);
    }

    /**
     * 英単語テストの解答用紙を末尾に付けた出題 PDF を生成して絶対パスを返す（講師用）。
     * 英単語テストのページが無い場合は null（通常の出題 PDF を返す）。
     */
    private function buildPdfWithAnswers(Quiz $quiz): ?string
    {
        $disk = Storage::disk('local');
        $sources = [];
        $answers = [];
        foreach ($quiz->pages()->with('pdf')->get() as $p) {
            if ($p->isVocab()) {
                if ($p->render_path === null) {
                    return null;
                }
                $sources[] = ['image' => $disk->path($p->render_path)];
                if ($p->answer_render_path && $disk->exists($p->answer_render_path)) {
                    $answers[] = ['image' => $disk->path($p->answer_render_path)];
                }
            } else {
                if ($p->pdf === null) {
                    return null;
                }
                $sources[] = $this->pageSource($quiz, $p);
            }
        }
        if ($answers === []) {
            return null;
        }
        $rel = $quiz->dir().'/quiz_with_answers.pdf';
        PdfTools::extractPages([...$sources, ...$answers], $disk->path($rel));

        return $disk->path($rel);
    }

    /** 英単語テストの解答 PDF（講師用。自己出題した生徒も） */
    public function answersPdf(Request $request, Quiz $quiz): BinaryFileResponse
    {
        $this->authorizeManage($request, $quiz);
        $disk = Storage::disk('local');
        $images = [];
        foreach ($quiz->pages()->get() as $p) {
            if ($p->answer_render_path && $disk->exists($p->answer_render_path)) {
                $images[] = ['path' => $disk->path($p->answer_render_path), 'header' => "Page {$p->page_no}  (answer key)"];
            }
        }
        abort_if($images === [], 404, '英単語テストのページがありません。');
        $rel = $quiz->dir().'/answers.pdf';
        PdfTools::imagesToPdf($images, $disk->path($rel));

        return response()->file($disk->path($rel), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $this->safeName($quiz->title).'_解答.pdf', 'quiz-'.$quiz->id.'-answers.pdf'),
        ]);
    }

    /** 添削結果 PDF（注釈を合成した回答画像を1ページ1枚で出力） */
    public function resultPdf(Request $request, Quiz $quiz): BinaryFileResponse
    {
        $this->authorizeQuiz($request, $quiz);
        $disk = Storage::disk('local');
        $pages = $quiz->pages()->with('item')->get();
        $n = $pages->count();
        $images = [];
        foreach ($pages as $p) {
            $rel = $p->annotated_path ?? $p->answer_path;
            if ($rel === null || ! $disk->exists($rel)) {
                continue;
            }
            $scoreText = $quiz->score !== null && $quiz->max_score !== null ? "   Score: {$quiz->score}/{$quiz->max_score}" : '';
            $no = $p->item?->seq_no !== null && preg_match('/^[0-9A-Za-z.\-]+$/', (string) $p->item->seq_no) ? '  No.'.$p->item->seq_no : '';
            $kind = $p->isVocab() ? '  (vocabulary test)' : '';
            $images[] = [
                'path' => $disk->path($rel),
                'header' => "Page {$p->page_no}/{$n}{$no}{$kind}{$scoreText}",
            ];
        }
        abort_if($images === [], 404, '回答画像がありません。');

        $rel = $quiz->dir().'/result.pdf';
        PdfTools::imagesToPdf($images, $disk->path($rel));

        return response()->file($disk->path($rel), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $this->safeName($quiz->title).'_添削.pdf', 'quiz-'.$quiz->id.'-result.pdf'),
        ]);
    }

    public function answerImage(Request $request, Quiz $quiz, QuizPage $page): BinaryFileResponse
    {
        $this->authorizePage($request, $quiz, $page);

        return $this->imageResponse($page->answer_path);
    }

    public function annotatedImage(Request $request, Quiz $quiz, QuizPage $page): BinaryFileResponse
    {
        $this->authorizePage($request, $quiz, $page);

        return $this->imageResponse($page->annotated_path);
    }

    /** 英単語テストの問題用紙画像 */
    public function renderImage(Request $request, Quiz $quiz, QuizPage $page): BinaryFileResponse
    {
        $this->authorizePage($request, $quiz, $page);

        return $this->imageResponse($page->render_path);
    }

    // ====================== 生徒: 提出 ======================

    /** 回答写真のアップロード（ページ単位）。差し替え時は以前の添削・採点を無効化する */
    public function uploadAnswer(Request $request, Quiz $quiz, QuizPage $page): JsonResponse
    {
        $this->authorizePage($request, $quiz, $page);
        abort_if($quiz->status === Quiz::STATUS_GRADED, 422, '採点・添削済みの小テストには提出できません。');
        $request->validate(['image' => ['required', 'file', 'max:25600']]);

        try {
            $jpeg = ImageTools::normalizeJpeg((string) file_get_contents($request->file('image')->getRealPath()));
        } catch (\Throwable) {
            abort(422, '対応していない画像形式です。');
        }

        $disk = Storage::disk('local');
        $rel = $quiz->dir().'/answers/p'.$page->page_no.'.jpg';
        $disk->put($rel, $jpeg);
        if ($page->annotated_path && $disk->exists($page->annotated_path)) {
            $disk->delete($page->annotated_path);
        }
        $page->update([
            'answer_path' => $rel,
            'answer_uploaded_at' => now(),
            'annotations' => null,
            'annotated_path' => null,
            'mark' => null,
            'score' => null,
            'comment' => null,
        ]);

        return response()->json(['data' => $this->pagePayload($page->fresh(['pdf', 'refPdf', 'item']), $quiz, false)]);
    }

    /**
     * 提出。
     * - 通常の提出: 全ページ撮影済みで status: submitted（全ページの submitted_at を記録）。
     * - 分割提出（partial=true）: 撮影済みのページだけ先に提出する。該当ページに submitted_at を記録し、
     *   status は partial（分割提出中）。講師は提出済みのページだけ先に採点・添削できるが、全ページが提出されるまで
     *   「提出済み」にはならず、採点・添削の完了もできない。全ページがそろった時点で submitted になる。
     *   自己採点は分割提出では使えない（全ページ提出時のみ）。
     * 自己採点済み（selfGraded）の場合は得点・満点を保存してそのまま graded にする（講師の採点・添削を待たずに結果・分析へ反映）。
     *   同じ小テストに自己採点できない問題（記述など）が混在するときは reviewRequested=true（先生に添削をお願いする）を付けられる。
     *   graded のままだが review_requested を立て、講師側では「添削依頼」として添削対象に表示する（講師が完了すると外れる）。
     * 講師が完了した採点・添削は再提出できないが、自己採点のみのものは撮り直し・点数の修正のために再提出できる。
     */
    public function submit(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeQuiz($request, $quiz);
        abort_if($quiz->status === Quiz::STATUS_GRADED && ! $quiz->self_graded, 422, '採点・添削済みの小テストは再提出できません。');
        $data = $request->validate([
            'partial' => ['nullable', 'boolean'],
            'selfGraded' => ['nullable', 'boolean'],
            'reviewRequested' => ['nullable', 'boolean'],
            'score' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'maxScore' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:500'],
            'times' => ['nullable', 'array'],
            'times.*' => ['nullable', 'integer', 'min:0', 'max:600'],
        ]);
        $partial = (bool) ($data['partial'] ?? false);
        $selfGraded = (bool) ($data['selfGraded'] ?? false);
        // 先生に添削をお願いする（自己採点つきの提出のときだけ意味を持つ。再提出のたびに生徒の指定で上書き）
        $reviewRequested = $selfGraded && (bool) ($data['reviewRequested'] ?? false);
        $pageCount = $quiz->pages()->count();
        $answered = $quiz->pages()->whereNotNull('answer_path')->count();
        $missing = $pageCount - $answered;
        if ($partial) {
            abort_if($quiz->status === Quiz::STATUS_GRADED, 422, '採点済みの小テストは分割提出できません。');
            abort_if($selfGraded, 422, '分割提出では自己採点はできません。全ページを提出するときに入力してください。');
            abort_if($answered === 0, 422, '提出できる撮影済みのページがありません。');
            // 全ページそろっていれば通常の提出として扱う
            $partial = $missing > 0;
        } else {
            abort_if($missing > 0, 422, "未撮影のページが {$missing} ページあります。");
        }
        // 各問題（ページ）の回答にかかった時間（分）。送られてきたページだけ更新する
        foreach (($data['times'] ?? []) as $pageId => $min) {
            $quiz->pages()->where('id', (int) $pageId)->update(['answer_minutes' => $min === null ? null : (int) $min]);
        }
        // 先生への一言（任意）。再提出のたびに上書きする
        $note = trim((string) ($data['note'] ?? ''));
        $note = $note === '' ? null : $note;

        // 撮影済みでまだ提出していないページを提出済みにする（分割提出で先に出したページの日時は保持）
        $newlySubmitted = $quiz->pages()->whereNotNull('answer_path')->whereNull('submitted_at')->update(['submitted_at' => now()]);

        if ($partial) {
            $quiz->update(['status' => Quiz::STATUS_PARTIAL, 'submitted_at' => null, 'graded_at' => null, 'review_requested' => false, 'submit_note' => $note]);
        } elseif ($selfGraded) {
            abort_if(! isset($data['score'], $data['maxScore']), 422, '自己採点の得点・満点を入力してください。');
            abort_if($data['score'] > $data['maxScore'], 422, '得点が満点を超えています。');
            $quiz->update([
                'status' => Quiz::STATUS_GRADED, 'submitted_at' => now(), 'graded_at' => now(),
                'self_graded' => true, 'review_requested' => $reviewRequested,
                'score' => $data['score'], 'max_score' => $data['maxScore'], 'submit_note' => $note,
            ]);
        } elseif ($quiz->self_graded) {
            // 自己採点していたものを通常の提出（講師の採点待ち）に戻す
            $quiz->update([
                'status' => Quiz::STATUS_SUBMITTED, 'submitted_at' => now(), 'graded_at' => null,
                'self_graded' => false, 'review_requested' => false, 'score' => null, 'max_score' => null, 'submit_note' => $note,
            ]);
        } else {
            $quiz->update(['status' => Quiz::STATUS_SUBMITTED, 'submitted_at' => now(), 'review_requested' => false, 'submit_note' => $note]);
        }

        // 出題した講師へ LINE 通知（連携時のみ）
        $studentName = $quiz->user->settings?->name ?: $quiz->user->name;
        $part = $quiz->book?->title ?? '英単語テスト';
        $noteLine = $note !== null ? "一言: {$note}\n" : '';
        if ($partial) {
            $message = "{$studentName}さんが小テスト「{$quiz->title}」（{$part}）の一部を分割提出しました。\n"
                ."提出済み {$answered} / {$pageCount} ページ（今回 {$newlySubmitted} ページ）\n".$noteLine
                .'提出済みのページは先に採点・添削できます（完了は全ページの提出後）。';
        } elseif ($selfGraded) {
            $rate = (int) round($data['score'] / $data['maxScore'] * 100);
            $message = "{$studentName}さんが小テスト「{$quiz->title}」（{$part}）を自己採点して提出しました。\n"
                ."得点 {$data['score']} / {$data['maxScore']}点（{$rate}%）\n".$noteLine
                .($reviewRequested ? '添削の依頼があります。自己採点できない問題の添削をお願いします。' : '');
        } else {
            $message = "{$studentName}さんが小テスト「{$quiz->title}」（{$part}）を提出しました。\n".$noteLine.'採点・添削をお願いします。';
        }
        if ($quiz->created_by === $quiz->user_id) {
            // 自己出題は通知しない（ユーザー指示 2026-12-01）。ただし「先生への一言」を書いたときと添削の依頼を付けたときは、先生あてなので担当の講師たちへ送る
            if ($note !== null || $reviewRequested) {
                $this->notifyTutors($quiz->user, $message);
            }
        } else {
            LineNotify::push($quiz->creator, $message);
        }

        return response()->json(['data' => [
            'id' => $quiz->id,
            'status' => $quiz->status,
            'selfGraded' => $quiz->self_graded,
            'reviewRequested' => $quiz->review_requested,
            'submittedPageCount' => $answered,
            'pageCount' => $pageCount,
        ]]);
    }

    // ====================== 講師: 添削・採点 ======================

    /** 添削注釈（ベクター JSON）と合成画像の保存 */
    public function saveAnnotations(Request $request, Quiz $quiz, QuizPage $page): JsonResponse
    {
        $this->authorizePage($request, $quiz, $page);
        $this->authorizeManage($request, $quiz);
        $data = $request->validate([
            'annotations' => ['nullable', 'string', 'max:4000000'],
            'image' => ['nullable', 'file', 'max:25600'],
        ]);

        $ann = null;
        if (! empty($data['annotations'])) {
            $ann = json_decode($data['annotations'], true);
            abort_if(! is_array($ann), 422, '注釈データが不正です。');
        }
        $disk = Storage::disk('local');
        $payload = ['annotations' => $ann];
        if ($request->hasFile('image')) {
            $rel = $quiz->dir().'/annotated/p'.$page->page_no.'.jpg';
            $disk->put($rel, ImageTools::normalizeJpeg((string) file_get_contents($request->file('image')->getRealPath()), 2400));
            $payload['annotated_path'] = $rel;
        } elseif ($ann === null || ($ann['items'] ?? []) === []) {
            if ($page->annotated_path && $disk->exists($page->annotated_path)) {
                $disk->delete($page->annotated_path);
            }
            $payload['annotated_path'] = null;
        }
        $page->update($payload);

        return response()->json(['data' => $this->pagePayload($page->fresh(['pdf', 'refPdf', 'item']), $quiz, true)]);
    }

    /** 採点（○△× / 点数 / コメント）。点数省略時は ○=満点 △=半分 ×=0 */
    /** ページごとのコメント（生徒に表示）。ページ別の○△×評価は廃止し、採点は小テスト全体の得点・満点で行う */
    public function grade(Request $request, Quiz $quiz, QuizPage $page): JsonResponse
    {
        $this->authorizePage($request, $quiz, $page);
        $this->authorizeManage($request, $quiz);
        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        $page->update(['comment' => $data['comment'] ?? null]);

        return response()->json(['data' => $this->pagePayload($page->fresh(['pdf', 'refPdf', 'item']), $quiz, true)]);
    }

    /** 小テスト全体の採点（得点＝分子・満点＝分母）。null で未入力に戻せる */
    public function score(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeManage($request, $quiz);
        $data = $request->validate([
            'score' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'maxScore' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $score = $data['score'] ?? null;
        $max = $data['maxScore'] ?? null;
        abort_if($score !== null && $max !== null && $score > $max, 422, '得点が満点を超えています。');
        $quiz->update(['score' => $score, 'max_score' => $max]);

        return response()->json(['data' => [
            'id' => $quiz->id,
            'score' => $quiz->score,
            'maxScore' => $quiz->max_score,
            'rate' => $quiz->score !== null && $quiz->max_score > 0 ? (int) round($quiz->score / $quiz->max_score * 100) : null,
        ]]);
    }

    /** 添削完了（得点・満点が入力済みで status: graded） */
    public function finish(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeManage($request, $quiz);
        abort_if($quiz->status === Quiz::STATUS_ASSIGNED, 422, 'まだ提出されていません。');
        abort_if($quiz->status === Quiz::STATUS_PARTIAL, 422, '分割提出中です。全ページが提出されてから完了できます。');
        abort_if($quiz->score === null || $quiz->max_score === null, 422, '採点（得点・満点）が未入力です。');

        // 講師が完了した採点で自己採点を上書きする（生徒が自分で添削して完了したときは「自己採点」のまま）。添削の依頼は講師の完了で外れる
        $quiz->update([
            'status' => Quiz::STATUS_GRADED, 'graded_at' => now(), 'self_graded' => ! $request->user()->isTutor(),
            'review_requested' => $request->user()->isTutor() ? false : $quiz->review_requested,
        ]);

        // LINE 通知（連携時のみ）。講師が完了すれば生徒へ。生徒が自分で完了したとき（自己出題）は通知しない（ユーザー指示 2026-12-01）
        $scoreText = "（{$quiz->score} / {$quiz->max_score}点）";
        if ($request->user()->isTutor()) {
            LineNotify::push(
                $quiz->user,
                "小テスト「{$quiz->title}」の採点・添削が完了しました{$scoreText}。\n結果を確認しましょう。",
            );
        }

        return response()->json(['data' => ['id' => $quiz->id, 'status' => $quiz->status]]);
    }

    /**
     * 再テスト: 採点・添削済みの小テストと同じ出題内容（ページ・英単語テストの問題用紙・目安時間のスタンプ）で新しい小テストを作る。
     * 回答・添削・得点は引き継がず、retest_of_id で元の小テストにつなぐ（一覧に「再テスト」と前回の得点を表示）。
     * 表紙はフロントが新しい題名で描いて送る（無ければ元の表紙をそのまま使う）。講師の再テストは生徒へ LINE 通知、生徒の自己出題の再テストは通知しない。
     * multipart（payload JSON + cover）。
     */
    public function retest(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeManage($request, $quiz);
        abort_unless($quiz->status === Quiz::STATUS_GRADED, 422, '再テストは採点・添削済みの小テストから作成できます。');
        $raw = $request->input('payload');
        $input = is_string($raw) ? json_decode($raw, true) : ($raw ?? []);
        abort_if(! is_array($input), 422, '入力データが不正です。');
        $v = Validator::make($input, [
            'title' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'dueOn' => ['nullable', 'date'],
        ])->validate();
        $title = trim((string) ($v['title'] ?? '')) ?: $this->retestTitle($quiz->title);
        $disk = Storage::disk('local');

        $new = DB::transaction(function () use ($request, $quiz, $v, $title, $disk) {
            $new = Quiz::create([
                'user_id' => $quiz->user_id,
                'created_by' => $request->user()->id,
                'group_key' => null,
                'retest_of_id' => $quiz->id,
                'resource_book_id' => $quiz->resource_book_id,
                'title' => $title,
                'note' => array_key_exists('note', $v) ? $v['note'] : $quiz->note,
                'due_on' => $v['dueOn'] ?? null,
                'max_score_per_page' => $quiz->max_score_per_page,
            ]);
            foreach ($quiz->pages as $p) {
                $page = $new->pages()->create([
                    'page_no' => $p->page_no,
                    'kind' => $p->kind,
                    'resource_book_pdf_id' => $p->resource_book_pdf_id,
                    'pdf_page' => $p->pdf_page,
                    'resource_book_item_id' => $p->resource_book_item_id,
                    'guide_minutes' => $p->guide_minutes,
                    'label' => $p->label,
                    'vocab_spec' => $p->vocab_spec,
                    'vocab_words' => $p->vocab_words,
                    'ref_pdf_id' => $p->ref_pdf_id,
                    'ref_page' => $p->ref_page,
                    'max_score' => $p->max_score,
                ]);
                if ($p->isVocab()) {
                    // 英単語テストの問題用紙・解答用紙の画像をコピー
                    $payload = [];
                    foreach (['render_path' => '/vocab/p'.$page->page_no.'.jpg', 'answer_render_path' => '/vocab/p'.$page->page_no.'-answer.jpg'] as $col => $suffix) {
                        if ($p->{$col} !== null && $disk->exists($p->{$col})) {
                            $disk->copy($p->{$col}, $new->dir().$suffix);
                            $payload[$col] = $new->dir().$suffix;
                        }
                    }
                    if ($payload !== []) {
                        $page->update($payload);
                    }
                }
            }

            return $new;
        });

        // 目安時間のスタンプと表紙（表紙はフロントが題名で描き直して送る。無ければ元のものをそのまま）
        foreach ($disk->files($quiz->dir().'/stamps') as $f) {
            $disk->copy($f, $new->dir().'/stamps/'.basename($f));
        }
        if ($request->hasFile('cover')) {
            $this->saveCover($new, $request);
        } elseif ($disk->exists($quiz->dir().'/cover.jpg')) {
            $disk->copy($quiz->dir().'/cover.jpg', $new->dir().'/cover.jpg');
        }
        $this->generatePdf($new);

        if ($request->user()->isTutor()) {
            LineNotify::push(
                $new->user,
                "小テストの再テストが出題されました。\n「{$new->title}」"
                .($new->due_on ? '（期限 '.$new->due_on->toDateString().'）' : ''),
            );
        }

        return response()->json(['data' => ['id' => $new->id]], 201);
    }

    /** 再テストの題名: 「○○」→「○○（再テスト）」→「○○（再テスト2）」… */
    private function retestTitle(string $title): string
    {
        if (preg_match('/^(.*?)（再テスト(\d*)）$/u', $title, $m)) {
            $n = $m[2] === '' ? 2 : ((int) $m[2]) + 1;

            return $m[1].'（再テスト'.$n.'）';
        }

        return mb_substr($title, 0, 240).'（再テスト）';
    }

    /** 添削のやり直し（graded → submitted） */
    public function reopen(Request $request, Quiz $quiz): JsonResponse
    {
        $this->authorizeManage($request, $quiz);
        abort_unless($quiz->status === Quiz::STATUS_GRADED, 422, '採点・添削済みの小テストではありません。');
        $quiz->update(['status' => Quiz::STATUS_SUBMITTED, 'graded_at' => null]);

        return response()->json(['data' => ['id' => $quiz->id, 'status' => $quiz->status]]);
    }

    // ====================== 分析 ======================

    /**
     * 採点結果の集計（全体・推移・章別・中分類別・難易度別・弱点例題）。
     * 採点は小テスト全体の得点／満点で行うため、章別などのページ単位の集計は
     * 「小テストの得点率 × ページ満点」で按分した値を使う（その単元を含む小テストの平均的な出来）。
     */
    public function stats(Request $request): JsonResponse
    {
        $userId = $this->targetUserId($request);
        $all = Quiz::with(['book:id,title,subject_id', 'book.subject:id,name,sort_order,color_vivid'])
            ->where('user_id', $userId)
            ->get(['id', 'title', 'status', 'graded_at', 'max_score_per_page', 'score', 'max_score', 'self_graded', 'review_requested', 'resource_book_id']);
        $graded = $all->where('status', Quiz::STATUS_GRADED)
            ->filter(fn (Quiz $q) => $q->score !== null && $q->max_score !== null && $q->max_score > 0)
            ->sortBy(fn (Quiz $q) => ($q->graded_at?->timestamp ?? 0) * 100000 + $q->id)
            ->values();
        $order = $graded->pluck('id')->flip();
        $quizById = $graded->keyBy('id');
        $rateOf = fn (Quiz $q) => $q->score / $q->max_score;

        $sum = (int) $graded->sum('score');
        $max = (int) $graded->sum('max_score');

        $timeline = $graded->map(fn (Quiz $q) => [
            'id' => $q->id,
            'title' => $q->title,
            'gradedOn' => $q->graded_at?->toDateString(),
            'score' => (int) $q->score,
            'max' => (int) $q->max_score,
            'rate' => (int) round($rateOf($q) * 100),
        ])->values();

        $pages = QuizPage::with(['item.studyItem.mid.major.subject', 'item.book:id,title'])
            ->whereIn('quiz_id', $graded->pluck('id'))
            ->get()
            ->sortBy(fn (QuizPage $p) => ($order[$p->quiz_id] ?? 0) * 1000 + $p->page_no)
            ->values();
        $maxOf = fn (QuizPage $p) => (int) ($p->max_score ?? $quizById[$p->quiz_id]->max_score_per_page);
        $scoreOf = fn (QuizPage $p) => $rateOf($quizById[$p->quiz_id]) * $maxOf($p);

        $group = function (callable $keyFn) use ($pages, $maxOf, $scoreOf) {
            $g = [];
            foreach ($pages as $p) {
                $k = $keyFn($p);
                if ($k === null) {
                    continue;
                }
                [$key, $label, $sub] = $k;
                $g[$key] ??= ['key' => $key, 'label' => $label, 'sub' => $sub, 'pages' => 0, 'quizzes' => [], 's' => 0.0, 'm' => 0];
                $g[$key]['pages']++;
                $g[$key]['quizzes'][$p->quiz_id] = true;
                $g[$key]['s'] += $scoreOf($p);
                $g[$key]['m'] += $maxOf($p);
            }

            return collect(array_values($g))->map(function (array $x) {
                $x['rate'] = $x['m'] > 0 ? (int) round($x['s'] / $x['m'] * 100) : null;
                $x['score'] = (int) round($x['s']);
                $x['max'] = $x['m'];
                $x['quizCount'] = count($x['quizzes']);
                unset($x['s'], $x['m'], $x['quizzes']);

                return $x;
            })->values();
        };

        $byChapter = $group(function (QuizPage $p) {
            if ($p->isVocab()) {
                $spec = $p->vocab_spec ?? [];

                return ['vocab:'.($spec['resourceId'] ?? 0), '英単語テスト', $spec['resourceName'] ?? null];
            }
            $i = $p->item;
            if (! $i || ! $i->chapter) {
                return null;
            }

            return [$i->resource_book_id.':'.$i->chapter, $i->chapter, $i->book?->title];
        });
        $byMid = $group(function (QuizPage $p) {
            $mid = $p->item?->studyItem?->mid;
            if (! $mid) {
                return null;
            }
            $subject = $mid->major?->subject?->name;

            return ['mid:'.$mid->id, $mid->name, trim(($subject ? $subject.' / ' : '').($mid->major?->name ?? ''))];
        });
        $byDifficulty = $group(function (QuizPage $p) {
            $d = $p->item?->difficulty;
            if (! $d) {
                return null;
            }

            return ['d:'.$d, $d, null];
        })->sortBy(fn (array $x) => mb_strlen($x['label']))->values();

        // 科目ごと → 教材ごとの採点済みデータ（教材のない英単語テストは「英語」の「英単語テスト」）
        $subjects = [];
        foreach ($graded as $q) {
            $subj = $q->book ? $q->book->subject : $this->englishSubject($userId);
            $sName = $q->book ? ($subj?->name ?? 'その他') : '英語';
            $bKey = $q->book ? 'b'.$q->book->id : 'vocab';
            $subjects[$sName] ??= [
                'name' => $sName, 'order' => (int) ($subj?->sort_order ?? 999), 'color' => $subj?->color_vivid ?? '#475569',
                's' => 0, 'm' => 0, 'books' => [],
            ];
            $subjects[$sName]['books'][$bKey] ??= [
                'bookId' => $q->book?->id, 'title' => $q->book?->title ?? '英単語テスト', 's' => 0, 'm' => 0, 'quizzes' => [],
            ];
            $subjects[$sName]['s'] += (int) $q->score;
            $subjects[$sName]['m'] += (int) $q->max_score;
            $subjects[$sName]['books'][$bKey]['s'] += (int) $q->score;
            $subjects[$sName]['books'][$bKey]['m'] += (int) $q->max_score;
            $subjects[$sName]['books'][$bKey]['quizzes'][] = [
                'id' => $q->id,
                'title' => $q->title,
                'gradedOn' => $q->graded_at?->toDateString(),
                'score' => (int) $q->score,
                'max' => (int) $q->max_score,
                'rate' => (int) round($rateOf($q) * 100),
                'selfGraded' => (bool) $q->self_graded,
            ];
        }
        $rateOfSum = fn (array $x) => $x['m'] > 0 ? (int) round($x['s'] / $x['m'] * 100) : null;
        $bySubject = collect(array_values($subjects))
            ->sortBy(fn (array $x) => sprintf('%05d%s', $x['order'], $x['name']))
            ->map(function (array $x) use ($rateOfSum, $byChapter) {
                $books = collect(array_values($x['books']))->map(function (array $b) use ($rateOfSum, $byChapter) {
                    $prefix = $b['bookId'] ? $b['bookId'].':' : 'vocab:';
                    // 新しい順
                    $b['quizzes'] = array_reverse($b['quizzes']);
                    $b['quizCount'] = count($b['quizzes']);
                    $b['score'] = $b['s'];
                    $b['max'] = $b['m'];
                    $b['rate'] = $rateOfSum($b);
                    // この教材の章別（英単語テストは単語帳別）
                    $b['chapters'] = $byChapter->filter(fn (array $c) => str_starts_with($c['key'], $prefix))->values()->all();
                    unset($b['s'], $b['m']);

                    return $b;
                })->sortByDesc('quizCount')->values()->all();

                return [
                    'name' => $x['name'], 'color' => $x['color'],
                    'quizCount' => array_sum(array_map(fn (array $b) => $b['quizCount'], $books)),
                    'score' => $x['s'], 'max' => $x['m'], 'rate' => $rateOfSum($x),
                    'books' => $books,
                ];
            })->values();

        // 弱点: 例題ごと（出題された小テストの得点率の平均）が 60% 未満（英単語テストは除く）
        $items = [];
        foreach ($pages as $p) {
            if ($p->isVocab()) {
                continue;
            }
            $q = $quizById[$p->quiz_id];
            $key = $p->resource_book_item_id ? 'i:'.$p->resource_book_item_id : 'l:'.$p->label;
            $items[$key] ??= [
                'itemId' => $p->resource_book_item_id,
                'label' => $p->label,
                'chapter' => $p->item?->chapter,
                'seqNo' => $p->item?->seq_no,
                'title' => $p->item?->title ?? $p->label,
                'difficulty' => $p->item?->difficulty,
                'attempts' => 0, 's' => 0.0, 'm' => 0, 'lastRate' => null, 'lastOn' => null,
            ];
            $items[$key]['attempts']++;
            $items[$key]['s'] += $scoreOf($p);
            $items[$key]['m'] += $maxOf($p);
            $items[$key]['lastRate'] = (int) round($rateOf($q) * 100);
            $items[$key]['lastOn'] = $q->graded_at?->toDateString();
        }
        $weak = collect(array_values($items))
            ->map(function (array $x) {
                $x['rate'] = $x['m'] > 0 ? (int) round($x['s'] / $x['m'] * 100) : null;
                $x['score'] = (int) round($x['s']);
                $x['max'] = $x['m'];
                unset($x['s'], $x['m']);

                return $x;
            })
            ->filter(fn (array $x) => $x['rate'] !== null && $x['rate'] < 60)
            ->sortBy([['rate', 'asc'], ['attempts', 'desc']])
            ->take(40)
            ->values();

        return response()->json(['data' => [
            'summary' => [
                'quizCount' => $all->count(),
                'assignedCount' => $all->where('status', Quiz::STATUS_ASSIGNED)->count(),
                'partialCount' => $all->where('status', Quiz::STATUS_PARTIAL)->count(),
                'submittedCount' => $all->where('status', Quiz::STATUS_SUBMITTED)->count(),
                // 自己採点つきで提出され、先生の添削を待っているもの（添削依頼）
                'reviewCount' => $all->where('status', Quiz::STATUS_GRADED)->where('review_requested', true)->count(),
                'gradedCount' => $graded->count(),
                'pageCount' => $pages->count(),
                'score' => $sum,
                'max' => $max,
                // 合計得点率（総得点 ÷ 総満点）と、小テストごとの得点率の平均
                'avgRate' => $max > 0 ? (int) round($sum / $max * 100) : null,
                'avgQuizRate' => $graded->count() ? (int) round($graded->avg(fn (Quiz $q) => $rateOf($q) * 100)) : null,
                'bestRate' => $graded->count() ? (int) round($graded->max(fn (Quiz $q) => $rateOf($q) * 100)) : null,
                'lastRate' => $graded->count() ? (int) round($rateOf($graded->last()) * 100) : null,
            ],
            'timeline' => $timeline,
            'bySubject' => $bySubject,
            'byChapter' => $byChapter,
            'byMid' => $byMid,
            'byDifficulty' => $byDifficulty,
            'weak' => $weak,
        ]]);
    }

    // ====================== 内部処理 ======================

    /**
     * JSON または multipart（payload=JSON 文字列 + renders[i] / answerRenders[i]）を受け取り検証する。
     */
    private function validatePayload(Request $request, bool $create): array
    {
        $input = $request->has('payload') ? json_decode((string) $request->input('payload'), true) : $request->all();
        abort_if(! is_array($input), 422, '入力データが不正です。');
        $req = $create ? 'required' : 'sometimes';

        return Validator::make($input, [
            'title' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'dueOn' => ['nullable', 'date'],
            'maxScore' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'bookId' => ['nullable', 'integer'],
            'groupKey' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'pages' => [$req, 'array', 'min:1', 'max:50'],
            'pages.*.kind' => ['nullable', 'in:pdf,vocab'],
            'pages.*.pdfId' => ['nullable', 'integer'],
            'pages.*.page' => ['nullable', 'integer', 'min:1'],
            'pages.*.itemId' => ['nullable', 'integer'],
            'pages.*.label' => ['nullable', 'string', 'max:255'],
            'pages.*.refPdfId' => ['nullable', 'integer'],
            'pages.*.refPage' => ['nullable', 'integer', 'min:1'],
            'pages.*.vocab' => ['nullable', 'array'],
            'pages.*.vocab.resourceId' => ['required_with:pages.*.vocab', 'integer'],
            'pages.*.vocab.testType' => ['required_with:pages.*.vocab', 'in:meaning,spelling,fill_spelling'],
            'pages.*.vocab.testFormat' => ['required_with:pages.*.vocab', 'in:free,choice'],
            'pages.*.vocab.sectionNames' => ['nullable', 'array'],
            'pages.*.vocab.words' => ['required_with:pages.*.vocab', 'array', 'min:1', 'max:60'],
            'pages.*.vocab.words.*.id' => ['required', 'integer'],
            'pages.*.vocab.words.*.question' => ['required', 'string', 'max:1000'],
            'pages.*.vocab.words.*.answer' => ['required', 'string', 'max:1000'],
            'pages.*.vocab.words.*.choices' => ['nullable', 'array', 'max:4'],
            'pages.*.vocab.words.*.choices.*' => ['string', 'max:500'],
            'pages.*.vocab.words.*.extra' => ['nullable', 'string', 'max:1000'],
        ])->validate();
    }

    private function titleOf(?string $title, ?ResourceBook $book): string
    {
        $t = trim((string) $title);
        if ($t !== '') {
            return $t;
        }
        $now = now();

        return ($book ? $book->title.' ' : '').'小テスト '.$now->format('n').'月'.$now->format('j').'日';
    }

    /** ページ指定を検証（生徒の教材に属する PDF / 行 / 単語帳のみ許可し、ページ範囲を確認） */
    private function normalizePages(array $pages, int $userId, bool $isTutor = true): array
    {
        $pdfs = ResourceBookPdf::whereHas('book', fn ($q) => $q->where('user_id', $userId))->get()->keyBy('id');
        $itemIds = array_values(array_filter(array_map(fn ($p) => $p['itemId'] ?? null, $pages)));
        $items = $itemIds === []
            ? collect()
            : ResourceBookItem::whereIn('id', $itemIds)->whereHas('book', fn ($q) => $q->where('user_id', $userId))->get()->keyBy('id');
        // 講師の出題では生徒専用の単語帳（鉄壁）は選択不可（生徒の自己出題では使える）
        $resources = StudyResource::where('user_id', $userId)
            ->when($isTutor, fn ($q) => $q->whereNotIn('name', StudyResourceController::TUTOR_HIDDEN_NAMES))
            ->get()
            ->keyBy('id');

        $out = [];
        foreach (array_values($pages) as $i => $p) {
            $kind = $p['kind'] ?? (isset($p['vocab']) ? QuizPage::KIND_VOCAB : QuizPage::KIND_PDF);

            if ($kind === QuizPage::KIND_VOCAB) {
                $v = $p['vocab'] ?? null;
                abort_if(! is_array($v), 422, '英単語テストの設定がありません。');
                $resource = $resources->get((int) $v['resourceId']);
                abort_if($resource === null, 422, '単語帳が見つかりません。');
                $words = array_values(array_map(fn ($w) => [
                    'id' => (int) $w['id'],
                    'question' => (string) $w['question'],
                    'answer' => (string) $w['answer'],
                    'choices' => array_values(array_map('strval', $w['choices'] ?? [])),
                    'extra' => isset($w['extra']) ? (string) $w['extra'] : null,
                ], $v['words']));
                $label = trim((string) ($p['label'] ?? '')) ?: '英単語テスト（'.$resource->name.'・'.count($words).'問）';
                $out[] = [
                    'index' => $i,
                    'page_no' => $i + 1,
                    'kind' => QuizPage::KIND_VOCAB,
                    'resource_book_pdf_id' => null,
                    'pdf_page' => null,
                    'resource_book_item_id' => null,
                    'label' => mb_substr($label, 0, 255),
                    'vocab_spec' => [
                        'resourceId' => $resource->id,
                        'resourceName' => $resource->name,
                        'sectionNames' => array_values(array_map('strval', $v['sectionNames'] ?? [])),
                        'testType' => $v['testType'],
                        'testFormat' => $v['testFormat'],
                        'count' => count($words),
                    ],
                    'vocab_words' => $words,
                    'max_score' => count($words),
                ];

                continue;
            }

            $pdf = ! empty($p['pdfId']) ? $pdfs->get((int) $p['pdfId']) : null;
            abort_if($pdf === null, 422, 'PDF が見つかりません。');
            $pageNo = (int) ($p['page'] ?? 0);
            abort_if($pageNo < 1 || $pageNo > $pdf->page_count, 422, "ページ番号が範囲外です（{$pdf->title} p.{$pageNo}）。");
            $refPdf = ! empty($p['refPdfId']) ? $pdfs->get((int) $p['refPdfId']) : null;
            $item = ! empty($p['itemId']) ? $items->get((int) $p['itemId']) : null;

            $label = trim((string) ($p['label'] ?? ''));
            if ($label === '') {
                $label = $item
                    ? trim(($item->seq_no !== null && $item->seq_no !== '' ? 'No.'.$item->seq_no.' ' : '').(string) $item->title)
                    : $pdf->title.' p.'.$pageNo;
            }

            $out[] = [
                'index' => $i,
                'page_no' => $i + 1,
                'kind' => QuizPage::KIND_PDF,
                'resource_book_pdf_id' => $pdf->id,
                'pdf_page' => $pageNo,
                'resource_book_item_id' => $item?->id,
                // 目安時間（教材の目標時間、または ★×5分）。複数ページに展開される行は先頭ページにだけ付ける
                'guide_minutes' => $item?->guideMinutesForQuizPage($item->quizPageIndexOf($pdf, $pageNo)),
                'label' => mb_substr($label, 0, 255),
                'ref_pdf_id' => $refPdf?->id,
                'ref_page' => $refPdf && ! empty($p['refPage']) ? min((int) $p['refPage'], $refPdf->page_count) : null,
            ];
        }

        return $out;
    }

    /**
     * 目安時間のスタンプ画像（stamps[分] = 透過 PNG）を小テストのフォルダに保存する。
     * サーバーには日本語フォントが無いため、フロントで描画した画像を出題 PDF の各ページ右上に置く。
     */
    private function saveStamps(Quiz $quiz, Request $request): void
    {
        $files = $request->file('stamps');
        if (! is_array($files)) {
            return;
        }
        $disk = Storage::disk('local');
        foreach ($files as $minutes => $file) {
            if (! is_numeric($minutes) || $file === null) {
                continue;
            }
            $disk->put($quiz->dir().'/stamps/'.(int) $minutes.'.png', (string) file_get_contents($file->getRealPath()));
        }
    }

    /** 出題 PDF のページ（教材ページ）のソース指定。目安時間のスタンプがあれば付ける */
    private function pageSource(Quiz $quiz, QuizPage $p): array
    {
        $disk = Storage::disk('local');
        $src = ['path' => $p->pdf->absolutePath(), 'page' => $p->pdf_page];
        if ($p->guide_minutes !== null) {
            $rel = $quiz->dir().'/stamps/'.$p->guide_minutes.'.png';
            if ($disk->exists($rel)) {
                $src['stamp'] = $disk->path($rel);
            }
        }

        return $src;
    }

    /** 英単語テストのページには問題用紙画像（renders[index]）が必要 */
    private function requireRenders(Request $request, array $pages): void
    {
        foreach ($pages as $p) {
            if ($p['kind'] === QuizPage::KIND_VOCAB) {
                abort_unless($request->hasFile('renders.'.$p['index']), 422, '英単語テストの問題用紙画像がありません（ページ '.$p['page_no'].'）。');
            }
        }
    }

    private function createPages(Quiz $quiz, array $pages, Request $request): void
    {
        $disk = Storage::disk('local');
        foreach ($pages as $p) {
            $index = $p['index'];
            unset($p['index']);
            $page = $quiz->pages()->create($p);
            if ($page->isVocab()) {
                $rel = $quiz->dir().'/vocab/p'.$page->page_no.'.jpg';
                $disk->put($rel, ImageTools::normalizeJpeg((string) file_get_contents($request->file('renders.'.$index)->getRealPath()), 2500, 90));
                $payload = ['render_path' => $rel];
                if ($request->hasFile('answerRenders.'.$index)) {
                    $arel = $quiz->dir().'/vocab/p'.$page->page_no.'-answer.jpg';
                    $disk->put($arel, ImageTools::normalizeJpeg((string) file_get_contents($request->file('answerRenders.'.$index)->getRealPath()), 2500, 90));
                    $payload['answer_render_path'] = $arel;
                }
                $page->update($payload);
            }
        }
    }

    /** 小テストの表紙画像（フロントで描画）を保存する。送られてこなければ変更しない */
    private function saveCover(Quiz $quiz, Request $request): void
    {
        if (! $request->hasFile('cover')) {
            return;
        }
        Storage::disk('local')->put(
            $quiz->dir().'/cover.jpg',
            ImageTools::normalizeJpeg((string) file_get_contents($request->file('cover')->getRealPath()), 2000, 88),
        );
    }

    /** 出題 PDF を生成する（表紙画像があれば先頭に付け、教材ページは抽出、英単語テストは画像を A4 に配置） */
    private function generatePdf(Quiz $quiz): void
    {
        $disk = Storage::disk('local');
        $sources = [];
        if ($disk->exists($quiz->dir().'/cover.jpg')) {
            $sources[] = ['image' => $disk->path($quiz->dir().'/cover.jpg')];
        }
        foreach ($quiz->pages()->with('pdf')->get() as $p) {
            if ($p->isVocab()) {
                abort_if($p->render_path === null, 422, '英単語テストの問題用紙がありません。');
                $sources[] = ['image' => $disk->path($p->render_path)];
            } else {
                abort_if($p->pdf === null, 422, 'PDF が見つかりません。');
                $sources[] = $this->pageSource($quiz, $p);
            }
        }
        $rel = $quiz->dir().'/quiz.pdf';
        PdfTools::extractPages($sources, $disk->path($rel));
        $quiz->update(['file_path' => $rel]);
    }

    /** 小テストごとのページ満点の合計（満点が未入力のときの既定値に使う） */
    private function scoreSums(array $quizIds)
    {
        if ($quizIds === []) {
            return collect();
        }

        return QuizPage::query()
            ->join('quizzes', 'quizzes.id', '=', 'quiz_pages.quiz_id')
            ->whereIn('quiz_pages.quiz_id', $quizIds)
            ->selectRaw('quiz_pages.quiz_id, SUM(COALESCE(quiz_pages.max_score, quizzes.max_score_per_page)) as max_total')
            ->groupBy('quiz_pages.quiz_id')
            ->get()
            ->keyBy('quiz_id');
    }

    /** 英単語テスト（教材なし）を「英語」の科目として扱うための科目情報（ユーザーごとにキャッシュ） */
    private array $englishSubjectCache = [];

    private function englishSubject(int $userId): ?Subject
    {
        return $this->englishSubjectCache[$userId] ??= Subject::where('user_id', $userId)->where('name', '英語')->first(['id', 'name', 'sort_order', 'color_vivid']);
    }

    /** 生徒の表示名（設定の名前があればそれ）。一覧の「一言」に付ける */
    private array $studentNameCache = [];

    private function studentName(int $userId): string
    {
        return $this->studentNameCache[$userId] ??= (string) (User::with('settings')->find($userId)?->settings?->name ?: User::find($userId)?->name ?? '');
    }

    private function summary(Quiz $q, $score, Carbon $today): array
    {
        $pageCount = (int) ($q->pages_count ?? 0);
        $answered = (int) ($q->answered_count ?? 0);
        $submittedPages = (int) ($q->submitted_count ?? 0);
        // 満点は講師が採点時に入力する。未入力ならページ満点の合計（英単語テストは出題数、教材ページは既定値）
        $defaultMax = $score !== null ? (int) $score->max_total : $pageCount * $q->max_score_per_page;
        $max = $q->max_score ?? $defaultMax;
        $sum = $q->score;
        $graded = $q->status === Quiz::STATUS_GRADED;

        return [
            'id' => $q->id,
            'title' => $q->title,
            'groupKey' => $q->group_key,
            'note' => $q->note,
            'dueOn' => $q->due_on?->toDateString(),
            'createdOn' => $q->created_at->toDateString(),
            'status' => $q->status,
            'pageCount' => $pageCount,
            'answeredCount' => $answered,
            // 講師へ提出済みのページ数（分割提出中は pageCount 未満。撮影だけで未提出のページは含まない）
            'submittedPageCount' => $submittedPages,
            'maxScorePerPage' => $q->max_score_per_page,
            'maxScore' => $max,
            'defaultMaxScore' => $defaultMax,
            'score' => $graded ? $sum : null,
            'rate' => $graded && $max > 0 && $sum !== null ? (int) round($sum / $max * 100) : null,
            // 生徒が提出時に自己採点したもの（得点は生徒の入力）
            'selfGraded' => (bool) $q->self_graded,
            // 自己採点つきの提出で「先生に添削をお願いする」が付いたもの（講師側では添削対象として表示。講師が完了すると false）
            'reviewRequested' => (bool) $q->review_requested,
            'submitNote' => $q->submit_note,
            // 採点（得点・満点）の入力状態（講師の採点画面用）
            'scoreEntered' => $q->score !== null && $q->max_score !== null,
            'enteredScore' => $q->score,
            'enteredMaxScore' => $q->max_score,
            'submittedAt' => $q->submitted_at?->toDateTimeString(),
            'gradedAt' => $q->graded_at?->toDateTimeString(),
            'bookId' => $q->resource_book_id,
            'bookTitle' => $q->book?->title,
            // 科目（一覧で科目ごとに分けるため）。教材のない英単語テストは「英語」扱い
            'subjectName' => $q->book ? ($q->book->subject?->name ?? 'その他') : '英語',
            'subjectOrder' => (int) (($q->book ? $q->book->subject?->sort_order : $this->englishSubject($q->user_id)?->sort_order) ?? 999),
            'subjectColor' => ($q->book ? $q->book->subject?->color_vivid : $this->englishSubject($q->user_id)?->color_vivid) ?? '#475569',
            'studentName' => $this->studentName($q->user_id),
            'createdByName' => $q->creator?->name,
            // 生徒が自分で出題した小テスト（講師の採点・添削のほか、生徒自身でも採点・添削できる）
            'selfCreated' => $q->created_by !== null && $q->created_by === $q->user_id,
            // 再テスト: 元の小テストと前回の得点（元が削除されていれば null）。retestCount はこの小テストから作った再テストの数
            'retestOfId' => $q->retest_of_id,
            'retestPrev' => $q->retestOf && $q->retestOf->status === Quiz::STATUS_GRADED && $q->retestOf->score !== null && $q->retestOf->max_score
                ? ['score' => $q->retestOf->score, 'maxScore' => $q->retestOf->max_score, 'rate' => (int) round($q->retestOf->score / $q->retestOf->max_score * 100)]
                : null,
            'retestCount' => (int) ($q->retests_count ?? 0),
            'overdue' => in_array($q->status, [Quiz::STATUS_ASSIGNED, Quiz::STATUS_PARTIAL], true) && $q->due_on !== null && $q->due_on->lt($today),
        ];
    }

    private function pagePayload(QuizPage $p, Quiz $quiz, bool $withAnswers): array
    {
        $item = $p->item;

        // 採点・添削時に表示する解答ページ。出題時の指定（ref）があればそれを、
        // なければ同じ教材の「解答」を含むタイトルの PDF の同ページを自動で使う（解答つき版とページが揃っている前提）。
        // 解答つき PDF が無くても、出題用 PDF の page_links に対応があれば同じ PDF 内の解答ページを使う（問題と解説が 1 冊の教材）
        $ansPdfId = $p->ref_pdf_id;
        $ansPage = $p->ref_page;
        $ansPdfTitle = $p->refPdf?->title;
        $ansPdfPageCount = $p->refPdf?->page_count;
        if ($ansPdfId === null && $p->pdf !== null && $p->pdf_page !== null) {
            $sibling = ResourceBookPdf::where('resource_book_id', $p->pdf->resource_book_id)
                ->where('id', '!=', $p->resource_book_pdf_id)
                ->where('title', 'like', '%解答%')
                ->orderBy('id')
                ->first();
            // ページ数が揃っていない教材は出題用 PDF の page_links（ページ → 解答ページ）で読み替える
            $link = ($p->pdf->page_links ?? [])[(string) $p->pdf_page] ?? null;
            $linked = (int) ($link ?? $p->pdf_page);
            if ($sibling !== null && $linked >= 1 && $linked <= $sibling->page_count) {
                $ansPdfId = $sibling->id;
                $ansPage = $linked;
                $ansPdfTitle = $sibling->title;
                $ansPdfPageCount = $sibling->page_count;
            } elseif ($sibling === null && $link !== null && $linked >= 1 && $linked <= $p->pdf->page_count) {
                $ansPdfId = $p->pdf->id;
                $ansPage = $linked;
                $ansPdfTitle = $p->pdf->title;
                $ansPdfPageCount = $p->pdf->page_count;
            }
        }

        return [
            'ansPdfId' => $ansPdfId,
            'ansPage' => $ansPage,
            'ansPdfTitle' => $ansPdfTitle,
            // 解答ページの前後に移動できる範囲（解説が複数ページに渡る教材用）
            'ansPdfPageCount' => $ansPdfPageCount,
            'id' => $p->id,
            'pageNo' => $p->page_no,
            'kind' => $p->kind,
            'label' => $p->label,
            'pdfId' => $p->resource_book_pdf_id,
            'pdfTitle' => $p->pdf?->title,
            'pdfPage' => $p->pdf_page,
            'itemId' => $p->resource_book_item_id,
            'chapter' => $item?->chapter,
            'seqNo' => $item?->seq_no,
            'itemTitle' => $item?->title,
            'difficulty' => $item?->difficulty,
            'guideMinutes' => $p->guide_minutes,
            'answerMinutes' => $p->answer_minutes,
            'refPdfId' => $p->ref_pdf_id,
            'refPdfTitle' => $p->refPdf?->title,
            'refPage' => $p->ref_page,
            'vocabSpec' => $p->vocab_spec,
            'vocabWords' => $withAnswers ? $p->vocab_words : null,
            'hasRender' => $p->render_path !== null,
            'hasAnswer' => $p->answer_path !== null,
            // 講師へ提出済みか（分割提出では撮影・アップロードだけのページは false。講師の採点・添削はこのページだけ）
            'submitted' => $p->submitted_at !== null,
            'submittedAt' => $p->submitted_at?->toDateTimeString(),
            'answerUploadedAt' => $p->answer_uploaded_at?->toDateTimeString(),
            'answerVersion' => $p->answer_uploaded_at?->timestamp,
            'annotations' => $p->annotations,
            'hasAnnotated' => $p->annotated_path !== null,
            'annotatedVersion' => $p->updated_at?->timestamp,
            'maxScore' => $p->maxScore($quiz),
            'comment' => $p->comment,
        ];
    }

    private function imageResponse(?string $rel): BinaryFileResponse
    {
        abort_if($rel === null, 404);
        $abs = Storage::disk('local')->path($rel);
        abort_unless(is_file($abs), 404);

        return response()->file($abs, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    private function safeName(string $title): string
    {
        return str_replace(['/', '\\', '%', '"'], '-', $title);
    }

    private function authorizeQuiz(Request $request, Quiz $quiz): void
    {
        abort_unless($quiz->user_id === $this->targetUserId($request), 403);
    }

    private function authorizePage(Request $request, Quiz $quiz, QuizPage $page): void
    {
        $this->authorizeQuiz($request, $quiz);
        abort_unless($page->quiz_id === $quiz->id, 404);
    }

    /** 生徒が自分で出題した小テストか（created_by が生徒自身） */
    private function isSelfCreated(Request $request, Quiz $quiz): bool
    {
        return ! $request->user()->isTutor() && $quiz->created_by === $request->user()->id;
    }

    /** 出題内容の変更・削除・採点・添削: 講師はすべて、生徒は自分で出題したものだけ */
    private function authorizeManage(Request $request, Quiz $quiz): void
    {
        $this->authorizeQuiz($request, $quiz);
        abort_unless($request->user()->isTutor() || $this->isSelfCreated($request, $quiz), 403, 'この小テストは先生が出題したものです。');
    }

    /** 生徒の担当講師たちへ LINE 通知（連携している講師のみ） */
    private function notifyTutors(User $student, string $message): void
    {
        foreach ($student->tutors()->get() as $tutor) {
            LineNotify::push($tutor, $message);
        }
    }
}
