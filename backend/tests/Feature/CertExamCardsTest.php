<?php

namespace Tests\Feature;

use App\Models\CardDeck;
use App\Models\CardItem;
use App\Models\MidCategory;
use App\Models\MistakeNote;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** 資格学習（学習カード subject=cert・kind=exam の過去問） */
class CertExamCardsTest extends TestCase
{
    use RefreshDatabase;

    private string $pngRel = 'test_cert_exam/q01_z.png';

    protected function tearDown(): void
    {
        @unlink(storage_path('app/private/cards/'.$this->pngRel));
        @rmdir(storage_path('app/private/cards/test_cert_exam'));
        parent::tearDown();
    }

    private function owner(): User
    {
        $u = User::factory()->create(['role' => 'owner']);
        Sanctum::actingAs($u);

        return $u;
    }

    private function examItem(): CardItem
    {
        $deck = CardDeck::create(['key' => 'ap_am_test', 'subject' => 'cert', 'name' => 'AP試験(過去問) 午前', 'short_name' => 'AP試験 午前', 'sort_order' => 1]);
        CardDeck::create(['key' => 'math_test', 'subject' => 'math', 'name' => '数学', 'short_name' => '数学', 'sort_order' => 1]);

        return CardItem::create([
            'card_deck_id' => $deck->id, 'no' => 1, 'chapter_no' => 1, 'chapter' => '令和7年度秋期', 'section' => 'セキュリティ', 'kind' => 'exam',
            'front' => 'レインボーテーブル攻撃に該当するものはどれか。', 'back' => '平文とハッシュ値のテーブルを使う',
            'extra' => ['label' => '問1', 'q' => 1, 'field' => 'T', 'choices' => ['a', 'b', '平文とハッシュ値のテーブルを使う', 'd'], 'answer' => 'ウ', 'point' => '要点', 'explain' => '解説'],
            'answer_image' => $this->pngRel,
        ]);
    }

    public function test_cert_decks_are_listed_by_subject_and_items_carry_exam_extra(): void
    {
        $this->owner();
        $item = $this->examItem();
        $decks = $this->getJson('/api/cards/decks?subject=cert')->assertOk()->json('data');
        $this->assertCount(1, $decks);
        $this->assertSame('cert', $decks[0]['subject']);
        $items = $this->getJson("/api/cards/decks/{$item->card_deck_id}/items")->assertOk()->json('data');
        $this->assertSame('exam', $items[0]['kind']);
        $this->assertSame('ウ', $items[0]['extra']['answer']);
        $this->assertTrue($items[0]['hasAnswerImage']);

        $r = $this->postJson("/api/cards/items/{$item->id}/attempt", ['mode' => 'exam', 'isCorrect' => false, 'answer' => 'ア', 'elapsedMs' => 5000])->assertOk()->json('data');
        $this->assertFalse($r['stat']['last']);
    }

    public function test_png_diagram_is_served_as_png(): void
    {
        $this->owner();
        $item = $this->examItem();
        $path = storage_path('app/private/cards/'.$this->pngRel);
        @mkdir(dirname($path), 0777, true);
        $im = imagecreatetruecolor(4, 4);
        imagepng($im, $path);

        $this->get("/api/cards/items/{$item->id}/image/answer")->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_excel_export_includes_exam_choices(): void
    {
        $this->owner();
        $item = $this->examItem();
        $res = $this->get("/api/cards/decks/{$item->card_deck_id}/export")->assertOk();
        $this->assertNotEmpty($res->streamedContent());
    }

    public function test_mistake_note_from_exam_card_goes_to_info_subject_by_category(): void
    {
        $u = $this->owner();
        $item = $this->examItem();
        Storage::fake('local');
        $subject = Subject::create(['user_id' => $u->id, 'code' => 'info', 'name' => '情報', 'group_name' => '情報', 'sort_order' => 1]);
        $img = function () {
            $im = imagecreatetruecolor(40, 30);
            ob_start();
            imagejpeg($im);

            return UploadedFile::fake()->createWithContent('p.jpg', (string) ob_get_clean());
        };

        $this->post("/api/mistake-notes/from-card/{$item->id}", ['problem' => $img(), 'answer' => $img()])->assertCreated();
        $note = MistakeNote::where('card_item_id', $item->id)->firstOrFail();
        $this->assertSame($subject->id, $note->subject_id);
        $this->assertSame('セキュリティ', MidCategory::findOrFail($note->mid_category_id)->name);
        $this->assertStringContainsString('令和7年度秋期 問1', $note->title);
    }
}
