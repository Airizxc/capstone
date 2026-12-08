<?php
/**
 * SMS 2 - Club Directory
 * Module: Co-Curricular
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/../includes/cocurricular-db.php';

requireAuth();
$roleKey = getCurrentUserRoleKey();
$currentUserId = (int) getCurrentUserId();
$isStudent = ($roleKey === 'student');
$isOsaAdmin = smsRoleAllowedForModule(['osa', 'superadmin', 'sms_admin'], 'cocurricular');
$isCocurricularStaffOrOfficer = smsRoleAllowedForModule(['staff', 'acad_officer'], 'cocurricular');
$isFacultyUser = !$isOsaAdmin && !$isCocurricularStaffOrOfficer && (
    in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || cocurricularIsValidFacultyUser($currentUserId)
);

if (!$isStudent && !$isOsaAdmin && !$isCocurricularStaffOrOfficer && !$isFacultyUser) {
    header('Location: ' . BASE_URL . '/dashboard/index.php');
    exit;
}

$notice = '';
$noticeType = 'success';

// Handle Admin / OSA Club Management POST mutations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (in_array($action, ['create_club', 'edit_club', 'set_club_status', 'assign_adviser'], true)) {
        if (!$isOsaAdmin) {
            http_response_code(403);
            exit('Unauthorized');
        }

        $token = (string) ($_POST['csrf_token'] ?? '');
        if (!csrfVerify($token)) {
            $notice = 'Security token expired or invalid. Please try again.';
            $noticeType = 'danger';
        } elseif ($action === 'create_club') {
            $result = cocurricularCreateClub($_POST, $currentUserId);
            $notice = (string) ($result['message'] ?? 'Club created.');
            $noticeType = ($result['success'] ?? false) ? 'success' : 'danger';
        } elseif ($action === 'edit_club') {
            $postClubId = (int) ($_POST['club_id'] ?? 0);
            $result = cocurricularUpdateClub($postClubId, $_POST, $currentUserId);
            $notice = (string) ($result['message'] ?? 'Club updated.');
            $noticeType = ($result['success'] ?? false) ? 'success' : 'danger';
        } elseif ($action === 'set_club_status') {
            $postClubId = (int) ($_POST['club_id'] ?? 0);
            $newStatus = trim((string) ($_POST['new_status'] ?? 'Active'));
            $result = cocurricularSetClubStatus($postClubId, $newStatus, $currentUserId);
            $notice = (string) ($result['message'] ?? 'Status updated.');
            $noticeType = ($result['success'] ?? false) ? 'success' : 'danger';
        } elseif ($action === 'assign_adviser') {
            $postClubId = (int) ($_POST['club_id'] ?? 0);
            $postFacultyId = (int) ($_POST['faculty_user_id'] ?? 0);
            $result = cocurricularAssignClubAdviser($postClubId, $postFacultyId, $currentUserId);
            $notice = (string) ($result['message'] ?? 'Adviser assignment processed.');
            $noticeType = ($result['success'] ?? false) ? 'success' : 'danger';
        }
    }
}

$pageTitle    = $isOsaAdmin ? 'Clubs & Organizations' : 'Club Directory';
$isStudentPortalView = $isStudent;
$activeModule = $isStudentPortalView ? 'student_portal' : 'cocurricular';
$activePage   = 'club-directory';
$breadcrumbs  = $isStudentPortalView
    ? [
        ['label' => 'Student Portal', 'url' => BASE_URL . '/modules/student-portal/pages/dashboard.php'],
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/pages/club-directory.php'],
        ['label' => 'Club Directory', 'url' => null],
    ]
    : [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Clubs & Organizations', 'url' => null],
    ];

$search = trim((string) ($_GET['search'] ?? ''));
$status = trim((string) ($_GET['status'] ?? ''));
$category = trim((string) ($_GET['category'] ?? ''));

$clubs = cocurricularFetchClubs($search, $status, $category);
$categories = cocurricularFetchCategories();
$summary = cocurricularGetDirectorySummary();
$clubList = [];
foreach ($clubs as $club) {
    $club['officers'] = cocurricularFetchClubOfficers((int) $club['id']);
    $club['member_count'] = cocurricularCountClubMembers((int) $club['id']);
    $clubList[] = $club;
}

$studentMemberships = [];
if ($isStudent && $currentUserId > 0) {
    $rawMemberships = cocurricularFetchStudentMemberships($currentUserId);
    foreach ($rawMemberships as $app) {
        $cId = (int) $app['club_id'];
        $curStatus = (string) ($app['status'] ?? '');
        $existing = $studentMemberships[$cId] ?? null;
        if ($existing === null) {
            $studentMemberships[$cId] = $curStatus;
        } elseif ($existing !== 'Approved') {
            if ($curStatus === 'Approved') {
                $studentMemberships[$cId] = 'Approved';
            } elseif ($existing !== 'Pending' && $curStatus === 'Pending') {
                $studentMemberships[$cId] = 'Pending';
            }
        }
    }
}

if (!function_exists('cocurricularClubInitials')) {
    function cocurricularClubInitials(string $name): string
    {
        $words = preg_split('/[\s\-_]+/', trim($name));
        $initials = '';
        $stopWords = ['and', 'of', 'the', 'for', 'in', 'on', 'at', 'to', 'a', 'an'];
        foreach ($words as $w) {
            if ($w === '') continue;
            if (count($words) > 2 && in_array(strtolower($w), $stopWords, true)) {
                continue;
            }
            $initials .= mb_strtoupper(mb_substr($w, 0, 1));
            if (mb_strlen($initials) >= 3) {
                break;
            }
        }
        return $initials ?: mb_strtoupper(mb_substr($name, 0, 2));
    }
}

if (!function_exists('cocurricularCategoryIcon')) {
    function cocurricularCategoryIcon(string $category): string
    {
        $cat = strtolower(trim($category));
        if (str_contains($cat, 'tech') || str_contains($cat, 'comput') || str_contains($cat, 'it') || str_contains($cat, 'digital') || str_contains($cat, 'cyber')) {
            return 'device-laptop';
        }
        if (str_contains($cat, 'sport') || str_contains($cat, 'athlet') || str_contains($cat, 'martial') || str_contains($cat, 'fitness')) {
            return 'trophy';
        }
        if (str_contains($cat, 'art') || str_contains($cat, 'cultur') || str_contains($cat, 'music') || str_contains($cat, 'dance') || str_contains($cat, 'theater')) {
            return 'palette';
        }
        if (str_contains($cat, 'academ') || str_contains($cat, 'educat') || str_contains($cat, 'science') || str_contains($cat, 'math') || str_contains($cat, 'research')) {
            return 'school';
        }
        if (str_contains($cat, 'lead') || str_contains($cat, 'govern') || str_contains($cat, 'council') || str_contains($cat, 'parliament')) {
            return 'building-bank';
        }
        if (str_contains($cat, 'religio') || str_contains($cat, 'faith') || str_contains($cat, 'ministry') || str_contains($cat, 'spirit')) {
            return 'heart';
        }
        if (str_contains($cat, 'environ') || str_contains($cat, 'nature') || str_contains($cat, 'eco')) {
            return 'leaf';
        }
        if (str_contains($cat, 'service') || str_contains($cat, 'volunt') || str_contains($cat, 'communit')) {
            return 'heart-handshake';
        }
        return 'users-group';
    }
}

if (!function_exists('cocurricularCoverGradient')) {
    function cocurricularCoverGradient(string $category, int $id): string
    {
        $cat = strtolower(trim($category));
        if (str_contains($cat, 'tech') || str_contains($cat, 'comput')) {
            return 'linear-gradient(135deg, #0f172a 0%, #1e3a8a 50%, #0284c7 100%)';
        }
        if (str_contains($cat, 'sport') || str_contains($cat, 'athlet')) {
            return 'linear-gradient(135deg, #064e3b 0%, #047857 50%, #10b981 100%)';
        }
        if (str_contains($cat, 'art') || str_contains($cat, 'cultur') || str_contains($cat, 'music')) {
            return 'linear-gradient(135deg, #3b0764 0%, #6b21a8 50%, #a855f7 100%)';
        }
        if (str_contains($cat, 'lead') || str_contains($cat, 'govern')) {
            return 'linear-gradient(135deg, #701a75 0%, #9d174d 50%, #be123c 100%)';
        }
        if (str_contains($cat, 'service') || str_contains($cat, 'volunt')) {
            return 'linear-gradient(135deg, #78350f 0%, #b45309 50%, #d97706 100%)';
        }
        $defaults = [
            'linear-gradient(135deg, #0f1f5c 0%, #1e3a8a 55%, #2563eb 100%)',
            'linear-gradient(135deg, #1e293b 0%, #334155 55%, #475569 100%)',
            'linear-gradient(135deg, #134e4a 0%, #0f766e 55%, #14b8a6 100%)',
            'linear-gradient(135deg, #1e1b4b 0%, #3730a3 55%, #4f46e5 100%)',
        ];
        return $defaults[$id % count($defaults)];
    }
}

$facultyList = $isOsaAdmin ? cocurricularGetEligibleFacultyUsers() : [];

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
$pageBannerDescription = $isOsaAdmin
    ? 'Manage student clubs, view organization details, and assign verified faculty advisers from the institution.'
    : 'Browse student clubs, view essential details, and apply for membership through the Co-Curricular Club Directory.';
$pageBannerIcon = 'fa-users';
cocurricularUiStylesheetTags();
?>

<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="cc-page">
<?php cocurricularRenderSubnav('club-directory'); ?>

<?php if ($notice !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($noticeType) ?> alert-dismissible fade show cc-alert mb-4" role="alert">
        <i class="fas fa-<?= $noticeType === 'danger' ? 'exclamation-circle' : 'check-circle' ?> me-2"></i>
        <?= htmlspecialchars($notice) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- Unified Academic Page Hero -->
<header class="cc-hero">
    <div class="cc-hero-inner">
        <div class="cc-hero-copy">
            <div class="cc-hero-eyebrow">
                <i class="fas fa-university"></i> Co-Curricular &middot; Recognized Organizations
            </div>
            <h1 class="cc-hero-title"><?= htmlspecialchars($pageTitle) ?></h1>
            <p class="cc-hero-subtitle">
                <?= $isOsaAdmin
                    ? 'Manage accredited student clubs, inspect organization profiles, and assign verified faculty advisers across the institution.'
                    : 'Discover recognized campus organizations, explore leadership opportunities, and apply for official club membership.' ?>
            </p>
        </div>
        <div class="cc-hero-actions">
            <?php if ($isOsaAdmin): ?>
                <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#cocurricularCreateClubModal">
                    <i class="fas fa-plus-circle"></i> Create Club
                </button>
            <?php elseif ($isStudent): ?>
                <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="cc-btn-white">
                    <i class="fas fa-user-check"></i> My Memberships
                </a>
            <?php endif; ?>
        </div>
    </div>
</header>

<?php if ($isOsaAdmin): ?>
<div class="cc-kpi-grid">
    <?php foreach ([
        ['label' => 'Total Clubs',     'value' => $summary['total'] ?? 0,    'icon' => 'fa-layer-group',   'tone' => 'primary', 'sub' => 'Registered organizations'],
        ['label' => 'Active Clubs',    'value' => $summary['active'] ?? 0,   'icon' => 'fa-check-circle',  'tone' => 'success', 'sub' => 'Open for student membership'],
        ['label' => 'Pending Review',  'value' => $summary['pending'] ?? 0,  'icon' => 'fa-clock',         'tone' => 'warning', 'sub' => 'Awaiting accreditation'],
        ['label' => 'Inactive Clubs',  'value' => $summary['inactive'] ?? 0, 'icon' => 'fa-ban',           'tone' => 'neutral', 'sub' => 'Currently paused or archived'],
    ] as $stat): ?>
        <div class="cc-kpi-card tone-<?= htmlspecialchars($stat['tone']) ?>">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label"><?= htmlspecialchars($stat['label']) ?></div>
                <div class="cc-kpi-value"><?= htmlspecialchars((string) $stat['value']) ?></div>
                <div class="cc-kpi-sub"><?= htmlspecialchars($stat['sub']) ?></div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true">
                <i class="fas <?= htmlspecialchars($stat['icon']) ?>"></i>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Search and Filters Toolbar -->
<section class="cc-filter-bar club-filter-toolbar mb-4">
    <form class="cocurricular-filter-form" novalidate onsubmit="return false;">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-6 col-lg-7">
                <label for="search" class="form-label">Search Organizations</label>
                <div class="club-search-input-wrap">
                    <span class="club-search-icon" aria-hidden="true"><?= smsIcon('search') ?></span>
                    <input id="search" type="search" class="form-control club-search-input" value="<?= htmlspecialchars($search) ?>" placeholder="Search by club name, adviser, description, or category..." aria-label="Search clubs by name, description, or category">
                    <button type="button" class="club-search-clear-btn d-none" id="clubSearchClear" aria-label="Clear search input">
                        <?= smsIcon('x') ?>
                    </button>
                </div>
            </div>
            <div class="col-6 col-md-3 col-lg-3">
                <label for="category" class="form-label">Category</label>
                <select id="category" class="form-select club-filter-select" aria-label="Filter by category">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $option): ?>
                        <option value="<?= htmlspecialchars($option) ?>" <?= $category === $option ? 'selected' : '' ?>><?= htmlspecialchars($option) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label for="status" class="form-label">Status</label>
                <select id="status" class="form-select club-filter-select" aria-label="Filter by status">
                    <option value="">All Statuses</option>
                    <?php foreach (['Active', 'Pending', 'Inactive'] as $option): ?>
                        <option value="<?= htmlspecialchars($option) ?>" <?= $status === $option ? 'selected' : '' ?>><?= htmlspecialchars($option) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </form>
</section>

<!-- Results Bar -->
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 club-results-bar">
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <h2 class="h6 fw-bold mb-0" style="color:var(--cc-heading);">Recognized Clubs &amp; Organizations</h2>
        <span class="cc-badge cc-badge-primary" id="clubResultsCount">Showing <?= count($clubList) ?> clubs</span>
    </div>
</div>

<!-- Empty state when search filters yield zero matches -->
<div id="cocurricularNoResults" class="cc-empty mb-4" style="display:none;">
    <div class="cc-empty-icon" aria-hidden="true">
        <i class="fas fa-search"></i>
    </div>
    <h3 class="cc-empty-title">No clubs found</h3>
    <p class="cc-empty-text">We couldn't find any clubs matching your current search or filter criteria.</p>
    <button type="button" class="btn btn-outline-primary btn-sm" id="clearSearchEmptyStateBtn">
        <i class="fas fa-undo me-1"></i> Reset Search &amp; Filters
    </button>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.querySelector('.cocurricular-filter-form');
        if (!form) {
            return;
        }

        var search = form.querySelector('#search');
        var status = form.querySelector('#status');
        var category = form.querySelector('#category');
        var clearSearchBtn = document.getElementById('clubSearchClear');
        var clearSearchEmptyStateBtn = document.getElementById('clearSearchEmptyStateBtn');
        var cards = Array.from(document.querySelectorAll('.cocurricular-club-card'));
        var noResults = document.getElementById('cocurricularNoResults');
        var resultsCount = document.getElementById('clubResultsCount');

        function normalize(value) {
            return String(value || '').trim().toLowerCase();
        }

        function applyFilter() {
            var query = search ? normalize(search.value) : '';
            var statusValue = status ? normalize(status.value) : '';
            var categoryValue = category ? normalize(category.value) : '';

            var visibleCount = 0;

            cards.forEach(function (card) {
                var name = normalize(card.dataset.clubName);
                var adviser = normalize(card.dataset.clubAdviser);
                var clubCategory = normalize(card.dataset.clubCategory);
                var clubStatus = normalize(card.dataset.clubStatus);
                var description = normalize(card.dataset.clubDescription);

                var matchesSearch = query === '' || name.indexOf(query) !== -1 || adviser.indexOf(query) !== -1 || clubCategory.indexOf(query) !== -1 || description.indexOf(query) !== -1;
                var matchesStatus = statusValue === '' || clubStatus === statusValue;
                var matchesCategory = categoryValue === '' || clubCategory === categoryValue;
                var visible = matchesSearch && matchesStatus && matchesCategory;

                var column = card.closest('.col');
                if (column) {
                    column.style.display = visible ? '' : 'none';
                }
                card.style.display = visible ? '' : 'none';
                if (visible) {
                    visibleCount += 1;
                }
            });

            if (noResults) {
                noResults.style.display = visibleCount === 0 ? 'block' : 'none';
            }

            if (resultsCount) {
                if (query !== '' || statusValue !== '' || categoryValue !== '') {
                    resultsCount.textContent = 'Showing ' + visibleCount + ' of ' + cards.length + ' clubs';
                } else {
                    resultsCount.textContent = 'Showing ' + visibleCount + ' clubs';
                }
            }

            if (clearSearchBtn && search) {
                clearSearchBtn.classList.toggle('d-none', search.value.trim() === '');
            }
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
        });

        var searchTimeout = null;
        if (search) {
            search.addEventListener('input', function () {
                if (clearSearchBtn) {
                    clearSearchBtn.classList.toggle('d-none', search.value.trim() === '');
                }
                if (searchTimeout) {
                    clearTimeout(searchTimeout);
                }
                searchTimeout = setTimeout(applyFilter, 250);
            });
        }

        if (clearSearchBtn && search) {
            clearSearchBtn.addEventListener('click', function () {
                search.value = '';
                clearSearchBtn.classList.add('d-none');
                applyFilter();
                search.focus();
            });
        }

        if (clearSearchEmptyStateBtn) {
            clearSearchEmptyStateBtn.addEventListener('click', function () {
                if (search) search.value = '';
                if (status) status.value = '';
                if (category) category.value = '';
                if (clearSearchBtn) clearSearchBtn.classList.add('d-none');
                applyFilter();
                if (search) search.focus();
            });
        }

        if (status) {
            status.addEventListener('change', applyFilter);
        }
        if (category) {
            category.addEventListener('change', applyFilter);
        }

        applyFilter();
    });
</script>

<?php if (empty($clubList)): ?>
    <?php if ($search !== '' || $status !== '' || $category !== ''): ?>
        <div class="club-empty-card">
            <div class="club-empty-icon" aria-hidden="true">
                <?= smsIcon('search') ?>
            </div>
            <h3 class="club-empty-title">No clubs found</h3>
            <p class="club-empty-text">We couldn't find any clubs matching your search.</p>
            <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-directory.php" class="btn btn-outline-primary btn-sm">
                <?= smsIcon('refresh', ['class' => 'me-1']) ?> Clear Search
            </a>
        </div>
    <?php else: ?>
        <div class="club-empty-card">
            <div class="club-empty-icon" aria-hidden="true">
                <?= smsIcon('users-group') ?>
            </div>
            <h3 class="club-empty-title">No clubs available</h3>
            <p class="club-empty-text">There are currently no active clubs available for students.</p>
        </div>
    <?php endif; ?>
<?php else: ?>
    <!-- Responsive 3 / 2 / 1 Card Grid -->
    <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-4 mb-4 club-grid-container" id="clubGridContainer">
        <?php foreach ($clubList as $club): ?>
            <?php
            $clubId = (int) $club['id'];
            $clubInitials = cocurricularClubInitials($club['club_name']);
            $catIcon = cocurricularCategoryIcon($club['category']);
            $coverGradient = cocurricularCoverGradient($club['category'], $clubId);
            $membershipStatus = $isStudent ? ($studentMemberships[$clubId] ?? null) : null;
            ?>
            <div class="col">
                <div class="card cocurricular-card cocurricular-club-card club-card h-100"
                     data-club-id="<?= htmlspecialchars((string) $club['id']) ?>"
                     data-club-name="<?= htmlspecialchars($club['club_name']) ?>"
                     data-club-adviser="<?= htmlspecialchars($club['adviser']) ?>"
                     data-club-adviser-id="<?= htmlspecialchars((string) ($club['adviser_id'] ?? '')) ?>"
                     data-club-adviser-email="<?= htmlspecialchars((string) ($club['adviser_email'] ?? '')) ?>"
                     data-club-category="<?= htmlspecialchars($club['category']) ?>"
                     data-club-status="<?= htmlspecialchars($club['status']) ?>"
                     data-club-phone="<?= htmlspecialchars((string) ($club['contact_phone'] ?? '')) ?>"
                     data-club-description="<?= htmlspecialchars(strip_tags($club['description'])) ?>">
                    
                    <!-- Top Logo / Image Area -->
                    <div class="club-card-cover" style="--card-cover-bg: <?= $coverGradient ?>;">
                        <div class="club-card-cover-pattern" aria-hidden="true"></div>
                        <div class="club-card-category-chip">
                            <?= smsIcon($catIcon) ?>
                            <span><?= htmlspecialchars($club['category']) ?></span>
                        </div>
                        <div class="club-card-emblem-wrap">
                            <div class="club-card-emblem" aria-hidden="true">
                                <span class="club-card-initials"><?= htmlspecialchars($clubInitials) ?></span>
                            </div>
                        </div>
                    </div>

                    <!-- Card Body -->
                    <div class="card-body club-card-body d-flex flex-column">
                        <h3 class="club-card-title" title="<?= htmlspecialchars($club['club_name']) ?>"><?= htmlspecialchars($club['club_name']) ?></h3>
                        <p class="club-card-desc" title="<?= htmlspecialchars(strip_tags($club['description'])) ?>"><?= htmlspecialchars(strip_tags($club['description'])) ?></p>

                        <!-- Metadata Row -->
                        <div class="club-card-meta-box">
                            <div class="club-card-meta-line">
                                <span class="club-card-meta-item">
                                    <?= smsIcon('folder') ?>
                                    <span><?= htmlspecialchars($club['category']) ?></span>
                                </span>
                                <span class="club-card-meta-item">
                                    <?= smsIcon('users') ?>
                                    <span><?= htmlspecialchars((string) $club['member_count']) ?> members</span>
                                </span>
                            </div>
                            <div class="club-card-adviser">
                                <?= smsIcon('user-tie') ?>
                                <span class="text-muted">Adviser:</span>
                                <strong class="club-card-adviser-name" title="<?= htmlspecialchars($club['adviser']) ?>"><?= htmlspecialchars($club['adviser']) ?></strong>
                                <?php if (!empty($club['adviser_id'])): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle club-card-adviser-badge ms-auto" title="Verified Faculty Account" aria-label="Verified Faculty Account">
                                        <?= smsIcon('circle-check', ['class' => 'me-1']) ?>Faculty
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Status Badge Row -->
                        <div class="club-card-status-row">
                            <?php if ($club['status'] === 'Active'): ?>
                                <?php if ($membershipStatus === 'Approved'): ?>
                                    <span class="club-status-pill club-status-member cocurricular-status-badge">
                                        <?= smsIcon('circle-check') ?> Active Member
                                    </span>
                                <?php elseif ($membershipStatus === 'Pending'): ?>
                                    <span class="club-status-pill club-status-pending cocurricular-status-badge">
                                        <?= smsIcon('clock') ?> Application Pending
                                    </span>
                                <?php else: ?>
                                    <span class="club-status-pill club-status-open cocurricular-status-badge">
                                        <?= smsIcon('circle-check') ?> Open for Membership
                                    </span>
                                <?php endif; ?>
                            <?php elseif ($club['status'] === 'Pending'): ?>
                                <span class="club-status-pill club-status-pending cocurricular-status-badge">
                                    <?= smsIcon('clock') ?> Registration Pending
                                </span>
                            <?php else: ?>
                                <span class="club-status-pill club-status-closed cocurricular-status-badge">
                                    <?= smsIcon('ban') ?> Registration Closed
                                </span>
                            <?php endif; ?>

                            <?php if ($isOsaAdmin): ?>
                                <small class="text-muted ms-auto"><?= smsIcon('user-star', ['class' => 'me-1']) ?>Officers <?= count($club['officers']) ?></small>
                            <?php endif; ?>
                        </div>

                        <!-- Bottom Actions -->
                        <div class="club-card-actions">
                            <button type="button" class="btn btn-outline-primary btn-sm club-card-btn-view" data-cocurricular-club-id="<?= htmlspecialchars((string) $club['id']) ?>" aria-label="View details for <?= htmlspecialchars($club['club_name']) ?>">
                                <?= smsIcon('eye') ?> View Club
                            </button>

                            <?php if ($isStudent): ?>
                                <?php if ($membershipStatus === 'Approved'): ?>
                                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/my-club.php?club_id=<?= (int) $club['id'] ?>" class="btn btn-primary btn-sm club-card-btn-action" aria-label="Open workspace for <?= htmlspecialchars($club['club_name']) ?>">
                                        <?= smsIcon('school') ?> Workspace
                                    </a>
                                <?php elseif ($membershipStatus === 'Pending'): ?>
                                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/student-club-membership.php" class="btn btn-outline-warning btn-sm club-card-btn-action text-dark" aria-label="View application status for <?= htmlspecialchars($club['club_name']) ?>">
                                        <?= smsIcon('clock') ?> Status
                                    </a>
                                <?php elseif ($club['status'] === 'Active'): ?>
                                    <a href="<?= BASE_URL ?>/modules/cocurricular/pages/club-registration-portal.php?club_id=<?= (int) $club['id'] ?>" class="btn btn-primary btn-sm club-card-btn-action" aria-label="Join <?= htmlspecialchars($club['club_name']) ?>">
                                        <?= smsIcon('user-plus') ?> Join Club
                                    </a>
                                <?php else: ?>
                                    <button type="button" class="btn btn-secondary btn-sm club-card-btn-action" disabled aria-label="<?= htmlspecialchars($club['club_name']) ?> membership is closed">
                                        <?= smsIcon('lock') ?> Closed
                                    </button>
                                <?php endif; ?>
                            <?php elseif ($isOsaAdmin): ?>
                                <button type="button" class="btn btn-outline-secondary btn-sm btn-edit-club"
                                        data-club-id="<?= (int) $club['id'] ?>"
                                        data-club-name="<?= htmlspecialchars($club['club_name']) ?>"
                                        data-club-category="<?= htmlspecialchars($club['category']) ?>"
                                        data-club-description="<?= htmlspecialchars($club['description']) ?>"
                                        data-club-phone="<?= htmlspecialchars((string) ($club['contact_phone'] ?? '')) ?>"
                                        data-club-status="<?= htmlspecialchars($club['status']) ?>"
                                        data-current-adviser-id="<?= (int) ($club['adviser_id'] ?? 0) ?>"
                                        title="Edit club details"
                                        aria-label="Edit <?= htmlspecialchars($club['club_name']) ?>">
                                    <?= smsIcon('edit') ?> Edit
                                </button>
                                <button type="button" class="btn btn-primary btn-sm btn-assign-adviser"
                                        data-club-id="<?= (int) $club['id'] ?>"
                                        data-club-name="<?= htmlspecialchars($club['club_name']) ?>"
                                        data-club-category="<?= htmlspecialchars($club['category']) ?>"
                                        data-current-adviser-id="<?= (int) ($club['adviser_id'] ?? 0) ?>"
                                        data-current-adviser-name="<?= htmlspecialchars($club['adviser']) ?>"
                                        data-current-adviser-email="<?= htmlspecialchars((string) ($club['adviser_email'] ?? '')) ?>"
                                        title="Assign or reassign faculty adviser"
                                        aria-label="Assign adviser for <?= htmlspecialchars($club['club_name']) ?>">
                                    <?= smsIcon('user-tie') ?> Assign
                                </button>
                                <?php if ($club['status'] === 'Active'): ?>
                                    <form method="POST" action="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>" class="d-inline" onsubmit="return confirm('Deactivate this club? It will not be open for new student registrations.');">
                                        <input type="hidden" name="action" value="set_club_status">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrfToken') ? csrfToken() : '') ?>">
                                        <input type="hidden" name="club_id" value="<?= (int) $club['id'] ?>">
                                        <input type="hidden" name="new_status" value="Inactive">
                                        <button type="submit" class="btn btn-outline-danger btn-sm" title="Deactivate club">
                                            <?= smsIcon('ban') ?>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <form method="POST" action="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>" class="d-inline">
                                        <input type="hidden" name="action" value="set_club_status">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrfToken') ? csrfToken() : '') ?>">
                                        <input type="hidden" name="club_id" value="<?= (int) $club['id'] ?>">
                                        <input type="hidden" name="new_status" value="Active">
                                        <button type="submit" class="btn btn-outline-success btn-sm" title="Activate club">
                                            <?= smsIcon('check') ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>


<div class="modal fade cocurricular-modal" id="cocurricularClubDetailModal" tabindex="-1" aria-labelledby="cocurricularClubDetailModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg cocurricular-modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="cocurricularClubDetailModalLabel" data-club-name>Club Details</h5>
                    <p class="small text-muted mb-0"><span data-club-category></span> · <span data-club-status class="badge"></span></p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body cocurricular-modal-body">
                <div class="row g-4">
                    <div class="col-lg-7">
                        <h6 class="mb-3">About this club</h6>
                        <p data-club-description class="mb-4"></p>
                        <ul class="list-unstyled cocurricular-detail-list mb-0">
                            <li><strong>Adviser:</strong> <span data-club-adviser></span></li>
                            <li><strong>Email:</strong> <span data-club-email></span></li>
                            <li><strong>Contact:</strong> <span data-club-contact></span></li>
                            <li><strong>Current members:</strong> <span data-club-members></span></li>
                        </ul>
                    </div>
                    <div class="col-lg-5">
                        <h6 class="mb-3">Club officers</h6>
                        <ul class="list-unstyled cocurricular-detail-list" data-club-officers></ul>
                        <?php if ($isStudent): ?>
                            <div class="mt-4">
                                <a href="#" class="btn btn-primary w-100" data-join-href data-base-url="<?= htmlspecialchars(BASE_URL) ?>">Join Club</a>
                            </div>
                        <?php elseif ($isOsaAdmin): ?>
                            <div class="mt-4">
                                <button type="button" class="btn btn-primary w-100" id="detailModalAssignBtn">
                                    <i class="fas fa-user-tie me-1"></i> Assign Faculty Adviser
                                </button>
                                <button type="button" class="btn btn-outline-secondary w-100 mt-2" id="detailModalEditBtn">
                                    <i class="fas fa-edit me-1"></i> Edit Club Details
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($isOsaAdmin): ?>
<!-- Create Club Modal -->
<div class="modal fade cocurricular-modal" id="cocurricularCreateClubModal" tabindex="-1" aria-labelledby="cocurricularCreateClubModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form id="cocurricularCreateClubForm" method="POST" action="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
                <input type="hidden" name="action" value="create_club">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrfToken') ? csrfToken() : '') ?>">

                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="cocurricularCreateClubModalLabel">Create New Club / Organization</h5>
                        <p class="small text-muted mb-0">Register a new recognized organization in the Co-Curricular module.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-7">
                            <label for="createClubName" class="form-label fw-semibold">Club Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="createClubName" name="club_name" maxlength="191" required placeholder="e.g. Computer Science Society">
                        </div>
                        <div class="col-md-5">
                            <label for="createCategory" class="form-label fw-semibold">Category <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="createCategory" name="category" list="cocurricularCategoryOptions" maxlength="120" required placeholder="e.g. Academic, Socio-Cultural">
                            <datalist id="cocurricularCategoryOptions">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat) ?>">
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="col-12">
                            <label for="createDescription" class="form-label fw-semibold">Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="createDescription" name="description" rows="4" required placeholder="Describe the mission, objectives, and activities of this student organization..."></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="createContactPhone" class="form-label fw-semibold">Contact Phone</label>
                            <input type="text" class="form-control" id="createContactPhone" name="contact_phone" maxlength="60" placeholder="e.g. 0917-123-4567">
                        </div>
                        <div class="col-md-6">
                            <label for="createStatus" class="form-label fw-semibold">Initial Status <span class="text-danger">*</span></label>
                            <select class="form-select" id="createStatus" name="status" required>
                                <option value="Active" selected>Active (Available for student registrations)</option>
                                <option value="Pending">Pending (Under review)</option>
                                <option value="Inactive">Inactive (Disabled)</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="createFacultyAdviser" class="form-label fw-semibold">Faculty Adviser</label>
                            <select class="form-select" id="createFacultyAdviser" name="faculty_user_id">
                                <option value="0">-- Leave Unassigned (Assign Later) --</option>
                                <?php foreach ($facultyList as $fac): ?>
                                    <option value="<?= (int) $fac['id'] ?>">
                                        <?= htmlspecialchars($fac['full_name']) ?> — <?= htmlspecialchars($fac['role_label']) ?> (<?= htmlspecialchars($fac['email']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text small">
                                <i class="fas fa-info-circle me-1"></i>You can assign an eligible faculty adviser now or anytime later.
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-plus-circle me-1"></i> Create Club
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Club Modal -->
<div class="modal fade cocurricular-modal" id="cocurricularEditClubModal" tabindex="-1" aria-labelledby="cocurricularEditClubModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form id="cocurricularEditClubForm" method="POST" action="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
                <input type="hidden" name="action" value="edit_club">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrfToken') ? csrfToken() : '') ?>">
                <input type="hidden" name="club_id" id="editModalClubId" value="">

                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="cocurricularEditClubModalLabel">Edit Student Club</h5>
                        <p class="small text-muted mb-0" id="editModalSubtitle">Update club details, status, or adviser assignment.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-7">
                            <label for="editClubName" class="form-label fw-semibold">Club Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="editClubName" name="club_name" maxlength="191" required>
                        </div>
                        <div class="col-md-5">
                            <label for="editCategory" class="form-label fw-semibold">Category <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="editCategory" name="category" list="cocurricularCategoryOptions" maxlength="120" required>
                        </div>
                        <div class="col-12">
                            <label for="editDescription" class="form-label fw-semibold">Description <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="editDescription" name="description" rows="4" required></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="editContactPhone" class="form-label fw-semibold">Contact Phone</label>
                            <input type="text" class="form-control" id="editContactPhone" name="contact_phone" maxlength="60">
                        </div>
                        <div class="col-md-6">
                            <label for="editStatus" class="form-label fw-semibold">Status <span class="text-danger">*</span></label>
                            <select class="form-select" id="editStatus" name="status" required>
                                <option value="Active">Active</option>
                                <option value="Pending">Pending</option>
                                <option value="Inactive">Inactive</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="editFacultyAdviser" class="form-label fw-semibold">Assigned Faculty Adviser</label>
                            <select class="form-select" id="editFacultyAdviser" name="faculty_user_id">
                                <option value="0">-- Unassigned / Remove Adviser --</option>
                                <?php foreach ($facultyList as $fac): ?>
                                    <option value="<?= (int) $fac['id'] ?>">
                                        <?= htmlspecialchars($fac['full_name']) ?> — <?= htmlspecialchars($fac['role_label']) ?> (<?= htmlspecialchars($fac['email']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save me-1"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Assign Faculty Adviser Modal -->
<div class="modal fade cocurricular-modal" id="cocurricularAssignAdviserModal" tabindex="-1" aria-labelledby="cocurricularAssignAdviserModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="cocurricularAssignAdviserForm" method="POST" action="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>">
                <input type="hidden" name="action" value="assign_adviser">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrfToken') ? csrfToken() : '') ?>">
                <input type="hidden" name="club_id" id="assignModalClubId" value="">

                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="cocurricularAssignAdviserModalLabel">Assign Faculty Adviser</h5>
                        <p class="small text-muted mb-0" id="assignModalClubSubtitle">Select a verified faculty account from the system.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="assignAdviserAlert" class="alert d-none mb-3" role="alert"></div>

                    <div class="card bg-light border-0 mb-3">
                        <div class="card-body p-3">
                            <div class="small text-muted mb-1">Target Club</div>
                            <h6 class="fw-bold mb-1" id="assignModalClubName">-</h6>
                            <div class="small text-muted" id="assignModalClubMeta">-</div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small text-muted mb-1">Current Assigned Adviser</label>
                        <div class="p-2 border rounded bg-white small d-flex align-items-center justify-content-between" id="assignModalCurrentBox">
                            <div>
                                <strong id="assignModalCurrentName">None</strong>
                                <span class="text-muted d-block" id="assignModalCurrentEmail">No email on record</span>
                            </div>
                            <span id="assignModalCurrentBadge" class="badge bg-secondary-subtle text-secondary border">Unassigned</span>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="facultyAdviserSelect" class="form-label fw-semibold">Select Faculty Adviser <span class="text-danger">*</span></label>
                        <select class="form-select" id="facultyAdviserSelect" name="faculty_user_id" required>
                            <option value="">-- Select an active Faculty member --</option>
                            <?php foreach ($facultyList as $fac): ?>
                                <option value="<?= (int) $fac['id'] ?>">
                                    <?= htmlspecialchars($fac['full_name']) ?> — <?= htmlspecialchars($fac['role_label']) ?> (<?= htmlspecialchars($fac['email']) ?>)
                                </option>
                            <?php endforeach; ?>
                            <option value="0">-- Remove / Unassign Adviser --</option>
                        </select>
                        <div class="form-text small">
                            <i class="fas fa-info-circle me-1"></i>Retrieved from system faculty accounts in <code>sms2_db.users</code>.
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="assignSubmitBtn">
                        <i class="fas fa-save me-1"></i> Save Adviser Assignment
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
    window.cocurricularClubs = <?= json_encode($clubList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    window.cocurricularIsOsaAdmin = <?= $isOsaAdmin ? 'true' : 'false' ?>;
    window.cocurricularIsStudent = <?= $isStudent ? 'true' : 'false' ?>;
    window.cocurricularStudentMemberships = <?= json_encode($studentMemberships, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    // Resilient inline handler for Club Details modal so student view never breaks if static asset fails
    (function () {
        function initClubDetailModal() {
            var clubs = window.cocurricularClubs || [];
            var modalEl = document.getElementById('cocurricularClubDetailModal');
            if (!modalEl || typeof bootstrap === 'undefined') return;

            function formatList(items) {
                if (!Array.isArray(items) || items.length === 0) {
                    return '<span class="text-muted">No officers listed.</span>';
                }
                return items.map(function (officer) {
                    return '<li class="mb-2"><strong>' + officer.position + '</strong>: ' + officer.officer_name + '</li>';
                }).join('');
            }

            document.querySelectorAll('[data-cocurricular-club-id]').forEach(function (button) {
                if (button.dataset.modalBound) return;
                button.dataset.modalBound = 'true';
                button.addEventListener('click', function (e) {
                    e.preventDefault();
                    var clubId = button.getAttribute('data-cocurricular-club-id');
                    var club = clubs.find(function (c) {
                        return parseInt(c.id, 10) === parseInt(clubId, 10);
                    });
                    if (!club) return;

                    var nameEl = modalEl.querySelector('[data-club-name]');
                    var catEl = modalEl.querySelector('[data-club-category]');
                    var statEl = modalEl.querySelector('[data-club-status]');
                    var descEl = modalEl.querySelector('[data-club-description]');
                    var advEl = modalEl.querySelector('[data-club-adviser]');
                    var emailEl = modalEl.querySelector('[data-club-email]');
                    var phoneEl = modalEl.querySelector('[data-club-contact]');
                    var memEl = modalEl.querySelector('[data-club-members]');
                    var offEl = modalEl.querySelector('[data-club-officers]');
                    var joinBtn = modalEl.querySelector('[data-join-href]');

                    if (nameEl) nameEl.textContent = club.club_name || 'Club details';
                    if (catEl) catEl.textContent = club.category || 'N/A';
                    if (statEl) {
                        statEl.textContent = club.status || 'N/A';
                        statEl.className = 'badge rounded-pill bg-' + (club.status === 'Active' ? 'success' : club.status === 'Pending' ? 'warning' : 'secondary') + ' text-uppercase';
                    }
                    if (descEl) descEl.textContent = club.description || 'No description available.';
                    if (advEl) advEl.textContent = club.adviser || 'N/A';
                    if (emailEl) emailEl.textContent = club.adviser_email || 'N/A';
                    if (phoneEl) phoneEl.textContent = club.contact_phone || 'N/A';
                    if (memEl) memEl.textContent = typeof club.member_count !== 'undefined' ? club.member_count : '0';
                    if (offEl) offEl.innerHTML = formatList(club.officers || []);

                    if (!window.cocurricularIsStudent) {
                        if (joinBtn) {
                            joinBtn.remove();
                        }
                    } else if (joinBtn) {
                        var baseUrl = joinBtn.getAttribute('data-base-url') || '<?= BASE_URL ?>';
                        var numClubId = parseInt(club.id, 10);
                        var studentStatus = (window.cocurricularStudentMemberships && typeof window.cocurricularStudentMemberships[numClubId] !== 'undefined')
                            ? window.cocurricularStudentMemberships[numClubId]
                            : null;

                        if (studentStatus === 'Approved') {
                            joinBtn.href = baseUrl + '/modules/cocurricular/pages/my-club.php?club_id=' + encodeURIComponent(club.id);
                            joinBtn.className = 'btn btn-primary';
                            joinBtn.removeAttribute('aria-disabled');
                            joinBtn.innerHTML = '<i class="fas fa-door-open me-1" aria-hidden="true"></i> Open Workspace';
                        } else if (studentStatus === 'Pending') {
                            joinBtn.href = baseUrl + '/modules/cocurricular/pages/student-club-membership.php';
                            joinBtn.className = 'btn btn-outline-warning text-dark';
                            joinBtn.removeAttribute('aria-disabled');
                            joinBtn.innerHTML = '<i class="fas fa-clock me-1" aria-hidden="true"></i> Application Pending';
                        } else if (club.status !== 'Active') {
                            joinBtn.href = '#';
                            joinBtn.className = 'btn btn-secondary disabled';
                            joinBtn.setAttribute('aria-disabled', 'true');
                            joinBtn.textContent = 'Not open for registration';
                        } else {
                            joinBtn.href = baseUrl + '/modules/cocurricular/pages/club-registration-portal.php?club_id=' + encodeURIComponent(club.id);
                            joinBtn.className = 'btn btn-primary';
                            joinBtn.removeAttribute('aria-disabled');
                            joinBtn.innerHTML = '<i class="fas fa-user-plus me-1" aria-hidden="true"></i> Join Club';
                        }
                    }

                    var detailModal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
                    detailModal.show();
                });
            });
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initClubDetailModal);
        } else {
            initClubDetailModal();
        }
    })();
</script>
<script src="<?= BASE_URL ?>/modules/cocurricular/assets/js/cocurricular.js"></script>

<?php if ($isOsaAdmin): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var assignModalEl = document.getElementById('cocurricularAssignAdviserModal');
    var detailModalEl = document.getElementById('cocurricularClubDetailModal');
    if (!assignModalEl || typeof bootstrap === 'undefined') {
        return;
    }

    var assignModal = new bootstrap.Modal(assignModalEl);
    var detailModal = detailModalEl ? bootstrap.Modal.getInstance(detailModalEl) || new bootstrap.Modal(detailModalEl) : null;

    var form = document.getElementById('cocurricularAssignAdviserForm');
    var clubIdInput = document.getElementById('assignModalClubId');
    var clubNameEl = document.getElementById('assignModalClubName');
    var clubMetaEl = document.getElementById('assignModalClubMeta');
    var curNameEl = document.getElementById('assignModalCurrentName');
    var curEmailEl = document.getElementById('assignModalCurrentEmail');
    var curBadgeEl = document.getElementById('assignModalCurrentBadge');
    var facultySelect = document.getElementById('facultyAdviserSelect');
    var alertBox = document.getElementById('assignAdviserAlert');
    var submitBtn = document.getElementById('assignSubmitBtn');
    var activeInspectedClubId = null;

    function openAssignModalForClub(clubData) {
        if (!clubData) return;

        activeInspectedClubId = clubData.id;
        clubIdInput.value = clubData.id;
        clubNameEl.textContent = clubData.club_name || '-';
        clubMetaEl.textContent = (clubData.category || 'Category') + ' · Status: ' + (clubData.status || 'Active');

        var adviserName = clubData.adviser || 'None';
        var adviserEmail = clubData.adviser_email || 'No email on record';
        var adviserId = parseInt(clubData.adviser_id, 10) || 0;

        curNameEl.textContent = adviserName;
        curEmailEl.textContent = adviserEmail;

        if (adviserId > 0) {
            curBadgeEl.className = 'badge bg-success-subtle text-success border border-success-subtle';
            curBadgeEl.textContent = 'Faculty Assigned';
            facultySelect.value = String(adviserId);
        } else {
            curBadgeEl.className = 'badge bg-secondary-subtle text-secondary border';
            curBadgeEl.textContent = (adviserName && adviserName !== 'None') ? 'External / Legacy' : 'Unassigned';
            facultySelect.value = '';
        }

        alertBox.className = 'alert d-none mb-3';
        alertBox.textContent = '';
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fas fa-save me-1"></i> Save Adviser Assignment';

        assignModal.show();
    }

    // Attach click listeners to all "Assign Adviser" buttons on cards
    document.querySelectorAll('.btn-assign-adviser').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var clubId = btn.getAttribute('data-club-id');
            var club = (window.cocurricularClubs || []).find(function (c) {
                return parseInt(c.id, 10) === parseInt(clubId, 10);
            });
            if (!club) {
                club = {
                    id: clubId,
                    club_name: btn.getAttribute('data-club-name'),
                    category: btn.getAttribute('data-club-category'),
                    adviser_id: btn.getAttribute('data-current-adviser-id'),
                    adviser: btn.getAttribute('data-current-adviser-name'),
                    adviser_email: btn.getAttribute('data-current-adviser-email')
                };
            }
            openAssignModalForClub(club);
        });
    });

    // Listen to View Details modal's Assign button
    var detailModalAssignBtn = document.getElementById('detailModalAssignBtn');
    if (detailModalAssignBtn) {
        detailModalAssignBtn.addEventListener('click', function () {
            var detailModalLabel = document.getElementById('cocurricularClubDetailModalLabel');
            var inspectedName = detailModalLabel ? detailModalLabel.textContent.trim() : '';
            var club = (window.cocurricularClubs || []).find(function (c) {
                return c.club_name === inspectedName;
            });
            if (club) {
                if (detailModal) {
                    detailModal.hide();
                }
                setTimeout(function () {
                    openAssignModalForClub(club);
                }, 300);
            }
        });
    }

    // Handle AJAX Form Submission
    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();

            var clubId = clubIdInput.value;
            var facultyId = facultySelect.value;
            var csrfToken = form.querySelector('input[name="csrf_token"]').value;

            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving...';

            fetch('<?= BASE_URL ?>/modules/cocurricular/endpoints/assign-adviser.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    action: 'assign',
                    club_id: parseInt(clubId, 10),
                    faculty_user_id: parseInt(facultyId, 10),
                    csrf_token: csrfToken
                })
            })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, data: data };
                });
            })
            .then(function (result) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fas fa-save me-1"></i> Save Adviser Assignment';

                if (result.ok && result.data.success) {
                    alertBox.className = 'alert alert-success mb-3';
                    alertBox.textContent = result.data.message || 'Adviser assigned successfully.';

                    var updatedClub = result.data.club;
                    var assignedAdviser = result.data.adviser;

                    // Update cached club in window.cocurricularClubs
                    if (updatedClub && Array.isArray(window.cocurricularClubs)) {
                        var idx = window.cocurricularClubs.findIndex(function (c) {
                            return parseInt(c.id, 10) === parseInt(clubId, 10);
                        });
                        if (idx !== -1) {
                            window.cocurricularClubs[idx].adviser = updatedClub.adviser;
                            window.cocurricularClubs[idx].adviser_id = updatedClub.adviser_id;
                            window.cocurricularClubs[idx].adviser_email = updatedClub.adviser_email;
                        }
                    }

                    // Update DOM card
                    var cardEl = document.querySelector('.cocurricular-club-card[data-club-id="' + clubId + '"]');
                    if (cardEl) {
                        cardEl.dataset.clubAdviser = updatedClub ? updatedClub.adviser : (assignedAdviser ? assignedAdviser.full_name : '');
                        cardEl.dataset.clubAdviserId = updatedClub ? updatedClub.adviser_id : (assignedAdviser ? assignedAdviser.id : '');
                        var nameSpan = cardEl.querySelector('.club-card-adviser-name');
                        if (nameSpan) {
                            nameSpan.textContent = updatedClub ? updatedClub.adviser : (assignedAdviser ? assignedAdviser.full_name : 'None');
                        }
                        var badgeEl = cardEl.querySelector('.club-card-adviser-badge');
                        if (updatedClub && updatedClub.adviser_id > 0) {
                            if (!badgeEl) {
                                var badgeContainer = cardEl.querySelector('.club-card-adviser') || cardEl.querySelector('.small .d-flex');
                                if (badgeContainer) {
                                    badgeEl = document.createElement('span');
                                    badgeEl.className = 'badge bg-success-subtle text-success border border-success-subtle club-card-adviser-badge ms-auto';
                                    badgeEl.title = 'Verified Faculty Account';
                                    badgeEl.innerHTML = '<i class="ti ti-circle-check me-1"></i>Faculty';
                                    badgeContainer.appendChild(badgeEl);
                                }
                            }
                        } else if (badgeEl) {
                            badgeEl.remove();
                        }

                        // Update assign button attributes
                        var assignBtn = cardEl.querySelector('.btn-assign-adviser');
                        if (assignBtn && updatedClub) {
                            assignBtn.setAttribute('data-current-adviser-id', updatedClub.adviser_id || '');
                            assignBtn.setAttribute('data-current-adviser-name', updatedClub.adviser || '');
                            assignBtn.setAttribute('data-current-adviser-email', updatedClub.adviser_email || '');
                        }
                    }

                    // Auto dismiss modal after 1.2s
                    setTimeout(function () {
                        assignModal.hide();
                    }, 1200);
                } else {
                    alertBox.className = 'alert alert-danger mb-3';
                    alertBox.textContent = result.data.message || 'Failed to save adviser assignment.';
                }
            })
            .catch(function (err) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fas fa-save me-1"></i> Save Adviser Assignment';
                alertBox.className = 'alert alert-danger mb-3';
                alertBox.textContent = 'A network or server error occurred. Please try again.';
            });
        });
    }

    // Wire Edit Club Modal
    var editModalEl = document.getElementById('cocurricularEditClubModal');
    var editModal = editModalEl ? bootstrap.Modal.getInstance(editModalEl) || new bootstrap.Modal(editModalEl) : null;

    function openEditModalForClub(clubData) {
        if (!clubData || !editModal) return;
        var editClubId = document.getElementById('editModalClubId');
        var editClubName = document.getElementById('editClubName');
        var editCategory = document.getElementById('editCategory');
        var editDescription = document.getElementById('editDescription');
        var editContactPhone = document.getElementById('editContactPhone');
        var editStatus = document.getElementById('editStatus');
        var editFacultyAdviser = document.getElementById('editFacultyAdviser');
        var editModalSubtitle = document.getElementById('editModalSubtitle');

        if (editClubId) editClubId.value = clubData.id;
        if (editClubName) editClubName.value = clubData.club_name || '';
        if (editCategory) editCategory.value = clubData.category || '';
        if (editDescription) editDescription.value = clubData.description || '';
        if (editContactPhone) editContactPhone.value = clubData.contact_phone || '';
        if (editStatus) editStatus.value = clubData.status || 'Active';
        if (editFacultyAdviser) editFacultyAdviser.value = String(parseInt(clubData.adviser_id, 10) || 0);
        if (editModalSubtitle) editModalSubtitle.textContent = 'Editing ' + (clubData.club_name || 'Club') + ' (ID: ' + clubData.id + ')';

        editModal.show();
    }

    document.querySelectorAll('.btn-edit-club').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var clubId = btn.getAttribute('data-club-id');
            var club = (window.cocurricularClubs || []).find(function (c) {
                return parseInt(c.id, 10) === parseInt(clubId, 10);
            });
            if (!club) {
                club = {
                    id: clubId,
                    club_name: btn.getAttribute('data-club-name'),
                    category: btn.getAttribute('data-club-category'),
                    description: btn.getAttribute('data-club-description'),
                    contact_phone: btn.getAttribute('data-club-phone'),
                    status: btn.getAttribute('data-club-status'),
                    adviser_id: btn.getAttribute('data-current-adviser-id')
                };
            }
            openEditModalForClub(club);
        });
    });

    var detailModalEditBtn = document.getElementById('detailModalEditBtn');
    if (detailModalEditBtn) {
        detailModalEditBtn.addEventListener('click', function () {
            var detailModalLabel = document.getElementById('cocurricularClubDetailModalLabel');
            var inspectedName = detailModalLabel ? detailModalLabel.textContent.trim() : '';
            var club = (window.cocurricularClubs || []).find(function (c) {
                return c.club_name === inspectedName;
            });
            if (club) {
                if (detailModal) {
                    detailModal.hide();
                }
                setTimeout(function () {
                    openEditModalForClub(club);
                }, 300);
            }
        });
    }
});
</script>
<?php endif; ?>

</div>
<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
