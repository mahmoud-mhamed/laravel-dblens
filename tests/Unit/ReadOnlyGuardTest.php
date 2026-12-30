<?php

use MahmoudMhamed\DbLens\Support\Sql\ReadOnlyGuard;

it('accepts reads', function (string $driver, string $sql) {
    expect(ReadOnlyGuard::isRead($sql, $driver))->toBeTrue();
})->with([
    ['mysql', 'SELECT * FROM posts'],
    ['mysql', " \n select 1;  "],
    ['mysql', '(SELECT 1) UNION (SELECT 2)'],
    ['mysql', "-- note\n# another\n/* and; this */ SELECT 1 -- delete me"],
    ['mysql', "SELECT * FROM posts WHERE title = 'please delete; or update into'"],
    ['mysql', "SELECT 'it\\'s; delete', \"say \"\"update\"\"\""],
    ['mysql', 'SELECT `delete`, t.update, posts . insert FROM `into` t'],
    ['mysql', "SELECT REPLACE(title, 'a', 'b'), INSERT(title, 1, 1, 'x'), updated_at, deleted_at FROM posts"],
    ['mysql', 'SELECT 1--1'],
    ['mysql', 'WITH x AS (SELECT 1 AS id) SELECT * FROM x'],
    ['mysql', 'WITH RECURSIVE x AS (SELECT 1 AS n UNION ALL SELECT n + 1 FROM x WHERE n < 5) SELECT * FROM x'],
    ['mysql', 'SELECT * FROM posts FOR UPDATE'],
    ['mysql', 'SHOW CREATE TABLE posts'],
    ['mysql', 'DESC `posts`'],
    ['mysql', 'EXPLAIN SELECT * FROM posts'],
    ['mysql', 'EXPLAIN ANALYZE SELECT * FROM posts'],
    ['mysql', 'EXPLAIN DELETE FROM posts'],
    ['pgsql', 'SELECT $$ delete; $$, $tag$ it\'s $$ into $tag$'],
    ['pgsql', "SELECT E'it\\'s; delete', U&'x', 'a\\'"],
    ['pgsql', 'SELECT 1 /* outer /* inner */ delete; */'],
    ['pgsql', 'EXPLAIN (ANALYZE FALSE, COSTS TRUE) DELETE FROM posts'],
    ['sqlite', 'PRAGMA table_info(posts)'],
    ['sqlite', 'PRAGMA main.user_version;'],
    ['sqlite', 'SELECT [delete], "update" FROM posts'],
    ['sqlsrv', 'SELECT TOP 5 [update], [a]]b] FROM posts'],
]);

it('refuses writes', function (string $driver, string $sql) {
    expect(ReadOnlyGuard::isRead($sql, $driver))->toBeFalse();
})->with([
    ['mysql', ''],
    ['mysql', 'DELETE FROM posts'],
    ['mysql', 'WITH x AS (SELECT 1) DELETE FROM posts WHERE id = 0'],
    ['mysql', "with x as (select 1)\nupdate posts set title = 'x'"],
    ['mysql', "/* SELECT */ WITH x AS (SELECT ')') /**/DELETE FROM posts"],
    ['mysql', "SELECT * FROM posts INTO OUTFILE '/tmp/x'"],
    ['mysql', "SELECT * INTO DUMPFILE '/tmp/x' FROM posts"],
    ['mysql', 'SELECT 1; DELETE FROM posts'],
    ['mysql', "SELECT 1 /*!50000 INTO OUTFILE '/tmp/x' */"],
    ['mysql', "SELECT 1 /*M!100000 INTO OUTFILE '/tmp/x' */"],
    ['mysql', "SELECT 'unterminated"],
    ['mysql', 'EXPLAIN ANALYZE DELETE a FROM posts a JOIN posts b'],
    ['mysql', 'PRAGMA table_info(posts)'],
    ['pgsql', 'WITH d AS (DELETE FROM posts RETURNING *) SELECT * FROM d'],
    ['pgsql', 'WITH d AS (SELECT 1) INSERT INTO posts SELECT * FROM d'],
    ['pgsql', 'WITH d AS (SELECT 1) MERGE INTO posts USING d ON true WHEN MATCHED THEN DELETE'],
    ['pgsql', "WITH d AS ( -- note\r DELETE FROM posts RETURNING *) SELECT * FROM d"],
    ['pgsql', "SELECT 'a\\'; DELETE FROM posts; --'"],
    ['pgsql', 'SELECT * INTO copy FROM posts'],
    ['pgsql', 'EXPLAIN ANALYZE DELETE FROM posts'],
    ['pgsql', 'EXPLAIN (COSTS TRUE, ANALYZE) UPDATE posts SET id = 1'],
    ['pgsql', 'EXPLAIN ("analyze") DELETE FROM posts'],
    ['pgsql', 'EXPLAIN ANALYZE CREATE TABLE copy AS SELECT 1'],
    ['pgsql', 'EXPLAIN (ANALYZE FALSE) SELECT 1; DELETE FROM posts'],
    ['sqlite', 'WITH x AS (SELECT 1) INSERT INTO posts SELECT * FROM x'],
    ['sqlite', 'WITH x AS (SELECT 1) REPLACE INTO posts SELECT * FROM x'],
    ['sqlite', 'PRAGMA user_version = 5'],
    ['sqlite', 'PRAGMA user_version(5)'],
    ['sqlite', 'PRAGMA query_only = 0'],
    ['sqlite', 'PRAGMA journal_mode(wal)'],
    ['sqlite', 'PRAGMA wal_checkpoint'],
    ['sqlsrv', 'SELECT 1 DELETE FROM posts'],
    ['sqlsrv', 'SELECT 1 COMMIT DELETE FROM posts'],
    ['sqlsrv', "SELECT 1 EXEC('DELETE FROM posts')"],
    ['sqlsrv', 'SHOW whatever'],
]);

it('shows a statement without its values', function (string $driver, string $sql, ?string $shown) {
    expect(ReadOnlyGuard::withoutValues($sql, $driver))->toBe($shown);
})->with([
    ['mysql', "UPDATE `users2` SET `api_token` = 'it\\'s; --' WHERE id = 5 AND x > -1.5e3", 'UPDATE `users2` SET `api_token` = ? WHERE id = ? AND x > -?'],
    ['mysql', 'UPDATE users SET api_token = "a\'b", c = 0xAB12 # it\'s me', 'UPDATE users SET api_token = ?, c = ?'],
    ['mysql', "/* it's */ SET PASSWORD = 'secret'", 'SET PASSWORD = ?'],
    ['mysql', "UPDATE users SET api_token = 'cut sho", 'UPDATE users SET api_token = ?…'],
    ['mysql', "UPDATE users /* cut 'sho", 'UPDATE users …'],
    ['mysql', "UPDATE users SET a = 1 /*! , api_token = 'x' */", null],
    ['pgsql', 'update "users" set "api_token" = \'a\\\', b = E\'it\\\'s\', c = $$x\'y$$, d = $1', 'update "users" set "api_token" = ?, b = E?, c = ?, d = $1'],
    ['pgsql', 'select "users"."pass', 'select "users".…'],
    ['sqlsrv', "UPDATE [users] SET [api_token] = N'x''y' WHERE id = 7", 'UPDATE [users] SET [api_token] = N? WHERE id = ?'],
]);
