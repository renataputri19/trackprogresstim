<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file of a hosted app. `content` holds the file's bytes base64-encoded
 * (binary-safe in every database driver); select META_COLUMNS when the bytes
 * aren't needed, since a file can be several megabytes.
 */
class HostedAppFile extends Model
{
    /** Largest file accepted, in kilobytes. Its base64 copy stays well under MariaDB's default 16 MB packet. */
    public const MAX_KB = 8192;

    /** Every column except `content`. */
    public const META_COLUMNS = ['id', 'hosted_app_id', 'path', 'mime', 'size', 'hash', 'created_at', 'updated_at'];

    /**
     * File types an app may contain, by extension, with the Content-Type they
     * are served as. The type comes from this list, never from the upload.
     */
    public const TYPES = [
        'html' => 'text/html',
        'htm' => 'text/html',
        'css' => 'text/css',
        'js' => 'text/javascript',
        'mjs' => 'text/javascript',
        'json' => 'application/json',
        'map' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'xml' => 'application/xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'pdf' => 'application/pdf',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
    ];

    /** Text types: served with charset=utf-8 when the bytes are valid UTF-8. */
    private const TEXT_EXTENSIONS = ['html', 'htm', 'css', 'js', 'mjs', 'json', 'map', 'webmanifest', 'txt', 'csv', 'xml', 'svg'];

    /** Code and config an app could keep its database address in (see HostedApp::usesRentakSwitch()). */
    private const CODE_EXTENSIONS = ['html', 'htm', 'js', 'mjs', 'json'];

    protected $fillable = ['path', 'mime', 'size', 'hash', 'content'];

    protected $hidden = ['content'];

    protected $casts = [
        'size' => 'integer',
    ];

    public function app(): BelongsTo
    {
        return $this->belongsTo(HostedApp::class, 'hosted_app_id');
    }

    public function isEntry(): bool
    {
        return $this->path === HostedApp::ENTRY_FILE;
    }

    public static function mayHoldDatabaseAddress(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::CODE_EXTENSIONS, true);
    }

    /**
     * Content-Type for a file, or null if the extension isn't allowed.
     *
     * Text always gets an explicit charset: utf-8 when the bytes are valid
     * UTF-8, otherwise the charset the file declares (<meta charset>, @charset),
     * else windows-1252. Without one, Symfony would add UTF-8 itself and
     * garble a page saved in another encoding.
     */
    public static function mimeFor(string $path, string $contents): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = self::TYPES[$extension] ?? null;

        if (! $mime || ! in_array($extension, self::TEXT_EXTENSIONS, true)) {
            return $mime;
        }
        if (mb_check_encoding($contents, 'UTF-8')) {
            return $mime . '; charset=utf-8';
        }

        preg_match('/charset\s*=?\s*["\']?([A-Za-z0-9._:-]{2,40})/i', substr($contents, 0, 2048), $declared);

        return $mime . '; charset=' . strtolower($declared[1] ?? 'windows-1252');
    }

    /**
     * Relative file paths an HTML page loads from its own folder, via src= or
     * href= ("logo-bps.png", "./css/app.css"). Absolute URLs, anchors, data:
     * URIs and template placeholders like ${URL} are skipped. Used to warn
     * when a referenced file hasn't been uploaded yet.
     */
    public static function localReferences(string $html): array
    {
        preg_match_all('/\b(?:src|href)\s*=\s*(["\'])(.*?)\1/is', $html, $matches);

        return collect($matches[2])
            ->map(fn ($ref) => trim(html_entity_decode($ref, ENT_QUOTES | ENT_HTML5)))
            ->map(fn ($ref) => rawurldecode(preg_replace('/[?#].*$/s', '', $ref)))
            ->reject(fn ($ref) => $ref === ''
                || str_starts_with($ref, '/')                       // site-absolute or protocol-relative
                || preg_match('/^[a-z][a-z0-9+.-]*:/i', $ref)       // https:, data:, mailto:, javascript: ...
                || preg_match('/[${}<>`\r\n]/', $ref))              // template placeholders, not real paths
            ->map(fn ($ref) => preg_replace('#^(\./)+#', '', $ref))
            ->reject(fn ($ref) => $ref === '' || str_contains($ref, '..'))
            ->unique()
            ->values()
            ->all();
    }
}
