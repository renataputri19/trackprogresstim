<?php

/*
|--------------------------------------------------------------------------
| SELARAS — Sistem Pengelolaan Angka Kredit Terstruktur
|           Statistisi dan Pranata Komputer
|--------------------------------------------------------------------------
| Who may do what, and the rules of Peraturan BKN Nomor 3 Tahun 2023 that the
| calculations use. Employee data itself lives in the database only (uploaded
| by the manager), never in this repository.
*/

return [

    // Full access: input, edit, delete, import Excel, make PAK (Kasubbag Umum).
    // Like OMEGA's results_access this is NOT tied to is_admin / is_it_staff.
    'managers' => [
        'emaaprilia@bps.go.id',
        'putri.henessa@bps.go.id', // Superadmin RENTAK
    ],

    // Sees everything but cannot change anything (Kepala BPS Kota Batam).
    'viewers' => [
        'devi.indria@bps.go.id',
    ],

    // Everyone else only sees their own page.

    'jabatan' => ['Statistisi', 'Pranata Komputer'],

    // Conversion of the yearly SKP rating into angka kredit (percent).
    'predikat' => [
        'Sangat Baik' => 150,
        'Baik' => 100,
        'Butuh Perbaikan' => 75,
        'Kurang' => 50,
        'Sangat Kurang' => 25,
    ],

    // "Hampir tercapai" starts at this percentage of the target.
    'ambang_hampir' => 80,

    // Minimum years in the current pangkat before the next one (Pasal 15).
    'minimal_tahun_pangkat' => 2,

    /*
    | Per jenjang (Pasal 21): yearly coefficient, cumulative AK needed to leave
    | each golongan, AK needed for the next jenjang. These are defaults for the
    | form; the values stored per employee win, because the regulation has
    | exceptions (e.g. Terampil appointed from II/c needs 40 instead of 60).
    */
    'jenjang' => [
        'Terampil' => ['koefisien' => 5, 'golongan' => ['II/b' => 20, 'II/c' => 40, 'II/d' => 60], 'target' => 60, 'berikut' => 'Mahir'],
        'Mahir' => ['koefisien' => 12.5, 'golongan' => ['III/a' => 50, 'III/b' => 100], 'target' => 100, 'berikut' => 'Penyelia'],
        'Penyelia' => ['koefisien' => 25, 'golongan' => ['III/c' => 100, 'III/d' => null], 'target' => null, 'berikut' => null],
        'Ahli Pertama' => ['koefisien' => 12.5, 'golongan' => ['III/a' => 50, 'III/b' => 100], 'target' => 100, 'berikut' => 'Ahli Muda'],
        'Ahli Muda' => ['koefisien' => 25, 'golongan' => ['III/c' => 100, 'III/d' => 200], 'target' => 200, 'berikut' => 'Ahli Madya'],
        'Ahli Madya' => ['koefisien' => 37.5, 'golongan' => ['IV/a' => 150, 'IV/b' => 300, 'IV/c' => 450], 'target' => 450, 'berikut' => 'Ahli Utama'],
        'Ahli Utama' => ['koefisien' => 50, 'golongan' => ['IV/d' => 200, 'IV/e' => null], 'target' => null, 'berikut' => null],
    ],

    'pangkat' => [
        'II/a' => 'Pengatur Muda',
        'II/b' => 'Pengatur Muda Tingkat I',
        'II/c' => 'Pengatur',
        'II/d' => 'Pengatur Tingkat I',
        'III/a' => 'Penata Muda',
        'III/b' => 'Penata Muda Tingkat I',
        'III/c' => 'Penata',
        'III/d' => 'Penata Tingkat I',
        'IV/a' => 'Pembina',
        'IV/b' => 'Pembina Tingkat I',
        'IV/c' => 'Pembina Utama Muda',
        'IV/d' => 'Pembina Utama Madya',
        'IV/e' => 'Pembina Utama',
    ],

    'unit_kerja' => 'BPS Kota Batam',
    'instansi' => 'Badan Pusat Statistik',
    'kota' => 'Batam',

    'regulasi_url' => 'https://peraturan.bpk.go.id/Details/254777/peraturan-bkn-no-3-tahun-2023',
];
