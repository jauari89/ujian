<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FiveOptionMultipleChoiceTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function course(): Course
    {
        return Course::create(['name' => 'K3L', 'slug' => 'k3l', 'is_active' => true]);
    }

    private function questionData(array $overrides = []): array
    {
        return array_replace([
            'question_type' => 'multiple_choice', 'week' => 8, 'level' => 'berat',
            'question_text' => 'Pilih jawaban kelima.',
            'option_a' => 'A salah', 'option_b' => 'B salah', 'option_c' => 'C salah',
            'option_d' => 'D salah', 'option_e' => 'E benar', 'correct_option' => 'e',
        ], $overrides);
    }

    public function test_admin_import_preserves_five_choices_and_rejects_missing_keyed_choice(): void
    {
        $admin = $this->admin();
        $course = $this->course();
        $payload = ['course_name' => 'K3L', 'exam_title' => 'K3L Hard', 'duration_minutes' => 60, 'questions' => [$this->questionData()]];
        $response = $this->actingAs($admin)->postJson('/api/admin/questions/import', [
            'course_id' => $course->id,
            'file' => UploadedFile::fake()->createWithContent('k3l.json', json_encode($payload)),
        ])->assertOk();
        $examId = $response->json('exam.id');
        $question = Question::where('exam_id', $examId)->sole();
        $this->assertSame('E benar', $question->option_e);
        $this->assertSame('e', $question->correct_option);
        $this->getJson("/api/admin/exams/{$examId}/questions")->assertOk()
            ->assertJsonPath('questions.0.option_e', 'E benar')
            ->assertJsonPath('questions.0.correct_option', 'e');
        $this->postJson("/api/admin/exams/{$examId}/questions", $this->questionData(['option_e' => '', 'question_text' => 'Invalid E']))
            ->assertUnprocessable()->assertJsonValidationErrors('option_e');
        $payload['exam_title'] = 'Invalid bank';
        $payload['questions'][0]['option_e'] = null;
        $this->postJson('/api/admin/questions/import', [
            'course_id' => $course->id,
            'file' => UploadedFile::fake()->createWithContent('bad.json', json_encode($payload)),
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('exams', ['title' => 'Invalid bank']);
    }

    public function test_student_can_save_and_score_e_while_four_choice_questions_reject_e(): void
    {
        config(['exam_location.enabled' => false, 'exam_access.all_exam_access_nrps' => []]);
        $student = User::factory()->create(['role' => 'student', 'nrp' => '0000000107', 'class_name' => '3 MMB B']);
        $exam = Exam::create(['course_id' => $this->course()->id, 'title' => 'Five choices', 'duration_minutes' => 60, 'is_active' => true]);
        $five = $exam->questions()->create($this->questionData());
        $four = $exam->questions()->create($this->questionData(['question_text' => 'Four choices', 'option_e' => null, 'correct_option' => 'a']));
        $attemptId = $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->assertCreated()->json('attempt.id');
        $shown = $this->getJson("/api/attempts/{$attemptId}")->assertOk()->json('attempt.answers');
        $exposed = collect($shown)->firstWhere('question_id', $five->id)['question'];
        $this->assertSame('E benar', $exposed['option_e']);
        $this->assertArrayNotHasKey('correct_option', $exposed);
        $this->assertArrayNotHasKey('correct_options', $exposed);
        $this->postJson("/api/attempts/{$attemptId}/answer", ['question_id' => $five->id, 'selected_option' => 'e'])->assertOk();
        $this->getJson("/api/attempts/{$attemptId}")->assertOk()
            ->assertJsonFragment(['question_id' => $five->id, 'selected_option' => 'e']);
        $this->postJson("/api/attempts/{$attemptId}/answer", ['question_id' => $four->id, 'selected_option' => 'e'])->assertUnprocessable();
        $this->postJson("/api/attempts/{$attemptId}/answer", ['question_id' => $five->id, 'selected_option' => 'f'])->assertUnprocessable();
        $this->postJson("/api/attempts/{$attemptId}/answer", ['question_id' => $four->id, 'selected_option' => 'a'])->assertOk();
        $this->postJson("/api/attempts/{$attemptId}/submit")->assertOk()->assertJsonPath('attempt.score', 2)->assertJsonPath('attempt.percentage', 100);
    }

    public function test_copying_from_bank_preserves_e_and_changing_to_tf_removes_it(): void
    {
        $course = $this->course();
        $bank = Exam::create(['course_id' => $course->id, 'title' => 'Bank', 'duration_minutes' => 60, 'is_active' => false]);
        $bank->questions()->create($this->questionData());
        $examId = $this->actingAs($this->admin())->postJson('/api/admin/exams', [
            'course_id' => $course->id, 'title' => 'Sampled exam', 'duration_minutes' => 60,
            'is_active' => false, 'multiple_choice_count' => 1,
        ])->assertCreated()->json('exam.id');
        $question = Question::where('exam_id', $examId)->sole();
        $this->assertSame('E benar', $question->option_e);
        $this->assertSame('e', $question->correct_option);
        $this->postJson("/api/admin/exams/{$examId}/questions/{$question->id}", $this->questionData([
            'question_type' => 'true_false', 'correct_option' => 'a', 'correct_options' => ['a' => true, 'b' => false, 'c' => true, 'd' => false],
        ]))->assertOk()->assertJsonPath('question.option_e', null);
        $this->assertSame(['a', 'b', 'c', 'd'], $question->fresh()->trueFalseOptionKeys());
    }

    public function test_console_import_preserves_fifth_choice(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'exam-five-');
        file_put_contents($path, json_encode(['course_name' => 'K3L', 'exam_title' => 'Console bank', 'questions' => [$this->questionData()]]));
        try {
            $this->artisan('exam:import-json', ['file' => $path])->assertSuccessful();
            $this->assertSame('E benar', Question::sole()->option_e);
            $this->assertSame('e', Question::sole()->correct_option);
        } finally {
            unlink($path);
        }
    }
}
