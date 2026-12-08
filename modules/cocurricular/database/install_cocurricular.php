<?php
/**
 * SMS 2 - Co-Curricular Module One-Command Database Installer (CLI Only)
 *
 * Safely and idempotently initializes `cocurricular_db` and ensures all 24
 * tables across migrations v1-v8 exist without destroying existing data.
 *
 * Usage:
 *   C:\xampp\php\php.exe modules/cocurricular/database/install_cocurricular.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Forbidden. Run from CLI only:\n  C:\\xampp\\php\\php.exe modules/cocurricular/database/install_cocurricular.php\n");
}

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';

$dbName = (defined('COCURRICULAR_DB_NAME') && (string) COCURRICULAR_DB_NAME !== '')
    ? (string) COCURRICULAR_DB_NAME
    : ((defined('DB_NAME') && (string) DB_NAME !== '' && (string) DB_NAME !== 'sms2_db') ? (string) DB_NAME : 'cocurricular_db');

$portPart = defined('DB_PORT') && (string) DB_PORT !== '' ? ';port=' . DB_PORT : '';
$charset = defined('DB_CHARSET') ? (string) DB_CHARSET : 'utf8mb4';

ob_start();
echo "[1/3] Connecting to MySQL and ensuring database `{$dbName}`...\n";
try {
    $rootPdo = new PDO(
        'mysql:host=' . DB_HOST . $portPart . ';charset=' . $charset,
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $quoted = '`' . str_replace('`', '``', $dbName) . '`';
    $rootPdo->exec("CREATE DATABASE IF NOT EXISTS {$quoted} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $rootPdo->exec("USE {$quoted}");
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: Cannot connect to MySQL: " . $e->getMessage() . "\n");
    exit(1);
}

// Import base schema only if `clubs` does not yet exist
$hasClubs = (bool) $rootPdo->query("SHOW TABLES LIKE 'clubs'")->fetchColumn();
if (!$hasClubs) {
    $baseSqlFile = __DIR__ . '/cocurricular.sql';
    if (!is_readable($baseSqlFile)) {
        fwrite(STDERR, "ERROR: Missing base schema file cocurricular.sql\n");
        exit(1);
    }
    echo "[2/3] Applying base schema (cocurricular.sql)...\n";
    $sql = (string) file_get_contents($baseSqlFile);
    // Replace hardcoded DB name if deploying under a custom DB name
    if (strcasecmp($dbName, 'cocurricular_db') !== 0) {
        $sql = preg_replace('/`cocurricular_db`/i', $quoted, $sql) ?? $sql;
    }
    $rootPdo->exec($sql);
} else {
    echo "[2/3] Base schema already present (skipping destructive seed).\n";
}

echo "[3/4] Running idempotent schema migrations (v2-v8)...\n";
require_once __DIR__ . '/../includes/cocurricular-db.php';
cocurricularEnsureDatabaseSchema();

echo "[4/4] Ensuring Co-Curricular roles (Administrator, Staff, Academic Officer) in sms2_db...\n";
$mainPdo = db();
if ($mainPdo) {
    $roleIns = $mainPdo->prepare(
        'INSERT INTO roles (role_key, label, description) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE label = VALUES(label), description = VALUES(description)'
    );
    $roleIns->execute(['osa', 'Administrator', 'Co-curricular administrator (full oversight and approvals)']);
    $roleIns->execute(['staff', 'Staff', 'Co-curricular frontline staff operations and student desk support']);
    $roleIns->execute(['acad_officer', 'Academic Officer', 'Academic alignment, achievement verification, and co-curricular compliance auditing']);

    $permCheck = $mainPdo->prepare('SELECT id FROM role_permissions WHERE role_key = ? AND module_key = ? LIMIT 1');
    $permIns = $mainPdo->prepare('INSERT INTO role_permissions (role_key, module_key, granted) VALUES (?, ?, 1)');
    $permUpd = $mainPdo->prepare('UPDATE role_permissions SET granted = 1 WHERE id = ?');
    foreach (['osa', 'staff', 'acad_officer'] as $rk) {
        $permCheck->execute([$rk, 'cocurricular']);
        $pid = $permCheck->fetchColumn();
        if ($pid) {
            $permUpd->execute([(int) $pid]);
        } else {
            $permIns->execute([$rk, 'cocurricular']);
        }
    }

    // Seed ready-to-use local accounts if missing
    $uCheck = $mainPdo->prepare('SELECT id FROM users WHERE role_key = ? LIMIT 1');
    $uIns = $mainPdo->prepare(
        "INSERT INTO users (username, email, password_hash, full_name, role_key, status, must_change_password)
         VALUES (?, ?, ?, ?, ?, 'active', 0)"
    );
    $defaultHash = password_hash('Cocurricular@2026', PASSWORD_DEFAULT);
    $seedUsers = [
        ['osastaff', 'staff@bestlink.edu.ph', 'Co-Curricular Staff', 'staff'],
        ['acadofficer', 'acadofficer@bestlink.edu.ph', 'Academic Affairs Officer', 'acad_officer'],
    ];
    foreach ($seedUsers as [$uname, $uemail, $ufull, $urole]) {
        $uCheck->execute([$urole]);
        if (!$uCheck->fetchColumn()) {
            $uIns->execute([$uname, $uemail, $defaultHash, $ufull, $urole]);
            echo "  - Created account: {$uemail} (role: {$urole})\n";
        }
    }
    $mainPdo->prepare("UPDATE users SET full_name = 'Co-Curricular Staff' WHERE email = 'staff@bestlink.edu.ph' AND full_name = 'OSA Staff Officer'")->execute();
}

$pdo = cocurricularDb();
if (!$pdo) {
    fwrite(STDERR, "ERROR: Failed to verify cocurricularDb() connection.\n");
    exit(1);
}

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
echo "Done! Database `{$dbName}` is ready with " . count($tables) . " table(s).\n";
ob_end_flush();
exit(0);
