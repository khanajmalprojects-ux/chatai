<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261226_paid_orders_plan.sql.
 *
 * Adds paid_orders.plan_type when missing (schema.sql includes it on fresh
 * installs). Idempotent via migrate_add_columns().
 */
return [
    'when' => static function (object $pdo): bool {
        $cols = migrate_columns($pdo, 'paid_orders');
        return !in_array('plan_type', $cols, true);
    },
    'sql' => static function (object $pdo): bool {
        return false;
    },
    'steps' => [
        [
            'add_column' => [
                'paid_orders' => [
                    'plan_type' => "TEXT NOT NULL DEFAULT 'lifetime'",
                ],
            ],
        ],
    ],
];
