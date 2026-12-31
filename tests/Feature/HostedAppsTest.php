<?php

namespace Tests\Feature;

use App\Models\HostedApp;
use App\Models\HostedAppFile;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Aplikasi Web: HTML apps uploaded by IT staff, served at
 * /{category}/{year}/{slug}/ with per-app access rules.
 *
 * Runs on its own in-memory SQLite database (users + the two hosted-app
 * tables), so it does not depend on the MySQL connection in .env.
 */
class HostedAppsTest extends TestCase
{
    private User $it;

    private User $admin;

    private User $pegawai;

    private const HTML = "<!doctype html><html><head><meta charset=\"utf-8\"><title>Demo – Ünïcode</title>"
        . "<link rel=\"icon\" href=\"logo-bps.png\"></head><body><img src=\"./img/peta.svg\"><a href=\"#top\">x</a>"
        . "<a href=\"\${LINK}\">y</a><script src=\"https://cdn.example.com/lib.js\"></script></body></html>";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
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

        $this->it =User::forceCreate(['name' => 'IT Staff', 'email' => 'it@bps.go.id', 'password' => bcrypt('secret'), 'is_it_staff' => true]);
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@bps.go.id', 'password' => bcrypt('secret'), 'is_admin' => true]);
        $this->pegawai = User::forceCreate(['name' => 'Pegawai', 'email' => 'pegawai@bps.go.id', 'password' => bcrypt('secret')]);
    }

    /** Laravel's test client trims a trailing "/", but app addresses need it. */
    protected function prepareUrlForRequest($uri)
    {
        $url = parent::prepareUrlForRequest($uri);

        return $uri !== '/' && str_ends_with($uri, '/') ? $url . '/' : $url;
    }

    private function makeApp(array $attributes = [], string $html = self::HTML): HostedApp
    {
        $app = HostedApp::create($attributes + [
            'name' => 'Demo',
            'category' => 'app',
            'year' => 2026,
            'slug' => 'demo',
            'visibility' => HostedApp::VISIBILITY_PUBLIC,
            'is_active' => true,
        ]);
        $app->putFile(HostedApp::ENTRY_FILE, $html, HostedAppFile::mimeFor('index.html', $html));

        return $app;
    }

    // ---- Serving ------------------------------------------------------------

    public function test_public_app_is_served_to_guests_unchanged(): void
    {
        $this->makeApp();

        $response = $this->get('/app/2026/demo/');

        $response->assertOk();
        $this->assertSame(self::HTML, $response->getContent());
        $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_address_without_trailing_slash_redirects_to_canonical_one(): void
    {
        $this->makeApp();

        $this->get('/app/2026/demo')->assertRedirect('http://localhost/app/2026/demo/');
        $this->get('/app/2026/demo?tab=2')->assertRedirect('http://localhost/app/2026/demo/?tab=2');
    }

    public function test_unchanged_file_answers_304(): void
    {
        $this->makeApp();
        $etag = $this->get('/app/2026/demo/')->headers->get('ETag');

        $this->assertNotEmpty($etag);
        $this->get('/app/2026/demo/', ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_login_only_app_sends_guest_to_login_and_back_after_login(): void
    {
        $this->makeApp(['visibility' => HostedApp::VISIBILITY_AUTH]);

        $this->get('/app/2026/demo/')->assertRedirect(route('login'));
        $this->assertSame('http://localhost/app/2026/demo/', session('url.intended'));

        $this->post('/login', ['email' => 'pegawai@bps.go.id', 'password' => 'secret'])
            ->assertRedirect('http://localhost/app/2026/demo/');

        $response = $this->get('/app/2026/demo/');
        $response->assertOk();
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
    }

    public function test_role_app_admits_only_chosen_roles_and_it_staff(): void
    {
        $this->makeApp(['visibility' => HostedApp::VISIBILITY_ROLES, 'allowed_roles' => ['admin']]);

        $this->get('/app/2026/demo/')->assertRedirect(route('login'));
        $this->actingAs($this->pegawai)->get('/app/2026/demo/')
            ->assertStatus(403)
            ->assertSee('Akses Terbatas')
            ->assertSee('Administrator');
        $this->actingAs($this->admin)->get('/app/2026/demo/')->assertOk();
        $this->actingAs($this->it)->get('/app/2026/demo/')->assertOk();
    }

    public function test_inactive_app_exists_only_for_it_staff(): void
    {
        $this->makeApp(['is_active' => false]);

        $this->get('/app/2026/demo/')->assertNotFound();
        $this->actingAs($this->admin)->get('/app/2026/demo/')->assertNotFound();
        $this->actingAs($this->it)->get('/app/2026/demo/')->assertOk();
    }

    public function test_supporting_files_follow_the_apps_access_rule(): void
    {
        $public = $this->makeApp();
        $public->putFile('logo-bps.png', "\x89PNG\r\n\x1a\nbinary\x00bytes", 'image/png');
        $public->putFile('img/peta.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', HostedAppFile::mimeFor('peta.svg', '<svg/>'));

        $logo = $this->get('/app/2026/demo/logo-bps.png');
        $logo->assertOk();
        $this->assertSame("\x89PNG\r\n\x1a\nbinary\x00bytes", $logo->getContent());
        $this->assertSame('image/png', $logo->headers->get('Content-Type'));
        $this->get('/app/2026/demo/img/peta.svg')->assertOk()->assertHeader('Content-Type', 'image/svg+xml; charset=utf-8');
        $this->get('/app/2026/demo/index.html')->assertOk();
        $this->get('/app/2026/demo/missing.png')->assertNotFound();
        $this->get('/app/2026/demo/../../.env')->assertNotFound();

        $private = $this->makeApp(['slug' => 'rahasia', 'visibility' => HostedApp::VISIBILITY_AUTH]);
        $private->putFile('logo-bps.png', 'png', 'image/png');
        $this->get('/app/2026/rahasia/logo-bps.png')->assertForbidden();
        $this->actingAs($this->pegawai)->get('/app/2026/rahasia/logo-bps.png')->assertOk();
    }

    public function test_html_that_is_not_utf8_keeps_its_own_charset(): void
    {
        $latin1 = "<html><head><meta charset=\"ISO-8859-1\"></head><body>caf\xe9</body></html>";
        $this->makeApp([], $latin1);

        $response = $this->get('/app/2026/demo/');
        $this->assertSame('text/html; charset=iso-8859-1', $response->headers->get('Content-Type'));
        $this->assertSame($latin1, $response->getContent());

        $this->assertSame('text/css; charset=windows-1252', HostedAppFile::mimeFor('a.css', "body{content:'\xe9'}"));
    }

    public function test_unknown_app_is_404_and_other_unknown_paths_still_fall_back_home(): void
    {
        $this->get('/app/2026/tidak-ada/')->assertNotFound();
        $this->get('/tidak/ada')->assertRedirect('/');
    }

    public function test_existing_routes_still_win_over_the_app_pattern(): void
    {
        $match = fn (string $uri) => app('router')->getRoutes()->match(Request::create($uri))->getName();

        $this->assertSame('haloip.assign', $match('/haloip/2026/assign'));
        $this->assertSame('haloip.editStatus', $match('/haloip/2026/update-status'));
        $this->assertSame('hosted-apps.show', $match('/app/2026/demo'));
        $this->assertSame('hosted-apps.asset', $match('/app/2026/demo/img/a.png'));
    }

    // ---- Admin (IT staff) ---------------------------------------------------

    private function upload(array $overrides = [], array $files = [])
    {
        return $this->actingAs($this->it)->post(route('hosted-apps.admin.store'), $overrides + [
            'name' => 'SIMPATI - 2171',
            'category' => 'app',
            'year' => 2026,
            'slug' => 'simpati-2171',
            'visibility' => 'public',
            'is_active' => '1',
            'html_file' => UploadedFile::fake()->createWithContent('simpati-2171-indeks.html', self::HTML),
        ] + $files);
    }

    public function test_only_it_staff_can_open_the_admin_pages(): void
    {
        $this->get(route('hosted-apps.admin.index'))->assertRedirect(route('login'));
        $this->actingAs($this->pegawai)->get(route('hosted-apps.admin.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('hosted-apps.admin.index'))->assertForbidden();
        $this->actingAs($this->admin)->post(route('hosted-apps.admin.store'), [])->assertForbidden();

        $this->actingAs($this->it)->get(route('hosted-apps.admin.index'))->assertOk()->assertSee('Belum ada aplikasi');
        $this->actingAs($this->it)->get(route('hosted-apps.admin.create'))->assertOk()->assertSee('Upload Aplikasi HTML');
    }

    public function test_it_staff_uploads_an_app_and_gets_its_address(): void
    {
        $response = $this->upload([], [
            'assets' => [UploadedFile::fake()->createWithContent('logo-bps.png', 'png-bytes')],
        ]);

        $app = HostedApp::firstOrFail();
        $response->assertRedirect(route('hosted-apps.admin.edit', $app));
        $response->assertSessionHas('saved_url', 'http://localhost/app/2026/simpati-2171/');
        $this->assertSame($this->it->id, $app->created_by);
        $this->assertEqualsCanonicalizing(['index.html', 'logo-bps.png'], $app->files()->pluck('path')->all());

        auth()->logout();
        $this->get('/app/2026/simpati-2171/')->assertOk()->assertSee('Ünïcode', false);
        $this->get('/app/2026/simpati-2171/logo-bps.png')->assertOk();

        // The edit page names the referenced file that is still missing.
        $this->actingAs($this->it)->get(route('hosted-apps.admin.edit', $app))
            ->assertOk()
            ->assertSee('img/peta.svg')
            ->assertSee('belum diupload');
        $this->actingAs($this->it)->get(route('hosted-apps.admin.index'))
            ->assertSee('SIMPATI - 2171')
            ->assertSee('/app/2026/simpati-2171/');
    }

    public function test_same_route_name_is_allowed_in_another_year_but_not_twice_in_one_year(): void
    {
        $this->upload()->assertSessionHasNoErrors();
        $this->upload(['year' => 2027])->assertSessionHasNoErrors();
        $this->upload(['category' => 'survei'])->assertSessionHasNoErrors();
        $this->upload()->assertSessionHasErrors('slug');

        $this->assertSame(3, HostedApp::count());
    }

    public function test_category_may_not_reuse_an_existing_rentak_path(): void
    {
        foreach (['haloip', 'omega', 'padamunegri', 'kelola-aplikasi', 'storage', 'css'] as $reserved) {
            $this->upload(['category' => $reserved])->assertSessionHasErrors('category');
        }
        $this->upload(['category' => 'App Baru'])->assertSessionHasErrors('category');
        $this->upload(['slug' => 'Bad Slug!'])->assertSessionHasErrors('slug');
        $this->assertSame(0, HostedApp::count());
    }

    public function test_upload_validation(): void
    {
        $this->upload(['html_file' => null])->assertSessionHasErrors('html_file');
        $this->upload(['html_file' => UploadedFile::fake()->createWithContent('app.php', '<?php echo 1;')])->assertSessionHasErrors('html_file');
        $this->upload(['visibility' => 'roles'])->assertSessionHasErrors('allowed_roles');
        $this->upload(['visibility' => 'roles', 'allowed_roles' => ['superuser']])->assertSessionHasErrors('allowed_roles.0');
        $this->upload([], ['assets' => [UploadedFile::fake()->createWithContent('shell.php', 'x')]])->assertSessionHasErrors('assets.0');
        $this->upload([], ['assets' => [UploadedFile::fake()->createWithContent('index.html', 'x')]])->assertSessionHasErrors('assets');
        $this->upload([], ['asset_folder' => '../etc', 'assets' => [UploadedFile::fake()->createWithContent('a.png', 'x')]])->assertSessionHasErrors('asset_folder');
        $this->assertSame(0, HostedApp::count());
    }

    public function test_role_choice_is_saved_and_cleared_when_switching_to_public(): void
    {
        $this->upload(['visibility' => 'roles', 'allowed_roles' => ['admin', 'it_staff']])->assertSessionHasNoErrors();
        $app = HostedApp::firstOrFail();
        $this->assertSame(['admin', 'it_staff'], $app->allowed_roles);
        $this->assertSame('Role: Administrator, IT Staff', $app->accessLabel());

        $this->actingAs($this->it)->put(route('hosted-apps.admin.update', $app), [
            'name' => $app->name, 'category' => 'app', 'year' => 2026, 'slug' => 'simpati-2171',
            'visibility' => 'public', 'allowed_roles' => ['admin'], 'is_active' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertNull($app->fresh()->allowed_roles);
    }

    public function test_update_replaces_html_moves_route_and_removes_files(): void
    {
        $this->upload([], [
            'asset_folder' => 'img',
            'assets' => [UploadedFile::fake()->createWithContent('peta.svg', '<svg/>'), UploadedFile::fake()->createWithContent('lama.png', 'x')],
        ]);
        $app = HostedApp::firstOrFail();
        $this->assertEqualsCanonicalizing(['index.html', 'img/peta.svg', 'img/lama.png'], $app->files()->pluck('path')->all());
        $lama = $app->files()->where('path', 'img/lama.png')->value('id');
        $entry = $app->files()->where('path', 'index.html')->value('id');

        $this->actingAs($this->it)->put(route('hosted-apps.admin.update', $app), [
            'name' => 'SIMPATI 2027',
            'category' => 'app',
            'year' => 2027,
            'slug' => 'simpati',
            'visibility' => 'public',
            // no is_active: unchecked switch deactivates
            'html_file' => UploadedFile::fake()->createWithContent('v2.html', '<p>versi 2</p>'),
            'remove_files' => [$lama, $entry], // the entry page can never be removed
        ])->assertRedirect(route('hosted-apps.admin.edit', $app));

        $app->refresh();
        $this->assertSame('/app/2027/simpati/', $app->path());
        $this->assertFalse($app->is_active);
        $this->assertEqualsCanonicalizing(['index.html', 'img/peta.svg'], $app->files()->pluck('path')->all());

        $this->actingAs($this->it)->get('/app/2027/simpati/')->assertOk()->assertSee('versi 2');
        $this->actingAs($this->it)->get('/app/2026/simpati-2171/')->assertNotFound();
        auth()->logout();
        $this->get('/app/2027/simpati/')->assertNotFound(); // inactive
    }

    public function test_toggle_and_delete(): void
    {
        $app = $this->makeApp();
        $app->putFile('logo-bps.png', 'x', 'image/png');

        $this->actingAs($this->it)->patch(route('hosted-apps.admin.toggle', $app))->assertRedirect();
        $this->assertFalse($app->fresh()->is_active);

        $this->actingAs($this->it)->delete(route('hosted-apps.admin.destroy', $app))->assertRedirect(route('hosted-apps.admin.index'));
        $this->assertSame(0, HostedApp::count());
        $this->assertSame(0, HostedAppFile::count());
    }

    public function test_admin_list_filters_by_category_year_and_status(): void
    {
        $this->makeApp(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->makeApp(['name' => 'Beta', 'slug' => 'beta', 'year' => 2025, 'is_active' => false]);
        $this->makeApp(['name' => 'Gamma', 'slug' => 'gamma', 'category' => 'survei']);

        $this->actingAs($this->it);
        $this->get(route('hosted-apps.admin.index', ['category' => 'survei']))->assertSee('Gamma')->assertDontSee('Alpha');
        $this->get(route('hosted-apps.admin.index', ['year' => 2025]))->assertSee('Beta')->assertDontSee('Gamma');
        $this->get(route('hosted-apps.admin.index', ['status' => 'inactive']))->assertSee('Beta')->assertDontSee('Alpha');
        $this->get(route('hosted-apps.admin.index', ['q' => 'gam']))->assertSee('Gamma')->assertDontSee('Beta');
    }

    public function test_local_references_skip_urls_anchors_and_placeholders(): void
    {
        $this->assertSame(['logo-bps.png', 'img/peta.svg'], HostedAppFile::localReferences(self::HTML));
        $this->assertSame(['logo bps.png'], HostedAppFile::localReferences('<img src="logo%20bps.png"><img src="data:image/png;base64,xx"><a href="mailto:a@b.c">'));
    }

    /** The real SIMPATI file from the request, when it is in the working copy. */
    public function test_real_simpati_file_round_trips_through_upload(): void
    {
        $path = base_path('simpati-2171-indeks.html');
        if (! is_file($path)) {
            $this->markTestSkipped('simpati-2171-indeks.html is not in the working copy.');
        }
        $html = file_get_contents($path);

        $this->upload(['html_file' => UploadedFile::fake()->createWithContent('simpati-2171-indeks.html', $html)])
            ->assertSessionHasNoErrors();

        auth()->logout();
        $response = $this->get('/app/2026/simpati-2171/');
        $response->assertOk();
        $this->assertSame(sha1($html), sha1($response->getContent()));
        $this->assertSame(['logo-bps.png'], HostedAppFile::localReferences($html));
    }

    // ---- RENTAK dashboard tiles ---------------------------------------------

    public function test_dashboard_lists_the_apps_each_user_may_open(): void
    {
        $this->makeApp(['name' => 'Survei Publik', 'slug' => 'survei']);
        $this->makeApp(['name' => 'SIMPATI', 'slug' => 'simpati', 'visibility' => HostedApp::VISIBILITY_AUTH, 'dashboard_subtitle' => 'Nomor Surat & Layanan Umum']);
        $this->makeApp(['name' => 'Alat IT', 'slug' => 'alat-it', 'visibility' => HostedApp::VISIBILITY_ROLES, 'allowed_roles' => ['it_staff']]);
        $this->makeApp(['name' => 'Arsip Lama', 'slug' => 'lama', 'is_active' => false]);
        $this->makeApp(['name' => 'SIMPATI Uji', 'slug' => 'simpati-uji', 'visibility' => HostedApp::VISIBILITY_AUTH, 'show_on_dashboard' => false]);

        $names = fn (User $user) => HostedApp::forDashboard($user)->pluck('name')->all();
        $this->assertSame(['SIMPATI', 'Survei Publik'], $names($this->pegawai));
        $this->assertSame(['SIMPATI', 'Survei Publik'], $names($this->admin));
        // IT staff also see apps limited to IT, but not inactive or hidden ones.
        $this->assertSame(['Alat IT', 'SIMPATI', 'Survei Publik'], $names($this->it));

        $this->assertSame('Nomor Surat & Layanan Umum', HostedApp::where('slug', 'simpati')->first()->dashboardSubtitle());
        $this->assertSame('Aplikasi Web', HostedApp::where('slug', 'survei')->first()->dashboardSubtitle());
        $this->assertSame('Aplikasi Web · Khusus IT Staff', HostedApp::where('slug', 'alat-it')->first()->dashboardSubtitle());
        // "Baru" for 90 days after upload.
        $simpati = HostedApp::where('slug', 'simpati')->first();
        $this->assertTrue($simpati->isNewOnDashboard());
        $simpati->created_at = now()->subDays(60);
        $this->assertTrue($simpati->isNewOnDashboard());
        $simpati->created_at = now()->subDays(91);
        $this->assertFalse($simpati->isNewOnDashboard());
    }

    public function test_welcome_page_shows_a_tile_for_each_app(): void
    {
        Schema::create('user_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->foreignId('tim_id')->nullable();
            $table->timestamps();
        });
        $this->makeApp(['name' => 'SIMPATI - 2171', 'slug' => 'simpati', 'visibility' => HostedApp::VISIBILITY_AUTH, 'dashboard_subtitle' => 'Nomor Surat, Keuangan & Layanan Umum']);
        $this->makeApp(['name' => 'Salinan Uji', 'slug' => 'simpati-uji', 'show_on_dashboard' => false]);

        $this->actingAs($this->pegawai)->get(route('welcome'))->assertOk()
            ->assertSee('SIMPATI - 2171')
            ->assertSee('Nomor Surat, Keuangan & Layanan Umum')
            ->assertSee('/app/2026/simpati/')
            ->assertDontSee('Salinan Uji');
    }

    public function test_it_staff_set_the_dashboard_text_and_can_hide_an_app(): void
    {
        $this->actingAs($this->it)->get(route('hosted-apps.admin.create'))->assertOk()
            ->assertSee('name="show_on_dashboard" value="1" checked', false);

        $this->upload(['dashboard_subtitle' => '  Nomor Surat & Layanan Umum ', 'show_on_dashboard' => '1'])->assertSessionHasNoErrors();
        $app = HostedApp::firstOrFail();
        $this->assertSame('Nomor Surat & Layanan Umum', $app->dashboard_subtitle);
        $this->assertTrue($app->show_on_dashboard);
        $this->assertSame(['SIMPATI - 2171'], HostedApp::forDashboard($this->pegawai)->pluck('name')->all());

        $this->actingAs($this->it)->get(route('hosted-apps.admin.edit', $app))->assertOk()
            ->assertSee('Tampilkan di Dashboard RENTAK')
            ->assertSee('value="Nomor Surat &amp; Layanan Umum"', false);

        // Switch off and text cleared: the app keeps working, it just leaves the dashboard.
        $this->actingAs($this->it)->put(route('hosted-apps.admin.update', $app), [
            'name' => $app->name, 'category' => 'app', 'year' => 2026, 'slug' => $app->slug,
            'visibility' => 'public', 'is_active' => '1', 'dashboard_subtitle' => '',
        ])->assertSessionHasNoErrors();
        $app->refresh();
        $this->assertFalse($app->show_on_dashboard);
        $this->assertNull($app->dashboard_subtitle);
        $this->assertSame([], HostedApp::forDashboard($this->pegawai)->all());
        $this->get('/app/2026/simpati-2171/')->assertOk();
    }
}
