<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();
if (!smsRoleAllowedForModule(['osa', 'staff', 'acad_officer'], 'cocurricular')) {
    http_response_code(403);
    exit('Unauthorized');
}

$pageTitle = 'Club Members';
$activeModule = 'cocurricular';
$activePage = 'club-members';
$breadcrumbs = [
    ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
    ['label' => 'Club Members', 'url' => null],
];
$members = cocurricularGetApprovedMembers();
$mainDb = db();
foreach ($members as &$member) {
    $member['student_name'] = 'Unknown';
    $member['student_email'] = '';
    if ($mainDb) {
        $statement = $mainDb->prepare('SELECT full_name, email FROM users WHERE id = ? LIMIT 1');
        $statement->execute([(int) $member['user_id']]);
        $student = $statement->fetch();
        if ($student) {
            $member['student_name'] = $student['full_name'] ?? 'Unknown';
            $member['student_email'] = $student['email'] ?? '';
        }
    }
}
unset($member);
require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);

$uniqueStudents = count(array_unique(array_map(static fn (array $m): int => (int) ($m['user_id'] ?? 0), $members)));
$distinctClubs  = array_values(array_unique(array_filter(array_map(static fn (array $m): string => trim((string) ($m['club_name'] ?? '')), $members))));
sort($distinctClubs);
$latestJoinDate = !empty($members) ? date('M j, Y', strtotime((string) $members[0]['submitted_at'])) : '—';
$memCrestUrl = is_readable(ROOT_PATH . '/images/bcp-crest.png')
    ? BASE_URL . '/images/bcp-crest.png'
    : smsBrandLogoUrl();
$memRefCode = 'BCP-MEM-' . date('Y') . '-' . str_pad((string) max(0, (int) getCurrentUserId()), 5, '0', STR_PAD_LEFT);
$memAcadYear = ((int) date('n') >= 6)
    ? date('Y') . '-' . ((int) date('Y') + 1)
    : ((int) date('Y') - 1) . '-' . date('Y');
$memPrintUserName = (string) ($_SESSION['user_name'] ?? 'Co-Curricular Officer');
?>
<div class="cc-page">
<div class="cc-no-print">
<?php cocurricularRenderSubnav('club-members'); ?>

<header class="cc-hero">
    <div class="cc-hero-inner">
        <div class="cc-hero-copy">
            <div class="cc-hero-eyebrow">
                <i class="fas fa-id-card"></i> Co-Curricular &middot; Official Roster
            </div>
            <h1 class="cc-hero-title">Approved Club Members</h1>
            <p class="cc-hero-subtitle">Institution-wide master roster of verified, active student members across all accredited campus clubs.</p>
        </div>
        <div class="cc-hero-actions cc-no-print">
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/membership-applications.php" class="cc-btn-white">
                <i class="fas fa-user-check"></i> Review Applications
            </a>
            <button type="button" class="cc-btn-glass" onclick="window.print()">
                <i class="fas fa-print"></i> Print Roster
            </button>
        </div>
    </div>
</header>

<div class="cc-kpi-grid">
    <div class="cc-kpi-card tone-primary">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Approved Memberships</div>
            <div class="cc-kpi-value"><?= count($members) ?></div>
            <div class="cc-kpi-sub">Active organization seats</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-users"></i></div>
    </div>
    <div class="cc-kpi-card tone-success">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Unique Students</div>
            <div class="cc-kpi-value"><?= $uniqueStudents ?></div>
            <div class="cc-kpi-sub">Enrolled student participants</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-user-graduate"></i></div>
    </div>
    <div class="cc-kpi-card tone-info">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Clubs Represented</div>
            <div class="cc-kpi-value"><?= count($distinctClubs) ?></div>
            <div class="cc-kpi-sub">Organizations with active rosters</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-university"></i></div>
    </div>
    <div class="cc-kpi-card tone-gold">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Latest Enrollment</div>
            <div class="cc-kpi-value" style="font-size:1.25rem;"><?= htmlspecialchars($latestJoinDate) ?></div>
            <div class="cc-kpi-sub">Most recent approved entry</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-calendar-check"></i></div>
    </div>
</div>

