<?php

namespace App\Services\HostedDb;

use stdClass;

/**
 * JSON for app rows. A row is a PHP array at the top level, but nested values
 * stay stdClass/array as decoded, so an empty object {} in the data is not
 * turned into an empty list [] on the way back out.
 */
final class Json
{
    public const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    public static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS | JSON_THROW_ON_ERROR);
    }

    /** Encode one row; always a JSON object. */
    public static function encodeRow(array $row): string
    {
        return self::encode((object) $row);
    }

    /** Decode, keeping objects as stdClass. Throws \JsonException on bad input. */
    public static function decode(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    public static function decodeRow(string $json): array
    {
        return self::toRow(self::decode($json));
    }

    /** A decoded JSON object (stdClass or array) as a top-level row array. */
    public static function toRow(mixed $value): array
    {
        if ($value instanceof stdClass) {
            $row = [];
            foreach ($value as $key => $item) {
                $row[(string) $key] = $item;
            }

            return $row;
        }

        return is_array($value) ? $value : [];
    }

    /** Deep-convert stdClass to arrays (for reading values in PHP code). */
    public static function plain(mixed $value): mixed
    {
        return json_decode(self::encode($value), true);
    }
}
