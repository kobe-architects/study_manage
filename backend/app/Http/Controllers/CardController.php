<?php

namespace App\Http\Controllers;

use App\Models\CardAttempt;
use App\Models\CardDeck;
use App\Models\CardItem;
use App\Models\CardItemImage;
use App\Models\MistakeNote;
use App\Models\QuizSession;
use App\Models\ResourceBook;
use App\Models\ReviewState;
use App\Services\ReviewService;
use App\Support\ImageTools;
use App\Support\StudyExcel;
use App\Support\StudyRecordMarks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 学習カード（鉄緑会 英文法の「覚える表現」「例文」、合格る確率・合格る計算の問題）。
 * カードは全ユーザー共通のデータ（php artisan cards:import で登録）。回答履歴と復習状態だけ生徒ごと。
 * 採点は画面側（4 択の照合・自己判定）で行い、結果だけを記録する。生徒（owner）専用。
 * 画像（問題・解説）は生徒ごとに差し替えられる（card_item_images。元のカードの画像より優先）。
 */
class CardController extends Controller
{
    public function __construct(private ReviewService $review) {}

    /** 束の一覧（subject で絞る）と自分の回答状況（最新の回答で正解・不正解・未回答、復習期限） */
    public function decks(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $subject = $request->query('subject');
        $decks = CardDeck::query()->withCount('items')
            ->when($subject, fn ($q) => $q->where('subject', $subject))
            ->orderBy('sort_order')->orderBy('id')->get();
        if ($decks->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $lastIds = CardAttempt::query()->where('user_id', $userId)->selectRaw('MAX(id)')->groupBy('card_item_id');
        $rows = CardAttempt::query()
            ->whereIn('card_attempts.id', $lastIds)
            ->join('card_items', 'card_items.id', '=', 'card_attempts.card_item_id')
            ->selectRaw('card_items.card_deck_id AS deck_id, card_attempts.is_correct AS ok, COUNT(*) AS n')
            ->groupBy('card_items.card_deck_id', 'card_attempts.is_correct')
            ->get();
        $due = ReviewState::query()
            ->join('card_items', 'card_items.id', '=', 'review_states.item_id')
            ->where('review_states.user_id', $userId)->where('review_states.kind', ReviewState::KIND_CARD)
            ->whereNotNull('review_states.due_at')->where('review_states.due_at', '<=', now())
            ->selectRaw('card_items.card_deck_id AS deck_id, COUNT(*) AS n')
            ->groupBy('card_items.card_deck_id')
            ->pluck('n', 'deck_id');

        $data = $decks->map(function (CardDeck $d) use ($rows, $due) {
            $correct = (int) $rows->where('deck_id', $d->id)->where('ok', 1)->sum('n');
            $incorrect = (int) $rows->where('deck_id', $d->id)->where('ok', 0)->sum('n');

            return [
                'id' => $d->id,
                'key' => $d->key,
                'subject' => $d->subject,
                'name' => $d->name,
                'shortName' => $d->short_name ?? $d->name,
                'studentOnly' => (bool) $d->student_only,
                'resourceBookTitle' => $d->resource_book_title,
                'structure' => $d->structure,
                'total' => (int) $d->items_count,
                'correct' => $correct,
                'incorrect' => $incorrect,
                'unanswered' => max(0, (int) $d->items_count - $correct - $incorrect),
                'due' => (int) ($due[$d->id] ?? 0),
            ];
        });

        return response()->json(['data' => $data->values()]);
    }

    /** 束の全カード（絞り込み・出題順は画面側）。各カードに自分の回答状況を付ける */
    public function items(Request $request, CardDeck $deck): JsonResponse
    {
        $items = $deck->items()->get();
        $userId = $request->user()->id;
        $stats = $this->stats($userId, $items->pluck('id')->all());
        // このカードから作った間違いノートのページ（解答後の「間違いノートを作成／開く」用）
        $notes = MistakeNote::where('user_id', $userId)->whereIn('card_item_id', $items->pluck('id'))->pluck('id', 'card_item_id');
        // 生徒が差し替えた画像（カードの元の画像より優先）
        $custom = CardItemImage::where('user_id', $userId)->whereIn('card_item_id', $items->pluck('id'))->get()->groupBy('card_item_id');

        return response()->json(['data' => $items->map(fn (CardItem $i) => $this->format($i, $stats[$i->id] ?? null, $notes[$i->id] ?? null, $custom->get($i->id)))->values()]);
    }

    /**
     * 束に対応する個別学習データの教材（resource_book_title で照合）に紐づく PDF の一覧。
     * 「詳細解説の画像を編集」で教材のページから切り出すときの元になる。
     */
    public function pdfs(Request $request, CardDeck $deck): JsonResponse
    {
        $book = $deck->resource_book_title
            ? ResourceBook::with('pdfs')->where('user_id', $request->user()->id)->where('title', $deck->resource_book_title)->first()
            : null;
        $pdfs = $book ? $book->pdfs->map(fn ($p) => ['id' => $p->id, 'title' => $p->title, 'pageCount' => (int) $p->page_count])->values() : collect();

        return response()->json(['data' => ['bookId' => $book?->id, 'pdfs' => $pdfs]]);
    }

    /**
     * 問題・解答の画像（PDF から切り出した JPEG。過去問の図解は PNG。storage/app/private/cards/ 以下）。生徒が差し替えた画像があればそちら。
     * lead = 大問のリード文（共テの模試。extra.leadImage）、fig1〜9 = 図解（AP 午後。extra.figs の N 枚目）
     */
    public function image(Request $request, CardItem $item, string $kind): BinaryFileResponse
    {
        if ($kind === 'lead' || str_starts_with($kind, 'fig')) {
            $ex = $item->extra ?: [];
            $rel = $kind === 'lead' ? ($ex['leadImage'] ?? null) : ($ex['figs'][(int) substr($kind, 3) - 1] ?? null);
            abort_unless(is_string($rel) && $rel !== '' && ! str_contains($rel, '..'), 404);
            $path = storage_path('app/private/cards/'.$rel);
            abort_unless(is_file($path), 404);

            return response()->file($path, ['Content-Type' => str_ends_with(strtolower($path), '.png') ? 'image/png' : 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
        }
        $custom = CardItemImage::where('user_id', $request->user()->id)->where('card_item_id', $item->id)->where('kind', $kind)->first();
        if ($custom !== null) {
            $path = Storage::disk('local')->path($custom->path);
            abort_unless(is_file($path), 404);

            return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
        }
        $col = ['problem' => 'problem_image', 'answer' => 'answer_image'][$kind] ?? null;
        abort_unless($col !== null && $item->{$col}, 404);
        $path = storage_path('app/private/cards/'.$item->{$col});
        abort_unless(is_file($path), 404);
        $type = str_ends_with(strtolower($path), '.png') ? 'image/png' : 'image/jpeg';

        return response()->file($path, ['Content-Type' => $type, 'Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * 画像の差し替え（生徒ごと）。multipart の image（JPEG/PNG）を長辺 2000px の JPEG にそろえて保存し、
     * card_item_images に登録する（同じカード・種類は上書き）。元のカードの画像は変えない（cards:import でも消えない）。
     */
    public function storeImage(Request $request, CardItem $item, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, CardItemImage::KINDS, true), 404);
        $request->validate(['image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,heic', 'max:8192']]);
        $userId = $request->user()->id;
        $rel = "cards/custom/{$userId}/{$item->id}_{$kind}.jpg";
        try {
            $bytes = ImageTools::normalizeJpeg((string) file_get_contents($request->file('image')->getRealPath()), 2000, 88);
        } catch (\RuntimeException) {
            abort(422, '画像として読み込めませんでした。');
        }
        Storage::disk('local')->put($rel, $bytes);
        $row = CardItemImage::updateOrCreate(['user_id' => $userId, 'card_item_id' => $item->id, 'kind' => $kind], ['path' => $rel]);
        $row->touch();

        return response()->json(['data' => $this->imageState($item, $userId)]);
    }

    /** 差し替えを取り消して元のカードの画像に戻す */
    public function destroyImage(Request $request, CardItem $item, string $kind): JsonResponse
    {
        $userId = $request->user()->id;
        CardItemImage::where('user_id', $userId)->where('card_item_id', $item->id)->where('kind', $kind)->get()->each->delete();

        return response()->json(['data' => $this->imageState($item, $userId)]);
    }

    /** カードの画像の有無・版・差し替えの有無（画面のカードを更新する） */
    private function imageState(CardItem $item, int $userId): array
    {
        $custom = CardItemImage::where('user_id', $userId)->where('card_item_id', $item->id)->get();
        $f = $this->format($item, null, null, $custom);

        return ['hasProblemImage' => $f['hasProblemImage'], 'hasAnswerImage' => $f['hasAnswerImage'], 'iv' => $f['iv'], 'customImages' => $f['customImages']];
    }

    /** 回答を記録する（復習状態も進める） */
    public function attempt(Request $request, CardItem $item): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'string', 'max:20'],
            'isCorrect' => ['required', 'boolean'],
            'isUnsure' => ['sometimes', 'boolean'],
            'answer' => ['nullable', 'string', 'max:2000'],
            'elapsedMs' => ['nullable', 'integer', 'min:0', 'max:86400000'],
            'sessionId' => ['nullable', 'integer'],
        ]);
        $userId = $request->user()->id;
        $isCorrect = (bool) $data['isCorrect'];
        $isUnsure = $isCorrect && ! empty($data['isUnsure']);
        [$prev] = $this->review->applyResult($userId, ReviewState::KIND_CARD, $item->id, $isCorrect, $isUnsure);
        $sessionId = ! empty($data['sessionId']) && QuizSession::where('id', $data['sessionId'])->where('user_id', $userId)->exists() ? (int) $data['sessionId'] : null;
        $attempt = CardAttempt::create([
            'user_id' => $userId,
            'quiz_session_id' => $sessionId,
            'card_item_id' => $item->id,
            'mode' => $data['mode'],
            'is_correct' => $isCorrect,
            'is_unsure' => $isUnsure,
            'answer' => $data['answer'] ?? null,
            'answered_at' => now(),
            'elapsed_ms' => $data['elapsedMs'] ?? null,
            'review_prev' => ['state' => $prev],
        ]);

