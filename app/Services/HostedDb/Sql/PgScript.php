<?php

namespace App\Services\HostedDb\Sql;

/**
 * A PostgreSQL script read into what an app database can use, without
 * running anything: a Supabase install script (like SIMPATI's) or a dump
 * (pg_dump, supabase db dump).
 *
 *  - $tables     columns (type, default), primary key, unique columns, RLS on/off
 *  - $policies   row-level-security policies per table (see PgPolicy)
 *  - $ops        rows to write, in script order: INSERT … VALUES and COPY … FROM stdin
 *  - $users      login accounts (rows of auth.users)
 *  - $sequences  next value of serial columns (setval)
 *  - $functions, $triggers  names, to compare with the app's function pack
 *  - $skipped    statements that change nothing here, counted by kind
 *
 * Statements are applied to this model in order, so later ALTER/DROP/CREATE
 * statements win, as they would in the database.
 */
final class PgScript
{
    /** Words that end a column's type (and a DEFAULT expression). */
    private const COLUMN_WORDS = ['constraint', 'not', 'null', 'default', 'primary', 'unique', 'check', 'references', 'generated', 'collate'];

    private const TABLE_CONSTRAINTS = ['constraint', 'primary', 'unique', 'check', 'foreign', 'exclude', 'like'];

    /** @var array<string, array{columns: array<string, array{type: string, default: ?array, identity: bool}>, pk: string[], unique: array<int, string[]>, unique_ci: string[], constraints: array<string, array>, rls: ?bool, defined: bool}> */
    public array $tables = [];

    /** @var array<string, array<string, array{cmd: string, roles: string[], using: ?array, check: ?array, restrictive: bool}>> */
    public array $policies = [];

    /** @var list<array{table: string, row: array, conflict: array, guard: ?array}> */
    public array $ops = [];

    /** @var list<array> auth.users rows */
    public array $users = [];

    /** @var array<string, int> sequence name => next value */
    public array $sequences = [];

    /** @var array<string, array{0: string, 1: string}> sequence name => [table, column] */
    public array $sequenceOwners = [];

    /** @var array<string, array{body: string, language: string}> */
    public array $functions = [];

    /** @var array<string, array{table: string, name: string, function: string, events: string}> */
    public array $triggers = [];

    /** @var array<string, int> */
    public array $skipped = [];

    /** @var string[] */
    public array $warnings = [];

    public int $statements = 0;

    public static function parse(string $sql): self
    {
        $script = new self();
        foreach (PgLexer::statements($sql) as $statement) {
            $script->statements++;
            $script->statement($statement['tokens'], $statement['copy'], null);
        }

        return $script;
    }

    /** Whether the text looks like SQL rather than a JSON/CSV export. */
    public static function looksLikeSql(string $contents): bool
    {
        $head = strtolower(substr(ltrim($contents), 0, 20000));
        if ($head === '' || $head[0] === '{' || $head[0] === '[') {
            return false;
        }

        return (bool) preg_match('/\b(create\s+table|insert\s+into|copy\s+[a-z_."]+.*from\s+stdin|alter\s+table|create\s+policy)\b/', $head);
    }

    // ---- Statements ------------------------------------------------------------------

    private function statement(array $t, ?string $copy, ?array $guard): void
    {
        $first = self::word($t, 0);
        try {
            match (true) {
                $first === 'create' => $this->create($t),
                $first === 'alter' && self::word($t, 1) === 'table' => $this->alterTable($t),
                $first === 'alter' && self::word($t, 1) === 'sequence' => $this->alterSequence($t),
                $first === 'insert' => $this->insert($t, $guard),
                $first === 'copy' => $this->copy($t, $copy),
                $first === 'drop' => $this->drop($t),
                $first === 'select' => $this->select($t),
                $first === 'do' => $this->doBlock($t),
                default => $this->skip(strtoupper($first !== '' ? $first : '?')),
            };
        } catch (\Throwable $e) {
            $this->warnings[] = 'Satu perintah ' . strtoupper($first) . ' tidak terbaca dan dilewati: ' . self::preview($t);
            $this->skip('tidak terbaca');
        }
    }

