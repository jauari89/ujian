<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Animasi2DCourseClassAccessTest extends TestCase
{
    use RefreshDatabase;

    private int $studentNumber = 1;

    private function student(string $className): User
    {
        return User::create([
            'nrp' => '910000'.str_pad((string) $this->studentNumber++, 4, '0', STR_PAD_LEFT),
            'name' => 'Animasi access student', 'password' => 'test-password',
            'role' => 'student', 'class_name' => $className, 'admission_year' => 2026,
        ]);
    }

    private function exam(array $settings = []): Exam
    {
        $course = Course::firstOrCreate(['slug' => 'animasi-2d'], ['name' => 'Animasi 2D', 'is_active' => true]);
        $exam = Exam::create([
            'course_id' => $course->id, 'title' => 'ETS Animasi 2D',
            'class_name' => '2 MMB', 'duration_minutes' => 60, 'is_active' => true,
            ...$settings,
        ]);
        $exam->questions()->create([
            'week' => 1, 'question_type' => 'multiple_choice', 'question_text' => 'Pertanyaan Animasi 2D',
            'class_name' => '2 MMB', 'option_a' => 'A', 'option_b' => 'B',
            'option_c' => 'C', 'option_d' => 'D', 'correct_option' => 'a',
        ]);
        return $exam;
    }

    public function test_all_second_year_classes_see_scheduled_animasi_2d_and_wait_for_opening(): void
    {
        $exam = $this->exam(['opens_at' => now()->addHour(), 'closes_at' => now()->addHours(2)]);
        foreach (['2 MMB', '2 MMB A', '2 MMB B'] as $className) {
            $this->actingAs($this->student($className))->getJson('/api/courses')
                ->assertOk()->assertJsonCount(1, 'courses')
                ->assertJsonPath('courses.0.slug', 'animasi-2d')->assertJsonPath('courses.0.exams_count', 1);
            $this->getJson('/api/exams/active?course_slug=animasi-2d')
                ->assertOk()->assertJsonPath('exam.id', $exam->id)->assertJsonPath('exam.question_count', 1);
            $this->postJson("/api/exams/{$exam->id}/start", $this->examLocation())
                ->assertUnprocessable()->assertJsonPath('message', 'Masa ujian belum dibuka.');
        }
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_second_year_sections_can_start_the_shared_exam_when_open(): void
    {
        $exam = $this->exam(['opens_at' => now()->subMinute(), 'closes_at' => now()->addHour()]);
        foreach (['2 MMB A', '2 MMB B'] as $className) {
            $this->actingAs($this->student($className))->postJson("/api/exams/{$exam->id}/start", $this->examLocation())
                ->assertCreated()->assertJsonPath('attempt.total_questions', 1);
        }
        $this->assertDatabaseCount('attempts', 2);
    }

    public function test_other_restricted_classes_do_not_gain_animasi_2d_access(): void
    {
        $exam = $this->exam();
        foreach (['3 MMB', '3 MMB A', '3 MMB B', 'TRM'] as $className) {
            $this->actingAs($this->student($className))->getJson('/api/courses')->assertOk()->assertJsonCount(0, 'courses');
            $this->getJson('/api/exams/active?course_slug=animasi-2d')->assertNotFound();
            $this->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->assertForbidden();
        }
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_closed_and_expired_exams_stay_unavailable(): void
    {
        $closed = $this->exam(['is_active' => false]);
        $expired = $this->exam(['closes_at' => now()->subMinute()]);
        $this->actingAs($this->student('2 MMB A'))->getJson('/api/exams/active?course_slug=animasi-2d')->assertNotFound();
        $this->postJson("/api/exams/{$closed->id}/start", $this->examLocation())->assertUnprocessable();
        $this->postJson("/api/exams/{$expired->id}/start", $this->examLocation())->assertUnprocessable();
        $this->assertDatabaseCount('attempts', 0);
    }
}
