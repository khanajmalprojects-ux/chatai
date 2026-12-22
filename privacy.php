<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Privacy Policy — chataiopensource.com',
    'Learn how chataiopensource.com handles your data and protects your privacy.',
    'page-battle',
    ['assets/app.js'],
    'privacy',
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
            <main class="page-content privacy-page" id="main-content">
                <div class="page-width narrow">
                    <header class="page-hero compact">
                        <p class="page-eyebrow">Privacy Policy</p>
                        <h1>Privacy Policy</h1>
                        <p class="last-updated">Last updated: September 29, 2026</p>
                    </header>

                    <section class="content-section">
                        <h2>1. Information We Collect</h2>
                        <p>chataiopensource.com collects the following types of information:</p>
                        <ul>
                            <li><strong>Battle Data:</strong> Your prompts, model responses, and votes are stored in our local database for leaderboard calculations and system improvement.</li>
                            <li><strong>Technical Data:</strong> IP addresses, browser type, device information, and usage statistics for security and analytics purposes.</li>
                            <li><strong>Account Data:</strong> If you create an account, we store your email address and optional profile information.</li>
                        </ul>
                    </section>

                    <section class="content-section">
                        <h2>2. How We Use Your Information</h2>
                        <p>We use your information for the following purposes:</p>
                        <ul>
                            <li><strong>Service Delivery:</strong> To process your prompts, generate model responses, and calculate Elo ratings.</li>
                            <li><strong>Leaderboard:</strong> To aggregate anonymous votes and maintain accurate model rankings.</li>
                            <li><strong>Security:</strong> To detect abuse, prevent fraud, and protect our systems.</li>
                            <li><strong>Improvement:</strong> To analyze usage patterns and improve our services.</li>
                        </ul>
                    </section>

                    <section class="content-section">
                        <h2>3. Data Sharing and Third Parties</h2>
                        <p><strong>Model Providers:</strong> Your prompts are sent to configured third-party AI model providers (e.g., Groq, OpenRouter, Gemini, Mistral, Cohere) for processing. These providers may have their own privacy policies and data handling practices.</p>
                        <p><strong>No Third-Party Analytics:</strong> We do not use third-party analytics services that track your personal information across the web.</p>
                        <p><strong>No Data Sales:</strong> We never sell your personal data to third parties.</p>
                        <p><strong>Legal Requirements:</strong> We may disclose data if required by law or to protect our rights and safety.</p>
                    </section>

                    <section class="content-section">
                        <h2>4. Data Storage and Security</h2>
                        <p><strong>Local Storage:</strong> All data is stored locally in our deployment's database. We implement appropriate security measures to protect your information.</p>
                        <p><strong>Encryption:</strong> Data is encrypted in transit using HTTPS. Sensitive data like API keys are encrypted at rest.</p>
                        <p><strong>Retention:</strong> Battle data is retained indefinitely for leaderboard accuracy. You may request deletion of your personal data.</p>
                    </section>

                    <section class="content-section">
                        <h2>5. Your Rights and Choices</h2>
                        <p>You have the following rights regarding your data:</p>
                        <ul>
                            <li><strong>Access:</strong> Request a copy of your personal data.</li>
                            <li><strong>Deletion:</strong> Request deletion of your account and associated data.</li>
                            <li><strong>Opt-Out:</strong> Disable data collection features in your account settings.</li>
                            <li><strong>Export:</strong> Export your battle history and personal data.</li>
                        </ul>
                        <p>To exercise these rights, contact us at privacy@chataiopensource.com</p>
                    </section>

                    <section class="content-section">
                        <h2>6. Cookies and Local Storage</h2>
                        <p>We use browser local storage for:</p>
                        <ul>
                            <li>Theme preferences (light/dark mode)</li>
                            <li>Battle history for quick access</li>
                            <li>Session management</li>
                        </ul>
                        <p>You can clear local storage in your browser settings at any time.</p>
                    </section>

                    <section class="content-section">
                        <h2>7. Children's Privacy</h2>
                        <p>chataiopensource.com is not intended for children under 13. We do not knowingly collect personal information from children under 13.</p>
                    </section>

                    <section class="content-section">
                        <h2>8. International Data Transfers</h2>
                        <p>Your data may be transferred to and processed in countries other than your country of residence, particularly when sent to model providers. We ensure appropriate safeguards are in place.</p>
                    </section>

                    <section class="content-section">
                        <h2>9. Changes to This Policy</h2>
                        <p>We may update this privacy policy from time to time. We will notify users of significant changes by posting the new policy on this page and updating the "Last updated" date.</p>
                    </section>

                    <section class="content-section">
                        <h2>10. Contact Us</h2>
                        <p>If you have questions about this privacy policy or our data practices, please contact us at:</p>
                        <ul>
                            <li>Email: privacy@chataiopensource.com</li>
                            <li>GitHub: https://github.com/chataiopensource/chataiopensource</li>
                        </ul>
                    </section>

                    <div class="action-links">
                        <a href="terms.php" class="text-link">Terms of Service</a>
                        <span class="separator">·</span>
                        <a href="about.php" class="text-link">About</a>
                        <span class="separator">·</span>
                        <a href="index.php" class="text-link">Start a battle</a>
                    </div>
                </div>
            </main>
<?php
arena_foot();