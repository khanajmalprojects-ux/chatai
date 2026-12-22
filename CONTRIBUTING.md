# Contributing to chataiopensource

Thank you for considering a contribution! This is a self-hosted, LMArena-style
open-source model comparison app built with PHP 8+, vanilla JS, and CSS — no
build step, no Composer, no npm.

## How to contribute

1. **Fork the repo** (or clone it locally — there is no remote yet, so you may
   need to add one).
2. **Create a branch** for your change.
3. **Make your change** following the rules below.
4. **Run the test suite** and confirm everything passes.
5. **Open a pull request** (or send a patch) with a clear description.

## Development rules (always follow)

1. **Zero build steps** for the main app. Pure PHP + Vanilla JS + CSS. No
   npm/Composer/webpack in the PHP app. (`frontend/` is a separate Next.js tree.)
2. **PHP 8+.** Strict typing where appropriate; use `json_response()` /
   `json_error()`; declare helper functions **before** the first response call
   (response helpers call `exit`; PHP does not hoist conditionally declared
   functions).
3. **Environment:** secrets in `.env` (copy `.env.example`). Never commit API
   keys. Real environment variables win over `.env`.
4. **Routing/protection:** `.htaccess` and `router.php` must block
   `includes/`, `migrations/`, `tests/`, `tools/`, `storage/`, `docs/`,
   `scripts/`, `backups/`, `frontend/`, `browser_shots/`, dotfiles,
   dot-directories (except `.well-known`), `database.db*`, `*.sql`, `*.conf`,
   archives, `.env`, and lookalike backups. Keep both in sync;
   `router_decide()` is pure and tested.
5. **State-changing APIs:** call `require_proxy()` (when
   `CHATAIOPS_PROXY_SECRET` is set), validate input, rate-limit where
   applicable, use prepared statements only (no string interpolation into SQL).
   Admin panel was retired; admin CLI tools live in `tools/`.
6. **DB:** use `includes/db.php` helpers (`db_exec`, `db_row`, `db_all`) so
   both `pdo_sqlite` and `CliSqlite` work. For a health probe use `db()` inside
   `try/catch` (not `get_db()`, which exits with its own 500). Schema changes =
   new migration file, applied via `migrate.php`.
7. **Tests:** run `php tests/run.php` and `node tests/polish_css.js` after
   changes; for deploy checks also run `php tests/smoke.php` and
   `bash tests/all.sh`. Pages return 200, APIs return JSON; both mock
   (`local://mock`) and live modes must work.
8. **Don't break pinned tests.** `tests/polish_css.js` pins CSS structure; do
   not edit tests to make work pass — work with the layers instead.
9. **Never print PHP errors to users.** `includes/env.php` sets
   `display_errors=0` unless `CHATAIOPS_DEBUG=1`; errors go to the server error
   log.
10. **SQL must use prepared statements.** Never interpolate user-supplied or
    provider-supplied values directly into SQL strings.

## Running the tests

```bash
# PHP regression suite (940 assertions)
php tests/run.php

# CSS/design checks (35 assertions)
node tests/polish_css.js

# HTTP smoke test (59 URLs)
php tests/smoke.php

# Everything at once
bash tests/all.sh
```

## Schema changes

Never edit `schema.sql` directly for a change. Instead:

1. Create a new dated migration in `migrations/` (e.g.
   `migrations/20261223_my_change.sql` + optional `.php` half).
2. Run `php migrate.php` to apply it.
3. Verify with `php migrate.php --status` (expect 0 pending).

## Security

- Do not commit `.env`, `database.db`, or any provider keys.
- `uploads/` is gitignored except `.htaccess`; never deploy user uploads.
- `backups/` must stay outside the web root.
- `docs/`, `tests/`, `scripts/`, `tools/`, `includes/`, `migrations/` must all
  return 403/404 over HTTP.

## License

MIT. See `LICENSE`.
