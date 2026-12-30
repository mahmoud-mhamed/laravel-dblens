<?php

namespace MahmoudMhamed\DbLens\Support\Schema;

use MahmoudMhamed\DbLens\Support\Drivers\DriverInterface;

/** Writes Laravel migrations from SchemaSnapshot tables and SchemaDiff changes. */
final class MigrationWriter
{
    /** @param  string  $prefix  the connection's, which Laravel puts before the names in a migration */
    public function __construct(private readonly bool $mysql, private readonly string $prefix = '') {}

    public static function for(DriverInterface $driver): self
    {
        return new self($driver->name() === 'mysql', (string) $driver->connection()->getTablePrefix());
    }

    /** A migration that creates one table. */
    public function forTable(string $name, array $table): string
    {
        return $this->file(
            $this->createTable($name, $table, withForeignKeys: true),
            ["Schema::dropIfExists({$this->table($name)});"]
        );
    }

    /**
     * A migration that applies a diff. Whatever would remove something is
     * written as a comment: it may be a rename, or data someone still needs.
     */
    public function forDiff(SchemaDiff $diff): string
    {
        $up = $keys = $down = $dropKeys = $removals = [];

        [$tables, $later] = $this->inOrder($diff->create);
        foreach ($tables as $name => $table) {
            array_push($up, ...$this->createTable($name, $table, withForeignKeys: ! in_array($name, $later, true)), ...['']);
            array_unshift($down, "Schema::dropIfExists({$this->table($name)});");
        }
        foreach ($later as $name) {
            $foreignKeys = array_values($tables[$name]['foreign_keys']);
            array_push($keys, ...$this->alterTable($name, array_map($this->foreignKey(...), $foreignKeys)));
            array_push($dropKeys, ...$this->alterTable($name, array_map($this->dropForeignKey(...), $foreignKeys)));
        }

        foreach ($diff->alter as $name => $c) {
            $lines = $undo = [];
            foreach ($c['add_columns'] as $column) {
                $before = $c['order'][array_search($column['name'], $c['order'], true) - 1] ?? null;
                $lines[] = $this->column($column, $before ? "->after({$this->q($before)})" : '');
            }
            foreach ($c['change_columns'] as $change) {
                $lines[] = $this->column($change['to'], '->change()');
                $undo[] = $this->column($change['from'], '->change()');
            }
            if ($c['primary']) $lines[] = '// The primary key differs: (' . implode(', ', $c['primary']['from']) . ') → (' . implode(', ', $c['primary']['to']) . '). Change it by hand.';
            foreach ($c['add_indexes'] as $index) {
                $lines[] = $this->index($index);
                if (! $index['special']) array_unshift($undo, "\$table->" . ($index['unique'] ? 'dropUnique' : 'dropIndex') . "({$this->q($index['name'])});");
            }
            if ($c['add_columns'] !== []) $undo[] = '$table->dropColumn(' . $this->list(array_keys($c['add_columns'])) . ');';

            array_push($up, ...$this->alterTable($name, $lines));
            array_push($down, ...$this->alterTable($name, $undo));
            if ($c['add_foreign_keys'] !== []) {
                array_push($keys, ...$this->alterTable($name, array_map($this->foreignKey(...), array_values($c['add_foreign_keys']))));
                array_push($dropKeys, ...$this->alterTable($name, array_map($this->dropForeignKey(...), array_values($c['add_foreign_keys']))));
            }

            $drops = array_merge(
                array_map($this->dropForeignKey(...), array_values($c['drop_foreign_keys'])),
                array_map(fn ($i) => '$table->' . ($i['unique'] ? 'dropUnique' : 'dropIndex') . "({$this->q($i['name'])});", array_values($c['drop_indexes'])),
                $c['drop_columns'] === [] ? [] : ['$table->dropColumn(' . $this->list(array_keys($c['drop_columns'])) . ');'],
            );
            array_push($removals, ...$this->alterTable($name, $drops));
        }
        foreach ($diff->drop as $name => $table) $removals[] = "Schema::dropIfExists({$this->table($name)});";

        array_push($up, ...$keys);
        if ($removals !== []) {
            array_push($up, '// Not in the other structure. Check for renames and for data you still need', '// before enabling any of these.', ...array_map(fn ($l) => $l === '' ? '' : "// {$l}", $removals));
        }

        return $this->file($up, array_merge($dropKeys, $down));
    }

