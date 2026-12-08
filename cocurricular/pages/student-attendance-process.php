<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

header('Content-Type: application/json; charset=utf-8');

try {
    requireAuth();
    if (getCurrentUserRoleKey() !== 'student') {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Student access is required.'], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Attendance submission must use POST.'], JSON_THROW_ON_ERROR);
        exit;
    }

    requireCsrf($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);

    // Application-level rate limiting for repeated invalid attendance attempts
    $nowTime = time();
    $lockoutUntil = (int) ($_SESSION['att_lockout_until'] ?? 0);
    if ($lockoutUntil > $nowTime) {
        $remaining = $lockoutUntil - $nowTime;
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => "Too many invalid attempts. Please wait {$remaining} seconds."], JSON_THROW_ON_ERROR);
        exit;
    }

    $credential = trim((string) ($_POST['credential'] ?? $_POST['event_id'] ?? $_POST['session'] ?? $_POST['token'] ?? $_POST['attendance_code'] ?? ''));
    $action = strtolower(trim((string) ($_POST['action'] ?? 'confirm')));
    $choice = strtolower(trim((string) ($_POST['response'] ?? $_POST['choice'] ?? 'yes')));

    $messages = [
        'invalid_code' => 'Attendance session not found or invalid.',
        'not_open' => 'Attendance is not yet open for this event.',
        'expired' => 'The attendance deadline has passed.',
        'closed' => 'Attendance is closed for this event.',
        'finalized' => 'Attendance has already been finalized.',
        'not_approved' => 'You are not an approved participant for this event.',
        'already_recorded' => 'You already responded to this event.',
        'error' => 'Unable to process your attendance request right now. Please try again.',
    ];

    if ($action === 'validate') {
        $result = cocurricularValidateStudentAttendance($credential, (int) getCurrentUserId());
        $context = cocurricularResolveAttendanceContext($credential);
        $clubId = (int) ($context['club_id'] ?? 0);
        $status = (string) ($result['status'] ?? 'error');
        $response = [
            'success' => in_array($status, ['ready', 'already_recorded'], true),
            'status' => $status,
            'message' => $messages[$status] ?? $messages['error'],
            'event' => $result['event_title'] ?? null,
            'club' => $result['club_name'] ?? null,
            'date' => $result['session_date'] ?? null,
            'time' => $result['time_range'] ?? null,
            'location' => $result['location'] ?? null,
            'recorded_at' => $result['marked_at'] ?? null,
            'attendance_status' => $result['attendance_status'] ?? null,
            'response_label' => $result['response_label'] ?? (($result['attendance_status'] ?? '') === 'Present' ? 'Attended' : (($result['attendance_status'] ?? '') === 'Absent' ? 'Not Attended' : null)),
            'open_at' => $result['open_at'] ?? null,
            'attendance_id' => $context['attendance_id'] ?? null,
            'event_id' => $context['event_id'] ?? null,
            'club_id' => $clubId ?: null,
            'return_url' => $clubId > 0
                ? BASE_URL . '/modules/cocurricular/pages/my-club.php?club_id=' . $clubId
                : BASE_URL . '/modules/cocurricular/pages/student-club-membership.php',
        ];
        if (!in_array($status, ['ready', 'already_recorded'], true)) {
            if ($status === 'invalid_code') {
                $fails = (int) ($_SESSION['att_failed_attempts'] ?? 0) + 1;
                $_SESSION['att_failed_attempts'] = $fails;
                if ($fails >= 10) {
                    $_SESSION['att_lockout_until'] = time() + 60;
                    $_SESSION['att_failed_attempts'] = 0;
                }
            }
            http_response_code(in_array($status, ['invalid_code', 'not_open', 'expired', 'closed', 'finalized', 'not_approved'], true) ? 409 : 500);
        } else {
            unset($_SESSION['att_failed_attempts'], $_SESSION['att_lockout_until']);
        }
        echo json_encode($response, JSON_THROW_ON_ERROR);
        exit;
    }

    $result = cocurricularSubmitStudentAttendance($credential, (int) getCurrentUserId(), $choice);
    $context = cocurricularResolveAttendanceContext($credential);
    $clubId = (int) ($context['club_id'] ?? 0);
    $status = (string) ($result['status'] ?? 'error');
    if (!in_array($status, ['recorded', 'already_recorded'], true)) {
        if ($status === 'invalid_code') {
            $fails = (int) ($_SESSION['att_failed_attempts'] ?? 0) + 1;
            $_SESSION['att_failed_attempts'] = $fails;
            if ($fails >= 10) {
                $_SESSION['att_lockout_until'] = time() + 60;
                $_SESSION['att_failed_attempts'] = 0;
            }
        }
        http_response_code(in_array($status, ['invalid_code', 'not_open', 'expired', 'closed', 'finalized', 'not_approved'], true) ? 409 : 500);
    } else {
        unset($_SESSION['att_failed_attempts'], $_SESSION['att_lockout_until']);
    }

    $isYes = in_array($choice, ['yes', 'present', '1', 'true'], true);
    $successMessage = $isYes ? 'Attendance recorded successfully.' : 'Your response has been recorded.';
    $responseLabel = ($result['response_label'] ?? null) ?: (($result['attendance_status'] ?? '') === 'Present' ? 'Attended' : 'Not Attended');

    echo json_encode([
        'success' => $status === 'recorded',
        'status' => $status,
        'message' => $status === 'recorded' ? $successMessage : ($messages[$status] ?? $messages['error']),
        'response_label' => $responseLabel,
        'event' => $result['event_title'] ?? null,
        'club' => $result['club_name'] ?? null,
        'date' => $result['session_date'] ?? null,
        'time' => $result['time_range'] ?? null,
        'location' => $result['location'] ?? null,
        'recorded_at' => $result['marked_at'] ?? null,
        'attendance_status' => $result['attendance_status'] ?? null,
        'attendance_id' => $context['attendance_id'] ?? null,
        'event_id' => $context['event_id'] ?? null,
        'club_id' => $clubId ?: null,
        'return_url' => $clubId > 0
            ? BASE_URL . '/modules/cocurricular/pages/my-club.php?club_id=' . $clubId
            : BASE_URL . '/modules/cocurricular/pages/student-club-membership.php',
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    error_log('Student attendance error: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to process your attendance request right now. Please try again.'], JSON_THROW_ON_ERROR);
}
