<?php
/**
 * SMS 2 - Student Co-Curricular Portfolio & Clearance Certificate
 * Module: Co-Curricular
 *
 * Consolidates a student's complete verified co-curricular record into a single
 * official printable summary / clearance sheet:
 *  1. Approved Club Memberships & Officer Positions
 *  2. Event Attendance Summary & Overall Rate %
 *  3. Officially Verified Achievements & Honors
 *  4. Verified Volunteer Service Hours & Ledger
 *
 * Access:
 *  - Student : Strictly own record only (HTTP 403 on other student_user_id)
 *  - OSA     : Can select and print any student's portfolio
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();

$currentUserId = (int) getCurrentUserId();
$roleKey = getCurrentUserRoleKey();
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff', 'acad_officer', 'superadmin'], 'cocurricular');
$isStudentUser = ($roleKey === 'student');

if (!$isOsaAdmin && !$isStudentUser) {
    http_response_code(403);
    exit('Unauthorized: Co-Curricular Portfolio is available to Students, Administrators, Staff, and Academic Officers.');
}

$requestedStudentId = (int) ($_GET['student_user_id'] ?? 0);
if ($isStudentUser) {
    if ($requestedStudentId > 0 && $requestedStudentId !== $currentUserId) {
        http_response_code(403);
        exit('Unauthorized: You can only view your own Co-Curricular Portfolio.');
    }
    $targetUserId = $currentUserId;
} else {
    $targetUserId = $requestedStudentId;
}

// For OSA student selector: list distinct students who have approved memberships
$selectableStudents = [];
if ($isOsaAdmin) {
    $approvedRows = cocurricularGetApprovedMembers();
    $uIds = array_values(array_unique(array_map(static fn (array $r): int => (int) ($r['user_id'] ?? 0), $approvedRows)));
    $uMap = cocurricularFetchUsersMap($uIds);
    foreach ($uMap as $uid => $u) {
        $selectableStudents[] = [
            'id'         => (int) $uid,
            'full_name'  => (string) ($u['full_name'] ?? 'Student #' . $uid),
            'student_id' => (string) ($u['student_id'] ?? ''),
            'email'      => (string) ($u['email'] ?? ''),
        ];
    }
    usort($selectableStudents, static fn (array $a, array $b): int => strcasecmp($a['full_name'], $b['full_name']));
    if ($targetUserId <= 0 && !empty($selectableStudents)) {
        $targetUserId = (int) $selectableStudents[0]['id'];
    }
}

// Load portfolio data for $targetUserId
$studentInfo = null;
$approvedClubs = [];
$attendanceSummary = ['present' => 0, 'absent' => 0, 'total' => 0, 'rate_pct' => 0.0, 'records' => []];
$verifiedAchievements = [];
$verifiedVolLogs = [];
$verifiedVolHours = 0.0;

if ($targetUserId > 0) {
    $uMap = cocurricularFetchUsersMap([$targetUserId]);
    $studentInfo = $uMap[$targetUserId] ?? [
        'id'         => $targetUserId,
        'full_name'  => (string) ($_SESSION['user_name'] ?? 'Student #' . $targetUserId),
        'email'      => (string) ($_SESSION['user_email'] ?? ''),
        'student_id' => (string) ($_SESSION['student_id'] ?? ''),
    ];

    // 1. Approved Clubs & Officer Roles
    $allMem = cocurricularFetchStudentMemberships($targetUserId);
    foreach ($allMem as $m) {
        if ((string) ($m['status'] ?? '') !== 'Approved') {
            continue;
        }
        $cid = (int) $m['club_id'];
        $officers = cocurricularFetchClubOfficers($cid);
        $heldRole = 'Member';
        foreach ($officers as $off) {
            if (strcasecmp(trim((string) $off['officer_name']), trim((string) $studentInfo['full_name'])) === 0) {
                $heldRole = (string) $off['position'];
                break;
            }
        }
        $m['held_role'] = $heldRole;
        $approvedClubs[] = $m;

        // 2. Aggregate Attendance per club
        $att = cocurricularFetchStudentAttendanceData($cid, $targetUserId);
        $s = $att['summary'] ?? [];
        $attendanceSummary['present'] += (int) ($s['present'] ?? 0);
        $attendanceSummary['absent'] += (int) ($s['absent'] ?? 0);
        $attendanceSummary['total'] += (int) ($s['total'] ?? 0);
        foreach ((array) ($att['records'] ?? []) as $rec) {
            $rec['club_name'] = (string) ($m['club_name'] ?? '');
            $attendanceSummary['records'][] = $rec;
        }
    }
    $attendanceSummary['rate_pct'] = $attendanceSummary['total'] > 0
        ? round(($attendanceSummary['present'] / $attendanceSummary['total']) * 100, 1)
        : 0.0;

    // 3. Verified Achievements credited to student (or verified in their clubs)
    $allAch = cocurricularFetchAchievements(['status' => 'Verified'], null, $targetUserId);
    foreach ($allAch as $a) {
        $isCredited = false;
        foreach ((array) ($a['recipients'] ?? []) as $r) {
            if ((int) ($r['user_id'] ?? 0) === $targetUserId) {
                $isCredited = true;
                break;
            }
        }
        $a['is_credited'] = $isCredited;
        $verifiedAchievements[] = $a;
    }

    // 4. Verified Volunteer Hours
    $verifiedVolLogs = cocurricularFetchVolunteerLogs(['status' => 'Verified'], null, $targetUserId);
    foreach ($verifiedVolLogs as $vl) {
        $verifiedVolHours += (float) ($vl['hours_logged'] ?? 0);
    }
}

$pageTitle = 'Co-Curricular Portfolio & Clearance';
$isStudentPortalView = $isStudentUser;
if ($isStudentUser) {
    $activeModule = 'student_portal';
    $activePage = 'student-portfolio';
    $breadcrumbs = [
        ['label' => 'Student Portal', 'url' => BASE_URL . '/modules/student-portal/pages/dashboard.php'],
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/pages/club-directory.php'],
        ['label' => 'My Co-Curricular Portfolio', 'url' => null],
    ];
} else {
    $activeModule = 'cocurricular';
    $activePage = 'student-portfolio';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Student Portfolios', 'url' => null],
    ];
}

$refCode = 'BCP-CC-' . date('Y') . '-' . str_pad((string) max(0, $targetUserId), 5, '0', STR_PAD_LEFT);
$hideModulePageBanner = true;

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);
?>
<?php
$crestUrl = is_readable(ROOT_PATH . '/images/bcp-crest.png')
    ? BASE_URL . '/images/bcp-crest.png'
    : smsBrandLogoUrl();
$currentAcadYear = ((int) date('n') >= 6)
    ? date('Y') . '-' . ((int) date('Y') + 1)
    : ((int) date('Y') - 1) . '-' . date('Y');
?>
<style>
/* Official BCP COR-inspired Institutional Document Sheet */
.bcp-cor-sheet {
    max-width: 960px;
    margin: 0 auto;
    background: #ffffff;
    color: #111827;
    border: 1px solid #cbd5e1;
    border-radius: 4px;
    padding: 2.25rem 2.5rem 2rem;
    box-shadow: 0 6px 24px rgba(15, 23, 42, 0.08);
    font-family: 'Inter', 'Segoe UI', Arial, sans-serif;
    line-height: 1.42;
}

