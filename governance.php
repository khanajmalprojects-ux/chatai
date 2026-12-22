<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Governance — chataiopensource.com',
    'How models are selected, reviewed, and published on chataiopensource.com. Nothing auto-publishes: every model lands in a review queue first.',
    'page-battle',
    ['assets/app.js'],
    'governance',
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
      "name": "How do models get added?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Provider-sourced model candidates (for example from OpenRouter) land in a review queue with status pending. A human must explicitly approve each row before it appears in the models table and becomes battle-eligible. Nothing auto-publishes."
      }
    },
    {
      "@type": "Question",
      "name": "Can a model be removed?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Yes. Models can be deactivated when a provider confirms the model no longer exists. Transient errors (rate limits, timeouts, 5xx, auth errors) are reported but never disable a model."
      }
    },
    {
      "@type": "Question",
      "name": "Who reviews models?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Model review is a manual, human-gated process. The review queue is not exposed to visitors; only administrators can approve or reject candidates."
      }
    }
  ]
}
</script>
<?php
arena_sidebar('about');
?>
            <main class="page-content governance-page" id="main-content">
                <div class="page-width narrow">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-shield"></use></svg>Governance</p>
                        <h1 id="governance-title">Model Review &amp; Publication</h1>
                        <p id="governance-subtitle">How models are selected, reviewed, and published on the chataiopensource.com arena.</p>
                    </header>

                    <section class="governance-section" aria-label="Review queue">
                        <h2>1. Review Queue</h2>
                        <p>Provider-sourced model candidates are written to a <code>models_review_queue</code> table with status <code>pending</code>. The queue is populated nightly by the <code>sync_models</code> cron job, which fetches the OpenRouter model list and upserts each candidate.</p>
                        <p><strong>Nothing auto-publishes.</strong> A human must explicitly approve each row before it lands in the <code>models</code> table and becomes battle-eligible.</p>
                    </section>

                    <section class="governance-section" aria-label="Approval criteria">
                        <h2>2. Approval Criteria</h2>
                        <ul>
                            <li>The model must be publicly accessible via the provider's API.</li>
                            <li>The model must have a stable API model ID.</li>
                            <li>Pricing, context length, and license (when known) must be recorded.</li>
                            <li>The model must not duplicate an already-active model.</li>
                        </ul>
                    </section>

                    <section class="governance-section" aria-label="Deactivation">
                        <h2>3. Deactivation</h2>
                        <p>Models can be deactivated when a provider confirms the model no longer exists. The model health check (<code>tools/model_health.php</code>) runs daily and reports healthy / degraded / removed models. A model is disabled only when the provider answers, repeatedly and consistently, that the model does not exist. Rate limits, timeouts, 5xx errors, and auth errors are reported but never disable anything — those are transient or configuration problems.</p>
                    </section>

                    <section class="governance-section" aria-label="Human gate">
                        <h2>4. Human Gate</h2>
                        <p>All model lifecycle changes (add, approve, deactivate) require manual action. There is no fully automated path from provider data to the battle arena.</p>
                    </section>
                </div>
            </main>
<?php
arena_foot();
