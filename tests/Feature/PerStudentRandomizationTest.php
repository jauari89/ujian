<?php

namespace Tests\Feature;

use App\Models\{Attempt, AttemptAnswer, Course, Exam, Question, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PerStudentRandomizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exam_access.all_exam_access_nrps' => [], 'exam_access.true_false_attempt_limits_by_exam_id' => []]);
    }

    private function bank(int $mcq = 100, int $tf = 0, int $hots = 0): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $course = Course::create(['name' => 'K3L', 'slug' => 'k3l', 'is_active' => true]);
        $bank = Exam::create(['course_id' => $course->id, 'title' => 'K3L Hard', 'duration_minutes' => 60, 'is_active' => false]);
        foreach (['multiple_choice' => $mcq, 'true_false' => $tf, 'hots' => $hots] as $type => $count) {
            for ($number = 1; $number <= $count; $number++) {
                $bank->questions()->create([
                    'question_type' => $type, 'week' => 8, 'level' => 'berat', 'question_text' => $type.' Question '.$number,
                    'option_a' => 'Wrong A '.$number, 'option_b' => 'Wrong B '.$number, 'option_c' => 'Wrong C '.$number,
                    'option_d' => 'Wrong D '.$number, 'option_e' => $type === 'multiple_choice' ? 'Correct '.$number : null,
                    'correct_option' => $type === 'multiple_choice' ? 'e' : 'a',
                    'correct_options' => $type === 'true_false' ? ['a' => true,'b' => false,'c' => true,'d' => false] : null,
                    'explanation' => 'Private teacher explanation',
                ]);
            }
        }
        return [$admin, $course, $bank];
    }

    private function createExam(User $admin, Course $course, Exam $bank, int $count = 50, array $extra = []): Exam
    {
        $id = $this->actingAs($admin)->postJson('/api/admin/exams', array_replace([
            'course_id' => $course->id, 'source_exam_id' => $bank->id, 'title' => 'Random exam', 'duration_minutes' => 60,
            'is_active' => true, 'multiple_choice_count' => $count, 'randomize_per_student' => true, 'shuffle_choice_options' => true,
        ], $extra))->assertCreated()->json('exam.id');
        return Exam::findOrFail($id);
    }

    private function student(int $number): User
    {
        return User::factory()->create(['role' => 'student', 'nrp' => '5126'.str_pad((string) $number, 6, '0', STR_PAD_LEFT), 'class_name' => '3 MMB B']);
    }

    private function start(User $student, Exam $exam): int
    {
        return $this->actingAs($student)->postJson("/api/exams/{$exam->id}/start", $this->examLocation())->assertCreated()->json('attempt.id');
    }

    public function test_sixty_students_receive_fifty_unique_sets_and_different_stable_choices_with_correct_scoring(): void
    {
        [$admin, $course, $bank] = $this->bank();
        $exam = $this->createExam($admin, $course, $bank);
        $this->assertSame(100, $exam->questions()->count());
        $sets = []; $orders = []; $first = null; $seenSlots = [];
        for ($number = 1; $number <= 60; $number++) {
            $student = $this->student($number);
            $attemptId = $this->start($student, $exam);
            $one = $this->getJson("/api/attempts/{$attemptId}")->assertOk()->json('attempt.answers');
            $two = $this->getJson("/api/attempts/{$attemptId}")->assertOk()->json('attempt.answers');
            $this->assertSame($one, $two, 'Refresh changed the allocation or options');
            $this->assertCount(50, $one);
            $ids = array_column($one, 'question_id'); sort($ids);
            $signature = implode(',', $ids);
            $this->assertArrayNotHasKey($signature, $sets, 'A student received an existing combination');
            $sets[$signature] = true;
            foreach ($one as $answer) {
                $this->assertArrayNotHasKey('option_order', $answer);
                $this->assertArrayNotHasKey('correct_option', $answer['question']);
                $this->assertArrayNotHasKey('explanation', $answer['question']);
                $texts = array_map(fn ($key) => $answer['question']['option_'.$key], ['a','b','c','d','e']);
                $key = implode('|', $texts);
                $this->assertArrayNotHasKey($key, $orders[$answer['question_id']] ?? [], 'Fifth-choice permutations collided before 60 students');
                $orders[$answer['question_id']][$key] = true;
                foreach (['a','b','c','d','e'] as $slot) {
                    if (str_starts_with($answer['question']['option_'.$slot], 'Correct ')) $seenSlots[$slot] = true;
                }
            }
            if ($number === 1) $first = [$student, $attemptId, $one];
        }
        $this->assertCount(60, $sets);
        $this->assertCount(5, $seenSlots);
        [$student, $attemptId, $answers] = $first;
        $this->actingAs($student);
        foreach ($answers as $answer) {
            $correct = null;
            foreach (['a','b','c','d','e'] as $slot) {
                if (str_starts_with($answer['question']['option_'.$slot], 'Correct ')) $correct = $slot;
            }
            $response = $this->postJson("/api/attempts/{$attemptId}/answer", ['question_id' => $answer['question_id'], 'selected_option' => $correct])->assertOk();
            $response->assertJsonPath('answer.selected_option', $correct);
            $this->assertArrayNotHasKey('question', $response->json('answer'));
            $this->assertSame('e', AttemptAnswer::where('attempt_id',$attemptId)->where('question_id',$answer['question_id'])->sole()->selected_option);
        }
        $this->postJson("/api/attempts/{$attemptId}/submit")->assertOk()->assertJsonPath('attempt.score',50)->assertJsonPath('attempt.percentage',100);
        $result = $this->getJson("/api/attempts/{$attemptId}/result")->assertOk()->json('attempt.answers');
        $this->assertSame(array_column($answers,'question'), array_column($result,'question'));
        $this->assertTrue(collect($result)->every(fn ($a) => $a['is_correct'] === true));
        $unassigned = $exam->questions()->whereNotIn('id',array_column($answers,'question_id'))->firstOrFail();
        $otherAttempt = Attempt::where('exam_id',$exam->id)->where('user_id','!=',$student->id)->firstOrFail();
        $this->getJson('/api/attempts/'.$otherAttempt->id)->assertForbidden();
        $this->assertSame(60, $exam->attempts()->count());
        $this->assertSame(3000, AttemptAnswer::count());
    }

    public function test_requested_type_counts_override_legacy_tf_limit_and_do_not_grow_on_refresh(): void
    {
        [$admin,$course,$bank] = $this->bank(8,15,3);
        $exam = $this->createExam($admin,$course,$bank,3,['true_false_count'=>2,'hots_count'=>1]);
        $student = $this->student(1);
        $this->actingAs($student)->getJson('/api/exams/active?exam_id='.$exam->id)->assertOk()->assertJsonPath('exam.question_count',6);
        $id = $this->start($student,$exam);
        $this->getJson("/api/attempts/{$id}")->assertOk()->assertJsonCount(6,'attempt.answers');
        $counts = Attempt::findOrFail($id)->answers()->with('question')->get()->countBy(fn ($a) => $a->question->question_type)->all();
        $this->assertEquals(['multiple_choice'=>3,'true_false'=>2,'hots'=>1],$counts);
        $exam->update(['question_selection'=>['multiple_choice'=>3,'true_false'=>12,'hots'=>1]]);
        $this->getJson("/api/attempts/{$id}")->assertOk()->assertJsonCount(6,'attempt.answers');
        $second = $this->start($this->student(2),$exam);
        $this->getJson("/api/attempts/{$second}")->assertOk()->assertJsonCount(16,'attempt.answers');
    }

    public function test_small_pool_exhaustion_returns_validation_error_without_partial_attempt(): void
    {
        [$admin,$course,$bank] = $this->bank(3);
        $exam = $this->createExam($admin,$course,$bank,2);
        $sets=[];
        foreach (range(1,3) as $number) {
            $id=$this->start($this->student($number),$exam);
            $ids=Attempt::findOrFail($id)->answers()->pluck('question_id')->sort()->all();
            $sets[implode(',',$ids)]=true;
        }
        $this->assertCount(3,$sets);
        $this->actingAs($this->student(4))->postJson('/api/exams/'.$exam->id.'/start',$this->examLocation())->assertUnprocessable()->assertJsonValidationErrors('exam');
        $this->assertSame(3,$exam->attempts()->count());
        $this->assertSame(6,AttemptAnswer::count());
    }

    public function test_duplicate_questions_are_not_counted_as_pool_capacity_and_wrong_source_is_rejected(): void
    {
        [$admin,$course,$bank]=$this->bank(1);
        $bank->questions()->create($bank->questions()->sole()->getAttributes()+[]);
        $this->actingAs($admin)->postJson('/api/admin/exams',[
            'course_id'=>$course->id,'source_exam_id'=>$bank->id,'title'=>'Too many','duration_minutes'=>60,
            'is_active'=>false,'multiple_choice_count'=>2,'randomize_per_student'=>true,
        ])->assertUnprocessable()->assertJsonValidationErrors('multiple_choice_count');
        $this->assertDatabaseMissing('exams',['title'=>'Too many']);
        $other=Course::create(['name'=>'Other','slug'=>'other','is_active'=>true]);
        $this->postJson('/api/admin/exams',[
            'course_id'=>$other->id,'source_exam_id'=>$bank->id,'title'=>'Wrong source','duration_minutes'=>60,
            'is_active'=>false,'multiple_choice_count'=>1,'randomize_per_student'=>true,
        ])->assertUnprocessable()->assertJsonValidationErrors('source_exam_id');
    }

    public function test_legacy_attempt_keeps_canonical_options_when_exam_shuffle_setting_changes(): void
    {
        [$admin,$course,$bank]=$this->bank(1);
        $bank->update(['is_active'=>true]);
        $student=$this->student(1);
        $id=$this->start($student,$bank);
        $bank->update(['shuffle_choice_options'=>true]);
        $question=$bank->questions()->sole();
        $shown=$this->getJson("/api/attempts/{$id}")->assertOk()->json('attempt.answers.0');
        $this->assertSame($question->option_e,$shown['question']['option_e']);
        $this->assertNull(AttemptAnswer::where('attempt_id',$id)->sole()->option_order);
        $this->postJson("/api/attempts/{$id}/answer",['question_id'=>$question->id,'selected_option'=>'e'])->assertOk();
        $this->postJson("/api/attempts/{$id}/submit")->assertOk()->assertJsonPath('attempt.percentage',100);
        $new=$this->start($this->student(2),$bank);
        $this->assertCount(5,AttemptAnswer::where('attempt_id',$new)->sole()->option_order);
    }

    public function test_unassigned_questions_cannot_be_answered_and_source_edits_do_not_change_exam_pool(): void
    {
        [$admin,$course,$bank]=$this->bank(6);
        $exam=$this->createExam($admin,$course,$bank,3);
        $bank->questions()->first()->update(['question_text'=>'Changed source']);
        $this->assertFalse($exam->questions()->where('question_text','Changed source')->exists());
        $id=$this->start($this->student(1),$exam);
        $assigned=Attempt::findOrFail($id)->answers()->pluck('question_id');
        $other=$exam->questions()->whereNotIn('id',$assigned)->firstOrFail();
        $this->postJson("/api/attempts/{$id}/answer",['question_id'=>$other->id,'selected_option'=>'a'])->assertNotFound();
        $this->postJson('/api/exams/'.$exam->id.'/start',$this->examLocation())->assertConflict();
        $this->assertSame(1,$exam->attempts()->count());
    }

    public function test_four_choice_options_shuffle_and_wrong_displayed_answers_score_zero(): void
    {
        [$admin,$course,$bank]=$this->bank(4);
        foreach ($bank->questions as $question) {
            $question->update(['option_e'=>null,'option_d'=>'Right '.$question->id,'correct_option'=>'d']);
        }
        $exam=$this->createExam($admin,$course,$bank,2);
        $id=$this->start($this->student(1),$exam);
        $answers=$this->getJson("/api/attempts/{$id}")->assertOk()->json('attempt.answers');
        foreach ($answers as $answer) {
            $this->assertNull($answer['question']['option_e']);
            $this->assertCount(4,AttemptAnswer::findOrFail($answer['id'])->option_order);
            $wrong=collect(['a','b','c','d'])->first(fn ($slot) => !str_starts_with($answer['question']['option_'.$slot],'Right '));
            $this->postJson("/api/attempts/{$id}/answer",['question_id'=>$answer['question_id'],'selected_option'=>'e'])->assertUnprocessable();
            $this->postJson("/api/attempts/{$id}/answer",['question_id'=>$answer['question_id'],'selected_option'=>$wrong])->assertOk();
        }
        $this->postJson("/api/attempts/{$id}/submit")->assertOk()->assertJsonPath('attempt.percentage',0);
        $this->assertSame(0,Attempt::findOrFail($id)->answers()->where('is_correct',true)->count());
    }
}
