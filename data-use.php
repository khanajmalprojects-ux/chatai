<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Data Use — chataiopensource.com',
    'How chataiopensource.com uses your prompts, votes, and model responses. No personal data is sold; votes are anonymous and IPs are hashed.',
    'page-battle',
    ['assets/app.js'],
    'data-use',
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
      "name": "Are my prompts stored?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Prompts and model responses are stored to enable battle history, follow-up turns, and the leaderboard. They are associated with a battle, not with your identity. No email or name is required to battle."
      }
    },
    {
      "@type": "Question",
      "name": "Is my IP stored?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Your IP is hashed with SHA-256 and a per-site salt before storage. The hash is used only for rate limiting and vote integrity controls (per-IP daily cap and repeat-pair throttle). No raw IP is ever recorded."
      }
    },
    {
      "@type": "Question",
      "name": "Is data sold?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "No. Battle data, votes, and model responses are never sold or shared with third parties. Aggregated, anonymized statistics (Elo ratings, battle counts) are public on the leaderboard."
      }
    }
  ]
}
</script>
<?php
arena_sidebar('about');
?>
            <main class="page-content data-use-page" id="main-content">
                <div class="page-width narrow">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-info"></use></svg>Data Use</p>
                        <h1 id="data-use-title">How Your Data Is Used</h1>
                        <p id="data-use-subtitle">chataiopensource.com stores battle data to run the arena, but never sells it and never ties it to your identity.</p>
                    </header>

                    <section class="data-use-section" aria-label="What is stored">
                        <h2>1. What Is Stored</h2>
                        <ul>
                            <li><strong>Prompts and model responses</strong> — stored per battle turn so you can review history and continue conversations.</li>
                            <li><strong>Votes</strong> — your preference (model A, model B, tie, both bad) is recorded with the battle. Votes are anonymous.</li>
                            <li><strong>Hashed IP</strong> — your IP is hashed with SHA-256 and a per-site salt. Used only for rate limiting and vote integrity.</li>
                            <li><strong>Access codes</strong> — if you redeem a code, the code status and activation timestamp are bound to your hashed IP (or account, if signed in).</li>
                        </ul>
                    </section>

                    <section class="data-use-section" aria-label="What is not stored">
                        <h2>2. What Is Not Stored</h2>
                        <ul>
                            <li>No raw IP addresses.</li>
                            <li>No email, name, or other personal identifier (unless you optionally register an account).</li>
                            <li>No payment card details (Razorpay handles payments; the site only sees an order ID).</li>
                        </ul>
                    </section>

                    <section class="data-use-section" aria-label="How data is used">
                        <h2>3. How Data Is Used</h2>
                        <ul>
                            <li><strong>Leaderboard</strong> — Elo ratings, Bradley-Terry probabilities, and bootstrap confidence intervals are computed from battle votes.</li>
                            <li><strong>Model detail pages</strong> — per-model stats, recent battles, and rank history.</li>
                            <li><strong>Rate limiting</strong> — per-IP limits on chat, votes, and API calls.</li>
                            <li><strong>Vote integrity</strong> — per-IP daily cap and repeat-pair throttle to prevent ballot stuffing.</li>
                        </ul>
                    </section>

                    <section class="data-use-section" aria-label="Sharing">
                        <h2>4. Sharing</h2>
                        <p>Battle share pages are public but <strong>noindexed</strong> (they carry <code>noindex, nofollow</code> robots meta). Share links reveal model identities only after a vote has been cast.</p>
                    </section>
                </div>
            </main>
<?php
arena_foot();