    private function create(array $t): void
    {
        $i = 1;
        $unique = false;
        while (in_array(self::word($t, $i), ['or', 'replace', 'global', 'local', 'temporary', 'temp', 'unlogged', 'unique', 'constraint', 'materialized', 'recursive'], true)) {
            $unique = $unique || self::word($t, $i) === 'unique';
            $i++;
        }
        match (self::word($t, $i)) {
            'table' => $this->createTable($t, $i + 1),
            'index' => $this->createIndex($t, $i + 1, $unique),
            'policy' => $this->createPolicy($t, $i + 1),
            'function', 'procedure' => $this->createFunction($t, $i + 1),
            'trigger' => $this->createTrigger($t, $i + 1),
            default => $this->skip('CREATE ' . strtoupper(self::word($t, $i))),
        };
    }

    private function createTable(array $t, int $i): void
    {
        $ifNotExists = self::accept($t, $i, 'if', 'not', 'exists');
        $name = self::tableName($t, $i);
        if (($t[$i] ?? null) !== ['op', '(']) {
            $this->skip('CREATE TABLE … AS');

            return;
        }
        if (str_contains($name, '.')) {
            $this->skip('tabel skema lain');

            return;
        }
        if ($ifNotExists && ($this->tables[$name]['defined'] ?? false)) {
            return;
        }
        $table = self::newTable();
        $table['defined'] = true;
        foreach (self::splitTop(self::paren($t, $i), ',') as $element) {
            if (in_array(self::word($element, 0), self::TABLE_CONSTRAINTS, true)) {
                self::tableConstraint($table, $element);
            } else {
                self::columnDef($table, $element);
            }
        }
        $this->tables[$name] = $table;
    }

    private function alterTable(array $t): void
    {
        $i = 2;
        self::accept($t, $i, 'if', 'exists');
        self::accept($t, $i, 'only');
        $name = self::tableName($t, $i);
        if (! isset($this->tables[$name])) {
            if (! str_contains($name, '.')) {
                $this->tables[$name] = self::newTable(); // e.g. a dump's ALTER before data, table defined elsewhere
            } else {
                $this->skip('ALTER TABLE skema lain');

                return;
            }
        }
        $table = &$this->tables[$name];

        foreach (self::splitTop(array_slice($t, $i), ',') as $action) {
            $j = 0;
            $verb = self::word($action, $j++);
            if ($verb === 'add') {
                self::accept($action, $j, 'column');
                $ifNotExists = self::accept($action, $j, 'if', 'not', 'exists');
                $rest = array_slice($action, $j);
                if (in_array(self::word($rest, 0), self::TABLE_CONSTRAINTS, true)) {
                    self::tableConstraint($table, $rest);
                } elseif (! ($ifNotExists && isset($table['columns'][self::ident($rest[0] ?? [])]))) {
                    self::columnDef($table, $rest);
                }
            } elseif ($verb === 'alter') {
                self::accept($action, $j, 'column');
                $column = self::ident($action[$j++] ?? []);
                if (! isset($table['columns'][$column])) {
                    continue;
                }
                if (self::accept($action, $j, 'set', 'default')) {
                    $table['columns'][$column]['default'] = array_slice($action, $j);
                } elseif (self::accept($action, $j, 'drop', 'default')) {
                    $table['columns'][$column]['default'] = null;
                } elseif (self::word($action, $j) === 'add' && in_array(['id', 'identity'], $action, true)) {
                    $table['columns'][$column]['identity'] = true;
                }
            } elseif ($verb === 'drop') {
                if (self::accept($action, $j, 'constraint')) {
                    self::accept($action, $j, 'if', 'exists');
                    self::dropConstraint($table, self::ident($action[$j] ?? []));
                } else {
                    self::accept($action, $j, 'column');
                    self::accept($action, $j, 'if', 'exists');
                    unset($table['columns'][self::ident($action[$j] ?? [])]);
                }
            } elseif ($verb === 'enable' && self::word($action, 1) === 'row') {
                $table['rls'] = true;
            } elseif ($verb === 'disable' && self::word($action, 1) === 'row') {
                $table['rls'] = false;
            } elseif ($verb === 'rename' && self::accept($action, $j, 'column')) {
                $from = self::ident($action[$j] ?? []);
                $to = self::ident($action[$j + 2] ?? []);
                if (isset($table['columns'][$from]) && $to !== '') {
                    $table['columns'] = self::renameKey($table['columns'], $from, $to);
                }
            }
        }
        unset($table);
    }

