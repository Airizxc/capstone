<?php
/**
 * Backward-compatible redirect stub.
 * Redirects legacy links from attendance-tracker.php to event-attendance.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';

$queryString = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
header('Location: ' . BASE_URL . '/modules/cocurricular/pages/event-attendance.php' . $queryString, true, 302);
exit;
