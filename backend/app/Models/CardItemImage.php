<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * 学習カードの画像の差し替え（生徒ごと）。kind = problem / answer。
 * path は local ディスク（storage/app/private）相対のパス。カードの元の画像（card_items.answer_image など）より優先して表示する。
 */
class CardItemImage extends Model
{
    public const KINDS = ['problem', 'answer'];

    protected $fillable = ['user_id', 'card_item_id', 'kind', 'path'];

    protected static function booted(): void
    {
        static::deleting(function (CardItemImage $img) {
            Storage::disk('local')->delete($img->path);
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CardItem::class, 'card_item_id');
    }
}
