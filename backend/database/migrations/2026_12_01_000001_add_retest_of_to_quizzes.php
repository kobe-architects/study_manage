<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 小テストの再テスト。
 * quizzes.retest_of_id = 元になった（採点・添削済みの）小テスト。同じ出題内容で新しい小テストを作り、回答・添削は引き継がない。
 * 一覧には「再テスト」のバッジと前回の得点を出す。元の小テストを削除しても再テストは残す（null にする）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->foreignId('retest_of_id')->nullable()->after('group_key')->constrained('quizzes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retest_of_id');
        });
    }
};
