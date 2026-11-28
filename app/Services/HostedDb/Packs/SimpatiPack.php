<?php

namespace App\Services\HostedDb\Packs;

use App\Models\HostedAppRefreshToken;
use App\Models\HostedAppTable;
use App\Models\HostedAppUser;
use App\Services\HostedDb\ApiError;
use App\Services\HostedDb\AppAuth;
use App\Services\HostedDb\AppDatabase;
use App\Services\HostedDb\Caller;
use App\Services\HostedDb\Prefer;
use App\Services\HostedDb\Query;
use Illuminate\Support\Str;

/**
 * SIMPATI - 2171 (Subbagian Umum BPS Kota Batam): its Supabase SQL functions,
 * triggers and RLS policies, re-implemented in PHP.
 *
 * Follows SIMPATI's install script "00_instalasi_lengkap_gabungan_updated.sql"
 * (all patches A–K): every function, its checks and error messages, and the
 * table rules. Comments name the SQL object each part replaces.
 */
final class SimpatiPack extends FunctionPack
{
    /** Password of new accounts and of "reset sandi" (crypt('123456', …) in the SQL). */
    public const DEFAULT_PASSWORD = '123456';

    public const ROLES = ['admin', 'pegawai', 'pegawai_keuangan', 'pegawai_bmn'];

    /** pd_trg(): v_tarif */
    public const TARIF_HARIAN = 370000;

    /**
     * Tables whose rows get dibuat_oleh = NULL when their creator's account is
     * deleted (references auth.users on delete set null). The other tables
     * with that reference have triggers (pk_trg, pp_trg, pd_trg) that put the
     * old dibuat_oleh back on every update, so they keep it.
     */
    private const CREATED_BY = ['ruangan'];

    public function key(): string
    {
        return 'simpati';
    }

    public function label(): string
    {
        return 'SIMPATI - 2171 (penomoran, pengguna, riwayat)';
    }

    public function roleSource(): ?string
    {
        return 'profiles.role'; // peran(): select role from profiles where id = auth.uid()
    }

    public function functions(): array
    {
        return [
            'login_email' => 'loginEmail',
            'ambil_nomor' => 'ambilNomor',
            'ambil_nomor_auto' => 'ambilNomorAuto',
            'tambah_pengguna' => 'tambahPengguna',
            'ubah_peran' => 'ubahPeran',
            'ubah_pengguna' => 'ubahPengguna',
            'hapus_pengguna' => 'hapusPengguna',
            'reset_sandi' => 'resetSandi',
        ];
    }

    public function emulates(): array
    {
        return [
            ...array_keys($this->functions()),
            'peran', 'baru_user', 'bangun_nomor', 'audit', 'log_hapus_register', 'perbarui_nomor_bulan',
            'jaga_ubah_hapus', 'pk_trg', 'pp_trg', 'pd_trg',
        ];
    }

    public function notes(): array
    {
        return [
            'Fungsi, trigger, dan aturan akses mengikuti skrip SQL Supabase SIMPATI (00_instalasi_lengkap_gabungan_updated, patch A–K).',
            'Tabel pengaturan: skrip SQL hanya mengizinkan admin MENGUBAH baris, padahal tampilan SIMPATI juga menambah dan menghapus baris pengaturan. Tanyakan pembuat SIMPATI apakah di Supabase ada aturan tambahan; bila ada, atur di halaman tabel pengaturan.',
            'Batasan CHECK di SQL (daftar status/ruangan yang boleh, nilai tidak negatif) tidak diperiksa ulang di RENTAK, kecuali jumlah barang persediaan (1–30). Aplikasi SIMPATI sendiri hanya mengirim nilai yang valid.',
        ];
    }

