# Launch copy — Hacker News & r/LocalLLaMA

Ready-to-paste posts for announcing **chataiopensource** (the open-source, anonymous LLM arena) and softly surfacing the support / managed-install offer.

> Before posting: replace `<REPO_URL>` with the real public repository URL (e.g. the GitHub repo). Every other link in these drafts points to the live site (`support.php`, `leaderboard.php`, `index.php`) and is a real, working URL.

---

## 1. Hacker News — "Show HN"

**Title (≤80 chars):**
`Show HN: chataiopensource — an open-source, anonymous LLM arena you can self-host`

**Body:**

I built an open-source arena where you battle two LLMs side-by-side — **blind**, so you never see which model is which until after you've voted. Then it reveals the models and updates an Elo + Bradley-Terry leaderboard.

The point of the blind format is that it kills brand bias. You judge the answer, not the name on the label. Both models get the same prompt, the same temperature, no cherry-picking.

What it is:

- **10 arenas** — text, code, web dev, vision, search, document, image generation, image edit, video, and a copilot mode. Each has its own leaderboard.
- **Self-hostable** — pure PHP 8 + SQLite, vanilla JS/CSS, zero build step. No npm, no Composer, no framework. Clone it, point it at a database, done.
- **Free-tier models by default** — ships with a pool of cost-$0 models (OpenRouter `:free`, Groq free, Gemini free tier) plus a `local://mock` mode so you can run the whole thing without spending a cent.
- **A hard spend guard** — there's a daily budget knob; set it to `0` and the app refuses paid calls outright. It never silently spends on your behalf.

It's free and open source. You can donate $1 to thank the developer and get 30 days of unlimited AI (web chats plus an OpenAI-compatible API proxy at `/v1/chat/completions`), and the support page also has a managed-install option — that's how I'd like to keep the project free to use.

- Site: https://chataiopensource.com/index.php
- Leaderboard: https://chataiopensource.com/leaderboard.php
- Support / managed install: https://chataiopensource.com/support.php
- Source: <REPO_URL>

---

## 2. r/LocalLLaMA

**Title:**
`I built an open-source, anonymous LLM arena you can self-host — blind battles, Elo ratings`

**Body:**

A few weeks ago I started scratching my own itch: I wanted to compare models without my own biases getting in the way. So I built an arena where you battle two models side-by-side **blind** — you see the answers but not the names — vote, then the models are revealed and the rating updates.

The methodology is the part I'm most proud of:

- **Blind by design** — the model identities are hidden until after you vote, so brand preference can't nudge the result.
- **Elo (K=32) + Bradley-Terry pair probabilities** for the leaderboard, with bootstrap confidence intervals so you can see how uncertain a rating actually is.
- **"Both are bad" votes count as a tie** — they're recorded, not discarded, and the elo math handles it.

It's fully self-hostable: PHP 8 + SQLite, vanilla JS/CSS, **zero build step**. No node, no composer, no framework. Clone, init the DB, run. It ships with a pool of free-tier models (OpenRouter `:free`, Groq free, Gemini free tier) and a `local://mock` mode, so you can run the entire thing for $0.

I also added a hard spend guard — a daily budget knob, and if you set it to `0` the app flat-out refuses paid calls. No surprise bills when you forget it's running.

There are 10 arenas: text, code, web dev, vision, search, document, image generation, image edit, video, and a copilot mode, each ranked separately.

If you want unlimited chats or an OpenAI-compatible API endpoint without running anything yourself, the support page has a $1 donation that comes with 30 days of unlimited AI, including unlimited proxy requests. If you hate fiddling with self-hosting (or want help wiring up your own provider keys), there's also a managed-install + priority-support option. The project itself stays free and open source either way.

- Site: https://chataiopensource.com/index.php
- Leaderboard: https://chataiopensource.com/leaderboard.php
- Support / managed install: https://chataiopensource.com/support.php
- Source: <REPO_URL>

Happy to answer questions about the ranking math, the schema, or anything else.
