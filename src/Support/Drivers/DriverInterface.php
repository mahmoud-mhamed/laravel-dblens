<?php

namespace MahmoudMhamed\DbLens\Support\Drivers;

use Generator;
use Illuminate\Database\Connection;

interface DriverInterface
{
    public function connection(): Connection;

    public function name(): string;

    /**
     * Run $callback so that the database refuses (or, on SQL Server, undoes)
     * any write it attempts, then restore the connection's previous state.
     *
     * @param bool $explainsWrite the callback only asks for the plan of a write
     */
    public function readOnly(callable $callback, bool $explainsWrite = false): mixed;

    /**
     * Yield a query's rows one at a time, as arrays, without loading the whole
     * result into memory where the driver allows it.
     *
     * @return Generator<int,array<string,mixed>>
     */
    public function stream(string $sql, array $bindings = []): Generator;

    /**
     * Run $callback with a time limit per query, and a hint to the server that
     * only $rows rows will be read. Restores the connection's settings after.
     * Best effort: SQLite has neither, and 0 seconds means no time limit.
     */
    public function withLimits(callable $callback, int $seconds, int $rows): mixed;

    public function quoteIdentifier(string $ident): string;

    /**
     * Wrap a (typically already-quoted) expression in a CAST to a textual
     * type, so it can be compared with LIKE regardless of the column's real
     * type. Implementations vary per database — MySQL uses CHAR, Postgres
     * uses TEXT, SQLite uses TEXT.
     */
    public function castToText(string $expression): string;

    /** @return array<int,array{name:string,rows:int,size:int,engine:?string,collation:?string,comment:?string}> */
    public function tables(): array;

    /** @return array{rows:int,size:int,engine:?string,collation:?string,comment:?string,auto_increment:?int,created_at:?string,updated_at:?string} */
    public function tableInfo(string $table): array;

    /** @return array<int,array{name:string,type:string,nullable:bool,default:mixed,key:?string,extra:?string,comment:?string}> */
    public function columns(string $table): array;

    /** @return array<int,array{name:string,columns:array<int,string>,unique:bool,primary:bool}> */
    public function indexes(string $table): array;

    /**
     * @return array<int,array{name:string,column:string,foreign_table:string,foreign_column:string,on_update:?string,on_delete:?string}>
     */
    public function foreignKeys(string $table): array;

    /**
     * Incoming foreign keys (other tables that reference this one).
     * @return array<int,array{name:string,table:string,column:string,foreign_column:string}>
     */
    public function incomingForeignKeys(string $table): array;

    /** @return array<int,string> column names that form the primary key */
    public function primaryKey(string $table): array;

    /**
     * Fast, possibly approximate row count from the engine's statistics.
     * Returns null if no estimate is available — caller should fall back to COUNT(*).
     */
    public function approximateRowCount(string $table): ?int;

    public function dropForeignKey(string $table, string $fkName): void;

    /** @param array{type:string,nullable:bool,default:?string,after:?string,comment:?string} $def */
    public function addColumn(string $table, string $column, array $def): void;

    /** @param array{type:string,nullable:bool,default:?string,comment:?string} $def */
    public function modifyColumn(string $table, string $column, array $def): void;

    public function renameColumn(string $table, string $from, string $to): void;

    public function dropColumn(string $table, string $column): void;

    /** @param array<int,string> $columns */
    public function addIndex(string $table, string $name, array $columns, bool $unique = false): void;

    public function dropIndex(string $table, string $name): void;

    public function addForeignKey(string $table, string $name, string $column, string $refTable, string $refColumn, ?string $onUpdate = null, ?string $onDelete = null): void;

    public function truncateTable(string $table): void;

    /**
     * Refresh the engine's cached table statistics (row count / size) so the
     * overview reflects reality after a bulk write. Best-effort.
     */
    public function analyzeTable(string $table): void;

    public function dropTable(string $table): void;

    public function renameTable(string $from, string $to): void;

    /**
     * @param array<int,array{name:string,type:string,nullable:bool,default:?string,primary:bool,auto_increment:bool}> $columns
     */
    public function createTable(string $name, array $columns): void;

    /**
     * The table's structure as the statements of a SQL dump: `drop` and `create`
     * go before its rows, `indexes` after them, and `keys` after all tables. The
     * last one in `drop` drops the table itself.
     * Null when only its rows can be dumped.
     *
     * @return array{drop:array<int,string>,create:array<int,string>,indexes:array<int,string>,keys:array<int,string>}|null
     */
    public function tableSql(string $table): ?array;

    /**
     * The end of a SELECT that returns only some of its rows.
     *
     * @param  bool  $ordered  does it have an ORDER BY?
     */
    public function page(int $limit, int $offset = 0, bool $ordered = false): string;

    /** What an INSERT says before VALUES, to bring its own numbers for a column that counts by itself. */
    public function overriding(): string;

    /** Run INSERTs that do so. */
    public function withOwnNumbers(string $table, callable $insert): mixed;

    /** @return array<int,string> statements that go after the rows, to go on counting from there */
    public function sequenceSql(string $table): array;

    /**
     * Views that have to go before these tables can be dropped, and come back afterwards.
     *
     * @param  array<int,string>  $tables
     * @return array{drop:array<int,string>,create:array<int,string>}
     */
    public function viewSql(array $tables): array;

    /**
     * Bulk: every column of every table in one query.
     * @return array<string,array<int,array{name:string,type:string,nullable:bool,key:?string}>>
     *         table_name => [columns…]
     */
    public function allColumns(): array;

    /**
     * Bulk: every outgoing FK in the schema in one query.
     * @return array<int,array{table:string,name:string,column:string,foreign_table:string,foreign_column:string}>
     */
    public function allForeignKeys(): array;

    /** @return array<int,array{name:string,definition:?string}> */
    public function views(): array;

    /** @return array<int,array{name:string,type:string,definition:?string}>  type = PROCEDURE|FUNCTION */
    public function routines(): array;

    /** @return array<int,array{name:string,table:string,event:string,timing:string,definition:?string}> */
    public function triggers(): array;

    /** @return array<int,array{name:string,definition:?string,schedule:?string,status:?string}> */
    public function events(): array;

    public function dropView(string $name): void;

    /** @param string $type PROCEDURE|FUNCTION */
    public function dropRoutine(string $name, string $type): void;

    public function dropTrigger(string $name): void;

    public function dropEvent(string $name): void;
}
