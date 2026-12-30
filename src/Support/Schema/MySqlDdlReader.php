<?php

namespace MahmoudMhamed\DbLens\Support\Schema;

use RuntimeException;

/**
 * Follows MySQL statements that change a structure, and keeps the result in
 * memory: CREATE / ALTER / DROP / RENAME TABLE and CREATE / DROP INDEX.
 *
 * $tables has the shape SchemaSnapshot::normalise() takes, so what comes out
 * compares with a real database.
 */
final class MySqlDdlReader
{
    /** @var array<string,array{columns:array<string,array>,primary:array<int,string>,indexes:array<string,array>,foreign_keys:array<string,array>}> */
    public array $tables = [];

    /** @var array<string,true> tables changed since the last reset by the caller */
    public array $touched = [];

    /** @var array<int,array{0:string,1:string}> [kind, text]; kind: word, name, string, symbol */
    private array $tokens = [];

    private int $at = 0;

    /**
     * Apply one statement.
     *
     * @return bool false when it isn't about tables, so nothing was read
     * @throws ImpossibleChange when MySQL would refuse it
     * @throws RuntimeException when it can't be followed
     */
    public function apply(string $sql): bool
    {
        $before = $this->tables;
        try {
            return $this->read($sql);
        } catch (RuntimeException $e) {
            $this->tables = $before; // A statement applies as a whole.
            throw $e;
        }
    }

    private function read(string $sql): bool
    {
        $this->tokens = $this->tokenise($sql);
        $this->at = 0;

        if ($this->take('CREATE')) {
            $temporary = $this->take('TEMPORARY');
            if ($this->take('TABLE')) {
                if (! $temporary) $this->createTable();

                return true;
            }
            $kind = $this->takeAny('UNIQUE', 'FULLTEXT', 'SPATIAL');
            if ($this->take('INDEX')) {
                $this->createIndex($kind);

                return true;
            }

            return false; // A view, trigger, routine, event, user…
        }
        if ($this->take('ALTER')) {
            if (! $this->take('TABLE')) return false;
            $this->alterTable();

            return true;
        }
        if ($this->take('DROP')) {
            $this->take('TEMPORARY');
            if ($this->takeAny('TABLE', 'TABLES')) {
                $ifExists = $this->take('IF') && $this->take('EXISTS');
                do {
                    $name = $this->tableName();
                    if (! isset($this->tables[$name]) && ! $ifExists) throw new ImpossibleChange("Table [{$name}] doesn't exist at this point.");
                    unset($this->tables[$name]);
                    $this->touched[$name] = true;
                } while ($this->take(','));

                return true;
            }
            if ($this->take('INDEX')) {
                $name = $this->name();
                $this->expect('ON');
                $this->dropIndex($this->existing($this->tableName()), $name);

                return true;
            }

            return false;
        }
        if ($this->take('RENAME')) {
            if (! $this->takeAny('TABLE', 'TABLES')) return false;
            do {
                $from = $this->existing($this->tableName());
                $this->expect('TO');
                $this->renameTable($from, $this->tableName());
            } while ($this->take(','));

            return true;
        }

        return false;
    }

    // ─── statements ─────────────────────────────────────────────────────────

    private function createTable(): void
    {
        $ifNotExists = $this->take('IF') && $this->take('NOT') && $this->take('EXISTS');
        $name = $this->tableName();
        if (isset($this->tables[$name])) {
            if ($ifNotExists) return;
            throw new ImpossibleChange("Table [{$name}] already exists at this point.");
        }
        $this->touched[$name] = true;

        $like = $this->take('LIKE');
        if (! $like && $this->peek('(', 0) && $this->peek('LIKE', 1)) {
            $this->at += 2;
            $like = true;
        }
        if ($like) {
            // Indexes come along, foreign keys don't.
            $this->tables[$name] = ['foreign_keys' => []] + $this->tables[$this->existing($this->tableName())];

            return;
        }
        if (! $this->take('(')) throw new RuntimeException("Table [{$name}] is created from a query.");

        $this->tables[$name] = ['columns' => [], 'primary' => [], 'indexes' => [], 'foreign_keys' => []];
        do {
            if (! $this->constraint($name)) $this->columnDefinition($name, $this->name());
        } while ($this->take(','));
        $this->expect(')');
        // Engine, character set and partitions aren't compared.
    }