.bcp-cor-header {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 1.15rem;
    margin-bottom: 0.75rem;
}

.bcp-cor-crest {
    width: 62px;
    height: 62px;
    object-fit: contain;
    flex-shrink: 0;
}

.bcp-cor-school-block {
    text-align: center;
}

.bcp-cor-school-name {
    font-size: 1.28rem;
    font-weight: 800;
    color: #111827;
    letter-spacing: -0.01em;
    margin: 0;
    line-height: 1.2;
}

.bcp-cor-school-addr {
    font-size: 0.74rem;
    color: #374151;
    margin: 0.2rem 0 0;
}

.bcp-cor-doc-title {
    text-align: center;
    font-size: 0.96rem;
    font-weight: 800;
    letter-spacing: 0.16em;
    text-transform: uppercase;
    color: #111827;
    margin: 0.85rem 0 1.35rem;
}

/* 2-Column Student & Reference Info Grid */
.bcp-cor-meta-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.25rem 2.25rem;
    margin-bottom: 1.15rem;
    font-size: 0.82rem;
}

.bcp-cor-meta-row {
    display: grid;
    grid-template-columns: 128px minmax(0, 1fr);
    gap: 0.45rem;
    padding: 0.14rem 0;
    align-items: baseline;
}

.bcp-cor-meta-label {
    font-weight: 700;
    color: #111827;
}