    public function tables(): array
    {
        $auth = ['auth'];
        $admin = ['role:admin'];
        $none = [];
        $now = 'now()';
        $uid = 'auth.uid()';
        // "baca" for everyone logged in; "kelola"/"*_admin" (for all) for the given roles.
        $managed = fn (array $who, array $extra = []) => array_merge([
            'access' => ['select' => $auth, 'insert' => $who, 'update' => $who, 'delete' => $who],
        ], $extra);
        $manual = fn (string $key) => ['primary_key' => $key, 'id_type' => 'manual'];
        $uuid = ['primary_key' => 'id', 'id_type' => 'uuid'];
        $serial = ['primary_key' => 'id', 'id_type' => 'bigint'];
        $workflow = fn (string $status) => ['status' => $status, 'riwayat' => [], 'dibuat_oleh' => $uid, 'dibuat_pada' => $now];

        return [
            'pengaturan' => $manual('kunci') + ['access' => ['select' => $auth, 'insert' => $none, 'update' => $admin, 'delete' => $none]],
            'pegawai' => $managed($admin, $serial + ['unique_keys' => [['nama']], 'defaults' => ['aktif' => true]]),
            'klasifikasi' => $managed($admin, $manual('kode')),
            'profiles' => $manual('id') + ['unique_keys' => [['username']], 'defaults' => ['role' => 'pegawai'],
                'access' => ['select' => $auth, 'insert' => $none, 'update' => $admin, 'delete' => $none]],
            'nomor_counter' => $managed($admin, $manual('jenis,tahun') + ['defaults' => ['terakhir' => 0]]),
            // Numbers only through ambil_nomor; change/delete: admin or the letter's maker (register_ubah_pembuat).
            'register' => $serial + ['unique_keys' => [['jenis', 'nomor']], 'defaults' => ['dibuat_oleh' => $uid, 'dibuat_pada' => $now],
                'access' => ['select' => $auth, 'insert' => $none, 'update' => ['role:admin', 'owner:pembuat=nama'], 'delete' => ['role:admin', 'owner:pembuat=nama']]],
            'audit_log' => $serial + ['defaults' => ['waktu' => $now, 'user_id' => $uid],
                'access' => ['select' => $admin, 'insert' => $none, 'update' => $none, 'delete' => $none]],
            'ruangan' => $uuid + ['defaults' => ['dibuat_oleh' => $uid, 'dibuat_pada' => $now],
                'access' => ['select' => $auth, 'insert' => ['owner:dibuat_oleh'], 'update' => ['role:admin', 'owner:dibuat_oleh'], 'delete' => ['role:admin', 'owner:dibuat_oleh']]],
            'riwayat_hapus' => $serial + ['defaults' => ['dihapus_pada' => $now],
                'access' => ['select' => $auth, 'insert' => $none, 'update' => $none, 'delete' => $none]],
            'format_nomor' => $managed($admin, $manual('jenis')),
            'pengajuan_keuangan' => $uuid + ['defaults' => $workflow('Pengecekan oleh SPK'),
                'access' => ['select' => $auth, 'insert' => ['owner:dibuat_oleh'], 'update' => ['role:pegawai_keuangan'], 'delete' => ['role:admin,pegawai_keuangan']]],
            'pengumuman' => $managed($admin, $uuid + ['defaults' => ['tanggal' => 'today()', 'jenis' => 'info', 'aktif' => true, 'dibuat_pada' => $now]]),
            'anggaran' => $managed($admin, $uuid + ['defaults' => ['pagu' => 0, 'realisasi' => 0, 'urut' => 0, 'diperbarui' => $now]]),
            'link_aplikasi' => $managed($admin, $uuid + ['defaults' => ['urut' => 0, 'dibuat_pada' => $now]]),
            'tim_referensi' => $managed($admin, $manual('nama') + ['defaults' => ['urut' => 0, 'dibuat_pada' => $now]]),
            'hari_libur' => $managed($admin, $manual('tanggal')),
            'anggaran_persediaan' => $managed(['role:admin,pegawai_keuangan'], $uuid + ['unique_keys' => [['tahun', 'output']],
                'defaults' => ['anggaran' => 0, 'sisa' => 0, 'urut' => 0, 'diperbarui' => $now]]),
            'persediaan_permintaan' => $uuid + ['defaults' => $workflow('Barang Diajukan oleh Pegawai'),
                'access' => ['select' => $auth, 'insert' => ['owner:dibuat_oleh'], 'update' => ['role:pegawai_bmn'], 'delete' => ['role:pegawai_bmn']]],
            'perjadin' => $uuid + ['defaults' => ['biaya_pergi' => 0, 'biaya_pulang' => 0, 'taksi_asal' => 0, 'taksi_tujuan' => 0,
                'hari_uang_harian' => 0, 'tarif_harian' => self::TARIF_HARIAN, 'uang_harian' => 0, 'menginap' => false, 'lama_menginap' => 0,
                'biaya_hotel' => 0, 'total' => 0] + $workflow('Verifikasi Dokumen'),
                'access' => ['select' => $auth, 'insert' => ['owner:dibuat_oleh'], 'update' => ['role:admin,pegawai_keuangan'], 'delete' => ['role:admin,pegawai_keuangan']]],
        ];
    }

