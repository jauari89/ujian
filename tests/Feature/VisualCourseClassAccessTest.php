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

class VisualCourseClassAccessTest extends TestCase
{
    use RefreshDatabase;

    private int $studentNumber = 1;

    private function student(?string $className): User
    {
        return User::create([
            'nrp' => '900000'.str_pad((string) $this->studentNumber++, 4, '0', STR_PAD_LEFT),
            'name' => 'Scope student',
            'password' => 'student-password',
            'role' => 'student',
            'class_name' => $className,
            'admission_year' => 2026,
        ]);
    }

    private function exam(?string $className = '2 MMB', array $extra = []): Exam
    {
        $course = Course::firstOrCreate(['slug' => 'pemograman-visual'], ['name' => 'Pemograman Visual', 'is_active' => true]);

        return Exam::create([
            'course_id' => $course->id,
            'title' => 'Visual '.($className ?? 'umum'),
            'class_name' => $className,
            'duration_minutes' => 60,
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
            'option_a' => 'A',
            'option_b' => 'B',
            'option_c' => 'C',
            'option_d' => 'D',
            'correct_option' => 'a',
            'correct_options' => $type === 'true_false' ? ['a' => true, 'b' => false, 'c' => true, 'd' => false] : null,
        ]);
    }

    public function test_scheduled_shared_visual_exam_is_visible_to_both_sections_before_opening(): void
    {
        $exam = $this->exam('2 MMB', ['opens_at' => now()->addHours(4), 'closes_at' => now()->addHours(7)]);
        $this->question($exam, '2 MMB');

        foreach (['2 MMB A', '2 MMB B'] as $className) {
            $student = $this->student($className);
            $this->actingAs($student)->getJson('/api/courses')
                ->assertOk()->assertJsonCount(1, 'courses')
                ->assertJsonPath('courses.0.slug', 'pemograman-visual')
                ->assertJsonPath('courses.0.exams_count', 1);
            $this->getJson('/api/exams/active?course_slug=pemograman-visual')
                ->assertOk()->assertJsonPath('exam.id', $exam->id)
                ->assertJsonPath('exam.question_count', 1);
            $this->postJson("/api/exams/{$exam->id}/start", $this->examLocation())
                ->assertUnprocessable()->assertJsonPath('message', 'Masa ujian belum dibuka.');
        }
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_shared_target_includes_parent_and_own_section_questions(): void
    {
        $exam = $this->exam();
        $common = $this->question($exam);
        $parent = $this->question($exam, '2 MMB');
        $sectionA = $this->question($exam, '2 MMB A');
        $sectionB = $this->question($exam, '2 MMB B');
        ExamPackage::ensureDefaultPackagesForExam($exam);

        foreach (['2 MMB A' => [$sectionA, $sectionB], '2 MMB B' => [$sectionB, $sectionA]] as $className => [$own, $other]) {
            $student = $this->student($className);
            $attemptId = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())
                ->assertCreated()->assertJsonPath('attempt.total_questions', 3)->json('attempt.id');
            $ids = Attempt::findOrFail($attemptId)->answers()->pluck('question_id')->all();
            $this->assertContains($common->id, $ids);
            $this->assertContains($parent->id, $ids);
            $this->assertContains($own->id, $ids);
            $this->assertNotContains($other->id, $ids);
        }
    }

    public function test_section_specific_exams_do_not_open_to_the_other_section(): void
    {
        $examA = $this->exam('2 MMB A');
        $examB = $this->exam('2 MMB B');
        $this->question($examA);
        $this->question($examB);

        foreach (['2 MMB A' => [$examA, $examB], '2 MMB B' => [$examB, $examA]] as $className => [$own, $other]) {
            $student = $this->student($className);
            $this->actingAs($student)->getJson('/api/exams/active?course_slug=pemograman-visual')
                ->assertOk()->assertJsonCount(1, 'exams')->assertJsonPath('exam.id', $own->id);
            $this->postJson("/api/exams/{$other->id}/start", $this->examLocation())->assertForbidden();
            $this->postJson("/api/exams/{$own->id}/start", $this->examLocation())->assertCreated();
        }
    }

    public function test_visual_remains_unassigned_to_third_year_and_trm_classes(): void
    {
        $exam = $this->exam();
        $this->question($exam);
        foreach (['3 MMB A', '3 MMB B', 'TRM'] as $className) {
            $this->actingAs($this->student($className))->getJson('/api/courses')
                ->assertOk()->assertJsonCount(0, 'courses');
            $this->getJson('/api/exams/active?course_slug=pemograman-visual')->assertNotFound();
            $this->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->assertForbidden();
        }
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_unassigned_student_cannot_start_an_exam_for_mmb(): void
    {
        $exam = $this->exam();
        $this->question($exam);
        $this->actingAs($this->student(null))->getJson('/api/exams/active?course_slug=pemograman-visual')->assertNotFound();
        $this->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->assertForbidden();
    }

    public function test_missing_true_false_answers_respect_parent_and_section_scope(): void
    {
        $exam = $this->exam();
        $common = $this->question($exam);
        $parent = $this->question($exam, '2 MMB', 'true_false');
        $sectionA = $this->question($exam, '2 MMB A', 'true_false');
        $sectionB = $this->question($exam, '2 MMB B', 'true_false');

        foreach (['2 MMB A' => [$sectionA, $sectionB], '2 MMB B' => [$sectionB, $sectionA]] as $className => [$own, $other]) {
            $student = $this->student($className);
            $attempt = Attempt::create([
                'exam_id' => $exam->id,
                'user_id' => $student->id,
                'started_at' => now(),
                'ends_at' => now()->addHour(),
                'status' => 'in_progress',
                'score' => 0,
                'total_questions' => 1,
            ]);
            AttemptAnswer::create(['attempt_id' => $attempt->id, 'question_id' => $common->id, 'display_order' => 1]);
            $this->actingAs($student)->getJson("/api/attempts/{$attempt->id}")
                ->assertOk()->assertJsonCount(3, 'attempt.answers')->assertJsonPath('attempt.total_questions', 3);
            $ids = $attempt->answers()->pluck('question_id')->all();
            $this->assertContains($parent->id, $ids);
            $this->assertContains($own->id, $ids);
            $this->assertNotContains($other->id, $ids);
        }
    }
}
