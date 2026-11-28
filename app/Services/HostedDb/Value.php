<?php

namespace App\Services\HostedDb;

/**
 * Compares stored JSON values with the text values in query filters, the way
 * PostgreSQL compares a typed column with a literal: numbers numerically,
 * booleans as booleans, text as text, and NULL never equal to anything.
 */
final class Value
{
    /** -1/0/1, or null when the two can't be compared (NULL, or a type mismatch). */
    public static function compare(mixed $stored, string $filter): ?int
    {
        if ($stored === null) {
            return null;
        }
        if (is_bool($stored)) {
            $bool = self::bool($filter);

            return $bool === null ? null : ($stored <=> $bool);
        }
        if (is_int($stored) || is_float($stored)) {
            return is_numeric($filter) ? ($stored <=> ($filter + 0)) : null;
        }
        if (is_string($stored)) {
            return $stored <=> $filter;
        }

        return Json::encode($stored) <=> $filter;
    }

    public static function bool(string $text): ?bool
    {
        return match (strtolower($text)) {
            'true', 't', '1', 'yes', 'on' => true,
            'false', 'f', '0', 'no', 'off' => false,
            default => null,
        };
    }

    /** SQL LIKE / ILIKE: % any run, _ one character (PostgREST also accepts * for %). */
    public static function like(mixed $stored, string $pattern, bool $caseInsensitive): bool
    {
        if ($stored === null || is_array($stored) || is_object($stored)) {
            return false;
        }
        $text = is_bool($stored) ? ($stored ? 'true' : 'false') : (string) $stored;
        $regex = '';
        foreach (preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY) as $char) {
            $regex .= match ($char) {
                '%', '*' => '.*',
                '_' => '.',
                default => preg_quote($char, '/'),
            };
        }

        return (bool) preg_match('/^' . $regex . '$/s' . ($caseInsensitive ? 'iu' : 'u'), $text);
    }

    /** Ordering between two non-null stored values. */
    public static function sort(mixed $a, mixed $b): int
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a <=> $b;
        }
        if (is_bool($a) && is_bool($b)) {
            return $a <=> $b;
        }
        $a = is_scalar($a) ? (string) $a : Json::encode($a);
        $b = is_scalar($b) ? (string) $b : Json::encode($b);

        // Close to PostgreSQL's default collation: case-insensitive first.
        return strcmp(mb_strtolower($a), mb_strtolower($b)) ?: strcmp($a, $b);
    }

    /** Loose key equality for upsert/unique checks: 2026 and "2026" are the same key. */
    public static function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return false; // NULLs never collide in a unique index
        }
        $a = is_scalar($a) ? (is_bool($a) ? ($a ? 'true' : 'false') : (string) $a) : Json::encode($a);
        $b = is_scalar($b) ? (is_bool($b) ? ($b ? 'true' : 'false') : (string) $b) : Json::encode($b);

        return $a === $b;
    }
}