.bcp-cor-meta-value {
    color: #111827;
    overflow-wrap: anywhere;
}

.bcp-cor-red {
    color: #dc2626 !important;
    font-weight: 700;
}

/* Formal Crisp-Bordered Official Table (COR Style) */
.bcp-cor-table-wrap {
    overflow-x: auto;
}

.bcp-cor-table {
    width: 100%;
    border-collapse: collapse;
    border: 1.5px solid #111827;
    font-size: 0.76rem;
    color: #111827;
    background: #ffffff;
}

.bcp-cor-table th,
.bcp-cor-table td {
    border: 1px solid #111827;
    padding: 0.42rem 0.55rem;
    vertical-align: middle;
}

.bcp-cor-table thead th {
    text-align: center;
    font-weight: 800;
    font-size: 0.7rem;
    letter-spacing: 0.03em;
    text-transform: uppercase;
    background: #ffffff;
    color: #111827;
}

.bcp-cor-totals-bar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 0.5rem 1.25rem;
    padding: 0.45rem 0.25rem 0.75rem;
    font-size: 0.8rem;
    font-weight: 600;
    color: #111827;
}

.bcp-cor-totals-right {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem 1.15rem;
}

/* Full-Width Bordered Particulars Box */
.bcp-cor-particulars-box {
    border: 1.5px solid #111827;
    background: #ffffff;
    font-size: 0.78rem;
    color: #111827;
    padding: 1rem 1.2rem;
}

.bcp-cor-pane-title {
    font-size: 0.76rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #111827;
    margin: 0 0 0.75rem;
}

.bcp-cor-section-heading {
    font-size: 0.75rem;
    font-weight: 700;
    color: #111827;
    margin: 0.85rem 0 0.3rem;
}

.bcp-cor-section-heading:first-of-type {
    margin-top: 0;
}

.bcp-cor-ledger-row {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.75rem;
    padding: 0.16rem 0 0.16rem 0.95rem;
    font-variant-numeric: tabular-nums;
}

.bcp-cor-ledger-row.is-flush {
    padding-left: 0;
}

.bcp-cor-ledger-total {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.75rem;
    margin-top: 0.35rem;
    padding-top: 0.3rem;
    border-top: 1px solid #111827;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
}

.bcp-cor-ledger-grand {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 0.75rem;
    margin-top: 0.9rem;
    padding: 0.45rem 0 0.35rem;
    border-top: 1.5px solid #111827;
    border-bottom: 3px double #111827;
    font-weight: 800;
    font-size: 0.8rem;
    text-transform: uppercase;
    font-variant-numeric: tabular-nums;
}

.bcp-cor-fine-note {
    margin-top: 0.9rem;
    font-size: 0.7rem;
    color: #374151;
    line-height: 1.45;
}

/* Signature Footer (COR Style) */
.bcp-cor-signatures {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 2.5rem;
    margin-top: 1.75rem;
    padding: 0 0.75rem;
    font-size: 0.76rem;
    color: #111827;
}

.bcp-cor-sig-label {
    font-weight: 800;
    text-transform: uppercase;
    font-size: 0.72rem;
    letter-spacing: 0.03em;
    margin-bottom: 1.8rem;
}

.bcp-cor-sig-block {
    text-align: center;
}

.bcp-cor-sig-name {
    font-weight: 800;
    text-transform: uppercase;
    font-size: 0.78rem;
    color: #111827;
    margin-bottom: 0.2rem;
}

.bcp-cor-sig-line {
    border-top: 1.5px solid #111827;
    padding-top: 0.28rem;
    font-size: 0.72rem;
    color: #374151;
}

@media screen and (max-width: 767.98px) {
    .bcp-cor-sheet {
        padding: 1.25rem 1rem;
    }
    .bcp-cor-header {
        flex-direction: column;
        gap: 0.5rem;
    }
    .bcp-cor-meta-grid,
    .bcp-cor-signatures {
        grid-template-columns: 1fr;
    }
    .bcp-cor-meta-row {
        grid-template-columns: 115px minmax(0, 1fr);
    }
}

@page {
    size: auto portrait;
    margin: 10mm 12mm;
}

