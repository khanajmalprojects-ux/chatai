<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Funding Report — chataiopensource.com',
    'How chataiopensource.com is funded: $1 donations for 30 days of unlimited AI, the lifetime pass, and supporter transparency. Razorpay powers payments; every order is verified with HMAC-SHA256.',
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
        "text": "chataiopensource.com is funded by a $1 (₹83) donation that gives 30 days of unlimited AI as a thank-you gift, a one-time lifetime pass, and voluntary donations. Payments are processed through Razorpay. Every webhook is verified with HMAC-SHA256 before a supporter record or access code is created."
      }
    },
    {
      "@type": "Question",
      "name": "What does an access code unlock?",
      "acceptedAnswer": {
        "@type": "Answer",
        "text": "A $1 donation gives 30 days of unlimited web chats and unlimited requests to the OpenAI-compatible AI proxy as a non-refundable thank-you gift. It is not a paid service or subscription and does not renew. The lifetime plan never expires. Redeeming a code lifts the per-IP free chat cap (default 55 chats). The 30-day access code also works as the Bearer key for /v1/chat/completions. Paying through Razorpay activates access and issues the code automatically."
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
                        <p id="funding-subtitle">chataiopensource.com is funded by $1 donations for 30 days of unlimited AI, a one-time lifetime pass, and voluntary donations. Every payment is verified before a pass, code, or supporter record is created.</p>
                    </header>

                    <section class="funding-section" aria-label="Donations">
                        <h2>1. Donations</h2>
                        <p>One-time donations are accepted through <strong>Razorpay</strong>. No auto-renewing subscription, no account required — just a thank-you that helps cover hosting, model costs, and development time.</p>
                        <p>Every Razorpay webhook is verified with <strong>HMAC-SHA256</strong> before any supporter record or access code is created. If the signature doesn't match, the webhook is rejected and no record is written.</p>
                    </section>

                    <section class="funding-section" aria-label="Access codes">
                        <h2>2. Unlimited Plans and Access Codes</h2>
                        <p><strong>$1 donation (30-day thank-you gift):</strong> a one-time, non-refundable donation of ₹83 (≈ $1) gives 30 days of unlimited web chats and unlimited requests to the built-in OpenAI-compatible AI proxy at <code>/v1/chat/completions</code>. It is not a paid service or subscription. Access activates at once and does not renew automatically. Donate again anytime to extend it.</p>
                        <p><strong>Lifetime pass:</strong> a one-time payment for permanent unlimited chats on the activated device or account.</p>
                        <p>Free users get a per-IP chat cap (default 55 chats). Redeeming an access code lifts the cap. The 30-day access code is also the Bearer key for the AI proxy: send <code>Authorization: Bearer &lt;access code&gt;</code> to <code>/v1/chat/completions</code> or <code>GET /api/proxy.php</code> to check expiry and list models. Tokens are unlimited while access is active; abusive use is rate limited.</p>
                        <p>Codes are bound to the redeeming IP (or account, if signed in) and cannot be transferred to another device. Expired 30-day access stops working on the site and on the proxy. Lifetime codes are refused by the proxy.</p>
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
                            <li>The $1 thank-you gift lasts 30 days, is non-refundable, and never renews automatically.</li>
                        </ul>
                    </section>
                </div>
            </main>
<?php
arena_foot();