    private function alterSequence(array $t): void
    {
        $i = 2;
        self::accept($t, $i, 'if', 'exists');
        $sequence = self::tableName($t, $i);
        if (self::accept($t, $i, 'owned', 'by')) {
            $parts = self::qualified($t, $i);
            if (count($parts) >= 2) {
                $column = array_pop($parts);
                $table = array_pop($parts);
                $schema = array_pop($parts);
                if ($schema === null || $schema === 'public') {
                    $this->sequenceOwners[$sequence] = [$table, $column];
                }
            }
        }
    }

    private function createIndex(array $t, int $i, bool $unique): void
    {
        self::accept($t, $i, 'concurrently');
        self::accept($t, $i, 'if', 'not', 'exists');
        if (self::word($t, $i) !== 'on') {
            self::qualified($t, $i); // index name
        }
        if (! self::accept($t, $i, 'on')) {
            return;
        }
        self::accept($t, $i, 'only');
        $name = self::tableName($t, $i);
        if (self::accept($t, $i, 'using')) {
            $i++;
        }
        if (! $unique || ! isset($this->tables[$name]) || ($t[$i] ?? null) !== ['op', '(']) {
            $this->skip('CREATE INDEX');

            return;
        }
        $elements = self::splitTop(self::paren($t, $i), ',');
        if (in_array(['id', 'where'], array_slice($t, $i), true)) {
            $this->warnings[] = 'Indeks unik bersyarat (WHERE) pada tabel "' . $name . '" tidak dipakai.';

            return;
        }
        $columns = [];
        $caseInsensitive = false;
        foreach ($elements as $element) {
            $element = array_values(array_filter($element, fn ($tok) => ! in_array($tok, [['id', 'asc'], ['id', 'desc']], true)));
            if (count($element) === 1) {
                $columns[] = self::ident($element[0]);
            } elseif (self::word($element, 0) === 'lower' && ($column = self::firstName(array_slice($element, 1))) !== null) {
                $columns[] = $column;
                $caseInsensitive = true;
            } else {
                $this->warnings[] = 'Indeks unik berbentuk ekspresi pada tabel "' . $name . '" tidak dipakai.';

                return;
            }
        }
        $this->tables[$name]['unique'][] = $columns;
        if ($caseInsensitive) {
            $this->tables[$name]['unique_ci'][] = implode(', ', $columns);
        }
    }

    private function createPolicy(array $t, int $i): void
    {
        $policy = self::ident($t[$i++] ?? []);
        if (! self::accept($t, $i, 'on')) {
            return;
        }
        $table = self::tableName($t, $i);
        $spec = ['cmd' => 'all', 'roles' => ['public'], 'using' => null, 'check' => null, 'restrictive' => false];
        while ($i < count($t)) {
            if (self::accept($t, $i, 'as')) {
                $spec['restrictive'] = self::word($t, $i++) === 'restrictive';
            } elseif (self::accept($t, $i, 'for')) {
                $spec['cmd'] = self::word($t, $i++);
            } elseif (self::accept($t, $i, 'to')) {
                $spec['roles'] = [];
                while ($i < count($t) && ! in_array(self::word($t, $i), ['using', 'with'], true)) {
                    if (($t[$i][0] ?? '') !== 'op') {
                        $spec['roles'][] = strtolower($t[$i][1]);
                    }
                    $i++;
                }
            } elseif (self::accept($t, $i, 'using')) {
                $spec['using'] = self::paren($t, $i);
            } elseif (self::accept($t, $i, 'with', 'check')) {
                $spec['check'] = self::paren($t, $i);
            } else {
                $i++;
            }
        }
        $this->policies[$table][$policy] = $spec;
    }

    private function createFunction(array $t, int $i): void
    {
        $parts = self::qualified($t, $i);
        $name = (string) end($parts);
        $body = '';
        $language = '';
        foreach ($t as $k => $token) {
            if ($token[0] === 'dollar' && $body === '') {
                $body = $token[1];
            }
            if ($token === ['id', 'language']) {
                $language = strtolower((string) ($t[$k + 1][1] ?? ''));
            }
            if ($token === ['id', 'as'] && ($t[$k + 1][0] ?? '') === 'str' && $body === '') {
                $body = $t[$k + 1][1];
            }
        }
        $this->functions[$name] = ['body' => $body, 'language' => $language];
    }

