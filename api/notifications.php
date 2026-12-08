<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/notifications.php';
if (file_exists(ROOT_PATH . '/modules/cocurricular/includes/cocurricular-notifications.php')) {
    require_once ROOT_PATH . '/modules/cocurricular/includes/cocurricular-notifications.php';
}

header('Content-Type: application/json; charset=utf-8');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
    exit;
}

requireAuth();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $notifId = (int) ($_POST['notification_id'] ?? 0);
    $batchKey = (string) ($_POST['batch_key'] ?? '');
    smsMarkCurrentUserNotificationRead($notifId);
    smsMarkCurrentUserSyntheticNotificationRead($batchKey);
    if ($notifId > 0 && function_exists('cocurricularMarkNotificationRead')) {
        cocurricularMarkNotificationRead($notifId, (int) ($_SESSION['user_id'] ?? 0));
    }
}

$items = smsNotificationPayloadForCurrentUser();
echo json_encode([
    'ok' => true,
    'count' => count($items),
    'items' => $items,
]);
