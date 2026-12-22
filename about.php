<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'About — chataiopensource.com',
    'Learn about the open-source chataiopensource.com project and its mission.',
    'page-battle',
    ['assets/app.js'],
    'about',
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
arena_sidebar('about');
?>
            <main class="page-content about-page" id="main-content">
                <div class="page-width narrow">
                    <header class="page-hero compact">
                        <p class="page-eyebrow">About</p>
                        <h1>About chataiopensource.com</h1>
                    </header>
                    
                    <section class="content-section">
                        <h2>Our Mission</h2>
                        <p>chataiopensource.com is a self-hosted, open-source platform for comparing AI models through blind, anonymous battles. We believe that transparent, community-driven evaluation is essential for advancing AI technology responsibly.</p>
                    </section>

                    <section class="content-section">
                        <h2>How It Works</h2>
                        <p>When you submit a prompt, two randomly selected models respond side-by-side without revealing their identities. You vote on which response is better (or if it's a tie), and these votes are used to calculate Elo ratings that power our leaderboard.</p>
                        <p>This blind testing methodology reduces bias and ensures that models are evaluated based on the quality of their responses rather than brand recognition or prior expectations.</p>
                    </section>

                    <section class="content-section">
                        <h2>Technology Stack</h2>
                        <p>chataiopensource.com is built with simplicity and self-hosting in mind:</p>
                        <ul>
                            <li><strong>Backend:</strong> PHP 8+ with PDO/SQLite database</li>
                            <li><strong>Frontend:</strong> Vanilla HTML, CSS, and JavaScript (no frameworks)</li>
                            <li><strong>Model APIs:</strong> OpenAI-compatible API calls to free-tier providers</li>
                            <li><strong>Rating System:</strong> Elo rating algorithm with K=32, starting at 1000</li>
                        </ul>
                    </section>

                    <section class="content-section">
                        <h2>Privacy & Data</h2>
                        <p>Your battles and votes are stored locally in your deployment's database. We do not track personal information or send your data to third-party analytics services. Prompts are sent only to the configured model providers for processing.</p>
                    </section>

                    <section class="content-section">
                        <h2>Open Source</h2>
                        <p>This project is open source and available for self-hosting. You can customize it, add your own models, and run it on your own infrastructure. The code is transparent, and the evaluation methodology is open for scrutiny.</p>
                    </section>

                    <section class="content-section">
                        <h2>AI for Business</h2>
                        <p>Beyond the open-source arena, teams that want a working AI product can get hands-on help getting one running on their own infrastructure. The managed install gets you self-hosted, verified, and walked through — on your server or VPS — and the ongoing priority support covers config changes, model setup, bug triage, and advice when you need it.</p>
                        <p>Prefer to build rather than use off the shelf? Custom builds add a model, an arena, a branded look, or your own providers on top of the base. Details and pricing live on the <a href="support.php" class="text-link">Support</a> page.</p>
                    </section>

                    <section class="content-section">
                        <h2>Support & Contributing</h2>
                        <p>As a community-driven project, we welcome feedback, bug reports, and contributions. Whether you're a developer who wants to improve the code or a user who wants to help test models, your participation makes chataiopensource.com better for everyone. The project runs on donations and paid setup help — if it is useful to you, please consider supporting it.</p>
                        <?php require_once __DIR__ . '/includes/monetize.php'; ?>
                        <div class="action-links">
                            <a href="support.php" class="button button-primary">Support this project</a>
                            <?php if (monetize_donate_url() !== ''): ?>
                                <a href="<?= arena_escape(monetize_donate_url()) ?>" class="button button-secondary" target="_blank" rel="noopener">Donate</a>
                            <?php endif; ?>
                        </div>
                    </section>

                    <div class="action-links">
                        <a href="how-it-works.php" class="text-link">How it works</a>
                        <span class="separator">·</span>
                        <a href="privacy.php" class="text-link">Privacy Policy</a>
                        <span class="separator">·</span>
                        <a href="terms.php" class="text-link">Terms of Service</a>
                        <span class="separator">·</span>
                        <a href="index.php" class="text-link">Start a battle</a>
                    </div>
                </div>
            </main>
<?php
arena_foot();