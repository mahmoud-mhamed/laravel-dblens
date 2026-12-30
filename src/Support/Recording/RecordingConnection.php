<?php

namespace MahmoudMhamed\DbLens\Support\Recording;

use Closure;
use Generator;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Grammars\MariaDbGrammar;
use MahmoudMhamed\DbLens\Support\Schema\ImpossibleChange;
use MahmoudMhamed\DbLens\Support\Schema\MySqlDdlReader;

/**
 * A MySQL connection with no server behind it. Statements that change the
 * structure go to a MySqlDdlReader, reads find nothing, and writes do nothing.
 */
class RecordingConnection extends MySqlConnection
{
    public readonly MySqlDdlReader $reader;

    /** @var array<int,string> */
    private array $problems = [];

    /** @param  ?\Closure(string):array  $askServer  answers a question about the server's own settings */
    public function __construct(array $config, string $version, private readonly ?Closure $askServer = null)
    {
        $this->reader = new MySqlDdlReader();
        parent::__construct(new RecordingPdo($version), $config['database'] ?? '', $config['prefix'] ?? '', $config);
    }

    private function read(string $sql): void
    {
        // Dumps and unprepared() may hold several statements.
        foreach (self::statements($sql) as $statement) {
            try {
                $this->reader->apply($statement);
            } catch (ImpossibleChange $e) {
                // Migrations may count on this error, inside a try.
                throw new QueryException((string) $this->getName(), $statement, [], $e);
            } catch (\RuntimeException $e) {
                $this->problems[] = $e->getMessage() . ' In: ' . mb_strimwidth(preg_replace('/\s+/', ' ', trim($statement)), 0, 160, '…');
            }
        }
    }

    /** @return array<int,string> */
    public static function statements(string $sql): array
    {
        if (! str_contains($sql, ';')) return [$sql];
        // A routine or trigger body has its own semicolons. None of it is about tables.
        if (preg_match('/^\s*CREATE\s+(?:DEFINER\s*=\s*\S+\s+)?(?:OR\s+REPLACE\s+)?(TRIGGER|PROCEDURE|FUNCTION|EVENT)\b/i', $sql)) return [];

        $statements = [''];
        preg_match_all('/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`[^`]*`|(?:--(?=\s)|#)[^\n]*|\/\*.*?\*\/|;|[^\'"`;\-#\/]+|./s', $sql, $parts);
        foreach ($parts[0] as $part) {
            if ($part === ';') $statements[] = '';
            else $statements[array_key_last($statements)] .= $part;
        }

        return array_values(array_filter($statements, fn ($s) => trim($s) !== ''));
    }

    /** Hands over what couldn't be followed since the last call. @return array<int,string> */
    public function takeProblems(): array
    {
        $problems = [...$this->problems, ...$this->getPdo()->refusals];
        $this->problems = $this->getPdo()->refusals = [];

        return $problems;
    }

    // ─── what a migration calls ─────────────────────────────────────────────

    public function getSchemaBuilder()
    {
        if ($this->schemaGrammar === null) $this->useDefaultSchemaGrammar();

        return new RecordingSchemaBuilder($this);
    }

    protected function getDefaultSchemaGrammar()
    {
        if ($this->getConfig('driver') !== 'mariadb' || ! class_exists(MariaDbGrammar::class)) return parent::getDefaultSchemaGrammar();

        // Laravel 12 passes the connection to the constructor, 11 sets it afterwards.
        $grammar = new MariaDbGrammar($this);
        if (! method_exists($grammar, 'setConnection')) return $grammar;
        $grammar->setConnection($this);

        return $this->withTablePrefix($grammar);
    }

    /** Laravel 10 would otherwise ask Doctrine about the real table. */
    public function usingNativeSchemaOperations()
    {
        return true;
    }

    public function statement($query, $bindings = [])
    {
        $this->read((string) $query);

        return true;
    }

    public function unprepared($query)
    {
        return $this->statement($query);
    }

    public function affectingStatement($query, $bindings = [])
    {
        $this->read((string) $query);

        return 0;
    }

    public function insert($query, $bindings = [], $sequence = null)
    {
        return true;
    }

    public function getLastInsertId()
    {
        return '1';
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $query = (string) $query;
        // The version or a variable: the same whatever the migrations do, and only read.
        if ($this->askServer && preg_match('/^\s*SELECT\s+(?:@@(?:(?:SESSION|GLOBAL)\.)?\w+|VERSION\(\))(?:\s+(?:AS\s+)?`?\w+`?)?\s*;?\s*$/i', $query)) {
            return ($this->askServer)($query);
        }
        // A count has a row even when there is nothing to count.
        if (preg_match('/^\s*SELECT\s+(COUNT\([^()]*\))(?:\s+(?:AS\s+)?`?(?!FROM\b)(\w+)`?)?\s+FROM\s+(?!`?information_schema\b)/i', $query, $m) && ! preg_match('/\bGROUP\s+BY\b/i', $query)) {
            return [(object) [($m[2] ?? '') ?: $m[1] => 0]];
        }
        if (StructureQueries::matches($query)) {
            $rows = StructureQueries::answer($query, $bindings, $this->reader->tables, (string) $this->getDatabaseName());
            if ($rows !== null) return $rows;
            $this->problems[] = 'It asks the server about the structure itself, and was told there is nothing. In: ' . mb_strimwidth(trim($query), 0, 160, '…');
        }

        return [];
    }

    public function selectResultSets($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        return [];
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
    {
        yield from [];
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        return $callback($this);
    }

    public function beginTransaction() {}

    public function commit() {}

    public function rollBack($toLevel = null) {}

    public function reconnect() {}

    public function disconnect() {}
}
