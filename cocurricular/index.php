<?php
/**
 * SMS 2 - Co-Curricular — Executive Overview Dashboard (OSA) & Role Router
 *
 * - Faculty Advisers -> redirected to their assigned club workspace (`faculty-adviser.php`)
 * - Students         -> redirected to the Club Directory (`club-directory.php`)
 * - OSA / Admin      -> renders the live Co-Curricular Command Center Dashboard across all 10 submodules
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/authentication.php';
require_once __DIR__ . '/includes/cocurricular-db.php';

requireAuth();

$roleKey = getCurrentUserRoleKey();
$isOsaExecutive = smsRoleAllowedForModule(['osa', 'superadmin'], 'cocurricular');
$isOsaStaff = !$isOsaExecutive && smsRoleAllowedForModule(['staff'], 'cocurricular');
$isAcadOfficer = !$isOsaExecutive && !$isOsaStaff && smsRoleAllowedForModule(['acad_officer'], 'cocurricular');
$isOsaAdmin = $isOsaExecutive || $isOsaStaff || $isAcadOfficer;

if (!$isOsaAdmin) {
    if (in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)) {
        header('Location: ' . BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php');
        exit;
    }
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/club-directory.php');
    exit;
}

// Aggregate 100% live institution-wide metrics directly from cocurricular_db
$liveData             = cocurricularGetLiveDashboardData('ay_2025_2026');
$totalClubsCount      = (int) $liveData['total_clubs'];
$activeClubsCount     = (int) $liveData['active_clubs'];
$unassignedClubsCount = (int) $liveData['unassigned_clubs'];
$pendingAppsCount     = (int) $liveData['pending_applications'];
$approvedMembersCount = (int) $liveData['approved_members'];
$distinctStudentsCnt  = (int) $liveData['distinct_approved_students'];
$eventsPublishedCount = (int) $liveData['events_published'];
$eventsTotalCount     = (int) $liveData['events_total'];
$announcementsCount   = (int) $liveData['announcements_total'];
$attendanceOpenCount  = (int) $liveData['attendance_sessions_open'];
$attendanceTotalCount = (int) $liveData['attendance_sessions_total'];
$electionsTotalCount  = (int) $liveData['elections_total'];
$openElectionsCount   = (int) $liveData['elections_open'];
$achPendingCount      = (int) $liveData['achievements_pending'];
$achVerifiedCount     = (int) $liveData['achievements_verified'];
$budgetPendingCount   = (int) $liveData['budgets_pending'];
$budgetTotalCount     = (int) $liveData['budgets_total'];
$budgetApprovedTotal  = (float) $liveData['budgets_approved_total'];
$budgetLiquidatedTot  = (float) $liveData['budgets_liquidated_total'];
$openThreadsCount     = (int) $liveData['interclub_threads_open'];
$pendingVolCount      = (int) $liveData['volunteer_logs_pending'];
$verifiedVolHours     = (float) $liveData['volunteer_hours_verified'];
$totalLogsCount       = (int) $liveData['activity_logs_total'];

$recentLogs = cocurricularFetchActivityLogs([], null, 8);
$actionMeta = cocurricularActivityLogActionMeta();

$totalPendingQueue = $isAcadOfficer
    ? $achPendingCount
    : ($pendingAppsCount + $budgetPendingCount + $achPendingCount + $pendingVolCount);

$pageTitle    = 'Co-Curricular Overview';
$activeModule = 'cocurricular';
$activePage   = '';
$breadcrumbs  = [
    ['label' => 'Co-Curricular', 'url' => null],
];

require_once __DIR__ . '/../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/layout-start.php';
require_once __DIR__ . '/includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);
?>

<div class="cc-page">
    <?php cocurricularRenderSubnav('overview'); ?>

    <!-- Unified Academic Hero -->
    <header class="cc-hero">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-university"></i>
                    <?php if ($isAcadOfficer): ?>
                        Academic Officer &middot; Co-Curricular Oversight &amp; Audit
                    <?php elseif ($isOsaStaff): ?>
                        Co-Curricular Staff &middot; Operations Hub
                    <?php else: ?>
                        Co-Curricular Administrator &middot; Command Center
                    <?php endif; ?>
                </div>
                <h1 class="cc-hero-title">Co-Curricular Management Overview</h1>
                <p class="cc-hero-subtitle">
                    <?php if ($isAcadOfficer): ?>
                        Academic alignment, official achievement verification, accreditation audit logs, election governance oversight, and student co-curricular clearances.
                    <?php elseif ($isOsaStaff): ?>
                        Frontline operations across club memberships, events, attendance, elections, volunteer tracking, and activity reporting.
                    <?php else: ?>
                        Real-time institutional oversight across all 10 Co-Curricular submodules, pending approvals, budgets, and club activity logs.
                    <?php endif; ?>
                </p>
            </div>
            <div class="cc-hero-actions">
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="cc-btn-gold">
                    <i class="fas fa-users"></i> <?= $isOsaExecutive ? 'Manage Clubs' : 'Club Directory' ?>
                </a>
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/event-activity-logs.php" class="cc-btn-white">
                    <i class="fas fa-clipboard-list"></i> Activity Audit Log
                </a>
            </div>
        </div>
    </header>

    <!-- Top KPI Strip -->
    <div class="cc-kpi-grid">
        <div class="cc-kpi-card tone-primary">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Active Student Clubs</div>
                <div class="cc-kpi-value"><?= $activeClubsCount ?> <small>/ <?= $totalClubsCount ?></small></div>
                <div class="cc-kpi-sub"><?= $approvedMembersCount ?> approved member(s)</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-users"></i></div>
        </div>
        <div class="cc-kpi-card tone-<?= $totalPendingQueue > 0 ? 'warning' : 'success' ?>">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Items Pending Review</div>
                <div class="cc-kpi-value"><?= $totalPendingQueue ?></div>
                <div class="cc-kpi-sub"><?= $isAcadOfficer ? 'Pending award verifications' : 'Apps, budgets, awards &amp; hours' ?></div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-tasks"></i></div>
        </div>
        <div class="cc-kpi-card tone-success">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Approved Budgets</div>
                <div class="cc-kpi-value" style="font-size:1.35rem;">&#8369;<?= number_format($budgetApprovedTotal, 2) ?></div>
                <div class="cc-kpi-sub">&#8369;<?= number_format($budgetLiquidatedTot, 2) ?> liquidated</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-file-invoice-dollar"></i></div>
        </div>
        <div class="cc-kpi-card tone-info">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Verified Service Hours</div>
                <div class="cc-kpi-value"><?= number_format($verifiedVolHours, 1) ?> <small>hrs</small></div>
                <div class="cc-kpi-sub"><?= $achVerifiedCount ?> verified club award(s)</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-hands-helping"></i></div>
        </div>
    </div>

    <div class="row g-4">
        <!-- Left: Pending Action Queue + 10 Submodules Grid -->
        <div class="col-lg-8">
            <!-- Needs Review Attention -->
            <div class="cc-card mb-4">
                <div class="cc-card-header">
                    <div>
                        <h2 class="cc-card-title"><i class="fas fa-tasks text-warning"></i> <?= $isAcadOfficer ? 'Pending Academic Verification Queue' : 'Pending Action Queue' ?></h2>
                        <p class="cc-card-subtitle">Priority items awaiting institutional review or action.</p>
                    </div>
                    <span class="cc-badge cc-badge-dot <?= $totalPendingQueue > 0 ? 'cc-badge-warning' : 'cc-badge-success' ?>"><?= $totalPendingQueue ?> pending</span>
                </div>
                <div class="list-group list-group-flush small">
                    <?php if (!$isAcadOfficer): ?>
                        <a href="<?= BASE_URL ?>/modules/cocurricular/pages/membership-applications.php" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-3">
                            <span><i class="fas fa-user-check text-primary me-2"></i>Pending Club Membership Applications</span>
                            <span class="cc-badge <?= $pendingAppsCount > 0 ? 'cc-badge-warning' : 'cc-badge-neutral' ?>"><?= $pendingAppsCount ?></span>
                        </a>
                        <a href="<?= BASE_URL ?>/modules/cocurricular/pages/budget-requests.php?status=Adviser_Approved" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-3">
                            <span><i class="fas fa-file-invoice-dollar text-success me-2"></i>Budget Proposals Awaiting Administrator Approval</span>
                            <span class="cc-badge <?= $budgetPendingCount > 0 ? 'cc-badge-warning' : 'cc-badge-neutral' ?>"><?= $budgetPendingCount ?></span>
                        </a>
                    <?php endif; ?>
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-achievement-records.php?status=Pending" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-3">
                        <span><i class="fas fa-trophy text-warning me-2"></i>Club Achievements Pending Verification</span>
                        <span class="cc-badge <?= $achPendingCount > 0 ? 'cc-badge-warning' : 'cc-badge-neutral' ?>"><?= $achPendingCount ?></span>
                    </a>
                    <?php if (!$isAcadOfficer): ?>
                        <a href="<?= BASE_URL ?>/modules/cocurricular/pages/volunteer-hour-tracking.php?status=Pending" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-3">
                            <span><i class="fas fa-hands-helping text-info me-2"></i>Student Volunteer Hours Pending Review</span>
                            <span class="cc-badge <?= $pendingVolCount > 0 ? 'cc-badge-warning' : 'cc-badge-neutral' ?>"><?= $pendingVolCount ?></span>
                        </a>
                    <?php endif; ?>
                    <?php if ($isOsaExecutive && $unassignedClubsCount > 0): ?>
                        <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-3">
                            <span><i class="fas fa-user-tie text-danger me-2"></i>Active Clubs Without an Assigned Faculty Adviser</span>
                            <span class="cc-badge cc-badge-danger"><?= $unassignedClubsCount ?></span>
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- All Submodules Quick Access -->
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h2 class="h6 fw-bold mb-0" style="color:var(--cc-heading);"><i class="fas fa-th-large text-primary me-2"></i>Co-Curricular Modules Directory</h2>
                <span class="small text-muted">Quick access across submodules</span>
            </div>
            <div class="row g-3">
                <?php
                if ($isAcadOfficer) {
                    $tiles = [
                        ['Club Directory', 'pages/club-directory.php', 'fa-users', $activeClubsCount . ' active / ' . $totalClubsCount . ' total'],
                        ['Club Members Roster', 'pages/club-members.php', 'fa-id-card', $approvedMembersCount . ' approved member(s)'],
                        ['Club Achievements', 'pages/club-achievement-records.php', 'fa-trophy', $achPendingCount . ' pending / ' . $achVerifiedCount . ' verified'],
                        ['Event & Activity Logs', 'pages/event-activity-logs.php', 'fa-clipboard-list', $totalLogsCount . ' audit entries'],
                        ['Club Officer Elections', 'pages/club-officer-elections.php', 'fa-vote-yea', $openElectionsCount . ' open / ' . $electionsTotalCount . ' total'],
                        ['Budget Requests Audit', 'pages/budget-requests.php', 'fa-file-invoice-dollar', $budgetTotalCount . ' proposal(s)'],
                        ['Volunteer Hours Audit', 'pages/volunteer-hour-tracking.php', 'fa-hands-helping', number_format($verifiedVolHours, 1) . ' verified hrs'],
                        ['Student Portfolios', 'pages/student-portfolio.php', 'fa-id-badge', $distinctStudentsCnt . ' student record(s)'],
                    ];
                } else {
                    $tiles = [
                        ['Club Directory', 'pages/club-directory.php', 'fa-users', $activeClubsCount . ' active / ' . $totalClubsCount . ' total'],
                        ['Membership Review', 'pages/membership-applications.php', 'fa-user-check', $pendingAppsCount . ' pending'],
                        ['Club Officer Elections', 'pages/club-officer-elections.php', 'fa-vote-yea', $openElectionsCount . ' open / ' . $electionsTotalCount . ' total'],
                        ['Events & Activities', 'pages/student-affairs-events.php', 'fa-calendar-alt', $eventsPublishedCount . ' published / ' . $eventsTotalCount . ' total'],
                        ['Attendance Tracker', 'pages/event-attendance.php', 'fa-clipboard-check', $attendanceOpenCount . ' open / ' . $attendanceTotalCount . ' session(s)'],
                        ['Event & Activity Logs', 'pages/event-activity-logs.php', 'fa-clipboard-list', $totalLogsCount . ' entries'],
                        ['Club Achievements', 'pages/club-achievement-records.php', 'fa-trophy', $achVerifiedCount . ' verified / ' . $achPendingCount . ' pending'],
                        ['Budget Requests', 'pages/budget-requests.php', 'fa-file-invoice-dollar', $budgetTotalCount . ' total / ' . $budgetPendingCount . ' pending'],
                        ['Inter-club Communication', 'pages/inter-school-communication.php', 'fa-comments', $openThreadsCount . ' open thread(s)'],
                        ['Volunteer Hour Tracking', 'pages/volunteer-hour-tracking.php', 'fa-hands-helping', number_format($verifiedVolHours, 1) . ' verified hrs'],
                        ['Club Announcements', 'pages/student-affairs-announcements.php', 'fa-bullhorn', $announcementsCount . ' announcement(s)'],
                        ['Student Portfolios', 'pages/student-portfolio.php', 'fa-id-badge', $distinctStudentsCnt . ' student record(s)'],
                    ];
                }
                foreach ($tiles as [$tLabel, $tPath, $tIcon, $tMeta]):
                ?>
                    <div class="col-6 col-md-4">
                        <a href="<?= BASE_URL ?>/modules/cocurricular/<?= $tPath ?>" class="cc-mod-tile h-100">
                            <span class="cc-mod-tile-icon"><i class="fas <?= $tIcon ?>"></i></span>
                            <div class="cc-mod-tile-title"><?= htmlspecialchars($tLabel) ?></div>
                            <div class="cc-mod-tile-meta"><?= htmlspecialchars($tMeta) ?></div>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Right: Recent Activity Audit Stream -->
        <div class="col-lg-4">
            <div class="cc-card h-100">
                <div class="cc-card-header">
                    <h2 class="cc-card-title"><i class="fas fa-history text-primary"></i> Recent Activity</h2>
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/event-activity-logs.php" class="small text-decoration-none fw-semibold">View All &rarr;</a>
                </div>
                <div class="list-group list-group-flush small">
                    <?php if (empty($recentLogs)): ?>
                        <div class="p-4 text-center text-muted">No recent activity entries recorded yet.</div>
                    <?php else: ?>
                        <?php foreach ($recentLogs as $rl): ?>
                            <?php
                            $tk = (string) ($rl['action_type'] ?? '');
                            $tm = $actionMeta[$tk] ?? ['label' => $tk, 'badge' => 'secondary'];
                            $rlTone = match (explode(' ', (string) $tm['badge'])[0]) {
                                'success' => 'cc-badge-success',
                                'warning' => 'cc-badge-warning',
                                'danger'  => 'cc-badge-danger',
                                'info'    => 'cc-badge-info',
                                'primary' => 'cc-badge-primary',
                                default   => 'cc-badge-neutral',
                            };
                            ?>
                            <div class="list-group-item py-3">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                    <span class="cc-badge <?= $rlTone ?>"><?= htmlspecialchars($tm['label']) ?></span>
                                    <span class="text-muted" style="font-size:0.7rem;"><?= htmlspecialchars(date('M j, g:i A', strtotime((string) $rl['logged_at']))) ?></span>
                                </div>
                                <div class="fw-semibold" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $rl['title']) ?></div>
                                <div class="text-muted" style="font-size:0.76rem;"><?= htmlspecialchars((string) ($rl['club_name'] ?? 'Administrator')) ?> &middot; <?= htmlspecialchars((string) ($rl['actor_name'] ?? 'System')) ?></div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../includes/layout-end.php'; ?>
