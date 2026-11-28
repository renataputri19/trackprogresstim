<?php

namespace App\Services\HostedDb\Sql;

use App\Services\HostedDb\Json;

/**
 * Values in a PostgreSQL script: literals in INSERT … VALUES, fields of
 * COPY data, and their conversion by column type into what Supabase's API
 * returns as JSON (numbers, booleans, decoded json/jsonb, timestamps as
 * 2026-01-05T10:22:33.123+00:00).
 */
final class PgValue
{
    public const DEFAULT = PgSpecial::Default;

    public const UNKNOWN = PgSpecial::Unknown;

    /** A literal (or now(), gen_random_uuid(), current_date, DEFAULT), else UNKNOWN. */
    public static function fromTokens(array $t): mixed
    {
        // Trailing casts: value::type::type
        $cast = null;
        $depth = 0;
        foreach ($t as $k => $token) {
            $depth += in_array($token, [['op', '('], ['op', '[']], true) ? 1 : (in_array($token, [['op', ')'], ['op', ']']], true) ? -1 : 0);
            if ($depth === 0 && $token === ['op', '::']) {
                $cast = strtolower(implode(' ', array_map(fn ($x) => $x[1], array_slice($t, $k + 1))));
                $cast = preg_replace('/\s*::.*$/', '', $cast); // keep the first cast's type
                $t = array_slice($t, 0, $k);
                break;
            }
        }
        $value = self::bare($t);
        if ($cast !== null && ! $value instanceof PgSpecial) {
            $value = self::convert($value, str_replace([' (', ' [ ]', '[ ]'], ['(', '[]', '[]'], $cast));
        }

        return $value;
    }

    private static function bare(array $t): mixed
    {
        $n = count($t);
        if ($n === 0) {
            return self::UNKNOWN;
        }
        if ($t[0] === ['op', '('] && $t[$n - 1] === ['op', ')']) {
            $i = 0;
            $inner = PgScript::paren($t, $i);
            if ($i === $n) {
                return self::fromTokens($inner);
            }
        }
        if ($n === 1) {
            [$type, $v] = $t[0];

            return match (true) {
                $type === 'str', $type === 'dollar' => $v,
                $type === 'num' => self::number($v),
                $type === 'id' && $v === 'true' => true,
                $type === 'id' && $v === 'false' => false,
                $type === 'id' && $v === 'null' => null,
                $type === 'id' && $v === 'default' => self::DEFAULT,
                $type === 'id' && in_array($v, ['current_timestamp', 'localtimestamp'], true) => PgSpecial::Now,
                $type === 'id' && $v === 'current_date' => PgSpecial::Today,
                default => self::UNKNOWN,
            };
        }
        if ($n === 2 && $t[0] === ['op', '-'] && $t[1][0] === 'num') {
            return -self::number($t[1][1]);
        }
        if (PgScript::word($t, 0) === 'array' && $t[1] === ['op', '['] && $t[$n - 1] === ['op', ']']) {
            $items = [];
            foreach (PgScript::splitTop(array_slice($t, 2, $n - 3), ',') as $item) {
                $value = self::fromTokens($item);
                if ($value instanceof PgSpecial) {
                    return self::UNKNOWN;
                }
                $items[] = $value;
            }

            return $items;
        }
        // A function call: name(…) or schema.name(…)
        $i = 0;
        $parts = PgScript::qualified($t, $i);
        if (($t[$i] ?? null) === ['op', '('] ) {
            $args = PgScript::paren($t, $i);
            if ($i !== $n) {
                return self::UNKNOWN;
            }
            $name = (string) end($parts);
            if (in_array($name, ['now', 'transaction_timestamp', 'statement_timestamp', 'clock_timestamp'], true) && ! $args) {
                return PgSpecial::Now;
            }
            if (in_array($name, ['gen_random_uuid', 'uuid_generate_v4'], true) && ! $args) {
                return PgSpecial::Uuid;
            }
            if ($name === 'timezone' && self::fromTokens(PgScript::splitTop($args, ',')[1] ?? []) === PgSpecial::Now) {
                return PgSpecial::Now;
            }
        }

        return self::UNKNOWN;
    }

