#!/usr/bin/env bash
# chataiopensource - run every test suite.
#
#   tests/all.sh
#
# tests/run.php is the server-side suite and is required. The JS suites cover the
# client modules and are skipped when node is not installed, since they are the
# only part of the project that needs a JS runtime.
#
#   style-control  the composer module
#   feedback       the post-vote feedback panel
#   leaderboard    the leaderboard render, against a bundled API fixture
#   direct         the Max / router path in Direct Chat
#   vote-gate      whether a half-empty battle turn is allowed to be voted on
#   admin-health   the provider health panel, including escaping of provider text
#   polish-css     the vibgyor stylesheet: wiring, motion gating, and that it does not
#                 style classes the rest of the project has renamed away
#   responsive     the viewport stylesheet: floor, touch targets, hover on touch,
#                 short landscape, and the same dead-selector guard
#
# The first four are harnesses rather than .test.js files: they execute the real
# client module against a DOM stub and a fixture, which is the only way to catch
# the failure modes that matter there (a ReferenceError, or a guard that reads
# state the page never set). `node --check` only parses.
#
# polish_css is static: there is no browser in CI, so it reads assets/polish.css
# and includes/shell.php and asserts the properties that a decorative sheet can
# silently lose. Its dead-selector check is the reason it is worth running at all.
#
# The PHP side is split too, because one file could not hold it:
#   run.php            everything that does not touch the network
#   probe_reasoning.php  response extraction from reasoning models
#   fallback.php         provider failure, cooldown and model substitution
#
# probe_reasoning and fallback are skipped when the sqlite3 CLI is absent, since
# they build a throwaway database with it.
set -u

cd "$(dirname "$0")/.." || exit 1

status=0

echo "=============================================================="
echo " PHP suite"
echo "=============================================================="
if ! php tests/run.php; then
    status=1
fi

# These two build their own throwaway database, so they need the sqlite3 CLI.
# They are skipped rather than failed: a host without the CLI still needs the
# main suite to run, and silently reporting a green run for a skipped suite
# would be worse than saying so.
if command -v sqlite3 >/dev/null 2>&1; then
    for suite in probe_reasoning fallback; do
        echo
        echo "=============================================================="
        echo " PHP suite: ${suite}"
        echo "=============================================================="
        if ! php "tests/${suite}.php"; then
            status=1
        fi
    done
else
    echo
    echo "sqlite3 CLI not installed - skipping the reasoning and fallback suites"
fi

if command -v node >/dev/null 2>&1; then
    echo
    echo "=============================================================="
    echo " JS suites"
    echo "=============================================================="
    for suite in style-control feedback; do
        if ! node "tests/${suite}.test.js"; then
            status=1
        fi
        echo
    done
    # Not .test.js files: harnesses that run the real script against a DOM stub,
    # so they take their arguments differently.
    for harness in leaderboard_dom direct_dom vote_gate_dom admin_health_dom polish_css responsive_css stream_dom practice_smoke sandbox_smoke threads_smoke reveal_facts_smoke seo_smoke rewards_smoke monetize_smoke notify_smoke code_blocks_smoke; do
        if ! node "tests/${harness}.js"; then
            status=1
        fi
        echo
    done
else
    echo
    echo "node not installed - skipping the JS suites"
fi

echo
if [ "$status" -eq 0 ]; then
    echo "All suites passed."
else
    echo "One or more suites FAILED."
fi
exit "$status"
