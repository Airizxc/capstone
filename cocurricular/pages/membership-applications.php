<?php
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();
$currentUserId = (int) getCurrentUserId();
$roleKey = getCurrentUserRoleKey();

// Authorization: Must be OSA Admin / OSA Staff / Super Admin OR an active Faculty Adviser with assigned clubs
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff', 'superadmin', 'sms_admin'], 'cocurricular')
    || in_array($roleKey, ['osa', 'staff', 'superadmin', 'sms_admin'], true);
$isFacultyUser = in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || cocurricularIsValidFacultyUser($currentUserId);

$assignedClubs = $isFacultyUser ? cocurricularGetClubsForFacultyAdviser($currentUserId) : [];
$isAssignedFacultyAdviser = !empty($assignedClubs);

if (!$isOsaAdmin && !$isAssignedFacultyAdviser) {
    http_response_code(403);
    exit('Unauthorized');
}

$pageTitle = 'Membership Applications';
$activeModule = $isOsaAdmin ? ($roleKey === 'superadmin' ? 'user-management' : 'cocurricular') : 'faculty';
$activePage = 'membership-applications';
$breadcrumbs = [
    ['label' => $isOsaAdmin ? ($roleKey === 'superadmin' ? 'User Management' : 'Co-Curricular') : 'Faculty Portal', 'url' => BASE_URL . ($isOsaAdmin ? ($roleKey === 'superadmin' ? '/modules/user-management/index.php' : '/modules/cocurricular/index.php') : '/modules/faculty/index.php')],
    ['label' => 'Membership Applications', 'url' => null],
];

$applications = cocurricularGetMembershipApplications();
if (!$isOsaAdmin) {
    // A Faculty Adviser must only see applications belonging to clubs assigned to that adviser
    $assignedClubIds = array_map('intval', array_column($assignedClubs, 'id'));
    $applications = array_values(array_filter($applications, function ($app) use ($assignedClubIds) {
        return in_array((int) $app['club_id'], $assignedClubIds, true);
    }));
}

$mainDb = db();
foreach ($applications as &$application) {
    $application['student_name'] = 'Unknown';
    $application['student_email'] = '';
    if ($mainDb) {
        $statement = $mainDb->prepare('SELECT full_name, email, student_id FROM users WHERE id = ? LIMIT 1');
        $statement->execute([(int) $application['user_id']]);
        $student = $statement->fetch();
        if ($student) {
            $application['student_name'] = $student['full_name'] ?? 'Unknown';
            $application['student_email'] = $student['email'] ?? '';
            if (empty($application['student_id']) || $application['student_id'] === 'Unknown') {
                $application['student_id'] = $student['student_id'] ?? ($application['student_id'] ?? '');
            }
        }
    }
}
unset($application);

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);

$appsTotal    = count($applications);
$appsPending  = count(array_filter($applications, static fn (array $a): bool => (string) ($a['status'] ?? '') === 'Pending'));
$appsApproved = count(array_filter($applications, static fn (array $a): bool => (string) ($a['status'] ?? '') === 'Approved'));
$appsRejected = count(array_filter($applications, static fn (array $a): bool => (string) ($a['status'] ?? '') === 'Rejected'));
?>

<div class="cc-page">
<?php cocurricularRenderSubnav('membership-applications'); ?>

<header class="cc-hero">
    <div class="cc-hero-inner">
        <div class="cc-hero-copy">
            <div class="cc-hero-eyebrow">
                <i class="fas fa-user-check"></i> Co-Curricular &middot; Screening Queue
            </div>
            <h1 class="cc-hero-title">Membership Applications</h1>
            <p class="cc-hero-subtitle">Review incoming student club registration requests, inspect statements of interest, and approve or decline memberships.</p>
        </div>
        <div class="cc-hero-actions">
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-members.php" class="cc-btn-white">
                <i class="fas fa-id-card"></i> Master Roster
            </a>
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="cc-btn-glass">
                <i class="fas fa-users"></i> Club Directory
            </a>
        </div>
    </div>
</header>

<div class="cc-kpi-grid">
    <div class="cc-kpi-card tone-primary">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Total Applications</div>
            <div class="cc-kpi-value"><?= $appsTotal ?></div>
            <div class="cc-kpi-sub">All recorded submissions</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-inbox"></i></div>
    </div>
    <div class="cc-kpi-card tone-warning">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Pending Review</div>
            <div class="cc-kpi-value"><?= $appsPending ?></div>
            <div class="cc-kpi-sub">Awaiting decision</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-hourglass-half"></i></div>
    </div>
    <div class="cc-kpi-card tone-success">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Approved</div>
            <div class="cc-kpi-value"><?= $appsApproved ?></div>
            <div class="cc-kpi-sub">Active club members</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-check-circle"></i></div>
    </div>
    <div class="cc-kpi-card tone-danger">
        <div class="cc-kpi-body">
            <div class="cc-kpi-label">Rejected</div>
            <div class="cc-kpi-value"><?= $appsRejected ?></div>
            <div class="cc-kpi-sub">Declined requests</div>
        </div>
        <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-times-circle"></i></div>
    </div>
