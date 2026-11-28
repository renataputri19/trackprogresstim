<?php

namespace App\Http\Controllers;

use App\Models\HostedApp;
use App\Models\HostedAppFile;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves hosted HTML apps at /{category}/{year}/{slug}/ and their files at
 * /{category}/{year}/{slug}/{file}, after checking who may open them.
 */
class HostedAppController extends Controller
{
    public function show(Request $request, string $category, string $year, string $slug): Response
    {
        $app = $this->findOrFail($request, $category, $year, $slug);

        // The canonical URL ends in "/", so the page's relative links resolve
        // inside the app. Redirect before the access check so a guest's
        // post-login return goes to the canonical URL.
        // $app->url() rather than $request->url(): behind the TLS proxy the
        // request looks like http, and url() honours the forced https scheme.
        if (! str_ends_with($request->getPathInfo(), '/')) {
            $query = $request->getQueryString();

            return redirect()->to($app->url() . ($query !== null ? '?' . $query : ''));
        }

        if (! $app->allows($request->user())) {
            if ($request->user()) {
                return response()->view('hosted-apps.forbidden', ['app' => $app], 403);
            }

            // Log in, then come straight back here (LoginController uses intended()).
            redirect()->setIntendedUrl($app->url());

            return redirect()->route('login');
        }

        return $this->serve($request, $app, HostedApp::ENTRY_FILE);
    }

    public function asset(Request $request, string $category, string $year, string $slug, string $file): Response
    {
        $app = $this->findOrFail($request, $category, $year, $slug);

        if (! $app->allows($request->user())) {
            abort(403);
        }

        return $this->serve($request, $app, $file);
    }

    /** The app at this URL, or a 404. Inactive apps exist only for IT staff. */
    private function findOrFail(Request $request, string $category, string $year, string $slug): HostedApp
    {
        $app = HostedApp::where('category', $category)
            ->where('year', (int) $year)
            ->where('slug', $slug)
            ->first();

        if (! $app || (! $app->is_active && ! $request->user()?->is_it_staff)) {
            abort(404);
        }

        return $app;
    }

    private function serve(Request $request, HostedApp $app, string $path): Response
    {
        $file = $app->files()->select(HostedAppFile::META_COLUMNS)->where('path', $path)->first();
        if (! $file) {
            abort(404);
        }

        $response = response('', 200, [
            'Content-Type' => $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // Revalidate on every load (cheap: unchanged files answer 304), so a
            // re-upload shows up at once and a CDN never keeps stale copies.
            // "private" keeps restricted apps out of shared caches entirely.
            'Cache-Control' => ($app->isRestricted() || ! $app->is_active ? 'private' : 'public') . ', no-cache',
        ]);
        // "Pakai Database RENTAK" switch: the app's Supabase addresses become
        // its RENTAK database while being served; the stored file is untouched.
        // The tag covers the switch and the address, so flipping the switch
        // reaches browsers on their next load.
        $rewrite = $app->usesRentakSwitch() && HostedAppFile::mayHoldDatabaseAddress($file->path);
        $response->setEtag($rewrite ? sha1($file->hash . ' ' . $app->dbUrl()) : $file->hash);

        if ($response->isNotModified($request)) {
            return $response;
        }

        $content = base64_decode(HostedAppFile::whereKey($file->id)->value('content'));

        return $response->setContent($rewrite ? $app->pointAtRentak($content) : $content);
    }
}
