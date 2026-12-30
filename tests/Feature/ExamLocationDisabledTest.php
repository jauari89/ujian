<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Course;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExamLocationDisabledTest extends TestCase
{
    use RefreshDatabase;

    private function fixtures(string $questionType = 'multiple_choice'): array
    {
        $student = User::factory()->create(['nrp' => '0000000103', 'role' => 'student', 'class_name' => '2 MMB A']);
        $course = Course::create(['name' => 'Animasi 2D', 'slug' => 'animasi-2d', 'is_active' => true]);
        $exam = Exam::create(['course_id' => $course->id, 'title' => 'Ujian tanpa lokasi', 'class_name' => '2 MMB', 'duration_minutes' => 60, 'is_active' => true]);
        $question = $exam->questions()->create(['week' => 1, 'question_text' => 'Soal', 'question_type' => $questionType, 'option_a' => 'A', 'option_b' => 'B', 'option_c' => 'C', 'option_d' => 'D', 'correct_option' => 'a']);

        return [$student, $exam, $question];
    }

    public function test_location_is_disabled_by_default_in_the_student_page(): void
    {
        $this->assertFalse(config('exam_access.location_enabled'));
        $this->get('/exam')->assertOk()->assertSee('<meta name="exam-location-enabled" content="false">', false);
    }

    public function test_student_can_start_answer_and_submit_without_location(): void
    {
        [$student, $exam, $question] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start")->assertCreated()->json('attempt.id');
        $this->getJson("/api/attempts/{$id}")->assertOk();
        $this->postJson("/api/attempts/{$id}/answer", ['question_id' => $question->id, 'selected_option' => 'a'])->assertOk();
        $this->postJson("/api/attempts/{$id}/submit")->assertOk()->assertJsonPath('attempt.status', 'submitted')->assertJsonPath('attempt.score', 1);
        $this->assertDatabaseCount('attempt_locations', 0);
    }

    public function test_location_from_old_clients_is_ignored_and_not_stored(): void
    {
        [$student, $exam] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->assertCreated()->json('attempt.id');
        $this->postJson("/api/attempts/{$id}/location", $this->examLocation())->assertOk()->assertJsonPath('location', null);
        $this->postJson("/api/attempts/{$id}/location", ['location' => ['status' => 'denied']])->assertOk()->assertJsonPath('location', null);
        $this->assertDatabaseCount('attempt_locations', 0);
    }

    public function test_existing_attempt_with_revoked_location_can_continue(): void
    {
        [$student, $exam, $question] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start")->assertCreated()->json('attempt.id');
        Attempt::findOrFail($id)->locations()->create(['status' => 'denied', 'source' => 'update', 'recorded_at' => now()]);
        $this->postJson("/api/attempts/{$id}/answer", ['question_id' => $question->id, 'selected_option' => 'a'])->assertOk();
        $this->assertDatabaseCount('attempt_locations', 1);
    }

    public function test_assignment_upload_does_not_require_location(): void
    {
        Storage::fake('local');
        [$student, $exam, $question] = $this->fixtures('file_upload');
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start")->assertCreated()->json('attempt.id');
        $file = UploadedFile::fake()->create('tugas.pdf', 10, 'application/pdf');
        $path = $this->postJson("/api/attempts/{$id}/upload", ['question_id' => $question->id, 'file' => $file])->assertOk()->json('answer.file_path');
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseCount('attempt_locations', 0);
    }

    public function test_disabled_location_endpoint_still_requires_attempt_ownership(): void
    {
        [$student, $exam] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start")->assertCreated()->json('attempt.id');
        $other = User::factory()->create(['nrp' => '0000000104', 'role' => 'student']);
        $this->actingAs($other)->postJson("/api/attempts/{$id}/location", $this->examLocation())->assertForbidden();
        $this->assertDatabaseCount('attempt_locations', 0);
    }
}
