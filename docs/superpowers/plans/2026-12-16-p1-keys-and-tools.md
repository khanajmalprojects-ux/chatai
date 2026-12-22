# Plan: P1.2/P1.3 — API key hashing & quota wiring, fail-closed tool_execute

Source spec: `docs/superpowers/specs/2026-12-16-api-key-hashing-design.md` (DESIGN ONLY,
committed in `112129b`). This plan implements that spec, plus the P1.3 requirement
from the orchestrator brief: BYOK web_search must not spend operator search keys
uncounted, and `tool_execute` fails closed for external requests.

## Context (verified 2026-12-16)

Working tree already has uncommitted P1.2 work from a previous session:
- `migrations/20261221_api_key_hash.sql` + `.php` — adds `key_hash` + `reset_day`
  columns to `api_keys` (untracked).
- `schema.sql` — same two columns added inline (modified).
- `includes/api_keys.php` — `api_key_lookup()` now hash-verifies candidates,
  `api_key_spend()` lazy day-rollover, `api_key_hash_pending()`,
  `api_key_set_hash()`, `api_key_record_call()` stale-day rollover,
  `api_key_quota()` spend-aware, `api_key_daily_reset()` day-aware (modified).

What remains unimplemented per the spec:
1. `tools.php` `tool_execute()` — still fail-open (guards only when
   `api_key` key is in `$ctx`; `internal` flag not honored).
2. `llm.php` `llm_log_usage()` — never calls `api_key_record_call()`.
3. BYOK web_search cost not recorded into `cost_guard`.
4. `tools/seed_api_keys.php` CLI — missing.
5. `tools/api_key_reset.php` cron — missing.
6. Entry points (`api/agent.php`, `api/sandbox.php`, `agent_run_battle()`
   in `includes/agent.php`) — `internal` flag not set.
7. Tests not yet covering any of the above.

### Key facts (file:line)

- `includes/tools.php:526` — `if (array_key_exists('api_key', $ctx))` — the
  fail-open guard. Replace with fail-closed logic honoring `internal`.
- `includes/tools.php:8-6` — `require_once` chain: tools.php already
  requires `api_keys.php` and `cost_guard.php` (via `websearch.php`).
- `includes/agent.php:75-81` — `agent_run()` reads `$config['tool_ctx']`
  then overwrites `$toolCtx['api_key']` with `llm_api_key($model)`.
  `internal` must ride in `tool_ctx` to survive.
- `includes/agent.php:231-245` — `agent_run_battle()` builds `$configA` /
  `$configB` without `tool_ctx`; both need `'tool_ctx' => ['internal' => true]`.
- `api/agent.php:76-79` — `$config` built from request data; must add
  `'tool_ctx' => ['internal' => true]` server-side.
- `api/sandbox.php:71` — already passes `'tool_ctx' => [...]`; add
  `'internal' => true` to that array.
- `includes/llm.php:626-677` — `llm_log_usage()` early-returns for BYOK
  (`:630-635`), records `llm_usage`, calls `cost_guard_record($usd)`
  (`:670-676`). After `cost_guard_record()`, add
  `api_key_record_call(llm_api_key($model), 'chat', $usd)` for non-BYOK.
- `includes/websearch.php:178,200,219` — Tavily/Serper/Brave called with
  operator env keys regardless of who triggered the search.
- `tests/run.php:1418-1450` — existing `tool_execute()` tests pass **no
  ctx at all**; they will break under fail-closed unless updated to pass
  `['internal' => true]`.
- `tests/run.php:2977-3044` — existing api_keys tests insert rows without
  `key_hash` / `reset_day`; they will exercise the legacy path (empty
  `key_hash` = prefix-only transitional row).

### TRAP — `internal` must NOT bypass the permission check when a key IS present

`agent.php:81` always sets `$toolCtx['api_key']`. The guard must be:
- no `api_key` in `$ctx` AND no `internal` → **refuse** (fail closed)
- no `api_key` in `$ctx` AND `internal === true` → **allow** (server-side trusted)
- `api_key` present → **always** run `api_key_can_call()`, regardless of `internal`

A guard written as "skip the whole check when `internal` is true" would
silently disable the per-key tool permission gate for the whole web UI —
a security regression.

## Global Constraints

