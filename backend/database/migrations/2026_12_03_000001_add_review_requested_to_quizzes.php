<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 自己採点つきで提出するときの「先生に添削をお願いする」。
 * quizzes.review_requested = true の小テストは自己採点で graded になっていても講師側では「添削依頼」として添削対象に表示する。
 * 講師が採点・添削を完了すると false に戻る（self_graded も false）。再提出のたびに生徒の指定で上書きする。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->boolean('review_requested')->default(false)->after('self_graded');
        });
    }

    public function down(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropColumn('review_requested');
        });
    }
};
