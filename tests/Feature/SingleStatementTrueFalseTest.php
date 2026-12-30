<?php
namespace Tests\Feature;

use App\Models\{Attempt, Course, Exam, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SingleStatementTrueFalseTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_statement_questions_can_be_edited_answered_shuffled_and_reported(): void
    {
        $course = Course::create(['name'=>'Pemograman Visual','slug'=>'pemograman-visual','is_active'=>true]);
        $exam = Exam::create(['course_id'=>$course->id,'title'=>'Single statements','duration_minutes'=>60,'is_active'=>true]);
        $admin = User::create(['nrp'=>'admin-single','name'=>'Admin','role'=>'admin','password'=>'password']);
        $questions = [];
        foreach ([true,false] as $index=>$key) {
            $payload=['question_type'=>'true_false','week'=>8,'question_text'=>'Instruksi '.$index,'option_a'=>'Pernyataan '.$index,'option_b'=>'','option_c'=>'','option_d'=>'','correct_options'=>['a'=>$key]];
            $question=$this->actingAs($admin)->postJson('/api/admin/exams/'.$exam->id.'/questions',$payload)->assertCreated()->json('question');
            $this->postJson('/api/admin/exams/'.$exam->id.'/questions/'.$question['id'],$payload)->assertOk();
            $questions[$question['id']]=$key;
        }
        $four=$this->postJson('/api/admin/exams/'.$exam->id.'/questions',[
            'question_type'=>'true_false','week'=>8,'question_text'=>'Four statements',
            'option_a'=>'True A','option_b'=>'False B','option_c'=>'True C','option_d'=>'False D',
            'correct_options'=>['a'=>true,'b'=>false,'c'=>true,'d'=>false],
        ])->assertCreated()->json('question');
        $this->postJson('/api/admin/exams/'.$exam->id.'/questions',[
            'question_type'=>'true_false','question_text'=>'No statements','option_a'=>'','option_b'=>'','option_c'=>'','option_d'=>'',
        ])->assertUnprocessable();
        foreach (range(1,10) as $number) {
            $student=User::create(['nrp'=>'single-'.$number,'name'=>'Student','role'=>'student','password'=>'password']);
            $attemptId=$this->actingAs($student)->postJson('/api/exams/'.$exam->id.'/start',$this->examLocation())->assertCreated()->json('attempt.id');
            $display=$this->getJson('/api/attempts/'.$attemptId)->assertOk()->json('attempt.answers');
            $again=$this->getJson('/api/attempts/'.$attemptId)->assertOk()->json('attempt.answers');
            $this->assertSame($display,$again);
            foreach ($display as $answer) {
                $q=$answer['question'];
                $this->assertArrayNotHasKey('correct_options',$q);
                $selected=[];
                if (isset($questions[$q['id']])) {
                    $this->assertNotEmpty($q['option_a']);
                    foreach (['b','c','d'] as $slot) $this->assertSame('',$q['option_'.$slot]);
                    $selected=['a'=>$questions[$q['id']]];
                } else {
                    foreach (['a','b','c','d'] as $slot) $selected[$slot]=str_starts_with($q['option_'.$slot],'True');
                }
                $this->postJson('/api/attempts/'.$attemptId.'/answer',['question_id'=>$q['id'],'selected_options'=>$selected])->assertOk();
            }
            $this->postJson('/api/attempts/'.$attemptId.'/submit')->assertOk()->assertJsonPath('attempt.score',3)->assertJsonPath('attempt.percentage',100);
        }
        $report=$this->actingAs($admin)->getJson('/api/admin/reports/results?exam_id='.$exam->id)->assertOk()->json('question_analysis');
        foreach ($report as $row) {
            $this->assertSame(10,$row['answered_total']);
            $this->assertSame(10,$row['correct_total']);
        }
    }

    public function test_wrong_and_missing_single_responses_are_not_scored_correct(): void
    {
        $student=User::create(['nrp'=>'wrong-single','name'=>'Student','role'=>'student','password'=>'password']);
        $exam=Exam::create(['title'=>'Wrong single','duration_minutes'=>60,'is_active'=>true]);
        $q=$exam->questions()->create(['question_type'=>'true_false','question_text'=>'Instruksi','option_a'=>'Statement','option_b'=>'','option_c'=>'','option_d'=>'','correct_option'=>'a','correct_options'=>['a'=>false]]);
        $id=$this->actingAs($student)->postJson('/api/exams/'.$exam->id.'/start',$this->examLocation())->assertCreated()->json('attempt.id');
        $this->postJson('/api/attempts/'.$id.'/answer',['question_id'=>$q->id,'selected_options'=>['b'=>false]])->assertOk();
        $this->postJson('/api/attempts/'.$id.'/submit')->assertOk()->assertJsonPath('attempt.score',0);
    }
}
