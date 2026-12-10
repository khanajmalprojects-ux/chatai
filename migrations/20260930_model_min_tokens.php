<?php
declare(strict_types=1);

/**
 * PHP half: per-model minimum output budget.
 *
 * Diffusion-style models (e.g. Inception Mercury 2.5) spend the first tokens
 * on latent steps and return an empty response when the request budget is too
 * small. min_output_tokens lets a row declare the floor it needs; the payload
 * builder enforces it. Introspected via PRAGMA table_info(), so fresh installs
 * (schema.sql) and re-runs are no-ops.
 */
return [
    [
        'add_column' => [
            'models' => [
                'min_output_tokens' => 'INTEGER',
            ],
        ],
    ],
];
