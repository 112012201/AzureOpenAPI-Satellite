<?php
/**
 * Legacy endpoint: /status (previously /status.php).
 * New integrations should use /v1/status and /v1/health.
 */

define('SATAPI_LEGACY_ROUTE', 'status');
require __DIR__ . '/index.php';