<?php if ($members): ?>
<section class="cc-filter-bar cc-no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-7">
            <label for="ccMemberSearch" class="form-label">Search Roster</label>
            <div class="cc-search-group">
                <i class="fas fa-search cc-search-icon" aria-hidden="true"></i>
                <input type="search" id="ccMemberSearch" class="form-control" placeholder="Search by student name, student ID, email, or club...">
            </div>
        </div>
        <div class="col-md-5">
            <label for="ccMemberClubFilter" class="form-label">Filter by Club</label>
            <select id="ccMemberClubFilter" class="form-select">
                <option value="">All Represented Clubs</option>
                <?php foreach ($distinctClubs as $clubOpt): ?>
                    <option value="<?= htmlspecialchars($clubOpt) ?>"><?= htmlspecialchars($clubOpt) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="cc-card">
    <div class="cc-card-header">
        <div>
            <h2 class="cc-card-title"><i class="fas fa-list-ul text-primary"></i> Master Approved Roster</h2>
            <p class="cc-card-subtitle">Verified student club affiliations currently in active standing.</p>
        </div>
        <span class="cc-badge cc-badge-primary" id="ccMembersCountBadge" data-cc-noun="member"><?= count($members) ?> member<?= count($members) === 1 ? '' : 's' ?></span>
    </div>
    <?php if (!$members): ?>
        <div class="cc-card-body">
            <div class="cc-empty border-0">
                <div class="cc-empty-icon"><i class="fas fa-users-slash"></i></div>
                <h3 class="cc-empty-title">No Approved Club Members Yet</h3>
                <p class="cc-empty-text">Once student membership applications are approved by faculty advisers or administrators, they will appear here.</p>
            </div>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="cc-table"
                   data-cc-paginate="1"
                   data-cc-page-size="12"
                   data-cc-search-input="#ccMemberSearch"
                   data-cc-status-select="#ccMemberClubFilter"
                   data-cc-count-badge="#ccMembersCountBadge">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Email</th>
                        <th>Club</th>
                        <th>Date Joined</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($members as $member): ?>
                        <tr data-status="<?= htmlspecialchars((string) $member['club_name']) ?>">
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="cc-avatar cc-avatar-sm"><?= htmlspecialchars(cocurricularUiInitials((string) $member['student_name'])) ?></span>
                                    <span class="cc-table-cell-title"><?= htmlspecialchars($member['student_name']) ?></span>
                                </div>
                            </td>
                            <td><span class="cc-code-pill"><?= htmlspecialchars($member['student_id']) ?></span></td>
                            <td class="text-muted"><?= htmlspecialchars($member['student_email'] ?: '—') ?></td>
                            <td><span class="cc-badge cc-badge-primary"><?= htmlspecialchars($member['club_name']) ?></span></td>
                            <td class="text-nowrap text-muted"><?= htmlspecialchars(date('M j, Y', strtotime($member['submitted_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
</div><!-- /.cc-no-print -->

<!-- Official Printable Master Roster (Print-Only, BCP Institutional Layout) -->
<article class="cc-print-only cc-print-doc" aria-label="Official Approved Club Members Roster">
    <div class="cc-print-doc-header">
        <img src="<?= htmlspecialchars($memCrestUrl, ENT_QUOTES, 'UTF-8') ?>"
             alt="<?= htmlspecialchars(INSTITUTION) ?>"
             class="cc-print-doc-crest"
             onerror="this.style.display='none';">
        <div class="cc-print-doc-school">
            <h2>Bestlink College of the Philippines, INC.</h2>
            <p>#1071 Brgy. Kaligayahan, Quirino Highway Novaliches Quezon City</p>
        </div>
    </div>

    <div class="cc-print-doc-title">Approved Club Members Master Roster</div>

    <div class="cc-print-meta-grid">
        <div>
            <div class="cc-print-meta-row">
                <span class="cc-print-meta-label">Prepared By:</span>
                <span class="fw-semibold text-uppercase"><?= htmlspecialchars($memPrintUserName) ?></span>
            </div>
            <div class="cc-print-meta-row">
                <span class="cc-print-meta-label">Office:</span>
                <span>Office of Student Affairs &mdash; Co-Curricular</span>
            </div>
            <div class="cc-print-meta-row">
                <span class="cc-print-meta-label">Clubs Represented:</span>
                <span><?= count($distinctClubs) ?> Active Organization(s)</span>
            </div>
        </div>
        <div>
            <div class="cc-print-meta-row">
                <span class="cc-print-meta-label">Reference No.:</span>
                <span class="cc-print-red"><?= htmlspecialchars($memRefCode) ?></span>
            </div>
            <div class="cc-print-meta-row">
                <span class="cc-print-meta-label">Date Generated:</span>
                <span><?= htmlspecialchars(date('F j, Y')) ?></span>
            </div>
            <div class="cc-print-meta-row">
                <span class="cc-print-meta-label">Academic Year:</span>
                <span><?= htmlspecialchars($memAcadYear) ?></span>
            </div>
        </div>
    </div>

    <table class="cc-print-table">
        <thead>
            <tr>
                <th style="width:42px;">#</th>
                <th>Student Name</th>
                <th style="width:115px;">Student ID</th>
                <th>Email Address</th>
                <th style="width:175px;">Organization / Club</th>
                <th style="width:105px;">Date Joined</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$members): ?>
                <tr>
                    <td colspan="6" class="text-center py-3" style="color:#4b5563;">
                        No approved club members on record.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($members as $mIdx => $member): ?>
                    <tr>
                        <td class="text-center"><?= $mIdx + 1 ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars((string) $member['student_name']) ?></td>
                        <td class="text-center fw-semibold"><?= htmlspecialchars((string) $member['student_id']) ?></td>
                        <td><?= htmlspecialchars((string) ($member['student_email'] ?: '—')) ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars((string) $member['club_name']) ?></td>
                        <td class="text-center text-nowrap"><?= htmlspecialchars(date('M j, Y', strtotime((string) $member['submitted_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <div class="cc-print-totals">
        <div>Total Approved Memberships: <span class="cc-print-red"><?= count($members) ?></span></div>
        <div style="display:flex;gap:1rem;flex-wrap:wrap;">
            <span>Unique Students: <span class="cc-print-red"><?= $uniqueStudents ?></span></span>
            <span>Clubs Represented: <span class="cc-print-red"><?= count($distinctClubs) ?></span></span>
        </div>
    </div>

    <div class="cc-print-signatures">
        <div>
            <div class="cc-print-sig-label">Prepared By:</div>
            <div class="cc-print-sig-block">
                <div class="cc-print-sig-name"><?= htmlspecialchars($memPrintUserName) ?></div>
                <div class="cc-print-sig-line">Signature Over Printed Name</div>
            </div>
        </div>
        <div>
            <div class="cc-print-sig-label">Checked and Verified By:</div>
            <div class="cc-print-sig-block">
                <div class="cc-print-sig-name">Co-Curricular Administrator</div>
                <div class="cc-print-sig-line">Office of Student Affairs &mdash; Official Roster</div>
            </div>
        </div>
    </div>
</article>
</div>
<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
