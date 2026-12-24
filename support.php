<?php
/**
 * Support — donate $1 for a month of unlimited AI (non-refundable thank-you
 * gift to the developer), lifetime pass, donations.
 *
 * Everything is environment-gated: the payment buttons only appear when
 * the matching funding link (Razorpay, UPI, or a secondary funding link) is
 * configured in .env. With none set, the page shows an honest description
 * with no payment UI.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/monetize.php';
require_once __DIR__ . '/includes/usage.php';
require_once __DIR__ . '/includes/auth.php';
$authUser  = auth_user();
$clientIp  = get_client_ip();
$userId    = $authUser !== null ? (int) $authUser['id'] : null;
$premInfo  = usage_premium_info($clientIp, $userId);
$isPremium = $premInfo['premium'];
$planType  = $premInfo['plan'];     // 'monthly' | 'lifetime' | 'free'
$expiresAt = $premInfo['expires_at'];

$monthlyPricePaise = monetize_monthly_price_paise();
$lifetimePricePaise = monetize_pass_price_paise();

$pageTitle = 'Support · chataiopensource.com';
$pageDescription = 'Donate $1 to thank the developer and get unlimited AI for a month. Non-refundable thank-you gift, not a paid service.';
?>
<?php arena_head($pageTitle, $pageDescription, 'page-battle', ['assets/app.js'], 'support', '', true); ?>
<?php arena_sidebar('support'); ?>

<main class="page-content doc-page" id="main-content">
    <div class="page-width narrow">
        <header class="page-hero compact">
            <p class="page-eyebrow">Support</p>
            <h1>Donate $1 (<?= arena_escape(monetize_format_paise($monthlyPricePaise)) ?>) and get unlimited AI for a month</h1>
            <p class="page-lede">This is not a paid service. It is a way to say thanks to the developer. Your donation is non-refundable, and as a thank-you you get 30 days of unlimited AI.</p>
        </header>

        <?php if ($isPremium): ?>
        <section class="content-section pass-status-section">
            <?php if ($planType === 'monthly' && $expiresAt !== null): ?>
                <?php $expiryDisplay = gmdate('d M Y', strtotime($expiresAt)); ?>
                <div class="pass-active-badge">✓ Thank-you gift active — unlimited AI until <?= arena_escape($expiryDisplay) ?></div>
                <p>You have unlimited chats until <strong><?= arena_escape($expiryDisplay) ?></strong>. You can donate again before it expires to extend your access.</p>
            <?php elseif ($planType === 'lifetime'): ?>
                <div class="pass-active-badge">✓ Lifetime Unlimited Pass active</div>
                <p>You have permanent unlimited chats. No action needed.</p>
            <?php else: ?>
                <div class="pass-active-badge">✓ Unlimited access active</div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <!-- $1 donation — unlocks unlimited AI (non-refundable, thanks to the developer) -->
        <?php $razorpayReady = monetize_razorpay_ready() && env('RAZORPAY_KEY_ID') !== null; ?>
        <section class="content-section plan-card plan-card-featured" id="donate-unlimited">
            <div class="plan-card-header">
                <div class="plan-badge">Supports the developer</div>
                <h2><?= arena_escape(monetize_monthly_label()) ?></h2>
                <div class="plan-price">
                    <span class="plan-price-amount"><?= arena_escape(monetize_format_paise($monthlyPricePaise)) ?></span>
                    <span class="plan-price-period">one-time</span>
                </div>
            </div>
            <ul class="plan-features">
                <li>Unlimited battles across all 12 arenas</li>
                <li>Unlimited Direct Chat, Workspace, Sandbox</li>
                <li>Active instantly after payment — no code to redeem</li>
                <li>Works on this device immediately; use the code to activate on others</li>
                <li>Lasts 30 days — not a subscription, no recurring charge</li>
            </ul>
            <p class="plan-note"><strong>Non-refundable.</strong> This is not a service purchase — it's a way to say thanks to the developer. You receive 30 days of unlimited AI access as a thank-you.</p>
            <?php if ($razorpayReady): ?>
            <form id="razorpay-form" class="razorpay-form">
                <input type="email" name="email" placeholder="Email for your receipt and access code" autocomplete="email" required>
                <div class="razorpay-actions">
                    <button type="submit" class="button button-primary button-lg" data-razorpay-btn data-purpose="monthly">
                        Donate $1 (<?= arena_escape(monetize_format_paise($monthlyPricePaise)) ?>) — thank the developer
                    </button>
                </div>
                <p class="form-consent">Your email is used only to deliver your access code and receipt. We do not sell or share it.</p>
            </form>
            <div id="razorpay-result" class="razorpay-result" hidden></div>
            <?php else: ?>
            <p class="form-consent" role="status"><strong>Online payment is temporarily unavailable.</strong> Please try again later. If you already have an access code, redeem it below.</p>
            <?php endif; ?>
        </section>

        <!-- Lifetime pass and donations — secondary -->
        <section class="content-section plan-card" id="lifetime">
            <h2><?= arena_escape(monetize_pass_label()) ?> <span class="plan-price-inline"><?= arena_escape(monetize_format_paise($lifetimePricePaise)) ?></span></h2>
            <p>Pay once, never expire. Unlimited chats on this device forever — or on your account if you sign in first.</p>
            <?php if ($razorpayReady): ?>
            <form id="razorpay-form-lifetime" class="razorpay-form razorpay-form-secondary">
                <input type="email" name="email" placeholder="Email for your access code" autocomplete="email" required>
                <div class="razorpay-actions">
                    <button type="submit" class="button button-secondary" data-razorpay-btn data-purpose="unlock">
                        Buy Lifetime Pass — <?= arena_escape(monetize_format_paise($lifetimePricePaise)) ?>
                    </button>
                    <button type="submit" class="button button-secondary" data-razorpay-btn data-purpose="donation" data-amount="5000">Donate ₹50</button>
                    <button type="submit" class="button button-secondary" data-razorpay-btn data-purpose="donation" data-amount="10000">Donate ₹100</button>
                </div>
                <p class="form-consent">Your email is used only to deliver your access code. We do not sell or share it.</p>
            </form>
            <div id="razorpay-result-lifetime" class="razorpay-result" hidden></div>
            <?php else: ?>
            <p class="form-consent" role="status"><strong>Online payment is temporarily unavailable.</strong> Please try again later.</p>
            <?php endif; ?>
        </section>

        <?php if ($razorpayReady): ?>
        <script src="<?= arena_escape(arena_asset('assets/razorpay.js')) ?>"></script>
        <script nonce="<?= csp_nonce() ?>">
            window.__RAZORPAY_KEY_ID = <?= json_encode(env('RAZORPAY_KEY_ID')) ?>;
            // Wire the secondary form with the same module by swapping its id.
            // razorpay.js looks for #razorpay-form; the secondary form uses a
            // separate inline handler below.
        </script>
        <script nonce="<?= csp_nonce() ?>">
        (function () {
            // Secondary (lifetime/donation) form handler.
            var form = document.getElementById('razorpay-form-lifetime');
            if (!form) return;
            var result = document.getElementById('razorpay-result-lifetime');
            var buttons = form.querySelectorAll('[data-razorpay-btn]');
            var emailInput = form.querySelector('input[name="email"]');
            var lastButton = buttons[0];
            var keyId = window.__RAZORPAY_KEY_ID || '';
            if (!keyId || !buttons.length) return;
            buttons.forEach(function (b) { b.addEventListener('click', function () { lastButton = b; }); });

            function loadCheckout() {
                if (window.Razorpay) return Promise.resolve();
                return new Promise(function (res, rej) {
                    var s = document.createElement('script');
                    s.src = 'https://checkout.razorpay.com/v1/checkout.js';
                    s.onload = res; s.onerror = function () { rej(new Error('Could not load payment script.')); };
                    document.head.appendChild(s);
                });
            }

            function resetBtns() {
                buttons.forEach(function (b) {
                    b.disabled = false;
                    if (b.getAttribute('data-label')) b.textContent = b.getAttribute('data-label');
                });
            }

            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var submitter = e.submitter || lastButton || buttons[0];
                var email = (emailInput.value || '').trim();
                if (!email) { emailInput.focus(); return; }
                var purpose = submitter.getAttribute('data-purpose') || 'donation';
                var amount  = parseInt(submitter.getAttribute('data-amount') || '0', 10);
                if (purpose !== 'unlock' && (isNaN(amount) || amount < 100)) amount = 10000;
                buttons.forEach(function (b) {
                    if (!b.getAttribute('data-label')) b.setAttribute('data-label', b.textContent);
                    b.disabled = true;
                });
                submitter.textContent = 'Starting…';

                loadCheckout()
                    .then(function () {
                        var payload = { purpose: purpose, email: email };
                        if (purpose === 'donation') payload.amount = amount;
                        return fetch('api/create-order.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify(payload)
                        }).then(function (r) {
                            return r.json().then(function (j) {
                                if (!r.ok || !j.ok) throw new Error(j.error || 'Could not start payment.');
                                return j;
                            });
                        });
                    })
                    .then(function (order) {
                        var rzp = new Razorpay({
                            key: keyId,
                            amount: order.amount,
                            currency: order.currency || 'INR',
                            name: 'chataiopensource',
                            description: order.description || (purpose === 'unlock' ? 'Lifetime Unlimited Pass' : 'Donation'),
                            order_id: order.order_id,
                            prefill: { email: email },
                            handler: function (res) {
                                fetch('api/verify-payment.php', {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json' },
                                    body: JSON.stringify({
                                        razorpay_order_id: res.razorpay_order_id,
                                        razorpay_payment_id: res.razorpay_payment_id,
                                        razorpay_signature: res.razorpay_signature,
                                        email: email
                                    })
                                }).then(function (r) {
                                    return r.json().then(function (j) {
                                        if (!r.ok || !j.ok) throw new Error(j.error || 'Verification failed.');
                                        return j;
                                    });
                                }).then(function (j) {
                                    result.hidden = false;
                                    result.innerHTML = '<p><strong>' + (j.message || 'Payment verified. Your code: ' + j.code) + '</strong></p>'
                                        + '<div class="access-code-box"><div class="access-code">' + j.code + '</div></div>';
                                    form.hidden = true;
                                }).catch(function (err) {
                                    alert(err.message);
                                    resetBtns();
                                });
                            },
                            modal: { ondismiss: resetBtns }
                        });
                        rzp.open();
                    })
                    .catch(function (err) { alert(err.message); resetBtns(); });
            });
        })();
        </script>
        <?php endif; ?>

        <!-- Redeem an access code -->
        <section class="content-section" id="redeem">
            <h2>Already have a code?</h2>
            <p>Paste your access code below to activate unlimited chats on this device<?= $authUser !== null ? ' and your account' : '' ?>.</p>
            <form id="redeem-form" class="redeem-form">
                <input type="text" name="code" placeholder="Enter your access code" autocomplete="off">
                <button type="submit" class="button button-primary">Redeem</button>
            </form>
            <p class="redeem-msg" aria-live="polite"></p>
            <script nonce="<?= csp_nonce() ?>">
                (function () {
                    var form = document.getElementById('redeem-form');
                    if (!form) return;
                    var msg = form.nextElementSibling;
                    form.addEventListener('submit', function (e) {
                        e.preventDefault();
                        var input = form.querySelector('input[name="code"]');
                        var btn = form.querySelector('button[type="submit"]');
                        var code = (input.value || '').trim();
                        if (!code) { msg.textContent = 'Enter your code.'; return; }
                        input.disabled = true;
                        if (btn) btn.disabled = true;
                        msg.textContent = 'Redeeming…';
                        fetch('api/redeem.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ code: code })
                        }).then(function (r) {
                            return r.json().then(function (j) {
                                if (!r.ok || !j.ok) throw new Error(j.error || 'Could not redeem the code.');
                                return j;
                            });
                        }).then(function (j) {
                            msg.textContent = j.message || 'Unlimited chats unlocked!';
                            input.disabled = true;
                        }).catch(function (err) {
                            msg.textContent = err.message;
                            input.disabled = false;
                            if (btn) btn.disabled = false;
                        });
                    });
                })();
            </script>
        </section>

        <!-- Auth -->
        <?php if ($authUser !== null): ?>
            <section class="content-section">
                <h2>Signed in</h2>
                <p>Signed in as <strong><?= arena_escape($authUser['email']) ?></strong>. Your premium status follows this account on every device.</p>
                <button class="button" id="auth-signout">Sign out</button>
                <button class="button button-danger" id="auth-delete" style="margin-left:0.5rem;">Delete account</button>
                <script nonce="<?= csp_nonce() ?>">
                    document.getElementById('auth-delete').addEventListener('click', function () {
                        if (!confirm('Delete your account and all associated data? This cannot be undone.')) return;
                        fetch('api/auth.php', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({action:'delete'}) })
                            .then(function (r) { return r.json().then(function (j) { if (!r.ok || !j.ok) throw new Error(j.error || 'Could not delete account.'); return j; }); })
                            .then(function () { location.reload(); })
                            .catch(function (err) { alert(err.message); });
                    });
                    document.getElementById('auth-signout').addEventListener('click', function () {
                        fetch('api/auth.php', { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify({action:'logout'}) })
                            .then(function () { location.reload(); });
                    });
                </script>
            </section>
        <?php else: ?>
            <section class="content-section">
                <h2>Sign in to carry access across devices</h2>
                <p>Create a free account so your unlimited access follows you on every device you sign in from.</p>
                <form id="auth-form" class="redeem-form">
                    <input type="email" name="email" placeholder="Email" autocomplete="email" required>
                    <input type="password" name="password" placeholder="Password (8+ characters)" autocomplete="current-password" minlength="8" required>
                    <p class="form-consent">Your email is used only to sign you in and carry your access across devices. We do not sell or share it.</p>
                    <div class="auth-actions">
                        <button type="submit" name="auth-action" value="login" class="button button-primary">Sign in</button>
                        <button type="submit" name="auth-action" value="register" class="button">Create account</button>
                    </div>
                </form>
                <p class="redeem-msg auth-msg" aria-live="polite"></p>
                <script nonce="<?= csp_nonce() ?>">
                    (function () {
                        var form = document.getElementById('auth-form');
                        if (!form) return;
                        var msg = document.querySelector('.auth-msg');
                        var action = 'login';
                        form.querySelectorAll('button[name="auth-action"]').forEach(function (b) {
                            b.addEventListener('click', function () { action = b.value; });
                        });
                        form.addEventListener('submit', function (e) {
                            e.preventDefault();
                            var email = form.querySelector('input[name="email"]').value.trim();
                            var password = form.querySelector('input[name="password"]').value;
                            var buttons = form.querySelectorAll('button[name="auth-action"]');
                            buttons.forEach(function (b) { b.disabled = true; });
                            msg.textContent = 'Working…';
                            fetch('api/auth.php', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ action: action, email: email, password: password })
                            }).then(function (r) {
                                return r.json().then(function (j) {
                                    if (!r.ok || !j.ok) throw new Error(j.error || 'Could not sign in.');
                                    return j;
                                });
                            }).then(function () { location.reload(); })
                            .catch(function (err) {
                                msg.textContent = err.message;
                                buttons.forEach(function (b) { b.disabled = false; });
                            });
                        });
                    })();
                </script>
            </section>
        <?php endif; ?>

        <!-- Free limit info -->
        <section class="content-section">
            <h2>Free usage</h2>
            <p>Free visitors get <strong><?= (int) usage_free_limit() ?> chats</strong> per device with no sign-up required. A <?= arena_escape(monetize_format_paise($monthlyPricePaise)) ?> donation removes that limit for 30 days.</p>
        </section>

        <?php if (monetize_donate_url() !== ''): ?>
            <section class="content-section">
                <h2>Give a one-time gift</h2>
                <p>No account needed. Any amount helps cover hosting and model costs.</p>
                <a class="button button-primary" href="<?= arena_escape(monetize_donate_url()) ?>" target="_blank" rel="noopener">Donate</a>
            </section>
        <?php endif; ?>

        <?php if (monetize_upi_id() !== ''): ?>
            <section class="content-section">
                <h2>Donate via UPI (India)</h2>
                <p>Pay directly to our UPI collect ID — instant, no gateway fees.</p>
                <p><?= arena_escape(monetize_upi_id()) ?></p>
                <a class="button" href="<?= arena_escape(monetize_upi_deep_link()) ?>" target="_blank" rel="noopener">Pay via UPI</a>
            </section>
        <?php endif; ?>

        <?php if (monetize_alt_urls() !== []): ?>
            <section class="content-section">
                <h2>Other ways to chip in</h2>
                <p class="action-links">
                    <?php foreach (monetize_alt_urls() as $label => $url): ?>
                        <a class="text-link" href="<?= arena_escape($url) ?>" target="_blank" rel="noopener"><?= arena_escape($label) ?></a>
                    <?php endforeach; ?>
                </p>
            </section>
        <?php endif; ?>

        <!-- BYOK -->
        <section class="content-section">
            <h2>Bring your own key (BYOK)</h2>
            <p>Use your own OpenRouter, Groq, Gemini, or Ollama endpoint. Your key stays in your browser's localStorage — it never touches the server database.</p>
            <form id="byok-form" class="byok-form">
                <label class="byok-label" for="byok-provider">Provider</label>
                <select id="byok-provider" name="provider">
                    <option value="openrouter">OpenRouter</option>
                    <option value="groq">Groq</option>
                    <option value="gemini">Google Gemini</option>
                    <option value="ollama">Local Ollama</option>
                    <option value="custom">Custom OpenAI-compatible</option>
                </select>
                <label class="byok-label" for="byok-key">API key</label>
                <input type="password" id="byok-key" name="key" placeholder="sk-..." autocomplete="off" spellcheck="false">
                <label class="byok-label" for="byok-endpoint">Endpoint (optional, for custom/Ollama)</label>
                <input type="url" id="byok-endpoint" name="endpoint" placeholder="https://openrouter.ai/api/v1" autocomplete="off">
                <div class="byok-actions">
                    <button type="submit" class="button button-primary">Save key</button>
                    <button type="button" class="button" id="byok-clear">Clear key</button>
                </div>
                <p class="byok-msg" id="byok-msg" aria-live="polite"></p>
            </form>
            <p class="byok-status" id="byok-status" hidden>
                <span class="byok-dot" aria-hidden="true"></span>
                <span id="byok-status-text"></span>
            </p>
            <script nonce="<?= csp_nonce() ?>">
                (function () {
                    var form = document.getElementById('byok-form');
                    var msg = document.getElementById('byok-msg');
                    var status = document.getElementById('byok-status');
                    var statusText = document.getElementById('byok-status-text');
                    var provider = document.getElementById('byok-provider');
                    var keyInput = document.getElementById('byok-key');
                    var endpointInput = document.getElementById('byok-endpoint');
                    var clearBtn = document.getElementById('byok-clear');
                    if (!form) return;
                    var KEY = 'arena-byok-key', ENDPOINT = 'arena-byok-endpoint', PROVIDER = 'arena-byok-provider';
                    function read(k) { try { return localStorage.getItem(k) || ''; } catch (_) { return ''; } }
                    function write(k, v) { try { if (v) localStorage.setItem(k, v); else localStorage.removeItem(k); } catch (_) {} }
                    function updateStatus() {
                        var k = read(KEY);
                        status.hidden = !k;
                        if (k) statusText.textContent = 'BYOK active — your key is stored locally and sent with each request.';
                    }
                    form.addEventListener('submit', function (e) {
                        e.preventDefault();
                        var k = (keyInput.value || '').trim();
                        if (!k) { msg.textContent = 'Enter your API key.'; return; }
                        write(KEY, k); write(ENDPOINT, (endpointInput.value || '').trim()); write(PROVIDER, provider.value);
                        msg.textContent = 'Key saved. It will be used on your next chat request.';
                        updateStatus(); keyInput.value = '';
                    });
                    clearBtn.addEventListener('click', function () {
                        write(KEY, ''); write(ENDPOINT, ''); write(PROVIDER, '');
                        keyInput.value = ''; endpointInput.value = '';
                        msg.textContent = 'Key cleared.'; updateStatus();
                    });
                    provider.value = read(PROVIDER) || 'openrouter';
                    endpointInput.value = read(ENDPOINT);
                    updateStatus();
                })();
            </script>
        </section>

        <?php if (monetize_service_url() !== ''): ?>
            <section class="content-section">
                <h2>Managed install &amp; priority support</h2>
                <p>Prefer not to set it up yourself? For a flat price I will get you self-hosted, deployed, and working — with direct support for a month.</p>
                <a class="button button-primary" href="<?= arena_escape(monetize_service_url()) ?>" target="_blank" rel="noopener">Book a managed install</a>
            </section>
        <?php endif; ?>

        <!-- OpenAI-compatible AI proxy -->
        <section class="content-section" id="api">
            <h2>API access (OpenAI-compatible)</h2>
            <p>Included with your $1 donation as a thank-you gift. After payment your access is active at once, and your code works as a bearer key for the built-in AI proxy from any OpenAI-compatible client.</p>
            <pre><code>curl <?= arena_escape(rtrim((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com'), '/')) ?>/v1/chat/completions \
  -H "Authorization: Bearer YOUR_ACCESS_CODE" \
  -H "Content-Type: application/json" \
  -d '{"model":"auto","messages":[{"role":"user","content":"Hello"}]}'</code></pre>
            <p>Send <code>GET /api/proxy.php</code> with the same header to check your expiry and list models. Tokens are unlimited while your access is active; abusive use is rate limited.</p>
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

<?php arena_foot(); ?>
