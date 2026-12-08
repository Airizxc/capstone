<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();

if (getCurrentUserRoleKey() !== 'student') {
    http_response_code(403);
    exit('Student access is required.');
}

$studentUserId = (int) getCurrentUserId();
$token = trim((string) ($_GET['session'] ?? $_GET['token'] ?? $_GET['attendance_token'] ?? ''));
$eventId = (int) ($_GET['event_id'] ?? $_GET['event'] ?? 0);
$credential = $token !== '' ? $token : ($eventId > 0 ? (string) $eventId : '');

// Handle server-side POST fallback
$postResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'confirm') {
    requireCsrf($_POST['csrf_token'] ?? null);
    $submittedCred = trim((string) ($_POST['credential'] ?? $credential));
    $choice = strtolower(trim((string) ($_POST['response'] ?? 'yes')));
    $postResult = cocurricularSubmitStudentAttendance($submittedCred, $studentUserId, $choice);
    $credential = $submittedCred;
}

// Validate current attendance status
$validation = $credential !== '' ? cocurricularValidateStudentAttendance($credential, $studentUserId) : ['status' => 'invalid_code'];
$status = (string) ($validation['status'] ?? 'error');
$eventTitle = (string) ($validation['event_title'] ?? 'Event Attendance');
$clubName = (string) ($validation['club_name'] ?? '');
$sessionDate = (string) ($validation['session_date'] ?? '');
$timeRange = (string) ($validation['time_range'] ?? '');
$recordedStatus = (string) ($validation['attendance_status'] ?? '');
$responseLabel = (string) ($validation['response_label'] ?? ($recordedStatus === 'Present' ? 'Attended' : ($recordedStatus === 'Absent' ? 'Not Attended' : '')));

