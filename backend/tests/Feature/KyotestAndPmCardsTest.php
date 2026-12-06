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

/** 共テ対策の模試（subject=kyotest・kind=exam の ①〜）と資格学習の AP 午後（kind=exam_pm） */
class KyotestAndPmCardsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir = 'test_kt_pm';

    protected function tearDown(): void
    {
        foreach (glob(storage_path('app/private/cards/'.$this->dir.'/*')) ?: [] as $f) {
            @unlink($f);
        }
        @rmdir(storage_path('app/private/cards/'.$this->dir));
        parent::tearDown();
    }

    private function owner(): User
    {
        $u = User::factory()->create(['role' => 'owner']);
        Sanctum::actingAs($u);

        return $u;
    }

    private function png(string $name): void
    {
        $path = storage_path('app/private/cards/'.$this->dir.'/'.$name);
        @mkdir(dirname($path), 0777, true);
        $im = imagecreatetruecolor(4, 4);
        imagepng($im, $path);
    }

    private function mockItem(): CardItem
    {
        $deck = CardDeck::create(['key' => 'kt_pol_test', 'subject' => 'kyotest', 'name' => '公共、政治・経済 模試', 'short_name' => '公共、政治・経済', 'sort_order' => 1]);

        return CardItem::create([
            'card_deck_id' => $deck->id, 'no' => 1, 'chapter_no' => 1, 'chapter' => '模試 第1回', 'section' => '第2問', 'kind' => 'exam',
            'front' => '問1 次の記述のうち正しいものを選べ。', 'back' => 'B―ア　C―ウ',
            'extra' => ['label' => '問1', 'q' => 1, 'big' => 2, 'points' => 3, 'kindLabel' => '模試', 'marks' => ['①', '②', '③', '④'], 'choices' => ['B―ア　C―イ', 'B―ア　C―ウ', 'B―イ　C―ア', 'B―イ　C―ウ'], 'answer' => '②', 'explain' => '解説', 'lead' => 'リード文', 'leadImage' => $this->dir.'/lead.png', 'explainImage' => true],
            'problem_image' => $this->dir.'/q.png',
            'answer_image' => $this->dir.'/e.png',
        ]);
    }

    private function pmItem(): CardItem
    {
        $deck = CardDeck::create(['key' => 'ap_pm_test', 'subject' => 'cert', 'name' => 'AP試験(過去問) 午後', 'short_name' => 'AP試験 午後', 'sort_order' => 2]);

        return CardItem::create([
            'card_deck_id' => $deck->id, 'no' => 1, 'chapter_no' => 1, 'chapter' => '令和7年度秋期', 'section' => 'プログラミング', 'kind' => 'exam_pm',
            'front' => '最長共通部分列', 'back' => null,
            'extra' => [
                'label' => '問3', 'q' => 3, 'field' => 'T', 'paras' => ['問3 次の記述を読んで，設問に答えよ。', '［図1 例］'."\n".'a｜b'."\n".'1｜［ア］'],
                'qs' => [
                    ['id' => '設問1 a', 'q' => '［a］に入れる字句を答えよ。', 'choices' => [['ア', '機能'], ['イ', '権限']], 'answer' => 'イ（権限）', 'auto' => ['イ'], 'explain' => '解説a'],
                    ['id' => '設問2', 'q' => '35字以内で述べよ。', 'answer' => '許可されていない媒体の接続を拒否する。', 'explain' => '解説2', 'review' => '講評'],
                ],
                'figs' => [$this->dir.'/f1.png', $this->dir.'/f2.png'],
            ],
        ]);
    }

    public function test_kyotest_decks_are_separate_and_lead_image_is_served(): void
    {
        $this->owner();
        $item = $this->mockItem();
        $this->pmItem();
        $decks = $this->getJson('/api/cards/decks?subject=kyotest')->assertOk()->json('data');
        $this->assertCount(1, $decks);
        $this->assertSame('kt_pol_test', $decks[0]['key']);
        $this->assertCount(1, $this->getJson('/api/cards/decks?subject=cert')->json('data'));

        $this->png('lead.png');
        $this->get("/api/cards/items/{$item->id}/image/lead")->assertOk()->assertHeader('Content-Type', 'image/png');
        // 図解の無いカードの fig は 404・想定外の kind はルートで弾く
        $this->get("/api/cards/items/{$item->id}/image/fig1")->assertNotFound();
        $this->get("/api/cards/items/{$item->id}/image/other")->assertNotFound();

        $r = $this->postJson("/api/cards/items/{$item->id}/attempt", ['mode' => 'exam', 'isCorrect' => true, 'answer' => '②'])->assertOk()->json('data');
        $this->assertTrue($r['stat']['last']);
    }

    public function test_pm_figures_are_served_by_index_and_attempt_is_recorded(): void
    {
        $this->owner();
        $item = $this->pmItem();
        $this->png('f2.png');
        $this->get("/api/cards/items/{$item->id}/image/fig2")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get("/api/cards/items/{$item->id}/image/fig3")->assertNotFound();
        $this->get("/api/cards/items/{$item->id}/image/lead")->assertNotFound();

        $items = $this->getJson("/api/cards/decks/{$item->card_deck_id}/items")->assertOk()->json('data');
        $this->assertSame('exam_pm', $items[0]['kind']);
        $this->assertCount(2, $items[0]['extra']['qs']);

        $r = $this->postJson("/api/cards/items/{$item->id}/attempt", ['mode' => 'exam_pm', 'isCorrect' => false, 'answer' => '1/2 設問1 a:○ 設問2:×'])->assertOk()->json('data');
        $this->assertFalse($r['stat']['last']);
        $this->assertSame('exam_pm', $r['stat']['lastMode']);
    }

    public function test_excel_export_handles_mock_and_pm(): void
    {
        $this->owner();
        $mock = $this->mockItem();
        $pm = $this->pmItem();
        $this->assertNotEmpty($this->get("/api/cards/decks/{$mock->card_deck_id}/export")->assertOk()->streamedContent());
        $this->assertNotEmpty($this->get("/api/cards/decks/{$pm->card_deck_id}/export")->assertOk()->streamedContent());
    }

    public function test_mistake_note_from_mock_goes_to_civics_subject_by_round(): void
    {
        $u = $this->owner();
        $item = $this->mockItem();
        Storage::fake('local');
        Subject::create(['user_id' => $u->id, 'code' => 'math', 'name' => '数学', 'group_name' => '数学', 'sort_order' => 1]);
        $subject = Subject::create(['user_id' => $u->id, 'code' => 'pol', 'name' => '政治・経済', 'group_name' => '社会', 'sort_order' => 2]);
        $img = function () {
            $im = imagecreatetruecolor(40, 30);
            ob_start();
            imagejpeg($im);

            return UploadedFile::fake()->createWithContent('p.jpg', (string) ob_get_clean());
        };

        $this->post("/api/mistake-notes/from-card/{$item->id}", ['problem' => $img(), 'answer' => $img()])->assertCreated();
        $note = MistakeNote::where('card_item_id', $item->id)->firstOrFail();
        $this->assertSame($subject->id, $note->subject_id);
        $this->assertSame('模試 第1回', MidCategory::findOrFail($note->mid_category_id)->name);
        $this->assertStringContainsString('模試 第1回 第2問 問1', $note->title);
    }
}
