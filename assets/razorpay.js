/* Razorpay Standard Checkout for donations + access-code delivery (support page). */
(function () {
    'use strict';

    var form = document.getElementById('razorpay-form');
    if (!form) {
        return;
    }
    var buttons = form.querySelectorAll('[data-razorpay-btn]');
    var result = document.getElementById('razorpay-result');
    if (!buttons.length || !result) {
        return;
    }
    var lastButton = buttons[0];
    buttons.forEach(function (b) {
        b.addEventListener('click', function () { lastButton = b; });
    });

    var keyId = window.__RAZORPAY_KEY_ID || '';
    if (!keyId) {
        return;
    }

    var emailInput = form.querySelector('input[name="email"]');
    if (!emailInput) {
        return;
    }

    function loadCheckout() {
        if (window.Razorpay) {
            return Promise.resolve();
        }
        return new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = 'https://checkout.razorpay.com/v1/checkout.js';
            s.onload = resolve;
            s.onerror = function () { reject(new Error('Could not load the payment script.')); };
            document.head.appendChild(s);
        });
    }

    function createOrder(amount, email, purpose) {
        var payload = { purpose: purpose || 'donation', email: email || '' };
        if (payload.purpose === 'donation') {
            payload.amount = amount;
        }
        return fetch('api/create-order.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        }).then(function (r) {
            return r.json().then(function (j) {
                if (!r.ok || !j.ok) {
                    throw new Error(j.error || 'Could not start the payment.');
                }
                return j;
            });
        });
    }

    function verifyPayment(payload) {
        return fetch('api/verify-payment.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        }).then(function (r) {
            return r.json().then(function (j) {
                if (!r.ok || !j.ok) {
                    throw new Error(j.error || 'Could not verify the payment.');
                }
                return j;
            });
        });
    }

    function showSuccess(j) {
        result.hidden = false;
        result.replaceChildren();

        var isMonthly = j.purpose === 'monthly' || j.plan === 'monthly';

        var msg = document.createElement('p');
        msg.textContent = j.message || 'Payment verified. Thank you!';
        msg.className = 'razorpay-success-msg';

        if (isMonthly) {
            // Monthly plan: access is already active, show expiry prominently.
            var activeBadge = document.createElement('div');
            activeBadge.className = 'pass-active-badge';
            activeBadge.innerHTML = '✓ Thank-you gift is <strong>active</strong> — unlimited AI for 30 days';

            var expiryNote = document.createElement('p');
            expiryNote.className = 'pass-expiry-note';
            expiryNote.textContent = j.expires_display
                ? 'Valid until ' + j.expires_display + '. No action needed — you can chat immediately.'
                : 'Your unlimited access is active now.';

            var box = document.createElement('div');
            box.className = 'access-code-box';
            var title = document.createElement('strong');
            title.textContent = 'Save this code — use it to activate on another device';
            var codeDiv = document.createElement('div');
            codeDiv.className = 'access-code';
            codeDiv.id = 'access-code';
            codeDiv.textContent = String(j.code || '');
            var copyBtn = document.createElement('button');
            copyBtn.type = 'button';
            copyBtn.className = 'button button-secondary';
            copyBtn.id = 'copy-code';
            copyBtn.textContent = 'Copy';
            box.append(title, codeDiv, copyBtn);

            result.append(msg, activeBadge, expiryNote, box);
            form.hidden = true;
            copyBtn.addEventListener('click', function () {
                var range = document.createRange();
                range.selectNodeContents(codeDiv);
                var sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
                copyBtn.textContent = 'Copied';
            });
            return;
        }

        // Lifetime pass / donation: show code with redeem instructions.
        var box = document.createElement('div');
        box.className = 'access-code-box';
        var title = document.createElement('strong');
        title.textContent = 'Your access code';
        var codeDiv = document.createElement('div');
        codeDiv.className = 'access-code';
        codeDiv.id = 'access-code';
        codeDiv.textContent = String(j.code || '');
        var copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'button button-secondary';
        copyBtn.id = 'copy-code';
        copyBtn.textContent = 'Copy';
        box.append(title, codeDiv, copyBtn);

        var hint = document.createElement('p');
        hint.className = 'access-code-hint';
        hint.append(document.createTextNode('Redeem it on the '));
        var link = document.createElement('a');
        link.href = 'support.php';
        link.textContent = 'support page';
        hint.append(link, document.createTextNode(' or keep it safe — it unlocks unlimited chats on one device.'));

        result.append(msg, box, hint);
        form.hidden = true;
        copyBtn.addEventListener('click', function () {
            var range = document.createRange();
            range.selectNodeContents(codeDiv);
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
            copyBtn.textContent = 'Copied';
        });
        // Re-show the form if the user clicks back onto the page.
        emailInput.value = '';
    }

    function resetButtons() {
        buttons.forEach(function (b) {
            b.disabled = false;
            if (!b.getAttribute('data-label')) {
                b.setAttribute('data-label', b.textContent);
            }
            b.textContent = b.getAttribute('data-label');
        });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var submitter = e.submitter || lastButton || buttons[0];
        var email = (emailInput.value || '').trim();
        if (!email) {
            emailInput.focus();
            return;
        }
        var purpose = submitter.getAttribute('data-purpose') || 'donation';
        var amount = parseInt(submitter.getAttribute('data-amount'), 10);
        if (purpose === 'donation' && (isNaN(amount) || amount < 100)) {
            amount = 10000; // default ₹100
        }

        buttons.forEach(function (b) { b.disabled = true; });
        submitter.textContent = 'Starting…';

        loadCheckout()
            .then(function () { return createOrder(amount, email, purpose); })
            .then(function (order) {
                var rzp = new Razorpay({
                    key: keyId,
                    amount: order.amount,
                    currency: order.currency || 'INR',
                    name: 'chataiopensource',
                    description: order.description || (purpose === 'monthly'
                        ? 'Donation · thank you! 30 days unlimited AI (non-refundable)'
                        : purpose === 'unlock'
                            ? 'Unlimited Pass · unlimited chats forever'
                            : 'Donation · unlimited access code'),
                    order_id: order.order_id,
                    prefill: { email: email },
                    handler: function (res) {
                        verifyPayment({
                            razorpay_order_id: res.razorpay_order_id,
                            razorpay_payment_id: res.razorpay_payment_id,
                            razorpay_signature: res.razorpay_signature,
                            email: email
                        }).then(showSuccess).catch(function (e) {
                            alert('Payment received, but code delivery failed: ' + e.message);
                            form.hidden = false;
                            resetButtons();
                        });
                    },
                    modal: {
                        ondismiss: function () {
                            resetButtons();
                        }
                    }
                });
                rzp.open();
            })
            .catch(function (e) {
                alert(e.message);
                resetButtons();
            });
    });
})();
