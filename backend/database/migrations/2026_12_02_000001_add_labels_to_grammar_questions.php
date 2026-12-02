<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * スクランブルの問題データ作り直し（2026-12-02）で増えた表示用の列。
 * - no_label: 教材上の番号の表記（発音・アクセントの「発音-1」「アクセント-1」。no は通し番号）
 * - theme_label: Theme 名（発音の「Point 1」・アクセントの「Rule 1」・特別編の「特別編1 基本5文型」。theme は並び順の番号）
 * - completed: 完成文（教材の解答どおりの文。発音・アクセントは発音記号つきの語）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grammar_questions', function (Blueprint $table) {
            $table->string('no_label', 20)->nullable()->after('no');
            $table->string('theme_label', 60)->nullable()->after('theme');
            $table->text('completed')->nullable()->after('answer_text');
        });
    }

    public function down(): void
    {
        Schema::table('grammar_questions', function (Blueprint $table) {
            $table->dropColumn(['no_label', 'theme_label', 'completed']);
        });
    }
};