    private function createTrigger(array $t, int $i): void
    {
        $name = self::ident($t[$i++] ?? []);
        $events = [];
        while ($i < count($t) && self::word($t, $i) !== 'on') {
            $events[] = strtolower($t[$i++][1]);
        }
        $i++;
        $table = self::tableName($t, $i);
        $function = '';
        foreach ($t as $k => $token) {
            if ($token === ['id', 'execute']) {
                $j = $k + 2;
                $parts = self::qualified($t, $j);
                $function = (string) end($parts);
            }
        }
        $this->triggers[$table . '.' . $name] = ['table' => $table, 'name' => $name, 'function' => $function, 'events' => implode(' ', $events)];
    }

    private function drop(array $t): void
    {
        $kind = self::word($t, 1);
        $i = 2;
        self::accept($t, $i, 'if', 'exists');
        if ($kind === 'policy') {
            $policy = self::ident($t[$i++] ?? []);
            if (self::accept($t, $i, 'on')) {
                unset($this->policies[self::tableName($t, $i)][$policy]);
            }
        } elseif ($kind === 'trigger') {
            $trigger = self::ident($t[$i++] ?? []);
            if (self::accept($t, $i, 'on')) {
                unset($this->triggers[self::tableName($t, $i) . '.' . $trigger]);
            }
        } elseif ($kind === 'function' || $kind === 'procedure') {
            foreach (self::splitTop(array_slice($t, $i), ',') as $item) {
                $j = 0;
                $parts = self::qualified($item, $j);
                unset($this->functions[(string) end($parts)]);
            }
        } elseif ($kind === 'table') {
            foreach (self::splitTop(array_slice($t, $i), ',') as $item) {
                $j = 0;
                $name = self::tableName($item, $j);
                unset($this->tables[$name], $this->policies[$name]);
                $this->ops = array_values(array_filter($this->ops, fn ($op) => $op['table'] !== $name));
            }
        } else {
            $this->skip('DROP ' . strtoupper($kind));
        }
    }