    // ---- Triggers --------------------------------------------------------------------------

    public function beforeInsert(AppDatabase $db, HostedAppTable $table, array &$row, Caller $caller): void
    {
        $nama = self::nama($caller);
        switch ($table->name) {
            case 'pengajuan_keuangan': // pk_trg() on insert
                $row['pegawai'] = $nama ?? ($row['pegawai'] ?? null);
                $year = substr((string) ($row['tgl_serah'] ?? ''), 0, 4);
                $row['no_urut'] = self::maxOf($db, 'pengajuan_keuangan', 'no_urut', fn ($r) => substr((string) ($r['tgl_serah'] ?? ''), 0, 4) === $year) + 1;
                $row['riwayat'] = [self::historyEntry($row['status'] ?? null, $nama)];
                break;

            case 'perjadin': // pd_trg() on insert
                $row['pegawai'] = $nama ?? ($row['pegawai'] ?? null);
                $row['status'] = 'Verifikasi Dokumen';
                $row['catatan'] = null;
                $row['tarif_harian'] = self::TARIF_HARIAN;
                $year = gmdate('Y');
                $row['no_urut'] = self::maxOf($db, 'perjadin', 'no_urut', fn ($r) => substr((string) ($r['dibuat_pada'] ?? ''), 0, 4) === $year) + 1;
                self::perjadinTotals($row);
                $row['riwayat'] = [self::historyEntry($row['status'], $nama)];
                break;

            case 'persediaan_permintaan': // pp_trg() on insert
                self::checkItems($row, true);
                $today = now('Asia/Jakarta');
                if ($today->isoWeekday() !== 1) {
                    throw self::raise('Pengajuan barang hanya dibuka pada hari Senin');
                }
                $pickup = $today->copy()->startOfDay()->addDays(7);
                while ($pickup->isoWeekday() > 5 || $db->find('hari_libur', $pickup->toDateString()) !== null) {
                    $pickup->addDay();
                }
                $row['tgl_ambil'] = $pickup->toDateString();
                $row['status'] = 'Barang Diajukan oleh Pegawai';
                $row['riwayat'] = [self::historyEntry($row['status'], $nama)];
                break;
        }
    }

    public function beforeUpdate(AppDatabase $db, HostedAppTable $table, array $old, array &$new, Caller $caller): bool
    {
        switch ($table->name) {
            case 'register': // perbarui_nomor_bulan(): the month in the number follows a changed date
                if (($new['tanggal'] ?? null) !== ($old['tanggal'] ?? null)) {
                    $pola = $db->find('format_nomor', (string) ($new['jenis'] ?? ''))['pola'] ?? null;
                    if ($pola !== null && str_contains((string) $pola, '{bulan')) {
                        $new['nomor'] = self::bangunNomor($db, (string) $new['jenis'], (int) ($new['urut'] ?? 0), $new['sisipan'] ?? null, $new['klasifikasi'] ?? null, (string) $new['tanggal'], (int) ($new['tahun'] ?? 0));
                    }
                }
                break;

            case 'pengajuan_keuangan': // pk_trg() on update
                foreach (['no_urut', 'dibuat_oleh', 'dibuat_pada'] as $column) {
                    $new[$column] = $old[$column] ?? null;
                }
                $new['riwayat'] = self::history($old, $new, $caller);
                break;

            case 'perjadin': // pd_trg() on update
                foreach (['no_urut', 'pegawai', 'tarif_harian', 'dibuat_oleh', 'dibuat_pada'] as $column) {
                    $new[$column] = $old[$column] ?? null;
                }
                self::perjadinTotals($new);
                $new['riwayat'] = self::history($old, $new, $caller);
                break;

            case 'persediaan_permintaan': // pp_trg() on update
                self::checkItems($new, false);
                foreach (['dibuat_oleh', 'dibuat_pada'] as $column) {
                    $new[$column] = $old[$column] ?? null;
                }
                $new['riwayat'] = self::history($old, $new, $caller);
                break;
        }

        return true;
    }

