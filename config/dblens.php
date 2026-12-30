<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Environment Switches
    |--------------------------------------------------------------------------
    |
    | DbLens is a powerful tool — it can read, modify and drop data. By
    | default it is enabled in local and disabled in production.
    |
    */
    'enable_local' => env('DBLENS_ENABLE_LOCAL', true),
    'enable_production' => env('DBLENS_ENABLE_PRODUCTION', false),

    /*
    |--------------------------------------------------------------------------
    | Read-only Mode
    |--------------------------------------------------------------------------
    |
    | When true the package will refuse any INSERT/UPDATE/DELETE/ALTER/DROP
    | operation. Useful for production / shared environments.
    |
    | For a hard guarantee, also point DbLens at a connection whose database
    | user only has read privileges.
    |
    */
    'read_only' => env('DBLENS_READONLY', false),

    /*
    |--------------------------------------------------------------------------
    | Per-action permissions
    |--------------------------------------------------------------------------
    |
    | Even when read_only is false, the following flags can disable specific
    | destructive / heavy actions. Each can be toggled independently via env.
    |
    | allow_truncate   — TRUNCATE TABLE
    | allow_delete_all — DELETE every row of a table
    | allow_drop_table — DROP TABLE
    | allow_export     — download SQL / CSV / JSON dumps
    | allow_import     — upload SQL / CSV files
    |
    */
    'allow_truncate' => env('DBLENS_ALLOW_TRUNCATE', false),
    'allow_delete_all' => env('DBLENS_ALLOW_DELETE_ALL', false),
    'allow_drop_table' => env('DBLENS_ALLOW_DROP_TABLE', false),
    'allow_export' => env('DBLENS_ALLOW_EXPORT', true),
    'allow_import' => env('DBLENS_ALLOW_IMPORT', true),
    // Generate fake rows with Faker from the browse screen (requires fakerphp/faker).
    'allow_generate' => env('DBLENS_ALLOW_GENERATE', true),
    // Stop a running query, or close its session, from the activity page.
    'allow_kill' => env('DBLENS_ALLOW_KILL', true),

    /*
    |--------------------------------------------------------------------------
    | Web Viewer
    |--------------------------------------------------------------------------
    |
    | middleware:
    |   Middleware applied to ALL dashboard routes. The default ['web', 'auth']
    |   gates the dashboard behind the regular Laravel login — anonymous
    |   visitors are redirected to your app's login page. Replace 'auth' with
    |   'auth:admin' or your own middleware (Spatie permission, custom gate,
    |   etc.) as needed. Use ['web'] alone to open the dashboard to anyone
    |   who passes the password / Gate checks below.
    |
    | password:
    |   Optional, dashboard-specific password. Independent of (and additive
    |   to) the `middleware` chain above. When set, visitors must enter this
    |   password on /dblens/login before they can use the dashboard.
    |   - Store a bcrypt hash for safety:
    |       DBLENS_PASSWORD='$2y$12$...'
    |   - Plain string also works (back-compat, compared in constant time).
    |   - Set to null to disable the password screen.
    |
    */
    'viewer' => [
        'enabled' => true,
        'path' => env('DBLENS_PATH', 'dblens'),
        'domain' => env('DBLENS_DOMAIN'),
        'middleware' => ['web', 'auth'],
        'password' => env('DBLENS_PASSWORD', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authorization Gate (optional)
    |--------------------------------------------------------------------------
    |
    | An additional Laravel Gate ability checked after the password gate.
    | When the gate returns false the request is rejected with 403. Set to
    | null to disable. The default 'viewDbLens' is registered by the
    | package to allow access only in the `local` environment — override
    | by defining your own `Gate::define('viewDbLens', …)`.
    |
    */
    'gate' => 'viewDbLens',

    /*
    |--------------------------------------------------------------------------
    | One ability per operation (optional)
    |--------------------------------------------------------------------------
    |
    | Name a Gate ability to check it before that operation. It receives the
    | connection name, so rights can differ between connections:
    |
    |   'abilities' => ['edit' => 'dblens-edit', …]
    |   Gate::define('dblens-edit', fn ($user, $connection) => $user->is_admin);
    |
    | null allows the operation to everyone who passes the gate above. An
    | ability that isn't defined anywhere denies it.
    |
    | view   — open the connection at all
    | edit   — insert, change and delete rows, CSV import
    | schema — tables, columns, indexes, keys, views, triggers, routines
    | sql    — the SQL editor and the running / slow query pages
    | export — download data
    |
    | SQL dump import and writing in the SQL editor need `edit` and `schema`.
    |
    */
    'abilities' => [
        'view' => null,
        'edit' => null,
        'schema' => null,
        'sql' => null,
        'export' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Throttle
    |--------------------------------------------------------------------------
    */
    'throttle' => [
        'enabled' => true,
        'attempts' => 120,
        'minutes' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections
    |--------------------------------------------------------------------------
    |
    | The list of Laravel DB connections DbLens is allowed to use. Leave
    | `allowed` empty to allow ALL connections defined in config/database.php
    |
    | `settings` makes single connections stricter than the global settings. It
    | takes read_only, hidden_tables, the allow_* flags and sql_editor.enabled /
    | sql_editor.allow_writes. It can't loosen a global setting.
    |
    */
    'connections' => [
        'allowed' => [],
        'default' => env('DBLENS_DEFAULT_CONNECTION', env('DB_CONNECTION', 'mysql')),
        'settings' => [
            // 'production' => [
            //     'read_only' => true,
            //     'allow_export' => false,
            //     'hidden_tables' => ['personal_access_tokens'],
            //     'sql_editor' => ['enabled' => false],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Hidden tables
    |--------------------------------------------------------------------------
    |
    | Tables left out of the dashboard on every connection: lists, search, ER
    | diagram, exports and links. `*` matches anything ('telescope_*'). The SQL
    | editor refuses statements that name them. This keeps tables out of sight;
    | use database privileges where someone must not be able to read them.
    |
    */
    'hidden_tables' => [],

    /*
    |--------------------------------------------------------------------------
    | SQL Editor
    |--------------------------------------------------------------------------
    |
    | enabled      — false returns 403 for the editor's routes and hides its link
    | allow_writes — false accepts a single read-only statement at a time and
    |                runs it in a read-only transaction. Always off in read_only.
    | max_rows     — rows read from the result; the rest is never loaded
    | timeout_seconds — the server cancels a read that takes longer. 0 = no limit.
    |                Not available on SQLite.
    |
    */
    'sql_editor' => [
        'enabled' => true,
        'allow_writes' => env('DBLENS_SQL_WRITES', false),
        'max_rows' => 1000,
        // Rows in a CSV / JSON download of a query's result.
        'export_max_rows' => 100000,
        // Queries remembered per user and database, encrypted. 0 keeps none.
        'history' => 50,
        'timeout_seconds' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Browse
    |--------------------------------------------------------------------------
    */
    'row' => [
        // How many child rows to preview per incoming FK on the row.show page.
        // Set to 0 to disable previews (only counts will be shown).
        'related_preview_limit' => 5,
    ],

    'browse' => [
        'per_page' => 30,
        'per_page_options' => [10, 30, 50, 100, 200],
        'truncate_cell' => 120,
        // When a table has at least this many rows (per the engine's stats) and
        // there's no WHERE clause, use the cheap approximate count instead of
        // running COUNT(*). Set to 0 to always use exact COUNT(*).
        'approx_count_threshold' => 100000,
        // Foreign-key picker (row.fk.options endpoint).
        'fk_options_limit' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Import limits
    |--------------------------------------------------------------------------
    */
    'import' => [
        // Hard cap on uploaded SQL dump size. 0 disables the cap.
        'max_sql_bytes' => 50 * 1024 * 1024,
        // CSV import batch size.
        'csv_batch_size' => 200,
    ],

    /*
    |--------------------------------------------------------------------------
    | Global search (cross-table LIKE)
    |--------------------------------------------------------------------------
    */
    'global_search' => [
        // Skip tables beyond this count to keep the page responsive on big
        // schemas. 0 = no limit.
        'max_tables' => 100,
        // Per-table query timeout in milliseconds (driver-specific; MySQL uses
        // MAX_EXECUTION_TIME, PostgreSQL uses SET LOCAL statement_timeout).
        'statement_timeout_ms' => 2000,
        // How many sample rows to return per matched table.
        'per_table_limit' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Schema cache
    |--------------------------------------------------------------------------
    | SchemaInspector caches column/index/FK lookups in memory for the life
    | of the request. ttl_seconds (>0) additionally bounds an entry's age in
    | long-running workers (e.g. Octane).
    */
    'schema_cache' => [
        'ttl_seconds' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Private storage
    |--------------------------------------------------------------------------
    | Where undo information, saved queries and background exports are kept.
    | null uses filesystems.default. Undo information and queries are encrypted
    | with APP_KEY; changing the key makes them unreadable.
    */
    'storage' => [
        'disk' => null,
        'path' => 'dblens',
    ],

    /*
    |--------------------------------------------------------------------------
    | Background exports and imports
    |--------------------------------------------------------------------------
    | Run in a queued job and followed on their own page. null uses the app's
    | default queue connection / queue. With the `sync` driver they run right
    | after the page has loaded, inside the same PHP process.
    |
    | The files hold table data unencrypted, so storage.disk must be private.
    | With several servers it must also be one they share.
    |
    | timeout — seconds; keep the queue's retry_after above it
    */
    'background' => [
        'connection' => null,
        'queue' => null,
        'timeout' => 3600,
        'keep_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Undo
    |--------------------------------------------------------------------------
    | Keep what rows held before the dashboard edited or deleted them, so that
    | anyone with the `edit` ability can put them back.
    |
    | keep     — changes kept per database; older ones are removed
    | max_rows — a change that touches more rows than this can't be undone
    */
    'undo' => [
        'enabled' => env('DBLENS_UNDO', true),
        'keep' => 100,
        'max_rows' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | ER diagram
    |--------------------------------------------------------------------------
    | Where saved ER views are persisted as JSON.
    */
    'er' => [
        'storage_disk' => null, // null → filesystems.default
        'storage_path' => 'dblens',
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-tenancy (stancl/tenancy)
    |--------------------------------------------------------------------------
    | When stancl/tenancy is installed and a tenant is initialized for the
    | current request (typically via the domain identification middleware),
    | DbLens automatically uses the `tenant` DB connection and shows a pill in
    | the topbar with the tenant id/domain.
    |
    | identification_middleware:
    |   Middleware that initializes tenancy for the current request. When set,
    |   it is spliced into `viewer.middleware` immediately BEFORE the first
    |   `auth` / `auth:*` entry, so the auth guard runs against the tenant
    |   database (not the central one). Leave empty if DbLens is only mounted
    |   on the central domain, or if you wrap the routes yourself elsewhere.
    |
    |   Typical stancl/tenancy v3 setup:
    |     'identification_middleware' => [
    |         \Stancl\Tenancy\Middleware\InitializeTenancyByDomain::class,
    |         \Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains::class,
    |     ],
    */
    'tenancy' => [
        'enabled' => env('DBLENS_TENANCY', 'auto'),
        'connection_name' => 'tenant',
        'identification_middleware' => [
            // \Stancl\Tenancy\Middleware\InitializeTenancyByDomain::class,
            // \Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Activity log integration (Spatie laravel-activitylog)
    |--------------------------------------------------------------------------
    | DbLens can record every write operation (insert / update / delete /
    | truncate / DDL / raw SQL) through spatie/laravel-activitylog if it's
    | installed in the host application.
    |
    | `enabled` accepts:
    |   - true  → always enabled (will silently no-op if package missing)
    |   - false → disabled
    |   - 'auto' (default) → auto-detect: enabled when the spatie package is
    |     installed AND its `activity_log` table exists on the default DB
    |     connection. This is the recommended setting.
    */
    'activity_log' => [
        'enabled' => env('DBLENS_LOG_ACTIVITY', 'auto'),
        'log_name' => 'dblens',
        'connection' => env('DBLENS_LOG_CONNECTION'), // null → spatie default
        // Auth guards to check when resolving the causer (causer_type /
        // causer_id). Leave empty to walk every guard in `auth.guards`. Set
        // to e.g. ['admin', 'web'] to restrict and control priority — the
        // first guard that reports `check() === true` wins.
        'guards' => [],
        // Capture the row's pre-image (SELECT before UPDATE/DELETE). Adds I/O.
        'capture_old_values' => true,
        // Persist the raw SQL of write queries run through the SQL editor.
        // Off by default — SQL may contain sensitive literal values.
        'capture_sql' => false,
        // Truncate long string values stored in properties.
        'max_value_length' => 5000,
        // Column names whose values are replaced with "•••" before logging.
        'redact_columns' => ['password', 'remember_token', 'api_token', 'secret'],
        // Per-event toggles. Wildcards supported via prefix match.
        'events' => [
            'row_*' => true,
            'schema_*' => true,
            'sql_executed' => false,
            'import_*' => false,
            'export_*' => false,
        ],
        // Structured enrichment sections layered onto each entry's
        // `properties` JSON. Same shape as the sibling
        // `mahmoud-mhamed/spatie-activitylog-browse` package so logs can be
        // browsed/filtered identically. Toggle individual sections off to
        // eliminate their per-event collection overhead.
        'enrich' => [
            'request_data' => true,        // URL, method, route, previous URL
            'device_data' => true,         // IP, user agent, referrer
            'performance_data' => true,    // duration_ms, peak memory, query count
            'app_data' => true,            // environment, php version, hostname
            'session_data' => true,        // auth guard, authenticated flag
            'execution_context' => true,   // web/console/queue/schedule
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Eloquent Model Cast Detection
    |--------------------------------------------------------------------------
    |
    | DbLens can scan your Eloquent models to detect PHP enum casts and
    | render dropdowns of enum cases in the row editor / inline cell editor.
    |
    | models_path  — folder scanned for Model classes. Set to null to disable.
    | models_namespace — base namespace for those classes.
    | casts        — manual override / addition. Format:
    |                ['table_name' => ['column_name' => App\Enums\Status::class]]
    |
    */
    'models_path' => app_path('Models'),
    'models_namespace' => 'App\\Models',
    'casts' => [
        // 'orders' => ['status' => \App\Enums\OrderStatus::class],
    ],

    /*
    |--------------------------------------------------------------------------
    | Masked Columns
    |--------------------------------------------------------------------------
    |
    | Column names whose values will be masked in browse / row views. Match
    | is case-insensitive against the column name.
    |
    | The values are replaced on the server, in every page and in copied rows,
    | and the columns can't be searched, filtered or sorted by. The SQL editor
    | masks by the name in the result, so an alias (`SELECT password AS p`)
    | still shows the value: turn the editor off, or use a database user without
    | access to the column, where that matters.
    |
    */
    'masked_columns' => [
        'password',
        'remember_token',
        'api_token',
        'secret',
    ],

    // Hide masked columns in exports too. SQL dumps then hold NULL (or '' when
    // the column is NOT NULL) in their place, so turn it off for a full backup.
    'mask_exports' => env('DBLENS_MASK_EXPORTS', true),

    /*
    |--------------------------------------------------------------------------
    | Auto-hash columns with the `hashed` cast
    |--------------------------------------------------------------------------
    |
    | When true, ANY column whose Eloquent model declares the `hashed` cast
    | is automatically run through Hash::make() when written via the row
    | editor or inline cell editor — not just `password`, any column name
    | works (e.g. `'pin' => 'hashed'`, `'api_token' => 'hashed'`). Values
    | that already look hashed (bcrypt / argon prefixes) are left untouched,
    | so re-saving an existing row won't double-hash.
    |
    | Requires the table to have a model under `models_path`. Disable to
    | write raw values regardless of the cast.
    |
    */
    'auto_hash' => env('DBLENS_AUTO_HASH', true),

    /*
    |--------------------------------------------------------------------------
    | Manual hashed-column overrides
    |--------------------------------------------------------------------------
    |
    | Add columns to be auto-hashed even if model auto-detection misses them
    | (e.g. the model lives outside `models_path`, or uses a non-standard
    | cast declaration). Format: ['table' => ['column1', 'column2']].
    |
    */
    'hashed_columns' => [
        // 'users' => ['password'],
        // 'admins' => ['password', 'pin'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Dangerous Operations
    |--------------------------------------------------------------------------
    |
    | Even with read_only=false, these operations require an explicit
    | confirmation flag in the request.
    |
    */
    'confirm_destructive' => true,
];
