<?php

namespace App\Support;

use App\Models\Exam;
use App\Models\User;

class StudentExamAccess
{
    /** @return list<int> */
    public static function examIds(User $student): array
    {
        if ($student->role === 'student' && in_array((string) $student->nrp, config('exam_access.all_exam_access_nrps', []), true)) {
            return Exam::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return self::configuredExamIds($student, 'additional_exam_ids_by_nrp');
    }

    /** @return list<int> */
    public static function blockedExamIds(User $student): array
    {
        return self::configuredExamIds($student, 'blocked_exam_ids_by_nrp');
    }

    public static function isBlocked(User $student, Exam $exam): bool
    {
        return in_array($exam->id, self::blockedExamIds($student), true);
    }

    /** @return list<int> */
    private static function configuredExamIds(User $student, string $setting): array
    {
        if ($student->role !== 'student') {
            return [];
        }

        $ids = config('exam_access.'.$setting, [])[$student->nrp] ?? [];

        return is_array($ids)
            ? array_values(array_unique(array_filter($ids, fn ($id) => is_int($id) && $id > 0)))
            : [];
    }

    public static function allows(User $student, Exam $exam): bool
    {
        return ! self::isBlocked($student, $exam) && in_array($exam->id, self::examIds($student), true);
    }

    public static function questionClassName(User $student, Exam $exam): ?string
    {
        return self::allows($student, $exam) && $exam->class_name
            ? $exam->class_name
            : $student->class_name;
    }
}
