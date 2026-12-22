<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'How it works — chataiopensource.com',
    'How anonymous battles become a public leaderboard.',
    'page-battle',
    ['assets/app.js'],
    'how',
    '',
    true
);
?>
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "Organization",
  "name": "chataiopensource.com",
  "url": "https://www.chataiopensource.com",
  "description": "A self-hosted, open-source platform for comparing AI models through blind, anonymous battles.",
  "sameAs": []
}
</script>
<script type="application/ld+json">
{
  "@context": "https://schema.org",
  "@type": "WebSite",
  "name": "chataiopensource.com",
  "url": "https://www.chataiopensource.com",
  "potentialAction": {
    "@type": "SearchAction",
    "target": "https://www.chataiopensource.com/search.php?q={search_string}",
    "query-input": "required name=search_string"
  }
}
</script>
<?php
arena_sidebar('how');
?>
            <main class="page-content how-page" id="main-content">
                <div class="page-width narrow">
                    <header class="page-hero compact">
                        <p class="page-eyebrow">How it works</p>
                        <h1>From a prompt to a ranking</h1>
                    </header>

                    <ol class="steps">
                        <li>
                            <h2>Ask anything</h2>
                            <p>Type a real task — writing, coding, reasoning, planning. Battle mode is selected by default.</p>
                        </li>
                        <li>
                            <h2>Compare answers</h2>
                            <p>Two anonymous models respond side by side. You do not see names until you vote.</p>
                        </li>
                        <li>
                            <h2>Vote</h2>
                            <p>Pick A, B, a tie, or both bad. Only anonymous Battle votes update Elo (K=32, start at 1000).</p>
                        </li>
                        <li>
                            <h2>Names are revealed</h2>
                            <p>After you vote, both models are named and you can start a new chat from the rail.</p>
                        </li>
                    </ol>

                    <p class="lede">This project is a self-hosted replica of <a href="https://arena.ai">arena.ai</a> (formerly lmarena.com), using free-tier OpenAI-compatible APIs and on-device demo models when keys are missing.</p>
                </div>
            </main>
<?php
arena_foot();