<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE customers MODIFY COLUMN status ENUM('New','active','on hold','it''s; done') NOT NULL DEFAULT 'active'");
        DB::statement('alter table `customers` change `level` `tier` smallint unsigned null, add column `raw_a` int not null default 7 after `tier`, add index `raw_idx` (`raw_a`), drop column `ip`');
        DB::statement('ALTER TABLE customers ADD COLUMN (raw_b DECIMAL(5,2) DEFAULT 1, raw_c BOOL DEFAULT TRUE), ALTER COLUMN raw_a SET DEFAULT 9, ALTER visits DROP DEFAULT');
        DB::statement('CREATE UNIQUE INDEX raw_unique ON customers (raw_b, raw_c DESC)');
        DB::statement('CREATE INDEX raw_prefix ON customers (notes(20))');
        DB::statement('DROP INDEX raw_idx ON customers');
        DB::unprepared("
            -- a comment; with a semicolon
            CREATE TABLE IF NOT EXISTS raw_table (
                id INTEGER UNSIGNED NOT NULL AUTO_INCREMENT,
                `key` VARCHAR(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'a, (b); c',
                amount NUMERIC(6) NOT NULL DEFAULT -3,
                stamp TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                token CHAR(36) NOT NULL DEFAULT (uuid()),
                doubled INT GENERATED ALWAYS AS (amount * 2) VIRTUAL,
                customer_id BIGINT UNSIGNED,
                PRIMARY KEY (id),
                UNIQUE KEY `key` (`key`),
                KEY (amount),
                CONSTRAINT raw_fk FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL ON UPDATE CASCADE,
                CHECK (amount > -10)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            CREATE TABLE raw_copy LIKE raw_table;
            RENAME TABLE raw_copy TO raw_copied;
        ");
        DB::statement('ALTER TABLE raw_copied DROP PRIMARY KEY, DROP COLUMN id, ADD PRIMARY KEY (`key`), RENAME COLUMN stamp TO stamped, RENAME INDEX `amount` TO by_qty');
        DB::unprepared('CREATE TRIGGER raw_trigger BEFORE INSERT ON raw_table FOR EACH ROW BEGIN SET NEW.amount = 1; SET NEW.customer_id = NULL; END');
        DB::statement('CREATE VIEW raw_view AS SELECT id FROM customers');
        DB::statement("SET SESSION sql_mode = ''");
    }
};