    private function alterTable(): void
    {
        $table = $this->existing($this->tableName());
        do {
            $table = $this->alteration($table);
        } while ($this->take(','));
    }

    /** One comma-separated part of ALTER TABLE. Returns the table's name, which it may change. */
    private function alteration(string $table): string
    {
        $this->touched[$table] = true;

        if ($this->take('ADD')) {
            if ($this->constraint($table)) return $table;
            $this->take('COLUMN');
            $skip = $this->take('IF') && $this->take('NOT') && $this->take('EXISTS');
            if ($this->take('(')) {
                do $this->columnDefinition($table, $this->name()); while ($this->take(','));
                $this->expect(')');

                return $table;
            }
            $name = $this->name();
            if (isset($this->tables[$table]['columns'][$name])) {
                if (! $skip) throw new ImpossibleChange("Column [{$table}.{$name}] already exists at this point.");
                $this->skipPart();

                return $table;
            }
            $this->columnDefinition($table, $name);
        } elseif ($this->take('MODIFY')) {
            $this->take('COLUMN');
            $name = $this->existingColumn($table, $this->name());
            $this->columnDefinition($table, $name, $name);
        } elseif ($this->take('CHANGE')) {
            $this->take('COLUMN');
            $old = $this->existingColumn($table, $this->name());
            $this->columnDefinition($table, $this->name(), $old);
        } elseif ($this->take('DROP')) {
            if ($this->take('PRIMARY')) {
                $this->expect('KEY');
                $this->tables[$table]['primary'] = [];
            } elseif ($this->takeAny('INDEX', 'KEY')) {
                $this->dropIndex($table, $this->name());
            } elseif ($this->take('FOREIGN')) {
                $this->expect('KEY');
                $this->dropForeignKey($table, $this->name());
            } elseif ($this->takeAny('CHECK', 'CONSTRAINT')) {
                $name = $this->name();
                if (isset($this->tables[$table]['foreign_keys'][$name])) $this->dropForeignKey($table, $name);
                elseif (isset($this->tables[$table]['indexes'][$name])) $this->dropIndex($table, $name);
            } else {
                $this->take('COLUMN');
                $ifExists = $this->take('IF') && $this->take('EXISTS');
                $name = $this->name();
                if (! $ifExists || isset($this->tables[$table]['columns'][$name])) $this->dropColumn($table, $this->existingColumn($table, $name));
            }
        } elseif ($this->take('RENAME')) {
            if ($this->take('COLUMN')) {
                $from = $this->existingColumn($table, $this->name());
                $this->expect('TO');
                $this->renameColumn($table, $from, $this->name());
            } elseif ($this->takeAny('INDEX', 'KEY')) {
                $from = $this->name();
                $this->expect('TO');
                $to = $this->name();
                if (! isset($this->tables[$table]['indexes'][$from])) throw new ImpossibleChange("Index [{$from}] of [{$table}] doesn't exist at this point.");
                $this->tables[$table]['indexes'] = $this->replaceKey($this->tables[$table]['indexes'], $from, $to, ['name' => $to]);
            } else {
                $this->takeAny('TO', 'AS');
                $to = $this->tableName();
                $this->renameTable($table, $to);
                $table = $to;
            }
        } elseif ($this->take('ALTER')) {
            if ($this->takeAny('INDEX', 'CHECK', 'CONSTRAINT')) {
                $this->skipPart();
            } else {
                $this->take('COLUMN');
                $name = $this->existingColumn($table, $this->name());
                if ($this->take('DROP')) {
                    $this->expect('DEFAULT');
                    $this->tables[$table]['columns'][$name]['default'] = null;
                } elseif ($this->take('SET') && $this->take('DEFAULT')) {
                    $this->defaultValue($this->tables[$table]['columns'][$name]);
                } else {
                    $this->skipPart(); // SET INVISIBLE
                }
            }
        } else {
            // Engine, character set, AUTO_INCREMENT, comment, order, partitions…
            $this->skipPart();
        }

        return $table;
    }

