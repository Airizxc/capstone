<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

$isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
if ($isAjax) {
    header('Content-Type: application/json; charset=utf-8');
}
$respondError = function (int $httpCode, string $message, ?array $app = null) use ($isAjax): void {
    http_response_code($httpCode);
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    }
    $returnTo = trim((string) ($_POST['return_to'] ?? ''));
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $clubId = isset($app['club_id']) ? (int) $app['club_id'] : 0;
    if ($returnTo === 'faculty-adviser' || str_contains($referer, 'faculty-adviser.php')) {
        $clubQuery = $clubId > 0 ? ('?club_id=' . $clubId . '&tab=members&error=' . urlencode($message)) : ('?tab=members&error=' . urlencode($message));
        header('Location: ' . BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php' . $clubQuery);
    } else {
        header('Location: ' . BASE_URL . '/modules/cocurricular/pages/membership-applications.php?error=' . urlencode($message));
    }
    exit;
};

try {
    requireAuth();
    $currentUserId = getCurrentUserId();
    if ($currentUserId <= 0) {
        $respondError(401, 'Unauthenticated.');
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $respondError(405, 'Method not allowed.');
    }

    // Support JSON payload if $_POST is empty
    if (empty($_POST) && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        $raw = json_decode((string) file_get_contents('php://input'), true);
        if (is_array($raw)) {
            $_POST = $raw;
        }
    }

    requireCsrf($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);

    $applicationId = (int) ($_POST['application_id'] ?? 0);
    $action = trim((string) ($_POST['action'] ?? ''));
    if ($applicationId <= 0 || !in_array($action, ['approve', 'reject'], true)) {
        $respondError(400, 'Invalid application or action.');
    }

    $application = cocurricularGetMembershipApplication($applicationId);
    if (!$application) {
        $respondError(404, 'Application or club not found.');
    }

    // Authorization: Must be assigned Faculty Adviser for this club OR OSA / OSA Staff / Superadmin
    $isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff', 'superadmin', 'sms_admin'], 'cocurricular')
        || in_array(getCurrentUserRoleKey(), ['osa', 'staff', 'superadmin', 'sms_admin'], true);
    $isAssignedAdviser = cocurricularIsFacultyAdviserOfClub($currentUserId, (int) $application['club_id']);

    if (!$isOsaAdmin && !$isAssignedAdviser) {
        $respondError(403, 'Unauthorized: You are not authorized to review applications for this club.', $application);
    }

    if ($application['status'] !== 'Pending') {
        $respondError(409, 'Only pending applications can be reviewed.', $application);
    }

    $status = $action === 'approve' ? 'Approved' : 'Rejected';
    $rejectionReason = ($action === 'reject') ? trim((string) ($_POST['rejection_reason'] ?? '')) : null;

    if (!cocurricularUpdateMembershipApplicationStatus($applicationId, $status, $currentUserId, $rejectionReason)) {
        $respondError(409, 'Application was already reviewed or could not be updated.', $application);
    }

    // Trigger automatic notification (Database committed first, FCM dispatched secondary)
    if ($status === 'Approved') {
        cocurricularNotifyMembershipApproved($applicationId);
    } else {
        cocurricularNotifyMembershipRejected($applicationId);
    }

    if (!$isAjax) {
        $returnTo = trim((string) ($_POST['return_to'] ?? ''));
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        if ($returnTo === 'faculty-adviser' || strpos($referer, 'faculty-adviser.php') !== false) {
            header('Location: ' . BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php?club_id=' . (int) $application['club_id'] . '&tab=members&reviewed=1');
        } else {
            header('Location: ' . BASE_URL . '/modules/cocurricular/pages/membership-applications.php?reviewed=1');
        }
        exit;
    }
    echo json_encode(['success' => true, 'status' => $status, 'application_id' => $applicationId]);
} catch (Throwable $exception) {
    error_log('Cocurricular OSA application error: ' . $exception->getMessage());
    $respondError(500, 'Unable to process application.', $application ?? null);
}
