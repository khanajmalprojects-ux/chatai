<?php
/**
 * Monthly plan migration PHP half.
 *
 * Adds columns that may already exist on databases that ran earlier
 * experimental migrations. All adds are idempotent via migrate_add_columns().
 */
return [
    'when' => static function (object $pdo): bool {
        // Run when either access_codes.plan_type or payment_orders.plan_type
        // is missing. Fresh installs with 20261224 already have expires_at.
        $acCols = migrate_columns($pdo, 'access_codes');
        $poCols = migrate_columns($pdo, 'payment_orders');
        $paidCols = migrate_columns($pdo, 'paid_orders');
        return !in_array('plan_type', $acCols, true)
            || !in_array('plan_type', $poCols, true)
            || !in_array('plan_type', $paidCols, true)
            || !in_array('expires_at', $acCols, true);
    },
    'sql' => static function (object $pdo): bool {
        // Skip the .sql ALTER TABLE statements that add already-present columns.
        return false;
    },
    'steps' => [
        [
            'add_column' => [
                'access_codes' => [
                    'expires_at' => 'DATETIME',
                    'plan_type'  => "TEXT NOT NULL DEFAULT 'lifetime'",
                ],
                'payment_orders' => [
                    'plan_type' => "TEXT NOT NULL DEFAULT 'lifetime'",
                ],
                'paid_orders' => [
                    'plan_type' => "TEXT NOT NULL DEFAULT 'lifetime'",
                ],
            ],
        ],
        [
            'sql' => "CREATE INDEX IF NOT EXISTS idx_access_codes_expires ON access_codes(expires_at)",
        ],
        [
            'sql' => "CREATE INDEX IF NOT EXISTS idx_access_codes_plan ON access_codes(plan_type)",
        ],
        [
            'sql' => "CREATE INDEX IF NOT EXISTS idx_payment_orders_plan ON payment_orders(plan_type)",
        ],
        [
            'sql' => "CREATE INDEX IF NOT EXISTS idx_paid_orders_plan ON paid_orders(plan_type)",
        ],
    ],
];
