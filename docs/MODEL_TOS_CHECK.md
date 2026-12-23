# Model Terms-of-Service Checklist

Human gate for identifying and disabling models whose Terms of Service forbid
public display of model outputs (e.g. outputs used in leaderboards, battle
replays, or public comparison pages).

## Process

1. **Inventory** — list every model in `models` with its provider and ToS URL.
2. **Review** — for each model, check the provider's ToS for clauses that
   prohibit:
   - Public display or redistribution of model outputs.
   - Use of outputs to train or evaluate competing models.
   - Benchmarking / leaderboard publication without prior written consent.
3. **Decide** — mark the model as `active = 0` (or remove from `fetch_ready_models()`)
   if its ToS forbids public display of outputs.
4. **Record** — note the decision, the ToS clause, and the review date below.
5. **Re-review** — re-check on provider ToS changes or at least quarterly.

## Model decisions

| Model | Provider | ToS URL | Public display allowed? | Decision | Reviewed | Notes |
|-------|----------|---------|------------------------|----------|----------|-------|
| — | — | — | — | — | — | — |

## Related

- `includes/db.php` — `model_can_fight()` filters models per arena.
- `api/chat.php` — `fetch_ready_models_for_arena()` returns the ready pool.
- `tools/model_health.php` — cron job that reports degraded/removed models.