@media print {
    html,
    body {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        height: auto !important;
        min-height: 0 !important;
        overflow: visible !important;
        background: #ffffff !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    /* Hide all app chrome, navigation, banners, footer, loaders, and non-certificate UI */
    .sms-sidebar,
    .sms-navbar,
    .sms-footer,
    .sidebar-overlay,
    #smsPageLoader,
    .module-page-banner,
    .sms-page-header,
    nav[aria-label="breadcrumb"],
    .breadcrumb,
    .port-no-print,
    .cc-subnav,
    .cc-no-print {
        display: none !important;
    }

    /* Reset every layout wrapper so no scrollbars, margins, or fixed heights print */
    .sms-wrapper,
    .sms-content,
    .sms-main,
    .cc-page {
        display: block !important;
        position: static !important;
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
        height: auto !important;
        min-height: 0 !important;
        overflow: visible !important;
        background: #ffffff !important;
    }

    .bcp-cor-sheet {
        display: block !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
        border: 0 !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        background: #ffffff !important;
        color: #111827 !important;
        overflow: visible !important;
    }

    .bcp-cor-header {
        flex-direction: row !important;
        gap: 1rem !important;
        margin-bottom: 0.5rem !important;
    }

    .bcp-cor-crest {
        width: 54px !important;
        height: 54px !important;
    }

    .bcp-cor-doc-title {
        margin: 0.55rem 0 1rem !important;
    }

    .bcp-cor-table-wrap {
        overflow: visible !important;
    }

    .bcp-cor-meta-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 0.2rem 1.5rem !important;
        font-size: 0.78rem !important;
    }

    .bcp-cor-totals-bar {
        font-size: 0.74rem !important;
        gap: 0.35rem 0.75rem !important;
        padding: 0.4rem 0 0.65rem !important;
    }

    .bcp-cor-totals-right {
        gap: 0.3rem 0.85rem !important;
    }

    .bcp-cor-particulars-box {
        padding: 0.8rem 0.95rem !important;
        font-size: 0.74rem !important;
        break-inside: avoid;
    }

    .bcp-cor-signatures {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        margin-top: 1.35rem !important;
        break-inside: avoid;
    }

    .bcp-cor-sig-label {
        margin-bottom: 1.4rem !important;
    }
}
</style>

