<?php
/**
 * SMS 2 — Co-Curricular Module Isolated UI Helpers
 * Pure presentation helpers strictly scoped to modules/cocurricular/.
 * Does NOT modify database structures, business rules, or global layouts.
 */
declare(strict_types=1);

if (!function_exists('cocurricularUiStylesheetTags')) {
    /**
     * Outputs cache-busted <link> tags for Co-Curricular stylesheets.
     */
    function cocurricularUiStylesheetTags(): void
    {
        $baseCssPath = __DIR__ . '/../assets/css/cocurricular.css';
        $uiCssPath   = __DIR__ . '/../assets/css/cocurricular-ui.css';
        $v1 = is_file($baseCssPath) ? (string) filemtime($baseCssPath) : '30';
        $v2 = is_file($uiCssPath) ? (string) filemtime($uiCssPath) : '1';
        echo '<link href="' . htmlspecialchars(BASE_URL . '/modules/cocurricular/assets/css/cocurricular.css?v=' . $v1, ENT_QUOTES, 'UTF-8') . '" rel="stylesheet">' . "\n";
        echo '<link href="' . htmlspecialchars(BASE_URL . '/modules/cocurricular/assets/css/cocurricular-ui.css?v=' . $v2, ENT_QUOTES, 'UTF-8') . '" rel="stylesheet">' . "\n";
    }
}

if (!function_exists('cocurricularUiScriptTag')) {
    /**
     * Outputs cache-busted <script> tag for Co-Curricular UI enhancements (pagination, filters, nav).
     */
    function cocurricularUiScriptTag(): void
    {
        $jsPath = __DIR__ . '/../assets/js/cocurricular-ui.js';
        $v = is_file($jsPath) ? (string) filemtime($jsPath) : '1';
        echo '<script src="' . htmlspecialchars(BASE_URL . '/modules/cocurricular/assets/js/cocurricular-ui.js?v=' . $v, ENT_QUOTES, 'UTF-8') . '"></script>' . "\n";
    }
}