    private function createIndex(?string $kind): void
    {
        $name = $this->name();
        while (! $this->take('ON')) $this->next(); // USING BTREE
        $table = $this->existing($this->tableName());
        $this->touched[$table] = true;
        $this->addIndex($table, $name, $this->indexColumns(), $kind);
    }

    /** PRIMARY KEY, INDEX, UNIQUE, FULLTEXT, FOREIGN KEY or CHECK. False when it's a column instead. */
    private function constraint(string $table): bool
    {
        $name = null;
        if ($this->take('CONSTRAINT')) {
            if (! $this->peek('PRIMARY') && ! $this->peek('UNIQUE') && ! $this->peek('FOREIGN') && ! $this->peek('CHECK')) $name = $this->name();
        }

        if ($this->peek('PRIMARY') && $this->peek('KEY', 1)) {
            $this->at += 2;
            if (! $this->peek('(') && ! $this->peek('USING')) $this->next();
            $this->setPrimary($table, $this->indexColumns()['columns']);

            return true;
        }
        if ($this->peek('FOREIGN') && $this->peek('KEY', 1)) {
            $this->at += 2;
            if (! $this->peek('(')) $name ??= $this->name();
            $this->foreignKey($table, $name);

            return true;
        }
        if ($this->peek('CHECK') && $this->peek('(', 1)) {
            $this->skipPart();

            return true;
        }
        $kind = null;
        foreach (['UNIQUE', 'FULLTEXT', 'SPATIAL'] as $word) {
            // Any of these may also be a column's name.
            if ($this->peek($word) && ($this->peek('KEY', 1) || $this->peek('INDEX', 1) || $this->peek('(', 1) || $this->isName(1) && ($this->peek('(', 2) || $this->peek('USING', 2)))) {
                $kind = $word;
                $this->at++;
                break;
            }
        }
        if (! $kind && ! (($this->peek('INDEX') || $this->peek('KEY')) && ($this->peek('(', 1) || $this->isName(1) && ($this->peek('(', 2) || $this->peek('USING', 2))))) return false;
        $this->takeAny('INDEX', 'KEY');
        if (! $this->peek('(') && ! $this->peek('USING')) $name = $this->name();
        $index = $this->indexColumns();
        $this->addIndex($table, $name ?? $this->freeName($table, $index['columns'][0] ?? 'index'), $index, $kind);

        return true;
    }

