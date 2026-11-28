<?php

namespace App\Services\HostedDb;

use App\Models\HostedApp;
use App\Models\HostedAppRefreshToken;
use App\Models\HostedAppUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Login for a hosted app's own accounts, answering like Supabase Auth
 * (GoTrue): password login, token refresh, current user, logout.
 *
 * Access tokens are HS256 JWTs signed with a key derived from APP_KEY and
 * the app's id, so a token from one app is useless in another. Refresh
 * tokens are random, stored only as SHA-256 hashes, and rotate on every use.
 */
final class AppAuth
{
    public const ACCESS_TTL = 3600;

    /** A rotated refresh token still works this long (two tabs refreshing at once). */
    private const REUSE_SECONDS = 30;

    public function __construct(private readonly HostedApp $app)
    {
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT);
    }

    /** Works with RENTAK's ($2y$) and Supabase's ($2a$) bcrypt hashes alike. */
    public static function checkPassword(HostedAppUser $user, string $password): bool
    {
        return $user->password !== null && $user->password !== '' && password_verify($password, $user->password);
    }

    public function findByEmail(string $email): ?HostedAppUser
    {
        return HostedAppUser::where('hosted_app_id', $this->app->id)->where('email', mb_strtolower(trim($email)))->first();
    }

    public function findByUid(string $uid): ?HostedAppUser
    {
        return HostedAppUser::where('hosted_app_id', $this->app->id)->where('uid', $uid)->first();
    }

    /**
     * A new login account. Apps that keep roles in a profile table (role
     * source, e.g. SIMPATI's profiles.role) get the account's profile row too.
     */
    public function createAccount(string $email, string $password, ?string $nama, ?string $role): HostedAppUser
    {
        $email = mb_strtolower(trim($email));

        return DB::transaction(function () use ($email, $password, $nama, $role) {
            $user = new HostedAppUser([
                'uid' => (string) Str::uuid(),
                'email' => $email,
                'password' => self::hashPassword($password),
                'role' => $role,
            ]);
            $user->hosted_app_id = $this->app->id;
            $user->save();

            $source = (string) $this->app->dbSetting('role_source');
            if (str_contains($source, '.')) {
                [$table, $column] = explode('.', $source, 2);
                $db = AppDatabase::for($this->app);
                if ($db->findTable($table)) {
                    $db->insert($table, [[
                        'id' => $user->uid,
                        'email' => $email,
                        'nama' => trim((string) $nama) ?: $email,
                        $column => $role,
                    ]], new Query(), new Prefer(), Caller::system());
                }
            }

            return $user;
        });
    }

    /** A new login session: access token, refresh token, user. */
    public function issue(HostedAppUser $user, ?string $sessionId = null): array
    {
        $sessionId ??= (string) Str::uuid();
        $refresh = Str::random(48);
        HostedAppRefreshToken::create([
            'hosted_app_id' => $this->app->id,
            'user_uid' => $user->uid,
            'session_id' => $sessionId,
            'token_hash' => hash('sha256', $refresh),
        ]);

        $now = time();

        return [
            'access_token' => $this->jwt([
                'aud' => 'authenticated',
                'exp' => $now + self::ACCESS_TTL,
                'iat' => $now,
                'iss' => $this->app->dbUrl() . '/auth/v1',
                'sub' => $user->uid,
                'email' => $user->email,
                'role' => 'authenticated',
                'session_id' => $sessionId,
                'app' => $this->app->id,
            ]),
            'token_type' => 'bearer',
            'expires_in' => self::ACCESS_TTL,
            'expires_at' => $now + self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'user' => self::userJson($user),
        ];
    }

    /** Exchange a refresh token for a new session (the old token is retired). */
    public function refresh(string $token): array
    {
        $record = HostedAppRefreshToken::where('hosted_app_id', $this->app->id)
            ->where('token_hash', hash('sha256', $token))
            ->first();
        $reusable = $record && ($record->revoked_at === null || $record->revoked_at->gt(now()->subSeconds(self::REUSE_SECONDS)));
        $user = $reusable ? $this->findByUid($record->user_uid) : null;
        if (! $user) {
            throw ApiError::auth(400, 'refresh_token_not_found', 'Invalid Refresh Token: Refresh Token Not Found');
        }

        $record->revoked_at ??= now();
        $record->save();
        $this->prune();

        return $this->issue($user, $record->session_id);
    }

    /**
     * The user behind a Bearer token: null for the public key or no token
     * (a guest), an error for a broken or expired token.
     *
     * Logged out, supabase-js sends the app's public key both as `apikey` and
     * as the Bearer token. Apps moved over with the switch keep their old
     * Supabase key, which is JWT-shaped in older projects, so a token equal to
     * the apikey is the public key too.
     */
    public function userFromBearer(?string $authorization, ?string $apiKey = null): ?HostedAppUser
    {
        $token = trim((string) preg_replace('/^Bearer\s+/i', '', (string) $authorization));
        if ($token === '' || substr_count($token, '.') !== 2) {
            return null; // the app's public key, not a login token
        }
        if ($apiKey !== null && hash_equals(trim($apiKey), $token)) {
            return null;
        }
        $claims = $this->verify($token);
        if (! $claims) {
            throw new ApiError(401, 'PGRST301', 'JWT expired', 'The login token is invalid or has expired.');
        }

        return $this->findByUid((string) ($claims['sub'] ?? ''));
    }

    /** Claims of a valid, unexpired token issued for this app, else null. */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$header, $payload, $signature] = $parts;
        if (! hash_equals($this->sign($header . '.' . $payload), $signature)) {
            return null;
        }
        $claims = json_decode(self::b64decode($payload), true);
        if (! is_array($claims) || ($claims['app'] ?? null) !== $this->app->id || ($claims['exp'] ?? 0) < time()) {
            return null;
        }

        return $claims;
    }

    /** Log out: this session ("local"), every session ("global"), or the others ("others"). */
    public function logout(string $accessToken, string $scope): void
    {
        $claims = $this->verify(trim((string) preg_replace('/^Bearer\s+/i', '', $accessToken)));
        if (! $claims) {
            return;
        }
        $query = HostedAppRefreshToken::where('hosted_app_id', $this->app->id)->where('user_uid', $claims['sub']);
        match ($scope) {
            'global' => null,
            'others' => $query->where('session_id', '!=', $claims['session_id'] ?? ''),
            default => $query->where('session_id', $claims['session_id'] ?? ''),
        };
        // Deleted, not just marked revoked: the short reuse window for rotated
        // tokens must not keep a logged-out session alive.
        $query->delete();
    }

    /** The user object Supabase clients expect. */
    public static function userJson(HostedAppUser $user): array
    {
        $created = optional($user->created_at)->toIso8601String();

        return [
            'id' => $user->uid,
            'aud' => 'authenticated',
            'role' => 'authenticated',
            'email' => $user->email,
            'email_confirmed_at' => $created,
            'phone' => '',
            'confirmed_at' => $created,
            'last_sign_in_at' => optional($user->last_sign_in_at)->toIso8601String(),
            'app_metadata' => ['provider' => 'email', 'providers' => ['email']],
            'user_metadata' => (object) ($user->user_metadata ?? []),
            'identities' => [],
            'created_at' => $created,
            'updated_at' => optional($user->updated_at)->toIso8601String(),
            'is_anonymous' => false,
        ];
    }

    private function prune(): void
    {
        HostedAppRefreshToken::where('hosted_app_id', $this->app->id)
            ->whereNotNull('revoked_at')
            ->where('revoked_at', '<', now()->subDays(7))
            ->delete();
    }

    private function jwt(array $claims): string
    {
        $head = self::b64encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::b64encode(json_encode($claims));

        return $head . '.' . $body . '.' . $this->sign($head . '.' . $body);
    }

    private function sign(string $data): string
    {
        $secret = hash_hmac('sha256', 'hosted-app-jwt:' . $this->app->id, (string) config('app.key'), true);

        return self::b64encode(hash_hmac('sha256', $data, $secret, true));
    }

    private static function b64encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64decode(string $data): string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'));
    }
}
