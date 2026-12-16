-- chataiopensource migration: 20261216_payment_orders.sql
--
-- Local order tracking for Razorpay payments.
--
-- Razorpay's payment.captured webhook contains ONLY the payment entity
-- (no order entity, no receipt field). The payment entity carries
-- order_id, which is the reliable join key. This table records every
-- order created via api/create-order.php so the webhook can classify
-- a payment by looking up its own order record.
--
-- payment_refunds tracks processed refund IDs for idempotency:
-- Razorpay can redeliver the same refund.processed webhook, and the
-- UNIQUE constraint on refund_id prevents double-subtraction.
--
-- Apply with: php migrate.php

CREATE TABLE IF NOT EXISTS payment_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id TEXT NOT NULL UNIQUE,
    purpose TEXT NOT NULL DEFAULT 'donation',
    amount_paise INTEGER NOT NULL DEFAULT 0,
    receipt TEXT,
    email TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_payment_orders_order ON payment_orders(order_id);

CREATE TABLE IF NOT EXISTS payment_refunds (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    refund_id TEXT NOT NULL UNIQUE,
    payment_id TEXT NOT NULL,
    amount_paise INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