    /** Reads a column's definition. $old names the column it replaces. */
    private function columnDefinition(string $table, string $name, ?string $old = null): void
    {
        $column = ['name' => $name, 'type' => $this->type(), 'nullable' => true, 'default' => null, 'extra' => '', 'comment' => null];
        $place = null;
        $primary = $unique = false;

        while (! $this->ended()) {
            if ($this->take('NOT')) {
                if ($this->take('NULL')) $column['nullable'] = false;
            } elseif ($this->take('NULL')) {
                $column['nullable'] = true;
            } elseif ($this->take('DEFAULT')) {
                $this->defaultValue($column);
            } elseif ($this->take('AUTO_INCREMENT')) {
                $column['extra'] = trim($column['extra'] . ' auto_increment');
            } elseif ($this->take('ON')) {
                $this->expect('UPDATE');
                $this->skipFunction();
                $column['extra'] = trim($column['extra'] . ' on update CURRENT_TIMESTAMP');
            } elseif ($this->take('COMMENT')) {
                $column['comment'] = $this->next()[1];
            } elseif ($this->take('PRIMARY')) {
                $this->take('KEY');
                $primary = true;
            } elseif ($this->take('UNIQUE')) {
                $this->take('KEY');
                $unique = true;
            } elseif ($this->take('AS')) {
                $this->skipParentheses();
                $column['extra'] = trim($column['extra'] . ($this->takeAny('STORED', 'PERSISTENT') ? ' STORED GENERATED' : ' VIRTUAL GENERATED'));
            } elseif ($this->take('FIRST')) {
                $place = '';
            } elseif ($this->take('AFTER')) {
                $place = $this->existingColumn($table, $this->name());
            } elseif ($this->peek('(')) {
                $this->skipParentheses();
            } else {
                $this->next(); // GENERATED ALWAYS, VIRTUAL, COLLATE x, INVISIBLE, CHECK, REFERENCES x…
            }
        }

        $t = &$this->tables[$table];
        if ($old !== null) {
            if ($old !== $name) $this->renameColumn($table, $old, $name);
            // MODIFY keeps the primary key, which makes a column NOT NULL.
            if (in_array($name, $t['primary'], true)) $column['nullable'] = false;
        }
        $t['columns'][$name] = $column;
        if ($place !== null) {
            $rest = array_diff_key($t['columns'], [$name => 1]);
            $position = $place === '' ? 0 : array_search($place, array_keys($rest), true) + 1;
            $t['columns'] = array_slice($rest, 0, $position, true) + [$name => $column] + array_slice($rest, $position, null, true);
        }
        if ($primary) $this->setPrimary($table, [$name]);
        if ($unique) $this->addIndex($table, $this->freeName($table, $name), ['columns' => [$name], 'special' => false], 'UNIQUE');
    }

    private function foreignKey(string $table, ?string $name): void
    {
        $columns = $this->indexColumns()['columns'];
        $this->expect('REFERENCES');
        $foreignTable = $this->tableName();
        $foreignColumns = $this->indexColumns()['columns'];
        $rules = ['DELETE' => null, 'UPDATE' => null];
        while ($this->take('ON')) {
            $event = $this->takeAny('DELETE', 'UPDATE');
            $rule = strtoupper($this->next()[1]);
            if (in_array($rule, ['SET', 'NO'], true)) $rule .= ' ' . strtoupper($this->next()[1]);
            $rules[$event] = $rule;
        }
        $name ??= "{$table}_ibfk_" . (count($this->tables[$table]['foreign_keys']) + 1);

        $this->tables[$table]['foreign_keys'][$name] = [
            'name' => $name, 'columns' => $columns, 'foreign_table' => $foreignTable, 'foreign_columns' => $foreignColumns,
            'on_update' => $rules['UPDATE'], 'on_delete' => $rules['DELETE'],
        ];
        // MySQL adds an index for the key when no other one can serve it.
        if (! $this->isCovered($table, $columns)) {
            $this->tables[$table]['indexes'][$name] = ['name' => $name, 'columns' => $columns, 'unique' => false, 'special' => false, 'implicit' => true];
        }
    }

    // ─── changes ────────────────────────────────────────────────────────────

    private function addIndex(string $table, string $name, array $index, ?string $kind): void
    {
        $indexes = &$this->tables[$table]['indexes'];
        foreach ($index['columns'] as $column) {
            if ($column !== '') $this->existingColumn($table, $column);
        }
        if (isset($indexes[$name]) && empty($indexes[$name]['implicit'])) throw new ImpossibleChange("Index [{$name}] of [{$table}] already exists at this point.");
        $indexes[$name] = [
            'name' => $name, 'columns' => $index['columns'], 'unique' => $kind === 'UNIQUE',
            'special' => $index['special'] || in_array($kind, ['FULLTEXT', 'SPATIAL'], true),
        ];
        $this->dropCoveredImplicit($table);
    }

