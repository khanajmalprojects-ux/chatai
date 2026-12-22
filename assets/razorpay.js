/* Razorpay Standard Checkout for donations + access-code delivery (support page). */
(function () {
    'use strict';

    var form = document.getElementById('razorpay-form');
    if (!form) {
        return;
    }
    var btn = form.querySelector('[data-razorpay-btn]');
    var result = document.getElementById('razorpay-result');
    if (!btn || !result) {
        return;
    }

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

    function createOrder(amount, email) {
        return fetch('api/create-order.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ amount: amount, email: email || '' })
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

        var msg = document.createElement('p');
        msg.textContent = j.message || 'Payment verified. Thank you!';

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

    var defaultLabel = btn.textContent;

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var email = (emailInput.value || '').trim();
        if (!email) {
            emailInput.focus();
            return;
        }
        var amount = parseInt(btn.getAttribute('data-amount'), 10);
        if (isNaN(amount) || amount < 100) {
            amount = 10000; // default ₹100
        }

        btn.disabled = true;
        btn.textContent = 'Starting…';

        loadCheckout()
            .then(function () { return createOrder(amount, email); })
            .then(function (order) {
                var rzp = new Razorpay({
                    key: keyId,
                    amount: order.amount,
                    currency: order.currency || 'INR',
                    name: 'chataiopensource',
                    description: 'Donation · unlimited access code',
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
                            btn.disabled = false;
                            btn.textContent = defaultLabel;
                        });
                    },
                    modal: {
                        ondismiss: function () {
                            btn.disabled = false;
                            btn.textContent = defaultLabel;
                        }
                    }
                });
                rzp.open();
            })
            .catch(function (e) {
                alert(e.message);
                btn.disabled = false;
                btn.textContent = defaultLabel;
            });
    });
})();
