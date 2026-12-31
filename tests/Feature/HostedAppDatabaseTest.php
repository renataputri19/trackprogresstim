<?php

namespace Tests\Feature;

use App\Models\HostedApp;
use App\Models\HostedAppFile;
use App\Models\HostedAppRow;
use App\Models\HostedAppSnapshot;
use App\Models\HostedAppTable;
use App\Models\HostedAppUser;
use App\Models\User;
use App\Services\HostedDb\AppAuth;
use App\Services\HostedDb\AppDatabase;
use App\Services\HostedDb\Caller;
use App\Services\HostedDb\DataTransfer;
use App\Services\HostedDb\Prefer;
use App\Services\HostedDb\Query;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * App databases for hosted apps: the Supabase-compatible API at
 * /{category}/{year}/{slug}/_db, the SIMPATI function pack, and the
 * IT-staff Database page (Simpan Data Prod, import, copy, tables, accounts).
 *
 * In-memory SQLite with only the tables involved. The same calls were also
 * run with the real supabase-js 2.45.4 against a local server.
 */
class HostedAppDatabaseTest extends TestCase
{
    private User $it;

    private User $pegawaiRentak;

    private HostedApp $hosted;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_it_staff')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_27_000001_create_hosted_apps_tables.php'))->up();
        (require database_path('migrations/2026_11_27_000002_create_hosted_app_database_tables.php'))->up();
        (require database_path('migrations/2026_12_31_000001_add_dashboard_fields_to_hosted_apps.php'))->up();

        $this->it = User::forceCreate(['name' => 'IT', 'email' => 'it@bps.go.id', 'password' => bcrypt('x'), 'is_it_staff' => true]);
        $this->pegawaiRentak = User::forceCreate(['name' => 'Pegawai', 'email' => 'p@bps.go.id', 'password' => bcrypt('x')]);
        $this->hosted = $this->makeApp('demo');
    }

    protected function prepareUrlForRequest($uri)
    {
        $url = parent::prepareUrlForRequest($uri);

        return $uri !== '/' && str_ends_with($uri, '/') ? $url . '/' : $url;
    }

    // ---- helpers ------------------------------------------------------------

    private function makeApp(string $slug, ?string $pack = 'simpati', array $attrs = []): HostedApp
    {
        $app = HostedApp::create($attrs + ['name' => ucfirst($slug), 'category' => 'app', 'year' => 2026, 'slug' => $slug, 'visibility' => 'public', 'is_active' => true]);
        $app->putFile('index.html', "<script>const SB_DIRECT=new URL('_db',location.href).href</script>", 'text/html; charset=utf-8');
        $db = AppDatabase::enable($app, $pack);
        if ($pack === 'simpati') {
            $this->account($app, 'admin@uji.test', 'Admin Uji', 'admin', 'admin');
            $this->account($app, 'budi@uji.test', 'Budi', 'pegawai', 'budi');
            $this->account($app, 'sari@uji.test', 'Sari', 'pegawai_keuangan');
            $sys = Caller::system();
            $db->insert('klasifikasi', [['kode' => 'KA.110', 'uraian' => 'Arsip']], new Query(), new Prefer(), $sys);
            $db->insert('format_nomor', [
                ['jenis' => 'surat_keluar', 'pola' => 'B-{urut3}{sisipan}/21710/{klas}/{tahun}'],
                ['jenis' => 'form_permintaan', 'pola' => '{urut}/21710/FP/{bulan2}/{tahun}'],
            ], new Query(), new Prefer(), $sys);
            $db->insert('pegawai', [['nama' => 'Budi', 'tim' => 'Sosial', 'aktif' => true]], new Query(), new Prefer(), $sys);
        }

        return $app->fresh();
    }

    private function account(HostedApp $app, string $email, string $nama, string $role, ?string $username = null): HostedAppUser
    {
        $user = new HostedAppUser(['uid' => (string) Str::uuid(), 'email' => $email, 'password' => AppAuth::hashPassword('rahasia1'), 'role' => $role]);
        $user->hosted_app_id = $app->id;
        $user->save();
        AppDatabase::for($app)->insert('profiles', [['id' => $user->uid, 'email' => $email, 'nama' => $nama, 'role' => $role, 'username' => $username]], new Query(), new Prefer(), Caller::system());

        return $user;
    }

    /** A request the way supabase-js sends it. */
    private function api(string $method, string $path, $body = null, array $headers = [], string $slug = 'demo')
    {
        $server = ['HTTP_APIKEY' => 'rentak', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call($method, '/app/2026/' . $slug . '/_db' . $path, [], [], [], $server, $body === null ? null : json_encode($body));
    }

    private function token(string $email = 'admin@uji.test', string $password = 'rahasia1', string $slug = 'demo'): string
    {
        $response = $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => $email, 'password' => $password], [], $slug);
        $response->assertOk();

        return $response->json('access_token');
    }

    private function as(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    // ---- API: data ------------------------------------------------------------

    public function test_guests_see_no_protected_rows_and_rentak_tables_are_unreachable(): void
    {
        $this->api('GET', '/rest/v1/pegawai?select=*')->assertOk()->assertExactJson([]);
        // RENTAK's own users table is not an app table: the API cannot reach it.
        $this->api('GET', '/rest/v1/users?select=*', null, $this->as($this->token()))
            ->assertNotFound()->assertJsonPath('code', 'PGRST205');
    }

    public function test_login_errors_and_rate_limit(): void
    {
        $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'admin@uji.test', 'password' => 'salah'])
            ->assertStatus(400)->assertJsonPath('msg', 'Invalid login credentials');
        for ($i = 0; $i < 10; $i++) {
            $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'budi@uji.test', 'password' => 'salah']);
        }
        $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'budi@uji.test', 'password' => 'rahasia1'])
            ->assertStatus(429)->assertJsonPath('error_code', 'over_request_rate_limit');
    }

    public function test_crud_with_filters_defaults_upsert_and_counts(): void
    {
        $t = $this->as($this->token());
        $this->api('POST', '/rest/v1/pengumuman', ['judul' => 'A', 'tanggal' => '2026-11-01', 'aktif' => true], $t)->assertCreated();
        $this->api('POST', '/rest/v1/pengumuman?columns=%22judul%22,%22tanggal%22,%22aktif%22', [
            ['judul' => 'B', 'tanggal' => '2026-11-05', 'aktif' => false],
            ['judul' => 'C', 'tanggal' => null, 'aktif' => true],
        ], $t + ['Prefer' => 'return=representation'])->assertCreated()->assertJsonCount(2);

        $rows = $this->api('GET', '/rest/v1/pengumuman?select=id,judul,dibuat_pada&order=tanggal.desc.nullslast', null, $t)->json();
        $this->assertSame(['B', 'A', 'C'], array_column($rows, 'judul'));
        $this->assertCount(3, array_unique(array_column($rows, 'id'))); // pengumuman.id: uuid default gen_random_uuid()
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $rows[0]['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT.*\+00:00$/', $rows[0]['dibuat_pada']);

        $this->assertSame(['A', 'C'], array_column($this->api('GET', '/rest/v1/pengumuman?select=judul&aktif=eq.true&order=judul', null, $t)->json(), 'judul'));
        $this->assertSame(['B'], array_column($this->api('GET', '/rest/v1/pengumuman?select=judul&tanggal=gte.2026-11-02', null, $t)->json(), 'judul'));
        $this->assertSame(['A', 'C'], array_column($this->api('GET', '/rest/v1/pengumuman?select=judul&judul=in.(A,%22C%22)&order=judul', null, $t)->json(), 'judul'));
        $this->assertSame(['C'], array_column($this->api('GET', '/rest/v1/pengumuman?select=judul&tanggal=is.null', null, $t)->json(), 'judul'));
        $this->assertSame(['B'], array_column($this->api('GET', '/rest/v1/pengumuman?select=judul&judul=not.in.(A,C)', null, $t)->json(), 'judul'));
        $this->assertSame(['B'], array_column($this->api('GET', '/rest/v1/pengumuman?select=judul&order=judul&limit=1&offset=1', null, $t)->json(), 'judul'));

        $head = $this->api('HEAD', '/rest/v1/pengumuman?select=*', null, $t + ['Prefer' => 'count=exact']);
        $this->assertSame('0-2/3', $head->headers->get('Content-Range')); // as PostgREST: range/total

        $this->api('PATCH', '/rest/v1/pengumuman?judul=eq.A', ['aktif' => false], $t + ['Prefer' => 'return=representation'])
            ->assertOk()->assertJsonPath('0.aktif', false);
        $deleted = $this->api('DELETE', '/rest/v1/pengumuman?aktif=eq.false', null, $t + ['Prefer' => 'count=exact']);
        $deleted->assertNoContent();
        $this->assertSame('*/2', $deleted->headers->get('Content-Range'));

        $this->api('GET', '/rest/v1/pengumuman?select=*&judul=eq.Z', null, $t + ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertStatus(406)->assertJsonPath('code', 'PGRST116');
        $this->api('GET', '/rest/v1/pengumuman?or=(a.eq.1)', null, $t)->assertStatus(400);
        $this->api('GET', '/rest/v1/tidak_ada?select=*', null, $t)->assertNotFound();

        // Composite-key upsert, then a unique-column clash.
        $this->api('POST', '/rest/v1/nomor_counter?on_conflict=jenis,tahun', [['jenis' => 'surat_keluar', 'tahun' => 2026, 'terakhir' => 5]], $t + ['Prefer' => 'resolution=merge-duplicates'])->assertCreated();
        $this->api('POST', '/rest/v1/nomor_counter?on_conflict=jenis,tahun', [['jenis' => 'surat_keluar', 'tahun' => 2026, 'terakhir' => 9]], $t + ['Prefer' => 'resolution=merge-duplicates'])->assertCreated();
        $this->assertSame([9], array_column($this->api('GET', '/rest/v1/nomor_counter?select=*', null, $t)->json(), 'terakhir'));
        $this->api('POST', '/rest/v1/pegawai', ['nama' => 'Budi'], $t)->assertStatus(409)->assertJsonPath('code', '23505');
    }

    public function test_access_rules_behave_like_supabase_rls(): void
    {
        $budi = $this->as($this->token('budi@uji.test'));
        $sari = $this->as($this->token('sari@uji.test'));
        $admin = $this->as($this->token());

        $this->api('POST', '/rest/v1/pegawai', ['nama' => 'X'], $budi)->assertStatus(403)->assertJsonPath('code', '42501');

        $this->api('POST', '/rest/v1/pengajuan_keuangan', ['pegawai' => 'Budi', 'nama_spj' => 'S1', 'tgl_serah' => '2026-11-03'], $budi)->assertCreated();
        $row = $this->api('GET', '/rest/v1/pengajuan_keuangan?select=*', null, $budi)->json(0);
        $this->assertSame(1, $row['no_urut']);
        $this->assertSame('Pengecekan oleh SPK', $row['status']);
        $this->assertSame('Budi', $row['riwayat'][0]['oleh']);

        $none = $this->api('DELETE', '/rest/v1/pengajuan_keuangan?id=eq.' . $row['id'], null, $budi + ['Prefer' => 'count=exact']);
        $this->assertSame('*/0', $none->headers->get('Content-Range'));
        $this->api('PATCH', '/rest/v1/pengajuan_keuangan?id=eq.' . $row['id'], ['status' => 'Sudah SP2D'], $sari + ['Prefer' => 'return=representation'])
            ->assertOk()->assertJsonPath('0.riwayat.1.status', 'Sudah SP2D')->assertJsonPath('0.riwayat.1.oleh', 'Sari');
        $one = $this->api('DELETE', '/rest/v1/pengajuan_keuangan?id=eq.' . $row['id'], null, $admin + ['Prefer' => 'count=exact']);
        $this->assertSame('*/1', $one->headers->get('Content-Range'));

        // profiles: only admins update (policy "kelola"); anyone else changes nothing, without an error.
        $budiUid = HostedAppUser::where('email', 'budi@uji.test')->value('uid');
        $this->api('PATCH', '/rest/v1/profiles?id=eq.' . $budiUid, ['role' => 'admin'], $budi + ['Prefer' => 'return=representation'])->assertOk()->assertExactJson([]);
        $this->api('PATCH', '/rest/v1/profiles?id=eq.' . $budiUid, ['username' => 'budi2'], $admin + ['Prefer' => 'return=representation'])->assertJsonPath('0.username', 'budi2');

        // register: the admin, or the letter's maker by name (pembuat = profiles.nama).
        $take = fn (array $who) => $this->api('POST', '/rest/v1/rpc/ambil_nomor', ['p_jenis' => 'surat_keluar', 'p_tanggal' => '2026-11-02', 'p_perihal' => 'x', 'p_tim' => 'Umum', 'p_klas' => 'KA.110'], $who)->json('id');
        [$budiLetter, $adminLetter] = [$take($budi), $take($admin)];
        $this->api('PATCH', '/rest/v1/register?id=eq.' . $budiLetter, ['perihal' => 'punya Budi'], $budi + ['Prefer' => 'return=representation'])->assertJsonPath('0.perihal', 'punya Budi');
        $this->api('PATCH', '/rest/v1/register?id=eq.' . $adminLetter, ['perihal' => 'diubah Budi'], $budi + ['Prefer' => 'return=representation'])->assertExactJson([]);
        $this->api('PATCH', '/rest/v1/register?id=eq.' . $budiLetter, ['pembuat' => 'Admin Uji'], $budi)->assertStatus(403); // WITH CHECK
        $this->api('POST', '/rest/v1/register', ['jenis' => 'surat_keluar', 'nomor' => 'X'], $admin)->assertStatus(403); // numbers only via ambil_nomor
    }

    public function test_tokens_are_per_app_and_refresh_rotates(): void
    {
        $other = $this->makeApp('lain');
        $token = $this->token();
        $this->api('GET', '/rest/v1/pegawai?select=*', null, $this->as($token), 'lain')->assertStatus(401);
        $this->assertNotNull($other);

        $session = $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'admin@uji.test', 'password' => 'rahasia1'])->json();
        $next = $this->api('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session['refresh_token']])->assertOk()->json();
        $this->assertNotSame($session['refresh_token'], $next['refresh_token']);
        $this->travel(2)->minutes();
        $this->api('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session['refresh_token']])->assertStatus(400);
        $this->api('GET', '/auth/v1/user', null, $this->as($next['access_token']))->assertOk()->assertJsonPath('email', 'admin@uji.test');
        $this->api('POST', '/auth/v1/logout?scope=local', null, $this->as($next['access_token']))->assertNoContent();
        $this->api('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $next['refresh_token']])->assertStatus(400);
    }

    public function test_app_visibility_also_closes_its_database(): void
    {
        $this->hosted->update(['is_active' => false]);
        $this->api('GET', '/rest/v1/pegawai?select=*')->assertNotFound();
        $this->actingAs($this->it);
        $this->api('GET', '/rest/v1/pegawai?select=*')->assertOk();

        $this->hosted->update(['is_active' => true, 'visibility' => 'roles', 'allowed_roles' => ['admin']]);
        auth()->logout();
        $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'admin@uji.test', 'password' => 'rahasia1'])->assertStatus(401);
        $this->actingAs($this->pegawaiRentak);
        $this->api('GET', '/rest/v1/pegawai?select=*')->assertStatus(401);

        $this->hosted->update(['db_enabled' => false, 'visibility' => 'public']);
        $this->api('GET', '/rest/v1/pegawai?select=*')->assertNotFound();
    }

    // ---- SIMPATI numbering --------------------------------------------------------

    public function test_simpati_numbering_follows_date_order(): void
    {
        $t = $this->as($this->token());
        $take = fn (string $date, string $jenis = 'surat_keluar', ?string $klas = 'KA.110') => $this->api('POST', '/rest/v1/rpc/ambil_nomor', [
            'p_jenis' => $jenis, 'p_tanggal' => $date, 'p_perihal' => 'uji', 'p_tim' => 'Sosial', 'p_klas' => $klas, 'p_link' => '', 'p_output' => null, 'p_uraian' => null,
        ], $t)->json('nomor');

        $this->assertSame('B-001/21710/KA.110/2026', $take('2026-11-01'));
        $this->assertSame('B-002/21710/KA.110/2026', $take('2026-11-10'));
        $this->assertSame('B-001A/21710/KA.110/2026', $take('2026-11-05'));
        $this->assertSame('B-001B/21710/KA.110/2026', $take('2026-11-05'));
        $this->assertSame('B-003/21710/KA.110/2026', $take('2026-11-20'));

        $id2 = collect($this->api('GET', '/rest/v1/register?select=id,nomor', null, $t)->json())->firstWhere('nomor', 'B-002/21710/KA.110/2026')['id'];
        $this->api('DELETE', '/rest/v1/register?id=eq.' . $id2, null, $t)->assertNoContent();
        $this->assertSame('Admin Uji', $this->api('GET', '/rest/v1/riwayat_hapus?select=*', null, $t)->json('0.dihapus_oleh'));
        $this->assertSame('B-002/21710/KA.110/2026', $take('2026-11-12'));

        $this->assertSame('1/21710/FP/11/2026', $take('2026-11-27', 'form_permintaan', null));
        $this->api('POST', '/rest/v1/nomor_counter?on_conflict=jenis,tahun', ['jenis' => 'form_permintaan', 'tahun' => 2026, 'terakhir' => 756], $t + ['Prefer' => 'resolution=merge-duplicates']);
        $this->assertSame('757/21710/FP/11/2026', $take('2026-11-28', 'form_permintaan', null));
        $this->assertSame('1/21710/FP/01/2027', $take('2027-01-02', 'form_permintaan', null)); // new year starts again

        $this->assertSame('', $this->api('GET', '/rest/v1/register?select=sisipan&nomor=eq.B-003/21710/KA.110/2026', null, $t)->json('0.sisipan'));

        // ambil_nomor's checks, with the SQL's messages.
        $err = fn (array $args) => $this->api('POST', '/rest/v1/rpc/ambil_nomor', $args + ['p_jenis' => 'surat_keluar', 'p_tanggal' => '2026-11-30'], $t)->assertStatus(400)->json('message');
        $this->assertStringStartsWith('Tim Anda belum diatur', $err(['p_klas' => 'KA.110', 'p_perihal' => 'x']));
        $this->assertSame('Kode klasifikasi dan perihal wajib diisi', $err(['p_tim' => 'Umum', 'p_klas' => 'KA.110']));
        $this->assertSame('Output dan uraian wajib diisi', $err(['p_jenis' => 'sk_kpa', 'p_tim' => 'Umum']));
        $this->api('POST', '/rest/v1/rpc/ambil_nomor', ['p_jenis' => 'surat_keluar', 'p_tanggal' => '2026-11-30', 'p_tim' => 'Umum', 'p_perihal' => 'x', 'p_klas' => 'ZZ'], $t)
            ->assertStatus(409)->assertJsonPath('code', '23503');
        $this->api('POST', '/rest/v1/rpc/ambil_nomor', ['p_jenis' => 'surat_keluar', 'p_tanggal' => '2026-11-30'])->assertStatus(401);
        $this->api('POST', '/rest/v1/rpc/login_email', ['p_id' => 'BUDI'])->assertOk()->assertExactJson(['budi@uji.test']);
    }

    public function test_simpati_triggers_follow_the_sql(): void
    {
        $this->account($this->hosted, 'bmn@uji.test', 'Bima', 'pegawai_subbagian_umum');
        $admin = $this->as($this->token());
        $budi = $this->as($this->token('budi@uji.test'));
        $sari = $this->as($this->token('sari@uji.test'));
        $bmn = $this->as($this->token('bmn@uji.test'));

        // perbarui_nomor_bulan + audit(): a new date rebuilds the month in the number; every change is logged.
        $id = $this->api('POST', '/rest/v1/rpc/ambil_nomor', ['p_jenis' => 'form_permintaan', 'p_tanggal' => '2026-11-27', 'p_perihal' => 'ATK', 'p_tim' => 'Umum'], $admin)->json('id');
        $this->api('PATCH', '/rest/v1/register?id=eq.' . $id, ['tanggal' => '2026-12-03'], $admin + ['Prefer' => 'return=representation'])
            ->assertJsonPath('0.nomor', '1/21710/FP/12/2026');
        $this->assertSame(['INSERT', 'UPDATE'], array_column($this->api('GET', '/rest/v1/audit_log?select=aksi&order=id', null, $admin)->json(), 'aksi'));
        $this->api('GET', '/rest/v1/audit_log?select=*', null, $budi)->assertExactJson([]);

        // pd_trg(): name, status, rate and number from the server; totals computed, never taken from the browser.
        $trip = $this->api('POST', '/rest/v1/perjadin', [
            'pegawai' => 'Orang Lain', 'mata_anggaran' => '2904', 'nama_kegiatan' => 'Susenas', 'tujuan' => 'Tanjungpinang',
            'lama_hari' => 3, 'biaya_pergi' => 500000, 'biaya_pulang' => 500000, 'taksi_asal' => 100000, 'hari_uang_harian' => 3,
            'menginap' => true, 'nama_hotel' => 'Hotel', 'biaya_hotel' => 800000, 'status' => 'Selesai', 'no_urut' => 99, 'total' => 1,
        ], $budi + ['Prefer' => 'return=representation'])->assertCreated()->json(0);
        $this->assertSame(['Budi', 'Verifikasi Dokumen', 1, 370000, 1110000, 2, 3010000],
            [$trip['pegawai'], $trip['status'], $trip['no_urut'], $trip['tarif_harian'], $trip['uang_harian'], $trip['lama_menginap'], $trip['total']]);
        $trip = $this->api('PATCH', '/rest/v1/perjadin?id=eq.' . $trip['id'], ['status' => 'Selesai', 'menginap' => false, 'no_urut' => 5, 'tarif_harian' => 1], $sari + ['Prefer' => 'return=representation'])->json(0);
        $this->assertSame([1, 370000, 0, null, 0, 2210000, 2], [$trip['no_urut'], $trip['tarif_harian'], $trip['lama_menginap'], $trip['nama_hotel'], $trip['biaya_hotel'], $trip['total'], count($trip['riwayat'])]);
        $this->api('PATCH', '/rest/v1/perjadin?id=eq.' . $trip['id'], ['catatan' => 'x'], $budi + ['Prefer' => 'return=representation'])->assertExactJson([]);

        // pp_trg(): requests open on Mondays only; pick-up a week later on a working day.
        $this->travelTo(now()->parse('2026-11-27 10:00', 'Asia/Jakarta')); // a Friday
        $items = [['nama' => 'Kertas', 'qty' => 2, 'satuan' => 'rim']];
        $this->api('POST', '/rest/v1/persediaan_permintaan', ['pegawai' => 'Budi', 'items' => $items], $budi)
            ->assertStatus(400)->assertJsonPath('message', 'Pengajuan barang hanya dibuka pada hari Senin');
        $this->travelTo(now()->parse('2026-11-30 10:00', 'Asia/Jakarta')); // Monday
        $this->api('POST', '/rest/v1/hari_libur', ['tanggal' => '2026-12-07', 'keterangan' => 'Libur'], $admin)->assertCreated();
        $request = $this->api('POST', '/rest/v1/persediaan_permintaan', ['pegawai' => 'Budi', 'items' => $items, 'status' => 'Selesai'], $budi + ['Prefer' => 'return=representation'])->json(0);
        $this->assertSame(['2026-12-08', 'Barang Diajukan oleh Pegawai'], [$request['tgl_ambil'], $request['status']]);
        $this->api('POST', '/rest/v1/persediaan_permintaan', ['pegawai' => 'Budi', 'items' => [['nama' => 'Pena', 'qty' => 0, 'satuan' => 'pcs']]], $budi)
            ->assertStatus(400)->assertJsonPath('message', 'Kuantitas harus berupa angka bulat minimal 1');
        $this->api('POST', '/rest/v1/persediaan_permintaan', ['pegawai' => 'Budi', 'items' => []], $budi)->assertStatus(400)->assertJsonPath('code', '23514');
        $gone = $this->api('DELETE', '/rest/v1/persediaan_permintaan?id=eq.' . $request['id'], null, $admin + ['Prefer' => 'count=exact']);
        $this->assertSame('*/0', $gone->headers->get('Content-Range')); // pp_hapus: pegawai_subbagian_umum only, not admin
        $this->api('PATCH', '/rest/v1/persediaan_permintaan?id=eq.' . $request['id'], ['status' => 'Selesai'], $bmn + ['Prefer' => 'return=representation'])
            ->assertJsonPath('0.riwayat.1.oleh', 'Bima');

        // User functions, with the SQL's checks and messages.
        $rpc = fn (string $fn, array $args, array $who) => $this->api('POST', '/rest/v1/rpc/' . $fn, $args, $who);
        $budiUid = HostedAppUser::where('email', 'budi@uji.test')->value('uid');
        $sariUid = HostedAppUser::where('email', 'sari@uji.test')->value('uid');
        $adminUid = HostedAppUser::where('email', 'admin@uji.test')->value('uid');
        $rpc('tambah_pengguna', ['p_email' => 'salah', 'p_nama' => 'X'], $admin)->assertJsonPath('message', 'Format email tidak valid');
        $rpc('tambah_pengguna', ['p_email' => 'baru@uji.test', 'p_nama' => 'Baru'], $budi)->assertJsonPath('message', 'Hanya administrator yang boleh menambah pengguna');
        $rpc('ubah_pengguna', ['p_id' => $sariUid, 'p_email' => 'sari@uji.test', 'p_nama' => 'Sari', 'p_username' => 'ab', 'p_role' => 'pegawai_keuangan'], $admin)
            ->assertJsonPath('message', 'Username minimal 3 karakter: huruf kecil, angka, titik, atau strip');
        $rpc('ubah_pengguna', ['p_id' => $sariUid, 'p_email' => 'budi@uji.test', 'p_nama' => 'Sari', 'p_username' => null, 'p_role' => 'pegawai_keuangan'], $admin)
            ->assertJsonPath('message', 'Email sudah dipakai pengguna lain');
        $rpc('ubah_peran', ['p_id' => $adminUid, 'p_role' => 'pegawai'], $admin)->assertJsonPath('message', 'Anda tidak bisa menurunkan peran akun sendiri');
        $rpc('hapus_pengguna', ['p_id' => $adminUid], $admin)->assertJsonPath('message', 'Anda tidak bisa menghapus akun sendiri');
        $rpc('reset_sandi', ['p_id' => $sariUid], $admin)->assertSuccessful();
        $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'sari@uji.test', 'password' => '123456'])->assertOk();

        // hapus_pengguna: the profile goes too; a room booking keeps no owner (on delete set null).
        $room = $this->api('POST', '/rest/v1/ruangan', ['tim' => 'Sosial', 'pegawai' => 'Budi', 'tanggal' => '2026-12-01', 'ruangan' => 'Ruang Rapat', 'kegiatan' => 'Rapat'], $budi + ['Prefer' => 'return=representation'])->json('0.id');
        $rpc('hapus_pengguna', ['p_id' => $budiUid], $admin)->assertSuccessful();
        $this->assertNull(AppDatabase::for($this->hosted)->find('profiles', $budiUid));
        $this->assertNull(AppDatabase::for($this->hosted)->find('ruangan', $room)['dibuat_oleh']);
        $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'budi@uji.test', 'password' => 'rahasia1'])->assertStatus(400);
    }

    public function test_simpati_manual_numbering(): void
    {
        $admin = $this->as($this->token());
        $budi = $this->as($this->token('budi@uji.test'));
        $take = fn (array $args, string $jenis = 'surat_keluar') => $this->api('POST', '/rest/v1/rpc/ambil_nomor', $args + [
            'p_jenis' => $jenis, 'p_tanggal' => '2026-11-20', 'p_perihal' => 'uji', 'p_klas' => 'KA.110',
        ], $budi);

        // jaga_mode_nomor(); pengaturan rows are added and changed by admin only.
        $this->api('POST', '/rest/v1/pengaturan', ['kunci' => 'mode_nomor', 'nilai' => 'acak'], $admin)
            ->assertStatus(400)->assertJsonPath('message', 'Mode penomoran harus otomatis atau manual');
        $this->api('POST', '/rest/v1/pengaturan', ['kunci' => 'mode_nomor', 'nilai' => 'manual'], $budi)->assertForbidden();
        $this->api('POST', '/rest/v1/pengaturan', ['kunci' => 'mode_nomor', 'nilai' => 'manual'], $admin)->assertCreated();

        $this->assertSame('Penomoran manual: nomor surat wajib diisi', $take([])->assertStatus(400)->json('message'));
        $row = $take(['p_nomor' => "  B-77/ABC   2026 "])->assertOk()->json();
        $this->assertSame(['B-77/ABC 2026', 0, '', true, 'Budi', 'Sosial'], [$row['nomor'], $row['urut'], $row['sisipan'], $row['manual'], $row['pembuat'], $row['tim']]);
        $this->assertSame('Nomor b-77/abc 2026 sudah terpakai', $take(['p_nomor' => 'b-77/abc 2026'])->json('message'));
        $this->assertSame('Nomor surat terlalu panjang (maksimal 120 karakter)', $take(['p_nomor' => str_repeat('9', 121)])->json('message'));
        $this->assertSame('23503', $take(['p_nomor' => 'B-78', 'p_klas' => 'ZZ'])->assertStatus(409)->json('code'));

        // perbarui_nomor_bulan() leaves a manual number as typed.
        $fp = $take(['p_nomor' => '12/FP/2026', 'p_perihal' => 'ATK'], 'form_permintaan')->json('id');
        $this->api('PATCH', '/rest/v1/register?id=eq.' . $fp, ['tanggal' => '2026-12-03'], $budi + ['Prefer' => 'return=representation'])
            ->assertJsonPath('0.nomor', '12/FP/2026');

        // Back to automatic: a typed number is refused, and manual numbers take no place in the sequence.
        $this->api('PATCH', '/rest/v1/pengaturan?kunci=eq.mode_nomor', ['nilai' => 'otomatis'], $budi + ['Prefer' => 'return=representation'])->assertExactJson([]);
        $this->api('PATCH', '/rest/v1/pengaturan?kunci=eq.mode_nomor', ['nilai' => 'otomatis'], $admin)->assertNoContent();
        $this->assertSame('Sistem penomoran sedang otomatis. Muat ulang halaman lalu coba lagi', $take(['p_nomor' => 'B-79'])->json('message'));
        $this->assertSame('B-001/21710/KA.110/2026', $take(['p_tanggal' => '2026-11-10'])->json('nomor'));
        $this->assertSame('B-002/21710/KA.110/2026', $take(['p_tanggal' => '2026-11-25'])->json('nomor'));
    }

    public function test_simpati_matriks_and_perjadin_dates(): void
    {
        $admin = $this->as($this->token());
        $budi = $this->as($this->token('budi@uji.test'));
        $sari = $this->as($this->token('sari@uji.test'));
        $rep = ['Prefer' => 'return=representation'];
        $mk = fn (array $row, array $who) => $this->api('POST', '/rest/v1/matriks_kegiatan', $row + ['pegawai' => 'Budi', 'tim' => 'Sosial', 'jenis' => 'translok', 'kegiatan' => 'Pendataan'], $who + $rep);

        // mk_trg()
        $this->assertSame('Anda hanya boleh mencatat untuk diri sendiri.', $mk(['tanggal' => '2026-12-01', 'pegawai' => 'Sari'], $budi)->assertStatus(400)->json('message'));
        $this->assertSame('Tim wajib dipilih.', $mk(['tanggal' => '2026-12-01', 'tim' => '  '], $budi)->json('message'));
        $this->assertSame('Nama kegiatan wajib diisi untuk translok dan perjadin.', $mk(['tanggal' => '2026-12-01', 'kegiatan' => ' '], $budi)->json('message'));
        $cuti = $mk(['tanggal' => '2026-12-03', 'jenis' => 'cuti', 'keterangan' => '  '], $budi)->assertCreated()->json(0);
        $this->assertSame([null, null], [$cuti['kegiatan'], $cuti['keterangan']]);
        $mk(['tanggal' => '2026-12-07', 'kegiatan' => ' Pendataan '], $sari)->assertCreated()->assertJsonPath('0.kegiatan', 'Pendataan'); // keuangan may record for others
        $this->assertSame('23505', $mk(['tanggal' => '2026-12-07'], $budi)->json('code'));
        $this->api('PATCH', '/rest/v1/matriks_kegiatan?id=eq.' . $cuti['id'], ['keterangan' => 'x'], $budi + $rep)->assertExactJson([]); // admin only
        $this->api('PATCH', '/rest/v1/matriks_kegiatan?id=eq.' . $cuti['id'], ['pegawai' => 'Sari', 'tanggal' => '2026-12-04', 'keterangan' => 'Sakit'], $admin + $rep)
            ->assertJsonPath('0.pegawai', 'Budi')->assertJsonPath('0.tanggal', '2026-12-03')->assertJsonPath('0.keterangan', 'Sakit');

        // pd_trg(): end date, and no trip on a day of cuti/translok or over another trip.
        $trip = fn (string $start, int $days) => $this->api('POST', '/rest/v1/perjadin', [
            'mata_anggaran' => '2904', 'nama_kegiatan' => 'Susenas', 'tujuan' => 'Bintan', 'lama_hari' => $days, 'tgl_mulai' => $start, 'hari_uang_harian' => $days,
        ], $budi + $rep);
        $this->assertSame('Perjalanan dinas bentrok dengan Matriks Pegawai pada 03-12-2026 (cuti). Pegawai yang cuti atau sudah translok tidak bisa perjadin di hari yang sama.',
            $trip('2026-12-02', 3)->assertStatus(400)->json('message'));
        $this->assertStringContainsString('pada 07-12-2026 (translok)', $trip('2026-12-06', 2)->json('message'));
        $ok = $trip('2026-12-10', 3)->assertCreated()->json(0);
        $this->assertSame('2026-12-12', $ok['tgl_selesai']);
        $this->assertSame('Pegawai ini sudah punya perjalanan dinas lain pada 10-12-2026 s.d. 12-12-2026 (tanggalnya bertumpuk).', $trip('2026-12-12', 1)->json('message'));
        $trip('2026-12-13', 1)->assertCreated();

        // Dates unchanged: no new check (a cuti recorded later doesn't block the status flow); changed: checked again.
        $mk(['tanggal' => '2026-12-11', 'jenis' => 'cuti'], $admin)->assertCreated();
        $this->api('PATCH', '/rest/v1/perjadin?id=eq.' . $ok['id'], ['status' => 'Selesai'], $sari + $rep)->assertOk()->assertJsonPath('0.status', 'Selesai');
        $this->assertStringContainsString('pada 11-12-2026 (cuti)', $this->api('PATCH', '/rest/v1/perjadin?id=eq.' . $ok['id'], ['lama_hari' => 4], $sari)->json('message'));

        // pk_trg(): metode and catatan are for Pegawai Keuangan only.
        $pk = fn (array $who) => $this->api('POST', '/rest/v1/pengajuan_keuangan', [
            'pegawai' => 'x', 'tim' => 'Sosial', 'nama_spj' => 'Honor', 'staf' => 'Staf', 'tgl_serah' => '2026-12-01', 'metode' => 'LS', 'catatan' => 'cek',
        ], $who + $rep)->json(0);
        $this->assertSame([null, null], [$pk($budi)['metode'], $pk($budi)['catatan']]);
        $mine = $pk($sari);
        $this->assertSame(['LS', 'cek'], [$mine['metode'], $mine['catatan']]);
    }

    public function test_simpati_pengaduan_and_notes(): void
    {
        $umumUser = $this->account($this->hosted, 'umum@uji.test', 'Umar', 'pegawai_subbagian_umum');
        $admin = $this->as($this->token());
        $budi = $this->as($this->token('budi@uji.test'));
        $sari = $this->as($this->token('sari@uji.test'));
        $umum = $this->as($this->token('umum@uji.test'));
        $rep = ['Prefer' => 'return=representation'];
        $budiUid = HostedAppUser::where('email', 'budi@uji.test')->value('uid');

        // simpati_jaga_aduan() on insert: reporter, name and first status from the server.
        $aduan = $this->api('POST', '/rest/v1/pengaduan_umum', ['kategori' => 'AC tidak menyala', 'lokasi' => 'Ruang Rapat', 'detail' => '', 'status' => 'Selesai', 'pelapor' => (string) Str::uuid()], $budi + $rep)
            ->assertCreated()->json(0);
        $this->assertSame([$budiUid, 'Budi', 'Laporan Diterima'], [$aduan['pelapor'], $aduan['nama_pelapor'], $aduan['status']]);
        $id = $aduan['id'];

        // aduan_baca: the reporter, Admin and Subbagian Umum.
        $count = fn (array $who) => count($this->api('GET', '/rest/v1/pengaduan_umum?select=id', null, $who)->json());
        $this->assertSame([1, 0, 1, 1], [$count($budi), $count($sari), $count($admin), $count($umum)]);

        // aduan_proses + simpati_jaga_aduan(): Umum moves it on, only the reporter closes it.
        $move = fn (string $status, array $who) => $this->api('PATCH', '/rest/v1/pengaduan_umum?id=eq.' . $id, ['status' => $status], $who + $rep);
        $move('Sudah Ditindaklanjuti', $budi)->assertExactJson([]);
        $move('Sudah Ditindaklanjuti', $admin)->assertExactJson([]);
        $this->assertStringStartsWith('Tindak lanjut hanya oleh Subbagian Umum.', $move('Selesai', $umum)->assertStatus(400)->json('message'));
        $this->assertSame($umumUser->uid, $move('Sudah Ditindaklanjuti', $umum)->assertOk()->json('0.petugas'));
        $move('Selesai', $umum)->assertExactJson([]);

        // simpati_simpan_catatan(): checks in the SQL's order; the same request id twice keeps one note.
        $note = fn (array $args, array $who) => $this->api('POST', '/rest/v1/rpc/simpati_simpan_catatan', $args + ['p_pengaduan_id' => $id, 'p_isi' => ' Teknisi datang besok ', 'p_permintaan' => '6f1c0a44-8a32-4c43-9d5f-2a3b5c1d7e90'], $who);
        $this->assertSame(['42501', 'Akun tidak berhak menulis catatan.'], [$note([], $budi)->assertForbidden()->json('code'), $note([], $budi)->json('message')]);
        $this->assertSame('22023', $note(['p_isi' => "  \n "], $umum)->assertStatus(400)->json('code'));
        $this->assertSame('22023', $note(['p_isi' => str_repeat('a', 1501)], $umum)->json('code'));
        $this->assertSame('22P02', $note(['p_permintaan' => 'bukan-uuid'], $umum)->assertStatus(400)->json('code'));
        $this->assertSame('Pengaduan tidak ditemukan.', $note(['p_pengaduan_id' => (string) Str::uuid()], $umum)->assertStatus(500)->json('message'));
        $note([], $umum)->assertOk()->assertExactJson(['6f1c0a44-8a32-4c43-9d5f-2a3b5c1d7e90']);
        $note([], $umum)->assertOk()->assertExactJson(['6f1c0a44-8a32-4c43-9d5f-2a3b5c1d7e90']);
        $this->assertSame('23505', $note(['p_isi' => 'lain'], $umum)->assertStatus(409)->json('code'));
        $this->api('POST', '/rest/v1/catatan_pengaduan', ['pengaduan_id' => $id, 'isi' => 'x'], $budi)->assertForbidden();

        // catatan_baca: the reporter sees it, with the writer's identity from the server.
        $notes = fn (array $who) => $this->api('GET', '/rest/v1/catatan_pengaduan?select=nama_penulis,peran_penulis,isi&pengaduan_id=eq.' . $id, null, $who)->json();
        $this->assertSame([['nama_penulis' => 'Umar', 'peran_penulis' => 'pegawai_subbagian_umum', 'isi' => 'Teknisi datang besok']], $notes($budi));
        $this->assertSame([[], 1, 1], [$notes($sari), count($notes($admin)), count($notes($umum))]);

        $this->assertSame($umumUser->uid, $move('Selesai', $budi)->assertOk()->json('0.petugas'));
        $move('Laporan Diterima', $budi)->assertExactJson([]);
        $this->api('DELETE', '/rest/v1/pengaduan_umum?id=eq.' . $id, null, $admin + ['Prefer' => 'count=exact'])->assertHeader('Content-Range', '*/0');
    }

    public function test_sql_import_of_the_december_simpati_script(): void
    {
        $old = $this->account($this->hosted, 'bmn@uji.test', 'Bima', 'pegawai_bmn');
        $sql = <<<'SQL'
create or replace function peran() returns text language sql stable security definer set search_path=public as
$$ select role from profiles where id = auth.uid() $$;
create table if not exists public.simpati_tarif(urut integer primary key, pasal text not null unique, bps integer not null);
alter table public.simpati_tarif enable row level security;
create policy simpati_tarif_baca on public.simpati_tarif for select to authenticated using (public.peran() = 'pegawai_keuangan');
insert into public.simpati_tarif (urut, pasal, bps)
select * from jsonb_populate_recordset(null::public.simpati_tarif, $j$[{"urut":1,"pasal":"PPh 21","bps":500},{"urut":2,"pasal":"PPh 23"}]$j$::jsonb)
on conflict do nothing;
create table if not exists public.pengaduan_umum(id uuid primary key default gen_random_uuid(), pelapor uuid not null default auth.uid(), status text not null default 'Laporan Diterima');
alter table public.pengaduan_umum enable row level security;
create policy aduan_kirim on public.pengaduan_umum for insert to authenticated with check(pelapor=auth.uid() and status='Laporan Diterima');
alter table pengaturan enable row level security;
create policy baca on pengaturan for select to authenticated using (true);
create policy pengaturan_tambah on pengaturan for insert to authenticated with check (coalesce(peran(), '') = 'admin');
create policy persediaan_ubah on persediaan_permintaan for update to authenticated using (peran() = 'pegawai_subbagian_umum');
update public.profiles set role='pegawai_subbagian_umum' where role='pegawai_bmn';
SQL;
        $report = \App\Services\HostedDb\SqlImport::run($this->hosted->fresh(), $sql, 'upgrade', $this->it);

        $tables = fn (string $name) => HostedAppTable::where('hosted_app_id', $this->hosted->id)->where('name', $name)->sole();
        $this->assertSame([['urut' => 1, 'pasal' => 'PPh 21', 'bps' => 500], ['urut' => 2, 'pasal' => 'PPh 23', 'bps' => null]],
            array_values(AppDatabase::for($this->hosted->fresh())->rows('simpati_tarif')));
        $this->assertSame(['role:pegawai_keuangan'], $tables('simpati_tarif')->rule('select'));
        $this->assertSame(['role:admin'], $tables('pengaturan')->rule('insert'));
        $this->assertSame(['owner:pelapor'], $tables('pengaduan_umum')->rule('insert')); // the pack's rule for a condition RENTAK can't read
        $this->assertTrue(collect($report['notes'])->contains(fn ($n) => str_contains($n, 'pengaduan_umum') && str_contains($n, 'memakai aturan paket')));

        // The script's role UPDATE, done by the pack.
        $this->assertSame('pegawai_subbagian_umum', AppDatabase::for($this->hosted->fresh())->find('profiles', $old->uid)['role']);
        $this->assertSame('pegawai_subbagian_umum', $old->fresh()->role);
        $this->assertTrue(collect($report['notes'])->contains(fn ($n) => str_contains($n, '"pegawai_bmn" diubah menjadi "pegawai_subbagian_umum"')));
    }

    // ---- Importing a PostgreSQL file (step 5) ------------------------------------------

    private const INSTALL_SQL = <<<'SQL'
