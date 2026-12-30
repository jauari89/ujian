<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamPackage;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndividualExamAccessTest extends TestCase
{
    use RefreshDatabase;

    private int $studentNumber = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exam_access.additional_exam_ids_by_nrp' => []]);
    }

    private function student(string $className = '2 MMB A'): User
    {
        return User::create([
            'nrp' => '900001'.str_pad((string) $this->studentNumber++, 4, '0', STR_PAD_LEFT),
            'name' => 'Individual access student',
            'password' => 'student-password',
            'role' => 'student',
            'class_name' => $className,
            'admission_year' => 2026,
        ]);
    }

    private function exam(array $extra = []): Exam
    {
        $course = Course::firstOrCreate(['slug' => 'komunikasi-massa'], ['name' => 'Komunikasi Massa', 'is_active' => true]);

        return Exam::create([
            'course_id' => $course->id,
            'title' => 'Quiz Komunikasi Massa ETS',
            'class_name' => '1 MMB B',
            'duration_minutes' => 70,
            'is_active' => true,
            ...$extra,
        ]);
    }

    private function question(Exam $exam, ?string $className = null, string $type = 'multiple_choice'): Question
    {
        return $exam->questions()->create([
            'class_name' => $className,
            'week' => 1,
            'question_type' => $type,
            'question_text' => $type.' '.($className ?? 'umum'),
            'option_a' => 'A', 'option_b' => 'B', 'option_c' => 'C', 'option_d' => 'D',
            'correct_option' => 'a',
            'correct_options' => $type === 'true_false' ? ['a' => true, 'b' => false, 'c' => true, 'd' => false] : null,
        ]);
    }

    private function grant(User $student, array $exams): void
    {
        config(['exam_access.additional_exam_ids_by_nrp' => [$student->nrp => array_map(fn ($exam) => $exam->id, $exams)]]);
    }

    public function test_authorized_student_sees_only_the_assigned_exam_and_its_course(): void
    {
        $student = $this->student();
        $exam = $this->exam();
        $this->question($exam, '1 MMB B');
        $this->question($exam, '1 MMB', 'true_false');
        $this->question($exam, '1 MMB A');
        $other = $this->exam(['title' => 'Another communication exam']);
        $this->question($other, '1 MMB B');
        $this->grant($student, [$exam]);

        $this->actingAs($student)->getJson('/api/courses')
            ->assertOk()->assertJsonCount(1, 'courses')
            ->assertJsonPath('courses.0.slug', 'komunikasi-massa')
            ->assertJsonPath('courses.0.exams_count', 1);
        $this->getJson('/api/exams/active?course_slug=komunikasi-massa')
            ->assertOk()->assertJsonCount(1, 'exams')
            ->assertJsonPath('exam.id', $exam->id)
            ->assertJsonPath('exam.question_count', 2);
        $this->getJson('/api/exams/active?exam_id='.$other->id)->assertNotFound();
        $this->postJson('/api/exams/'.$other->id.'/start', $this->examLocation())->assertForbidden();
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_authorized_student_can_start_and_answer_assigned_questions_without_changing_roster(): void
    {
        $student = $this->student();
        $before = $student->fresh()->getAttributes();
        $exam = $this->exam();
        $common = $this->question($exam);
        $parent = $this->question($exam, '1 MMB', 'true_false');
        $section = $this->question($exam, '1 MMB B', 'hots');
        $other = $this->question($exam, '1 MMB A');
        $ownClass = $this->question($exam, '2 MMB A');
        ExamPackage::ensureDefaultPackagesForExam($exam);
        $this->grant($student, [$exam]);

        $attemptId = $this->actingAs($student)->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())
            ->assertCreated()->assertJsonPath('attempt.total_questions', 3)->json('attempt.id');
        $this->getJson('/api/attempts/'.$attemptId)->assertOk()->assertJsonCount(3, 'attempt.answers');
        $ids = Attempt::findOrFail($attemptId)->answers()->pluck('question_id')->all();
        foreach ([$common, $parent, $section] as $question) {
            $this->assertContains($question->id, $ids);
        }
        $this->assertNotContains($other->id, $ids);
        $this->assertNotContains($ownClass->id, $ids);
        $this->postJson('/api/attempts/'.$attemptId.'/answer', ['question_id' => $common->id, 'selected_option' => 'a'])->assertOk();
        $this->postJson('/api/attempts/'.$attemptId.'/answer', ['question_id' => $section->id, 'essay_answer' => 'Analisis mahasiswa'])->assertOk();
        $this->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())->assertConflict();
        $this->assertSame($before, $student->fresh()->getAttributes());
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_other_students_remain_restricted_and_normal_class_access_still_works(): void
    {
        $authorized = $this->student();
        $peer = $this->student();
        $regular = $this->student('1 MMB B');
        $exam = $this->exam();
        $this->question($exam, '1 MMB B');
        $this->grant($authorized, [$exam]);

        $this->actingAs($peer)->getJson('/api/courses')->assertOk()->assertJsonCount(0, 'courses');
        $this->getJson('/api/exams/active?course_slug=komunikasi-massa')->assertNotFound();
        $this->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())->assertForbidden();
        $attemptId = $this->actingAs($regular)->postJson('/api/exams/'.$exam->id.'/start', $this->examLocation())->assertCreated()->json('attempt.id');
        $this->actingAs($authorized)->getJson('/api/attempts/'.$attemptId)->assertForbidden();
    }

    public function test_individual_access_preserves_closed_scheduled_and_expired_exam_windows(): void
    {
        $student = $this->student();
        $closed = $this->exam(['is_active' => false]);
        $future = $this->exam(['opens_at' => now()->addHour(), 'closes_at' => now()->addHours(2)]);
        $expired = $this->exam(['closes_at' => now()->subMinute()]);
        foreach ([$closed, $future, $expired] as $exam) {
            $this->question($exam, '1 MMB B');
        }
        $this->grant($student, [$closed, $future, $expired]);

        $this->actingAs($student)->getJson('/api/exams/active?course_slug=komunikasi-massa')
            ->assertOk()->assertJsonCount(1, 'exams')->assertJsonPath('exam.id', $future->id);
        $this->postJson('/api/exams/'.$closed->id.'/start', $this->examLocation())->assertUnprocessable()->assertJsonPath('message', 'Ujian ditutup oleh admin.');
        $this->postJson('/api/exams/'.$future->id.'/start', $this->examLocation())->assertUnprocessable()->assertJsonPath('message', 'Masa ujian belum dibuka.');
        $this->postJson('/api/exams/'.$expired->id.'/start', $this->examLocation())->assertUnprocessable()->assertJsonPath('message', 'Masa ujian sudah berakhir.');
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_additional_question_class_scope_does_not_spread_to_other_exams(): void
    {
        $student = $this->student();
        $extra = $this->exam();
        $this->question($extra, '1 MMB B');
        $this->grant($student, [$extra]);
        $course = Course::create(['slug' => 'desain-web', 'name' => 'Desain Web', 'is_active' => true]);
        $normal = $this->exam(['course_id' => $course->id, 'class_name' => '2 MMB A', 'title' => 'Normal exam']);
        $own = $this->question($normal, '2 MMB A');
        $foreign = $this->question($normal, '1 MMB B');

        $attemptId = $this->actingAs($student)->postJson('/api/exams/'.$normal->id.'/start', $this->examLocation())
            ->assertCreated()->assertJsonPath('attempt.total_questions', 1)->json('attempt.id');
        $ids = Attempt::findOrFail($attemptId)->answers()->pluck('question_id')->all();
        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_missing_true_false_answers_use_the_individually_assigned_exam_scope(): void
    {
        $student = $this->student();
        $exam = $this->exam();
        $common = $this->question($exam);
        $parent = $this->question($exam, '1 MMB', 'true_false');
        $section = $this->question($exam, '1 MMB B', 'true_false');
        $other = $this->question($exam, '1 MMB A', 'true_false');
        $this->grant($student, [$exam]);
        $attempt = Attempt::create([
            'exam_id' => $exam->id, 'user_id' => $student->id,
            'started_at' => now(), 'ends_at' => now()->addHour(),
            'status' => 'in_progress', 'score' => 0, 'total_questions' => 1,
        ]);
        AttemptAnswer::create(['attempt_id' => $attempt->id, 'question_id' => $common->id, 'display_order' => 1]);

        $this->actingAs($student)->getJson('/api/attempts/'.$attempt->id)
            ->assertOk()->assertJsonCount(3, 'attempt.answers');
        $ids = $attempt->answers()->pluck('question_id')->all();
        $this->assertContains($parent->id, $ids);
        $this->assertContains($section->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }
}
