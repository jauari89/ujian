<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AcademicYearTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create(['name' => 'Admin', 'email' => 'academic-admin@example.test', 'password' => 'admin-password', 'role' => 'admin']);
    }

    public function test_existing_years_receive_period_labels_in_student_master_and_class_lists(): void
    {
        foreach ([2025, 2026] as $year) {
            User::create(['nrp' => $year.'000001', 'name' => 'Cohort '.$year, 'password' => 'student-secret', 'role' => 'student', 'class_name' => '1 MMB B', 'admission_year' => $year]);
        }
        $this->actingAs($this->admin());
        $this->getJson('/api/admin/students')->assertOk()
            ->assertJsonPath('students.0.admission_year', 2025)
            ->assertJsonPath('students.0.admission_year_label', '2025/2026')
            ->assertJsonPath('students.0.class_label', '1 MMB B 2025/2026')
            ->assertJsonPath('students.1.admission_year_label', '2026/2027')
            ->assertJsonPath('class_labels.1 MMB B', '1 MMB B 2025/2026, 2026/2027');
        $this->getJson('/api/admin/master-data')->assertOk()->assertJsonPath('students.0.admission_year_label', '2025/2026');
        $this->assertDatabaseHas('users', ['admission_year' => 2025]);
        $this->assertDatabaseHas('users', ['admission_year' => 2026]);
    }

    public function test_period_can_be_created_edited_and_set_in_bulk_without_losing_account_data(): void
    {
        $this->actingAs($this->admin());
        $created = $this->postJson('/api/admin/students', ['nrp' => '0000000108', 'name' => "Contoh 'Satu", 'class_name' => '1 MMB B', 'admission_year' => '2026/2027'])
            ->assertCreated()->assertJsonPath('student.admission_year', 2026)->assertJsonPath('student.admission_year_label', '2026/2027')->json('student');
        $student = User::findOrFail($created['id']);
        $password = $student->password;
        $this->postJson('/api/admin/students/'.$student->id, ['nrp' => $student->nrp, 'name' => $student->name, 'class_name' => '1 MMB B', 'admission_year' => '2025/2026'])
            ->assertOk()->assertJsonPath('student.admission_year_label', '2025/2026');
        $row = $this->getJson('/api/admin/students')->json('students.0');
        $this->postJson('/api/admin/students/bulk-update', ['student_ids' => [$student->id], 'versions' => [$student->id => $row['version']], 'admission_year' => '2026/2027'])->assertOk();
        $this->assertSame(2026, $student->fresh()->admission_year);
        $this->assertSame($password, $student->fresh()->password);
        $this->assertSame("Contoh 'Satu", $student->fresh()->name);
    }

    public function test_nonconsecutive_and_invalid_periods_are_rejected(): void
    {
        $this->actingAs($this->admin());
        foreach (['2026/2028', '2026/2025', '2026-2027', '1899/1900', '2101/2102'] as $period) {
            $this->postJson('/api/admin/students', ['nrp' => '0000000108', 'name' => 'Invalid', 'admission_year' => $period])->assertUnprocessable()->assertJsonValidationErrors('admission_year');
        }
        $this->assertSame(0, User::where('role', 'student')->count());
    }

    public function test_csv_import_accepts_periods_and_reports_bad_period_per_row(): void
    {
        $this->actingAs($this->admin());
        $upload = UploadedFile::fake()->createWithContent('roster.csv', "nrp,nama,kelas,angkatan\n0000000108,Contoh Dua,1 MMB B,2026/2027\n0000000109,Contoh 'Satu,1 MMB B,2026/2027\n");
        $preview = $this->post('/api/admin/students/import/preview', ['file' => $upload], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('summary.new', 2)->assertJsonPath('rows.0.admission_year', 2026);
        $this->postJson('/api/admin/students/import/commit', ['token' => $preview->json('token')])->assertCreated()->assertJsonPath('created', 2);
        $this->assertDatabaseHas('users', ['nrp' => '0000000109', 'name' => "Contoh 'Satu", 'admission_year' => 2026]);
        $bad = UploadedFile::fake()->createWithContent('invalid.csv', "nrp,nama,angkatan\n0000000110,Wrong period,2026/2029\n");
        $this->post('/api/admin/students/import/preview', ['file' => $bad], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('summary.invalid', 1)->assertJsonPath('can_commit', false);
    }

    public function test_excel_export_displays_full_academic_period(): void
    {
        $s = User::create(['nrp' => '0000000108', 'name' => 'Contoh Dua', 'password' => 'student-secret', 'role' => 'student', 'class_name' => '1 MMB B', 'admission_year' => 2026]);
        $this->actingAs($this->admin());
        $response = $this->postJson('/api/admin/students/export', ['student_ids' => [$s->id]])->assertOk();
        $temp = tempnam(sys_get_temp_dir(), 'period-export-');
        file_put_contents($temp, $response->streamedContent());
        try {
            $book = IOFactory::load($temp);
            $this->assertSame('2026/2027', $book->getSheet(0)->getCell('D2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($temp);
        }
    }
}
