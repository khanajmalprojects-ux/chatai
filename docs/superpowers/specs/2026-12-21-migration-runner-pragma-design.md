# Migration runner: transaction-safe PRAGMA handling

Date: 2026-12-21
Scope: `includes/migrate.php`, `migrations/20260925_arena_features.sql`
Type: small, targeted fix (not a full project)

## Intent / why

Two assertions in the `migrate: runner` test group failed:

- `no migration failed against a fresh schema.sql` → `SQLSTATE[HY000]: General
  error: 1 near ";": syntax error`
- `a syntactically broken migration is reported as failed` → `not found`

The second is a cascade of the first: `migrate_run()` stops at the first
failure, so it never reached the test's deliberately-broken probe migration.
Root cause is a latent bug in `migrate_split_journal_mode()`, a new helper added
in an uncommitted edit to `includes/migrate.php`, that was first exposed once
`20260925_arena_features.sql` (with `PRAGMA foreign_keys = ON`) started flowing
through it on a fresh install.

## What was actually broken

`migrate_split_journal_mode()` is meant to pull `PRAGMA journal_mode = ...`
statements out of a multi-statement migration script so they run *between*
transactions (the only place SQLite allows a journal-mode switch). Two bugs:

1. **Reassembly split multi-line statements on `;`.** After splitting the raw
   SQL into statements on `;` boundaries, the code re-joined each statement's
   remaining lines with `';' . "\n"` — turning a multi-line `CREATE TABLE (...)`
   into `CREATE TABLE t (;` ... `);` fragments. SQLite then reports
   `near ";": syntax error`. This was also what the stray duplicate `);` added
   to `migrations/20260925_arena_features.sql` (an earlier, uncommitted edit)
   was *trying* to compensate for — and that edit was itself a mistake, not a
   fix.
2. **Connection-level PRAGMAs left inside the transaction body.** Only
   `journal_mode` was special-cased. `20261222_wal_mode.sql` also sets
   `PRAGMA foreign_keys`, `PRAGMA busy_timeout`, and `PRAGMA synchronous` —
   all of which SQLite refuses to change inside a transaction ("Safety level
   may not be changed inside a transaction"), so the last migration in the suite
   failed for that reason once bug #1 was fixed.

## Approach (and why not the others)

Chosen: **fix the splitter, not the migration files.**

- Alternative A (rejected): hand-edit every migration `.sql` to drop or rewrap
  its PRAGMAs. Fragile, and the real contract is that the runner is the thing
  that has to understand these statements — every future migration author would
  have to remember the same rule, and the two failing tests are specifically
  about runner behavior, not file content.
- Alternative B (rejected): wrap each migration in `sqlite3 -batch` with the
  PRAGMAs pre-applied outside the process. That's what the `CliSqlite` path
  already does for journal mode; duplicating it ad hoc in the test or in
  `migrate.php`'s caller would scatter the rule in more places and still not
  fix the PDO path.

Fix, in `migrate_split_journal_mode()`:
- When no lines were stripped from a statement, use the statement verbatim
  (already correctly terminated by the `;` the top-level split found). Only
  re-join with newlines when comment/PRAGMA lines were actually removed.
- Extend the extraction to pull `PRAGMA foreign_keys = ...` (a new `$safety`
  list) and `PRAGMA busy_timeout`/`PRAGMA synchronous` (a new `$connection`
  list) out of the body as well, and apply them in `migrate_exec_script()` —
  `foreign_keys`/`busy_timeout`/`synchronous` before the transaction starts,
  `journal_mode` after it commits (unchanged behavior, now shared with
  `$connection` on both the PDO and CliSqlite paths).

Also reverted the stray duplicate `);` lines in
`migrations/20260925_arena_features.sql` back to the committed, correct DDL —
that change was a symptom-level workaround for bug #1 and is no longer needed.

## Result

`php tests/run.php` → **all 907 assertions pass** (previously 2 failed).
`bash tests/all.sh` (PHP + JS suites) → exit 0, "All suites passed."

## What's left to the builder / next step

The code fix is complete and verified. The remaining work in the requested
"fix + audit + deploy" scope is:

1. **Commit** the changes to `includes/migrate.php`,
   `migrations/20260925_arena_features.sql` (and the unrelated-but-already-
   in-progress `includes/cli_sqlite.php` note, `api/leaderboard.php`,
   `frontend/app/globals.css`, if they're intended to ship together — needs
   confirmation).
2. **Deploy** to the live Hostinger site, per `README.md` "Shared hosting
   (Hostinger, no shell, no KVM)": build a clean `database.db` locally with
   `php migrate.php`, upload the code + dotfiles, set `CHATAIOPS_SITE_URL` /
   `CHATAIOPS_ADMIN_PASSWORD`. This step needs a real target and credentials —
   nothing in the repo configures a git remote, FTP, or rsync, so it's a
   manual hPanel/FTP operation this environment can't perform on its own.
