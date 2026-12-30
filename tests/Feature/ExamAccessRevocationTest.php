<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Course;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExamAccessRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exam_access.additional_exam_ids_by_nrp' => [], 'exam_access.blocked_exam_ids_by_nrp' => []]);
    }

    private function student(string $nrp = '0000000105', string $className = '2 MMB A'): User
    {
        return User::create(['nrp' => $nrp, 'name' => 'Student', 'password' => 'student-password', 'role' => 'student', 'class_name' => $className]);
    }

    private function exam(): Exam
    {
        $course = Course::firstOrCreate(['slug' => 'komunikasi-massa'], ['name' => 'Komunikasi Massa', 'is_active' => true]);
        $exam = Exam::create(['course_id' => $course->id, 'title' => 'Quiz Komunikasi Massa ETS', 'class_name' => '1 MMB B', 'duration_minutes' => 70, 'is_active' => true]);
        $exam->questions()->create(['class_name' => '1 MMB B', 'question_text' => 'Pertanyaan', 'question_type' => 'multiple_choice', 'option_a' => 'A', 'option_b' => 'B', 'option_c' => 'C', 'option_d' => 'D', 'correct_option' => 'a']);

        return $exam;
    }

    public function test_revocation_blocks_an_existing_attempt_and_preserves_saved_answers(): void
    {
        $student = $this->student();
        $exam = $this->exam();
        config(['exam_access.additional_exam_ids_by_nrp' => [$student->nrp => [$exam->id]]]);
        $id = $this->actingAs($student)->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())->assertCreated()->json('attempt.id');
        $question = $exam->questions()->firstOrFail();
        $this->postJson('/api/attempts/'.$id.'/answer', ['question_id' => $question->id, 'selected_option' => 'a'])->assertOk();
        $before = Attempt::with('answers')->findOrFail($id)->toArray();
        config(['exam_access.additional_exam_ids_by_nrp' => [], 'exam_access.blocked_exam_ids_by_nrp' => [$student->nrp => [$exam->id]]]);

        $this->getJson('/api/exams/active?exam_id='.$exam->id)->assertNotFound();
        $this->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())->assertForbidden();
        $this->getJson('/api/attempts/'.$id)->assertForbidden();
        $this->postJson('/api/attempts/'.$id.'/answer', ['question_id' => $question->id, 'selected_option' => 'b'])->assertForbidden();
        $this->postJson('/api/attempts/'.$id.'/submit')->assertForbidden();
        $this->getJson('/api/attempts/'.$id.'/result')->assertForbidden();
        $this->postJson('/api/attempts/'.$id.'/upload')->assertForbidden();
        $this->postJson('/api/attempts/'.$id.'/proctor-event')->assertForbidden();
        $this->assertSame($before, Attempt::with('answers')->findOrFail($id)->toArray());

        $admin = $this->student('9000000001');
        $admin->update(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/attempts/'.$id)->assertOk();
    }

    public function test_block_is_limited_to_one_student_and_exam_and_takes_precedence_over_class_and_grant(): void
    {
        $student = $this->student('0000000105', '1 MMB B');
        $peer = $this->student('0000000106', '1 MMB B');
        $blocked = $this->exam();
        $other = $this->exam();
        config([
            'exam_access.additional_exam_ids_by_nrp' => [$student->nrp => [$blocked->id]],
            'exam_access.blocked_exam_ids_by_nrp' => [$student->nrp => [$blocked->id]],
        ]);

        $this->actingAs($student)->getJson('/api/courses')->assertOk()->assertJsonPath('courses.0.exams_count', 1);
        $this->getJson('/api/exams/active?course_slug=komunikasi-massa')->assertOk()->assertJsonCount(1, 'exams')->assertJsonPath('exam.id', $other->id);
        $this->postJson('/api/exams/'.$blocked->id.'/start', $this->examLocation())->assertForbidden();
        $this->postJson('/api/exams/'.$other->id.'/start', $this->examLocation())->assertCreated();
        $this->actingAs($peer)->postJson('/api/exams/'.$blocked->id.'/start', $this->examLocation())->assertCreated();
    }
}
