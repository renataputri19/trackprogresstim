<?php

namespace App\Services\HostedDb;

/**
 * The part of PostgREST's URL language that Supabase clients send:
 *
 *   ?select=a,b&col=eq.5&col2=in.(1,2)&name=like.desk:*&order=a.desc,b&limit=10&offset=20
 *   &on_conflict=jenis,tahun&columns="a","b"
 *
 * Filters: eq, neq, gt, gte, lt, lte, like, ilike, in, is, each optionally
 * prefixed with "not.". Anything else (or=, embedded resources, JSON paths)
 * is refused with a clear error rather than silently ignored.
 */
final class Query
{
    private const OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'like', 'ilike', 'in', 'is'];

    /** @var string[] column names, or ['*'] */
    public array $select = ['*'];

    /** @var array<int, array{column: string, op: string, value: string|array, not: bool}> */
    public array $filters = [];

    /** @var array<int, array{column: string, desc: bool, nullsFirst: ?bool}> */
    public array $order = [];

    public ?int $limit = null;

    public int $offset = 0;

    /** @var string[] */
    public array $onConflict = [];

    /** @var string[]|null columns of a bulk insert (?columns=) */
    public ?array $columns = null;

    /** Parse a raw query string (not $_GET: PHP mangles "a.b" keys and drops repeats). */
    public static function parse(string $queryString): self
    {
        $query = new self();

        foreach (explode('&', $queryString) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            $value = urldecode($value);

            match ($key) {
                'select' => $query->select = self::parseSelect($value),
                'order' => $query->order = self::parseOrder($value),
                'limit' => $query->limit = self::parseInt($key, $value),
                'offset' => $query->offset = self::parseInt($key, $value),
                'on_conflict' => $query->onConflict = self::splitColumns($value),
                'columns' => $query->columns = self::splitColumns($value),
                'or', 'and', 'not.or', 'not.and' => throw ApiError::badRequest('Filter "' . $key . '" is not supported by this database.'),
                default => $query->filters[] = self::parseFilter($key, $value),
            };
        }

        return $query;
    }

    /** A query matching rows whose columns equal these values (for code, not URLs). */
    public static function eq(array $conditions): self
    {
        $query = new self();
        foreach ($conditions as $column => $value) {
            $query->filters[] = ['column' => $column, 'op' => 'eq', 'value' => (string) $value, 'not' => false];
        }

        return $query;
    }

    /** Whether a row passes every filter. */
    public function matches(array $row): bool
    {
        foreach ($this->filters as $filter) {
            $result = self::test($row[$filter['column']] ?? null, $filter['op'], $filter['value']);
            if ($filter['not'] ? $result !== false : $result !== true) {
                return false;
            }
        }

        return true;
    }

    /** If the filters pin down one key value (col=eq.X), that value. */
    public function equalityOn(string $column): ?string
    {
        foreach ($this->filters as $filter) {
            if ($filter['column'] === $column && $filter['op'] === 'eq' && ! $filter['not']) {
                return $filter['value'];
            }
        }

        return null;
    }

    /** Sort rows in place by ?order= (PostgreSQL default: NULLs last ascending, first descending). */
    public function sort(array &$rows): void
    {
        if (! $this->order) {
            return;
        }
        usort($rows, function (array $a, array $b) {
            foreach ($this->order as $o) {
                $x = $a[$o['column']] ?? null;
                $y = $b[$o['column']] ?? null;
                if ($x === null || $y === null) {
                    if ($x === $y) {
                        continue;
                    }
                    $nullsFirst = $o['nullsFirst'] ?? $o['desc'];

                    return ($x === null) === $nullsFirst ? -1 : 1;
                }
                $cmp = Value::sort($x, $y);
                if ($cmp !== 0) {
                    return $o['desc'] ? -$cmp : $cmp;
                }
            }

            return 0;
        });
    }

    /** Keep only the selected columns (missing ones come back as null). */
    public function project(array $row): array
    {
        if ($this->select === ['*']) {
            return $row;
        }
        $out = [];
        foreach ($this->select as $column) {
            $out[$column] = $row[$column] ?? null;
        }

        return $out;
    }

    // ------------------------------------------------------------------------

    /** true / false, or null when PostgreSQL would say NULL (comparison with NULL). */
    private static function test(mixed $stored, string $op, string|array $value): ?bool
    {
        switch ($op) {
            case 'is':
                return match ($value) {
                    'null' => $stored === null,
                    'not_null' => $stored !== null,
                    'true' => $stored === true,
                    'false' => $stored === false,
                    default => throw ApiError::badRequest('Unknown value for "is": ' . $value),
                };
            case 'in':
                if ($stored === null) {
                    return null;
                }
                foreach ($value as $item) {
                    if (Value::compare($stored, $item) === 0) {
                        return true;
                    }
                }

                return false;
            case 'like':
            case 'ilike':
                return $stored === null ? null : Value::like($stored, $value, $op === 'ilike');
        }

        $cmp = Value::compare($stored, $value);
        if ($cmp === null) {
            return $op === 'neq' && $stored !== null ? true : null;
        }

        return match ($op) {
            'eq' => $cmp === 0,
            'neq' => $cmp !== 0,
            'gt' => $cmp > 0,
            'gte' => $cmp >= 0,
            'lt' => $cmp < 0,
            'lte' => $cmp <= 0,
        };
    }

    private static function parseFilter(string $column, string $value): array
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column)) {
            throw ApiError::badRequest('Unsupported filter column "' . $column . '" (JSON paths and embedded resources are not supported).');
        }
        $not = false;
        if (str_starts_with($value, 'not.')) {
            $not = true;
            $value = substr($value, 4);
        }
        [$op, $operand] = array_pad(explode('.', $value, 2), 2, null);
        if (! in_array($op, self::OPERATORS, true) || $operand === null) {
            throw ApiError::badRequest('Unsupported filter "' . $column . '=' . $value . '".');
        }

        return ['column' => $column, 'op' => $op, 'value' => $op === 'in' ? self::parseList($operand) : $operand, 'not' => $not];
    }

    /** "(a,b,\"c,d\")" → ['a', 'b', 'c,d'] */
    private static function parseList(string $text): array
    {
        $text = trim($text);
        if (! str_starts_with($text, '(') || ! str_ends_with($text, ')')) {
            throw ApiError::badRequest('An "in" filter needs a list like in.(a,b).');
        }
        $inner = substr($text, 1, -1);
        if ($inner === '') {
            return [];
        }
        $items = [];
        $current = '';
        $quoted = false;
        $wasQuoted = false;
        for ($i = 0, $n = strlen($inner); $i < $n; $i++) {
            $char = $inner[$i];
            if ($quoted) {
                if ($char === '\\' && $i + 1 < $n) {
                    $current .= $inner[++$i];
                } elseif ($char === '"') {
                    $quoted = false;
                } else {
                    $current .= $char;
                }
            } elseif ($char === '"') {
                $quoted = $wasQuoted = true;
            } elseif ($char === ',') {
                $items[] = $wasQuoted ? $current : trim($current);
                $current = '';
                $wasQuoted = false;
            } else {
                $current .= $char;
            }
        }
        $items[] = $wasQuoted ? $current : trim($current);

        return $items;
    }

    private static function parseSelect(string $value): array
    {
        $columns = self::splitColumns($value);
        if (! $columns || in_array('*', $columns, true)) {
            return ['*'];
        }
        foreach ($columns as $column) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column)) {
                throw ApiError::badRequest('Unsupported select "' . $column . '" (aliases, casts and embedded resources are not supported).');
            }
        }

        return $columns;
    }

    private static function parseOrder(string $value): array
    {
        $order = [];
        foreach (self::splitColumns($value) as $term) {
            $parts = explode('.', $term);
            $column = array_shift($parts);
            $desc = false;
            $nullsFirst = null;
            foreach ($parts as $part) {
                match ($part) {
                    'asc' => $desc = false,
                    'desc' => $desc = true,
                    'nullsfirst' => $nullsFirst = true,
                    'nullslast' => $nullsFirst = false,
                    default => throw ApiError::badRequest('Unsupported order "' . $term . '".'),
                };
            }
            $order[] = ['column' => $column, 'desc' => $desc, 'nullsFirst' => $nullsFirst];
        }

        return $order;
    }

    private static function parseInt(string $key, string $value): int
    {
        if (! ctype_digit($value)) {
            throw ApiError::badRequest('"' . $key . '" must be a whole number.');
        }

        return (int) $value;
    }

    /** "a, b" or "\"a\",\"b\"" → ['a', 'b'] */
    private static function splitColumns(string $value): array
    {
        return array_values(array_filter(array_map(
            fn ($c) => trim(trim($c), '"'),
            explode(',', $value)
        ), fn ($c) => $c !== ''));
    }
}
