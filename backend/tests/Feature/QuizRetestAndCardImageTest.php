<?php

namespace Tests\Feature;

use App\Models\CardDeck;
use App\Models\CardItem;
use App\Models\CardItemImage;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** 小テストの再テスト（同じ出題内容で新しい小テスト）と学習カードの画像の差し替え（生徒ごと） */
class QuizRetestAndCardImageTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $u = User::factory()->create(['role' => 'owner']);
        Sanctum::actingAs($u);

        return $u;
    }

    private function jpeg(int $w = 40, int $h = 30): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        ob_start();
        imagejpeg($im, null, 80);

        return (string) ob_get_clean();
    }

    /** 採点済みの自己出題（英単語テスト 1 ページ）を作る */
    private function gradedVocabQuiz(User $u): Quiz
    {
        $quiz = Quiz::create([
            'user_id' => $u->id, 'created_by' => $u->id, 'title' => '英単語 100-120', 'max_score_per_page' => 10,
            'status' => Quiz::STATUS_GRADED, 'score' => 7, 'max_score' => 20, 'submitted_at' => now(), 'graded_at' => now(), 'self_graded' => true,
        ]);
        Storage::disk('local')->put($quiz->dir().'/vocab/p1.jpg', $this->jpeg());
        Storage::disk('local')->put($quiz->dir().'/vocab/p1-answer.jpg', $this->jpeg());
        Storage::disk('local')->put($quiz->dir().'/stamps/5.png', 'png');
        Storage::disk('local')->put($quiz->dir().'/cover.jpg', $this->jpeg());
        $quiz->pages()->create([
            'page_no' => 1, 'kind' => 'vocab', 'label' => '英単語テスト（LEAP・20問）',
            'vocab_spec' => ['resourceId' => 1, 'resourceName' => 'LEAP', 'sectionNames' => [], 'testType' => 'meaning', 'testFormat' => 'choice', 'count' => 20],
            'vocab_words' => [['id' => 1, 'question' => 'apple', 'answer' => 'りんご']],
            'max_score' => 20, 'guide_minutes' => 5,
            'render_path' => $quiz->dir().'/vocab/p1.jpg', 'answer_render_path' => $quiz->dir().'/vocab/p1-answer.jpg',
            'answer_path' => 'x.jpg', 'submitted_at' => now(), 'comment' => 'よくできました', 'score' => 7,
        ]);

        return $quiz;
    }

    public function test_retest_copies_pages_without_answers(): void
    {
        Storage::fake('local');
        $u = $this->owner();
        $quiz = $this->gradedVocabQuiz($u);

        $r = $this->post("/api/quizzes/{$quiz->id}/retest", ['payload' => json_encode(['dueOn' => '2026-12-10', 'note' => '前回間違えた所を中心に'])])
            ->assertCreated()->json('data');
        $new = Quiz::findOrFail($r['id']);
        $this->assertSame('英単語 100-120（再テスト）', $new->title);
        $this->assertSame(Quiz::STATUS_ASSIGNED, $new->status);
        $this->assertSame($quiz->id, $new->retest_of_id);
        $this->assertSame('2026-12-10', $new->due_on->toDateString());
        $this->assertNull($new->score);
        $this->assertFalse((bool) $new->self_graded);
        $page = $new->pages()->firstOrFail();
        $this->assertSame('vocab', $page->kind);
        $this->assertSame(20, $page->max_score);
        $this->assertSame([['id' => 1, 'question' => 'apple', 'answer' => 'りんご']], $page->vocab_words);
        $this->assertNull($page->answer_path);
        $this->assertNull($page->submitted_at);
        $this->assertNull($page->comment);
        $this->assertSame($new->dir().'/vocab/p1.jpg', $page->render_path);
        Storage::disk('local')->assertExists($new->dir().'/vocab/p1.jpg');
        Storage::disk('local')->assertExists($new->dir().'/stamps/5.png');
        Storage::disk('local')->assertExists($new->dir().'/cover.jpg');
        Storage::disk('local')->assertExists($new->dir().'/quiz.pdf');

        // 一覧: 再テストに前回の得点、元の小テストに再テストの数
        $list = collect($this->getJson('/api/quizzes')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['score' => 7, 'maxScore' => 20, 'rate' => 35], $list[$new->id]['retestPrev']);
        $this->assertSame($quiz->id, $list[$new->id]['retestOfId']);
        $this->assertSame(1, $list[$quiz->id]['retestCount']);

        // 再テストの再テストは番号が付く
        $new->update(['status' => Quiz::STATUS_GRADED, 'score' => 15, 'max_score' => 20]);
        $r2 = $this->post("/api/quizzes/{$new->id}/retest", ['payload' => json_encode([])])->assertCreated()->json('data');
        $this->assertSame('英単語 100-120（再テスト2）', Quiz::findOrFail($r2['id'])->title);
    }

    public function test_retest_requires_graded_quiz(): void
    {
        Storage::fake('local');
        $u = $this->owner();
        $quiz = $this->gradedVocabQuiz($u);
        $quiz->update(['status' => Quiz::STATUS_SUBMITTED]);
        $this->post("/api/quizzes/{$quiz->id}/retest", ['payload' => '{}'])->assertStatus(422);
    }

    public function test_card_image_override_per_student(): void
    {
        Storage::fake('local');
        $u = $this->owner();
        $deck = CardDeck::create(['key' => 'test_deck', 'subject' => 'math', 'name' => 'テスト']);
        $item = CardItem::create([
            'card_deck_id' => $deck->id, 'no' => 1, 'chapter_no' => 1, 'chapter' => '1章', 'kind' => 'problem', 'front' => '例題 1',
            'extra' => ['subs' => [['label' => null, 'answer' => '5通り', 'options' => ['3通り', '4通り', '6通り']]]],
        ]);
        $items = $this->getJson("/api/cards/decks/{$deck->id}/items")->assertOk()->json('data');
        $this->assertFalse($items[0]['hasAnswerImage']);
        $this->assertSame([], $items[0]['customImages']);
        $this->getJson("/api/cards/items/{$item->id}/image/answer")->assertNotFound();

        $r = $this->post("/api/cards/items/{$item->id}/image/answer", ['image' => UploadedFile::fake()->createWithContent('a.jpg', $this->jpeg(80, 60))])
            ->assertOk()->json('data');
        $this->assertTrue($r['hasAnswerImage']);
        $this->assertSame(['answer'], $r['customImages']);
        $this->assertSame(1, CardItemImage::count());
        Storage::disk('local')->assertExists("cards/custom/{$u->id}/{$item->id}_answer.jpg");
        $this->get("/api/cards/items/{$item->id}/image/answer")->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // 別の生徒には見えない
        $other = User::factory()->create(['role' => 'owner']);
        Sanctum::actingAs($other);
        $this->getJson("/api/cards/items/{$item->id}/image/answer")->assertNotFound();

        // 元に戻す
        Sanctum::actingAs($u);
        $r = $this->deleteJson("/api/cards/items/{$item->id}/image/answer")->assertOk()->json('data');
        $this->assertFalse($r['hasAnswerImage']);
        $this->assertSame(0, CardItemImage::count());
        Storage::disk('local')->assertMissing("cards/custom/{$u->id}/{$item->id}_answer.jpg");
    }
}