    public function afterInsert(AppDatabase $db, HostedAppTable $table, array $row, Caller $caller): void
    {
        if ($table->name === 'register') {
            self::audit($db, 'INSERT', $row, $caller);
        }
    }

    public function afterUpdate(AppDatabase $db, HostedAppTable $table, array $old, array $new, Caller $caller): void
    {
        if ($table->name === 'register') {
            self::audit($db, 'UPDATE', $new, $caller);
        }
    }

    public function afterDelete(AppDatabase $db, HostedAppTable $table, array $row, Caller $caller): void
    {
        if ($table->name !== 'register') {
            return;
        }
        self::audit($db, 'DELETE', $row, $caller);
        if ($db->findTable('riwayat_hapus')) { // log_hapus_register()
            $db->insert('riwayat_hapus', [[
                'jenis' => $row['jenis'] ?? null,
                'nomor' => $row['nomor'] ?? null,
                'tanggal' => $row['tanggal'] ?? null,
                'perihal' => $row['perihal'] ?? null,
                'uraian' => $row['uraian'] ?? null,
                'tim' => $row['tim'] ?? null,
                'pembuat' => $row['pembuat'] ?? null,
                'dihapus_oleh' => self::nama($caller) ?? '(sistem)',
                'dihapus_oleh_id' => $caller->uid(),
                'data' => (object) $row,
            ]], new Query(), new Prefer(), $caller->elevated());
        }
    }

    // ---- Functions (db.rpc) ------------------------------------------------------------------

    /** login_email(p_id): the email of the profile with this username, before login. */
    public function loginEmail(array $args, Caller $caller, AppDatabase $db): ?string
    {
        $id = mb_strtolower(trim((string) ($args['p_id'] ?? '')));
        foreach ($db->rows('profiles') as $profile) {
            if (isset($profile['username']) && mb_strtolower((string) $profile['username']) === $id) {
                return $profile['email'] ?? null;
            }
        }

        return null;
    }

    /** ambil_nomor(…): checks the form, takes the team from Referensi Pegawai, then ambil_nomor_auto. */
    public function ambilNomor(array $args, Caller $caller, AppDatabase $db): array
    {
        $this->granted($caller, 'ambil_nomor');
        if (self::blank($args['p_tanggal'] ?? null) === null) {
            throw self::raise('Tanggal wajib diisi');
        }
        $jenis = (string) ($args['p_jenis'] ?? '');
        $nama = self::nama($caller);
        $tim = null;
        foreach ($nama === null ? [] : $db->rows('pegawai') as $pegawai) {
            if (($pegawai['nama'] ?? null) === $nama) {
                $tim = $pegawai['tim'] ?? null;
                break;
            }
        }
        $tim = self::blank($tim) ?? self::blank($args['p_tim'] ?? null);
        if ($tim === null) {
            throw self::raise('Tim Anda belum diatur. Hubungi Admin untuk mengisi Tim di Pengaturan > Referensi Pegawai');
        }
        if (in_array($jenis, ['surat_keluar', 'surat_tugas'], true) && (self::blank($args['p_klas'] ?? null) === null || self::blank($args['p_perihal'] ?? null) === null)) {
            throw self::raise('Kode klasifikasi dan perihal wajib diisi');
        }
        if ($jenis === 'form_permintaan' && self::blank($args['p_perihal'] ?? null) === null) {
            throw self::raise('Judul form permintaan wajib diisi');
        }
        if ($jenis === 'sk_kpa' && (self::blank($args['p_output'] ?? null) === null || self::blank($args['p_uraian'] ?? null) === null)) {
            throw self::raise('Output dan uraian wajib diisi');
        }

        return $this->ambilNomorAuto(['p_tim' => $tim, 'p_link' => self::blank($args['p_link'] ?? null)] + $args, $caller, $db);
    }

