<?php

namespace App\Services\HostedDb\Sql;

/**
 * A small parser for the boolean conditions in RLS policies, enough to
 * recognise who a policy lets through (see PgPolicy). Casts (::text) are
 * dropped; anything it can't read becomes ['unknown'].
 *
 * Nodes: ['or', [..]], ['and', [..]], ['not', n], ['cmp', op, l, r],
 * ['in', l, [..]], ['isnull', n, isNot], ['exists', select], ['subq', select],
 * ['fn', name, [args]], ['col', name, qualifier], ['lit', value],
 * ['bool', b], ['array', [..]], ['unknown'].
 * A select is ['cols' => [..], 'from' => ?table, 'alias' => ?string, 'where' => ?node].
 */
final class PgExpr
{
    private const CMP = ['=', '<>', '!=', '<', '>', '<=', '>='];

    private const TYPE_WORDS = ['varying', 'precision', 'with', 'without', 'time', 'zone'];

    private int $i = 0;

    private function __construct(private readonly array $t)
    {
    }

    public static function parse(array $tokens): array
    {
        $parser = new self(array_values($tokens));
        try {
            $node = $parser->orExpr();

            return $parser->i === count($parser->t) ? $node : ['unknown'];
        } catch (\Throwable) {
            return ['unknown'];
        }
    }

    private function orExpr(): array
    {
        $items = [$this->andExpr()];
        while ($this->word() === 'or') {
            $this->i++;
            $items[] = $this->andExpr();
        }

        return count($items) === 1 ? $items[0] : ['or', $items];
    }

    private function andExpr(): array
    {
        $items = [$this->notExpr()];
        while ($this->word() === 'and') {
            $this->i++;
            $items[] = $this->notExpr();
        }

        return count($items) === 1 ? $items[0] : ['and', $items];
    }

    private function notExpr(): array
    {
        if ($this->word() === 'not') {
            $this->i++;

            return ['not', $this->notExpr()];
        }

        return $this->comparison();
    }

    private function comparison(): array
    {
        $left = $this->operand();
        $tok = $this->t[$this->i] ?? null;

        if ($tok !== null && $tok[0] === 'op' && in_array($tok[1], self::CMP, true)) {
            $this->i++;
            $op = $tok[1] === '!=' ? '<>' : $tok[1];
            if ($this->word() === 'any' && ($this->t[$this->i + 1] ?? null) === ['op', '(']) {
                $this->i++;
                $inner = self::parse(PgScript::paren($this->t, $this->i));
                $this->casts();

                return $op === '=' && $inner[0] === 'array' ? ['in', $left, $inner[1]] : ['unknown'];
            }

            return ['cmp', $op, $left, $this->operand()];
        }
        if ($this->word() === 'in' && ($this->t[$this->i + 1] ?? null) === ['op', '(']) {
            $this->i++;
            $inner = PgScript::paren($this->t, $this->i);
            if (PgScript::word($inner, 0) === 'select') {
                return ['unknown'];
            }

            return ['in', $left, array_map([self::class, 'parse'], PgScript::splitTop($inner, ','))];
        }
        if ($this->word() === 'is') {
            $this->i++;
            $not = false;
            if ($this->word() === 'not') {
                $not = true;
                $this->i++;
            }
            $what = $this->word();
            $this->i++;

            return $what === 'null' ? ['isnull', $left, $not] : ['unknown'];
        }

        return $left;
    }

    private function operand(): array
    {
        $tok = $this->t[$this->i] ?? null;
        if ($tok === null) {
            throw new \RuntimeException('end of expression');
        }
        $node = match (true) {
            $tok === ['op', '('] => $this->group(),
            $tok === ['id', 'exists'] => $this->exists(),
            $tok === ['id', 'array'] && ($this->t[$this->i + 1] ?? null) === ['op', '['] => $this->arrayLiteral(),
            $tok === ['id', 'true'], $tok === ['id', 'false'] => $this->take(['bool', $tok[1] === 'true']),
            $tok === ['id', 'null'] => $this->take(['lit', null]),
            $tok[0] === 'str' => $this->take(['lit', $tok[1]]),
            $tok[0] === 'num' => $this->take(['lit', $tok[1] + 0]),
            $tok === ['op', '-'] && ($this->t[$this->i + 1][0] ?? '') === 'num' => $this->negative(),
            in_array($tok[0], ['id', 'qid'], true) => $this->nameOrCall(),
            default => throw new \RuntimeException('unexpected token'),
        };
        $this->casts();

        return $node;
    }

