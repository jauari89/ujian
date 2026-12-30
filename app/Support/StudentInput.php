<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\Rule;

class StudentInput
{
    public static function version(User $student): string
    {
        return hash('sha256', json_encode($student->only(['nrp', 'name', 'email', 'class_name', 'admission_year', 'updated_at']), JSON_THROW_ON_ERROR));
    }

    public static function normalize(array $data): array
    {
        if (array_key_exists('admission_year', $data)) {
            $data['admission_year'] = AcademicYear::normalize($data['admission_year']);
        }
        foreach (['nrp', 'name', 'email', 'class_name'] as $field) {
            if (array_key_exists($field, $data) && is_string($data[$field])) {
                $data[$field] = trim($data[$field]);
                if (in_array($field, ['name', 'class_name'])) {
                    $data[$field] = preg_replace('/\s+/u', ' ', $data[$field]);
                }
                if ($field === 'class_name') {
                    $data[$field] = mb_strtoupper($data[$field]);
                }
                if ($field === 'email') {
                    $data[$field] = mb_strtolower($data[$field]);
                }
                if ($data[$field] === '' && in_array($field, ['email', 'class_name'])) {
                    $data[$field] = null;
                }
            }
        }

        return $data;
    }

    public static function rules(?int $id = null): array
    {
        return [
            'nrp' => ['required', 'string', 'regex:/^\d{10}$/D', Rule::unique('users', 'nrp')->ignore($id)],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
            'class_name' => ['nullable', 'string', 'max:100'],
            'admission_year' => ['nullable', 'integer', 'between:1900,2100'],
            'password' => ['nullable', 'string', 'min:6', 'max:72'],
        ];
    }

    public static function messages(): array
    {
        return [
            'nrp.required' => 'NRP wajib diisi.',
            'nrp.regex' => 'NRP harus tepat 10 digit angka. Simpan kolom NRP sebagai teks agar nol di depan tetap utuh.',
            'nrp.unique' => 'NRP ini sudah terdaftar. Gunakan Edit untuk mengubah mahasiswa tersebut.',
            'name.required' => 'Nama mahasiswa wajib diisi.',
            'name.max' => 'Nama maksimal 255 karakter.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email ini sudah digunakan akun lain.',
            'class_name.max' => 'Nama kelas maksimal 100 karakter.',
            'admission_year.integer' => 'Gunakan tahun ajaran berurutan, misalnya 2026/2027, atau tahun awal 2026.',
            'admission_year.between' => 'Angkatan harus antara 1900 dan 2100.',
            'password.min' => 'Password minimal 6 karakter.',
            'password.max' => 'Password maksimal 72 karakter.',
        ];
    }
}
