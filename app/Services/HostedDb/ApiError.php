<?php

namespace App\Services\HostedDb;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An error answered to the app in the shape its Supabase client expects:
 * PostgREST's {code, message, details, hint} for data calls, GoTrue's
 * {code, error_code, msg} for login calls.
 */
class ApiError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $details = null,
        public readonly ?string $hint = null,
        public readonly bool $auth = false,
    ) {
        parent::__construct($message);
    }

    public static function auth(int $status, string $errorCode, string $message): self
    {
        return new self($status, $errorCode, $message, auth: true);
    }

    public static function forbidden(string $table): self
    {
        return new self(403, '42501', 'new row violates row-level security policy for table "' . $table . '"');
    }

    public static function badRequest(string $message, ?string $details = null): self
    {
        return new self(400, 'PGRST100', $message, $details);
    }

    public function toResponse(): JsonResponse
    {
        $body = $this->auth
            ? ['code' => $this->status, 'error_code' => $this->errorCode, 'msg' => $this->getMessage()]
            : ['code' => $this->errorCode, 'details' => $this->details, 'hint' => $this->hint, 'message' => $this->getMessage()];

        return new JsonResponse($body, $this->status, [], Json::FLAGS);
    }
}
