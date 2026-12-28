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
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * SIMPATI - 2171 (Subbagian Umum BPS Kota Batam): its Supabase SQL functions,
 * triggers and RLS policies, re-implemented in PHP.
 *
 * Follows SIMPATI's install script "sql_lengkap_simpati.sql" plus
 * "patch-catatan-pengaduan.sql" (December 2026: manual numbering, Matriks
 * Pegawai, Pengaduan Umum with notes, the pegawai_bmn role renamed to
 * pegawai_subbagian_umum): every function, its checks and error messages,
 * and the table rules. Comments name the SQL object each part replaces.
 */
final class SimpatiPack extends FunctionPack
{
    /** Password of new accounts and of "reset sandi" (crypt('123456', …) in the SQL). */
    public const DEFAULT_PASSWORD = '123456';

    public const ROLES = ['admin', 'pegawai', 'pegawai_keuangan', 'pegawai_subbagian_umum'];

    /** The role's name before the December 2026 script. */
    private const OLD_ROLE_UMUM = 'pegawai_bmn';

    private const UMUM = 'pegawai_subbagian_umum';

    /** pengaduan_umum.status, in order (the CHECK and simpati_jaga_aduan()). */
    private const ADUAN = ['Laporan Diterima', 'Sudah Ditindaklanjuti', 'Selesai'];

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
            'simpati_simpan_catatan' => 'simpanCatatan',
        ];
    }

    public function emulates(): array
    {
        return [
            ...array_keys($this->functions()),
            'peran', 'baru_user', 'bangun_nomor', 'audit', 'log_hapus_register', 'perbarui_nomor_bulan',
            'jaga_ubah_hapus', 'pk_trg', 'pp_trg', 'pd_trg',
            // ambil_nomor_manual is revoked from every app role: only ambil_nomor calls it.
            'ambil_nomor_manual', 'jaga_mode_nomor', 'mk_trg', 'simpati_jaga_aduan', 'simpati_identitas_catatan',
        ];
    }

    public function notes(): array
    {
        return [
            'Fungsi, trigger, dan aturan akses mengikuti skrip SQL Supabase SIMPATI (sql_lengkap_simpati + patch-catatan-pengaduan, Desember 2026).',
            'Pengaduan Umum: status hanya maju Laporan Diterima → Sudah Ditindaklanjuti (Pegawai Subbagian Umum) → Selesai (pelapor). Catatan pengaduan dibaca Admin, Pegawai Subbagian Umum, dan pelapor pengaduannya; ditulis lewat fungsi simpati_simpan_catatan.',
            'Setelah impor SQL, peran lama pegawai_bmn diubah menjadi pegawai_subbagian_umum, seperti perintah UPDATE di skrip SQL.',
            'Batasan CHECK di SQL (daftar status/ruangan/kategori yang boleh, nilai tidak negatif) tidak diperiksa ulang di RENTAK, kecuali jumlah barang persediaan (1–30) dan isi catatan pengaduan. Aplikasi SIMPATI sendiri hanya mengirim nilai yang valid.',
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
            // pengaturan_tambah / kelola / pengaturan_hapus (the RESTRICTIVE desk:% policies add nothing to admin-only).
            'pengaturan' => $managed($admin, $manual('kunci')),
            'pegawai' => $managed($admin, $serial + ['unique_keys' => [['nama']], 'defaults' => ['aktif' => true]]),
            'klasifikasi' => $managed($admin, $manual('kode')),
            'profiles' => $manual('id') + ['unique_keys' => [['username']], 'defaults' => ['role' => 'pegawai'],
                'access' => ['select' => $auth, 'insert' => $none, 'update' => $admin, 'delete' => $none]],
            'nomor_counter' => $managed($admin, $manual('jenis,tahun') + ['defaults' => ['terakhir' => 0]]),
            // Numbers only through ambil_nomor; change/delete: admin or the letter's maker (register_ubah_pembuat).
            'register' => $serial + ['unique_keys' => [['jenis', 'nomor']], 'defaults' => ['dibuat_oleh' => $uid, 'dibuat_pada' => $now, 'manual' => false],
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
                'access' => ['select' => $auth, 'insert' => ['owner:dibuat_oleh'], 'update' => ['role:' . self::UMUM], 'delete' => ['role:' . self::UMUM]]],
            'perjadin' => $uuid + ['defaults' => ['biaya_pergi' => 0, 'biaya_pulang' => 0, 'taksi_asal' => 0, 'taksi_tujuan' => 0,
                'hari_uang_harian' => 0, 'tarif_harian' => self::TARIF_HARIAN, 'uang_harian' => 0, 'menginap' => false, 'lama_menginap' => 0,
                'biaya_hotel' => 0, 'total' => 0] + $workflow('Verifikasi Dokumen'),
                'access' => ['select' => $auth, 'insert' => ['owner:dibuat_oleh'], 'update' => ['role:admin,pegawai_keuangan'], 'delete' => ['role:admin,pegawai_keuangan']]],
            'matriks_kegiatan' => $uuid + ['unique_keys' => [['pegawai', 'tanggal']], 'defaults' => ['dibuat_oleh' => $uid, 'dibuat_pada' => $now],
                'access' => ['select' => $auth, 'insert' => ['owner:dibuat_oleh'], 'update' => $admin, 'delete' => $admin]],
            'peraturan' => $managed($admin, $uuid + ['defaults' => ['urut' => 0, 'dibuat_pada' => $now]]),
            'simpati_syarat' => $manual('urut') + ['unique_keys' => [['kode', 'jenis']], 'access' => ['select' => $auth, 'insert' => $none, 'update' => $none, 'delete' => $none]],
            'simpati_tarif' => $manual('urut') + ['unique_keys' => [['pasal']], 'access' => ['select' => ['role:pegawai_keuangan'], 'insert' => $none, 'update' => $none, 'delete' => $none]],
            // aduan_baca / aduan_kirim / aduan_proses: the status conditions are checked in simpati_jaga_aduan below.
            'pengaduan_umum' => $uuid + ['defaults' => ['pelapor' => $uid, 'nama_pelapor' => '', 'detail' => '', 'status' => self::ADUAN[0], 'dibuat_pada' => $now, 'diperbarui' => $now],
                'access' => ['select' => ['role:admin,' . self::UMUM, 'owner:pelapor'], 'insert' => ['owner:pelapor'], 'update' => ['role:' . self::UMUM, 'owner:pelapor'], 'delete' => $none]],
            // catatan_baca: also the reporter of the pengaduan (canRead below); catatan_tambah: identity set by simpati_identitas_catatan.
            'catatan_pengaduan' => $uuid + ['defaults' => ['penulis' => $uid, 'dibuat_pada' => $now],
                'access' => ['select' => $auth, 'insert' => ['role:admin,' . self::UMUM], 'update' => $none, 'delete' => $none]],
        ];
    }

    // ---- Triggers --------------------------------------------------------------------------

    public function beforeInsert(AppDatabase $db, HostedAppTable $table, array &$row, Caller $caller): void
    {
        $nama = self::nama($caller);
        switch ($table->name) {
            case 'pengajuan_keuangan': // pk_trg() on insert
                $row['pegawai'] = $nama ?? ($row['pegawai'] ?? null);
                if ($caller->role() !== 'pegawai_keuangan') { // metode & catatan khusus Pegawai Keuangan
                    $row['metode'] = null;
                    $row['catatan'] = null;
                }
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
                self::perjadinDates($db, $row, null);
                $row['riwayat'] = [self::historyEntry($row['status'], $nama)];
                break;

            case 'matriks_kegiatan': // mk_trg() on insert
                if (! in_array($caller->role() ?? '', ['admin', 'pegawai_keuangan'], true) && ($row['pegawai'] ?? null) !== $nama) {
                    throw self::raise('Anda hanya boleh mencatat untuk diri sendiri.');
                }
                if (self::btrimNull($row['tim'] ?? null) === null) {
                    throw self::raise('Tim wajib dipilih.');
                }
                self::matriksFields($row);
                break;

            case 'pengaturan': // jaga_mode_nomor()
                self::checkModeNomor($row);
                break;

            case 'pengaduan_umum': // simpati_jaga_aduan() on insert
                $row['pelapor'] = $caller->uid();
                $profile = $caller->uid() === null ? null : $db->find('profiles', $caller->uid());
                if ($profile === null) {
                    throw self::raise('Profil pegawai tidak ditemukan');
                }
                $row['nama_pelapor'] = self::btrimNull($profile['nama'] ?? null) ?? 'Pegawai';
                $row['status'] = self::ADUAN[0];
                $row['diperbarui'] = AppDatabase::now();
                break;

            case 'catatan_pengaduan': // simpati_identitas_catatan(), and the isi CHECK
                $row['penulis'] = $caller->uid();
                $row['peran_penulis'] = $caller->role();
                $profile = $caller->uid() === null ? null : $db->find('profiles', $caller->uid());
                $row['nama_penulis'] = $profile === null ? null : (self::btrimNull($profile['nama'] ?? null) ?? 'Petugas');
                $row['isi'] = self::btrim($row['isi'] ?? null);
                if (! self::validNote($row['isi'])) {
                    throw new ApiError(400, '23514', 'new row for relation "catatan_pengaduan" violates check constraint "catatan_pengaduan_isi_check"');
                }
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
            case 'register': // perbarui_nomor_bulan(): the month in the number follows a changed date (not for manual numbers)
                if (empty($new['manual']) && ($new['tanggal'] ?? null) !== ($old['tanggal'] ?? null)) {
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
                if ($caller->role() !== 'pegawai_keuangan') {
                    $new['metode'] = $old['metode'] ?? null;
                    $new['catatan'] = $old['catatan'] ?? null;
                }
                $new['riwayat'] = self::history($old, $new, $caller);
                break;

            case 'perjadin': // pd_trg() on update
                foreach (['no_urut', 'pegawai', 'tarif_harian', 'dibuat_oleh', 'dibuat_pada'] as $column) {
                    $new[$column] = $old[$column] ?? null;
                }
                self::perjadinTotals($new);
                self::perjadinDates($db, $new, $old);
                $new['riwayat'] = self::history($old, $new, $caller);
                break;

            case 'matriks_kegiatan': // mk_trg() on update
                foreach (['pegawai', 'tanggal', 'dibuat_oleh', 'dibuat_pada'] as $column) {
                    $new[$column] = $old[$column] ?? null;
                }
                self::matriksFields($new);
                break;

            case 'pengaturan': // jaga_mode_nomor()
                self::checkModeNomor($new);
                break;

            case 'pengaduan_umum':
                $uid = $caller->uid();
                $umum = $caller->role() === self::UMUM;
                // aduan_proses USING: rows outside it stay untouched, without an error.
                if (! (($umum && ($old['status'] ?? null) === self::ADUAN[0]) || (($old['pelapor'] ?? null) === $uid && ($old['status'] ?? null) === self::ADUAN[1]))) {
                    return false;
                }
                // simpati_jaga_aduan() on update
                if (($old['status'] ?? null) === self::ADUAN[0] && ($new['status'] ?? null) === self::ADUAN[1] && $umum) {
                    $new['petugas'] = $uid;
                } elseif (($old['status'] ?? null) === self::ADUAN[1] && ($new['status'] ?? null) === self::ADUAN[2] && ($old['pelapor'] ?? null) === $uid) {
                    $new['petugas'] = $old['petugas'] ?? null;
                } else {
                    throw self::raise('Tindak lanjut hanya oleh Subbagian Umum. Hanya pelapor dapat menyelesaikan laporan setelah ditindaklanjuti.');
                }
                $new['diperbarui'] = AppDatabase::now();
                // aduan_proses WITH CHECK
                if (! (($umum && $new['status'] === self::ADUAN[1]) || (($new['pelapor'] ?? null) === $uid && $new['status'] === self::ADUAN[2]))) {
                    throw ApiError::forbidden('pengaduan_umum');
                }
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

    /** catatan_baca: Admin and Pegawai Subbagian Umum, or the reporter of the note's pengaduan. */
    public function canRead(AppDatabase $db, HostedAppTable $table, array $row, Caller $caller): bool
    {
        if ($table->name !== 'catatan_pengaduan' || in_array($caller->role(), ['admin', self::UMUM], true)) {
            return true;
        }
        $pengaduan = isset($row['pengaduan_id']) ? $db->find('pengaduan_umum', (string) $row['pengaduan_id']) : null;

        return $pengaduan !== null && $caller->uid() !== null && ($pengaduan['pelapor'] ?? null) === $caller->uid();
    }

    /**
     * The script's role UPDATEs, once its rules are in place (they name the
     * new role): pegawai_bmn becomes pegawai_subbagian_umum, and any other
     * unknown role becomes pegawai. Accounts keep the same role as their profile.
     */
    public function afterSqlImport(AppDatabase $db): array
    {
        $newRules = HostedAppTable::where('hosted_app_id', $db->app->id)->get()
            ->contains(fn (HostedAppTable $t) => str_contains(json_encode($t->access), self::UMUM));
        if (! $newRules || ! $db->findTable('profiles')) {
            return [];
        }
        $changed = [];
        foreach ($db->rows('profiles') as $profile) {
            $role = $profile['role'] ?? null;
            $to = $role === self::OLD_ROLE_UMUM ? self::UMUM : (in_array($role, self::ROLES, true) ? $role : 'pegawai');
            if ($to !== $role && isset($profile['id'])) {
                $db->update('profiles', Query::eq(['id' => $profile['id']]), ['role' => $to], Caller::system());
                HostedAppUser::where('hosted_app_id', $db->app->id)->where('uid', $profile['id'])->update(['role' => $to]);
                $changed[$role ?? '(kosong)'][] = $to;
            }
        }

        return array_map(fn ($from, $to) => count($to) . ' profil berperan "' . $from . '" diubah menjadi "' . $to[0] . '" (mengikuti perintah UPDATE di skrip SQL SIMPATI).',
            array_keys($changed), $changed);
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

        // Pengaturan > Penomoran: "otomatis" (default) or "manual" (the user types the number).
        $mode = $db->findTable('pengaturan') ? ($db->find('pengaturan', 'mode_nomor')['nilai'] ?? 'otomatis') : 'otomatis';
        $nomor = self::blank($args['p_nomor'] ?? null);
        $args = ['p_tim' => $tim, 'p_link' => self::blank($args['p_link'] ?? null)] + $args;
        if ($mode === 'manual') {
            if ($nomor === null) {
                throw self::raise('Penomoran manual: nomor surat wajib diisi');
            }

            return $this->ambilNomorManual(['p_nomor' => $nomor] + $args, $caller, $db);
        }
        if ($nomor !== null) {
            throw self::raise('Sistem penomoran sedang otomatis. Muat ulang halaman lalu coba lagi');
        }

        return $this->ambilNomorAuto($args, $caller, $db);
    }

    /**
     * ambil_nomor_manual(…): a number typed by the user (mode "manual"),
     * unique per type ignoring case; it has no place in the automatic
     * sequence (urut 0, manual = true). Only ambil_nomor calls it.
     */
    private function ambilNomorManual(array $args, Caller $caller, AppDatabase $db): array
    {
        if ($caller->uid() === null) {
            throw self::raise('Silakan login terlebih dahulu');
        }
        $tanggal = self::date($args['p_tanggal'] ?? null);
        $nomor = preg_replace('/\s+/u', ' ', self::btrim($args['p_nomor'] ?? null) ?? '');
        if ($nomor === '') {
            throw self::raise('Nomor surat wajib diisi');
        }
        if (mb_strlen($nomor) > 120) {
            throw self::raise('Nomor surat terlalu panjang (maksimal 120 karakter)');
        }
        $jenis = (string) ($args['p_jenis'] ?? '');

        $db->lockTable('register');
        foreach ($db->rows('register') as $r) {
            if (($r['jenis'] ?? null) === $jenis && mb_strtolower((string) ($r['nomor'] ?? '')) === mb_strtolower($nomor)) {
                throw self::raise('Nomor ' . $nomor . ' sudah terpakai');
            }
        }
        $klas = $args['p_klas'] ?? null;
        self::checkKlasifikasi($db, $klas);

        [$stored] = $db->insert('register', [[
            'jenis' => $jenis,
            'tahun' => (int) substr($tanggal, 0, 4),
            'urut' => 0,
            'sisipan' => '',
            'nomor' => $nomor,
            'pembuat' => self::nama($caller) ?? $caller->user?->email,
            'tanggal' => $tanggal,
            'perihal' => $args['p_perihal'] ?? null,
            'tim' => $args['p_tim'] ?? null,
            'klasifikasi' => $klas,
            'link' => $args['p_link'] ?? null,
            'output' => $args['p_output'] ?? null,
            'uraian' => $args['p_uraian'] ?? null,
            'manual' => true,
        ]], new Query(), new Prefer(), $caller->elevated());

        return $stored;
    }

    /**
     * ambil_nomor_auto(…): the next number for a document, by date.
     *
     * Per type and year: the candidate is one after the last number dated on
     * or before this date (or after "Lanjutkan dari Nomor", nomor_counter, if
     * higher). It is used if no plain number has it and it comes before the
     * first later-dated number (so a deleted number is reused in date order);
     * otherwise the letter gets the previous number with the next insertion
     * letter: 001A, 001B, … up to Z. Manual numbers take no part.
     */
    public function ambilNomorAuto(array $args, Caller $caller, AppDatabase $db): array
    {
        $this->granted($caller, 'ambil_nomor_auto');
        $tanggal = self::date($args['p_tanggal'] ?? null);
        $jenis = (string) ($args['p_jenis'] ?? '');
        $nama = self::nama($caller) ?? $caller->user?->email;
        $tahun = (int) substr($tanggal, 0, 4);

        $db->lockTable('register'); // pg_advisory_xact_lock('nomor:' || jenis || ':' || tahun)
        $prev = 0;
        $next = null;
        $plain = [];
        $letters = [];
        foreach ($db->rows('register') as $r) {
            if (($r['jenis'] ?? null) !== $jenis || (int) ($r['tahun'] ?? 0) !== $tahun || ! empty($r['manual'])) {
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
        self::checkKlasifikasi($db, $klas);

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
            'manual' => false,
        ]], new Query(), new Prefer(), $caller->elevated());

        return $stored;
    }

    /**
     * simpati_simpan_catatan(p_pengaduan_id, p_isi, p_permintaan): a note on
     * a pengaduan by Admin or Pegawai Subbagian Umum. p_permintaan is the
     * browser's request id: sending the same note again (a retry) returns the
     * same id instead of a second note. Security invoker: the insert follows
     * the table's rules and simpati_identitas_catatan().
     */
    public function simpanCatatan(array $args, Caller $caller, AppDatabase $db): string
    {
        $this->granted($caller, 'simpati_simpan_catatan');
        $pengaduanId = self::uuid($args['p_pengaduan_id'] ?? null);
        $permintaan = self::uuid($args['p_permintaan'] ?? null);
        $isi = $args['p_isi'] ?? null;
        if (! in_array($caller->role() ?? '', ['admin', self::UMUM], true)) {
            throw new ApiError(403, '42501', 'Akun tidak berhak menulis catatan.');
        }
        if ($permintaan === null || ! self::validNote(self::btrim($isi))) {
            throw new ApiError(400, '22023', 'Catatan atau ID permintaan tidak valid.');
        }
        if ($pengaduanId === null || $db->find('pengaduan_umum', $pengaduanId) === null) {
            throw new ApiError(500, 'P0002', 'Pengaduan tidak ditemukan.'); // PostgREST answers P0* (but P0001) with 500
        }
        $isi = self::btrim($isi);

        $db->lockTable('catatan_pengaduan');
        $existing = $db->find('catatan_pengaduan', $permintaan); // on conflict (id) do nothing
        if ($existing === null) {
            $db->insert('catatan_pengaduan', [['id' => $permintaan, 'pengaduan_id' => $pengaduanId, 'isi' => $isi]], new Query(), new Prefer(), $caller);

            return $permintaan;
        }
        if (($existing['penulis'] ?? null) === $caller->uid() && ($existing['pengaduan_id'] ?? null) === $pengaduanId && ($existing['isi'] ?? null) === $isi) {
            return $permintaan;
        }
        throw new ApiError(409, '23505', 'ID permintaan sudah digunakan untuk catatan berbeda.');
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

    /**
     * pd_trg(): tgl_selesai = tgl_mulai + lama_hari - 1; when the dates are new
     * or changed, no cuti/translok in Matriks Pegawai and no other trip of the
     * same pegawai on those days.
     */
    private static function perjadinDates(AppDatabase $db, array &$row, ?array $old): void
    {
        $mulai = self::blank($row['tgl_mulai'] ?? null);
        $lama = $row['lama_hari'] ?? null;
        if ($mulai === null) {
            $row['tgl_selesai'] = null;

            return;
        }
        $mulai = self::date($mulai);
        $row['tgl_mulai'] = $mulai;
        if (! is_numeric($lama)) { // date + NULL is NULL, and nothing overlaps NULL
            $row['tgl_selesai'] = null;

            return;
        }
        $selesai = Carbon::parse($mulai)->addDays((int) $lama - 1)->toDateString();
        $row['tgl_selesai'] = $selesai;
        if ($old !== null && $mulai === substr((string) ($old['tgl_mulai'] ?? ''), 0, 10) && (string) (int) $lama === (string) ($old['lama_hari'] ?? '')) {
            return;
        }
        $pegawai = $row['pegawai'] ?? null;
        $dmy = fn (string $date) => Carbon::parse($date)->format('d-m-Y');

        $clash = $db->findTable('matriks_kegiatan') ? collect($db->rows('matriks_kegiatan'))
            ->filter(fn ($m) => $pegawai !== null && ($m['pegawai'] ?? null) === $pegawai && in_array($m['jenis'] ?? null, ['cuti', 'translok'], true)
                && (string) ($m['tanggal'] ?? '') >= $mulai && (string) ($m['tanggal'] ?? '') <= $selesai)
            ->sortBy('tanggal')->first() : null;
        if ($clash !== null) {
            throw self::raise('Perjalanan dinas bentrok dengan Matriks Pegawai pada ' . $dmy($clash['tanggal']) . ' (' . ($clash['jenis'] === 'cuti' ? 'cuti' : 'translok')
                . '). Pegawai yang cuti atau sudah translok tidak bisa perjadin di hari yang sama.');
        }
        foreach ($db->rows('perjadin') as $p) {
            if ($pegawai !== null && ($p['pegawai'] ?? null) === $pegawai && ($p['id'] ?? null) !== ($row['id'] ?? null)
                && self::blank($p['tgl_mulai'] ?? null) !== null && self::blank($p['tgl_selesai'] ?? null) !== null
                && (string) $p['tgl_mulai'] <= $selesai && (string) $p['tgl_selesai'] >= $mulai) {
                throw self::raise('Pegawai ini sudah punya perjalanan dinas lain pada ' . $dmy($p['tgl_mulai']) . ' s.d. ' . $dmy($p['tgl_selesai']) . ' (tanggalnya bertumpuk).');
            }
        }
    }

    /** mk_trg(): text fields trimmed (empty = NULL); no activity name for cuti, required for translok and perjadin. */
    private static function matriksFields(array &$row): void
    {
        foreach (['tim', 'kegiatan', 'keterangan'] as $column) {
            $row[$column] = self::btrimNull($row[$column] ?? null);
        }
        if (($row['jenis'] ?? null) === 'cuti') {
            $row['kegiatan'] = null;
        }
        if (in_array($row['jenis'] ?? null, ['translok', 'perjadin'], true) && $row['kegiatan'] === null) {
            throw self::raise('Nama kegiatan wajib diisi untuk translok dan perjadin.');
        }
    }

    /** jaga_mode_nomor() */
    private static function checkModeNomor(array $row): void
    {
        if (($row['kunci'] ?? null) === 'mode_nomor' && ($row['nilai'] ?? null) !== null && ! in_array($row['nilai'], ['otomatis', 'manual'], true)) {
            throw self::raise('Mode penomoran harus otomatis atau manual');
        }
    }

    /** register.klasifikasi references klasifikasi(kode). */
    private static function checkKlasifikasi(AppDatabase $db, mixed $klas): void
    {
        if ($klas !== null && $db->find('klasifikasi', (string) $klas) === null) {
            throw new ApiError(409, '23503',
                'insert or update on table "register" violates foreign key constraint "register_klasifikasi_fkey"',
                'Key (klasifikasi)=(' . $klas . ') is not present in table "klasifikasi".');
        }
    }

    /** catatan_pengaduan's isi CHECK: 1 to 1500 characters, not only whitespace. */
    private static function validNote(?string $isi): bool
    {
        return $isi !== null && mb_strlen($isi) >= 1 && mb_strlen($isi) <= 1500 && preg_match('/[^[:space:]]/u', $isi) === 1;
    }

    /** A date argument as Postgres reads it: required, YYYY-MM-DD. */
    private static function date(mixed $value): string
    {
        $date = self::blank($value);
        if ($date === null) {
            throw self::raise('Tanggal wajib diisi');
        }
        $date = substr($date, 0, 10);
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            throw new ApiError(400, '22007', 'invalid input syntax for type date: "' . $value . '"');
        }

        return $date;
    }

    /** A uuid argument: null stays null; anything else must be a uuid (else Postgres' cast error). */
    private static function uuid(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new ApiError(400, '22P02', 'invalid input syntax for type uuid: "' . (is_scalar($value) ? $value : json_encode($value)) . '"');
        }

        return strtolower($value);
    }

    /** btrim(x) / trim(x): spaces only, as in Postgres. */
    private static function btrim(mixed $value): ?string
    {
        return $value === null ? null : trim((string) $value, ' ');
    }

    /** nullif(btrim(coalesce(x, '')), '') */
    private static function btrimNull(mixed $value): ?string
    {
        $value = self::btrim($value);

        return $value === null || $value === '' ? null : $value;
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