    private function setPrimary(string $table, array $columns): void
    {
        foreach ($columns as $column) {
            $this->tables[$table]['columns'][$this->existingColumn($table, $column)]['nullable'] = false;
        }
        $this->tables[$table]['primary'] = $columns;
        $this->dropCoveredImplicit($table);
    }

    /** MySQL removes the index it added for a foreign key once another can serve it. */
    private function dropCoveredImplicit(string $table): void
    {
        foreach ($this->tables[$table]['indexes'] as $name => $index) {
            if (! empty($index['implicit']) && $this->isCovered($table, $index['columns'], except: $name)) unset($this->tables[$table]['indexes'][$name]);
        }
    }

    private function isCovered(string $table, array $columns, ?string $except = null): bool
    {
        $t = $this->tables[$table];
        if (array_slice($t['primary'], 0, count($columns)) === $columns) return true;
        foreach ($t['indexes'] as $name => $index) {
            if ($name !== $except && ! $index['special'] && array_slice($index['columns'], 0, count($columns)) === $columns) return true;
        }

        return false;
    }

    private function dropIndex(string $table, string $name): void
    {
        $this->touched[$table] = true;
        if (strtoupper($name) === 'PRIMARY') {
            $this->tables[$table]['primary'] = [];

            return;
        }
        if (! isset($this->tables[$table]['indexes'][$name])) throw new ImpossibleChange("Index [{$name}] of [{$table}] doesn't exist at this point.");
        unset($this->tables[$table]['indexes'][$name]);
    }

    private function dropForeignKey(string $table, string $name): void
    {
        if (! isset($this->tables[$table]['foreign_keys'][$name])) throw new ImpossibleChange("Foreign key [{$name}] of [{$table}] doesn't exist at this point.");
        unset($this->tables[$table]['foreign_keys'][$name]); // Its index stays.
    }

    private function dropColumn(string $table, string $name): void
    {
        $t = &$this->tables[$table];
        unset($t['columns'][$name]);
        $t['primary'] = array_values(array_diff($t['primary'], [$name]));
        foreach ($t['indexes'] as $key => $index) {
            $left = array_values(array_diff($index['columns'], [$name]));
            if ($left === []) unset($t['indexes'][$key]);
            else $t['indexes'][$key]['columns'] = $left;
        }
    }

    private function renameColumn(string $table, string $from, string $to): void
    {
        $rename = fn (array $columns) => array_map(fn ($c) => $c === $from ? $to : $c, $columns);
        $t = &$this->tables[$table];
        $t['columns'] = $this->replaceKey($t['columns'], $from, $to, ['name' => $to]);
        $t['primary'] = $rename($t['primary']);
        foreach ($t['indexes'] as &$index) $index['columns'] = $rename($index['columns']);
        foreach ($t['foreign_keys'] as &$fk) $fk['columns'] = $rename($fk['columns']);
        unset($t, $index, $fk);
        foreach ($this->tables as &$other) {
            foreach ($other['foreign_keys'] as &$fk) {
                if ($fk['foreign_table'] === $table) $fk['foreign_columns'] = $rename($fk['foreign_columns']);
            }
            unset($fk);
        }
    }

    private function renameTable(string $from, string $to): void
    {
        $this->tables[$to] = $this->tables[$from];
        unset($this->tables[$from]);
        $this->touched[$from] = $this->touched[$to] = true;
        foreach ($this->tables as $name => &$other) {
            foreach ($other['foreign_keys'] as &$fk) {
                if ($fk['foreign_table'] !== $from) continue;
                $fk['foreign_table'] = $to;
                $this->touched[$name] = true;
            }
            unset($fk);
        }
    }

    private function replaceKey(array $items, string $from, string $to, array $with): array
    {
        $out = [];
        foreach ($items as $key => $item) $out[$key === $from ? $to : $key] = $key === $from ? $with + $item : $item;

        return $out;
    }

