<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 学習カードの画像の差し替え（生徒ごと）。
 * カード（card_items）は全ユーザー共通で cards:import が上書きするため、生徒が「詳細解説の画像を編集」した結果は
 * 別テーブルに生徒ごとに持ち、表示・間違いノート作成ではこちらを優先する。
 * kind = problem / answer、path は storage/app/private/cards/ 以下の相対パス（cards/custom/{user}/...）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_item_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('card_item_id')->constrained('card_items')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('path', 255);
            $table->timestamps();
            $table->unique(['user_id', 'card_item_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_item_images');
    }
};