    /**
     * Tables sorted so that each comes after the ones it references.
     *
     * @param  array<string,array>  $tables
     * @return array{0:array<string,array>,1:array<int,string>} the tables, and the
     *         names of those that reference each other, whose keys must wait
     */
    private function inOrder(array $tables): array
    {
        $sorted = $later = [];
        while ($tables !== []) {
            $ready = array_filter($tables, fn ($table, $name) => array_diff(
                array_intersect(array_column($table['foreign_keys'], 'foreign_table'), array_keys($tables)),
                [$name]
            ) === [], ARRAY_FILTER_USE_BOTH);
            if ($ready === []) {
                $ready = array_slice($tables, 0, 1, true);
                $later[] = array_key_first($ready);
            }
            $sorted += $ready;
            $tables = array_diff_key($tables, $ready);
        }

        return [$sorted, $later];
    }

    /** @return array<int,string> */
    private function createTable(string $name, array $table, bool $withForeignKeys): array
    {
        $columns = $table['columns'];
        $lines = [];
        $timestamps = $this->isPlainTimestamp($columns['created_at'] ?? null) && $this->isPlainTimestamp($columns['updated_at'] ?? null);
        foreach ($columns as $column) {
            if ($timestamps && in_array($column['name'], ['created_at', 'updated_at'], true)) continue;
            $lines[] = $column['name'] === 'deleted_at' && $this->isPlainTimestamp($column) ? '$table->softDeletes();' : $this->column($column);
        }
        if ($timestamps) $lines[] = '$table->timestamps();';

        $auto = array_filter($columns, fn ($c) => $c['auto']);
        if ($table['primary'] !== [] && array_keys($auto) !== $table['primary']) $lines[] = "\$table->primary({$this->list($table['primary'])});";
        foreach ($table['indexes'] as $index) $lines[] = $this->index($index);
        if ($withForeignKeys) foreach ($table['foreign_keys'] as $fk) $lines[] = $this->foreignKey($fk);

        return ["Schema::create({$this->table($name)}, function (Blueprint \$table) {", ...array_map(fn ($l) => "    {$l}", $lines), '});'];
    }

    private function alterTable(string $name, array $lines): array
    {
        return $lines === [] ? [] : ["Schema::table({$this->table($name)}, function (Blueprint \$table) {", ...array_map(fn ($l) => "    {$l}", $lines), '});', ''];
    }

    private function index(array $index): string
    {
        if ($index['special']) return "// Index {$index['name']} is full-text, spatial, partial or on an expression. Add it by hand.";

        return '$table->' . ($index['unique'] ? 'unique' : 'index') . "({$this->list($index['columns'])}, {$this->q($index['name'])});";
    }

    private function foreignKey(array $fk): string
    {
        // SQLite doesn't name its keys; let Laravel do it.
        $name = preg_match('/^fk_\d+$/', $fk['name']) ? '' : ", {$this->q($fk['name'])}";

        return "\$table->foreign({$this->q($fk['column'])}{$name})->references({$this->q($fk['foreign_column'])})->on({$this->table($fk['foreign_table'])})"
            . ($fk['on_delete'] ? "->onDelete({$this->q(strtolower($fk['on_delete']))})" : '')
            . ($fk['on_update'] ? "->onUpdate({$this->q(strtolower($fk['on_update']))})" : '') . ';';
    }

