<?php
/**
 * Support — donations and paid setup/support help.
 *
 * Everything here is environment-gated: the payment buttons only appear when
 * the matching funding link (Razorpay, UPI, or a secondary funding link) is
 * configured in .env. With none set, the page is an honest description with no
 * payment UI.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/monetize.php';
require_once __DIR__ . '/includes/usage.php';
require_once __DIR__ . '/includes/auth.php';
$authUser = auth_user();

$pageTitle = 'Support · chataiopensource.com';
$pageDescription = 'How to support chataiopensource — one-time gifts and paid managed install & priority support help.';
?>
<?php arena_head($pageTitle, $pageDescription, 'page-battle', ['assets/app.js'], 'support', '', true); ?>
<?php arena_sidebar('support'); ?>

<main class="page-content doc-page" id="main-content">
    <div class="page-width narrow">
        <header class="page-hero compact">
            <p class="page-eyebrow">Support</p>
            <h1>Support chataiopensource</h1>
            <p class="page-lede">The arena is free to use and open source. If it is useful to you, the most direct help is a one-time gift or paying for a managed setup — both go straight back into keeping the project running.</p>
        </header>

        <?php if ($authUser !== null): ?>
            <section class="content-section">
                <h2>Signed in</h2>
                <p>Signed in as <strong><?= arena_escape($authUser['email']) ?></strong>. Your premium status follows this account on every device.</p>
                <button class="button" id="auth-signout">Sign out</button>
            <button class="button button-danger" id="auth-delete" style="margin-left:0.5rem;">Delete account</button>
            <script nonce="<?= csp_nonce() ?>">
                document.getElementById('auth-delete').addEventListener('click', function () {
                    if (!confirm('Delete your account and all associated data? This cannot be undone.')) return;
                    fetch('api/auth.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'delete' })
                    }).then(function (r) {
                        return r.json().then(function (j) {
                            if (!r.ok || !j.ok) throw new Error(j.error || 'Could not delete account.');
                            return j;
                        });
                    }).then(function () { location.reload(); })
                    .catch(function (err) { alert(err.message); });
                });
            </script>
                <script nonce="<?= csp_nonce() ?>">
                    document.getElementById('auth-signout').addEventListener('click', function () {
                        fetch('api/auth.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ action: 'logout' })
                        }).then(function () { location.reload(); });
                    });
                </script>
            </section>
        <?php else: ?>
            <section class="content-section">
                <h2>Sign in</h2>
                <p>Create a free account to carry your unlimited access across devices.</p>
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
                        var msg = form.querySelector('.auth-msg');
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
                            }).then(function () {
                                location.reload();
                            }).catch(function (err) {
                                msg.textContent = err.message;
                                buttons.forEach(function (b) { b.disabled = false; });
                            });
                        });
                    })();
                </script>
            </section>
        <?php endif; ?>

        <section class="content-section">
            <h2>Unlock unlimited chats</h2>
            <p>Free users get <?= usage_free_limit() ?> chats per device. Redeem an access code to unlock unlimited chat<?= $authUser !== null ? ' on your account' : '' ?>.</p>
            <form id="redeem-form" class="redeem-form">
                <input type="text" name="code" placeholder="Enter your access code" autocomplete="off">
                <button type="submit" class="button button-primary">Redeem</button>
            </form>
            <p class="redeem-msg" aria-live="polite"></p>
            <script nonce="<?= csp_nonce() ?>">
                (function () {
                    var form = document.getElementById('redeem-form');
                    if (!form) return;
                    var msg = form.querySelector('.redeem-msg');
                    form.addEventListener('submit', function (e) {
                        e.preventDefault();
                        var input = form.querySelector('input[name="code"]');
                        var btn = form.querySelector('button[type="submit"]');
                        var code = (input.value || '').trim();
                        if (!code) { msg.textContent = 'Enter your code.'; return; }
                        input.disabled = true;
                        if (btn) { btn.disabled = true; }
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
                            if (btn) { btn.disabled = false; }
                        });
                    });
                })();
            </script>
        </section>

        <?php if (monetize_donate_url() !== ''): ?>
            <section class="content-section">
                <h2>Give a one-time gift</h2>
                <p>No accounts, no subscription — just a thank-you that helps cover hosting, model costs and time. Any amount is appreciated.</p>
                <a class="button button-primary" href="<?= arena_escape(monetize_donate_url()) ?>" target="_blank" rel="noopener">Donate</a>
            </section>
        <?php endif; ?>

        <?php if (monetize_upi_id() !== ''): ?>
            <section class="content-section">
                <h2>Donate via UPI (India)</h2>
                <p>Pay directly to our UPI collect ID — instant, no gateway fees. Tap the button to open your UPI app, or scan the ID below.</p>
                <p><?= arena_escape(monetize_upi_id()) ?></p>
                <a class="button" href="<?= arena_escape(monetize_upi_deep_link()) ?>" target="_blank" rel="noopener">Pay via UPI</a>
            </section>
        <?php endif; ?>

        <?php if (env('RAZORPAY_KEY_ID') !== null && env('RAZORPAY_KEY_ID') !== ''): ?>
            <section class="content-section">
                <h2>Donate via Razorpay</h2>
                <p>Card, UPI, netbanking — instant, verified payments. Any amount is appreciated. Your unlimited access code is delivered right after payment.</p>
                <form id="razorpay-form" class="razorpay-form">
                    <input type="email" name="email" placeholder="Email for your access code" autocomplete="email" required>
                    <button type="submit" class="button button-primary" data-razorpay-btn data-amount="10000">Donate ₹100</button>
                    <p class="form-consent">Your email is used only to deliver your access code. We do not sell or share it.</p>
                </form>
                <div id="razorpay-result" class="razorpay-result" hidden></div>
            </section>
            <script src="assets/razorpay.js"></script>
            <script nonce="<?= csp_nonce() ?>">
                window.__RAZORPAY_KEY_ID = <?= json_encode(env('RAZORPAY_KEY_ID')) ?>;
            </script>
        <?php endif; ?>

        <?php if (monetize_service_url() !== ''): ?>
            <section class="content-section">
                <h2>Managed install &amp; priority support</h2>
                <p>Prefer not to set it up yourself? For a flat price I will get you self-hosted and answer your questions directly — deployment, custom models, tuning, and debugging.</p>
                <div class="support-offer-grid">
                    <div class="support-offer-card">
                        <h3>Starter</h3>
                        <p>Send, installed and verified on your server or VPS, with a walkthrough. Includes one support session.</p>
                    </div>
                    <div class="support-offer-card">
                        <h3>Priority support</h3>
                        <p>Direct help for a month: config changes, model setup, bug triage, and advice.</p>
                    </div>
                    <div class="support-offer-card">
                        <h3>Custom build</h3>
                        <p>Add a model, an arena, a branded look, or hook up your own providers.</p>
                    </div>
                </div>
                <a class="button button-primary" href="<?= arena_escape(monetize_service_url()) ?>" target="_blank" rel="noopener">Book a managed install</a>
            </section>
        <?php endif; ?>

        <section class="content-section">
            <h2>Bring your own key (BYOK)</h2>
            <p>Use your own OpenRouter, Groq, Gemini, or local Ollama endpoint. Your key stays in your browser's localStorage and is sent as an <code>X-API-Key</code> header on each request - it never touches the server database.</p>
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
                <input type="url" id="byok-endpoint" name="endpoint" placeholder="https://openrouter.ai/api/v1 or http://localhost:11434/v1" autocomplete="off">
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

                    var KEY = 'arena-byok-key';
                    var ENDPOINT = 'arena-byok-endpoint';
                    var PROVIDER = 'arena-byok-provider';

                    function read(key) {
                        try { return localStorage.getItem(key) || ''; } catch (_) { return ''; }
                    }
                    function write(key, value) {
                        try {
                            if (value) localStorage.setItem(key, value);
                            else localStorage.removeItem(key);
                        } catch (_) {}
                    }

                    function updateStatus() {
                        var k = read(KEY);
                        if (k) {
                            status.hidden = false;
                            statusText.textContent = 'BYOK active - your key is stored locally and sent with each request.';
                        } else {
                            status.hidden = true;
                        }
                    }

                    form.addEventListener('submit', function (e) {
                        e.preventDefault();
                        var k = (keyInput.value || '').trim();
                        if (!k) { msg.textContent = 'Enter your API key.'; return; }
                        write(KEY, k);
                        write(ENDPOINT, (endpointInput.value || '').trim());
                        write(PROVIDER, provider.value);
                        msg.textContent = 'Key saved. It will be used on your next chat request.';
                        updateStatus();
                        keyInput.value = '';
                    });

                    clearBtn.addEventListener('click', function () {
                        write(KEY, '');
                        write(ENDPOINT, '');
                        write(PROVIDER, '');
                        keyInput.value = '';
                        endpointInput.value = '';
                        msg.textContent = 'Key cleared.';
                        updateStatus();
                    });

                    // Restore saved values on load.
                    provider.value = read(PROVIDER) || 'openrouter';
                    keyInput.value = '';
                    endpointInput.value = read(ENDPOINT);
                    updateStatus();
                })();
            </script>
        </section>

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
