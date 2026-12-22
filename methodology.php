<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Methodology — chataiopensource.com',
    'How chataiopensource.com ranks AI models: Elo ratings, Bradley-Terry pair probabilities, bootstrap confidence intervals, and the blind battle loop.',
    'page-battle',
    ['assets/app.js'],
    'methodology',
    '',
    true
);
?>
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "FAQPage",
  "mainEntity": [
    {
      "@type": "Question",
      "name": "How are models ranked?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Models are ranked with Elo ratings (K=32, starting rating 1000, floor 100) updated after every blind battle vote. Bradley-Terry pair probabilities are computed from the Elo ratings, and 95% bootstrap confidence intervals are shown on the leaderboard."
      }
    },
    {
      "@type": "Question",
      "name": "What is a blind battle?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Two anonymous models answer the same prompt side by side. You vote for the better response without knowing which model produced it. Identities are revealed only after you vote."
      }
    },
    {
      "@type": "Question",
      "name": "Are votes public?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Votes are anonymous. Your IP is hashed and used only for rate limiting and vote integrity controls (per-IP daily cap and repeat-pair throttle). No voter identity is stored."
      }
    }
  ]
}
</script>
<?php
arena_sidebar('about');
?>
            <main class="page-content methodology-page" id="main-content">
                <div class="page-width narrow">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-chart"></use></svg>Methodology</p>
                        <h1 id="methodology-title">How Models Are Ranked</h1>
                        <p id="methodology-subtitle">The chataiopensource.com arena uses Elo ratings, Bradley-Terry probabilities, and bootstrap confidence intervals to rank AI models fairly.</p>
                    </header>

                    <section class="methodology-section" aria-label="Elo ratings">
                        <h2>1. Elo Ratings</h2>
                        <p>Every model starts at <strong>1000 Elo</strong>. After each blind battle, the winner gains points and the loser loses points, using <strong>K=32</strong>. Ratings have a floor of 100, so no model can drop below it.</p>
                        <p>The expected score for model A against model B is:</p>
                        <p class="formula">E_A = 1 / (1 + 10^((R_B − R_A) / 400))</p>
                        <p>After the battle, each model's rating updates by K × (actual − expected). A win against a higher-rated model gains more points than a win against a lower-rated one.</p>
                    </section>

                    <section class="methodology-section" aria-label="Bradley-Terry">
                        <h2>2. Bradley-Terry Pair Probabilities</h2>
                        <p>Bradley-Terry converts Elo ratings into win probabilities for any pair of models. The probability that model A beats model B is the same logistic formula as the Elo expected score above. These probabilities are refreshed in the background (via <code>tools/bt_refresh.php</code>) so leaderboard pages load quickly.</p>
                    </section>

                    <section class="methodology-section" aria-label="Confidence intervals">
                        <h2>3. Bootstrap Confidence Intervals</h2>
                        <p>Each leaderboard rating comes with a <strong>95% bootstrap confidence interval</strong>. The system resamples the vote history 200 times, recomputes Elo each time, and reports the 2.5th and 97.5th percentiles. This shows how certain we are about each model's true strength.</p>
                    </section>

                    <section class="methodology-section" aria-label="Vote integrity">
                        <h2>4. Vote Integrity</h2>
                        <p>To prevent ballot stuffing, each IP has a <strong>daily vote cap</strong> (default 50 votes/day) and a <strong>repeat-pair throttle</strong> (24 hours before voting on the same model pair again). IPs are hashed with a per-site salt before storage, so no raw IP is ever recorded.</p>
                    </section>

                    <section class="methodology-section" aria-label="Pricing">
                        <h2>5. Pricing and Value</h2>
                        <p>Model pricing is fail-closed: a NULL price means unknown, never free. Value score is Elo rating divided by blended cost per 1M tokens (input + output). A higher score means more capability per dollar.</p>
                    </section>
                </div>
            </main>
<?php
arena_foot();