    private function dropForeignKey(array $fk): string
    {
        $key = preg_match('/^fk_\d+$/', $fk['name']) ? $this->list([$fk['column']]) : $this->q($fk['name']);

        return "\$table->dropForeign({$key});";
    }

    private function isPlainTimestamp(?array $c): bool
    {
        return $c !== null && $c['nullable'] && $c['default'] === null && ! $c['on_update'] && ! $c['generated']
            && preg_match('/^(timestamp(\(0\))?|datetime)$/', $c['type']) === 1
            && ($c['type'] !== 'datetime' || ! $this->mysql);
    }

    public function column(array $c, string $suffix = ''): string
    {
        $name = $this->q($c['name']);
        $type = $c['type'];
        $unsigned = str_contains($type, 'unsigned');
        $note = '';
        $size = preg_match('/\((\d+)(?:\s*,\s*(\d+))?\)/', $type, $m) ? $m : [];
        $length = isset($size[1]) ? ", {$size[1]}" : '';
        $precision = ', ' . ($size[1] ?? 0);

        $ints = ['tinyint' => 'tiny', 'smallint' => 'small', 'int2' => 'small', 'mediumint' => 'medium', 'bigint' => 'big', 'int8' => 'big', 'int' => '', 'int4' => '', 'integer' => ''];
        $base = preg_match('/^[a-z0-9_]+/', $type, $m) ? $m[0] : $type;
        // What Laravel's column types become on SQL Server.
        $base = match (true) {
            $base === 'nvarchar' => str_contains($type, '(max)') ? 'longtext' : 'varchar',
            $base === 'varbinary' && str_contains($type, '(max)') => 'blob',
            default => ['nchar' => 'char', 'bit' => str_contains($type, '(') ? 'bit' : 'boolean', 'uniqueidentifier' => 'uuid', 'datetime2' => 'datetime', 'datetimeoffset' => 'timestamptz'][$base] ?? $base,
        };

        if (isset($ints[$base]) && $c['auto']) {
            // `integer` is SQLite's, which holds 64 bits.
            $big = $ints[$base] === 'big' || $base === 'integer';
            // With a suffix this column is being changed, or has a place of its own.
            if ($suffix === '' && $big && $c['name'] === 'id' && ($unsigned || ! $this->mysql)) return "\$table->id();";
            $method = $unsigned || ! $this->mysql ? lcfirst(($big ? 'big' : $ints[$base]) . 'Increments') : null;
            $call = $method ? "{$method}({$name})" : lcfirst("{$ints[$base]}Integer") . "({$name}, true)";
        } elseif ($type === 'tinyint(1)' || $base === 'bool' || $base === 'boolean') {
            $call = "boolean({$name})";
        } elseif (isset($ints[$base])) {
            $method = lcfirst("{$ints[$base]}Integer");
            $call = ($unsigned ? 'unsigned' . ucfirst($method) : $method) . "({$name})";
        } else {
            $call = match (true) {
                $base === 'varchar' => "string({$name}{$length})",
                in_array($base, ['char', 'bpchar'], true) => "char({$name}{$length})",
                $base === 'tinytext' => "tinyText({$name})",
                $base === 'mediumtext' => "mediumText({$name})",
                $base === 'longtext' => "longText({$name})",
                $base === 'text' => "text({$name})",
                $base === 'json' => "json({$name})",
                $base === 'jsonb' => "jsonb({$name})",
                $base === 'uuid' => "uuid({$name})",
                in_array($base, ['decimal', 'numeric'], true) => 'decimal(' . $name . (isset($size[1]) ? ", {$size[1]}, " . ($size[2] ?? 0) : '') . ')',
                in_array($base, ['float', 'float4', 'real'], true) => "float({$name})",
                in_array($base, ['double', 'float8'], true) => "double({$name})",
                $base === 'date' => "date({$name})",
                $base === 'datetime' => "dateTime({$name}{$precision})",
                $base === 'timestamp' => "timestamp({$name}{$precision})",
                $base === 'timestamptz' => "timestampTz({$name})",
                $base === 'time' => "time({$name}{$precision})",
                $base === 'year' => "year({$name})",
                $base === 'enum' && preg_match('/^enum\((.*)\)$/s', $type, $m) === 1 => "enum({$name}, [{$this->sqlList($m[1])}])",
                $base === 'set' && preg_match('/^set\((.*)\)$/s', $type, $m) === 1 => "set({$name}, [{$this->sqlList($m[1])}])",
                in_array($base, ['blob', 'bytea'], true) => "binary({$name})",
                $base === 'inet' => "ipAddress({$name})",
                $base === 'macaddr' => "macAddress({$name})",
                default => null,
            };
            if ($call === null) {
                $call = "string({$name})";
                $note = " // Check: the column is {$type}, which has no direct method.";
            } elseif ($unsigned) {
                $call .= '->unsigned()';
            }
        }

        $line = "\$table->{$call}";
        if ($c['generated']) $note = ' // Check: this column is generated. Add its expression with storedAs() or virtualAs().';
        if ($c['nullable']) $line .= '->nullable()';
        elseif (str_contains($suffix, 'change')) $line .= '->nullable(false)';
        if ($c['default'] !== null) {
            $line .= match (true) {
                $c['expression'] && str_starts_with($c['default'], 'CURRENT_TIMESTAMP') => '->useCurrent()',
                $c['expression'] => "->default(DB::raw({$this->q("({$c['default']})")}))",
                str_starts_with($call, 'boolean(') && in_array(strtolower($c['default']), ['0', '1', 'true', 'false'], true) => '->default(' . (in_array(strtolower($c['default']), ['1', 'true'], true) ? 'true' : 'false') . ')',
                is_numeric($c['default']) && ! preg_match('/char|text|enum|set/', $base) => "->default({$c['default']})",
                // Laravel 10 doesn't escape a new column's default, but does a changed one's.
                strpbrk($c['default'], "'\\") !== false && ! str_contains($suffix, 'change') => "->default(DB::raw({$this->q($this->sqlString($c['default']))}))",
                default => "->default({$this->q($c['default'])})",
            };
        }
        if ($c['on_update']) $line .= '->useCurrentOnUpdate()';
        if ($c['comment']) $line .= "->comment({$this->q($c['comment'])})";

        return "{$line}{$suffix};{$note}";
    }

