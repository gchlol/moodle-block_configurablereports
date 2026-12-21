# Configurable Reports block for Moodle (`block_configurable_reports`)

A Moodle block plugin that lets administrators and teachers build custom
reports (SQL, courses, users, categories, timeline, …) and embed them on
the site front page, courses or the user dashboard. Reports are saved,
shareable and exportable, and SQL reports support placeholders so the
same query can be reused across contexts.

## Try in Moodle Playground

Click the badge below to open this plugin instantly in
[Moodle Playground](https://moodle-playground.com) — a full Moodle site
running in the browser, with no local install. The demo boots with the
plugin installed, a sample SQL report ready to run, and lands on the
reports management page.

<a href="https://moodle-playground.com/?blueprint-url=https://raw.githubusercontent.com/jleyva/moodle-block_configurable_reports/refs/heads/MOODLE_4x_STABLE/blueprint.json" target="_blank" rel="noopener"><img src="https://raw.githubusercontent.com/ateeducacion/action-moodle-playground-pr-preview/refs/heads/main/assets/playground-preview-button.svg" alt="Preview in Moodle Playground" width="200"></a>

## Installation

Install it like any other Moodle block, by copying this directory into
`blocks/configurable_reports` and visiting the notifications page. Usage
documentation, tutorials and the SQL placeholder reference are in the
[Moodle docs](https://docs.moodle.org/en/Configurable_reports).

Released versions are listed in [`CHANGELOG.md`](CHANGELOG.md).

## Security of SQL reports

SQL reports run their query on the Moodle database, so whoever writes them can
read any data in it, including session ids, web service tokens and password
hashes. Treat `block/configurable_reports:managesqlreports` as equivalent to
site administration:

- Only grant the capability to site administrators. No role has it by default.
- List the users allowed to write SQL reports in the *SQL report users*
  (`allowedsqlusers`) setting.
- The *SQL Security* setting refuses queries that are not `SELECT` or `WITH`
  statements, and a list of keywords and functions that change data. It is a
  safeguard, not a sandbox.
- On PostgreSQL, MySQL and MariaDB, SQL report queries run in read only
  transactions, so the database refuses any change they try to make, even
  when a query gets past the keyword check. On other databases they do not:
  set a remote database (below), and the security report warns until you do.
- Statements that write data (`INSERT` and `CREATE`) only run when the *SQL
  Security* setting is off and `config.php` sets
  `$CFG->block_configurable_reports_enable_sql_execution`. They do not run
  read only, so leave that line out of `config.php` unless you need it. With
  a remote database set (below), they run there too, so a read only account
  refuses them.

### A read only database account for reports

When the *DB Host*, *DB Name*, *DB Username* and *DB Password* settings are
filled in, SQL reports run their queries with that account, whatever each
report says. Give it read access only, and keep it away from secrets. On
PostgreSQL, for example:

```sql
CREATE ROLE moodle_reports LOGIN PASSWORD '...' NOSUPERUSER NOCREATEDB NOCREATEROLE;
ALTER ROLE moodle_reports SET default_transaction_read_only = on;
GRANT CONNECT ON DATABASE moodle TO moodle_reports;
GRANT USAGE ON SCHEMA public TO moodle_reports;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO moodle_reports;
REVOKE SELECT ON mdl_config, mdl_config_plugins, mdl_external_tokens, mdl_sessions
    FROM moodle_reports;
REVOKE SELECT ON mdl_user FROM moodle_reports;
-- List the user columns reports may read, leaving out password and secret.
GRANT SELECT (id, username, firstname, lastname, email, auth, deleted, suspended)
    ON mdl_user TO moodle_reports;
```

Point it at a read replica where you have one. Also remove or restrict the
extensions and functions that reach files, commands or other connections,
such as `dblink`, `postgres_fdw`, `plpython3u`, `plperlu`, `lo_import` and
`pg_read_file`.

## Credits

Author: Juan Leyva (<https://twitter.com/jleyvadelgado>)

Thanks to:

- Sara Arjona for being a co-maintainer
- Nadav Kavalerchik for developing amazing new features
- Ivan Breziansky for translating the block to Slovak
- Iñaki Arenaza for translating the block documentation to Spanish
- Luis de Vasconcelos for testing the block
- Adam Olley and NetSpot Moodle Partner for improving parts of the Moodle 2 version

Some functionality uses code from
[Admin Report: Custom SQL queries](https://moodle.org/mod/data/view.php?d=13&rid=2884)
by Tim Hunt.

## Working on the plugin

The bundled third party libraries (CodeMirror, DataTables, TableSorter and
pChart) are listed in [`thirdpartylibs.xml`](thirdpartylibs.xml), and
[`readme_moodle.txt`](readme_moodle.txt) says how to import a new version of
each of them.
