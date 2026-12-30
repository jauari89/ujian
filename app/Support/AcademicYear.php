<?php

namespace App\Support;

class AcademicYear
{
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^(\d{4})\s*\/\s*(\d{4})$/D', $value, $matches)
            && (int) $matches[2] === (int) $matches[1] + 1) {
            return (int) $matches[1];
        }

        return $value;
    }

    public static function label(?int $year): ?string
    {
        return $year === null ? null : $year.'/'.($year + 1);
    }
}