    private function sqlString(string $value): string
    {
        return "'" . str_replace("'", "''", $this->mysql ? str_replace('\\', '\\\\', $value) : $value) . "'";
    }

    /** 'a','it''s' from SQL as PHP strings. */
    private function sqlList(string $list): string
    {
        preg_match_all("/'((?:[^']|'')*)'/", $list, $m);

        return implode(', ', array_map(fn ($v) => $this->q(str_replace("''", "'", $v)), $m[1]));
    }

    private function list(array $items): string
    {
        return '[' . implode(', ', array_map($this->q(...), $items)) . ']';
    }

    private function table(string $name): string
    {
        return $this->q($this->prefix !== '' && str_starts_with($name, $this->prefix) ? substr($name, strlen($this->prefix)) : $name);
    }

    private function q(string $value): string
    {
        return "'" . strtr($value, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    private function file(array $up, array $down): string
    {
        $body = fn (array $lines) => rtrim(implode("\n", array_map(fn ($l) => $l === '' ? '' : "        {$l}", $lines)));
        $code = [$body($up), $body($down)];
        $db = str_contains($code[0] . $code[1], 'DB::raw') ? "use Illuminate\\Support\\Facades\\DB;\n" : '';

        return <<<PHP
<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
{$db}use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
{$code[0]}
    }

    public function down(): void
    {
{$code[1]}
    }
};

PHP;
    }
}
