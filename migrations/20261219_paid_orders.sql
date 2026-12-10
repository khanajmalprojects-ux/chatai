-- Paid access-code orders: links a Razorpay order to the code generated for it,
-- so a verified payment is idempotent and the same code is re-delivered.

CREATE TABLE IF NOT EXISTS paid_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id TEXT NOT NULL UNIQUE,
    payment_id TEXT,
    email TEXT,
    code TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_paid_orders_email ON paid_orders(email);
