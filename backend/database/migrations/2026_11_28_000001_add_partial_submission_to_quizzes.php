<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 小テストの分割提出。
 * - quizzes.status に partial（分割提出中: 一部のページだけ提出済み。全ページ提出で submitted になる）を追加（列は既存の string(12)）。
 * - quiz_pages.submitted_at: そのページが講師へ提出された日時（撮影・アップロードだけで未提出のページは null）。
 *   既存データは、提出済み・採点済みの小テストの回答ありページを小テストの提出日時で埋める。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quiz_pages', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable()->after('answer_uploaded_at');
        });

        // 相関サブクエリで書く（join 付きの update は sqlite（テスト）で動かない）
        DB::table('quiz_pages')
            ->whereNotNull('answer_path')
            ->whereIn('quiz_id', DB::table('quizzes')->whereIn('status', ['submitted', 'graded'])->select('id'))
            ->update(['submitted_at' => DB::raw('(SELECT COALESCE(quizzes.submitted_at, quiz_pages.answer_uploaded_at, quizzes.updated_at) FROM quizzes WHERE quizzes.id = quiz_pages.quiz_id)')]);
    }

    public function down(): void
    {
        DB::table('quizzes')->where('status', 'partial')->update(['status' => 'assigned']);
        Schema::table('quiz_pages', function (Blueprint $table) {
            $table->dropColumn('submitted_at');
        });
    }
};
