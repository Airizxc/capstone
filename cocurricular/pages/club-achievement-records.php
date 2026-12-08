<?php
/**
 * SMS 2 - Club Achievement Records
 * Module: Co-Curricular (Task C — Submodule #6)
 *
 * Role-based Club & Student Achievement Portfolio, Certificate Proofs, and OSA Verification:
 *  - OSA / Superadmin : Full oversight, official verification/rejection, direct verified logging, CSV/Print reports
 *  - Faculty Adviser  : Club-scoped achievement submissions with member credits, certificate proofs, club portfolio
 *  - Student Member   : View verified club awards & personal credited honors, submit achievements for verification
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
$isOsaExecutive = smsRoleAllowedForModule(['osa', 'superadmin'], 'cocurricular');
$isAcadOfficer = !$isOsaExecutive && smsRoleAllowedForModule(['acad_officer'], 'cocurricular');
$isOsaStaff = !$isOsaExecutive && !$isAcadOfficer && smsRoleAllowedForModule(['staff'], 'cocurricular');
// Both OSA Executive and Academic Officer hold official verification authority
$isOsaAdmin = $isOsaExecutive || $isAcadOfficer;
$hasCampusScope = $isOsaAdmin || $isOsaStaff;
$isStudentUser = ($roleKey === 'student');
$isFacultyUser = !$hasCampusScope && !$isStudentUser && (
    in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || (function_exists('cocurricularIsValidFacultyUser') && cocurricularIsValidFacultyUser($currentUserId))
);

if (!$hasCampusScope && !$isFacultyUser && !$isStudentUser) {
    http_response_code(403);
    exit('Unauthorized: You do not have access to Club Achievement Records.');
}

// Resolve accessible clubs per role
$accessibleClubs = [];
$studentApprovedClubIds = [];
if ($hasCampusScope) {
    $accessibleClubs = cocurricularFetchClubs();
} elseif ($isFacultyUser) {
    $accessibleClubs = cocurricularGetClubsForFacultyAdviser($currentUserId);
} elseif ($isStudentUser) {
    $memberships = cocurricularFetchStudentMemberships($currentUserId);
    foreach ($memberships as $m) {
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

// Secure Certificate Download / Inline View (?download_certificate=ID)
$downloadAchId = (int) ($_GET['download_certificate'] ?? 0);
if ($downloadAchId > 0) {
    $achRow = cocurricularGetAchievementById($downloadAchId);
    if (!$achRow) {
        http_response_code(404);
        exit('Achievement certificate not found.');
    }
    $achClubId = (int) $achRow['club_id'];
    $authorized = false;
    if ($hasCampusScope) {
        $authorized = true;
    } elseif ($isFacultyUser) {
        $authorized = cocurricularIsFacultyAdviserOfClub($currentUserId, $achClubId);
    } elseif ($isStudentUser) {
        $isOwnerOrRecipient = ((int) $achRow['created_by'] === $currentUserId);
        foreach ((array) ($achRow['recipients'] ?? []) as $rec) {
            if ((int) ($rec['user_id'] ?? 0) === $currentUserId) {
                $isOwnerOrRecipient = true;
                break;
            }
        }
        $authorized = $isOwnerOrRecipient
            || (isset($studentApprovedClubIds[$achClubId]) && (string) $achRow['status'] === 'Verified');
    }

    if (!$authorized) {
        http_response_code(403);
        exit('Unauthorized.');
    }

    $storedPath = ltrim(str_replace('\\', '/', trim((string) ($achRow['certificate_path'] ?? ''))), '/');
    if ($storedPath === '' || !str_starts_with($storedPath, 'cocurricular_achievements/')) {
        http_response_code(404);
        exit('Certificate not found.');
    }
    $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
    $filePath = realpath(ROOT_PATH . '/storage/uploads/' . $storedPath);
    if ($uploadsRoot === false || $filePath === false || !is_file($filePath)
        || strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) !== 0) {
        http_response_code(404);
        exit('Certificate file missing.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
    $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        http_response_code(403);
        exit('Unsupported certificate format.');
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
$filterLevel = trim((string) ($_GET['level'] ?? ''));
$filterCategory = trim((string) ($_GET['category'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$filterSearch = trim((string) ($_GET['search'] ?? ''));
$filterOnlyMine = !empty($_GET['only_mine']) && $isStudentUser;

if ($filterClubId > 0) {
    if ($isFacultyUser && !cocurricularIsFacultyAdviserOfClub($currentUserId, $filterClubId)) {
        http_response_code(403);
        exit('Unauthorized: You can only view achievements for your assigned club.');
    }
    if ($isStudentUser && !isset($studentApprovedClubIds[$filterClubId])) {
        http_response_code(403);
        exit('Unauthorized: You must be an approved member of this club to filter its achievements.');
    }
}

$notice = '';
$noticeType = 'success';
if (!empty($_SESSION['cocurricular_ach_flash'])) {
    $notice = (string) ($_SESSION['cocurricular_ach_flash']['message'] ?? '');
    $noticeType = (string) ($_SESSION['cocurricular_ach_flash']['type'] ?? 'success');
    unset($_SESSION['cocurricular_ach_flash']);
}

$redirectWithFlash = static function (string $message, string $type, int $clubId = 0): void {
    $_SESSION['cocurricular_ach_flash'] = [
        'message' => $message,
        'type'    => $type,
    ];
    $query = $clubId > 0 ? ('?club_id=' . $clubId) : '';
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/club-achievement-records.php' . $query, true, 303);
    exit;
};

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'create_achievement') {
        $certPath = '';
        $uploadError = '';
        if (isset($_FILES['certificate_file']) && !empty($_FILES['certificate_file']['name'])) {
            $upload = smsSecureUpload($_FILES['certificate_file'], [
                'subdir'    => 'cocurricular_achievements',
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
                $uploadError = 'Certificate file: ' . (string) $upload['error'];
            } else {
                $certPath = 'cocurricular_achievements/' . $upload['stored_name'];
            }
        }

        if ($uploadError !== '') {
            $notice = $uploadError;
            $noticeType = 'danger';
        } else {
            $res = cocurricularCreateAchievement([
                'club_id'            => (int) ($_POST['club_id'] ?? 0),
                'event_id'           => (int) ($_POST['event_id'] ?? 0),
                'title'              => (string) ($_POST['title'] ?? ''),
                'level'              => (string) ($_POST['level'] ?? 'School'),
                'category'           => (string) ($_POST['category'] ?? 'Competition'),
                'award_rank'         => (string) ($_POST['award_rank'] ?? ''),
                'achieved_date'      => (string) ($_POST['achieved_date'] ?? ''),
                'issuing_body'       => (string) ($_POST['issuing_body'] ?? ''),
                'description'        => (string) ($_POST['description'] ?? ''),
                'certificate_path'   => $certPath,
                'recipient_user_ids' => isset($_POST['recipient_user_ids']) && is_array($_POST['recipient_user_ids']) ? $_POST['recipient_user_ids'] : [],
            ], $currentUserId, $isOsaAdmin, $isStudentUser, $isOsaStaff);

            if ($res['success']) {
                $redirectWithFlash($res['message'], 'success', $filterClubId);
            }
            $notice = (string) $res['message'];
            $noticeType = 'danger';
        }
    } elseif ($action === 'review_achievement') {
        if (!$isOsaAdmin) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularReviewAchievement(
            (int) ($_POST['achievement_id'] ?? 0),
            (string) ($_POST['decision'] ?? ''),
            (string) ($_POST['verification_remarks'] ?? ''),
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    } elseif ($action === 'delete_achievement') {
        $res = cocurricularDeleteAchievement(
            (int) ($_POST['achievement_id'] ?? 0),
            $currentUserId,
            $isOsaAdmin,
            $isStudentUser,
            $isOsaStaff
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $filterClubId);
    }
}

$activeFilters = [
    'club_id'   => $filterClubId,
    'level'     => $filterLevel,
    'category'  => $filterCategory,
    'status'    => $filterStatus,
    'search'    => $filterSearch,
    'only_mine' => $filterOnlyMine,
];

$achievements = cocurricularFetchAchievements(
    $activeFilters,
    $isFacultyUser ? $currentUserId : null,
    $isStudentUser ? $currentUserId : null
);
$summary = cocurricularGetAchievementSummary(
    $isFacultyUser ? $currentUserId : null,
    $isStudentUser ? $currentUserId : null,
    $filterClubId
);

// CSV Export (?export=csv)
if (isset($_GET['export']) && strtolower((string) $_GET['export']) === 'csv') {
    $csvSafe = static function (string $val): string {
        $t = ltrim($val);
        if ($t !== '' && in_array($t[0], ['=', '+', '-', '@'], true)) {
            return "'" . $val;
        }
        return $val;
    };

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="cocurricular-achievements-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: private, no-store');

    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'Date Achieved', 'Club', 'Achievement Title', 'Award / Rank', 'Level', 'Category', 'Issuing Body', 'Credited Students', 'Status', 'Verified By']);
        foreach ($achievements as $row) {
            $recNames = array_map(static fn (array $r): string => (string) ($r['student_name'] ?? ''), (array) ($row['recipients'] ?? []));
            fputcsv($out, [
                (int) $row['id'],
                (string) $row['achieved_date'],
                $csvSafe((string) $row['club_name']),
                $csvSafe((string) $row['title']),
                $csvSafe((string) $row['award_rank']),
                $csvSafe((string) $row['level']),
                $csvSafe((string) $row['category']),
                $csvSafe((string) ($row['issuing_body'] ?? '')),
                $csvSafe(implode('; ', $recNames)),
                (string) $row['status'],
                $csvSafe((string) ($row['verified_by_name'] ?? '')),
            ]);
        }
        fclose($out);
    }
    exit;
}

// Preload club events & approved members per accessible club for the Submit Achievement Modal
$eventsByClub = [];
$membersByClub = [];
foreach ($accessibleClubs as $ac) {
    $cid = (int) $ac['id'];
    $cEvents = cocurricularFetchEventsForAssignedClub($cid);
    $eventsByClub[$cid] = array_map(static fn (array $ev): array => [
        'id'         => (int) $ev['id'],
        'title'      => (string) $ev['title'],
        'event_date' => (string) ($ev['event_date'] ?? ''),
    ], $cEvents);

    if (!$isStudentUser) {
        $cMembers = cocurricularGetClubApprovedMembersEnriched($cid);
        $membersByClub[$cid] = array_map(static fn (array $m): array => [
            'user_id'    => (int) $m['user_id'],
            'name'       => (string) ($m['student_name'] ?? 'Student'),
            'student_id' => (string) ($m['student_id'] ?? ''),
        ], $cMembers);
    }
}

$levels = cocurricularAchievementLevels();
$categories = cocurricularAchievementCategories();

$exportUrl = '?' . http_build_query(array_filter([
    'club_id'   => $filterClubId > 0 ? $filterClubId : null,
    'level'     => $filterLevel !== '' ? $filterLevel : null,
    'category'  => $filterCategory !== '' ? $filterCategory : null,
    'status'    => $filterStatus !== '' ? $filterStatus : null,
    'search'    => $filterSearch !== '' ? $filterSearch : null,
    'only_mine' => $filterOnlyMine ? 1 : null,
    'export'    => 'csv',
]));

// Page layout & breadcrumbs per role
$pageTitle = 'Club Achievement Records';
$isStudentPortalView = $isStudentUser;
if ($isStudentUser) {
    $activeModule = 'student_portal';
    $activePage = 'club-achievement-records';
    $breadcrumbs = [
        ['label' => 'Student Portal', 'url' => BASE_URL . '/modules/student-portal/pages/dashboard.php'],
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/pages/club-directory.php'],
        ['label' => 'Club Achievement Records', 'url' => null],
    ];
} elseif ($isFacultyUser) {
    $activeModule = 'faculty';
    $activePage = 'club-achievement-records';
    $breadcrumbs = [
        ['label' => 'Faculty Portal', 'url' => BASE_URL . '/modules/faculty/index.php'],
        ['label' => 'Assigned Club', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php'],
        ['label' => 'Club Achievement Records', 'url' => null],
    ];
} else {
    $activeModule = 'cocurricular';
    $activePage = 'club-achievement-records';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Club Achievement Records', 'url' => null],
    ];
}

$levelBadge = static function (string $lvl): string {
    return match ($lvl) {
        'International' => 'bg-danger',
        'National'      => 'bg-primary',
        'Regional'      => 'bg-info text-dark',
        'District'      => 'bg-warning text-dark',
        default         => 'bg-secondary',
    };
};

$statusBadge = static function (string $st): string {
    return match ($st) {
        'Verified' => 'bg-success',
        'Rejected' => 'bg-danger',
        default    => 'bg-warning text-dark',
    };
};

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);

$achCrestUrl = is_readable(ROOT_PATH . '/images/bcp-crest.png')
    ? BASE_URL . '/images/bcp-crest.png'
    : smsBrandLogoUrl();
$achRefCode = 'BCP-ACH-' . date('Y') . '-' . str_pad((string) max(0, $currentUserId), 5, '0', STR_PAD_LEFT);
$achAcadYear = ((int) date('n') >= 6)
    ? date('Y') . '-' . ((int) date('Y') + 1)
    : ((int) date('Y') - 1) . '-' . date('Y');
$achPrintUserName = (string) ($_SESSION['user_name'] ?? 'Student');
$achPrintStudentId = (string) ($_SESSION['student_id'] ?? '');
$achPrintEmail = (string) ($_SESSION['user_email'] ?? '');
$achSelectedClubLabel = 'All Accessible Clubs';
if ($filterClubId > 0) {
    foreach ($accessibleClubs as $acItem) {
        if ((int) $acItem['id'] === $filterClubId) {
            $achSelectedClubLabel = (string) $acItem['club_name'];
            break;
        }
    }
}
?>

<div class="cc-page">
    <div class="cc-no-print">
    <?php cocurricularRenderSubnav('club-achievement-records'); ?>

    <!-- Top Academic Hero -->
    <header class="cc-hero">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-trophy"></i> Co-Curricular &middot; Honors &amp; Recognition
                </div>
                <h1 class="cc-hero-title">Club Achievement Records</h1>
                <p class="cc-hero-subtitle">
                    <?php if ($isAcadOfficer): ?>
                        Co-verify academic &amp; co-curricular club awards, certify student honors, audit certificate proofs, and export official recognition summaries.
                    <?php elseif ($isOsaAdmin): ?>
                        Verify club awards, certify student honors, store certificate proofs, and generate official achievement summaries.
                    <?php elseif ($isOsaStaff): ?>
                        Encode and submit club awards across organizations for official verification by the Administrator or Academic Officer, and export summaries.
                    <?php elseif ($isFacultyUser): ?>
                        Submit club and member awards with certificate proof, credit participating students, and track official verification.
                    <?php else: ?>
                        Explore verified club milestones, submit personal club awards for official verification, and print your co-curricular honors summary.
                    <?php endif; ?>
                </p>
            </div>
            <div class="cc-hero-actions cc-no-print">
                <?php if (!empty($accessibleClubs)): ?>
                    <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#createAchievementModal">
                        <i class="fas fa-plus-circle"></i> <?= $isOsaAdmin ? 'Record Achievement' : 'Submit Achievement' ?>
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
        <div class="cc-kpi-card tone-primary">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Total Records</div>
                <div class="cc-kpi-value"><?= (int) $summary['total'] ?></div>
                <div class="cc-kpi-sub">Submitted &amp; verified honors</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-award"></i></div>
        </div>
        <div class="cc-kpi-card tone-success">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Officially Verified</div>
                <div class="cc-kpi-value"><?= (int) $summary['verified'] ?></div>
                <div class="cc-kpi-sub">Certified institutional awards</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-check-circle"></i></div>
        </div>
        <div class="cc-kpi-card tone-warning">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Pending Verification</div>
                <div class="cc-kpi-value"><?= (int) $summary['pending'] ?></div>
                <div class="cc-kpi-sub">Awaiting official review</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-clock"></i></div>
        </div>
        <div class="cc-kpi-card tone-gold">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">National / International</div>
                <div class="cc-kpi-value"><?= (int) $summary['national_intl'] ?></div>
                <div class="cc-kpi-sub">High-distinction recognition</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-globe-asia"></i></div>
        </div>
    </div>

    <!-- Filter Bar -->
    <form method="GET" action="" class="cc-filter-bar cc-no-print">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label for="afClub" class="form-label">Club</label>
                <select id="afClub" name="club_id" class="form-select">
                    <option value="0">All Accessible Clubs</option>
                    <?php foreach ($accessibleClubs as $ac): ?>
                        <option value="<?= (int) $ac['id'] ?>" <?= $filterClubId === (int) $ac['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string) $ac['club_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="afLevel" class="form-label">Level</label>
                <select id="afLevel" name="level" class="form-select">
                    <option value="">All Levels</option>
                    <?php foreach ($levels as $lvl): ?>
                        <option value="<?= htmlspecialchars($lvl) ?>" <?= $filterLevel === $lvl ? 'selected' : '' ?>><?= htmlspecialchars($lvl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="afCat" class="form-label">Category</label>
                <select id="afCat" name="category" class="form-select">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= htmlspecialchars($cat) ?>" <?= $filterCategory === $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="afStatus" class="form-label">Status</label>
                <select id="afStatus" name="status" class="form-select">
                    <option value="">All Statuses</option>
                    <option value="Verified" <?= $filterStatus === 'Verified' ? 'selected' : '' ?>>Verified</option>
                    <option value="Pending" <?= $filterStatus === 'Pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="Rejected" <?= $filterStatus === 'Rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>
            <div class="col-md-3">
                <label for="afSearch" class="form-label">Keyword</label>
                <div class="input-group">
                    <input type="text" id="afSearch" name="search" class="form-control" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Title, rank, issuer...">
                    <button type="submit" class="btn btn-primary" title="Search"><i class="fas fa-search"></i></button>
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-achievement-records.php" class="btn btn-outline-secondary d-inline-flex align-items-center" title="Reset"><i class="fas fa-undo"></i></a>
                </div>
            </div>
            <?php if ($isStudentUser): ?>
                <div class="col-12 mt-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="afOnlyMine" name="only_mine" value="1" <?= $filterOnlyMine ? 'checked' : '' ?> onchange="this.form.submit()">
                        <label class="form-check-label small fw-semibold" for="afOnlyMine">Show only my credited achievements &amp; submissions</label>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </form>

    <!-- Empty States -->
    <?php if (empty($accessibleClubs)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-award"></i></div>
            <h2 class="cc-empty-title"><?= $isStudentUser ? 'No Approved Club Memberships Yet' : 'No Assigned Club Found' ?></h2>
            <p class="cc-empty-text">
                <?= $isStudentUser
                    ? 'Join an accredited club to view verified achievements and build your co-curricular honor roll.'
                    : 'You have not been assigned as a Faculty Adviser to any student club yet.' ?>
            </p>
            <?php if ($isStudentUser): ?>
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="btn btn-primary btn-sm px-4">Browse Club Directory</a>
            <?php endif; ?>
        </div>
    <?php elseif (empty($achievements)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-trophy"></i></div>
            <h2 class="cc-empty-title">No Achievement Records Found</h2>
            <p class="cc-empty-text">Start documenting your club's competition wins, leadership honors, and community milestones.</p>
            <button type="button" class="btn btn-primary btn-sm px-4" data-bs-toggle="modal" data-bs-target="#createAchievementModal">
                <i class="fas fa-plus-circle me-1"></i> <?= $isOsaAdmin ? 'Record First Achievement' : 'Submit First Achievement' ?>
            </button>
        </div>
    <?php else: ?>
        <!-- Achievements Grid -->
        <div class="row g-3">
            <?php foreach ($achievements as $ach): ?>
                <?php
                $achId = (int) $ach['id'];
                $achStatus = (string) $ach['status'];
                $achLevel = (string) $ach['level'];
                $hasCert = !empty($ach['certificate_path']);
                $recipients = (array) ($ach['recipients'] ?? []);
                $canDelete = $isOsaAdmin
                    || ($isOsaStaff && $achStatus !== 'Verified')
                    || ($isFacultyUser && $achStatus !== 'Verified')
                    || ($isStudentUser && (int) $ach['created_by'] === $currentUserId && $achStatus === 'Pending');
                $tierClass = 'tier-' . strtolower(preg_replace('/[^a-z]+/i', '', $achLevel) ?: 'school');
                $ccStatusCls = match ($achStatus) {
                    'Verified' => 'cc-badge-success',
                    'Rejected' => 'cc-badge-danger',
                    default    => 'cc-badge-warning',
                };
                $ccLevelCls = match ($achLevel) {
                    'International' => 'cc-badge-danger',
                    'National'      => 'cc-badge-primary',
                    'Regional'      => 'cc-badge-info',
                    'District'      => 'cc-badge-gold',
                    default         => 'cc-badge-neutral',
                };
                ?>
                <div class="col-md-6 col-lg-4">
                    <div class="cc-ach-card <?= htmlspecialchars($tierClass) ?> h-100 d-flex flex-column">
                        <div class="cc-card-body d-flex flex-column flex-grow-1">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <div class="d-flex flex-wrap gap-1">
                                    <span class="cc-badge <?= $ccLevelCls ?>"><?= htmlspecialchars($achLevel) ?></span>
                                    <span class="cc-badge cc-badge-neutral"><?= htmlspecialchars((string) $ach['category']) ?></span>
                                </div>
                                <span class="cc-badge cc-badge-dot <?= $ccStatusCls ?>"><?= htmlspecialchars($achStatus) ?></span>
                            </div>

                            <h2 class="h6 fw-bold mb-1" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $ach['title']) ?></h2>
                            <div class="mb-2">
                                <span class="cc-badge cc-badge-gold">
                                    <i class="fas fa-medal"></i> <?= htmlspecialchars((string) $ach['award_rank']) ?>
                                </span>
                            </div>
                            <div class="small text-primary fw-semibold mb-2">
                                <i class="fas fa-users me-1"></i><?= htmlspecialchars((string) $ach['club_name']) ?>
                            </div>

                            <div class="small text-muted mb-2">
                                <div><i class="fas fa-calendar-alt me-1"></i><?= htmlspecialchars(date('M j, Y', strtotime((string) $ach['achieved_date']))) ?></div>
                                <?php if (!empty($ach['issuing_body'])): ?>
                                    <div><i class="fas fa-university me-1"></i><?= htmlspecialchars((string) $ach['issuing_body']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($ach['event_title'])): ?>
                                    <div><i class="fas fa-link me-1"></i>Event: <?= htmlspecialchars((string) $ach['event_title']) ?></div>
                                <?php endif; ?>
                            </div>

                            <?php if (!empty($ach['description'])): ?>
                                <p class="small text-muted mb-2"><?= nl2br(htmlspecialchars(mb_strimwidth((string) $ach['description'], 0, 160, '...'))) ?></p>
                            <?php endif; ?>

                            <?php if (!empty($recipients)): ?>
                                <div class="mb-2">
                                    <div class="cc-meta-item-label mb-1">Credited Members</div>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php foreach ($recipients as $rec): ?>
                                            <span class="cc-badge cc-badge-primary fw-semibold">
                                                <i class="fas fa-user-graduate"></i> <?= htmlspecialchars((string) $rec['student_name']) ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($ach['verification_remarks'])): ?>
                                <div class="small border-start border-3 border-<?= $achStatus === 'Rejected' ? 'danger' : 'success' ?> ps-2 text-muted mb-2">
                                    <strong>Reviewer Note:</strong> <?= htmlspecialchars((string) $ach['verification_remarks']) ?>
                                </div>
                            <?php endif; ?>

                            <div class="mt-auto pt-3 border-top d-flex flex-wrap justify-content-between align-items-center gap-2 cc-no-print">
                                <div class="d-flex flex-wrap gap-1">
                                    <?php if ($hasCert): ?>
                                        <a href="?download_certificate=<?= $achId ?>" target="_blank" rel="noopener"
                                           class="btn btn-outline-primary btn-sm py-1 px-2">
                                            <i class="fas fa-certificate me-1"></i> Certificate
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($isOsaAdmin && $achStatus === 'Pending'): ?>
                                        <form method="POST" action="" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="review_achievement">
                                            <input type="hidden" name="achievement_id" value="<?= $achId ?>">
                                            <input type="hidden" name="decision" value="Verified">
                                            <button type="submit" class="btn btn-success btn-sm py-1 px-2">
                                                <i class="fas fa-check me-1"></i> Verify
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-outline-danger btn-sm py-1 px-2"
                                                data-bs-toggle="modal" data-bs-target="#rejectAchievementModal"
                                                data-ach-id="<?= $achId ?>"
                                                data-ach-title="<?= htmlspecialchars((string) $ach['title'], ENT_QUOTES) ?>">
                                            <i class="fas fa-times me-1"></i> Reject
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <?php if ($canDelete): ?>
                                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Remove this achievement record?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_achievement">
                                        <input type="hidden" name="achievement_id" value="<?= $achId ?>">
                                        <button type="submit" class="btn btn-outline-secondary btn-sm py-1 px-2" title="Delete record">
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

    <!-- Official Printable Club Achievement Summary (Print-Only, BCP Institutional Layout) -->
    <article class="cc-print-only cc-print-doc" aria-label="Official Club Achievement Records Summary">
        <div class="cc-print-doc-header">
            <img src="<?= htmlspecialchars($achCrestUrl, ENT_QUOTES, 'UTF-8') ?>"
                 alt="<?= htmlspecialchars(INSTITUTION) ?>"
                 class="cc-print-doc-crest"
                 onerror="this.style.display='none';">
            <div class="cc-print-doc-school">
                <h2>Bestlink College of the Philippines, INC.</h2>
                <p>#1071 Brgy. Kaligayahan, Quirino Highway Novaliches Quezon City</p>
            </div>
        </div>

        <div class="cc-print-doc-title">Club Achievement Records Summary</div>

        <div class="cc-print-meta-grid">
            <div>
                <?php if ($isStudentUser): ?>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Student Number:</span>
                        <span class="cc-print-red"><?= htmlspecialchars($achPrintStudentId !== '' ? $achPrintStudentId : 'N/A') ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Student Name:</span>
                        <span class="fw-semibold text-uppercase"><?= htmlspecialchars($achPrintUserName) ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Email Address:</span>
                        <span><?= htmlspecialchars($achPrintEmail !== '' ? $achPrintEmail : '—') ?></span>
                    </div>
                <?php else: ?>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Prepared By:</span>
                        <span class="fw-semibold text-uppercase"><?= htmlspecialchars($achPrintUserName) ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Scope / Club:</span>
                        <span><?= htmlspecialchars($achSelectedClubLabel) ?></span>
                    </div>
                    <div class="cc-print-meta-row">
                        <span class="cc-print-meta-label">Filters:</span>
                        <span><?= htmlspecialchars(($filterLevel !== '' ? $filterLevel : 'All Levels') . ' / ' . ($filterStatus !== '' ? $filterStatus : 'All Statuses')) ?></span>
                    </div>
                <?php endif; ?>
            </div>
            <div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Reference No.:</span>
                    <span class="cc-print-red"><?= htmlspecialchars($achRefCode) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Date Generated:</span>
                    <span><?= htmlspecialchars(date('F j, Y')) ?></span>
                </div>
                <div class="cc-print-meta-row">
                    <span class="cc-print-meta-label">Academic Year:</span>
                    <span><?= htmlspecialchars($achAcadYear) ?></span>
                </div>
            </div>
        </div>

        <table class="cc-print-table">
            <thead>
                <tr>
                    <th style="width:92px;">Date</th>
                    <th style="width:155px;">Organization / Club</th>
                    <th>Achievement Title &amp; Details</th>
                    <th style="width:115px;">Award / Rank</th>
                    <th style="width:92px;">Level</th>
                    <th style="width:82px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($achievements)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-3" style="color:#4b5563;">
                            No club achievement records found for the selected criteria.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($achievements as $ach): ?>
                        <?php $printRecipients = (array) ($ach['recipients'] ?? []); ?>
                        <tr>
                            <td class="text-center text-nowrap"><?= htmlspecialchars(date('M j, Y', strtotime((string) $ach['achieved_date']))) ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars((string) $ach['club_name']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= htmlspecialchars((string) $ach['title']) ?></div>
                                <?php if (!empty($ach['issuing_body'])): ?>
                                    <div style="font-size:0.68rem;color:#4b5563;">Issued by: <?= htmlspecialchars((string) $ach['issuing_body']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($printRecipients)): ?>
                                    <div style="font-size:0.68rem;color:#374151;">
                                        Credited: <?= htmlspecialchars(implode(', ', array_map(static fn (array $r): string => (string) ($r['student_name'] ?? ''), $printRecipients))) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-center fw-semibold"><?= htmlspecialchars((string) $ach['award_rank']) ?></td>
                            <td class="text-center"><?= htmlspecialchars((string) $ach['level']) ?></td>
                            <td class="text-center fw-semibold"><?= htmlspecialchars((string) $ach['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="cc-print-totals">
            <div>Total Records Listed: <span class="cc-print-red"><?= (int) $summary['total'] ?></span></div>
            <div style="display:flex;gap:1rem;flex-wrap:wrap;">
                <span>Officially Verified: <span class="cc-print-red"><?= (int) $summary['verified'] ?></span></span>
                <span>Pending Verification: <span class="cc-print-red"><?= (int) $summary['pending'] ?></span></span>
                <span>National / International: <span class="cc-print-red"><?= (int) $summary['national_intl'] ?></span></span>
            </div>
        </div>

        <div class="cc-print-summary-box">
            <div style="font-weight:800;text-transform:uppercase;font-size:0.72rem;margin-bottom:0.4rem;">Achievements Verification Summary</div>
            <div class="cc-print-summary-row">
                <span>Officially Verified Club Awards</span>
                <span><?= (int) $summary['verified'] ?></span>
            </div>
            <div class="cc-print-summary-row">
                <span>Pending Verification Submissions</span>
                <span><?= (int) $summary['pending'] ?></span>
            </div>
            <div class="cc-print-summary-row">
                <span>National / International Distinctions</span>
                <span><?= (int) $summary['national_intl'] ?></span>
            </div>
            <div class="cc-print-summary-grand">
                <span>Total Club Achievement Records</span>
                <span><?= (int) $summary['total'] ?></span>
            </div>
            <div style="margin-top:0.6rem;font-size:0.68rem;color:#374151;">
                <strong>Note:</strong> Only awards marked <strong>Verified</strong> have undergone official documentary review by the Co-Curricular Administrator or Academic Officer as of <?= htmlspecialchars(date('F j, Y')) ?>.
            </div>
        </div>

        <div class="cc-print-signatures">
            <div>
                <div class="cc-print-sig-label"><?= $isStudentUser ? 'Conforme:' : 'Prepared By:' ?></div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name"><?= htmlspecialchars($achPrintUserName) ?></div>
                    <div class="cc-print-sig-line">Signature Over Printed Name</div>
                </div>
            </div>
            <div>
                <div class="cc-print-sig-label">Checked and Verified By:</div>
                <div class="cc-print-sig-block">
                    <div class="cc-print-sig-name">Co-Curricular Administrator</div>
                    <div class="cc-print-sig-line">Office of Student Affairs &mdash; Honors &amp; Recognition</div>
                </div>
            </div>
        </div>
    </article>
</div>

<!-- Submit / Record Achievement Modal -->
<?php if (!empty($accessibleClubs)): ?>
<div class="modal fade" id="createAchievementModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_achievement">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">
                        <i class="fas fa-trophy text-warning me-2"></i><?= $isOsaAdmin ? 'Record Official Club Achievement' : 'Submit Club Achievement for Verification' ?>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="achClubId" class="form-label small fw-semibold">Student Club</label>
                            <select id="achClubId" name="club_id" class="form-select" required>
                                <?php foreach ($accessibleClubs as $ac): ?>
                                    <option value="<?= (int) $ac['id'] ?>" <?= $filterClubId === (int) $ac['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string) $ac['club_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="achEventId" class="form-label small fw-semibold">Linked Club Event (Optional)</label>
                            <select id="achEventId" name="event_id" class="form-select">
                                <option value="0">-- None / External Competition --</option>
                            </select>
                        </div>
                        <div class="col-md-8">
                            <label for="achTitle" class="form-label small fw-semibold">Achievement / Competition Title</label>
                            <input type="text" id="achTitle" name="title" class="form-control" required placeholder="e.g., Intercollegiate Hackathon 2026">
                        </div>
                        <div class="col-md-4">
                            <label for="achDate" class="form-label small fw-semibold">Date Achieved</label>
                            <input type="date" id="achDate" name="achieved_date" class="form-control" required value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-4">
                            <label for="achRank" class="form-label small fw-semibold">Award / Rank</label>
                            <input type="text" id="achRank" name="award_rank" class="form-control" required placeholder="e.g., Champion, 1st Place">
                        </div>
                        <div class="col-md-4">
                            <label for="achLevel" class="form-label small fw-semibold">Recognition Level</label>
                            <select id="achLevel" name="level" class="form-select">
                                <?php foreach ($levels as $lvl): ?>
                                    <option value="<?= htmlspecialchars($lvl) ?>"><?= htmlspecialchars($lvl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="achCategory" class="form-label small fw-semibold">Category</label>
                            <select id="achCategory" name="category" class="form-select">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="achIssuer" class="form-label small fw-semibold">Issuing Organization / Sponsor (Optional)</label>
                            <input type="text" id="achIssuer" name="issuing_body" class="form-control" placeholder="e.g., BCP Administration, CHED NCR, IEEE Student Branch">
                        </div>
                        <div class="col-12">
                            <label for="achDesc" class="form-label small fw-semibold">Details / Summary (Optional)</label>
                            <textarea id="achDesc" name="description" class="form-control" rows="2" placeholder="Briefly describe the award, project, or milestone..."></textarea>
                        </div>
                        <?php if (!$isStudentUser): ?>
                            <div class="col-12">
                                <label for="achRecipients" class="form-label small fw-semibold">Credit Approved Club Members (Optional — Hold Ctrl/Cmd to select multiple)</label>
                                <select id="achRecipients" name="recipient_user_ids[]" class="form-select form-select-sm" multiple size="4"></select>
                            </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <label for="achCert" class="form-label small fw-semibold">Proof / Certificate Attachment (Optional — PDF, JPG, PNG, WEBP, max 5MB)</label>
                            <input type="file" id="achCert" name="certificate_file" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png,.webp">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                        <i class="fas fa-save me-1"></i> <?= $isOsaAdmin ? 'Save & Verify' : 'Submit for Verification' ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- OSA Reject Modal -->
<?php if ($isOsaAdmin): ?>
<div class="modal fade" id="rejectAchievementModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="review_achievement">
                <input type="hidden" name="decision" value="Rejected">
                <input type="hidden" name="achievement_id" id="rejectAchId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-danger"><i class="fas fa-times-circle me-2"></i>Reject Achievement Submission</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small mb-2">Rejecting: <strong id="rejectAchTitle"></strong></p>
                    <label for="rejectAchRemarks" class="form-label small fw-semibold">Reason / Feedback for Submitter</label>
                    <textarea id="rejectAchRemarks" name="verification_remarks" class="form-control" rows="3" required placeholder="e.g., Missing official certificate or unclear issuing body..."></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger btn-sm fw-semibold">Confirm Rejection</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    const eventsByClub = <?= json_encode($eventsByClub, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const membersByClub = <?= json_encode($membersByClub, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const clubSelect = document.getElementById('achClubId');
    const eventSelect = document.getElementById('achEventId');
    const recipientSelect = document.getElementById('achRecipients');

    function populateClubDependentFields() {
        if (!clubSelect) return;
        const cid = clubSelect.value;
        if (eventSelect) {
            eventSelect.innerHTML = '<option value="0">-- None / External Competition --</option>';
            (eventsByClub[cid] || []).forEach(function (ev) {
                const opt = document.createElement('option');
                opt.value = ev.id;
                opt.textContent = ev.title + (ev.event_date ? ' (' + ev.event_date + ')' : '');
                eventSelect.appendChild(opt);
            });
        }
        if (recipientSelect) {
            recipientSelect.innerHTML = '';
            (membersByClub[cid] || []).forEach(function (m) {
                const opt = document.createElement('option');
                opt.value = m.user_id;
                opt.textContent = m.name + (m.student_id ? ' (' + m.student_id + ')' : '');
                recipientSelect.appendChild(opt);
            });
        }
    }

    if (clubSelect) {
        clubSelect.addEventListener('change', populateClubDependentFields);
        populateClubDependentFields();
    }

    const rejectModal = document.getElementById('rejectAchievementModal');
    if (rejectModal) {
        rejectModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            const idInput = document.getElementById('rejectAchId');
            const titleEl = document.getElementById('rejectAchTitle');
            if (idInput) idInput.value = btn.getAttribute('data-ach-id') || '0';
            if (titleEl) titleEl.textContent = btn.getAttribute('data-ach-title') || '';
        });
    }
})();
</script>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
