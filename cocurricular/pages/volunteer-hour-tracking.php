<?php
/**
 * SMS 2 - Volunteer Hour Tracking
 * Module: Co-Curricular (Task F — Submodule #9)
 *
 * Role-based Volunteer Opportunities, Student Service Hour Logging,
 * Adviser/OSA Verification, Auto-Credit from Event Attendance, Leaderboard,
 * CSV Export, and Printable Service Summary.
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
$isStudentUser = ($roleKey === 'student');
$isFacultyUser = !$hasCampusScope && !$isStudentUser && (
    in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || (function_exists('cocurricularIsValidFacultyUser') && cocurricularIsValidFacultyUser($currentUserId))
);
$isManager = $isOsaAdmin || $isFacultyUser;

if (!$isManager && !$isAcadOfficer && !$isStudentUser) {
    http_response_code(403);
    exit('Unauthorized: You do not have access to Volunteer Hour Tracking.');
}

// Accessible clubs per role
$accessibleClubs = [];
$studentApprovedClubIds = [];
if ($hasCampusScope) {
    $accessibleClubs = cocurricularFetchClubs();
} elseif ($isFacultyUser) {
    $accessibleClubs = cocurricularGetClubsForFacultyAdviser($currentUserId);
} elseif ($isStudentUser) {
    foreach (cocurricularFetchStudentMemberships($currentUserId) as $m) {
        if ((string) ($m['status'] ?? '') === 'Approved') {
            $cid = (int) $m['club_id'];
            $studentApprovedClubIds[$cid] = true;
            $accessibleClubs[] = [
                'id'        => $cid,
                'club_name' => (string) ($m['club_name'] ?? 'Club'),
                'category'  => (string) ($m['category'] ?? ''),
            ];
        }
    }
}

// Secure Proof Attachment Download (?download_proof=LOG_ID)
$downloadLogId = (int) ($_GET['download_proof'] ?? 0);
if ($downloadLogId > 0) {
    $logRow = cocurricularGetVolunteerLogById($downloadLogId);
    if (!$logRow) {
        http_response_code(404);
        exit('Volunteer proof not found.');
    }
    $authorized = $hasCampusScope
        || ($isFacultyUser && cocurricularIsFacultyAdviserOfClub($currentUserId, (int) $logRow['club_id']))
        || ($isStudentUser && (int) $logRow['user_id'] === $currentUserId);
    if (!$authorized) {
        http_response_code(403);
        exit('Unauthorized.');
    }
    $storedPath = ltrim(str_replace('\\', '/', trim((string) ($logRow['proof_path'] ?? ''))), '/');
    if ($storedPath === '' || !str_starts_with($storedPath, 'cocurricular_volunteers/')) {
        http_response_code(404);
        exit('Proof attachment missing.');
    }
    $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
    $filePath = realpath(ROOT_PATH . '/storage/uploads/' . $storedPath);
    if ($uploadsRoot === false || $filePath === false || !is_file($filePath)
        || strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) !== 0) {
        http_response_code(404);
        exit('Proof file not found.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(403);
        exit('Unsupported proof file format.');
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
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$filterSearch = trim((string) ($_GET['search'] ?? ''));

if ($filterClubId > 0) {
    if ($isFacultyUser && !cocurricularIsFacultyAdviserOfClub($currentUserId, $filterClubId)) {
        http_response_code(403);
        exit('Unauthorized: You can only view volunteer logs for your assigned club.');
    }
    if ($isStudentUser && !isset($studentApprovedClubIds[$filterClubId])) {
        http_response_code(403);
        exit('Unauthorized: You must be an approved member of this club.');
    }
}

$notice = '';
$noticeType = 'success';
if (!empty($_SESSION['cocurricular_vol_flash'])) {
    $notice = (string) ($_SESSION['cocurricular_vol_flash']['message'] ?? '');
    $noticeType = (string) ($_SESSION['cocurricular_vol_flash']['type'] ?? 'success');
    unset($_SESSION['cocurricular_vol_flash']);
}

$redirectWithFlash = static function (string $message, string $type, int $clubId = 0): void {
    $_SESSION['cocurricular_vol_flash'] = ['message' => $message, 'type' => $type];
    $query = $clubId > 0 ? ('?club_id=' . $clubId) : '';
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/volunteer-hour-tracking.php' . $query, true, 303);
    exit;
};

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isAcadOfficer) {
        http_response_code(403);
        exit('Unauthorized: Academic Officers have read-only audit access to Volunteer Hour Tracking.');
    }
    requireCsrf($_POST['csrf_token'] ?? null);
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'create_opportunity') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularCreateVolunteerOpportunity([
            'club_id'      => (int) ($_POST['club_id'] ?? 0),
            'event_id'     => (int) ($_POST['event_id'] ?? 0),
            'title'        => (string) ($_POST['title'] ?? ''),
            'description'  => (string) ($_POST['description'] ?? ''),
            'service_date' => (string) ($_POST['service_date'] ?? ''),
            'location'     => (string) ($_POST['location'] ?? ''),
            'max_hours'    => (float) ($_POST['max_hours'] ?? 4),
        ], $currentUserId, $isOsaAdmin);
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    } elseif ($action === 'submit_hours') {
        if (!$isStudentUser) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $proofPath = '';
        $uploadErr = '';
        if (isset($_FILES['proof_file']) && !empty($_FILES['proof_file']['name'])) {
            $upload = smsSecureUpload($_FILES['proof_file'], [
                'subdir'    => 'cocurricular_volunteers',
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
                $uploadErr = 'Proof file: ' . (string) $upload['error'];
            } else {
                $proofPath = 'cocurricular_volunteers/' . $upload['stored_name'];
            }
        }
        if ($uploadErr !== '') {
            $notice = $uploadErr;
            $noticeType = 'danger';
        } else {
            $res = cocurricularSubmitVolunteerHours([
                'club_id'        => (int) ($_POST['club_id'] ?? 0),
                'opportunity_id' => (int) ($_POST['opportunity_id'] ?? 0),
                'activity_title' => (string) ($_POST['activity_title'] ?? ''),
                'service_date'   => (string) ($_POST['service_date'] ?? ''),
                'hours_logged'   => (float) ($_POST['hours_logged'] ?? 0),
                'proof_notes'    => (string) ($_POST['proof_notes'] ?? ''),
                'proof_path'     => $proofPath,
            ], $currentUserId);
            if ($res['success']) {
                $redirectWithFlash($res['message'], 'success', $filterClubId);
            }
            $notice = (string) $res['message'];
            $noticeType = 'danger';
        }
    } elseif ($action === 'review_hours') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularReviewVolunteerLog(
            (int) ($_POST['log_id'] ?? 0),
            (string) ($_POST['decision'] ?? ''),
            (string) ($_POST['remarks'] ?? ''),
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    } elseif ($action === 'auto_credit_event') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularAutoCreditEventVolunteerHours(
            (int) ($_POST['event_id'] ?? 0),
            (float) ($_POST['hours_per_student'] ?? 2),
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    }
}

$opportunities = cocurricularFetchVolunteerOpportunities(
    ['club_id' => $filterClubId],
    $isFacultyUser ? $currentUserId : null,
    $isStudentUser ? $currentUserId : null
);
$logs = cocurricularFetchVolunteerLogs(
    ['club_id' => $filterClubId, 'status' => $filterStatus, 'search' => $filterSearch],
    $isFacultyUser ? $currentUserId : null,
    $isStudentUser ? $currentUserId : null
);
$leaderboard = ($isManager || $isAcadOfficer)
    ? cocurricularGetVolunteerLeaderboard($isFacultyUser ? $currentUserId : null, $filterClubId, 8)
    : [];

// Compute KPI metrics
$verifiedHoursTotal = 0.0;
$pendingCount = 0;
$verifiedLogsCount = 0;
foreach ($logs as $lg) {
    if ((string) $lg['status'] === 'Verified') {
        $verifiedHoursTotal += (float) $lg['hours_logged'];
        $verifiedLogsCount++;
    } elseif ((string) $lg['status'] === 'Pending') {
        $pendingCount++;
    }
}
$openOppsCount = count(array_filter($opportunities, static fn (array $o): bool => (string) $o['status'] === 'Open'));

// CSV Export
if (isset($_GET['export']) && strtolower((string) $_GET['export']) === 'csv') {
    $csvSafe = static function (string $val): string {
        $t = ltrim($val);
        return ($t !== '' && in_array($t[0], ['=', '+', '-', '@'], true)) ? ("'" . $val) : $val;
    };
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="cocurricular-volunteer-hours-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Log ID', 'Service Date', 'Club', 'Student', 'Student ID', 'Activity Title', 'Hours', 'Status', 'Verified By', 'Remarks']);
        foreach ($logs as $row) {
            fputcsv($out, [
                (int) $row['id'],
                (string) $row['service_date'],
                $csvSafe((string) $row['club_name']),
                $csvSafe((string) ($row['student_name'] ?? '')),
                $csvSafe((string) ($row['student_id'] ?? '')),
                $csvSafe((string) $row['activity_title']),
                number_format((float) $row['hours_logged'], 2, '.', ''),
                (string) $row['status'],
                $csvSafe((string) ($row['verified_by_name'] ?? '')),
                $csvSafe((string) ($row['remarks'] ?? '')),
            ]);
        }
        fclose($out);
    }
    exit;
}

// Accessible club events for Auto-Credit modal (Managers only)
$creditableEvents = [];
if ($isManager) {
    foreach ($accessibleClubs as $ac) {
        foreach (cocurricularFetchEventsForAssignedClub((int) $ac['id']) as $ev) {
            if (in_array((string) $ev['status'], ['Published', 'Completed'], true)) {
                $ev['club_name'] = (string) $ac['club_name'];
                $creditableEvents[] = $ev;
            }
        }
    }
}

$exportUrl = '?' . http_build_query(array_filter([
    'club_id' => $filterClubId > 0 ? $filterClubId : null,
    'status'  => $filterStatus !== '' ? $filterStatus : null,
    'search'  => $filterSearch !== '' ? $filterSearch : null,
    'export'  => 'csv',
]));

$pageTitle = 'Volunteer Hour Tracking';
$isStudentPortalView = $isStudentUser;
if ($isStudentUser) {
    $activeModule = 'student_portal';
    $activePage = 'volunteer-hour-tracking';
    $breadcrumbs = [
        ['label' => 'Student Portal', 'url' => BASE_URL . '/modules/student-portal/pages/dashboard.php'],
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/pages/club-directory.php'],
        ['label' => 'Volunteer Hour Tracking', 'url' => null],
    ];
} elseif ($isFacultyUser) {
    $activeModule = 'faculty';
    $activePage = 'volunteer-hour-tracking';
    $breadcrumbs = [
        ['label' => 'Faculty Portal', 'url' => BASE_URL . '/modules/faculty/index.php'],
        ['label' => 'Assigned Club', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php'],
        ['label' => 'Volunteer Hour Tracking', 'url' => null],
    ];
} else {
    $activeModule = 'cocurricular';
    $activePage = 'volunteer-hour-tracking';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Volunteer Hour Tracking', 'url' => null],
    ];
}

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);

$volCrestUrl = is_readable(ROOT_PATH . '/images/bcp-crest.png')
    ? BASE_URL . '/images/bcp-crest.png'
    : smsBrandLogoUrl();
$volRefCode = 'BCP-VOL-' . date('Y') . '-' . str_pad((string) max(0, $currentUserId), 5, '0', STR_PAD_LEFT);
$volAcadYear = ((int) date('n') >= 6)
    ? date('Y') . '-' . ((int) date('Y') + 1)
    : ((int) date('Y') - 1) . '-' . date('Y');
$volPrintUserName = (string) ($_SESSION['user_name'] ?? 'Student');
$volPrintStudentId = (string) ($_SESSION['student_id'] ?? '');
$volPrintEmail = (string) ($_SESSION['user_email'] ?? '');
$volSelectedClubLabel = 'All Accessible Clubs';
if ($filterClubId > 0) {
    foreach ($accessibleClubs as $acItem) {
        if ((int) $acItem['id'] === $filterClubId) {
            $volSelectedClubLabel = (string) $acItem['club_name'];
            break;
        }
    }
}
?>

<div class="cc-page">
    <div class="cc-no-print">
    <?php cocurricularRenderSubnav('volunteer-hour-tracking'); ?>

    <header class="cc-hero">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-hands-helping"></i> Co-Curricular &middot; Civic Engagement
                </div>
                <h1 class="cc-hero-title">Volunteer Hour Tracking</h1>
                <p class="cc-hero-subtitle">
                    <?php if ($isStudentUser): ?>
                        Browse club volunteer drives, log rendered community service hours, and print your verified Volunteer Service Summary.
                    <?php elseif ($isAcadOfficer): ?>
                        Read-only civic-service audit of student volunteer hours, verified community engagement logs, and campus leaderboards.
                    <?php elseif ($isFacultyUser): ?>
                        Post volunteer drives, verify student service logs, and auto-credit hours from club event attendance.
                    <?php else: ?>
                        Oversee campus-wide student volunteerism, verify community service logs, and generate service hour reports.
                    <?php endif; ?>
                </p>
            </div>
            <div class="cc-hero-actions cc-no-print">
                <?php if ($isStudentUser && !empty($accessibleClubs)): ?>
                    <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#submitVolunteerModal">
                        <i class="fas fa-plus-circle"></i> Log Volunteer Hours
                    </button>
                <?php elseif ($isManager && !empty($accessibleClubs)): ?>
                    <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#createOppModal">
                        <i class="fas fa-plus-circle"></i> New Volunteer Drive
                    </button>
                    <button type="button" class="cc-btn-white" data-bs-toggle="modal" data-bs-target="#autoCreditModal">
                        <i class="fas fa-magic"></i> Auto-Credit Event
                    </button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($exportUrl) ?>" class="cc-btn-white">
                    <i class="fas fa-file-csv"></i> Export CSV
                </a>
                <button type="button" class="cc-btn-glass" onclick="window.print()">
                    <i class="fas fa-print"></i> Print Summary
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

    <!-- KPI Row -->
    <div class="cc-kpi-grid">
        <div class="cc-kpi-card tone-success">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label"><?= $isStudentUser ? 'My Verified Hours' : 'Total Verified Hours' ?></div>
                <div class="cc-kpi-value"><?= number_format($verifiedHoursTotal, 1) ?> <small>hrs</small></div>
                <div class="cc-kpi-sub">Approved community service</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-clock"></i></div>
        </div>
        <div class="cc-kpi-card tone-primary">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Verified Entries</div>
                <div class="cc-kpi-value"><?= $verifiedLogsCount ?></div>
                <div class="cc-kpi-sub">Confirmed volunteer records</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-check-circle"></i></div>
        </div>
        <div class="cc-kpi-card tone-warning">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Pending Verification</div>
                <div class="cc-kpi-value"><?= $pendingCount ?></div>
                <div class="cc-kpi-sub">Awaiting adviser review</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-hourglass-half"></i></div>
        </div>
        <div class="cc-kpi-card tone-info">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Open Volunteer Drives</div>
                <div class="cc-kpi-value"><?= $openOppsCount ?></div>
                <div class="cc-kpi-sub">Active outreach opportunities</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-bullhorn"></i></div>
        </div>
    </div>

    <?php if (empty($accessibleClubs)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-hands-helping"></i></div>
            <h2 class="cc-empty-title"><?= $isStudentUser ? 'No Approved Club Memberships Yet' : 'No Assigned Club Found' ?></h2>
            <p class="cc-empty-text mb-0">
                <?= $isStudentUser ? 'Join an accredited club first to participate in volunteer drives and log service hours.' : 'You are not assigned as a Faculty Adviser to any club yet.' ?>
            </p>
        </div>
    <?php else: ?>
        <!-- Active Volunteer Opportunities Strip -->
        <?php if (!empty($opportunities)): ?>
            <div class="cc-card mb-4 cc-no-print">
                <div class="cc-card-header">
                    <div>
                        <h2 class="cc-card-title"><i class="fas fa-bullhorn text-info"></i> Volunteer Drives &amp; Opportunities</h2>
                        <p class="cc-card-subtitle">Published civic outreach activities open for student participation.</p>
                    </div>
                    <span class="cc-badge cc-badge-info"><?= count($opportunities) ?> listed</span>
                </div>
                <div class="cc-card-body">
                    <div class="row g-3">
                        <?php foreach (array_slice($opportunities, 0, 6) as $opp): ?>
                            <div class="col-md-6 col-lg-4">
                                <div class="cc-opp-card">
                                    <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                        <span class="cc-badge cc-badge-dot <?= $opp['status'] === 'Open' ? 'cc-badge-success' : 'cc-badge-neutral' ?>"><?= htmlspecialchars((string) $opp['status']) ?></span>
                                        <span class="cc-badge cc-badge-primary">Up to <?= number_format((float) $opp['max_hours'], 1) ?> hrs</span>
                                    </div>
                                    <h3 class="h6 fw-bold mb-1" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $opp['title']) ?></h3>
                                    <div class="small text-muted mb-2">
                                        <div><i class="fas fa-users me-1 text-primary"></i><?= htmlspecialchars((string) $opp['club_name']) ?> &middot; <?= htmlspecialchars(date('M j, Y', strtotime((string) $opp['service_date']))) ?></div>
                                        <?php if (!empty($opp['location'])): ?>
                                            <div><i class="fas fa-map-marker-alt me-1"></i><?= htmlspecialchars((string) $opp['location']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($opp['description'])): ?>
                                        <p class="small text-muted mb-3"><?= htmlspecialchars(mb_strimwidth((string) $opp['description'], 0, 100, '...')) ?></p>
                                    <?php endif; ?>
                                    <?php if ($isStudentUser && (string) $opp['status'] === 'Open'): ?>
                                        <button type="button" class="btn btn-outline-primary btn-sm mt-auto"
                                                data-bs-toggle="modal" data-bs-target="#submitVolunteerModal"
                                                data-opp-id="<?= (int) $opp['id'] ?>"
                                                data-opp-club="<?= (int) $opp['club_id'] ?>"
                                                data-opp-title="<?= htmlspecialchars((string) $opp['title'], ENT_QUOTES) ?>"
                                                data-opp-date="<?= htmlspecialchars((string) $opp['service_date'], ENT_QUOTES) ?>"
                                                data-opp-hours="<?= number_format((float) $opp['max_hours'], 1, '.', '') ?>">
                                            <i class="fas fa-clock me-1"></i> Log Hours for This Drive
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Filter Bar -->
        <form method="GET" action="" class="cc-filter-bar cc-no-print">
            <div class="row g-2 align-items-end">
                <div class="col-md-4">
                    <label for="vfClub" class="form-label">Club</label>
                    <select id="vfClub" name="club_id" class="form-select">
                        <option value="0">All Accessible Clubs</option>
                        <?php foreach ($accessibleClubs as $ac): ?>
                            <option value="<?= (int) $ac['id'] ?>" <?= $filterClubId === (int) $ac['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string) $ac['club_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="vfStatus" class="form-label">Status</label>
                    <select id="vfStatus" name="status" class="form-select">
                        <option value="">All Statuses</option>
                        <option value="Pending" <?= $filterStatus === 'Pending' ? 'selected' : '' ?>>Pending</option>
                        <option value="Verified" <?= $filterStatus === 'Verified' ? 'selected' : '' ?>>Verified</option>
                        <option value="Rejected" <?= $filterStatus === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                    </select>
                </div>
                <div class="col-md-5">
                    <label for="vfSearch" class="form-label">Search Ledger</label>
                    <div class="input-group">
                        <input type="text" id="vfSearch" name="search" class="form-control" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Activity title, club, notes...">
                        <button type="submit" class="btn btn-primary" title="Search"><i class="fas fa-search"></i></button>
                        <a href="<?= BASE_URL ?>/modules/cocurricular/pages/volunteer-hour-tracking.php" class="btn btn-outline-secondary d-inline-flex align-items-center" title="Reset"><i class="fas fa-undo"></i></a>
                    </div>
                </div>
            </div>
        </form>

        <div class="row g-4">
            <!-- Volunteer Hour Ledger -->
            <div class="<?= (($isManager || $isAcadOfficer) && !empty($leaderboard)) ? 'col-lg-8' : 'col-12' ?>">
                <div class="cc-card">
                    <div class="cc-card-header">
                        <div>
                            <h2 class="cc-card-title"><i class="fas fa-list-alt text-primary"></i> <?= $isStudentUser ? 'My Volunteer Service Ledger' : 'Volunteer Hour Submissions & Verification Queue' ?></h2>
                            <p class="cc-card-subtitle">Logged civic service activities and official verification status.</p>
                        </div>
                        <span class="cc-badge cc-badge-primary"><?= count($logs) ?> record(s)</span>
                    </div>
                    <?php if (empty($logs)): ?>
                        <div class="cc-card-body">
                            <div class="cc-empty border-0">
                                <div class="cc-empty-icon"><i class="fas fa-clipboard"></i></div>
                                <h3 class="cc-empty-title">No Volunteer Hour Logs Yet</h3>
                                <p class="cc-empty-text mb-0">Submitted student volunteer records will appear here once logged or auto-credited from event attendance.</p>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="cc-table" data-cc-paginate="1" data-cc-page-size="12">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <?php if ($isManager): ?><th>Student</th><?php endif; ?>
                                        <th>Club &amp; Activity</th>
                                        <th class="text-center">Hours</th>
                                        <th>Status</th>
                                        <th class="text-end cc-no-print">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($logs as $lg): ?>
                                        <?php
                                        $lgId = (int) $lg['id'];
                                        $lgSt = (string) $lg['status'];
                                        $ccLgBadge = match ($lgSt) {
                                            'Verified' => 'cc-badge-success',
                                            'Rejected' => 'cc-badge-danger',
                                            default    => 'cc-badge-warning',
                                        };
                                        ?>
                                        <tr>
                                            <td class="text-nowrap text-muted"><?= htmlspecialchars(date('M j, Y', strtotime((string) $lg['service_date']))) ?></td>
                                            <?php if ($isManager): ?>
                                                <td>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <span class="cc-avatar cc-avatar-sm"><?= htmlspecialchars(cocurricularUiInitials((string) ($lg['student_name'] ?? 'ST'))) ?></span>
                                                        <div>
                                                            <div class="cc-table-cell-title"><?= htmlspecialchars((string) ($lg['student_name'] ?? 'Student')) ?></div>
                                                            <?php if (!empty($lg['student_id'])): ?>
                                                                <div class="cc-table-cell-sub"><?= htmlspecialchars((string) $lg['student_id']) ?></div>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                </td>
                                            <?php endif; ?>
                                            <td>
                                                <div class="cc-table-cell-title"><?= htmlspecialchars((string) $lg['activity_title']) ?></div>
                                                <div class="small text-primary fw-semibold"><?= htmlspecialchars((string) $lg['club_name']) ?></div>
                                                <?php if (!empty($lg['proof_notes'])): ?>
                                                    <div class="cc-table-cell-sub"><?= htmlspecialchars(mb_strimwidth((string) $lg['proof_notes'], 0, 90, '...')) ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($lg['remarks'])): ?>
                                                    <div class="small text-danger fst-italic">Note: <?= htmlspecialchars((string) $lg['remarks']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center"><span class="cc-badge cc-badge-primary"><?= number_format((float) $lg['hours_logged'], 1) ?> hrs</span></td>
                                            <td>
                                                <span class="cc-badge cc-badge-dot <?= $ccLgBadge ?>">
                                                    <?= htmlspecialchars($lgSt) ?>
                                                </span>
                                            </td>
                                            <td class="text-end text-nowrap cc-no-print">
                                                <?php if (!empty($lg['proof_path'])): ?>
                                                    <a href="?download_proof=<?= $lgId ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm py-1 px-2" title="View proof">
                                                        <i class="fas fa-paperclip"></i>
                                                    </a>
                                                <?php endif; ?>
                                                <?php if ($isManager && $lgSt === 'Pending'): ?>
                                                    <form method="POST" action="" class="d-inline">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="review_hours">
                                                        <input type="hidden" name="log_id" value="<?= $lgId ?>">
                                                        <input type="hidden" name="decision" value="Verified">
                                                        <button type="submit" class="btn btn-success btn-sm py-1 px-2" title="Verify hours">
                                                            <i class="fas fa-check"></i>
                                                        </button>
                                                    </form>
                                                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Reject this volunteer hour submission?');">
                                                        <?= csrfField() ?>
                                                        <input type="hidden" name="action" value="review_hours">
                                                        <input type="hidden" name="log_id" value="<?= $lgId ?>">
                                                        <input type="hidden" name="decision" value="Rejected">
                                                        <input type="hidden" name="remarks" value="Insufficient proof or unverified activity">
                                                        <button type="submit" class="btn btn-outline-danger btn-sm py-1 px-2" title="Reject">
                                                            <i class="fas fa-times"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Manager / Academic Officer Service Hours Leaderboard -->
            <?php if (($isManager || $isAcadOfficer) && !empty($leaderboard)): ?>
                <div class="col-lg-4">
                    <div class="cc-card">
                        <div class="cc-card-header">
                            <div>
                                <h2 class="cc-card-title"><i class="fas fa-medal text-warning"></i> Top Student Volunteers</h2>
                                <p class="cc-card-subtitle">Ranked by cumulative verified service hours.</p>
                            </div>
                        </div>
                        <div class="list-group list-group-flush small">
                            <?php foreach ($leaderboard as $idx => $lb): ?>
                                <div class="list-group-item d-flex justify-content-between align-items-center py-3">
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="cc-avatar cc-avatar-sm <?= $idx === 0 ? 'cc-avatar-gold' : ($idx === 1 ? 'cc-avatar-success' : '') ?>">#<?= $idx + 1 ?></span>
                                        <div>
                                            <strong style="color:var(--cc-heading);"><?= htmlspecialchars((string) $lb['student_name']) ?></strong>
                                            <div class="text-muted" style="font-size:0.72rem;"><?= (int) $lb['sessions_count'] ?> verified entry(ies)</div>
                                        </div>
                                    </div>
                                    <span class="cc-badge cc-badge-success" style="font-size:0.82rem;">
                                        <?= number_format((float) $lb['total_hours'], 1) ?> hrs
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    </div><!-- /.cc-no-print -->

    <!-- Official Printable Volunteer Service Summary (Print-Only, COR-Inspired Institutional Layout) -->
    <article class="cc-print-only cc-print-doc" aria-label="Official Volunteer Service Summary">
        <div class="cc-print-doc-header">
            <img src="<?= htmlspecialchars($volCrestUrl, ENT_QUOTES, 'UTF-8') ?>"
                 alt="<?= htmlspecialchars(INSTITUTION) ?>"
                 class="cc-print-doc-crest"
                 onerror="this.style.display='none';">
            <div class="cc-print-doc-school">
                <h2>Bestlink College of the Philippines, INC.</h2>
                <p>#1071 Brgy. Kaligayahan, Quirino Highway Novaliches Quezon City</p>
            </div>
        </div>

        <div class="cc-print-doc-title">Volunteer Service Summary</div>

        <div class="cc-print-meta-grid">
            <div>
                <?php if ($isStudentUser): ?>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Student Number:</span>
                        <span class="cc-print-red"><?= htmlspecialchars($volPrintStudentId !== '' ? $volPrintStudentId : 'N/A') ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Student Name:</span>
                        <span class="fw-semibold text-uppercase"><?= htmlspecialchars($volPrintUserName) ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Email Address:</span>
                        <span><?= htmlspecialchars($volPrintEmail !== '' ? $volPrintEmail : '—') ?></span>
                    </div>
                <?php else: ?>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Prepared By:</span>
                        <span class="fw-semibold text-uppercase"><?= htmlspecialchars($volPrintUserName) ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Scope / Club:</span>
                        <span><?= htmlspecialchars($volSelectedClubLabel) ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Status Filter:</span>
                        <span><?= htmlspecialchars($filterStatus !== '' ? $filterStatus : 'All Statuses') ?></span>
                    </div>
                <?php endif; ?>
            </div>
            <div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Reference No.:</span>
                    <span class="cc-print-red"><?= htmlspecialchars($volRefCode) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Date Generated:</span>
                    <span><?= htmlspecialchars(date('F j, Y')) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Academic Year:</span>
                    <span><?= htmlspecialchars($volAcadYear) ?></span>
                </div>
            </div>
        </div>

        <table class="cc-print-table">
            <thead>
                <tr>
                    <th style="width:95px;">Service Date</th>
                    <?php if ($isManager || $isAcadOfficer): ?><th style="width:155px;">Student</th><?php endif; ?>
                    <th style="width:165px;">Organization / Club</th>
                    <th>Volunteer Activity &amp; Notes</th>
                    <th style="width:85px;">Hours</th>
                    <th style="width:90px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="<?= ($isManager || $isAcadOfficer) ? 6 : 5 ?>" class="text-center py-3" style="color:#4b5563;">
                            No volunteer service hour logs recorded for the selected criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $lg): ?>
                        <tr>
                            <td class="text-center text-nowrap"><?= htmlspecialchars(date('M j, Y', strtotime((string) $lg['service_date']))) ?></td>
                            <?php if ($isManager || $isAcadOfficer): ?>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars((string) ($lg['student_name'] ?? 'Student')) ?></div>
                                    <?php if (!empty($lg['student_id'])): ?>
                                        <div style="font-size:0.68rem;color:#4b5563;"><?= htmlspecialchars((string) $lg['student_id']) ?></div>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td class="fw-semibold"><?= htmlspecialchars((string) $lg['club_name']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= htmlspecialchars((string) $lg['activity_title']) ?></div>
                                <?php if (!empty($lg['proof_notes'])): ?>
                                    <div style="font-size:0.68rem;color:#4b5563;"><?= htmlspecialchars(mb_strimwidth((string) $lg['proof_notes'], 0, 120, '...')) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center fw-bold"><?= number_format((float) $lg['hours_logged'], 1) ?> hrs</td>
                            <td class="text-center fw-semibold"><?= htmlspecialchars((string) $lg['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="cc-print-totals">
            <div>Total Entries Listed: <span class="cc-print-red"><?= count($logs) ?></span></div>
            <div style="display:flex;gap:1rem;flex-wrap:wrap;">
                <span>Verified Entries: <span class="cc-print-red"><?= $verifiedLogsCount ?></span></span>
                <span>Pending Verification: <span class="cc-print-red"><?= $pendingCount ?></span></span>
                <span>Total Verified Hours: <span class="cc-print-red"><?= number_format($verifiedHoursTotal, 1) ?> hrs</span></span>
            </div>
        </div>

        <div class="cc-print-summary-box">
            <div style="font-weight:800;text-transform:uppercase;font-size:0.72rem;margin-bottom:0.4rem;">Service Hours Summary</div>
            <div class="cc-print-summary-row">
                <span>Verified Volunteer Entries</span>
                <span><?= $verifiedLogsCount ?></span>
            </div>
            <div class="cc-print-summary-row">
                <span>Pending Verification Entries</span>
                <span><?= $pendingCount ?></span>
            </div>
            <div class="cc-print-summary-grand">
                <span>Total Cumulative Verified Volunteer Hours</span>
                <span><?= number_format($verifiedHoursTotal, 1) ?> hrs</span>
            </div>
            <div style="margin-top:0.6rem;font-size:0.68rem;color:#374151;">
                <strong>Note:</strong> Only volunteer service entries verified by an assigned Faculty Adviser or the Co-Curricular Administration are counted toward cumulative verified hours as of <?= htmlspecialchars(date('F j, Y')) ?>.
            </div>
        </div>

        <div class="cc-print-signatures">
            <div>
                <div class="cc-print-sig-label"><?= $isStudentUser ? 'Conforme:' : 'Prepared By:' ?></div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name"><?= htmlspecialchars($volPrintUserName) ?></div>
                    <div class="cc-print-sig-line">Signature Over Printed Name</div>
                </div>
            </div>
            <div>
                <div class="cc-print-sig-label">Checked and Verified By:</div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name">Co-Curricular Administrator</div>
                    <div class="cc-print-sig-line">Office of Student Affairs &mdash; Civic Engagement</div>
                </div>
            </div>
        </div>
    </article>
</div>

<!-- Student: Log Volunteer Hours Modal -->
<?php if ($isStudentUser && !empty($accessibleClubs)): ?>
<div class="modal fade" id="submitVolunteerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="submit_hours">
                <input type="hidden" name="opportunity_id" id="svOppId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fas fa-clock text-primary me-2"></i>Log Volunteer Service Hours</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label for="svClub" class="form-label small fw-semibold">Club</label>
                        <select id="svClub" name="club_id" class="form-select" required>
                            <?php foreach ($accessibleClubs as $ac): ?>
                                <option value="<?= (int) $ac['id'] ?>"><?= htmlspecialchars((string) $ac['club_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label for="svTitle" class="form-label small fw-semibold">Volunteer Activity Title</label>
                        <input type="text" id="svTitle" name="activity_title" class="form-control" required placeholder="e.g., Campus Clean-Up & Tree Planting Drive">
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label for="svDate" class="form-label small fw-semibold">Service Date</label>
                            <input type="date" id="svDate" name="service_date" class="form-control" required value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-6">
                            <label for="svHours" class="form-label small fw-semibold">Hours Rendered</label>
                            <input type="number" step="0.5" min="0.5" max="24" id="svHours" name="hours_logged" class="form-control" required value="2">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label for="svNotes" class="form-label small fw-semibold">Description of Tasks Rendered</label>
                        <textarea id="svNotes" name="proof_notes" class="form-control form-control-sm" rows="2" placeholder="Briefly describe your role or tasks completed..."></textarea>
                    </div>
                    <div>
                        <label for="svFile" class="form-label small fw-semibold">Proof Attachment (Optional — PDF/Image, max 5MB)</label>
                        <input type="file" id="svFile" name="proof_file" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png,.webp">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Submit for Verification</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Manager: Create Volunteer Drive Modal -->
<?php if ($isManager && !empty($accessibleClubs)): ?>
<div class="modal fade" id="createOppModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_opportunity">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fas fa-hands-helping text-primary me-2"></i>Create Volunteer Opportunity</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label for="opClub" class="form-label small fw-semibold">Club</label>
                        <select id="opClub" name="club_id" class="form-select" required>
                            <?php foreach ($accessibleClubs as $ac): ?>
                                <option value="<?= (int) $ac['id'] ?>" <?= $filterClubId === (int) $ac['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string) $ac['club_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label for="opTitle" class="form-label small fw-semibold">Volunteer Drive Title</label>
                        <input type="text" id="opTitle" name="title" class="form-control" required placeholder="e.g., Barangay Literacy Outreach">
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label for="opDate" class="form-label small fw-semibold">Service Date</label>
                            <input type="date" id="opDate" name="service_date" class="form-control" required value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-6">
                            <label for="opMax" class="form-label small fw-semibold">Max Credit Hours</label>
                            <input type="number" step="0.5" min="0.5" max="100" id="opMax" name="max_hours" class="form-control" required value="4">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label for="opLoc" class="form-label small fw-semibold">Location (Optional)</label>
                        <input type="text" id="opLoc" name="location" class="form-control form-control-sm" placeholder="e.g., BCP Main Campus / Barangay Hall">
                    </div>
                    <div>
                        <label for="opDesc" class="form-label small fw-semibold">Description (Optional)</label>
                        <textarea id="opDesc" name="description" class="form-control form-control-sm" rows="2"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Publish Opportunity</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Manager: Auto-Credit from Event Attendance Modal -->
<div class="modal fade" id="autoCreditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="auto_credit_event">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fas fa-magic text-info me-2"></i>Auto-Credit Hours from Event Attendance</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted">Automatically grant verified volunteer hours to every student marked <strong>Present</strong> in a club event's attendance roster.</p>
                    <div class="mb-3">
                        <label for="acEvent" class="form-label small fw-semibold">Select Club Event</label>
                        <select id="acEvent" name="event_id" class="form-select" required>
                            <option value="">-- Choose Published / Completed Event --</option>
                            <?php foreach ($creditableEvents as $ce): ?>
                                <option value="<?= (int) $ce['id'] ?>">
                                    <?= htmlspecialchars((string) $ce['club_name']) ?> — <?= htmlspecialchars((string) $ce['title']) ?> (<?= htmlspecialchars((string) $ce['event_date']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="acHours" class="form-label small fw-semibold">Verified Volunteer Hours per Present Attendee</label>
                        <input type="number" step="0.5" min="0.5" max="24" id="acHours" name="hours_per_student" class="form-control" required value="2">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Auto-Credit Present Students</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    const svModal = document.getElementById('submitVolunteerModal');
    if (svModal) {
        svModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            const oppId = btn ? (btn.getAttribute('data-opp-id') || '0') : '0';
            document.getElementById('svOppId').value = oppId;
            if (oppId !== '0' && btn) {
                const clubSel = document.getElementById('svClub');
                if (clubSel && btn.getAttribute('data-opp-club')) clubSel.value = btn.getAttribute('data-opp-club');
                if (btn.getAttribute('data-opp-title')) document.getElementById('svTitle').value = btn.getAttribute('data-opp-title');
                if (btn.getAttribute('data-opp-date')) document.getElementById('svDate').value = btn.getAttribute('data-opp-date');
                if (btn.getAttribute('data-opp-hours')) document.getElementById('svHours').value = btn.getAttribute('data-opp-hours');
            }
        });
    }
})();
</script>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
