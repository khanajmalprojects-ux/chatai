<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Funding Report — chataiopensource.com',
    'How chataiopensource.com is funded: donations, access codes, and supporter transparency. Razorpay powers payments; every order is verified with HMAC-SHA256.',
    'page-battle',
    ['assets/app.js'],
    'funding',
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
      "name": "How is the site funded?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "chataiopensource.com is funded by voluntary donations and access-code purchases. Donations are processed through Razorpay. Every webhook is verified with HMAC-SHA256 before a supporter record or access code is created."
      }
    },
    {
      "@type": "Question",
      "name": "What does an access code unlock?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Redeeming an access code lifts the per-IP free chat cap (default 55 chats) for that device, giving unlimited chats. Supporters who pay via Razorpay receive an access code automatically after payment is verified."
      }
    },
    {
      "@type": "Question",
      "name": "Can I delete my supporter record?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "Yes. Supporters can self-delete their record via a secure token link. The deletion is rate-limited (30 requests/min/IP) and irreversible."
      }
    }
  ]
}
</script>
<?php
arena_sidebar('about');
?>
            <main class="page-content funding-page" id="main-content">
                <div class="page-width narrow">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-heart"></use></svg>Funding Report</p>
                        <h1 id="funding-title">How the Site Is Funded</h1>
                        <p id="funding-subtitle">chataiopensource.com is funded by voluntary donations and access-code purchases. Every payment is verified before a supporter record is created.</p>
                    </header>

                    <section class="funding-section" aria-label="Donations">
                        <h2>1. Donations</h2>
                        <p>One-time donations are accepted through <strong>Razorpay</strong>. No subscription, no account required — just a thank-you that helps cover hosting, model costs, and development time.</p>
                        <p>Every Razorpay webhook is verified with <strong>HMAC-SHA256</strong> before any supporter record or access code is created. If the signature doesn't match, the webhook is rejected and no record is written.</p>
                    </section>

                    <section class="funding-section" aria-label="Access codes">
                        <h2>2. Access Codes</h2>
                        <p>Free users get a per-IP chat cap (default 55 chats). Redeeming an access code lifts the cap for that device, unlocking unlimited chats. Access codes are issued after a verified payment or generated manually for complimentary access.</p>
                        <p>Codes are bound to the redeeming IP (or account, if signed in) and cannot be transferred to another device.</p>
                    </section>

                    <section class="funding-section" aria-label="Supporter deletion">
                        <h2>3. Supporter Self-Delete</h2>
                        <p>Supporters can delete their own record at any time via a secure token link sent with the access code. Deletion is rate-limited (30 requests/min/IP) and irreversible — once deleted, the supporter record and its access code are gone.</p>
                    </section>

                    <section class="funding-section" aria-label="Transparency">
                        <h2>4. Transparency</h2>
                        <ul>
                            <li>No payment card details are stored on this site — Razorpay handles all payments.</li>
                            <li>Supporter lists are opt-in only (public listing requires explicit consent).</li>
                            <li>All payment webhooks are HMAC-verified; fail-closed if the secret is unset.</li>
                        </ul>
                    </section>
                </div>
            </main>
<?php
arena_foot();
