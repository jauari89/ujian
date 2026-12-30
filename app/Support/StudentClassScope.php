<?php

namespace App\Support;

class StudentClassScope
{
    /**
     * A section may access its own class and an exam assigned to its MMB year.
     * For example, 2 MMB A matches 2 MMB A and the shared target 2 MMB.
     *
     * @return list<string>
     */
    public static function matchingNames(?string $className): array
    {
        $name = trim((string) $className);
        if ($name === '') {
            return [];
        }

        $names = [$name];
        if (preg_match('/^(\d+ MMB) [A-Z]$/', $name, $matches)) {
            $names[] = $matches[1];
        }

        return $names;
    }
}