    private function group(): array
    {
        $inner = PgScript::paren($this->t, $this->i);
        if (PgScript::word($inner, 0) === 'select') {
            return ['subq', self::select($inner)];
        }

        return self::parse($inner);
    }

    private function exists(): array
    {
        $this->i++;
        $inner = PgScript::paren($this->t, $this->i);

        return PgScript::word($inner, 0) === 'select' ? ['exists', self::select($inner)] : ['unknown'];
    }

    private function arrayLiteral(): array
    {
        $this->i += 2;
        $items = [];
        $start = $this->i;
        $depth = 1;
        for ($n = count($this->t); $this->i < $n; $this->i++) {
            $tok = $this->t[$this->i];
            $depth += $tok === ['op', '['] ? 1 : ($tok === ['op', ']'] ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }
        foreach (PgScript::splitTop(array_slice($this->t, $start, $this->i - $start), ',') as $item) {
            $items[] = self::parse($item);
        }
        $this->i++;

        return ['array', $items];
    }

    private function negative(): array
    {
        $this->i++;

        return $this->take(['lit', -($this->t[$this->i][1] + 0)]);
    }

    private function nameOrCall(): array
    {
        $parts = PgScript::qualified($this->t, $this->i);
        if (($this->t[$this->i] ?? null) === ['op', '(']) {
            $args = PgScript::paren($this->t, $this->i);

            return ['fn', implode('.', $parts), array_map([self::class, 'parse'], PgScript::splitTop($args, ','))];
        }
        $name = array_pop($parts);

        return ['col', $name, $parts ? end($parts) : null];
    }

    private function take(array $node): array
    {
        $this->i++;

        return $node;
    }

    /** Skip ::type casts: ::text, ::character varying, ::text[], ::numeric(10,2). */
    private function casts(): void
    {
        while (($this->t[$this->i] ?? null) === ['op', '::']) {
            $this->i += 2;
            while (in_array($this->word(), self::TYPE_WORDS, true)) {
                $this->i++;
            }
            if (($this->t[$this->i] ?? null) === ['op', '(']) {
                PgScript::paren($this->t, $this->i);
            }
            while (($this->t[$this->i] ?? null) === ['op', '['] && ($this->t[$this->i + 1] ?? null) === ['op', ']']) {
                $this->i += 2;
            }
        }
    }

    private function word(): string
    {
        return PgScript::word($this->t, $this->i);
    }

    /** select cols from table [alias] [where cond] [limit n] */
    private static function select(array $t): array
    {
        $from = null;
        $where = null;
        $end = count($t);
        $depth = 0;
        foreach ($t as $k => $tok) {
            $depth += $tok === ['op', '('] ? 1 : ($tok === ['op', ')'] ? -1 : 0);
            if ($depth !== 0) {
                continue;
            }
            if ($tok === ['id', 'from'] && $from === null) {
                $from = $k;
            } elseif ($tok === ['id', 'where'] && $where === null) {
                $where = $k;
            } elseif (in_array($tok, [['id', 'limit'], ['id', 'order'], ['id', 'group']], true)) {
                $end = min($end, $k);
            }
        }
        $colsEnd = $from ?? ($where ?? $end);
        $cols = [];
        foreach (PgScript::splitTop(array_slice($t, 1, $colsEnd - 1), ',') as $col) {
            // pg_dump prints "( SELECT auth.uid() AS uid)": drop the column alias.
            $n = count($col);
            if ($n > 2 && PgScript::word($col, $n - 2) === 'as') {
                $col = array_slice($col, 0, $n - 2);
            }
            $cols[] = self::parse($col);
        }

        $table = null;
        $alias = null;
        if ($from !== null) {
            $i = $from + 1;
            $table = PgScript::tableName($t, $i);
            if (PgScript::word($t, $i) === 'as') {
                $i++;
            }
            if (in_array($t[$i][0] ?? '', ['id', 'qid'], true) && ! in_array(PgScript::word($t, $i), ['where', 'limit', 'order', 'group', 'join'], true)) {
                $alias = PgScript::ident($t[$i]);
            }
        }
        $whereNode = $where !== null ? self::parse(array_slice($t, $where + 1, $end - $where - 1)) : null;

        return ['cols' => $cols, 'from' => $table, 'alias' => $alias, 'where' => $whereNode];
    }
}
