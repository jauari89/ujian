<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentLoginClosureTest extends TestCase
{
    use RefreshDatabase;

    private const NOTICE = 'Masa semester ganjil telah berakhir.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['exam_access.student_login_closed' => true]);
    }

    public function test_closed_notice_and_reopening_follow_the_same_setting(): void
    {
        $this->get('/login')->assertOk()->assertSee(self::NOTICE);
        config(['exam_access.student_login_closed' => false]);
        $this->get('/login')->assertOk()->assertDontSee(self::NOTICE);

        $student = User::factory()->create(['nrp' => '6000000001', 'role' => 'student']);
        $this->postJson('/api/auth/login', ['nrp' => $student->nrp, 'password' => 'password'])
            ->assertOk()->assertJsonPath('user.id', $student->id);
    }

    public function test_even_cross_class_students_cannot_log_in_by_nrp_or_email(): void
    {
        $student = User::factory()->create(['nrp' => '2026000001', 'role' => 'student']);
        config(['exam_access.all_exam_access_nrps' => [$student->nrp]]);

        foreach ([$student->nrp, $student->email] as $login) {
            $this->postJson('/api/auth/login', ['nrp' => $login, 'password' => 'password'])
                ->assertForbidden()->assertJsonPath('message', self::NOTICE);
            $this->assertGuest('web');
        }
        $this->assertNull($student->fresh()->first_login_at);
    }

    public function test_previously_signed_in_student_is_signed_out_on_next_request(): void
    {
        $student = User::factory()->create(['role' => 'student', 'nrp' => '6000000002']);
        $this->actingAs($student, 'web')->withHeader('Origin', 'http://localhost')
            ->getJson('/api/auth/me')->assertForbidden()->assertJsonPath('message', self::NOTICE);
        $this->assertGuest('web');
    }

    public function test_student_token_cannot_access_courses(): void
    {
        $student = User::factory()->create(['role' => 'student', 'nrp' => '6000000003']);
        $this->withToken($student->createToken('test')->plainTextToken)
            ->getJson('/api/courses')->assertForbidden()->assertJsonPath('message', self::NOTICE);
    }

    public function test_admin_can_still_sign_in_and_access_admin_routes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->postJson('/api/auth/login', ['nrp' => $admin->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('user.id', $admin->id);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.role', 'admin');
        $this->getJson('/api/admin/courses')->assertOk();
    }
}