    /**
     * ambil_nomor_auto(…): the next number for a document, by date.
     *
     * Per type and year: the candidate is one after the last number dated on
     * or before this date (or after "Lanjutkan dari Nomor", nomor_counter, if
     * higher). It is used if no plain number has it and it comes before the
     * first later-dated number (so a deleted number is reused in date order);
     * otherwise the letter gets the previous number with the next insertion
     * letter: 001A, 001B, … up to Z.
     */
    public function ambilNomorAuto(array $args, Caller $caller, AppDatabase $db): array
    {
        $this->granted($caller, 'ambil_nomor_auto');
        $tanggal = self::blank($args['p_tanggal'] ?? null);
        if ($tanggal === null) {
            throw self::raise('Tanggal wajib diisi');
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tanggal, $d) || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            throw new ApiError(400, '22007', 'invalid input syntax for type date: "' . $tanggal . '"');
        }
        $jenis = (string) ($args['p_jenis'] ?? '');
        $nama = self::nama($caller) ?? $caller->user?->email;
        $tahun = (int) $d[1];

        $db->lockTable('register'); // pg_advisory_xact_lock('nomor:' || jenis || ':' || tahun)
        $prev = 0;
        $next = null;
        $plain = [];
        $letters = [];
        foreach ($db->rows('register') as $r) {
            if (($r['jenis'] ?? null) !== $jenis || (int) ($r['tahun'] ?? 0) !== $tahun) {
                continue;
            }
            $urut = (int) ($r['urut'] ?? 0);
            if ((string) ($r['tanggal'] ?? '') <= $tanggal) {
                $prev = max($prev, $urut);
            } else {
                $next = $next === null ? $urut : min($next, $urut);
            }
            $sisipan = (string) ($r['sisipan'] ?? '');
            if ($sisipan === '') {
                $plain[$urut] = true;
            } else {
                $letters[$urut][] = $sisipan;
            }
        }
        $floor = 0;
        foreach ($db->rows('nomor_counter') as $counter) {
            if (($counter['jenis'] ?? null) === $jenis && (int) ($counter['tahun'] ?? 0) === $tahun) {
                $floor = (int) ($counter['terakhir'] ?? 0);
            }
        }

        $candidate = max($prev, $floor) + 1;
        if (! isset($plain[$candidate]) && ($next === null || $candidate < $next)) {
            [$urut, $sisipan] = [$candidate, ''];
        } else {
            $urut = $prev;
            $last = isset($letters[$urut]) ? max($letters[$urut]) : null;
            if ($last === null) {
                $sisipan = 'A';
            } elseif (ord($last) >= 90) {
                throw self::raise('Sisipan untuk nomor ' . $urut . ' sudah habis (A sampai Z)');
            } else {
                $sisipan = chr(ord($last) + 1);
            }
        }

        $klas = $args['p_klas'] ?? null;
        if ($klas !== null && $db->find('klasifikasi', (string) $klas) === null) { // register.klasifikasi references klasifikasi(kode)
            throw new ApiError(409, '23503',
                'insert or update on table "register" violates foreign key constraint "register_klasifikasi_fkey"',
                'Key (klasifikasi)=(' . $klas . ') is not present in table "klasifikasi".');
        }

        [$stored] = $db->insert('register', [[
            'jenis' => $jenis,
            'tahun' => $tahun,
            'urut' => $urut,
            'sisipan' => $sisipan,
            'nomor' => self::bangunNomor($db, $jenis, $urut, $sisipan, $klas, $tanggal, $tahun),
            'pembuat' => $nama,
            'tanggal' => $tanggal,
            'perihal' => $args['p_perihal'] ?? null,
            'tim' => $args['p_tim'] ?? null,
            'klasifikasi' => $klas,
            'link' => $args['p_link'] ?? null,
            'output' => $args['p_output'] ?? null,
            'uraian' => $args['p_uraian'] ?? null,
        ]], new Query(), new Prefer(), $caller->elevated());

