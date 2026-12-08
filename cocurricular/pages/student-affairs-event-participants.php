<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();
$currentUserId = (int) getCurrentUserId();
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff'], 'cocurricular');
$assignedClubs = cocurricularGetClubsForFacultyAdviser($currentUserId);
$isFacultyAdviser = !empty($assignedClubs);

if (!$isOsaAdmin && !$isFacultyAdviser) {
    http_response_code(403);
    exit('Unauthorized');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    header('Content-Type: application/json');
    $participantId = (int) ($_POST['participant_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $result = match ($action) {
        'approve' => cocurricularReviewEventParticipant($participantId, $currentUserId, 'Approved'),
        'reject' => cocurricularReviewEventParticipant($participantId, $currentUserId, 'Rejected', (string) ($_POST['rejection_note'] ?? '')),
        default => ['status' => 'error'],
    };
    $messages = [
        'approved' => 'Participation approved.',
        'rejected' => 'Participation request rejected.',
        'invalid_reason' => 'A rejection reason is required.',
        'invalid_transition' => 'Only pending requests can be reviewed.',
        'unauthorized' => 'You are not authorized to review this participant.',
        'error' => 'Unable to update the participation request.',
    ];
    $status = (string) ($result['status'] ?? 'error');
    if ($status === 'unauthorized') {
        http_response_code(403);
    }
    echo json_encode(['success' => in_array($status, ['approved', 'rejected'], true), 'status' => $status, 'message' => $messages[$status] ?? $messages['error']], JSON_THROW_ON_ERROR);
    exit;
}

if ($isOsaAdmin) {
    $events = cocurricularFetchEventsForManagement();
} else {
    $assignedClubIds = array_map(static fn($c) => (int) $c['id'], $assignedClubs);
    $allEvents = cocurricularFetchEventsForManagement();
    $events = array_values(array_filter($allEvents, static fn($e) => in_array((int) $e['club_id'], $assignedClubIds, true)));
}

$eventId = (int) ($_GET['event_id'] ?? 0);
$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$selectedEvent = null;

if ($eventId > 0) {
    $requestedEvent = cocurricularGetEventById($eventId);
    if ($requestedEvent) {
        if (!$isOsaAdmin && !cocurricularIsFacultyAdviserOfClub($currentUserId, (int) $requestedEvent['club_id'])) {
            http_response_code(403);
            exit('Unauthorized: You are not authorized to view participants for this club event.');
        }
        $selectedEvent = $requestedEvent;
    }
}

if (!$selectedEvent && !empty($events)) {
    foreach ($events as $event) {
        if ((string) $event['event_date'] >= date('Y-m-d')) {
            $selectedEvent = $event;
            break;
        }
    }
    $selectedEvent = $selectedEvent ?: $events[0];
    $eventId = (int) $selectedEvent['id'];
}

$participants = $selectedEvent ? cocurricularFetchEventParticipants($eventId, $search, $statusFilter) : [];
$participantCounts = $selectedEvent ? cocurricularCountEventParticipantsByStatus($eventId) : ['Total' => 0, 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0];
if ($selectedEvent && $statusFilter === '' && $participantCounts['Pending'] > 0) {
    $statusFilter = 'Pending';
    $participants = cocurricularFetchEventParticipants($eventId, $search, $statusFilter);
}

$pageTitle = 'Event Participants';
$activeModule = 'cocurricular';
$activePage = 'student-affairs-event-participants';
$breadcrumbs = [
    ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
    ['label' => 'Event Participants', 'url' => null],
];

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);
?>

<div class="cc-page">
<?php cocurricularRenderSubnav('overview'); ?>

<header class="cc-hero">
    <div class="cc-hero-inner">
        <div class="cc-hero-copy">
            <div class="cc-hero-eyebrow">
                <i class="fas fa-user-check"></i> Co-Curricular &middot; Participant Screening
            </div>
            <h1 class="cc-hero-title">Event Participants</h1>
            <p class="cc-hero-subtitle">Screen student participation requests for scheduled club events before opening attendance rosters.</p>
        </div>
        <div class="cc-hero-actions">
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-affairs-events.php" class="cc-btn-white">
                <i class="fas fa-calendar-alt"></i> Manage Events
            </a>
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/event-attendance.php" class="cc-btn-glass">
                <i class="fas fa-clipboard-check"></i> Attendance Tracker
            </a>
        </div>
    </div>
</header>

