<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StudentAdmissionYearTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin-year@example.test',
            'password' => 'admin-secret',
            'role' => 'admin',
        ]);
    }

    private function student(array $attributes = []): User
    {
        return User::create([
            'nrp' => '0000000101',
            'name' => 'Mahasiswa',
            'class_name' => '3 MMB',
            'password' => 'student-secret',
            'role' => 'student',
            ...$attributes,
        ]);
    }

    public function test_year_is_saved_and_returned_in_student_and_master_lists(): void
    {
        $this->actingAs($this->admin());

        $this->postJson('/api/admin/students', [
            'nrp' => '0000000101',
            'name' => 'Mahasiswa',
            'class_name' => '3 MMB',
            'admission_year' => '2023',
        ])->assertCreated()->assertJsonPath('student.admission_year', 2023);

        $this->assertDatabaseHas('users', ['nrp' => '0000000101', 'admission_year' => 2023]);
        $this->assertTrue(Hash::check('0000000101', User::where('nrp', '0000000101')->firstOrFail()->password));

        $this->getJson('/api/admin/students')->assertOk()->assertJsonPath('students.0.admission_year', 2023);
        $this->getJson('/api/admin/master-data')->assertOk()->assertJsonPath('students.0.admission_year', 2023);
    }

    public function test_student_without_year_can_still_be_created_and_listed(): void
    {
        $this->actingAs($this->admin());

        $this->postJson('/api/admin/students', [
            'nrp' => '0000000101',
            'name' => 'Mahasiswa',
        ])->assertCreated()->assertJsonPath('student.admission_year', null);

        $this->getJson('/api/admin/students')->assertOk()->assertJsonPath('students.0.admission_year', null);
    }

    public function test_admin_can_update_and_clear_year_without_resetting_password(): void
    {
        $student = $this->student(['admission_year' => 2023]);
        $password = $student->password;
        $this->actingAs($this->admin());
        $payload = ['nrp' => $student->nrp, 'name' => $student->name, 'class_name' => $student->class_name];

        $this->postJson("/api/admin/students/{$student->id}", [...$payload, 'admission_year' => 2024])
            ->assertOk()->assertJsonPath('student.admission_year', 2024);
        $this->assertSame(2024, $student->fresh()->admission_year);

        $this->postJson("/api/admin/students/{$student->id}", [...$payload, 'admission_year' => null])
            ->assertOk()->assertJsonPath('student.admission_year', null);
        $this->assertNull($student->fresh()->admission_year);
        $this->assertSame($password, $student->fresh()->password);
    }

    public function test_update_omitting_year_preserves_existing_year(): void
    {
        $student = $this->student(['admission_year' => 2023]);
        $this->actingAs($this->admin());

        $this->postJson("/api/admin/students/{$student->id}", [
            'nrp' => $student->nrp,
            'name' => 'Nama baru',
            'class_name' => $student->class_name,
        ])->assertOk()->assertJsonPath('student.admission_year', 2023);

        $this->assertDatabaseHas('users', ['id' => $student->id, 'name' => 'Nama baru', 'admission_year' => 2023]);
    }

    public function test_invalid_years_are_rejected_on_create_and_update(): void
    {
        $student = $this->student(['admission_year' => 2023]);
        $this->actingAs($this->admin());

        foreach (['2023/2025', 'abc', 2023.5, 1899, 2101] as $year) {
            $this->postJson('/api/admin/students', [
                'nrp' => '0000000102',
                'name' => 'Mahasiswa baru',
                'admission_year' => $year,
            ])->assertUnprocessable()->assertJsonValidationErrors('admission_year');

            $this->postJson("/api/admin/students/{$student->id}", [
                'nrp' => $student->nrp,
                'name' => $student->name,
                'admission_year' => $year,
            ])->assertUnprocessable()->assertJsonValidationErrors('admission_year');
        }

        $this->assertSame(2023, $student->fresh()->admission_year);
        $this->assertDatabaseMissing('users', ['nrp' => '0000000102']);
    }

    public function test_student_cannot_change_admission_year_through_admin_endpoint(): void
    {
        $student = $this->student(['admission_year' => 2023]);
        $this->actingAs($student)->postJson("/api/admin/students/{$student->id}", [
            'nrp' => $student->nrp,
            'name' => $student->name,
            'admission_year' => 2024,
        ])->assertForbidden();

        $this->assertSame(2023, $student->fresh()->admission_year);
    }
}