    private function insert(array $t, ?array $guard): void
    {
        $i = 1;
        if (! self::accept($t, $i, 'into')) {
            $this->skip('INSERT');

            return;
        }
        $name = self::tableName($t, $i);
        if (self::accept($t, $i, 'as')) {
            $i++;
        }
        $columns = null;
        if (($t[$i] ?? null) === ['op', '(']) {
            $columns = array_map([self::class, 'ident'], array_map(fn ($c) => $c[0] ?? [], self::splitTop(self::paren($t, $i), ',')));
        }
        if (self::accept($t, $i, 'overriding')) {
            $i += 2;
        }

        $tuples = [];
        $records = null;
        if (self::accept($t, $i, 'default', 'values')) {
            $tuples[] = [];
            $columns = [];
        } elseif (self::accept($t, $i, 'values')) {
            while (($t[$i] ?? null) === ['op', '(']) {
                $tuples[] = self::splitTop(self::paren($t, $i), ',');
                if (($t[$i] ?? null) !== ['op', ',']) {
                    break;
                }
                $i++;
            }
        } elseif (($records = self::populateRecordset($t, $i)) !== null) {
            // rows given as a JSON array: select * from jsonb_populate_recordset(null::t, '[…]'::jsonb)
        } else {
            $this->skip('INSERT … SELECT');
            $this->warnings[] = 'INSERT INTO ' . $name . ' … SELECT dilewati (isinya dihitung dari tabel lain).';

            return;
        }

        $conflict = ['action' => 'none', 'set' => []];
        if (self::accept($t, $i, 'on', 'conflict')) {
            if (($t[$i] ?? null) === ['op', '(']) {
                self::paren($t, $i);
            } elseif (self::accept($t, $i, 'on', 'constraint')) {
                $i++;
            }
            if (self::accept($t, $i, 'do', 'nothing')) {
                $conflict['action'] = 'nothing';
            } elseif (self::accept($t, $i, 'do', 'update', 'set')) {
                $conflict['action'] = 'update';
                $end = array_search(['id', 'returning'], array_slice($t, $i), true);
                $assignments = array_slice($t, $i, $end === false ? null : $end);
                $where = array_search(['id', 'where'], $assignments, true);
                foreach (self::splitTop($where === false ? $assignments : array_slice($assignments, 0, $where), ',') as $set) {
                    $column = self::ident($set[0] ?? []);
                    $value = array_slice($set, 2);
                    if (count($value) === 3 && self::word($value, 0) === 'excluded' && $value[1] === ['op', '.'] && self::ident($value[2]) === $column) {
                        $conflict['set'][] = $column;
                    } else {
                        $this->warnings[] = 'ON CONFLICT … DO UPDATE pada "' . $name . '" memakai ekspresi; baris yang sudah ada dibiarkan.';
                        $conflict = ['action' => 'nothing', 'set' => []];
                        break;
                    }
                }
            }
        }

        $isUsers = $name === 'auth.users';
        if (str_contains($name, '.') && ! $isUsers) {
            $this->skip('data skema lain');

            return;
        }
        $types = $this->columnTypes($name);
        $columns ??= array_keys($types);
        if (! $columns && ($tuples || $records)) {
            $this->warnings[] = 'INSERT INTO ' . $name . ' tanpa daftar kolom, dan struktur tabelnya tidak ada di file: dilewati.';

            return;
        }
        // A key missing from a JSON object is NULL, as jsonb_populate_recordset gives it.
        foreach ($records ?? [] as $record) {
            $row = [];
            foreach ($columns as $column) {
                $row[$column] = PgValue::convert($record[$column] ?? null, $types[$column] ?? null);
            }
            $this->addRow($name, $row, $conflict, $guard);
        }

        $warned = false;
        foreach ($tuples as $tuple) {
            if (count($tuple) !== count($columns)) {
                $this->warnings[] = 'INSERT INTO ' . $name . ': jumlah nilai tidak sama dengan jumlah kolom; baris dilewati.';
                continue;
            }
            $row = [];
            foreach ($columns as $k => $column) {
                $value = PgValue::fromTokens($tuple[$k]);
                if ($value === PgValue::DEFAULT) {
                    continue;
                }
                if ($value === PgValue::UNKNOWN) {
                    if (! $warned) {
                        $this->warnings[] = 'INSERT INTO ' . $name . ': kolom "' . $column . '" berisi ekspresi (' . self::preview($tuple[$k], 6) . ') yang tidak bisa dihitung di sini; baris itu dilewati.';
                        $warned = true;
                    }
                    continue 2;
                }
                $row[$column] = PgValue::convert($value, $types[$column] ?? null);
            }
            $this->addRow($name, $row, $conflict, $guard);
        }
    }

    private function copy(array $t, ?string $data): void
    {
        $i = 1;
        $name = self::tableName($t, $i);
        $columns = ($t[$i] ?? null) === ['op', '(']
            ? array_map(fn ($c) => self::ident($c[0] ?? []), self::splitTop(self::paren($t, $i), ','))
            : null;
        if ($data === null) {
            $this->skip('COPY');

            return;
        }
        if (in_array(['id', 'csv'], $t, true) || in_array(['id', 'binary'], $t, true)) {
            $this->warnings[] = 'COPY ' . $name . ' memakai format CSV/biner yang tidak didukung; dilewati.';

            return;
        }
        $isUsers = $name === 'auth.users';
        if (str_contains($name, '.') && ! $isUsers) {
            $this->skip('data skema lain');

            return;
        }
        $types = $this->columnTypes($name);
        if ($columns === null && $isUsers) {
            $this->warnings[] = "COPY auth.users tanpa daftar kolom: akun dilewati.";

            return;
        }
        $columns ??= array_keys($types);
        if (! $types && ! $isUsers) {
            $this->warnings[] = 'Struktur tabel "' . $name . '" tidak ada di file (dump data saja): nilainya dibaca sebagai teks.';
        }
        foreach ($data === '' ? [] : explode("\n", $data) as $line) {
            $fields = explode("\t", $line);
            if (count($fields) !== count($columns)) {
                $this->warnings[] = 'COPY ' . $name . ': satu baris jumlah kolomnya tidak cocok; dilewati.';
                continue;
            }
            $row = [];
            foreach ($columns as $k => $column) {
                $row[$column] = PgValue::convert(PgValue::fromCopy($fields[$k]), $types[$column] ?? null);
            }
            $this->addRow($name, $row, ['action' => 'none', 'set' => []], null);
        }
    }

