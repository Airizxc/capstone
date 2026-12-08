<?php
/**
 * OSA-only attendance process endpoint. The tracker UI can consume this later.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

header('Content-Type: application/json; charset=utf-8');

try {
    requireAuth();
    $userId = (int) getCurrentUserId();
    $isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff', 'superadmin'], 'cocurricular');
    $userRole = getCurrentUserRoleKey();
    $isFacultyUser = in_array($userRole, ['faculty', 'adviser'], true);

    if (!$isOsaAdmin && !$isFacultyUser) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Unauthorized.'], JSON_THROW_ON_ERROR);
        exit;
    }

    $eventId = (int) ($_POST['event_id'] ?? $_GET['event_id'] ?? 0);
    $attendanceId = (int) ($_POST['attendance_id'] ?? $_GET['attendance_id'] ?? 0);

    // If attendance_id is provided, resolve session from database and verify event_id match
    if ($attendanceId > 0) {
        $session = cocurricularGetAttendanceSession($attendanceId);
        if (!$session) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Attendance session not found.'], JSON_THROW_ON_ERROR);
            exit;
        }
        if ($eventId <= 0) {
            $eventId = (int) $session['event_id'];
        } elseif ((int) $session['event_id'] !== $eventId) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Attendance session does not match event.'], JSON_THROW_ON_ERROR);
            exit;
        }
    }

    if ($eventId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'A valid event is required.'], JSON_THROW_ON_ERROR);
        exit;
    }

    // Authoritative event and club lookup from database
    $event = cocurricularGetEventById($eventId);
    if (!$event) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Event not found.'], JSON_THROW_ON_ERROR);
        exit;
    }

    $eventClubId = (int) $event['club_id'];

    // Verify submitted club_id matches event club_id if supplied
    $submittedClubId = isset($_POST['club_id']) ? (int) $_POST['club_id'] : (isset($_GET['club_id']) ? (int) $_GET['club_id'] : null);
    if ($submittedClubId !== null && $submittedClubId > 0 && $submittedClubId !== $eventClubId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Event does not belong to the specified club.'], JSON_THROW_ON_ERROR);
        exit;
    }

    // Critical Authorization Rule: Faculty Advisers may manage attendance ONLY for clubs assigned to them
    if (!$isOsaAdmin && !cocurricularIsFacultyAdviserOfClub($userId, $eventClubId)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Unauthorized: You are not authorized to manage attendance for this club.'], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $session = $attendanceId > 0 ? cocurricularGetAttendanceSession($attendanceId) : null;
        echo json_encode([
            'success' => true,
            'session' => $session,
            'sessions' => cocurricularFetchAttendanceSessions($eventId),
            'roster' => $session ? cocurricularFetchAttendanceRoster($attendanceId) : [],
            'summary' => $session ? cocurricularGetAttendanceSummary($attendanceId) : [],
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    // Require CSRF validation for state-changing attendance actions
    requireCsrf($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);

    $action = (string) ($_POST['action'] ?? '');
    $result = match ($action) {
        'create' => cocurricularCreateAttendanceSession($eventId, $userId, [
            'club_id' => $eventClubId,
            'location' => trim((string) ($_POST['location'] ?? '')),
            'session_date' => trim((string) ($_POST['session_date'] ?? '')),
            'session_start_time' => trim((string) ($_POST['session_start_time'] ?? '')),
            'session_end_time' => trim((string) ($_POST['session_end_time'] ?? '')),
            'attendance_open_at' => trim((string) ($_POST['attendance_open_at'] ?? '')),
            'attendance_deadline' => trim((string) ($_POST['attendance_deadline'] ?? '')),
            'attendance_method' => trim((string) ($_POST['attendance_method'] ?? '')),
        ]),
        'open' => (function () use ($attendanceId, $userId): array {
            if ($attendanceId <= 0) {
                return ['status' => 'not_found'];
            }
            $session = cocurricularGetAttendanceSession($attendanceId);
            if (!$session) {
                return ['status' => 'not_found'];
            }
            return cocurricularOpenAttendance($attendanceId, $userId);
        })(),
        'mark' => (function () use ($attendanceId, $userId): array {
            if ($attendanceId <= 0) {
                return ['status' => 'not_found'];
            }
            return cocurricularUpdateAttendanceRecord(
                $attendanceId,
                (int) ($_POST['record_id'] ?? 0),
                $userId,
                (string) ($_POST['attendance_status'] ?? ''),
                isset($_POST['remarks']) ? trim((string) $_POST['remarks']) : null
            );
        })(),
        'close' => $attendanceId > 0 ? cocurricularCloseAttendance($attendanceId) : ['status' => 'not_found'],
        'finalize' => $attendanceId > 0 ? cocurricularFinalizeAttendance($attendanceId) : ['status' => 'not_found'],
        default => ['status' => 'invalid_action'],
    };

    $okStatuses = ['created', 'existing', 'open', 'updated', 'closed', 'finalized'];
    $ok = in_array((string) ($result['status'] ?? ''), $okStatuses, true);
    if (!$ok) {
        http_response_code(match ($result['status'] ?? '') {
            'invalid_event', 'not_found', 'invalid_action' => 400,
            'no_approved_participants', 'closed', 'expired', 'finalized', 'still_open', 'closed_or_missing', 'invalid_transition', 'invalid_configuration' => 409,
            default => 500,
        });
    }
    $effectiveAttendanceId = (int) ($result['session_id'] ?? $result['session']['id'] ?? $result['id'] ?? $attendanceId);
    echo json_encode([
        'success' => $ok,
        'status' => $result['status'] ?? 'error',
        'message' => $result['message'] ?? ($ok ? 'Attendance action processed successfully.' : 'Unable to process attendance action.'),
        'session_id' => $effectiveAttendanceId,
        'session' => $result['session'] ?? ($effectiveAttendanceId > 0 ? cocurricularGetAttendanceSession($effectiveAttendanceId) : null),
        'sessions' => cocurricularFetchAttendanceSessions($eventId),
        'roster' => $ok && $effectiveAttendanceId > 0 ? cocurricularFetchAttendanceRoster($effectiveAttendanceId) : [],
        'summary' => $ok && $effectiveAttendanceId > 0 ? cocurricularGetAttendanceSummary($effectiveAttendanceId) : [],
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    error_log('Cocurricular attendance process error: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to process attendance.'], JSON_THROW_ON_ERROR);
}
