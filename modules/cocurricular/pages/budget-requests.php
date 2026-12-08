<?php
/**
 * SMS 2 - Budget Requests
 * Module: Co-Curricular (Task D — Submodule #7)
 *
 * Role-based Club Budget Proposals, Itemized Breakdown, OSA Approval,
 * Post-Event Liquidation with Receipt Proofs, CSV Export, and Printable Forms.
 *  - OSA / Superadmin : Full oversight, approve/set approved amount, reject, audit liquidations
 *  - Faculty Adviser  : Club-scoped itemized proposals, endorsement, post-event liquidation uploads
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
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'superadmin'], 'cocurricular');
$isOsaStaff = !$isOsaAdmin && smsRoleAllowedForModule(['staff'], 'cocurricular');
$isAcadOfficer = !$isOsaAdmin && !$isOsaStaff && smsRoleAllowedForModule(['acad_officer'], 'cocurricular');
$hasCampusScope = $isOsaAdmin || $isOsaStaff || $isAcadOfficer;
$canOperateBudgets = $isOsaAdmin || $isOsaStaff;
$isFacultyUser = !$hasCampusScope && $roleKey !== 'student' && (
    in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || (function_exists('cocurricularIsValidFacultyUser') && cocurricularIsValidFacultyUser($currentUserId))
);
$canMutateBudgets = $canOperateBudgets || $isFacultyUser;

if (!$hasCampusScope && !$isFacultyUser) {
    http_response_code(403);
    exit('Unauthorized: Budget Requests are restricted to Administrators, Staff, Academic Officers, and Faculty Advisers.');
}

$facultyFilterId = $hasCampusScope ? null : $currentUserId;
$accessibleClubs = $hasCampusScope
    ? cocurricularFetchClubs()
    : cocurricularGetClubsForFacultyAdviser($currentUserId);

// Secure Liquidation Receipt Download (?download_receipt=ID)
$downloadReqId = (int) ($_GET['download_receipt'] ?? 0);
if ($downloadReqId > 0) {
    $reqRow = cocurricularGetBudgetRequestById($downloadReqId);
    if (!$reqRow) {
        http_response_code(404);
        exit('Receipt not found.');
    }
    if (!$hasCampusScope && !cocurricularIsFacultyAdviserOfClub($currentUserId, (int) $reqRow['club_id'])) {
        http_response_code(403);
        exit('Unauthorized.');
    }
    $storedPath = ltrim(str_replace('\\', '/', trim((string) ($reqRow['receipt_path'] ?? ''))), '/');
    if ($storedPath === '' || !str_starts_with($storedPath, 'cocurricular_budgets/')) {
        http_response_code(404);
        exit('Receipt file not found.');
    }
    $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
    $filePath = realpath(ROOT_PATH . '/storage/uploads/' . $storedPath);
    if ($uploadsRoot === false || $filePath === false || !is_file($filePath)
        || strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) !== 0) {
        http_response_code(404);
        exit('Receipt missing.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(403);
        exit('Unsupported file type.');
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

if ($filterClubId > 0 && !$hasCampusScope && !cocurricularIsFacultyAdviserOfClub($currentUserId, $filterClubId)) {
    http_response_code(403);
    exit('Unauthorized: You can only view budget requests for your assigned club.');
}

$notice = '';
$noticeType = 'success';
if (!empty($_SESSION['cocurricular_budget_flash'])) {
    $notice = (string) ($_SESSION['cocurricular_budget_flash']['message'] ?? '');
    $noticeType = (string) ($_SESSION['cocurricular_budget_flash']['type'] ?? 'success');
    unset($_SESSION['cocurricular_budget_flash']);
}

$redirectWithFlash = static function (string $message, string $type, int $clubId = 0): void {
    $_SESSION['cocurricular_budget_flash'] = ['message' => $message, 'type' => $type];
    $query = $clubId > 0 ? ('?club_id=' . $clubId) : '';
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/budget-requests.php' . $query, true, 303);
    exit;
};

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canMutateBudgets) {
        http_response_code(403);
        exit('Unauthorized: Academic Officers have read-only compliance audit access to Budget Requests.');
    }
    requireCsrf($_POST['csrf_token'] ?? null);
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'create_budget') {
        $res = cocurricularCreateBudgetRequest([
            'club_id'       => (int) ($_POST['club_id'] ?? 0),
            'event_id'      => (int) ($_POST['event_id'] ?? 0),
            'title'         => (string) ($_POST['title'] ?? ''),
            'purpose'       => (string) ($_POST['purpose'] ?? ''),
            'needed_date'   => (string) ($_POST['needed_date'] ?? ''),
            'save_as_draft' => !empty($_POST['save_as_draft']),
            'item_name'     => $_POST['item_name'] ?? [],
            'item_qty'      => $_POST['item_qty'] ?? [],
            'item_cost'     => $_POST['item_cost'] ?? [],
        ], $currentUserId, $isOsaAdmin, $isOsaStaff);
        if ($res['success']) {
            $redirectWithFlash($res['message'], 'success', $filterClubId);
        }
        $notice = (string) $res['message'];
        $noticeType = 'danger';
    } elseif (in_array($action, ['adviser_endorse', 'osa_approve', 'osa_reject'], true)) {
        if (in_array($action, ['osa_approve', 'osa_reject'], true) && !$isOsaAdmin) {
            http_response_code(403);
            exit('Unauthorized: Only the Administrator can approve or reject budget requests.');
        }
        $appAmtRaw = trim((string) ($_POST['approved_amount'] ?? ''));
        $appAmt = $appAmtRaw !== '' ? (float) $appAmtRaw : null;
        $res = cocurricularReviewBudgetRequest(
            (int) ($_POST['request_id'] ?? 0),
            $action,
            $currentUserId,
            $action === 'adviser_endorse' ? $canOperateBudgets : $isOsaAdmin,
            $appAmt,
            (string) ($_POST['remarks'] ?? '')
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    } elseif ($action === 'liquidate_budget') {
        $receiptPath = '';
        $uploadErr = '';
        if (isset($_FILES['receipt_file']) && !empty($_FILES['receipt_file']['name'])) {
            $upload = smsSecureUpload($_FILES['receipt_file'], [
                'subdir'    => 'cocurricular_budgets',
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
                $uploadErr = 'Receipt upload: ' . (string) $upload['error'];
            } else {
                $receiptPath = 'cocurricular_budgets/' . $upload['stored_name'];
            }
        }
        if ($uploadErr !== '') {
            $notice = $uploadErr;
            $noticeType = 'danger';
        } else {
            $res = cocurricularLiquidateBudgetRequest(
                (int) ($_POST['request_id'] ?? 0),
                (float) ($_POST['actual_spent'] ?? 0),
                $receiptPath,
                (string) ($_POST['remarks'] ?? ''),
                $currentUserId,
                $canOperateBudgets
            );
            $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
        }
    } elseif ($action === 'delete_budget') {
        $res = cocurricularDeleteBudgetRequest((int) ($_POST['request_id'] ?? 0), $currentUserId, $isOsaAdmin, $isOsaStaff);
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    }
}

$requests = cocurricularFetchBudgetRequests([
    'club_id' => $filterClubId,
    'status'  => $filterStatus,
    'search'  => $filterSearch,
], $facultyFilterId);
$summary = cocurricularGetBudgetSummary($facultyFilterId, $filterClubId);

// CSV Export
if (isset($_GET['export']) && strtolower((string) $_GET['export']) === 'csv') {
    $csvSafe = static function (string $val): string {
        $t = ltrim($val);
        return ($t !== '' && in_array($t[0], ['=', '+', '-', '@'], true)) ? ("'" . $val) : $val;
    };
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="cocurricular-budget-requests-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'Club', 'Title', 'Linked Event', 'Needed Date', 'Requested (PHP)', 'Approved (PHP)', 'Actual Spent (PHP)', 'Status', 'Submitted By', 'Remarks']);
        foreach ($requests as $r) {
            fputcsv($out, [
                (int) $r['id'],
                $csvSafe((string) $r['club_name']),
                $csvSafe((string) $r['title']),
                $csvSafe((string) ($r['event_title'] ?? '')),
                (string) $r['needed_date'],
                number_format((float) $r['requested_amount'], 2, '.', ''),
                $r['approved_amount'] !== null ? number_format((float) $r['approved_amount'], 2, '.', '') : '',
                $r['actual_spent'] !== null ? number_format((float) $r['actual_spent'], 2, '.', '') : '',
                (string) $r['status'],
                $csvSafe((string) ($r['submitted_by_name'] ?? '')),
                $csvSafe((string) ($r['remarks'] ?? '')),
            ]);
        }
        fclose($out);
    }
    exit;
}

// Events by club for modal
$eventsByClub = [];
foreach ($accessibleClubs as $ac) {
    $cid = (int) $ac['id'];
    $eventsByClub[$cid] = array_map(static fn (array $ev): array => [
        'id'         => (int) $ev['id'],
        'title'      => (string) $ev['title'],
        'event_date' => (string) ($ev['event_date'] ?? ''),
    ], cocurricularFetchEventsForAssignedClub($cid));
}

$exportUrl = '?' . http_build_query(array_filter([
    'club_id' => $filterClubId > 0 ? $filterClubId : null,
    'status'  => $filterStatus !== '' ? $filterStatus : null,
    'search'  => $filterSearch !== '' ? $filterSearch : null,
    'export'  => 'csv',
]));

$statusMeta = static function (string $st): array {
    return match ($st) {
        'Draft'            => ['label' => 'Draft',             'badge' => 'bg-secondary'],
        'Submitted'        => ['label' => 'Submitted',         'badge' => 'bg-info text-dark'],
        'Adviser_Approved' => ['label' => 'For Admin Approval', 'badge' => 'bg-warning text-dark'],
        'OSA_Approved'     => ['label' => 'Admin Approved',     'badge' => 'bg-success'],
        'Liquidated'       => ['label' => 'Liquidated',        'badge' => 'bg-primary'],
        'Rejected'         => ['label' => 'Rejected',          'badge' => 'bg-danger'],
        default            => ['label' => $st,                 'badge' => 'bg-secondary'],
    };
};

$pageTitle = 'Budget Requests';
if ($isFacultyUser) {
    $activeModule = 'faculty';
    $activePage = 'budget-requests';
    $breadcrumbs = [
        ['label' => 'Faculty Portal', 'url' => BASE_URL . '/modules/faculty/index.php'],
        ['label' => 'Assigned Club', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php'],
        ['label' => 'Budget Requests', 'url' => null],
    ];
} else {
    $activeModule = 'cocurricular';
    $activePage = 'budget-requests';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Budget Requests', 'url' => null],
    ];
}

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);

$bdgCrestUrl = is_readable(ROOT_PATH . '/images/bcp-crest.png')
    ? BASE_URL . '/images/bcp-crest.png'
    : smsBrandLogoUrl();
$bdgRefCode = 'BCP-BDG-' . date('Y') . '-' . str_pad((string) max(0, (int) ($currentUserId ?? 0)), 5, '0', STR_PAD_LEFT);
$bdgAcadYear = ((int) date('n') >= 6)
    ? date('Y') . '-' . ((int) date('Y') + 1)
    : ((int) date('Y') - 1) . '-' . date('Y');
$bdgPrintUserName = (string) ($_SESSION['user_name'] ?? 'Co-Curricular Officer');
$bdgSelectedClubLabel = 'All Accessible Clubs';
if ($filterClubId > 0) {
    foreach ($accessibleClubs as $acItem) {
        if ((int) $acItem['id'] === $filterClubId) {
            $bdgSelectedClubLabel = (string) $acItem['club_name'];
            break;
        }
    }
}
?>

<div class="cc-page">
    <div class="cc-no-print">
    <?php cocurricularRenderSubnav('budget-requests'); ?>

    <header class="cc-hero">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-file-invoice-dollar"></i> Co-Curricular &middot; Financial Operations
                </div>
                <h1 class="cc-hero-title">Club Budget Requests &amp; Liquidation</h1>
                <p class="cc-hero-subtitle">
                    <?php if ($isAcadOfficer): ?>
                        Read-only financial compliance audit of club budget proposals, approved funding totals, and liquidation receipts across all organizations.
                    <?php elseif ($isOsaStaff): ?>
                        Assist clubs with itemized budget preparation, draft endorsements, and post-event liquidation receipt logging. Final approvals are processed by the Administrator.
                    <?php elseif ($isOsaAdmin): ?>
                        Review itemized club funding proposals, set approved budgets, audit receipts, and monitor liquidation across all organizations.
                    <?php else: ?>
                        Prepare itemized event budget proposals, track Administrator approval, and upload post-event receipts for liquidation.
                    <?php endif; ?>
                </p>
            </div>
            <div class="cc-hero-actions cc-no-print">
                <?php if ($canMutateBudgets && !empty($accessibleClubs)): ?>
                    <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#createBudgetModal">
                        <i class="fas fa-plus-circle"></i> New Budget Request
                    </button>
                <?php endif; ?>
                <a href="<?= htmlspecialchars($exportUrl) ?>" class="cc-btn-white">
                    <i class="fas fa-file-csv"></i> Export CSV
                </a>
                <button type="button" class="cc-btn-glass" onclick="window.print()">
                    <i class="fas fa-print"></i> Print Form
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
        <div class="cc-kpi-card tone-warning">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Pending Review</div>
                <div class="cc-kpi-value"><?= (int) $summary['pending_count'] ?></div>
                <div class="cc-kpi-sub">Proposals awaiting action</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-hourglass-half"></i></div>
        </div>
        <div class="cc-kpi-card tone-primary">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Total Requested</div>
                <div class="cc-kpi-value" style="font-size:1.35rem;">&#8369;<?= number_format((float) $summary['requested_total'], 2) ?></div>
                <div class="cc-kpi-sub">Cumulative proposed funding</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-coins"></i></div>
        </div>
        <div class="cc-kpi-card tone-success">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Approved Budget Total</div>
                <div class="cc-kpi-value" style="font-size:1.35rem;">&#8369;<?= number_format((float) $summary['approved_total'], 2) ?></div>
                <div class="cc-kpi-sub">Authorized institutional funds</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-check-circle"></i></div>
        </div>
        <div class="cc-kpi-card tone-info">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Liquidated / Utilized</div>
                <div class="cc-kpi-value" style="font-size:1.35rem;">&#8369;<?= number_format((float) $summary['liquidated_total'], 2) ?></div>
                <div class="cc-kpi-sub">Accounted with receipts</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-receipt"></i></div>
        </div>
    </div>

    <!-- Filters -->
    <form method="GET" action="" class="cc-filter-bar cc-no-print">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label for="bfClub" class="form-label">Club</label>
                <select id="bfClub" name="club_id" class="form-select">
                    <option value="0">All Accessible Clubs</option>
                    <?php foreach ($accessibleClubs as $ac): ?>
                        <option value="<?= (int) $ac['id'] ?>" <?= $filterClubId === (int) $ac['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string) $ac['club_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="bfStatus" class="form-label">Status</label>
                <select id="bfStatus" name="status" class="form-select">
                    <option value="">All Statuses</option>
                    <option value="Draft" <?= $filterStatus === 'Draft' ? 'selected' : '' ?>>Draft</option>
                    <option value="Adviser_Approved" <?= $filterStatus === 'Adviser_Approved' ? 'selected' : '' ?>>For Admin Approval</option>
                    <option value="OSA_Approved" <?= $filterStatus === 'OSA_Approved' ? 'selected' : '' ?>>Admin Approved</option>
                    <option value="Liquidated" <?= $filterStatus === 'Liquidated' ? 'selected' : '' ?>>Liquidated</option>
                    <option value="Rejected" <?= $filterStatus === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>
            <div class="col-md-5">
                <label for="bfSearch" class="form-label">Search Proposals</label>
                <div class="input-group">
                    <input type="text" id="bfSearch" name="search" class="form-control" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Proposal title, purpose, event...">
                    <button type="submit" class="btn btn-primary" title="Search"><i class="fas fa-search"></i></button>
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/budget-requests.php" class="btn btn-outline-secondary d-inline-flex align-items-center" title="Reset"><i class="fas fa-undo"></i></a>
                </div>
            </div>
        </div>
    </form>

    <?php if (empty($accessibleClubs)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-user-tie"></i></div>
            <h2 class="cc-empty-title">No Assigned Club Found</h2>
            <p class="cc-empty-text mb-0">No assigned club was found for your account. Please contact the Administrator.</p>
        </div>
    <?php elseif (empty($requests)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-file-invoice-dollar"></i></div>
            <h2 class="cc-empty-title">No Budget Requests Found</h2>
            <p class="cc-empty-text"><?= $canMutateBudgets ? 'Create an itemized club budget proposal to submit for Administrator approval.' : 'No club budget proposals match the selected filters.' ?></p>
            <?php if ($canMutateBudgets): ?>
                <button type="button" class="btn btn-primary btn-sm px-4" data-bs-toggle="modal" data-bs-target="#createBudgetModal">
                    <i class="fas fa-plus-circle me-1"></i> Create First Budget Request
                </button>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="d-flex flex-column gap-3">
            <?php foreach ($requests as $req): ?>
                <?php
                $reqId = (int) $req['id'];
                $st = (string) $req['status'];
                $meta = $statusMeta($st);
                $items = (array) ($req['items'] ?? []);
                $canDelete = $canMutateBudgets && ($isOsaAdmin || !in_array($st, ['OSA_Approved', 'Liquidated'], true));
                $ccStBadge = match ($st) {
                    'OSA_Approved'     => 'cc-badge-success',
                    'Liquidated'       => 'cc-badge-primary',
                    'Adviser_Approved' => 'cc-badge-warning',
                    'Rejected'         => 'cc-badge-danger',
                    default            => 'cc-badge-neutral',
                };
                $approvedAmt = $req['approved_amount'] !== null ? (float) $req['approved_amount'] : null;
                $actualSpent = $req['actual_spent'] !== null ? (float) $req['actual_spent'] : null;
                $utilPct = ($approvedAmt !== null && $approvedAmt > 0 && $actualSpent !== null)
                    ? min(100, round(($actualSpent / $approvedAmt) * 100, 1))
                    : null;
                ?>
                <div class="cc-card">
                    <div class="cc-card-body p-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                            <div style="flex:1 1 320px;">
                                <div class="d-flex align-items-center flex-wrap gap-2 mb-2">
                                    <span class="cc-badge cc-badge-dot <?= $ccStBadge ?>"><?= htmlspecialchars($meta['label']) ?></span>
                                    <span class="cc-badge cc-badge-primary"><i class="fas fa-users"></i> <?= htmlspecialchars((string) $req['club_name']) ?></span>
                                    <span class="small text-muted"><i class="fas fa-calendar-day me-1"></i>Needed by: <strong><?= htmlspecialchars(date('M j, Y', strtotime((string) $req['needed_date']))) ?></strong></span>
                                </div>
                                <h2 class="h5 fw-bold mb-1" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $req['title']) ?></h2>
                                <?php if (!empty($req['event_title'])): ?>
                                    <div class="small text-muted mb-1"><i class="fas fa-link me-1"></i>Linked Event: <?= htmlspecialchars((string) $req['event_title']) ?></div>
                                <?php endif; ?>
                                <p class="small text-muted mb-0"><?= nl2br(htmlspecialchars((string) $req['purpose'])) ?></p>
                            </div>
                            <div class="cc-budget-summary-box text-md-end">
                                <div class="cc-meta-item-label">Requested Amount</div>
                                <div class="h5 fw-bold mb-1" style="color:var(--cc-heading);">&#8369;<?= number_format((float) $req['requested_amount'], 2) ?></div>
                                <?php if ($approvedAmt !== null): ?>
                                    <div class="small text-success fw-semibold">Approved: &#8369;<?= number_format($approvedAmt, 2) ?></div>
                                <?php endif; ?>
                                <?php if ($actualSpent !== null): ?>
                                    <div class="small text-primary fw-semibold">Actual Spent: &#8369;<?= number_format($actualSpent, 2) ?></div>
                                <?php endif; ?>
                                <?php if ($utilPct !== null): ?>
                                    <div class="cc-progress mt-2" style="height:6px;">
                                        <div class="cc-progress-bar is-success" style="width:<?= $utilPct ?>%"></div>
                                    </div>
                                    <div class="text-muted mt-1" style="font-size:0.7rem;"><?= $utilPct ?>% of approved budget utilized</div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if (!empty($items)): ?>
                            <div class="table-responsive mb-3 border rounded" style="border-color:var(--cc-border) !important;">
                                <table class="cc-table">
                                    <thead>
                                        <tr>
                                            <th>Item Description</th>
                                            <th class="text-center" style="width:90px;">Qty</th>
                                            <th class="text-end" style="width:130px;">Unit Cost</th>
                                            <th class="text-end" style="width:140px;">Subtotal</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($items as $it): ?>
                                            <tr>
                                                <td class="fw-semibold" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $it['item_name']) ?></td>
                                                <td class="text-center"><?= (int) $it['quantity'] ?></td>
                                                <td class="text-end">&#8369;<?= number_format((float) $it['unit_cost'], 2) ?></td>
                                                <td class="text-end fw-bold" style="color:var(--cc-heading);">&#8369;<?= number_format((float) $it['subtotal'], 2) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($req['remarks'])): ?>
                            <div class="small border-start border-3 border-primary ps-3 py-1 text-muted mb-3">
                                <strong>Remarks:</strong> <?= htmlspecialchars((string) $req['remarks']) ?>
                            </div>
                        <?php endif; ?>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 border-top cc-no-print">
                            <div class="small text-muted d-flex align-items-center gap-2">
                                <span class="cc-avatar cc-avatar-sm"><?= htmlspecialchars(cocurricularUiInitials((string) ($req['submitted_by_name'] ?? 'AD'))) ?></span>
                                <span>Submitted by <strong style="color:var(--cc-heading);"><?= htmlspecialchars((string) ($req['submitted_by_name'] ?? 'Adviser')) ?></strong> on <?= htmlspecialchars(date('M j, Y', strtotime((string) $req['created_at']))) ?></span>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <?php if (!empty($req['receipt_path'])): ?>
                                    <a href="?download_receipt=<?= $reqId ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">
                                        <i class="fas fa-receipt me-1"></i> View Receipt
                                    </a>
                                <?php endif; ?>

                                <?php if ($canMutateBudgets && in_array($st, ['Draft', 'Submitted'], true)): ?>
                                    <form method="POST" action="" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="adviser_endorse">
                                        <input type="hidden" name="request_id" value="<?= $reqId ?>">
                                        <button type="submit" class="btn btn-info btn-sm text-dark fw-semibold">
                                            <i class="fas fa-paper-plane me-1"></i> Endorse to Administrator
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($isOsaAdmin && in_array($st, ['Draft', 'Submitted', 'Adviser_Approved'], true)): ?>
                                    <button type="button" class="btn btn-success btn-sm fw-semibold"
                                            data-bs-toggle="modal" data-bs-target="#osaReviewBudgetModal"
                                            data-req-id="<?= $reqId ?>"
                                            data-req-title="<?= htmlspecialchars((string) $req['title'], ENT_QUOTES) ?>"
                                            data-req-amount="<?= number_format((float) $req['requested_amount'], 2, '.', '') ?>"
                                            data-review-mode="osa_approve">
                                        <i class="fas fa-check me-1"></i> Approve
                                    </button>
                                    <button type="button" class="btn btn-outline-danger btn-sm"
                                            data-bs-toggle="modal" data-bs-target="#osaReviewBudgetModal"
                                            data-req-id="<?= $reqId ?>"
                                            data-req-title="<?= htmlspecialchars((string) $req['title'], ENT_QUOTES) ?>"
                                            data-req-amount="<?= number_format((float) $req['requested_amount'], 2, '.', '') ?>"
                                            data-review-mode="osa_reject">
                                        <i class="fas fa-times me-1"></i> Reject
                                    </button>
                                <?php endif; ?>

                                <?php if ($canMutateBudgets && $st === 'OSA_Approved'): ?>
                                    <button type="button" class="btn btn-primary btn-sm fw-semibold"
                                            data-bs-toggle="modal" data-bs-target="#liquidateBudgetModal"
                                            data-req-id="<?= $reqId ?>"
                                            data-req-title="<?= htmlspecialchars((string) $req['title'], ENT_QUOTES) ?>"
                                            data-approved-amount="<?= number_format((float) ($req['approved_amount'] ?? $req['requested_amount']), 2, '.', '') ?>">
                                        <i class="fas fa-file-upload me-1"></i> Submit Liquidation
                                    </button>
                                <?php endif; ?>

                                <?php if ($canDelete): ?>
                                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Delete this budget request?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_budget">
                                        <input type="hidden" name="request_id" value="<?= $reqId ?>">
                                        <button type="submit" class="btn btn-outline-secondary btn-sm" title="Delete">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    </div><!-- /.cc-no-print -->

    <!-- Official Printable Budget Requests & Liquidation Summary (Print-Only, BCP Institutional Layout) -->
    <article class="cc-print-only cc-print-doc" aria-label="Official Club Budget Requests and Liquidation Summary">
        <div class="cc-print-doc-header">
            <img src="<?= htmlspecialchars($bdgCrestUrl, ENT_QUOTES, 'UTF-8') ?>"
                 alt="<?= htmlspecialchars(INSTITUTION) ?>"
                 class="cc-print-doc-crest"
                 onerror="this.style.display='none';">
            <div class="cc-print-doc-school">
                <h2>Bestlink College of the Philippines, INC.</h2>
                <p>#1071 Brgy. Kaligayahan, Quirino Highway Novaliches Quezon City</p>
            </div>
        </div>

        <div class="cc-print-doc-title">Club Budget Requests &amp; Liquidation Summary</div>

        <div class="cc-print-meta-grid">
            <div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Prepared By:</span>
                    <span class="fw-semibold text-uppercase"><?= htmlspecialchars($bdgPrintUserName) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Scope / Club:</span>
                    <span><?= htmlspecialchars($bdgSelectedClubLabel) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Status Filter:</span>
                    <span><?= htmlspecialchars($filterStatus !== '' ? str_replace('_', ' ', $filterStatus) : 'All Statuses') ?></span>
                </div>
            </div>
            <div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Reference No.:</span>
                    <span class="cc-print-red"><?= htmlspecialchars($bdgRefCode) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Date Generated:</span>
                    <span><?= htmlspecialchars(date('F j, Y')) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Academic Year:</span>
                    <span><?= htmlspecialchars($bdgAcadYear) ?></span>
                </div>
            </div>
        </div>

        <table class="cc-print-table">
            <thead>
                <tr>
                    <th style="width:135px;">Organization / Club</th>
                    <th>Proposal Title &amp; Itemized Breakdown</th>
                    <th style="width:82px;">Needed By</th>
                    <th style="width:92px;">Requested</th>
                    <th style="width:92px;">Approved</th>
                    <th style="width:92px;">Actual Spent</th>
                    <th style="width:88px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($requests)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-3" style="color:#4b5563;">
                            No club budget requests found for the selected criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($requests as $req): ?>
                        <?php
                        $st = (string) $req['status'];
                        $meta = $statusMeta($st);
                        $pItems = (array) ($req['items'] ?? []);
                        ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars((string) $req['club_name']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= htmlspecialchars((string) $req['title']) ?></div>
                                <?php if (!empty($req['purpose'])): ?>
                                    <div style="font-size:0.67rem;color:#4b5563;"><?= htmlspecialchars(mb_strimwidth((string) $req['purpose'], 0, 120, '...')) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($pItems)): ?>
                                    <div style="font-size:0.66rem;color:#374151;margin-top:0.2rem;">
                                        <?php
                                        $itemSummaries = [];
                                        foreach ($pItems as $pit) {
                                            $itemSummaries[] = (string) $pit['item_name'] . ' (' . (int) $pit['quantity'] . 'x ₱' . number_format((float) $pit['unit_cost'], 2) . ')';
                                        }
                                        echo 'Items: ' . htmlspecialchars(implode('; ', $itemSummaries));
                                        ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center text-nowrap"><?= htmlspecialchars(date('M j, Y', strtotime((string) $req['needed_date']))) ?></td>
                            <td class="text-end text-nowrap">&#8369;<?= number_format((float) $req['requested_amount'], 2) ?></td>
                            <td class="text-end text-nowrap"><?= $req['approved_amount'] !== null ? '&#8369;' . number_format((float) $req['approved_amount'], 2) : '&mdash;' ?></td>
                            <td class="text-end text-nowrap"><?= $req['actual_spent'] !== null ? '&#8369;' . number_format((float) $req['actual_spent'], 2) : '&mdash;' ?></td>
                            <td class="text-center fw-semibold"><?= htmlspecialchars((string) $meta['label']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="cc-print-totals">
            <div>Total Proposals Listed: <span class="cc-print-red"><?= count($requests) ?></span></div>
            <div style="display:flex;gap:1rem;flex-wrap:wrap;">
                <span>Pending Review: <span class="cc-print-red"><?= (int) $summary['pending_count'] ?></span></span>
                <span>Approved Total: <span class="cc-print-red">&#8369;<?= number_format((float) $summary['approved_total'], 2) ?></span></span>
                <span>Liquidated: <span class="cc-print-red">&#8369;<?= number_format((float) $summary['liquidated_total'], 2) ?></span></span>
            </div>
        </div>

        <div class="cc-print-summary-box">
            <div style="font-weight:800;text-transform:uppercase;font-size:0.72rem;margin-bottom:0.4rem;">Financial Utilization Summary (PHP)</div>
            <div class="cc-print-summary-row">
                <span>Total Proposed / Requested Budget</span>
                <span>&#8369;<?= number_format((float) $summary['requested_total'], 2) ?></span>
            </div>
            <div class="cc-print-summary-row">
                <span>Total Administrator Approved Budget</span>
                <span>&#8369;<?= number_format((float) $summary['approved_total'], 2) ?></span>
            </div>
            <div class="cc-print-summary-grand">
                <span>Total Liquidated / Actual Utilized</span>
                <span>&#8369;<?= number_format((float) $summary['liquidated_total'], 2) ?></span>
            </div>
            <div style="margin-top:0.6rem;font-size:0.68rem;color:#374151;">
                <strong>Note:</strong> All approved budgets require official post-event liquidation with supporting receipts audited by the Co-Curricular Administrator. Generated as of <?= htmlspecialchars(date('F j, Y')) ?>.
            </div>
        </div>

        <div class="cc-print-signatures">
            <div>
                <div class="cc-print-sig-label">Prepared By:</div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name"><?= htmlspecialchars($bdgPrintUserName) ?></div>
                    <div class="cc-print-sig-line">Signature Over Printed Name</div>
                </div>
            </div>
            <div>
                <div class="cc-print-sig-label">Checked and Verified By:</div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name">Co-Curricular Administrator</div>
                    <div class="cc-print-sig-line">Office of Student Affairs &mdash; Financial Operations</div>
                </div>
            </div>
        </div>
    </article>
</div>

<!-- Create Budget Request Modal -->
<?php if ($canMutateBudgets && !empty($accessibleClubs)): ?>
<div class="modal fade" id="createBudgetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_budget">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fas fa-file-invoice-dollar text-primary me-2"></i>New Club Budget Proposal</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="brClub" class="form-label small fw-semibold">Student Club</label>
                            <select id="brClub" name="club_id" class="form-select" required>
                                <?php foreach ($accessibleClubs as $ac): ?>
                                    <option value="<?= (int) $ac['id'] ?>" <?= $filterClubId === (int) $ac['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string) $ac['club_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="brEvent" class="form-label small fw-semibold">Linked Event (Optional)</label>
                            <select id="brEvent" name="event_id" class="form-select">
                                <option value="0">-- General Club Operations --</option>
                            </select>
                        </div>
                        <div class="col-md-8">
                            <label for="brTitle" class="form-label small fw-semibold">Proposal Title</label>
                            <input type="text" id="brTitle" name="title" class="form-control" required placeholder="e.g., Annual Tech Summit Materials & Catering">
                        </div>
                        <div class="col-md-4">
                            <label for="brDate" class="form-label small fw-semibold">Date Needed</label>
                            <input type="date" id="brDate" name="needed_date" class="form-control" required value="<?= date('Y-m-d', strtotime('+7 days')) ?>">
                        </div>
                        <div class="col-12">
                            <label for="brPurpose" class="form-label small fw-semibold">Purpose &amp; Justification</label>
                            <textarea id="brPurpose" name="purpose" class="form-control" rows="2" minlength="10" required placeholder="Explain why funds are needed and expected student impact..."></textarea>
                        </div>

                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label small fw-bold mb-0">Itemized Cost Breakdown (PHP)</label>
                                <button type="button" class="btn btn-outline-primary btn-sm py-0" id="btnAddBudgetRow">
                                    <i class="fas fa-plus me-1"></i> Add Item
                                </button>
                            </div>
                            <div id="budgetItemsContainer" class="d-flex flex-column gap-2">
                                <div class="row g-2 budget-item-row align-items-center">
                                    <div class="col-6"><input type="text" name="item_name[]" class="form-control form-control-sm" required placeholder="Item description (e.g., Certificates & Frames)"></div>
                                    <div class="col-2"><input type="number" min="1" name="item_qty[]" class="form-control form-control-sm br-qty" value="1" required></div>
                                    <div class="col-3"><input type="number" min="0.01" step="0.01" name="item_cost[]" class="form-control form-control-sm br-cost" placeholder="Unit cost" required></div>
                                    <div class="col-1 text-end"><button type="button" class="btn btn-outline-danger btn-sm py-0 px-1 br-remove" title="Remove">&times;</button></div>
                                </div>
                            </div>
                            <div class="text-end mt-2 small">
                                Estimated Total: <strong class="text-primary fs-6" id="budgetLiveTotal">&#8369;0.00</strong>
                            </div>
                        </div>

                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="brDraft" name="save_as_draft" value="1">
                                <label class="form-check-label small" for="brDraft">Save as Draft (do not submit for Administrator approval yet)</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                        <i class="fas fa-paper-plane me-1"></i> Save Budget Proposal
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- OSA Approve/Reject Modal -->
<?php if ($isOsaAdmin): ?>
<div class="modal fade" id="osaReviewBudgetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="">
                <?= csrfField() ?>
                <input type="hidden" name="action" id="osaRevAction" value="osa_approve">
                <input type="hidden" name="request_id" id="osaRevReqId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="osaRevHeading">Review Budget Request</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small mb-2">Proposal: <strong id="osaRevTitle"></strong></p>
                    <div class="mb-3" id="osaApprovedAmtWrap">
                        <label for="osaApprovedAmt" class="form-label small fw-semibold">Approved Amount (PHP)</label>
                        <input type="number" step="0.01" min="0.01" id="osaApprovedAmt" name="approved_amount" class="form-control">
                    </div>
                    <div>
                        <label for="osaRevRemarks" class="form-label small fw-semibold">Administrator Remarks / Conditions</label>
                        <textarea id="osaRevRemarks" name="remarks" class="form-control" rows="3" placeholder="Optional approval conditions or rejection reason..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold" id="osaRevSubmitBtn">Confirm</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Liquidation Modal -->
<div class="modal fade" id="liquidateBudgetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="liquidate_budget">
                <input type="hidden" name="request_id" id="liqReqId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-primary"><i class="fas fa-receipt me-2"></i>Post-Event Budget Liquidation</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small mb-2">Liquidating: <strong id="liqReqTitle"></strong></p>
                    <div class="mb-3">
                        <label for="liqSpent" class="form-label small fw-semibold">Actual Amount Spent (PHP)</label>
                        <input type="number" step="0.01" min="0" id="liqSpent" name="actual_spent" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label for="liqReceipt" class="form-label small fw-semibold">Official Receipt / Expense Proof (PDF, JPG, PNG, WEBP, max 5MB)</label>
                        <input type="file" id="liqReceipt" name="receipt_file" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png,.webp">
                    </div>
                    <div>
                        <label for="liqRemarks" class="form-label small fw-semibold">Liquidation Notes (Optional)</label>
                        <textarea id="liqRemarks" name="remarks" class="form-control form-control-sm" rows="2" placeholder="Summary of receipts, unused balance returned, etc."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Submit Liquidation</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    const eventsByClub = <?= json_encode($eventsByClub, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const clubSel = document.getElementById('brClub');
    const eventSel = document.getElementById('brEvent');
    const itemsBox = document.getElementById('budgetItemsContainer');
    const addBtn = document.getElementById('btnAddBudgetRow');
    const liveTotal = document.getElementById('budgetLiveTotal');

    function populateEvents() {
        if (!clubSel || !eventSel) return;
        eventSel.innerHTML = '<option value="0">-- General Club Operations --</option>';
        (eventsByClub[clubSel.value] || []).forEach(function (ev) {
            const opt = document.createElement('option');
            opt.value = ev.id;
            opt.textContent = ev.title + (ev.event_date ? ' (' + ev.event_date + ')' : '');
            eventSel.appendChild(opt);
        });
    }

    function recalcTotal() {
        if (!itemsBox || !liveTotal) return;
        let total = 0;
        itemsBox.querySelectorAll('.budget-item-row').forEach(function (row) {
            const q = parseFloat((row.querySelector('.br-qty') || {}).value || '0');
            const c = parseFloat((row.querySelector('.br-cost') || {}).value || '0');
            if (q > 0 && c > 0) total += q * c;
        });
        liveTotal.textContent = '\u20B1' + total.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    if (clubSel) {
        clubSel.addEventListener('change', populateEvents);
        populateEvents();
    }
    if (itemsBox) {
        itemsBox.addEventListener('input', recalcTotal);
        itemsBox.addEventListener('click', function (e) {
            if (e.target && e.target.classList.contains('br-remove')) {
                const rows = itemsBox.querySelectorAll('.budget-item-row');
                if (rows.length > 1) {
                    e.target.closest('.budget-item-row').remove();
                    recalcTotal();
                }
            }
        });
    }
    if (addBtn && itemsBox) {
        addBtn.addEventListener('click', function () {
            const row = document.createElement('div');
            row.className = 'row g-2 budget-item-row align-items-center';
            row.innerHTML = '<div class="col-6"><input type="text" name="item_name[]" class="form-control form-control-sm" required placeholder="Item description"></div>'
                + '<div class="col-2"><input type="number" min="1" name="item_qty[]" class="form-control form-control-sm br-qty" value="1" required></div>'
                + '<div class="col-3"><input type="number" min="0.01" step="0.01" name="item_cost[]" class="form-control form-control-sm br-cost" placeholder="Unit cost" required></div>'
                + '<div class="col-1 text-end"><button type="button" class="btn btn-outline-danger btn-sm py-0 px-1 br-remove" title="Remove">&times;</button></div>';
            itemsBox.appendChild(row);
        });
    }

    const revModal = document.getElementById('osaReviewBudgetModal');
    if (revModal) {
        revModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            const mode = btn.getAttribute('data-review-mode') || 'osa_approve';
            const isApprove = (mode === 'osa_approve');
            document.getElementById('osaRevAction').value = mode;
            document.getElementById('osaRevReqId').value = btn.getAttribute('data-req-id') || '0';
            document.getElementById('osaRevTitle').textContent = btn.getAttribute('data-req-title') || '';
            document.getElementById('osaApprovedAmt').value = btn.getAttribute('data-req-amount') || '';
            document.getElementById('osaApprovedAmtWrap').style.display = isApprove ? '' : 'none';
            document.getElementById('osaRevHeading').textContent = isApprove ? 'Approve Budget Request' : 'Reject Budget Request';
            const submitBtn = document.getElementById('osaRevSubmitBtn');
            submitBtn.className = 'btn btn-sm fw-semibold ' + (isApprove ? 'btn-success' : 'btn-danger');
            submitBtn.textContent = isApprove ? 'Confirm Approval' : 'Confirm Rejection';
        });
    }

    const liqModal = document.getElementById('liquidateBudgetModal');
    if (liqModal) {
        liqModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            document.getElementById('liqReqId').value = btn.getAttribute('data-req-id') || '0';
            document.getElementById('liqReqTitle').textContent = btn.getAttribute('data-req-title') || '';
            document.getElementById('liqSpent').value = btn.getAttribute('data-approved-amount') || '';
        });
    }
})();
</script>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