$pageTitle = 'Event Attendance';
$isStudentPortalView = true;
$activeModule = 'student_portal';
$activePage = 'student-club-membership';
$breadcrumbs = [
    ['label' => 'Student Portal', 'url' => BASE_URL . '/modules/student-portal/pages/dashboard.php'],
    ['label' => 'Event Attendance', 'url' => null],
];

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);
?>
<style>
.attendance-event-title {
    font-size: 1.4rem;
    font-weight: 800;
    color: var(--sms-heading, #0f172a);
    margin: 0.35rem 0 0.4rem;
    line-height: 1.3;
    letter-spacing: -0.02em;
}
.attendance-event-sub {
    font-size: 0.875rem;
    color: var(--sms-text-muted, #64748b);
    margin: 0 0 1.25rem;
}
.attendance-divider-line {
    border: 0;
    border-top: 1px solid var(--sms-border, #e2e8f0);
    margin: 1.25rem 0;
}
.attendance-question {
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--sms-heading, #1e293b);
    margin: 1rem 0 1.35rem;
}
.attendance-status-message {
    font-size: 0.92rem;
    color: var(--sms-text-muted, #475569);
    margin: 0 0 0.5rem;
}
.attendance-response-row {
    font-size: 1.08rem;
    color: var(--sms-heading, #0f172a);
}
.text-attended {
    color: var(--sms-success, #16a34a);
    font-weight: 800;
}
.text-not-attended {
    color: var(--sms-danger, #dc2626);
    font-weight: 800;
}
.attendance-nav-actions {
    margin-top: 1.5rem;
}
.attendance-alert {
    padding: 0.7rem 0.95rem;
    border-radius: 0.55rem;
    font-size: 0.85rem;
    margin-top: 1rem;
}
.attendance-alert.is-error {
    background-color: rgba(220, 38, 38, 0.12);
    color: var(--sms-danger, #991b1b);
    border: 1px solid rgba(220, 38, 38, 0.25);
}
.attendance-alert.is-success {
    background-color: rgba(22, 163, 74, 0.12);
    color: var(--sms-success, #166534);
    border: 1px solid rgba(22, 163, 74, 0.25);
}
</style>

<div class="cc-page">
<?php cocurricularRenderSubnav('student-club-membership'); ?>

<main class="cc-checkin-wrap">
    <div class="cc-checkin-card" id="studentAttendanceCard">
        <?php if ($status === 'ready' && !$postResult): ?>
            <!-- Ready to Confirm Attendance: Show Simple Question and Yes/No Buttons -->
            <span class="cc-badge cc-badge-primary attendance-eyebrow mb-2"><i class="fas fa-clipboard-check"></i> Event Attendance</span>
            <h1 class="attendance-event-title" id="eventTitleDisplay"><?= htmlspecialchars($eventTitle) ?></h1>
            <p class="attendance-event-sub" id="eventMetaDisplay"><?= htmlspecialchars($clubName) ?> &middot; <?= htmlspecialchars($sessionDate) ?><?= $timeRange ? ' &middot; ' . htmlspecialchars($timeRange) : '' ?></p>

            <hr class="attendance-divider-line">

            <div id="attendanceQuestionSection">
                <h2 class="attendance-question">Did you attend this event?</h2>

                <form id="attendanceConfirmForm" method="POST" action="">
                    <?= csrfField() ?>
                    <input type="hidden" name="credential" id="inputCredential" value="<?= htmlspecialchars($credential, ENT_QUOTES) ?>">
                    <input type="hidden" name="action" value="confirm">
                    <div class="cc-checkin-btn-group">
                        <button type="button" class="cc-checkin-choice cc-checkin-yes" id="btnYes" data-choice="yes">
                            <i class="fas fa-check" aria-hidden="true"></i> Yes, I Attended
                        </button>
                        <button type="button" class="cc-checkin-choice cc-checkin-no" id="btnNo" data-choice="no">
                            <i class="fas fa-times" aria-hidden="true"></i> No
                        </button>
                    </div>
                </form>
                <div id="attendanceAlert" class="attendance-alert" role="status" aria-live="polite" hidden></div>
            </div>

            <div id="attendanceSuccessSection" hidden>
                <div class="cc-checkin-status-box">
                    <p class="attendance-status-message" id="successStatusMessage"></p>
                    <div class="attendance-response-row">
                        <span>Response:</span>
                        <strong class="attendance-response-val" id="successResponseLabel"></strong>
                    </div>
                </div>
                <div class="attendance-nav-actions">
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="btn btn-primary btn-sm px-4">
                        <i class="fas fa-arrow-left me-1"></i> Back to My Club
                    </a>
                </div>
            </div>

        <?php elseif ($status === 'already_recorded' || ($postResult && ($postResult['status'] ?? '') === 'recorded')): ?>
            <!-- Already Responded / Recorded: Show Existing Response (NO Yes/No buttons) -->
            <?php
            $isAttended = ($postResult ? ($postResult['attendance_status'] ?? '') : $recordedStatus) === 'Present';
            $msg = $postResult
                ? ($isAttended ? 'Attendance recorded successfully.' : 'Your response has been recorded.')
                : 'You already responded to this event.';
            $dispLabel = $postResult ? ($postResult['response_label'] ?? ($isAttended ? 'Attended' : 'Not Attended')) : $responseLabel;
            ?>
            <span class="cc-badge cc-badge-success attendance-eyebrow mb-2"><i class="fas fa-check-circle"></i> Attendance Recorded</span>
            <h1 class="attendance-event-title"><?= htmlspecialchars($eventTitle) ?></h1>
            <p class="attendance-event-sub"><?= htmlspecialchars($clubName) ?> &middot; <?= htmlspecialchars($sessionDate) ?></p>

            <div class="cc-checkin-status-box">
                <p class="attendance-status-message"><?= htmlspecialchars($msg) ?></p>
                <div class="attendance-response-row">
                    <span>Response:</span>
                    <strong class="attendance-response-val <?= $isAttended ? 'text-attended' : 'text-not-attended' ?>">
                        <?= htmlspecialchars($dispLabel) ?>
                    </strong>
                </div>
            </div>

            <div class="attendance-nav-actions">
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="btn btn-primary btn-sm px-4">
                    <i class="fas fa-arrow-left me-1"></i> Back to My Club
                </a>
            </div>

        <?php elseif ($status === 'not_approved'): ?>
            <span class="cc-badge cc-badge-danger attendance-eyebrow mb-2"><i class="fas fa-ban"></i> Not Eligible</span>
            <h1 class="attendance-event-title"><?= htmlspecialchars($eventTitle) ?></h1>
            <div class="cc-checkin-status-box">
                <p class="attendance-status-message text-danger fw-semibold">You are not an approved participant for this event.</p>
                <p class="small text-muted mb-0">Only approved club members registered for this event can record attendance.</p>
            </div>
            <div class="attendance-nav-actions">
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="btn btn-outline-secondary btn-sm px-4">Back to My Club</a>
            </div>

        <?php elseif ($status === 'not_open'): ?>
            <span class="cc-badge cc-badge-warning attendance-eyebrow mb-2"><i class="fas fa-clock"></i> Not Yet Open</span>
            <h1 class="attendance-event-title"><?= htmlspecialchars($eventTitle) ?></h1>
            <div class="cc-checkin-status-box">
                <p class="attendance-status-message fw-semibold">Attendance is not yet open for this event.</p>
                <p class="small text-muted mb-0">Please check back once the scheduled check-in period begins.</p>
            </div>
            <div class="attendance-nav-actions">
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="btn btn-outline-secondary btn-sm px-4">Back to My Club</a>
            </div>

        <?php elseif ($status === 'closed' || $status === 'expired' || $status === 'finalized'): ?>
            <span class="cc-badge cc-badge-neutral attendance-eyebrow mb-2"><i class="fas fa-lock"></i> Session Closed</span>
            <h1 class="attendance-event-title"><?= htmlspecialchars($eventTitle) ?></h1>
            <div class="cc-checkin-status-box">
                <p class="attendance-status-message fw-semibold">Attendance is closed for this event.</p>
                <p class="small text-muted mb-0"><?= $status === 'finalized' ? 'This attendance session has been finalized.' : 'Submissions are no longer accepted.' ?></p>
            </div>
            <div class="attendance-nav-actions">
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="btn btn-outline-secondary btn-sm px-4">Back to My Club</a>
            </div>

        <?php else: ?>
            <span class="cc-badge cc-badge-neutral attendance-eyebrow mb-2"><i class="fas fa-calendar-times"></i> Event Attendance</span>
            <h1 class="attendance-event-title">Attendance Session</h1>
            <div class="cc-checkin-status-box">
                <p class="attendance-status-message text-muted">Attendance session not found or invalid.</p>
                <p class="small text-muted mb-0">Please access attendance directly from your club activities or announcements.</p>
            </div>
            <div class="attendance-nav-actions">
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="btn btn-outline-secondary btn-sm px-4">Back to My Club</a>
            </div>
        <?php endif; ?>
    </div>
</main>
</div>

<script>
(() => {
    const btnYes = document.getElementById('btnYes');
    const btnNo = document.getElementById('btnNo');
    const form = document.getElementById('attendanceConfirmForm');
    const questionSection = document.getElementById('attendanceQuestionSection');
    const successSection = document.getElementById('attendanceSuccessSection');
    const successMessage = document.getElementById('successStatusMessage');
    const successLabel = document.getElementById('successResponseLabel');
    const alertBox = document.getElementById('attendanceAlert');
    const endpoint = '<?= htmlspecialchars(BASE_URL . '/modules/cocurricular/pages/student-attendance-process.php', ENT_QUOTES) ?>';
    const csrfToken = '<?= e(csrfToken()) ?>';
    const credential = '<?= htmlspecialchars($credential, ENT_QUOTES) ?>';

    if (!btnYes || !btnNo) return;

    let isSubmitting = false;

    const handleChoice = async (choice) => {
        if (isSubmitting) return;
        isSubmitting = true;

        btnYes.disabled = true;
        btnNo.disabled = true;

        if (alertBox) {
            alertBox.hidden = true;
            alertBox.textContent = '';
            alertBox.className = 'attendance-alert';
        }

        try {
            const body = new URLSearchParams({
                action: 'confirm',
                credential: credential,
                response: choice,
                csrf_token: csrfToken
            });

            const res = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: body
            });

            const data = await res.json();

            if (res.ok && data.status === 'recorded') {
                // Successful submission
                const isAttended = choice === 'yes';
                questionSection.hidden = true;
                successSection.hidden = false;

                successMessage.textContent = isAttended
                    ? 'Attendance recorded successfully.'
                    : 'Your response has been recorded.';

                successLabel.textContent = isAttended ? 'Attended' : 'Not Attended';
                successLabel.className = 'attendance-response-val ' + (isAttended ? 'text-attended' : 'text-not-attended');

                // Update eyebrow heading
                const eyebrow = document.querySelector('#studentAttendanceCard .attendance-eyebrow');
                if (eyebrow) eyebrow.textContent = 'Attendance Recorded';

            } else if (data.status === 'already_recorded') {
                // Already recorded
                questionSection.hidden = true;
                successSection.hidden = false;

                const recordedStatus = data.attendance_status || (data.response_label === 'Attended' ? 'Present' : 'Absent');
                const isAttended = recordedStatus === 'Present';

                successMessage.textContent = 'You already responded to this event.';
                successLabel.textContent = isAttended ? 'Attended' : 'Not Attended';
                successLabel.className = 'attendance-response-val ' + (isAttended ? 'text-attended' : 'text-not-attended');

                const eyebrow = document.querySelector('#studentAttendanceCard .attendance-eyebrow');
                if (eyebrow) eyebrow.textContent = 'Attendance Recorded';

            } else {
                throw new Error(data.message || 'Unable to record attendance response.');
            }
        } catch (err) {
            if (alertBox) {
                alertBox.textContent = err.message || 'An error occurred. Please try again.';
                alertBox.className = 'attendance-alert is-error';
                alertBox.hidden = false;
            }
            btnYes.disabled = false;
            btnNo.disabled = false;
            isSubmitting = false;
        }
    };

    btnYes.addEventListener('click', () => handleChoice('yes'));
    btnNo.addEventListener('click', () => handleChoice('no'));
})();
</script>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
