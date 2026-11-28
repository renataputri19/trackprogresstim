<?php

namespace App\Http\Controllers;

use App\Models\HostedApp;
use App\Services\HostedDb\ApiError;
use App\Services\HostedDb\AppAuth;
use App\Services\HostedDb\AppDatabase;
use App\Services\HostedDb\Caller;
use App\Services\HostedDb\Json;
use App\Services\HostedDb\Prefer;
use App\Services\HostedDb\Query;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * A hosted app's database, at /{category}/{year}/{slug}/_db, answering in
 * the formats Supabase's JavaScript client speaks:
 *
 *   /rest/v1/{table}        select / insert / upsert / update / delete (PostgREST)
 *   /rest/v1/rpc/{function} the app's server functions (its function pack)
 *   /auth/v1/token          password login and token refresh (GoTrue)
 *   /auth/v1/user           current user; change password
 *   /auth/v1/logout
 *
 * So an app written for Supabase only needs its Supabase URL pointed here.
 * The app's RENTAK visibility still applies: an inactive or role-restricted
 * app's database is closed to people who may not open the app.
 */
class HostedDbController extends Controller
{
    public function rest(Request $request, string $category, string $year, string $slug, string $table): Response
    {
        return $this->run($request, $category, $year, $slug, false, function (AppDatabase $db, Caller $caller) use ($request, $table) {
            $query = Query::parse($this->queryString($request));
            $prefer = Prefer::parse($request->header('Prefer'));
            $single = str_contains((string) $request->header('Accept'), 'application/vnd.pgrst.object+json');

            switch ($request->method()) {
                case 'GET':
                case 'HEAD':
                    [$rows, $total] = $db->select($table, $query, $caller);
                    $from = $query->offset;
                    $range = ($rows ? $from . '-' . ($from + count($rows) - 1) : '*') . '/' . ($prefer->count ? $total : '*');

                    return $this->rows($request, $rows, $single, 200, $range);

                case 'POST':
                    $stored = $db->insert($table, $this->bodyRows($request), $query, $prefer, $caller);

                    return $this->written($request, $stored, $query, $prefer, $single, 201);

                case 'PATCH':
                    $patch = Json::decode((string) $request->getContent());
                    if (! $patch instanceof stdClass) {
                        throw new ApiError(400, 'PGRST102', 'An update needs a JSON object.');
                    }

                    return $this->written($request, $db->update($table, $query, Json::toRow($patch), $caller), $query, $prefer, $single, 200);

                case 'DELETE':
                    return $this->written($request, $db->delete($table, $query, $caller), $query, $prefer, $single, 200);
            }

            throw new ApiError(405, 'PGRST117', 'Unsupported HTTP method.');
        });
    }

    public function rpc(Request $request, string $category, string $year, string $slug, string $function): Response
    {
        return $this->run($request, $category, $year, $slug, false, function (AppDatabase $db, Caller $caller) use ($request, $function) {
            if ($request->isMethod('GET')) {
                $args = [];
                parse_str($this->queryString($request), $args);
            } else {
                $content = trim((string) $request->getContent());
                $args = $content === '' ? [] : Json::plain(Json::decode($content));
            }

            return new Response(Json::encode($db->rpc($function, (array) $args, $caller)), 200, [
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store',
            ]);
        });
    }

    public function token(Request $request, string $category, string $year, string $slug): Response
    {
        return $this->run($request, $category, $year, $slug, true, function (AppDatabase $db) use ($request) {
            $auth = new AppAuth($db->app);
            $content = trim((string) $request->getContent());
            $body = $content === '' ? [] : (array) Json::plain(Json::decode($content));

            switch ($request->query('grant_type')) {
                case 'password':
                    $email = mb_strtolower(trim((string) ($body['email'] ?? '')));
                    $limiter = 'hosted-db-login:' . $db->app->id . ':' . sha1($email . '|' . $request->ip());
                    if (RateLimiter::tooManyAttempts($limiter, 10)) {
                        throw ApiError::auth(429, 'over_request_rate_limit', 'Terlalu banyak percobaan masuk. Coba lagi dalam ' . RateLimiter::availableIn($limiter) . ' detik.');
                    }
                    $user = $auth->findByEmail($email);
                    if (! $user || ! AppAuth::checkPassword($user, (string) ($body['password'] ?? ''))) {
                        RateLimiter::hit($limiter, 60);
                        throw ApiError::auth(400, 'invalid_credentials', 'Invalid login credentials');
                    }
                    RateLimiter::clear($limiter);
                    $user->last_sign_in_at = now();
                    $user->save();

                    return $this->json($auth->issue($user));

                case 'refresh_token':
                    return $this->json($auth->refresh((string) ($body['refresh_token'] ?? '')));
            }

            throw ApiError::auth(400, 'unsupported_grant_type', 'Unsupported grant type.');
        });
    }

    public function user(Request $request, string $category, string $year, string $slug): Response
    {
        return $this->run($request, $category, $year, $slug, true, function (AppDatabase $db) use ($request) {
            $auth = new AppAuth($db->app);
            try {
                $user = $auth->userFromBearer($request->header('Authorization'));
            } catch (ApiError) {
                $user = null;
            }
            if (! $user) {
                throw ApiError::auth(401, 'bad_jwt', 'invalid JWT: unable to parse or verify signature, token is expired');
            }

            if ($request->isMethod('PUT')) {
                $content = trim((string) $request->getContent());
                $body = $content === '' ? [] : (array) Json::plain(Json::decode($content));
                if (isset($body['password'])) {
                    if (mb_strlen((string) $body['password']) < 6) {
                        throw ApiError::auth(422, 'weak_password', 'Password should be at least 6 characters.');
                    }
                    $user->password = AppAuth::hashPassword((string) $body['password']);
                }
                if (isset($body['data']) && is_array($body['data'])) {
                    $user->user_metadata = array_merge($user->user_metadata ?? [], $body['data']);
                }
                $user->save();
            }

            return $this->json(AppAuth::userJson($user));
        });
    }

