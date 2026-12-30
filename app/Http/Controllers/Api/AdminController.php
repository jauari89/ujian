<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamPackage;
use App\Models\GradeScale;
use App\Models\Question;
use App\Models\User;
use App\Support\StudentInput;
use App\Support\ExamRandomizer;
use App\Support\AcademicYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AdminController extends Controller
{
    public function importQuestions(Request $request)
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:json,txt'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'course_name' => ['nullable', 'string', 'max:255'],
            'class_name' => ['nullable', 'string', 'max:100'],
        ]);

        $payload = json_decode(file_get_contents($data['file']->getRealPath()), true);
        if (! is_array($payload)) {
            return response()->json(['message' => 'File JSON tidak valid.'], 422);
        }

        validator($payload, [
            'course_name' => ['nullable', 'string', 'max:255'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'exam_title' => ['required', 'string', 'max:255'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:300'],
            'questions' => ['required', 'array', 'min:1'],
            'questions.*.week' => ['nullable', 'integer', 'min:1', 'max:16'],
            'questions.*.class_name' => ['nullable', 'string', 'max:100'],
            'questions.*.question_type' => ['nullable', Rule::in(['multiple_choice', 'true_false', 'hots'])],
            'questions.*.level' => ['nullable', 'string', 'max:30'],
            'questions.*.question_text' => ['required', 'string'],
            'questions.*.image_url' => ['nullable', 'string'],
            'questions.*.option_a' => ['nullable', 'string'],
            'questions.*.option_b' => ['nullable', 'string'],
            'questions.*.option_c' => ['nullable', 'string'],
            'questions.*.option_d' => ['nullable', 'string'],
            'questions.*.option_e' => ['nullable', 'string'],
            'questions.*.correct_option' => ['nullable', Rule::in(['a', 'b', 'c', 'd', 'e'])],
            'questions.*.correct_options' => ['nullable', 'array'],
            'questions.*.correct_options.a' => ['nullable', 'boolean'],
            'questions.*.correct_options.b' => ['nullable', 'boolean'],
            'questions.*.correct_options.c' => ['nullable', 'boolean'],
            'questions.*.correct_options.d' => ['nullable', 'boolean'],
            'questions.*.explanation' => ['nullable', 'string'],
        ])->validate();

        $exam = DB::transaction(function () use ($data, $payload) {
            $course = $this->resolveCourse(
                $data['course_id'] ?? null,
                $data['course_name'] ?? $payload['course_name'] ?? $payload['mata_kuliah'] ?? null,
                $payload['exam_title']
            );

            $exam = Exam::updateOrCreate(
                [
                    'course_id' => $course?->id,
                    'title' => $payload['exam_title'],
                ],
                [
                    'duration_minutes' => $payload['duration_minutes'],
                    'is_active' => true,
                ]
            );

            $defaultClassName = $this->normalizeClassName($data['class_name'] ?? $payload['class_name'] ?? null);
            foreach ($payload['questions'] as $question) {
                if (! array_key_exists('class_name', $question)) {
                    $question['class_name'] = $defaultClassName;
                }
                $questionData = $this->normalizedQuestionData($question);
                Question::updateOrCreate(
                    [
                        'exam_id' => $exam->id,
                        'class_name' => $questionData['class_name'],
                        'question_text' => $question['question_text'],
                    ],
                    $questionData
                );
            }

            ExamPackage::ensureDefaultPackagesForExam($exam);

            return $exam;
        });

        return response()->json([
            'message' => 'Import soal berhasil.',
            'exam' => $exam->load('course:id,name,slug'),
            'question_count' => $exam->questions()->count(),
        ]);
    }

    public function attempts()
    {
        return response()->json([
            'attempts' => Attempt::query()
                // Hanya attempt yang benar-benar punya jawaban perlu koreksi manual
                // (esai HOTS / tugas PDF). Tanpa filter ini, paginate ambil 50 id
                // tertinggi dari SEMUA attempt → ujian lama (mis. UAS Desain Web A,
                // id 98–126) terdorong keluar window dan tidak pernah muncul.
                ->whereHas('answers', fn ($answers) => $answers
                    ->whereHas('question', fn ($question) => $question->whereIn('question_type', ['file_upload', 'hots'])))
                ->with([
                    'latestLocation',
                    'latestLocatedPoint',
                    'user:id,nrp,name,email,class_name',
                    'exam:id,course_id,title',
                    'exam.course:id,name,slug',
                    'package:id,name,code',
                    'answers' => fn ($answers) => $answers
                        ->whereHas('question', fn ($question) => $question->whereIn('question_type', ['file_upload', 'hots']))
                        ->with('question:id,question_type,question_text,week,image_url'),
                ])
                ->latest('id')
                ->paginate(300),
        ]);
    }

    /**
     * Jawaban yang perlu koreksi manual pada satu attempt (esai HOTS + tugas PDF),
     * untuk dinilai dosen.
     */
    public function attemptAnswers(Attempt $attempt)
    {
        $attempt->load([
            'user:id,nrp,name,class_name',
            'exam:id,title',
            'answers' => fn ($answers) => $answers
                ->whereHas('question', fn ($question) => $question->where('question_type', 'file_upload'))
                ->with('question:id,question_type,question_text,week,image_url'),
        ]);

        return response()->json(['attempt' => $attempt]);
    }

    public function attemptLocations(Attempt $attempt)
    {
        return response()->json([
            'attempt_id' => $attempt->id,
            'location' => $attempt->locationSummary(),
            'locations' => $attempt->locations()->latest('id')->limit(500)->get(),
        ]);
    }

    public function downloadAnswerFile(AttemptAnswer $answer)
    {
        abort_unless($answer->file_path && Storage::disk('local')->exists($answer->file_path), 404, 'Berkas tidak ditemukan.');

        return Storage::disk('local')->download($answer->file_path, $answer->file_original_name ?: 'tugas.pdf');
    }

    public function gradeAnswer(Request $request, AttemptAnswer $answer)
    {
        $data = $request->validate([
            'manual_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'manual_feedback' => ['nullable', 'string', 'max:5000'],
        ]);

        $answer->update([
            'manual_score' => $data['manual_score'] ?? null,
            'manual_feedback' => $data['manual_feedback'] ?? null,
            'graded_at' => now(),
        ]);

        $this->recomputeManualGrade($answer->attempt);

        return response()->json([
            'message' => 'Nilai tersimpan.',
            'answer' => $answer->fresh(),
        ]);
    }

    /**
     * Hitung ulang nilai akhir attempt secara GABUNGAN: PG/TF otomatis +
     * HOTS/tugas manual (lihat Attempt::combinedScore), lalu petakan ke skala
     * grade mata kuliah. Dipanggil tiap dosen menyimpan nilai manual.
     */
    private function recomputeManualGrade(Attempt $attempt): void
    {
        $attempt->loadMissing('answers', 'exam.course');

        [$earned, $total, $percentage] = $attempt->combinedScore();

        if ($total === 0) {
            return;
        }

        $grade = $this->gradeForCourse($attempt->exam?->course, $percentage);

        $attempt->update([
            'score' => (int) round($earned),
            'total_questions' => $total,
            'percentage' => $percentage,
            'letter_grade' => $grade?->letter_grade,
            'numeric_grade' => $grade?->numeric_grade,
            'grade_category' => $grade?->category,
        ]);
    }

    private function gradeForCourse(?Course $course, float $percentage): ?GradeScale
    {
        if (! $course) {
            return null;
        }

        if (! $course->gradeScales()->exists()) {
            GradeScale::ensureDefaultsForCourse($course);
        }

        return GradeScale::where('course_id', $course->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->first(fn (GradeScale $scale) => $scale->contains($percentage));
    }

    public function exams()
    {
        return response()->json([
            'exams' => Exam::with('course:id,name,slug')
                ->withCount(['questions', 'attempts'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get()
                ->map(fn (Exam $exam) => $this->examPayload($exam))
                ->values(),
            'courses' => Course::where('is_active', true)->orderBy('name')->get(['id', 'name', 'slug']),
            'classes' => $this->classOptions(),
            'class_labels' => $this->classLabels(),
        ]);
    }

    public function storeExam(Request $request)
    {
        $data = $this->examData($request);
        $selection = $this->questionSelectionData($request, $data);
        $data['randomize_per_student'] = $request->boolean('randomize_per_student') && array_sum($selection) > 0;
        $data['question_selection'] = $data['randomize_per_student'] ? $selection : null;
        $sourceExamId = $request->integer('source_exam_id') ?: null;

        $copiedCount = 0;
        $exam = DB::transaction(function () use ($data, $selection, $sourceExamId, &$copiedCount) {
            $exam = Exam::create($data);
            $copiedCount = $this->copyQuestionsFromBank($exam, $selection, $sourceExamId);
            ExamPackage::ensureDefaultPackagesForExam($exam);

            return $exam;
        });

        return response()->json([
            'message' => $exam->randomize_per_student
                ? 'Ujian berhasil dibuat: '.array_sum($selection)." soal per mahasiswa dari {$copiedCount} soal kumpulan."
                : ($copiedCount > 0 ? "Ujian berhasil dibuat dengan {$copiedCount} soal dari bank." : 'Ujian berhasil dibuat.'),
            'exam' => $this->examPayload($exam->fresh(['course'])->loadCount(['questions', 'attempts'])),
        ], 201);
    }

    public function updateExamSettings(Request $request, Exam $exam)
    {
        $data = $this->examData($request, $exam);

        $exam->update($data);

        return response()->json([
            'message' => $exam->is_active ? 'Ujian dibuka.' : 'Ujian ditutup.',
            'exam' => $this->examPayload($exam->fresh(['course'])->loadCount(['questions', 'attempts'])),
        ]);
    }

    public function destroyExam(Exam $exam)
    {
        if ($exam->attempts()->exists()) {
            return response()->json([
                'message' => 'Ujian sudah memiliki attempt mahasiswa. Reset attempt terlebih dahulu sebelum menghapus ujian ini.',
            ], 422);
        }

        DB::transaction(function () use ($exam) {
            $exam->packages()->delete();
            $exam->questions()->delete();
            $exam->delete();
        });

        return response()->json(['message' => 'Ujian berhasil dihapus.']);
    }

    public function resetExamAttempts(Request $request, Exam $exam)
    {
        $data = $request->validate([
            'class_name' => ['nullable', 'string', 'max:100'],
        ]);

        $query = Attempt::where('exam_id', $exam->id)
            ->when($data['class_name'] ?? null, fn ($query, $className) => $query->whereHas('user', fn ($user) => $user->where('class_name', $className)));

        $deleted = $query->count();
        $query->delete();

        return response()->json([
            'message' => $deleted.' attempt ujian berhasil direset.',
            'deleted_attempts' => $deleted,
            'exam' => $this->examPayload($exam->fresh(['course'])->loadCount(['questions', 'attempts'])),
        ]);
    }

    public function report(Request $request)
    {
        $filters = $request->validate([
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'exam_id' => ['nullable', 'integer', 'exists:exams,id'],
            'class_name' => ['nullable', 'string', 'max:100'],
        ]);

        $attempts = $this->reportAttempts($filters);
        $scoredAttempts = $attempts->filter(fn (Attempt $attempt) => $attempt->submitted_at !== null);
        $eligibleStudents = User::where('role', 'student')
            ->when($filters['class_name'] ?? null, fn ($query, $className) => $query->where('class_name', $className))
            ->count();

        $reportExam = $this->reportExam($filters);
        $questionAnalysis = $reportExam
            ? $this->questionAnalysis($reportExam, $scoredAttempts->where('exam_id', $reportExam->id)->pluck('id')->all(), $filters['class_name'] ?? null)
            : [];

        $notAttempted = $this->notAttemptedStudents($filters, $attempts);

        return response()->json([
            'filters' => $filters,
            'meta' => [
                'courses' => Course::orderBy('name')->get(['id', 'name', 'slug']),
                'exams' => Exam::with('course:id,name,slug')->orderBy('title')->get(['id', 'course_id', 'title']),
                'classes' => $this->classOptions(),
                'class_labels' => $this->classLabels(),
            ],
            'summary' => [
                'eligible_students' => $eligibleStudents,
                'attempts_total' => $attempts->count(),
                'scored_total' => $scoredAttempts->count(),
                'in_progress_total' => $attempts->where('status', 'in_progress')->count(),
                'submitted_total' => $attempts->where('status', 'submitted')->count(),
                'expired_total' => $attempts->where('status', 'expired')->count(),
                'average_percentage' => round((float) ($scoredAttempts->avg('percentage') ?? 0), 2),
                'highest_percentage' => round((float) ($scoredAttempts->max('percentage') ?? 0), 2),
                'lowest_percentage' => round((float) ($scoredAttempts->min('percentage') ?? 0), 2),
                'completion_rate' => $eligibleStudents > 0
                    ? round(($scoredAttempts->count() / $eligibleStudents) * 100, 2)
                    : 0,
            ],
            'grade_distribution' => $this->distribution($scoredAttempts, 'letter_grade'),
            'package_distribution' => $attempts
                ->groupBy(fn (Attempt $attempt) => $attempt->package?->code ?? '-')
                ->map(fn ($items, $key) => ['label' => $key, 'total' => $items->count()])
                ->values(),
            'student_results' => $attempts->map(fn (Attempt $attempt) => [
                'id' => $attempt->id,
                'student' => [
                    'nrp' => $attempt->user?->nrp,
                    'name' => $attempt->user?->name,
                    'class_name' => $attempt->user?->class_name,
                    'admission_year' => $attempt->user?->admission_year,
                    'admission_year_label' => $attempt->user?->admission_year_label,
                    'class_label' => $attempt->user?->class_label,
                ],
                'course' => $attempt->exam?->course?->name,
                'exam' => $attempt->exam?->title,
                'package' => $attempt->package?->code,
                'shuffle_pattern' => $attempt->shuffle_pattern,
                'status' => $attempt->status,
                'score' => $attempt->score,
                'total_questions' => $attempt->total_questions,
                'percentage' => $attempt->percentage,
                'category_scores' => $this->categoryScores($attempt),
                'letter_grade' => $attempt->letter_grade,
                'proctor_warnings' => $attempt->proctor_warnings,
                'proctor_violation' => $attempt->proctor_violation,
                'started_at' => $attempt->started_at,
                'submitted_at' => $attempt->submitted_at,
                'location' => $attempt->locationSummary(),
            ])->values(),
            'question_analysis_exam' => $reportExam?->load('course:id,name,slug'),
            'question_analysis' => $questionAnalysis,
            'not_attempted' => $notAttempted->map(fn (User $student) => [
                'id' => $student->id,
                'nrp' => $student->nrp,
                'name' => $student->name,
                'class_name' => $student->class_name,
                'admission_year' => $student->admission_year,
                'admission_year_label' => $student->admission_year_label,
                'class_label' => $student->class_label,
                'first_login_at' => $student->first_login_at,
                'has_logged_in' => $student->first_login_at !== null,
            ])->values(),
        ]);
    }

    public function exportReport(Request $request)
    {
        $filters = $request->validate([
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'exam_id' => ['nullable', 'integer', 'exists:exams,id'],
            'class_name' => ['nullable', 'string', 'max:100'],
        ]);

        $attempts = $this->reportAttempts($filters);
        $scoredAttempts = $attempts->filter(fn (Attempt $attempt) => $attempt->submitted_at !== null);
        $eligibleStudents = User::where('role', 'student')
            ->when($filters['class_name'] ?? null, fn ($query, $className) => $query->where('class_name', $className))
            ->count();

        $reportExam = $this->reportExam($filters);
        $questionAnalysis = $reportExam
            ? $this->questionAnalysis($reportExam, $scoredAttempts->where('exam_id', $reportExam->id)->pluck('id')->all(), $filters['class_name'] ?? null)
            : [];
        $notAttempted = $this->notAttemptedStudents($filters, $attempts);

        $courseName = ($filters['course_id'] ?? null) ? Course::find($filters['course_id'])?->name : null;
        $examTitle = ($filters['exam_id'] ?? null) ? Exam::find($filters['exam_id'])?->title : null;

        $spreadsheet = new Spreadsheet();

        $writeTable = function (Worksheet $sheet, array $headers, array $rows, array $wideColumns = []): void {
            $sheet->fromArray($headers, null, 'A1');
            if ($rows !== []) {
                $sheet->fromArray($rows, null, 'A2');
            }
            $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
            $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter('A1:'.$lastColumn.(count($rows) + 1));
            foreach (range(1, count($headers)) as $index) {
                $column = Coordinate::stringFromColumnIndex($index);
                if (in_array($index, $wideColumns, true)) {
                    $sheet->getColumnDimension($column)->setWidth(60);
                } else {
                    $sheet->getColumnDimension($column)->setAutoSize(true);
                }
            }
        };

        // Sheet Ringkasan
        $summarySheet = $spreadsheet->getActiveSheet();
        $summarySheet->setTitle('Ringkasan');
        $summaryRows = [
            ['Laporan Hasil Ujian'],
            ['Diekspor pada', now()->format('d-m-Y H:i').' WIB'],
            ['Mata kuliah', $courseName ?? 'Semua mata kuliah'],
            ['Ujian', $examTitle ?? 'Semua ujian'],
            ['Kelas', $this->classLabels()->get($filters['class_name'] ?? '') ?? (($filters['class_name'] ?? null) ?: 'Semua kelas')],
            [''],
            ['Mahasiswa terdaftar', $eligibleStudents],
            ['Total attempt', $attempts->count()],
            ['Sudah dinilai', $scoredAttempts->count()],
            ['Sedang berlangsung', $attempts->where('status', 'in_progress')->count()],
            ['Submitted', $attempts->where('status', 'submitted')->count()],
            ['Expired', $attempts->where('status', 'expired')->count()],
            ['Rata-rata nilai', round((float) ($scoredAttempts->avg('percentage') ?? 0), 2)],
            ['Nilai tertinggi', round((float) ($scoredAttempts->max('percentage') ?? 0), 2)],
            ['Nilai terendah', round((float) ($scoredAttempts->min('percentage') ?? 0), 2)],
            [''],
            ['Distribusi Grade', 'Jumlah'],
        ];
        foreach ($this->distribution($scoredAttempts, 'letter_grade') as $item) {
            $summaryRows[] = [$item['label'], $item['total']];
        }
        $summaryRows[] = [''];
        $summaryRows[] = ['Distribusi Paket', 'Jumlah'];
        $packageDistribution = $attempts
            ->groupBy(fn (Attempt $attempt) => $attempt->package?->code ?? '-')
            ->map(fn ($items, $key) => ['label' => $key, 'total' => $items->count()])
            ->values();
        foreach ($packageDistribution as $item) {
            $summaryRows[] = [$item['label'], $item['total']];
        }
        $summarySheet->fromArray($summaryRows);
        $summarySheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $summarySheet->getColumnDimension('A')->setWidth(26);
        $summarySheet->getColumnDimension('B')->setWidth(34);

        // Sheet Hasil Mahasiswa (kolom sama dengan tabel di halaman Report)
        $resultRows = $attempts->values()->map(function (Attempt $attempt, int $index) {
            $scores = $this->categoryScores($attempt);
            $location = $attempt->locationSummary();

            return [
                $index + 1,
                $attempt->user?->name,
                $attempt->user?->nrp,
                $attempt->user?->class_label,
                $attempt->exam?->course?->name,
                $attempt->exam?->title,
                $attempt->package?->code,
                $attempt->shuffle_pattern,
                $attempt->status,
                $attempt->started_at?->format('d-m-Y H:i'),
                $attempt->submitted_at?->format('d-m-Y H:i'),
                $attempt->score,
                $scores['multiple_choice']['percentage'],
                $scores['true_false']['percentage'],
                $scores['manual']['percentage'],
                $attempt->percentage,
                $attempt->letter_grade,
                $attempt->proctor_warnings,
                $attempt->proctor_violation ? 'Ya' : '',
                $location['status'],
                $location['latitude'],
                $location['longitude'],
                $location['accuracy_m'],
                $location['coordinates_recorded_at']?->format('d-m-Y H:i:s'),
            ];
        })->all();
        $writeTable(
            $spreadsheet->createSheet()->setTitle('Hasil Mahasiswa'),
            ['No', 'Nama', 'NRP', 'Kelas', 'Mata Kuliah', 'Ujian', 'Paket', 'Pola', 'Status', 'Waktu Mulai', 'Waktu Selesai', 'Skor', 'Pilihan Ganda (%)', 'T-F (%)', 'HOTS-Tugas (%)', 'Nilai (%)', 'Grade', 'Warning', 'Proctor', 'Status Lokasi', 'Latitude', 'Longitude', 'Akurasi (m)', 'Waktu Koordinat'],
            $resultRows
        );

        // Sheet Analisa Butir (hanya kalau ada ujian terpilih, sama spt tab di web)
        if ($questionAnalysis !== []) {
            $analysisRows = collect($questionAnalysis)->map(fn ($question) => [
                $question['number'],
                $question['week'],
                $question['question_type'],
                $question['question_text'],
                $question['answered_total'],
                $question['correct_total'],
                $question['wrong_total'],
                $question['unanswered_total'],
                $question['correct_rate'],
            ])->all();
            $writeTable(
                $spreadsheet->createSheet()->setTitle('Analisa Butir'),
                ['No', 'Minggu', 'Jenis', 'Soal', 'Dijawab', 'Benar', 'Salah', 'Kosong', 'Akurasi (%)'],
                $analysisRows,
                [4]
            );
        }

        // Sheet Belum Mengerjakan
        $notAttemptedRows = $notAttempted->values()->map(fn (User $student, int $index) => [
            $index + 1,
            $student->nrp,
            $student->name,
            $student->class_label,
            $student->first_login_at !== null ? 'Ya' : 'Belum',
        ])->all();
        $writeTable(
            $spreadsheet->createSheet()->setTitle('Belum Mengerjakan'),
            ['No', 'NRP', 'Nama', 'Kelas', 'Sudah Login'],
            $notAttemptedRows
        );

        $spreadsheet->setActiveSheetIndex(0);

        $nameParts = array_filter([
            'hasil-ujian',
            $examTitle ? Str::slug($examTitle) : ($courseName ? Str::slug($courseName) : null),
            ($filters['class_name'] ?? null) ? Str::slug($filters['class_name']) : null,
            now()->format('Ymd-Hi'),
        ]);
        $filename = implode('_', $nameParts).'.xlsx';

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(
            fn () => $writer->save('php://output'),
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    private function reportAttempts(array $filters)
    {
        return Attempt::with([
            'latestLocation',
            'latestLocatedPoint',
            'user:id,nrp,name,email,class_name,admission_year',
            'exam:id,course_id,title',
            'exam.course:id,name,slug',
            'package:id,name,code',
            'answers.question:id,question_type,option_a,option_b,option_c,option_d',
        ])
            ->when($filters['exam_id'] ?? null, fn ($query, $examId) => $query->where('exam_id', $examId))
            ->when($filters['course_id'] ?? null, fn ($query, $courseId) => $query->whereHas('exam', fn ($exam) => $exam->where('course_id', $courseId)))
            ->when($filters['class_name'] ?? null, fn ($query, $className) => $query->whereHas('user', fn ($user) => $user->where('class_name', $className)))
            ->latest('id')
            ->get();
    }

    // Mahasiswa yang belum mengerjakan: tidak punya attempt sesuai filter aktif
    // (per-ujian jika exam dipilih, per-mata-kuliah jika course dipilih, atau global).
    private function notAttemptedStudents(array $filters, $attempts)
    {
        return User::where('role', 'student')
            ->when($filters['class_name'] ?? null, fn ($query, $className) => $query->where('class_name', $className))
            ->whereNotIn('id', $attempts->pluck('user_id')->unique()->all())
            ->orderBy('class_name')
            ->orderBy('name')
            ->get(['id', 'nrp', 'name', 'class_name', 'admission_year', 'first_login_at']);
    }

    public function courses()
    {
        return response()->json([
            'courses' => Course::withCount('exams')
                ->with(['gradeScales' => fn ($query) => $query->orderBy('sort_order')])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function masterData()
    {
        $courses = Course::withCount(['exams', 'gradeScales'])
            ->orderBy('name')
            ->get();
        $exams = Exam::with('course:id,name,slug')
            ->withCount(['questions', 'attempts', 'packages'])
            ->orderBy('title')
            ->get();
        $students = User::where('role', 'student')
            ->orderByRaw('class_name is null')
            ->orderBy('class_name')
            ->orderBy('nrp')
            ->get(['id', 'nrp', 'name', 'email', 'class_name', 'admission_year', 'created_at']);
        $classes = $students
            ->groupBy(fn (User $student) => json_encode([$student->class_name, $student->admission_year]))
            ->map(fn ($items) => [
                'name' => $items->first()->class_name ?: 'Belum ada kelas',
                'admission_year' => $items->first()->admission_year,
                'admission_year_label' => $items->first()->admission_year_label,
                'label' => $items->first()->class_label === '-' ? 'Belum ada kelas' : $items->first()->class_label,
                'student_count' => $items->count(),
            ])
            ->sortBy('label')
            ->values();

        return response()->json([
            'summary' => [
                'courses' => $courses->count(),
                'exams' => $exams->count(),
                'questions' => Question::count(),
                'students' => $students->count(),
                'classes' => $classes->count(),
                'attempts' => Attempt::count(),
                'packages' => ExamPackage::count(),
            ],
            'courses' => $courses->map(fn (Course $course) => [
                'id' => $course->id,
                'name' => $course->name,
                'slug' => $course->slug,
                'is_active' => $course->is_active,
                'exams_count' => $course->exams_count,
                'grade_scales_count' => $course->grade_scales_count,
            ])->values(),
            'exams' => $exams->map(fn (Exam $exam) => [
                ...$this->examPayload($exam),
                'packages_count' => $exam->packages_count,
            ])->values(),
            'classes' => $classes,
            'students' => $students->map(fn (User $student) => [
                'id' => $student->id,
                'nrp' => $student->nrp,
                'name' => $student->name,
                'email' => $student->email,
                'class_name' => $student->class_name,
                'admission_year' => $student->admission_year,
                'admission_year_label' => $student->admission_year_label,
                'class_label' => $student->class_label,
                'created_at' => $student->created_at,
            ])->values(),
        ]);
    }

    public function students()
    {
        $students = User::where('role', 'student')
            ->withCount('attempts')
            ->orderByRaw('class_name is null')
            ->orderBy('class_name')
            ->orderBy('nrp')
            ->get(['id', 'nrp', 'name', 'email', 'class_name', 'admission_year', 'first_login_at', 'created_at', 'updated_at']);

        return response()->json([
            'students' => $students->map(fn (User $student) => $this->studentPayload($student))->values(),
            'classes' => $this->classOptions(),
            'class_labels' => $this->classLabels(),
        ]);
    }

    public function storeStudent(Request $request)
    {
        $request->merge(StudentInput::normalize($request->only('nrp', 'name', 'email', 'class_name', 'admission_year')));
        $data = $request->validate(StudentInput::rules(), StudentInput::messages());

        // password di-cast 'hashed' di model, jadi assign nilai mentah.
        // Default password = NRP (konvensi aplikasi).
        $student = User::create([
            'nrp' => $data['nrp'],
            'name' => $data['name'],
            'email' => $data['email'] ?? null,
            'class_name' => $data['class_name'] ?? null,
            'admission_year' => $data['admission_year'] ?? null,
            'role' => 'student',
            'password' => $data['password'] ?? $data['nrp'],
        ]);

        return response()->json([
            'message' => 'Mahasiswa berhasil ditambahkan.',
            'student' => $this->studentPayload($student->loadCount('attempts')),
        ], 201);
    }

    public function updateStudent(Request $request, User $student)
    {
        $this->ensureStudent($student);

        $request->merge(StudentInput::normalize($request->only('nrp', 'name', 'email', 'class_name', 'admission_year')));
        $data = $request->validate([...StudentInput::rules($student->id), 'version' => ['sometimes', 'nullable', 'string']], StudentInput::messages());
        if (array_key_exists('version', $data) && $data['version'] !== StudentInput::version($student)) {
            throw ValidationException::withMessages(['student' => 'Data mahasiswa berubah. Muat ulang sebelum menyimpan.']);
        }

        $student->fill([
            'nrp' => $data['nrp'],
            'name' => $data['name'],
            'email' => $data['email'] ?? null,
            'class_name' => $data['class_name'] ?? null,
        ]);

        if (array_key_exists('admission_year', $data)) {
            $student->admission_year = $data['admission_year'];
        }

        // Password hanya diubah bila admin mengisi field-nya (kosong = tetap).
        if (! empty($data['password'])) {
            $student->password = $data['password'];
        }

        $student->save();

        return response()->json([
            'message' => 'Mahasiswa berhasil diperbarui.',
            'student' => $this->studentPayload($student->fresh()->loadCount('attempts')),
        ]);
    }

    public function destroyStudent(User $student)
    {
        $this->ensureStudent($student);

        if ($student->attempts()->exists()) {
            return response()->json([
                'message' => 'Mahasiswa sudah memiliki attempt ujian. Reset/hapus attempt-nya dahulu sebelum menghapus akun ini.',
            ], 422);
        }

        $student->delete();

        return response()->json(['message' => 'Mahasiswa berhasil dihapus.']);
    }

    private function ensureStudent(User $student): void
    {
        if ($student->role !== 'student') {
            throw ValidationException::withMessages([
                'student' => 'Akun ini bukan mahasiswa sehingga tidak bisa dikelola di sini.',
            ]);
        }
    }

    private function studentPayload(User $student): array
    {
        return [
            'id' => $student->id,
            'nrp' => $student->nrp,
            'name' => $student->name,
            'email' => $student->email,
            'class_name' => $student->class_name,
            'admission_year' => $student->admission_year,
            'admission_year_label' => $student->admission_year_label,
            'class_label' => $student->class_label,
            'attempts_count' => $student->attempts_count ?? $student->attempts()->count(),
            'has_logged_in' => $student->first_login_at !== null,
            'updated_at' => $student->updated_at?->toISOString(),
            'version' => StudentInput::version($student),
        ];
    }

    public function storeCourse(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:courses,name'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:courses,slug'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $course = Course::create([
            'name' => $data['name'],
            'slug' => $data['slug'] ?? Str::slug($data['name']),
            'is_active' => $data['is_active'] ?? true,
        ]);
        GradeScale::ensureDefaultsForCourse($course);

        return response()->json(['course' => $course], 201);
    }

    public function gradeScales(Course $course)
    {
        GradeScale::ensureDefaultsForCourse($course);

        return response()->json([
            'course' => $course,
            'grade_scales' => $course->gradeScales()->orderBy('sort_order')->get(),
        ]);
    }

    public function packages(Exam $exam)
    {
        return response()->json([
            'exam' => $exam->load('course:id,name,slug'),
            'packages' => $exam->packages()
                ->withCount('questions')
                ->orderBy('code')
                ->get(),
            'bank_question_count' => $exam->questions()->count(),
        ]);
    }

    public function questions(Exam $exam)
    {
        return response()->json([
            'exam' => $this->examPayload($exam->load('course:id,name,slug')->loadCount(['questions', 'attempts'])),
            'questions' => $exam->questions()
                ->orderByRaw("case when question_type = 'true_false' then 1 else 0 end")
                ->orderBy('week')
                ->orderBy('id')
                ->get()
                ->map(fn (Question $question) => $this->questionPayload($question))
                ->values(),
        ]);
    }

    public function storeQuestion(Request $request, Exam $exam)
    {
        $data = $this->questionData($request);

        $question = DB::transaction(function () use ($exam, $data) {
            $question = $exam->questions()->create($data);
            $this->syncExamPackages($exam);

            return $question;
        });

        return response()->json([
            'message' => 'Soal berhasil ditambahkan.',
            'question' => $this->questionPayload($question),
            'exam' => $this->examPayload($exam->fresh(['course'])->loadCount(['questions', 'attempts'])),
        ], 201);
    }

    public function updateQuestion(Request $request, Exam $exam, Question $question)
    {
        $this->ensureQuestionBelongsToExam($exam, $question);

        $data = $this->questionData($request);
        DB::transaction(function () use ($exam, $question, $data) {
            $question->update($data);
            $this->syncExamPackages($exam);
        });

        return response()->json([
            'message' => 'Soal berhasil diperbarui.',
            'question' => $this->questionPayload($question->fresh()),
            'exam' => $this->examPayload($exam->fresh(['course'])->loadCount(['questions', 'attempts'])),
        ]);
    }

    public function destroyQuestion(Exam $exam, Question $question)
    {
        $this->ensureQuestionBelongsToExam($exam, $question);

        if ($question->attemptAnswers()->exists()) {
            return response()->json([
                'message' => 'Soal sudah dipakai dalam attempt mahasiswa. Reset ujian terlebih dahulu sebelum menghapus soal ini.',
            ], 422);
        }

        DB::transaction(function () use ($exam, $question) {
            $question->delete();
            $this->syncExamPackages($exam);
        });

        return response()->json([
            'message' => 'Soal berhasil dihapus.',
            'exam' => $this->examPayload($exam->fresh(['course'])->loadCount(['questions', 'attempts'])),
        ]);
    }

    public function storePackage(Request $request, Exam $exam)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:20', Rule::unique('exam_packages', 'code')->where('exam_id', $exam->id)],
            'question_ids' => ['nullable', 'array'],
            'question_ids.*' => ['integer', Rule::exists('questions', 'id')->where('exam_id', $exam->id)],
        ]);

        $package = ExamPackage::create([
            'exam_id' => $exam->id,
            'name' => $data['name'],
            'code' => strtoupper($data['code']),
            'is_active' => true,
        ]);

        if (! empty($data['question_ids'])) {
            $package->questions()->sync(collect($data['question_ids'])->values()->mapWithKeys(fn ($questionId, $index) => [
                $questionId => ['sort_order' => $index + 1],
            ])->all());
        } else {
            ExamPackage::syncPackageWithExamBank($package, $exam);
        }

        return response()->json([
            'package' => $package->loadCount('questions'),
        ], 201);
    }

    private function questionData(Request $request): array
    {
        $data = $request->validate([
            'week' => ['nullable', 'integer', 'min:1', 'max:16'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'question_type' => ['nullable', Rule::in(['multiple_choice', 'true_false', 'hots', 'file_upload'])],
            'level' => ['nullable', 'string', 'max:30'],
            'question_text' => ['required', 'string'],
            'image_url' => ['nullable', 'string'],
            'option_a' => ['nullable', 'string'],
            'option_b' => ['nullable', 'string'],
            'option_c' => ['nullable', 'string'],
            'option_d' => ['nullable', 'string'],
            'option_e' => ['nullable', 'string'],
            'correct_option' => ['nullable', Rule::in(['a', 'b', 'c', 'd', 'e'])],
            'correct_options' => ['nullable', 'array'],
            'correct_options.a' => ['nullable', 'boolean'],
            'correct_options.b' => ['nullable', 'boolean'],
            'correct_options.c' => ['nullable', 'boolean'],
            'correct_options.d' => ['nullable', 'boolean'],
            'explanation' => ['nullable', 'string'],
        ]);

        return $this->normalizedQuestionData($data);
    }

    private function examData(Request $request, ?Exam $exam = null): array
    {
        $courseRule = $exam ? ['sometimes', 'integer', 'exists:courses,id'] : ['required', 'integer', 'exists:courses,id'];
        $titleRule = [
            $exam ? 'sometimes' : 'required',
            'string',
            'max:255',
            Rule::unique('exams', 'title')
                ->where('course_id', $request->integer('course_id') ?: $exam?->course_id)
                ->where('class_name', $this->normalizeClassName($request->input('class_name', $exam?->class_name)))
                ->ignore($exam?->id),
        ];
        $data = $request->validate([
            'course_id' => $courseRule,
            'title' => $titleRule,
            'class_name' => ['nullable', 'string', 'max:100'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:300'],
            'is_active' => ['required', 'boolean'],
            'weighted_scoring' => ['nullable', 'boolean'],
            'shuffle_choice_options' => ['nullable', 'boolean'],
            'opens_at' => ['nullable', 'date'],
            'closes_at' => ['nullable', 'date', 'after_or_equal:opens_at'],
        ]);

        $data['course_id'] = $data['course_id'] ?? $exam?->course_id;
        $data['title'] = $data['title'] ?? $exam?->title;
        $data['class_name'] = $this->normalizeClassName($data['class_name'] ?? $exam?->class_name);
        $data['weighted_scoring'] = $request->boolean('weighted_scoring', (bool) ($exam?->weighted_scoring ?? false));
        $data['shuffle_choice_options'] = $request->boolean('shuffle_choice_options', (bool) ($exam?->shuffle_choice_options ?? false));

        return $data;
    }

    private function questionSelectionData(Request $request, array $examData): array
    {
        $data = $request->validate([
            'multiple_choice_count' => ['nullable', 'integer', 'min:0', 'max:500'],
            'true_false_count' => ['nullable', 'integer', 'min:0', 'max:500'],
            'hots_count' => ['nullable', 'integer', 'min:0', 'max:500'],
            'randomize_per_student' => ['nullable', 'boolean'],
            'source_exam_id' => ['nullable', 'integer', Rule::exists('exams', 'id')->where('course_id', $examData['course_id'])],
        ]);

        $selection = [
            'multiple_choice' => (int) ($data['multiple_choice_count'] ?? 0),
            'true_false' => (int) ($data['true_false_count'] ?? 0),
            'hots' => (int) ($data['hots_count'] ?? 0),
        ];

        foreach ($selection as $type => $count) {
            if ($count === 0) {
                continue;
            }

            $pool = $this->bankQuestionQuery($examData['course_id'], $examData['class_name'], $type, $request->integer('source_exam_id') ?: null);
            $available = $request->boolean('randomize_per_student')
                ? $pool->orderByDesc('id')->get()->unique(fn ($q) => ExamRandomizer::questionFingerprint($q))->count()
                : $pool->count();
            if ($available < $count) {
                $label = ['true_false' => 'T/F', 'hots' => 'HOTS'][$type] ?? 'Pilihan Ganda';
                throw ValidationException::withMessages([
                    "{$type}_count" => "Bank soal {$label} hanya tersedia {$available}, tidak cukup untuk mengambil {$count} soal.",
                ]);
            }
        }

        return $selection;
    }

    private function copyQuestionsFromBank(Exam $exam, array $selection, ?int $sourceExamId = null): int
    {
        $copied = 0;

        foreach ($selection as $type => $count) {
            if ($count === 0) {
                continue;
            }

            $query = $this->bankQuestionQuery($exam->course_id, $exam->class_name, $type, $sourceExamId);
            $sourceQuestions = $exam->randomize_per_student
                ? $query->orderByDesc('id')->get()->unique(fn ($q) => ExamRandomizer::questionFingerprint($q))
                : $query->inRandomOrder()->limit($count)->get();

            foreach ($sourceQuestions as $sourceQuestion) {
                $exam->questions()->create([
                    'class_name' => $sourceQuestion->class_name,
                    'week' => $sourceQuestion->week,
                    'question_type' => $sourceQuestion->question_type,
                    'level' => $sourceQuestion->level,
                    'question_text' => $sourceQuestion->question_text,
                    'image_url' => $sourceQuestion->image_url,
                    'option_a' => $sourceQuestion->option_a,
                    'option_b' => $sourceQuestion->option_b,
                    'option_c' => $sourceQuestion->option_c,
                    'option_d' => $sourceQuestion->option_d,
                    'option_e' => $sourceQuestion->option_e,
                    'correct_option' => $sourceQuestion->correct_option,
                    'correct_options' => $sourceQuestion->correct_options,
                    'explanation' => $sourceQuestion->explanation,
                ]);
                $copied++;
            }
        }

        return $copied;
    }

    private function bankQuestionQuery(int $courseId, ?string $className, string $type, ?int $sourceExamId = null)
    {
        return Question::query()
            ->where('question_type', $type)
            ->when($sourceExamId, fn ($query) => $query->where('exam_id', $sourceExamId))
            ->whereHas('exam', fn ($exam) => $exam->where('course_id', $courseId))
            ->where(fn ($questions) => $questions
                ->whereNull('class_name')
                ->when($className, fn ($questions, $className) => $questions->orWhere('class_name', $className)));
    }

    private function questionPayload(Question $question): array
    {
        return [
            'id' => $question->id,
            'exam_id' => $question->exam_id,
            'class_name' => $question->class_name,
            'week' => $question->week,
            'question_type' => $question->question_type ?? 'multiple_choice',
            'level' => $question->level,
            'question_text' => $question->question_text,
            'image_url' => $question->image_url,
            'option_a' => $question->option_a,
            'option_b' => $question->option_b,
            'option_c' => $question->option_c,
            'option_d' => $question->option_d,
            'option_e' => $question->option_e,
            'correct_option' => $question->correct_option,
            'correct_options' => $this->normalizeBooleanOptions($question->correct_options ?? []),
            'explanation' => $question->explanation,
        ];
    }

    private function normalizedQuestionData(array $data): array
    {
        $type = $data['question_type'] ?? 'multiple_choice';
        if ($type === 'true_false') {
            if (trim((string) ($data['option_a'] ?? '')) === '') {
                throw ValidationException::withMessages(['option_a' => 'Sedikitnya satu pernyataan T/F wajib diisi.']);
            }

            return [
                'week' => $data['week'] ?? null,
                'class_name' => $this->normalizeClassName($data['class_name'] ?? null),
                'question_type' => 'true_false',
                'level' => $data['level'] ?? null,
                'question_text' => $data['question_text'],
                'image_url' => $data['image_url'] ?? null,
                'option_a' => $data['option_a'] ?? '',
                'option_b' => $data['option_b'] ?? '',
                'option_c' => $data['option_c'] ?? '',
                'option_d' => $data['option_d'] ?? '',
                'option_e' => null,
                'correct_option' => $data['correct_option'] ?? 'a',
                'correct_options' => $this->normalizeBooleanOptions($data['correct_options'] ?? []),
                'explanation' => $data['explanation'] ?? null,
            ];
        }

        if ($type === 'file_upload') {
            return [
                'week' => $data['week'] ?? null,
                'class_name' => $this->normalizeClassName($data['class_name'] ?? null),
                'question_type' => 'file_upload',
                'level' => $data['level'] ?? null,
                'question_text' => $data['question_text'],
                'image_url' => $data['image_url'] ?? null,
                'option_a' => $data['option_a'] ?? '-',
                'option_b' => $data['option_b'] ?? '-',
                'option_c' => $data['option_c'] ?? '-',
                'option_d' => $data['option_d'] ?? '-',
                'option_e' => null,
                'correct_option' => $data['correct_option'] ?? 'a',
                'correct_options' => null,
                'explanation' => $data['explanation'] ?? null,
            ];
        }

        if ($type === 'hots') {
            return [
                'week' => $data['week'] ?? null,
                'class_name' => $this->normalizeClassName($data['class_name'] ?? null),
                'question_type' => 'hots',
                'level' => $data['level'] ?? 'berat',
                'question_text' => $data['question_text'],
                'image_url' => $data['image_url'] ?? null,
                'option_a' => $data['option_a'] ?? 'Uraikan komponen utama.',
                'option_b' => $data['option_b'] ?? 'Jelaskan alur kerja.',
                'option_c' => $data['option_c'] ?? 'Analisis keterkaitan antarbagian.',
                'option_d' => $data['option_d'] ?? 'Berikan kesimpulan teknis.',
                'option_e' => null,
                'correct_option' => $data['correct_option'] ?? 'a',
                'correct_options' => null,
                'explanation' => $data['explanation'] ?? null,
            ];
        }

        foreach (['option_a', 'option_b', 'option_c', 'option_d'] as $field) {
            if (empty($data[$field])) {
                throw ValidationException::withMessages([$field => 'Opsi A–D wajib diisi.']);
            }
        }

        if (($data['correct_option'] ?? null) === 'e' && trim((string) ($data['option_e'] ?? '')) === '') {
            throw ValidationException::withMessages(['option_e' => 'Opsi E wajib diisi jika kunci E dipilih.']);
        }

        if (empty($data['correct_option'])) {
            throw ValidationException::withMessages(['correct_option' => 'Kunci pilihan ganda wajib diisi.']);
        }

        return [
            'week' => $data['week'] ?? null,
            'class_name' => $this->normalizeClassName($data['class_name'] ?? null),
            'question_type' => 'multiple_choice',
            'level' => $data['level'] ?? null,
            'question_text' => $data['question_text'],
            'image_url' => $data['image_url'] ?? null,
            'option_a' => $data['option_a'],
            'option_b' => $data['option_b'],
            'option_c' => $data['option_c'],
            'option_d' => $data['option_d'],
            'option_e' => trim((string) ($data['option_e'] ?? '')) !== '' ? $data['option_e'] : null,
            'correct_option' => $data['correct_option'],
            'correct_options' => null,
            'explanation' => $data['explanation'] ?? null,
        ];
    }

    private function normalizeBooleanOptions(array $options): array
    {
        return collect(['a', 'b', 'c', 'd'])
            ->mapWithKeys(fn (string $key) => [
                $key => array_key_exists($key, $options) && $options[$key] !== null
                    ? filter_var($options[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                    : false,
            ])
            ->all();
    }

    private function normalizeClassName(?string $className): ?string
    {
        $className = trim((string) $className);

        return $className === '' ? null : $className;
    }

    private function ensureQuestionBelongsToExam(Exam $exam, Question $question): void
    {
        if ($question->exam_id !== $exam->id) {
            abort(404);
        }
    }

    private function syncExamPackages(Exam $exam): void
    {
        $exam->packages()->get()->each(fn (ExamPackage $package) => ExamPackage::syncPackageWithExamBank($package, $exam));
    }

    private function answerHasResponse(AttemptAnswer $answer): bool
    {
        $questionType = $answer->question?->question_type ?? 'multiple_choice';
        if ($questionType === 'hots') {
            return trim((string) $answer->essay_answer) !== '';
        }

        if ($questionType === 'true_false') {
            $selected = $answer->selected_options ?? [];

            $keys = array_slice(['a', 'b', 'c', 'd'], 0, count($answer->question->trueFalseOptionKeys()));
            if (! $keys) {
                return false;
            }
            foreach ($keys as $key) {
                if (! array_key_exists($key, $selected) || $selected[$key] === null) {
                    return false;
                }
            }

            return true;
        }

        return $answer->selected_option !== null;
    }

    private function examPayload(Exam $exam): array
    {
        return [
            'id' => $exam->id,
            'course_id' => $exam->course_id,
            'class_name' => $exam->class_name,
            'course' => $exam->course,
            'title' => $exam->title,
            'duration_minutes' => $exam->duration_minutes,
            'is_active' => $exam->is_active,
            'weighted_scoring' => (bool) $exam->weighted_scoring,
            'randomize_per_student' => (bool) $exam->randomize_per_student,
            'question_selection' => $exam->question_selection,
            'shuffle_choice_options' => (bool) $exam->shuffle_choice_options,
            'questions_per_student' => $exam->randomize_per_student && is_array($exam->question_selection)
                ? array_sum($exam->question_selection)
                : ($exam->questions_count ?? $exam->questions()->count()),
            'opens_at' => $exam->opens_at,
            'closes_at' => $exam->closes_at,
            'is_open_now' => $exam->isOpenNow(),
            'questions_count' => $exam->questions_count ?? $exam->questions()->count(),
            'attempts_count' => $exam->attempts_count ?? $exam->attempts()->count(),
        ];
    }

    private function reportExam(array $filters): ?Exam
    {
        if (! empty($filters['exam_id'])) {
            return Exam::find($filters['exam_id']);
        }

        if (! empty($filters['course_id'])) {
            return Exam::withCount('questions')
                ->where('course_id', $filters['course_id'])
                ->orderByDesc('questions_count')
                ->latest('id')
                ->first();
        }

        return null;
    }

    private function categoryScores(Attempt $attempt): array
    {
        $categories = [
            'multiple_choice' => ['label' => 'Pilihan Ganda', 'earned' => 0.0, 'total' => 0, 'pending' => 0],
            'true_false' => ['label' => 'T/F', 'earned' => 0.0, 'total' => 0, 'pending' => 0],
            'hots' => ['label' => 'HOTS', 'earned' => 0.0, 'total' => 0, 'pending' => 0],
            'file_upload' => ['label' => 'Tugas', 'earned' => 0.0, 'total' => 0, 'pending' => 0],
        ];

        foreach ($attempt->answers as $answer) {
            $type = $answer->question?->question_type ?? 'multiple_choice';
            if (! array_key_exists($type, $categories)) {
                $type = 'multiple_choice';
            }

            $categories[$type]['total']++;
            if ($answer->is_correct !== null) {
                $categories[$type]['earned'] += $answer->is_correct ? 1.0 : 0.0;
            } elseif ($answer->manual_score !== null) {
                $categories[$type]['earned'] += max(0.0, min(100.0, (float) $answer->manual_score)) / 100;
            } else {
                $categories[$type]['pending']++;
            }
        }

        $format = function (array $category): array {
            $percentage = $category['total'] > 0
                ? round(($category['earned'] / $category['total']) * 100, 2)
                : null;

            return [
                'label' => $category['label'],
                'earned' => round($category['earned'], 2),
                'total' => $category['total'],
                'percentage' => $percentage,
                'pending' => $category['pending'],
            ];
        };

        $scores = collect($categories)->map($format)->all();

        $scores['auto'] = $this->mergeCategoryScores('Pilihan Ganda + T/F', [
            $categories['multiple_choice'],
            $categories['true_false'],
        ]);
        $scores['manual'] = $this->mergeCategoryScores('HOTS/Tugas', [
            $categories['hots'],
            $categories['file_upload'],
        ]);

        return $scores;
    }

    private function mergeCategoryScores(string $label, array $categories): array
    {
        $earned = collect($categories)->sum('earned');
        $total = collect($categories)->sum('total');
        $pending = collect($categories)->sum('pending');

        return [
            'label' => $label,
            'earned' => round($earned, 2),
            'total' => $total,
            'percentage' => $total > 0 ? round(($earned / $total) * 100, 2) : null,
            'pending' => $pending,
        ];
    }

    private function questionAnalysis(Exam $exam, array $attemptIds, ?string $className = null): array
    {
        $questionQuery = fn () => $exam->questions()
            ->where(fn ($questions) => $questions
                ->whereNull('class_name')
                ->when($className, fn ($questions) => $questions->orWhere('class_name', $className)));

        if (empty($attemptIds)) {
            return $questionQuery()
                ->orderByRaw("case when question_type = 'true_false' then 1 else 0 end")
                ->orderBy('week')
                ->orderBy('id')
                ->get(['id', 'week', 'question_type', 'question_text'])
                ->map(fn (Question $question, int $index) => [
                    'number' => $index + 1,
                    'question_id' => $question->id,
                    'week' => $question->week,
                    'question_type' => $question->question_type ?? 'multiple_choice',
                    'question_text' => $question->question_text,
                    'answered_total' => 0,
                    'correct_total' => 0,
                    'wrong_total' => 0,
                    'unanswered_total' => 0,
                    'correct_rate' => 0,
                ])
                ->all();
        }

        $answers = AttemptAnswer::whereIn('attempt_id', $attemptIds)
            ->whereIn('question_id', $questionQuery()->pluck('id'))
            ->with('question:id,question_type,option_a,option_b,option_c,option_d')
            ->get()
            ->groupBy('question_id');

        $participantCount = count($attemptIds);

        return $questionQuery()
            ->orderByRaw("case when question_type = 'true_false' then 1 else 0 end")
            ->orderBy('week')
            ->orderBy('id')
            ->get(['id', 'week', 'question_type', 'question_text'])
            ->map(function (Question $question, int $index) use ($answers, $participantCount) {
                $items = $answers->get($question->id, collect());
                $answered = $items->filter(fn (AttemptAnswer $answer) => $this->answerHasResponse($answer))->count();
                $correct = $items->where('is_correct', true)->count();
                $wrong = $items->filter(fn (AttemptAnswer $answer) => $this->answerHasResponse($answer) && $answer->is_correct === false)->count();
                $unanswered = max(0, $participantCount - $answered);

                return [
                    'number' => $index + 1,
                    'question_id' => $question->id,
                    'week' => $question->week,
                    'question_type' => $question->question_type ?? 'multiple_choice',
                    'question_text' => $question->question_text,
                    'answered_total' => $answered,
                    'correct_total' => $correct,
                    'wrong_total' => $wrong,
                    'unanswered_total' => $unanswered,
                    'correct_rate' => $participantCount > 0 ? round(($correct / $participantCount) * 100, 2) : 0,
                ];
            })
            ->sortBy('correct_rate')
            ->values()
            ->all();
    }

    private function distribution($items, string $field)
    {
        return $items
            ->groupBy(fn (Attempt $attempt) => $attempt->{$field} ?: '-')
            ->map(fn ($group, $label) => ['label' => $label, 'total' => $group->count()])
            ->sortBy('label')
            ->values();
    }

    private function classOptions()
    {
        return User::where('role', 'student')
            ->whereNotNull('class_name')
            ->distinct()
            ->pluck('class_name')
            ->merge(array_keys(config('class_courses', [])))
            ->filter()
            ->unique()
            ->sort()
            ->values();
    }

    private function classLabels()
    {
        return User::where('role', 'student')
            ->whereNotNull('class_name')
            ->get(['class_name', 'admission_year'])
            ->groupBy('class_name')
            ->map(function ($students, $name) {
                $years = $students->pluck('admission_year')->filter(fn ($year) => $year !== null)->unique()->sort()->values();

                return $name.($years->isNotEmpty() ? ' '.$years->map(fn ($year) => AcademicYear::label((int) $year))->implode(', ') : '');
            });
    }

    private function resolveCourse(?int $courseId, ?string $courseName, string $examTitle): ?Course
    {
        if ($courseId) {
            return Course::findOrFail($courseId);
        }

        $name = $courseName ?: (str_contains(strtolower($examTitle), 'k3l') ? 'K3L' : null);
        if (! $name) {
            return null;
        }

        $course = Course::firstOrCreate(
            ['slug' => Str::slug($name)],
            ['name' => $name, 'is_active' => true]
        );
        GradeScale::ensureDefaultsForCourse($course);

        return $course;
    }
}
