<?php

namespace App\Support;

use App\Models\Attempt;
use App\Models\AttemptLocation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExamLocation
{
    public static function enabled(): bool
    {
        return (bool) config('exam_access.location_enabled', false);
    }

    public static function ensureGranted(Attempt $attempt): void
    {
        if (self::enabled() && $attempt->latestLocation?->status !== 'granted') {
            throw ValidationException::withMessages(['location' => 'Izin lokasi wajib diaktifkan untuk mengerjakan ujian.']);
        }
    }

    public static function validate(Request $request, bool $required = false): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $data = $request->validate([
            'location' => ['required', 'array'],
            'location.status' => ['required', Rule::in(['granted', 'denied', 'unavailable', 'timeout', 'unsupported'])],
            'location.latitude' => ['required_if:location.status,granted', 'nullable', 'numeric', 'between:-90,90'],
            'location.longitude' => ['required_if:location.status,granted', 'nullable', 'numeric', 'between:-180,180'],
            'location.accuracy_m' => ['required_if:location.status,granted', 'nullable', 'numeric', 'between:0,10000000'],
        ], [
            'location.required' => 'Izinkan lokasi perangkat sebelum memulai ujian.',
            'location.latitude.required_if' => 'Koordinat lokasi belum tersedia. Aktifkan lokasi lalu coba lagi.',
            'location.longitude.required_if' => 'Koordinat lokasi belum tersedia. Aktifkan lokasi lalu coba lagi.',
        ]);

        if ($required && $data['location']['status'] !== 'granted') {
            throw ValidationException::withMessages(['location.status' => 'Izin lokasi wajib diaktifkan sebelum memulai ujian.']);
        }

        return $data['location'];
    }

    public static function record(Attempt $attempt, ?array $location, string $source): ?AttemptLocation
    {
        if (! self::enabled() || $location === null) {
            return null;
        }

        $granted = $location['status'] === 'granted';

        return $attempt->locations()->create([
            'status' => $location['status'],
            'latitude' => $granted ? $location['latitude'] : null,
            'longitude' => $granted ? $location['longitude'] : null,
            'accuracy_m' => $granted ? $location['accuracy_m'] : null,
            'source' => $source,
            'recorded_at' => now(),
        ]);
    }
}
