<?php

namespace Tests\Feature;

use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** 小テストの自己採点つき提出での「先生に添削をお願いする」（添削依頼） */
class QuizReviewRequestTest extends TestCase
{
    use RefreshDatabase;

    /** 講師が出題し、生徒が 1 ページ撮影済み（未提出）の小テスト */
    private function assignedQuiz(User $student, User $tutor): Quiz
    {
        $quiz = Quiz::create([
            'user_id' => $student->id, 'created_by' => $tutor->id, 'title' => '記述まじり', 'max_score_per_page' => 10,
            'status' => Quiz::STATUS_ASSIGNED,
        ]);
        $quiz->pages()->create([
            'page_no' => 1, 'kind' => 'vocab', 'label' => '英単語テスト（20問）',
            'vocab_spec' => ['resourceId' => 1, 'resourceName' => 'LEAP', 'sectionNames' => [], 'testType' => 'meaning', 'testFormat' => 'choice', 'count' => 20],
            'vocab_words' => [['id' => 1, 'question' => 'apple', 'answer' => 'りんご']],
            'max_score' => 20, 'answer_path' => $quiz->dir().'/answers/p1.jpg',
        ]);

        return $quiz;
    }

    public function test_self_graded_submit_with_review_request_is_shown_to_tutor_until_finished(): void
    {
        Storage::fake('local');
        $student = User::factory()->create(['role' => 'owner']);
        $tutor = User::factory()->create(['role' => 'tutor', 'student_id' => $student->id]);
        $quiz = $this->assignedQuiz($student, $tutor);

        // 生徒: 自己採点 + 添削依頼つきで提出 → graded のまま review_requested が立つ
        Sanctum::actingAs($student);
        $r = $this->postJson("/api/quizzes/{$quiz->id}/submit", ['selfGraded' => true, 'reviewRequested' => true, 'score' => 12, 'maxScore' => 20])
            ->assertOk()->json('data');
        $this->assertSame(Quiz::STATUS_GRADED, $r['status']);
        $this->assertTrue($r['selfGraded']);
        $this->assertTrue($r['reviewRequested']);
        $list = collect($this->getJson('/api/quizzes')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($list[$quiz->id]['reviewRequested']);
        $this->assertSame(12, $list[$quiz->id]['score']);

        // 講師: 一覧・分析に添削依頼として出る
        Sanctum::actingAs($tutor);
        $tl = collect($this->getJson('/api/tutor/quizzes')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($tl[$quiz->id]['reviewRequested']);
        $this->assertSame(1, $this->getJson('/api/tutor/quizzes/stats')->assertOk()->json('data.summary.reviewCount'));

        // 講師が採点・添削を完了すると依頼は外れ、自己採点でなくなる
        $this->putJson("/api/tutor/quizzes/{$quiz->id}/score", ['score' => 15, 'maxScore' => 20])->assertOk();
        $this->postJson("/api/tutor/quizzes/{$quiz->id}/finish")->assertOk();
        $quiz->refresh();
        $this->assertSame(Quiz::STATUS_GRADED, $quiz->status);
        $this->assertFalse((bool) $quiz->review_requested);
        $this->assertFalse((bool) $quiz->self_graded);
        $this->assertSame(15, $quiz->score);
        $this->assertSame(0, $this->getJson('/api/tutor/quizzes/stats')->assertOk()->json('data.summary.reviewCount'));

        // 講師が完了したものは生徒は再提出できない
        Sanctum::actingAs($student);
        $this->postJson("/api/quizzes/{$quiz->id}/submit", ['selfGraded' => false])->assertStatus(422);
    }

    public function test_review_request_is_cleared_on_resubmit_without_it(): void
    {
        Storage::fake('local');
        $student = User::factory()->create(['role' => 'owner']);
        $tutor = User::factory()->create(['role' => 'tutor', 'student_id' => $student->id]);
        $quiz = $this->assignedQuiz($student, $tutor);
        Sanctum::actingAs($student);

        $this->postJson("/api/quizzes/{$quiz->id}/submit", ['selfGraded' => true, 'reviewRequested' => true, 'score' => 12, 'maxScore' => 20])->assertOk();
        $this->assertTrue((bool) $quiz->refresh()->review_requested);

        // 自己採点のみで再提出 → 依頼は外れる
        $this->postJson("/api/quizzes/{$quiz->id}/submit", ['selfGraded' => true, 'reviewRequested' => false, 'score' => 13, 'maxScore' => 20])->assertOk();
        $this->assertFalse((bool) $quiz->refresh()->review_requested);
        $this->assertSame(13, $quiz->score);

        // 添削依頼は自己採点つきのときだけ。自己採点なしの提出では無視され、通常の採点待ちになる
        $this->postJson("/api/quizzes/{$quiz->id}/submit", ['selfGraded' => false, 'reviewRequested' => true])->assertOk();
        $quiz->refresh();
        $this->assertSame(Quiz::STATUS_SUBMITTED, $quiz->status);
        $this->assertFalse((bool) $quiz->review_requested);
        $this->assertFalse((bool) $quiz->self_graded);
    }
}