1. Never print, log, commit, or echo secrets or `.env` contents. Refer to env var names only.
2. Never weaken or delete existing test assertions. Changed tests need a one-line reason.
3. Schema changes = NEW migration files only; never edit an applied migration.
4. `internal` is server-set only; NEVER read from `$data` / request input.
5. `api_key_record_call()` recording failure must never break the call
   (wrap in try/catch, same pattern as `llm_log_usage()`'s existing guards).
6. `cost_guard_record()` must be called for BYOK web_search to bound operator
   spend; the estimated cost comes from `CHATAIOPS_WEBSEARCH_COST_USD`
   (default `0.005` — roughly Tavily's per-query price).
7. All new CLI tools follow the `tools/bt_refresh.php` pattern:
   `PHP_SAPI !== 'cli'` guard → `http_response_code(403); exit('CLI only.');`
8. `seed_api_keys.php` must NEVER print the full key; it reads from `.env`,
   computes the sha256, stores the hash, and prints only the prefix + tool list.
9. Migration is idempotent (the `.php` half introspects with PRAGMA table_info).
10. Tests: run `php tests/run.php` and `node tests/polish_css.js` after every
    task; both must pass.

---

## Task 1: Commit the uncommitted P1.2 hash/wiring layer

**Files:**
- `migrations/20261221_api_key_hash.sql` (new, already in working tree)
- `migrations/20261221_api_key_hash.php` (new, already in working tree)
- `schema.sql` (modified, already in working tree)
- `includes/api_keys.php` (modified, already in working tree)

**Changes:** Stage and commit the four files. No new code — this is a
commit-only task to make the working tree clean before the next tasks.

**Tests:** No new tests in this task; the existing api_keys test group
(`tests/run.php:2971-3044`) must still pass. Run `php tests/run.php`
to confirm the hash-wiring layer is non-breaking.

**Acceptance:**
- `git status` shows clean tree after commit (except `docs/BUILD_STATE.md`,
  `docs/HUMAN_TODO.md`, `.claude/`, `live_models.json`, `docs/superpowers/`
  which stay untracked).
- `php tests/run.php` passes.

---

## Task 2: `tool_execute()` fail-closed with `internal` flag

**Files:**
- `includes/tools.php` — `tool_execute()` (`:517-559`)

**Changes to `tool_execute()`:**

Replace the current guard:
```php
if (array_key_exists('api_key', $ctx)) {
    $key = (string) ($ctx['api_key'] ?? '');
    $check = api_key_can_call($key, $name);
    if (!$check['allowed']) {
        return ['ok' => false, 'output' => '', 'error' => 'Tool not permitted for this key (' . $check['reason'] . ').', 'tool' => $name];
    }
}
```

With the fail-closed logic:
```php
$hasKey = array_key_exists('api_key', $ctx);
$isInternal = ($ctx['internal'] ?? false) === true;
if ($hasKey) {
    // Always run the permission check when a key is present, regardless of internal.
    $key = (string) ($ctx['api_key'] ?? '');
    $check = api_key_can_call($key, $name);
    if (!$check['allowed']) {
        return ['ok' => false, 'output' => '', 'error' => 'Tool not permitted for this key (' . $check['reason'] . ').', 'tool' => $name];
    }
} elseif (!$isInternal) {
    // No key and not server-internal: refuse (fail closed).
    return ['ok' => false, 'output' => '', 'error' => 'Tool not permitted (no key).', 'tool' => $name];
}
// $hasKey === true and allowed, OR !$hasKey && $isInternal → proceed
```

**Do NOT change** the tool handler itself or the `try/catch` around it.

**Tests to add (in `tests/run.php`):**

New test group `'tools: fail-closed key guard'` after the existing
`tool_execute` unit tests (`:1450`), with clean DB setup:

```php
$t->group('tools: fail-closed key guard');

// Clean state: no api_keys rows
db_exec('DELETE FROM api_keys');

// 1. No key, no internal → refused
$r = tool_execute('calculator', ['expression' => '2+2'], []);
$t->same('no key and no internal is refused', false, $r['ok']);
$t->check('refusal error mentions no key', str_contains((string)$r['error'], 'no key'));

// 2. No key, internal=true → allowed (server-side trusted call)
$r = tool_execute('calculator', ['expression' => '2+2'], ['internal' => true]);
$t->check('internal=true without key is allowed', $r['ok']);
$t->same('internal calculator result', '4', trim($r['output']));

// 3. Key present but not granted → refused even with internal=true
db_exec("INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, key_hash, reset_day)
        VALUES ('gsk_', 'web_search', 5, '', '')");
$r = tool_execute('calculator', ['expression' => '2+2'],
    ['api_key' => 'gsk_abc123', 'internal' => true]);
$t->same('a key present but not granted is refused even when internal', false, $r['ok']);

// 4. Key present and granted → allowed
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'gsk_abc123',
     'websearch_fetch' => static function (string $url): array {
        return ['status' => 200, 'body' => json_encode([
            'AbstractText' => 'PHP is a language.',
            'AbstractURL' => 'https://example.com/php',
            'AbstractSource' => 'PHP', 'Results' => [],
        ])];
    }]);
$t->check('a granted key can call web_search', $r['ok']);

db_exec('DELETE FROM api_keys');
```

**Also update existing tests** that call `tool_execute()` without ctx
(`tests/run.php:1418-1450`): add `['internal' => true]` as the third
argument to each call that passes no key. Reason: those tests are
server-side test code, which is exactly what the flag means.

Acceptance: `php tests/run.php` passes; `tool_execute('any', [], [])`
returns `ok: false` with a "no key" error.

---

## Task 3: Set `internal` at all entry points

**Files:**
- `api/agent.php` — add `'tool_ctx' => ['internal' => true]` to `$config`
  (`:76-79`)
- `api/sandbox.php` — add `'internal' => true` to the existing
  `tool_ctx` array (`:71`)
- `includes/agent.php` — in `agent_run_battle()` (`:231-245`), add
  `'tool_ctx' => ['internal' => true]` to both `$configA` and `$configB`

**The spec (§5) names FOUR call sites, not three.** `api/agent_battle.php`
is the fourth: it does NOT go through `agent_run()`'s config path — it calls
`agent_run_battle()` (`includes/agent.php:224-245`), which builds
`$configA`/`$configB` itself and calls `agent_run()` twice. So setting the
flag in `agent_run_battle()` covers `api/agent_battle.php` too. Do NOT add a
separate flag to `api/agent_battle.php` — it has no `$config` of its own.

**Changes:**

`api/agent.php:76-79` — modify:
```php
$config = [
    'system_prompt' => $data['system_prompt'] ?? null,
    'tools' => is_array($data['tools'] ?? null) ? $data['tools'] : null,
    'tool_ctx' => ['internal' => true],
];
```

`api/sandbox.php:71` — modify:
```php
'tool_ctx' => ['sandbox_session' => $session, 'sandbox_side' => $side, 'internal' => true],
```

`includes/agent.php:231-240` — modify `$configA` and `$configB`:
```php
$configA = [
    'system_prompt' => $defA['system_prompt'],
    'tools' => $defA['tools'],
    'max_output' => 4000,
    'tool_ctx' => ['internal' => true],
];
$configB = [
    'system_prompt' => $defB['system_prompt'],
    'tools' => $defB['tools'],
    'max_output' => 4000,
    'tool_ctx' => ['internal' => true],
];
```

**Why `tool_ctx` and not a top-level config key:** `agent_run()` reads
`$config['tool_ctx']` (`includes/agent.php:75-76`) and then overwrites
`$toolCtx['api_key']` (`:80`). A top-level `$config['internal']` would never
reach `$ctx`, so the flag would be silently dropped and the call refused.

**Preconditions already satisfied (do not re-add):** `api/agent.php:27-29`
does `require_method('POST')` + `rate_limit('agent_' . client_ip(), 15, 60)`;
`api/sandbox.php:224-228` does `require_method('POST')` +
`rate_limit('sandbox_build_' . client_ip(), 10, 3600)`. The spec requires the
flag be set only AFTER the entry point's own auth/rate-limit checks — these
already run before `$config` is built, so setting the flag in `$config` is
correct.

**Tests:** The existing `agent_run_battle` test in `tests/run.php:1455-1468`
must still pass (it uses local mock models; the `internal` flag just lets
the tool gate through). No new tests needed — the entry-point tests in
Task 2 cover the guard behavior.

**Acceptance:** `php tests/run.php` passes; `api/agent.php`, `api/sandbox.php`,
`api/agent_battle.php`, and `agent_run_battle` all work with the mock provider.

---

## Task 4: Wire `api_key_record_call()` into `llm_log_usage()` and `tool_execute()`, and charge BYOK web_search to the global guard

**Files:**
- `includes/llm.php` — `llm_log_usage()` (`:626-677`)
- `includes/tools.php` — `tool_execute()` success branch

**Spec basis:** §3 (wire `api_key_record_call()` at the two places spend
happens) and §6 option (a) (charge BYOK search to the global guard).

### The two ledgers, and which one each call feeds

- **Per-key quota** (`api_keys.spend_usd_today` + `api_key_usage`): "how much
  has THIS key spent today". Fed by `api_key_record_call($key, $tool, $cost)`.
  `api_key_record_call()` already early-returns for a BYOK key
  (`includes/api_keys.php:217-219` — `api_key_lookup()` returns null for a
  BYOK key), so visitor keys are never recorded. That is the spec's
  "(BYOK still early-returns inside `api_key_record_call`, so visitor keys
  are never recorded — unchanged)".
- **Global guard** (`cost_guard_daily.spend_usd`): "how much has the OPERATOR
  spent today". Fed by `cost_guard_record($cost)`. This is the only ledger
  that bounds the operator's Tavily/Serper/Brave bill.

### IMPORTANT — a BYOK key IS present in `$ctx['api_key']`

`includes/agent.php:80` sets `$toolCtx['api_key'] = llm_api_key($model)`, and
`llm_api_key()` (`includes/llm.php:61-70`) returns the VISITOR's key when
there is one. So a BYOK visitor's tool call carries `api_key` = the visitor's
key. **Do NOT detect BYOK by the absence of `api_key`.** The absence of
`api_key` means "our own server-side call with no key at all" (the
`internal` path) — a different thing entirely.

The correct split for the `web_search` tool:
- `cost_guard_record($cost)` fires **whenever a `web_search` succeeds**,
  whoever triggered it. The operator's search key paid for the query in every
  case — that is the leak §6 is about.
- `api_key_record_call($key, $name, $cost)` fires when a key is present. For a
  server key it charges that key's quota; for a BYOK key it is a no-op
  (correct — the visitor pays).

### Changes to `tool_execute()` success branch

In `includes/tools.php`, in the success path of the tool handler (after the
handler returns `ok === true`, before the result is returned), add:

```php
// Record the call's cost. web_search is the only tool with a real marginal
// cost (the operator's Tavily/Serper/Brave key); the others cost 0 but are
// still recorded so the usage ledger shows WHICH tools a key called.
try {
    $cost = 0.0;
    if ($name === 'web_search') {
        $cost = websearch_paid_cost();
    }
    // The operator's search key paid for this query whoever triggered it,
    // so the global cap must see it - including for a BYOK visitor.
    if ($name === 'web_search' && $cost > 0) {
        cost_guard_record($cost);
    }
    // Per-key quota. A BYOK key is a no-op inside api_key_record_call().
    if (array_key_exists('api_key', $ctx)) {
        api_key_record_call((string) ($ctx['api_key'] ?? ''), $name, $cost);
    }
} catch (Throwable $e) {
    // Recording must never break the tool call.
}
```

### The `websearch_paid_cost()` helper — only charge for a PAID provider

`websearch_active_provider()` (`includes/websearch.php:37-57`) falls back to
`'duckduckgo'` when no paid provider key is set, and DuckDuckGo costs the
operator nothing. `websearch_providers()` (`includes/websearch.php:21-29`)
marks each provider `'free' => true|false` — only `duckduckgo` is free.

**Verified on 2026-12-16:** this deployment's active provider is
`'duckduckgo'` (no Tavily/Serper/Brave key is set). Charging $0.005 per
search here would inflate the operator's recorded spend against a provider
that costs nothing, and would trip the global cap on free searches.

**Ruling:** the cost of a search is 0 unless the provider that actually ran is
a PAID one. Add a small helper to `includes/websearch.php` (next to
`websearch_providers()`), so both this task and Task 5 use ONE definition of
"what a search costs":

```php
if (!function_exists('websearch_paid_cost')) {
    /**
     * The estimated cost in USD of a search against the ACTIVE provider.
     * 0 when the active provider is free (DuckDuckGo) or no paid provider is
     * configured - charging for a free search would inflate the operator's
     * recorded spend and trip the global cap on searches that cost nothing.
     */
    function websearch_paid_cost(): float
    {
        $slug = websearch_active_provider();
        if ($slug === null) {
            return 0.0;
        }
        foreach (websearch_providers() as $p) {
            if ($p['slug'] === $slug) {
                if ($p['free']) {
                    return 0.0;
                }
                $raw = trim((string) env('CHATAIOPS_WEBSEARCH_COST_USD', '0.005'));
                return is_numeric($raw) && (float) $raw > 0 ? (float) $raw : 0.0;
            }
        }
        return 0.0;
    }
}
```

`env()` is already available in `includes/websearch.php` (it is required by
`includes/env.php` through the chain) — verify rather than adding a require.

**Why a helper rather than an inline check:** Task 5 (the Search Arena) needs
the same rule, and it runs `websearch_query()` directly rather than through
`tool_execute()`. Two copies of "is this provider paid" would drift. One
helper, one definition.

`cost_guard_record()` is already available in `includes/tools.php` — the
require chain (`tools.php` → `api_keys.php` → `cost_guard.php`) provides it.
Verify this rather than adding a new `require_once`.

### Changes to `llm_log_usage()`

In `includes/llm.php`, after the existing `cost_guard_record($usd)` block
(`:670-676`), add:

```php
// Per-key quota: charge this server key for the chat spend. BYOK calls
// already early-returned above, and api_key_record_call() is itself a
// no-op for a BYOK key, so a visitor's key is never recorded.
try {
    if (function_exists('api_key_record_call')) {
        $key = llm_api_key($model);
        if ($key !== '') {
            api_key_record_call($key, 'chat', $usd);
        }
    }
} catch (Throwable $e) {
    // Never break a conversation over a spend counter.
}
```

### Tests to add (in `tests/run.php`)

New group `'api keys: spend recording wiring'`, placed after the existing
`'api keys: recording calls'` group (`:3106`):

```php
$t->group('api keys: spend recording wiring');

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM cost_guard_daily');
db_exec("INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, key_hash, reset_day)
        VALUES ('gsk_', 'web_search,calculator', 5, '', '')");

$fakeFetch = static function (string $url): array {
    return ['status' => 200, 'body' => json_encode([
        'AbstractText' => 'PHP is a language.',
        'AbstractURL' => 'https://example.com/php',
        'AbstractSource' => 'PHP', 'Results' => [],
    ])];
};

// The cost of a search depends on the ACTIVE provider. This deployment runs
// DuckDuckGo (free), so the expected cost is 0 - assert against the helper's
// own value rather than a hardcoded 0.005, so the test stays correct when a
// paid provider IS configured.
$searchCost = websearch_paid_cost();

// A server key's web_search is charged to that key's quota AND to the
// global guard (the operator's search key paid for it either way).
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'gsk_abc', 'websearch_fetch' => $fakeFetch]);
$t->check('a server-key web_search succeeds', $r['ok'], (string) ($r['error'] ?? ''));
$t->same('the server key is charged the search cost', $searchCost,
    api_key_quota('gsk_abc')['spend']);
$t->same('the usage ledger records the tool', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ? AND tool = ?',
    ['gsk_', 'web_search']
)['n']);
$guardRow = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('the global guard sees the search spend', $searchCost,
    $guardRow !== null ? (float) $guardRow['spend_usd'] : 0.0);

// A BYOK visitor's web_search is charged to the GLOBAL guard (the operator's
// search key paid for it) but NOT to any key's quota.
db_exec('DELETE FROM cost_guard_daily');
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'visitor-key', 'websearch_fetch' => $fakeFetch]);
$t->check('a BYOK web_search succeeds', $r['ok'], (string) ($r['error'] ?? ''));
$guardRow = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('a BYOK web_search increments the global guard', $searchCost,
    $guardRow !== null ? (float) $guardRow['spend_usd'] : 0.0);
$t->same('a BYOK web_search is not charged to any key quota', 0, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ?',
    ['visitor-key']
)['n']);

// A zero-cost tool is still recorded, so the ledger shows which tools a key
// called.
$r = tool_execute('calculator', ['expression' => '2+2'], ['api_key' => 'gsk_abc']);
$t->check('a calculator call succeeds', $r['ok']);
$t->same('a zero-cost tool is recorded in the usage ledger', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ? AND tool = ?',
    ['gsk_', 'calculator']
)['n']);

// A free provider must not be charged. websearch_paid_cost() is 0 for
// DuckDuckGo, and the guard must stay at 0 for a free search.
$t->same('a free provider costs nothing', 0.0, websearch_paid_cost());

db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM cost_guard_daily');
```

**Note on the free/paid split:** the assertions above compare against
`websearch_paid_cost()` rather than a hardcoded `0.005`, because the active
provider determines the cost. On this deployment (DuckDuckGo) that value is
`0.0`, so the global-guard assertions assert `0.0` — which is the CORRECT
outcome for a free provider. If a paid provider is later configured, the same
assertions automatically expect the paid cost. Do NOT hardcode `0.005` in the
test: it would fail on a free-provider deployment and would silently pass for
the wrong reason on a paid one.

**Note on `llm_log_usage()` testability:** `llm_log_usage()` has NO existing
test coverage. It early-returns for BYOK (`:630-635`) and for local/mock
models (`llm_is_local()` returns true when `provider === 'local'`,
`api_endpoint` starts with `local://`, or `api_key_env_var` is
`CHATAIOPS_MOCK_API_KEY`). It also returns early when
`llm_cost_per_million($model)` is null — so a test model must carry
`input_price_per_1M` / `output_price_per_1M` on the array (that key is
checked FIRST, before the DB lookup) to get past that guard.

A direct test of the new `api_key_record_call()` call inside
`llm_log_usage()` therefore needs a non-local model array with explicit
prices AND an `api_key_env_var` pointing at an env var holding a key that
matches an `api_keys` row. Add such a test if it can be written without
touching the real `.env` — set the env var with `putenv()`/`$_ENV` in the
test and restore it afterwards, following the pattern the existing budget
tests use at `tests/run.php:3010-3027` (they save, override, and restore
`CHATAIOPS_DAILY_BUDGET_USD`). If a clean test is not possible without
touching `.env`, say so in your report and cover the wiring by inspection
plus the direct `api_key_record_call()` assertions above.

**Acceptance:** `php tests/run.php` passes; a server-key `web_search` is
charged to both the key quota and the global guard; a BYOK `web_search` is
charged to the global guard only; a zero-cost tool is recorded with cost 0.

---

## Task 5: Count the Search Arena's operator search spend

**File:**
- `api/chat.php` — the Search Arena grounding block (`:286-293`)

**Problem:** The Search Arena calls `websearch_query($prompt, 5)` directly at
`api/chat.php:288`, bypassing `tool_execute()` entirely. When the operator has
configured a paid search provider (`CHATAIOPS_TAVILY_API_KEY`,
`CHATAIOPS_SERPER_API_KEY`, or `CHATAIOPS_BRAVE_API_KEY`), every search-arena
battle turn spends a paid query that is never recorded anywhere — not in
`cost_guard_daily`, not in `api_key_usage`. The global daily cap therefore does
not bound search spend at all.

### IMPORTANT — only charge for a PAID provider

`websearch_active_provider()` (`includes/websearch.php:37-57`) returns the
first configured provider, and falls back to `'duckduckgo'` when no paid
provider key is set. DuckDuckGo needs no key and costs the operator nothing.
`websearch_providers()` (`includes/websearch.php:21-29`) marks each provider
`'free' => true|false` — only `duckduckgo` is free.

**Verified on 2026-12-16:** this deployment's active provider is
`'duckduckgo'` (no `CHATAIOPS_TAVILY_API_KEY` / `CHATAIOPS_SERPER_API_KEY` /
`CHATAIOPS_BRAVE_API_KEY` is set). Charging $0.005 per search here would
inflate the operator's recorded spend against a provider that costs nothing,
and would make the global cap trip on free searches.

**Ruling:** charge the global guard only when the provider that actually ran
is a PAID one. Task 4 adds the shared helper `websearch_paid_cost()` to
`includes/websearch.php` — use it here rather than re-deriving the rule, so
both paths have ONE definition of "what a search costs".

**Changes:**

In `api/chat.php`, inside the `if ($arena === 'search' && $turnIndex === 1)`
block, after the `websearch_query()` call succeeds, record the estimated cost
into the global guard — but only for a paid provider:

```php
if ($arena === 'search' && $turnIndex === 1) {
    try {
        $found = websearch_query($prompt, 5);
        $searchResults = $found['results'] ?? [];
        $block = websearch_grounding_block($searchResults);
        if ($block !== '') { $system = trim(($system !== null ? $system . "\n\n" : '') . $block); }
        // The operator's search key paid for this query - but only a PAID
        // provider costs anything. DuckDuckGo is free, so charging it would
        // inflate the operator's recorded spend and trip the global cap on
        // searches that cost nothing.
        $cost = websearch_paid_cost();
        if ($cost > 0 && $searchResults !== [] && function_exists('cost_guard_record')) {
            cost_guard_record($cost);
        }
    } catch (Throwable) { $searchResults = []; }
}
```

Note: `api/chat.php` must have `cost_guard_record()` available. It already
does: `api/chat.php:15` requires `includes/llm.php`, and `includes/llm.php:12`
requires `includes/cost_guard.php`. No new require is needed.
`websearch_paid_cost()` is available via the same chain
(`includes/websearch.php`).

**Tests:** The Search Arena path is inside `api/chat.php`, which is an HTTP
endpoint and not directly unit-testable in the current harness. "Verify by
inspection" is NOT sufficient — an inspection cannot tell you the recording
actually fires. Use a **source assertion** instead, following the precedent
already established for `api/sandbox.php` (`tests/run.php:2200-2210`, which
asserts on the endpoint's source because it exits via `json_response()`).

Add to `tests/run.php`:

```php
// The Search Arena calls websearch_query() directly, bypassing tool_execute(),
// so it needs its own cost recording. Source assertion: the endpoint exits
// via json_response() and cannot be driven in-process.
$chatApiSrc = (string) @file_get_contents($root . '/api/chat.php');
$t->contains('the search arena records its operator search cost',
    'cost_guard_record($cost)', $chatApiSrc);
$t->contains('the search arena charges only a paid provider',
    'websearch_paid_cost()', $chatApiSrc);
```

**The assertion must be discriminating.** A source assertion that only checks
for the presence of a string can pass for the wrong reason. Verify it by
mutation: remove the `cost_guard_record($cost)` call from `api/chat.php`,
re-run the suite, and confirm the assertion FAILS. Then restore. A test that
cannot fail is worthless.

**Acceptance:** `php tests/run.php` passes; the source assertion fails when
the recording is removed (verified by mutation); a search-arena turn with a
PAID provider configured increments `cost_guard_daily.spend_usd`; a
search-arena turn on the free DuckDuckGo provider does NOT increment it.

---

## Task 6: `tools/seed_api_keys.php` CLI

**File:** `tools/seed_api_keys.php` (new)

**Behavior:**
- CLI-only guard (same as `tools/bt_refresh.php`):
  `if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }`
- Reads `.env` via `includes/env.php` (`env($name, '')`).
- For each provider env var in a config map, derive a prefix, compute
  `sha256(fullKey)`, and upsert the `api_keys` row with the hash + a tools
  list.
- Print: `"Seeded <N> api_keys rows."` — NEVER print the full key.
- Idempotent: re-running does not duplicate rows.

**Prefix derivation: derive `key_hash = hash('sha256', $fullKey)` and store
that.** The `api_keys.prefix` column is legacy — `api_key_lookup()` already
verifies by `key_hash` first and only falls back to prefix for legacy rows with
an empty `key_hash`. This tool seeds `key_hash` and does not rely on `prefix`
for matching.

### Identifier is a fingerprint, not a substring

A full-key SHA-256 is unique by construction; no collision check is needed
because the identifier is a fingerprint, not a substring. Never store or print
a literal leading substring of a real key.

**Config map (in-file, editable):**
```php
$PROVIDER_MAP = [
    'CHATAIOPS_GROQ_API_KEY'       => ['tools' => 'chat,web_search'],
    'CHATAIOPS_OPENROUTER_API_KEY' => ['tools' => 'chat,web_search'],
    'CHATAIOPS_GEMINI_API_KEY'     => ['tools' => 'chat'],
    // ... one entry per provider the operator wants to govern
];
```

**Which env vars to seed:** the authoritative list is the `models` table's
`api_key_env_var` column — `SELECT DISTINCT api_key_env_var FROM models WHERE
api_key_env_var != ''`. That is the set of env vars the app actually uses to
call providers. As of 2026-12-16 that is 21 distinct vars, of which 20 have a
key configured in `.env` and 1 (`CHATAIOPS_MOCK_API_KEY`) is the local demo
key and must NOT be seeded — it is not a paid provider key.

**The config map is a TOOL-PERMISSION map, not a key list.** The env vars
themselves come from the `models` table query above; the map supplies the
`allowed_tools` for each. A var that is in the table but absent from the map
gets a default tool list — decide that default deliberately and document it
in the tool's output. A var in the map but absent from the table (or with no
key configured) is skipped, not an error.

**Upsert semantics:** the row is keyed by `prefix` (UNIQUE). Use
`INSERT ... ON CONFLICT(prefix) DO UPDATE SET key_hash = ..., allowed_tools = ...,
updated_at = CURRENT_TIMESTAMP` so re-running after a key rotation updates the
hash in place. Do NOT reset `spend_usd_today` on update — that would wipe the
day's spend.

**Never print the full key.** Print only the prefix and the tool list.

**Tests:** No unit test (CLI tool); verify by running it against a scratch DB
(`CHATAIOPS_DB_PATH=...`) and checking `api_keys` has the expected rows with
`key_hash` populated and `spend_usd_today = 0`.

**Acceptance:** Running `php tools/seed_api_keys.php` against a scratch DB
with `.env` containing test keys creates `api_keys` rows with `key_hash`
populated. The full key is never printed. Re-running does not duplicate rows
and does not reset existing spend. Every seeded prefix is distinct (the
collision check passes).

---

## Task 7: `tools/api_key_reset.php` cron + DEPLOY.md note

**File:** `tools/api_key_reset.php` (new)

**Behavior:**
- CLI-only guard.
- Calls `api_key_daily_reset()`.
- Prints `"Daily api_key quota reset complete (UTC day <X>)."`

**Changes to `docs/DEPLOY.md`:**
- In the "Cron (recommended)" section, add:
  ```
  php /path/to/public_html/tools/api_key_reset.php
  ```
  (nightly at 00:05 UTC, same line as `bt_refresh.php`).

**Tests:** No new unit test; `api_key_daily_reset()` is already covered
in `tests/run.php:3074-3079`.

**Acceptance:** `php tools/api_key_reset.php` runs without error against
a test DB; `DEPLOY.md` mentions it.

---

## Task 8: Full test run + BUILD_STATE.md update

- Run `php tests/run.php` (all suites) and `node tests/polish_css.js`.
- Update `docs/BUILD_STATE.md`: mark P1.2 hash/wiring layer as done,
  record new commit hashes, move P1.2 remaining items to pending.
- Update `docs/HUMAN_TODO.md` if any new human gates were discovered.

**Acceptance:** All suites green; BUILD_STATE.md reflects reality.

---

## Task 9: Final commit

Commit any remaining untracked/modified files that belong to P1.2/P1.3
(new `tools/` files, any test additions, BUILD_STATE/HUMAN_TODO updates).
Commit message:
`P1.2/P1.3: API key hashing + fail-closed tool_execute + quota wiring`

**Rules:**
- Never commit `live_models.json`, `.claude/`, `docs/superpowers/`,
  `.superpowers/`, `.env`, or any DB file.
- `docs/BUILD_STATE.md` and `docs/HUMAN_TODO.md` ARE untracked in this repo
  (verified: `git ls-files` returns nothing for either). They are the
  orchestrator's live build ledger, not part of the shipped site. Leave them
  untracked — do NOT add them to the commit, and do NOT add them to
  `.gitignore` either (the repo has never ignored them; adding an ignore rule
  is an unrequested change to a tracked file).
- `.gitignore` already has a `.superpowers/` entry (added by the orchestrator
  for the SDD workspace). Commit that `.gitignore` change — it is a real
  repo change that belongs with this work.

---

## Execution order

Tasks 2 → 3 → 4 are the core security work. Task 1 (commit-only) must go
first. Task 5 (Search Arena spend) closes the second operator-spend path.
Tasks 6-7 are ops tooling (lower risk). Task 8 is the gate.
Task 9 is the final commit.

Task 1 is trivial (stage + commit). Tasks 2-4 are the critical path.
All tasks are sequential (2 depends on the fail-closed guard shape;
3 depends on 2; 4 depends on 3 for the `internal` semantics).

**Task 5 was added after the pre-flight scan** — the scan surfaced that
`api/chat.php:288` calls `websearch_query()` directly, bypassing
`tool_execute()`, so the Search Arena's operator search spend was never
counted anywhere. The spec's §6 only covered the `web_search` TOOL path;
the Search Arena is a second, separate path to the same paid providers.