    public function logout(Request $request, string $category, string $year, string $slug): Response
    {
        return $this->run($request, $category, $year, $slug, true, function (AppDatabase $db) use ($request) {
            (new AppAuth($db->app))->logout((string) $request->header('Authorization'), (string) $request->query('scope', 'global'));

            return new Response('', 204);
        });
    }

    /** Anything else under _db: Supabase features this database doesn't offer. */
    /**
     * Target of the Database page's firewall check: accepts any method, query
     * and body, and answers 200 without reading or writing anything. Reaching
     * it (with the X-Rentak-Db header) means the firewall let the call through.
     */
    public function firewallCheck(): Response
    {
        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    public function unsupported(Request $request, string $category, string $year, string $slug, string $rest = ''): Response
    {
        $auth = str_starts_with($rest, 'auth/');

        return $this->run($request, $category, $year, $slug, $auth, function () use ($rest, $auth) {
            $message = 'Not available in RENTAK\'s app database: /' . $rest;

            throw $auth ? ApiError::auth(404, 'not_found', $message) : new ApiError(404, 'PGRST000', $message);
        });
    }

    // ------------------------------------------------------------------------

    /** Resolve the app, check it may be used, and turn errors into Supabase-style answers. */
    private function run(Request $request, string $category, string $year, string $slug, bool $auth, Closure $handler): Response
    {
        try {
            $app = HostedApp::where('category', $category)->where('year', (int) $year)->where('slug', $slug)->first();
            $rentakUser = $request->user();
            if (! $app || ! $app->db_enabled || (! $app->is_active && ! $rentakUser?->is_it_staff)) {
                throw $auth
                    ? ApiError::auth(404, 'not_found', 'This app has no database.')
                    : new ApiError(404, 'PGRST000', 'This app has no database.');
            }
            if (! $app->allows($rentakUser)) {
                $message = 'Aplikasi ini hanya untuk pengguna RENTAK tertentu. Login RENTAK terlebih dahulu.';
                throw $auth ? ApiError::auth(401, 'no_authorization', $message) : new ApiError(401, '42501', $message);
            }

            $db = AppDatabase::for($app);
            $caller = new Caller($auth ? null : (new AppAuth($app))->userFromBearer($request->header('Authorization'), $request->header('apikey')), $db);

            $response = $handler($db, $caller);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        } catch (ApiError $e) {
            return $e->toResponse();
        } catch (\JsonException) {
            return (new ApiError(400, 'PGRST102', 'Empty or invalid json', auth: $auth))->toResponse();
        } catch (\Throwable $e) {
            report($e);
            $error = $auth
                ? ApiError::auth(500, 'unexpected_failure', 'Terjadi kesalahan di server RENTAK.')
                : new ApiError(500, 'XX000', 'Terjadi kesalahan di server RENTAK.');

            return $error->toResponse();
        }
    }

    /** The raw query string: PHP's $_GET would turn "a.b" into "a_b" and drop repeated keys. */
    private function queryString(Request $request): string
    {
        return (string) ($request->server('QUERY_STRING') ?? '');
    }

    /** @return array<int, array> the request body as rows (one object or a list of objects) */
    private function bodyRows(Request $request): array
    {
        $body = Json::decode((string) $request->getContent());
        $items = is_array($body) ? $body : [$body];
        foreach ($items as $item) {
            if (! $item instanceof stdClass) {
                throw new ApiError(400, 'PGRST102', 'An insert needs a JSON object or a list of objects.');
            }
        }

        return array_map([Json::class, 'toRow'], $items);
    }

    private function rows(Request $request, array $rows, bool $single, int $status, ?string $range = null): Response
    {
        if ($single) {
            if (count($rows) !== 1) {
                throw new ApiError(406, 'PGRST116', 'JSON object requested, multiple (or no) rows returned', 'The result contains ' . count($rows) . ' rows');
            }
            $body = Json::encodeRow($rows[0]);
        } else {
            $body = Json::encode(array_map(fn ($row) => (object) $row, $rows));
        }

        $headers = ['Content-Type' => 'application/json; charset=utf-8'];
        if ($range !== null) {
            $headers['Content-Range'] = $range;
        }

        return new Response($request->isMethod('HEAD') ? '' : $body, $status, $headers);
    }

    private function written(Request $request, array $rows, Query $query, Prefer $prefer, bool $single, int $status): Response
    {
        $range = $prefer->count ? '*/' . count($rows) : null;
        if (! $prefer->wantsRows()) {
            $response = new Response('', $status === 201 ? 201 : 204);
            if ($range) {
                $response->headers->set('Content-Range', $range);
            }

            return $response;
        }

        return $this->rows($request, array_map(fn ($row) => $query->project($row), $rows), $single, $status, $range);
    }

    private function json(array $data): JsonResponse
    {
        return new JsonResponse($data, 200, [], Json::FLAGS);
    }
}
