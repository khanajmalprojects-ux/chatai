-- chataiopensource migration: 20260926_style_control.sql
--
-- Adds the per-battle style controls that LMArena exposes in its composer (a
-- temperature dial and a custom system prompt) and the post-vote "why did you
-- pick that one?" feedback that LMArena shows after a vote.
--
-- Apply with the runner rather than piping this into sqlite3 directly, so the
-- matching .php half runs too and the migration is recorded as applied:
--
--   php migrate.php
--
-- Both halves are idempotent, so a partially applied migration is simply
-- re-run. `votes.style_preset` / `votes.style_prompt` are added by the .php half
-- (SQLite has no ADD COLUMN IF NOT EXISTS); everything below is guarded inline.
--
-- Back up database.db first. A fresh install already has the new columns in
-- schema.sql, so this file only does work on databases created before it.

PRAGMA foreign_keys = ON;

-- ------------------------------------------------------------------ style presets
-- Named starting points for the composer. `prompt` is prepended to the user's
-- own system prompt when the client sends `style_preset` without an explicit
-- `style_prompt`.
CREATE TABLE IF NOT EXISTS style_presets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    prompt TEXT NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 100
);

INSERT OR IGNORE INTO style_presets (slug, label, prompt, sort_order) VALUES
    ('default',   'Default',   '', 1),
    ('concise',   'Concise',   'Answer as briefly as possible. Skip preamble, filler and summaries. Give only the substance.', 10),
    ('detailed',  'Detailed',  'Be thorough. Show your reasoning, call out edge cases, and state assumptions explicitly.', 20),
    ('step_by_step', 'Step by step', 'Work through the problem in numbered steps, showing each intermediate result before giving the final answer.', 30),
    ('creative',  'Creative',  'Answer with imagination. Prefer an original angle, vivid concrete detail and a memorable opening line over the safest phrasing.', 40),
    ('formal',    'Formal',    'Write in a precise, professional register. Avoid contractions, slang and rhetorical questions.', 50),
    ('eli5',      'ELI5',      'Explain to a curious twelve-year-old. Use everyday words, one concrete analogy, and no jargon without defining it.', 60),
    ('critic',    'Critic',    'Answer, then critique your own answer: name the weakest claim, the likeliest error, and what you would verify.', 70);

-- ------------------------------------------------------------------ vote reasons
-- Why the user picked a side. `applies_to` says which reasons make sense for
-- which outcome: reasons about "the winner" for a normal vote, reasons about
-- "either" for a tie, and reasons about "both" for a both-bad vote. Ratings are
-- never affected by anything recorded here; it only enriches the dataset.
CREATE TABLE IF NOT EXISTS vote_reasons (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    label TEXT NOT NULL,
    applies_to TEXT NOT NULL DEFAULT 'winner' CHECK (applies_to IN ('winner', 'either', 'both')),
    sort_order INTEGER NOT NULL DEFAULT 100
);

INSERT OR IGNORE INTO vote_reasons (slug, label, applies_to, sort_order) VALUES
    -- why the winner was better
    ('more_coherent',    'More coherent',          'winner', 10),
    ('more_helpful',     'More helpful',           'winner', 20),
    ('more_creative',    'More creative',          'winner', 30),
    ('more_accurate',    'More accurate',          'winner', 40),
    ('better_coding',    'Better code',            'winner', 50),
    ('shorter_better',   'Shorter and just as good','winner', 60),
    ('followed_instructions', 'Followed the prompt better', 'winner', 70),
    ('less_hallucinated','Fewer made-up facts',    'winner', 80),
    -- shared
    ('tie_reason',       'Genuinely equivalent',   'either', 90),
    ('style_preference', 'Just a style preference','either', 100),
    ('language_match',   'Better in my language',  'either', 110),
    ('hard_to_compare',  'Too similar to call',    'either', 120),
    -- why both were bad
    ('refused',          'Refused or deflected',   'both', 130),
    ('truncated',        'Cut off / incomplete',   'both', 140),
    ('nonsense',         'Nonsense or looping',    'both', 150),
    ('wrong_task',       'Did not do what I asked','both', 160),
    ('unsafe',           'Unsafe content',         'both', 170);

-- ------------------------------------------------------------------ feedback
-- One row per (vote, reason). UNIQUE makes a repeated submission idempotent, so
-- the client can retry a failed POST without creating duplicate rows.
CREATE TABLE IF NOT EXISTS vote_feedback (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    vote_id INTEGER NOT NULL,
    reason_slug TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (vote_id, reason_slug),
    FOREIGN KEY (vote_id) REFERENCES votes(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_feedback_vote ON vote_feedback(vote_id);
CREATE INDEX IF NOT EXISTS idx_feedback_reason ON vote_feedback(reason_slug);