    private function select(array $t): void
    {
        // pg_dump: SELECT pg_catalog.setval('public.register_id_seq', 1234, true);
        $at = array_search(['id', 'setval'], $t, true);
        if ($at === false || ($t[$at + 1] ?? null) !== ['op', '(']) {
            $this->skip('SELECT');

            return;
        }
        $i = $at + 1;
        $args = self::splitTop(self::paren($t, $i), ',');
        $sequence = PgValue::fromTokens($args[0] ?? []);
        $value = PgValue::fromTokens($args[1] ?? []);
        if (! is_string($sequence) || ! is_numeric($value)) {
            return;
        }
        $isCalled = ! isset($args[2]) || PgValue::fromTokens($args[2]) !== false;
        $sequence = preg_replace('/^public\./', '', strtolower($sequence));
        $this->sequences[$sequence] = (int) $value + ($isCalled ? 1 : 0);
    }

    /**
     * DO blocks run code; only the common "run once" shape is understood:
     *   begin if not exists (select 1 from T where C = 'V') then … end if; end
     * Its INSERTs are applied when no such row exists at that point.
     */
    private function doBlock(array $t): void
    {
        $body = null;
        foreach ($t as $token) {
            if ($token[0] === 'dollar' || $token[0] === 'str') {
                $body = $token[1];
                break;
            }
        }
        $pattern = '/^\s*begin\s+if\s+not\s+exists\s*\(\s*select\s+1\s+from\s+(?:public\.)?([a-z_][a-z0-9_]*)\s+where\s+([a-z_][a-z0-9_]*)\s*=\s*\'((?:[^\']|\'\')*)\'\s*\)\s*then\s+(.*)\bend\s+if\s*;\s*end\s*;?\s*$/is';
        if ($body === null || ! preg_match($pattern, $body, $m)) {
            $this->skip('DO');
            $this->warnings[] = 'Blok DO berisi logika yang tidak bisa dijalankan di sini; dilewati.';

            return;
        }
        $guard = ['table' => strtolower($m[1]), 'column' => strtolower($m[2]), 'value' => str_replace("''", "'", $m[3])];
        foreach (PgLexer::statements($m[4]) as $inner) {
            $kind = self::word($inner['tokens'], 0);
            if ($kind === 'insert') {
                $this->insert($inner['tokens'], $guard);
            } else {
                $this->skip(strtoupper($kind) . ' (dalam DO)');
            }
        }
    }

    // ---- Model helpers ------------------------------------------------------------------

    private function addRow(string $table, array $row, array $conflict, ?array $guard): void
    {
        if ($table === 'auth.users') {
            $this->users[] = $row;

            return;
        }
        $this->ops[] = ['table' => $table, 'row' => $row, 'conflict' => $conflict, 'guard' => $guard];
    }

    /** Types of the auth.users columns RENTAK reads (dumps define that table in a schema not read here). */
    private const AUTH_USER_TYPES = [
        'id' => 'uuid', 'email' => 'text', 'encrypted_password' => 'text',
        'raw_user_meta_data' => 'jsonb', 'raw_app_meta_data' => 'jsonb',
        'is_anonymous' => 'boolean', 'is_super_admin' => 'boolean', 'is_sso_user' => 'boolean',
        'created_at' => 'timestamptz', 'updated_at' => 'timestamptz', 'last_sign_in_at' => 'timestamptz',
        'deleted_at' => 'timestamptz', 'email_confirmed_at' => 'timestamptz',
    ];

    /** @return array<string, string> column => type, in table order */
    public function columnTypes(string $table): array
    {
        if ($table === 'auth.users') {
            return self::AUTH_USER_TYPES;
        }

        return array_map(fn ($c) => $c['type'], $this->tables[$table]['columns'] ?? []);
    }

    private function skip(string $kind): void
    {
        $this->skipped[$kind] = ($this->skipped[$kind] ?? 0) + 1;
    }

    private static function newTable(): array
    {
        return ['columns' => [], 'pk' => [], 'unique' => [], 'unique_ci' => [], 'constraints' => [], 'rls' => null, 'defined' => false];
    }

