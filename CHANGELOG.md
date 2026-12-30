# Changelog

Versions follow [Semantic Versioning](https://semver.org). See [Upgrading from 1.1](README.md#upgrading-from-11) for what to do when you update.

## 1.2.0 - 2026-12-30

### Security

- **Read-only mode on PostgreSQL could still run a write.** A `SELECT` or `EXPLAIN ANALYZE` that calls a function which writes was refused by the database, but Laravel took the refusal for a lost connection, reconnected, and ran the statement again outside the read-only transaction. This affects 1.1.0 and 1.1.1 with a Laravel version that treats the error that way. MySQL, MariaDB and SQLite are not affected. Update if you rely on `DBLENS_READONLY`, or on `sql_editor.allow_writes` being off.

### Added

- **Undo.** Edits and deletes are listed under *Recent changes* and can be put back, bulk and cascading ones as a whole
- **Permissions.** One Gate ability per operation (`abilities`), stricter settings per connection (`connections.settings`), and `hidden_tables`
- **Background exports and imports** in a queued job, with a progress page
- **Compare structures.** `dblens:diff` checks a database against each migration, without creating one on MySQL and MariaDB. The *Compare* page does it for two connections. Both write the migration for the difference
- **Migrations, Activity and Index check** pages: what ran, running and slow queries with a button to stop one, duplicate and unused indexes
- A SQL editor with highlighting and completion, query history and saved queries, and downloads of a result as CSV or JSON
- Export only the rows that a table's search and filters show
- **PostgreSQL dumps hold the structure:** tables, sequences, enum types, constraints, indexes, comments, and the views that read them. An import that fails there is undone as a whole
- **Phones and tablets.** The sidebar becomes a drawer, and wide tables scroll by themselves
- **SQL Server works.** The driver was included before, but no page that lists rows could open. Its tests now run with those of the other databases

### Fixed

- *modify* on the structure page opens its form again
- Changing a column from the structure page keeps its `AUTO_INCREMENT` and `ON UPDATE`, and its default. On PostgreSQL and MariaDB the default was saved again as quoted text
- Columns the database computes are never written, so the edit form, copies and dumps of tables that have them work
- The insert form offers a default's value instead of its SQL. A field left empty gets the database's own expression, such as the current time
- Tables with capital letters in their name open on PostgreSQL
- Floats keep all their digits in forms, dumps and copies. They were rounded to 14
- `false` in a PostgreSQL boolean stays `false` when its row is saved from the edit form
- Searching ignores case on PostgreSQL, and covers JSON, UUID and enum columns there
- Fake rows get values of the column's type, whatever its name suggests, that fit in the column
- SQLite dumps hold the table's indexes, and *Create table* works there with what its form offers
- *Create table* offers the column types of the database it is on
- Importing a CSV file with its own ids works on identity columns, and PostgreSQL goes on counting after them
- A foreign key that can't be dropped gives a message instead of a 500
- Connections with a table prefix work in generated migrations and models, and in hashing by a model's casts
- The browse page sends one cell editor instead of one per cell

### Changed

- **Delete all rows** is off unless `allow_delete_all` is on. In 1.1 it was on when the config didn't have that key
- `dblens:make-migration` no longer takes `--with-data`, which did nothing
- Views changed together with the controllers. If you published them, publish them again

## 1.1.1 - 2026-12-30

### Fixed

- Exports work. SQL, CSV and JSON exports answered with a 500 in every earlier version
- SQL dumps restore when tables reference each other, and the importer handles values that end with a backslash
- Masked columns are hidden on the server. Their values used to be in the page source, in search results, copied rows and the SQL editor
- The SQL editor stops reading at `max_rows` instead of loading the whole result, and `timeout_seconds` works (not on SQLite)

### Changed

- Exports leave masked columns out, unless `mask_exports` is off
- CSS and JS ship with the package. Nothing is loaded from a CDN

## 1.1.0 - 2026-12-30

### Security

- Read-only mode holds in the SQL editor. A query used to count as a read if its first word was one, so `WITH … DELETE` ran
- `sql_editor.enabled = false` closes the editor's routes

### Added

- Duplicate a row, update a column on many rows, and generate fake rows
- Delete all rows, and choose how foreign keys are handled when deleting or truncating
- `dblens:make-model`, `dblens:make-factory`, `dblens:make-seeder` and `dblens:publish-config`

## 1.0.4 - 2026-05-24

- `dblens:install` lists the connections that `connections.allowed` allows

## 1.0.3 - 2026-05-24

- Columns to hash can be listed in the config as well as found through a model's casts

## 1.0.2 - 2026-05-24

- Values written to a column that its model casts as `hashed` are hashed
- The tenant is identified before the user is, with `tenancy.identification_middleware`

## 1.0.1 - 2026-05-23

- The activity log finds the user on any auth guard
- Casts declared in a model's `casts()` method are found too

## 1.0.0 - 2026-05-23

- First release
