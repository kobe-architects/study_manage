<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * 小テスト。user_id は生徒、created_by は出題した講師。
 * status: assigned(出題中) → partial(分割提出中: 一部のページだけ提出済み) → submitted(全ページ提出済み) → graded(添削・採点済み)
 *   分割提出中は提出済みのページ（quiz_pages.submitted_at）だけ講師が採点・添削できる。全ページが提出されるまで submitted にはならない。
 * self_graded: 生徒が提出時に自己採点（得点・満点を入力）して graded になったもの。講師が採点・添削を完了すると false に戻る。
 * review_requested: 自己採点つきの提出で「先生に添削をお願いする」を付けたもの（自己採点できない記述問題などが混在するとき）。
 *   graded のままだが講師側では「添削依頼」として添削対象に表示し、講師が採点・添削を完了すると false に戻る。
 * submit_note: 提出時の生徒からの一言（任意。講師への LINE 通知に含める）
 * retest_of_id: 再テストの元になった小テスト（同じ出題内容で作り直したもの。回答・添削は引き継がない）
 */
class Quiz extends Model
{
    public const STATUS_ASSIGNED = 'assigned';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_GRADED = 'graded';

    protected $fillable = [
        'user_id', 'created_by', 'group_key', 'retest_of_id', 'resource_book_id', 'title', 'note', 'due_on',
        'max_score_per_page', 'score', 'max_score', 'self_graded', 'review_requested', 'submit_note', 'file_path', 'status', 'submitted_at', 'graded_at',
    ];

    protected $casts = [
        'due_on' => 'date',
        'submitted_at' => 'datetime',
        'graded_at' => 'datetime',
        'max_score_per_page' => 'integer',
        'score' => 'integer',
        'max_score' => 'integer',
        'self_graded' => 'boolean',
        'review_requested' => 'boolean',
    ];

    protected static function booted(): void
    {
        // 小テスト削除時に出題 PDF・回答写真・添削画像をまとめて削除
        static::deleting(function (Quiz $quiz) {
            Storage::disk('local')->deleteDirectory('quizzes/'.$quiz->id);
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(ResourceBook::class, 'resource_book_id');
    }

    public function pages(): HasMany
    {
        return $this->hasMany(QuizPage::class)->orderBy('page_no');
    }

    /** 再テストの元になった小テスト */
    public function retestOf(): BelongsTo
    {
        return $this->belongsTo(Quiz::class, 'retest_of_id');
    }

    /** この小テストから作った再テスト */
    public function retests(): HasMany
    {
        return $this->hasMany(Quiz::class, 'retest_of_id');
    }

    /** 小テスト用ディレクトリ（local ディスク相対） */
    public function dir(): string
    {
        return 'quizzes/'.$this->id;
    }
}
