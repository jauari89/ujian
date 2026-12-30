<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\StudentInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class StudentManagementController extends Controller
{
    private const MAX_ROWS = 1000;

    public function preview(Request $request)
    {
        $request->merge(StudentInput::normalize($request->only('class_name', 'admission_year')));
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'admission_year' => ['nullable', 'integer', 'between:1900,2100'],
        ], StudentInput::messages());

        $matrix = $this->readFile($data['file']);
        if (count($matrix) < 2) {
            throw ValidationException::withMessages(['file' => 'File belum berisi mahasiswa. Isi data di bawah baris judul kolom.']);
        }
        $headers = $this->headers(array_shift($matrix));
        if (! in_array('nrp', $headers) || ! in_array('name', $headers)) {
            throw ValidationException::withMessages(['file' => 'Kolom NRP dan nama wajib tersedia. Gunakan template yang disediakan.']);
        }
        if (count(array_filter($headers)) !== count(array_unique(array_filter($headers)))) {
            throw ValidationException::withMessages(['file' => 'Ada judul kolom yang berulang. Gunakan satu kolom untuk setiap jenis data.']);
        }

        $rows = [];
        foreach ($matrix as $index => $values) {
            if (! array_filter($values, fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw ValidationException::withMessages(['file' => 'Maksimal 1.000 mahasiswa per impor. Bagi file menjadi beberapa bagian.']);
            }
            $row = ['nrp' => '', 'name' => '', 'email' => null, 'class_name' => $data['class_name'] ?? null, 'admission_year' => $data['admission_year'] ?? null];
            $errors = [];
            foreach ($headers as $column => $key) {
                if (! $key) {
                    continue;
                }
                $value = trim((string) ($values[$column] ?? ''));
                if (str_starts_with($value, '=')) {
                    $errors[] = 'Gunakan nilai teks/angka biasa, bukan formula spreadsheet.';
                }
                if ($value !== '' || in_array($key, ['nrp', 'name'])) {
                    $row[$key] = $value === '' ? null : $value;
                }
            }
            $rows[] = ['line' => $index + 2, ...StudentInput::normalize($row), 'errors' => $errors];
        }
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'File belum berisi mahasiswa.']);
        }

        $nrps = array_count_values(array_map(fn ($r) => (string) $r['nrp'], $rows));
        $emails = array_count_values(array_filter(array_column($rows, 'email')));
        $existing = User::whereIn('nrp', array_column($rows, 'nrp'))->get()->keyBy('nrp');
        $new = [];
        $summary = ['total' => count($rows), 'new' => 0, 'existing' => 0, 'invalid' => 0];
        foreach ($rows as &$row) {
            $account = $existing->get($row['nrp']);
            if ($account && $account->role === 'student' && $nrps[(string) $row['nrp']] === 1 && ! $row['errors']) {
                $row['status'] = 'existing';
                $row['note'] = 'NRP sudah terdaftar; dilewati tanpa mengubah akun atau password.';
                $summary['existing']++;

                continue;
            }
            $validation = Validator::make($row, StudentInput::rules(), StudentInput::messages());
            $row['errors'] = array_merge($row['errors'], $validation->errors()->all());
            if ($nrps[(string) $row['nrp']] > 1) {
                $row['errors'][] = 'NRP berulang di dalam file.';
            }
            if ($row['email'] && ($emails[$row['email']] ?? 0) > 1) {
                $row['errors'][] = 'Email berulang di dalam file.';
            }
            if ($row['errors']) {
                $row['status'] = 'invalid';
                $summary['invalid']++;
            } else {
                $row['status'] = 'new';
                $row['note'] = 'Akan ditambahkan. Password awal sama dengan NRP.';
                $new[] = array_intersect_key($row, array_flip(['nrp', 'name', 'email', 'class_name', 'admission_year']));
                $summary['new']++;
            }
        }
        unset($row);
        $canCommit = $summary['invalid'] === 0 && $summary['new'] > 0;
        $token = $canCommit ? (string) Str::uuid() : null;
        if ($token) {
            Cache::put('student-import:'.$token, ['admin_id' => $request->user()->id, 'rows' => $new, 'skipped' => $summary['existing'], 'processed' => 0], now()->addMinutes(15));
        }

        return response()->json(['rows' => $rows, 'summary' => $summary, 'token' => $token, 'can_commit' => $canCommit, 'expires_in_minutes' => 15]);
    }

    public function commit(Request $request)
    {
        $data = $request->validate(['token' => ['required', 'uuid']]);
        $key = 'student-import:'.$data['token'];

        return Cache::lock($key.':lock', 60)->block(5, function () use ($request, $key) {
            $preview = Cache::get($key);
            if (! $preview || $preview['admin_id'] !== $request->user()->id) {
                throw ValidationException::withMessages(['file' => 'Pratinjau kedaluwarsa atau sudah digunakan. Unggah file dan periksa ulang.']);
            }
            // Bcrypt cost 12 makes a large file exceed the web request time limit.
            // Commit at most 25 accounts per call; preserve progress for retries.
            if ($preview['processed'] === 0) {
                foreach ($preview['rows'] as $row) {
                    Validator::make($row, StudentInput::rules(), StudentInput::messages())->validate();
                }
            }
            $batch = array_slice($preview['rows'], $preview['processed'], 25);
            DB::transaction(function () use ($batch) {
                foreach ($batch as $row) {
                    Validator::make($row, StudentInput::rules(), StudentInput::messages())->validate();
                    User::create([...$row, 'role' => 'student', 'password' => $row['nrp']]);
                }
            });
            $preview['processed'] += count($batch);
            Cache::put($key, $preview, now()->addMinutes(15));
            $complete = $preview['processed'] === count($preview['rows']);

            return response()->json(['message' => $preview['processed'].' mahasiswa ditambahkan; '.$preview['skipped'].' NRP lama dilewati.', 'created' => $preview['processed'], 'processed' => $preview['processed'], 'total' => count($preview['rows']), 'complete' => $complete, 'skipped' => $preview['skipped']], 201);
        });
    }

    public function bulkUpdate(Request $request)
    {
        $request->merge(StudentInput::normalize($request->only('class_name', 'admission_year')));
        $data = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'student_ids.*' => ['required', 'integer', 'distinct', Rule::exists('users', 'id')->where('role', 'student')],
            'class_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'admission_year' => ['sometimes', 'nullable', 'integer', 'between:1900,2100'],
            'versions' => ['required', 'array'],
            'versions.*' => ['nullable', 'string'],
        ], StudentInput::messages());
        $changes = array_intersect_key($data, array_flip(['class_name', 'admission_year']));
        if (! $changes) {
            throw ValidationException::withMessages(['students' => 'Pilih kelas atau angkatan yang ingin diubah.']);
        }

        DB::transaction(function () use ($data, $changes) {
            $students = User::where('role', 'student')->whereIn('id', $data['student_ids'])->lockForUpdate()->get();
            if ($students->count() !== count($data['student_ids'])) {
                throw ValidationException::withMessages(['students' => 'Daftar mahasiswa berubah. Muat ulang sebelum melanjutkan.']);
            }
            foreach ($students as $student) {
                if (! array_key_exists($student->id, $data['versions']) || $data['versions'][$student->id] !== StudentInput::version($student)) {
                    throw ValidationException::withMessages(['students' => 'Data mahasiswa berubah sejak daftar dimuat. Muat ulang dan periksa lagi.']);
                }
            }
            foreach ($students as $student) {
                $student->update($changes);
            }
        });

        return response()->json(['message' => count($data['student_ids']).' mahasiswa diperbarui. Password dan riwayat ujian tetap tersimpan.', 'updated' => count($data['student_ids'])]);
    }

    public function template()
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Mahasiswa');
        $sheet->fromArray(['nrp', 'nama', 'kelas', 'angkatan', 'email'], null, 'A1');
        $sheet->getStyle('A2:A1001')->getNumberFormat()->setFormatCode('@');
        $sheet->getStyle('D2:D1001')->getNumberFormat()->setFormatCode('@');
        foreach (['A' => 18, 'B' => 32, 'C' => 20, 'D' => 16, 'E' => 35] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->freezePane('A2');
        $sheet->getStyle('A1:E1')->getFont()->setBold(true);
        $guide = $book->createSheet()->setTitle('Panduan');
        $guide->fromArray([
            ['NRP wajib tepat 10 digit. Kolom NRP sudah berformat teks untuk menjaga nol di depan.'],
            ['Nama wajib diisi. Email, kelas, dan angkatan boleh kosong.'],
            ['Isi kelas tanpa tahun, misalnya 1 MMB B atau TRM. Kolom angkatan menerima 2026/2027 atau tahun awal 2026.'],
            ['Password awal mahasiswa baru sama dengan NRP. NRP terdaftar dilewati, bukan diperbarui.'],
            ['Maksimal 1.000 mahasiswa / 5 MB. Periksa pratinjau sebelum menyimpan.'],
            ['Jangan gunakan formula. CSV mendukung pemisah koma, titik koma, atau tab.'],
        ]);
        $guide->getColumnDimension('A')->setWidth(110);
        $book->setActiveSheetIndex(0);

        return $this->download($book, 'template-mahasiswa.xlsx');
    }

    public function export(Request $request)
    {
        $data = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'student_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->where('role', 'student')],
        ]);
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Mahasiswa');
        $sheet->fromArray(['nrp', 'nama', 'kelas', 'angkatan', 'email', 'status_login', 'jumlah_ujian'], null, 'A1');
        $students = User::where('role', 'student')->whereIn('id', $data['student_ids'])->withCount('attempts')->orderBy('class_name')->orderBy('nrp')->get();
        foreach ($students as $index => $student) {
            $line = $index + 2;
            foreach ([$student->nrp, $student->name, $student->class_name, $student->admission_year_label ?? '', $student->email, $student->first_login_at ? 'Sudah login' : 'Belum login', (string) $student->attempts_count] as $column => $value) {
                $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($column + 1).$line, (string) $value, DataType::TYPE_STRING);
            }
        }
        foreach (range('A', 'G') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
        $sheet->getStyle('A1:G1')->getFont()->setBold(true);

        return $this->download($book, 'mahasiswa-'.now()->format('Ymd-His').'.xlsx');
    }

    private function download(Spreadsheet $book, string $name)
    {
        return response()->streamDownload(function () use ($book) {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function headers(array $row): array
    {
        $aliases = ['nrp' => 'nrp', 'nim' => 'nrp', 'nama' => 'name', 'name' => 'name', 'nama_lengkap' => 'name', 'nama_mahasiswa' => 'name', 'kelas' => 'class_name', 'class_name' => 'class_name', 'class' => 'class_name', 'angkatan' => 'admission_year', 'tahun_angkatan' => 'admission_year', 'tahun_masuk' => 'admission_year', 'admission_year' => 'admission_year', 'email' => 'email'];

        return array_map(function ($value) use ($aliases) {
            $key = preg_replace('/[\s-]+/u', '_', mb_strtolower(trim(ltrim((string) $value, "\xEF\xBB\xBF"))));

            return $aliases[$key] ?? null;
        }, $row);
    }

    private function readFile($file): array
    {
        if (in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt'])) {
            $handle = fopen($file->getRealPath(), 'r');
            try {
                $first = fgets($handle) ?: '';
                $delimiter = ',';
                $count = 0;
                foreach ([',', ';', "\t"] as $candidate) {
                    $columns = count(str_getcsv($first, $candidate, '"', ''));
                    if ($columns > $count) {
                        $delimiter = $candidate;
                        $count = $columns;
                    }
                }
                rewind($handle);
                $rows = [];
                while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                    $rows[] = $row;
                    if (count($rows) > self::MAX_ROWS + 1) {
                        throw ValidationException::withMessages(['file' => 'Maksimal 1.000 mahasiswa per impor.']);
                    }
                }

                return $rows;
            } finally {
                fclose($handle);
            }
        }
        try {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $info = $reader->listWorksheetInfo($file->getRealPath());
            if (($info[0]['totalRows'] ?? 0) > self::MAX_ROWS + 1 || ($info[0]['totalColumns'] ?? 0) > 30) {
                throw ValidationException::withMessages(['file' => 'Maksimal 1.000 mahasiswa dan 30 kolom per lembar.']);
            }
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly($info[0]['worksheetName']);
            $reader->setReadFilter(new class implements IReadFilter
            {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= 1001 && Coordinate::columnIndexFromString($columnAddress) <= 30;
                }
            });
            $book = $reader->load($file->getRealPath());
            try {
                return $book->getSheet(0)->toArray(null, false, false, false);
            } finally {
                $book->disconnectWorksheets();
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak dapat dibaca. Gunakan file .xlsx, .xls, atau CSV yang valid.']);
        }
    }
}