    private static function tableConstraint(array &$table, array $element): void
    {
        $j = 0;
        $name = null;
        if (self::accept($element, $j, 'constraint')) {
            $name = self::ident($element[$j++] ?? []);
        }
        if (self::accept($element, $j, 'primary', 'key')) {
            $columns = self::identList($element, $j);
            $table['pk'] = $columns;
            $table['constraints'][$name ?? 'pkey'] = ['pk', $columns];
        } elseif (self::accept($element, $j, 'unique')) {
            self::accept($element, $j, 'nulls', 'not', 'distinct');
            self::accept($element, $j, 'nulls', 'distinct');
            $columns = self::identList($element, $j);
            if ($columns) {
                $table['unique'][] = $columns;
                $table['constraints'][$name ?? ('unique_' . implode('_', $columns))] = ['unique', $columns];
            }
        }
    }

    private static function dropConstraint(array &$table, string $name): void
    {
        $constraint = $table['constraints'][$name] ?? null;
        if (! $constraint) {
            return;
        }
        unset($table['constraints'][$name]);
        if ($constraint[0] === 'pk') {
            $table['pk'] = [];
        } else {
            $table['unique'] = array_values(array_filter($table['unique'], fn ($u) => $u !== $constraint[1]));
        }
    }

    private static function columnDef(array &$table, array $element): void
    {
        $name = self::ident($element[0] ?? []);
        if ($name === '') {
            return;
        }
        $n = count($element);
        $j = 1;
        $type = [];
        while ($j < $n && ! in_array(self::word($element, $j), self::COLUMN_WORDS, true)) {
            $type[] = $element[$j][1];
            $j++;
        }
        $typeName = strtolower(trim(preg_replace('/\s+/', ' ', str_replace([' (', '( ', ' )', ' [', '[ ', ' ]'], ['(', '(', ')', '[', '[', ']'], implode(' ', $type)))));
        $column = ['type' => $typeName, 'default' => null, 'identity' => (bool) preg_match('/^(small|big)?serial\b|^serial[248]\b/', $typeName)];

        while ($j < $n) {
            $word = self::word($element, $j);
            if ($word === 'constraint') {
                $j += 2;
            } elseif ($word === 'not' || $word === 'null') {
                $j += $word === 'not' ? 2 : 1;
            } elseif ($word === 'default') {
                $j++;
                $expr = [];
                $depth = 0;
                while ($j < $n) {
                    $tok = $element[$j];
                    if ($depth === 0 && $expr && $tok[0] === 'id' && in_array($tok[1], self::COLUMN_WORDS, true)) {
                        break;
                    }
                    $depth += $tok === ['op', '('] ? 1 : ($tok === ['op', ')'] ? -1 : 0);
                    $expr[] = $tok;
                    $j++;
                }
                $column['default'] = $expr;
            } elseif ($word === 'primary') {
                $table['pk'] = [$name];
                $table['constraints']['pkey'] = ['pk', [$name]];
                $j += 2;
            } elseif ($word === 'unique') {
                $table['unique'][] = [$name];
                $j++;
            } elseif ($word === 'generated') {
                $column['identity'] = $column['identity'] || in_array(['id', 'identity'], array_slice($element, $j), true);
                $j++;
                while ($j < $n && ! in_array(self::word($element, $j), self::COLUMN_WORDS, true)) {
                    $j += $element[$j] === ['op', '('] ? 0 : 1;
                    if (($element[$j] ?? null) === ['op', '(']) {
                        self::paren($element, $j);
                    }
                }
            } elseif ($word === 'check') {
                $j++;
                self::paren($element, $j);
            } else {
                $j++; // references …, collate …, on delete …
            }
        }
        $table['columns'][$name] = $column;
    }

    // ---- Token helpers ------------------------------------------------------------------

    /** The bare word at $i, or '' for anything else. */
    public static function word(array $t, int $i): string
    {
        return ($t[$i][0] ?? '') === 'id' ? $t[$i][1] : '';
    }

    /** Consume the given words at $i if they all match. */
    public static function accept(array $t, int &$i, string ...$words): bool
    {
        foreach ($words as $k => $word) {
            if (self::word($t, $i + $k) !== $word) {
                return false;
            }
        }
        $i += count($words);

        return true;
    }

    public static function ident(array $token): string
    {
        return match ($token[0] ?? '') {
            'id' => $token[1],
            'qid' => strtolower($token[1]),
            default => '',
        };
    }

    /** a.b.c starting at $i. @return string[] */
    public static function qualified(array $t, int &$i): array
    {
        $parts = [self::ident($t[$i++] ?? [])];
        while (($t[$i] ?? null) === ['op', '.'] && in_array($t[$i + 1][0] ?? '', ['id', 'qid'], true)) {
            $parts[] = self::ident($t[$i + 1]);
            $i += 2;
        }

        return $parts;
    }

