<?php
declare(strict_types=1);

/**
 * Public MCP endpoint: /mcp (also reachable as /mcp.php).
 *
 * Apache/LiteSpeed rewrite /mcp to this file, which delegates to the
 * implementation in mcp-server/index.php. The mcp-server/ directory itself
 * stays blocked from direct web access by .htaccess and router.php.
 */
require __DIR__ . '/mcp-server/index.php';