<section class="cc-filter-bar">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-lg-5">
            <label class="form-label" for="participantEvent">Event</label>
            <select class="form-select" id="participantEvent" name="event_id" required>
                <option value="">Select an event</option>
                <?php foreach ($events as $event): ?>
                    <option value="<?= (int) $event['id'] ?>"<?= $eventId === (int) $event['id'] ? ' selected' : '' ?>><?= htmlspecialchars($event['title']) ?> — <?= htmlspecialchars(date('M j, Y', strtotime((string) $event['event_date']))) ?> (<?= htmlspecialchars($event['club_name']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-lg-3">
            <label class="form-label" for="participantSearch">Search Student</label>
            <input class="form-control" id="participantSearch" name="search" type="search" value="<?= htmlspecialchars($search, ENT_QUOTES) ?>" placeholder="Name or student ID">
        </div>
        <div class="col-lg-2">
            <label class="form-label" for="participantStatus">Status</label>
            <select class="form-select" id="participantStatus" name="status">
                <option value="">All statuses</option>
                <?php foreach (['Pending', 'Approved', 'Rejected'] as $statusOption): ?><option value="<?= $statusOption ?>"<?= $statusFilter === $statusOption ? ' selected' : '' ?>><?= $statusOption ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-lg-2 d-flex gap-2">
            <button class="btn btn-primary btn-sm flex-grow-1" type="submit" style="min-height:38px;"><i class="fas fa-search me-1"></i>Search</button>
            <a class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center" style="min-height:38px;" href="<?= BASE_URL ?>/modules/cocurricular/pages/student-affairs-event-participants.php" aria-label="Reset filters" title="Reset filters"><i class="fas fa-undo"></i></a>
        </div>
    </form>
</section>

<?php if (!$selectedEvent): ?>
    <div class="cc-empty">
        <div class="cc-empty-icon"><i class="fas fa-calendar-alt"></i></div>
        <h2 class="cc-empty-title">Select an Event to Review Participants</h2>
        <p class="cc-empty-text mb-0">Choose an event from the dropdown above to inspect registered students and approve or reject participation requests.</p>
    </div>
<?php else: ?>
    <section class="cc-card mb-4">
        <div class="cc-card-body">
            <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                <div>
                    <span class="cc-badge cc-badge-primary mb-2">Selected Event</span>
                    <h2 class="h5 fw-bold mb-2" style="color:var(--cc-heading);"><?= htmlspecialchars($selectedEvent['title']) ?></h2>
                    <div class="text-muted small">
                        <span><?= htmlspecialchars($selectedEvent['club_name']) ?></span>
                        <span class="mx-1">&middot;</span>
                        <span><?= htmlspecialchars(date('M j, Y', strtotime((string) $selectedEvent['event_date']))) ?></span>
                        <span class="mx-1">&middot;</span>
                        <span><?= htmlspecialchars(date('h:i A', strtotime((string) $selectedEvent['start_time']))) ?> - <?= htmlspecialchars(date('h:i A', strtotime((string) $selectedEvent['end_time']))) ?></span>
                        <?php if (!empty($selectedEvent['venue'])): ?><span class="mx-1">&middot;</span><span><?= htmlspecialchars($selectedEvent['venue']) ?></span><?php endif; ?>
                    </div>
                </div>
                <div class="cc-budget-summary-box text-lg-end">
                    <div class="cc-meta-item-label">Total Requests</div>
                    <div class="h3 fw-bold text-primary mb-1"><?= $participantCounts['Total'] ?></div>
                    <div class="d-flex flex-wrap gap-1 justify-content-lg-end">
                        <span class="cc-badge cc-badge-warning">Pending: <?= $participantCounts['Pending'] ?></span>
                        <span class="cc-badge cc-badge-success">Approved: <?= $participantCounts['Approved'] ?></span>
                        <span class="cc-badge cc-badge-danger">Rejected: <?= $participantCounts['Rejected'] ?></span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="cc-card">
        <div class="cc-card-header">
            <h2 class="cc-card-title"><i class="fas fa-users text-primary"></i> Registered Students</h2>
            <span class="cc-badge cc-badge-primary"><?= count($participants) ?> participant<?= count($participants) === 1 ? '' : 's' ?></span>
        </div>
        <div class="cc-card-body p-0">
            <?php if (empty($participants)): ?>
                <div class="p-4">
                    <div class="cc-empty border-0">
                        <div class="cc-empty-icon"><i class="fas fa-users-slash"></i></div>
                        <h3 class="cc-empty-title">No Participants Found</h3>
                        <p class="cc-empty-text mb-0"><?= $search !== '' ? 'No participants match your search.' : 'No students have expressed interest in this event yet.' ?></p>
                    </div>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="cc-table" data-cc-paginate="1" data-cc-page-size="12">
                        <thead>
                            <tr><th>Student ID</th><th>Student Name</th><th>Requested</th><th>Status</th><th class="text-end">Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($participants as $participant): ?>
                                <tr>
                                    <td><?= htmlspecialchars((string) ($participant['student_id'] ?? 'Not set')) ?></td>
                                    <td><?= htmlspecialchars($participant['full_name']) ?></td>
                                    <td><?= htmlspecialchars(date('M j, Y h:i A', strtotime((string) $participant['registered_at']))) ?></td>
                                    <td><span class="badge rounded-pill status-<?= strtolower((string) $participant['status']) ?>"><?= htmlspecialchars($participant['status']) ?></span></td>
                                    <td class="text-end">
                                        <div class="cocurricular-table-actions justify-content-end">
                                            <?php if ($participant['status'] === 'Pending'): ?>
                                                <button type="button" class="btn btn-outline-primary cocurricular-icon-btn"
                                                        data-review-participant='<?= htmlspecialchars(json_encode($participant, JSON_THROW_ON_ERROR), ENT_QUOTES) ?>'
                                                        aria-label="Review Participation Request for <?= htmlspecialchars($participant['full_name']) ?>"
                                                        title="Review Participation Request">
                                                    <i class="fas fa-clipboard-check" aria-hidden="true"></i>
                                                </button>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-outline-secondary cocurricular-icon-btn"
                                                        data-view-participant='<?= htmlspecialchars(json_encode($participant, JSON_THROW_ON_ERROR), ENT_QUOTES) ?>'
                                                        aria-label="View Participation Request for <?= htmlspecialchars($participant['full_name']) ?>"
                                                        title="View Participation Request">
                                                    <i class="fas fa-eye" aria-hidden="true"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<div class="modal fade cocurricular-runtime-modal" id="participantReviewModal" tabindex="-1" aria-labelledby="participantReviewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header"><h2 class="modal-title h5 mb-0" id="participantReviewModalLabel">Participation Request</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body" id="participantReviewBody"></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-danger" id="participantRejectButton">Reject</button><button type="button" class="btn btn-success" id="participantApproveButton">Approve</button></div>
        </div>
    </div>
</div>

<div class="modal fade cocurricular-runtime-modal" id="participantRejectionModal" tabindex="-1" aria-labelledby="participantRejectionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="participantRejectionForm">
                <div class="modal-header"><h2 class="modal-title h5 mb-0" id="participantRejectionModalLabel">Reject Participation</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body"><p id="participantRejectionSummary" class="small text-muted"></p><label class="form-label" for="participantRejectionNote">Reason for rejection</label><textarea class="form-control" id="participantRejectionNote" rows="4" required></textarea><div class="invalid-feedback">Please provide a reason for rejection.</div></div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Reject Request</button></div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade cocurricular-runtime-modal" id="participantApproveModal" tabindex="-1" aria-labelledby="participantApproveModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header"><h2 class="modal-title h5 mb-0" id="participantApproveModalLabel">Approve Participation?</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body"><p class="mb-0" id="participantApproveSummary"></p></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-success" id="participantApproveConfirmButton">Approve</button></div>
        </div>
    </div>
</div>

<div class="modal fade cocurricular-interest-feedback-modal" id="participantFeedbackModal" tabindex="-1" aria-labelledby="participantFeedbackTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-body text-center"><div class="cocurricular-interest-feedback-icon" id="participantFeedbackIcon"><i class="fas fa-check"></i></div><h2 class="modal-title h5" id="participantFeedbackTitle"></h2><p class="mb-0" id="participantFeedbackMessage"></p></div></div></div>
</div>

<script>
(function () {
    const reviewModal = document.getElementById('participantReviewModal');
    const rejectionModal = document.getElementById('participantRejectionModal');
    const approveModal = document.getElementById('participantApproveModal');
    const reviewBody = document.getElementById('participantReviewBody');
    const rejectionForm = document.getElementById('participantRejectionForm');
    const rejectionNote = document.getElementById('participantRejectionNote');
    const rejectionSummary = document.getElementById('participantRejectionSummary');
    const approveSummary = document.getElementById('participantApproveSummary');
    const feedbackModal = document.getElementById('participantFeedbackModal');
    let selectedParticipant = null;

    function escapeHtml(value) { return String(value || '').replace(/[&<>"']/g, function (character) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'}[character]; }); }
    function participantSummary(participant) {
        const reviewed = participant.reviewed_at ? '<dt class="col-4">Reviewed</dt><dd class="col-8">' + escapeHtml(participant.reviewed_at) + '</dd>' : '';
        const reason = participant.rejection_note ? '<dt class="col-4">Reason</dt><dd class="col-8">' + escapeHtml(participant.rejection_note) + '</dd>' : '';
        return '<dl class="row small mb-0"><dt class="col-4">Student</dt><dd class="col-8">' + escapeHtml(participant.full_name) + '</dd><dt class="col-4">Student ID</dt><dd class="col-8">' + escapeHtml(participant.student_id || 'Not set') + '</dd><dt class="col-4">Event</dt><dd class="col-8">' + escapeHtml(participant.event_title) + '</dd><dt class="col-4">Club</dt><dd class="col-8">' + escapeHtml(participant.club_name) + '</dd><dt class="col-4">Requested</dt><dd class="col-8">' + escapeHtml(participant.registered_at) + '</dd><dt class="col-4">Status</dt><dd class="col-8">' + escapeHtml(participant.status) + '</dd>' + reviewed + reason + '</dl>';
    }
    function showFeedback(title, message, isError) {
        document.getElementById('participantFeedbackTitle').textContent = title;
        document.getElementById('participantFeedbackMessage').textContent = message;
        const icon = document.getElementById('participantFeedbackIcon');
        icon.classList.toggle('is-error', isError);
        icon.innerHTML = '<i class="fas fa-' + (isError ? 'exclamation' : 'check') + '"></i>';
        bootstrap.Modal.getOrCreateInstance(feedbackModal).show();
        window.setTimeout(function () { bootstrap.Modal.getOrCreateInstance(feedbackModal).hide(); }, 2200);
    }
    function review(action, note) {
        const body = new URLSearchParams({ action: action, participant_id: String(selectedParticipant.id), csrf_token: '<?= e(csrfToken()) ?>' });
        if (note) body.set('rejection_note', note);
        fetch(window.location.href, { method: 'POST', credentials: 'same-origin', headers: {'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': '<?= e(csrfToken()) ?>'}, body: body })
            .then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message || 'Unable to update request.'); return data; }); })
            .then(function (data) {
                bootstrap.Modal.getOrCreateInstance(reviewModal).hide();
                bootstrap.Modal.getOrCreateInstance(approveModal).hide();
                bootstrap.Modal.getOrCreateInstance(rejectionModal).hide();
                if (data.success) { showFeedback(action === 'approve' ? 'Participation Approved' : 'Participation Rejected', data.message, false); window.setTimeout(function () { window.location.reload(); }, 500); }
                else { showFeedback('Unable to update request', data.message, true); }
            })
            .catch(function (error) { showFeedback('Unable to update request', error.message, true); });
    }
    document.querySelectorAll('[data-review-participant], [data-view-participant]').forEach(function (button) {
        button.addEventListener('click', function () {
            selectedParticipant = JSON.parse(button.getAttribute(button.hasAttribute('data-review-participant') ? 'data-review-participant' : 'data-view-participant'));
            reviewBody.innerHTML = participantSummary(selectedParticipant);
            document.getElementById('participantApproveButton').classList.toggle('d-none', button.hasAttribute('data-view-participant'));
            document.getElementById('participantRejectButton').classList.toggle('d-none', button.hasAttribute('data-view-participant'));
            bootstrap.Modal.getOrCreateInstance(reviewModal).show();
        });
    });
    document.getElementById('participantApproveButton').addEventListener('click', function () {
        if (!selectedParticipant) return;
        approveSummary.textContent = selectedParticipant.full_name + ' will be approved to participate in ' + selectedParticipant.event_title + '.';
        bootstrap.Modal.getOrCreateInstance(reviewModal).hide();
        bootstrap.Modal.getOrCreateInstance(approveModal).show();
    });
    document.getElementById('participantApproveConfirmButton').addEventListener('click', function () { if (selectedParticipant) review('approve', ''); });
    document.getElementById('participantRejectButton').addEventListener('click', function () {
        rejectionSummary.textContent = selectedParticipant ? selectedParticipant.full_name + ' - ' + selectedParticipant.event_title : '';
        rejectionNote.value = '';
        bootstrap.Modal.getOrCreateInstance(reviewModal).hide();
        bootstrap.Modal.getOrCreateInstance(rejectionModal).show();
    });
    rejectionForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!rejectionNote.value.trim()) { rejectionNote.classList.add('is-invalid'); return; }
        rejectionNote.classList.remove('is-invalid');
        review('reject', rejectionNote.value.trim());
    });
})();
</script>

</div>
<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