    private function freeName(string $table, string $name): string
    {
        for ($i = 1, $free = $name; isset($this->tables[$table]['indexes'][$free]); $free = $name . '_' . ++$i);

        return $free;
    }

    // ─── parts ──────────────────────────────────────────────────────────────

    private function type(): string
    {
        $type = strtolower($this->next()[1]);
        if ($type === 'double' || $type === 'long') $this->take('PRECISION');
        if ($this->take('(')) {
            $parts = [];
            while (! $this->take(')')) {
                [$kind, $text] = $this->next();
                $parts[] = $kind === 'string' ? "'" . str_replace("'", "''", $text) . "'" : $text;
            }
            $type .= '(' . implode('', $parts) . ')';
        }
        if ($this->take('UNSIGNED')) $type .= ' unsigned';
        $this->take('SIGNED');
        if ($this->take('ZEROFILL')) $type .= (str_contains($type, 'unsigned') ? '' : ' unsigned') . ' zerofill';

        return $type;
    }

    /** What follows DEFAULT, as information_schema would give it. */
    private function defaultValue(array &$column): void
    {
        $column['extra'] = trim(str_ireplace('DEFAULT_GENERATED', '', $column['extra']));
        if ($this->peek('(')) {
            $column['default'] = $this->skipParentheses();
            $column['extra'] = trim("DEFAULT_GENERATED {$column['extra']}");

            return;
        }
        [$kind, $text] = $this->next();
        if ($kind === 'symbol' && in_array($text, ['-', '+'], true)) $text = ($text === '-' ? '-' : '') . $this->next()[1];
        if ($kind !== 'word') {
            $column['default'] = $text;

            return;
        }
        if (strtoupper($text) === 'NULL') {
            $column['default'] = null;
        } elseif (in_array(strtoupper($text), ['TRUE', 'FALSE'], true)) {
            $column['default'] = strtoupper($text) === 'TRUE' ? '1' : '0';
        } elseif (in_array(strtoupper($text), ['CURRENT_TIMESTAMP', 'NOW', 'LOCALTIME', 'LOCALTIMESTAMP'], true)) {
            $precision = $this->peek('(') ? $this->skipParentheses() : '';
            $column['default'] = 'CURRENT_TIMESTAMP' . ($precision === '' ? '' : "({$precision})");
            $column['extra'] = trim("DEFAULT_GENERATED {$column['extra']}");
        } else {
            $column['default'] = $text; // A number, or b'0'
            if (strtolower($text) === 'b' && ($this->tokens[$this->at][0] ?? '') === 'string') $column['default'] = "b'{$this->next()[1]}'";
        }
    }

    /** (a, b(10), (expression)) → the names, '' for an expression. @return array{columns:array<int,string>,special:bool} */
    private function indexColumns(): array
    {
        if ($this->take('USING')) $this->next();
        $this->expect('(');
        $columns = [];
        $special = false;
        do {
            if ($this->peek('(')) {
                $this->skipParentheses();
                $columns[] = '';
                $special = true;
            } else {
                $columns[] = $this->name();
                if ($this->peek('(')) {
                    $this->skipParentheses();
                    $special = true;
                }
            }
            $this->takeAny('ASC', 'DESC');
        } while ($this->take(','));
        $this->expect(')');
        while (! $this->ended() && ! $this->peek('REFERENCES') && ! $this->peek('ON')) $this->next(); // USING, COMMENT, WITH PARSER

        return ['columns' => $columns, 'special' => $special];
    }

    private function skipFunction(): void
    {
        $this->next();
        if ($this->peek('(')) $this->skipParentheses();
    }

    /** Skips ( … ) and returns the text inside, with spaces only between words. */
    private function skipParentheses(): string
    {
        $this->expect('(');
        $text = $kind = '';
        for ($depth = 1; ; $text .= $kind === 'string' ? "'{$part}'" : $part) {
            $before = $kind;
            [$kind, $part] = $this->next();
            if ($text !== '' && $before !== 'symbol' && $kind !== 'symbol') $text .= ' ';
            if ($kind === 'symbol' && $part === '(') $depth++;
            if ($kind === 'symbol' && $part === ')' && --$depth === 0) return $text;
        }
    }

