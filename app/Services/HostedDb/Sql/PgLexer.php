<?php

namespace App\Services\HostedDb\Sql;

/**
 * Splits a PostgreSQL script into statements of tokens, the way psql reads
 * it: quoted strings ('…', E'…', $tag$…$tag$), quoted names ("…"), comments
 * (-- and nested /* *\/), and the data lines after COPY … FROM stdin.
 *
 * Tokens are [type, value]: id (bare word, lower-cased), qid (quoted name,
 * as written), str (string value, unescaped), dollar (dollar-quoted body),
 * num, op.
 */
final class PgLexer
{
    private const OPERATORS = ['::', '->>', '->', '<>', '!=', '<=', '>=', '||', '!~*', '!~', '~*', '#>>', '#>', '@>', '<@', ':='];

    /** @return list<array{tokens: list<array{0: string, 1: string}>, copy: ?string}> */
    public static function statements(string $sql): array
    {
        $sql = str_replace("\r\n", "\n", $sql);
        $n = strlen($sql);
        $i = 0;
        $statements = [];
        $tokens = [];

        while ($i < $n) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($c === ' ' || $c === "\n" || $c === "\t" || $c === "\r" || $c === "\f") {
                $i++;
                continue;
            }
            if ($c === '-' && $next === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $n : $end + 1;
                continue;
            }
            if ($c === '/' && $next === '*') {
                $depth = 1;
                $i += 2;
                while ($i < $n && $depth > 0) {
                    if ($sql[$i] === '/' && ($sql[$i + 1] ?? '') === '*') {
                        $depth++;
                        $i += 2;
                    } elseif ($sql[$i] === '*' && ($sql[$i + 1] ?? '') === '/') {
                        $depth--;
                        $i += 2;
                    } else {
                        $i++;
                    }
                }
                continue;
            }
            if ($c === ';') {
                $i++;
                if ($tokens) {
                    $copy = null;
                    if (self::isCopyFromStdin($tokens)) {
                        [$copy, $i] = self::copyData($sql, $i);
                    }
                    $statements[] = ['tokens' => $tokens, 'copy' => $copy];
                    $tokens = [];
                }
                continue;
            }
            if ($c === "'") {
                [$value, $i] = self::quoted($sql, $i, false);
                $tokens[] = ['str', $value];
                continue;
            }
            if (($c === 'E' || $c === 'e') && $next === "'") {
                [$value, $i] = self::quoted($sql, $i + 1, true);
                $tokens[] = ['str', $value];
                continue;
            }
            if ($c === '"') {
                $value = '';
                $j = $i + 1;
                while (true) {
                    $k = strpos($sql, '"', $j);
                    if ($k === false) {
                        $value .= substr($sql, $j);
                        $i = $n;
                        break;
                    }
                    $value .= substr($sql, $j, $k - $j);
                    if (($sql[$k + 1] ?? '') === '"') {
                        $value .= '"';
                        $j = $k + 2;
                        continue;
                    }
                    $i = $k + 1;
                    break;
                }
                $tokens[] = ['qid', $value];
                continue;
            }
            if ($c === '$' && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $m, 0, $i)) {
                $tag = $m[0];
                $start = $i + strlen($tag);
                $end = strpos($sql, $tag, $start);
                $end = $end === false ? $n : $end;
                $tokens[] = ['dollar', substr($sql, $start, $end - $start)];
                $i = min($n, $end + strlen($tag));
                continue;
            }
            if (ctype_digit($c) || ($c === '.' && ctype_digit($next))) {
                preg_match('/\G(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?/', $sql, $m, 0, $i);
                $tokens[] = ['num', $m[0]];
                $i += strlen($m[0]);
                continue;
            }
            if (ctype_alpha($c) || $c === '_' || ord($c) >= 128) {
                preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $sql, $m, 0, $i);
                $tokens[] = ['id', strtolower($m[0])];
                $i += strlen($m[0]);
                continue;
            }
            foreach (self::OPERATORS as $op) {
                if (substr_compare($sql, $op, $i, strlen($op)) === 0) {
                    $tokens[] = ['op', $op];
                    $i += strlen($op);
                    continue 2;
                }
            }
            $tokens[] = ['op', $c];
            $i++;
        }
        if ($tokens) {
            $statements[] = ['tokens' => $tokens, 'copy' => null];
        }

        return $statements;
    }

    /** '…' (with '' for a quote) or, with $escapes, E'…' (backslash escapes too). @return array{0: string, 1: int} */
    private static function quoted(string $sql, int $i, bool $escapes): array
    {
        $n = strlen($sql);
        $out = '';
        $i++;
        while ($i < $n) {
            $c = $sql[$i];
            if ($c === "'") {
                if (($sql[$i + 1] ?? '') === "'") {
                    $out .= "'";
                    $i += 2;
                    continue;
                }
                $i++;
                // Adjacent literals separated by a newline are one string in SQL.
                if (preg_match("/\G[ \t]*\n\s*'/", $sql, $m, 0, $i)) {
                    $i += strlen($m[0]) - 1;
                    [$more, $i] = self::quoted($sql, $i, $escapes);

                    return [$out . $more, $i];
                }

                return [$out, $i];
            }
            if ($escapes && $c === '\\' && $i + 1 < $n) {
                $e = $sql[$i + 1];
                $map = ['n' => "\n", 't' => "\t", 'r' => "\r", 'b' => "\x08", 'f' => "\f", '\\' => '\\', "'" => "'", '"' => '"'];
                if (isset($map[$e])) {
                    $out .= $map[$e];
                    $i += 2;
                    continue;
                }
                if ($e === 'x' && preg_match('/\G[0-9a-fA-F]{1,2}/', $sql, $m, 0, $i + 2)) {
                    $out .= chr(hexdec($m[0]));
                    $i += 2 + strlen($m[0]);
                    continue;
                }
                if (preg_match('/\G[0-7]{1,3}/', $sql, $m, 0, $i + 1)) {
                    $out .= chr(octdec($m[0]) & 0xff);
                    $i += 1 + strlen($m[0]);
                    continue;
                }
                $out .= $e;
                $i += 2;
                continue;
            }
            $out .= $c;
            $i++;
        }

        return [$out, $i];
    }

    private static function isCopyFromStdin(array $tokens): bool
    {
        if (($tokens[0] ?? null) !== ['id', 'copy']) {
            return false;
        }
        foreach ($tokens as $k => $token) {
            if ($token === ['id', 'from'] && ($tokens[$k + 1] ?? null) === ['id', 'stdin']) {
                return true;
            }
        }

        return false;
    }

    /** The lines after "COPY … FROM stdin;" up to the "\." line. @return array{0: string, 1: int} */
    private static function copyData(string $sql, int $i): array
    {
        $n = strlen($sql);
        $lineEnd = strpos($sql, "\n", $i);
        $pos = $lineEnd === false ? $n : $lineEnd + 1;
        $lines = [];
        while ($pos < $n) {
            $end = strpos($sql, "\n", $pos);
            $line = $end === false ? substr($sql, $pos) : substr($sql, $pos, $end - $pos);
            $pos = $end === false ? $n : $end + 1;
            if ($line === '\\.') {
                break;
            }
            $lines[] = $line;
        }

        return [implode("\n", $lines), $pos];
    }
}
