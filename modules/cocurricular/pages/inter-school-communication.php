<?php
/**
 * SMS 2 - Inter-club Communication
 * Module: Co-Curricular (Task E — Submodule #8)
 *
 * Role-based Inter-club Messaging, Joint Event Collaboration Threads,
 * OSA Broadcasts, Read Receipts, and Secure Attachment Sharing.
 *  - OSA / Superadmin : Full oversight, direct messaging, and Campus-Wide Club Broadcasts
 *  - Faculty Adviser  : Club-scoped Inbox/Sent/Replies with other student organizations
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
$isFacultyUser = !$isOsaAdmin && $roleKey !== 'student' && (
    in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true)
    || (function_exists('cocurricularIsValidFacultyUser') && cocurricularIsValidFacultyUser($currentUserId))
);

if (!$isOsaAdmin && !$isFacultyUser) {
    http_response_code(403);
    exit('Unauthorized: Inter-club Communication is restricted to Administrators, Staff, and Faculty Advisers.');
}

$allActiveClubs = cocurricularFetchClubs('', 'Active');
$myClubs = $isOsaAdmin
    ? $allActiveClubs
    : cocurricularGetClubsForFacultyAdviser($currentUserId);
$facultyClubIds = $isFacultyUser ? array_map(static fn (array $c): int => (int) $c['id'], $myClubs) : [];

// Secure Attachment Download (?download_attachment=MSG_ID)
$downloadMsgId = (int) ($_GET['download_attachment'] ?? 0);
if ($downloadMsgId > 0) {
    $pdo = cocurricularDb();
    $mStmt = $pdo ? $pdo->prepare('SELECT * FROM interclub_messages WHERE id = ? LIMIT 1') : null;
    if (!$mStmt) {
        http_response_code(500);
        exit('Database unavailable.');
    }
    $mStmt->execute([$downloadMsgId]);
    $msgRow = $mStmt->fetch(PDO::FETCH_ASSOC);
    if (!$msgRow) {
        http_response_code(404);
        exit('Attachment not found.');
    }
    $thDetails = cocurricularGetInterclubThreadDetails((int) $msgRow['thread_id']);
    if (!$thDetails || !cocurricularCanAccessInterclubThread($thDetails, $currentUserId, $isOsaAdmin, $facultyClubIds)) {
        http_response_code(403);
        exit('Unauthorized.');
    }
    $storedPath = ltrim(str_replace('\\', '/', trim((string) ($msgRow['attachment_path'] ?? ''))), '/');
    if ($storedPath === '' || !str_starts_with($storedPath, 'cocurricular_interclub/')) {
        http_response_code(404);
        exit('Attachment missing.');
    }
    $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
    $filePath = realpath(ROOT_PATH . '/storage/uploads/' . $storedPath);
    if ($uploadsRoot === false || $filePath === false || !is_file($filePath)
        || strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) !== 0) {
        http_response_code(404);
        exit('Attachment file not found.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(403);
        exit('Unsupported attachment format.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($filePath));
    header('Content-Disposition: inline; filename="' . basename($filePath) . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($filePath);
    exit;
}

$filterFolder = trim((string) ($_GET['folder'] ?? 'all'));
$filterType = trim((string) ($_GET['thread_type'] ?? ''));
$filterSearch = trim((string) ($_GET['search'] ?? ''));
$selectedThreadId = (int) ($_GET['thread_id'] ?? 0);

$notice = '';
$noticeType = 'success';
if (!empty($_SESSION['cocurricular_interclub_flash'])) {
    $notice = (string) ($_SESSION['cocurricular_interclub_flash']['message'] ?? '');
    $noticeType = (string) ($_SESSION['cocurricular_interclub_flash']['type'] ?? 'success');
    unset($_SESSION['cocurricular_interclub_flash']);
}

$redirectWithFlash = static function (string $message, string $type, int $threadId = 0): void {
    $_SESSION['cocurricular_interclub_flash'] = ['message' => $message, 'type' => $type];
    $query = $threadId > 0 ? ('?thread_id=' . $threadId) : '';
    header('Location: ' . BASE_URL . '/modules/cocurricular/pages/inter-school-communication.php' . $query, true, 303);
    exit;
};

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf($_POST['csrf_token'] ?? null);
    $action = trim((string) ($_POST['action'] ?? ''));

    $handleOptionalAttachment = static function (string $fieldName): array {
        if (!isset($_FILES[$fieldName]) || empty($_FILES[$fieldName]['name'])) {
            return ['ok' => true, 'path' => ''];
        }
        $upload = smsSecureUpload($_FILES[$fieldName], [
            'subdir'    => 'cocurricular_interclub',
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
            return ['ok' => false, 'error' => 'Attachment: ' . (string) $upload['error']];
        }
        return ['ok' => true, 'path' => 'cocurricular_interclub/' . $upload['stored_name']];
    };

    if ($action === 'create_thread') {
        $att = $handleOptionalAttachment('attachment_file');
        if (!$att['ok']) {
            $notice = (string) $att['error'];
            $noticeType = 'danger';
        } else {
            $res = cocurricularCreateInterclubThread([
                'sender_club_id'  => (int) ($_POST['sender_club_id'] ?? 0),
                'subject'         => (string) ($_POST['subject'] ?? ''),
                'thread_type'     => (string) ($_POST['thread_type'] ?? 'Collaboration'),
                'message'         => (string) ($_POST['message'] ?? ''),
                'target_club_ids' => isset($_POST['target_club_ids']) && is_array($_POST['target_club_ids']) ? $_POST['target_club_ids'] : [],
                'is_broadcast'    => !empty($_POST['is_broadcast']),
                'attachment_path' => (string) $att['path'],
            ], $currentUserId, $isOsaAdmin);

            if ($res['success']) {
                $redirectWithFlash($res['message'], 'success', (int) ($res['thread_id'] ?? 0));
            }
            $notice = (string) $res['message'];
            $noticeType = 'danger';
        }
    } elseif ($action === 'reply_thread') {
        $tid = (int) ($_POST['thread_id'] ?? $selectedThreadId);
        $att = $handleOptionalAttachment('reply_attachment');
        if (!$att['ok']) {
            $notice = (string) $att['error'];
            $noticeType = 'danger';
        } else {
            $res = cocurricularReplyInterclubThread(
                $tid,
                (int) ($_POST['sender_club_id'] ?? 0),
                (string) ($_POST['message'] ?? ''),
                (string) $att['path'],
                $currentUserId,
                $isOsaAdmin,
                $facultyClubIds
            );
            $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $tid);
        }
    } elseif ($action === 'toggle_status') {
        $tid = (int) ($_POST['thread_id'] ?? $selectedThreadId);
        $res = cocurricularSetInterclubThreadStatus(
            $tid,
            (string) ($_POST['new_status'] ?? 'Closed'),
            $currentUserId,
            $isOsaAdmin,
            $facultyClubIds
        );
        $redirectWithFlash($res['message'], $res['success'] ? 'success' : 'danger', $tid);
    }
}

$threads = cocurricularFetchInterclubThreads([
    'folder'      => $filterFolder,
    'thread_type' => $filterType,
    'search'      => $filterSearch,
], $isFacultyUser ? $currentUserId : null, $facultyClubIds);

$activeThreadDetails = null;
if ($selectedThreadId > 0) {
    $activeThreadDetails = cocurricularGetInterclubThreadDetails($selectedThreadId, $facultyClubIds, true);
    if (!$activeThreadDetails) {
        http_response_code(404);
        exit('Conversation thread not found.');
    }
    if (!cocurricularCanAccessInterclubThread($activeThreadDetails, $currentUserId, $isOsaAdmin, $facultyClubIds)) {
        http_response_code(403);
        exit('Unauthorized: You do not have access to this inter-club conversation.');
    }
} elseif (!empty($threads)) {
    $firstId = (int) $threads[0]['id'];
    $activeThreadDetails = cocurricularGetInterclubThreadDetails($firstId, $facultyClubIds, true);
    $selectedThreadId = $firstId;
}

$typeBadge = static function (string $t): string {
    return match ($t) {
        'Joint Event'     => 'bg-success',
        'Official Notice' => 'bg-primary',
        'Inquiry'         => 'bg-warning text-dark',
        default           => 'bg-info text-dark',
    };
};

$pageTitle = 'Inter-club Communication';
if ($isFacultyUser) {
    $activeModule = 'faculty';
    $activePage = 'inter-school-communication';
    $breadcrumbs = [
        ['label' => 'Faculty Portal', 'url' => BASE_URL . '/modules/faculty/index.php'],
        ['label' => 'Assigned Club', 'url' => BASE_URL . '/modules/cocurricular/pages/faculty-adviser.php'],
        ['label' => 'Inter-club Communication', 'url' => null],
    ];
} else {
    $activeModule = 'cocurricular';
    $activePage = 'inter-school-communication';
    $breadcrumbs = [
        ['label' => 'Co-Curricular', 'url' => BASE_URL . '/modules/cocurricular/index.php'],
        ['label' => 'Inter-club Communication', 'url' => null],
    ];
}

require_once __DIR__ . '/../../../includes/breadcrumbs.php';
require_once __DIR__ . '/../../../includes/layout-start.php';
require_once __DIR__ . '/../includes/cocurricular-ui.php';
cocurricularUiStylesheetTags();
renderBreadcrumbs($breadcrumbs);

$icTotal      = count($threads);
$icOpen       = count(array_filter($threads, static fn (array $t): bool => (string) ($t['status'] ?? 'Open') === 'Open'));
$icUnread     = count(array_filter($threads, static fn (array $t): bool => !empty($t['has_unread'])));
$icBroadcasts = count(array_filter($threads, static fn (array $t): bool => !empty($t['is_broadcast'])));
?>

<div class="cc-page">
    <?php cocurricularRenderSubnav('inter-school-communication'); ?>

    <header class="cc-hero">
        <div class="cc-hero-inner">
            <div class="cc-hero-copy">
                <div class="cc-hero-eyebrow">
                    <i class="fas fa-comments"></i> Co-Curricular &middot; Collaboration Hub
                </div>
                <h1 class="cc-hero-title">Inter-club Communication</h1>
                <p class="cc-hero-subtitle">
                    <?= $isOsaAdmin
                        ? 'Coordinate joint club events, broadcast campus-wide advisories to all active organizations, and oversee inter-club threads.'
                        : 'Connect with other student clubs for joint events, resource sharing, and inter-club collaboration.' ?>
                </p>
            </div>
            <div class="cc-hero-actions">
                <?php if ($isOsaAdmin || !empty($myClubs)): ?>
                    <button type="button" class="cc-btn-gold" data-bs-toggle="modal" data-bs-target="#composeInterclubModal">
                        <i class="fas fa-paper-plane"></i> <?= $isOsaAdmin ? 'Compose / Broadcast' : 'New Message' ?>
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

    <!-- KPI Strip -->
    <div class="cc-kpi-grid">
        <div class="cc-kpi-card tone-primary">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Total Threads</div>
                <div class="cc-kpi-value"><?= $icTotal ?></div>
                <div class="cc-kpi-sub">Active &amp; archived discussions</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-comments"></i></div>
        </div>
        <div class="cc-kpi-card tone-success">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Open Discussions</div>
                <div class="cc-kpi-value"><?= $icOpen ?></div>
                <div class="cc-kpi-sub">Accepting replies</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-envelope-open-text"></i></div>
        </div>
        <div class="cc-kpi-card tone-warning">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Unread Threads</div>
                <div class="cc-kpi-value"><?= $icUnread ?></div>
                <div class="cc-kpi-sub">New incoming messages</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-bell"></i></div>
        </div>
        <div class="cc-kpi-card tone-gold">
            <div class="cc-kpi-body">
                <div class="cc-kpi-label">Campus Broadcasts</div>
                <div class="cc-kpi-value"><?= $icBroadcasts ?></div>
                <div class="cc-kpi-sub">Official advisories</div>
            </div>
            <div class="cc-kpi-icon" aria-hidden="true"><i class="fas fa-bullhorn"></i></div>
        </div>
    </div>

    <?php if ($isFacultyUser && empty($myClubs)): ?>
        <div class="cc-empty">
            <div class="cc-empty-icon"><i class="fas fa-user-tie"></i></div>
            <h2 class="cc-empty-title">No Assigned Club Found</h2>
            <p class="cc-empty-text mb-0">You are not assigned as a Faculty Adviser to any club yet. Please contact the Administrator.</p>
        </div>
    <?php else: ?>
        <div class="row g-3">
            <!-- Left Pane: Thread List & Filters -->
            <div class="col-lg-4">
                <div class="cc-card h-100 d-flex flex-column">
                    <div class="cc-card-header d-block">
                        <form method="GET" action="" class="d-flex flex-column gap-2">
                            <div class="input-group input-group-sm">
                                <input type="text" name="search" class="form-control" value="<?= htmlspecialchars($filterSearch) ?>" placeholder="Search subject or message...">
                                <button type="submit" class="btn btn-primary" title="Search"><i class="fas fa-search"></i></button>
                            </div>
                            <div class="row g-1">
                                <?php if ($isFacultyUser): ?>
                                    <div class="col-6">
                                        <select name="folder" class="form-select form-select-sm" onchange="this.form.submit()">
                                            <option value="all" <?= $filterFolder === 'all' ? 'selected' : '' ?>>All Threads</option>
                                            <option value="inbox" <?= $filterFolder === 'inbox' ? 'selected' : '' ?>>Inbox</option>
                                            <option value="sent" <?= $filterFolder === 'sent' ? 'selected' : '' ?>>Sent</option>
                                        </select>
                                    </div>
                                <?php endif; ?>
                                <div class="<?= $isFacultyUser ? 'col-6' : 'col-12' ?>">
                                    <select name="thread_type" class="form-select form-select-sm" onchange="this.form.submit()">
                                        <option value="">All Types</option>
                                        <option value="Collaboration" <?= $filterType === 'Collaboration' ? 'selected' : '' ?>>Collaboration</option>
                                        <option value="Joint Event" <?= $filterType === 'Joint Event' ? 'selected' : '' ?>>Joint Event</option>
                                        <option value="Inquiry" <?= $filterType === 'Inquiry' ? 'selected' : '' ?>>Inquiry</option>
                                        <option value="Official Notice" <?= $filterType === 'Official Notice' ? 'selected' : '' ?>>Official Notice</option>
                                    </select>
                                </div>
                            </div>
                        </form>
                    </div>
                    <div class="cc-thread-list flex-grow-1">
                        <?php if (empty($threads)): ?>
                            <div class="text-center py-5 px-3 text-muted small">
                                <div class="cc-empty-icon mb-3" style="width:3rem;height:3rem;font-size:1.2rem;"><i class="fas fa-inbox"></i></div>
                                <div class="fw-semibold mb-1" style="color:var(--cc-heading);">No threads yet</div>
                                Click <strong>New Message</strong> to start collaborating with other clubs!
                            </div>
                        <?php else: ?>
                            <?php foreach ($threads as $th): ?>
                                <?php
                                $tid = (int) $th['id'];
                                $isActive = ($tid === $selectedThreadId);
                                $ccTypeCls = match ((string) $th['thread_type']) {
                                    'Joint Event'     => 'cc-badge-success',
                                    'Official Notice' => 'cc-badge-gold',
                                    'Inquiry'         => 'cc-badge-info',
                                    default           => 'cc-badge-primary',
                                };
                                ?>
                                <a href="?thread_id=<?= $tid ?>" class="cc-thread-item <?= $isActive ? 'is-active' : '' ?>">
                                    <div class="d-flex justify-content-between align-items-center gap-1 mb-1">
                                        <span class="cc-badge <?= $ccTypeCls ?>"><?= htmlspecialchars((string) $th['thread_type']) ?></span>
                                        <span class="small text-muted"><?= htmlspecialchars(date('M j', strtotime((string) ($th['last_message_at'] ?: $th['updated_at'])))) ?></span>
                                    </div>
                                    <div class="fw-bold small mb-1" style="color:var(--cc-heading);">
                                        <?php if (!empty($th['has_unread'])): ?>
                                            <span class="cc-badge cc-badge-danger me-1" style="padding:0.15rem 0.45rem;">New</span>
                                        <?php endif; ?>
                                        <?= htmlspecialchars((string) $th['subject']) ?>
                                    </div>
                                    <div class="small text-muted d-flex justify-content-between">
                                        <span>From: <?= htmlspecialchars((string) ($th['sender_club_name'] ?: 'Administrator')) ?></span>
                                        <span><i class="fas fa-reply me-1"></i><?= (int) $th['message_count'] ?></span>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Right Pane: Active Conversation -->
            <div class="col-lg-8">
                <?php if (!$activeThreadDetails): ?>
                    <div class="cc-card h-100 d-flex align-items-center justify-content-center">
                        <div class="cc-empty border-0">
                            <div class="cc-empty-icon"><i class="fas fa-comments"></i></div>
                            <h2 class="cc-empty-title">Select or Start a Conversation</h2>
                            <p class="cc-empty-text">Collaborate with other clubs on joint events, co-sponsored workshops, or campus notices.</p>
                            <button type="button" class="btn btn-primary btn-sm px-4" data-bs-toggle="modal" data-bs-target="#composeInterclubModal">
                                <i class="fas fa-paper-plane me-1"></i> Compose Message
                            </button>
                        </div>
                    </div>
                <?php else: ?>
                    <?php
                    $th = $activeThreadDetails['thread'];
                    $tid = (int) $th['id'];
                    $thStatus = (string) $th['status'];
                    $recs = (array) $activeThreadDetails['recipients'];
                    $msgs = (array) $activeThreadDetails['messages'];
                    $canToggle = $isOsaAdmin || (int) $th['sender_user_id'] === $currentUserId;
                    $ccTypeCls = match ((string) $th['thread_type']) {
                        'Joint Event'     => 'cc-badge-success',
                        'Official Notice' => 'cc-badge-gold',
                        'Inquiry'         => 'cc-badge-info',
                        default           => 'cc-badge-primary',
                    };
                    ?>
                    <div class="cc-card">
                        <div class="cc-card-header d-block p-3 p-md-4">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                        <span class="cc-badge <?= $ccTypeCls ?>"><?= htmlspecialchars((string) $th['thread_type']) ?></span>
                                        <span class="cc-badge cc-badge-dot <?= $thStatus === 'Open' ? 'cc-badge-success' : 'cc-badge-neutral' ?>"><?= htmlspecialchars($thStatus) ?></span>
                                        <?php if (!empty($th['is_broadcast'])): ?>
                                            <span class="cc-badge cc-badge-gold"><i class="fas fa-bullhorn"></i> Admin Broadcast</span>
                                        <?php endif; ?>
                                    </div>
                                    <h2 class="h5 fw-bold mb-1" style="color:var(--cc-heading);"><?= htmlspecialchars((string) $th['subject']) ?></h2>
                                    <div class="small text-muted">
                                        Started by <strong style="color:var(--cc-heading);"><?= htmlspecialchars((string) $th['sender_user_name']) ?></strong>
                                        (<?= htmlspecialchars((string) ($th['sender_club_name'] ?: 'Co-Curricular Administrator')) ?>)
                                    </div>
                                </div>
                                <?php if ($canToggle): ?>
                                    <form method="POST" action="?thread_id=<?= $tid ?>">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="thread_id" value="<?= $tid ?>">
                                        <input type="hidden" name="new_status" value="<?= $thStatus === 'Open' ? 'Closed' : 'Open' ?>">
                                        <button type="submit" class="btn btn-outline-secondary btn-sm">
                                            <i class="fas fa-<?= $thStatus === 'Open' ? 'lock' : 'lock-open' ?> me-1"></i>
                                            <?= $thStatus === 'Open' ? 'Close Thread' : 'Reopen Thread' ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>

                            <!-- Recipient Clubs & Read Receipts -->
                            <?php if (!empty($recs)): ?>
                                <div class="mt-3 pt-2 border-top">
                                    <div class="cc-meta-item-label mb-1">Recipient Clubs &amp; Read Receipts</div>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php foreach ($recs as $r): ?>
                                            <span class="cc-badge <?= !empty($r['is_read']) ? 'cc-badge-success' : 'cc-badge-neutral' ?> fw-normal">
                                                <?= htmlspecialchars((string) $r['club_name']) ?>
                                                <?php if (!empty($r['is_read'])): ?>
                                                    <i class="fas fa-check-double ms-1" title="Read <?= htmlspecialchars((string) ($r['read_at'] ?? '')) ?>"></i>
                                                <?php else: ?>
                                                    <i class="fas fa-clock ms-1" title="Unread"></i>
                                                <?php endif; ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="cc-msg-stream">
                            <?php foreach ($msgs as $m): ?>
                                <?php $isMine = ((int) $m['sender_user_id'] === $currentUserId); ?>
                                <div class="cc-msg-bubble <?= $isMine ? 'is-mine' : '' ?>">
                                    <div class="d-flex justify-content-between align-items-center gap-2 small mb-2">
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="cc-avatar cc-avatar-sm <?= $isMine ? 'cc-avatar-gold' : '' ?>"><?= htmlspecialchars(cocurricularUiInitials((string) $m['sender_user_name'])) ?></span>
                                            <div>
                                                <strong style="color:var(--cc-heading);"><?= htmlspecialchars((string) $m['sender_user_name']) ?></strong>
                                                <span class="text-primary ms-1">&middot; <?= htmlspecialchars((string) ($m['sender_club_name'] ?: 'Administrator')) ?></span>
                                            </div>
                                        </div>
                                        <span class="text-muted text-nowrap"><?= htmlspecialchars(date('M j, Y g:i A', strtotime((string) $m['sent_at']))) ?></span>
                                    </div>
                                    <div class="small" style="line-height:1.6;"><?= nl2br(htmlspecialchars((string) $m['message'])) ?></div>
                                    <?php if (!empty($m['attachment_path'])): ?>
                                        <div class="mt-2">
                                            <a href="?download_attachment=<?= (int) $m['id'] ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm py-0 px-2">
                                                <i class="fas fa-paperclip me-1"></i> View Attachment
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="cc-card-footer p-3">
                            <?php if ($thStatus === 'Open'): ?>
                                <form method="POST" action="?thread_id=<?= $tid ?>" enctype="multipart/form-data">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="reply_thread">
                                    <input type="hidden" name="thread_id" value="<?= $tid ?>">
                                    <?php if ($isFacultyUser && !empty($myClubs)): ?>
                                        <input type="hidden" name="sender_club_id" value="<?= (int) $myClubs[0]['id'] ?>">
                                    <?php endif; ?>
                                    <div class="mb-2">
                                        <textarea name="message" class="form-control form-control-sm" rows="3" required placeholder="Write your reply to this inter-club thread..."></textarea>
                                    </div>
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                        <input type="file" name="reply_attachment" class="form-control form-control-sm" style="max-width: 280px;" accept=".pdf,.jpg,.jpeg,.png,.webp">
                                        <button type="submit" class="btn btn-primary btn-sm fw-semibold px-3">
                                            <i class="fas fa-reply me-1"></i> Send Reply
                                        </button>
                                    </div>
                                </form>
                            <?php else: ?>
                                <div class="small text-muted text-center py-2">
                                    <i class="fas fa-lock me-1"></i>This conversation thread is closed.
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Compose Inter-club Message Modal -->
<?php if ($isOsaAdmin || !empty($myClubs)): ?>
<div class="modal fade" id="composeInterclubModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" action="" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_thread">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fas fa-paper-plane text-primary me-2"></i>New Inter-club Message</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="icSenderClub" class="form-label small fw-semibold">Sending As</label>
                            <select id="icSenderClub" name="sender_club_id" class="form-select">
                                <?php if ($isOsaAdmin): ?>
                                    <option value="0">Co-Curricular Administrator</option>
                                <?php endif; ?>
                                <?php foreach ($myClubs as $mc): ?>
                                    <option value="<?= (int) $mc['id'] ?>"><?= htmlspecialchars((string) $mc['club_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="icType" class="form-label small fw-semibold">Message Type</label>
                            <select id="icType" name="thread_type" class="form-select">
                                <option value="Collaboration">Collaboration</option>
                                <option value="Joint Event">Joint Event Proposal</option>
                                <option value="Inquiry">Inquiry</option>
                                <option value="Official Notice">Official Notice</option>
                            </select>
                        </div>
                        <?php if ($isOsaAdmin): ?>
                            <div class="col-12">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="icBroadcast" name="is_broadcast" value="1">
                                    <label class="form-check-label small fw-semibold" for="icBroadcast">
                                        Broadcast to ALL Active Clubs (Official Campus Advisory)
                                    </label>
                                </div>
                            </div>
                        <?php endif; ?>
                        <div class="col-12" id="icTargetsWrap">
                            <label for="icTargets" class="form-label small fw-semibold">Recipient Club(s) (Hold Ctrl/Cmd to select multiple)</label>
                            <select id="icTargets" name="target_club_ids[]" class="form-select form-select-sm" multiple size="5">
                                <?php foreach ($allActiveClubs as $ac): ?>
                                    <option value="<?= (int) $ac['id'] ?>"><?= htmlspecialchars((string) $ac['club_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label for="icSubject" class="form-label small fw-semibold">Subject</label>
                            <input type="text" id="icSubject" name="subject" class="form-control" required placeholder="e.g., Joint Co-Sponsorship Proposal for Foundation Week">
                        </div>
                        <div class="col-12">
                            <label for="icBody" class="form-label small fw-semibold">Message</label>
                            <textarea id="icBody" name="message" class="form-control" rows="4" required placeholder="Write your proposal, meeting schedule, or notice details..."></textarea>
                        </div>
                        <div class="col-12">
                            <label for="icAttachment" class="form-label small fw-semibold">Attachment (Optional — PDF, JPG, PNG, WEBP, max 5MB)</label>
                            <input type="file" id="icAttachment" name="attachment_file" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png,.webp">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">
                        <i class="fas fa-paper-plane me-1"></i> Send Message
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    const bcCheck = document.getElementById('icBroadcast');
    const targetsWrap = document.getElementById('icTargetsWrap');
    const targetsSel = document.getElementById('icTargets');
    if (bcCheck && targetsWrap) {
        function syncBroadcast() {
            const on = bcCheck.checked;
            targetsWrap.style.display = on ? 'none' : '';
            if (targetsSel) targetsSel.required = !on;
        }
        bcCheck.addEventListener('change', syncBroadcast);
        syncBroadcast();
    }
})();
</script>

<?php cocurricularUiScriptTag(); ?>
<?php require_once __DIR__ . '/../../../includes/layout-end.php'; ?>