    private function skipPart(): void
    {
        while (! $this->ended()) $this->peek('(') ? $this->skipParentheses() : $this->next();
    }

    private function existing(string $table): string
    {
        if (! isset($this->tables[$table])) throw new ImpossibleChange("Table [{$table}] doesn't exist at this point.");

        return $table;
    }

    /** MySQL ignores case in column names. */
    private function existingColumn(string $table, string $name): string
    {
        foreach (array_keys($this->tables[$table]['columns']) as $column) {
            if (strcasecmp((string) $column, $name) === 0) return (string) $column;
        }
        throw new ImpossibleChange("Column [{$table}.{$name}] doesn't exist at this point.");
    }

    // ─── tokens ─────────────────────────────────────────────────────────────

    private function tokenise(string $sql): array
    {
        preg_match_all('/\s+|(?:--(?=\s)|#)[^\n]*|\/\*.*?\*\/|(`(?:[^`]|``)*`)|(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*")|(\d+\.\d+|[\w$\x80-\xff]+)|(.)/s', $sql, $matches, PREG_SET_ORDER);
        $tokens = [];
        foreach ($matches as $m) {
            if (($m[4] ?? '') !== '') $tokens[] = ['symbol', $m[4]];
            elseif (($m[3] ?? '') !== '') $tokens[] = ['word', $m[3]];
            elseif (($m[2] ?? '') !== '') {
                $quote = $m[2][0];
                $text = str_replace($quote . $quote, $quote, substr($m[2], 1, -1));
                $tokens[] = ['string', preg_replace_callback('/\\\\(.)/s', fn ($e) => ['n' => "\n", 't' => "\t", 'r' => "\r", '0' => "\0"][$e[1]] ?? $e[1], $text)];
            } elseif (($m[1] ?? '') !== '') $tokens[] = ['name', str_replace('``', '`', substr($m[1], 1, -1))];
        }
        while ($tokens !== [] && end($tokens) === ['symbol', ';']) array_pop($tokens);

        return $tokens;
    }

    private function peek(string $text, int $ahead = 0): bool
    {
        [$kind, $token] = $this->tokens[$this->at + $ahead] ?? ['', ''];

        return ($kind === 'word' || $kind === 'symbol') && strcasecmp($token, $text) === 0;
    }

    private function isName(int $ahead): bool
    {
        return in_array($this->tokens[$this->at + $ahead][0] ?? '', ['name', 'word'], true);
    }

    private function take(string $text): bool
    {
        if (! $this->peek($text)) return false;
        $this->at++;

        return true;
    }

    private function takeAny(string ...$texts): ?string
    {
        foreach ($texts as $text) if ($this->take($text)) return $text;

        return null;
    }

    private function expect(string $text): void
    {
        if (! $this->take($text)) throw new RuntimeException("Expected {$text}" . (isset($this->tokens[$this->at]) ? " before [{$this->tokens[$this->at][1]}]." : ' at the end.'));
    }

    /** @return array{0:string,1:string} */
    private function next(): array
    {
        return $this->tokens[$this->at++] ?? throw new RuntimeException('The statement ends too early.');
    }

    /** At a `,` or `)` that closes this part, or at the end. */
    private function ended(): bool
    {
        return ! isset($this->tokens[$this->at]) || $this->peek(',') || $this->peek(')');
    }

    private function name(): string
    {
        [$kind, $text] = $this->next();
        if ($kind === 'symbol') throw new RuntimeException("Expected a name before [{$text}].");

        return $text;
    }

    /** `db`.`table` or `table` */
    private function tableName(): string
    {
        $name = $this->name();
        while ($this->take('.')) $name = $this->name();

        return $name;
    }
}