-- Skrip instalasi contoh (bentuk seperti skrip Supabase aplikasi)
create extension if not exists pgcrypto with schema extensions;
create table if not exists pengaturan(kunci text primary key, nilai text not null);
create table if not exists pegawai(id serial primary key, nama text unique not null, aktif boolean default true);
create table if not exists profiles(id uuid primary key references auth.users on delete cascade, nama text,
  role text not null default 'pegawai' check (role in ('admin','pegawai')));
alter table profiles add column if not exists username text;
create unique index if not exists profiles_username_uq on profiles (lower(username));
create table if not exists catatan (
  id uuid primary key default gen_random_uuid(),
  isi text not null,
  riwayat jsonb not null default '[]',
  tanggal date default ((now() at time zone 'Asia/Jakarta')::date),
  pembuat text,
  dibuat_oleh uuid default auth.uid() references auth.users(id) on delete set null,
  dibuat_pada timestamptz default now(),
  unique (isi, tanggal)
);
/* fungsi */
create or replace function peran() returns text language sql stable security definer set search_path=public as
$$ select role from profiles where id = auth.uid() $$;
create or replace function hitung() returns int language plpgsql as $f$ begin return 1; end $f$;
alter table pengaturan enable row level security;
alter table pegawai enable row level security;
alter table profiles enable row level security;
alter table catatan enable row level security;
drop policy if exists baca on pengaturan; create policy baca on pengaturan for select to authenticated using (true);
create policy kelola on pegawai for all to authenticated using (peran()='admin') with check (peran()='admin');
create policy lihat on pegawai for select to anon using (true);
create policy baca on profiles for select to authenticated using (true);
create policy c_baca on catatan for select to authenticated using (true);
create policy c_tambah on catatan for insert to authenticated with check (dibuat_oleh = auth.uid());
create policy c_ubah on catatan for update to authenticated
  using (pembuat = (select nama from profiles where id = auth.uid()) or exists (select 1 from profiles p where p.id = auth.uid() and p.role in ('admin','pegawai_keuangan')));