<div class="cc-page">
    <?php cocurricularRenderSubnav('student-portfolio'); ?>

    <!-- Academic Hero Toolbar (hidden on print) -->
    <header class="cc-hero port-no-print">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-id-badge"></i> Co-Curricular &middot; Official Institutional Clearance
                </div>
                <h1 class="cc-hero-title">Co-Curricular Portfolio &amp; Clearance</h1>
                <p class="cc-hero-subtitle">Official consolidated summary of club memberships, leadership roles, attendance rate, verified achievements, and civic service hours.</p>
            </div>
            <div class="cc-hero-actions">
                <?php if ($isOsaAdmin && !empty($selectableStudents)): ?>
                    <form method="GET" action="" class="d-flex gap-2">
                        <select name="student_user_id" class="form-select form-select-sm" onchange="this.form.submit()" style="min-width: 240px;">
                            <?php foreach ($selectableStudents as $ss): ?>
                                <option value="<?= (int) $ss['id'] ?>" <?= $targetUserId === (int) $ss['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ss['full_name']) ?><?= $ss['student_id'] !== '' ? ' (' . htmlspecialchars($ss['student_id']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                <?php endif; ?>
                <?php if ($studentInfo): ?>
                    <button type="button" class="cc-btn-gold" onclick="window.print()">
                        <i class="fas fa-print"></i> Print Official Clearance
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <?php if (!$studentInfo): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-id-badge"></i></div>
            <h2 class="cc-empty-title">No Co-Curricular Portfolio Available</h2>
            <p class="cc-empty-text mb-0">No approved student club members were found to display an official clearance record yet.</p>
        </div>
    <?php else: ?>
        <article class="bcp-cor-sheet" aria-label="Official Co-Curricular Record and Clearance Summary">
            <!-- Institutional Crest & Letterhead (COR Reference Format) -->
            <div class="bcp-cor-header">
                <img src="<?= htmlspecialchars($crestUrl, ENT_QUOTES, 'UTF-8') ?>"
                     alt="<?= htmlspecialchars(INSTITUTION) ?>"
                     class="bcp-cor-crest"
                     onerror="this.style.display='none';">
                <div class="bcp-cor-school-block">
                    <h2 class="bcp-cor-school-name">Bestlink College of the Philippines, INC.</h2>
                    <p class="bcp-cor-school-addr">#1071 Brgy. Kaligayahan, Quirino Highway Novaliches Quezon City</p>
                </div>
            </div>

            <div class="bcp-cor-doc-title">Co-Curricular Record &amp; Clearance Summary</div>

            <!-- Two-Column Official Metadata Grid -->
            <div class="bcp-cor-meta-grid">
                <div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Student Number:</span>
                        <span class="bcp-cor-meta-value bcp-cor-red"><?= htmlspecialchars((string) ($studentInfo['student_id'] ?: 'N/A')) ?></span>
                    </div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Date Generated:</span>
                        <span class="bcp-cor-meta-value"><?= htmlspecialchars(date('F j, Y')) ?></span>
                    </div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Student Name:</span>
                        <span class="bcp-cor-meta-value fw-semibold text-uppercase"><?= htmlspecialchars((string) ($studentInfo['full_name'] ?? '')) ?></span>
                    </div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Email Address:</span>
                        <span class="bcp-cor-meta-value"><?= htmlspecialchars((string) ($studentInfo['email'] ?: '—')) ?></span>
                    </div>
                </div>
                <div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Reference No.:</span>
                        <span class="bcp-cor-meta-value bcp-cor-red"><?= htmlspecialchars($refCode) ?></span>
                    </div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Academic Year:</span>
                        <span class="bcp-cor-meta-value"><?= htmlspecialchars($currentAcadYear) ?></span>
                    </div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Office:</span>
                        <span class="bcp-cor-meta-value">Office of Student Affairs &mdash; Co-Curricular</span>
                    </div>
                    <div class="bcp-cor-meta-row">
                        <span class="bcp-cor-meta-label">Standing:</span>
                        <span class="bcp-cor-meta-value fw-bold"><?= count($approvedClubs) > 0 ? 'ACTIVE / CLEARED' : 'NO ACTIVE CLUB' ?></span>
                    </div>
                </div>
            </div>

            <!-- Primary Official Table: Club Memberships & Leadership Roles -->
            <div class="bcp-cor-table-wrap">
                <table class="bcp-cor-table">
                    <thead>
                        <tr>
                            <th>Organization / Club Name</th>
                            <th style="width:140px;">Category</th>
                            <th style="width:150px;">Role / Position</th>
                            <th style="width:130px;">Date Approved</th>
                            <th style="width:110px;">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($approvedClubs)): ?>
                            <tr>
                                <td colspan="5" class="text-center py-3" style="color:#4b5563;">No approved club memberships on record.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($approvedClubs as $ac): ?>
                                <tr>
                                    <td class="fw-semibold text-uppercase"><?= htmlspecialchars((string) $ac['club_name']) ?></td>
                                    <td class="text-center"><?= htmlspecialchars((string) ($ac['category'] ?? 'General')) ?></td>
                                    <td class="text-center fw-semibold"><?= htmlspecialchars((string) $ac['held_role']) ?></td>
                                    <td class="text-center text-nowrap"><?= htmlspecialchars(date('M j, Y', strtotime((string) ($ac['reviewed_at'] ?: $ac['submitted_at'])))) ?></td>
                                    <td class="text-center fw-semibold">Approved</td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Summary Totals Bar (Exact COR Totals Row Style) -->
            <div class="bcp-cor-totals-bar">
                <div>Total Active Clubs: <span class="bcp-cor-red"><?= count($approvedClubs) ?></span></div>
                <div class="bcp-cor-totals-right">
                    <span>Attendance Rate: <span class="bcp-cor-red"><?= number_format((float) $attendanceSummary['rate_pct'], 1) ?>%</span></span>
                    <span>Verified Awards: <span class="bcp-cor-red"><?= count($verifiedAchievements) ?></span></span>
                    <span>Verified Service Hours: <span class="bcp-cor-red"><?= number_format($verifiedVolHours, 1) ?> hrs</span></span>
                </div>
            </div>

            <!-- Full-Width Formal Bordered Box: Particulars -->
            <div class="bcp-cor-particulars-box">
                <h3 class="bcp-cor-pane-title">Particulars</h3>

                <div class="bcp-cor-section-heading">1. Event Participation &amp; Attendance</div>
                <div class="bcp-cor-ledger-row">
                    <span>Recorded Club Event Sessions</span>
                    <span><?= (int) $attendanceSummary['total'] ?></span>
                </div>
                <div class="bcp-cor-ledger-row">
                    <span>Sessions Attended (Present)</span>
                    <span><?= (int) $attendanceSummary['present'] ?></span>
                </div>
                <div class="bcp-cor-ledger-row">
                    <span>Sessions Missed (Absent)</span>
                    <span><?= (int) $attendanceSummary['absent'] ?></span>
                </div>
                <div class="bcp-cor-ledger-total">
                    <span>Overall Attendance Rate</span>
                    <span><?= number_format((float) $attendanceSummary['rate_pct'], 1) ?>%</span>
                </div>

                <div class="bcp-cor-section-heading">2. Officially Verified Club Achievements &amp; Honors</div>
                <?php if (empty($verifiedAchievements)): ?>
                    <div class="bcp-cor-ledger-row" style="color:#4b5563;">
                        <span>No verified achievements recorded yet.</span>
                        <span>0</span>
                    </div>
                <?php else: ?>
                    <?php foreach ($verifiedAchievements as $va): ?>
                        <div class="bcp-cor-ledger-row">
                            <span>
                                <strong><?= htmlspecialchars((string) $va['title']) ?></strong>
                                (<?= htmlspecialchars((string) $va['award_rank']) ?> &mdash; <?= htmlspecialchars((string) $va['level']) ?>)
                                <?php if (!empty($va['is_credited'])): ?><em>[Direct Recipient]</em><?php endif; ?>
                            </span>
                            <span class="text-nowrap"><?= htmlspecialchars(date('M Y', strtotime((string) $va['achieved_date']))) ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <div class="bcp-cor-ledger-total">
                    <span>Total Verified Club Awards</span>
                    <span><?= count($verifiedAchievements) ?></span>
                </div>

                <div class="bcp-cor-section-heading">3. Verified Volunteer Service Hours</div>
                <?php if (empty($verifiedVolLogs)): ?>
                    <div class="bcp-cor-ledger-row" style="color:#4b5563;">
                        <span>No verified volunteer service hours recorded yet.</span>
                        <span>0.0 hrs</span>
                    </div>
                <?php else: ?>
                    <?php foreach ($verifiedVolLogs as $vl): ?>
                        <div class="bcp-cor-ledger-row">
                            <span>
                                <?= htmlspecialchars((string) $vl['activity_title']) ?>
                                <small style="color:#4b5563;">(<?= htmlspecialchars(date('M j, Y', strtotime((string) $vl['service_date']))) ?>)</small>
                            </span>
                            <span class="text-nowrap"><?= number_format((float) $vl['hours_logged'], 1) ?> hrs</span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

                <div class="bcp-cor-ledger-grand">
                    <span>Total Verified Service Hours</span>
                    <span><?= number_format($verifiedVolHours, 1) ?> hrs</span>
                </div>

                <div class="bcp-cor-fine-note">
                    <strong>Note:</strong> This Co-Curricular Record &amp; Clearance Summary reflects only officially approved club memberships, finalized event attendance records, verified club achievements, and verified volunteer service logs recorded in SMS 2 as of <?= htmlspecialchars(date('F j, Y')) ?>.
                </div>
            </div>

            <!-- Official Signature Footer (COR Style) -->
            <div class="bcp-cor-signatures">
                <div>
                    <div class="bcp-cor-sig-label">Conforme:</div>
                    <div class="bcp-cor-sig-block">
                        <div class="bcp-cor-sig-name"><?= htmlspecialchars((string) ($studentInfo['full_name'] ?? '')) ?></div>
                        <div class="bcp-cor-sig-line">Signature Over Printed Name</div>
                    </div>
                </div>
                <div>
                    <div class="bcp-cor-sig-label">Checked and Verified By:</div>
                    <div class="bcp-cor-sig-block">
                        <div class="bcp-cor-sig-name">Co-Curricular Administrator</div>
                        <div class="bcp-cor-sig-line">Office of Student Affairs &mdash; Co-Curricular Clearance</div>
                    </div>
                </div>
            </div>
        </article>
    <?php endif; ?>
</div>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
