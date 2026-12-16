<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261216_funding_refunded.sql.
 *
 * The refunded column was added to the CREATE TABLE in
 * 20261216_funding.sql after that migration had already been applied on
 * deployed databases, so those databases never received it. This
 * follow-up migration adds it introspectively (a no-op on fresh installs
 * where schema.sql already includes the column).
 */
return [
    [
        'add_column' => [
            'supporters' => [
                'refunded' => 'INTEGER NOT NULL DEFAULT 0',
            ],
        ],
    ],
];
