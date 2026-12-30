<?php

/*
|--------------------------------------------------------------------------
| Pembatasan akses ujian per kelas
|--------------------------------------------------------------------------
|
| Memetakan `class_name` mahasiswa ke daftar slug course yang BOLEH diakses.
| Kelas yang TIDAK terdaftar di sini tidak dibatasi (melihat semua ujian
| aktif) — menjaga kompatibilitas untuk akun lama/dummy/kelas baru.
|
| Slug course saat ini: k3l, desain-web, animasi-3d, animasi-2d, pemograman-visual.
|
*/

return [
    '2 MMB' => ['desain-web', 'animasi-3d', 'animasi-2d', 'pemograman-visual'],
    '2 MMB A' => ['desain-web', 'animasi-3d', 'animasi-2d', 'pemograman-visual'],
    '2 MMB B' => ['desain-web', 'animasi-3d', 'animasi-2d', 'pemograman-visual'],
    '3 MMB' => ['k3l'],
    '3 MMB A' => ['k3l'],
    '3 MMB B' => ['k3l'],
    'TRM' => ['k3l'],
];
