<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ConfiguredTrueFalseLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedEts(): array
    {
        $student = User::factory()->create(['role' => 'student', 'class_name' => 'TRM', 'nrp' => '2026000001']);
        $course = Course::create(['name' => 'K3L', 'slug' => 'k3l', 'is_active' => true]);
        $exam = Exam::create([
            'course_id' => $course->id, 'class_name' => 'TRM', 'title' => 'ETS K3L',
            'duration_minutes' => 75, 'is_active' => true,
            'opens_at' => '2026-10-16 08:00:00', 'closes_at' => '2026-10-16 09:30:00',
        ]);
        foreach (['multiple_choice' => 60, 'true_false' => 15, 'hots' => 4] as $type => $count) {
            foreach (range(1, $count) as $number) {
                $exam->questions()->create([
                    'class_name' => 'TRM', 'week' => (($number - 1) % 6) + 1,
                    'question_type' => $type, 'question_text' => $type.' '.$number,
                    'option_a' => 'A', 'option_b' => 'B', 'option_c' => 'C', 'option_d' => 'D',
                    'correct_option' => 'a',
                    'correct_options' => $type === 'true_false' ? ['a' => true, 'b' => false, 'c' => true, 'd' => false] : null,
                ]);
            }
        }
        ExamPackage::ensureDefaultPackagesForExam($exam);
        return [$student, $exam];
    }

    public function test_configured_session_delivers_all_79_questions_and_75_minutes(): void
    {
        Carbon::setTestNow('2026-10-16 08:00:00');
        [$student, $exam] = $this->seedEts();
        config(['exam_access.true_false_attempt_limits_by_exam_id' => [$exam->id => 15]]);
        $attemptId = $this->actingAs($student)->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())
            ->assertCreated()->assertJsonPath('attempt.total_questions', 79)->json('attempt.id');
        $attempt = Attempt::findOrFail($attemptId);
        $this->assertSame('2026-10-16 09:15:00', $attempt->ends_at->format('Y-m-d H:i:s'));
        $counts = $attempt->answers()->with('question')->get()->countBy(fn ($a) => $a->question->question_type)->all();
        $this->assertEquals(['multiple_choice' => 60, 'true_false' => 15, 'hots' => 4], $counts);
        $first = $this->getJson('/api/attempts/'.$attemptId)->assertOk()->json('attempt.answers');
        $second = $this->getJson('/api/attempts/'.$attemptId)->assertOk()->json('attempt.answers');
        $this->assertCount(79, $first);
        $this->assertSame(array_column($first, 'question_id'), array_column($second, 'question_id'));
        $this->assertSame(79, $attempt->answers()->count());
    }

    public function test_other_exams_keep_the_existing_ten_tf_limit(): void
    {
        Carbon::setTestNow('2026-10-16 08:00:00');
        [$student, $exam] = $this->seedEts();
        config(['exam_access.true_false_attempt_limits_by_exam_id' => [999999 => 15]]);
        $attemptId = $this->actingAs($student)->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())
            ->assertCreated()->assertJsonPath('attempt.total_questions', 74)->json('attempt.id');
        $attempt = Attempt::findOrFail($attemptId);
        $this->assertSame(10, $attempt->answers()->whereHas('question', fn ($q) => $q->where('question_type', 'true_false'))->count());
    }

    public function test_schedule_and_trm_class_access_are_enforced(): void
    {
        Carbon::setTestNow('2026-10-16 07:59:59');
        [$student, $exam] = $this->seedEts();
        config(['exam_access.true_false_attempt_limits_by_exam_id' => [$exam->id => 15]]);
        $this->actingAs($student)->getJson('/api/exams/active?exam_id='.$exam->id)
            ->assertOk()->assertJsonPath('exam.id', $exam->id)->assertJsonPath('exam.question_count', 79);
        $this->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())
            ->assertUnprocessable()->assertJsonPath('message', 'Masa ujian belum dibuka.');
        Carbon::setTestNow('2026-10-16 08:00:00');
        $other = User::factory()->create(['role' => 'student', 'class_name' => '3 MMB A', 'nrp' => '2026000002']);
        $this->actingAs($other)->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())->assertForbidden();
        Carbon::setTestNow('2026-10-16 09:30:01');
        $this->actingAs($student)->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())
            ->assertUnprocessable()->assertJsonPath('message', 'Masa ujian sudah berakhir.');
        $this->assertSame(0, Attempt::count());
    }

    public function test_missing_tf_answers_are_restored_to_the_configured_limit(): void
    {
        Carbon::setTestNow('2026-10-16 08:00:00');
        [$student, $exam] = $this->seedEts();
        config(['exam_access.true_false_attempt_limits_by_exam_id' => [$exam->id => 15]]);
        $attempt = Attempt::create([
            'exam_id' => $exam->id, 'user_id' => $student->id,
            'started_at' => now(), 'ends_at' => now()->addMinutes(75),
            'status' => 'in_progress', 'score' => 0, 'total_questions' => 74,
            'shuffle_pattern' => 1, 'tf_options_shuffled' => true,
        ]);
        $ids = $exam->questions()->where('question_type', '!=', 'true_false')->pluck('id')
            ->concat($exam->questions()->where('question_type', 'true_false')->limit(10)->pluck('id'));
        foreach ($ids->values() as $i => $id) {
            AttemptAnswer::create(['attempt_id' => $attempt->id, 'question_id' => $id, 'display_order' => $i + 1]);
        }
        $this->actingAs($student)->getJson('/api/attempts/'.$attempt->id)->assertOk()->assertJsonPath('attempt.total_questions', 79);
        $this->assertSame(15, $attempt->answers()->whereHas('question', fn ($q) => $q->where('question_type', 'true_false'))->count());
        $this->getJson('/api/attempts/'.$attempt->id)->assertOk()->assertJsonPath('attempt.total_questions', 79);
        $this->assertSame(79, $attempt->answers()->count());
    }
}
