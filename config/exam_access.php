<?php

// Keep individual access rules in the deployment's untracked .exam-access.json.
$rulesFile = base_path('.exam-access.json');
$rules = is_file($rulesFile)
    ? json_decode(file_get_contents($rulesFile), true, 512, JSON_THROW_ON_ERROR)
    : [];

return [
    'student_login_closed' => env('STUDENT_LOGIN_CLOSED', true),
    'student_login_message' => 'Masa semester ganjil telah berakhir.',
    'location_enabled' => false,
    // Additional exam access for individual students; opening times and
    // attempt limits still apply. Keep IDs specific to the authorized exam.
    'additional_exam_ids_by_nrp' => $rules['additional_exam_ids_by_nrp'] ?? [],
    // Cross-class access to current and future exams; schedules and attempt limits still apply.
    'all_exam_access_nrps' => $rules['all_exam_access_nrps'] ?? [],
    // Revoked access also blocks an attempt that the student already started.
    'blocked_exam_ids_by_nrp' => $rules['blocked_exam_ids_by_nrp'] ?? [],
    // Explicit question count for the scheduled ETS K3L session (TRM).
    'true_false_attempt_limits_by_exam_id' => [
        49 => 15,
    ],
];