        return $stored;
    }

    /** tambah_pengguna(p_email, p_nama, p_role): a new account with password 123456, and its profile (baru_user). */
    public function tambahPengguna(array $args, Caller $caller, AppDatabase $db): ?string
    {
        $this->admin($caller, 'tambah_pengguna', 'Hanya administrator yang boleh menambah pengguna');
        $role = (string) ($args['p_role'] ?? 'pegawai');
        if (! in_array($role, self::ROLES, true)) {
            throw self::raise('Peran tidak valid');
        }
        $email = self::email($args['p_email'] ?? null);
        $auth = new AppAuth($db->app);
        if ($auth->findByEmail($email)) {
            throw self::raise('Email sudah terdaftar');
        }
        $nama = (string) ($args['p_nama'] ?? '');

        $user = new HostedAppUser([
            'uid' => (string) Str::uuid(),
            'email' => $email,
            'password' => AppAuth::hashPassword(self::DEFAULT_PASSWORD),
            'role' => $role,
            'user_metadata' => ['nama' => $nama === '' ? null : $nama],
        ]);
        $user->hosted_app_id = $db->app->id;
        $user->save();

        $db->insert('profiles', [[
            'id' => $user->uid,
            'nama' => $nama === '' ? $email : $nama,
            'email' => $email,
            'role' => $role,
        ]], new Query(), new Prefer(), $caller->elevated());

        return null;
    }

    /** ubah_peran(p_id, p_role) */
    public function ubahPeran(array $args, Caller $caller, AppDatabase $db): ?string
    {
        $this->admin($caller, 'ubah_peran');
        $role = (string) ($args['p_role'] ?? '');
        if (! in_array($role, self::ROLES, true)) {
            throw self::raise('Peran tidak valid');
        }
        $id = (string) ($args['p_id'] ?? '');
        if ($id === $caller->uid() && $role !== 'admin') {
            throw self::raise('Anda tidak bisa menurunkan peran akun sendiri');
        }
        $db->update('profiles', Query::eq(['id' => $id]), ['role' => $role], $caller->elevated());
        HostedAppUser::where('hosted_app_id', $db->app->id)->where('uid', $id)->update(['role' => $role]);

        return null;
    }

    /** ubah_pengguna(p_id, p_email, p_nama, p_username, p_role): checks in the SQL's order. */
    public function ubahPengguna(array $args, Caller $caller, AppDatabase $db): ?string
    {
        $this->admin($caller, 'ubah_pengguna');
        $role = (string) ($args['p_role'] ?? '');
        if (! in_array($role, self::ROLES, true)) {
            throw self::raise('Peran tidak valid');
        }
        $email = self::email($args['p_email'] ?? null);
        $nama = trim((string) ($args['p_nama'] ?? ''));
        if ($nama === '') {
            throw self::raise('Nama pegawai wajib diisi');
        }
        $username = mb_strtolower(trim((string) ($args['p_username'] ?? '')));
        $username = $username === '' ? null : $username;
        if ($username !== null && ! preg_match('/^[a-z0-9._-]{3,}$/', $username)) {
            throw self::raise('Username minimal 3 karakter: huruf kecil, angka, titik, atau strip');
        }
        $id = (string) ($args['p_id'] ?? '');
        if ($id === $caller->uid() && $role !== 'admin') {
            throw self::raise('Anda tidak bisa menurunkan peran akun sendiri');
        }
        $other = (new AppAuth($db->app))->findByEmail($email);
        if ($other && $other->uid !== $id) {
            throw self::raise('Email sudah dipakai pengguna lain');
        }
        foreach ($username === null ? [] : $db->rows('profiles') as $profile) {
            if (($profile['id'] ?? null) !== $id && mb_strtolower((string) ($profile['username'] ?? '')) === $username) {
                throw self::raise('Username sudah dipakai pengguna lain');
            }
        }
        $user = (new AppAuth($db->app))->findByUid($id);
        if (! $user) {
            throw self::raise('Pengguna tidak ditemukan');
        }
        $user->email = $email;
        $user->role = $role;
        $user->save();
        $db->update('profiles', Query::eq(['id' => $id]), ['email' => $email, 'nama' => $nama, 'username' => $username, 'role' => $role], $caller->elevated());

        return null;
    }

    /** hapus_pengguna(p_id): the profile goes with it (on delete cascade); data the user made stays. */
    public function hapusPengguna(array $args, Caller $caller, AppDatabase $db): ?string
    {
        $this->admin($caller, 'hapus_pengguna');
        $id = (string) ($args['p_id'] ?? '');
        if ($id === $caller->uid()) {
            throw self::raise('Anda tidak bisa menghapus akun sendiri');
        }
        $profile = $db->find('profiles', $id);
        if (($profile['role'] ?? null) === 'admin') {
            $admins = count(array_filter($db->rows('profiles'), fn ($p) => ($p['role'] ?? null) === 'admin'));
            if ($admins <= 1) {
                throw self::raise('Admin terakhir tidak boleh dihapus');
            }
        }
        $user = (new AppAuth($db->app))->findByUid($id);
        if (! $user) {
            throw self::raise('Pengguna tidak ditemukan');
        }
        $system = $caller->elevated();
        $db->delete('profiles', Query::eq(['id' => $id]), $system);
        foreach (self::CREATED_BY as $table) { // dibuat_oleh … references auth.users on delete set null
            if ($db->findTable($table)) {
                $db->update($table, Query::eq(['dibuat_oleh' => $id]), ['dibuat_oleh' => null], Caller::system());
            }
        }
        HostedAppRefreshToken::where('hosted_app_id', $db->app->id)->where('user_uid', $user->uid)->delete();
        $user->delete();

        return null;
    }

    /** reset_sandi(p_id): password back to 123456. */
    public function resetSandi(array $args, Caller $caller, AppDatabase $db): ?string
    {
        $this->admin($caller, 'reset_sandi');
        $user = (new AppAuth($db->app))->findByUid((string) ($args['p_id'] ?? ''));
        if ($user) {
            $user->password = AppAuth::hashPassword(self::DEFAULT_PASSWORD);
            $user->save();
        }

        return null;
    }

    // ------------------------------------------------------------------------------------

    /** bangun_nomor(): the format's placeholders, replaced in this order. */
    private static function bangunNomor(AppDatabase $db, string $jenis, int $urut, mixed $sisipan, mixed $klas, string $tanggal, int $tahun): string
    {
        $pola = $db->find('format_nomor', $jenis)['pola'] ?? null;
        if ($pola === null) {
            throw self::raise('Format nomor untuk ' . $jenis . ' belum diatur (Pengaturan > Format Nomor)');
        }
        $month = (int) substr($tanggal, 5, 2);

        return str_replace(
            ['{urut3}', '{urut}', '{sisipan}', '{klas}', '{bulan2}', '{bulan}', '{tahun}'],
            [str_pad((string) $urut, 3, '0', STR_PAD_LEFT), (string) $urut, (string) ($sisipan ?? ''), (string) ($klas ?? ''), sprintf('%02d', $month), (string) $month, (string) $tahun],
            (string) $pola
        );
    }

    /** audit(): a row in audit_log for every change to register. */
    private static function audit(AppDatabase $db, string $action, array $row, Caller $caller): void
    {
        if ($db->findTable('audit_log')) {
            $db->insert('audit_log', [['aksi' => $action, 'tabel' => 'register', 'data' => (object) $row]], new Query(), new Prefer(), $caller->elevated());
        }
    }

    /** pd_trg(): nights, daily allowance and total, never taken from the browser. */
    private static function perjadinTotals(array &$row): void
    {
        // By reference: the totals must see the hotel fields cleared just below.
        $int = function (string $column) use (&$row): int {
            return (int) round((float) ($row[$column] ?? 0));
        };
        if (! empty($row['menginap'])) {
            $row['lama_menginap'] = max($int('lama_hari') - 1, 0);
        } else {
            $row['lama_menginap'] = 0;
            $row['nama_hotel'] = null;
            $row['biaya_hotel'] = 0;
        }
        $row['uang_harian'] = $int('hari_uang_harian') * $int('tarif_harian');
        $row['total'] = $int('biaya_pergi') + $int('biaya_pulang') + $int('taksi_asal') + $int('taksi_tujuan') + $row['uang_harian'] + $int('biaya_hotel');
    }

    /** pp_trg() item checks, and the items CHECK constraint (1 to 30 items). */
    private static function checkItems(array $row, bool $inserting): void
    {
        $items = $row['items'] ?? null;
        if (! is_array($items) || count($items) < 1 || count($items) > 30) {
            throw new ApiError(400, '23514', 'new row for relation "persediaan_permintaan" violates check constraint "persediaan_permintaan_items_check"');
        }
        foreach ($items as $item) {
            $item = (array) $item;
            if (trim((string) ($item['nama'] ?? '')) === '') {
                throw self::raise('Nama barang tidak boleh kosong');
            }
            // v->>'qty' ~ '^\d+$': a whole JSON number or a string of digits (2.0 prints as "2.0" and fails).
            $qty = $item['qty'] ?? null;
            $whole = is_int($qty) ? $qty >= 0 : (is_string($qty) && preg_match('/^\d+$/', $qty));
            if (! $whole || (int) $qty < 1) {
                throw self::raise('Kuantitas harus berupa angka bulat minimal 1');
            }
            if ($inserting && trim((string) ($item['satuan'] ?? '')) === '') {
                throw self::raise('Satuan barang tidak boleh kosong');
            }
        }
    }

    /** The status history: one more entry when the status changed, else exactly the old one. */
    private static function history(array $old, array $new, Caller $caller): array
    {
        $history = is_array($old['riwayat'] ?? null) ? $old['riwayat'] : [];
        if (($new['status'] ?? null) !== ($old['status'] ?? null)) {
            $history[] = self::historyEntry($new['status'] ?? null, self::nama($caller));
        }

        return $history;
    }

    private static function historyEntry(mixed $status, ?string $nama): array
    {
        $now = now('Asia/Jakarta');

        return ['status' => $status, 'tgl' => $now->toDateString(), 'jam' => $now->format('H:i'), 'oleh' => $nama ?? '-'];
    }

    private static function maxOf(AppDatabase $db, string $table, string $column, \Closure $where): int
    {
        $max = 0;
        foreach ($db->rows($table) as $row) {
            if ($where($row)) {
                $max = max($max, (int) ($row[$column] ?? 0));
            }
        }

        return $max;
    }

    /** The caller's profiles.nama, or null. */
    private static function nama(Caller $caller): ?string
    {
        $nama = $caller->profile()['nama'] ?? null;

        return $nama === null ? null : (string) $nama;
    }

    /** lower(trim(email)) matching '^\S+@\S+\.\S+$'. */
    private static function email(mixed $email): string
    {
        $email = mb_strtolower(trim((string) $email));
        if (! preg_match('/^\S+@\S+\.\S+$/u', $email)) {
            throw self::raise('Format email tidak valid');
        }

        return $email;
    }

    /** Functions revoked from anon: a guest gets PostgREST's permission error. */
    private function granted(Caller $caller, string $function): void
    {
        if (! $caller->isAuthenticated()) {
            throw new ApiError(401, '42501', 'permission denied for function ' . $function);
        }
    }

    /** "if peran() is distinct from 'admin' then raise exception …" */
    private function admin(Caller $caller, string $function, string $message = 'Hanya administrator'): void
    {
        $this->granted($caller, $function);
        if ($caller->role() !== 'admin') {
            throw self::raise($message);
        }
    }

    /** RAISE EXCEPTION in plpgsql: PostgREST answers 400 with code P0001. */
    private static function raise(string $message): ApiError
    {
        return new ApiError(400, 'P0001', $message);
    }

    /** Empty or whitespace-only counts as not given (coalesce(trim(x), '') = ''). */
    private static function blank(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