        return response()->json(['data' => [
            'attemptId' => $attempt->id,
            'stat' => $this->stats($userId, [$item->id])[$item->id] ?? null,
        ]]);
    }

    /** 回答の正誤（自己判定）・「あいまい」を付け替える。不正解にしたら「あいまい」は外れる */
    public function updateAttempt(Request $request, CardAttempt $attempt): JsonResponse
    {
        $userId = $request->user()->id;
        abort_unless($attempt->user_id === $userId, 403);
        $data = $request->validate([
            'isCorrect' => ['sometimes', 'boolean'],
            'isUnsure' => ['sometimes', 'boolean'],
        ]);
        $isCorrect = array_key_exists('isCorrect', $data) ? (bool) $data['isCorrect'] : $attempt->is_correct;
        $isUnsure = array_key_exists('isUnsure', $data) ? (bool) $data['isUnsure'] : $attempt->is_unsure;
        $attempt->update(['is_correct' => $isCorrect, 'is_unsure' => $isCorrect && $isUnsure]);
        $prev = $attempt->review_prev;
        $this->review->reapply($userId, ReviewState::KIND_CARD, $attempt->card_item_id, $prev['state'] ?? null, is_array($prev), $isCorrect, $isCorrect && $isUnsure);

        return response()->json(['data' => [
            'attemptId' => $attempt->id,
            'stat' => $this->stats($userId, [$attempt->card_item_id])[$attempt->card_item_id] ?? null,
        ]]);
    }

    /**
     * チェックシート用: 束のカードごとの日ごとの結果。
     * 同じ日に何度か解いたときは 1 日 1 つにまとめ、1 度でも不正解なら 0（赤）、正解だけであいまいがあれば 2（青）、それ以外 1（黒）。
     * 返り値: { marks: { カードの no: [[YYYY-MM-DD, 0|1|2], ...] } }
     */
    /** 束の全カードの問題と解答の Excel 出力（自分の回答状況つき）。画像だけのカードは答えの文字だけ */
    public function export(Request $request, CardDeck $deck): StreamedResponse
    {
        $items = $deck->items()->get();
        $binary = StudyExcel::cards($deck, $items, $this->stats($request->user()->id, $items->pluck('id')->all()));
        $filename = $deck->name.'_問題と解答.xlsx';

        return response()->streamDownload(fn () => print($binary), $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function checksheet(Request $request, CardDeck $deck): JsonResponse
    {
        $userId = $request->user()->id;
        $tz = max(-840, min(840, (int) $request->query('tz', 540)));
        // 日ごとの集計は PHP 側で行う（MySQL と SQLite の両方で動くように）
        $rows = CardAttempt::query()
            ->join('card_items', 'card_items.id', '=', 'card_attempts.card_item_id')
            ->where('card_attempts.user_id', $userId)
            ->where('card_items.card_deck_id', $deck->id)
            ->orderBy('card_items.no')->orderBy('card_attempts.answered_at')
            ->get(['card_items.no AS no', 'card_attempts.answered_at AS at', 'card_attempts.is_correct AS ok', 'card_attempts.is_unsure AS unsure']);
        $days = [];
        foreach ($rows as $r) {
            $d = \Carbon\Carbon::parse($r->at)->addMinutes($tz)->toDateString();
            $k = $r->no.'|'.$d;
            $cur = $days[$k] ?? ['no' => (int) $r->no, 'd' => $d, 'ok' => 1, 'unsure' => 0];
            $cur['ok'] = min($cur['ok'], (int) $r->ok);
            $cur['unsure'] = max($cur['unsure'], (int) $r->unsure);
            $days[$k] = $cur;
        }
        $marks = [];
        foreach ($days as $r) {
            $marks[$r['no']][] = [$r['d'], $r['ok'] === 0 ? 0 : ($r['unsure'] ? 2 : 1)];
        }

        // 個別学習データで同じ教材（resource_book_title）に登録した学習記録を重ねる（行＝カードなら回数欄、行＝章なら章の見出し）
        $items = CardItem::where('card_deck_id', $deck->id)->orderBy('no')
            ->get(['no', 'chapter_no', 'chapter', 'section', 'extra'])
            ->map(fn (CardItem $it) => ['no' => $it->no, 'chapterNo' => $it->chapter_no, 'chapter' => $it->chapter, 'section' => $it->section, 'label' => $it->extra['label'] ?? null])
            ->all();
        $rec = StudyRecordMarks::forItems($userId, array_filter([$deck->resource_book_title, $deck->name]), [], $items);

        return response()->json(['data' => [
            'marks' => (object) StudyRecordMarks::merge($marks, $rec['marks']),
            'chapterMarks' => (object) $rec['chapterMarks'],
            'recordBook' => $rec['book'],
        ]]);
    }

    /**
     * カードごとの回答状況。
     * @return array<int, array>
     */
    private function stats(int $userId, array $itemIds): array
    {
        if (! $itemIds) {
            return [];
        }
        $rows = CardAttempt::query()
            ->where('user_id', $userId)
            ->whereIn('card_item_id', $itemIds)
            ->selectRaw('card_item_id AS iid, SUM(is_correct) AS c, COUNT(*) AS n, MAX(id) AS last_id')
            ->groupBy('card_item_id')
            ->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $last = CardAttempt::query()->whereIn('id', $rows->pluck('last_id'))->get()->keyBy('card_item_id');
        $reviews = $this->review->payloads($userId, ReviewState::KIND_CARD, $rows->pluck('iid')->map(fn ($v) => (int) $v)->all());

        $out = [];
        foreach ($rows as $r) {
            $l = $last[$r->iid] ?? null;
            $out[(int) $r->iid] = [
                'correct' => (int) $r->c,
                'incorrect' => (int) $r->n - (int) $r->c,
                'last' => $l ? (bool) $l->is_correct : null,
                'lastUnsure' => $l ? (bool) $l->is_unsure : false,
                'lastAt' => $l?->answered_at?->toDateTimeString(),
                'lastMode' => $l?->mode,
                'review' => $reviews[(int) $r->iid] ?? null,
            ];
        }

        return $out;
    }

    /** @param  \Illuminate\Support\Collection<int, CardItemImage>|null  $custom  生徒が差し替えた画像（kind ごと） */
    private function format(CardItem $i, ?array $stat, ?int $noteId = null, $custom = null): array
    {
        $cp = $custom?->firstWhere('kind', 'problem');
        $ca = $custom?->firstWhere('kind', 'answer');
        $ver = fn (?CardItemImage $c, ?string $orig) => $c ? $c->path.'@'.$c->updated_at?->timestamp : ($orig ?? '');

        return [
            'id' => $i->id,
            'noteId' => $noteId, // このカードから作った間違いノートのページ（無ければ null）
            'deckId' => $i->card_deck_id,
            'no' => $i->no,
            'chapterNo' => $i->chapter_no,
            'chapter' => $i->chapter,
            'section' => $i->section,
            'kind' => $i->kind,
            'front' => $i->front,
            'back' => $i->back,
            'extra' => $i->extra ?: null,
            'page' => $i->page,
            'bookPage' => $i->book_page,
            'hasProblemImage' => $cp !== null || $i->problem_image !== null,
            'hasAnswerImage' => $ca !== null || $i->answer_image !== null,
            'iv' => substr(md5($ver($cp, $i->problem_image).'|'.$ver($ca, $i->answer_image)), 0, 8),
            // 生徒が差し替えた画像の種類（problem / answer）。「元に戻す」の表示用
            'customImages' => array_keys(array_filter(['problem' => $cp !== null, 'answer' => $ca !== null])),
            'stat' => $stat,
        ];
    }
}