</div>

<?php if ($applications): ?>
<section class="cc-filter-bar">
    <div class="row g-2 align-items-end">
        <div class="col-md-8">
            <label for="ccAppSearch" class="form-label">Search Applications</label>
            <div class="cc-search-group">
                <i class="fas fa-search cc-search-icon" aria-hidden="true"></i>
                <input type="search" id="ccAppSearch" class="form-control" placeholder="Search by student name, ID, email, or club name...">
            </div>
        </div>
        <div class="col-md-4">
            <label for="ccAppStatusFilter" class="form-label">Application Status</label>
            <select id="ccAppStatusFilter" class="form-select">
                <option value="">All Statuses</option>
                <option value="Pending">Pending</option>
                <option value="Approved">Approved</option>
                <option value="Rejected">Rejected</option>
            </select>
        </div>
    </div>
</section>
<?php endif; ?>

<div id="membershipAlertContainer" class="mb-3">
    <?php if (!empty($_GET['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show cc-alert" role="alert">
            <?= htmlspecialchars((string) $_GET['error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif (!empty($_GET['reviewed'])): ?>
        <div class="alert alert-success alert-dismissible fade show cc-alert" role="alert">
            Membership application has been processed successfully.
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
</div>

<section class="cc-card">
    <div class="cc-card-header">
        <div>
            <h2 class="cc-card-title"><i class="fas fa-clipboard-list text-primary"></i> Application Review Queue</h2>
            <p class="cc-card-subtitle">Select the action menu on any row to inspect full details, approve, or reject.</p>
        </div>
        <span class="cc-badge cc-badge-primary" id="applicationsCountBadge" data-cc-noun="Application">
            <?= count($applications) ?> <?= count($applications) === 1 ? 'Application' : 'Applications' ?>
        </span>
    </div>
    <div class="cc-card-body p-0">
        <?php if (!$applications): ?>
            <div class="p-4">
                <div class="cc-empty border-0" id="noApplicationsAlert">
                    <div class="cc-empty-icon"><i class="fas fa-inbox"></i></div>
                    <h3 class="cc-empty-title">No Membership Applications Found</h3>
                    <p class="cc-empty-text">There are currently no student club membership applications in the review queue.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="cc-table"
                       id="membershipApplicationsTable"
                       data-cc-paginate="1"
                       data-cc-page-size="12"
                       data-cc-search-input="#ccAppSearch"
                       data-cc-status-select="#ccAppStatusFilter"
                       data-cc-count-badge="#applicationsCountBadge">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Student ID</th>
                            <th>Club</th>
                            <th>Submitted</th>
                            <th>Status</th>
                            <th class="text-end" style="min-width: 120px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($applications as $application): ?>
                        <?php
                        $appId = (int) $application['id'];
                        $badge = $application['status'] === 'Approved' ? 'success' : ($application['status'] === 'Rejected' ? 'danger' : 'warning');
                        $submittedFormatted = !empty($application['submitted_at']) ? date('M j, Y', strtotime($application['submitted_at'])) : '—';
                        ?>
                        <tr id="applicationRow-<?= $appId ?>"
                            data-application-id="<?= $appId ?>"
                            data-student-name="<?= htmlspecialchars($application['student_name']) ?>"
                            data-student-id="<?= htmlspecialchars($application['student_id']) ?>"
                            data-student-email="<?= htmlspecialchars($application['student_email']) ?>"
                            data-club-name="<?= htmlspecialchars($application['club_name']) ?>"
                            data-submitted-at="<?= htmlspecialchars($submittedFormatted) ?>"
                            data-status="<?= htmlspecialchars($application['status']) ?>">
                            <td>
                                <strong><?= htmlspecialchars($application['student_name']) ?></strong><br>
                                <small class="text-muted"><?= htmlspecialchars($application['student_email']) ?></small>
                            </td>
                            <td><code><?= htmlspecialchars($application['student_id']) ?></code></td>
                            <td><?= htmlspecialchars($application['club_name']) ?></td>
                            <td><?= htmlspecialchars($submittedFormatted) ?></td>
                            <td class="status-cell">
                                <span class="badge rounded-pill bg-<?= $badge ?> status-badge"><?= htmlspecialchars($application['status']) ?></span>
                            </td>
                            <td class="application-actions text-end">
                                <div class="dropdown d-inline-block">
                                    <button type="button" class="btn btn-outline-primary application-action-btn js-action-btn cocurricular-icon-btn"
                                            id="actionBtn-<?= $appId ?>"
                                            data-bs-toggle="dropdown"
                                            data-bs-boundary="viewport"
                                            data-bs-auto-close="true"
                                            aria-expanded="false"
                                            aria-haspopup="true"
                                            aria-label="Application actions for <?= htmlspecialchars($application['student_name']) ?>"
                                            data-application-id="<?= $appId ?>"
                                            title="Application actions">
                                        <i class="fas fa-ellipsis-v" aria-hidden="true"></i>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-end application-action-menu"
                                         aria-labelledby="actionBtn-<?= $appId ?>"
                                         role="menu">
                                        
                                        <!-- Student summary -->
                                        <div class="application-action-header">
                                            <div class="application-action-header-title">Student summary:</div>
                                            <div class="application-summary-name text-truncate"><?= htmlspecialchars($application['student_name']) ?></div>
                                            <div class="application-summary-meta text-truncate">ID: <code><?= htmlspecialchars($application['student_id']) ?></code></div>
                                            <div class="application-summary-meta text-truncate"><?= htmlspecialchars($application['club_name']) ?></div>
                                            <div class="application-summary-meta"><?= htmlspecialchars($submittedFormatted) ?></div>
                                            <div class="application-summary-status">
                                                <span class="status-label">Status:</span>
                                                <span class="badge rounded-pill bg-<?= $badge ?> app-menu-status"><?= htmlspecialchars($application['status']) ?></span>
                                            </div>
                                        </div>

                                        <div class="application-action-divider"></div>

                                        <!-- VIEW Section -->
                                        <div class="application-action-section-label">VIEW</div>
                                        <div class="application-action-group">
                                            <button type="button" class="application-action-item action-item-view js-action-view"
                                                    role="menuitem"
                                                    data-application-id="<?= $appId ?>"
                                                    aria-label="View complete application details for <?= htmlspecialchars($application['student_name']) ?>"
                                                    title="View complete application details">
                                                <span class="action-icon"><i class="fas fa-eye"></i></span>
                                                <span class="action-label">View Details</span>
                                            </button>
                                        </div>

                                        <div class="application-action-divider"></div>

                                        <!-- Dynamic Status or Action Zone -->
                                        <div class="application-action-dynamic-zone">
                                            <?php if ($application['status'] === 'Pending'): ?>
                                                <div class="application-action-section-label">APPLICATION ACTIONS</div>
                                                <div class="application-action-group">
                                                    <button type="button" class="application-action-item action-item-accept js-action-approve"
                                                            role="menuitem"
                                                            data-application-id="<?= $appId ?>"
                                                            data-student-name="<?= htmlspecialchars($application['student_name']) ?>"
                                                            data-club-name="<?= htmlspecialchars($application['club_name']) ?>"
                                                            aria-label="Accept membership application for <?= htmlspecialchars($application['student_name']) ?>"
                                                            title="Accept membership application">
                                                        <span class="action-icon"><i class="fas fa-check"></i></span>
                                                        <span class="action-label">Accept Application</span>
                                                    </button>
                                                    <button type="button" class="application-action-item action-item-reject js-action-reject"
                                                            role="menuitem"
                                                            data-application-id="<?= $appId ?>"
                                                            data-student-name="<?= htmlspecialchars($application['student_name']) ?>"
                                                            data-club-name="<?= htmlspecialchars($application['club_name']) ?>"
                                                            aria-label="Reject membership application for <?= htmlspecialchars($application['student_name']) ?>"
                                                            title="Reject membership application">
                                                        <span class="action-icon"><i class="fas fa-times"></i></span>
                                                        <span class="action-label">Reject Application</span>
                                                    </button>
                                                </div>
                                            <?php elseif ($application['status'] === 'Approved'): ?>
                                                <div class="application-action-section-label">STATUS</div>
                                                <div class="application-status-indicator indicator-approved" role="status" aria-label="Status: Application Approved">
                                                    <span class="status-icon"><i class="fas fa-check-circle"></i></span>
                                                    <span class="status-label">Application Approved</span>
                                                </div>
                                            <?php elseif ($application['status'] === 'Rejected'): ?>
                                                <div class="application-action-section-label">STATUS</div>
                                                <div class="application-status-indicator indicator-rejected" role="status" aria-label="Status: Application Rejected">
                                                    <span class="status-icon"><i class="fas fa-times-circle"></i></span>
                                                    <span class="status-label">Application Rejected</span>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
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
</div>

<!-- Modal: View Application Details -->
<div class="modal fade application-details-modal" id="applicationDetailsModal" tabindex="-1" aria-labelledby="applicationDetailsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title h5 mb-0 fw-bold" id="applicationDetailsModalLabel">Membership Application Details</h2>
                    <p class="small text-muted mb-0" id="applicationDetailsModalSubtitle">Complete student registration details from the co-curricular database.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="applicationDetailsModalBody">
                <div class="text-center py-4">
                    <div class="spinner-border text-primary" role="status" aria-label="Loading application details"></div>
                </div>
            </div>
            <div class="modal-footer d-flex justify-content-between">
                <div id="detailsModalActionButtons" class="d-inline-flex gap-2">
                    <!-- Populated dynamically if application is pending: Approve / Reject buttons -->
                </div>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Approve Confirmation -->
<div class="modal fade" id="approveConfirmModal" tabindex="-1" aria-labelledby="approveConfirmModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="approveConfirmModalLabel">Approve Membership Application?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="approveModalAlert" class="alert d-none mb-3" role="alert"></div>
                <div class="card bg-light border-0 mb-3">
                    <div class="card-body p-3">
                        <div class="mb-2">
                            <span class="text-muted small d-block">Student:</span>
                            <strong id="approveModalStudentName" class="fs-6">—</strong>
                        </div>
                        <div class="mb-2">
                            <span class="text-muted small d-block">Student ID:</span>
                            <code id="approveModalStudentId" class="fs-6">—</code>
                        </div>
                        <div>
                            <span class="text-muted small d-block">Club:</span>
                            <strong id="approveModalClubName" class="fs-6">—</strong>
                        </div>
                    </div>
                </div>
                <p class="mb-0 text-muted">Are you sure you want to approve this membership application?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success" id="confirmApproveBtn">
                    <i class="fas fa-check-circle me-1"></i> Approve Application
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Reject Confirmation -->
<div class="modal fade" id="rejectConfirmModal" tabindex="-1" aria-labelledby="rejectConfirmModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="rejectConfirmModalLabel">Reject Membership Application?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="rejectModalAlert" class="alert d-none mb-3" role="alert"></div>
                <div class="card bg-light border-0 mb-3">
                    <div class="card-body p-3">
                        <div class="mb-2">
                            <span class="text-muted small d-block">Student:</span>
                            <strong id="rejectModalStudentName" class="fs-6">—</strong>
                        </div>
                        <div class="mb-2">
                            <span class="text-muted small d-block">Student ID:</span>
                            <code id="rejectModalStudentId" class="fs-6">—</code>
                        </div>
                        <div>
                            <span class="text-muted small d-block">Club:</span>
                            <strong id="rejectModalClubName" class="fs-6">—</strong>
                        </div>
                    </div>
                </div>
                <p class="mb-3 text-muted">Are you sure you want to reject this membership application?</p>
                <div class="mb-2">
                    <label for="rejectModalReason" class="form-label small fw-semibold">Reason for Rejection <span class="text-muted">(Optional)</span></label>
                    <textarea class="form-control" id="rejectModalReason" name="rejection_reason" rows="3" placeholder="Provide an explanation that will be visible to the student..."></textarea>
                    <div class="form-text small">This explanation will be recorded and displayed to the student on their status dashboard.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmRejectBtn">
                    <i class="fas fa-times-circle me-1"></i> Reject Application
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Application Actions (Modal alternative to dropdown) -->
<div class="modal fade" id="applicationActionsModal" tabindex="-1" aria-labelledby="applicationActionsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold" id="applicationActionsModalLabel">Application Actions</h5>
                    <p class="small text-muted mb-0">Select an action for this membership application.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="card bg-light border-0 mb-3">
                    <div class="card-body p-3">
                        <div class="row g-2 small">
                            <div class="col-sm-6">
                                <span class="text-muted d-block">Student</span>
                                <strong id="actionModalStudentName">—</strong>
                            </div>
                            <div class="col-sm-6">
                                <span class="text-muted d-block">Student ID</span>
                                <code id="actionModalStudentId">—</code>
                            </div>
                            <div class="col-12">
                                <span class="text-muted d-block">Email</span>
                                <span id="actionModalStudentEmail">—</span>
                            </div>
                            <div class="col-sm-6">
                                <span class="text-muted d-block">Club</span>
                                <strong id="actionModalClubName">—</strong>
                            </div>
                            <div class="col-sm-6">
                                <span class="text-muted d-block">Application Date</span>
                                <span id="actionModalSubmittedDate">—</span>
                            </div>
                            <div class="col-12 mt-1">
                                <span class="text-muted d-block">Current Status</span>
                                <span id="actionModalStatusBadge" class="badge rounded-pill bg-warning">Pending</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="d-grid gap-2" id="actionModalButtons">
                    <!-- Populated dynamically: View Details, Approve, Reject -->
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var csrfToken = <?= json_encode(csrfToken()) ?>;
    var processEndpoint = '<?= BASE_URL ?>/modules/cocurricular/pages/osa-process-application.php';
    var detailsEndpoint = '<?= BASE_URL ?>/modules/cocurricular/pages/osa-application-details.php';

    // Bootstrap Modals
    var detailsModalEl = document.getElementById('applicationDetailsModal');
    var approveModalEl = document.getElementById('approveConfirmModal');
    var rejectModalEl = document.getElementById('rejectConfirmModal');
    var actionModalEl = document.getElementById('applicationActionsModal');

    var detailsModal = detailsModalEl ? new bootstrap.Modal(detailsModalEl) : null;
    var approveModal = approveModalEl ? new bootstrap.Modal(approveModalEl) : null;
    var rejectModal = rejectModalEl ? new bootstrap.Modal(rejectModalEl) : null;
    var actionModal = actionModalEl ? new bootstrap.Modal(actionModalEl) : null;

    var currentTargetApp = null;

    function escapeHtml(value) {
        return String(value || '').replace(/[&<>'"]/g, function (char) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[char];
        });
    }

    function statusBadgeClass(status) {
        if (status === 'Approved') return 'bg-success';
        if (status === 'Rejected') return 'bg-danger';
        return 'bg-warning';
    }

    function showToast(type, message) {
        var container = document.getElementById('membershipAlertContainer');
        if (!container) return;
        var alertDiv = document.createElement('div');
        alertDiv.className = 'alert alert-' + type + ' alert-dismissible fade show mb-3';
        alertDiv.role = 'alert';
        alertDiv.innerHTML = escapeHtml(message) + '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
        container.prepend(alertDiv);

        setTimeout(function () {
            if (alertDiv && alertDiv.parentNode) {
                var bsAlert = bootstrap.Alert.getInstance(alertDiv) || new bootstrap.Alert(alertDiv);
                bsAlert.close();
            }
        }, 5000);
    }

    function showModalAlert(alertEl, type, message) {
        if (!alertEl) return;
        alertEl.className = 'alert alert-' + type + ' mb-3';
        alertEl.textContent = message;
        alertEl.classList.remove('d-none');
    }

    function hideModalAlert(alertEl) {
        if (!alertEl) return;
        alertEl.className = 'alert d-none mb-3';
        alertEl.textContent = '';
    }

    function getRowData(appId) {
        var row = document.getElementById('applicationRow-' + appId);
        if (!row) return null;
        return {
            id: parseInt(appId, 10),
            studentName: row.dataset.studentName || 'Student',
            studentId: row.dataset.studentId || '',
            studentEmail: row.dataset.studentEmail || '',
            clubName: row.dataset.clubName || 'Club',
            submittedAt: row.dataset.submittedAt || '',
            status: row.dataset.status || 'Pending'
        };
    }

    function updateRowStatusInDOM(appId, newStatus) {
        var row = document.getElementById('applicationRow-' + appId);
        if (!row) return;

        // 1. Update dataset
        row.dataset.status = newStatus;

        // 2. Update table row status badge
        var statusBadge = row.querySelector('.status-badge');
        if (statusBadge) {
            statusBadge.className = 'badge rounded-pill ' + statusBadgeClass(newStatus) + ' status-badge';
            statusBadge.textContent = newStatus;
        }

        // 3. Update dropdown menu inside the row
        var menuStatusBadge = row.querySelector('.app-menu-status');
        if (menuStatusBadge) {
            menuStatusBadge.className = 'badge rounded-pill ' + statusBadgeClass(newStatus) + ' app-menu-status';
            menuStatusBadge.textContent = newStatus;
        }

        // 4. Update dynamic action / status zone inside the dropdown menu
        var dynamicZone = row.querySelector('.application-action-dynamic-zone');
        if (dynamicZone) {
            if (newStatus === 'Approved') {
                dynamicZone.innerHTML =
                    '<div class="application-action-section-label">STATUS</div>' +
                    '<div class="application-status-indicator indicator-approved" role="status" aria-label="Status: Application Approved">' +
                    '    <span class="status-icon"><i class="fas fa-check-circle"></i></span>' +
                    '    <span class="status-label">Application Approved</span>' +
                    '</div>';
            } else if (newStatus === 'Rejected') {
                dynamicZone.innerHTML =
                    '<div class="application-action-section-label">STATUS</div>' +
                    '<div class="application-status-indicator indicator-rejected" role="status" aria-label="Status: Application Rejected">' +
                    '    <span class="status-icon"><i class="fas fa-times-circle"></i></span>' +
                    '    <span class="status-label">Application Rejected</span>' +
                    '</div>';
            }
        }
    }

    // Open View Details Modal
    function openDetailsModal(appId) {
        var app = getRowData(appId);
        if (!app) return;
        currentTargetApp = app;

        var modalBody = document.getElementById('applicationDetailsModalBody');
        var actionBtnsContainer = document.getElementById('detailsModalActionButtons');
        if (modalBody) {
            modalBody.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-primary" role="status" aria-label="Loading application details"></div></div>';
        }
        if (actionBtnsContainer) {
            actionBtnsContainer.innerHTML = '';
        }

        if (detailsModal) {
            detailsModal.show();
        }

        var formData = new URLSearchParams();
        formData.append('application_id', appId);

        fetch(detailsEndpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin',
            body: formData.toString()
        })
        .then(function (res) {
            return res.json().then(function (data) {
                return { ok: res.ok, data: data };
            });
        })
        .then(function (result) {
            if (!result.ok || !result.data.success) {
                throw new Error((result.data && result.data.message) ? result.data.message : 'Unable to load application details.');
            }
            var data = result.data.application;
            var reviewed = data.reviewed_at ? data.reviewed_at : 'Not reviewed';
            var reviewer = data.reviewer ? '<div class="mb-2"><strong>Reviewer:</strong> ' + escapeHtml(data.reviewer) + '</div>' : '';
            var rejectionReasonHtml = data.rejection_reason ? '<div class="mb-2 text-danger"><strong>Rejection Reason:</strong> ' + escapeHtml(data.rejection_reason) + '</div>' : '';

            if (modalBody) {
                modalBody.innerHTML =
                    '<div class="row g-3">' +
                    '<div class="col-md-6">' +
                    '<h3 class="h6 fw-bold text-uppercase text-muted border-bottom pb-2">Student Information</h3>' +
                    '<div class="mb-2"><strong>Student Name:</strong> ' + escapeHtml(data.student_name) + '</div>' +
                    '<div class="mb-2"><strong>Student ID:</strong> <code>' + escapeHtml(data.student_id) + '</code></div>' +
                    '<div class="mb-2"><strong>Email:</strong> ' + escapeHtml(data.student_email) + '</div>' +
                    '</div>' +
                    '<div class="col-md-6">' +
                    '<h3 class="h6 fw-bold text-uppercase text-muted border-bottom pb-2">Club Information</h3>' +
                    '<div class="mb-2"><strong>Club:</strong> ' + escapeHtml(data.club_name) + '</div>' +
                    '<div class="mb-2"><strong>Category:</strong> ' + escapeHtml(data.category || 'N/A') + '</div>' +
                    '<div class="mb-2"><strong>Adviser:</strong> ' + escapeHtml(data.adviser || 'N/A') + '</div>' +
                    '<div class="mb-2"><strong>Adviser Email:</strong> ' + escapeHtml(data.adviser_email || 'N/A') + '</div>' +
                    '</div>' +
                    '<div class="col-12"><hr class="my-2">' +
                    '<h3 class="h6 fw-bold text-uppercase text-muted border-bottom pb-2">Application Information</h3>' +
                    '<div class="mb-2"><strong>Submitted Date:</strong> ' + escapeHtml(data.submitted_at) + '</div>' +
                    '<div class="mb-2"><strong>Reason for Joining:</strong><br><div class="p-2 bg-light rounded mt-1">' + escapeHtml(data.reason_for_joining || 'None provided') + '</div></div>' +
                    '<div class="mb-2"><strong>Areas of Interest:</strong><br><div class="p-2 bg-light rounded mt-1">' + escapeHtml(data.areas_of_interest || 'None specified') + '</div></div>' +
                    '<div class="mb-2"><strong>Preferred Participation:</strong> ' + escapeHtml(data.preferred_participation || 'General Member') + '</div>' +
                    '<div class="mb-2"><strong>Agreement:</strong> ' + (data.agreement ? '<span class="text-success"><i class="fas fa-check-circle me-1"></i> Agreed</span>' : '<span class="text-danger"><i class="fas fa-times-circle me-1"></i> Not agreed</span>') + '</div>' +
                    '</div>' +
                    '<div class="col-12"><hr class="my-2">' +
                    '<h3 class="h6 fw-bold text-uppercase text-muted border-bottom pb-2">Review Information</h3>' +
                    '<div class="mb-2"><strong>Current Status:</strong> <span class="badge rounded-pill ' + statusBadgeClass(data.status) + '">' + escapeHtml(data.status) + '</span></div>' +
                    '<div class="mb-2"><strong>Reviewed Date:</strong> ' + escapeHtml(reviewed) + '</div>' +
                    reviewer + rejectionReasonHtml +
                    '</div></div>';
            }

            // If still pending, add quick action buttons in modal footer
            if (actionBtnsContainer) {
                if (data.status === 'Pending') {
                    actionBtnsContainer.innerHTML =
                        '<button type="button" class="btn btn-success btn-sm js-modal-approve-btn">' +
                        '<i class="fas fa-check-circle me-1"></i> Approve Application' +
                        '</button>' +
                        '<button type="button" class="btn btn-danger btn-sm js-modal-reject-btn">' +
                        '<i class="fas fa-times-circle me-1"></i> Reject Application' +
                        '</button>';

                    var modalApproveBtn = actionBtnsContainer.querySelector('.js-modal-approve-btn');
                    var modalRejectBtn = actionBtnsContainer.querySelector('.js-modal-reject-btn');

                    if (modalApproveBtn) {
                        modalApproveBtn.addEventListener('click', function () {
                            if (detailsModal) detailsModal.hide();
                            setTimeout(function () { openApproveModal(appId); }, 250);
                        });
                    }
                    if (modalRejectBtn) {
                        modalRejectBtn.addEventListener('click', function () {
                            if (detailsModal) detailsModal.hide();
                            setTimeout(function () { openRejectModal(appId); }, 250);
                        });
                    }
                } else if (data.status === 'Approved') {
                    actionBtnsContainer.innerHTML = '<span class="text-muted small align-self-center"><i class="fas fa-check-circle text-success me-1"></i> Application already approved</span>';
                } else if (data.status === 'Rejected') {
                    actionBtnsContainer.innerHTML = '<span class="text-muted small align-self-center"><i class="fas fa-times-circle text-danger me-1"></i> Application rejected</span>';
                }
            }
        })
        .catch(function (err) {
            if (modalBody) {
                modalBody.innerHTML = '<div class="alert alert-danger mb-0">' + escapeHtml(err.message || 'Unable to load application details.') + '</div>';
            }
        });
    }

    // Open Approve Confirmation Modal
    function openApproveModal(appId) {
        var app = getRowData(appId);
        if (!app) return;
        currentTargetApp = app;

        hideModalAlert(document.getElementById('approveModalAlert'));
        var nameEl = document.getElementById('approveModalStudentName');
        var idEl = document.getElementById('approveModalStudentId');
        var clubEl = document.getElementById('approveModalClubName');
        var confirmBtn = document.getElementById('confirmApproveBtn');

        if (nameEl) nameEl.textContent = app.studentName;
        if (idEl) idEl.textContent = app.studentId;
        if (clubEl) clubEl.textContent = app.clubName;
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.innerHTML = '<i class="fas fa-check-circle me-1"></i> Approve Application';
        }

        if (approveModal) {
            approveModal.show();
        }
    }

    // Open Reject Confirmation Modal
    function openRejectModal(appId) {
        var app = getRowData(appId);
        if (!app) return;
        currentTargetApp = app;

        hideModalAlert(document.getElementById('rejectModalAlert'));
        var nameEl = document.getElementById('rejectModalStudentName');
        var idEl = document.getElementById('rejectModalStudentId');
        var clubEl = document.getElementById('rejectModalClubName');
        var reasonInput = document.getElementById('rejectModalReason');
        var confirmBtn = document.getElementById('confirmRejectBtn');

        if (nameEl) nameEl.textContent = app.studentName;
        if (idEl) idEl.textContent = app.studentId;
        if (clubEl) clubEl.textContent = app.clubName;
        if (reasonInput) reasonInput.value = '';
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.innerHTML = '<i class="fas fa-times-circle me-1"></i> Reject Application';
        }

        if (rejectModal) {
            rejectModal.show();
        }
    }

    // Open Application Actions Modal (if invoked as modal)
    function openActionsModal(appId) {
        var app = getRowData(appId);
        if (!app) return;
        currentTargetApp = app;

        var nameEl = document.getElementById('actionModalStudentName');
        var idEl = document.getElementById('actionModalStudentId');
        var emailEl = document.getElementById('actionModalStudentEmail');
        var clubEl = document.getElementById('actionModalClubName');
        var dateEl = document.getElementById('actionModalSubmittedDate');
        var badgeEl = document.getElementById('actionModalStatusBadge');
        var btnsContainer = document.getElementById('actionModalButtons');

        if (nameEl) nameEl.textContent = app.studentName;
        if (idEl) idEl.textContent = app.studentId;
        if (emailEl) emailEl.textContent = app.studentEmail;
        if (clubEl) clubEl.textContent = app.clubName;
        if (dateEl) dateEl.textContent = app.submittedAt;
        if (badgeEl) {
            badgeEl.className = 'badge rounded-pill ' + statusBadgeClass(app.status);
            badgeEl.textContent = app.status;
        }

        if (btnsContainer) {
            var html = '<button type="button" class="btn btn-outline-primary w-100 js-action-modal-view"><i class="fas fa-eye me-2"></i> View Details</button>';
            if (app.status === 'Pending') {
                html += '<button type="button" class="btn btn-success w-100 js-action-modal-approve"><i class="fas fa-check-circle me-2"></i> Approve Application</button>';
                html += '<button type="button" class="btn btn-outline-danger w-100 js-action-modal-reject"><i class="fas fa-times-circle me-2"></i> Reject Application</button>';
            } else if (app.status === 'Approved') {
                html += '<button type="button" class="btn btn-secondary w-100" disabled><i class="fas fa-check-circle me-1"></i> Application already approved</button>';
            } else if (app.status === 'Rejected') {
                html += '<button type="button" class="btn btn-secondary w-100" disabled><i class="fas fa-times-circle me-1"></i> Application rejected</button>';
            }
            btnsContainer.innerHTML = html;

            var viewBtn = btnsContainer.querySelector('.js-action-modal-view');
            var approveBtn = btnsContainer.querySelector('.js-action-modal-approve');
            var rejectBtn = btnsContainer.querySelector('.js-action-modal-reject');

            if (viewBtn) {
                viewBtn.addEventListener('click', function () {
                    if (actionModal) actionModal.hide();
                    setTimeout(function () { openDetailsModal(appId); }, 250);
                });
            }
            if (approveBtn) {
                approveBtn.addEventListener('click', function () {
                    if (actionModal) actionModal.hide();
                    setTimeout(function () { openApproveModal(appId); }, 250);
                });
            }
            if (rejectBtn) {
                rejectBtn.addEventListener('click', function () {
                    if (actionModal) actionModal.hide();
                    setTimeout(function () { openRejectModal(appId); }, 250);
                });
            }
        }

        if (actionModal) {
            actionModal.show();
        }
    }

    // Wire table event listeners with event delegation
    document.addEventListener('click', function (e) {
        // View Details button in dropdown
        var viewBtn = e.target.closest('.js-action-view');
        if (viewBtn) {
            e.preventDefault();
            var appId = viewBtn.getAttribute('data-application-id');
            openDetailsModal(appId);
            return;
        }

        // Approve button in dropdown
        var approveBtn = e.target.closest('.js-action-approve');
        if (approveBtn) {
            e.preventDefault();
            var appId = approveBtn.getAttribute('data-application-id');
            openApproveModal(appId);
            return;
        }

        // Reject button in dropdown
        var rejectBtn = e.target.closest('.js-action-reject');
        if (rejectBtn) {
            e.preventDefault();
            var appId = rejectBtn.getAttribute('data-application-id');
            openRejectModal(appId);
            return;
        }
    });

    // Handle Confirm Approve Submission
    var confirmApproveBtn = document.getElementById('confirmApproveBtn');
    if (confirmApproveBtn) {
        confirmApproveBtn.addEventListener('click', function () {
            if (!currentTargetApp || !currentTargetApp.id) return;
            var appId = currentTargetApp.id;
            var studentName = currentTargetApp.studentName;
            var alertEl = document.getElementById('approveModalAlert');

            // Double submission protection
            confirmApproveBtn.disabled = true;
            confirmApproveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Processing...';

            var params = new URLSearchParams();
            params.append('action', 'approve');
            params.append('application_id', String(appId));
            params.append('csrf_token', csrfToken);

            fetch(processEndpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                credentials: 'same-origin',
                body: params.toString()
            })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, status: res.status, data: data };
                });
            })
            .then(function (result) {
                if (result.ok && result.data && result.data.success) {
                    if (approveModal) approveModal.hide();
                    updateRowStatusInDOM(appId, 'Approved');
                    showToast('success', 'Membership application approved successfully.');
                } else {
                    var errorMsg = (result.data && result.data.message) ? result.data.message : 'Unable to approve application.';
                    showModalAlert(alertEl, 'danger', errorMsg);
                }
            })
            .catch(function () {
                showModalAlert(alertEl, 'danger', 'A network error occurred. Please try again.');
            })
            .finally(function () {
                confirmApproveBtn.disabled = false;
                confirmApproveBtn.innerHTML = '<i class="fas fa-check-circle me-1"></i> Approve Application';
            });
        });
    }

    // Handle Confirm Reject Submission
    var confirmRejectBtn = document.getElementById('confirmRejectBtn');
    if (confirmRejectBtn) {
        confirmRejectBtn.addEventListener('click', function () {
            if (!currentTargetApp || !currentTargetApp.id) return;
            var appId = currentTargetApp.id;
            var studentName = currentTargetApp.studentName;
            var reasonInput = document.getElementById('rejectModalReason');
            var reason = reasonInput ? reasonInput.value.trim() : '';
            var alertEl = document.getElementById('rejectModalAlert');

            // Double submission protection
            confirmRejectBtn.disabled = true;
            confirmRejectBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Processing...';

            var params = new URLSearchParams();
            params.append('action', 'reject');
            params.append('application_id', String(appId));
            params.append('rejection_reason', reason);
            params.append('csrf_token', csrfToken);

            fetch(processEndpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                credentials: 'same-origin',
                body: params.toString()
            })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, status: res.status, data: data };
                });
            })
            .then(function (result) {
                if (result.ok && result.data && result.data.success) {
                    if (rejectModal) rejectModal.hide();
                    updateRowStatusInDOM(appId, 'Rejected');
                    showToast('success', 'Membership application rejected.');
                } else {
                    var errorMsg = (result.data && result.data.message) ? result.data.message : 'Unable to reject application.';
                    showModalAlert(alertEl, 'danger', errorMsg);
                }
            })
            .catch(function () {
                showModalAlert(alertEl, 'danger', 'A network error occurred. Please try again.');
            })
            .finally(function () {
                confirmRejectBtn.disabled = false;
                confirmRejectBtn.innerHTML = '<i class="fas fa-times-circle me-1"></i> Reject Application';
            });
        });
    }

    // Expose helpers on window for automated testing or programmatic interaction
    window.cocurricularOpenDetailsModal = openDetailsModal;
    window.cocurricularOpenApproveModal = openApproveModal;
    window.cocurricularOpenRejectModal = openRejectModal;
    window.cocurricularOpenActionsModal = openActionsModal;
});
</script>
<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
