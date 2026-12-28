<?php

namespace App\Services\Selaras;

/** Indonesian validation messages for the SELARAS forms. */
class Pesan
{
    public const VALIDASI = [
        'required' => ':Attribute wajib diisi.',
        'numeric' => ':Attribute harus berupa angka.',
        'integer' => ':Attribute harus berupa bilangan bulat.',
        'digits' => ':Attribute harus terdiri dari :digits angka.',
        'unique' => ':Attribute sudah dipakai pegawai lain di SELARAS.',
        'exists' => ':Attribute tidak ditemukan.',
        'in' => ':Attribute tidak valid.',
        'date_format' => ':Attribute bukan tanggal yang valid.',
        'gt.numeric' => ':Attribute harus lebih besar dari :value.',
        'min.numeric' => ':Attribute minimal :min.',
        'max.numeric' => ':Attribute maksimal :max.',
        'max.string' => ':Attribute maksimal :max karakter.',
        'between.numeric' => ':Attribute harus antara :min dan :max.',
    ];
}
