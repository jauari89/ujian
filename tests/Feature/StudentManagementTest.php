<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Exam;
use App\Models\User;
use App\Support\StudentInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class StudentManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $attributes = []): User
    {
        return User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'role' => 'admin', 'password' => 'admin-secret', ...$attributes]);
    }

    private function student(array $attributes = []): User
    {
        return User::create(['nrp' => '0123456789', 'name' => 'Mahasiswa', 'role' => 'student', 'class_name' => '2 MMB A', 'admission_year' => 2025, 'password' => 'kept-secret', ...$attributes]);
    }

    private function preview(string $csv, array $defaults = [])
    {
        return $this->post('/api/admin/students/import/preview', ['file' => UploadedFile::fake()->createWithContent('mahasiswa.csv', $csv), ...$defaults], ['Accept' => 'application/json']);
    }

    public function test_manual_input_requires_ten_digits_and_normalizes_class(): void
    {
        $this->actingAs($this->admin());
        foreach (['123', 'abcdefghij', '12345678901', '1e12345678'] as $nrp) {
            $this->postJson('/api/admin/students', ['nrp' => $nrp, 'name' => 'Baru'])->assertUnprocessable()->assertJsonValidationErrors('nrp');
        }
        $this->postJson('/api/admin/students', ['nrp' => ' 0123456789 ', 'name' => ' Nama   Baru ', 'class_name' => ' 2   mmb a ', 'email' => ' BARU@example.test ', 'admission_year' => 2026])
            ->assertCreated()->assertJsonPath('student.nrp', '0123456789')->assertJsonPath('student.name', 'Nama Baru')->assertJsonPath('student.class_name', '2 MMB A')->assertJsonPath('student.email', 'baru@example.test');
        $this->assertTrue(Hash::check('0123456789', User::where('nrp', '0123456789')->firstOrFail()->password));
    }

    public function test_preview_has_no_writes_and_commit_skips_existing_without_password_changes(): void
    {
        $existing = $this->student();
        $password = $existing->password;
        $this->actingAs($this->admin());
        $preview = $this->preview("nrp,nama,kelas,angkatan,email\n0123456789,Nama lain,TRM,2026,\n0123456790,Baru,,,baru@example.test\n", ['class_name' => '2 mmb b', 'admission_year' => 2026])->assertOk();
        $preview->assertJsonPath('summary.new', 1)->assertJsonPath('summary.existing', 1)->assertJsonPath('summary.invalid', 0)->assertJsonPath('can_commit', true);
        $this->assertSame(1, User::where('role', 'student')->count());
        $token = $preview->json('token');
        $this->postJson('/api/admin/students/import/commit', ['token' => $token])->assertCreated()->assertJsonPath('created', 1)->assertJsonPath('complete', true);
        $this->assertDatabaseHas('users', ['nrp' => '0123456790', 'class_name' => '2 MMB B', 'admission_year' => 2026]);
        $this->assertSame($password, $existing->fresh()->password);
        $this->assertSame('Mahasiswa', $existing->fresh()->name);
        $this->postJson('/api/admin/students/import/commit', ['token' => $token])->assertCreated()->assertJsonPath('created', 1);
        $this->assertSame(2, User::where('role', 'student')->count());
    }

    public function test_duplicate_invalid_and_formula_rows_block_import(): void
    {
        $this->actingAs($this->admin());
        $this->preview("NRP;Nama;Kelas;Angkatan;Email\n0123456789;A;TRM;2026;a@example.test\n0123456789;B;TRM;2026;b@example.test\n123;C;TRM;2026;tidak-valid\n0123456790;=1+1;TRM;2026;\n")
            ->assertOk()->assertJsonPath('summary.invalid', 4)->assertJsonPath('can_commit', false)->assertJsonPath('token', null);
        $this->assertSame(0, User::where('role', 'student')->count());
    }

    public function test_xlsx_and_bom_tab_csv_preserve_leading_zero_nrp(): void
    {
        $this->actingAs($this->admin());
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['nrp', 'nama', 'kelas', 'angkatan'], null, 'A1');
        $sheet->setCellValueExplicit('A2', '0123456789', DataType::TYPE_STRING);
        $sheet->fromArray(['Excel', 'TRM', 2026], null, 'B2');
        $temp = tempnam(sys_get_temp_dir(), 'student-xlsx-');
        (new Xlsx($book))->save($temp);
        try {
            $file = new UploadedFile($temp, 'mahasiswa.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $this->post('/api/admin/students/import/preview', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('rows.0.nrp', '0123456789')->assertJsonPath('can_commit', true);
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            } $book->disconnectWorksheets();
        }
        $this->preview("\xEF\xBB\xBFNIM\tNama lengkap\tTahun masuk\n0123456790\tCSV\t2026\n")
            ->assertOk()->assertJsonPath('rows.0.nrp', '0123456790')->assertJsonPath('summary.new', 1);
    }

    public function test_import_token_is_scoped_to_admin_and_expires(): void
    {
        $a = $this->admin();
        $b = $this->admin(['email' => 'other@example.test']);
        $this->actingAs($a);
        $token = $this->preview("nrp,nama\n0123456789,Baru\n")->json('token');
        $this->actingAs($b)->postJson('/api/admin/students/import/commit', ['token' => $token])->assertUnprocessable();
        $this->assertSame(0, User::where('role', 'student')->count());
        Cache::forget('student-import:'.$token);
        $this->actingAs($a)->postJson('/api/admin/students/import/commit', ['token' => $token])->assertUnprocessable();
    }

    public function test_commit_rechecks_conflicts_and_rolls_back_batch(): void
    {
        $this->actingAs($this->admin());
        $token = $this->preview("nrp,nama,email\n0123456789,A,a@example.test\n0123456790,B,b@example.test\n")->json('token');
        $this->student(['nrp' => '0123456790']);
        $this->postJson('/api/admin/students/import/commit', ['token' => $token])->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['nrp' => '0123456789']);
    }

    public function test_large_import_commits_in_bounded_chunks_without_duplicate_retries(): void
    {
        $this->actingAs($this->admin());
        $csv = "nrp,nama\n";
        for ($i = 0; $i < 30; $i++) {
            $csv .= str_pad((string) $i, 10, '0', STR_PAD_LEFT).",Mahasiswa $i\n";
        }
        $token = $this->preview($csv)->assertOk()->json('token');
        $this->postJson('/api/admin/students/import/commit', ['token' => $token])->assertCreated()->assertJsonPath('created', 25)->assertJsonPath('complete', false);
        $this->postJson('/api/admin/students/import/commit', ['token' => $token])->assertCreated()->assertJsonPath('created', 30)->assertJsonPath('complete', true);
        $this->postJson('/api/admin/students/import/commit', ['token' => $token])->assertCreated()->assertJsonPath('created', 30);
        $this->assertSame(30, User::where('role', 'student')->count());
    }

    public function test_bulk_change_preserves_password_and_attempts_and_only_changes_requested_fields(): void
    {
        $student = $this->student();
        $password = $student->password;
        $exam = Exam::create(['title' => 'History', 'duration_minutes' => 60, 'is_active' => true]);
        $attempt = Attempt::create(['user_id' => $student->id, 'exam_id' => $exam->id, 'started_at' => now(), 'ends_at' => now()->addHour(), 'status' => 'submitted']);
        $this->actingAs($this->admin());
        $this->postJson('/api/admin/students/bulk-update', ['student_ids' => [$student->id], 'versions' => [$student->id => StudentInput::version($student->fresh())], 'class_name' => ' 3   mmb b '])
            ->assertOk()->assertJsonPath('updated', 1);
        $this->assertSame('3 MMB B', $student->fresh()->class_name);
        $this->assertSame(2025, $student->fresh()->admission_year);
        $this->assertSame($password, $student->fresh()->password);
        $this->assertDatabaseHas('attempts', ['id' => $attempt->id, 'user_id' => $student->id]);
    }

    public function test_bulk_change_rejects_admin_ids_and_stale_versions_atomically(): void
    {
        $a = $this->student();
        $b = $this->student(['nrp' => '0123456790']);
        $admin = $this->admin();
        $this->actingAs($admin);
        $this->postJson('/api/admin/students/bulk-update', ['student_ids' => [$a->id, $admin->id], 'versions' => [$a->id => StudentInput::version($a->fresh())], 'admission_year' => 2026])->assertUnprocessable();
        $this->postJson('/api/admin/students/bulk-update', ['student_ids' => [$a->id, $b->id], 'versions' => [$a->id => StudentInput::version($a->fresh()), $b->id => 'stale'], 'admission_year' => 2026])->assertUnprocessable();
        $this->assertSame(2025, $a->fresh()->admission_year);
        $this->assertSame(2025, $b->fresh()->admission_year);
    }

    public function test_student_cannot_access_import_bulk_or_export(): void
    {
        $s = $this->student();
        $this->actingAs($s);
        foreach (['import/preview', 'import/commit', 'bulk-update', 'export'] as $path) {
            $this->postJson('/api/admin/students/'.$path, [])->assertForbidden();
        }
        $this->get('/api/admin/students/template')->assertForbidden();
    }

    public function test_list_versions_can_be_used_for_edit_and_bulk_and_detect_same_second_changes(): void
    {
        $s = $this->student();
        $this->actingAs($this->admin());
        $version = $this->getJson('/api/admin/students')->assertOk()->json('students.0.version');
        $this->postJson("/api/admin/students/{$s->id}", ['nrp' => $s->nrp, 'name' => 'Updated', 'class_name' => '2 MMB A', 'version' => $version])->assertOk();
        $this->postJson("/api/admin/students/{$s->id}", ['nrp' => $s->nrp, 'name' => 'Stale edit', 'version' => $version])->assertUnprocessable();
        $version = $this->getJson('/api/admin/students')->json('students.0.version');
        $this->postJson('/api/admin/students/bulk-update', ['student_ids' => [$s->id], 'versions' => [$s->id => $version], 'admission_year' => 2026])->assertOk();
        $this->assertSame('Updated', $s->fresh()->name);
    }

    public function test_export_uses_text_cells_and_keeps_selection_scope(): void
    {
        $s = $this->student(['name' => '=1+1']);
        $this->student(['nrp' => '0123456790']);
        $this->actingAs($this->admin());
        $response = $this->postJson('/api/admin/students/export', ['student_ids' => [$s->id]])->assertOk();
        $temp = tempnam(sys_get_temp_dir(), 'export-');
        file_put_contents($temp, $response->streamedContent());
        try {
            $book = IOFactory::load($temp);
            $sheet = $book->getSheet(0);
            $this->assertSame('0123456789', $sheet->getCell('A2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
            $this->assertSame(DataType::TYPE_STRING,$sheet->getCell('B2')->getDataType());
            $this->assertSame(2,$sheet->getHighestDataRow());
            $book->disconnectWorksheets();
        } finally {
            unlink($temp);
        }
        $this->get('/api/admin/students/template')->assertOk()->assertDownload('template-mahasiswa.xlsx');
    }
}
