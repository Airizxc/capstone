<?php
/**
 * Shared SMS 2 deployment migration logic (CLI + web deploy).
 */
declare(strict_types=1);

function sms2MigrateOut(string $message, ?callable $sink = null): void
{
    if ($sink) {
        $sink($message);
        return;
    }

    echo $message . PHP_EOL;
}

function sms2MigrateQuoteIdentifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function sms2MigrateConnectServer(string $host, string $port, string $user, string $pass, string $charset): PDO
{
    return new PDO(
        'mysql:host=' . $host . ';port=' . $port . ';charset=' . $charset,
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}

function sms2MigrateSqlCreateTables(string $sqlFile): array
{
    if (!is_readable($sqlFile)) {
        return [];
    }

    preg_match_all('/CREATE\s+TABLE\s+`([^`]+)`/i', (string) file_get_contents($sqlFile), $matches);

    return array_values(array_unique($matches[1] ?? []));
}

function sms2MigrateExistingTargetTableCount(PDO $pdo, array $tables): int
{
    if (!$tables) {
        return 0;
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN (' . implode(',', array_fill(0, count($tables), '?')) . ')'
    );
    $stmt->execute($tables);

    return (int) $stmt->fetchColumn();
}

function sms2MigrateEnsureDatabase(PDO $pdo, string $database, ?callable $sink = null): void
{
    $quotedDatabase = sms2MigrateQuoteIdentifier($database);

    try {
        $pdo->exec(
            'CREATE DATABASE IF NOT EXISTS ' . $quotedDatabase .
            ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
        return;
    } catch (PDOException $createError) {
        try {
            $pdo->exec('USE ' . $quotedDatabase);
            sms2MigrateOut('Create database skipped by host permissions; existing database is accessible.', $sink);
            return;
        } catch (PDOException) {
            throw $createError;
        }
    }
}

function sms2MigrateSplitSql(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $delimiter = ';';
    $statement = '';
    $statements = [];

    foreach (explode("\n", $sql) as $line) {
        $trimmed = trim($line);

        if (preg_match('/^DELIMITER\s+(.+)$/i', $trimmed, $matches)) {
            $delimiter = $matches[1];
            continue;
        }

        if ($delimiter !== ';') {
            if (str_ends_with($trimmed, $delimiter)) {
                $statement .= substr($line, 0, strrpos($line, $delimiter)) . "\n";
                $candidate = trim($statement);
                if ($candidate !== '') {
                    $statements[] = $candidate;
                }
                $statement = '';
                continue;
            }

            $statement .= $line . "\n";
            continue;
        }

        $statement .= $line . "\n";
        if (str_ends_with($trimmed, ';')) {
            $candidate = trim(substr($statement, 0, strrpos($statement, ';')));
            if ($candidate !== '') {
                $statements[] = $candidate;
            }
            $statement = '';
        }
    }

    $candidate = trim($statement);
    if ($candidate !== '') {
        $statements[] = $candidate;
    }

    return $statements;
}

function sms2MigrateApplySqlFile(PDO $pdo, string $sqlFile, array $replacements = []): int
{
    if (!is_readable($sqlFile)) {
        throw new RuntimeException('SQL file not readable: ' . $sqlFile);
    }

    $sql = (string) file_get_contents($sqlFile);
    if (!empty($replacements)) {
        $sql = str_replace(array_keys($replacements), array_values($replacements), $sql);
    }
    // Ensure all CREATE TABLE statements are idempotent
    $sql = preg_replace('/CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS)/i', 'CREATE TABLE IF NOT EXISTS ', $sql);

    $statements = sms2MigrateSplitSql($sql);
    $applied = 0;

    foreach ($statements as $statement) {
        $trimmed = trim($statement);
        if (preg_match('/^\s*(CREATE\s+DATABASE|USE\s+)/i', $trimmed)) {
            continue;
        }
        try {
            $pdo->exec($statement);
            $applied++;
        } catch (PDOException $e) {
            $errorCode = (int) ($e->errorInfo[1] ?? $e->getCode());
            // 1005: Can't create table, 1050: Table exists, 1060: Duplicate col, 1061: Duplicate key, 1062: Duplicate entry, 1068: Multiple primary key, 1091: Can't drop key, 1142: TRIGGER/command denied, 1227: Access denied (SUPER/TRIGGER), 1826: Duplicate FK
            $idempotentCodes = [1005, 1050, 1060, 1061, 1062, 1068, 1091, 1142, 1227, 1826];
            if (in_array($errorCode, $idempotentCodes, true)
                || stripos($e->getMessage(), 'Multiple primary key') !== false
                || stripos($e->getMessage(), 'already exists') !== false
                || stripos($e->getMessage(), 'errno: 121') !== false
                || stripos($e->getMessage(), 'Duplicate key') !== false
                || stripos($e->getMessage(), 'command denied') !== false
                || stripos($e->getMessage(), 'Access denied') !== false
            ) {
                continue;
            }
            throw $e;
        }
    }

    return $applied;
}

function sms2MigrateEnsureTrackingTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `migration_key` varchar(120) NOT NULL,
            `source_file` varchar(255) NOT NULL,
            `source_sha256` char(64) NOT NULL,
            `applied_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_migration_key` (`migration_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function sms2MigrateWasRecorded(PDO $pdo, string $migrationKey): bool
{
    sms2MigrateEnsureTrackingTable($pdo);

    $stmt = $pdo->prepare(
        'SELECT 1 FROM `schema_migrations` WHERE `migration_key` = ? LIMIT 1'
    );
    $stmt->execute([$migrationKey]);

    return (bool) $stmt->fetchColumn();
}

function sms2MigrateRecord(PDO $pdo, string $migrationKey, string $sourceFile): void
{
    sms2MigrateEnsureTrackingTable($pdo);

    $stmt = $pdo->prepare(
        'INSERT INTO `schema_migrations` (`migration_key`, `source_file`, `source_sha256`)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE
             `source_file` = VALUES(`source_file`),
             `source_sha256` = VALUES(`source_sha256`),
             `applied_at` = current_timestamp()'
    );
    $stmt->execute([
        $migrationKey,
        str_replace('\\', '/', $sourceFile),
        hash_file('sha256', $sourceFile),
    ]);
}

function sms2MigrateOneDatabase(array $target, array $options, ?callable $sink = null): void
{
    $label = $target['label'];
    $database = $target['database'];
    $quotedDatabase = sms2MigrateQuoteIdentifier($database);

    sms2MigrateOut('', $sink);
    sms2MigrateOut('== ' . $label . ' ==', $sink);
    sms2MigrateOut('SQL: ' . $target['sql_file'], $sink);
    sms2MigrateOut('DB : ' . $target['host'] . '/' . $database, $sink);

    $pdo = sms2MigrateConnectServer(
        $target['host'],
        $target['port'],
        $target['user'],
        $target['pass'],
        $target['charset']
    );

    if ($options['fresh']) {
        sms2MigrateOut('Dropping existing database because --fresh was provided...', $sink);
        $pdo->exec('DROP DATABASE IF EXISTS ' . $quotedDatabase);
    }

    sms2MigrateEnsureDatabase($pdo, $database, $sink);
    $pdo->exec('USE ' . $quotedDatabase);

    if (!$options['fresh'] && !$options['force']) {
        if (sms2MigrateWasRecorded($pdo, $target['migration_key'])) {
            sms2MigrateOut('Skipped: migration was already recorded. Use --force to re-apply.', $sink);
            return;
        }

        $targetTables = sms2MigrateSqlCreateTables($target['sql_file']);
        $existingTargetTables = sms2MigrateExistingTargetTableCount($pdo, $targetTables);
        if ($targetTables && $existingTargetTables === count($targetTables)) {
            sms2MigrateRecord($pdo, $target['migration_key'], $target['sql_file']);
            sms2MigrateOut('Skipped: target tables already exist; recorded this migration as applied.', $sink);
            return;
        }

        if ($existingTargetTables > 0) {
            sms2MigrateOut('Partial schema detected for ' . $label . '; applying missing tables and data idempotently...', $sink);
        }
    }

    $mainDbName = defined('DB_NAME') ? (string) DB_NAME : 'sms2_db';
    $isSingleDb = (strcasecmp($database, $mainDbName) === 0);
    $userReplacement = $isSingleDb ? '`users`' : ('`' . str_replace('`', '``', $mainDbName) . '`.`users`');
    $replacements = [
        '`sms2_db`.`users`' => $userReplacement,
    ];

    $applied = sms2MigrateApplySqlFile($pdo, $target['sql_file'], $replacements);
    sms2MigrateRecord($pdo, $target['migration_key'], $target['sql_file']);

    sms2MigrateOut('Applied ' . $applied . ' SQL statement(s).', $sink);
}

/**
 * @return array<int, string>
 */
function sms2RunMigrations(array $options = []): array
{
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../modules/crad/config/config.php';

    $options = array_merge(['fresh' => false, 'force' => false], $options);
    $lines = [];
    $sink = static function (string $message) use (&$lines): void {
        $lines[] = $message;
    };

    $cocurricularDbTarget = defined('COCURRICULAR_DB_NAME')
        ? (string) COCURRICULAR_DB_NAME
        : ((defined('DB_NAME') && (string) DB_NAME !== '' && (string) DB_NAME !== 'sms2_db') ? (string) DB_NAME : 'cocurricular_db');

    $mainDbHost = defined('DB_HOST') ? (string) DB_HOST : 'localhost';
    $mainDbPort = defined('DB_PORT') ? (string) DB_PORT : '3306';
    $mainDbUser = defined('DB_USER') ? (string) DB_USER : 'root';
    $mainDbPass = defined('DB_PASS') ? (string) DB_PASS : '';
    $mainDbCharset = defined('DB_CHARSET') ? (string) DB_CHARSET : 'utf8mb4';

    $cradHost = (defined('CRAD_DB_HOST') && (string) CRAD_DB_HOST !== '' && (string) CRAD_DB_HOST !== 'localhost')
        ? (string) CRAD_DB_HOST
        : $mainDbHost;
    $cradPort = (defined('CRAD_DB_PORT') && (string) CRAD_DB_PORT !== '')
        ? (string) CRAD_DB_PORT
        : $mainDbPort;
    $cradUser = (defined('CRAD_DB_USER') && (string) CRAD_DB_USER !== '' && (string) CRAD_DB_USER !== 'root')
        ? (string) CRAD_DB_USER
        : $mainDbUser;
    $cradPass = (defined('CRAD_DB_PASS') && (string) CRAD_DB_PASS !== '')
        ? (string) CRAD_DB_PASS
        : $mainDbPass;
    $cradCharset = defined('CRAD_DB_CHARSET') ? (string) CRAD_DB_CHARSET : $mainDbCharset;
    $cradDb = (defined('CRAD_DB_NAME') && (string) CRAD_DB_NAME !== '' && (string) CRAD_DB_NAME !== 'crad_db')
        ? (string) CRAD_DB_NAME
        : ((defined('DB_NAME') && (string) DB_NAME !== '' && (string) DB_NAME !== 'sms2_db') ? (string) DB_NAME : 'crad_db');

    $targets = [
        [
            'label' => 'SMS2 main database',
            'migration_key' => '2026_08_28_sms2_db_dump',
            'host' => $mainDbHost,
            'port' => $mainDbPort,
            'database' => DB_NAME,
            'user' => $mainDbUser,
            'pass' => $mainDbPass,
            'charset' => $mainDbCharset,
            'sql_file' => __DIR__ . '/sms2_db.sql',
        ],
        [
            'label' => 'CRAD module database',
            'migration_key' => '2026_08_28_crad_db_dump',
            'host' => $cradHost,
            'port' => $cradPort,
            'database' => $cradDb,
            'user' => $cradUser,
            'pass' => $cradPass,
            'charset' => $cradCharset,
            'sql_file' => dirname(__DIR__) . '/modules/crad/database/crad_db.sql',
        ],
        [
            'label' => 'Co-Curricular module database',
            'migration_key' => '2026_09_26_cocurricular_db_dump',
            'host' => $mainDbHost,
            'port' => $mainDbPort,
            'database' => $cocurricularDbTarget,
            'user' => $mainDbUser,
            'pass' => $mainDbPass,
            'charset' => $mainDbCharset,
            'sql_file' => dirname(__DIR__) . '/modules/cocurricular/database/cocurricular.sql',
        ],
    ];

    $connection = strtolower((string) sms2_env_first(['SMS2_DB_CONNECTION', 'DB_CONNECTION'], 'mysql'));
    if (!in_array($connection, ['mysql', 'mariadb'], true)) {
        throw new RuntimeException(
            'Unsupported DB_CONNECTION "' . $connection . '". Use MySQL/MariaDB for SMS 2.'
        );
    }

    sms2MigrateOut('SMS 2 deployment migration started.', $sink);
    foreach ($targets as $target) {
        sms2MigrateOneDatabase($target, $options, $sink);
    }
    sms2MigrateOut('', $sink);
    sms2MigrateOut('Migration complete.', $sink);

    return $lines;
}
