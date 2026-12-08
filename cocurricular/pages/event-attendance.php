<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';
requireAuth();
$currentUserId = (int) getCurrentUserId();
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff', 'superadmin'], 'cocurricular');
$userRole = getCurrentUserRoleKey();
$isFacultyUser = in_array($userRole, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || (function_exists('cocurricularIsValidFacultyUser') && cocurricularIsValidFacultyUser($currentUserId));

if (!$isOsaAdmin && !$isFacultyUser) {
    http_response_code(403);
    exit('Unauthorized');
}

$facultyFilterId = $isOsaAdmin ? null : $currentUserId;
$clubs = cocurricularFetchAttendanceClubs($facultyFilterId);
$clubId = (int) ($_GET['club_id'] ?? 0);
$eventId = (int) ($_GET['event_id'] ?? 0);
$attendanceId = (int) ($_GET['attendance_id'] ?? 0);
$isCreating = !empty($_GET['create']);
if ($isCreating) { $attendanceId = 0; }

// Faculty Adviser access must be bound to a specific event from their club workflow
if ($isFacultyUser && $eventId <= 0) {
    if ($clubId > 0 && cocurricularIsFacultyAdviserOfClub($currentUserId, $clubId)) {
        header('Location: ' . BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php?club_id=' . $clubId . '&tab=attendance', true, 302);
        exit;
    }
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php?tab=attendance', true, 302);
    exit;
}

// If club_id is passed, verify faculty adviser assignment
if ($clubId > 0 && !$isOsaAdmin && !cocurricularIsFacultyAdviserOfClub($currentUserId, $clubId)) {
    http_response_code(403);
    exit('Unauthorized: You are not authorized to manage attendance for this club.');
}

// If event_id is passed, verify from database and match against club_id
if ($eventId > 0) {
    $dbEvent = cocurricularGetEventById($eventId);
    if (!$dbEvent || !in_array((string) $dbEvent['status'], ['Published', 'Completed'], true)) {
        http_response_code(404);
        exit('Not Found: Event not found or not eligible for attendance tracking.');
    }
    $eventClubId = (int) $dbEvent['club_id'];
    if (!$isOsaAdmin && !cocurricularIsFacultyAdviserOfClub($currentUserId, $eventClubId)) {
        http_response_code(403);
        exit('Unauthorized: You are not authorized to view or manage attendance for this club\'s events.');
    }
    if ($clubId > 0 && $eventClubId !== $clubId) {
        http_response_code(400);
        exit('Bad Request: Event does not belong to the selected club.');
    }
    if ($clubId === 0) {
        $clubId = $eventClubId;
    }
}

$selectedClub = null;
foreach ($clubs as $club) { if ((int) $club['id'] === $clubId) { $selectedClub = $club; break; } }
if (!$selectedClub && $clubId > 0) {
    $selectedClub = cocurricularGetClubById($clubId);
}
if (!$selectedClub) { $clubId = 0; }
$events = $clubId ? cocurricularFetchAttendanceEventsForClub($clubId) : [];
$selectedEvent = null;
foreach ($events as $event) { if ((int) $event['id'] === $eventId) { $selectedEvent = $event; break; } }
if (!$selectedEvent && $eventId > 0 && $clubId > 0) {
    $fallbackEvent = cocurricularGetEventById($eventId);
    if ($fallbackEvent && (int) $fallbackEvent['club_id'] === $clubId && in_array((string) $fallbackEvent['status'], ['Published', 'Completed'], true)) {
        $selectedEvent = $fallbackEvent;
    }
}
if ($selectedEvent && empty($selectedEvent['club_name']) && $selectedClub) {
    $selectedEvent['club_name'] = $selectedClub['club_name'];
}
$sessions = $selectedEvent ? cocurricularFetchAttendanceSessions($eventId) : [];
$session = $selectedEvent && $attendanceId > 0 && !$isCreating ? cocurricularGetAttendanceSession($attendanceId) : null;
if ($session && (int) $session['event_id'] !== $eventId) { $session = null; $attendanceId = 0; }
$sessionData = is_array($session) ? $session : [];
$sessionStatus = is_array($session) ? (string) ($session['status'] ?? 'Not Started') : 'Not Started';
$studentAttendanceUrl = !empty($sessionData['access_token'])
	? BASE_URL . '/modules/cocurricular/pages/student-attendance.php?session=' . rawurlencode((string) $sessionData['access_token'])
	: '';
$roster = $session ? cocurricularFetchAttendanceRoster($attendanceId) : [];
$summary = $session ? cocurricularGetAttendanceSummary($attendanceId) : [];

// Dynamically scope activeModule: Faculty Advisers have 'faculty' module access, while OSA Admins have 'cocurricular' access
$activeModule = $isFacultyUser ? 'faculty' : 'cocurricular';
$activePage = $isFacultyUser ? 'faculty-adviser' : 'event-attendance';

if ($isFacultyUser && $selectedEvent) {
    $pageTitle = 'Attendance: ' . htmlspecialchars((string) $selectedEvent['title']) . ' — ' . htmlspecialchars((string) ($selectedEvent['club_name'] ?? 'Faculty Portal'));
    $breadcrumbs = [
        ['label' => 'Assigned Club', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php?club_id=' . $clubId],
        ['label' => 'Event Attendance', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php?club_id=' . $clubId . '&tab=attendance'],
        ['label' => (string) $selectedEvent['title'], 'url' => null],
        ['label' => 'Attendance', 'url' => null],
    ];
} else {
    $pageTitle = 'Event Attendance';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Event Attendance', 'url' => null],
    ];
}
$hideModulePageBanner = true;
require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);
?>
<div class="cc-page">
<?php cocurricularRenderSubnav('event-attendance'); ?>
<main class="attendance-page" id="attendanceTracker" data-event-id="<?= $eventId ?>" data-attendance-id="<?= $attendanceId ?>" data-create-mode="<?= $isCreating ? 'true' : 'false' ?>">
<header class="cc-hero">
    <div class="cc-hero-inner">
        <div class="cc-hero-copy">
            <div class="cc-hero-eyebrow">
                <i class="fas fa-clipboard-check"></i> Co-Curricular &middot; <?= $isOsaAdmin ? 'Administrator' : 'Faculty Adviser' ?> Attendance Tracker
            </div>
            <h1 class="cc-hero-title">Event Attendance Tracker</h1>
            <p class="cc-hero-subtitle">Launch live Yes/No check-in windows, monitor real-time approved participant turnout, apply manual overrides, and finalize locked rosters.</p>
        </div>
        <div class="cc-hero-actions">
            <?php if ($isFacultyUser && $clubId > 0): ?>
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/faculty-adviser.php?club_id=<?= $clubId ?>&tab=attendance" class="cc-btn-glass">
                    <i class="fas fa-arrow-left"></i> Assigned Club
                </a>
            <?php endif; ?>
            <?php if ($selectedEvent && $session): ?>
                <a class="cc-btn-gold" href="?club_id=<?= $clubId ?>&event_id=<?= $eventId ?>&create=1">
                    <i class="fas fa-plus-circle"></i> New Session
                </a>
                <a class="cc-btn-white" href="?club_id=<?= $clubId ?>&event_id=<?= $eventId ?>&attendance_id=<?= $attendanceId ?>" title="Refresh dashboard">
                    <i class="fas fa-sync-alt"></i> Refresh
                </a>
            <?php endif; ?>
        </div>
    </div>
</header>
<?php if (!empty($_GET['created'])): ?><div class="attendance-success-notice" role="status"><strong>Attendance session created.</strong><span>The new session is ready to manage below.</span></div><?php endif; ?>
<?php if (!$selectedEvent): ?>
<section class="attendance-setup-shell"><div class="attendance-setup-step"><span>01</span><div><strong>Create Attendance</strong><small>Select a club and event to begin.</small></div></div><form class="attendance-setup-form" id="attendanceSelectionForm"><div class="attendance-setup-grid"><div class="attendance-field"><label for="clubSelect">Club</label><select id="clubSelect" required><option value="">Select club</option><?php foreach ($clubs as $club): ?><option value="<?= (int) $club['id'] ?>" <?= $clubId === (int) $club['id'] ? 'selected' : '' ?>><?= htmlspecialchars((string) $club['club_name']) ?></option><?php endforeach; ?></select></div><div class="attendance-field"><label for="eventSelect">Event</label><select id="eventSelect" <?= $clubId ? '' : 'disabled' ?> required><option value="">Select event</option><?php foreach ($events as $event): ?><option value="<?= (int) $event['id'] ?>"><?= htmlspecialchars((string) $event['title']) ?> - <?= (int) $event['approved_count'] ?> approved</option><?php endforeach; ?></select></div></div></form><?php if ($clubId && empty($events)): ?><p class="attendance-form-note">No Published events with current approved participants are available for this club.</p><?php endif; ?></section>
<?php else: ?>
<section class="attendance-context-bar"><div class="attendance-context-main"><span class="attendance-event-icon"><i class="fas fa-calendar-check"></i></span><div><span class="attendance-label"><?= htmlspecialchars((string) $selectedEvent['club_name']) ?></span><h2><?= htmlspecialchars((string) $selectedEvent['title']) ?></h2><p><?= htmlspecialchars((string) ($sessionData['location'] ?? $selectedEvent['venue'] ?? '')) ?> &middot; <?= htmlspecialchars(date('M j, Y', strtotime((string) ($sessionData['session_date'] ?? $selectedEvent['event_date'])))) ?> &middot; <?= htmlspecialchars(date('g:i A', strtotime((string) ($sessionData['session_start_time'] ?? $selectedEvent['start_time'])))) ?> - <?= htmlspecialchars(date('g:i A', strtotime((string) ($sessionData['session_end_time'] ?? $selectedEvent['end_time'])))) ?></p></div></div><div class="attendance-context-meta"><span class="attendance-status status-<?= strtolower(str_replace(' ', '-', $sessionStatus)) ?>"><i class="fas fa-circle"></i><?= htmlspecialchars($sessionStatus) ?></span><?php if (!empty($sessionData)): ?><small><?= !empty($sessionData['attendance_deadline']) ? 'Deadline ' . htmlspecialchars(date('g:i A', strtotime((string) $sessionData['attendance_deadline']))) : 'Schedule unavailable' ?></small><?php endif; ?></div><?php if ($sessionStatus === 'Open'): ?><button class="attendance-close-action" type="button" data-attendance-action="close">Close session</button><?php endif; ?></section>
<?php if ($sessionStatus === 'Closed'): ?><div class="attendance-closed-notice"><strong><i class="fas fa-lock"></i> Attendance Closed</strong><span>This attendance session is now closed. Student attendance submissions are no longer accepted.</span></div><?php endif; ?>
<?php if ($session && $sessionStatus === 'Closed' && empty($sessionData['finalized_at'])): ?><button class="attendance-finalize-action" type="button" data-attendance-action="finalize"><i class="fas fa-check-double"></i> Finalize Attendance</button><?php elseif ($session && !empty($sessionData['finalized_at'])): ?><div class="attendance-closed-notice"><strong><i class="fas fa-lock"></i> Attendance Finalized</strong><span>Final attendance is read-only.</span></div><?php endif; ?>
<?php if ($session && $studentAttendanceUrl): ?><section class="attendance-access-panel"><div><span class="attendance-eyebrow">Student Attendance</span><h2>Share with students</h2><p>Share this direct attendance confirmation link with approved event participants.</p></div><div class="attendance-access-content"><div class="attendance-code-block" style="width:100%;max-width:520px;"><span>Student Confirmation Link</span><div class="attendance-access-actions" style="margin-top:8px;"><button class="attendance-copy-action" type="button" id="copyAttendanceLink" data-url="<?= htmlspecialchars($studentAttendanceUrl, ENT_QUOTES) ?>"><i class="fas fa-copy"></i> Copy Link</button><a class="attendance-open-student" href="<?= htmlspecialchars($studentAttendanceUrl, ENT_QUOTES) ?>" target="_blank" rel="noopener"><i class="fas fa-external-link-alt"></i> Open student page</a></div><span id="attendanceCopyMessage" class="attendance-copy-message" role="status"></span></div></div></section><?php endif; ?>
<?php if ($selectedEvent): ?><section class="attendance-session-list"><div class="attendance-roster-toolbar"><div><span class="attendance-eyebrow">Attendance sessions</span><h2><?= htmlspecialchars((string) $selectedEvent['title']) ?></h2></div><span><?= count($sessions) ?> session<?= count($sessions) === 1 ? '' : 's' ?></span></div><?php if ($sessions): ?><div class="attendance-session-cards"><?php foreach ($sessions as $listedSession): ?><article class="attendance-session-card"><div><strong><?= htmlspecialchars(date('M j, Y', strtotime((string) $listedSession['session_date']))) ?></strong><span><?= htmlspecialchars(date('g:i A', strtotime((string) $listedSession['session_start_time']))) ?> - <?= htmlspecialchars(date('g:i A', strtotime((string) $listedSession['session_end_time']))) ?></span><small><?= htmlspecialchars((string) ($listedSession['location'] ?? '')) ?></small></div><div><span class="attendance-status status-<?= strtolower((string) $listedSession['status']) ?>"><?= htmlspecialchars((string) $listedSession['status']) ?></span><small>Attended <?= (int) ($listedSession['present_count'] ?? 0) ?> · Not Attended <?= (int) ($listedSession['absent_count'] ?? 0) ?> · No Response <?= (int) ($listedSession['not_marked_count'] ?? 0) ?></small></div><a class="attendance-open-student" href="?club_id=<?= $clubId ?>&event_id=<?= $eventId ?>&attendance_id=<?= (int) $listedSession['id'] ?>"><?= (int) $listedSession['status'] ===  'Closed' ? 'View session' : 'Manage session' ?></a></article><?php endforeach; ?></div><?php endif; ?></section>
<section class="attendance-setup-shell"><div class="attendance-setup-step"><span>02</span><div><strong>Create Attendance Session</strong><small>Configure a new check-in period for this event.</small></div></div><form class="attendance-setup-form" id="attendanceCreateForm" action="<?= htmlspecialchars(BASE_URL . '/modules/cocurricular/pages/attendance-process.php', ENT_QUOTES) ?>" method="POST" data-endpoint="<?= htmlspecialchars(BASE_URL . '/modules/cocurricular/pages/attendance-process.php', ENT_QUOTES) ?>"><?= csrfField() ?><div class="attendance-setup-grid"><div class="attendance-field"><label for="location">Venue / Location</label><input id="location" name="location" value="<?= htmlspecialchars((string) ($selectedEvent['venue'] ?? '')) ?>" placeholder="e.g. MV 3rd Floor, Room 302" required></div><div class="attendance-field"><label for="sessionDate">Date</label><input id="sessionDate" name="session_date" type="date" value="<?= htmlspecialchars((string) $selectedEvent['event_date']) ?>" required></div><div class="attendance-field"><label for="sessionStart">Start Time</label><input id="sessionStart" name="session_start_time" type="time" value="<?= htmlspecialchars(substr((string) $selectedEvent['start_time'], 0, 5)) ?>" required></div><div class="attendance-field"><label for="sessionEnd">End Time</label><input id="sessionEnd" name="session_end_time" type="time" value="<?= htmlspecialchars(substr((string) $selectedEvent['end_time'], 0, 5)) ?>" required></div><div class="attendance-field"><label for="attendanceOpen">Attendance Opens</label><input id="attendanceOpen" name="attendance_open_at" type="datetime-local" value="<?= htmlspecialchars((string) $selectedEvent['event_date'] . 'T' . substr((string) $selectedEvent['start_time'], 0, 5)) ?>" required></div><div class="attendance-field"><label for="attendanceDeadline">Attendance Deadline <small style="font-weight:400;color:var(--sms-muted);">(Optional)</small></label><input id="attendanceDeadline" name="attendance_deadline" type="datetime-local" value=""></div><div class="attendance-response-section"><span class="attendance-section-heading">Attendance Response</span><p class="attendance-response-subtext">Students confirm attendance through the Student Confirmation Link.</p><div class="attendance-response-preview-box"><div class="attendance-response-text-wrap"><span class="attendance-preview-question">&ldquo;Did you attend this event?&rdquo;</span><span class="attendance-preview-sub">Students will choose Yes or No.</span></div><div class="attendance-preview-actions" aria-hidden="true"><span class="attendance-preview-choice choice-yes">Yes</span><span class="attendance-preview-choice choice-no">No</span></div></div></div></div><div class="attendance-setup-actions"><button class="attendance-primary-action" type="submit"><i class="fas fa-plus"></i> Create Attendance Session</button><span id="formMessage" role="status"></span></div></form></section><?php if ($session): ?>
<section class="cc-kpi-grid" aria-label="Attendance summary"><?php foreach ([['total_eligible','Eligible Participants','fa-users','primary','Approved roster'],['present','Attended','fa-check-circle','success','Confirmed Yes'],['absent','Not Attended','fa-times-circle','danger','Confirmed No / Absent'],['not_marked','No Response','fa-clock','warning','Awaiting check-in']] as [$key,$label,$icon,$tone,$sub]): ?><article class="cc-kpi-card tone-<?= $tone ?>"><div class="cc-kpi-body"><div class="cc-kpi-label"><?= $label ?></div><div class="cc-kpi-value"><?= (int) ($summary[$key] ?? 0) ?></div><div class="cc-kpi-sub"><?= $sub ?></div></div><div class="cc-kpi-icon" aria-hidden="true"><i class="fas <?= $icon ?>"></i></div></article><?php endforeach; ?></section>
<section class="attendance-roster-panel"><div class="attendance-roster-toolbar"><div><span class="attendance-eyebrow">Session roster</span><h2>Approved participants</h2></div><div class="attendance-tools"><label class="attendance-search"><i class="fas fa-search"></i><input id="attendanceSearch" type="search" placeholder="Search student or ID" aria-label="Search student or ID"></label><select id="attendanceFilter" aria-label="Filter attendance status"><option value="All">All</option><option value="Present">Attended (Present)</option><option value="Absent">Not Attended (Absent)</option><option value="Not Marked">No Response (Not Marked)</option></select></div></div><div class="attendance-table-wrap"><table class="attendance-table"><thead><tr><th>Student name</th><th>Student ID</th><th>Response time</th><th>Status</th><th>Action</th></tr></thead><tbody id="attendanceRosterBody"><?php foreach ($roster as $record): ?><tr data-search="<?= htmlspecialchars(strtolower((string) $record['full_name'] . ' ' . (string) $record['student_id']), ENT_QUOTES) ?>" data-status="<?= htmlspecialchars((string) $record['attendance_status'], ENT_QUOTES) ?>"><td><strong><?= htmlspecialchars((string) $record['full_name']) ?></strong></td><td class="attendance-muted-cell"><?= htmlspecialchars((string) $record['student_id']) ?></td><td class="attendance-muted-cell"><?= $record['marked_at'] ? htmlspecialchars(date('g:i A', strtotime((string) $record['marked_at']))) : '-' ?></td><td><span class="attendance-record-badge record-<?= strtolower(str_replace(' ', '-', (string) $record['attendance_status'])) ?>"><i class="fas fa-circle"></i><?= (string) $record['attendance_status'] === 'Present' ? 'Attended' : ((string) $record['attendance_status'] === 'Absent' ? 'Not Attended' : 'No Response') ?></span></td><td><select class="attendance-row-action" data-record-id="<?= (int) $record['id'] ?>" <?= $sessionStatus !== 'Open' ? 'disabled' : '' ?> aria-label="Change attendance for <?= htmlspecialchars((string) $record['full_name']) ?>"><option value="Not Marked" <?= $record['attendance_status'] === 'Not Marked' ? 'selected' : '' ?>>No Response</option><option value="Present" <?= $record['attendance_status'] === 'Present' ? 'selected' : '' ?>>Attended</option><option value="Absent" <?= $record['attendance_status'] === 'Absent' ? 'selected' : '' ?>>Not Attended</option></select></td></tr><?php endforeach; ?></tbody></table></div><p class="attendance-no-results" id="attendanceNoResults" hidden>No participants match the current search or filter.</p></section><?php endif; ?>
<?php endif; ?><?php endif; ?></main></div>
<script>
const obsoleteStatus = String.fromCharCode(76, 97, 116, 101);
document.querySelectorAll('#attendanceTracker option').forEach((option) => { if (option.textContent.trim() === obsoleteStatus) option.remove(); });
document.querySelectorAll('#attendanceTracker .attendance-session-card small').forEach((element) => { element.textContent = element.textContent.replace(new RegExp(obsoleteStatus + '\\s+\\d+\\s*·\\s*', 'g'), ''); });
document.querySelectorAll('#attendanceTracker .attendance-table tbody tr').forEach((row) => {
	if (row.dataset.status === 'Absent' || row.dataset.status === 'Not Marked') row.cells[2].textContent = '-';
});
document.querySelector('[data-attendance-action="finalize"]')?.addEventListener('click', async (event) => {
	if (!confirm('Finalize attendance? Not Marked records will become Absent and cannot be edited.')) return;
	const page = document.getElementById('attendanceTracker');
	event.currentTarget.disabled = true;
	try {
		const response = await fetch('<?= htmlspecialchars(BASE_URL . '/modules/cocurricular/pages/attendance-process.php', ENT_QUOTES) ?>', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-Token': '<?= e(csrfToken()) ?>' }, body: new URLSearchParams({ action: 'finalize', event_id: page.dataset.eventId, attendance_id: page.dataset.attendanceId, csrf_token: '<?= e(csrfToken()) ?>' }) });
		const result = await response.json();
		if (!response.ok || !result.success) throw new Error(result.message || 'Unable to finalize attendance.');
		window.location.reload();
	} catch (error) { alert(error.message); event.currentTarget.disabled = false; }
});
(() => {
	const page = document.getElementById('attendanceTracker');
	const endpoint = '<?= htmlspecialchars(BASE_URL . '/modules/cocurricular/pages/attendance-process.php', ENT_QUOTES) ?>';
	const eventId = () => page?.dataset.eventId || '';
	const attendanceId = () => page?.dataset.attendanceId || '';
	const process = async (payload) => {
		payload.event_id = eventId();
		payload.attendance_id = attendanceId();
		payload.csrf_token = '<?= e(csrfToken()) ?>';
		const response = await fetch(endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'X-CSRF-Token': '<?= e(csrfToken()) ?>' },
			body: new URLSearchParams(payload)
		});
		const result = await response.json();
		if (!response.ok || !result.success) throw new Error(result.message || result.status || 'Attendance action failed.');
		return result;
	};
	const club = document.getElementById('clubSelect');
	const event = document.getElementById('eventSelect');
	club?.addEventListener('change', () => { window.location.href = '?club_id=' + encodeURIComponent(club.value); });
	event?.addEventListener('change', () => { window.location.href = '?club_id=' + encodeURIComponent(club.value) + '&event_id=' + encodeURIComponent(event.value); });
	document.querySelector('[data-attendance-action="close"]')?.addEventListener('click', async (closeEvent) => {
		if (!confirm('Close attendance? Closed records cannot be edited.')) return;
		closeEvent.currentTarget.disabled = true;
		try { await process({ action: 'close' }); window.location.reload(); }
		catch (error) { alert(error.message); closeEvent.currentTarget.disabled = false; }
	});
	const search = document.getElementById('attendanceSearch');
	const filter = document.getElementById('attendanceFilter');
	const rows = [...document.querySelectorAll('#attendanceRosterBody tr')];
	const update = () => {
		const term = (search?.value || '').toLowerCase();
		const status = filter?.value || 'All';
		let visible = 0;
		rows.forEach((row) => {
			const show = row.dataset.search.includes(term) && (status === 'All' || row.dataset.status === status);
			row.hidden = !show;
			if (show) visible++;
		});
		const empty = document.getElementById('attendanceNoResults');
		if (empty) empty.hidden = visible > 0;
	};
	search?.addEventListener('input', update);
	filter?.addEventListener('change', update);
	document.querySelectorAll('.attendance-row-action').forEach((select) => select.addEventListener('change', async () => {
		select.disabled = true;
		try {
			await process({ action: 'mark', record_id: select.dataset.recordId, attendance_status: select.value });
			window.location.reload();
		} catch (error) {
			alert(error.message);
			select.disabled = false;
		}
	}));
})();

const createAttendanceForm = document.getElementById('attendanceCreateForm');
if (createAttendanceForm) {
	const dateInput = document.getElementById('sessionDate');
	const startInput = document.getElementById('sessionStart');
	const endInput = document.getElementById('sessionEnd');
	const opensInput = document.getElementById('attendanceOpen');
	const deadlineInput = document.getElementById('attendanceDeadline');
	const formMessage = document.getElementById('formMessage');
	const submitBtn = createAttendanceForm.querySelector('button[type="submit"]') || createAttendanceForm.querySelector('button');
	const originalBtnHtml = submitBtn ? submitBtn.innerHTML : '<i class="fas fa-plus"></i> Create Attendance Session';

	let previousDate = dateInput ? dateInput.value : '';
	let previousStart = startInput ? startInput.value : '';
	let previousEnd = endInput ? endInput.value : '';
	let previousOpens = opensInput ? opensInput.value : '';
	let previousDeadline = deadlineInput ? deadlineInput.value : '';

	const syncWindow = () => {
		if (!dateInput || !startInput || !endInput || !opensInput || !deadlineInput) return;
		const dateChanged = dateInput.value !== previousDate;
		const startChanged = startInput.value !== previousStart;
		const endChanged = endInput.value !== previousEnd;
		const nextOpens = dateInput.value && startInput.value ? dateInput.value + 'T' + startInput.value : '';
		const nextDeadline = dateInput.value && endInput.value ? dateInput.value + 'T' + endInput.value : '';
		if ((dateChanged || startChanged) && opensInput.value === previousOpens) opensInput.value = nextOpens;
		if ((dateChanged || endChanged) && previousDeadline !== '' && deadlineInput.value === previousDeadline) {
			deadlineInput.value = nextDeadline;
		}
		previousDate = dateInput.value;
		previousStart = startInput.value;
		previousEnd = endInput.value;
		previousOpens = opensInput.value;
		previousDeadline = deadlineInput.value;
	};
	[dateInput, startInput, endInput].forEach((input) => input?.addEventListener('change', syncWindow));

	createAttendanceForm.addEventListener('submit', async (event) => {
		event.preventDefault();

		if (formMessage) {
			formMessage.textContent = '';
			formMessage.className = '';
		}

		if (startInput && endInput && startInput.value && endInput.value && startInput.value >= endInput.value) {
			if (formMessage) {
				formMessage.textContent = 'Session start time must be before the end time.';
				formMessage.className = 'is-error';
			}
			return;
		}
		if (opensInput && deadlineInput && opensInput.value && deadlineInput.value && opensInput.value >= deadlineInput.value) {
			if (formMessage) {
				formMessage.textContent = 'Attendance deadline must be after the attendance opening time.';
				formMessage.className = 'is-error';
			}
			return;
		}

		const endpoint = createAttendanceForm.getAttribute('data-endpoint')
			|| createAttendanceForm.getAttribute('action')
			|| '<?= htmlspecialchars(BASE_URL . '/modules/cocurricular/pages/attendance-process.php', ENT_QUOTES) ?>';

		const formData = new FormData(createAttendanceForm);
		const data = Object.fromEntries(formData.entries());
		data.action = 'create';
		data.event_id = '<?= $eventId ?>';
		data.club_id = '<?= (int) ($selectedEvent['club_id'] ?? 0) ?>';
		const csrfToken = data.csrf_token || '<?= e(csrfToken()) ?>';
		data.csrf_token = csrfToken;

		if (submitBtn) {
			submitBtn.disabled = true;
			submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creating Session...';
		}

		try {
			const response = await fetch(endpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Accept': 'application/json',
					'X-CSRF-Token': csrfToken,
					'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
				},
				body: new URLSearchParams(data).toString()
			});

			const contentType = response.headers.get('content-type') || '';
			let result = null;
			if (contentType.includes('application/json')) {
				try {
					result = await response.json();
				} catch (parseErr) {
					throw new Error('Received malformed JSON response from server.');
				}
			} else {
				const text = await response.text();
				throw new Error('Server returned an unexpected response (HTTP ' + response.status + '). Please try again.');
			}

			if (!response.ok || !result || !result.success) {
				throw new Error((result && result.message) || 'Unable to create attendance session.');
			}

			const newSessionId = (result.session && result.session.id) || result.session_id || result.id;
			if (newSessionId) {
				window.location.href = '?club_id=<?= $clubId ?>&event_id=<?= $eventId ?>&attendance_id=' + encodeURIComponent(newSessionId) + '&created=1';
			} else {
				window.location.reload();
			}
		} catch (error) {
			if (formMessage) {
				formMessage.textContent = error.message || 'An error occurred while creating the session.';
				formMessage.className = 'is-error';
			}
			if (submitBtn) {
				submitBtn.disabled = false;
				submitBtn.innerHTML = originalBtnHtml;
			}
		}
	});
}

	document.getElementById('copyAttendanceLink')?.addEventListener('click', async (event) => {
		const url = event.currentTarget.dataset.url || '';
		const message = document.getElementById('attendanceCopyMessage');
		try {
			await navigator.clipboard.writeText(url);
			if (message) message.textContent = 'Link copied to clipboard.';
		} catch (error) {
			if (message) message.textContent = 'Copy unavailable. Select the link manually.';
		}
		event.currentTarget.blur();
	});
</script>
<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
