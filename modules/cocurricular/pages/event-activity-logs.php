<?php
/**
 * SMS 2 - Event & Activity Logs
 * Module: Co-Curricular (Task B — Submodule #4)
 *
 * Role-based Event & Activity Audit Log, Post-Event Completion Reports,
 * Attendance Turnout Rollup, Documentation Attachments, CSV Export, and Printable Reports.
 *  - OSA / Superadmin : Full institution-wide oversight across all clubs
 *  - Faculty Adviser  : Strictly scoped to assigned club(s)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../../../includes/uploads.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();

$currentUserId = (int) getCurrentUserId();
$roleKey = getCurrentUserRoleKey();
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff', 'superadmin'], 'cocurricular');
$isAcadOfficer = !$isOsaAdmin && smsRoleAllowedForModule(['acad_officer'], 'cocurricular');
$hasCampusScope = $isOsaAdmin || $isAcadOfficer;
$isFacultyUser = !$hasCampusScope && $roleKey !== 'student' && (
    in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || (function_exists('cocurricularIsValidFacultyUser') && cocurricularIsValidFacultyUser($currentUserId))
);
$canMutateLogs = $isOsaAdmin || $isFacultyUser;

if (!$hasCampusScope && !$isFacultyUser) {
    http_response_code(403);
    exit('Unauthorized: Event & Activity Logs are restricted to Administrators, Staff, Academic Officers, and Faculty Advisers.');
}

$facultyFilterId = $hasCampusScope ? null : $currentUserId;
$accessibleClubs = $hasCampusScope
    ? cocurricularFetchClubs()
    : cocurricularGetClubsForFacultyAdviser($currentUserId);

// Secure Attachment Download / Inline View (?download_attachment=ID)
$downloadLogId = (int) ($_GET['download_attachment'] ?? 0);
if ($downloadLogId > 0) {
    $logRow = cocurricularGetActivityLogById($downloadLogId);
    if (!$logRow) {
        http_response_code(404);
        exit('Activity log attachment not found.');
    }
    $logClubId = (int) ($logRow['club_id'] ?? 0);
    if (!$hasCampusScope && ($logClubId <= 0 || !cocurricularIsFacultyAdviserOfClub($currentUserId, $logClubId))) {
        http_response_code(403);
        exit('Unauthorized.');
    }
    $storedPath = ltrim(str_replace('\\', '/', trim((string) ($logRow['attachment_path'] ?? ''))), '/');
    if ($storedPath === '' || !str_starts_with($storedPath, 'cocurricular_activity_logs/')) {
        http_response_code(404);
        exit('Attachment not found.');
    }
    $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
    $filePath = realpath(ROOT_PATH . '/storage/uploads/' . $storedPath);
    if ($uploadsRoot === false || $filePath === false || !is_file($filePath)
        || strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) !== 0) {
        http_response_code(404);
        exit('Attachment file missing.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
    $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        http_response_code(403);
        exit('Unsupported attachment type.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($filePath));
    header('Content-Disposition: inline; filename="' . basename($filePath) . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($filePath);
    exit;
}

// Filters
$filterClubId = (int) ($_GET['club_id'] ?? 0);
$filterEventId = (int) ($_GET['event_id'] ?? 0);
$filterActionType = trim((string) ($_GET['action_type'] ?? ''));
$filterDateFrom = trim((string) ($_GET['date_from'] ?? ''));
$filterDateTo = trim((string) ($_GET['date_to'] ?? ''));
$filterSearch = trim((string) ($_GET['search'] ?? ''));

// Strict club filter scoping for Faculty Advisers
if ($filterClubId > 0 && !$hasCampusScope && !cocurricularIsFacultyAdviserOfClub($currentUserId, $filterClubId)) {
    http_response_code(403);
    exit('Unauthorized: You can only view Event & Activity Logs for your assigned club.');
}

// Flash notice
$notice = '';
$noticeType = 'success';
if (!empty($_SESSION['cocurricular_actlog_flash'])) {
    $notice = (string) ($_SESSION['cocurricular_actlog_flash']['message'] ?? '');
    $noticeType = (string) ($_SESSION['cocurricular_actlog_flash']['type'] ?? 'success');
    unset($_SESSION['cocurricular_actlog_flash']);
}

$redirectWithFlash = static function (string $message, string $type, int $clubId = 0): void {
    $_SESSION['cocurricular_actlog_flash'] = [
        'message' => $message,
        'type'    => $type,
    ];
    $query = $clubId > 0 ? ('?club_id=' . $clubId) : '';
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/event-activity-logs.php' . $query, true, 303);
    exit;
};

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canMutateLogs) {
        http_response_code(403);
        exit('Unauthorized: Academic Officers have read-only audit access to Event & Activity Logs.');
    }
    requireCsrf($_POST['csrf_token'] ?? null);
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'create_log') {
        $postClubId = (int) ($_POST['club_id'] ?? 0);
        $attachmentPath = '';
        $uploadError = '';

        if (isset($_FILES['documentation_file']) && !empty($_FILES['documentation_file']['name'])) {
            $upload = smsSecureUpload($_FILES['documentation_file'], [
                'subdir'    => 'cocurricular_activity_logs',
                'max_bytes' => 5 * 1024 * 1024,
                'allowed'   => [
                    'pdf'  => ['application/pdf'],
                    'jpg'  => ['image/jpeg'],
                    'jpeg' => ['image/jpeg'],
                    'png'  => ['image/png'],
                    'webp' => ['image/webp'],
                ],
            ]);
            if (!$upload['ok']) {
                $uploadError = 'Documentation file: ' . (string) $upload['error'];
            } else {
                $attachmentPath = 'cocurricular_activity_logs/' . $upload['stored_name'];
            }
        }

        if ($uploadError !== '') {
            $notice = $uploadError;
            $noticeType = 'danger';
        } else {
            $res = cocurricularCreatePostEventReport([
                'club_id'                => $postClubId,
                'event_id'               => (int) ($_POST['event_id'] ?? 0),
                'entry_type'             => (string) ($_POST['entry_type'] ?? 'post_event_report'),
                'title'                  => (string) ($_POST['title'] ?? ''),
                'summary'                => (string) ($_POST['summary'] ?? ''),
                'remarks'                => (string) ($_POST['remarks'] ?? ''),
                'manual_turnout_present' => (string) ($_POST['manual_turnout_present'] ?? ''),
                'manual_turnout_total'   => (string) ($_POST['manual_turnout_total'] ?? ''),
                'mark_event_completed'   => !empty($_POST['mark_event_completed']),
                'attachment_path'        => $attachmentPath,
            ], $currentUserId, $isOsaAdmin);

            if ($res['success']) {
                $redirectWithFlash($res['message'], 'success', $filterClubId);
            }
            $notice = (string) $res['message'];
            $noticeType = 'danger';
        }
    } elseif ($action === 'delete_log') {
        $delId = (int) ($_POST['log_id'] ?? 0);
        $res = cocurricularDeleteActivityLog($delId, $currentUserId, $isOsaAdmin);
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    }
}

$activeFilters = [
    'club_id'     => $filterClubId,
    'event_id'    => $filterEventId,
    'action_type' => $filterActionType,
    'date_from'   => $filterDateFrom,
    'date_to'     => $filterDateTo,
    'search'      => $filterSearch,
];

$actionMeta = cocurricularActivityLogActionMeta();
$logs = cocurricularFetchActivityLogs($activeFilters, $facultyFilterId, 300);
$summaryStats = cocurricularGetActivityLogSummary($facultyFilterId, $filterClubId);

// CSV Export (?export=csv)
if (isset($_GET['export']) && strtolower((string) $_GET['export']) === 'csv') {
    $csvSafe = static function (string $val): string {
        $trimmed = ltrim($val);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
            return "'" . $val;
        }
        return $val;
    };

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="cocurricular-activity-logs-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'w');
    if ($out !== false) {
        // UTF-8 BOM for clean Excel compatibility
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Log ID', 'Date & Time', 'Club', 'Action Type', 'Title', 'Linked Event', 'Turnout', 'Summary', 'Remarks', 'Recorded By']);
        foreach ($logs as $row) {
            $typeKey = (string) ($row['action_type'] ?? '');
            $typeLabel = $actionMeta[$typeKey]['label'] ?? $typeKey;
            $turnoutStr = ($row['turnout_present'] !== null && $row['turnout_total'] !== null)
                ? ((int) $row['turnout_present'] . ' / ' . (int) $row['turnout_total'])
                : '';
            fputcsv($out, [
                (int) $row['id'],
                (string) $row['logged_at'],
                $csvSafe((string) ($row['club_name'] ?? 'System / General')),
                $csvSafe($typeLabel),
                $csvSafe((string) $row['title']),
                $csvSafe((string) ($row['event_title'] ?? '')),
                $turnoutStr,
                $csvSafe((string) $row['summary']),
                $csvSafe((string) ($row['remarks'] ?? '')),
                $csvSafe((string) ($row['actor_name'] ?? 'System')),
            ]);
        }
        fclose($out);
    }
    exit;
}

// Fetch accessible club events + turnout stats for the Post-Event Report modal & event filter
$eventsByClub = [];
$allAccessibleEvents = [];
foreach ($accessibleClubs as $ac) {
    $cid = (int) $ac['id'];
    $cEvents = cocurricularFetchEventsForAssignedClub($cid);
    $eventsByClub[$cid] = [];
    foreach ($cEvents as $ev) {
        $eid = (int) $ev['id'];
        $tStats = cocurricularGetEventTurnoutStats($eid);
        $evItem = [
            'id'         => $eid,
            'club_id'    => $cid,
            'club_name'  => (string) $ac['club_name'],
            'title'      => (string) $ev['title'],
            'event_date' => (string) ($ev['event_date'] ?? ''),
            'status'     => (string) ($ev['status'] ?? ''),
            'present'    => $tStats['present'],
            'total'      => $tStats['total'],
            'rate_pct'   => $tStats['rate_pct'],
        ];
        $eventsByClub[$cid][] = $evItem;
        $allAccessibleEvents[] = $evItem;
    }
}

// Build query string for CSV export link
$exportParams = array_filter([
    'club_id'     => $filterClubId > 0 ? $filterClubId : null,
    'event_id'    => $filterEventId > 0 ? $filterEventId : null,
    'action_type' => $filterActionType !== '' ? $filterActionType : null,
    'date_from'   => $filterDateFrom !== '' ? $filterDateFrom : null,
    'date_to'     => $filterDateTo !== '' ? $filterDateTo : null,
    'search'      => $filterSearch !== '' ? $filterSearch : null,
    'export'      => 'csv',
]);
$exportUrl = '?' . http_build_query($exportParams);

// Page layout & navigation context
$pageTitle = 'Event & Activity Logs';
if ($isFacultyUser) {
    $activeModule = 'faculty';
    $activePage = 'event-activity-logs';
    $breadcrumbs = [
        ['label' => 'Faculty Portal', 'url' => BASE_URL . '/modules/faculty/index.php'],
        ['label' => 'Assigned Club', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php'],
        ['label' => 'Event & Activity Logs', 'url' => null],
    ];
} else {
    $activeModule = 'cocurricular';
    $activePage = 'event-activity-logs';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Event & Activity Logs', 'url' => null],
    ];
}

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);

$logCrestUrl = is_readable(ROOT_PATH . '/images/bcp-crest.png')
    ? BASE_URL . '/images/bcp-crest.png'
    : smsBrandLogoUrl();
$logRefCode = 'BCP-ACT-' . date('Y') . '-' . str_pad((string) max(0, (int) ($currentUserId ?? 0)), 5, '0', STR_PAD_LEFT);
$logAcadYear = ((int) date('n') >= 6)
    ? date('Y') . '-' . ((int) date('Y') + 1)
    : ((int) date('Y') - 1) . '-' . date('Y');
$logPrintUserName = (string) ($_SESSION['user_name'] ?? 'Co-Curricular Officer');
$logSelectedClubLabel = 'All Accessible Clubs';
if ($filterClubId > 0) {
    foreach ($accessibleClubs as $acItem) {
        if ((int) $acItem['id'] === $filterClubId) {
            $logSelectedClubLabel = (string) $acItem['club_name'];
            break;
        }
    }
}
$logDateScopeLabel = ($filterDateFrom !== '' || $filterDateTo !== '')
    ? trim(($filterDateFrom !== '' ? $filterDateFrom : 'Start') . ' to ' . ($filterDateTo !== '' ? $filterDateTo : 'Present'))
    : 'All Recorded Dates';
?>

<div class="cc-page">
    <div class="cc-no-print">
    <?php cocurricularRenderSubnav('event-activity-logs'); ?>

    <!-- Top Academic Hero -->
    <header class="cc-hero">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-clipboard-list"></i> Co-Curricular &middot; Operations &amp; Audit Trail
                </div>
                <h1 class="cc-hero-title">Event &amp; Activity Logs</h1>
                <p class="cc-hero-subtitle">
                    <?php if ($isAcadOfficer): ?>
                        Read-only accreditation audit of activity trails, post-event completion reports, attendance turnouts, and documentation across all student clubs.
                    <?php elseif ($isOsaAdmin): ?>
                        Centralized audit log, post-event completion reports, attendance turnouts, and accreditation documentation across all student clubs.
                    <?php else: ?>
                        Record post-event completion reports, log club meetings/activities, and review the full activity trail for your assigned club(s).
                    <?php endif; ?>
                </p>
            </div>
            <div class="cc-hero-actions cc-no-print">
                <?php if ($canMutateLogs && !empty($accessibleClubs)): ?>
                    <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#createActivityLogModal">
                        <i class="fas fa-plus-circle"></i> Log Activity / Report
                    </button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($exportUrl) ?>" class="cc-btn-white">
                    <i class="fas fa-file-csv"></i> Export CSV
                </a>
                <button type="button" class="cc-btn-glass" onclick="window.print()">
                    <i class="fas fa-print"></i> Print Report
                </button>
            </div>
        </div>
    </header>

    <?php if ($notice !== ''): ?>
        <div class="alert alert-<?= htmlspecialchars($noticeType) ?> alert-dismissible fade show cc-alert cc-no-print mb-4" role="alert">
            <i class="fas fa-<?= $noticeType === 'danger' ? 'exclamation-circle' : 'check-circle' ?> me-2"></i>
            <?= htmlspecialchars($notice) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- KPI Summary Row -->
    <div class="cc-kpi-grid">
        <div class="cc-kpi-card tone-primary">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Total Logged Entries</div>
                <div class="cc-kpi-value"><?= (int) $summaryStats['total_logs'] ?></div>
                <div class="cc-kpi-sub">Combined audit &amp; manual records</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-history"></i></div>
        </div>
        <div class="cc-kpi-card tone-gold">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Post-Event Reports</div>
                <div class="cc-kpi-value"><?= (int) $summaryStats['post_event_reports'] ?></div>
                <div class="cc-kpi-sub">Linked completion reports</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-file-alt"></i></div>
        </div>
        <div class="cc-kpi-card tone-info">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Manual Activity Logs</div>
                <div class="cc-kpi-value"><?= (int) $summaryStats['manual_logs'] ?></div>
                <div class="cc-kpi-sub">Meetings &amp; club activities</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-pen-nib"></i></div>
        </div>
        <div class="cc-kpi-card tone-success">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Logged This Month</div>
                <div class="cc-kpi-value"><?= (int) $summaryStats['this_month'] ?></div>
                <div class="cc-kpi-sub">Recent institutional activity</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-calendar-check"></i></div>
        </div>
    </div>

    <!-- Filter Bar -->
    <form method="GET" action="" class="cc-filter-bar cc-no-print">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label for="fClub" class="form-label">Club</label>
                <select id="fClub" name="club_id" class="form-select">
                    <option value="0">All Accessible Clubs</option>
                    <?php foreach ($accessibleClubs as $cOpt): ?>
                        <option value="<?= (int) $cOpt['id'] ?>" <?= $filterClubId === (int) $cOpt['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string) $cOpt['club_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="fAction" class="form-label">Action Type</label>
                <select id="fAction" name="action_type" class="form-select">
                    <option value="">All Actions</option>
                    <?php foreach ($actionMeta as $k => $m): ?>
                        <option value="<?= htmlspecialchars($k) ?>" <?= $filterActionType === $k ? 'selected' : '' ?>>
                            <?= htmlspecialchars($m['label']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="fFrom" class="form-label">Date From</label>
                <input type="date" id="fFrom" name="date_from" class="form-control" value="<?= htmlspecialchars($filterDateFrom) ?>">
            </div>
            <div class="col-md-2">
                <label for="fTo" class="form-label">Date To</label>
                <input type="date" id="fTo" name="date_to" class="form-control" value="<?= htmlspecialchars($filterDateTo) ?>">
            </div>
            <div class="col-md-3">
                <label for="fSearch" class="form-label">Keyword Search</label>
                <div class="input-group">
                    <input type="text" id="fSearch" name="search" class="form-control" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Title, event, summary...">
                    <button type="submit" class="btn btn-primary" title="Filter">
                        <i class="fas fa-search"></i>
                    </button>
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/event-activity-logs.php" class="btn btn-outline-secondary d-inline-flex align-items-center" title="Reset filters">
                        <i class="fas fa-undo"></i>
                    </a>
                </div>
            </div>
        </div>
    </form>

    <!-- Activity Logs Table -->
    <?php if ($isFacultyUser && empty($accessibleClubs)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-user-tie"></i></div>
            <h2 class="cc-empty-title">No Assigned Club Found</h2>
            <p class="cc-empty-text mb-0">You have not been assigned as a Faculty Adviser to any student club yet. Please contact the Administrator.</p>
        </div>
    <?php elseif (empty($logs)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-clipboard-list"></i></div>
            <h2 class="cc-empty-title">No Event or Activity Logs Recorded Yet</h2>
            <p class="cc-empty-text">
                Co-curricular actions (events, attendance finalization, membership approvals, elections) are automatically logged here. You can also record a Post-Event Activity Report or club meeting log now.
            </p>
            <?php if ($canMutateLogs && !empty($accessibleClubs)): ?>
                <button type="button" class="btn btn-primary btn-sm px-4" data-bs-toggle="modal" data-bs-target="#createActivityLogModal">
                    <i class="fas fa-plus-circle me-1"></i> Record First Activity Log
                </button>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="cc-card">
            <div class="cc-card-header">
                <div>
                    <h2 class="cc-card-title"><i class="fas fa-history text-primary"></i> Recorded Activity &amp; Event History</h2>
                    <p class="cc-card-subtitle">Immutable system audit records and adviser-submitted post-event documentation.</p>
                </div>
                <span class="cc-badge cc-badge-primary">Showing <?= count($logs) ?> record(s)</span>
            </div>
            <div class="table-responsive">
                <table class="cc-table" data-cc-paginate="1" data-cc-page-size="15">
                    <thead>
                        <tr>
                            <th style="width:140px;">Date &amp; Time</th>
                            <th>Club &amp; Event</th>
                            <th style="width:165px;">Action Type</th>
                            <th>Title &amp; Summary</th>
                            <th style="width:130px;">Turnout</th>
                            <th style="width:155px;">Recorded By</th>
                            <th class="text-end cc-no-print" style="width:110px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                            <?php
                            $logId = (int) $log['id'];
                            $typeKey = (string) ($log['action_type'] ?? '');
                            $meta = $actionMeta[$typeKey] ?? ['label' => ucwords(str_replace('_', ' ', $typeKey)), 'badge' => 'secondary', 'category' => 'General'];
                            $isManual = in_array($typeKey, ['post_event_report', 'manual_activity_log'], true);
                            $hasTurnout = ($log['turnout_present'] !== null && $log['turnout_total'] !== null);
                            $turnoutPct = ($hasTurnout && (int) $log['turnout_total'] > 0)
                                ? round(((int) $log['turnout_present'] / (int) $log['turnout_total']) * 100, 1)
                                : null;
                            $hasAttachment = !empty($log['attachment_path']);
                            $badgeTone = match (explode(' ', (string) $meta['badge'])[0]) {
                                'success' => 'cc-badge-success',
                                'warning' => 'cc-badge-warning',
                                'danger'  => 'cc-badge-danger',
                                'info'    => 'cc-badge-info',
                                'primary' => 'cc-badge-primary',
                                default   => 'cc-badge-neutral',
                            };
                            ?>
                            <tr>
                                <td class="text-nowrap">
                                    <div class="cc-table-cell-title"><?= htmlspecialchars(date('M j, Y', strtotime((string) $log['logged_at']))) ?></div>
                                    <div class="cc-table-cell-sub"><?= htmlspecialchars(date('g:i A', strtotime((string) $log['logged_at']))) ?></div>
                                </td>
                                <td>
                                    <div class="fw-semibold text-primary"><?= htmlspecialchars((string) ($log['club_name'] ?? 'General / Administrator')) ?></div>
                                    <?php if (!empty($log['event_title'])): ?>
                                        <div class="cc-table-cell-sub"><i class="fas fa-calendar-day me-1"></i><?= htmlspecialchars((string) $log['event_title']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="cc-badge <?= $badgeTone ?>"><?= htmlspecialchars($meta['label']) ?></span>
                                </td>
                                <td style="max-width:340px;">
                                    <div class="cc-table-cell-title"><?= htmlspecialchars((string) $log['title']) ?></div>
                                    <div class="cc-table-cell-sub"><?= htmlspecialchars(mb_strimwidth((string) $log['summary'], 0, 140, '...')) ?></div>
                                    <?php if (!empty($log['remarks'])): ?>
                                        <div class="cc-table-cell-sub fst-italic">Note: <?= htmlspecialchars(mb_strimwidth((string) $log['remarks'], 0, 100, '...')) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($hasTurnout): ?>
                                        <div class="small">
                                            <span class="fw-bold text-success"><?= (int) $log['turnout_present'] ?></span>
                                            <span class="text-muted">/ <?= (int) $log['turnout_total'] ?></span>
                                        </div>
                                        <?php if ($turnoutPct !== null): ?>
                                            <div class="cc-progress mt-1" style="height:6px;max-width:95px;">
                                                <div class="cc-progress-bar is-success" style="width:<?= min(100, $turnoutPct) ?>%"></div>
                                            </div>
                                            <div class="cc-table-cell-sub"><?= $turnoutPct ?>% present</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="cc-avatar cc-avatar-sm"><?= htmlspecialchars(cocurricularUiInitials((string) ($log['actor_name'] ?? 'SY'))) ?></span>
                                        <span class="fw-semibold small" style="color:var(--cc-heading);"><?= htmlspecialchars((string) ($log['actor_name'] ?? 'System')) ?></span>
                                    </div>
                                </td>
                                <td class="text-end text-nowrap cc-no-print">
                                    <?php if ($hasAttachment): ?>
                                        <a href="?download_attachment=<?= $logId ?>" target="_blank" rel="noopener"
                                           class="btn btn-outline-primary btn-sm py-1 px-2" title="View documentation attachment">
                                            <i class="fas fa-paperclip"></i>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($canMutateLogs && $isManual): ?>
                                        <form method="POST" action="" class="d-inline" onsubmit="return confirm('Remove this manual activity log entry?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_log">
                                            <input type="hidden" name="log_id" value="<?= $logId ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm py-1 px-2" title="Delete manual log">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="cc-badge cc-badge-neutral" title="System audit trail entries are immutable">
                                            <i class="fas fa-lock"></i>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
    </div><!-- /.cc-no-print -->

    <!-- Official Printable Event & Activity Logs Report (Print-Only, BCP Institutional Layout) -->
    <article class="cc-print-only cc-print-doc" aria-label="Official Event and Activity Logs Report">
        <div class="cc-print-doc-header">
            <img src="<?= htmlspecialchars($logCrestUrl, ENT_QUOTES, 'UTF-8') ?>"
                 alt="<?= htmlspecialchars(INSTITUTION) ?>"
                 class="cc-print-doc-crest"
                 onerror="this.style.display='none';">
            <div class="cc-print-doc-school">
                <h2>Bestlink College of the Philippines, INC.</h2>
                <p>#1071 Brgy. Kaligayahan, Quirino Highway Novaliches Quezon City</p>
            </div>
        </div>

        <div class="cc-print-doc-title">Event &amp; Activity Logs Report</div>

        <div class="cc-print-meta-grid">
            <div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Prepared By:</span>
                    <span class="fw-semibold text-uppercase"><?= htmlspecialchars($logPrintUserName) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Scope / Club:</span>
                    <span><?= htmlspecialchars($logSelectedClubLabel) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Date Period:</span>
                    <span><?= htmlspecialchars($logDateScopeLabel) ?></span>
                </div>
            </div>
            <div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Reference No.:</span>
                    <span class="cc-print-red"><?= htmlspecialchars($logRefCode) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Date Generated:</span>
                    <span><?= htmlspecialchars(date('F j, Y')) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Academic Year:</span>
                    <span><?= htmlspecialchars($logAcadYear) ?></span>
                </div>
            </div>
        </div>

        <table class="cc-print-table">
            <thead>
                <tr>
                    <th style="width:92px;">Date &amp; Time</th>
                    <th style="width:140px;">Club &amp; Event</th>
                    <th style="width:110px;">Action Type</th>
                    <th>Title &amp; Summary</th>
                    <th style="width:76px;">Turnout</th>
                    <th style="width:110px;">Recorded By</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-3" style="color:#4b5563;">
                            No event or activity logs recorded for the selected criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <?php
                        $typeKey = (string) ($log['action_type'] ?? '');
                        $meta = $actionMeta[$typeKey] ?? ['label' => ucwords(str_replace('_', ' ', $typeKey))];
                        $hasTurnout = ($log['turnout_present'] !== null && $log['turnout_total'] !== null);
                        ?>
                        <tr>
                            <td class="text-center text-nowrap">
                                <div class="fw-semibold"><?= htmlspecialchars(date('M j, Y', strtotime((string) $log['logged_at']))) ?></div>
                                <div style="font-size:0.66rem;color:#4b5563;"><?= htmlspecialchars(date('g:i A', strtotime((string) $log['logged_at']))) ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= htmlspecialchars((string) ($log['club_name'] ?? 'Administrator')) ?></div>
                                <?php if (!empty($log['event_title'])): ?>
                                    <div style="font-size:0.66rem;color:#4b5563;"><?= htmlspecialchars((string) $log['event_title']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center fw-semibold"><?= htmlspecialchars((string) $meta['label']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= htmlspecialchars((string) $log['title']) ?></div>
                                <div style="font-size:0.68rem;color:#374151;"><?= htmlspecialchars(mb_strimwidth((string) $log['summary'], 0, 150, '...')) ?></div>
                            </td>
                            <td class="text-center text-nowrap">
                                <?= $hasTurnout ? ((int) $log['turnout_present'] . ' / ' . (int) $log['turnout_total']) : '&mdash;' ?>
                            </td>
                            <td class="text-center"><?= htmlspecialchars((string) ($log['actor_name'] ?? 'System')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="cc-print-totals">
            <div>Total Logged Entries: <span class="cc-print-red"><?= (int) $summaryStats['total_logs'] ?></span></div>
            <div style="display:flex;gap:1rem;flex-wrap:wrap;">
                <span>Post-Event Reports: <span class="cc-print-red"><?= (int) $summaryStats['post_event_reports'] ?></span></span>
                <span>Manual Activity Logs: <span class="cc-print-red"><?= (int) $summaryStats['manual_logs'] ?></span></span>
                <span>Logged This Month: <span class="cc-print-red"><?= (int) $summaryStats['this_month'] ?></span></span>
            </div>
        </div>

        <div class="cc-print-summary-box">
            <div style="font-weight:800;text-transform:uppercase;font-size:0.72rem;margin-bottom:0.4rem;">Audit &amp; Activity Summary</div>
            <div class="cc-print-summary-row">
                <span>Post-Event Completion Reports</span>
                <span><?= (int) $summaryStats['post_event_reports'] ?></span>
            </div>
            <div class="cc-print-summary-row">
                <span>Manual Club Meeting &amp; Activity Logs</span>
                <span><?= (int) $summaryStats['manual_logs'] ?></span>
            </div>
            <div class="cc-print-summary-row">
                <span>Entries Recorded This Month</span>
                <span><?= (int) $summaryStats['this_month'] ?></span>
            </div>
            <div class="cc-print-summary-grand">
                <span>Total Recorded Audit &amp; Activity Entries</span>
                <span><?= (int) $summaryStats['total_logs'] ?></span>
            </div>
            <div style="margin-top:0.6rem;font-size:0.68rem;color:#374151;">
                <strong>Note:</strong> System-generated activity trail entries are immutable accreditation records generated from SMS 2 Co-Curricular operations as of <?= htmlspecialchars(date('F j, Y')) ?>.
            </div>
        </div>

        <div class="cc-print-signatures">
            <div>
                <div class="cc-print-sig-label">Prepared By:</div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name"><?= htmlspecialchars($logPrintUserName) ?></div>
                    <div class="cc-print-sig-line">Signature Over Printed Name</div>
                </div>
            </div>
            <div>
                <div class="cc-print-sig-label">Checked and Verified By:</div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name">Co-Curricular Administrator</div>
                    <div class="cc-print-sig-line">Office of Student Affairs &mdash; Operations &amp; Audit</div>
                </div>
            </div>
        </div>
    </article>
</div>

<!-- Create Post-Event Report / Manual Activity Log Modal -->
<?php if (!empty($accessibleClubs)): ?>
<div class="modal fade" id="createActivityLogModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_log">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fas fa-clipboard-check text-primary me-2"></i>Log Event Report or Club Activity</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="logEntryType" class="form-label small fw-semibold">Entry Type</label>
                            <select id="logEntryType" name="entry_type" class="form-select">
                                <option value="post_event_report">Post-Event Activity Report (Linked to Event)</option>
                                <option value="manual_activity_log">Manual Club Activity / Meeting Log</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="logClubId" class="form-label small fw-semibold">Student Club</label>
                            <select id="logClubId" name="club_id" class="form-select" required>
                                <?php foreach ($accessibleClubs as $ac): ?>
                                    <option value="<?= (int) $ac['id'] ?>" <?= $filterClubId === (int) $ac['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string) $ac['club_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12" id="linkedEventWrapper">
                            <label for="logEventId" class="form-label small fw-semibold">Linked Club Event</label>
                            <select id="logEventId" name="event_id" class="form-select">
                                <option value="0">-- Select Club Event --</option>
                            </select>
                            <div id="eventTurnoutPreview" class="small text-muted mt-1"></div>
                        </div>

                        <div class="col-12">
                            <label for="logTitle" class="form-label small fw-semibold">Activity / Report Title</label>
                            <input type="text" id="logTitle" name="title" class="form-control" required placeholder="e.g., Post-Event Completion Report: Annual Coding Workshop">
                        </div>

                        <div class="col-12">
                            <label for="logSummary" class="form-label small fw-semibold">Activity Summary &amp; Outcomes</label>
                            <textarea id="logSummary" name="summary" class="form-control" rows="3" minlength="10" required placeholder="Summarize what happened, key highlights, deliverables, and student participation..."></textarea>
                        </div>

                        <div class="col-md-6">
                            <label for="logTurnoutPresent" class="form-label small fw-semibold">Manual Turnout Present (Optional fallback)</label>
                            <input type="number" min="0" id="logTurnoutPresent" name="manual_turnout_present" class="form-control form-control-sm" placeholder="Auto-filled from attendance if linked">
                        </div>
                        <div class="col-md-6">
                            <label for="logTurnoutTotal" class="form-label small fw-semibold">Total Expected / Roster (Optional)</label>
                            <input type="number" min="0" id="logTurnoutTotal" name="manual_turnout_total" class="form-control form-control-sm" placeholder="Auto-filled from attendance if linked">
                        </div>

                        <div class="col-12">
                            <label for="logRemarks" class="form-label small fw-semibold">Recommendations / Remarks (Optional)</label>
                            <textarea id="logRemarks" name="remarks" class="form-control form-control-sm" rows="2" placeholder="Challenges encountered, next steps, or accreditation notes..."></textarea>
                        </div>

                        <div class="col-12">
                            <label for="logFile" class="form-label small fw-semibold">Documentation Attachment (Optional — PDF, JPG, PNG, WEBP, max 5MB)</label>
                            <input type="file" id="logFile" name="documentation_file" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png,.webp">
                        </div>

                        <div class="col-12" id="markCompletedWrapper">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" value="1" id="markEventCompleted" name="mark_event_completed" checked>
                                <label class="form-check-label small" for="markEventCompleted">
                                    Mark linked Published event as <strong>Completed</strong> upon saving this report
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                        <i class="fas fa-save me-1"></i> Save Activity Log
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    const eventsByClub = <?= json_encode($eventsByClub, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const clubSelect = document.getElementById('logClubId');
    const eventSelect = document.getElementById('logEventId');
    const entryTypeSelect = document.getElementById('logEntryType');
    const turnoutPreview = document.getElementById('eventTurnoutPreview');
    const markCompletedWrap = document.getElementById('markCompletedWrapper');
    const titleInput = document.getElementById('logTitle');

    function populateEvents() {
        if (!clubSelect || !eventSelect) return;
        const cid = clubSelect.value;
        const list = eventsByClub[cid] || [];
        eventSelect.innerHTML = '<option value="0">-- Select Club Event --</option>';
        list.forEach(function (ev) {
            const opt = document.createElement('option');
            opt.value = ev.id;
            opt.textContent = ev.title + (ev.event_date ? ' (' + ev.event_date + ')' : '') + ' [' + ev.status + ']';
            opt.dataset.present = ev.present;
            opt.dataset.total = ev.total;
            opt.dataset.rate = ev.rate_pct;
            opt.dataset.title = ev.title;
            eventSelect.appendChild(opt);
        });
        updateTurnoutHint();
    }

    function updateTurnoutHint() {
        if (!eventSelect || !turnoutPreview) return;
        const sel = eventSelect.options[eventSelect.selectedIndex];
        if (!sel || sel.value === '0') {
            turnoutPreview.textContent = '';
            return;
        }
        const total = parseInt(sel.dataset.total || '0', 10);
        const present = parseInt(sel.dataset.present || '0', 10);
        const rate = sel.dataset.rate || '0';
        if (total > 0) {
            turnoutPreview.innerHTML = '<i class="fas fa-check-circle text-success me-1"></i>Auto-detected attendance turnout: <strong>' + present + ' / ' + total + ' (' + rate + '%)</strong> will be attached automatically.';
        } else {
            turnoutPreview.innerHTML = '<i class="fas fa-info-circle text-muted me-1"></i>No recorded attendance roster yet for this event. You may enter manual turnout counts below.';
        }
        if (entryTypeSelect && entryTypeSelect.value === 'post_event_report' && titleInput && titleInput.value.trim() === '') {
            titleInput.value = 'Post-Event Report: ' + (sel.dataset.title || '');
        }
    }

    function syncEntryType() {
        if (!entryTypeSelect || !markCompletedWrap) return;
        const isPost = entryTypeSelect.value === 'post_event_report';
        markCompletedWrap.style.display = isPost ? '' : 'none';
        if (eventSelect) {
            eventSelect.required = isPost;
        }
    }

    if (clubSelect) clubSelect.addEventListener('change', populateEvents);
    if (eventSelect) eventSelect.addEventListener('change', updateTurnoutHint);
    if (entryTypeSelect) entryTypeSelect.addEventListener('change', syncEntryType);

    populateEvents();
    syncEntryType();
})();
</script>
<?php endif; ?>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
