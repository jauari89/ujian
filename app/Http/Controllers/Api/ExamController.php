<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamPackage;
use App\Support\ExamLocation;
use App\Support\ExamRandomizer;
use App\Support\StudentClassScope;
use App\Support\StudentExamAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExamController extends Controller
{
    private const TRUE_FALSE_ATTEMPT_LIMIT = 10;

    public function active(Request $request)
    {
        $className = $request->user()->class_name;
        $classNames = StudentClassScope::matchingNames($className);
        $additionalExamIds = StudentExamAccess::examIds($request->user());
        $query = Exam::with('course:id,name,slug')
            ->withCount(['questions' => fn ($questions) => $this->scopeQuestionsForClass($questions, $className)])
            ->where('is_active', true)
            ->whereNotIn('id', StudentExamAccess::blockedExamIds($request->user()))
            ->where(fn ($exams) => $exams
                ->whereNull('class_name')
                ->when($classNames, fn ($exams) => $exams->orWhereIn('class_name', $classNames))
                ->when($additionalExamIds, fn ($exams) => $exams->orWhereIn('id', $additionalExamIds)))
            // Termasuk ujian terjadwal yang BELUM dibuka (opens_at di masa depan)
            // agar peserta yang masuk lebih awal melihat countdown menuju mulai.
            // Yang sudah lewat closes_at tetap disembunyikan.
            ->where(fn ($window) => $window->whereNull('closes_at')->orWhere('closes_at', '>=', now()));

        $allowed = $this->allowedCourseSlugs($className);
        if ($allowed !== null) {
            $query->where(fn ($exams) => $exams
                ->whereHas('course', fn ($course) => $course->whereIn('slug', $allowed))
                ->when($additionalExamIds, fn ($exams) => $exams->orWhereIn('id', $additionalExamIds)));
        }

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->integer('course_id'));
        }

        if ($request->filled('course_slug')) {
            $query->whereHas('course', fn ($course) => $course->where('slug', $request->string('course_slug')->toString()));
        }

        if ($request->filled('exam_id')) {
            $query->where('id', $request->integer('exam_id'));
        }

        $exams = $query->orderBy('title')->get();

        foreach ($exams as $exam) {
            if (StudentExamAccess::allows($request->user(), $exam)) {
                $exam->questions_count = $this->scopeQuestionsForClass(
                    $exam->questions(),
                    StudentExamAccess::questionClassName($request->user(), $exam)
                )->count();
            }
        }

        if ($exams->isEmpty()) {
            return response()->json(['message' => 'Belum ada ujian aktif.'], 404);
        }

        $attempts = Attempt::whereIn('exam_id', $exams->pluck('id'))
            ->where('user_id', $request->user()->id)
            ->get()
            ->keyBy('exam_id');

        $examPayload = fn (Exam $exam) => [
            'id' => $exam->id,
            'course' => $exam->course,
            'title' => $exam->title,
            'duration_minutes' => $exam->duration_minutes,
            'opens_at' => $exam->opens_at,
            'closes_at' => $exam->closes_at,
            'question_count' => $exam->randomize_per_student && is_array($exam->question_selection)
                ? array_sum($exam->question_selection) : $exam->questions_count,
            'package_count' => $exam->packages()->where('is_active', true)->count(),
            'attempt' => $attempts->get($exam->id),
        ];

        $examList = $exams->map($examPayload)->values();
        $selected = $examList->first();

        return response()->json([
            'exams' => $examList,
            'exam' => collect($selected)->except('attempt')->all(),
            'attempt' => $selected['attempt'] ?? null,
        ]);
    }

    public function start(Request $request, Exam $exam)
    {
        if (StudentExamAccess::isBlocked($request->user(), $exam)) {
            return response()->json(['message' => 'Akses ujian ini telah dicabut oleh admin.'], 403);
        }

        $className = $request->user()->class_name;
        $allowed = $this->allowedCourseSlugs($className);
        $hasIndividualAccess = StudentExamAccess::allows($request->user(), $exam);
        if (! $hasIndividualAccess && $allowed !== null && ! in_array($exam->loadMissing('course')->course?->slug, $allowed, true)) {
            return response()->json(['message' => 'Ujian ini tidak tersedia untuk kelas Anda.'], 403);
        }

        if (! $hasIndividualAccess && $exam->class_name && ! in_array($exam->class_name, StudentClassScope::matchingNames($className), true)) {
            return response()->json(['message' => 'Ujian ini khusus untuk kelas lain.'], 403);
        }

        if (! $exam->is_active) {
            return response()->json(['message' => 'Ujian ditutup oleh admin.'], 422);
        }

        if ($exam->opens_at && now()->lessThan($exam->opens_at)) {
            return response()->json(['message' => 'Masa ujian belum dibuka.'], 422);
        }

        if ($exam->closes_at && now()->greaterThan($exam->closes_at)) {
            return response()->json(['message' => 'Masa ujian sudah berakhir.'], 422);
        }

        $className = StudentExamAccess::questionClassName($request->user(), $exam);
        $package = $this->packageForStudent($exam, $request->user()->id);
        $questions = $package
            ? $this->scopeQuestionsForClass($package->questions(), $className)->get(['questions.id', 'questions.question_type', 'questions.option_a', 'questions.option_b', 'questions.option_c', 'questions.option_d', 'questions.option_e'])
            : $this->scopeQuestionsForClass($exam->questions(), $className)->orderBy('id')->get(['id', 'question_type', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e']);

        if ($questions->isEmpty()) {
            return response()->json(['message' => 'Soal belum diimport.'], 422);
        }

        $existing = Attempt::where('exam_id', $exam->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Attempt sudah pernah dibuat untuk ujian ini.',
                'attempt' => $existing,
            ], 409);
        }

        $location = ExamLocation::validate($request, true);

        // Ujian tugas (semua soal tipe file_upload) memakai batas waktu dari
        // jadwal closes_at, bukan durasi pengerjaan, agar santai sampai deadline.
        $isAssignment = $questions->every(fn ($question) => ($question->question_type ?? 'multiple_choice') === 'file_upload');

        $attempt = DB::transaction(function () use ($request, $exam, $package, $questions, $isAssignment, $location) {
            // Serialize allocation within an exam so simultaneous starts cannot reuse a set.
            $exam = Exam::whereKey($exam->id)->lockForUpdate()->firstOrFail();
            $existing = Attempt::where('exam_id', $exam->id)->where('user_id', $request->user()->id)->first();
            if ($existing) {
                return response()->json(['message' => 'Attempt sudah pernah dibuat untuk ujian ini.', 'attempt' => $existing], 409);
            }
            $selection = $exam->randomize_per_student ? $exam->question_selection : null;
            if ($selection !== null) {
                $sets = $exam->attempts()->with('answers:id,attempt_id,question_id')->get()
                    ->map(fn ($previous) => $previous->answers->pluck('question_id')->all())->all();
                $ids = ExamRandomizer::selectIds($questions, $selection, $exam->id, $request->user()->id, $sets);
                $questions = $questions->whereIn('id', $ids)->values();
            }
            $questionsById = $questions->keyBy('id');
            $startedAt = now();
            $shufflePattern = $this->shufflePatternForStudent($exam->id, $request->user()->id);
            $orderedQuestions = $this->orderedQuestionIdsForAttempt($questions, $exam->id, $request->user()->id, $package?->id, $shufflePattern, $selection);

            $endsAt = $isAssignment && $exam->closes_at
                ? $exam->closes_at->copy()
                : $startedAt->copy()->addMinutes($exam->duration_minutes);

            $attempt = Attempt::create([
                'exam_id' => $exam->id,
                'exam_package_id' => $package?->id,
                'shuffle_pattern' => $shufflePattern,
                'tf_options_shuffled' => true,
                'question_selection' => $selection,
                'user_id' => $request->user()->id,
                'started_at' => $startedAt,
                'ends_at' => $endsAt,
                'status' => 'in_progress',
                'score' => 0,
                'total_questions' => count($orderedQuestions),
            ]);

            $previousOrders = $exam->shuffle_choice_options
                ? AttemptAnswer::whereHas('attempt', fn ($query) => $query->where('exam_id', $exam->id))
                    ->whereIn('question_id', $orderedQuestions)->whereNotNull('option_order')
                    ->get(['question_id', 'option_order'])->groupBy('question_id')
                : collect();
            $rows = [];
            foreach ($orderedQuestions as $index => $questionId) {
                $question = $questionsById[$questionId];
                $order = $exam->shuffle_choice_options && ($question->question_type ?? 'multiple_choice') === 'multiple_choice'
                    ? ExamRandomizer::optionOrder($question, $exam->id, $request->user()->id, $previousOrders->get($questionId, collect())->pluck('option_order')->all())
                    : null;
                $rows[] = [
                    'attempt_id' => $attempt->id, 'question_id' => $questionId,
                    'display_order' => $index + 1, 'option_order' => $order === null ? null : json_encode($order, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            AttemptAnswer::insert($rows);

            ExamLocation::record($attempt, $location, 'start');

            return $attempt;
        });

        if ($attempt instanceof \Illuminate\Http\JsonResponse) {
            return $attempt;
        }

        return response()->json(['attempt' => $attempt, 'server_time' => now()->toISOString()], 201);
    }

    public function courses(Request $request)
    {
        $className = $request->user()->class_name;
        $classNames = StudentClassScope::matchingNames($className);
        $allowed = $this->allowedCourseSlugs($className);
        $additionalExamIds = StudentExamAccess::examIds($request->user());

        return response()->json([
            'courses' => Course::withCount(['exams' => fn ($query) => $query
                ->where('is_active', true)
                ->whereNotIn('id', StudentExamAccess::blockedExamIds($request->user()))
                ->where(fn ($exams) => $exams
                    ->whereNull('class_name')
                    ->when($classNames, fn ($exams) => $exams->orWhereIn('class_name', $classNames))
                    ->when($additionalExamIds, fn ($exams) => $exams->orWhereIn('id', $additionalExamIds)))
                // Ikutkan ujian terjadwal yang belum dibuka agar mata kuliah tetap
                // tampil di daftar dan peserta bisa masuk untuk melihat countdown.
                ->where(fn ($window) => $window->whereNull('closes_at')->orWhere('closes_at', '>=', now()))])
                ->where('is_active', true)
                ->when($allowed !== null, fn ($query) => $query->where(fn ($courses) => $courses
                    ->whereIn('slug', $allowed)
                    ->when($additionalExamIds, fn ($courses) => $courses->orWhereHas('exams', fn ($exams) => $exams->whereIn('id', $additionalExamIds)))))
                ->orderBy('name')
                ->get(),
        ]);
    }

    /**
     * Daftar slug course yang boleh diakses kelas ini, atau null bila tak
     * dibatasi (kelas tidak terdaftar di config/class_courses.php).
     */
    private function allowedCourseSlugs(?string $className): ?array
    {
        if ($className === null) {
            return null;
        }

        return config('class_courses')[$className] ?? null;
    }

    private function scopeQuestionsForClass($query, ?string $className)
    {
        $classNames = StudentClassScope::matchingNames($className);

        return $query->where(fn ($questions) => $questions
            ->whereNull('questions.class_name')
            ->when($classNames, fn ($questions) => $questions->orWhereIn('questions.class_name', $classNames)));
    }

    private function packageForStudent(Exam $exam, int $userId): ?ExamPackage
    {
        $packages = $exam->packages()
            ->where('is_active', true)
            ->withCount('questions')
            ->get()
            ->filter(fn (ExamPackage $package) => $package->questions_count > 0)
            ->values();

        if ($packages->isEmpty()) {
            return null;
        }

        return $packages[($userId - 1) % $packages->count()];
    }

    private function shufflePatternForStudent(int $examId, int $userId): int
    {
        return (abs(crc32("exam:{$examId}:user:{$userId}")) % 10) + 1;
    }

    /**
     * Deterministic per-attempt shuffle: same student keeps the same order after refresh,
     * different students can receive different package/order patterns.
     */
    private function deterministicShuffle(array $questionIds, int $examId, int $userId, ?int $packageId, int $pattern): array
    {
        usort($questionIds, function (int $left, int $right) use ($examId, $userId, $packageId, $pattern) {
            $leftHash = crc32("{$examId}:{$packageId}:{$userId}:{$pattern}:{$left}");
            $rightHash = crc32("{$examId}:{$packageId}:{$userId}:{$pattern}:{$right}");

            return $leftHash <=> $rightHash;
        });

        return $questionIds;
    }

    private function orderedQuestionIdsForAttempt($questions, int $examId, int $userId, ?int $packageId, int $pattern, ?array $selection = null): array
    {
        $multipleChoiceIds = $questions
            ->filter(fn ($question) => ($question->question_type ?? 'multiple_choice') !== 'true_false')
            ->pluck('id')
            ->all();
        $trueFalseIds = $questions
            ->filter(fn ($question) => ($question->question_type ?? 'multiple_choice') === 'true_false')
            ->pluck('id')
            ->all();

        $orderedMultipleChoice = $this->deterministicShuffle($multipleChoiceIds, $examId, $userId, $packageId, $pattern);
        $orderedTrueFalse = array_slice(
            $this->deterministicShuffle($trueFalseIds, $examId, $userId, $packageId, $pattern + 10),
            0,
            $selection !== null ? count($trueFalseIds) : (int) config('exam_access.true_false_attempt_limits_by_exam_id.'.$examId, self::TRUE_FALSE_ATTEMPT_LIMIT)
        );

        return [...$orderedMultipleChoice, ...$orderedTrueFalse];
    }
}
