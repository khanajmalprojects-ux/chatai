<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261216_payment_orders.sql.
 *
 * The .sql half creates the payment_orders and payment_refunds tables
 * idempotently, so there is nothing to add or introspect here. The empty
 * step list is what tells the migration runner that the .sql half was
 * the whole migration.
 */
return [];
