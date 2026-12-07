<?php

namespace Tests\Feature;

use App\Models\StudyResource;
use App\Models\User;
use App\Models\Vocabulary;
use App\Models\VocabularyLearningStat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** 英単語クイズの出題順「少ない順」（回答数の少ない単語から。同数はランダム） */
class VocabLeastAnsweredQuizTest extends TestCase
{
    use RefreshDatabase;

    public function test_least_answered_words_come_first(): void
    {
        $user = User::factory()->create(['role' => 'owner']);
        $other = User::factory()->create(['role' => 'owner']);
        $res = StudyResource::create(['user_id' => $user->id, 'name' => '単語帳']);
        $sec = $res->sections()->create(['name' => 'S1', 'sort_order' => 1]);
        // 回答数: w0=0, w1=1, w2=2, ... w5=5（w0 は記録なし）。他の人の記録は数えない
        $words = [];
        for ($i = 0; $i < 6; $i++) {
            $w = Vocabulary::create(['study_resource_section_id' => $sec->id, 'word' => "w{$i}", 'meaning' => "m{$i}", 'importance' => 1, 'sort_order' => $i]);
            $words[] = $w;
            if ($i > 0) {
                VocabularyLearningStat::create(['vocabulary_id' => $w->id, 'user_id' => $user->id, 'correct_count' => intdiv($i, 2), 'incorrect_count' => $i - intdiv($i, 2)]);
            }
        }
        VocabularyLearningStat::create(['vocabulary_id' => $words[0]->id, 'user_id' => $other->id, 'correct_count' => 50, 'incorrect_count' => 0]);

        Sanctum::actingAs($user);
        $got = collect($this->getJson("/api/study-resources/{$res->id}/quiz?count=3&quizType=input&least=1")->assertOk()->json('data'))
            ->pluck('vocabulary.word')->all();
        $this->assertSame(['w0', 'w1', 'w2'], $got);

        // すべて（count=0）でも少ない順
        $all = collect($this->getJson("/api/study-resources/{$res->id}/quiz?count=0&quizType=input&least=1")->assertOk()->json('data'))
            ->pluck('vocabulary.word')->all();
        $this->assertSame(['w0', 'w1', 'w2', 'w3', 'w4', 'w5'], $all);
    }
}