    /** One field of COPY … FROM stdin text format. */
    public static function fromCopy(string $field): ?string
    {
        if ($field === '\\N') {
            return null;
        }
        if (! str_contains($field, '\\')) {
            return $field;
        }

        return preg_replace_callback('/\\\\(x[0-9a-fA-F]{1,2}|[0-7]{1,3}|.)/s', function ($m) {
            $e = $m[1];

            return match (true) {
                $e === 'n' => "\n",
                $e === 't' => "\t",
                $e === 'r' => "\r",
                $e === 'b' => "\x08",
                $e === 'f' => "\f",
                $e === 'v' => "\v",
                $e[0] === 'x' && strlen($e) > 1 => chr(hexdec(substr($e, 1))),
                ctype_digit($e) => chr(octdec($e) & 0xff),
                default => $e,
            };
        }, $field);
    }

    /** A value as Supabase's API would return it for a column of this type. */
    public static function convert(mixed $value, ?string $type): mixed
    {
        if ($value === null || $value instanceof PgSpecial || $type === null || $type === '') {
            return $value;
        }
        $type = strtolower(trim($type));

        if (str_ends_with($type, '[]')) {
            if (is_string($value)) {
                $value = self::arrayLiteral($value);
                if (! is_array($value)) {
                    return $value;
                }
            }

            return is_array($value) ? array_map(fn ($v) => self::convert($v, substr($type, 0, -2)), $value) : $value;
        }
        if (preg_match('/^(smallint|integer|int|int2|int4|int8|bigint|smallserial|serial|bigserial|serial2|serial4|serial8)\b/', $type)) {
            return is_numeric($value) && ! str_contains((string) $value, '.') ? (int) $value : $value;
        }
        if (preg_match('/^(numeric|decimal|real|double precision|float4|float8|float|money)\b/', $type)) {
            return is_numeric($value) ? self::number((string) $value) : $value;
        }
        if (preg_match('/^bool(ean)?\b/', $type)) {
            if (is_bool($value)) {
                return $value;
            }
            $s = strtolower(trim((string) $value));

            return in_array($s, ['t', 'true', 'y', 'yes', 'on', '1'], true) ? true : (in_array($s, ['f', 'false', 'n', 'no', 'off', '0'], true) ? false : $value);
        }
        if (preg_match('/^jsonb?\b/', $type)) {
            if (! is_string($value)) {
                return $value;
            }
            try {
                return Json::decode($value);
            } catch (\JsonException) {
                return $value;
            }
        }
        if (preg_match('/^timestamp(\(\d\))?\s+with\s+time\s+zone|^timestamptz/', $type)) {
            return is_string($value) ? self::timestamp($value, true) : $value;
        }
        if (preg_match('/^timestamp/', $type)) {
            return is_string($value) ? self::timestamp($value, false) : $value;
        }
        if (is_int($value) || is_float($value)) {
            return preg_match('/^(text|character|varchar|char|uuid|citext|name|date|time)/', $type) ? (string) $value : $value;
        }

        return $value;
    }

    private static function number(string $v): int|float
    {
        return preg_match('/^-?\d+$/', $v) && strlen(ltrim($v, '-')) < 19 ? (int) $v : (float) $v;
    }

    /** 2026-01-05 10:22:33.123+07 → 2026-01-05T10:22:33.123+07:00 */
    private static function timestamp(string $value, bool $zoned): string
    {
        $value = preg_replace('/^(\d{4}-\d{2}-\d{2}) (\d)/', '$1T$2', trim($value));
        if ($zoned) {
            $value = preg_replace('/([+-]\d{2})$/', '$1:00', $value);
            $value = preg_replace('/([+-]\d{2})(\d{2})$/', '$1:$2', $value);
        }

        return $value;
    }

    /** {a,b,"c d",NULL} → ['a', 'b', 'c d', null]; nested arrays stay text. */
    private static function arrayLiteral(string $value): mixed
    {
        $value = trim($value);
        if ($value === '{}') {
            return [];
        }
        if (! preg_match('/^\{(.*)\}$/s', $value, $m) || str_contains($m[1], '{')) {
            return $value;
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|([^,]+)/s', $m[1], $items, PREG_SET_ORDER);

        return array_map(function ($item) {
            if (isset($item[2]) && $item[2] !== '') {
                $bare = trim($item[2]);

                return strtoupper($bare) === 'NULL' ? null : $bare;
            }

            return stripcslashes($item[1]);
        }, $items);
    }
}