    /** A table name: "register" for public tables, "auth.users" for other schemas. */
    public static function tableName(array $t, int &$i): string
    {
        $parts = self::qualified($t, $i);
        $name = array_pop($parts);
        $schema = array_pop($parts);

        return $schema === null || $schema === 'public' ? $name : $schema . '.' . $name;
    }

    /**
     * "select * from jsonb_populate_recordset(null::t, '[…]'::jsonb) [as x]" at $i
     * (also json_…): the JSON objects, with $i moved past it; else null and $i unchanged.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private static function populateRecordset(array $t, int &$i): ?array
    {
        $j = $i;
        if (! self::accept($t, $j, 'select') || ($t[$j] ?? null) !== ['op', '*'] || self::word($t, $j + 1) !== 'from') {
            return null;
        }
        $j += 2;
        $fn = self::qualified($t, $j);
        if (! in_array(end($fn), ['jsonb_populate_recordset', 'json_populate_recordset'], true)) {
            return null;
        }
        $args = self::splitTop(self::paren($t, $j), ',');
        $json = $args[1][0] ?? null;
        if (count($args) !== 2 || ! in_array($json[0] ?? null, ['str', 'dollar'], true)) {
            return null;
        }
        $records = json_decode($json[1], true);
        if (! is_array($records) || ! array_is_list($records) || array_filter($records, fn ($r) => ! is_array($r))) {
            return null;
        }
        if (self::accept($t, $j, 'as')) {
            $j++;
        } elseif (($t[$j][0] ?? null) === 'id' && ! in_array(self::word($t, $j), ['on', 'returning', 'where'], true)) {
            $j++;
        }
        $i = $j;

        return $records;
    }

    /** The tokens inside the parentheses that open at $i; $i moves past the closing one. */
    public static function paren(array $t, int &$i): array
    {
        if (($t[$i] ?? null) !== ['op', '(']) {
            return [];
        }
        $depth = 0;
        $start = $i + 1;
        for ($n = count($t); $i < $n; $i++) {
            if ($t[$i] === ['op', '(']) {
                $depth++;
            } elseif ($t[$i] === ['op', ')'] && --$depth === 0) {
                $i++;

                return array_slice($t, $start, $i - 1 - $start);
            }
        }

        return array_slice($t, $start);
    }

    /** Split on a separator outside parentheses and brackets. @return list<array> */
    public static function splitTop(array $t, string $separator): array
    {
        $parts = [];
        $current = [];
        $depth = 0;
        foreach ($t as $token) {
            if ($token === ['op', '('] || $token === ['op', '[']) {
                $depth++;
            } elseif ($token === ['op', ')'] || $token === ['op', ']']) {
                $depth--;
            }
            if ($depth === 0 && $token === ['op', $separator]) {
                $parts[] = $current;
                $current = [];
                continue;
            }
            $current[] = $token;
        }
        if ($current) {
            $parts[] = $current;
        }

        return $parts;
    }

    private static function identList(array $t, int &$i): array
    {
        return array_values(array_filter(array_map(fn ($c) => self::ident($c[0] ?? []), self::splitTop(self::paren($t, $i), ','))));
    }

    /** First column-like name in tokens (for lower(col) or lower((col)::text)). */
    private static function firstName(array $t): ?string
    {
        foreach ($t as $token) {
            if (in_array($token[0], ['id', 'qid'], true) && ! in_array($token[1], ['text', 'varchar', 'character', 'varying'], true)) {
                return self::ident($token);
            }
        }

        return null;
    }

    private static function renameKey(array $array, string $from, string $to): array
    {
        $out = [];
        foreach ($array as $key => $value) {
            $out[$key === $from ? $to : $key] = $value;
        }

        return $out;
    }

    public static function preview(array $t, int $max = 12): string
    {
        $words = array_map(fn ($tok) => $tok[0] === 'str' ? "'" . mb_strimwidth($tok[1], 0, 30, '…') . "'" : ($tok[0] === 'dollar' ? '$$…$$' : $tok[1]), array_slice($t, 0, $max));

        return implode(' ', $words) . (count($t) > $max ? ' …' : '');
    }
}
