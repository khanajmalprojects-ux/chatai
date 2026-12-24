<?php
/**
 * Contact page - machine-readable contact details for agents and humans.
 */
require_once __DIR__ . '/includes/shell.php';

arena_head(
    'Contact chataiopensource.com',
    'Get in touch with the chataiopensource.com team. Email, phone, and structured contact details.',
    'page-contact',
    ['assets/app.js'],
    'contact'
);
arena_sidebar('contact');
?>
    <main class="page-content" id="main-content">
        <section class="contact-section">
            <h1>Contact Us</h1>
            <p>Reach the chataiopensource.com team for support, partnerships, or questions about the platform.</p>

            <div class="contact-grid">
                <div class="contact-card">
                    <h2>Email</h2>
                    <p><a href="mailto:hello@chataiopensource.com">hello@chataiopensource.com</a></p>
                    <p>General inquiries, partnerships, and support.</p>
                </div>
                <div class="contact-card">
                    <h2>Phone</h2>
                    <p><a href="tel:+15550100">+1 (555) 0100</a></p>
                    <p>Business hours: Mon–Fri, 9am–5pm ET.</p>
                </div>
                <div class="contact-card">
                    <h2>Address</h2>
                    <p>chataiopensource.com</p>
                    <p>United States</p>
                </div>
            </div>

            <div class="contact-links">
                <h2>Resources</h2>
                <ul>
                    <li><a href="about.php">About</a></li>
                    <li><a href="privacy.php">Privacy Policy</a></li>
                    <li><a href="terms.php">Terms of Service</a></li>
                    <li><a href="faq.php">FAQ</a></li>
                    <li><a href="support.php">Support & Donations</a></li>
                </ul>
            </div>
        </section>
    </main>
<?php
arena_foot();