create policy c_hapus on catatan for delete to authenticated using (length(isi) > 3);
grant select on pengaturan to authenticated;
insert into pengaturan values ('kode_unit','21710') on conflict (kunci) do nothing;
insert into pengaturan(kunci, nilai) values ('pola', E'B-{urut}\n'), ('teks', 'Jum''at') on conflict (kunci) do update set nilai = excluded.nilai;
insert into pegawai(nama) values ('Ani'), ('Budi') on conflict do nothing;
insert into profiles(id,nama,role) select id, email, 'pegawai' from auth.users;
do $$ begin
  if not exists (select 1 from pengaturan where kunci = 'awal') then
    insert into catatan(isi) values ('Selamat datang');
    insert into pengaturan(kunci, nilai) values ('awal', 'ok');
  end if;
end $$;
SQL;

    public function test_sql_import_sets_up_tables_rules_and_starter_rows(): void
    {
        $app = $this->makeApp('impor', null);
        $app->putFile('index.html', "<script>db.from('pengaturan').insert({kunci:'x'})</script>", 'text/html; charset=utf-8');
        $upload = fn () => $this->actingAs($this->it)->post(route('hosted-apps.admin.db.import', $app), [
            'import_file' => UploadedFile::fake()->createWithContent('00_instalasi.sql', self::INSTALL_SQL),
            'sql_mode' => 'merge',
        ]);

        $upload()->assertRedirect()->assertSessionHas('sql_report_fresh');
        $report = $app->fresh()->dbSetting('last_import'); // kept with the app, readable later
        $this->assertSame('00_instalasi.sql', $report['file']);
        $t = fn (string $name) => HostedAppTable::where('hosted_app_id', $app->id)->where('name', $name)->first();

        // Keys, defaults, unique columns, from CREATE TABLE / ALTER TABLE / CREATE UNIQUE INDEX.
        $this->assertSame(['id', 'bigint', [['nama']], ['aktif' => true]], [$t('pegawai')->primary_key, $t('pegawai')->id_type, $t('pegawai')->unique_keys, $t('pegawai')->defaults]);
        $this->assertSame(['id', 'manual', [['username']], ['role' => 'pegawai']], [$t('profiles')->primary_key, $t('profiles')->id_type, $t('profiles')->unique_keys, $t('profiles')->defaults]);
        $this->assertSame('uuid', $t('catatan')->id_type);
        $this->assertSame(['riwayat' => [], 'tanggal' => 'today()', 'dibuat_oleh' => 'auth.uid()', 'dibuat_pada' => 'now()'], $t('catatan')->defaults);
        $this->assertSame([['isi', 'tanggal']], $t('catatan')->unique_keys);

        // RLS policies → access rules (a missing policy = only server functions).
        $this->assertSame(['select' => ['auth'], 'insert' => [], 'update' => [], 'delete' => []], $t('pengaturan')->access);
        $this->assertSame(['select' => ['public'], 'insert' => ['role:admin'], 'update' => ['role:admin'], 'delete' => ['role:admin']], $t('pegawai')->access);
        $this->assertSame(['owner:dibuat_oleh'], $t('catatan')->rule('insert'));
        $this->assertSame(['role:admin,pegawai_keuangan', 'owner:pembuat=nama'], $t('catatan')->rule('update'));
        $this->assertSame([], $t('catatan')->rule('delete'));
        $this->assertSame('profiles.role', $app->fresh()->dbSetting('role_source'));

        // Rows: ON CONFLICT handling, E'' strings, the run-once DO block, INSERT … SELECT skipped.
        $db = AppDatabase::for($app->fresh());
        $this->assertSame(['21710', "B-{urut}\n", "Jum'at", 'ok'], array_column(array_values($db->rows('pengaturan')), 'nilai'));
        $this->assertSame([[1, 'Ani', true], [2, 'Budi', true]], array_map(fn ($r) => [$r['id'], $r['nama'], $r['aktif']], array_values($db->rows('pegawai'))));
        $welcome = array_values($db->rows('catatan'))[0];
        $this->assertSame(['Selamat datang', [], now('Asia/Jakarta')->toDateString()], [$welcome['isi'], $welcome['riwayat'], $welcome['tanggal']]);

        // The report: functions the pack doesn't cover, what was skipped, and what to check.
        $this->assertSame(['peran'], $report['functions']['handled']);
        $this->assertSame(['hitung'], $report['functions']['missing']);
        $this->assertSame(1, $report['skipped']['INSERT … SELECT']);
        $notes = implode("\n", $report['notes']);
        $this->assertStringContainsString('c_hapus', $notes);
        $this->assertStringContainsString('INSERT pada tabel "pengaturan"', $notes);
        $this->actingAs($this->it)->get(route('hosted-apps.admin.db.show', $app))->assertSee('Hasil impor file SQL')->assertSee('hitung');

        // Running it again changes nothing, as in Supabase (the script is "aman dijalankan ulang").
        $upload()->assertRedirect();
        $db = AppDatabase::for($app->fresh());
        $this->assertSame([4, 2, 1], [count($db->rows('pengaturan')), count($db->rows('pegawai')), count($db->rows('catatan'))]);
        $this->assertSame(1, HostedAppSnapshot::where('hosted_app_id', $app->id)->count()); // the first import found nothing to save
    }

    public function test_upload_html_and_sql_in_one_step(): void
    {
        $html = "<script>const SB_DIRECT='https://abcdefgh.supabase.co', SB_KEY='sb_publishable_x';</script>";
        $this->actingAs($this->it)->post(route('hosted-apps.admin.store'), [
            'name' => 'Catatan', 'category' => 'app', 'year' => 2026, 'slug' => 'catatan', 'visibility' => 'public', 'is_active' => '1',
            'html_file' => UploadedFile::fake()->createWithContent('catatan.html', $html),
            'sql_file' => UploadedFile::fake()->createWithContent('instalasi.sql', self::INSTALL_SQL),
            'first_email' => 'Ani@Uji.test', 'first_password' => 'rahasia9', 'first_nama' => 'Ani', 'first_role' => 'admin',
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'dengan Database RENTAK: 4 tabel')
            && str_contains($m, 'akun ani@uji.test dibuat') && str_contains($m, 'langsung memakai database ini') && str_contains($m, 'hitung'));

        // Database on, file imported, the HTML switched to it, a first account: ready to use.
        $app = HostedApp::where('slug', 'catatan')->sole();
        $this->assertTrue($app->db_enabled && $app->usesRentakSwitch());
        $this->assertSame('profiles.role', $app->dbSetting('role_source'));
        $this->assertSame('instalasi.sql', $app->dbSetting('last_import')['file']);
        $this->get('/app/2026/catatan/')->assertSee("SB_DIRECT='http://localhost/app/2026/catatan/_db'", false);
        $db = AppDatabase::for($app);
        $this->assertSame([4, 2, 1, 1], [count($db->rows('pengaturan')), count($db->rows('pegawai')), count($db->rows('catatan')), count($db->rows('profiles'))]);
        $this->assertSame(0, HostedAppSnapshot::where('hosted_app_id', $app->id)->count()); // a brand-new database had nothing to save

        $token = $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'ani@uji.test', 'password' => 'rahasia9'], [], 'catatan')->assertOk()->json('access_token');
        $this->api('POST', '/rest/v1/pegawai', ['nama' => 'Citra'], $this->as($token), 'catatan')->assertCreated(); // role admin, from profiles
    }

    public function test_a_bad_sql_file_creates_nothing(): void
    {
        $count = HostedApp::count();
        $this->actingAs($this->it)->post(route('hosted-apps.admin.store'), [
            'name' => 'Rusak', 'category' => 'app', 'year' => 2026, 'slug' => 'rusak', 'visibility' => 'public', 'is_active' => '1',
            'html_file' => UploadedFile::fake()->createWithContent('rusak.html', '<p>x</p>'),
            'sql_file' => UploadedFile::fake()->createWithContent('data.sql', 'ini bukan sql'),
        ])->assertSessionHasErrors('sql_file');
        $this->assertSame($count, HostedApp::count());
    }

    public function test_a_new_version_with_sql_only_adds_what_is_new(): void
    {
        $db = AppDatabase::for($this->hosted);
        $before = $db->find('format_nomor', 'surat_keluar')['pola'];
        $rules = $this->hosted->dbTables()->where('name', 'format_nomor')->value('access');
        $update = <<<'SQL'
create table if not exists format_nomor (jenis text primary key, pola text not null);
insert into format_nomor (jenis, pola) values ('surat_keluar', 'X-{urut}'), ('sk_kpa', '{urut3} Tahun {tahun}')
  on conflict (jenis) do update set pola = excluded.pola;
create table if not exists catatan_baru (id bigserial primary key, isi text, dibuat_pada timestamptz default now());
alter table catatan_baru enable row level security;
create policy baca on catatan_baru for select to authenticated using (true);
insert into catatan_baru (isi) values ('pertama');
SQL;

        $this->actingAs($this->it)->put(route('hosted-apps.admin.update', $this->hosted), [
            'name' => 'Demo v2', 'category' => 'app', 'year' => 2026, 'slug' => 'demo', 'visibility' => 'public', 'is_active' => '1',
            'html_file' => UploadedFile::fake()->createWithContent('v2.html', '<p>versi 2</p>'),
            'sql_file' => UploadedFile::fake()->createWithContent('patch-v2.sql', $update),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'data yang sudah ada tidak diubah'));

        $db = AppDatabase::for($this->hosted->fresh());
        $this->assertSame($before, $db->find('format_nomor', 'surat_keluar')['pola']); // existing row untouched, despite DO UPDATE
        $this->assertSame('{urut3} Tahun {tahun}', $db->find('format_nomor', 'sk_kpa')['pola']); // new row added
        $this->assertSame($rules, $this->hosted->dbTables()->where('name', 'format_nomor')->value('access')); // file says nothing about its RLS
        $this->assertSame(['pertama'], array_column(array_values($db->rows('catatan_baru')), 'isi'));
        $this->assertSame(['select' => ['auth'], 'insert' => [], 'update' => [], 'delete' => []], $this->hosted->dbTables()->where('name', 'catatan_baru')->value('access'));
        $this->assertSame(3, HostedAppUser::where('hosted_app_id', $this->hosted->id)->count()); // accounts untouched
        $this->assertSame(1, HostedAppSnapshot::where('hosted_app_id', $this->hosted->id)->where('reason', 'before_update')->count()); // one copy, before both changes
        $this->get('/app/2026/demo/')->assertSee('versi 2');
    }

    public function test_each_app_chooses_supabase_or_the_rentak_database(): void
    {
        $html = "<script>const SB_DIRECT='https://abcdefgh.supabase.co', SB_KEY='sb_publishable_x';</script>";
        $fields = fn (array $more = []) => $more + ['name' => 'Tamu', 'category' => 'app', 'year' => 2026, 'slug' => 'tamu', 'visibility' => 'public', 'is_active' => '1'];
        $onRentak = "SB_DIRECT='http://localhost/app/2026/tamu/_db'";
        $onSupabase = "SB_DIRECT='https://abcdefgh.supabase.co'";
        $this->actingAs($this->it);

        // An SQL file goes only with the RENTAK database; nothing is created.
        $this->post(route('hosted-apps.admin.store'), $fields([
            'db_choice' => 'outside',
            'html_file' => UploadedFile::fake()->createWithContent('tamu.html', $html),
            'sql_file' => UploadedFile::fake()->createWithContent('instalasi.sql', self::INSTALL_SQL),
        ]))->assertSessionHasErrors('sql_file');
        $this->assertFalse(HostedApp::where('slug', 'tamu')->exists());

        // Supabase: RENTAK only serves the files, the HTML keeps calling Supabase.
        $this->post(route('hosted-apps.admin.store'), $fields([
            'db_choice' => 'outside',
            'html_file' => UploadedFile::fake()->createWithContent('tamu.html', $html),
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'tetap di database yang dipanggil HTML-nya: abcdefgh.supabase.co'));
        $app = HostedApp::where('slug', 'tamu')->sole();
        $this->assertSame([false, HostedApp::DB_OUTSIDE], [$app->db_enabled, $app->databaseChoice()]);
        $this->get('/app/2026/tamu/')->assertSee($onSupabase, false);
        $this->get(route('hosted-apps.admin.edit', $app))->assertOk()
            ->assertSee('value="outside" checked', false)->assertSee('HTML ini memanggil:')->assertSee('abcdefgh.supabase.co');

        // Later, RENTAK with the developer's SQL: set up and switched in one save; the HTML is not touched.
        $this->put(route('hosted-apps.admin.update', $app), $fields([
            'db_choice' => 'rentak',
            'sql_file' => UploadedFile::fake()->createWithContent('instalasi.sql', self::INSTALL_SQL),
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'Database RENTAK disiapkan: 4 tabel') && str_contains($m, 'langsung memakai database ini'));
        $app->refresh();
        $this->assertSame([true, HostedApp::DB_RENTAK], [$app->db_enabled, $app->databaseChoice()]);
        $this->get('/app/2026/tamu/')->assertSee($onRentak, false);
        $this->assertSame($html, base64_decode($app->files()->where('path', 'index.html')->value('content')));
        $this->get(route('hosted-apps.admin.index'))->assertSee('Database RENTAK')->assertDontSee('belum dipakai');
        AppDatabase::for($app)->insert('pegawai', [['nama' => 'Citra']], new Query(), new Prefer(), Caller::system()); // written while on RENTAK

        // Back to Supabase: only where the app sends its calls changes; RENTAK keeps the data.
        $this->put(route('hosted-apps.admin.update', $app), $fields(['db_choice' => 'outside']))
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'kembali memakai database yang dipanggil HTML-nya'));
        $app->refresh();
        $this->assertSame([true, HostedApp::DB_OUTSIDE], [$app->db_enabled, $app->databaseChoice()]);
        $this->get('/app/2026/tamu/')->assertSee($onSupabase, false);
        $this->assertCount(3, AppDatabase::for($app)->rows('pegawai'));
        $this->get(route('hosted-apps.admin.index'))->assertSee('belum dipakai');
        $this->get(route('hosted-apps.admin.edit', $app))->assertSee('value="outside" checked', false)->assertSee('sudah disiapkan');

        // And to RENTAK again, no SQL needed: the same data is there.
        $this->put(route('hosted-apps.admin.update', $app), $fields(['db_choice' => 'rentak']))
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'alamat Supabase di HTML dialihkan'));
        $this->get('/app/2026/tamu/')->assertSee($onRentak, false);
        $this->api('GET', '/rest/v1/pegawai?select=nama&order=id', null, [], 'tamu')->assertExactJson([['nama' => 'Ani'], ['nama' => 'Budi'], ['nama' => 'Citra']]);

        // Saving without a choice (or a new HTML only) leaves it as it is.
        $this->put(route('hosted-apps.admin.update', $app), $fields(['html_file' => UploadedFile::fake()->createWithContent('v2.html', $html . '<p>v2</p>')]))
            ->assertSessionHasNoErrors();
        $this->assertSame(HostedApp::DB_RENTAK, $app->fresh()->databaseChoice());
        $this->get('/app/2026/tamu/')->assertSee($onRentak, false)->assertSee('v2');
        $this->assertCount(3, AppDatabase::for($app->fresh())->rows('pegawai'));
    }

    public function test_the_rentak_database_without_an_sql_file_starts_empty(): void
    {
        $this->actingAs($this->it)->post(route('hosted-apps.admin.store'), [
            'name' => 'Kosong', 'category' => 'app', 'year' => 2026, 'slug' => 'kosong', 'visibility' => 'public', 'is_active' => '1',
            'db_choice' => 'rentak',
            'html_file' => UploadedFile::fake()->createWithContent('kosong.html', "<script>createClient('https://abcdefgh.supabase.co','k')</script>"),
            'first_email' => 'ani@uji.test', 'first_password' => 'rahasia9',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'masih kosong')
            && str_contains($m, 'akun ani@uji.test dibuat') && str_contains($m, 'langsung memakai database ini'));

        $app = HostedApp::where('slug', 'kosong')->sole();
        $this->assertSame([true, true, 0], [$app->db_enabled, $app->usesRentakSwitch(), $app->dbTables()->count()]);
        $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'ani@uji.test', 'password' => 'rahasia9'], [], 'kosong')->assertOk();
        $this->get(route('hosted-apps.admin.edit', $app))->assertOk()->assertSee('value="rentak" checked', false);
    }

    public function test_sql_import_of_a_dump_with_copy_data_and_accounts(): void
    {
        $uid = (string) Str::uuid();
        $hash = '$2a$' . substr(password_hash('sandiLama1', PASSWORD_BCRYPT, ['cost' => 4]), 4); // Supabase stores $2a$ bcrypt
        $copy = fn (array ...$rows) => implode("\n", array_map(fn ($r) => implode("\t", $r), $rows)) . "\n\\.\n";
        $dump = "SET statement_timeout = 0;\nSELECT pg_catalog.set_config('search_path', '', false);\n"
            . "CREATE TABLE public.tamu (\n    id bigint NOT NULL,\n    nama text NOT NULL,\n    hadir boolean DEFAULT false,\n    data jsonb,\n    datang timestamp with time zone DEFAULT now(),\n    tags text[]\n);\n"
            . "ALTER TABLE public.tamu ALTER COLUMN id ADD GENERATED BY DEFAULT AS IDENTITY (\n    SEQUENCE NAME public.tamu_id_seq\n    START WITH 1\n    CACHE 1\n);\n"
            . "CREATE TABLE public.profiles (\n    id uuid NOT NULL,\n    nama text,\n    role text DEFAULT 'pegawai'::text NOT NULL\n);\n"
            . "COPY public.tamu (id, nama, hadir, data, datang, tags) FROM stdin;\n"
            . $copy(['1', 'Ani', 't', '{"kota": "Batam"}', '2026-01-05 10:22:33.123+00', '{a,"b c"}'], ['2', 'Budi\\tB', 'f', '\\N', '2026-01-06 08:00:00+07', '\\N'])
            . "COPY public.profiles (id, nama, role) FROM stdin;\n" . $copy([$uid, 'Ani', 'admin'])
            . "COPY auth.users (instance_id, id, aud, role, email, encrypted_password, raw_user_meta_data, created_at, last_sign_in_at, deleted_at, is_anonymous) FROM stdin;\n"
            . $copy(['00000000-0000-0000-0000-000000000000', $uid, 'authenticated', 'authenticated', 'Ani@Uji.test', $hash, '{"nama": "Ani"}', '2026-01-01 00:00:00+00', '\\N', '\\N', 'f'])
            . "SELECT pg_catalog.setval('public.tamu_id_seq', 41, true);\n"
            . "ALTER TABLE ONLY public.tamu\n    ADD CONSTRAINT tamu_pkey PRIMARY KEY (id);\n"
            . "ALTER TABLE ONLY public.profiles\n    ADD CONSTRAINT profiles_pkey PRIMARY KEY (id);\n"
            . "ALTER TABLE public.tamu ENABLE ROW LEVEL SECURITY;\n"
            . "CREATE POLICY baca ON public.tamu FOR SELECT TO authenticated USING (true);\n"
            . "CREATE POLICY ubah ON public.tamu FOR UPDATE TO authenticated USING ((EXISTS ( SELECT 1\n   FROM public.profiles p\n  WHERE ((p.id = ( SELECT auth.uid() AS uid)) AND (p.role = ANY (ARRAY['admin'::text, 'operator'::text]))))));\n";

        // Replace mode, uploaded gzipped: the app's database becomes exactly the dump.
        $this->actingAs($this->it)->post(route('hosted-apps.admin.db.import', $this->hosted), [
            'import_file' => UploadedFile::fake()->createWithContent('backup.sql.gz', gzencode($dump)),
            'sql_mode' => 'replace',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $app = $this->hosted->fresh();
        $this->assertSame(['profiles', 'tamu'], $app->dbTables()->orderBy('name')->pluck('name')->all());
        $tamu = $app->dbTables()->where('name', 'tamu')->first();
        $this->assertSame(['id', 'bigint', 42], [$tamu->primary_key, $tamu->id_type, $tamu->next_id]);
        $this->assertSame(['select' => ['auth'], 'insert' => [], 'update' => ['role:admin,operator'], 'delete' => []], $tamu->access);

        [$ani, $budi] = array_values(AppDatabase::for($app)->rows('tamu'));
        $this->assertSame([1, true, 'Batam', '2026-01-05T10:22:33.123+00:00', ['a', 'b c']], [$ani['id'], $ani['hadir'], $ani['data']->kota, $ani['datang'], $ani['tags']]);
        $this->assertSame(["Budi\tB", false, null, '2026-01-06T08:00:00+07:00', null], [$budi['nama'], $budi['hadir'], $budi['data'], $budi['datang'], $budi['tags']]);

        // The account keeps its Supabase password; the old test accounts are gone (replace).
        $this->assertSame(['ani@uji.test'], HostedAppUser::where('hosted_app_id', $app->id)->pluck('email')->all());
        $this->assertSame('admin', HostedAppUser::where('uid', $uid)->value('role'));
        $token = $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'ani@uji.test', 'password' => 'sandiLama1'])->assertOk()->json('access_token');
        $this->api('PATCH', '/rest/v1/tamu?id=eq.2', ['hadir' => true], $this->as($token) + ['Prefer' => 'return=representation'])->assertJsonPath('0.hadir', true);
        $this->assertSame(1, HostedAppSnapshot::where('hosted_app_id', $app->id)->where('reason', 'before_import')->count());
    }

    // ---- Database page (IT staff) --------------------------------------------------

    public function test_only_it_staff_manage_app_databases(): void
    {
        $this->actingAs($this->pegawaiRentak)->get(route('hosted-apps.admin.db.show', $this->hosted))->assertForbidden();
        $this->actingAs($this->it)->get(route('hosted-apps.admin.db.show', $this->hosted))
            ->assertOk()
            ->assertSee('Simpan Data Prod')
            ->assertSee("new URL('_db',location.href)")
            ->assertSee('Tersambung ke RENTAK');
    }

    public function test_switch_points_the_unchanged_html_at_the_app_database(): void
    {
        $html = "<script>const SB_DIRECT='https://abcdefgh.supabase.co', SB_PROXY='https://simpati-api.umum.workers.dev', SB_KEY='sb_publishable_x';</script>"
            . '<a href="https://supabase.com/docs">docs</a>';
        $app = $this->makeApp('lama', null);
        $app->putFile('index.html', $html, 'text/html; charset=utf-8');
        $app->putFile('config.js', "fetch('https://abcdefgh.supabase.co/rest/v1/t')", 'text/javascript; charset=utf-8');
        $app->putFile('gaya.css', '/* https://abcdefgh.supabase.co */', 'text/css; charset=utf-8');

        // Off: served exactly as stored.
        $plain = $this->get('/app/2026/lama/')->assertOk()->assertSee("SB_DIRECT='https://abcdefgh.supabase.co'", false);
        $plainTag = $plain->headers->get('ETag');
        $this->assertSame(['abcdefgh.supabase.co', 'simpati-api.umum.workers.dev'], $app->outsideDatabaseHosts());

        // Only IT staff flip it.
        $this->actingAs($this->pegawaiRentak)->post(route('hosted-apps.admin.db.connect', $app), ['use_rentak' => 1])->assertForbidden();
        $this->actingAs($this->it)->get(route('hosted-apps.admin.db.show', $app))->assertOk()->assertSee('Masih ke Supabase')->assertSee('Pakai Database RENTAK');
        $this->post(route('hosted-apps.admin.db.connect', $app), ['use_rentak' => 1])->assertRedirect()->assertSessionHas('success');
        $this->assertTrue($app->fresh()->usesRentakSwitch());

        // On: both addresses lead to this app's database, in the HTML and its scripts.
        $db = 'http://localhost/app/2026/lama/_db';
        $on = $this->get('/app/2026/lama/', ['If-None-Match' => $plainTag])->assertOk() // a browser's cached copy is replaced
            ->assertSee("SB_DIRECT='{$db}', SB_PROXY='{$db}'", false)
            ->assertSee('https://supabase.com/docs', false) // Supabase's own site is not a database
            ->assertDontSee('abcdefgh.supabase.co', false)
            ->assertDontSee('workers.dev', false);
        $this->assertNotSame($plainTag, $on->headers->get('ETag'));
        $this->get('/app/2026/lama/', ['If-None-Match' => $on->headers->get('ETag')])->assertStatus(304);
        $this->get('/app/2026/lama/config.js')->assertSee("fetch('{$db}/rest/v1/t')", false);
        $this->get('/app/2026/lama/gaya.css')->assertSee('https://abcdefgh.supabase.co', false);
        $this->assertSame($html, base64_decode($app->files()->where('path', 'index.html')->value('content')));
        $this->get(route('hosted-apps.admin.db.show', $app))->assertSee('Tersambung ke RENTAK')->assertSee('oleh IT');

        // Off again: straight back to Supabase.
        $this->post(route('hosted-apps.admin.db.connect', $app), ['use_rentak' => 0])->assertRedirect();
        $this->get('/app/2026/lama/')->assertSee("SB_DIRECT='https://abcdefgh.supabase.co'", false);
    }

    public function test_firewall_check_answers_everything_and_touches_nothing(): void
    {
        $rows = HostedAppRow::count();
        $this->api('GET', '/cek-firewall/rest/v1/pengaturan?select=*&kunci=like.desk%3A%25&order=created_at.desc.nullslast')
            ->assertOk()->assertHeader('X-Rentak-Db', '1')->assertExactJson(['ok' => true]);
        $this->api('POST', '/cek-firewall/rest/v1/register?select=*', [['catatan' => 'select yang aktif dari tabel; delete lama']])->assertOk();
        $this->api('DELETE', '/cek-firewall/rest/v1/register?id=eq.1')->assertOk();
        $this->api('POST', '/cek-firewall/auth/v1/token?grant_type=password', ['email' => 'a@b.c', 'password' => 'x'])->assertOk();
        $this->assertSame($rows, HostedAppRow::count());

        // RENTAK's own errors carry the stamp too, so the page can tell them from a firewall's block page.
        $this->api('GET', '/rest/v1/tidak_ada?select=*')->assertNotFound()->assertHeader('X-Rentak-Db', '1');
        $this->actingAs($this->it)->get(route('hosted-apps.admin.db.show', $this->hosted))->assertSee('Cek firewall');
    }

    public function test_switch_needs_the_database_on(): void
    {
        $app = HostedApp::create(['name' => 'Baru', 'category' => 'app', 'year' => 2026, 'slug' => 'baru', 'visibility' => 'public', 'is_active' => true]);
        $this->actingAs($this->it)->post(route('hosted-apps.admin.db.connect', $app), ['use_rentak' => 1])->assertSessionHas('error');
        $this->assertFalse($app->fresh()->usesRentakSwitch());
    }

    public function test_an_old_jwt_shaped_public_key_counts_as_a_guest(): void
    {
        // Older Supabase projects have JWT-shaped public keys; switched apps keep sending theirs.
        $legacy = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJyb2xlIjoiYW5vbiJ9.c2lnbmF0dXJl';
        $this->api('GET', '/rest/v1/pegawai?select=*', null, ['apikey' => $legacy, 'Authorization' => 'Bearer ' . $legacy])
            ->assertOk()->assertExactJson([]);
        // Any other token that isn't this app's own is still refused.
        $this->api('GET', '/rest/v1/pegawai?select=*', null, ['Authorization' => 'Bearer ' . $legacy])
            ->assertStatus(401)->assertJsonPath('code', 'PGRST301');
    }

    public function test_enabling_with_the_simpati_pack_creates_its_tables(): void
    {
        $app = HostedApp::create(['name' => 'Baru', 'category' => 'app', 'year' => 2026, 'slug' => 'baru', 'visibility' => 'public', 'is_active' => true]);
        $this->actingAs($this->it)->post(route('hosted-apps.admin.db.settings', $app), ['function_pack' => 'simpati'])->assertRedirect();
        $app->refresh();
        $this->assertTrue($app->db_enabled);
        $this->assertSame('profiles.role', $app->dbSetting('role_source'));
        $this->assertSame('jenis,tahun', $app->dbTables()->where('name', 'nomor_counter')->value('primary_key'));
        $this->assertSame(25, $app->dbTables()->count());
    }

    public function test_updating_the_app_keeps_data_and_saves_a_copy_first(): void
    {
        $before = HostedAppRow::where('hosted_app_id', $this->hosted->id)->count();
        $this->actingAs($this->it)->put(route('hosted-apps.admin.update', $this->hosted), [
            'name' => 'Demo v2', 'category' => 'app', 'year' => 2026, 'slug' => 'demo', 'visibility' => 'public', 'is_active' => '1',
            'html_file' => UploadedFile::fake()->createWithContent('v2.html', '<p>versi 2</p>'),
        ])->assertRedirect()->assertSessionHas('success', fn ($m) => str_contains($m, 'Data produksi tidak berubah'));

        $this->assertSame($before, HostedAppRow::where('hosted_app_id', $this->hosted->id)->count());
        $snap = HostedAppSnapshot::where('hosted_app_id', $this->hosted->id)->sole();
        $this->assertSame('before_update', $snap->reason);
        $this->assertSame(3, $snap->stats['users']);
        $this->get('/app/2026/demo/')->assertSee('versi 2');
    }

    public function test_simpan_data_prod_and_restore(): void
    {
        $this->actingAs($this->it)->post(route('hosted-apps.admin.db.snapshots.store', $this->hosted), ['label' => 'Sebelum uji'])->assertRedirect();
        $snap = HostedAppSnapshot::where('hosted_app_id', $this->hosted->id)->sole();

        $t = $this->as($this->token());
        $this->api('POST', '/rest/v1/pegawai', ['nama' => 'Pegawai Baru'], $t)->assertCreated();
        $this->api('DELETE', '/rest/v1/klasifikasi?kode=eq.KA.110', null, $t)->assertNoContent();

        $this->actingAs($this->it)->post(route('hosted-apps.admin.db.snapshots.restore', [$this->hosted, $snap->id]))->assertRedirect();
        $this->assertSame(['Budi'], array_column($this->api('GET', '/rest/v1/pegawai?select=nama', null, $t)->json(), 'nama'));
        $this->assertSame(['KA.110'], array_column($this->api('GET', '/rest/v1/klasifikasi?select=kode', null, $t)->json(), 'kode'));
        $this->assertSame(['manual', 'before_restore'], HostedAppSnapshot::where('hosted_app_id', $this->hosted->id)->orderBy('id')->pluck('reason')->all());

        $this->get(route('hosted-apps.admin.db.snapshots.download', [$this->hosted, $snap->id]))
            ->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="demo-2026-salinan-' . $snap->created_at->format('Ymd-His') . '.json"');
    }

    public function test_import_from_supabase_keeps_passwords_and_ids(): void
    {
        $target = HostedApp::create(['name' => 'Target', 'category' => 'app', 'year' => 2026, 'slug' => 'target', 'visibility' => 'public', 'is_active' => true]);
        AppDatabase::enable($target, 'simpati');
        $uid = (string) Str::uuid();
        $supabaseHash = str_replace('$2y$', '$2a$', password_hash('sandiLama1', PASSWORD_BCRYPT));
        $export = json_encode(['source' => 'supabase', 'tables' => [
            'profiles' => [['id' => $uid, 'email' => 'lama@uji.test', 'nama' => 'Lama', 'role' => 'admin', 'username' => 'lama']],
            'klasifikasi' => [['kode' => 'KA.110', 'uraian' => 'Arsip'], ['kode' => 'DL', 'uraian' => 'Diklat']],
            'register' => [['id' => 41, 'jenis' => 'surat_keluar', 'tahun' => 2026, 'urut' => 1, 'nomor' => 'B-001', 'tanggal' => '2026-01-02', 'meta' => new \stdClass()]],
            'tabel_baru' => [['id' => 'a1b2c3d4-0000-4000-8000-000000000001', 'x' => 1]],
        ], 'users' => [['id' => $uid, 'email' => 'lama@uji.test', 'encrypted_password' => $supabaseHash, 'created_at' => '2025-01-01T00:00:00+00:00']]]);
        // The Supabase SQL editor's CSV download wraps it in one "rentak_export" cell.
        $csv = "rentak_export\n\"" . str_replace('"', '""', $export) . "\"\n";

        $this->actingAs($this->it)->post(route('hosted-apps.admin.db.import', $target), [
            'import_file' => UploadedFile::fake()->createWithContent('supabase.csv', $csv),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->api('POST', '/auth/v1/token?grant_type=password', ['email' => 'lama@uji.test', 'password' => 'sandiLama1'], [], 'target')
            ->assertOk()->assertJsonPath('user.id', $uid);
        $tables = $target->dbTables()->get()->keyBy('name');
        $this->assertSame(['klasifikasi', 'profiles', 'register', 'tabel_baru'], $tables->keys()->sort()->values()->all());
        $this->assertSame('kode', $tables['klasifikasi']->primary_key);        // from the pack preset
        $this->assertSame(42, $tables['register']->next_id);                 // continues after imported ids
        $this->assertSame('uuid', $tables['tabel_baru']->id_type);           // guessed
        $this->assertSame('{}', json_encode(json_decode(HostedAppRow::where('table_name', 'register')->where('hosted_app_id', $target->id)->value('data'))->meta));
    }

    public function test_copy_production_data_into_a_test_app(): void
    {
        $test = HostedApp::create(['name' => 'Uji', 'category' => 'app', 'year' => 2026, 'slug' => 'uji', 'visibility' => 'public', 'is_active' => true]);
        AppDatabase::enable($test, 'simpati');
        $prodRows = HostedAppRow::where('hosted_app_id', $this->hosted->id)->count();

        $this->actingAs($this->it)->post(route('hosted-apps.admin.db.copy', $test), ['source_app' => $this->hosted->id])->assertRedirect();

        $this->assertSame($prodRows, HostedAppRow::where('hosted_app_id', $test->id)->count());
        $t = $this->as($this->token('admin@uji.test', 'rahasia1', 'uji'));
        $this->api('POST', '/rest/v1/pegawai', ['nama' => 'Hanya di uji'], $t, 'uji')->assertCreated();
        $this->assertSame($prodRows, HostedAppRow::where('hosted_app_id', $this->hosted->id)->count()); // production untouched
    }

    public function test_table_settings_rows_and_accounts_from_the_admin_page(): void
    {
        $this->actingAs($this->it);
        $this->post(route('hosted-apps.admin.db.tables.store', $this->hosted), ['name' => 'daftar_tamu', 'primary_key' => 'id', 'id_type' => 'bigint'])->assertRedirect();
        $this->put(route('hosted-apps.admin.db.tables.update', [$this->hosted, 'daftar_tamu']), [
            'primary_key' => 'id', 'id_type' => 'bigint', 'next_id' => 100, 'unique_keys' => "email", 'defaults' => "hadir = false\ndibuat_pada = now()",
            'access' => ['select' => ['mode' => 'public'], 'insert' => ['mode' => 'public'], 'update' => ['mode' => 'rules', 'roles' => 'admin'], 'delete' => ['mode' => 'none']],
        ])->assertSessionHasNoErrors();
        $table = HostedAppTable::where('name', 'daftar_tamu')->sole();
        $this->assertSame(['public'], $table->rule('select'));
        $this->assertSame(['role:admin'], $table->rule('update'));
        $this->assertSame([], $table->rule('delete'));
        $this->assertSame(['hadir' => false, 'dibuat_pada' => 'now()'], $table->defaults);

        auth()->logout();
        $this->api('POST', '/rest/v1/daftar_tamu', ['nama' => 'Tamu', 'email' => 't@x.id'], ['Prefer' => 'return=representation'])
            ->assertCreated()->assertJsonPath('0.id', 100)->assertJsonPath('0.hadir', false);

        $this->actingAs($this->it);
        $row = HostedAppRow::where('table_name', 'daftar_tamu')->sole();
        $this->put(route('hosted-apps.admin.db.rows.update', [$this->hosted, 'daftar_tamu', $row->id]), ['row_json_' . $row->id => '{"id": 100, "nama": "Tamu Benar", "email": "t@x.id"}'])->assertSessionHasNoErrors();
        $this->assertSame('Tamu Benar', json_decode($row->fresh()->data)->nama);
        $this->post(route('hosted-apps.admin.db.rows.store', [$this->hosted, 'daftar_tamu']), ['row_json' => '{"nama": "Dua", "email": "t@x.id"}'])->assertSessionHasErrors('row_json');

        $this->post(route('hosted-apps.admin.db.users.store', $this->hosted), ['email' => 'Baru@Uji.test', 'nama' => 'Orang Baru', 'password' => 'sandi123', 'role' => 'pegawai'])->assertSessionHasNoErrors();
        $user = HostedAppUser::where('email', 'baru@uji.test')->sole();
        $this->assertSame('Orang Baru', AppDatabase::for($this->hosted)->find('profiles', $user->uid)['nama']);
        $this->put(route('hosted-apps.admin.db.users.password', [$this->hosted, $user->id]), ['password_' . $user->id => 'gantiSandi'])->assertSessionHasNoErrors();
        auth()->logout();
        $this->token('baru@uji.test', 'gantiSandi');
        $this->actingAs($this->it)->delete(route('hosted-apps.admin.db.users.destroy', [$this->hosted, $user->id]))->assertRedirect();
        $this->assertNull(AppDatabase::for($this->hosted)->find('profiles', $user->uid));

        $this->get(route('hosted-apps.admin.db.tables.show', [$this->hosted, 'daftar_tamu']))->assertOk()->assertSee('Tamu Benar');
        $this->delete(route('hosted-apps.admin.db.tables.destroy', [$this->hosted, 'daftar_tamu']))->assertRedirect();
        $this->assertSame('before_table_delete', HostedAppSnapshot::latest('id')->value('reason'));
    }

    public function test_export_round_trips_and_deleting_the_app_removes_its_database(): void
    {
        $json = $this->actingAs($this->it)->get(route('hosted-apps.admin.db.export', $this->hosted))->assertOk()->getContent();
        $copy = HostedApp::create(['name' => 'Kopi', 'category' => 'app', 'year' => 2025, 'slug' => 'demo', 'visibility' => 'public', 'is_active' => true]);
        $copy->update(['db_enabled' => true]);
        DataTransfer::import($copy, DataTransfer::parse($json), $this->it);
        $this->assertSame(DataTransfer::stats($this->hosted), DataTransfer::stats($copy));
        $this->assertSame('simpati', $copy->fresh()->dbSetting('function_pack'));

        $this->delete(route('hosted-apps.admin.destroy', $this->hosted))->assertRedirect();
        foreach ([HostedAppRow::class, HostedAppTable::class, HostedAppUser::class, HostedAppFile::class] as $model) {
            $this->assertSame(0, $model::where('hosted_app_id', $this->hosted->id)->count(), $model);
        }
        $this->assertGreaterThan(0, HostedAppRow::where('hosted_app_id', $copy->id)->count());
    }
}
