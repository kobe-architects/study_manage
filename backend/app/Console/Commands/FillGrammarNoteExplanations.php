<?php

namespace App\Console\Commands;

use App\Models\GrammarQuestion;
use App\Models\MistakeNote;
use App\Support\ImageTools;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * スクランブル・ファーストステップの問題から作った間違いノートのうち、詳細解説の画像（説明用画像 role=extra）が
 * ページに入っていないものに、問題の詳細解説の画像を足す（ページの一番下に幅いっぱいで置く）。
 *   php artisan mistake:fill-grammar-explanations [--dry-run]
 * 作成時に解説画像が無かった問題（旧データで画像出題だった問題など）や、取得に失敗したノートの補修用。再実行しても二重には入らない。
 */
class FillGrammarNoteExplanations extends Command
{
    protected $signature = 'mistake:fill-grammar-explanations {--dry-run : 対象の件数だけ表示して変更しない}';

    protected $description = '問題から作った間違いノートに詳細解説の画像が無ければ足す';

    /** ページ座標の幅（MistakeNoteController::NOTE_W・frontend/src/lib/mistake.ts の NOTE_W と同じ） */
    private const NOTE_W = 1050;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $notes = MistakeNote::with('images')->whereNotNull('grammar_question_id')->orderBy('id')->get();
        $questions = GrammarQuestion::whereIn('id', $notes->pluck('grammar_question_id')->unique())->get()->keyBy('id');
        $done = 0;
        $skipped = 0;
        foreach ($notes as $note) {
            $q = $questions[$note->grammar_question_id] ?? null;
            if (! $q || ! $q->explanation_image) {
                $skipped++;

                continue;
            }
            $layout = $note->layout ?: ['items' => [], 'ink' => []];
            $items = $layout['items'] ?? [];
            // ページに置かれている説明用画像（role=extra）があれば入っているとみなす
            $placed = collect($items)->pluck('imageId')->filter()->all();
            $hasExtra = $note->images->contains(fn ($im) => $im->role === 'extra' && in_array($im->id, $placed, true));
            if ($hasExtra) {
                continue;
            }
            $src = storage_path('app/private/grammar/'.$q->explanation_image);
            if (! is_file($src)) {
                $this->warn("解説画像が見つかりません: note {$note->id} ({$q->book} {$q->no}) {$src}");
                $skipped++;

                continue;
            }
            $this->line(sprintf('  note %d（user %d）: %s No.%s に詳細解説の画像を追加', $note->id, $note->user_id, GrammarQuestion::BOOKS[$q->book] ?? $q->book, $q->no_label ?: $q->no));
            $done++;
            if ($dry) {
                continue;
            }

            DB::transaction(function () use ($note, $src, $items, $layout) {
                $bytes = (string) file_get_contents($src);
                $full = ImageTools::normalizeJpeg($bytes, 1800, 86);
                $thumb = ImageTools::normalizeJpeg($bytes, 480, 78);
                $size = @getimagesizefromstring($full);
                $dir = 'mistake-notes/'.$note->user_id.'/'.$note->id;
                $name = (string) Str::uuid();
                $disk = Storage::disk('local');
                $disk->put($dir.'/'.$name.'.jpg', $full);
                $disk->put($dir.'/'.$name.'_t.jpg', $thumb);
                $image = $note->images()->create([
                    'role' => 'extra',
                    'path' => $dir.'/'.$name.'.jpg',
                    'thumb_path' => $dir.'/'.$name.'_t.jpg',
                    'width' => (int) ($size[0] ?? 0),
                    'height' => (int) ($size[1] ?? 0),
                ]);
                // 今ある要素の一番下に置く
                $bottom = 0;
                foreach ($items as $it) {
                    $bottom = max($bottom, (int) round(($it['y'] ?? 0) + ($it['h'] ?? 0)));
                }
                $w = self::NOTE_W;
                $h = $image->width > 0 ? (int) round($w * $image->height / $image->width) : 400;
                $items[] = ['id' => 'i'.$image->id, 'type' => 'image', 'imageId' => $image->id, 'x' => 0, 'y' => $items ? $bottom + 24 : 0, 'w' => $w, 'h' => $h];
                $layout['items'] = $items;
                $layout['ink'] = $layout['ink'] ?? [];
                $note->update(['layout' => $layout]);
            });
        }
        $this->info(($dry ? '[dry-run] ' : '')."追加: {$done} 件 / 問題から作ったノート {$notes->count()} 件（解説画像の無い問題 {$skipped} 件）");

        return self::SUCCESS;
    }
}
