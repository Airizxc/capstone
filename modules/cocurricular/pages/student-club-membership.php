<?php
/**
 * SMS 2 - Student Club Membership
 * Module: Co-Curricular
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();
if (getCurrentUserRoleKey() !== 'student') {
    header('Location: ' . BASE_URL . '/dashboard/index.php');
    exit;
}

$pageTitle    = 'My Club Memberships';
$isStudentPortalView = true;
$activeModule = $isStudentPortalView ? 'student_portal' : 'cocurricular';
$activePage   = 'student-club-membership';
$breadcrumbs  = $isStudentPortalView
    ? [
        ['label' => 'Student Portal', 'url' => BASE_URL . '/modules/student-portal/pages/dashboard.php'],
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/pages/club-directory.php'],
        ['label' => 'My Club Memberships', 'url' => null],
    ]
    : [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'My Club Memberships', 'url' => null],
    ];
$pageBannerDescription = 'Review your submitted club applications, membership status, and participation details in one place.';
$pageBannerIcon = 'fa-users';

$userId = getCurrentUserId();
$student = cocurricularStudentProfile();
$notice = '';
$noticeType = 'success';

if (!empty($_SESSION['flash_success'])) {
    $notice = (string) $_SESSION['flash_success'];
    $noticeType = 'success';
    unset($_SESSION['flash_success']);
}

// Handle Student Resignation / Leave Club
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'leave_club') {
    requireCsrf($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    $targetClubId = (int) ($_POST['club_id'] ?? 0);
    $resignRes = cocurricularResignMembership($targetClubId, $userId);
    if ($resignRes['success']) {
        $notice = (string) $resignRes['message'];
        $noticeType = 'success';
    } else {
        $notice = (string) $resignRes['message'];
        $noticeType = 'danger';
    }
}

// Strict Student Isolation check for direct application access (?application_id=)
$requestedAppId = (int) ($_GET['application_id'] ?? 0);
$accessDenied = false;
$singleApp = null;
if ($requestedAppId > 0) {
    $targetApp = cocurricularGetMembershipApplication($requestedAppId);
    if (!$targetApp || (int) $targetApp['user_id'] !== $userId) {
        http_response_code(403);
        $accessDenied = true;
    } else {
        $singleApp = $targetApp;
    }
}

$memberships = $userId ? cocurricularFetchStudentMemberships($userId) : [];

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
?>

<?php renderBreadcrumbs($breadcrumbs); ?>

<?php
$memTotal    = count($memberships);
$memApproved = count(array_filter($memberships, static fn (array $m): bool => (string) ($m['status'] ?? '') === 'Approved'));
$memPending  = count(array_filter($memberships, static fn (array $m): bool => (string) ($m['status'] ?? '') === 'Pending'));
$memOther    = $memTotal - $memApproved - $memPending;
?>

<div class="cc-page">
<?php cocurricularRenderSubnav('student-club-membership'); ?>

<header class="cc-hero">
    <div class="cc-hero-inner">
        <div class="cc-hero-copy">
            <div class="cc-hero-eyebrow">
                <i class="fas fa-user-check"></i> Co-Curricular &middot; Student Membership Portal
            </div>
            <h1 class="cc-hero-title">My Club Memberships</h1>
            <p class="cc-hero-subtitle">Track active club affiliations, review pending membership applications, open private club workspaces, or manage existing memberships.</p>
        </div>
        <div class="cc-hero-actions">
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="cc-btn-gold">
                <i class="fas fa-compass"></i> Browse Club Directory
            </a>
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-portfolio.php" class="cc-btn-glass">
                <i class="fas fa-id-badge"></i> Clearance Portfolio
            </a>
        </div>
    </div>
</header>

<?php if ($notice !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($noticeType) ?> alert-dismissible fade show cc-alert mb-4" role="alert">
        <i class="fas fa-<?= $noticeType === 'danger' ? 'exclamation-circle' : 'check-circle' ?> me-2"></i>
        <?= htmlspecialchars($notice) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if ($accessDenied): ?>
    <div class="alert alert-danger cc-alert mb-4">
        <h5 class="alert-heading h6 fw-bold mb-1"><i class="fas fa-shield-alt me-2"></i> Access Denied</h5>
        <p class="mb-0 small">You are not authorized to view this application. Applications submitted by other students are strictly private.</p>
    </div>
<?php endif; ?>

<?php if (!$userId || empty($student)): ?>
    <div class="cc-empty">
        <div class="cc-empty-icon"><i class="fas fa-user-slash"></i></div>
        <h2 class="cc-empty-title">Student Profile Unavailable</h2>
        <p class="cc-empty-text">Unable to locate your student profile. Please refresh or contact support if your account is not linked properly.</p>
    </div>
<?php else: ?>
    <!-- KPI Strip -->
    <div class="cc-kpi-grid">
        <div class="cc-kpi-card tone-primary">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Total Applications</div>
                <div class="cc-kpi-value"><?= $memTotal ?></div>
                <div class="cc-kpi-sub">Submitted club records</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-folder-open"></i></div>
        </div>
        <div class="cc-kpi-card tone-success">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Active Memberships</div>
                <div class="cc-kpi-value"><?= $memApproved ?></div>
                <div class="cc-kpi-sub">Approved club workspaces</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-check-circle"></i></div>
        </div>
        <div class="cc-kpi-card tone-warning">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Pending Review</div>
                <div class="cc-kpi-value"><?= $memPending ?></div>
                <div class="cc-kpi-sub">Awaiting adviser confirmation</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-clock"></i></div>
        </div>
        <div class="cc-kpi-card tone-neutral">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Past / Closed</div>
                <div class="cc-kpi-value"><?= $memOther ?></div>
                <div class="cc-kpi-sub">Resigned or declined requests</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-history"></i></div>
        </div>
    </div>

    <!-- Student Identity Summary Card -->
    <section class="cc-card mb-4">
        <div class="cc-card-header">
            <div class="d-flex align-items-center gap-3">
                <span class="cc-avatar cc-avatar-lg"><?= htmlspecialchars(cocurricularUiInitials((string) ($student['full_name'] ?? 'ST'))) ?></span>
                <div>
                    <h2 class="cc-card-title"><?= htmlspecialchars((string) $student['full_name']) ?></h2>
                    <p class="cc-card-subtitle">Verified Student Co-Curricular Profile</p>
                </div>
            </div>
            <span class="cc-code-pill"><?= htmlspecialchars((string) $student['student_id']) ?></span>
        </div>
        <div class="cc-card-body">
            <div class="cc-meta-grid">
                <div class="cc-meta-item">
                    <div class="cc-meta-item-label">Student ID</div>
                    <div class="cc-meta-item-value"><?= htmlspecialchars((string) $student['student_id']) ?></div>
                </div>
                <div class="cc-meta-item">
                    <div class="cc-meta-item-label">Academic Program</div>
                    <div class="cc-meta-item-value"><?= htmlspecialchars((string) $student['program']) ?></div>
                </div>
                <div class="cc-meta-item">
                    <div class="cc-meta-item-label">Year Level</div>
                    <div class="cc-meta-item-value"><?= htmlspecialchars((string) $student['year_level']) ?></div>
                </div>
            </div>
        </div>
    </section>

    <?php if (empty($memberships)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-users"></i></div>
            <h2 class="cc-empty-title">No Club Memberships Yet</h2>
            <p class="cc-empty-text">You have not submitted any club membership applications yet. Explore accredited campus organizations to find clubs matching your interests.</p>
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="btn btn-primary btn-sm px-4">
                <i class="fas fa-compass me-1"></i> Explore Club Directory
            </a>
        </div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($memberships as $membership): ?>
                <?php
                $status = (string) ($membership['status'] ?? 'Pending');
                $isApproved = ($status === 'Approved');
                $isRejected = ($status === 'Rejected');
                $isResigned = ($status === 'Resigned');
                $ccBadge = match ($status) {
                    'Approved' => 'cc-badge-success',
                    'Rejected' => 'cc-badge-danger',
                    'Resigned' => 'cc-badge-neutral',
                    'Pending'  => 'cc-badge-warning',
                    default    => 'cc-badge-neutral',
                };
                ?>
                <div class="col-12">
                    <section class="cc-card cc-card-interactive cocurricular-card">
                        <div class="cc-card-body">
                            <div class="d-flex flex-column flex-md-row justify-content-between gap-3 align-items-start mb-3">
                                <div class="d-flex align-items-center gap-3">
                                    <span class="cc-avatar"><?= htmlspecialchars(cocurricularUiInitials((string) ($membership['club_name'] ?: 'Club'))) ?></span>
                                    <div>
                                        <h5 class="h6 fw-bold mb-1" style="color:var(--cc-heading);"><?= htmlspecialchars((string) ($membership['club_name'] ?: 'Unknown club')) ?></h5>
                                        <span class="cc-badge cc-badge-primary"><?= htmlspecialchars((string) ($membership['category'] ?? 'General')) ?></span>
                                    </div>
                                </div>
                                <span class="cc-badge cc-badge-dot <?= $ccBadge ?>"><?= htmlspecialchars($status) ?></span>
                            </div>

                            <div class="cc-meta-grid mb-3">
                                <div class="cc-meta-item">
                                    <div class="cc-meta-item-label">Date Submitted</div>
                                    <div class="cc-meta-item-value"><?= htmlspecialchars(!empty($membership['submitted_at']) ? date('M j, Y', strtotime((string) $membership['submitted_at'])) : '—') ?></div>
                                </div>
                                <div class="cc-meta-item">
                                    <div class="cc-meta-item-label">Preferred Participation</div>
                                    <div class="cc-meta-item-value"><?= htmlspecialchars((string) ($membership['preferred_participation'] ?? 'Not specified')) ?></div>
                                </div>
                                <div class="cc-meta-item">
                                    <div class="cc-meta-item-label">Review Date</div>
                                    <div class="cc-meta-item-value"><?= htmlspecialchars(!empty($membership['reviewed_at']) ? date('M j, Y', strtotime((string) $membership['reviewed_at'])) : ($isApproved ? 'Approved' : 'Pending review')) ?></div>
                                </div>
                            </div>

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <p class="mb-1 fw-semibold small" style="color:var(--cc-heading);">Reason for joining</p>
                                    <p class="small text-muted mb-0"><?= nl2br(htmlspecialchars((string) ($membership['reason_for_joining'] ?? ''))) ?></p>
                                </div>
                                <div class="col-md-6">
                                    <p class="mb-1 fw-semibold small" style="color:var(--cc-heading);">Areas of interest</p>
                                    <p class="small text-muted mb-0"><?= nl2br(htmlspecialchars((string) ($membership['areas_of_interest'] ?? ''))) ?></p>
                                </div>
                            </div>

                            <?php if ($isRejected): ?>
                                <div class="alert alert-danger cc-alert py-2 px-3 mt-3 mb-0 small">
                                    <strong><i class="fas fa-info-circle me-1"></i> Rejection Reason:</strong>
                                    <?= htmlspecialchars((string) ($membership['rejection_reason'] ?: 'No specific reason provided.')) ?>
                                </div>
                            <?php elseif ($isResigned): ?>
                                <div class="alert alert-secondary cc-alert py-2 px-3 mt-3 mb-0 small">
                                    <strong><i class="fas fa-sign-out-alt me-1"></i> Resigned:</strong> You resigned from this club on <?= htmlspecialchars(!empty($membership['resigned_at']) ? date('M j, Y', strtotime((string) $membership['resigned_at'])) : '—') ?>.
                                </div>
                            <?php endif; ?>

                            <div class="d-flex flex-wrap justify-content-end gap-2 mt-3 pt-3 border-top">
                                <button type="button" class="btn btn-outline-primary btn-sm js-view-student-app"
                                        data-app='<?= htmlspecialchars(json_encode([
                                            'id' => (int) $membership['id'],
                                            'club_name' => (string) $membership['club_name'],
                                            'category' => (string) $membership['category'],
                                            'status' => $status,
                                            'submitted_at' => !empty($membership['submitted_at']) ? date('M j, Y g:i A', strtotime((string) $membership['submitted_at'])) : '—',
                                            'reviewed_at' => !empty($membership['reviewed_at']) ? date('M j, Y g:i A', strtotime((string) $membership['reviewed_at'])) : 'Pending review',
                                            'reason_for_joining' => (string) ($membership['reason_for_joining'] ?? ''),
                                            'areas_of_interest' => (string) ($membership['areas_of_interest'] ?? ''),
                                            'preferred_participation' => (string) ($membership['preferred_participation'] ?? '—'),
                                            'rejection_reason' => (string) ($membership['rejection_reason'] ?? ''),
                                            'resigned_at' => !empty($membership['resigned_at']) ? date('M j, Y g:i A', strtotime((string) $membership['resigned_at'])) : '',
                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8') ?>'
                                        data-bs-toggle="modal" data-bs-target="#studentAppModal">
                                    <i class="fas fa-eye me-1"></i> View Application
                                </button>

                                <?php if ($isApproved): ?>
                                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/my-club.php?club_id=<?= (int) ($membership['club_id'] ?? 0) ?>" class="btn btn-primary btn-sm">
                                        <i class="fas fa-door-open me-1"></i> Open My Club
                                    </a>
                                    <button type="button" class="btn btn-outline-danger btn-sm js-leave-club-btn"
                                            data-club-id="<?= (int) ($membership['club_id'] ?? 0) ?>"
                                            data-club-name="<?= htmlspecialchars((string) ($membership['club_name'] ?? 'Club')) ?>"
                                            data-bs-toggle="modal" data-bs-target="#leaveClubModal">
                                        <i class="fas fa-sign-out-alt me-1"></i> Leave Club
                                    </button>
                                <?php elseif ($isRejected || $isResigned): ?>
                                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-registration-portal.php?club_id=<?= (int) ($membership['club_id'] ?? 0) ?>" class="btn btn-outline-primary btn-sm">
                                        <i class="fas fa-redo me-1"></i> Apply Again
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
</div>

<!-- Modal: View Application Details -->
<div class="modal fade cocurricular-modal" id="studentAppModal" tabindex="-1" aria-labelledby="studentAppModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="studentAppModalLabel">Membership Application</h5>
                    <p class="small text-muted mb-0" id="studentAppModalClubName">—</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="studentAppModalBody">
                <!-- Dynamically populated -->
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Leave Club Confirmation -->
<div class="modal fade cocurricular-modal" id="leaveClubModal" tabindex="-1" aria-labelledby="leaveClubModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="leave_club">
                <input type="hidden" name="club_id" id="leaveClubId" value="">

                <div class="modal-header">
                    <h5 class="modal-title" id="leaveClubModalLabel">Leave Club</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2">Are you sure you want to resign from <strong id="leaveClubName">—</strong>?</p>
                    <p class="small text-muted mb-0">You will lose access to the private member workspace and activities. You will be able to apply again in the future if you wish to rejoin.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">
                        <i class="fas fa-sign-out-alt me-1"></i> Confirm Resignation
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Populate leave club modal
    document.querySelectorAll('.js-leave-club-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var clubId = btn.getAttribute('data-club-id');
            var clubName = btn.getAttribute('data-club-name') || 'this club';
            var idInput = document.getElementById('leaveClubId');
            var nameSpan = document.getElementById('leaveClubName');
            if (idInput) idInput.value = clubId;
            if (nameSpan) nameSpan.textContent = clubName;
        });
    });

    // Populate student app details modal
    var modalBody = document.getElementById('studentAppModalBody');
    var modalClubName = document.getElementById('studentAppModalClubName');

    document.querySelectorAll('.js-view-student-app').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var raw = btn.getAttribute('data-app');
            if (!raw || !modalBody) return;
            try {
                var app = JSON.parse(raw);
                if (modalClubName) modalClubName.textContent = app.club_name + ' (' + (app.category || 'General') + ')';

                var badgeClass = app.status === 'Approved' ? 'bg-success' : (app.status === 'Rejected' ? 'bg-danger' : (app.status === 'Resigned' ? 'bg-secondary' : 'bg-warning text-dark'));

                var html = '<div class="row g-3">' +
                    '<div class="col-md-6">' +
                    '<p class="mb-1 text-muted small">Application Status</p>' +
                    '<p class="mb-2"><span class="badge rounded-pill ' + badgeClass + ' px-3 py-1">' + escapeHtml(app.status) + '</span></p>' +
                    '</div>' +
                    '<div class="col-md-6">' +
                    '<p class="mb-1 text-muted small">Submitted Date</p>' +
                    '<p class="mb-2 fw-semibold">' + escapeHtml(app.submitted_at) + '</p>' +
                    '</div>' +
                    '<div class="col-md-6">' +
                    '<p class="mb-1 text-muted small">Preferred Participation</p>' +
                    '<p class="mb-2 fw-semibold">' + escapeHtml(app.preferred_participation) + '</p>' +
                    '</div>' +
                    '<div class="col-md-6">' +
                    '<p class="mb-1 text-muted small">Review Date</p>' +
                    '<p class="mb-2 fw-semibold">' + escapeHtml(app.reviewed_at) + '</p>' +
                    '</div>';

                if (app.status === 'Rejected' && app.rejection_reason) {
                    html += '<div class="col-12"><div class="alert alert-danger py-2 px-3 mb-0 small">' +
                        '<strong>Reason for Rejection:</strong> ' + escapeHtml(app.rejection_reason) +
                        '</div></div>';
                }

                if (app.status === 'Resigned' && app.resigned_at) {
                    html += '<div class="col-12"><div class="alert alert-secondary py-2 px-3 mb-0 small">' +
                        '<strong>Resignation Date:</strong> ' + escapeHtml(app.resigned_at) +
                        '</div></div>';
                }

                html += '<div class="col-12"><hr class="my-2">' +
                    '<h6 class="fw-bold mb-1">Reason for Joining</h6>' +
                    '<p class="text-muted small mb-3">' + nl2brHtml(escapeHtml(app.reason_for_joining || '—')) + '</p>' +
                    '<h6 class="fw-bold mb-1">Areas of Interest</h6>' +
                    '<p class="text-muted small mb-0">' + nl2brHtml(escapeHtml(app.areas_of_interest || '—')) + '</p>' +
                    '</div></div>';

                modalBody.innerHTML = html;
            } catch (e) {
                modalBody.innerHTML = '<div class="alert alert-danger">Error loading application details.</div>';
            }
        });
    });

    <?php if ($singleApp && !$accessDenied): ?>
    // Auto-open application details if specifically requested via URL
    var triggerBtn = document.querySelector('.js-view-student-app[data-app*=\'"id":<?= (int) $singleApp['id'] ?>,\']');
    if (triggerBtn) {
        triggerBtn.click();
    }
    <?php endif; ?>

    function escapeHtml(str) {
        return String(str || '').replace(/[&<>'"]/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;'}[c];
        });
    }
    function nl2brHtml(str) {
        return String(str || '').replace(/\n/g, '<br>');
    }
});
</script>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
