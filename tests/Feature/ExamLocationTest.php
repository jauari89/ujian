<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Course;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExamLocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exam_access.location_enabled' => true]);
    }

    private function fixtures(): array
    {
        $student = User::factory()->create(['nrp' => '0000000103', 'role' => 'student', 'class_name' => '2 MMB A']);
        $course = Course::create(['name' => 'Animasi 2D', 'slug' => 'animasi-2d', 'is_active' => true]);
        $exam = Exam::create(['course_id' => $course->id, 'title' => 'Ujian lokasi', 'class_name' => '2 MMB', 'duration_minutes' => 60, 'is_active' => true]);
        $exam->questions()->create(['week' => 1, 'question_text' => 'Soal', 'question_type' => 'multiple_choice', 'option_a' => 'A', 'option_b' => 'B', 'option_c' => 'C', 'option_d' => 'D', 'correct_option' => 'a']);

        return [$student, $exam];
    }

    public function test_location_is_required_before_an_attempt_can_start(): void
    {
        [$student, $exam] = $this->fixtures();
        $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start")->assertUnprocessable()->assertJsonValidationErrors('location');
        foreach (['denied', 'unavailable', 'timeout', 'unsupported'] as $status) {
            $this->postJson("/api/exams/{$exam->id}/start", ['location' => ['status' => $status]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('attempts', 0);
        $this->assertDatabaseCount('attempt_locations', 0);
    }

    public function test_location_coordinates_and_accuracy_are_validated(): void
    {
        [$student, $exam] = $this->fixtures();
        foreach ([['latitude' => 91], ['longitude' => -181], ['accuracy_m' => -1], ['latitude' => null], ['status' => 'fake']] as $invalid) {
            $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation($invalid))->assertUnprocessable();
        }
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_start_stores_location_with_server_time_and_zero_coordinates_are_valid(): void
    {
        [$student, $exam] = $this->fixtures();
        $payload = $this->examLocation(['latitude' => 0, 'longitude' => 0, 'accuracy_m' => 0, 'recorded_at' => '2000-01-01']);
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $payload)->assertCreated()->assertJsonStructure(['server_time'])->json('attempt.id');
        $record = Attempt::findOrFail($id)->locations()->sole();
        $this->assertSame('start', $record->source);
        $this->assertSame(0.0, $record->latitude);
        $this->assertSame(0.0, $record->longitude);
        $this->assertTrue($record->recorded_at->isSameDay(now()));
        $this->getJson("/api/attempts/{$id}")->assertOk()->assertJsonPath('location.status', 'granted')->assertJsonPath('location.latitude', 0);
    }

    public function test_revoked_permission_blocks_answers_until_a_new_location_is_recorded(): void
    {
        [$student, $exam] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->json('attempt.id');
        $answer = ['question_id' => $exam->questions()->first()->id, 'selected_option' => 'a'];
        $this->postJson("/api/attempts/{$id}/location", ['location' => ['status' => 'denied']])->assertOk();
        $this->postJson("/api/attempts/{$id}/answer", $answer)->assertUnprocessable()->assertJsonValidationErrors('location');
        $this->postJson("/api/attempts/{$id}/location", $this->examLocation(['latitude' => -7.3]))->assertOk();
        $this->postJson("/api/attempts/{$id}/answer", $answer)->assertOk();
        $this->assertDatabaseCount('attempt_locations', 3);
    }

    public function test_location_history_is_admin_only_and_another_student_cannot_write_it(): void
    {
        [$student, $exam] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->json('attempt.id');
        $this->getJson("/api/admin/attempts/{$id}/locations")->assertForbidden();
        $other = User::factory()->create(['nrp' => '0000000104', 'role' => 'student']);
        $this->actingAs($other)->postJson("/api/attempts/{$id}/location", $this->examLocation())->assertForbidden();
        $admin = User::factory()->create(['nrp' => '0000000001', 'role' => 'admin']);
        $this->actingAs($admin)->getJson("/api/admin/attempts/{$id}/locations")->assertOk()->assertJsonCount(1, 'locations');
    }

    public function test_report_keeps_last_coordinates_and_reports_latest_permission_status(): void
    {
        [$student, $exam] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->json('attempt.id');
        $this->postJson("/api/attempts/{$id}/location", $this->examLocation(['latitude' => -7.3]))->assertOk();
        $this->postJson("/api/attempts/{$id}/location", ['location' => ['status' => 'denied']])->assertOk();
        $admin = User::factory()->create(['nrp' => '0000000001', 'role' => 'admin']);
        $this->actingAs($admin)->getJson("/api/admin/reports/results?exam_id={$exam->id}")->assertOk()
            ->assertJsonPath('student_results.0.location.status', 'denied')
            ->assertJsonPath('student_results.0.location.latitude', -7.3);
    }

    public function test_location_stops_after_deadline_and_auto_submit_does_not_require_permission(): void
    {
        [$student, $exam] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->json('attempt.id');
        $this->postJson("/api/attempts/{$id}/location", ['location' => ['status' => 'denied']])->assertOk();
        $this->travel(61)->minutes();
        $this->postJson("/api/attempts/{$id}/location", $this->examLocation())->assertStatus(409);
        $this->postJson("/api/attempts/{$id}/submit")->assertOk()->assertJsonPath('attempt.status', 'expired');
        $this->assertDatabaseCount('attempt_locations', 2);
    }

    public function test_repeated_auto_submit_preserves_original_submission_and_score(): void
    {
        [$student, $exam] = $this->fixtures();
        $id = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->json('attempt.id');
        $this->postJson("/api/attempts/{$id}/answer", ['question_id' => $exam->questions()->first()->id, 'selected_option' => 'a'])->assertOk();
        $first = $this->postJson("/api/attempts/{$id}/submit")->assertOk()->json('attempt');
        $this->travel(2)->hours();
        $this->postJson("/api/attempts/{$id}/submit")->assertOk()
            ->assertJsonPath('attempt.submitted_at', $first['submitted_at'])
            ->assertJsonPath('attempt.status', 'submitted')->assertJsonPath('attempt.score', 1);
    }
}
