<?php
/**
 * SMS 2 - Club Officer Elections
 * Module: Co-Curricular (Task A — Submodule #3)
 *
 * Role-based election management & voting hub:
 *  - OSA / Superadmin : Institution-wide club election management & oversight
 *  - Faculty Adviser  : Club-scoped election setup, candidate review, tallying & finalization
 *  - Student Member   : Candidacy filing (Nomination), one-vote-per-position Ballot (Open), Results (Finalized)
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();

$currentUserId = (int) getCurrentUserId();
$roleKey = getCurrentUserRoleKey();
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff', 'superadmin'], 'cocurricular');
$isAcadOfficer = !$isOsaAdmin && smsRoleAllowedForModule(['acad_officer'], 'cocurricular');
$isStudentUser = ($roleKey === 'student');
$isFacultyUser = !$isOsaAdmin && !$isAcadOfficer && !$isStudentUser && (
    in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || (function_exists('cocurricularIsValidFacultyUser') && cocurricularIsValidFacultyUser($currentUserId))
);
$isManager = $isOsaAdmin || $isFacultyUser;

if (!$isManager && !$isAcadOfficer && !$isStudentUser) {
    http_response_code(403);
    exit('Unauthorized: You do not have access to Club Officer Elections.');
}

// Resolve accessible clubs per role
$manageableClubs = [];
$auditClubs = [];
$studentApprovedClubs = [];
$studentApprovedClubIds = [];

if ($isOsaAdmin) {
    $manageableClubs = cocurricularFetchClubs();
} elseif ($isAcadOfficer) {
    $auditClubs = cocurricularFetchClubs();
} elseif ($isFacultyUser) {
    $manageableClubs = cocurricularGetClubsForFacultyAdviser($currentUserId);
} elseif ($isStudentUser) {
    $memberships = cocurricularFetchStudentMemberships($currentUserId);
    foreach ($memberships as $m) {
        if ((string) ($m['status'] ?? '') === 'Approved') {
            $cid = (int) $m['club_id'];
            $studentApprovedClubIds[$cid] = true;
            $studentApprovedClubs[$cid] = [
                'id'        => $cid,
                'club_name' => (string) ($m['club_name'] ?? 'Club'),
                'category'  => (string) ($m['category'] ?? ''),
            ];
        }
    }
}

$filterClubId = (int) ($_GET['club_id'] ?? 0);
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$selectedElectionId = (int) ($_GET['election_id'] ?? 0);

// Strict club filter authorization for Faculty & Students
if ($filterClubId > 0) {
    if ($isFacultyUser && !cocurricularIsFacultyAdviserOfClub($currentUserId, $filterClubId)) {
        http_response_code(403);
        exit('Unauthorized: You can only view or manage elections for your assigned club.');
    }
    if ($isStudentUser && !isset($studentApprovedClubIds[$filterClubId])) {
        http_response_code(403);
        exit('Unauthorized: You must be an approved member of this club to access its elections.');
    }
}

$notice = '';
$noticeType = 'success';
if (!empty($_SESSION['cocurricular_election_flash'])) {
    $notice = (string) ($_SESSION['cocurricular_election_flash']['message'] ?? '');
    $noticeType = (string) ($_SESSION['cocurricular_election_flash']['type'] ?? 'success');
    unset($_SESSION['cocurricular_election_flash']);
}

// Helper for PRG redirect
$redirectWithFlash = static function (string $message, string $type, int $electionId = 0, int $clubId = 0): void {
    $_SESSION['cocurricular_election_flash'] = [
        'message' => $message,
        'type'    => $type,
    ];
    $params = [];
    if ($electionId > 0) {
        $params['election_id'] = $electionId;
    } elseif ($clubId > 0) {
        $params['club_id'] = $clubId;
    }
    $query = !empty($params) ? ('?' . http_build_query($params)) : '';
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/club-officer-elections.php' . $query, true, 303);
    exit;
};

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isAcadOfficer) {
        http_response_code(403);
        exit('Unauthorized: Academic Officers have read-only compliance audit access to Club Officer Elections.');
    }
    requireCsrf($_POST['csrf_token'] ?? null);
    $action = trim((string) ($_POST['action'] ?? ''));
    $postElectionId = (int) ($_POST['election_id'] ?? $selectedElectionId);
    $postClubId = (int) ($_POST['club_id'] ?? $filterClubId);

    if ($action === 'create_election') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularCreateElection([
            'club_id'             => $postClubId,
            'title'               => (string) ($_POST['title'] ?? ''),
            'school_year'         => (string) ($_POST['school_year'] ?? ''),
            'description'         => (string) ($_POST['description'] ?? ''),
            'nomination_start_at' => (string) ($_POST['nomination_start_at'] ?? ''),
            'nomination_end_at'   => (string) ($_POST['nomination_end_at'] ?? ''),
            'voting_start_at'     => (string) ($_POST['voting_start_at'] ?? ''),
            'voting_end_at'       => (string) ($_POST['voting_end_at'] ?? ''),
            'status'              => (string) ($_POST['initial_status'] ?? 'Draft'),
            'positions'           => (string) ($_POST['positions'] ?? ''),
        ], $currentUserId, $isOsaAdmin);

        if ($res['success']) {
            $redirectWithFlash($res['message'], 'success', (int) ($res['election_id'] ?? 0), $postClubId);
        }
        $notice = (string) $res['message'];
        $noticeType = 'danger';
    } elseif ($action === 'add_position') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularAddElectionPosition(
            $postElectionId,
            (string) ($_POST['position_name'] ?? ''),
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    } elseif ($action === 'delete_position') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularDeleteElectionPosition(
            (int) ($_POST['position_id'] ?? 0),
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    } elseif ($action === 'admin_nominate') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularSubmitCandidacy(
            $postElectionId,
            (int) ($_POST['position_id'] ?? 0),
            (int) ($_POST['student_user_id'] ?? 0),
            (string) ($_POST['manifesto'] ?? ''),
            true,
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    } elseif ($action === 'review_candidate') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularReviewCandidate(
            (int) ($_POST['candidate_id'] ?? 0),
            (string) ($_POST['decision'] ?? ''),
            (string) ($_POST['review_remarks'] ?? ''),
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    } elseif ($action === 'update_status') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularUpdateElectionStatus(
            $postElectionId,
            (string) ($_POST['new_status'] ?? ''),
            $currentUserId,
            $isOsaAdmin
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    } elseif ($action === 'finalize_election') {
        if (!$isManager) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $rawTieBreakers = isset($_POST['tie_breaker']) && is_array($_POST['tie_breaker']) ? $_POST['tie_breaker'] : [];
        $tieBreakers = [];
        foreach ($rawTieBreakers as $posId => $candId) {
            $tieBreakers[(int) $posId] = (int) $candId;
        }
        $res = cocurricularFinalizeElection($postElectionId, $currentUserId, $isOsaAdmin, $tieBreakers);
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    } elseif ($action === 'file_candidacy') {
        if (!$isStudentUser) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $res = cocurricularSubmitCandidacy(
            $postElectionId,
            (int) ($_POST['position_id'] ?? 0),
            $currentUserId,
            (string) ($_POST['manifesto'] ?? ''),
            false
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    } elseif ($action === 'cast_ballot') {
        if (!$isStudentUser) {
            http_response_code(403);
            exit('Unauthorized');
        }
        $rawVotes = isset($_POST['vote']) && is_array($_POST['vote']) ? $_POST['vote'] : [];
        $votesMap = [];
        foreach ($rawVotes as $posId => $candId) {
            $votesMap[(int) $posId] = (int) $candId;
        }
        $res = cocurricularCastElectionBallot($postElectionId, $currentUserId, $votesMap);
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $postElectionId);
    }
}

// Fetch elections list for current user scope
$electionsList = cocurricularFetchElectionsForScope(
    $filterClubId > 0 ? $filterClubId : null,
    $isFacultyUser ? $currentUserId : null,
    $isStudentUser ? $currentUserId : null,
    $filterStatus
);
if ($isAcadOfficer) {
    $electionsList = array_values(array_filter(
        $electionsList,
        static fn (array $e): bool => (string) ($e['status'] ?? '') !== 'Draft'
    ));
}

// Load selected election details (with strict authorization check)
$selectedDetails = null;
$approvedClubMembersForNomination = [];
if ($selectedElectionId > 0) {
    $selectedDetails = cocurricularGetElectionDetails($selectedElectionId, $currentUserId);
    if (!$selectedDetails) {
        http_response_code(404);
        exit('Election not found.');
    }

    $selElection = $selectedDetails['election'];
    $selClubId = (int) $selElection['club_id'];

    if ($isFacultyUser && !cocurricularIsFacultyAdviserOfClub($currentUserId, $selClubId)) {
        http_response_code(403);
        exit('Unauthorized: You are not assigned to this club.');
    }
    if ($isAcadOfficer && (string) $selElection['status'] === 'Draft') {
        http_response_code(403);
        exit('Unauthorized: Draft elections are not yet published for compliance oversight.');
    }
    if ($isStudentUser) {
        if (!isset($studentApprovedClubIds[$selClubId]) || (string) $selElection['status'] === 'Draft') {
            http_response_code(403);
            exit('Unauthorized: You do not have access to this election.');
        }
    }

    if ($isManager && in_array((string) $selElection['status'], ['Draft', 'Nomination'], true)) {
        $approvedClubMembersForNomination = cocurricularGetClubApprovedMembersEnriched($selClubId);
    }
}

// Page layout & sidebar metadata per role
$pageTitle = 'Club Officer Elections';
$isStudentPortalView = $isStudentUser;
if ($isStudentUser) {
    $activeModule = 'student_portal';
    $activePage = 'club-officer-elections';
    $breadcrumbs = [
        ['label' => 'Student Portal', 'url' => BASE_URL . '/modules/student-portal/pages/dashboard.php'],
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/pages/club-directory.php'],
        ['label' => 'Club Officer Elections', 'url' => $selectedDetails ? (BASE_URL . '/modules/cocurricular/pages/club-officer-elections.php') : null],
    ];
} elseif ($isFacultyUser) {
    $activeModule = 'faculty';
    $activePage = 'club-officer-elections';
    $breadcrumbs = [
        ['label' => 'Faculty Portal', 'url' => BASE_URL . '/modules/faculty/index.php'],
        ['label' => 'Assigned Club', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php'],
        ['label' => 'Club Officer Elections', 'url' => $selectedDetails ? (BASE_URL . '/modules/cocurricular/pages/club-officer-elections.php') : null],
    ];
} else {
    $activeModule = 'cocurricular';
    $activePage = 'club-officer-elections';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Club Officer Elections', 'url' => $selectedDetails ? (BASE_URL . '/modules/cocurricular/pages/club-officer-elections.php') : null],
    ];
}
if ($selectedDetails) {
    $breadcrumbs[] = ['label' => (string) $selectedDetails['election']['title'], 'url' => null];
}

// Status badge helper
$electionBadgeClass = static function (string $status): string {
    return match ($status) {
        'Draft'      => 'bg-secondary',
        'Nomination' => 'bg-info text-dark',
        'Open'       => 'bg-success',
        'Closed'     => 'bg-warning text-dark',
        'Finalized'  => 'bg-primary',
        default      => 'bg-secondary',
    };
};

// Summary counters for overview
$statTotal = count($electionsList);
$statOpen = count(array_filter($electionsList, static fn (array $e): bool => (string) $e['status'] === 'Open'));
$statNomination = count(array_filter($electionsList, static fn (array $e): bool => (string) $e['status'] === 'Nomination'));
$statFinalized = count(array_filter($electionsList, static fn (array $e): bool => (string) $e['status'] === 'Finalized'));

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);
?>

<div class="cc-page">
    <?php cocurricularRenderSubnav('club-officer-elections'); ?>

    <!-- Top Academic Hero -->
    <header class="cc-hero">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-vote-yea"></i> Co-Curricular &middot; Democratic Governance
                </div>
                <h1 class="cc-hero-title">Club Officer Elections</h1>
                <p class="cc-hero-subtitle">
                    <?php if ($isOsaAdmin): ?>
                        Manage student organization elections, candidate approvals, live voting tallies, and official officer rosters across all clubs.
                    <?php elseif ($isAcadOfficer): ?>
                        Read-only governance compliance audit of published club officer elections, voter turnout, and certified officer rosters across all clubs.
                    <?php elseif ($isFacultyUser): ?>
                        Configure elections, verify student nominees, monitor turnout, and finalize officers for your assigned club(s).
                    <?php else: ?>
                        File your candidacy during nomination periods, cast your official ballot when voting opens, and view certified club officers.
                    <?php endif; ?>
                </p>
            </div>
            <div class="cc-hero-actions">
                <?php if ($selectedDetails): ?>
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-officer-elections.php<?= $filterClubId > 0 ? '?club_id=' . $filterClubId : '' ?>"
                       class="cc-btn-white">
                        <i class="fas fa-arrow-left"></i> All Elections
                    </a>
                <?php endif; ?>
                <?php if ($isManager && !empty($manageableClubs)): ?>
                    <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#createElectionModal">
                        <i class="fas fa-plus-circle"></i> New Election
                    </button>
                <?php endif; ?>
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

    <?php if (!$selectedDetails): ?>
        <!-- ================================================================ -->
        <!-- OVERVIEW LIST VIEW                                               -->
        <!-- ================================================================ -->
        <div class="cc-kpi-grid">
            <div class="cc-kpi-card tone-primary">
                <div class="cc-kpi-body">
                    <div class="cc-kpi-label">Total Elections</div>
                    <div class="cc-kpi-value"><?= $statTotal ?></div>
                    <div class="cc-kpi-sub">Accessible election cycles</div>
                </div>
                <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-landmark"></i></div>
            </div>
            <div class="cc-kpi-card tone-success">
                <div class="cc-kpi-body">
                    <div class="cc-kpi-label">Voting Open</div>
                    <div class="cc-kpi-value"><?= $statOpen ?></div>
                    <div class="cc-kpi-sub">Active electronic ballots</div>
                </div>
                <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-vote-yea"></i></div>
            </div>
            <div class="cc-kpi-card tone-info">
                <div class="cc-kpi-body">
                    <div class="cc-kpi-label">Open for Nomination</div>
                    <div class="cc-kpi-value"><?= $statNomination ?></div>
                    <div class="cc-kpi-sub">Accepting candidacies</div>
                </div>
                <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-file-signature"></i></div>
            </div>
            <div class="cc-kpi-card tone-gold">
                <div class="cc-kpi-body">
                    <div class="cc-kpi-label">Finalized</div>
                    <div class="cc-kpi-value"><?= $statFinalized ?></div>
                    <div class="cc-kpi-sub">Certified officer rosters</div>
                </div>
                <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-award"></i></div>
            </div>
        </div>

        <!-- Filters -->
        <form method="GET" action="" class="cc-filter-bar">
            <div class="row g-2 align-items-end">
                <div class="col-md-5">
                    <label for="filterClub" class="form-label">Filter by Club</label>
                    <select id="filterClub" name="club_id" class="form-select">
                        <option value="0">All Accessible Clubs</option>
                        <?php
                        $clubOptions = $isManager ? $manageableClubs : ($isAcadOfficer ? $auditClubs : array_values($studentApprovedClubs));
                        foreach ($clubOptions as $cOpt):
                        ?>
                            <option value="<?= (int) $cOpt['id'] ?>" <?= $filterClubId === (int) $cOpt['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string) $cOpt['club_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label for="filterStatus" class="form-label">Election Stage</label>
                    <select id="filterStatus" name="status" class="form-select">
                        <option value="">All Stages</option>
                        <?php
                        $statusChoices = $isStudentUser
                            ? ['Nomination', 'Open', 'Closed', 'Finalized']
                            : ['Draft', 'Nomination', 'Open', 'Closed', 'Finalized'];
                        foreach ($statusChoices as $st):
                        ?>
                            <option value="<?= $st ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm flex-grow-1" style="min-height:38px;">
                        <i class="fas fa-filter me-1"></i> Apply Filters
                    </button>
                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-officer-elections.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center" style="min-height:38px;">
                        Reset
                    </a>
                </div>
            </div>
        </form>

        <!-- Empty States -->
        <?php if ($isStudentUser && empty($studentApprovedClubs)): ?>
            <div class="cc-empty">
                <div class="cc-empty-icon"><i class="fas fa-users-slash"></i></div>
                <h2 class="cc-empty-title">No Approved Club Memberships Yet</h2>
                <p class="cc-empty-text">You must be an approved member of a club to participate in officer nominations and elections.</p>
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="btn btn-primary btn-sm px-4">
                    <i class="fas fa-compass me-1"></i> Browse Club Directory
                </a>
            </div>
        <?php elseif ($isFacultyUser && empty($manageableClubs)): ?>
            <div class="cc-empty">
                <div class="cc-empty-icon"><i class="fas fa-user-tie"></i></div>
                <h2 class="cc-empty-title">No Assigned Club Found</h2>
                <p class="cc-empty-text mb-0">You have not been assigned as a Faculty Adviser to any student club yet. Please contact the Administrator.</p>
            </div>
        <?php elseif (empty($electionsList)): ?>
            <div class="cc-empty">
                <div class="cc-empty-icon"><i class="fas fa-vote-yea"></i></div>
                <h2 class="cc-empty-title">No Elections Found</h2>
                <p class="cc-empty-text">
                    <?= $isManager ? 'Create your first club officer election to start nominations and voting.' : 'There are currently no active or past elections for your approved clubs.' ?>
                </p>
                <?php if ($isManager && !empty($manageableClubs)): ?>
                    <button type="button" class="btn btn-primary btn-sm px-4" data-bs-toggle="modal" data-bs-target="#createElectionModal">
                        <i class="fas fa-plus-circle me-1"></i> Create Election
                    </button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <!-- Election Cards Grid -->
            <div class="row g-3">
                <?php foreach ($electionsList as $el): ?>
                    <?php
                    $elId = (int) $el['id'];
                    $elStatus = (string) $el['status'];
                    $eligibleCount = (int) ($el['eligible_voters_count'] ?? 0);
                    $votedCount = (int) ($el['unique_voters_count'] ?? 0);
                    $pct = $eligibleCount > 0 ? round(($votedCount / $eligibleCount) * 100, 1) : 0.0;
                    $ccElBadge = match ($elStatus) {
                        'Open'       => 'cc-badge-success',
                        'Nomination' => 'cc-badge-info',
                        'Closed'     => 'cc-badge-warning',
                        'Finalized'  => 'cc-badge-primary',
                        default      => 'cc-badge-neutral',
                    };
                    ?>
                    <div class="col-md-6 col-lg-4">
                        <div class="cc-card cc-card-interactive h-100 d-flex flex-column">
                            <div class="cc-card-body d-flex flex-column flex-grow-1">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                    <span class="cc-badge cc-badge-dot <?= $ccElBadge ?>"><?= htmlspecialchars($elStatus) ?></span>
                                    <span class="cc-badge cc-badge-neutral">S.Y. <?= htmlspecialchars((string) $el['school_year']) ?></span>
                                </div>
                                <h2 class="h6 fw-bold mb-1" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $el['title']) ?></h2>
                                <div class="small text-primary fw-semibold mb-2">
                                    <i class="fas fa-users me-1"></i><?= htmlspecialchars((string) $el['club_name']) ?>
                                </div>
                                <?php if (!empty($el['description'])): ?>
                                    <p class="small text-muted mb-3"><?= htmlspecialchars(mb_strimwidth((string) $el['description'], 0, 110, '...')) ?></p>
                                <?php endif; ?>

                                <div class="row g-2 text-center mb-3 mt-auto">
                                    <div class="col-4">
                                        <div class="cc-meta-item p-2">
                                            <div class="fw-bold small" style="color:var(--cc-heading);"><?= (int) $el['position_count'] ?></div>
                                            <div class="cc-meta-item-label mb-0" style="font-size:0.62rem;">Positions</div>
                                        </div>
                                    </div>
                                    <div class="col-4">
                                        <div class="cc-meta-item p-2">
                                            <div class="fw-bold small" style="color:var(--cc-heading);"><?= (int) $el['approved_candidate_count'] ?></div>
                                            <div class="cc-meta-item-label mb-0" style="font-size:0.62rem;">Candidates</div>
                                        </div>
                                    </div>
                                    <div class="col-4">
                                        <div class="cc-meta-item p-2">
                                            <div class="fw-bold small" style="color:var(--cc-heading);"><?= $votedCount ?>/<?= $eligibleCount ?></div>
                                            <div class="cc-meta-item-label mb-0" style="font-size:0.62rem;"><?= $pct ?>% Voted</div>
                                        </div>
                                    </div>
                                </div>

                                <?php if ($isManager && (int) ($el['pending_candidate_count'] ?? 0) > 0): ?>
                                    <div class="mb-2">
                                        <span class="cc-badge cc-badge-warning">
                                            <i class="fas fa-clock"></i> <?= (int) $el['pending_candidate_count'] ?> pending candidacy review(s)
                                        </span>
                                    </div>
                                <?php endif; ?>

                                <a href="?election_id=<?= $elId ?>" class="btn btn-<?= $elStatus === 'Open' ? 'success' : 'primary' ?> btn-sm w-100 fw-semibold">
                                    <?php if ($isStudentUser): ?>
                                        <?php if ($elStatus === 'Open'): ?>
                                            <i class="fas fa-vote-yea me-1"></i> Open Ballot &amp; Vote
                                        <?php elseif ($elStatus === 'Nomination'): ?>
                                            <i class="fas fa-user-plus me-1"></i> View / File Candidacy
                                        <?php elseif ($elStatus === 'Finalized'): ?>
                                            <i class="fas fa-trophy me-1"></i> View Official Results
                                        <?php else: ?>
                                            <i class="fas fa-eye me-1"></i> View Election Details
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <i class="fas fa-sliders-h me-1"></i> <?= $isAcadOfficer ? 'Audit Election' : 'Manage Election' ?>
                                    <?php endif; ?>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    <?php else: ?>
        <!-- ================================================================ -->
        <!-- SINGLE ELECTION WORKSPACE / BALLOT / RESULTS VIEW                -->
        <!-- ================================================================ -->
        <?php
        $el = $selectedDetails['election'];
        $elId = (int) $el['id'];
        $elStatus = (string) $el['status'];
        $positions = $selectedDetails['positions'];
        $tiedPositions = $selectedDetails['tied_positions'];
        $eligibleVoters = (int) $selectedDetails['eligible_voters'];
        $uniqueVoters = (int) $selectedDetails['unique_voters'];
        $turnoutPct = (float) $selectedDetails['turnout_pct'];
        $viewerVotes = $selectedDetails['viewer_votes'];
        $viewerHasVoted = (bool) $selectedDetails['viewer_has_voted'];
        $viewerCandidacy = $selectedDetails['viewer_candidacy'];
        $stageOrder = ['Draft', 'Nomination', 'Open', 'Closed', 'Finalized'];
        $currentStageIdx = array_search($elStatus, $stageOrder, true);
        if ($currentStageIdx === false) {
            $currentStageIdx = 0;
        }
        $ccElBadge = match ($elStatus) {
            'Open'       => 'cc-badge-success',
            'Nomination' => 'cc-badge-info',
            'Closed'     => 'cc-badge-warning',
            'Finalized'  => 'cc-badge-primary',
            default      => 'cc-badge-neutral',
        };
        ?>

        <!-- 5-Stage Lifecycle Stepper -->
        <div class="cc-lifecycle mb-4" aria-label="Election lifecycle stages">
            <?php foreach ($stageOrder as $idx => $stageLabel): ?>
                <?php
                $stepCls = $idx < $currentStageIdx ? 'is-done' : ($idx === $currentStageIdx ? 'is-current' : '');
                ?>
                <div class="cc-lifecycle-step <?= $stepCls ?>">
                    <span class="cc-lifecycle-num">
                        <?php if ($idx < $currentStageIdx): ?>
                            <i class="fas fa-check" style="font-size:0.6rem;"></i>
                        <?php else: ?>
                            <?= $idx + 1 ?>
                        <?php endif; ?>
                    </span>
                    <span><?= htmlspecialchars($stageLabel === 'Open' ? 'Voting Open' : ($stageLabel === 'Closed' ? 'Voting Closed' : $stageLabel)) ?></span>
                </div>
                <?php if ($idx < count($stageOrder) - 1): ?>
                    <span class="cc-lifecycle-sep"><i class="fas fa-chevron-right"></i></span>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <!-- Election Header Card -->
        <div class="cc-card mb-4">
            <div class="cc-card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div>
                        <div class="d-flex align-items-center flex-wrap gap-2 mb-2">
                            <span class="cc-badge cc-badge-dot <?= $ccElBadge ?>"><?= htmlspecialchars($elStatus) ?></span>
                            <span class="cc-badge cc-badge-neutral">S.Y. <?= htmlspecialchars((string) $el['school_year']) ?></span>
                            <span class="text-primary fw-semibold small"><i class="fas fa-users me-1"></i><?= htmlspecialchars((string) $el['club_name']) ?></span>
                        </div>
                        <h2 class="h4 fw-bold mb-1" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $el['title']) ?></h2>
                        <?php if (!empty($el['description'])): ?>
                            <p class="text-muted small mb-2"><?= nl2br(htmlspecialchars((string) $el['description'])) ?></p>
                        <?php endif; ?>
                        <div class="d-flex flex-wrap gap-3 small text-muted">
                            <?php if (!empty($el['nomination_start_at']) || !empty($el['nomination_end_at'])): ?>
                                <span>
                                    <i class="fas fa-file-signature me-1"></i>
                                    Nomination:
                                    <?= !empty($el['nomination_start_at']) ? htmlspecialchars(date('M j, g:i A', strtotime((string) $el['nomination_start_at']))) : 'Open' ?>
                                    &ndash;
                                    <?= !empty($el['nomination_end_at']) ? htmlspecialchars(date('M j, g:i A', strtotime((string) $el['nomination_end_at']))) : 'Until closed' ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($el['voting_start_at']) || !empty($el['voting_end_at'])): ?>
                                <span>
                                    <i class="fas fa-calendar-check me-1"></i>
                                    Voting:
                                    <?= !empty($el['voting_start_at']) ? htmlspecialchars(date('M j, g:i A', strtotime((string) $el['voting_start_at']))) : 'Immediate' ?>
                                    &ndash;
                                    <?= !empty($el['voting_end_at']) ? htmlspecialchars(date('M j, g:i A', strtotime((string) $el['voting_end_at']))) : 'Until closed' ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($el['finalized_at'])): ?>
                                <span class="text-primary fw-semibold">
                                    <i class="fas fa-lock me-1"></i>Finalized: <?= htmlspecialchars(date('M j, Y g:i A', strtotime((string) $el['finalized_at']))) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Turnout Summary Box -->
                    <div class="cc-budget-summary-box" style="min-width: 240px;">
                        <div class="d-flex justify-content-between small mb-1">
                            <span class="text-muted fw-semibold">Voter Turnout</span>
                            <span class="fw-bold" style="color:var(--cc-heading);"><?= $turnoutPct ?>%</span>
                        </div>
                        <div class="cc-progress mb-2">
                            <div class="cc-progress-bar" style="width: <?= min(100, $turnoutPct) ?>%"></div>
                        </div>
                        <div class="small text-muted"><?= $uniqueVoters ?> of <?= $eligibleVoters ?> approved member(s) voted</div>
                    </div>
                </div>

                <!-- Manager Lifecycle Controls -->
                <?php if ($isManager && $elStatus !== 'Finalized'): ?>
                    <hr class="my-3">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div class="small text-muted">
                            <strong>Election Lifecycle:</strong> Draft &rarr; Nomination &rarr; Voting Open &rarr; Voting Closed &rarr; Finalized (Auto-Syncs Club Officers)
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php if ($elStatus === 'Draft'): ?>
                                <form method="POST" action="?election_id=<?= $elId ?>">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                    <input type="hidden" name="new_status" value="Nomination">
                                    <button type="submit" class="btn btn-info btn-sm text-dark fw-semibold">
                                        <i class="fas fa-user-plus me-1"></i> Open Nominations
                                    </button>
                                </form>
                                <form method="POST" action="?election_id=<?= $elId ?>" onsubmit="return confirm('Open voting now? All approved members will be notified.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                    <input type="hidden" name="new_status" value="Open">
                                    <button type="submit" class="btn btn-success btn-sm fw-semibold">
                                        <i class="fas fa-play me-1"></i> Open Voting Now
                                    </button>
                                </form>
                            <?php elseif ($elStatus === 'Nomination'): ?>
                                <form method="POST" action="?election_id=<?= $elId ?>" onsubmit="return confirm('Start official voting now? Approved club members will receive a notification.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                    <input type="hidden" name="new_status" value="Open">
                                    <button type="submit" class="btn btn-success btn-sm fw-semibold">
                                        <i class="fas fa-vote-yea me-1"></i> Open Voting
                                    </button>
                                </form>
                                <form method="POST" action="?election_id=<?= $elId ?>">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                    <input type="hidden" name="new_status" value="Draft">
                                    <button type="submit" class="btn btn-outline-secondary btn-sm">Return to Draft</button>
                                </form>
                            <?php elseif ($elStatus === 'Open'): ?>
                                <form method="POST" action="?election_id=<?= $elId ?>" onsubmit="return confirm('Close voting now? Students will no longer be able to submit ballots.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                    <input type="hidden" name="new_status" value="Closed">
                                    <button type="submit" class="btn btn-warning btn-sm text-dark fw-semibold">
                                        <i class="fas fa-stop-circle me-1"></i> Close Voting
                                    </button>
                                </form>
                            <?php elseif ($elStatus === 'Closed'): ?>
                                <form method="POST" action="?election_id=<?= $elId ?>" onsubmit="return confirm('Reopen voting for this election?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                    <input type="hidden" name="new_status" value="Open">
                                    <button type="submit" class="btn btn-outline-success btn-sm">
                                        <i class="fas fa-redo me-1"></i> Reopen Voting
                                    </button>
                                </form>
                                <button type="button" class="btn btn-primary btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#finalizeElectionModal">
                                    <i class="fas fa-check-double me-1"></i> Finalize &amp; Sync Club Officers
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ================================================================ -->
        <!-- STUDENT INTERACTIVE SECTION (CANDIDACY / BALLOT / RESULTS)       -->
        <!-- ================================================================ -->
        <?php if ($isStudentUser): ?>
            <?php if ($elStatus === 'Nomination'): ?>
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white py-3">
                        <h3 class="h6 fw-bold mb-0"><i class="fas fa-file-signature text-info me-2"></i>Candidacy Filing</h3>
                    </div>
                    <div class="card-body">
                        <?php if ($viewerCandidacy): ?>
                            <div class="alert alert-<?= $viewerCandidacy['status'] === 'Approved' ? 'success' : ($viewerCandidacy['status'] === 'Disqualified' ? 'danger' : 'info') ?> mb-0">
                                <div class="fw-bold mb-1">
                                    Your Candidacy Status: <?= htmlspecialchars((string) $viewerCandidacy['status']) ?>
                                </div>
                                <div class="small">
                                    You have filed for this election.
                                    <?php if (!empty($viewerCandidacy['review_remarks'])): ?>
                                        <br><strong>Reviewer Note:</strong> <?= htmlspecialchars((string) $viewerCandidacy['review_remarks']) ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <form method="POST" action="?election_id=<?= $elId ?>" class="row g-3">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="file_candidacy">
                                <input type="hidden" name="election_id" value="<?= $elId ?>">
                                <div class="col-md-5">
                                    <label for="candPosition" class="form-label small fw-semibold">Position Applying For</label>
                                    <select id="candPosition" name="position_id" class="form-select" required>
                                        <option value="">-- Select Officer Position --</option>
                                        <?php foreach ($positions as $pos): ?>
                                            <option value="<?= (int) $pos['id'] ?>"><?= htmlspecialchars((string) $pos['position_name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-7">
                                    <label for="candManifesto" class="form-label small fw-semibold">Short Platform / Manifesto</label>
                                    <textarea id="candManifesto" name="manifesto" class="form-control" rows="3" minlength="10" required placeholder="Share your goals, leadership experience, and plans for the club..."></textarea>
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                                        <i class="fas fa-paper-plane me-1"></i> Submit Candidacy for Adviser Review
                                    </button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php elseif ($elStatus === 'Open'): ?>
                <?php if ($viewerHasVoted): ?>
                    <div class="alert alert-success shadow-sm mb-4">
                        <div class="d-flex align-items-center gap-3">
                            <i class="fas fa-check-circle fa-2x"></i>
                            <div>
                                <h3 class="h6 fw-bold mb-1">Ballot Submitted &amp; Verified</h3>
                                <p class="small mb-0">Your vote has been securely recorded. Double voting is disabled. Official results will appear here once voting closes and is finalized.</p>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <form method="POST" action="?election_id=<?= $elId ?>" onsubmit="return confirm('Submit your official ballot now? You cannot change your vote once submitted.');" class="mb-4">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="cast_ballot">
                        <input type="hidden" name="election_id" value="<?= $elId ?>">

                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <div>
                                <h3 class="h5 fw-bold mb-0"><i class="fas fa-vote-yea text-success me-2"></i>Official Electronic Ballot</h3>
                                <p class="small text-muted mb-0">Select one candidate per position below, then click Submit Official Ballot.</p>
                            </div>
                        </div>

                        <?php foreach ($positions as $pos): ?>
                            <?php $posId = (int) $pos['id']; ?>
                            <div class="card border-0 shadow-sm mb-3">
                                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                                    <h4 class="h6 fw-bold mb-0"><?= htmlspecialchars((string) $pos['position_name']) ?></h4>
                                    <span class="badge bg-light text-dark border">Choose 1</span>
                                </div>
                                <div class="card-body">
                                    <?php if (empty($pos['approved_candidates'])): ?>
                                        <p class="small text-muted mb-0">No approved candidates for this position.</p>
                                    <?php else: ?>
                                        <div class="d-flex flex-column gap-2">
                                            <?php foreach ($pos['approved_candidates'] as $cand): ?>
                                                <label class="cc-ballot-option">
                                                    <input type="radio" name="vote[<?= $posId ?>]" value="<?= (int) $cand['id'] ?>">
                                                    <span class="cc-avatar cc-avatar-sm"><?= htmlspecialchars(cocurricularUiInitials((string) $cand['candidate_name'])) ?></span>
                                                    <div>
                                                        <div class="fw-bold" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $cand['candidate_name']) ?></div>
                                                        <?php if (!empty($cand['student_id'])): ?>
                                                            <div class="small text-muted mb-1">Student ID: <span class="cc-code-pill"><?= htmlspecialchars((string) $cand['student_id']) ?></span></div>
                                                        <?php endif; ?>
                                                        <?php if (!empty($cand['manifesto'])): ?>
                                                            <div class="small text-muted"><?= nl2br(htmlspecialchars((string) $cand['manifesto'])) ?></div>
                                                        <?php endif; ?>
                                                    </div>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>

                        <div class="text-end">
                            <button type="submit" class="btn btn-success px-4 fw-semibold">
                                <i class="fas fa-paper-plane me-1"></i> Submit Official Ballot
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            <?php elseif ($elStatus === 'Closed'): ?>
                <div class="alert alert-warning shadow-sm mb-4">
                    <i class="fas fa-hourglass-half me-2"></i>
                    <strong>Voting is Closed.</strong> The Faculty Adviser and Administrator are verifying the tally. Official results will be published shortly.
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <!-- ================================================================ -->
        <!-- POSITIONS, CANDIDATES & TALLIES SECTION                          -->
        <!-- ================================================================ -->
        <div class="row g-4">
            <div class="<?= ($isManager && in_array($elStatus, ['Draft', 'Nomination'], true)) ? 'col-lg-8' : 'col-12' ?>">
                <?php if ($elStatus === 'Finalized'): ?>
                    <div class="alert alert-primary shadow-sm mb-3">
                        <i class="fas fa-trophy me-2"></i>
                        <strong>Official Certified Results:</strong> Winning candidates have been automatically synchronized into the club's official officers roster.
                    </div>
                <?php endif; ?>

                <?php if (empty($positions)): ?>
                    <div class="card border-0 shadow-sm">
                        <div class="card-body text-center py-4 text-muted">
                            No officer positions have been added to this election yet.
                        </div>
                    </div>
                <?php else: ?>
                    <?php foreach ($positions as $pos): ?>
                        <?php
                        $posId = (int) $pos['id'];
                        $showVotes = $isManager || $isAcadOfficer || $elStatus === 'Finalized';
                        $visibleCandidates = $isManager ? $pos['candidates'] : $pos['approved_candidates'];
                        ?>
                        <div class="card border-0 shadow-sm mb-3">
                            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div class="d-flex align-items-center gap-2">
                                    <h3 class="h6 fw-bold mb-0"><?= htmlspecialchars((string) $pos['position_name']) ?></h3>
                                    <?php if ($showVotes): ?>
                                        <span class="badge bg-light text-dark border"><?= (int) $pos['total_votes'] ?> vote(s)</span>
                                    <?php endif; ?>
                                    <?php if ($showVotes && !empty($pos['has_tie'])): ?>
                                        <span class="badge bg-danger"><i class="fas fa-balance-scale me-1"></i>Tie Detected</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($isManager && in_array($elStatus, ['Draft', 'Nomination'], true)): ?>
                                    <form method="POST" action="?election_id=<?= $elId ?>" onsubmit="return confirm('Remove this position and its candidates?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_position">
                                        <input type="hidden" name="election_id" value="<?= $elId ?>">
                                        <input type="hidden" name="position_id" value="<?= $posId ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2" title="Remove position">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <div class="card-body">
                                <?php if (empty($visibleCandidates)): ?>
                                    <p class="small text-muted mb-0">No candidates listed for this position yet.</p>
                                <?php else: ?>
                                    <div class="d-flex flex-column gap-3">
                                        <?php foreach ($visibleCandidates as $cand): ?>
                                            <?php
                                            $candId = (int) $cand['id'];
                                            $candStatus = (string) $cand['status'];
                                            $isMyVote = isset($viewerVotes[$posId]) && (int) $viewerVotes[$posId]['candidate_id'] === $candId;
                                            $isWinner = ($elStatus === 'Finalized' && !empty($pos['winner']) && (int) $pos['winner']['id'] === $candId);
                                            ?>
                                            <div class="border rounded p-3 <?= $isWinner ? 'border-primary bg-primary-subtle bg-opacity-10' : '' ?>">
                                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                                    <div>
                                                        <div class="d-flex align-items-center flex-wrap gap-2">
                                                            <span class="fw-bold"><?= htmlspecialchars((string) $cand['candidate_name']) ?></span>
                                                            <?php if ($isWinner): ?>
                                                                <span class="badge bg-primary"><i class="fas fa-crown me-1"></i>Elected Officer</span>
                                                            <?php elseif ($showVotes && !empty($cand['is_leading']) && $elStatus !== 'Finalized'): ?>
                                                                <span class="badge bg-success-subtle text-success border border-success-subtle">Leading</span>
                                                            <?php endif; ?>
                                                            <?php if ($isMyVote): ?>
                                                                <span class="badge bg-success"><i class="fas fa-check me-1"></i>Your Vote</span>
                                                            <?php endif; ?>
                                                            <?php if ($isManager): ?>
                                                                <span class="badge bg-<?= $candStatus === 'Approved' ? 'success' : ($candStatus === 'Disqualified' ? 'danger' : 'warning text-dark') ?>">
                                                                    <?= htmlspecialchars($candStatus) ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if (!empty($cand['student_id'])): ?>
                                                            <div class="small text-muted">ID: <?= htmlspecialchars((string) $cand['student_id']) ?></div>
                                                        <?php endif; ?>
                                                        <?php if (!empty($cand['manifesto'])): ?>
                                                            <p class="small text-muted mt-1 mb-0"><?= nl2br(htmlspecialchars((string) $cand['manifesto'])) ?></p>
                                                        <?php endif; ?>
                                                        <?php if (!empty($cand['review_remarks']) && $isManager): ?>
                                                            <div class="small text-danger mt-1">Remarks: <?= htmlspecialchars((string) $cand['review_remarks']) ?></div>
                                                        <?php endif; ?>
                                                    </div>

                                                    <!-- Manager Candidate Review Buttons -->
                                                    <?php if ($isManager && in_array($elStatus, ['Draft', 'Nomination', 'Open'], true)): ?>
                                                        <div class="d-flex gap-1">
                                                            <?php if ($candStatus !== 'Approved'): ?>
                                                                <form method="POST" action="?election_id=<?= $elId ?>">
                                                                    <?= csrfField() ?>
                                                                    <input type="hidden" name="action" value="review_candidate">
                                                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                                                    <input type="hidden" name="candidate_id" value="<?= $candId ?>">
                                                                    <input type="hidden" name="decision" value="Approved">
                                                                    <button type="submit" class="btn btn-success btn-sm">
                                                                        <i class="fas fa-check me-1"></i> Approve
                                                                    </button>
                                                                </form>
                                                            <?php endif; ?>
                                                            <?php if ($candStatus !== 'Disqualified' && in_array($elStatus, ['Draft', 'Nomination'], true)): ?>
                                                                <form method="POST" action="?election_id=<?= $elId ?>" onsubmit="return confirm('Disqualify this candidate?');">
                                                                    <?= csrfField() ?>
                                                                    <input type="hidden" name="action" value="review_candidate">
                                                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                                                    <input type="hidden" name="candidate_id" value="<?= $candId ?>">
                                                                    <input type="hidden" name="decision" value="Disqualified">
                                                                    <input type="hidden" name="review_remarks" value="Disqualified by adviser/Administrator">
                                                                    <button type="submit" class="btn btn-outline-danger btn-sm">
                                                                        <i class="fas fa-ban me-1"></i> Disqualify
                                                                    </button>
                                                                </form>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>

                                                <!-- Tally Progress Bar (visible to Managers always, and to Students on Finalized) -->
                                                <?php if ($showVotes && $candStatus === 'Approved' && in_array($elStatus, ['Open', 'Closed', 'Finalized'], true)): ?>
                                                    <div class="mt-2">
                                                        <div class="d-flex justify-content-between small mb-1">
                                                            <span class="text-muted">Votes Received</span>
                                                            <span class="fw-bold"><?= (int) $cand['vote_count'] ?> (<?= (float) $cand['vote_pct'] ?>%)</span>
                                                        </div>
                                                        <div class="cc-progress">
                                                            <div class="cc-progress-bar <?= $isWinner ? '' : 'is-success' ?>" style="width: <?= min(100, (float) $cand['vote_pct']) ?>%"></div>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <!-- Manager Sidebar Controls (Draft & Nomination stages only) -->
            <?php if ($isManager && in_array($elStatus, ['Draft', 'Nomination'], true)): ?>
                <div class="col-lg-4">
                    <!-- Add Position Card -->
                    <div class="card border-0 shadow-sm mb-3">
                        <div class="card-header bg-white py-3">
                            <h3 class="h6 fw-bold mb-0"><i class="fas fa-sitemap text-primary me-2"></i>Add Officer Position</h3>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="?election_id=<?= $elId ?>">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="add_position">
                                <input type="hidden" name="election_id" value="<?= $elId ?>">
                                <div class="mb-2">
                                    <label for="newPosName" class="form-label small fw-semibold">Position Title</label>
                                    <input type="text" id="newPosName" name="position_name" class="form-control form-control-sm" required placeholder="e.g., Business Manager">
                                </div>
                                <button type="submit" class="btn btn-outline-primary btn-sm w-100">
                                    <i class="fas fa-plus me-1"></i> Add Position
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Direct Nominate / Add Approved Member Card -->
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white py-3">
                            <h3 class="h6 fw-bold mb-0"><i class="fas fa-user-check text-success me-2"></i>Nominate Club Member</h3>
                        </div>
                        <div class="card-body">
                            <?php if (empty($approvedClubMembersForNomination)): ?>
                                <p class="small text-muted mb-0">No approved club members are available to nominate yet.</p>
                            <?php else: ?>
                                <form method="POST" action="?election_id=<?= $elId ?>">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="admin_nominate">
                                    <input type="hidden" name="election_id" value="<?= $elId ?>">
                                    <div class="mb-2">
                                        <label for="nomPos" class="form-label small fw-semibold">Position</label>
                                        <select id="nomPos" name="position_id" class="form-select form-select-sm" required>
                                            <option value="">-- Select Position --</option>
                                            <?php foreach ($positions as $pos): ?>
                                                <option value="<?= (int) $pos['id'] ?>"><?= htmlspecialchars((string) $pos['position_name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="mb-2">
                                        <label for="nomMember" class="form-label small fw-semibold">Approved Club Member</label>
                                        <select id="nomMember" name="student_user_id" class="form-select form-select-sm" required>
                                            <option value="">-- Select Student Member --</option>
                                            <?php foreach ($approvedClubMembersForNomination as $mem): ?>
                                                <option value="<?= (int) $mem['user_id'] ?>">
                                                    <?= htmlspecialchars((string) $mem['student_name']) ?> (<?= htmlspecialchars((string) $mem['student_id']) ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="mb-3">
                                        <label for="nomManifesto" class="form-label small fw-semibold">Platform / Bio (Optional)</label>
                                        <textarea id="nomManifesto" name="manifesto" class="form-control form-control-sm" rows="2" placeholder="Optional platform summary..."></textarea>
                                    </div>
                                    <button type="submit" class="btn btn-success btn-sm w-100 fw-semibold">
                                        <i class="fas fa-user-plus me-1"></i> Add &amp; Approve Candidate
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Finalize Election Modal (with Tie-Breaker support) -->
        <?php if ($isManager && $elStatus === 'Closed'): ?>
            <div class="modal fade" id="finalizeElectionModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content border-0 shadow">
                        <form method="POST" action="?election_id=<?= $elId ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="finalize_election">
                            <input type="hidden" name="election_id" value="<?= $elId ?>">
                            <div class="modal-header">
                                <h5 class="modal-title fw-bold"><i class="fas fa-check-double text-primary me-2"></i>Finalize Election Results</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <p class="small text-muted">
                                    Finalizing will permanently lock this election, announce results to all approved members, and automatically update the club's official <strong>Club Officers</strong> roster.
                                </p>
                                <?php if (!empty($tiedPositions)): ?>
                                    <div class="alert alert-danger small">
                                        <strong><i class="fas fa-balance-scale me-1"></i>Tie Resolution Required:</strong>
                                        One or more positions have a tie for 1st place. Please choose the certified winner below before finalizing.
                                    </div>
                                    <?php foreach ($tiedPositions as $tPosId => $tPos): ?>
                                        <div class="mb-3">
                                            <label class="form-label small fw-bold"><?= htmlspecialchars((string) $tPos['position_name']) ?> (Tie at <?= (int) $tPos['max_votes'] ?> votes)</label>
                                            <select name="tie_breaker[<?= (int) $tPosId ?>]" class="form-select form-select-sm" required>
                                                <option value="">-- Select Tie-Breaker Winner --</option>
                                                <?php foreach ($tPos['tied_candidates'] as $tc): ?>
                                                    <option value="<?= (int) $tc['id'] ?>"><?= htmlspecialchars((string) $tc['candidate_name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="border rounded p-3 bg-light small">
                                        <div class="fw-bold mb-2">Projected Officers to Sync:</div>
                                        <ul class="mb-0 ps-3">
                                            <?php
                                            $hasAnyWinner = false;
                                            foreach ($positions as $p):
                                                if (!empty($p['winner'])):
                                                    $hasAnyWinner = true;
                                            ?>
                                                <li><strong><?= htmlspecialchars((string) $p['position_name']) ?>:</strong> <?= htmlspecialchars((string) $p['winner']['candidate_name']) ?> (<?= (int) $p['winner']['vote_count'] ?> votes)</li>
                                            <?php
                                                endif;
                                            endforeach;
                                            if (!$hasAnyWinner):
                                            ?>
                                                <li class="text-muted">No votes recorded — existing club officers will remain unchanged.</li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                                    <i class="fas fa-lock me-1"></i> Confirm &amp; Finalize
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Create Election Modal (Managers Only) -->
<?php if ($isManager && !empty($manageableClubs)): ?>
<div class="modal fade" id="createElectionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_election">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fas fa-vote-yea text-primary me-2"></i>Create Club Officer Election</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="elClub" class="form-label small fw-semibold">Student Club</label>
                            <select id="elClub" name="club_id" class="form-select" required>
                                <?php foreach ($manageableClubs as $mc): ?>
                                    <option value="<?= (int) $mc['id'] ?>" <?= $filterClubId === (int) $mc['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string) $mc['club_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="elSchoolYear" class="form-label small fw-semibold">School Year</label>
                            <input type="text" id="elSchoolYear" name="school_year" class="form-control" value="<?= date('Y') . '-' . ((int) date('Y') + 1) ?>" required>
                        </div>
                        <div class="col-md-8">
                            <label for="elTitle" class="form-label small fw-semibold">Election Title</label>
                            <input type="text" id="elTitle" name="title" class="form-control" required placeholder="e.g., Annual Club Officer Elections">
                        </div>
                        <div class="col-md-4">
                            <label for="elInitStatus" class="form-label small fw-semibold">Initial Stage</label>
                            <select id="elInitStatus" name="initial_status" class="form-select">
                                <option value="Draft">Draft (Setup First)</option>
                                <option value="Nomination">Nomination (Accept Filings)</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="elDesc" class="form-label small fw-semibold">Guidelines / Description (Optional)</label>
                            <textarea id="elDesc" name="description" class="form-control" rows="2" placeholder="Voting instructions, eligibility notes, or election rules..."></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="elNomStart" class="form-label small fw-semibold">Nomination Start (Optional)</label>
                            <input type="datetime-local" id="elNomStart" name="nomination_start_at" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label for="elNomEnd" class="form-label small fw-semibold">Nomination End (Optional)</label>
                            <input type="datetime-local" id="elNomEnd" name="nomination_end_at" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label for="elVoteStart" class="form-label small fw-semibold">Voting Start (Optional)</label>
                            <input type="datetime-local" id="elVoteStart" name="voting_start_at" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label for="elVoteEnd" class="form-label small fw-semibold">Voting Deadline (Optional)</label>
                            <input type="datetime-local" id="elVoteEnd" name="voting_end_at" class="form-control form-control-sm">
                        </div>
                        <div class="col-12">
                            <label for="elPositions" class="form-label small fw-semibold">Officer Positions (one per line or comma-separated)</label>
                            <textarea id="elPositions" name="positions" class="form-control" rows="4">President
Vice President
Secretary
Treasurer
Auditor
P.R.O.</textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                        <i class="fas fa-plus-circle me-1"></i> Create Election
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