if (!function_exists('cocurricularRenderSubnav')) {
    /**
     * Renders a role-aware horizontal navigation strip for quick switching across
     * Co-Curricular submodules without modifying any shared global sidebar files.
     */
    function cocurricularRenderSubnav(string $activeSlug = ''): void
    {
        $roleKey = function_exists('getCurrentUserRoleKey') ? getCurrentUserRoleKey() : '';
        $isOsaExecutive = function_exists('smsRoleAllowedForModule') && smsRoleAllowedForModule(['osa', 'superadmin'], 'cocurricular');
        $isOsaStaff = !$isOsaExecutive && function_exists('smsRoleAllowedForModule') && smsRoleAllowedForModule(['staff'], 'cocurricular');
        $isAcadOfficer = !$isOsaExecutive && !$isOsaStaff && function_exists('smsRoleAllowedForModule') && smsRoleAllowedForModule(['acad_officer'], 'cocurricular');
        $isFaculty = !$isOsaExecutive && !$isOsaStaff && !$isAcadOfficer && in_array($roleKey, ['faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair'], true);
        $base = BASE_URL . '/modules/cocurricular/';

        if ($isAcadOfficer) {
            $items = [
                ['slug' => 'overview',                  'label' => 'Overview',          'icon' => 'fa-th-large',            'url' => $base . 'index.php'],
                ['slug' => 'club-directory',            'label' => 'Club Directory',    'icon' => 'fa-users',               'url' => $base . 'pages/club-directory.php'],
                ['slug' => 'club-members',              'label' => 'Members',           'icon' => 'fa-id-card',             'url' => $base . 'pages/club-members.php'],
                ['slug' => 'club-officer-elections',    'label' => 'Elections',         'icon' => 'fa-vote-yea',            'url' => $base . 'pages/club-officer-elections.php'],
                ['slug' => 'event-activity-logs',       'label' => 'Activity Logs',     'icon' => 'fa-clipboard-list',      'url' => $base . 'pages/event-activity-logs.php'],
                ['slug' => 'club-achievement-records',  'label' => 'Achievements',      'icon' => 'fa-trophy',              'url' => $base . 'pages/club-achievement-records.php'],
                ['slug' => 'budget-requests',           'label' => 'Budgets',           'icon' => 'fa-file-invoice-dollar', 'url' => $base . 'pages/budget-requests.php'],
                ['slug' => 'volunteer-hour-tracking',   'label' => 'Volunteers',        'icon' => 'fa-hands-helping',       'url' => $base . 'pages/volunteer-hour-tracking.php'],
                ['slug' => 'student-portfolio',         'label' => 'Clearances',        'icon' => 'fa-id-badge',            'url' => $base . 'pages/student-portfolio.php'],
            ];
        } elseif ($isOsaExecutive || $isOsaStaff) {
            $items = [
                ['slug' => 'overview',                  'label' => 'Overview',          'icon' => 'fa-th-large',            'url' => $base . 'index.php'],
                ['slug' => 'club-directory',            'label' => 'Directory',         'icon' => 'fa-users',               'url' => $base . 'pages/club-directory.php'],
                ['slug' => 'membership-applications',   'label' => 'Applications',      'icon' => 'fa-user-check',          'url' => $base . 'pages/membership-applications.php'],
                ['slug' => 'club-members',              'label' => 'Members',           'icon' => 'fa-id-card',             'url' => $base . 'pages/club-members.php'],
                ['slug' => 'club-officer-elections',    'label' => 'Elections',         'icon' => 'fa-vote-yea',            'url' => $base . 'pages/club-officer-elections.php'],
                ['slug' => 'event-activity-logs',       'label' => 'Activity Logs',     'icon' => 'fa-clipboard-list',      'url' => $base . 'pages/event-activity-logs.php'],
                ['slug' => 'event-attendance',          'label' => 'Attendance',        'icon' => 'fa-clipboard-check',     'url' => $base . 'pages/event-attendance.php'],
                ['slug' => 'club-achievement-records',  'label' => 'Achievements',      'icon' => 'fa-trophy',              'url' => $base . 'pages/club-achievement-records.php'],
                ['slug' => 'budget-requests',           'label' => 'Budgets',           'icon' => 'fa-file-invoice-dollar', 'url' => $base . 'pages/budget-requests.php'],
                ['slug' => 'inter-school-communication','label' => 'Inter-club',        'icon' => 'fa-comments',            'url' => $base . 'pages/inter-school-communication.php'],
                ['slug' => 'volunteer-hour-tracking',   'label' => 'Volunteers',        'icon' => 'fa-hands-helping',       'url' => $base . 'pages/volunteer-hour-tracking.php'],
            ];
        } elseif ($isFaculty) {
            $items = [
                ['slug' => 'faculty-adviser',           'label' => 'Assigned Club',     'icon' => 'fa-chalkboard-teacher',  'url' => $base . 'pages/faculty-adviser.php'],
                ['slug' => 'event-attendance',          'label' => 'Attendance',        'icon' => 'fa-clipboard-check',     'url' => $base . 'pages/event-attendance.php'],
                ['slug' => 'club-officer-elections',    'label' => 'Elections',         'icon' => 'fa-vote-yea',            'url' => $base . 'pages/club-officer-elections.php'],
                ['slug' => 'event-activity-logs',       'label' => 'Activity Logs',     'icon' => 'fa-clipboard-list',      'url' => $base . 'pages/event-activity-logs.php'],
                ['slug' => 'club-achievement-records',  'label' => 'Achievements',      'icon' => 'fa-trophy',              'url' => $base . 'pages/club-achievement-records.php'],
                ['slug' => 'budget-requests',           'label' => 'Budgets',           'icon' => 'fa-file-invoice-dollar', 'url' => $base . 'pages/budget-requests.php'],
                ['slug' => 'inter-school-communication','label' => 'Inter-club',        'icon' => 'fa-comments',            'url' => $base . 'pages/inter-school-communication.php'],
                ['slug' => 'volunteer-hour-tracking',   'label' => 'Volunteers',        'icon' => 'fa-hands-helping',       'url' => $base . 'pages/volunteer-hour-tracking.php'],
            ];
        } else {
            $items = [
                ['slug' => 'club-directory',            'label' => 'Club Directory',    'icon' => 'fa-compass',             'url' => $base . 'pages/club-directory.php'],
                ['slug' => 'student-club-membership',   'label' => 'My Memberships',    'icon' => 'fa-user-check',          'url' => $base . 'pages/student-club-membership.php'],
                ['slug' => 'club-officer-elections',    'label' => 'Elections',         'icon' => 'fa-vote-yea',            'url' => $base . 'pages/club-officer-elections.php'],
                ['slug' => 'club-achievement-records',  'label' => 'Achievements',      'icon' => 'fa-trophy',              'url' => $base . 'pages/club-achievement-records.php'],
                ['slug' => 'volunteer-hour-tracking',   'label' => 'Volunteer Hours',   'icon' => 'fa-hands-helping',       'url' => $base . 'pages/volunteer-hour-tracking.php'],
                ['slug' => 'student-portfolio',         'label' => 'Portfolio',         'icon' => 'fa-id-badge',            'url' => $base . 'pages/student-portfolio.php'],
            ];
        }

        echo '<nav class="cc-subnav cc-no-print" aria-label="Co-Curricular Submodules">';
        foreach ($items as $item) {
            $isActive = ($item['slug'] === $activeSlug);
            echo '<a href="' . htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') . '"'
                . ' class="cc-subnav-link' . ($isActive ? ' is-active' : '') . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>'
                . '<i class="fas ' . htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') . '" aria-hidden="true"></i>'
                . '<span>' . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</span>'
                . '</a>';
        }
        echo '</nav>' . "\n";
    }
}

if (!function_exists('cocurricularUiInitials')) {
    /**
     * Extracts up to 2 uppercase initials for clean avatar badges.
     */
    function cocurricularUiInitials(string $name): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($clean === '') {
            return 'CC';
        }
        $parts = explode(' ', $clean);
        if (count($parts) === 1) {
            return strtoupper(mb_substr($parts[0], 0, 2));
        }
        return strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[count($parts) - 1], 0, 1));
    }
}
