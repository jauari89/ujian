<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SharedWifiLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_sixty_students_can_log_in_from_the_same_wifi_ip(): void
    {
        for ($number = 1; $number <= 60; $number++) {
            $student = User::factory()->create([
                'nrp' => (string) (6000000000 + $number),
                'role' => 'student',
            ]);

            $this->loginAsNewBrowser([
                'nrp' => $student->nrp,
                'password' => 'password',
            ])->assertOk()->assertJsonPath('user.id', $student->id);
        }
    }

    public function test_one_account_cannot_exhaust_another_accounts_login_limit(): void
    {
        $student = User::factory()->create(['nrp' => '6000000001', 'role' => 'student']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'])
                ->assertUnprocessable();
        }

        $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'])
            ->assertTooManyRequests()->assertHeader('Retry-After');

        $this->loginAsNewBrowser(['nrp' => $student->nrp, 'password' => 'password'])
            ->assertOk()->assertJsonPath('user.id', $student->id);
    }

    public function test_the_same_account_keeps_its_five_attempt_limit_per_ip(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'])
                ->assertUnprocessable();
        }

        $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'])
            ->assertTooManyRequests();

        $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'], '192.0.2.61')
            ->assertUnprocessable();
    }

    public function test_email_case_and_spaces_do_not_reset_the_login_limit(): void
    {
        $identifiers = ['student@example.test', 'STUDENT@example.test', ' student@example.test '];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->loginAsNewBrowser([
                'nrp' => $identifiers[$attempt % count($identifiers)],
                'password' => 'wrong',
            ])->assertUnprocessable();
        }

        $this->loginAsNewBrowser(['nrp' => 'STUDENT@EXAMPLE.TEST', 'password' => 'wrong'])
            ->assertTooManyRequests();
    }

    public function test_login_is_available_again_after_the_limit_expires(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'])
                ->assertUnprocessable();
        }

        $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'])
            ->assertTooManyRequests();

        $this->travel(61)->seconds();

        $this->loginAsNewBrowser(['nrp' => '6999999999', 'password' => 'wrong'])
            ->assertUnprocessable();
    }

    public function test_a_malformed_identifier_returns_a_validation_error(): void
    {
        $this->loginAsNewBrowser(['nrp' => ['6000000001'], 'password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('nrp');
    }

    private function loginAsNewBrowser(array $credentials, string $ip = '192.0.2.60'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/auth/login', $credentials);
    }
}
