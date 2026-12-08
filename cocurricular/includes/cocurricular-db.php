<?php
/**
 * Co-Curricular Module Data Access
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../../../includes/security.php';
require_once __DIR__ . '/cocurricular-notifications.php';
require_once __DIR__ . '/cocurricular-notification-triggers.php';

function cocurricularGetDatabaseName(): string
{
    if (defined('COCURRICULAR_DB_NAME') && (string) COCURRICULAR_DB_NAME !== '') {
        return (string) COCURRICULAR_DB_NAME;
    }

    if (defined('DB_NAME') && (string) DB_NAME !== '' && (string) DB_NAME !== 'sms2_db') {
        return (string) DB_NAME;
    }

    return 'cocurricular_db';
}

function cocurricularUsersTable(): string
{
    $mainDb = defined('DB_NAME') ? (string) DB_NAME : 'sms2_db';
    $cocurricularDb = cocurricularGetDatabaseName();

    if (strcasecmp($mainDb, $cocurricularDb) === 0) {
        return '`users`';
    }

    return '`' . str_replace('`', '``', $mainDb) . '`.`users`';
}

function getCocurricularConnection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cocurricularDbName = cocurricularGetDatabaseName();
    $portPart = defined('DB_PORT') && (string) DB_PORT !== '' ? ';port=' . DB_PORT : '';
    $dsn = 'mysql:host=' . DB_HOST . $portPart . ';dbname=' . $cocurricularDbName . ';charset=' . DB_CHARSET;

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        throw new RuntimeException('Co-Curricular database unavailable. Ensure tables exist in ' . $cocurricularDbName . '.');
    }

    return $pdo;
}

/**
 * Idempotently and safely ensure all required Co-Curricular tables and columns exist in production.
 * Strictly additive and non-destructive: never drops tables or modifies existing data.
 */
function cocurricularEnsureDatabaseSchema(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $pdo = getCocurricularConnection();

        // 1. clubs table: adviser_id
        try {
            $colStmt = $pdo->query("SHOW COLUMNS FROM `clubs` LIKE 'adviser_id'");
            if (!$colStmt->fetch()) {
                $pdo->exec("ALTER TABLE `clubs` ADD COLUMN `adviser_id` INT(10) UNSIGNED DEFAULT NULL AFTER `description`, ADD KEY `idx_club_adviser_id` (`adviser_id`)");
                try {
                    $usersRef = cocurricularUsersTable();
                    $pdo->exec("ALTER TABLE `clubs` ADD CONSTRAINT `fk_club_adviser_user` FOREIGN KEY (`adviser_id`) REFERENCES {$usersRef} (`id`) ON DELETE SET NULL ON UPDATE CASCADE");
                } catch (Throwable $fkError) {
                    // Ignore if constraint already exists or cross-db FK unsupported by engine
                }
            }
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema clubs error: ' . $e->getMessage());
        }

        // 2. club_membership_applications table: reviewed_by, rejection_reason, resigned_at, removed_by, removed_at, removal_reason
        try {
            $existingCols = [];
            $colsResult = $pdo->query("SHOW COLUMNS FROM `club_membership_applications`");
            while ($row = $colsResult->fetch(PDO::FETCH_ASSOC)) {
                $existingCols[strtolower((string) $row['Field'])] = $row;
            }

            if (!isset($existingCols['reviewed_by'])) {
                $pdo->exec("ALTER TABLE `club_membership_applications` ADD COLUMN `reviewed_by` INT(10) UNSIGNED DEFAULT NULL AFTER `reviewed_at`");
            }
            if (!isset($existingCols['rejection_reason'])) {
                $pdo->exec("ALTER TABLE `club_membership_applications` ADD COLUMN `rejection_reason` TEXT DEFAULT NULL AFTER `reviewed_by`");
            }
            if (!isset($existingCols['resigned_at'])) {
                $pdo->exec("ALTER TABLE `club_membership_applications` ADD COLUMN `resigned_at` DATETIME DEFAULT NULL AFTER `rejection_reason`");
            }
            if (!isset($existingCols['removed_by'])) {
                $pdo->exec("ALTER TABLE `club_membership_applications` ADD COLUMN `removed_by` INT(10) UNSIGNED DEFAULT NULL AFTER `resigned_at`");
            }
            if (!isset($existingCols['removed_at'])) {
                $pdo->exec("ALTER TABLE `club_membership_applications` ADD COLUMN `removed_at` DATETIME DEFAULT NULL AFTER `removed_by`");
            }
            if (!isset($existingCols['removal_reason'])) {
                $pdo->exec("ALTER TABLE `club_membership_applications` ADD COLUMN `removal_reason` TEXT DEFAULT NULL AFTER `removed_at`");
            }

            // Check if status ENUM contains Resigned and Removed
            if (isset($existingCols['status'])) {
                $typeStr = strtolower((string) ($existingCols['status']['Type'] ?? ''));
                if (!str_contains($typeStr, 'resigned') || !str_contains($typeStr, 'removed')) {
                    $pdo->exec("ALTER TABLE `club_membership_applications` MODIFY COLUMN `status` ENUM('Pending','Approved','Rejected','Resigned','Removed') NOT NULL DEFAULT 'Pending'");
                }
            }

            // Check active_membership_token virtual column
            if (!isset($existingCols['active_membership_token'])) {
                try {
                    $pdo->exec("ALTER TABLE `club_membership_applications` ADD COLUMN `active_membership_token` VARCHAR(20) GENERATED ALWAYS AS (CASE WHEN `status` IN ('Pending', 'Approved') THEN 'ACTIVE' ELSE NULL END) VIRTUAL AFTER `status`");
                } catch (Throwable $e) {
                    error_log('active_membership_token virtual column error: ' . $e->getMessage());
                }
            }

            // Check indexes on club_membership_applications
            try {
                $idxResult = $pdo->query("SHOW INDEX FROM `club_membership_applications`");
                $existingIndexes = [];
                while ($idxRow = $idxResult->fetch(PDO::FETCH_ASSOC)) {
                    $existingIndexes[$idxRow['Key_name']] = true;
                }

                if (isset($existingIndexes['uniq_application_pending']) && !isset($existingIndexes['uniq_active_membership'])) {
                    try {
                        $pdo->exec("ALTER TABLE `club_membership_applications` DROP INDEX `uniq_application_pending`");
                    } catch (Throwable $e) {}
                }
                if (!isset($existingIndexes['uniq_active_membership'])) {
                    try {
                        $pdo->exec("ALTER TABLE `club_membership_applications` ADD UNIQUE KEY `uniq_active_membership` (`club_id`, `user_id`, `active_membership_token`)");
                    } catch (Throwable $e) {}
                }
                if (!isset($existingIndexes['idx_membership_status'])) {
                    try {
                        $pdo->exec("ALTER TABLE `club_membership_applications` ADD KEY `idx_membership_status` (`status`)");
                    } catch (Throwable $e) {}
                }
            } catch (Throwable $e) {
                error_log('cocurricularEnsureDatabaseSchema index error: ' . $e->getMessage());
            }
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema applications error: ' . $e->getMessage());
        }

        // 3. club_announcements table: is_ai_generated, ai_model, ai_generated_at
        try {
            $annCols = [];
            $annColsResult = $pdo->query("SHOW COLUMNS FROM `club_announcements`");
            while ($row = $annColsResult->fetch(PDO::FETCH_ASSOC)) {
                $annCols[strtolower((string) $row['Field'])] = true;
            }

            if (!isset($annCols['is_ai_generated'])) {
                $pdo->exec("ALTER TABLE `club_announcements` ADD COLUMN `is_ai_generated` TINYINT(1) NOT NULL DEFAULT 0 AFTER `attachment_path`");
            }
            if (!isset($annCols['ai_model'])) {
                $pdo->exec("ALTER TABLE `club_announcements` ADD COLUMN `ai_model` VARCHAR(100) DEFAULT NULL AFTER `is_ai_generated`");
            }
            if (!isset($annCols['ai_generated_at'])) {
                $pdo->exec("ALTER TABLE `club_announcements` ADD COLUMN `ai_generated_at` DATETIME DEFAULT NULL AFTER `ai_model`");
            }
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema announcements error: ' . $e->getMessage());
        }

        // 4. cocurricular_notifications table
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `cocurricular_notifications` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT(10) UNSIGNED NOT NULL,
                    `title` VARCHAR(255) NOT NULL,
                    `message` TEXT NOT NULL,
                    `type` VARCHAR(50) NOT NULL DEFAULT 'general',
                    `related_id` INT(10) UNSIGNED DEFAULT NULL,
                    `related_module` VARCHAR(50) DEFAULT 'cocurricular',
                    `destination_url` VARCHAR(255) DEFAULT NULL,
                    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                    `read_at` DATETIME DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_notif_user_unread` (`user_id`, `is_read`),
                    KEY `idx_notif_created` (`created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema notifications error: ' . $e->getMessage());
        }

        // 5. cocurricular_fcm_tokens table
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `cocurricular_fcm_tokens` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT(10) UNSIGNED NOT NULL,
                    `fcm_token` TEXT NOT NULL,
                    `device_type` VARCHAR(50) DEFAULT 'browser',
                    `user_agent` VARCHAR(255) DEFAULT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `last_used_at` DATETIME DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_fcm_user_active` (`user_id`, `is_active`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema fcm_tokens error: ' . $e->getMessage());
        }

        // 6. Club Officer Elections tables (Task A)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_elections` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `club_id` INT(10) UNSIGNED NOT NULL,
                    `title` VARCHAR(191) NOT NULL,
                    `school_year` VARCHAR(40) NOT NULL DEFAULT '',
                    `description` TEXT DEFAULT NULL,
                    `nomination_start_at` DATETIME DEFAULT NULL,
                    `nomination_end_at` DATETIME DEFAULT NULL,
                    `voting_start_at` DATETIME DEFAULT NULL,
                    `voting_end_at` DATETIME DEFAULT NULL,
                    `status` ENUM('Draft','Nomination','Open','Closed','Finalized') NOT NULL DEFAULT 'Draft',
                    `finalized_at` DATETIME DEFAULT NULL,
                    `finalized_by` INT(10) UNSIGNED DEFAULT NULL,
                    `created_by` INT(10) UNSIGNED NOT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_election_club_status` (`club_id`, `status`),
                    KEY `idx_election_created_by` (`created_by`),
                    CONSTRAINT `fk_election_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_election_positions` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `election_id` INT(10) UNSIGNED NOT NULL,
                    `position_name` VARCHAR(120) NOT NULL,
                    `sort_order` INT(10) UNSIGNED NOT NULL DEFAULT 1,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_election_position` (`election_id`, `position_name`),
                    KEY `idx_election_position_sort` (`election_id`, `sort_order`),
                    CONSTRAINT `fk_election_position_election` FOREIGN KEY (`election_id`) REFERENCES `club_elections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_election_candidates` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `election_id` INT(10) UNSIGNED NOT NULL,
                    `position_id` INT(10) UNSIGNED NOT NULL,
                    `user_id` INT(10) UNSIGNED NOT NULL,
                    `manifesto` TEXT DEFAULT NULL,
                    `status` ENUM('Pending','Approved','Disqualified') NOT NULL DEFAULT 'Pending',
                    `reviewed_by` INT(10) UNSIGNED DEFAULT NULL,
                    `reviewed_at` DATETIME DEFAULT NULL,
                    `review_remarks` TEXT DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_election_candidate_user` (`election_id`, `user_id`),
                    KEY `idx_candidate_position_status` (`position_id`, `status`),
                    KEY `idx_candidate_user` (`user_id`),
                    CONSTRAINT `fk_candidate_election` FOREIGN KEY (`election_id`) REFERENCES `club_elections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_candidate_position` FOREIGN KEY (`position_id`) REFERENCES `club_election_positions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_election_votes` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `election_id` INT(10) UNSIGNED NOT NULL,
                    `position_id` INT(10) UNSIGNED NOT NULL,
                    `candidate_id` INT(10) UNSIGNED NOT NULL,
                    `voter_user_id` INT(10) UNSIGNED NOT NULL,
                    `voted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_election_position_voter` (`election_id`, `position_id`, `voter_user_id`),
                    KEY `idx_vote_candidate` (`candidate_id`),
                    KEY `idx_vote_voter` (`voter_user_id`),
                    CONSTRAINT `fk_vote_election` FOREIGN KEY (`election_id`) REFERENCES `club_elections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_vote_position` FOREIGN KEY (`position_id`) REFERENCES `club_election_positions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_vote_candidate` FOREIGN KEY (`candidate_id`) REFERENCES `club_election_candidates` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // Self-heal pre-existing draft election tables if columns/ENUMs differ
            $elStatusCol = $pdo->query("SHOW COLUMNS FROM `club_elections` LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
            if ($elStatusCol && stripos((string) ($elStatusCol['Type'] ?? ''), "'Open'") === false) {
                $pdo->exec("ALTER TABLE `club_elections` MODIFY COLUMN `status` ENUM('Draft','Nomination','Open','Voting','Closed','Finalized','Cancelled') NOT NULL DEFAULT 'Draft'");
            }

            $candCols = [];
            $candColRes = $pdo->query("SHOW COLUMNS FROM `club_election_candidates`");
            while ($cRow = $candColRes->fetch(PDO::FETCH_ASSOC)) {
                $candCols[strtolower((string) $cRow['Field'])] = $cRow;
            }
            if (isset($candCols['platform']) && strtoupper((string) ($candCols['platform']['Null'] ?? '')) === 'NO') {
                $pdo->exec("ALTER TABLE `club_election_candidates` MODIFY COLUMN `platform` TEXT DEFAULT NULL");
            }
            if (!isset($candCols['manifesto'])) {
                $pdo->exec("ALTER TABLE `club_election_candidates` ADD COLUMN `manifesto` TEXT DEFAULT NULL AFTER `user_id`");
            }
            if (!isset($candCols['review_remarks'])) {
                $pdo->exec("ALTER TABLE `club_election_candidates` ADD COLUMN `review_remarks` TEXT DEFAULT NULL AFTER `reviewed_at`");
            }
            if (isset($candCols['status']) && stripos((string) ($candCols['status']['Type'] ?? ''), "'Disqualified'") === false) {
                $pdo->exec("ALTER TABLE `club_election_candidates` MODIFY COLUMN `status` ENUM('Pending','Approved','Disqualified','Rejected','Withdrawn') NOT NULL DEFAULT 'Pending'");
            }
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema elections error: ' . $e->getMessage());
        }

        // 7. Event & Activity Logs table (Task B)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_activity_logs` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `club_id` INT(10) UNSIGNED DEFAULT NULL,
                    `event_id` INT(10) UNSIGNED DEFAULT NULL,
                    `actor_user_id` INT(10) UNSIGNED DEFAULT NULL,
                    `action_type` VARCHAR(60) NOT NULL,
                    `title` VARCHAR(191) NOT NULL,
                    `summary` TEXT NOT NULL,
                    `remarks` TEXT DEFAULT NULL,
                    `turnout_present` INT(10) UNSIGNED DEFAULT NULL,
                    `turnout_total` INT(10) UNSIGNED DEFAULT NULL,
                    `attachment_path` VARCHAR(255) DEFAULT NULL,
                    `logged_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_actlog_club_date` (`club_id`, `logged_at`),
                    KEY `idx_actlog_event` (`event_id`),
                    KEY `idx_actlog_type` (`action_type`),
                    KEY `idx_actlog_actor` (`actor_user_id`),
                    CONSTRAINT `fk_actlog_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
                    CONSTRAINT `fk_actlog_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema activity logs error: ' . $e->getMessage());
        }

        // 8. Club Achievement Records tables (Task C)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_achievements` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `club_id` INT(10) UNSIGNED NOT NULL,
                    `event_id` INT(10) UNSIGNED DEFAULT NULL,
                    `title` VARCHAR(191) NOT NULL,
                    `level` ENUM('School','District','Regional','National','International') NOT NULL DEFAULT 'School',
                    `category` VARCHAR(100) NOT NULL DEFAULT 'Competition',
                    `award_rank` VARCHAR(120) NOT NULL DEFAULT 'Winner',
                    `achieved_date` DATE NOT NULL,
                    `issuing_body` VARCHAR(191) DEFAULT NULL,
                    `description` TEXT DEFAULT NULL,
                    `certificate_path` VARCHAR(255) DEFAULT NULL,
                    `status` ENUM('Pending','Verified','Rejected') NOT NULL DEFAULT 'Pending',
                    `verified_by` INT(10) UNSIGNED DEFAULT NULL,
                    `verified_at` DATETIME DEFAULT NULL,
                    `verification_remarks` TEXT DEFAULT NULL,
                    `created_by` INT(10) UNSIGNED NOT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_ach_club_status` (`club_id`, `status`),
                    KEY `idx_ach_level` (`level`),
                    KEY `idx_ach_date` (`achieved_date`),
                    KEY `idx_ach_event` (`event_id`),
                    CONSTRAINT `fk_ach_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_ach_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_achievement_recipients` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `achievement_id` INT(10) UNSIGNED NOT NULL,
                    `user_id` INT(10) UNSIGNED NOT NULL,
                    `role_note` VARCHAR(120) DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_ach_recipient` (`achievement_id`, `user_id`),
                    KEY `idx_ach_recipient_user` (`user_id`),
                    CONSTRAINT `fk_ach_recipient_achievement` FOREIGN KEY (`achievement_id`) REFERENCES `club_achievements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema achievements error: ' . $e->getMessage());
        }

        // 9. Budget Requests tables (Task D)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_budget_requests` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `club_id` INT(10) UNSIGNED NOT NULL,
                    `event_id` INT(10) UNSIGNED DEFAULT NULL,
                    `title` VARCHAR(191) NOT NULL,
                    `purpose` TEXT NOT NULL,
                    `requested_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    `approved_amount` DECIMAL(12,2) DEFAULT NULL,
                    `actual_spent` DECIMAL(12,2) DEFAULT NULL,
                    `needed_date` DATE NOT NULL,
                    `status` ENUM('Draft','Submitted','Adviser_Approved','OSA_Approved','Rejected','Liquidated') NOT NULL DEFAULT 'Submitted',
                    `submitted_by` INT(10) UNSIGNED NOT NULL,
                    `adviser_reviewed_by` INT(10) UNSIGNED DEFAULT NULL,
                    `adviser_reviewed_at` DATETIME DEFAULT NULL,
                    `osa_reviewed_by` INT(10) UNSIGNED DEFAULT NULL,
                    `osa_reviewed_at` DATETIME DEFAULT NULL,
                    `liquidated_by` INT(10) UNSIGNED DEFAULT NULL,
                    `liquidated_at` DATETIME DEFAULT NULL,
                    `receipt_path` VARCHAR(255) DEFAULT NULL,
                    `remarks` TEXT DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_budget_club_status` (`club_id`, `status`),
                    KEY `idx_budget_event` (`event_id`),
                    KEY `idx_budget_needed` (`needed_date`),
                    CONSTRAINT `fk_budget_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_budget_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `club_budget_items` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `budget_request_id` INT(10) UNSIGNED NOT NULL,
                    `item_name` VARCHAR(191) NOT NULL,
                    `quantity` INT(10) UNSIGNED NOT NULL DEFAULT 1,
                    `unit_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                    PRIMARY KEY (`id`),
                    KEY `idx_budget_item_req` (`budget_request_id`),
                    CONSTRAINT `fk_budget_item_req` FOREIGN KEY (`budget_request_id`) REFERENCES `club_budget_requests` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema budget error: ' . $e->getMessage());
        }

        // 10. Inter-club Communication tables (Task E)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `interclub_threads` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `subject` VARCHAR(191) NOT NULL,
                    `sender_club_id` INT(10) UNSIGNED DEFAULT NULL,
                    `sender_user_id` INT(10) UNSIGNED NOT NULL,
                    `thread_type` ENUM('Collaboration','Joint Event','Inquiry','Official Notice') NOT NULL DEFAULT 'Collaboration',
                    `is_broadcast` TINYINT(1) NOT NULL DEFAULT 0,
                    `status` ENUM('Open','Closed') NOT NULL DEFAULT 'Open',
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_interclub_sender_club` (`sender_club_id`),
                    KEY `idx_interclub_status_upd` (`status`, `updated_at`),
                    CONSTRAINT `fk_interclub_sender_club` FOREIGN KEY (`sender_club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `interclub_recipients` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `thread_id` INT(10) UNSIGNED NOT NULL,
                    `target_club_id` INT(10) UNSIGNED NOT NULL,
                    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                    `read_at` DATETIME DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_interclub_recipient` (`thread_id`, `target_club_id`),
                    KEY `idx_interclub_rec_club` (`target_club_id`, `is_read`),
                    CONSTRAINT `fk_interclub_rec_thread` FOREIGN KEY (`thread_id`) REFERENCES `interclub_threads` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_interclub_rec_club` FOREIGN KEY (`target_club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `interclub_messages` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `thread_id` INT(10) UNSIGNED NOT NULL,
                    `sender_club_id` INT(10) UNSIGNED DEFAULT NULL,
                    `sender_user_id` INT(10) UNSIGNED NOT NULL,
                    `message` TEXT NOT NULL,
                    `attachment_path` VARCHAR(255) DEFAULT NULL,
                    `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_interclub_msg_thread` (`thread_id`, `sent_at`),
                    CONSTRAINT `fk_interclub_msg_thread` FOREIGN KEY (`thread_id`) REFERENCES `interclub_threads` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_interclub_msg_club` FOREIGN KEY (`sender_club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema interclub error: ' . $e->getMessage());
        }

        // 11. Volunteer Hour Tracking tables (Task F)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `volunteer_opportunities` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `club_id` INT(10) UNSIGNED NOT NULL,
                    `event_id` INT(10) UNSIGNED DEFAULT NULL,
                    `title` VARCHAR(191) NOT NULL,
                    `description` TEXT DEFAULT NULL,
                    `service_date` DATE NOT NULL,
                    `location` VARCHAR(191) DEFAULT NULL,
                    `max_hours` DECIMAL(5,2) NOT NULL DEFAULT 4.00,
                    `status` ENUM('Open','Closed') NOT NULL DEFAULT 'Open',
                    `created_by` INT(10) UNSIGNED NOT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_vol_opp_club_status` (`club_id`, `status`),
                    KEY `idx_vol_opp_date` (`service_date`),
                    CONSTRAINT `fk_vol_opp_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                    CONSTRAINT `fk_vol_opp_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `volunteer_hour_logs` (
                    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `opportunity_id` INT(10) UNSIGNED DEFAULT NULL,
                    `club_id` INT(10) UNSIGNED NOT NULL,
                    `user_id` INT(10) UNSIGNED NOT NULL,
                    `activity_title` VARCHAR(191) NOT NULL,
                    `service_date` DATE NOT NULL,
                    `hours_logged` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                    `proof_notes` TEXT DEFAULT NULL,
                    `proof_path` VARCHAR(255) DEFAULT NULL,
                    `status` ENUM('Pending','Verified','Rejected') NOT NULL DEFAULT 'Pending',
                    `verified_by` INT(10) UNSIGNED DEFAULT NULL,
                    `verified_at` DATETIME DEFAULT NULL,
                    `remarks` TEXT DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_vol_log_club_status` (`club_id`, `status`),
                    KEY `idx_vol_log_user_status` (`user_id`, `status`),
                    KEY `idx_vol_log_opp` (`opportunity_id`),
                    CONSTRAINT `fk_vol_log_opp` FOREIGN KEY (`opportunity_id`) REFERENCES `volunteer_opportunities` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
                    CONSTRAINT `fk_vol_log_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (Throwable $e) {
            error_log('cocurricularEnsureDatabaseSchema volunteer error: ' . $e->getMessage());
        }

    } catch (Throwable $e) {
        error_log('cocurricularEnsureDatabaseSchema general error: ' . $e->getMessage());
    }
}

/**
 * Backwards compatibility alias for cocurricularEnsureDatabaseSchema.
 */
function cocurricularEnsureAdviserSchema(): void
{
    cocurricularEnsureDatabaseSchema();
}

function cocurricularDb(): ?PDO
{
    try {
        $pdo = getCocurricularConnection();
        cocurricularEnsureDatabaseSchema();
        return $pdo;
    } catch (Throwable $e) {
        return null;
    }
}

function cocurricularStudentProfile(): array
{
    $userId = getCurrentUserId();
    if ($userId === null) {
        return [];
    }

    $pdo = db();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->prepare('SELECT id, full_name, email, student_id FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return [];
    }

    return [
        'user_id' => (int) $row['id'],
        'full_name' => (string) $row['full_name'],
        'email' => (string) $row['email'],
        'student_id' => (string) $row['student_id'],
        'program' => trim((string) ($_SESSION['student_program'] ?? 'Not set')),
        'year_level' => trim((string) ($_SESSION['student_year_level'] ?? 'Not set')),
    ];
}

function cocurricularGetDirectorySummary(): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['total' => 0, 'active' => 0, 'pending' => 0, 'inactive' => 0];
    }

    $counts = ['total' => 0, 'active' => 0, 'pending' => 0, 'inactive' => 0];
    $stmt = $pdo->query('SELECT status, COUNT(*) AS count FROM clubs GROUP BY status');
    foreach ($stmt->fetchAll() as $row) {
        $status = (string) $row['status'];
        $count = (int) $row['count'];
        $counts['total'] += $count;
        if ($status === 'Active') {
            $counts['active'] = $count;
        }
        if ($status === 'Pending') {
            $counts['pending'] = $count;
        }
        if ($status === 'Inactive') {
            $counts['inactive'] = $count;
        }
    }

    return $counts;
}

function cocurricularFetchCategories(): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->query('SELECT DISTINCT category FROM clubs ORDER BY category ASC');
    return array_values(array_filter(array_map(static fn($row) => trim((string) ($row['category'] ?? '')), $stmt->fetchAll())));
}

function cocurricularFetchClubs(string $search = '', string $status = '', string $category = ''): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT * FROM clubs WHERE 1=1';
    $params = [];

    if ($search !== '') {
        $sql .= ' AND (club_name LIKE ? OR category LIKE ? OR description LIKE ? OR adviser LIKE ?)';
        $term = '%' . $search . '%';
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
    }

    if (in_array($status, ['Active', 'Pending', 'Inactive'], true)) {
        $sql .= ' AND status = ?';
        $params[] = $status;
    }

    if ($category !== '') {
        $sql .= ' AND category = ?';
        $params[] = $category;
    }

    $sql .= ' ORDER BY FIELD(status, "Active", "Pending", "Inactive"), club_name ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function cocurricularGetClubById(int $clubId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM clubs WHERE id = ? LIMIT 1');
    $stmt->execute([$clubId]);
    $club = $stmt->fetch();
    return $club ?: null;
}

/**
 * Fetch all active faculty accounts from sms2_db.users eligible to be club advisers.
 *
 * @return list<array{id: int, username: string, full_name: string, email: string, role_key: string, role_label: string}>
 */
function cocurricularGetEligibleFacultyUsers(): array
{
    $pdo = db(); // Connect to main system db (sms2_db)
    if (!$pdo) {
        return [];
    }

    try {
        $sql = "
            SELECT u.id, u.username, u.full_name, u.email, u.role_key,
                   COALESCE(r.label, u.role_key) AS role_label
            FROM users u
            LEFT JOIN roles r ON r.role_key = u.role_key
            WHERE u.status = 'active'
              AND (
                  u.role_key IN ('faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair')
                  OR EXISTS (
                      SELECT 1 FROM role_permissions rp
                      WHERE rp.role_key = u.role_key
                        AND rp.module_key = 'faculty'
                        AND rp.granted = 1
                        AND rp.role_key NOT IN ('superadmin', 'sms_admin', 'student')
                  )
              )
            ORDER BY u.full_name ASC
        ";
        $stmt = $pdo->query($sql);
        $results = [];
        foreach ($stmt->fetchAll() as $row) {
            $results[] = [
                'id'         => (int) $row['id'],
                'username'   => (string) $row['username'],
                'full_name'  => (string) $row['full_name'],
                'email'      => (string) $row['email'],
                'role_key'   => (string) $row['role_key'],
                'role_label' => (string) $row['role_label'],
            ];
        }
        return $results;
    } catch (Throwable $e) {
        error_log('cocurricularGetEligibleFacultyUsers error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Validate and retrieve a single active faculty user from sms2_db.users.
 *
 * @param int $userId
 * @return array{id: int, username: string, full_name: string, email: string, role_key: string, role_label: string}|null
 */
function cocurricularGetFacultyUserById(int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }

    $pdo = db();
    if (!$pdo) {
        return null;
    }

    try {
        $sql = "
            SELECT u.id, u.username, u.full_name, u.email, u.role_key,
                   COALESCE(r.label, u.role_key) AS role_label
            FROM users u
            LEFT JOIN roles r ON r.role_key = u.role_key
            WHERE u.id = ? AND u.status = 'active'
              AND (
                  u.role_key IN ('faculty', 'adviser', 'panel', 'grammarian', 'research_director', 'hr', 'department_chair')
                  OR EXISTS (
                      SELECT 1 FROM role_permissions rp
                      WHERE rp.role_key = u.role_key
                        AND rp.module_key = 'faculty'
                        AND rp.granted = 1
                        AND rp.role_key NOT IN ('superadmin', 'sms_admin', 'student')
                  )
              )
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        return [
            'id'         => (int) $row['id'],
            'username'   => (string) $row['username'],
            'full_name'  => (string) $row['full_name'],
            'email'      => (string) $row['email'],
            'role_key'   => (string) $row['role_key'],
            'role_label' => (string) $row['role_label'],
        ];
    } catch (Throwable $e) {
        error_log('cocurricularGetFacultyUserById error: ' . $e->getMessage());
        return null;
    }
}

/**
 * Check whether a user is an active faculty member in sms2_db.
 */
function cocurricularIsValidFacultyUser(int $userId): bool
{
    return cocurricularGetFacultyUserById($userId) !== null;
}

/**
 * Assign an existing Faculty user as the adviser of a specific club.
 *
 * @param int $clubId
 * @param int $facultyUserId Must be a valid active Faculty user in sms2_db.users (or 0 to unassign)
 * @param int $assignedByUserId OSA / Admin performing the assignment
 * @return array{success: bool, message: string, club?: array, adviser?: array}
 */
function cocurricularAssignClubAdviser(int $clubId, int $facultyUserId, int $assignedByUserId): array
{
    cocurricularEnsureAdviserSchema();

    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return ['success' => false, 'message' => 'Invalid club selected.'];
    }

    $club = cocurricularGetClubById($clubId);
    if (!$club) {
        return ['success' => false, 'message' => 'Club not found.'];
    }

    // Support unassigning if 0 or negative
    if ($facultyUserId <= 0) {
        return cocurricularUnassignClubAdviser($clubId, $assignedByUserId);
    }

    $faculty = cocurricularGetFacultyUserById($facultyUserId);
    if (!$faculty) {
        return ['success' => false, 'message' => 'The selected user is not a valid active Faculty member.'];
    }

    try {
        $stmt = $pdo->prepare('
            UPDATE clubs
            SET adviser_id = :adviser_id,
                adviser = :adviser_name,
                adviser_email = :adviser_email,
                updated_at = NOW()
            WHERE id = :id
        ');

        $stmt->execute([
            ':adviser_id'    => $faculty['id'],
            ':adviser_name'  => $faculty['full_name'],
            ':adviser_email' => $faculty['email'] !== '' ? $faculty['email'] : null,
            ':id'            => $clubId,
        ]);

        $updatedClub = cocurricularGetClubById($clubId);

        // Record audit trail in main system
        if (function_exists('smsLogAudit')) {
            smsLogAudit(
                $assignedByUserId,
                'assign_faculty_adviser',
                "Assigned Faculty {$faculty['full_name']} (ID: {$faculty['id']}) as adviser to club '{$club['club_name']}' (ID: {$clubId})",
                'cocurricular'
            );
        }

        // Send in-app notification to the assigned faculty user
        if (function_exists('cocurricularCreateNotification')) {
            cocurricularCreateNotification([
                'user_id'         => $faculty['id'],
                'title'           => 'Assigned as Faculty Adviser',
                'message'         => "You have been assigned as the Faculty Adviser for {$club['club_name']}.",
                'type'            => 'adviser_assigned',
                'related_id'      => $clubId,
                'destination_url' => '/modules/cocurricular/pages/club-directory.php',
            ]);
        }

        return [
            'success' => true,
            'message' => "Successfully assigned {$faculty['full_name']} as the Faculty Adviser for {$club['club_name']}.",
            'club'    => $updatedClub,
            'adviser' => $faculty,
        ];
    } catch (Throwable $e) {
        error_log('cocurricularAssignClubAdviser error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to save adviser assignment: ' . $e->getMessage()];
    }
}

/**
 * Remove / unassign the faculty adviser from a specific club.
 *
 * @param int $clubId
 * @param int $assignedByUserId
 * @return array{success: bool, message: string, club?: array}
 */
function cocurricularUnassignClubAdviser(int $clubId, int $assignedByUserId): array
{
    cocurricularEnsureAdviserSchema();

    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return ['success' => false, 'message' => 'Invalid club selected.'];
    }

    $club = cocurricularGetClubById($clubId);
    if (!$club) {
        return ['success' => false, 'message' => 'Club not found.'];
    }

    try {
        $stmt = $pdo->prepare('
            UPDATE clubs
            SET adviser_id = NULL,
                adviser = "None",
                adviser_email = NULL,
                updated_at = NOW()
            WHERE id = :id
        ');
        $stmt->execute([':id' => $clubId]);

        if (function_exists('smsLogAudit')) {
            smsLogAudit(
                $assignedByUserId,
                'unassign_faculty_adviser',
                "Removed adviser from club '{$club['club_name']}' (ID: {$clubId})",
                'cocurricular'
            );
        }

        return [
            'success' => true,
            'message' => "Adviser removed from {$club['club_name']}.",
            'club'    => cocurricularGetClubById($clubId),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularUnassignClubAdviser error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to unassign adviser: ' . $e->getMessage()];
    }
}

/**
 * Create a new student club in cocurricular_db.clubs.
 * Enforces server-side validation, uniqueness of club name, and optional verified faculty adviser assignment.
 *
 * @param array $input
 * @param int $createdByUserId
 * @return array{success: bool, message: string, club_id?: int, club?: array}
 */
function cocurricularCreateClub(array $input, int $createdByUserId): array
{
    cocurricularEnsureAdviserSchema();

    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database connection unavailable.'];
    }

    $clubName = trim((string) ($input['club_name'] ?? ''));
    if ($clubName === '') {
        return ['success' => false, 'message' => 'Club name is required.'];
    }
    if (mb_strlen($clubName) > 191) {
        return ['success' => false, 'message' => 'Club name must not exceed 191 characters.'];
    }

    // Verify name uniqueness
    $stmt = $pdo->prepare('SELECT id FROM clubs WHERE club_name = ? LIMIT 1');
    $stmt->execute([$clubName]);
    if ($stmt->fetch()) {
        return ['success' => false, 'message' => 'A club with this name already exists. Please choose a unique name.'];
    }

    $category = trim((string) ($input['category'] ?? ''));
    if ($category === '') {
        return ['success' => false, 'message' => 'Club category is required.'];
    }
    if (mb_strlen($category) > 120) {
        return ['success' => false, 'message' => 'Category must not exceed 120 characters.'];
    }

    $description = trim((string) ($input['description'] ?? ''));
    if ($description === '') {
        return ['success' => false, 'message' => 'Club description is required.'];
    }

    $contactPhone = trim((string) ($input['contact_phone'] ?? ''));
    if ($contactPhone !== '' && mb_strlen($contactPhone) > 60) {
        return ['success' => false, 'message' => 'Contact phone must not exceed 60 characters.'];
    }
    $contactPhoneVal = $contactPhone !== '' ? $contactPhone : null;

    $status = trim((string) ($input['status'] ?? 'Active'));
    if (!in_array($status, ['Active', 'Pending', 'Inactive'], true)) {
        $status = 'Active';
    }

    // Process optional adviser assignment
    $facultyUserId = isset($input['faculty_user_id']) ? (int) $input['faculty_user_id'] : (isset($input['adviser_id']) ? (int) $input['adviser_id'] : 0);
    $adviserId = null;
    $adviserName = 'None';
    $adviserEmail = null;

    if ($facultyUserId > 0) {
        $faculty = cocurricularGetFacultyUserById($facultyUserId);
        if (!$faculty) {
            return ['success' => false, 'message' => 'The selected adviser is not a valid active Faculty member.'];
        }
        $adviserId = (int) $faculty['id'];
        $adviserName = (string) $faculty['full_name'];
        $adviserEmail = $faculty['email'] !== '' ? (string) $faculty['email'] : null;
    }

    try {
        $stmt = $pdo->prepare('
            INSERT INTO clubs (club_name, category, description, adviser_id, adviser, adviser_email, contact_phone, status, created_at, updated_at)
            VALUES (:club_name, :category, :description, :adviser_id, :adviser, :adviser_email, :contact_phone, :status, NOW(), NOW())
        ');
        $stmt->execute([
            ':club_name'     => $clubName,
            ':category'      => $category,
            ':description'   => $description,
            ':adviser_id'    => $adviserId,
            ':adviser'       => $adviserName,
            ':adviser_email' => $adviserEmail,
            ':contact_phone' => $contactPhoneVal,
            ':status'        => $status,
        ]);

        $newClubId = (int) $pdo->lastInsertId();

        if (function_exists('smsLogAudit')) {
            smsLogAudit(
                $createdByUserId,
                'create_club',
                "Created new club '{$clubName}' (ID: {$newClubId}) with status '{$status}'",
                'cocurricular'
            );
        }

        return [
            'success' => true,
            'message' => "Club '{$clubName}' has been successfully created.",
            'club_id' => $newClubId,
            'club'    => cocurricularGetClubById($newClubId),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularCreateClub error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to create club: ' . $e->getMessage()];
    }
}

/**
 * Update an existing student club in cocurricular_db.clubs.
 * Uses explicit field handling and parameterized queries.
 *
 * @param int $clubId
 * @param array $input
 * @param int $updatedByUserId
 * @return array{success: bool, message: string, club?: array}
 */
function cocurricularUpdateClub(int $clubId, array $input, int $updatedByUserId): array
{
    cocurricularEnsureAdviserSchema();

    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return ['success' => false, 'message' => 'Invalid club selected.'];
    }

    $club = cocurricularGetClubById($clubId);
    if (!$club) {
        return ['success' => false, 'message' => 'Club not found.'];
    }

    $clubName = trim((string) ($input['club_name'] ?? $club['club_name']));
    if ($clubName === '') {
        return ['success' => false, 'message' => 'Club name is required.'];
    }
    if (mb_strlen($clubName) > 191) {
        return ['success' => false, 'message' => 'Club name must not exceed 191 characters.'];
    }

    // Verify name uniqueness among OTHER clubs
    $stmt = $pdo->prepare('SELECT id FROM clubs WHERE club_name = ? AND id != ? LIMIT 1');
    $stmt->execute([$clubName, $clubId]);
    if ($stmt->fetch()) {
        return ['success' => false, 'message' => 'Another club already uses this name. Please choose a unique name.'];
    }

    $category = trim((string) ($input['category'] ?? $club['category']));
    if ($category === '') {
        return ['success' => false, 'message' => 'Category is required.'];
    }
    if (mb_strlen($category) > 120) {
        return ['success' => false, 'message' => 'Category must not exceed 120 characters.'];
    }

    $description = trim((string) ($input['description'] ?? $club['description']));
    if ($description === '') {
        return ['success' => false, 'message' => 'Description is required.'];
    }

    $contactPhone = array_key_exists('contact_phone', $input)
        ? trim((string) $input['contact_phone'])
        : (string) ($club['contact_phone'] ?? '');
    if ($contactPhone !== '' && mb_strlen($contactPhone) > 60) {
        return ['success' => false, 'message' => 'Contact phone must not exceed 60 characters.'];
    }
    $contactPhoneVal = $contactPhone !== '' ? $contactPhone : null;

    $status = trim((string) ($input['status'] ?? $club['status']));
    if (!in_array($status, ['Active', 'Pending', 'Inactive'], true)) {
        $status = (string) $club['status'];
    }

    // Determine adviser fields
    $adviserId = !empty($club['adviser_id']) ? (int) $club['adviser_id'] : null;
    $adviserName = (string) ($club['adviser'] ?? 'None');
    $adviserEmail = !empty($club['adviser_email']) ? (string) $club['adviser_email'] : null;

    if (array_key_exists('faculty_user_id', $input) || array_key_exists('adviser_id', $input)) {
        $submittedFacultyId = isset($input['faculty_user_id']) ? (int) $input['faculty_user_id'] : (int) ($input['adviser_id'] ?? 0);
        if ($submittedFacultyId > 0) {
            $faculty = cocurricularGetFacultyUserById($submittedFacultyId);
            if (!$faculty) {
                return ['success' => false, 'message' => 'The selected adviser is not a valid active Faculty member.'];
            }
            $adviserId = (int) $faculty['id'];
            $adviserName = (string) $faculty['full_name'];
            $adviserEmail = $faculty['email'] !== '' ? (string) $faculty['email'] : null;
        } elseif ($submittedFacultyId === 0) {
            // Unassign explicitly
            $adviserId = null;
            $adviserName = 'None';
            $adviserEmail = null;
        }
    }

    try {
        $stmt = $pdo->prepare('
            UPDATE clubs
            SET club_name = :club_name,
                category = :category,
                description = :description,
                contact_phone = :contact_phone,
                status = :status,
                adviser_id = :adviser_id,
                adviser = :adviser,
                adviser_email = :adviser_email,
                updated_at = NOW()
            WHERE id = :id
        ');
        $stmt->execute([
            ':club_name'     => $clubName,
            ':category'      => $category,
            ':description'   => $description,
            ':contact_phone' => $contactPhoneVal,
            ':status'        => $status,
            ':adviser_id'    => $adviserId,
            ':adviser'       => $adviserName,
            ':adviser_email' => $adviserEmail,
            ':id'            => $clubId,
        ]);

        if (function_exists('smsLogAudit')) {
            smsLogAudit(
                $updatedByUserId,
                'update_club',
                "Updated club '{$clubName}' (ID: {$clubId})",
                'cocurricular'
            );
        }

        return [
            'success' => true,
            'message' => "Club '{$clubName}' has been updated successfully.",
            'club'    => cocurricularGetClubById($clubId),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularUpdateClub error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update club: ' . $e->getMessage()];
    }
}

/**
 * Activate, deactivate, or update status of a club.
 * Non-destructive: strictly a status change; preserves all child records.
 *
 * @param int $clubId
 * @param string $newStatus 'Active' | 'Inactive' | 'Pending'
 * @param int $updatedByUserId
 * @return array{success: bool, message: string, club?: array}
 */
function cocurricularSetClubStatus(int $clubId, string $newStatus, int $updatedByUserId): array
{
    cocurricularEnsureAdviserSchema();

    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return ['success' => false, 'message' => 'Invalid club selected.'];
    }

    if (!in_array($newStatus, ['Active', 'Inactive', 'Pending'], true)) {
        return ['success' => false, 'message' => 'Invalid status specified. Valid statuses are Active, Inactive, and Pending.'];
    }

    $club = cocurricularGetClubById($clubId);
    if (!$club) {
        return ['success' => false, 'message' => 'Club not found.'];
    }

    try {
        $stmt = $pdo->prepare('UPDATE clubs SET status = :status, updated_at = NOW() WHERE id = :id');
        $stmt->execute([
            ':status' => $newStatus,
            ':id'     => $clubId,
        ]);

        if (function_exists('smsLogAudit')) {
            smsLogAudit(
                $updatedByUserId,
                'set_club_status',
                "Changed status of club '{$club['club_name']}' (ID: {$clubId}) from '{$club['status']}' to '{$newStatus}'",
                'cocurricular'
            );
        }

        $actionLabel = $newStatus === 'Active' ? 'activated' : ($newStatus === 'Inactive' ? 'deactivated' : 'set to Pending');
        return [
            'success' => true,
            'message' => "Club '{$club['club_name']}' has been {$actionLabel}.",
            'club'    => cocurricularGetClubById($clubId),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularSetClubStatus error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update club status: ' . $e->getMessage()];
    }
}

function cocurricularFetchClubOfficers(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->prepare('SELECT officer_name, position FROM club_officers WHERE club_id = ? ORDER BY position ASC, officer_name ASC');
    $stmt->execute([$clubId]);
    return $stmt->fetchAll();
}

function cocurricularCountClubMembers(int $clubId): int
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return 0;
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM club_membership_applications WHERE club_id = ? AND status = 'Approved'");
    $stmt->execute([$clubId]);
    return (int) $stmt->fetchColumn();
}

function cocurricularFetchStudentMemberships(int $userId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT a.*, c.club_name, c.category, c.status AS club_status
            FROM club_membership_applications a
            LEFT JOIN clubs c ON c.id = a.club_id
            WHERE a.user_id = ?
            ORDER BY a.submitted_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function cocurricularFetchLatestStudentMembershipForClub(int $clubId, int $userId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return null;
    }

    $sql = 'SELECT a.*, c.club_name, c.category
            FROM club_membership_applications a
            LEFT JOIN clubs c ON c.id = a.club_id
            WHERE a.club_id = ?
              AND a.user_id = ?
            ORDER BY a.submitted_at DESC
            LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$clubId, $userId]);
    $membership = $stmt->fetch();
    return $membership ?: null;
}

function cocurricularFetchApprovedMembershipForClub(int $clubId, int $userId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return null;
    }

    $sql = 'SELECT a.*, c.club_name, c.category, c.description, c.adviser, c.adviser_email, c.contact_phone, c.status AS club_status
            FROM club_membership_applications a
            INNER JOIN clubs c ON c.id = a.club_id
            WHERE a.club_id = ?
              AND a.user_id = ?
              AND a.status = "Approved"
            ORDER BY a.reviewed_at DESC, a.submitted_at DESC
            LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$clubId, $userId]);
    $membership = $stmt->fetch();
    return $membership ?: null;
}

function cocurricularHasApprovedMembershipForClub(int $clubId, int $userId): bool
{
    return cocurricularFetchApprovedMembershipForClub($clubId, $userId) !== null;
}

function cocurricularStudentMembershipStatus(int $clubId, int $userId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0 || $userId <= 0) {
        return ['pending' => false, 'approved' => false, 'rejected' => false, 'resigned' => false, 'status' => null];
    }

    $stmt = $pdo->prepare('
        SELECT id, status, submitted_at, reviewed_at, resigned_at
        FROM club_membership_applications
        WHERE club_id = ? AND user_id = ?
        ORDER BY reviewed_at DESC, submitted_at DESC
    ');
    $stmt->execute([$clubId, $userId]);
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        return ['pending' => false, 'approved' => false, 'rejected' => false, 'resigned' => false, 'status' => null];
    }

    $hasApproved = false;
    $hasPending = false;
    $hasRejected = false;
    $hasResigned = false;
    $latestStatus = (string) ($rows[0]['status'] ?? '');

    foreach ($rows as $row) {
        $st = (string) ($row['status'] ?? '');
        if ($st === 'Approved') {
            $hasApproved = true;
        } elseif ($st === 'Pending') {
            $hasPending = true;
        } elseif ($st === 'Rejected') {
            $hasRejected = true;
        } elseif ($st === 'Resigned') {
            $hasResigned = true;
        }
    }

    // Authoritative resolution:
    // If student has an Approved record and the latest status is not Resigned, they are actively Approved
    $isApproved = $hasApproved && ($latestStatus !== 'Resigned' && $latestStatus !== 'Removed');
    $isPending = !$isApproved && $hasPending;
    $isRejected = !$isApproved && !$isPending && ($latestStatus === 'Rejected' || ($hasRejected && !$hasResigned));
    $isResigned = !$isApproved && !$isPending && ($latestStatus === 'Resigned' || $hasResigned);

    $effectiveStatus = $isApproved ? 'Approved' : ($isPending ? 'Pending' : ($isResigned ? 'Resigned' : ($isRejected ? 'Rejected' : $latestStatus)));

    return [
        'pending'   => $isPending,
        'approved'  => $isApproved,
        'rejected'  => $isRejected,
        'resigned'  => $isResigned,
        'status'    => $effectiveStatus,
    ];
}

function cocurricularCreateMembershipApplication(array $input): bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO club_membership_applications
                (club_id, user_id, student_id, reason_for_joining, areas_of_interest, preferred_participation, agreement, status)
             VALUES
                (:club_id, :user_id, :student_id, :reason_for_joining, :areas_of_interest, :preferred_participation, :agreement, :status)'
        );

        return $stmt->execute([
            ':club_id' => $input['club_id'],
            ':user_id' => $input['user_id'],
            ':student_id' => $input['student_id'],
            ':reason_for_joining' => $input['reason_for_joining'],
            ':areas_of_interest' => $input['areas_of_interest'],
            ':preferred_participation' => $input['preferred_participation'],
            ':agreement' => $input['agreement'] ? 1 : 0,
            ':status' => 'Pending',
        ]);
    } catch (Throwable $e) {
        return false;
    }
}

function cocurricularGetClubAnnouncements(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT *
            FROM club_announcements
            WHERE club_id = ?
            ORDER BY is_pinned DESC, posted_at DESC, created_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$clubId]);
    return $stmt->fetchAll();
}

function cocurricularGetLatestClubAnnouncements(int $clubId, int $limit = 3): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $limit = max(1, (int) $limit);
    $sql = 'SELECT *
            FROM club_announcements
            WHERE club_id = ?
            ORDER BY is_pinned DESC, posted_at DESC, created_at DESC
            LIMIT ?';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$clubId, $limit]);
    return $stmt->fetchAll();
}

function cocurricularGetAnnouncementsForManagement(): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT a.*, c.club_name
            FROM club_announcements a
            INNER JOIN clubs c ON c.id = a.club_id
            ORDER BY a.is_pinned DESC, a.posted_at DESC, a.created_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    return $stmt->fetchAll();
}

function cocurricularGetAnnouncementById(int $announcementId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM club_announcements WHERE id = ? LIMIT 1');
    $stmt->execute([$announcementId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function cocurricularCreateClubAnnouncement(array $input): int|bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    $clubId = (int) ($input['club_id'] ?? 0);
    $title = trim((string) ($input['title'] ?? ''));
    $content = trim((string) ($input['content'] ?? ''));
    $postedAt = trim((string) ($input['posted_at'] ?? ''));
    $isPinned = !empty($input['is_pinned']) ? 1 : 0;
    $attachmentPath = trim((string) ($input['attachment_path'] ?? ''));

    $isAiGenerated = !empty($input['is_ai_generated']) ? 1 : 0;
    $aiModel = trim((string) ($input['ai_model'] ?? ''));
    $aiGeneratedAt = trim((string) ($input['ai_generated_at'] ?? ''));

    if ($clubId <= 0 || $title === '' || $content === '') {
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO club_announcements
                (club_id, title, content, posted_at, is_pinned, attachment_path, is_ai_generated, ai_model, ai_generated_at)
             VALUES
                (:club_id, :title, :content, :posted_at, :is_pinned, :attachment_path, :is_ai_generated, :ai_model, :ai_generated_at)'
        );
        $executed = $stmt->execute([
            ':club_id' => $clubId,
            ':title' => $title,
            ':content' => $content,
            ':posted_at' => $postedAt !== '' ? $postedAt : date('Y-m-d H:i:s'),
            ':is_pinned' => $isPinned,
            ':attachment_path' => $attachmentPath !== '' ? $attachmentPath : null,
            ':is_ai_generated' => $isAiGenerated,
            ':ai_model' => $isAiGenerated && $aiModel !== '' ? $aiModel : ($isAiGenerated ? 'gpt-4.1' : null),
            ':ai_generated_at' => $isAiGenerated && $aiGeneratedAt !== '' ? $aiGeneratedAt : ($isAiGenerated ? date('Y-m-d H:i:s') : null),
        ]);
        return $executed ? (int) $pdo->lastInsertId() : false;
    } catch (Throwable $e) {
        error_log('cocurricularCreateClubAnnouncement primary error: ' . $e->getMessage());
        // Fallback insert without AI tracking columns
        try {
            $fallbackStmt = $pdo->prepare(
                'INSERT INTO club_announcements
                    (club_id, title, content, posted_at, is_pinned, attachment_path)
                 VALUES
                    (:club_id, :title, :content, :posted_at, :is_pinned, :attachment_path)'
            );
            $fallbackExecuted = $fallbackStmt->execute([
                ':club_id' => $clubId,
                ':title' => $title,
                ':content' => $content,
                ':posted_at' => $postedAt !== '' ? $postedAt : date('Y-m-d H:i:s'),
                ':is_pinned' => $isPinned,
                ':attachment_path' => $attachmentPath !== '' ? $attachmentPath : null,
            ]);
            return $fallbackExecuted ? (int) $pdo->lastInsertId() : false;
        } catch (Throwable $fallbackErr) {
            error_log('cocurricularCreateClubAnnouncement fallback error: ' . $fallbackErr->getMessage());
            return false;
        }
    }
}

function cocurricularUpdateClubAnnouncement(int $announcementId, array $input): bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    $title = trim((string) ($input['title'] ?? ''));
    $content = trim((string) ($input['content'] ?? ''));
    $postedAt = trim((string) ($input['posted_at'] ?? ''));
    $isPinned = !empty($input['is_pinned']) ? 1 : 0;
    $attachmentPath = trim((string) ($input['attachment_path'] ?? ''));
    $isAiGenerated = isset($input['is_ai_generated']) ? (!empty($input['is_ai_generated']) ? 1 : 0) : null;
    $aiModel = trim((string) ($input['ai_model'] ?? ''));
    $aiGeneratedAt = trim((string) ($input['ai_generated_at'] ?? ''));

    if ($announcementId <= 0 || $title === '' || $content === '') {
        return false;
    }

    try {
        if ($isAiGenerated !== null) {
            $stmt = $pdo->prepare(
                'UPDATE club_announcements
                 SET title = :title,
                     content = :content,
                     posted_at = :posted_at,
                     is_pinned = :is_pinned,
                     attachment_path = :attachment_path,
                     is_ai_generated = :is_ai_generated,
                     ai_model = :ai_model,
                     ai_generated_at = :ai_generated_at,
                     updated_at = NOW()
                 WHERE id = :id'
            );
            return $stmt->execute([
                ':title' => $title,
                ':content' => $content,
                ':posted_at' => $postedAt !== '' ? $postedAt : date('Y-m-d H:i:s'),
                ':is_pinned' => $isPinned,
                ':attachment_path' => $attachmentPath !== '' ? $attachmentPath : null,
                ':is_ai_generated' => $isAiGenerated,
                ':ai_model' => $isAiGenerated && $aiModel !== '' ? $aiModel : ($isAiGenerated ? 'gpt-4.1' : null),
                ':ai_generated_at' => $isAiGenerated && $aiGeneratedAt !== '' ? $aiGeneratedAt : ($isAiGenerated ? date('Y-m-d H:i:s') : null),
                ':id' => $announcementId,
            ]);
        }

        $stmt = $pdo->prepare(
            'UPDATE club_announcements
             SET title = :title,
                 content = :content,
                 posted_at = :posted_at,
                 is_pinned = :is_pinned,
                 attachment_path = :attachment_path,
                 updated_at = NOW()
             WHERE id = :id'
        );
        return $stmt->execute([
            ':title' => $title,
            ':content' => $content,
            ':posted_at' => $postedAt !== '' ? $postedAt : date('Y-m-d H:i:s'),
            ':is_pinned' => $isPinned,
            ':attachment_path' => $attachmentPath !== '' ? $attachmentPath : null,
            ':id' => $announcementId,
        ]);
    } catch (Throwable $e) {
        return false;
    }
}

function cocurricularDeleteClubAnnouncement(int $announcementId): bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('DELETE FROM club_announcements WHERE id = ?');
        return $stmt->execute([$announcementId]);
    } catch (Throwable $e) {
        return false;
    }
}

function cocurricularNormalizeText(string $value): string
{
    return trim(preg_replace('/\s+/', ' ', $value));
}

function cocurricularGetEventSummaryCounts(): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['total' => 0, 'upcoming' => 0, 'published' => 0, 'draft' => 0, 'completed' => 0];
    }

    $stats = ['total' => 0, 'upcoming' => 0, 'published' => 0, 'draft' => 0, 'completed' => 0];

    try {
        $stmt = $pdo->query("SELECT status, COUNT(*) AS count FROM club_events GROUP BY status");
        foreach ($stmt->fetchAll() as $row) {
            $status = (string) ($row['status'] ?? '');
            $count = (int) ($row['count'] ?? 0);
            $stats['total'] += $count;
            if ($status === 'Published') {
                $stats['published'] = $count;
            }
            if ($status === 'Draft') {
                $stats['draft'] = $count;
            }
            if ($status === 'Completed') {
                $stats['completed'] = $count;
            }
        }

        $upcomingStmt = $pdo->query("SELECT COUNT(*) FROM club_events WHERE status = 'Published' AND event_date >= CURDATE()");
        $stats['upcoming'] = (int) $upcomingStmt->fetchColumn();
    } catch (Throwable $e) {
        return ['total' => 0, 'upcoming' => 0, 'published' => 0, 'draft' => 0, 'completed' => 0];
    }

    return $stats;
}

function cocurricularFetchEventsForManagement(string $search = '', int $clubId = 0, string $status = ''): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT e.*, c.club_name
            FROM club_events e
            INNER JOIN clubs c ON c.id = e.club_id
            WHERE 1=1';
    $params = [];

    if ($search !== '') {
        $term = '%' . $search . '%';
        $sql .= ' AND (e.title LIKE ? OR e.event_type LIKE ? OR e.venue LIKE ? OR c.club_name LIKE ?)';
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
    }

    if ($clubId > 0) {
        $sql .= ' AND e.club_id = ?';
        $params[] = $clubId;
    }

    if (in_array($status, ['Draft', 'Published', 'Completed', 'Cancelled'], true)) {
        $sql .= ' AND e.status = ?';
        $params[] = $status;
    }

    $sql .= ' ORDER BY e.event_date DESC, e.start_time DESC, e.created_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function cocurricularFetchEventParticipants(int $eventId, string $search = '', string $status = ''): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0) {
        return [];
    }

        $sql = 'SELECT ep.id, ep.user_id, ep.reviewed_by, p.student_id, p.full_name, ep.registered_at, ep.status,
               ep.reviewed_at, ep.rejection_note, ep.event_id, ep.club_id,
               c.adviser_id, e.title AS event_title, c.club_name,
               CASE WHEN NOT EXISTS (
                   SELECT 1
                   FROM club_event_participants newer
                   WHERE newer.event_id = ep.event_id
                       AND newer.user_id = ep.user_id
                       AND (newer.registered_at > ep.registered_at
                            OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
               ) THEN 1 ELSE 0 END AS is_current
            FROM club_event_participants ep
            INNER JOIN ' . cocurricularUsersTable() . ' p ON p.id = ep.user_id
            INNER JOIN club_events e ON e.id = ep.event_id
            INNER JOIN clubs c ON c.id = ep.club_id
            WHERE ep.event_id = ?';
    $params = [$eventId];
    $search = trim($search);
    if ($search !== '') {
        $sql .= ' AND (p.full_name LIKE ? OR p.student_id LIKE ?)';
        $term = '%' . $search . '%';
        $params[] = $term;
        $params[] = $term;
    }
    if (in_array($status, ['Pending', 'Approved', 'Rejected'], true)) {
        $sql .= ' AND ep.status = ?';
        $params[] = $status;
    }
    $sql .= ' ORDER BY ep.registered_at ASC, p.full_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function cocurricularCountEventParticipantsByStatus(int $eventId): array
{
    $counts = ['Total' => 0, 'Pending' => 0, 'Approved' => 0, 'Rejected' => 0];
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0) {
        return $counts;
    }

    $stmt = $pdo->prepare('SELECT status, COUNT(*) AS total FROM club_event_participants WHERE event_id = ? GROUP BY status');
    $stmt->execute([$eventId]);
    foreach ($stmt->fetchAll() as $row) {
        $status = (string) $row['status'];
        if (isset($counts[$status])) {
            $counts[$status] = (int) $row['total'];
            $counts['Total'] += (int) $row['total'];
        }
    }
    return $counts;
}

function cocurricularCountEventParticipants(int $eventId): int
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0) {
        return 0;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM club_event_participants WHERE event_id = ?');
    $stmt->execute([$eventId]);
    return (int) $stmt->fetchColumn();
}

function cocurricularGetEventById(int $eventId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM club_events WHERE id = ? LIMIT 1');
    $stmt->execute([$eventId]);
    $event = $stmt->fetch();
    return $event ?: null;
}

function cocurricularFetchPublishedEventsForClub(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->prepare(
        'SELECT *
         FROM club_events
         WHERE club_id = ?
           AND status = "Published"
         ORDER BY event_date ASC, start_time ASC, created_at DESC'
    );
    $stmt->execute([$clubId]);
    return $stmt->fetchAll();
}

function cocurricularGetAttendanceSessionStatus(
    string $startDate,
    string $startTime,
    string $endDate,
    string $endTime,
    ?DateTimeImmutable $now = null,
    bool $finalized = false
): string {
    if ($finalized) {
        return 'past';
    }

    try {
        $startAt = new DateTimeImmutable(trim($startDate . ' ' . $startTime));
        $endAt = new DateTimeImmutable(trim($endDate . ' ' . $endTime));
    } catch (Throwable $exception) {
        return 'past';
    }

    $current = $now ?? new DateTimeImmutable('now');
    if ($current < $startAt) {
        return 'upcoming';
    }
    if ($current <= $endAt) {
        return 'ongoing';
    }
    return 'past';
}

function cocurricularFetchStudentClubCalendarEvents(int $clubId, int $studentUserId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0 || $studentUserId <= 0) {
        return [];
    }

    $stmt = $pdo->prepare(
        'SELECT e.id, e.title, e.event_date, e.start_time, e.end_time, e.venue, c.club_name,
                EXISTS (
                    SELECT 1 FROM club_event_attendance a WHERE a.event_id = e.id
                ) AS has_attendance_session
         FROM club_events e
         INNER JOIN clubs c ON c.id = e.club_id
         WHERE e.club_id = ? AND e.status = "Published"
         ORDER BY e.event_date ASC, e.start_time ASC, e.id ASC'
    );
    $stmt->execute([$clubId]);
    $now = new DateTimeImmutable('now');
    $events = [];
    foreach ($stmt->fetchAll() as $event) {
        $event['attendance_state'] = cocurricularGetAttendanceSessionStatus(
            (string) $event['event_date'],
            (string) $event['start_time'],
            (string) $event['event_date'],
            (string) $event['end_time'],
            $now
        );
        $events[] = $event;
    }
    return $events;
}

function cocurricularFetchPinnedEventsForClub(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->prepare(
        'SELECT *
         FROM club_events
         WHERE club_id = ?
           AND status = "Published"
           AND is_pinned = 1
           AND event_date >= CURDATE()
         ORDER BY event_date ASC, start_time ASC, created_at DESC'
    );
    $stmt->execute([$clubId]);
    return $stmt->fetchAll();
}

function cocurricularHasEventInterest(int $eventId, int $userId): bool
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0 || $userId <= 0) {
        return false;
    }

    $stmt = $pdo->prepare('SELECT 1 FROM club_event_participants WHERE event_id = ? AND user_id = ? LIMIT 1');
    $stmt->execute([$eventId, $userId]);
    return (bool) $stmt->fetchColumn();
}

function cocurricularGetEventParticipationStatus(int $eventId, int $userId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0 || $userId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT id, status, rejection_note FROM club_event_participants WHERE event_id = ? AND user_id = ? ORDER BY registered_at DESC, id DESC LIMIT 1');
    $stmt->execute([$eventId, $userId]);
    $participation = $stmt->fetch();
    if (!$participation) {
        return null;
    }
    return [
        'id' => (int) $participation['id'],
        'status' => (string) $participation['status'],
        'rejection_note' => (string) ($participation['rejection_note'] ?? ''),
    ];
}

function cocurricularRegisterEventInterest(int $eventId, int $userId, int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0 || $userId <= 0 || $clubId <= 0) {
        return ['status' => 'error'];
    }

    try {
        $pdo->beginTransaction();
        $eventStmt = $pdo->prepare(
            'SELECT id, club_id, status, event_date
             FROM club_events
             WHERE id = ?' . ($clubId > 0 ? ' AND club_id = ?' : '') . '
             LIMIT 1'
        );
        $eventStmt->execute($clubId > 0 ? [$eventId, $clubId] : [$eventId]);
        $event = $eventStmt->fetch();
        if (!$event || (string) $event['status'] !== 'Published' || (string) $event['event_date'] < date('Y-m-d')) {
            $pdo->rollBack();
            return ['status' => 'invalid_event'];
        }

        // Verify that student holds an Approved membership in this club
        if (!cocurricularHasApprovedMembershipForClub((int) $event['club_id'], $userId)) {
            $pdo->rollBack();
            return ['status' => 'not_member'];
        }

        $latestStmt = $pdo->prepare(
            'SELECT status
             FROM club_event_participants
             WHERE event_id = ? AND user_id = ?
             ORDER BY registered_at DESC, id DESC
             LIMIT 1
             FOR UPDATE'
        );
        $latestStmt->execute([$eventId, $userId]);
        $latestStatus = $latestStmt->fetchColumn();
        if ($latestStatus === 'Pending') {
            $pdo->commit();
            return ['status' => 'pending'];
        }
        if ($latestStatus === 'Approved') {
            $pdo->commit();
            return ['status' => 'approved'];
        }

        $stmt = $pdo->prepare(
            'INSERT INTO club_event_participants (event_id, club_id, user_id, status)
             VALUES (:event_id, :club_id, :user_id, "Pending")'
        );
        $stmt->execute([
            ':event_id' => $eventId,
            ':club_id' => (int) $event['club_id'],
            ':user_id' => $userId,
        ]);
        $pdo->commit();
        return ['status' => 'registered'];
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['status' => 'error'];
    }
}

function cocurricularFetchEventParticipant(int $participantId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $participantId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT ep.id, ep.event_id, ep.club_id, ep.user_id, ep.status, ep.registered_at,
                ep.reviewed_at, ep.reviewed_by, ep.rejection_note,
                e.title AS event_title, c.club_name, c.adviser_id, u.full_name, u.student_id
         FROM club_event_participants ep
         INNER JOIN club_events e ON e.id = ep.event_id
         INNER JOIN clubs c ON c.id = ep.club_id
         INNER JOIN ' . cocurricularUsersTable() . ' u ON u.id = ep.user_id
         WHERE ep.id = ?
         LIMIT 1'
    );
    $stmt->execute([$participantId]);
    $participant = $stmt->fetch();
    return $participant ?: null;
}

function cocurricularReviewEventParticipant(int $participantId, int $reviewerUserId, string $status, string $rejectionNote = ''): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $participantId <= 0 || $reviewerUserId <= 0 || !in_array($status, ['Approved', 'Rejected'], true)) {
        return ['status' => 'error'];
    }
    if ($status === 'Rejected' && trim($rejectionNote) === '') {
        return ['status' => 'invalid_reason'];
    }

    $participant = cocurricularFetchEventParticipant($participantId);
    if (!$participant) {
        return ['status' => 'error'];
    }

    // Strict Authorization: Must be assigned Faculty Adviser for this club OR OSA / OSA Staff
    $isOsaAdmin = smsRoleAllowedForModule(['osa', 'staff'], 'cocurricular');
    $isAssignedAdviser = cocurricularIsFacultyAdviserOfClub($reviewerUserId, (int) $participant['club_id']);

    if (!$isOsaAdmin && !$isAssignedAdviser) {
        return ['status' => 'unauthorized'];
    }

    if ((string) $participant['status'] !== 'Pending') {
        return ['status' => 'invalid_transition'];
    }

    $stmt = $pdo->prepare(
        'UPDATE club_event_participants
         SET status = :status,
             reviewed_at = NOW(),
             reviewed_by = :reviewed_by,
             rejection_note = :rejection_note
         WHERE id = :id AND status = "Pending"'
    );
    $executed = $stmt->execute([
        ':status' => $status,
        ':reviewed_by' => $reviewerUserId,
        ':rejection_note' => $status === 'Rejected' ? trim($rejectionNote) : null,
        ':id' => $participantId,
    ]);
    $updated = $executed && $stmt->rowCount() === 1;
    if ($updated) {
        if ($status === 'Approved') {
            @cocurricularNotifyParticipationApproved($participantId);
        } else {
            @cocurricularNotifyParticipationRejected($participantId, trim($rejectionNote));
        }

        if (function_exists('smsLogAudit')) {
            smsLogAudit(
                $reviewerUserId,
                'review_event_participant',
                "Participant #{$participantId} marked as {$status} by user #{$reviewerUserId}",
                'cocurricular'
            );
        }

        return ['status' => strtolower($status)];
    }

    return ['status' => 'invalid_transition'];
}

function cocurricularCreateClubEvent(array $input): int|bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    $clubId = (int) ($input['club_id'] ?? 0);
    $title = trim((string) ($input['title'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $eventType = trim((string) ($input['event_type'] ?? ''));
    $eventDate = trim((string) ($input['event_date'] ?? ''));
    $startTime = trim((string) ($input['start_time'] ?? ''));
    $endTime = trim((string) ($input['end_time'] ?? ''));
    $venue = trim((string) ($input['venue'] ?? ''));
    $imagePath = trim((string) ($input['image_path'] ?? ''));
    $isPinned = !empty($input['is_pinned']) ? 1 : 0;
    $status = in_array((string) ($input['status'] ?? 'Draft'), ['Draft', 'Published', 'Completed', 'Cancelled'], true)
        ? (string) $input['status']
        : 'Draft';
    $createdBy = (int) ($input['created_by'] ?? 0);

    if ($clubId <= 0 || $title === '' || $eventType === '' || $eventDate === '' || $startTime === '' || $endTime === '' || $createdBy <= 0) {
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO club_events
                (club_id, title, description, event_type, event_date, start_time, end_time, venue, image_path, status, is_pinned, created_by)
             VALUES
                (:club_id, :title, :description, :event_type, :event_date, :start_time, :end_time, :venue, :image_path, :status, :is_pinned, :created_by)'
        );

        $executed = $stmt->execute([
            ':club_id' => $clubId,
            ':title' => $title,
            ':description' => $description,
            ':event_type' => $eventType,
            ':event_date' => $eventDate,
            ':start_time' => $startTime,
            ':end_time' => $endTime,
            ':venue' => $venue !== '' ? $venue : null,
            ':image_path' => $imagePath !== '' ? $imagePath : null,
            ':status' => $status,
            ':is_pinned' => $isPinned,
            ':created_by' => $createdBy,
        ]);
        $newId = $executed ? (int) $pdo->lastInsertId() : false;
        if ($newId && $status === 'Published') {
            @cocurricularNotifyEventPublished($newId);
        }
        return $newId;
    } catch (Throwable $e) {
        return false;
    }
}

function cocurricularGetAttendanceSession(int $attendanceId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $attendanceId <= 0) {
        return null;
    }

    $pdo->prepare('UPDATE club_event_attendance SET status = "Closed", closed_at = COALESCE(closed_at, NOW()), updated_at = NOW() WHERE id = ? AND status = "Open" AND attendance_deadline IS NOT NULL AND NOW() >= attendance_deadline')->execute([$attendanceId]);
    $stmt = $pdo->prepare('SELECT * FROM club_event_attendance WHERE id = ? LIMIT 1');
    $stmt->execute([$attendanceId]);
    $session = $stmt->fetch();
    return $session ?: null;
}

function cocurricularFetchAttendanceSessions(int $eventId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0) {
        return [];
    }
    $pdo->prepare('UPDATE club_event_attendance SET status = "Closed", closed_at = COALESCE(closed_at, NOW()), updated_at = NOW() WHERE event_id = ? AND status = "Open" AND attendance_deadline IS NOT NULL AND NOW() >= attendance_deadline')->execute([$eventId]);
    $stmt = $pdo->prepare(
        'SELECT a.*,
            (SELECT COUNT(*) FROM club_event_attendance_records r WHERE r.attendance_id = a.id) AS roster_total,
            (SELECT COUNT(*) FROM club_event_attendance_records r WHERE r.attendance_id = a.id AND r.attendance_status = "Present") AS present_count,
            (SELECT COUNT(*) FROM club_event_attendance_records r WHERE r.attendance_id = a.id AND r.attendance_status = "Absent") AS absent_count,
            0 AS late_count,
            (SELECT COUNT(*) FROM club_event_attendance_records r WHERE r.attendance_id = a.id AND r.attendance_status = "Not Marked") AS not_marked_count
         FROM club_event_attendance a WHERE a.event_id = ? ORDER BY a.session_date ASC, a.session_start_time ASC, a.id ASC'
    );
    $stmt->execute([$eventId]);
    return $stmt->fetchAll();
}

function cocurricularFetchStudentAttendanceData(int $clubId, int $studentUserId): array
{
    $empty = [
        'summary' => ['rate' => 0, 'present' => 0, 'absent' => 0, 'total' => 0],
        'sessions' => [],
        'available_sessions' => [],
    ];
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0 || $studentUserId <= 0) {
        return $empty;
    }

    $pdo->prepare(
        'UPDATE club_event_attendance a
         INNER JOIN club_events e ON e.id = a.event_id
         SET a.status = "Closed", a.closed_at = COALESCE(a.closed_at, NOW()), a.updated_at = NOW()
         WHERE e.club_id = ? AND a.status = "Open" AND a.attendance_deadline IS NOT NULL AND NOW() >= a.attendance_deadline'
    )->execute([$clubId]);

    $stmt = $pdo->prepare(
        'SELECT a.id AS attendance_id, a.status AS session_status, a.session_date, a.session_start_time,
                a.session_end_time, a.attendance_open_at, a.attendance_deadline, a.finalized_at,
                a.location, a.access_token, e.id AS event_id, e.title, e.event_date, e.start_time,
                e.end_time, e.venue, c.club_name, ar.attendance_status, ar.marked_at,
                ep.id AS approved_participant_id
         FROM club_event_attendance a
         INNER JOIN club_events e ON e.id = a.event_id AND e.status = "Published"
         INNER JOIN clubs c ON c.id = e.club_id
         INNER JOIN club_event_attendance_records ar ON ar.attendance_id = a.id AND ar.user_id = ?
         INNER JOIN club_event_participants ep
           ON ep.id = ar.participant_id AND ep.event_id = e.id AND ep.user_id = ? AND ep.status = "Approved"
         WHERE e.club_id = ?
           AND NOT EXISTS (
               SELECT 1 FROM club_event_participants newer
               WHERE newer.event_id = ep.event_id AND newer.user_id = ep.user_id
                 AND (newer.registered_at > ep.registered_at
                      OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
           )
         ORDER BY COALESCE(a.session_date, e.event_date) DESC,
                  COALESCE(a.session_start_time, e.start_time) DESC, a.id DESC'
    );
    $stmt->execute([$studentUserId, $studentUserId, $clubId]);

    $sessions = [];
    $availableSessions = [];
    $summary = ['rate' => 0, 'present' => 0, 'absent' => 0, 'total' => 0];
    $now = new DateTimeImmutable('now');
    foreach ($stmt->fetchAll() as $row) {
        $attendanceStatus = (string) ($row['attendance_status'] ?? 'Not Marked');
        $openAt = !empty($row['attendance_open_at']) ? new DateTimeImmutable((string) $row['attendance_open_at']) : null;
        $deadline = !empty($row['attendance_deadline']) ? new DateTimeImmutable((string) $row['attendance_deadline']) : null;
        $sessionStatus = (string) ($row['session_status'] ?? 'Not Started');
        $sessionDate = (string) ($row['session_date'] ?: $row['event_date']);
        $startTime = (string) ($row['session_start_time'] ?: $row['start_time']);
        $endTime = (string) ($row['session_end_time'] ?: $row['end_time']);
        $attendanceState = cocurricularGetAttendanceSessionStatus(
            $sessionDate,
            $startTime,
            $sessionDate,
            $endTime,
            $now,
            !empty($row['finalized_at'])
        );
        $studentStatus = 'Not Available';
        $available = false;

        if ($attendanceStatus === 'Present') {
            $studentStatus = 'Present';
        } elseif ($attendanceStatus === 'Absent') {
            $studentStatus = 'Absent';
        } elseif ($attendanceState === 'upcoming') {
            $studentStatus = 'Upcoming';
        } elseif ($attendanceState === 'ongoing') {
            $studentStatus = 'Attendance Available';
            $available = $sessionStatus === 'Open' && $openAt && $deadline && $now >= $openAt && $now < $deadline;
        } elseif ($sessionStatus === 'Closed' || ($deadline && $now >= $deadline)) {
            $studentStatus = !empty($row['finalized_at']) ? 'Absent' : 'Closed';
        }

        if ($attendanceState === 'past' && $studentStatus === 'Present') {
            $summary['present']++;
        } elseif ($attendanceState === 'past' && $studentStatus === 'Absent') {
            $summary['absent']++;
        }
        if ($attendanceState === 'past' && in_array($studentStatus, ['Present', 'Absent'], true)) {
            $summary['total']++;
        }
        if ($available && !empty($row['access_token'])) {
            $availableSessions[] = [
                'attendance_id' => (int) $row['attendance_id'],
                'event_id' => (int) $row['event_id'],
                'access_token' => (string) $row['access_token'],
            ];
        }
        if (!in_array($attendanceStatus, ['Present', 'Absent'], true)) {
            continue;
        }
        $sessions[] = [
            'attendance_id' => (int) $row['attendance_id'],
            'event_id' => (int) $row['event_id'],
            'club_name' => (string) $row['club_name'],
            'title' => (string) $row['title'],
            'date' => $sessionDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'venue' => (string) ($row['location'] ?: $row['venue'] ?: ''),
            'status' => $studentStatus,
            'attendance_state' => $attendanceState,
            'check_in_time' => $attendanceStatus === 'Present' ? (string) ($row['marked_at'] ?? '') : '',
            'available' => $available,
            'access_token' => $available ? (string) ($row['access_token'] ?? '') : '',
        ];
    }

    $summary['rate'] = $summary['total'] > 0 ? (int) round(($summary['present'] / $summary['total']) * 100) : 0;
    return ['summary' => $summary, 'sessions' => $sessions, 'available_sessions' => $availableSessions];
}

function cocurricularFetchAttendanceEvents(): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->query(
        'SELECT e.id, e.title, e.club_id, e.event_date, e.start_time, e.end_time, e.status AS event_status,
            c.club_name, COUNT(DISTINCT ep.id) AS approved_count
         FROM club_events e
         INNER JOIN clubs c ON c.id = e.club_id
         INNER JOIN club_event_participants ep ON ep.event_id = e.id AND ep.status = "Approved"
         LEFT JOIN club_event_participants newer
           ON newer.event_id = ep.event_id AND newer.user_id = ep.user_id
          AND (newer.registered_at > ep.registered_at
               OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
         WHERE newer.id IS NULL
         GROUP BY e.id, e.title, e.club_id, e.event_date, e.start_time, e.end_time, e.status, c.club_name
         ORDER BY e.event_date DESC, e.start_time DESC, e.id DESC'
    );
    return $stmt->fetchAll();
}

function cocurricularFetchAttendanceClubs(?int $facultyUserId = null): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $whereClause = 'WHERE NOT EXISTS (
        SELECT 1 FROM club_event_participants newer
        WHERE newer.event_id = ep.event_id AND newer.user_id = ep.user_id
          AND (newer.registered_at > ep.registered_at
               OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
    )';
    $params = [];

    if ($facultyUserId !== null && $facultyUserId > 0) {
        $whereClause .= ' AND c.adviser_id = ?';
        $params[] = $facultyUserId;
    }

    $sql = "SELECT DISTINCT c.id, c.club_name
     FROM clubs c
     INNER JOIN club_events e ON e.club_id = c.id AND e.status = 'Published'
     INNER JOIN club_event_participants ep ON ep.event_id = e.id AND ep.status = 'Approved'
     {$whereClause}
     ORDER BY c.club_name ASC";

    if (empty($params)) {
        $stmt = $pdo->query($sql);
    } else {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    }
    return $stmt->fetchAll();
}

function cocurricularFetchAttendanceEventsForClub(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return [];
    }
    $stmt = $pdo->prepare(
        'SELECT e.id, e.club_id, e.title, e.event_type, e.event_date, e.start_time, e.end_time, e.venue,
                c.club_name, COUNT(DISTINCT ep.id) AS approved_count
         FROM club_events e
         INNER JOIN clubs c ON c.id = e.club_id
         INNER JOIN club_event_participants ep ON ep.event_id = e.id AND ep.status = "Approved"
         LEFT JOIN club_event_participants newer
           ON newer.event_id = ep.event_id AND newer.user_id = ep.user_id
          AND (newer.registered_at > ep.registered_at
               OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
         WHERE e.club_id = ? AND e.status = "Published" AND newer.id IS NULL
         GROUP BY e.id, e.club_id, e.title, e.event_type, e.event_date, e.start_time, e.end_time, e.venue, c.club_name
         ORDER BY (e.event_date < CURDATE()), e.event_date ASC, e.start_time ASC'
    );
    $stmt->execute([$clubId]);
    return $stmt->fetchAll();
}

function cocurricularCreateAttendanceSession(int $eventId, int $osaUserId, array $configuration = []): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0 || $osaUserId <= 0) {
        return ['status' => 'error', 'message' => 'Invalid request or database unavailable.'];
    }

    try {
        $pdo->beginTransaction();
        $eventStmt = $pdo->prepare('SELECT id, club_id, title, event_date, start_time, end_time, venue, status FROM club_events WHERE id = ? LIMIT 1 FOR UPDATE');
        $eventStmt->execute([$eventId]);
        $event = $eventStmt->fetch();
        $clubId = (int) ($configuration['club_id'] ?? 0);
        if (!$event || $clubId <= 0 || (int) $event['club_id'] !== $clubId || !in_array((string) $event['status'], ['Published', 'Completed'], true)) {
            $pdo->rollBack();
            return ['status' => 'invalid_event', 'message' => 'Event not found or not eligible for attendance tracking.'];
        }

        $location = trim((string) ($configuration['location'] ?? $event['venue'] ?? ''));
        $sessionDate = trim((string) ($configuration['session_date'] ?? $event['event_date']));
        $sessionStart = trim((string) ($configuration['session_start_time'] ?? $event['start_time']));
        $sessionEnd = trim((string) ($configuration['session_end_time'] ?? $event['end_time']));
        $openAt = trim((string) ($configuration['attendance_open_at'] ?? ''));
        $deadline = trim((string) ($configuration['attendance_deadline'] ?? ''));
        $method = (string) ($configuration['attendance_method'] ?? 'QR + Attendance Code');
        if (!in_array($method, ['QR Code', 'Attendance Code', 'QR + Attendance Code'], true)) {
            $method = 'QR + Attendance Code';
        }

        if ($location === '' || $sessionDate === '' || $sessionStart === '' || $sessionEnd === '' || $openAt === '') {
            $pdo->rollBack();
            return ['status' => 'invalid_configuration', 'message' => 'Please fill in all required attendance fields.'];
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $sessionDate);
        $start = DateTimeImmutable::createFromFormat('!H:i:s', $sessionStart) ?: DateTimeImmutable::createFromFormat('!H:i', $sessionStart);
        $end = DateTimeImmutable::createFromFormat('!H:i:s', $sessionEnd) ?: DateTimeImmutable::createFromFormat('!H:i', $sessionEnd);
        $openDateTime = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s', $openAt)
            ?: (DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $openAt)
            ?: (DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $openAt)
            ?: DateTimeImmutable::createFromFormat('!Y-m-d H:i', $openAt)));

        if (!$date || $date->format('Y-m-d') !== $sessionDate) {
            $pdo->rollBack();
            return ['status' => 'invalid_configuration', 'message' => 'Session date is invalid.'];
        }
        if (!$start || !$end) {
            $pdo->rollBack();
            return ['status' => 'invalid_configuration', 'message' => 'Session start or end time is invalid.'];
        }
        if ($start >= $end) {
            $pdo->rollBack();
            return ['status' => 'invalid_configuration', 'message' => 'Session start time must be before the end time.'];
        }
        if (!$openDateTime) {
            $pdo->rollBack();
            return ['status' => 'invalid_configuration', 'message' => 'Attendance opening time is invalid.'];
        }

        $deadlineDb = null;
        if ($deadline !== '') {
            $deadlineDateTime = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s', $deadline)
                ?: (DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $deadline)
                ?: (DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $deadline)
                ?: DateTimeImmutable::createFromFormat('!Y-m-d H:i', $deadline)));

            if (!$deadlineDateTime) {
                $pdo->rollBack();
                return ['status' => 'invalid_configuration', 'message' => 'Attendance deadline format is invalid.'];
            }
            if ($openDateTime >= $deadlineDateTime) {
                $pdo->rollBack();
                return ['status' => 'invalid_configuration', 'message' => 'Attendance deadline must be after the attendance opening time.'];
            }
            $deadlineDb = $deadlineDateTime->format('Y-m-d H:i:s');
        }

        $duplicateStmt = $pdo->prepare(
            'SELECT id FROM club_event_attendance
             WHERE event_id = ? AND location = ? AND session_date = ? AND session_start_time = ?
               AND session_end_time = ? AND attendance_open_at = ?
               AND (attendance_deadline = ? OR (? IS NULL AND attendance_deadline IS NULL))
               AND attendance_method = ?
             LIMIT 1 FOR UPDATE'
        );
        $duplicateStmt->execute([
            $eventId,
            $location,
            $sessionDate,
            $sessionStart,
            $sessionEnd,
            $openDateTime->format('Y-m-d H:i:s'),
            $deadlineDb,
            $deadlineDb,
            $method
        ]);
        $duplicateId = (int) ($duplicateStmt->fetchColumn() ?: 0);
        if ($duplicateId > 0) {
            $pdo->rollBack();
            return [
                'status' => 'existing',
                'message' => 'An attendance session with this exact schedule already exists.',
                'session' => cocurricularGetAttendanceSession($duplicateId),
                'id' => $duplicateId,
                'session_id' => $duplicateId
            ];
        }

        $approvedStmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM club_event_participants ep
             WHERE ep.event_id = ? AND ep.status = "Approved"
               AND NOT EXISTS (
                   SELECT 1 FROM club_event_participants newer
                   WHERE newer.event_id = ep.event_id AND newer.user_id = ep.user_id
                     AND (newer.registered_at > ep.registered_at
                          OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
               )'
        );
        $approvedStmt->execute([$eventId]);
        if ((int) $approvedStmt->fetchColumn() === 0) {
            $pdo->rollBack();
            return [
                'status' => 'no_approved_participants',
                'message' => 'Cannot create attendance session: No approved participants found for this event.'
            ];
        }

        $accessToken = bin2hex(random_bytes(24));
        $attendanceCode = (string) random_int(100000, 999999);
        $insert = $pdo->prepare(
            'INSERT INTO club_event_attendance
                (event_id, opened_at, status, location, session_date, session_start_time, session_end_time,
                 attendance_open_at, attendance_deadline, attendance_method, access_token, attendance_code, created_by)
             VALUES (?, NOW(), "Open", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $eventId,
            $location,
            $sessionDate,
            $sessionStart,
            $sessionEnd,
            $openDateTime->format('Y-m-d H:i:s'),
            $deadlineDb,
            $method,
            $accessToken,
            $attendanceCode,
            $osaUserId
        ]);
        $sessionId = (int) $pdo->lastInsertId();
        $recordInsert = $pdo->prepare(
            'INSERT INTO club_event_attendance_records (attendance_id, event_id, participant_id, user_id)
             SELECT ?, ep.event_id, ep.id, ep.user_id
             FROM club_event_participants ep
             LEFT JOIN club_event_participants newer
               ON newer.event_id = ep.event_id AND newer.user_id = ep.user_id
              AND (newer.registered_at > ep.registered_at
                   OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
             WHERE ep.event_id = ? AND ep.status = "Approved" AND newer.id IS NULL'
        );
        $recordInsert->execute([$sessionId, $eventId]);
        $pdo->commit();

        try {
            @cocurricularNotifyAttendanceOpen($sessionId);
        } catch (Throwable $e) {
            error_log('cocurricularNotifyAttendanceOpen non-blocking error: ' . $e->getMessage());
        }

        return [
            'status' => 'created',
            'message' => 'Attendance session created successfully.',
            'session' => cocurricularGetAttendanceSession($sessionId),
            'id' => $sessionId,
            'session_id' => $sessionId
        ];
    } catch (PDOException $exception) {
        error_log('cocurricularCreateAttendanceSession error: ' . $exception->getMessage());
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['status' => 'error', 'message' => 'Unable to create attendance session due to a database error.'];
    }
}

function cocurricularOpenAttendance(int $attendanceId, int $osaUserId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $attendanceId <= 0 || $osaUserId <= 0) {
        return ['status' => 'error'];
    }

    try {
        $pdo->beginTransaction();
        $sessionStmt = $pdo->prepare('SELECT * FROM club_event_attendance WHERE id = ? LIMIT 1 FOR UPDATE');
        $sessionStmt->execute([$attendanceId]);
        $session = $sessionStmt->fetch();
        if (!$session) {
            $pdo->rollBack();
            return ['status' => 'not_found'];
        }
        if (!empty($session['attendance_deadline']) && new DateTimeImmutable('now') >= new DateTimeImmutable((string) $session['attendance_deadline'])) {
            $pdo->prepare('UPDATE club_event_attendance SET status = "Closed", closed_at = COALESCE(closed_at, NOW()), updated_at = NOW() WHERE id = ?')->execute([$attendanceId]);
            $pdo->commit();
            @cocurricularNotifyAttendanceClosed($attendanceId);
            return ['status' => 'closed', 'session' => cocurricularGetAttendanceSession($attendanceId)];
        }
        if ($session['status'] === 'Closed') {
            $pdo->rollBack();
            return ['status' => 'closed', 'session' => $session];
        }

        $insert = $pdo->prepare(
            'INSERT IGNORE INTO club_event_attendance_records
                (attendance_id, event_id, participant_id, user_id)
             SELECT :attendance_id, ep.event_id, ep.id, ep.user_id
             FROM club_event_participants ep
            WHERE ep.event_id = :event_id AND ep.status = "Approved"
               AND NOT EXISTS (
                   SELECT 1 FROM club_event_participants newer
                   WHERE newer.event_id = ep.event_id AND newer.user_id = ep.user_id
                     AND (newer.registered_at > ep.registered_at
                          OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
               )'
        );
        $insert->execute([':attendance_id' => (int) $session['id'], ':event_id' => (int) $session['event_id']]);

        $update = $pdo->prepare('UPDATE club_event_attendance SET status = "Open", opened_at = COALESCE(opened_at, NOW()), updated_at = NOW() WHERE id = ?');
        $update->execute([(int) $session['id']]);
        $pdo->commit();
        @cocurricularNotifyAttendanceOpen($attendanceId);
        $openedSession = cocurricularGetAttendanceSession($attendanceId);
        if ($openedSession) {
            cocurricularRecordActivityLog([
                'club_id'       => (int) ($openedSession['club_id'] ?? 0),
                'event_id'      => (int) ($openedSession['event_id'] ?? 0),
                'actor_user_id' => $osaUserId,
                'action_type'   => 'attendance_opened',
                'title'         => 'Attendance Opened: ' . (string) ($openedSession['event_title'] ?? 'Club Event'),
                'summary'       => 'Attendance session #' . $attendanceId . ' opened for approved participants.',
            ]);
        }
        return ['status' => 'open', 'session' => $openedSession];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['status' => 'error'];
    }
}

function cocurricularFetchAttendanceRoster(int $attendanceId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $attendanceId <= 0) {
        return [];
    }
    $stmt = $pdo->prepare(
        'SELECT ar.*, u.full_name, u.student_id
         FROM club_event_attendance_records ar
         INNER JOIN ' . cocurricularUsersTable() . ' u ON u.id = ar.user_id
         INNER JOIN club_event_attendance a ON a.id = ar.attendance_id
         WHERE a.id = ?
         ORDER BY u.full_name ASC'
    );
    $stmt->execute([$attendanceId]);
    return $stmt->fetchAll();
}

function cocurricularUpdateAttendanceRecord(int $attendanceId, int $recordId, int $osaUserId, string $status, ?string $remarks = null): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $attendanceId <= 0 || $recordId <= 0 || $osaUserId <= 0 || !in_array($status, ['Not Marked', 'Present', 'Absent'], true)) {
        return ['status' => 'error'];
    }
    $markedAt = $status === 'Not Marked' ? null : date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE club_event_attendance SET status = "Closed", closed_at = COALESCE(closed_at, NOW()), updated_at = NOW() WHERE id = ? AND status = "Open" AND attendance_deadline IS NOT NULL AND NOW() >= attendance_deadline')->execute([$attendanceId]);
    $stmt = $pdo->prepare(
        'UPDATE club_event_attendance_records ar
         INNER JOIN club_event_attendance a ON a.id = ar.attendance_id
         SET ar.attendance_status = ?, ar.marked_at = ?, ar.marked_by = ?, ar.remarks = ?, ar.updated_at = NOW()
                WHERE ar.id = ? AND a.id = ? AND a.status = "Open" AND a.finalized_at IS NULL'
            );
    $stmt->execute([$status, $markedAt, $status === 'Not Marked' ? null : $osaUserId, $remarks, $recordId, $attendanceId]);
    return $stmt->rowCount() === 1 ? ['status' => 'updated'] : ['status' => 'closed_or_missing'];
}

function cocurricularCloseAttendance(int $attendanceId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $attendanceId <= 0) {
        return ['status' => 'error'];
    }
    $stmt = $pdo->prepare('UPDATE club_event_attendance SET status = "Closed", closed_at = NOW(), updated_at = NOW() WHERE id = ? AND status = "Open" AND finalized_at IS NULL');
    $stmt->execute([$attendanceId]);
    if ($stmt->rowCount() !== 1) {
        return ['status' => 'invalid_transition'];
    }
    @cocurricularNotifyAttendanceClosed($attendanceId);
    $closedSession = cocurricularGetAttendanceSession($attendanceId);
    if ($closedSession) {
        cocurricularRecordActivityLog([
            'club_id'     => (int) ($closedSession['club_id'] ?? 0),
            'event_id'    => (int) ($closedSession['event_id'] ?? 0),
            'action_type' => 'attendance_closed',
            'title'       => 'Attendance Closed: ' . (string) ($closedSession['event_title'] ?? 'Club Event'),
            'summary'     => 'Attendance session #' . $attendanceId . ' closed for new responses.',
        ]);
    }
    return ['status' => 'closed', 'session' => $closedSession];
}

function cocurricularFinalizeAttendance(int $attendanceId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $attendanceId <= 0) {
        return ['status' => 'error'];
    }
    try {
        $pdo->beginTransaction();
        $sessionStmt = $pdo->prepare('SELECT * FROM club_event_attendance WHERE id = ? LIMIT 1 FOR UPDATE');
        $sessionStmt->execute([$attendanceId]);
        $session = $sessionStmt->fetch();
        if (!$session) { $pdo->rollBack(); return ['status' => 'not_found']; }
        if (!empty($session['finalized_at'])) { $pdo->rollBack(); return ['status' => 'finalized']; }
        if ((string) $session['status'] === 'Open') { $pdo->rollBack(); return ['status' => 'still_open']; }
        $pdo->prepare('UPDATE club_event_attendance_records SET attendance_status = "Absent", updated_at = NOW() WHERE attendance_id = ? AND attendance_status = "Not Marked"')->execute([$attendanceId]);
        $pdo->prepare('UPDATE club_event_attendance SET status = "Closed", finalized_at = NOW(), closed_at = COALESCE(closed_at, NOW()), updated_at = NOW() WHERE id = ?')->execute([$attendanceId]);
        $pdo->commit();
        @cocurricularNotifyAttendanceClosed($attendanceId);
        $finalizedSession = cocurricularGetAttendanceSession($attendanceId);
        if ($finalizedSession) {
            $tStats = cocurricularGetEventTurnoutStats((int) ($finalizedSession['event_id'] ?? 0));
            cocurricularRecordActivityLog([
                'club_id'         => (int) ($finalizedSession['club_id'] ?? 0),
                'event_id'        => (int) ($finalizedSession['event_id'] ?? 0),
                'action_type'     => 'attendance_finalized',
                'title'           => 'Attendance Finalized: ' . (string) ($finalizedSession['event_title'] ?? 'Club Event'),
                'summary'         => sprintf(
                    'Attendance session #%d finalized. Turnout: %d Present / %d Total (%.1f%%).',
                    $attendanceId,
                    $tStats['present'],
                    $tStats['total'],
                    $tStats['rate_pct']
                ),
                'turnout_present' => $tStats['present'],
                'turnout_total'   => $tStats['total'],
            ]);
        }
        return ['status' => 'finalized', 'session' => $finalizedSession];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        return ['status' => 'error'];
    }
}

function cocurricularGetAttendanceSummary(int $attendanceId): array
{
    $summary = ['total_eligible' => 0, 'present' => 0, 'absent' => 0, 'not_marked' => 0];
    $pdo = cocurricularDb();
    if (!$pdo || $attendanceId <= 0) {
        return $summary;
    }
    $stmt = $pdo->prepare('SELECT attendance_status, COUNT(*) AS total FROM club_event_attendance_records ar WHERE ar.attendance_id = ? GROUP BY attendance_status');
    $stmt->execute([$attendanceId]);
    foreach ($stmt->fetchAll() as $row) {
        $key = strtolower(str_replace(' ', '_', (string) $row['attendance_status']));
        if (isset($summary[$key])) {
            $summary[$key] = (int) $row['total'];
            $summary['total_eligible'] += (int) $row['total'];
        }
    }
    return $summary;
}

function cocurricularResolveAttendanceContext(string $credential): array
{
    $pdo = cocurricularDb();
    $credential = trim($credential);
    if (!$pdo || $credential === '') {
        return [];
    }

    $isNumeric = ctype_digit($credential);
    $sql = 'SELECT a.id AS attendance_id, e.id AS event_id, e.club_id
         FROM club_event_attendance a
         INNER JOIN club_events e ON e.id = a.event_id
         WHERE a.access_token = :c1 OR a.attendance_code = :c2';
    $params = [':c1' => $credential, ':c2' => $credential];
    if ($isNumeric) {
        $num = (int) $credential;
        $sql .= ' OR a.id = :num1 OR e.id = :num2';
        $params[':num1'] = $num;
        $params[':num2'] = $num;
    }
    $sql .= ' ORDER BY (a.status = "Open") DESC, a.id DESC LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $context = $stmt->fetch();
    if (!$context) {
        return [];
    }
    return [
        'attendance_id' => (int) $context['attendance_id'],
        'event_id' => (int) $context['event_id'],
        'club_id' => (int) $context['club_id'],
    ];
}

function cocurricularValidateStudentAttendance(string $credential, int $studentUserId): array
{
    $pdo = cocurricularDb();
    $credential = trim($credential);
    if (!$pdo || $credential === '' || $studentUserId <= 0) {
        return ['status' => 'invalid_code'];
    }

    try {
        $isNumeric = ctype_digit($credential);
        $sql = 'SELECT a.*, e.id AS event_id, e.title AS event_title, e.venue, e.status AS event_status, c.club_name
             FROM club_event_attendance a
             INNER JOIN club_events e ON e.id = a.event_id
             LEFT JOIN clubs c ON c.id = e.club_id
             WHERE a.access_token = :c1 OR a.attendance_code = :c2';
        $params = [':c1' => $credential, ':c2' => $credential];
        if ($isNumeric) {
            $num = (int) $credential;
            $sql .= ' OR a.id = :num1 OR (e.id = :num2 AND a.status = "Open") OR e.id = :num3';
            $params[':num1'] = $num;
            $params[':num2'] = $num;
            $params[':num3'] = $num;
        }
        $sql .= ' ORDER BY (a.status = "Open") DESC, a.id DESC LIMIT 1';
        $sessionStmt = $pdo->prepare($sql);
        $sessionStmt->execute($params);
        $session = $sessionStmt->fetch();
        if (!$session) {
            return ['status' => 'invalid_code'];
        }

        $now = new DateTimeImmutable('now');
        if ((string) $session['event_status'] !== 'Published') {
            return [
                'status' => 'closed',
                'event_title' => (string) ($session['event_title'] ?? ''),
                'club_name' => (string) ($session['club_name'] ?? ''),
                'session_date' => (string) ($session['session_date'] ?? ''),
                'location' => (string) ($session['location'] ?? ''),
                'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))),
            ];
        }
        if (!empty($session['finalized_at']) || (string) $session['status'] === 'Closed') {
            return [
                'status' => !empty($session['finalized_at']) ? 'finalized' : 'closed',
                'event_title' => (string) ($session['event_title'] ?? ''),
                'club_name' => (string) ($session['club_name'] ?? ''),
                'session_date' => (string) ($session['session_date'] ?? ''),
                'location' => (string) ($session['location'] ?? ''),
                'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))),
            ];
        }
        if ((string) $session['status'] !== 'Open') {
            return ['status' => 'not_open', 'event_title' => (string) ($session['event_title'] ?? ''), 'club_name' => (string) ($session['club_name'] ?? ''), 'session_date' => (string) ($session['session_date'] ?? ''), 'location' => (string) ($session['location'] ?? ''), 'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))), 'open_at' => (string) ($session['attendance_open_at'] ?? '')];
        }
        if (empty($session['attendance_open_at']) || empty($session['attendance_deadline']) || empty($session['session_date']) || empty($session['session_start_time'])) {
            return ['status' => 'not_open', 'event_title' => (string) ($session['event_title'] ?? ''), 'club_name' => (string) ($session['club_name'] ?? ''), 'session_date' => (string) ($session['session_date'] ?? ''), 'location' => (string) ($session['location'] ?? ''), 'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))), 'open_at' => (string) ($session['attendance_open_at'] ?? '')];
        }

        $openAt = new DateTimeImmutable((string) $session['attendance_open_at']);
        $deadline = new DateTimeImmutable((string) $session['attendance_deadline']);
        if ($now < $openAt) {
            return ['status' => 'not_open', 'event_title' => (string) ($session['event_title'] ?? ''), 'club_name' => (string) ($session['club_name'] ?? ''), 'session_date' => (string) ($session['session_date'] ?? ''), 'location' => (string) ($session['location'] ?? ''), 'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))), 'open_at' => (string) ($session['attendance_open_at'] ?? '')];
        }
        if ($now >= $deadline) {
            $pdo->prepare('UPDATE club_event_attendance SET status = "Closed", closed_at = COALESCE(closed_at, NOW()), updated_at = NOW() WHERE id = ?')->execute([(int) $session['id']]);
            return ['status' => 'expired', 'event_title' => (string) ($session['event_title'] ?? ''), 'club_name' => (string) ($session['club_name'] ?? ''), 'session_date' => (string) ($session['session_date'] ?? ''), 'location' => (string) ($session['location'] ?? ''), 'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))), 'open_at' => (string) ($session['attendance_open_at'] ?? '')];
        }

        $approvedStmt = $pdo->prepare(
            'SELECT ep.id
             FROM club_event_participants ep
             WHERE ep.event_id = ? AND ep.user_id = ? AND ep.status = "Approved"
               AND NOT EXISTS (
                   SELECT 1 FROM club_event_participants newer
                   WHERE newer.event_id = ep.event_id AND newer.user_id = ep.user_id
                     AND (newer.registered_at > ep.registered_at
                          OR (newer.registered_at = ep.registered_at AND newer.id > ep.id))
               )
             LIMIT 1'
        );
        $approvedStmt->execute([(int) $session['event_id'], $studentUserId]);
        $approvedParticipantId = (int) ($approvedStmt->fetchColumn() ?: 0);

        $recordStmt = $pdo->prepare(
            'SELECT ar.id, ar.attendance_status, ar.marked_at, ar.participant_id
             FROM club_event_attendance_records ar
             WHERE ar.attendance_id = ? AND ar.user_id = ?
             LIMIT 1'
        );
        $recordStmt->execute([(int) $session['id'], $studentUserId]);
        $record = $recordStmt->fetch();

        if (!$record || $approvedParticipantId <= 0 || (int) $record['participant_id'] !== $approvedParticipantId) {
            return ['status' => 'not_approved'];
        }

        if ((string) $record['attendance_status'] !== 'Not Marked') {
            $existingStatus = (string) $record['attendance_status'];
            return [
                'status' => 'already_recorded',
                'event_title' => (string) ($session['event_title'] ?? ''),
                'club_name' => (string) ($session['club_name'] ?? ''),
                'session_date' => (string) ($session['session_date'] ?? ''),
                'location' => (string) ($session['location'] ?? ''),
                'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))),
                'marked_at' => (string) ($record['marked_at'] ?? ''),
                'attendance_status' => $existingStatus,
                'response_label' => $existingStatus === 'Present' ? 'Attended' : 'Not Attended',
            ];
        }

        return [
            'status' => 'ready',
            'session_id' => (int) $session['id'],
            'event_id' => (int) $session['event_id'],
            'event_title' => (string) ($session['event_title'] ?? ''),
            'club_name' => (string) ($session['club_name'] ?? ''),
            'session_date' => (string) ($session['session_date'] ?? ''),
            'location' => (string) ($session['location'] ?? ''),
            'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))),
            'open_at' => (string) ($session['attendance_open_at'] ?? ''),
        ];
    } catch (Throwable $exception) {
        return ['status' => 'error'];
    }
}

function cocurricularSubmitStudentAttendance(string $credential, int $studentUserId, string $choice = 'yes'): array
{
    $pdo = cocurricularDb();
    $credential = trim($credential);
    if (!$pdo || $credential === '' || $studentUserId <= 0) {
        return ['status' => 'invalid_code'];
    }

    $validation = cocurricularValidateStudentAttendance($credential, $studentUserId);
    $status = (string) ($validation['status'] ?? 'error');
    if (!in_array($status, ['ready', 'already_recorded'], true)) {
        return $validation;
    }

    if ($status === 'already_recorded') {
        return $validation;
    }

    $isYes = in_array(strtolower(trim($choice)), ['yes', 'present', '1', 'true'], true);
    $attendanceStatus = $isYes ? 'Present' : 'Absent';
    $remarks = $isYes ? 'Student confirmed: Yes (Attended)' : 'Student confirmed: No (Not Attended)';
    $responseLabel = $isYes ? 'Attended' : 'Not Attended';

    try {
        $pdo->beginTransaction();
        $isNumeric = ctype_digit($credential);
        $sql = 'SELECT a.*, e.id AS event_id, e.title AS event_title, e.status AS event_status, c.club_name
             FROM club_event_attendance a
             INNER JOIN club_events e ON e.id = a.event_id
             LEFT JOIN clubs c ON c.id = e.club_id
             WHERE a.access_token = :c1 OR a.attendance_code = :c2';
        $params = [':c1' => $credential, ':c2' => $credential];
        if ($isNumeric) {
            $num = (int) $credential;
            $sql .= ' OR a.id = :num1 OR (e.id = :num2 AND a.status = "Open") OR e.id = :num3';
            $params[':num1'] = $num;
            $params[':num2'] = $num;
            $params[':num3'] = $num;
        }
        $sql .= ' ORDER BY (a.status = "Open") DESC, a.id DESC LIMIT 1 FOR UPDATE';
        $sessionStmt = $pdo->prepare($sql);
        $sessionStmt->execute($params);
        $session = $sessionStmt->fetch();
        if (!$session) {
            $pdo->rollBack();
            return ['status' => 'invalid_code'];
        }

        if ((string) $session['event_status'] !== 'Published') {
            $pdo->rollBack();
            return ['status' => 'closed'];
        }

        $recordStmt = $pdo->prepare(
            'SELECT ar.id, ar.attendance_status, ar.marked_at, ar.participant_id
             FROM club_event_attendance_records ar
             WHERE ar.attendance_id = ? AND ar.user_id = ?
             LIMIT 1
             FOR UPDATE'
        );
        $recordStmt->execute([(int) $session['id'], $studentUserId]);
        $record = $recordStmt->fetch();

        if (!$record) {
            $pdo->rollBack();
            return ['status' => 'not_approved'];
        }
        if ((string) $record['attendance_status'] !== 'Not Marked') {
            $pdo->rollBack();
            $existingStatus = (string) $record['attendance_status'];
            return [
                'status' => 'already_recorded',
                'event_title' => (string) ($session['event_title'] ?? ''),
                'club_name' => (string) ($session['club_name'] ?? ''),
                'session_date' => (string) ($session['session_date'] ?? ''),
                'location' => (string) ($session['location'] ?? ''),
                'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))),
                'marked_at' => (string) ($record['marked_at'] ?? ''),
                'attendance_status' => $existingStatus,
                'response_label' => $existingStatus === 'Present' ? 'Attended' : 'Not Attended',
            ];
        }

        $update = $pdo->prepare(
            'UPDATE club_event_attendance_records
             SET attendance_status = ?, marked_at = NOW(), marked_by = ?, remarks = ?, updated_at = NOW()
             WHERE id = ? AND attendance_status = "Not Marked"'
        );
        $update->execute([$attendanceStatus, $studentUserId, $remarks, (int) $record['id']]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            return ['status' => 'already_recorded'];
        }

        $pdo->commit();
        return [
            'status' => 'recorded',
            'event_title' => (string) ($session['event_title'] ?? ''),
            'club_name' => (string) ($session['club_name'] ?? ''),
            'session_date' => (string) ($session['session_date'] ?? ''),
            'location' => (string) ($session['location'] ?? ''),
            'time_range' => trim((string) (($session['session_start_time'] ?? '') . ' - ' . ($session['session_end_time'] ?? ''))),
            'marked_at' => date('Y-m-d H:i:s'),
            'attendance_status' => $attendanceStatus,
            'response_choice' => $isYes ? 'yes' : 'no',
            'response_label' => $responseLabel,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['status' => 'error'];
    }
}

function cocurricularUpdateClubEvent(int $eventId, array $input): bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    $clubId = (int) ($input['club_id'] ?? 0);
    $title = trim((string) ($input['title'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $eventType = trim((string) ($input['event_type'] ?? ''));
    $eventDate = trim((string) ($input['event_date'] ?? ''));
    $startTime = trim((string) ($input['start_time'] ?? ''));
    $endTime = trim((string) ($input['end_time'] ?? ''));
    $venue = trim((string) ($input['venue'] ?? ''));
    $imagePath = trim((string) ($input['image_path'] ?? ''));
    $isPinned = !empty($input['is_pinned']) ? 1 : 0;
    $status = in_array((string) ($input['status'] ?? 'Draft'), ['Draft', 'Published', 'Completed', 'Cancelled'], true)
        ? (string) $input['status']
        : 'Draft';

    if ($eventId <= 0 || $clubId <= 0 || $title === '' || $eventType === '' || $eventDate === '' || $startTime === '' || $endTime === '') {
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            'UPDATE club_events
             SET club_id = :club_id,
                 title = :title,
                 description = :description,
                 event_type = :event_type,
                 event_date = :event_date,
                 start_time = :start_time,
                 end_time = :end_time,
                 venue = :venue,
                 image_path = :image_path,
                 status = :status,
                 is_pinned = :is_pinned,
                 updated_at = NOW()
             WHERE id = :id'
        );

        $executed = $stmt->execute([
            ':club_id' => $clubId,
            ':title' => $title,
            ':description' => $description,
            ':event_type' => $eventType,
            ':event_date' => $eventDate,
            ':start_time' => $startTime,
            ':end_time' => $endTime,
            ':venue' => $venue !== '' ? $venue : null,
            ':image_path' => $imagePath !== '' ? $imagePath : null,
            ':status' => $status,
            ':is_pinned' => $isPinned,
            ':id' => $eventId,
        ]);
        if ($executed && $status === 'Published') {
            @cocurricularNotifyEventPublished($eventId);
        }
        return $executed;
    } catch (Throwable $e) {
        return false;
    }
}

function cocurricularUpdateEventStatus(int $eventId, string $newStatus): bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    if (!in_array($newStatus, ['Draft', 'Published', 'Completed', 'Cancelled'], true)) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('UPDATE club_events SET status = :status, updated_at = NOW() WHERE id = :id');
        $executed = $stmt->execute([
            ':status' => $newStatus,
            ':id' => $eventId,
        ]);
        if ($executed && $newStatus === 'Published') {
            @cocurricularNotifyEventPublished($eventId);
        }
        return $executed;
    } catch (Throwable $e) {
        return false;
    }
}

function cocurricularDeleteClubEvent(int $eventId): bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('DELETE FROM club_events WHERE id = ?');
        return $stmt->execute([$eventId]);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Fetch every application for Student Affairs, including its existing club.
 */
function cocurricularGetMembershipApplications(): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT a.*, c.id AS club_id, c.club_name, c.adviser, c.adviser_id, c.adviser_email, c.category
            FROM club_membership_applications a
            INNER JOIN clubs c ON c.id = a.club_id
            ORDER BY a.submitted_at DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Fetch one application and verify that its club still exists.
 */
function cocurricularGetMembershipApplication(int $applicationId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return null;
    }

    $sql = 'SELECT a.*, c.id AS club_id, c.club_name, c.adviser, c.adviser_id, c.adviser_email, c.category
            FROM club_membership_applications a
            INNER JOIN clubs c ON c.id = a.club_id
            WHERE a.id = ? LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$applicationId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Update a pending application status to Approved or Rejected.
 * Records reviewer ID, review timestamp, and rejection reason (if rejected).
 *
 * @param int $applicationId
 * @param string $newStatus 'Approved'|'Rejected'
 * @param int $reviewedBy User ID of reviewer (Faculty Adviser or OSA)
 * @param string|null $rejectionReason
 * @return bool
 */
function cocurricularUpdateMembershipApplicationStatus(
    int $applicationId,
    string $newStatus,
    int $reviewedBy = 0,
    ?string $rejectionReason = null
): bool {
    $pdo = cocurricularDb();
    if (!$pdo || $applicationId <= 0) {
        return false;
    }

    // Only allow specific transition statuses from Pending
    if (!in_array($newStatus, ['Approved', 'Rejected'], true)) {
        return false;
    }

    try {
        $sql = 'UPDATE club_membership_applications
                SET status = :status,
                    reviewed_at = NOW(),
                    reviewed_by = :reviewed_by,
                    rejection_reason = :rejection_reason,
                    updated_at = NOW()
                WHERE id = :id AND status = "Pending"';

        $stmt = $pdo->prepare($sql);
        $executed = $stmt->execute([
            ':status' => $newStatus,
            ':reviewed_by' => $reviewedBy > 0 ? $reviewedBy : null,
            ':rejection_reason' => ($newStatus === 'Rejected' && $rejectionReason !== null && trim($rejectionReason) !== '') ? trim($rejectionReason) : null,
            ':id' => $applicationId,
        ]);

        if ($executed && $stmt->rowCount() > 0) {
            $appInfo = cocurricularGetMembershipApplication($applicationId);
            if ($appInfo) {
                cocurricularRecordActivityLog([
                    'club_id'       => (int) ($appInfo['club_id'] ?? 0),
                    'actor_user_id' => $reviewedBy > 0 ? $reviewedBy : null,
                    'action_type'   => $newStatus === 'Approved' ? 'member_approved' : 'member_rejected',
                    'title'         => 'Membership ' . $newStatus . ' (' . (string) ($appInfo['student_id'] ?? 'Student') . ')',
                    'summary'       => 'Membership application #' . $applicationId . ' for ' . (string) ($appInfo['club_name'] ?? 'club') . ' marked as ' . $newStatus . '.',
                    'remarks'       => $rejectionReason,
                ]);
            }
            if (function_exists('smsLogAudit')) {
                smsLogAudit(
                    $reviewedBy > 0 ? $reviewedBy : null,
                    'review_membership_application',
                    "Application #{$applicationId} marked as {$newStatus}",
                    'cocurricular'
                );
            }
            return true;
        }

        return false;
    } catch (Throwable $e) {
        error_log('cocurricularUpdateMembershipApplicationStatus primary error: ' . $e->getMessage());
        // Fallback update in case reviewed_by or rejection_reason columns are missing
        try {
            $fallbackSql = 'UPDATE club_membership_applications
                            SET status = :status,
                                reviewed_at = NOW(),
                                updated_at = NOW()
                            WHERE id = :id AND status = "Pending"';
            $fallbackStmt = $pdo->prepare($fallbackSql);
            $fallbackExecuted = $fallbackStmt->execute([
                ':status' => $newStatus,
                ':id'     => $applicationId,
            ]);
            if ($fallbackExecuted && $fallbackStmt->rowCount() > 0) {
                return true;
            }
        } catch (Throwable $fallbackError) {
            error_log('cocurricularUpdateMembershipApplicationStatus fallback error: ' . $fallbackError->getMessage());
        }
        return false;
    }
}

/**
 * Resign from an approved club membership.
 * Transitions status from 'Approved' to 'Resigned' and sets resigned_at = NOW().
 * Preserves the historical record and frees active membership constraint.
 *
 * @param int $clubId
 * @param int $userId
 * @return array ['success' => bool, 'message' => string]
 */
function cocurricularResignMembership(int $clubId, int $userId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0 || $userId <= 0) {
        return ['success' => false, 'message' => 'Invalid club or user.'];
    }

    try {
        $findStmt = $pdo->prepare('
            SELECT id, club_id, user_id, status
            FROM club_membership_applications
            WHERE club_id = :club_id AND user_id = :user_id AND status = "Approved"
            ORDER BY submitted_at DESC
            LIMIT 1
        ');
        $findStmt->execute([':club_id' => $clubId, ':user_id' => $userId]);
        $app = $findStmt->fetch();

        if (!$app) {
            return ['success' => false, 'message' => 'No active approved membership found for this club.'];
        }

        $appId = (int) $app['id'];

        $updateStmt = $pdo->prepare('
            UPDATE club_membership_applications
            SET status = "Resigned",
                resigned_at = NOW(),
                updated_at = NOW()
            WHERE id = :id AND status = "Approved"
        ');
        $res = $updateStmt->execute([':id' => $appId]);

        if ($res && $updateStmt->rowCount() > 0) {
            if (function_exists('smsLogAudit')) {
                smsLogAudit(
                    $userId,
                    'resign_club_membership',
                    "User #{$userId} resigned from club #{$clubId} (Application #{$appId})",
                    'cocurricular'
                );
            }
            return ['success' => true, 'message' => 'You have successfully resigned from the club.'];
        }

        return ['success' => false, 'message' => 'Unable to update membership status.'];
    } catch (Throwable $e) {
        error_log('cocurricularResignMembership error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Database error while processing resignation.'];
    }
}

/**
 * Get approved members for a specific club.
 */
function cocurricularGetClubApprovedMembers(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT a.*, c.club_name
            FROM club_membership_applications a
            INNER JOIN clubs c ON c.id = a.club_id
            WHERE a.club_id = ? AND a.status = "Approved"
            ORDER BY a.submitted_at ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$clubId]);
    return $stmt->fetchAll();
}

/**
 * Get all approved members for Student Affairs.
 */
function cocurricularGetApprovedMembers(): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $sql = 'SELECT a.*, c.id AS club_id, c.club_name, c.adviser, c.adviser_email
            FROM club_membership_applications a
            INNER JOIN clubs c ON c.id = a.club_id
                WHERE a.status = "Approved"
                ORDER BY c.club_name ASC, a.submitted_at ASC';
    $stmt = $pdo->prepare($sql);
            $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Retrieve all clubs assigned to a specific Faculty Adviser.
 *
 * @param int $facultyUserId
 * @return array
 */
function cocurricularGetClubsForFacultyAdviser(int $facultyUserId): array
{
    cocurricularEnsureAdviserSchema();

    $pdo = cocurricularDb();
    if (!$pdo || $facultyUserId <= 0) {
        return [];
    }

    try {
        $stmt = $pdo->prepare('
            SELECT c.*,
                   (SELECT COUNT(*) FROM club_membership_applications m WHERE m.club_id = c.id AND m.status = "Approved") AS member_count,
                   (SELECT COUNT(*) FROM club_membership_applications p WHERE p.club_id = c.id AND p.status = "Pending") AS pending_count,
                   (SELECT COUNT(*) FROM club_events e WHERE e.club_id = c.id) AS event_count,
                   (SELECT COUNT(*) FROM club_announcements a WHERE a.club_id = c.id) AS announcement_count
            FROM clubs c
            WHERE c.adviser_id = ?
            ORDER BY c.club_name ASC
        ');
        $stmt->execute([$facultyUserId]);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('cocurricularGetClubsForFacultyAdviser error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Check whether a user is the assigned Faculty Adviser for a specific club.
 *
 * @param int $facultyUserId
 * @param int $clubId
 * @return bool
 */
function cocurricularIsFacultyAdviserOfClub(int $facultyUserId, int $clubId): bool
{
    cocurricularEnsureAdviserSchema();

    $pdo = cocurricularDb();
    if (!$pdo || $facultyUserId <= 0 || $clubId <= 0) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('SELECT 1 FROM clubs WHERE id = ? AND adviser_id = ? LIMIT 1');
        $stmt->execute([$clubId, $facultyUserId]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('cocurricularIsFacultyAdviserOfClub error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Fetch approved members for a club enriched with user details from sms2_db.users.
 *
 * @param int $clubId
 * @return array
 */
function cocurricularGetClubApprovedMembersEnriched(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return [];
    }

    try {
        $stmt = $pdo->prepare('
            SELECT a.id, a.club_id, a.user_id, a.student_id, a.reason_for_joining,
                   a.areas_of_interest, a.preferred_participation, a.status,
                   a.submitted_at, a.reviewed_at, c.club_name
            FROM club_membership_applications a
            INNER JOIN clubs c ON c.id = a.club_id
            WHERE a.club_id = ? AND a.status = "Approved"
            ORDER BY a.reviewed_at DESC, a.submitted_at DESC
        ');
        $stmt->execute([$clubId]);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return [];
        }

        // Enrich with sms2_db.users
        $mainDb = db();
        if ($mainDb) {
            $userIds = array_values(array_unique(array_filter(array_column($rows, 'user_id'))));
            if (!empty($userIds)) {
                $placeholders = implode(',', array_fill(0, count($userIds), '?'));
                $userStmt = $mainDb->prepare("SELECT id, full_name, email, student_id FROM users WHERE id IN ($placeholders)");
                $userStmt->execute($userIds);
                $usersMap = [];
                foreach ($userStmt->fetchAll() as $u) {
                    $usersMap[(int) $u['id']] = $u;
                }

                foreach ($rows as &$row) {
                    $uid = (int) $row['user_id'];
                    $userData = $usersMap[$uid] ?? null;
                    $row['student_name'] = $userData['full_name'] ?? 'Student #' . $row['student_id'];
                    $row['student_email'] = $userData['email'] ?? '';
                    if (!empty($userData['student_id'])) {
                        $row['student_id'] = $userData['student_id'];
                    }
                }
                unset($row);
            }
        }

        return $rows;
    } catch (Throwable $e) {
        error_log('cocurricularGetClubApprovedMembersEnriched error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Fetch pending membership applications for an adviser's club.
 *
 * @param int $clubId
 * @return array
 */
function cocurricularGetClubPendingApplicationsEnriched(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return [];
    }

    try {
        $stmt = $pdo->prepare('
            SELECT a.id, a.club_id, a.user_id, a.student_id, a.reason_for_joining,
                   a.areas_of_interest, a.preferred_participation, a.status,
                   a.submitted_at, c.club_name
            FROM club_membership_applications a
            INNER JOIN clubs c ON c.id = a.club_id
            WHERE a.club_id = ? AND a.status = "Pending"
            ORDER BY a.submitted_at ASC
        ');
        $stmt->execute([$clubId]);
        $rows = $stmt->fetchAll();

        if (empty($rows)) {
            return [];
        }

        $mainDb = db();
        if ($mainDb) {
            $userIds = array_values(array_unique(array_filter(array_column($rows, 'user_id'))));
            if (!empty($userIds)) {
                $placeholders = implode(',', array_fill(0, count($userIds), '?'));
                $userStmt = $mainDb->prepare("SELECT id, full_name, email, student_id FROM users WHERE id IN ($placeholders)");
                $userStmt->execute($userIds);
                $usersMap = [];
                foreach ($userStmt->fetchAll() as $u) {
                    $usersMap[(int) $u['id']] = $u;
                }

                foreach ($rows as &$row) {
                    $uid = (int) $row['user_id'];
                    $userData = $usersMap[$uid] ?? null;
                    $row['student_name'] = $userData['full_name'] ?? 'Applicant #' . $row['student_id'];
                    $row['student_email'] = $userData['email'] ?? '';
                    if (!empty($userData['student_id'])) {
                        $row['student_id'] = $userData['student_id'];
                    }
                }
                unset($row);
            }
        }

        return $rows;
    } catch (Throwable $e) {
        error_log('cocurricularGetClubPendingApplicationsEnriched error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Fetch all events belonging to an assigned club with participant counts.
 *
 * @param int $clubId
 * @param string|null $status Optional filter
 * @return array
 */
function cocurricularFetchEventsForAssignedClub(int $clubId, ?string $status = null): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return [];
    }

    try {
        $sql = '
            SELECT e.*, c.club_name,
                   (SELECT COUNT(*) FROM club_event_participants p WHERE p.event_id = e.id) AS participant_count
            FROM club_events e
            INNER JOIN clubs c ON c.id = e.club_id
            WHERE e.club_id = :club_id
        ';
        $params = [':club_id' => $clubId];

        if ($status !== null && $status !== '') {
            $sql .= ' AND e.status = :status';
            $params[':status'] = $status;
        }

        $sql .= ' ORDER BY e.is_pinned DESC, e.event_date DESC, e.start_time DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        error_log('cocurricularFetchEventsForAssignedClub error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Securely create a new event by the assigned Faculty Adviser for their club.
 *
 * @param int $clubId
 * @param int $facultyUserId
 * @param array $data
 * @return array{success: bool, message: string, event_id?: int}
 */
function cocurricularCreateAdviserEvent(int $clubId, int $facultyUserId, array $data): array
{
    if (!cocurricularIsFacultyAdviserOfClub($facultyUserId, $clubId) && !smsRoleAllowedForModule(['osa', 'staff'], 'cocurricular')) {
        return ['success' => false, 'message' => 'Unauthorized. You are not the assigned adviser of this club.'];
    }

    $title = trim((string) ($data['title'] ?? ''));
    $description = trim((string) ($data['description'] ?? ''));
    $eventType = trim((string) ($data['event_type'] ?? 'General Meeting'));
    $eventDate = trim((string) ($data['event_date'] ?? ''));
    $startTime = trim((string) ($data['start_time'] ?? ''));
    $endTime = trim((string) ($data['end_time'] ?? ''));
    $venue = trim((string) ($data['venue'] ?? ''));
    $rawStatus = (string) ($data['status'] ?? 'Published');
    $status = in_array($rawStatus, ['Draft', 'Published', 'Completed', 'Cancelled'], true)
        ? $rawStatus
        : 'Published';
    $isPinned = !empty($data['is_pinned']) ? 1 : 0;

    if ($title === '') {
        return ['success' => false, 'message' => 'Please provide an event title.'];
    }
    if ($eventDate === '') {
        return ['success' => false, 'message' => 'Please provide an event date.'];
    }

    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    try {
        $stmt = $pdo->prepare('
            INSERT INTO club_events (
                club_id, title, description, event_type, event_date,
                start_time, end_time, venue, status, is_pinned,
                created_by, created_at, updated_at
            ) VALUES (
                :club_id, :title, :description, :event_type, :event_date,
                :start_time, :end_time, :venue, :status, :is_pinned,
                :created_by, NOW(), NOW()
            )
        ');
        $stmt->execute([
            ':club_id'     => $clubId,
            ':title'       => $title,
            ':description' => $description,
            ':event_type'  => $eventType !== '' ? $eventType : 'Activity',
            ':event_date'  => $eventDate,
            ':start_time'  => $startTime !== '' ? $startTime : '09:00:00',
            ':end_time'    => $endTime !== '' ? $endTime : '12:00:00',
            ':venue'       => $venue !== '' ? $venue : 'Campus Venue',
            ':status'      => $status,
            ':is_pinned'   => $isPinned,
            ':created_by'  => $facultyUserId,
        ]);
        $eventId = (int) $pdo->lastInsertId();

        // Notify club members if published
        if ($status === 'Published' && function_exists('cocurricularNotifyEventPublished')) {
            try {
                cocurricularNotifyEventPublished($eventId);
            } catch (Throwable $e) {
                // Ignore notification failure
            }
        }

        if (function_exists('smsLogAudit')) {
            smsLogAudit(
                $facultyUserId,
                'create_event',
                "Event #{$eventId} created for club #{$clubId}",
                'cocurricular'
            );
        }

        cocurricularRecordActivityLog([
            'club_id'       => $clubId,
            'event_id'      => $eventId,
            'actor_user_id' => $facultyUserId,
            'action_type'   => $status === 'Published' ? 'event_published' : 'event_created',
            'title'         => ($status === 'Published' ? 'Event Published: ' : 'Event Scheduled: ') . $title,
            'summary'       => 'Event "' . $title . '" scheduled for ' . $eventDate . ' at ' . ($venue !== '' ? $venue : 'Campus Venue') . ' (Status: ' . $status . ').',
        ]);

        return [
            'success'  => true,
            'message'  => 'Event successfully scheduled for your club.',
            'event_id' => $eventId,
        ];
    } catch (Throwable $e) {
        error_log('cocurricularCreateAdviserEvent error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to schedule event: ' . $e->getMessage()];
    }
}

/**
 * Securely update an event by the assigned Faculty Adviser or OSA.
 * Preserves the original club_id to prevent cross-club event reassignment.
 *
 * @param int $eventId
 * @param int $facultyUserId
 * @param array $data
 * @return array{success: bool, message: string}
 */
function cocurricularUpdateAdviserEvent(int $eventId, int $facultyUserId, array $data): array
{
    if ($eventId <= 0 || $facultyUserId <= 0) {
        return ['success' => false, 'message' => 'Invalid event or user.'];
    }

    $event = cocurricularGetEventById($eventId);
    if (!$event) {
        return ['success' => false, 'message' => 'Event not found.'];
    }

    $actualClubId = (int) $event['club_id'];
    $isOsa = smsRoleAllowedForModule(['osa', 'staff'], 'cocurricular');
    $isAdviser = cocurricularIsFacultyAdviserOfClub($facultyUserId, $actualClubId);

    if (!$isOsa && !$isAdviser) {
        return ['success' => false, 'message' => 'Unauthorized. You are not the assigned adviser of this club.'];
    }

    $title = trim((string) ($data['title'] ?? $event['title']));
    $description = trim((string) ($data['description'] ?? $event['description']));
    $eventType = trim((string) ($data['event_type'] ?? $event['event_type']));
    $eventDate = trim((string) ($data['event_date'] ?? $event['event_date']));
    $startTime = trim((string) ($data['start_time'] ?? $event['start_time']));
    $endTime = trim((string) ($data['end_time'] ?? $event['end_time']));
    $venue = trim((string) ($data['venue'] ?? ($event['venue'] ?? '')));
    $isPinned = isset($data['is_pinned']) ? (!empty($data['is_pinned']) ? 1 : 0) : (int) $event['is_pinned'];

    $status = in_array((string) ($data['status'] ?? $event['status']), ['Draft', 'Published', 'Completed', 'Cancelled'], true)
        ? (string) ($data['status'] ?? $event['status'])
        : (string) $event['status'];

    if ($title === '') {
        return ['success' => false, 'message' => 'Please provide an event title.'];
    }
    if ($eventDate === '') {
        return ['success' => false, 'message' => 'Please provide an event date.'];
    }
    if ($startTime === '' || $endTime === '') {
        return ['success' => false, 'message' => 'Please provide start and end times.'];
    }
    if ($startTime !== '' && $endTime !== '' && $endTime < $startTime) {
        return ['success' => false, 'message' => 'End time must not be earlier than start time.'];
    }

    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    try {
        // club_id is strictly preserved as $actualClubId (never user input)
        $stmt = $pdo->prepare('
            UPDATE club_events
            SET title = :title,
                description = :description,
                event_type = :event_type,
                event_date = :event_date,
                start_time = :start_time,
                end_time = :end_time,
                venue = :venue,
                status = :status,
                is_pinned = :is_pinned,
                updated_at = NOW()
            WHERE id = :id AND club_id = :club_id
        ');
        $executed = $stmt->execute([
            ':title'       => $title,
            ':description' => $description,
            ':event_type'  => $eventType !== '' ? $eventType : 'Activity',
            ':event_date'  => $eventDate,
            ':start_time'  => $startTime,
            ':end_time'    => $endTime,
            ':venue'       => $venue !== '' ? $venue : 'Campus Venue',
            ':status'      => $status,
            ':is_pinned'   => $isPinned,
            ':id'          => $eventId,
            ':club_id'     => $actualClubId,
        ]);

        if ($executed) {
            if ($status === 'Published' && (string) $event['status'] !== 'Published' && function_exists('cocurricularNotifyEventPublished')) {
                try {
                    @cocurricularNotifyEventPublished($eventId);
                } catch (Throwable $e) {}
            }

            if (function_exists('smsLogAudit')) {
                smsLogAudit(
                    $facultyUserId,
                    'update_event',
                    "Event #{$eventId} updated for club #{$actualClubId}",
                    'cocurricular'
                );
            }

            return ['success' => true, 'message' => 'Event updated successfully.'];
        }

        return ['success' => false, 'message' => 'Unable to update event.'];
    } catch (Throwable $e) {
        error_log('cocurricularUpdateAdviserEvent error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update event: ' . $e->getMessage()];
    }
}

/**
 * Update event status (Draft, Published, Completed, Cancelled) with adviser/OSA authorization.
 *
 * @param int $eventId
 * @param string $newStatus 'Draft'|'Published'|'Completed'|'Cancelled'
 * @param int $userId
 * @return array{success: bool, message: string}
 */
function cocurricularSetEventStatus(int $eventId, string $newStatus, int $userId): array
{
    if ($eventId <= 0 || $userId <= 0) {
        return ['success' => false, 'message' => 'Invalid event or user.'];
    }

    if (!in_array($newStatus, ['Draft', 'Published', 'Completed', 'Cancelled'], true)) {
        return ['success' => false, 'message' => 'Invalid event status requested.'];
    }

    $event = cocurricularGetEventById($eventId);
    if (!$event) {
        return ['success' => false, 'message' => 'Event not found.'];
    }

    $actualClubId = (int) $event['club_id'];
    $isOsa = smsRoleAllowedForModule(['osa', 'staff'], 'cocurricular');
    $isAdviser = cocurricularIsFacultyAdviserOfClub($userId, $actualClubId);

    if (!$isOsa && !$isAdviser) {
        return ['success' => false, 'message' => 'Unauthorized. You cannot modify events for this club.'];
    }

    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    try {
        $stmt = $pdo->prepare('UPDATE club_events SET status = :status, updated_at = NOW() WHERE id = :id');
        $executed = $stmt->execute([
            ':status' => $newStatus,
            ':id'     => $eventId,
        ]);

        if ($executed && $stmt->rowCount() > 0) {
            if ($newStatus === 'Published' && (string) $event['status'] !== 'Published' && function_exists('cocurricularNotifyEventPublished')) {
                try {
                    @cocurricularNotifyEventPublished($eventId);
                } catch (Throwable $e) {}
            }

            if (function_exists('smsLogAudit')) {
                smsLogAudit(
                    $userId,
                    'set_event_status',
                    "Event #{$eventId} status changed to {$newStatus}",
                    'cocurricular'
                );
            }

            return ['success' => true, 'message' => "Event marked as {$newStatus}."];
        }

        return ['success' => false, 'message' => 'Event status was already set or could not be updated.'];
    } catch (Throwable $e) {
        error_log('cocurricularSetEventStatus error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update event status: ' . $e->getMessage()];
    }
}

/**
 * Securely create a new announcement by the assigned Faculty Adviser for their club.
 *
 * @param int $clubId
 * @param int $facultyUserId
 * @param array $data
 * @return array{success: bool, message: string, announcement_id?: int}
 */
function cocurricularCreateAdviserAnnouncement(int $clubId, int $facultyUserId, array $data): array
{
    if (!cocurricularIsFacultyAdviserOfClub($facultyUserId, $clubId)) {
        return ['success' => false, 'message' => 'Unauthorized. You are not the assigned adviser of this club.'];
    }

    $title = trim((string) ($data['title'] ?? ''));
    $content = trim((string) ($data['content'] ?? ''));
    $isPinned = !empty($data['is_pinned']) ? 1 : 0;

    if ($title === '') {
        return ['success' => false, 'message' => 'Please provide an announcement title.'];
    }
    if ($content === '') {
        return ['success' => false, 'message' => 'Please provide announcement content.'];
    }

    $isAiGenerated = !empty($data['is_ai_generated']) ? 1 : 0;
    $aiModel = $isAiGenerated ? trim((string) ($data['ai_model'] ?? 'gpt-4.1')) : null;
    $aiGeneratedAt = $isAiGenerated ? trim((string) ($data['ai_generated_at'] ?? date('Y-m-d H:i:s'))) : null;

    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    try {
        $stmt = $pdo->prepare('
            INSERT INTO club_announcements (
                club_id, title, content, is_pinned, is_ai_generated, ai_model, ai_generated_at, posted_at, created_at, updated_at
            ) VALUES (
                :club_id, :title, :content, :is_pinned, :is_ai_generated, :ai_model, :ai_generated_at, NOW(), NOW(), NOW()
            )
        ');
        $stmt->execute([
            ':club_id'         => $clubId,
            ':title'           => $title,
            ':content'         => $content,
            ':is_pinned'       => $isPinned,
            ':is_ai_generated' => $isAiGenerated,
            ':ai_model'        => $aiModel,
            ':ai_generated_at' => $aiGeneratedAt,
        ]);
        $announcementId = (int) $pdo->lastInsertId();

        // Notify club members
        if (function_exists('cocurricularNotifyAnnouncementPublished')) {
            try {
                cocurricularNotifyAnnouncementPublished($announcementId);
            } catch (Throwable $e) {
                // Ignore notification failure
            }
        }

        return [
            'success'         => true,
            'message'         => 'Announcement successfully posted to your club.',
            'announcement_id' => $announcementId,
        ];
    } catch (Throwable $e) {
        error_log('cocurricularCreateAdviserAnnouncement primary error: ' . $e->getMessage());
        // Fallback insert without AI tracking columns
        try {
            $fallbackStmt = $pdo->prepare('
                INSERT INTO club_announcements (
                    club_id, title, content, is_pinned, posted_at, created_at, updated_at
                ) VALUES (
                    :club_id, :title, :content, :is_pinned, NOW(), NOW(), NOW()
                )
            ');
            $fallbackStmt->execute([
                ':club_id'   => $clubId,
                ':title'     => $title,
                ':content'   => $content,
                ':is_pinned' => $isPinned,
            ]);
            $announcementId = (int) $pdo->lastInsertId();

            if (function_exists('cocurricularNotifyAnnouncementPublished')) {
                try {
                    cocurricularNotifyAnnouncementPublished($announcementId);
                } catch (Throwable $notifErr) {
                    // Ignore notification failure
                }
            }

            return [
                'success'         => true,
                'message'         => 'Announcement successfully posted to your club.',
                'announcement_id' => $announcementId,
            ];
        } catch (Throwable $fallbackErr) {
            error_log('cocurricularCreateAdviserAnnouncement fallback error: ' . $fallbackErr->getMessage());
            return ['success' => false, 'message' => 'Failed to post announcement: ' . $fallbackErr->getMessage()];
        }
    }
}

/* ============================================================================
 * CLUB OFFICER ELECTIONS — DATA ACCESS & LIFECYCLE FUNCTIONS
 * ============================================================================ */

/**
 * Helper to check if a user can manage elections for a given club.
 */
function cocurricularCanManageClubElections(int $clubId, int $userId, bool $isOsaAdmin): bool
{
    if ($clubId <= 0 || $userId <= 0) {
        return false;
    }
    if ($isOsaAdmin) {
        return true;
    }
    return cocurricularIsFacultyAdviserOfClub($userId, $clubId);
}

/**
 * Helper to enrich user IDs with full_name, email, and student_id from main sms2_db.users.
 *
 * @param int[] $userIds
 * @return array<int, array<string, mixed>>
 */
function cocurricularFetchUsersMap(array $userIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
    if (empty($ids)) {
        return [];
    }

    $mainDb = db();
    if (!$mainDb) {
        return [];
    }

    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $mainDb->prepare("SELECT id, full_name, email, student_id FROM users WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }
        return $map;
    } catch (Throwable $e) {
        error_log('cocurricularFetchUsersMap error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Normalize HTML datetime-local input ("YYYY-MM-DDTHH:MM") to MySQL DATETIME ("YYYY-MM-DD HH:MM:SS") or null.
 */
function cocurricularNormalizeElectionDatetime(?string $raw): ?string
{
    $value = trim((string) $raw);
    if ($value === '') {
        return null;
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return null;
    }
    return date('Y-m-d H:i:s', $ts);
}

/**
 * Fetch a single election record with its club details.
 */
function cocurricularGetElectionById(int $electionId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $electionId <= 0) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT e.*, c.club_name, c.category AS club_category, c.adviser AS club_adviser, c.adviser_id AS club_adviser_id
            FROM club_elections e
            INNER JOIN clubs c ON c.id = e.club_id
            WHERE e.id = ?
            LIMIT 1
        ');
        $stmt->execute([$electionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('cocurricularGetElectionById error: ' . $e->getMessage());
        return null;
    }
}

/**
 * Fetch elections scoped by role (OSA = all, Faculty = assigned clubs, Student = approved clubs & non-Draft).
 */
function cocurricularFetchElectionsForScope(
    ?int $clubId = null,
    ?int $facultyUserId = null,
    ?int $studentUserId = null,
    string $statusFilter = ''
): array {
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $where = [];
    $params = [];

    if ($clubId !== null && $clubId > 0) {
        $where[] = 'e.club_id = ?';
        $params[] = $clubId;
    }

    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }

    if ($studentUserId !== null && $studentUserId > 0) {
        $where[] = "e.status <> 'Draft'";
        $where[] = "EXISTS (
            SELECT 1 FROM club_membership_applications m
            WHERE m.club_id = e.club_id AND m.user_id = ? AND m.status = 'Approved'
        )";
        $params[] = $studentUserId;
    }

    $allowedStatuses = ['Draft', 'Nomination', 'Open', 'Closed', 'Finalized'];
    if ($statusFilter !== '' && in_array($statusFilter, $allowedStatuses, true)) {
        $where[] = 'e.status = ?';
        $params[] = $statusFilter;
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    try {
        $sql = "
            SELECT e.*,
                   c.club_name,
                   c.category AS club_category,
                   (SELECT COUNT(*) FROM club_election_positions p WHERE p.election_id = e.id) AS position_count,
                   (SELECT COUNT(*) FROM club_election_candidates cand WHERE cand.election_id = e.id AND cand.status = 'Approved') AS approved_candidate_count,
                   (SELECT COUNT(*) FROM club_election_candidates cand WHERE cand.election_id = e.id AND cand.status = 'Pending') AS pending_candidate_count,
                   (SELECT COUNT(DISTINCT v.voter_user_id) FROM club_election_votes v WHERE v.election_id = e.id) AS unique_voters_count,
                   (SELECT COUNT(*) FROM club_membership_applications m WHERE m.club_id = e.club_id AND m.status = 'Approved') AS eligible_voters_count
            FROM club_elections e
            INNER JOIN clubs c ON c.id = e.club_id
            {$whereSql}
            ORDER BY FIELD(e.status, 'Open', 'Nomination', 'Draft', 'Closed', 'Finalized'), e.created_at DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('cocurricularFetchElectionsForScope error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Fetch non-Draft elections for a specific club (used in my-club.php student workspace).
 */
function cocurricularFetchActiveElectionsForClub(int $clubId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return [];
    }

    try {
        $stmt = $pdo->prepare("
            SELECT e.*,
                   (SELECT COUNT(*) FROM club_election_positions p WHERE p.election_id = e.id) AS position_count,
                   (SELECT COUNT(*) FROM club_election_candidates cand WHERE cand.election_id = e.id AND cand.status = 'Approved') AS approved_candidate_count,
                   (SELECT COUNT(DISTINCT v.voter_user_id) FROM club_election_votes v WHERE v.election_id = e.id) AS unique_voters_count
            FROM club_elections e
            WHERE e.club_id = ? AND e.status <> 'Draft'
            ORDER BY FIELD(e.status, 'Open', 'Nomination', 'Closed', 'Finalized'), e.created_at DESC
            LIMIT 5
        ");
        $stmt->execute([$clubId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('cocurricularFetchActiveElectionsForClub error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Create a new club officer election with initial positions.
 */
function cocurricularCreateElection(array $input, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Co-Curricular database unavailable.'];
    }

    $clubId = (int) ($input['club_id'] ?? 0);
    $title = trim((string) ($input['title'] ?? ''));
    $schoolYear = trim((string) ($input['school_year'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $nomStart = cocurricularNormalizeElectionDatetime($input['nomination_start_at'] ?? null);
    $nomEnd = cocurricularNormalizeElectionDatetime($input['nomination_end_at'] ?? null);
    $voteStart = cocurricularNormalizeElectionDatetime($input['voting_start_at'] ?? null);
    $voteEnd = cocurricularNormalizeElectionDatetime($input['voting_end_at'] ?? null);
    $initialStatus = in_array((string) ($input['status'] ?? 'Draft'), ['Draft', 'Nomination'], true)
        ? (string) $input['status']
        : 'Draft';

    if ($clubId <= 0 || !cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You are not allowed to create elections for this club.'];
    }

    $club = cocurricularGetClubById($clubId);
    if (!$club) {
        return ['success' => false, 'message' => 'Selected club was not found.'];
    }

    if ($title === '' || mb_strlen($title) < 3) {
        return ['success' => false, 'message' => 'Please enter an election title (at least 3 characters).'];
    }
    if ($schoolYear === '') {
        $yearNow = (int) date('Y');
        $schoolYear = $yearNow . '-' . ($yearNow + 1);
    }
    if ($nomStart !== null && $nomEnd !== null && strtotime($nomEnd) < strtotime($nomStart)) {
        return ['success' => false, 'message' => 'Nomination end date/time cannot be earlier than nomination start.'];
    }
    if ($voteStart !== null && $voteEnd !== null && strtotime($voteEnd) < strtotime($voteStart)) {
        return ['success' => false, 'message' => 'Voting end date/time cannot be earlier than voting start.'];
    }

    // Parse positions list (newline or comma separated)
    $rawPositions = $input['positions'] ?? [];
    if (is_string($rawPositions)) {
        $rawPositions = preg_split('/[\r\n,]+/', $rawPositions) ?: [];
    }
    $cleanPositions = [];
    $seenLower = [];
    foreach ((array) $rawPositions as $pos) {
        $p = trim((string) $pos);
        if ($p === '') {
            continue;
        }
        $key = mb_strtolower($p);
        if (isset($seenLower[$key])) {
            continue;
        }
        $seenLower[$key] = true;
        $cleanPositions[] = mb_substr($p, 0, 120);
    }
    if (empty($cleanPositions)) {
        $cleanPositions = ['President', 'Vice President', 'Secretary', 'Treasurer', 'Auditor', 'P.R.O.'];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('
            INSERT INTO club_elections (
                club_id, title, school_year, description,
                nomination_start_at, nomination_end_at, voting_start_at, voting_end_at,
                status, created_by, created_at, updated_at
            ) VALUES (
                :club_id, :title, :school_year, :description,
                :nom_start, :nom_end, :vote_start, :vote_end,
                :status, :created_by, NOW(), NOW()
            )
        ');
        $stmt->execute([
            ':club_id'     => $clubId,
            ':title'       => mb_substr($title, 0, 191),
            ':school_year' => mb_substr($schoolYear, 0, 40),
            ':description' => $description !== '' ? $description : null,
            ':nom_start'   => $nomStart,
            ':nom_end'     => $nomEnd,
            ':vote_start'  => $voteStart,
            ':vote_end'    => $voteEnd,
            ':status'      => $initialStatus,
            ':created_by'  => $actorUserId,
        ]);
        $electionId = (int) $pdo->lastInsertId();

        $posStmt = $pdo->prepare('
            INSERT INTO club_election_positions (election_id, position_name, sort_order, created_at)
            VALUES (?, ?, ?, NOW())
        ');
        $order = 1;
        foreach ($cleanPositions as $posName) {
            $posStmt->execute([$electionId, $posName, $order++]);
        }

        $pdo->commit();

        cocurricularRecordActivityLog([
            'club_id'       => $clubId,
            'actor_user_id' => $actorUserId,
            'action_type'   => 'election_created',
            'title'         => 'Election Created: ' . $title,
            'summary'       => 'Club Officer Election "' . $title . '" (S.Y. ' . $schoolYear . ') created with ' . count($cleanPositions) . ' officer position(s).',
        ]);

        return [
            'success'     => true,
            'message'     => 'Election "' . $title . '" created successfully with ' . count($cleanPositions) . ' positions.',
            'election_id' => $electionId,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cocurricularCreateElection error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to create election: ' . $e->getMessage()];
    }
}

/**
 * Add a position to an election (only while Draft or Nomination).
 */
function cocurricularAddElectionPosition(int $electionId, string $positionName, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    $election = cocurricularGetElectionById($electionId);
    if (!$election) {
        return ['success' => false, 'message' => 'Election not found.'];
    }
    if (!cocurricularCanManageClubElections((int) $election['club_id'], $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You cannot modify this club\'s election.'];
    }
    if (!in_array((string) $election['status'], ['Draft', 'Nomination'], true)) {
        return ['success' => false, 'message' => 'Positions can only be modified while the election is in Draft or Nomination stage.'];
    }

    $cleanName = trim($positionName);
    if ($cleanName === '') {
        return ['success' => false, 'message' => 'Position name is required.'];
    }

    try {
        $maxStmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM club_election_positions WHERE election_id = ?');
        $maxStmt->execute([$electionId]);
        $nextOrder = ((int) $maxStmt->fetchColumn()) + 1;

        $stmt = $pdo->prepare('
            INSERT INTO club_election_positions (election_id, position_name, sort_order, created_at)
            VALUES (?, ?, ?, NOW())
        ');
        $stmt->execute([$electionId, mb_substr($cleanName, 0, 120), $nextOrder]);

        return ['success' => true, 'message' => 'Position "' . $cleanName . '" added.'];
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            return ['success' => false, 'message' => 'That position already exists in this election.'];
        }
        error_log('cocurricularAddElectionPosition error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to add position.'];
    }
}

/**
 * Remove a position from an election (only while Draft or Nomination, and only if no votes exist).
 */
function cocurricularDeleteElectionPosition(int $positionId, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $positionId <= 0) {
        return ['success' => false, 'message' => 'Invalid position.'];
    }

    try {
        $stmt = $pdo->prepare('
            SELECT p.*, e.club_id, e.status AS election_status
            FROM club_election_positions p
            INNER JOIN club_elections e ON e.id = p.election_id
            WHERE p.id = ?
            LIMIT 1
        ');
        $stmt->execute([$positionId]);
        $pos = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$pos) {
            return ['success' => false, 'message' => 'Position not found.'];
        }
        if (!cocurricularCanManageClubElections((int) $pos['club_id'], $actorUserId, $isOsaAdmin)) {
            return ['success' => false, 'message' => 'Unauthorized: You cannot modify this club\'s election.'];
        }
        if (!in_array((string) $pos['election_status'], ['Draft', 'Nomination'], true)) {
            return ['success' => false, 'message' => 'Cannot remove positions once voting has started or closed.'];
        }

        $del = $pdo->prepare('DELETE FROM club_election_positions WHERE id = ?');
        $del->execute([$positionId]);

        return ['success' => true, 'message' => 'Position removed.'];
    } catch (Throwable $e) {
        error_log('cocurricularDeleteElectionPosition error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to remove position.'];
    }
}

/**
 * Submit a student candidacy (self-filed during Nomination, or nominated by Adviser/OSA during Draft/Nomination).
 */
function cocurricularSubmitCandidacy(
    int $electionId,
    int $positionId,
    int $studentUserId,
    string $manifesto,
    bool $isAdminNomination = false,
    ?int $actorUserId = null,
    bool $isOsaAdmin = false
): array {
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    $election = cocurricularGetElectionById($electionId);
    if (!$election) {
        return ['success' => false, 'message' => 'Election not found.'];
    }

    $clubId = (int) $election['club_id'];
    $status = (string) $election['status'];

    if ($isAdminNomination) {
        if ($actorUserId === null || !cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
            return ['success' => false, 'message' => 'Unauthorized: You cannot add candidates to this election.'];
        }
        if (!in_array($status, ['Draft', 'Nomination'], true)) {
            return ['success' => false, 'message' => 'Candidates can only be added during Draft or Nomination stages.'];
        }
    } else {
        if ($status !== 'Nomination') {
            return ['success' => false, 'message' => 'Candidacy filing is only open during the Nomination period.'];
        }
        if (!empty($election['nomination_end_at']) && strtotime((string) $election['nomination_end_at']) < time()) {
            return ['success' => false, 'message' => 'The nomination deadline has already passed.'];
        }
    }

    if ($studentUserId <= 0 || !cocurricularHasApprovedMembershipForClub($clubId, $studentUserId)) {
        return ['success' => false, 'message' => 'Only approved members of this club are eligible to run as candidates.'];
    }

    try {
        // Verify position belongs to this election
        $posStmt = $pdo->prepare('SELECT id, position_name FROM club_election_positions WHERE id = ? AND election_id = ? LIMIT 1');
        $posStmt->execute([$positionId, $electionId]);
        $position = $posStmt->fetch(PDO::FETCH_ASSOC);
        if (!$position) {
            return ['success' => false, 'message' => 'Invalid position selected for this election.'];
        }

        // Check existing candidacy for this student in this election
        $existStmt = $pdo->prepare('SELECT id, status FROM club_election_candidates WHERE election_id = ? AND user_id = ? LIMIT 1');
        $existStmt->execute([$electionId, $studentUserId]);
        $existing = $existStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return [
                'success' => false,
                'message' => 'This member already has a candidacy record in this election (Status: ' . $existing['status'] . ').',
            ];
        }

        $cleanManifesto = trim($manifesto);
        if (!$isAdminNomination && mb_strlen($cleanManifesto) < 10) {
            return ['success' => false, 'message' => 'Please write a short manifesto or platform (at least 10 characters).'];
        }

        $candStatus = $isAdminNomination ? 'Approved' : 'Pending';
        $reviewedBy = $isAdminNomination ? $actorUserId : null;
        $reviewedAtSql = $isAdminNomination ? 'NOW()' : 'NULL';

        $stmt = $pdo->prepare("
            INSERT INTO club_election_candidates (
                election_id, position_id, user_id, manifesto, status,
                reviewed_by, reviewed_at, created_at, updated_at
            ) VALUES (
                :election_id, :position_id, :user_id, :manifesto, :status,
                :reviewed_by, {$reviewedAtSql}, NOW(), NOW()
            )
        ");
        $stmt->execute([
            ':election_id' => $electionId,
            ':position_id' => $positionId,
            ':user_id'     => $studentUserId,
            ':manifesto'   => $cleanManifesto !== '' ? $cleanManifesto : null,
            ':status'      => $candStatus,
            ':reviewed_by' => $reviewedBy,
        ]);

        return [
            'success'      => true,
            'message'      => $isAdminNomination
                ? 'Candidate added and approved for ' . $position['position_name'] . '.'
                : 'Your candidacy for ' . $position['position_name'] . ' has been submitted for adviser approval.',
            'candidate_id' => (int) $pdo->lastInsertId(),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularSubmitCandidacy error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to submit candidacy.'];
    }
}

/**
 * Approve or disqualify a candidate (Faculty Adviser of club or OSA).
 */
function cocurricularReviewCandidate(int $candidateId, string $decision, string $remarks, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $candidateId <= 0) {
        return ['success' => false, 'message' => 'Invalid candidate record.'];
    }

    if (!in_array($decision, ['Approved', 'Disqualified'], true)) {
        return ['success' => false, 'message' => 'Invalid candidate review decision.'];
    }

    try {
        $stmt = $pdo->prepare('
            SELECT cand.*, e.club_id, e.status AS election_status
            FROM club_election_candidates cand
            INNER JOIN club_elections e ON e.id = cand.election_id
            WHERE cand.id = ?
            LIMIT 1
        ');
        $stmt->execute([$candidateId]);
        $cand = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$cand) {
            return ['success' => false, 'message' => 'Candidate not found.'];
        }
        if (!cocurricularCanManageClubElections((int) $cand['club_id'], $actorUserId, $isOsaAdmin)) {
            return ['success' => false, 'message' => 'Unauthorized: You cannot review candidates for this club.'];
        }
        if (in_array((string) $cand['election_status'], ['Closed', 'Finalized'], true)) {
            return ['success' => false, 'message' => 'Cannot change candidate status after voting has closed or finalized.'];
        }

        // Re-verify student still holds approved club membership before approving
        if ($decision === 'Approved' && !cocurricularHasApprovedMembershipForClub((int) $cand['club_id'], (int) $cand['user_id'])) {
            return ['success' => false, 'message' => 'Student is no longer an approved member of this club.'];
        }

        $upd = $pdo->prepare('
            UPDATE club_election_candidates
            SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_remarks = ?, updated_at = NOW()
            WHERE id = ?
        ');
        $upd->execute([$decision, $actorUserId, trim($remarks) !== '' ? trim($remarks) : null, $candidateId]);

        return [
            'success' => true,
            'message' => $decision === 'Approved' ? 'Candidate approved for the official ballot.' : 'Candidate marked as disqualified.',
        ];
    } catch (Throwable $e) {
        error_log('cocurricularReviewCandidate error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update candidate status.'];
    }
}

/**
 * Transition election status (Draft -> Nomination/Open, Nomination -> Open/Closed, Open -> Closed, Closed -> Open).
 */
function cocurricularUpdateElectionStatus(int $electionId, string $newStatus, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    $election = cocurricularGetElectionById($electionId);
    if (!$election) {
        return ['success' => false, 'message' => 'Election not found.'];
    }

    $clubId = (int) $election['club_id'];
    if (!cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You cannot manage this club\'s election.'];
    }

    $currentStatus = (string) $election['status'];
    if ($currentStatus === 'Finalized') {
        return ['success' => false, 'message' => 'This election has already been finalized and is permanently locked.'];
    }

    $validTransitions = [
        'Draft'      => ['Nomination', 'Open'],
        'Nomination' => ['Draft', 'Open', 'Closed'],
        'Open'       => ['Closed'],
        'Closed'     => ['Open'],
    ];

    if (!in_array($newStatus, $validTransitions[$currentStatus] ?? [], true)) {
        return ['success' => false, 'message' => "Cannot transition election from {$currentStatus} to {$newStatus}."];
    }

    try {
        if ($newStatus === 'Open') {
            $posCount = (int) $pdo->query("SELECT COUNT(*) FROM club_election_positions WHERE election_id = " . $electionId)->fetchColumn();
            if ($posCount <= 0) {
                return ['success' => false, 'message' => 'Add at least one officer position before opening voting.'];
            }
            $candStmt = $pdo->prepare("SELECT COUNT(*) FROM club_election_candidates WHERE election_id = ? AND status = 'Approved'");
            $candStmt->execute([$electionId]);
            if ((int) $candStmt->fetchColumn() <= 0) {
                return ['success' => false, 'message' => 'Approve at least one candidate before opening voting.'];
            }
        }

        $stmt = $pdo->prepare('UPDATE club_elections SET status = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$newStatus, $electionId]);

        if ($newStatus === 'Open' && function_exists('cocurricularNotifyElectionOpened')) {
            try {
                cocurricularNotifyElectionOpened($electionId);
            } catch (Throwable $notifErr) {
                error_log('cocurricularNotifyElectionOpened error: ' . $notifErr->getMessage());
            }
        }

        if ($newStatus === 'Open') {
            cocurricularRecordActivityLog([
                'club_id'       => $clubId,
                'actor_user_id' => $actorUserId,
                'action_type'   => 'election_opened',
                'title'         => 'Election Voting Opened: ' . (string) $election['title'],
                'summary'       => 'Voting opened for "' . (string) $election['title'] . '" (S.Y. ' . (string) $election['school_year'] . ').',
            ]);
        }

        $labelMap = [
            'Draft'      => 'Election moved back to Draft.',
            'Nomination' => 'Nomination period is now open for club members.',
            'Open'       => 'Voting is now OPEN! Approved club members have been notified.',
            'Closed'     => 'Voting is now CLOSED. Review the tally and finalize when ready.',
        ];

        return ['success' => true, 'message' => $labelMap[$newStatus] ?? 'Election status updated.'];
    } catch (Throwable $e) {
        error_log('cocurricularUpdateElectionStatus error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update election status.'];
    }
}

/**
 * Cast a student's official ballot across one or more positions (strictly 1 vote per position per voter).
 *
 * @param array<int, int> $votesByPositionId Map of [position_id => candidate_id]
 */
function cocurricularCastElectionBallot(int $electionId, int $voterUserId, array $votesByPositionId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    $election = cocurricularGetElectionById($electionId);
    if (!$election) {
        return ['success' => false, 'message' => 'Election not found.'];
    }

    if ((string) $election['status'] !== 'Open') {
        return ['success' => false, 'message' => 'Voting is not currently open for this election.'];
    }

    $now = time();
    if (!empty($election['voting_start_at']) && strtotime((string) $election['voting_start_at']) > $now) {
        return ['success' => false, 'message' => 'Voting has not started yet.'];
    }
    if (!empty($election['voting_end_at']) && strtotime((string) $election['voting_end_at']) < $now) {
        return ['success' => false, 'message' => 'The voting deadline has already passed.'];
    }

    $clubId = (int) $election['club_id'];
    if ($voterUserId <= 0 || !cocurricularHasApprovedMembershipForClub($clubId, $voterUserId)) {
        return ['success' => false, 'message' => 'Unauthorized: Only approved members of this club may vote.'];
    }

    // Filter valid positive integer selections
    $cleanVotes = [];
    foreach ($votesByPositionId as $posId => $candId) {
        $pId = (int) $posId;
        $cId = (int) $candId;
        if ($pId > 0 && $cId > 0) {
            $cleanVotes[$pId] = $cId;
        }
    }

    if (empty($cleanVotes)) {
        return ['success' => false, 'message' => 'Please select at least one candidate before submitting your ballot.'];
    }

    try {
        $pdo->beginTransaction();

        // Check if this voter already cast any vote in this election
        $alreadyStmt = $pdo->prepare('SELECT COUNT(*) FROM club_election_votes WHERE election_id = ? AND voter_user_id = ? FOR UPDATE');
        $alreadyStmt->execute([$electionId, $voterUserId]);
        if ((int) $alreadyStmt->fetchColumn() > 0) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'You have already submitted your ballot for this election.'];
        }

        // Validate every selected candidate belongs to the position, election, and is Approved
        $candCheck = $pdo->prepare("
            SELECT id
            FROM club_election_candidates
            WHERE id = ? AND election_id = ? AND position_id = ? AND status = 'Approved'
            LIMIT 1
        ");
        $insVote = $pdo->prepare('
            INSERT INTO club_election_votes (election_id, position_id, candidate_id, voter_user_id, voted_at)
            VALUES (?, ?, ?, ?, NOW())
        ');

        $castCount = 0;
        foreach ($cleanVotes as $posId => $candId) {
            $candCheck->execute([$candId, $electionId, $posId]);
            if (!$candCheck->fetchColumn()) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Invalid or unapproved candidate selection detected.'];
            }
            $insVote->execute([$electionId, $posId, $candId, $voterUserId]);
            $castCount++;
        }

        $pdo->commit();

        return [
            'success'    => true,
            'message'    => "Your ballot ({$castCount} position" . ($castCount === 1 ? '' : 's') . ") has been securely recorded. Thank you for voting!",
            'cast_count' => $castCount,
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            return ['success' => false, 'message' => 'You have already cast a vote for one or more of these positions.'];
        }
        error_log('cocurricularCastElectionBallot error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to submit ballot. Please try again.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cocurricularCastElectionBallot error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to submit ballot.'];
    }
}

/**
 * Retrieve complete election details: positions, enriched candidates, tallies, ties, turnout, and viewer's own ballot/candidacy.
 */
function cocurricularGetElectionDetails(int $electionId, ?int $viewerUserId = null): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $electionId <= 0) {
        return null;
    }

    $election = cocurricularGetElectionById($electionId);
    if (!$election) {
        return null;
    }

    try {
        // Positions
        $posStmt = $pdo->prepare('
            SELECT * FROM club_election_positions
            WHERE election_id = ?
            ORDER BY sort_order ASC, id ASC
        ');
        $posStmt->execute([$electionId]);
        $positions = $posStmt->fetchAll(PDO::FETCH_ASSOC);

        // Candidates + vote counts
        $candStmt = $pdo->prepare('
            SELECT cand.*,
                   (SELECT COUNT(*) FROM club_election_votes v WHERE v.candidate_id = cand.id) AS vote_count
            FROM club_election_candidates cand
            WHERE cand.election_id = ?
            ORDER BY vote_count DESC, cand.id ASC
        ');
        $candStmt->execute([$electionId]);
        $candidates = $candStmt->fetchAll(PDO::FETCH_ASSOC);

        // Enrich candidate user info
        $userIds = array_column($candidates, 'user_id');
        if (!empty($election['created_by'])) {
            $userIds[] = $election['created_by'];
        }
        if (!empty($election['finalized_by'])) {
            $userIds[] = $election['finalized_by'];
        }
        $usersMap = cocurricularFetchUsersMap($userIds);

        // Organize candidates by position
        $candidatesByPosition = [];
        $viewerCandidacy = null;
        foreach ($candidates as $cand) {
            $uid = (int) $cand['user_id'];
            $u = $usersMap[$uid] ?? null;
            $cand['candidate_name'] = $u['full_name'] ?? ('Student #' . $uid);
            $cand['candidate_email'] = $u['email'] ?? '';
            $cand['student_id'] = $u['student_id'] ?? '';
            $cand['vote_count'] = (int) $cand['vote_count'];

            $posId = (int) $cand['position_id'];
            $candidatesByPosition[$posId][] = $cand;

            if ($viewerUserId !== null && $uid === $viewerUserId) {
                $viewerCandidacy = $cand;
            }
        }

        // Compute per-position totals, winners, and ties
        $positionsEnriched = [];
        $tiedPositions = [];
        foreach ($positions as $pos) {
            $posId = (int) $pos['id'];
            $posCands = $candidatesByPosition[$posId] ?? [];
            $approvedCands = array_values(array_filter($posCands, static fn (array $c): bool => (string) $c['status'] === 'Approved'));

            $totalPositionVotes = 0;
            $maxVotes = 0;
            foreach ($approvedCands as $ac) {
                $totalPositionVotes += $ac['vote_count'];
                if ($ac['vote_count'] > $maxVotes) {
                    $maxVotes = $ac['vote_count'];
                }
            }

            $topCandidates = [];
            if ($maxVotes > 0) {
                foreach ($approvedCands as $ac) {
                    if ($ac['vote_count'] === $maxVotes) {
                        $topCandidates[] = $ac;
                    }
                }
            }

            $hasTie = count($topCandidates) > 1;
            $winner = (!$hasTie && count($topCandidates) === 1) ? $topCandidates[0] : null;

            foreach ($posCands as &$c) {
                $c['vote_pct'] = ($totalPositionVotes > 0 && (string) $c['status'] === 'Approved')
                    ? round(($c['vote_count'] / $totalPositionVotes) * 100, 1)
                    : 0.0;
                $c['is_leading'] = ($maxVotes > 0 && (string) $c['status'] === 'Approved' && $c['vote_count'] === $maxVotes);
            }
            unset($c);

            $approvedCands = array_values(array_filter($posCands, static fn (array $c): bool => (string) $c['status'] === 'Approved'));

            $pos['candidates'] = $posCands;
            $pos['approved_candidates'] = $approvedCands;
            $pos['total_votes'] = $totalPositionVotes;
            $pos['max_votes'] = $maxVotes;
            $pos['has_tie'] = $hasTie;
            $pos['tied_candidates'] = $hasTie ? $topCandidates : [];
            $pos['winner'] = $winner;

            if ($hasTie) {
                $tiedPositions[$posId] = $pos;
            }

            $positionsEnriched[] = $pos;
        }

        // Turnout stats
        $eligibleVoters = cocurricularCountClubMembers((int) $election['club_id']);
        $voterStmt = $pdo->prepare('SELECT COUNT(DISTINCT voter_user_id) FROM club_election_votes WHERE election_id = ?');
        $voterStmt->execute([$electionId]);
        $uniqueVoters = (int) $voterStmt->fetchColumn();
        $turnoutPct = $eligibleVoters > 0 ? round(($uniqueVoters / $eligibleVoters) * 100, 1) : 0.0;

        // Viewer's own cast votes
        $viewerVotes = [];
        if ($viewerUserId !== null && $viewerUserId > 0) {
            $myVotesStmt = $pdo->prepare('SELECT position_id, candidate_id, voted_at FROM club_election_votes WHERE election_id = ? AND voter_user_id = ?');
            $myVotesStmt->execute([$electionId, $viewerUserId]);
            foreach ($myVotesStmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $viewerVotes[(int) $v['position_id']] = [
                    'candidate_id' => (int) $v['candidate_id'],
                    'voted_at'     => (string) $v['voted_at'],
                ];
            }
        }

        return [
            'election'         => $election,
            'positions'        => $positionsEnriched,
            'tied_positions'   => $tiedPositions,
            'eligible_voters'  => $eligibleVoters,
            'unique_voters'    => $uniqueVoters,
            'turnout_pct'      => $turnoutPct,
            'viewer_votes'     => $viewerVotes,
            'viewer_has_voted' => !empty($viewerVotes),
            'viewer_candidacy' => $viewerCandidacy,
        ];
    } catch (Throwable $e) {
        error_log('cocurricularGetElectionDetails error: ' . $e->getMessage());
        return null;
    }
}

/**
 * Finalize a Closed election and auto-sync winning candidates into `club_officers`.
 *
 * @param array<int, int> $tieBreakers Optional map of [position_id => winning_candidate_id] for tied positions
 */
function cocurricularFinalizeElection(int $electionId, int $actorUserId, bool $isOsaAdmin, array $tieBreakers = []): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    $details = cocurricularGetElectionDetails($electionId);
    if (!$details) {
        return ['success' => false, 'message' => 'Election not found.'];
    }

    $election = $details['election'];
    $clubId = (int) $election['club_id'];

    if (!cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You cannot finalize this club\'s election.'];
    }
    if ((string) $election['status'] !== 'Closed') {
        return ['success' => false, 'message' => 'Voting must be CLOSED before finalizing election results.'];
    }

    // Resolve winners per position (and verify tie-breakers if any position is tied)
    $winnersToSync = [];
    $unresolvedTies = [];
    foreach ($details['positions'] as $pos) {
        $posId = (int) $pos['id'];
        $posName = (string) $pos['position_name'];

        if (!empty($pos['has_tie'])) {
            $chosenId = (int) ($tieBreakers[$posId] ?? 0);
            $matched = null;
            foreach ($pos['tied_candidates'] as $tc) {
                if ((int) $tc['id'] === $chosenId) {
                    $matched = $tc;
                    break;
                }
            }
            if (!$matched) {
                $unresolvedTies[] = $posName;
                continue;
            }
            $winnersToSync[] = [
                'position'     => $posName,
                'officer_name' => (string) $matched['candidate_name'],
            ];
        } elseif (!empty($pos['winner'])) {
            $winnersToSync[] = [
                'position'     => $posName,
                'officer_name' => (string) $pos['winner']['candidate_name'],
            ];
        }
    }

    if (!empty($unresolvedTies)) {
        return [
            'success' => false,
            'message' => 'Cannot finalize yet: Please select a tie-breaker winner for ' . implode(', ', $unresolvedTies) . '.',
        ];
    }

    try {
        $pdo->beginTransaction();

        $upd = $pdo->prepare("
            UPDATE club_elections
            SET status = 'Finalized', finalized_at = NOW(), finalized_by = ?, updated_at = NOW()
            WHERE id = ? AND status = 'Closed'
        ");
        $upd->execute([$actorUserId, $electionId]);
        if ($upd->rowCount() <= 0) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Election could not be finalized (already finalized or status changed).'];
        }

        // Auto-sync winning officers into club_officers if at least 1 winner exists
        $syncedCount = 0;
        if (!empty($winnersToSync)) {
            $delOfficers = $pdo->prepare('DELETE FROM club_officers WHERE club_id = ?');
            $delOfficers->execute([$clubId]);

            $insOfficer = $pdo->prepare('
                INSERT INTO club_officers (club_id, officer_name, position, created_at)
                VALUES (?, ?, ?, NOW())
            ');
            foreach ($winnersToSync as $w) {
                $insOfficer->execute([$clubId, mb_substr($w['officer_name'], 0, 150), mb_substr($w['position'], 0, 120)]);
                $syncedCount++;
            }
        }

        $pdo->commit();

        cocurricularRecordActivityLog([
            'club_id'       => $clubId,
            'actor_user_id' => $actorUserId,
            'action_type'   => 'election_finalized',
            'title'         => 'Election Finalized: ' . (string) $election['title'],
            'summary'       => 'Election "' . (string) $election['title'] . '" finalized and locked. ' . $syncedCount . ' officer(s) synced to the club roster.',
        ]);

        if (function_exists('cocurricularNotifyElectionFinalized')) {
            try {
                cocurricularNotifyElectionFinalized($electionId);
            } catch (Throwable $notifErr) {
                error_log('cocurricularNotifyElectionFinalized error: ' . $notifErr->getMessage());
            }
        }

        $syncMsg = $syncedCount > 0
            ? " {$syncedCount} elected officer(s) have been automatically synced to the club roster."
            : ' No votes were recorded, so the existing club officers list was kept unchanged.';

        return [
            'success'      => true,
            'message'      => 'Election finalized and locked!' . $syncMsg,
            'synced_count' => $syncedCount,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cocurricularFinalizeElection error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to finalize election: ' . $e->getMessage()];
    }
}

/* ============================================================================
 * EVENT & ACTIVITY LOGS — DATA ACCESS, POST-EVENT REPORTS & AUDIT ENGINE
 * ============================================================================ */

/**
 * Supported action types & human-readable metadata for Event & Activity Logs.
 *
 * @return array<string, array{label: string, badge: string, category: string}>
 */
function cocurricularActivityLogActionMeta(): array
{
    return [
        'post_event_report'   => ['label' => 'Post-Event Report',    'badge' => 'primary',           'category' => 'Events'],
        'manual_activity_log' => ['label' => 'Activity / Meeting',   'badge' => 'info text-dark',    'category' => 'Activities'],
        'event_created'       => ['label' => 'Event Created',        'badge' => 'secondary',         'category' => 'Events'],
        'event_published'     => ['label' => 'Event Published',      'badge' => 'success',           'category' => 'Events'],
        'event_updated'       => ['label' => 'Event Updated',        'badge' => 'secondary',         'category' => 'Events'],
        'event_completed'     => ['label' => 'Event Completed',      'badge' => 'primary',           'category' => 'Events'],
        'event_cancelled'     => ['label' => 'Event Cancelled',      'badge' => 'danger',            'category' => 'Events'],
        'attendance_opened'   => ['label' => 'Attendance Opened',    'badge' => 'success',           'category' => 'Attendance'],
        'attendance_closed'   => ['label' => 'Attendance Closed',    'badge' => 'warning text-dark', 'category' => 'Attendance'],
        'attendance_finalized'=> ['label' => 'Attendance Finalized', 'badge' => 'primary',           'category' => 'Attendance'],
        'announcement_posted' => ['label' => 'Announcement Posted',  'badge' => 'info text-dark',    'category' => 'Announcements'],
        'club_created'        => ['label' => 'Club Registered',      'badge' => 'success',           'category' => 'Clubs'],
        'club_updated'        => ['label' => 'Club Updated',         'badge' => 'secondary',         'category' => 'Clubs'],
        'club_status_changed' => ['label' => 'Club Status Changed',  'badge' => 'warning text-dark', 'category' => 'Clubs'],
        'adviser_assigned'    => ['label' => 'Adviser Assigned',     'badge' => 'info text-dark',    'category' => 'Clubs'],
        'member_approved'     => ['label' => 'Member Approved',      'badge' => 'success',           'category' => 'Membership'],
        'member_rejected'     => ['label' => 'Member Rejected',      'badge' => 'danger',            'category' => 'Membership'],
        'member_resigned'     => ['label' => 'Member Resigned',      'badge' => 'warning text-dark', 'category' => 'Membership'],
        'member_removed'      => ['label' => 'Member Removed',       'badge' => 'danger',            'category' => 'Membership'],
        'election_created'    => ['label' => 'Election Created',     'badge' => 'secondary',         'category' => 'Elections'],
        'election_opened'     => ['label' => 'Election Voting Open', 'badge' => 'success',           'category' => 'Elections'],
        'election_finalized'  => ['label' => 'Election Finalized',   'badge' => 'primary',           'category' => 'Elections'],
        'achievement_submitted'=> ['label' => 'Achievement Submitted','badge' => 'info text-dark',   'category' => 'Achievements'],
        'achievement_verified'=> ['label' => 'Achievement Verified', 'badge' => 'success',           'category' => 'Achievements'],
        'achievement_rejected'=> ['label' => 'Achievement Rejected', 'badge' => 'danger',            'category' => 'Achievements'],
        'budget_submitted'    => ['label' => 'Budget Submitted',     'badge' => 'info text-dark',    'category' => 'Budget'],
        'budget_approved'     => ['label' => 'Budget Approved',      'badge' => 'success',           'category' => 'Budget'],
        'budget_rejected'     => ['label' => 'Budget Rejected',      'badge' => 'danger',            'category' => 'Budget'],
        'budget_liquidated'   => ['label' => 'Budget Liquidated',    'badge' => 'primary',           'category' => 'Budget'],
        'interclub_sent'      => ['label' => 'Inter-club Message',   'badge' => 'info text-dark',    'category' => 'Communication'],
        'volunteer_verified'  => ['label' => 'Volunteer Hours',      'badge' => 'success',           'category' => 'Volunteering'],
    ];
}

/**
 * Record an automated or manual entry in `club_activity_logs`.
 * Non-fatal: swallows unexpected logging exceptions so core transactions never break.
 */
function cocurricularRecordActivityLog(array $data): int|bool
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return false;
    }

    $clubId = isset($data['club_id']) && (int) $data['club_id'] > 0 ? (int) $data['club_id'] : null;
    $eventId = isset($data['event_id']) && (int) $data['event_id'] > 0 ? (int) $data['event_id'] : null;
    $actorUserId = isset($data['actor_user_id']) && (int) $data['actor_user_id'] > 0
        ? (int) $data['actor_user_id']
        : (function_exists('getCurrentUserId') && getCurrentUserId() ? (int) getCurrentUserId() : null);
    $actionType = trim((string) ($data['action_type'] ?? 'manual_activity_log'));
    $title = trim((string) ($data['title'] ?? ''));
    $summary = trim((string) ($data['summary'] ?? ''));
    $remarks = isset($data['remarks']) && trim((string) $data['remarks']) !== '' ? trim((string) $data['remarks']) : null;
    $turnoutPresent = isset($data['turnout_present']) && $data['turnout_present'] !== null ? max(0, (int) $data['turnout_present']) : null;
    $turnoutTotal = isset($data['turnout_total']) && $data['turnout_total'] !== null ? max(0, (int) $data['turnout_total']) : null;
    $attachmentPath = isset($data['attachment_path']) && trim((string) $data['attachment_path']) !== '' ? trim((string) $data['attachment_path']) : null;

    if ($title === '' || $summary === '') {
        return false;
    }

    try {
        $stmt = $pdo->prepare('
            INSERT INTO club_activity_logs (
                club_id, event_id, actor_user_id, action_type, title, summary,
                remarks, turnout_present, turnout_total, attachment_path, logged_at
            ) VALUES (
                :club_id, :event_id, :actor_user_id, :action_type, :title, :summary,
                :remarks, :turnout_present, :turnout_total, :attachment_path, NOW()
            )
        ');
        $stmt->execute([
            ':club_id'         => $clubId,
            ':event_id'        => $eventId,
            ':actor_user_id'   => $actorUserId,
            ':action_type'     => mb_substr($actionType, 0, 60),
            ':title'           => mb_substr($title, 0, 191),
            ':summary'         => $summary,
            ':remarks'         => $remarks,
            ':turnout_present' => $turnoutPresent,
            ':turnout_total'   => $turnoutTotal,
            ':attachment_path' => $attachmentPath !== null ? mb_substr($attachmentPath, 0, 255) : null,
        ]);
        return (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('cocurricularRecordActivityLog error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Compute attendance turnout statistics for a given event directly from `club_event_attendance_records`.
 *
 * @return array{present: int, absent: int, not_marked: int, total: int, rate_pct: float, sessions: int}
 */
function cocurricularGetEventTurnoutStats(int $eventId): array
{
    $empty = ['present' => 0, 'absent' => 0, 'not_marked' => 0, 'total' => 0, 'rate_pct' => 0.0, 'sessions' => 0];
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0) {
        return $empty;
    }

    try {
        $sessStmt = $pdo->prepare('SELECT COUNT(*) FROM club_event_attendance WHERE event_id = ?');
        $sessStmt->execute([$eventId]);
        $sessions = (int) $sessStmt->fetchColumn();

        $stmt = $pdo->prepare("
            SELECT
                SUM(CASE WHEN attendance_status = 'Present' THEN 1 ELSE 0 END) AS present_cnt,
                SUM(CASE WHEN attendance_status = 'Absent' THEN 1 ELSE 0 END) AS absent_cnt,
                SUM(CASE WHEN attendance_status = 'Not Marked' THEN 1 ELSE 0 END) AS unmarked_cnt,
                COUNT(*) AS total_cnt
            FROM club_event_attendance_records
            WHERE event_id = ?
        ");
        $stmt->execute([$eventId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $present = (int) ($row['present_cnt'] ?? 0);
        $absent = (int) ($row['absent_cnt'] ?? 0);
        $unmarked = (int) ($row['unmarked_cnt'] ?? 0);
        $total = (int) ($row['total_cnt'] ?? 0);
        $rate = $total > 0 ? round(($present / $total) * 100, 1) : 0.0;

        return [
            'present'    => $present,
            'absent'     => $absent,
            'not_marked' => $unmarked,
            'total'      => $total,
            'rate_pct'   => $rate,
            'sessions'   => $sessions,
        ];
    } catch (Throwable $e) {
        error_log('cocurricularGetEventTurnoutStats error: ' . $e->getMessage());
        return $empty;
    }
}

/**
 * Fetch a single activity log entry by ID.
 */
function cocurricularGetActivityLogById(int $logId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $logId <= 0) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT l.*, c.club_name, e.title AS event_title, e.event_date
            FROM club_activity_logs l
            LEFT JOIN clubs c ON c.id = l.club_id
            LEFT JOIN club_events e ON e.id = l.event_id
            WHERE l.id = ?
            LIMIT 1
        ');
        $stmt->execute([$logId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('cocurricularGetActivityLogById error: ' . $e->getMessage());
        return null;
    }
}

/**
 * Create a Post-Event Activity Report or Manual Club Activity Log (OSA or assigned Faculty Adviser).
 * Auto-pulls attendance turnout from `club_event_attendance_records` when linked to an event.
 */
function cocurricularCreatePostEventReport(array $input, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Co-Curricular database unavailable.'];
    }

    $clubId = (int) ($input['club_id'] ?? 0);
    $eventId = (int) ($input['event_id'] ?? 0);
    $entryType = (string) ($input['entry_type'] ?? 'post_event_report');
    $actionType = in_array($entryType, ['post_event_report', 'manual_activity_log'], true)
        ? $entryType
        : 'post_event_report';
    $title = trim((string) ($input['title'] ?? ''));
    $summary = trim((string) ($input['summary'] ?? ''));
    $remarks = trim((string) ($input['remarks'] ?? ''));
    $attachmentPath = trim((string) ($input['attachment_path'] ?? ''));
    $markEventCompleted = !empty($input['mark_event_completed']);

    if ($clubId <= 0) {
        return ['success' => false, 'message' => 'Please select a club.'];
    }
    if (!cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You can only record activity logs for your assigned club.'];
    }

    $club = cocurricularGetClubById($clubId);
    if (!$club) {
        return ['success' => false, 'message' => 'Selected club was not found.'];
    }

    $turnoutPresent = null;
    $turnoutTotal = null;
    $linkedEvent = null;

    if ($eventId > 0) {
        $linkedEvent = cocurricularGetEventById($eventId);
        if (!$linkedEvent || (int) $linkedEvent['club_id'] !== $clubId) {
            return ['success' => false, 'message' => 'Selected event does not belong to the chosen club.'];
        }
        $stats = cocurricularGetEventTurnoutStats($eventId);
        if ($stats['total'] > 0) {
            $turnoutPresent = $stats['present'];
            $turnoutTotal = $stats['total'];
        } elseif (isset($input['manual_turnout_present']) && $input['manual_turnout_present'] !== '') {
            $turnoutPresent = max(0, (int) $input['manual_turnout_present']);
            $turnoutTotal = isset($input['manual_turnout_total']) && $input['manual_turnout_total'] !== ''
                ? max($turnoutPresent, (int) $input['manual_turnout_total'])
                : $turnoutPresent;
        }
        if ($title === '') {
            $title = 'Post-Event Report: ' . (string) $linkedEvent['title'];
        }
    } else {
        if ($actionType === 'post_event_report') {
            return ['success' => false, 'message' => 'Please select an event for a Post-Event Activity Report (or switch to Manual Activity / Meeting Log).'];
        }
        if (isset($input['manual_turnout_present']) && $input['manual_turnout_present'] !== '') {
            $turnoutPresent = max(0, (int) $input['manual_turnout_present']);
            $turnoutTotal = isset($input['manual_turnout_total']) && $input['manual_turnout_total'] !== ''
                ? max($turnoutPresent, (int) $input['manual_turnout_total'])
                : $turnoutPresent;
        }
    }

    if ($title === '' || mb_strlen($title) < 3) {
        return ['success' => false, 'message' => 'Please provide a clear log title (at least 3 characters).'];
    }
    if ($summary === '' || mb_strlen($summary) < 10) {
        return ['success' => false, 'message' => 'Please enter an activity summary (at least 10 characters).'];
    }

    $logId = cocurricularRecordActivityLog([
        'club_id'         => $clubId,
        'event_id'        => $eventId > 0 ? $eventId : null,
        'actor_user_id'   => $actorUserId,
        'action_type'     => $actionType,
        'title'           => $title,
        'summary'         => $summary,
        'remarks'         => $remarks !== '' ? $remarks : null,
        'turnout_present' => $turnoutPresent,
        'turnout_total'   => $turnoutTotal,
        'attachment_path' => $attachmentPath !== '' ? $attachmentPath : null,
    ]);

    if (!$logId) {
        return ['success' => false, 'message' => 'Failed to save activity log entry.'];
    }

    // Optionally mark linked event as Completed when submitting a Post-Event Report
    if ($markEventCompleted && $linkedEvent && (string) $linkedEvent['status'] === 'Published') {
        try {
            $pdo->prepare("UPDATE club_events SET status = 'Completed', updated_at = NOW() WHERE id = ?")
                ->execute([$eventId]);
        } catch (Throwable $e) {
            error_log('cocurricularCreatePostEventReport mark completed error: ' . $e->getMessage());
        }
    }

    return [
        'success' => true,
        'message' => $actionType === 'post_event_report'
            ? 'Post-Event Activity Report recorded successfully.'
            : 'Club activity log entry recorded successfully.',
        'log_id'  => (int) $logId,
    ];
}

/**
 * Delete a manual activity log / post-event report (system audit logs are immutable).
 */
function cocurricularDeleteActivityLog(int $logId, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $logId <= 0) {
        return ['success' => false, 'message' => 'Invalid log entry.'];
    }

    $log = cocurricularGetActivityLogById($logId);
    if (!$log) {
        return ['success' => false, 'message' => 'Activity log entry not found.'];
    }

    if (!in_array((string) $log['action_type'], ['post_event_report', 'manual_activity_log'], true)) {
        return ['success' => false, 'message' => 'System audit trail entries are immutable and cannot be deleted.'];
    }

    $clubId = (int) ($log['club_id'] ?? 0);
    if (!$isOsaAdmin && ($clubId <= 0 || !cocurricularIsFacultyAdviserOfClub($actorUserId, $clubId))) {
        return ['success' => false, 'message' => 'Unauthorized: You cannot delete logs for this club.'];
    }

    try {
        $pdo->prepare('DELETE FROM club_activity_logs WHERE id = ?')->execute([$logId]);

        // Remove stored attachment safely if present
        $att = trim((string) ($log['attachment_path'] ?? ''));
        if ($att !== '' && str_starts_with(ltrim(str_replace('\\', '/', $att), '/'), 'cocurricular_activity_logs/')) {
            $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
            $filePath = realpath(ROOT_PATH . '/storage/uploads/' . ltrim(str_replace('\\', '/', $att), '/'));
            if ($uploadsRoot && $filePath && is_file($filePath)
                && strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) === 0) {
                @unlink($filePath);
            }
        }

        return ['success' => true, 'message' => 'Manual activity entry removed.'];
    } catch (Throwable $e) {
        error_log('cocurricularDeleteActivityLog error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to delete log entry.'];
    }
}

/**
 * Fetch filtered activity logs scoped by role (OSA = all clubs, Faculty = assigned clubs only).
 */
function cocurricularFetchActivityLogs(array $filters = [], ?int $facultyUserId = null, int $limit = 200): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $where = [];
    $params = [];

    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }

    $clubId = (int) ($filters['club_id'] ?? 0);
    if ($clubId > 0) {
        $where[] = 'l.club_id = ?';
        $params[] = $clubId;
    }

    $eventId = (int) ($filters['event_id'] ?? 0);
    if ($eventId > 0) {
        $where[] = 'l.event_id = ?';
        $params[] = $eventId;
    }

    $actionType = trim((string) ($filters['action_type'] ?? ''));
    if ($actionType !== '') {
        $where[] = 'l.action_type = ?';
        $params[] = $actionType;
    }

    $dateFrom = trim((string) ($filters['date_from'] ?? ''));
    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $where[] = 'l.logged_at >= ?';
        $params[] = $dateFrom . ' 00:00:00';
    }

    $dateTo = trim((string) ($filters['date_to'] ?? ''));
    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $where[] = 'l.logged_at <= ?';
        $params[] = $dateTo . ' 23:59:59';
    }

    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
        $where[] = '(l.title LIKE ? OR l.summary LIKE ? OR l.remarks LIKE ? OR c.club_name LIKE ? OR e.title LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    $safeLimit = max(1, min(1000, $limit));

    try {
        $sql = "
            SELECT l.*,
                   c.club_name,
                   c.category AS club_category,
                   e.title AS event_title,
                   e.event_date,
                   e.venue AS event_venue
            FROM club_activity_logs l
            LEFT JOIN clubs c ON c.id = l.club_id
            LEFT JOIN club_events e ON e.id = l.event_id
            {$whereSql}
            ORDER BY l.logged_at DESC, l.id DESC
            LIMIT {$safeLimit}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return [];
        }

        $usersMap = cocurricularFetchUsersMap(array_column($rows, 'actor_user_id'));
        foreach ($rows as &$row) {
            $aid = (int) ($row['actor_user_id'] ?? 0);
            $u = $usersMap[$aid] ?? null;
            $row['actor_name'] = $u['full_name'] ?? ($aid > 0 ? 'User #' . $aid : 'System');
            $row['actor_email'] = $u['email'] ?? '';
        }
        unset($row);

        return $rows;
    } catch (Throwable $e) {
        error_log('cocurricularFetchActivityLogs error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Summary counts for the Event & Activity Logs KPI tiles.
 */
function cocurricularGetActivityLogSummary(?int $facultyUserId = null, int $clubId = 0): array
{
    $empty = ['total_logs' => 0, 'post_event_reports' => 0, 'manual_logs' => 0, 'this_month' => 0];
    $pdo = cocurricularDb();
    if (!$pdo) {
        return $empty;
    }

    $where = [];
    $params = [];
    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }
    if ($clubId > 0) {
        $where[] = 'l.club_id = ?';
        $params[] = $clubId;
    }
    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    try {
        $stmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total_logs,
                SUM(CASE WHEN l.action_type = 'post_event_report' THEN 1 ELSE 0 END) AS post_event_reports,
                SUM(CASE WHEN l.action_type = 'manual_activity_log' THEN 1 ELSE 0 END) AS manual_logs,
                SUM(CASE WHEN l.logged_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00') THEN 1 ELSE 0 END) AS this_month
            FROM club_activity_logs l
            LEFT JOIN clubs c ON c.id = l.club_id
            {$whereSql}
        ");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total_logs'         => (int) ($row['total_logs'] ?? 0),
            'post_event_reports' => (int) ($row['post_event_reports'] ?? 0),
            'manual_logs'        => (int) ($row['manual_logs'] ?? 0),
            'this_month'         => (int) ($row['this_month'] ?? 0),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularGetActivityLogSummary error: ' . $e->getMessage());
        return $empty;
    }
}

/* ============================================================================
 * CLUB ACHIEVEMENT RECORDS — DATA ACCESS & VERIFICATION LIFECYCLE (TASK C)
 * ============================================================================ */

/**
 * Allowed achievement competition/recognition levels & categories.
 */
function cocurricularAchievementLevels(): array
{
    return ['School', 'District', 'Regional', 'National', 'International'];
}

function cocurricularAchievementCategories(): array
{
    return [
        'Competition',
        'Academic Excellence',
        'Leadership',
        'Community Service',
        'Sports & Athletics',
        'Arts & Culture',
        'Innovation & Tech',
        'Special Recognition',
    ];
}

/**
 * Fetch a single achievement record enriched with club, event, verifier, and recipients.
 */
function cocurricularGetAchievementById(int $achievementId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $achievementId <= 0) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT a.*, c.club_name, c.category AS club_category, e.title AS event_title
            FROM club_achievements a
            INNER JOIN clubs c ON c.id = a.club_id
            LEFT JOIN club_events e ON e.id = a.event_id
            WHERE a.id = ?
            LIMIT 1
        ');
        $stmt->execute([$achievementId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $recStmt = $pdo->prepare('SELECT * FROM club_achievement_recipients WHERE achievement_id = ? ORDER BY id ASC');
        $recStmt->execute([$achievementId]);
        $recipients = $recStmt->fetchAll(PDO::FETCH_ASSOC);

        $userIds = array_column($recipients, 'user_id');
        $userIds[] = $row['created_by'];
        if (!empty($row['verified_by'])) {
            $userIds[] = $row['verified_by'];
        }
        $usersMap = cocurricularFetchUsersMap($userIds);

        foreach ($recipients as &$rec) {
            $uid = (int) $rec['user_id'];
            $u = $usersMap[$uid] ?? null;
            $rec['student_name'] = $u['full_name'] ?? ('Student #' . $uid);
            $rec['student_id'] = $u['student_id'] ?? '';
            $rec['student_email'] = $u['email'] ?? '';
        }
        unset($rec);

        $row['recipients'] = $recipients;
        $row['created_by_name'] = $usersMap[(int) $row['created_by']]['full_name'] ?? ('User #' . $row['created_by']);
        $row['verified_by_name'] = !empty($row['verified_by'])
            ? ($usersMap[(int) $row['verified_by']]['full_name'] ?? ('User #' . $row['verified_by']))
            : '';

        return $row;
    } catch (Throwable $e) {
        error_log('cocurricularGetAchievementById error: ' . $e->getMessage());
        return null;
    }
}

/**
 * Fetch achievements scoped by role (OSA = all, Faculty = assigned clubs, Student = approved clubs' Verified + own submissions/credits).
 */
function cocurricularFetchAchievements(
    array $filters = [],
    ?int $facultyUserId = null,
    ?int $studentUserId = null
): array {
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $where = [];
    $params = [];

    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }

    if ($studentUserId !== null && $studentUserId > 0) {
        $where[] = "(
            (a.status = 'Verified' AND EXISTS (
                SELECT 1 FROM club_membership_applications m
                WHERE m.club_id = a.club_id AND m.user_id = ? AND m.status = 'Approved'
            ))
            OR a.created_by = ?
            OR EXISTS (
                SELECT 1 FROM club_achievement_recipients r
                WHERE r.achievement_id = a.id AND r.user_id = ?
            )
        )";
        array_push($params, $studentUserId, $studentUserId, $studentUserId);
    }

    $clubId = (int) ($filters['club_id'] ?? 0);
    if ($clubId > 0) {
        $where[] = 'a.club_id = ?';
        $params[] = $clubId;
    }

    $level = trim((string) ($filters['level'] ?? ''));
    if ($level !== '' && in_array($level, cocurricularAchievementLevels(), true)) {
        $where[] = 'a.level = ?';
        $params[] = $level;
    }

    $category = trim((string) ($filters['category'] ?? ''));
    if ($category !== '') {
        $where[] = 'a.category = ?';
        $params[] = $category;
    }

    $status = trim((string) ($filters['status'] ?? ''));
    if ($status !== '' && in_array($status, ['Pending', 'Verified', 'Rejected'], true)) {
        $where[] = 'a.status = ?';
        $params[] = $status;
    }

    $onlyMine = !empty($filters['only_mine']) && $studentUserId !== null && $studentUserId > 0;
    if ($onlyMine) {
        $where[] = "(a.created_by = ? OR EXISTS (SELECT 1 FROM club_achievement_recipients r2 WHERE r2.achievement_id = a.id AND r2.user_id = ?))";
        array_push($params, $studentUserId, $studentUserId);
    }

    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
        $where[] = '(a.title LIKE ? OR a.award_rank LIKE ? OR a.issuing_body LIKE ? OR a.description LIKE ? OR c.club_name LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    try {
        $sql = "
            SELECT a.*, c.club_name, c.category AS club_category, e.title AS event_title
            FROM club_achievements a
            INNER JOIN clubs c ON c.id = a.club_id
            LEFT JOIN club_events e ON e.id = a.event_id
            {$whereSql}
            ORDER BY FIELD(a.status, 'Pending', 'Verified', 'Rejected'), a.achieved_date DESC, a.id DESC
            LIMIT 250
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return [];
        }

        // Batch-load recipients and users map
        $achIds = array_map('intval', array_column($rows, 'id'));
        $ph = implode(',', array_fill(0, count($achIds), '?'));
        $recStmt = $pdo->prepare("SELECT * FROM club_achievement_recipients WHERE achievement_id IN ($ph) ORDER BY id ASC");
        $recStmt->execute($achIds);
        $allRecs = $recStmt->fetchAll(PDO::FETCH_ASSOC);

        $userIds = array_merge(
            array_column($rows, 'created_by'),
            array_filter(array_column($rows, 'verified_by')),
            array_column($allRecs, 'user_id')
        );
        $usersMap = cocurricularFetchUsersMap($userIds);

        $recsByAch = [];
        foreach ($allRecs as $r) {
            $uid = (int) $r['user_id'];
            $u = $usersMap[$uid] ?? null;
            $r['student_name'] = $u['full_name'] ?? ('Student #' . $uid);
            $r['student_id'] = $u['student_id'] ?? '';
            $recsByAch[(int) $r['achievement_id']][] = $r;
        }

        foreach ($rows as &$row) {
            $aid = (int) $row['id'];
            $row['recipients'] = $recsByAch[$aid] ?? [];
            $row['created_by_name'] = $usersMap[(int) $row['created_by']]['full_name'] ?? ('User #' . $row['created_by']);
            $row['verified_by_name'] = !empty($row['verified_by'])
                ? ($usersMap[(int) $row['verified_by']]['full_name'] ?? ('User #' . $row['verified_by']))
                : '';
        }
        unset($row);

        return $rows;
    } catch (Throwable $e) {
        error_log('cocurricularFetchAchievements error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Fetch verified achievements for a club (used in my-club.php student workspace).
 */
function cocurricularFetchVerifiedAchievementsForClub(int $clubId, int $limit = 6): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0) {
        return [];
    }

    $safeLimit = max(1, min(20, $limit));
    try {
        $stmt = $pdo->prepare("
            SELECT id, club_id, title, level, category, award_rank, achieved_date, issuing_body, certificate_path
            FROM club_achievements
            WHERE club_id = ? AND status = 'Verified'
            ORDER BY achieved_date DESC, id DESC
            LIMIT {$safeLimit}
        ");
        $stmt->execute([$clubId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('cocurricularFetchVerifiedAchievementsForClub error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Summary counts for Achievement Records KPI cards.
 */
function cocurricularGetAchievementSummary(?int $facultyUserId = null, ?int $studentUserId = null, int $clubId = 0): array
{
    $rows = cocurricularFetchAchievements(
        $clubId > 0 ? ['club_id' => $clubId] : [],
        $facultyUserId,
        $studentUserId
    );
    $total = count($rows);
    $verified = 0;
    $pending = 0;
    $nationalIntl = 0;
    foreach ($rows as $r) {
        if ((string) $r['status'] === 'Verified') {
            $verified++;
            if (in_array((string) $r['level'], ['National', 'International'], true)) {
                $nationalIntl++;
            }
        } elseif ((string) $r['status'] === 'Pending') {
            $pending++;
        }
    }
    return [
        'total'         => $total,
        'verified'      => $verified,
        'pending'       => $pending,
        'national_intl' => $nationalIntl,
    ];
}

/**
 * Create a new club/member achievement record.
 * OSA / Academic Officer submissions are auto-verified; OSA Staff, Adviser, and Student submissions enter 'Pending' for verification.
 */
function cocurricularCreateAchievement(array $input, int $actorUserId, bool $isOsaAdmin, bool $isStudentUser = false, bool $canSubmitAnyClub = false): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Co-Curricular database unavailable.'];
    }

    $clubId = (int) ($input['club_id'] ?? 0);
    $eventId = (int) ($input['event_id'] ?? 0);
    $title = trim((string) ($input['title'] ?? ''));
    $level = trim((string) ($input['level'] ?? 'School'));
    $category = trim((string) ($input['category'] ?? 'Competition'));
    $awardRank = trim((string) ($input['award_rank'] ?? ''));
    $achievedDate = trim((string) ($input['achieved_date'] ?? ''));
    $issuingBody = trim((string) ($input['issuing_body'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $certificatePath = trim((string) ($input['certificate_path'] ?? ''));
    $recipientIdsRaw = isset($input['recipient_user_ids']) && is_array($input['recipient_user_ids'])
        ? $input['recipient_user_ids']
        : [];

    if ($clubId <= 0) {
        return ['success' => false, 'message' => 'Please select a student club.'];
    }

    // Strict role & club authorization
    if ($isStudentUser) {
        if (!cocurricularHasApprovedMembershipForClub($clubId, $actorUserId)) {
            return ['success' => false, 'message' => 'Unauthorized: You must be an approved member of this club to submit an achievement.'];
        }
    } elseif (!$isOsaAdmin && !$canSubmitAnyClub && !cocurricularIsFacultyAdviserOfClub($actorUserId, $clubId)) {
        return ['success' => false, 'message' => 'Unauthorized: You can only submit achievements for your assigned club.'];
    }

    $club = cocurricularGetClubById($clubId);
    if (!$club) {
        return ['success' => false, 'message' => 'Selected club was not found.'];
    }

    if ($eventId > 0) {
        $ev = cocurricularGetEventById($eventId);
        if (!$ev || (int) $ev['club_id'] !== $clubId) {
            return ['success' => false, 'message' => 'Linked event does not belong to the selected club.'];
        }
    }

    if ($title === '' || mb_strlen($title) < 3) {
        return ['success' => false, 'message' => 'Please enter an achievement title (at least 3 characters).'];
    }
    if (!in_array($level, cocurricularAchievementLevels(), true)) {
        $level = 'School';
    }
    if ($category === '') {
        $category = 'Competition';
    }
    if ($awardRank === '') {
        return ['success' => false, 'message' => 'Please specify the award or rank (e.g., Champion, 1st Place, Best Project).'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $achievedDate)) {
        return ['success' => false, 'message' => 'Please provide a valid date achieved.'];
    }

    // Validate recipient user IDs (must be Approved members of that club)
    $validRecipientIds = [];
    if ($isStudentUser) {
        $validRecipientIds[$actorUserId] = true;
    } else {
        foreach ($recipientIdsRaw as $rid) {
            $uid = (int) $rid;
            if ($uid > 0 && cocurricularHasApprovedMembershipForClub($clubId, $uid)) {
                $validRecipientIds[$uid] = true;
            }
        }
    }

    $status = $isOsaAdmin ? 'Verified' : 'Pending';
    $verifiedBy = $isOsaAdmin ? $actorUserId : null;
    $verifiedAtSql = $isOsaAdmin ? 'NOW()' : 'NULL';

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO club_achievements (
                club_id, event_id, title, level, category, award_rank,
                achieved_date, issuing_body, description, certificate_path,
                status, verified_by, verified_at, created_by, created_at, updated_at
            ) VALUES (
                :club_id, :event_id, :title, :level, :category, :award_rank,
                :achieved_date, :issuing_body, :description, :certificate_path,
                :status, :verified_by, {$verifiedAtSql}, :created_by, NOW(), NOW()
            )
        ");
        $stmt->execute([
            ':club_id'          => $clubId,
            ':event_id'         => $eventId > 0 ? $eventId : null,
            ':title'            => mb_substr($title, 0, 191),
            ':level'            => $level,
            ':category'         => mb_substr($category, 0, 100),
            ':award_rank'       => mb_substr($awardRank, 0, 120),
            ':achieved_date'    => $achievedDate,
            ':issuing_body'     => $issuingBody !== '' ? mb_substr($issuingBody, 0, 191) : null,
            ':description'      => $description !== '' ? $description : null,
            ':certificate_path' => $certificatePath !== '' ? mb_substr($certificatePath, 0, 255) : null,
            ':status'           => $status,
            ':verified_by'      => $verifiedBy,
            ':created_by'       => $actorUserId,
        ]);
        $achievementId = (int) $pdo->lastInsertId();

        if (!empty($validRecipientIds)) {
            $recIns = $pdo->prepare('
                INSERT IGNORE INTO club_achievement_recipients (achievement_id, user_id, created_at)
                VALUES (?, ?, NOW())
            ');
            foreach (array_keys($validRecipientIds) as $uid) {
                $recIns->execute([$achievementId, (int) $uid]);
            }
        }

        $pdo->commit();

        cocurricularRecordActivityLog([
            'club_id'       => $clubId,
            'event_id'      => $eventId > 0 ? $eventId : null,
            'actor_user_id' => $actorUserId,
            'action_type'   => $isOsaAdmin ? 'achievement_verified' : 'achievement_submitted',
            'title'         => ($isOsaAdmin ? 'Achievement Recorded: ' : 'Achievement Submitted: ') . $title,
            'summary'       => "{$awardRank} ({$level} - {$category}) achieved on {$achievedDate}" . ($issuingBody !== '' ? " — Issued by {$issuingBody}." : '.'),
        ]);

        return [
            'success'        => true,
            'message'        => $isOsaAdmin
                ? 'Official club achievement recorded and verified.'
                : 'Achievement submitted for Administrator / Academic Officer verification.',
            'achievement_id' => $achievementId,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cocurricularCreateAchievement error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to save achievement record.'];
    }
}

/**
 * OSA verifies or rejects a submitted achievement record.
 */
function cocurricularReviewAchievement(int $achievementId, string $decision, string $remarks, int $reviewerUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $achievementId <= 0) {
        return ['success' => false, 'message' => 'Invalid achievement record.'];
    }
    if (!$isOsaAdmin) {
        return ['success' => false, 'message' => 'Unauthorized: Only the Administrator or Academic Officer may officially verify or reject achievements.'];
    }
    if (!in_array($decision, ['Verified', 'Rejected'], true)) {
        return ['success' => false, 'message' => 'Invalid review decision.'];
    }

    $ach = cocurricularGetAchievementById($achievementId);
    if (!$ach) {
        return ['success' => false, 'message' => 'Achievement record not found.'];
    }

    try {
        $stmt = $pdo->prepare('
            UPDATE club_achievements
            SET status = ?, verified_by = ?, verified_at = NOW(), verification_remarks = ?, updated_at = NOW()
            WHERE id = ?
        ');
        $stmt->execute([$decision, $reviewerUserId, trim($remarks) !== '' ? trim($remarks) : null, $achievementId]);

        cocurricularRecordActivityLog([
            'club_id'       => (int) $ach['club_id'],
            'event_id'      => !empty($ach['event_id']) ? (int) $ach['event_id'] : null,
            'actor_user_id' => $reviewerUserId,
            'action_type'   => $decision === 'Verified' ? 'achievement_verified' : 'achievement_rejected',
            'title'         => "Achievement {$decision}: " . (string) $ach['title'],
            'summary'       => 'Officially marked achievement "' . (string) $ach['title'] . '" (' . (string) $ach['award_rank'] . ') as ' . $decision . '.',
            'remarks'       => trim($remarks) !== '' ? trim($remarks) : null,
        ]);

        if (function_exists('cocurricularNotifyAchievementReviewed')) {
            try {
                cocurricularNotifyAchievementReviewed($achievementId);
            } catch (Throwable $notifErr) {
                error_log('cocurricularNotifyAchievementReviewed error: ' . $notifErr->getMessage());
            }
        }

        return [
            'success' => true,
            'message' => $decision === 'Verified'
                ? 'Achievement officially verified and published to the club showcase!'
                : 'Achievement marked as rejected.',
        ];
    } catch (Throwable $e) {
        error_log('cocurricularReviewAchievement error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to review achievement.'];
    }
}

/**
 * Delete an achievement record (OSA/Academic Officer: any; OSA Staff: Pending/Rejected across clubs; Adviser: Pending/Rejected of assigned club; Student: own Pending).
 */
function cocurricularDeleteAchievement(int $achievementId, int $actorUserId, bool $isOsaAdmin, bool $isStudentUser = false, bool $isOsaStaff = false): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $achievementId <= 0) {
        return ['success' => false, 'message' => 'Invalid achievement record.'];
    }

    $ach = cocurricularGetAchievementById($achievementId);
    if (!$ach) {
        return ['success' => false, 'message' => 'Achievement record not found.'];
    }

    $clubId = (int) $ach['club_id'];
    $status = (string) $ach['status'];

    if (!$isOsaAdmin) {
        if ($isStudentUser) {
            if ((int) $ach['created_by'] !== $actorUserId || $status !== 'Pending') {
                return ['success' => false, 'message' => 'Unauthorized: You can only withdraw your own pending submissions.'];
            }
        } elseif ($isOsaStaff) {
            if ($status === 'Verified') {
                return ['success' => false, 'message' => 'Verified official records can only be removed by an Administrator or Academic Officer.'];
            }
        } else {
            if (!cocurricularIsFacultyAdviserOfClub($actorUserId, $clubId)) {
                return ['success' => false, 'message' => 'Unauthorized: You cannot delete records for this club.'];
            }
            if ($status === 'Verified') {
                return ['success' => false, 'message' => 'Verified official records can only be removed by an Administrator.'];
            }
        }
    }

    try {
        $pdo->prepare('DELETE FROM club_achievements WHERE id = ?')->execute([$achievementId]);

        $cert = ltrim(str_replace('\\', '/', trim((string) ($ach['certificate_path'] ?? ''))), '/');
        if ($cert !== '' && str_starts_with($cert, 'cocurricular_achievements/')) {
            $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
            $filePath = realpath(ROOT_PATH . '/storage/uploads/' . $cert);
            if ($uploadsRoot && $filePath && is_file($filePath)
                && strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) === 0) {
                @unlink($filePath);
            }
        }

        return ['success' => true, 'message' => 'Achievement record removed.'];
    } catch (Throwable $e) {
        error_log('cocurricularDeleteAchievement error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to remove achievement record.'];
    }
}

/* ============================================================================
 * TASK D: BUDGET REQUESTS — MULTI-STEP APPROVAL & LIQUIDATION ENGINE
 * ============================================================================ */

function cocurricularGetBudgetRequestById(int $requestId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $requestId <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare('
            SELECT b.*, c.club_name, c.adviser AS club_adviser, e.title AS event_title, e.event_date
            FROM club_budget_requests b
            INNER JOIN clubs c ON c.id = b.club_id
            LEFT JOIN club_events e ON e.id = b.event_id
            WHERE b.id = ?
            LIMIT 1
        ');
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $itemStmt = $pdo->prepare('SELECT * FROM club_budget_items WHERE budget_request_id = ? ORDER BY id ASC');
        $itemStmt->execute([$requestId]);
        $row['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $usersMap = cocurricularFetchUsersMap(array_filter([
            $row['submitted_by'] ?? 0,
            $row['adviser_reviewed_by'] ?? 0,
            $row['osa_reviewed_by'] ?? 0,
            $row['liquidated_by'] ?? 0,
        ]));
        $row['submitted_by_name'] = $usersMap[(int) $row['submitted_by']]['full_name'] ?? ('User #' . $row['submitted_by']);
        $row['osa_reviewed_by_name'] = !empty($row['osa_reviewed_by']) ? ($usersMap[(int) $row['osa_reviewed_by']]['full_name'] ?? '') : '';
        return $row;
    } catch (Throwable $e) {
        error_log('cocurricularGetBudgetRequestById error: ' . $e->getMessage());
        return null;
    }
}

function cocurricularFetchBudgetRequests(array $filters = [], ?int $facultyUserId = null): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $where = [];
    $params = [];
    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }
    $clubId = (int) ($filters['club_id'] ?? 0);
    if ($clubId > 0) {
        $where[] = 'b.club_id = ?';
        $params[] = $clubId;
    }
    $status = trim((string) ($filters['status'] ?? ''));
    if ($status !== '' && in_array($status, ['Draft', 'Submitted', 'Adviser_Approved', 'OSA_Approved', 'Rejected', 'Liquidated'], true)) {
        $where[] = 'b.status = ?';
        $params[] = $status;
    }
    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
        $where[] = '(b.title LIKE ? OR b.purpose LIKE ? OR c.club_name LIKE ? OR e.title LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like);
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    try {
        $stmt = $pdo->prepare("
            SELECT b.*, c.club_name, e.title AS event_title,
                   (SELECT COUNT(*) FROM club_budget_items i WHERE i.budget_request_id = b.id) AS item_count
            FROM club_budget_requests b
            INNER JOIN clubs c ON c.id = b.club_id
            LEFT JOIN club_events e ON e.id = b.event_id
            {$whereSql}
            ORDER BY FIELD(b.status, 'Adviser_Approved', 'Submitted', 'Draft', 'OSA_Approved', 'Liquidated', 'Rejected'), b.created_at DESC
            LIMIT 250
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return [];
        }

        // Batch-fetch line items and submitter names
        $reqIds = array_map('intval', array_column($rows, 'id'));
        $ph = implode(',', array_fill(0, count($reqIds), '?'));
        $itStmt = $pdo->prepare("SELECT * FROM club_budget_items WHERE budget_request_id IN ($ph) ORDER BY id ASC");
        $itStmt->execute($reqIds);
        $itemsByReq = [];
        foreach ($itStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $itemsByReq[(int) $it['budget_request_id']][] = $it;
        }

        $usersMap = cocurricularFetchUsersMap(array_merge(
            array_column($rows, 'submitted_by'),
            array_filter(array_column($rows, 'osa_reviewed_by'))
        ));

        foreach ($rows as &$r) {
            $r['items'] = $itemsByReq[(int) $r['id']] ?? [];
            $r['submitted_by_name'] = $usersMap[(int) $r['submitted_by']]['full_name'] ?? ('User #' . $r['submitted_by']);
            $r['osa_reviewed_by_name'] = !empty($r['osa_reviewed_by']) ? ($usersMap[(int) $r['osa_reviewed_by']]['full_name'] ?? '') : '';
        }
        unset($r);
        return $rows;
    } catch (Throwable $e) {
        error_log('cocurricularFetchBudgetRequests error: ' . $e->getMessage());
        return [];
    }
}

function cocurricularGetBudgetSummary(?int $facultyUserId = null, int $clubId = 0): array
{
    $rows = cocurricularFetchBudgetRequests($clubId > 0 ? ['club_id' => $clubId] : [], $facultyUserId);
    $pendingCount = 0;
    $requestedTotal = 0.0;
    $approvedTotal = 0.0;
    $liquidatedTotal = 0.0;
    foreach ($rows as $r) {
        $st = (string) $r['status'];
        $requestedTotal += (float) $r['requested_amount'];
        if (in_array($st, ['Draft', 'Submitted', 'Adviser_Approved'], true)) {
            $pendingCount++;
        }
        if (in_array($st, ['OSA_Approved', 'Liquidated'], true)) {
            $approvedTotal += (float) ($r['approved_amount'] ?? $r['requested_amount']);
        }
        if ($st === 'Liquidated') {
            $liquidatedTotal += (float) ($r['actual_spent'] ?? 0.0);
        }
    }
    return [
        'total_count'      => count($rows),
        'pending_count'    => $pendingCount,
        'requested_total'  => round($requestedTotal, 2),
        'approved_total'   => round($approvedTotal, 2),
        'liquidated_total' => round($liquidatedTotal, 2),
    ];
}

function cocurricularCreateBudgetRequest(array $input, int $actorUserId, bool $isOsaAdmin, bool $isOsaStaff = false): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    $clubId = (int) ($input['club_id'] ?? 0);
    $eventId = (int) ($input['event_id'] ?? 0);
    $title = trim((string) ($input['title'] ?? ''));
    $purpose = trim((string) ($input['purpose'] ?? ''));
    $neededDate = trim((string) ($input['needed_date'] ?? ''));
    $saveAsDraft = !empty($input['save_as_draft']);

    if ($clubId <= 0 || (!$isOsaStaff && !cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin))) {
        return ['success' => false, 'message' => 'Unauthorized: You can only create budget requests for your assigned club.'];
    }
    if ($title === '' || mb_strlen($title) < 3) {
        return ['success' => false, 'message' => 'Please enter a budget request title (at least 3 characters).'];
    }
    if ($purpose === '' || mb_strlen($purpose) < 10) {
        return ['success' => false, 'message' => 'Please describe the purpose and justification (at least 10 characters).'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $neededDate)) {
        return ['success' => false, 'message' => 'Please enter a valid target date needed.'];
    }
    if ($eventId > 0) {
        $ev = cocurricularGetEventById($eventId);
        if (!$ev || (int) $ev['club_id'] !== $clubId) {
            return ['success' => false, 'message' => 'Linked event does not belong to the selected club.'];
        }
    }

    // Parse itemized rows
    $names = (array) ($input['item_name'] ?? []);
    $qtys = (array) ($input['item_qty'] ?? []);
    $costs = (array) ($input['item_cost'] ?? []);
    $cleanItems = [];
    $totalRequested = 0.0;

    for ($i = 0; $i < count($names); $i++) {
        $iname = trim((string) ($names[$i] ?? ''));
        $iqty = max(1, (int) ($qtys[$i] ?? 1));
        $icost = round(max(0.0, (float) ($costs[$i] ?? 0)), 2);
        if ($iname === '' || $icost <= 0) {
            continue;
        }
        $sub = round($iqty * $icost, 2);
        $totalRequested += $sub;
        $cleanItems[] = [
            'item_name' => mb_substr($iname, 0, 191),
            'quantity'  => $iqty,
            'unit_cost' => $icost,
            'subtotal'  => $sub,
        ];
    }

    if (empty($cleanItems) || $totalRequested <= 0) {
        return ['success' => false, 'message' => 'Please add at least one valid line item with a positive unit cost.'];
    }

    // Faculty adviser submissions go directly to Adviser_Approved (awaiting OSA) unless saved as Draft
    $status = $saveAsDraft ? 'Draft' : ($isOsaAdmin ? 'OSA_Approved' : 'Adviser_Approved');
    $approvedAmt = $isOsaAdmin && !$saveAsDraft ? $totalRequested : null;

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            INSERT INTO club_budget_requests (
                club_id, event_id, title, purpose, requested_amount, approved_amount,
                needed_date, status, submitted_by,
                adviser_reviewed_by, adviser_reviewed_at,
                osa_reviewed_by, osa_reviewed_at,
                created_at, updated_at
            ) VALUES (
                :club_id, :event_id, :title, :purpose, :req_amt, :app_amt,
                :needed_date, :status, :sub_by,
                :adv_by, " . (!$saveAsDraft ? 'NOW()' : 'NULL') . ",
                :osa_by, " . ($isOsaAdmin && !$saveAsDraft ? 'NOW()' : 'NULL') . ",
                NOW(), NOW()
            )
        ");
        $stmt->execute([
            ':club_id'     => $clubId,
            ':event_id'    => $eventId > 0 ? $eventId : null,
            ':title'       => mb_substr($title, 0, 191),
            ':purpose'     => $purpose,
            ':req_amt'     => round($totalRequested, 2),
            ':app_amt'     => $approvedAmt,
            ':needed_date' => $neededDate,
            ':status'      => $status,
            ':sub_by'      => $actorUserId,
            ':adv_by'      => !$saveAsDraft ? $actorUserId : null,
            ':osa_by'      => ($isOsaAdmin && !$saveAsDraft) ? $actorUserId : null,
        ]);
        $reqId = (int) $pdo->lastInsertId();

        $itemIns = $pdo->prepare('
            INSERT INTO club_budget_items (budget_request_id, item_name, quantity, unit_cost, subtotal)
            VALUES (?, ?, ?, ?, ?)
        ');
        foreach ($cleanItems as $ci) {
            $itemIns->execute([$reqId, $ci['item_name'], $ci['quantity'], $ci['unit_cost'], $ci['subtotal']]);
        }

        $pdo->commit();

        cocurricularRecordActivityLog([
            'club_id'       => $clubId,
            'event_id'      => $eventId > 0 ? $eventId : null,
            'actor_user_id' => $actorUserId,
            'action_type'   => $status === 'OSA_Approved' ? 'budget_approved' : 'budget_submitted',
            'title'         => 'Budget Request: ' . $title,
            'summary'       => 'Requested PHP ' . number_format($totalRequested, 2) . ' (' . count($cleanItems) . ' item(s), Status: ' . $status . ').',
        ]);

        return [
            'success'    => true,
            'message'    => $saveAsDraft
                ? 'Budget request saved as Draft.'
                : ($isOsaAdmin ? 'Budget request recorded and approved by Administrator.' : 'Budget request endorsed and submitted for Administrator approval.'),
            'request_id' => $reqId,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cocurricularCreateBudgetRequest error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to save budget request.'];
    }
}

function cocurricularReviewBudgetRequest(
    int $requestId,
    string $action,
    int $actorUserId,
    bool $isOsaAdmin,
    ?float $approvedAmount = null,
    string $remarks = ''
): array {
    $pdo = cocurricularDb();
    if (!$pdo || $requestId <= 0) {
        return ['success' => false, 'message' => 'Invalid budget request.'];
    }

    $req = cocurricularGetBudgetRequestById($requestId);
    if (!$req) {
        return ['success' => false, 'message' => 'Budget request not found.'];
    }
    $clubId = (int) $req['club_id'];
    $currStatus = (string) $req['status'];

    if ($action === 'adviser_endorse') {
        if (!cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
            return ['success' => false, 'message' => 'Unauthorized.'];
        }
        if (!in_array($currStatus, ['Draft', 'Submitted'], true)) {
            return ['success' => false, 'message' => 'Only Draft or Submitted requests can be endorsed.'];
        }
        $pdo->prepare("UPDATE club_budget_requests SET status = 'Adviser_Approved', adviser_reviewed_by = ?, adviser_reviewed_at = NOW(), remarks = COALESCE(?, remarks), updated_at = NOW() WHERE id = ?")
            ->execute([$actorUserId, trim($remarks) !== '' ? trim($remarks) : null, $requestId]);
        return ['success' => true, 'message' => 'Budget request endorsed and forwarded to the Administrator.'];
    }

    if (in_array($action, ['osa_approve', 'osa_reject'], true)) {
        if (!$isOsaAdmin) {
            return ['success' => false, 'message' => 'Unauthorized: Only the Administrator can approve or reject budget requests.'];
        }
        if (!in_array($currStatus, ['Submitted', 'Adviser_Approved', 'Draft'], true)) {
            return ['success' => false, 'message' => 'This budget request has already been processed.'];
        }
        $newStatus = $action === 'osa_approve' ? 'OSA_Approved' : 'Rejected';
        $finalAmt = null;
        if ($newStatus === 'OSA_Approved') {
            $finalAmt = ($approvedAmount !== null && $approvedAmount > 0)
                ? round($approvedAmount, 2)
                : (float) $req['requested_amount'];
        }
        $pdo->prepare("
            UPDATE club_budget_requests
            SET status = ?, approved_amount = ?, osa_reviewed_by = ?, osa_reviewed_at = NOW(), remarks = ?, updated_at = NOW()
            WHERE id = ?
        ")->execute([$newStatus, $finalAmt, $actorUserId, trim($remarks) !== '' ? trim($remarks) : null, $requestId]);

        cocurricularRecordActivityLog([
            'club_id'       => $clubId,
            'event_id'      => !empty($req['event_id']) ? (int) $req['event_id'] : null,
            'actor_user_id' => $actorUserId,
            'action_type'   => $newStatus === 'OSA_Approved' ? 'budget_approved' : 'budget_rejected',
            'title'         => ($newStatus === 'OSA_Approved' ? 'Budget Approved: ' : 'Budget Rejected: ') . (string) $req['title'],
            'summary'       => $newStatus === 'OSA_Approved'
                ? 'Administrator approved PHP ' . number_format((float) $finalAmt, 2) . ' (Requested: PHP ' . number_format((float) $req['requested_amount'], 2) . ').'
                : 'Administrator rejected budget request "' . (string) $req['title'] . '".',
            'remarks'       => trim($remarks) !== '' ? trim($remarks) : null,
        ]);

        if (function_exists('cocurricularNotifyBudgetReviewed')) {
            try {
                cocurricularNotifyBudgetReviewed($requestId);
            } catch (Throwable $e) {
                error_log('cocurricularNotifyBudgetReviewed error: ' . $e->getMessage());
            }
        }

        return [
            'success' => true,
            'message' => $newStatus === 'OSA_Approved'
                ? 'Budget request approved for PHP ' . number_format((float) $finalAmt, 2) . '.'
                : 'Budget request rejected.',
        ];
    }

    return ['success' => false, 'message' => 'Unknown review action.'];
}

function cocurricularLiquidateBudgetRequest(
    int $requestId,
    float $actualSpent,
    string $receiptPath,
    string $remarks,
    int $actorUserId,
    bool $isOsaAdmin
): array {
    $pdo = cocurricularDb();
    if (!$pdo || $requestId <= 0) {
        return ['success' => false, 'message' => 'Invalid budget request.'];
    }
    $req = cocurricularGetBudgetRequestById($requestId);
    if (!$req) {
        return ['success' => false, 'message' => 'Budget request not found.'];
    }
    if (!cocurricularCanManageClubElections((int) $req['club_id'], $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized.'];
    }
    if ((string) $req['status'] !== 'OSA_Approved') {
        return ['success' => false, 'message' => 'Only Administrator-approved budget requests can be liquidated.'];
    }
    if ($actualSpent < 0) {
        return ['success' => false, 'message' => 'Actual spent amount must be 0 or greater.'];
    }

    try {
        $pdo->prepare("
            UPDATE club_budget_requests
            SET status = 'Liquidated',
                actual_spent = ?,
                receipt_path = COALESCE(NULLIF(?, ''), receipt_path),
                liquidated_by = ?,
                liquidated_at = NOW(),
                remarks = CASE WHEN ? <> '' THEN ? ELSE remarks END,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([
            round($actualSpent, 2),
            trim($receiptPath),
            $actorUserId,
            trim($remarks),
            trim($remarks),
            $requestId,
        ]);

        cocurricularRecordActivityLog([
            'club_id'       => (int) $req['club_id'],
            'event_id'      => !empty($req['event_id']) ? (int) $req['event_id'] : null,
            'actor_user_id' => $actorUserId,
            'action_type'   => 'budget_liquidated',
            'title'         => 'Budget Liquidated: ' . (string) $req['title'],
            'summary'       => 'Actual expenses liquidated: PHP ' . number_format($actualSpent, 2) . ' out of PHP ' . number_format((float) ($req['approved_amount'] ?? $req['requested_amount']), 2) . ' approved.',
            'remarks'       => trim($remarks) !== '' ? trim($remarks) : null,
        ]);

        return ['success' => true, 'message' => 'Budget liquidation recorded successfully!'];
    } catch (Throwable $e) {
        error_log('cocurricularLiquidateBudgetRequest error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to record liquidation.'];
    }
}

function cocurricularDeleteBudgetRequest(int $requestId, int $actorUserId, bool $isOsaAdmin, bool $isOsaStaff = false): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $requestId <= 0) {
        return ['success' => false, 'message' => 'Invalid budget request.'];
    }
    $req = cocurricularGetBudgetRequestById($requestId);
    if (!$req) {
        return ['success' => false, 'message' => 'Budget request not found.'];
    }
    if (!$isOsaAdmin) {
        if (!$isOsaStaff && !cocurricularIsFacultyAdviserOfClub($actorUserId, (int) $req['club_id'])) {
            return ['success' => false, 'message' => 'Unauthorized.'];
        }
        if (in_array((string) $req['status'], ['OSA_Approved', 'Liquidated'], true)) {
            return ['success' => false, 'message' => 'Approved or liquidated budget records can only be deleted by the Administrator.'];
        }
    }
    try {
        $pdo->prepare('DELETE FROM club_budget_requests WHERE id = ?')->execute([$requestId]);
        $recPath = ltrim(str_replace('\\', '/', trim((string) ($req['receipt_path'] ?? ''))), '/');
        if ($recPath !== '' && str_starts_with($recPath, 'cocurricular_budgets/')) {
            $uploadsRoot = realpath(ROOT_PATH . '/storage/uploads');
            $filePath = realpath(ROOT_PATH . '/storage/uploads/' . $recPath);
            if ($uploadsRoot && $filePath && is_file($filePath)
                && strncmp($filePath, $uploadsRoot . DIRECTORY_SEPARATOR, strlen($uploadsRoot . DIRECTORY_SEPARATOR)) === 0) {
                @unlink($filePath);
            }
        }
        return ['success' => true, 'message' => 'Budget request deleted.'];
    } catch (Throwable $e) {
        error_log('cocurricularDeleteBudgetRequest error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to delete budget request.'];
    }
}

/* ============================================================================
 * TASK E: INTER-CLUB COMMUNICATION — THREADS, RECIPIENTS & READ RECEIPTS
 * ============================================================================ */

function cocurricularFetchInterclubThreads(array $filters = [], ?int $facultyUserId = null, array $facultyClubIds = []): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }

    $where = [];
    $params = [];

    if ($facultyUserId !== null && $facultyUserId > 0) {
        if (empty($facultyClubIds)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($facultyClubIds), '?'));
        $where[] = "(t.sender_club_id IN ($ph) OR t.is_broadcast = 1 OR EXISTS (SELECT 1 FROM interclub_recipients r WHERE r.thread_id = t.id AND r.target_club_id IN ($ph)))";
        $params = array_merge($params, $facultyClubIds, $facultyClubIds);
    }

    $folder = trim((string) ($filters['folder'] ?? 'all'));
    if ($facultyUserId !== null && !empty($facultyClubIds)) {
        $ph = implode(',', array_fill(0, count($facultyClubIds), '?'));
        if ($folder === 'sent') {
            $where[] = "t.sender_club_id IN ($ph)";
            $params = array_merge($params, $facultyClubIds);
        } elseif ($folder === 'inbox') {
            $where[] = "(t.is_broadcast = 1 OR EXISTS (SELECT 1 FROM interclub_recipients r2 WHERE r2.thread_id = t.id AND r2.target_club_id IN ($ph)))";
            $params = array_merge($params, $facultyClubIds);
        }
    }

    $type = trim((string) ($filters['thread_type'] ?? ''));
    if ($type !== '' && in_array($type, ['Collaboration', 'Joint Event', 'Inquiry', 'Official Notice'], true)) {
        $where[] = 't.thread_type = ?';
        $params[] = $type;
    }

    $status = trim((string) ($filters['status'] ?? ''));
    if ($status !== '' && in_array($status, ['Open', 'Closed'], true)) {
        $where[] = 't.status = ?';
        $params[] = $status;
    }

    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
        $where[] = '(t.subject LIKE ? OR sc.club_name LIKE ? OR EXISTS (SELECT 1 FROM interclub_messages m WHERE m.thread_id = t.id AND m.message LIKE ?))';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like);
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    try {
        $stmt = $pdo->prepare("
            SELECT t.*,
                   sc.club_name AS sender_club_name,
                   (SELECT COUNT(*) FROM interclub_messages m WHERE m.thread_id = t.id) AS message_count,
                   (SELECT MAX(m.sent_at) FROM interclub_messages m WHERE m.thread_id = t.id) AS last_message_at
            FROM interclub_threads t
            LEFT JOIN clubs sc ON sc.id = t.sender_club_id
            {$whereSql}
            ORDER BY COALESCE(last_message_at, t.updated_at) DESC, t.id DESC
            LIMIT 150
        ");
        $stmt->execute($params);
        $threads = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($threads)) {
            return [];
        }

        $tIds = array_map('intval', array_column($threads, 'id'));
        $ph = implode(',', array_fill(0, count($tIds), '?'));
        $recStmt = $pdo->prepare("
            SELECT r.*, c.club_name
            FROM interclub_recipients r
            INNER JOIN clubs c ON c.id = r.target_club_id
            WHERE r.thread_id IN ($ph)
            ORDER BY c.club_name ASC
        ");
        $recStmt->execute($tIds);
        $recsByThread = [];
        foreach ($recStmt->fetchAll(PDO::FETCH_ASSOC) as $rec) {
            $recsByThread[(int) $rec['thread_id']][] = $rec;
        }

        $usersMap = cocurricularFetchUsersMap(array_column($threads, 'sender_user_id'));
        foreach ($threads as &$th) {
            $tid = (int) $th['id'];
            $th['recipients'] = $recsByThread[$tid] ?? [];
            $th['sender_user_name'] = $usersMap[(int) $th['sender_user_id']]['full_name'] ?? ('User #' . $th['sender_user_id']);
            $th['has_unread'] = false;
            if (!empty($facultyClubIds)) {
                foreach ($th['recipients'] as $rec) {
                    if (in_array((int) $rec['target_club_id'], $facultyClubIds, true) && empty($rec['is_read'])) {
                        $th['has_unread'] = true;
                        break;
                    }
                }
            }
        }
        unset($th);
        return $threads;
    } catch (Throwable $e) {
        error_log('cocurricularFetchInterclubThreads error: ' . $e->getMessage());
        return [];
    }
}

function cocurricularGetInterclubThreadDetails(int $threadId, array $viewerClubIds = [], bool $markRead = false): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $threadId <= 0) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('
            SELECT t.*, sc.club_name AS sender_club_name
            FROM interclub_threads t
            LEFT JOIN clubs sc ON sc.id = t.sender_club_id
            WHERE t.id = ?
            LIMIT 1
        ');
        $stmt->execute([$threadId]);
        $thread = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$thread) {
            return null;
        }

        if ($markRead && !empty($viewerClubIds)) {
            $ph = implode(',', array_fill(0, count($viewerClubIds), '?'));
            $upd = $pdo->prepare("UPDATE interclub_recipients SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE thread_id = ? AND target_club_id IN ($ph)");
            $upd->execute(array_merge([$threadId], $viewerClubIds));
        }

        $recStmt = $pdo->prepare('
            SELECT r.*, c.club_name
            FROM interclub_recipients r
            INNER JOIN clubs c ON c.id = r.target_club_id
            WHERE r.thread_id = ?
            ORDER BY c.club_name ASC
        ');
        $recStmt->execute([$threadId]);
        $recipients = $recStmt->fetchAll(PDO::FETCH_ASSOC);

        $msgStmt = $pdo->prepare('
            SELECT m.*, c.club_name AS sender_club_name
            FROM interclub_messages m
            LEFT JOIN clubs c ON c.id = m.sender_club_id
            WHERE m.thread_id = ?
            ORDER BY m.sent_at ASC, m.id ASC
        ');
        $msgStmt->execute([$threadId]);
        $messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

        $userIds = array_merge([$thread['sender_user_id']], array_column($messages, 'sender_user_id'));
        $usersMap = cocurricularFetchUsersMap($userIds);

        $thread['sender_user_name'] = $usersMap[(int) $thread['sender_user_id']]['full_name'] ?? ('User #' . $thread['sender_user_id']);
        foreach ($messages as &$m) {
            $m['sender_user_name'] = $usersMap[(int) $m['sender_user_id']]['full_name'] ?? ('User #' . $m['sender_user_id']);
        }
        unset($m);

        return [
            'thread'     => $thread,
            'recipients' => $recipients,
            'messages'   => $messages,
        ];
    } catch (Throwable $e) {
        error_log('cocurricularGetInterclubThreadDetails error: ' . $e->getMessage());
        return null;
    }
}

function cocurricularCanAccessInterclubThread(array $threadDetails, int $userId, bool $isOsaAdmin, array $facultyClubIds): bool
{
    if ($isOsaAdmin) {
        return true;
    }
    $th = $threadDetails['thread'] ?? [];
    if (!empty($th['is_broadcast']) && !empty($facultyClubIds)) {
        return true;
    }
    if (!empty($th['sender_club_id']) && in_array((int) $th['sender_club_id'], $facultyClubIds, true)) {
        return true;
    }
    foreach ((array) ($threadDetails['recipients'] ?? []) as $rec) {
        if (in_array((int) $rec['target_club_id'], $facultyClubIds, true)) {
            return true;
        }
    }
    return false;
}

function cocurricularCreateInterclubThread(array $input, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }

    $senderClubId = (int) ($input['sender_club_id'] ?? 0);
    $subject = trim((string) ($input['subject'] ?? ''));
    $threadType = trim((string) ($input['thread_type'] ?? 'Collaboration'));
    $message = trim((string) ($input['message'] ?? ''));
    $attachmentPath = trim((string) ($input['attachment_path'] ?? ''));
    $isBroadcast = $isOsaAdmin && !empty($input['is_broadcast']);
    $targetClubIds = array_values(array_unique(array_filter(array_map('intval', (array) ($input['target_club_ids'] ?? [])), static fn (int $id): bool => $id > 0)));

    if (!in_array($threadType, ['Collaboration', 'Joint Event', 'Inquiry', 'Official Notice'], true)) {
        $threadType = 'Collaboration';
    }
    if (!$isOsaAdmin) {
        if ($senderClubId <= 0 || !cocurricularIsFacultyAdviserOfClub($actorUserId, $senderClubId)) {
            return ['success' => false, 'message' => 'Unauthorized: Please send from your assigned club.'];
        }
    } elseif ($senderClubId > 0 && !cocurricularGetClubById($senderClubId)) {
        return ['success' => false, 'message' => 'Invalid sender club.'];
    }

    if ($subject === '' || mb_strlen($subject) < 3) {
        return ['success' => false, 'message' => 'Please enter a subject (at least 3 characters).'];
    }
    if ($message === '' || mb_strlen($message) < 5) {
        return ['success' => false, 'message' => 'Please enter a message body (at least 5 characters).'];
    }

    if ($isBroadcast) {
        $allActive = cocurricularFetchClubs('', 'Active');
        $targetClubIds = array_map(static fn (array $c): int => (int) $c['id'], $allActive);
    } else {
        // Exclude sender club from target list
        $targetClubIds = array_values(array_filter($targetClubIds, static fn (int $id): bool => $id !== $senderClubId));
    }

    if (empty($targetClubIds)) {
        return ['success' => false, 'message' => 'Please select at least one recipient club.'];
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('
            INSERT INTO interclub_threads (subject, sender_club_id, sender_user_id, thread_type, is_broadcast, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, "Open", NOW(), NOW())
        ');
        $stmt->execute([
            mb_substr($subject, 0, 191),
            $senderClubId > 0 ? $senderClubId : null,
            $actorUserId,
            $threadType,
            $isBroadcast ? 1 : 0,
        ]);
        $threadId = (int) $pdo->lastInsertId();

        $recIns = $pdo->prepare('INSERT IGNORE INTO interclub_recipients (thread_id, target_club_id, is_read) VALUES (?, ?, 0)');
        foreach ($targetClubIds as $tcid) {
            $recIns->execute([$threadId, $tcid]);
        }

        $msgIns = $pdo->prepare('
            INSERT INTO interclub_messages (thread_id, sender_club_id, sender_user_id, message, attachment_path, sent_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ');
        $msgIns->execute([
            $threadId,
            $senderClubId > 0 ? $senderClubId : null,
            $actorUserId,
            $message,
            $attachmentPath !== '' ? mb_substr($attachmentPath, 0, 255) : null,
        ]);

        $pdo->commit();

        cocurricularRecordActivityLog([
            'club_id'       => $senderClubId > 0 ? $senderClubId : null,
            'actor_user_id' => $actorUserId,
            'action_type'   => 'interclub_sent',
            'title'         => "Inter-club {$threadType}: {$subject}",
            'summary'       => 'Sent to ' . count($targetClubIds) . ' club(s)' . ($isBroadcast ? ' (Administrator Campus Broadcast).' : '.'),
        ]);

        if (function_exists('cocurricularNotifyInterclubMessage')) {
            try {
                cocurricularNotifyInterclubMessage($threadId, $actorUserId);
            } catch (Throwable $e) {
                error_log('cocurricularNotifyInterclubMessage error: ' . $e->getMessage());
            }
        }

        return [
            'success'   => true,
            'message'   => 'Inter-club message sent to ' . count($targetClubIds) . ' club(s).',
            'thread_id' => $threadId,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cocurricularCreateInterclubThread error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to send inter-club message.'];
    }
}

function cocurricularReplyInterclubThread(
    int $threadId,
    int $senderClubId,
    string $message,
    string $attachmentPath,
    int $actorUserId,
    bool $isOsaAdmin,
    array $facultyClubIds
): array {
    $pdo = cocurricularDb();
    if (!$pdo || $threadId <= 0) {
        return ['success' => false, 'message' => 'Invalid conversation thread.'];
    }

    $details = cocurricularGetInterclubThreadDetails($threadId);
    if (!$details || !cocurricularCanAccessInterclubThread($details, $actorUserId, $isOsaAdmin, $facultyClubIds)) {
        return ['success' => false, 'message' => 'Unauthorized: You do not have access to this thread.'];
    }
    if ((string) $details['thread']['status'] !== 'Open') {
        return ['success' => false, 'message' => 'This conversation thread is closed. Reopen it to reply.'];
    }
    $cleanMsg = trim($message);
    if ($cleanMsg === '') {
        return ['success' => false, 'message' => 'Reply message cannot be empty.'];
    }
    if (!$isOsaAdmin) {
        if ($senderClubId <= 0 || !in_array($senderClubId, $facultyClubIds, true)) {
            $senderClubId = (int) ($facultyClubIds[0] ?? 0);
        }
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare('
            INSERT INTO interclub_messages (thread_id, sender_club_id, sender_user_id, message, attachment_path, sent_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ')->execute([
            $threadId,
            $senderClubId > 0 ? $senderClubId : null,
            $actorUserId,
            $cleanMsg,
            trim($attachmentPath) !== '' ? mb_substr(trim($attachmentPath), 0, 255) : null,
        ]);

        // Mark other recipient clubs as unread on new reply
        if ($senderClubId > 0) {
            $pdo->prepare('UPDATE interclub_recipients SET is_read = 0 WHERE thread_id = ? AND target_club_id <> ?')
                ->execute([$threadId, $senderClubId]);
        } else {
            $pdo->prepare('UPDATE interclub_recipients SET is_read = 0 WHERE thread_id = ?')
                ->execute([$threadId]);
        }
        $pdo->prepare('UPDATE interclub_threads SET updated_at = NOW() WHERE id = ?')->execute([$threadId]);
        $pdo->commit();

        if (function_exists('cocurricularNotifyInterclubMessage')) {
            try {
                cocurricularNotifyInterclubMessage($threadId, $actorUserId);
            } catch (Throwable $e) {
                error_log('cocurricularNotifyInterclubMessage reply error: ' . $e->getMessage());
            }
        }

        return ['success' => true, 'message' => 'Reply posted.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('cocurricularReplyInterclubThread error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to post reply.'];
    }
}

function cocurricularSetInterclubThreadStatus(int $threadId, string $newStatus, int $actorUserId, bool $isOsaAdmin, array $facultyClubIds): array
{
    $pdo = cocurricularDb();
    if (!$pdo || !in_array($newStatus, ['Open', 'Closed'], true)) {
        return ['success' => false, 'message' => 'Invalid status.'];
    }
    $details = cocurricularGetInterclubThreadDetails($threadId);
    if (!$details || !cocurricularCanAccessInterclubThread($details, $actorUserId, $isOsaAdmin, $facultyClubIds)) {
        return ['success' => false, 'message' => 'Unauthorized.'];
    }
    if (!$isOsaAdmin && (int) $details['thread']['sender_user_id'] !== $actorUserId) {
        return ['success' => false, 'message' => 'Only the thread starter or an Administrator can close/reopen this conversation.'];
    }
    $pdo->prepare('UPDATE interclub_threads SET status = ?, updated_at = NOW() WHERE id = ?')->execute([$newStatus, $threadId]);
    return ['success' => true, 'message' => 'Thread marked as ' . $newStatus . '.'];
}

/* ============================================================================
 * TASK F: VOLUNTEER HOUR TRACKING — OPPORTUNITIES, LOGS, VERIFICATION & LEADERBOARD
 * ============================================================================ */

function cocurricularFetchVolunteerOpportunities(array $filters = [], ?int $facultyUserId = null, ?int $studentUserId = null): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }
    $where = [];
    $params = [];
    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }
    if ($studentUserId !== null && $studentUserId > 0) {
        $where[] = "EXISTS (SELECT 1 FROM club_membership_applications m WHERE m.club_id = o.club_id AND m.user_id = ? AND m.status = 'Approved')";
        $params[] = $studentUserId;
    }
    $clubId = (int) ($filters['club_id'] ?? 0);
    if ($clubId > 0) {
        $where[] = 'o.club_id = ?';
        $params[] = $clubId;
    }
    $status = trim((string) ($filters['status'] ?? ''));
    if ($status !== '' && in_array($status, ['Open', 'Closed'], true)) {
        $where[] = 'o.status = ?';
        $params[] = $status;
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    try {
        $stmt = $pdo->prepare("
            SELECT o.*, c.club_name, e.title AS event_title,
                   (SELECT COUNT(*) FROM volunteer_hour_logs l WHERE l.opportunity_id = o.id AND l.status = 'Verified') AS verified_logs_count
            FROM volunteer_opportunities o
            INNER JOIN clubs c ON c.id = o.club_id
            LEFT JOIN club_events e ON e.id = o.event_id
            {$whereSql}
            ORDER BY FIELD(o.status, 'Open', 'Closed'), o.service_date DESC, o.id DESC
            LIMIT 100
        ");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('cocurricularFetchVolunteerOpportunities error: ' . $e->getMessage());
        return [];
    }
}

function cocurricularCreateVolunteerOpportunity(array $input, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }
    $clubId = (int) ($input['club_id'] ?? 0);
    $eventId = (int) ($input['event_id'] ?? 0);
    $title = trim((string) ($input['title'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $serviceDate = trim((string) ($input['service_date'] ?? ''));
    $location = trim((string) ($input['location'] ?? ''));
    $maxHours = round(max(0.5, min(100.0, (float) ($input['max_hours'] ?? 4))), 2);

    if ($clubId <= 0 || !cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You can only create volunteer drives for your assigned club.'];
    }
    if ($title === '' || mb_strlen($title) < 3) {
        return ['success' => false, 'message' => 'Please enter a volunteer opportunity title.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $serviceDate)) {
        return ['success' => false, 'message' => 'Please provide a valid service date.'];
    }

    try {
        $stmt = $pdo->prepare('
            INSERT INTO volunteer_opportunities (club_id, event_id, title, description, service_date, location, max_hours, status, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, "Open", ?, NOW(), NOW())
        ');
        $stmt->execute([
            $clubId,
            $eventId > 0 ? $eventId : null,
            mb_substr($title, 0, 191),
            $description !== '' ? $description : null,
            $serviceDate,
            $location !== '' ? mb_substr($location, 0, 191) : null,
            $maxHours,
            $actorUserId,
        ]);
        return [
            'success'        => true,
            'message'        => 'Volunteer opportunity "' . $title . '" published.',
            'opportunity_id' => (int) $pdo->lastInsertId(),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularCreateVolunteerOpportunity error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to create volunteer opportunity.'];
    }
}

function cocurricularGetVolunteerLogById(int $logId): ?array
{
    $pdo = cocurricularDb();
    if (!$pdo || $logId <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare('
            SELECT l.*, c.club_name, o.title AS opportunity_title
            FROM volunteer_hour_logs l
            INNER JOIN clubs c ON c.id = l.club_id
            LEFT JOIN volunteer_opportunities o ON o.id = l.opportunity_id
            WHERE l.id = ?
            LIMIT 1
        ');
        $stmt->execute([$logId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        error_log('cocurricularGetVolunteerLogById error: ' . $e->getMessage());
        return null;
    }
}

function cocurricularFetchVolunteerLogs(array $filters = [], ?int $facultyUserId = null, ?int $studentUserId = null): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }
    $where = [];
    $params = [];
    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }
    if ($studentUserId !== null && $studentUserId > 0) {
        $where[] = 'l.user_id = ?';
        $params[] = $studentUserId;
    }
    $clubId = (int) ($filters['club_id'] ?? 0);
    if ($clubId > 0) {
        $where[] = 'l.club_id = ?';
        $params[] = $clubId;
    }
    $status = trim((string) ($filters['status'] ?? ''));
    if ($status !== '' && in_array($status, ['Pending', 'Verified', 'Rejected'], true)) {
        $where[] = 'l.status = ?';
        $params[] = $status;
    }
    $search = trim((string) ($filters['search'] ?? ''));
    if ($search !== '') {
        $where[] = '(l.activity_title LIKE ? OR l.proof_notes LIKE ? OR c.club_name LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like);
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    try {
        $stmt = $pdo->prepare("
            SELECT l.*, c.club_name, o.title AS opportunity_title
            FROM volunteer_hour_logs l
            INNER JOIN clubs c ON c.id = l.club_id
            LEFT JOIN volunteer_opportunities o ON o.id = l.opportunity_id
            {$whereSql}
            ORDER BY FIELD(l.status, 'Pending', 'Verified', 'Rejected'), l.service_date DESC, l.id DESC
            LIMIT 300
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return [];
        }

        $usersMap = cocurricularFetchUsersMap(array_merge(
            array_column($rows, 'user_id'),
            array_filter(array_column($rows, 'verified_by'))
        ));
        foreach ($rows as &$r) {
            $u = $usersMap[(int) $r['user_id']] ?? null;
            $r['student_name'] = $u['full_name'] ?? ('Student #' . $r['user_id']);
            $r['student_id'] = $u['student_id'] ?? '';
            $r['verified_by_name'] = !empty($r['verified_by']) ? ($usersMap[(int) $r['verified_by']]['full_name'] ?? '') : '';
        }
        unset($r);
        return $rows;
    } catch (Throwable $e) {
        error_log('cocurricularFetchVolunteerLogs error: ' . $e->getMessage());
        return [];
    }
}

function cocurricularSubmitVolunteerHours(array $input, int $studentUserId): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return ['success' => false, 'message' => 'Database unavailable.'];
    }
    $clubId = (int) ($input['club_id'] ?? 0);
    $oppId = (int) ($input['opportunity_id'] ?? 0);
    $activityTitle = trim((string) ($input['activity_title'] ?? ''));
    $serviceDate = trim((string) ($input['service_date'] ?? ''));
    $hours = round((float) ($input['hours_logged'] ?? 0), 2);
    $proofNotes = trim((string) ($input['proof_notes'] ?? ''));
    $proofPath = trim((string) ($input['proof_path'] ?? ''));

    if ($oppId > 0) {
        $oStmt = $pdo->prepare('SELECT * FROM volunteer_opportunities WHERE id = ? LIMIT 1');
        $oStmt->execute([$oppId]);
        $opp = $oStmt->fetch(PDO::FETCH_ASSOC);
        if (!$opp || (string) $opp['status'] !== 'Open') {
            return ['success' => false, 'message' => 'Selected volunteer opportunity is not open.'];
        }
        $clubId = (int) $opp['club_id'];
        if ($activityTitle === '') {
            $activityTitle = (string) $opp['title'];
        }
        if ($serviceDate === '') {
            $serviceDate = (string) $opp['service_date'];
        }
        if ($hours > (float) $opp['max_hours']) {
            return ['success' => false, 'message' => 'Hours logged cannot exceed the opportunity maximum (' . $opp['max_hours'] . ' hrs).'];
        }
    }

    if ($clubId <= 0 || !cocurricularHasApprovedMembershipForClub($clubId, $studentUserId)) {
        return ['success' => false, 'message' => 'Unauthorized: You must be an approved member of this club to log volunteer hours.'];
    }
    if ($activityTitle === '' || mb_strlen($activityTitle) < 3) {
        return ['success' => false, 'message' => 'Please enter the volunteer activity title.'];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $serviceDate)) {
        return ['success' => false, 'message' => 'Please enter a valid service date.'];
    }
    if ($hours <= 0 || $hours > 24) {
        return ['success' => false, 'message' => 'Hours logged must be between 0.5 and 24 hours per entry.'];
    }

    try {
        $stmt = $pdo->prepare('
            INSERT INTO volunteer_hour_logs (
                opportunity_id, club_id, user_id, activity_title, service_date,
                hours_logged, proof_notes, proof_path, status, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, "Pending", NOW(), NOW())
        ');
        $stmt->execute([
            $oppId > 0 ? $oppId : null,
            $clubId,
            $studentUserId,
            mb_substr($activityTitle, 0, 191),
            $serviceDate,
            $hours,
            $proofNotes !== '' ? $proofNotes : null,
            $proofPath !== '' ? mb_substr($proofPath, 0, 255) : null,
        ]);
        return [
            'success' => true,
            'message' => "Logged {$hours} volunteer hour(s) for verification.",
            'log_id'  => (int) $pdo->lastInsertId(),
        ];
    } catch (Throwable $e) {
        error_log('cocurricularSubmitVolunteerHours error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to submit volunteer hours.'];
    }
}

function cocurricularReviewVolunteerLog(int $logId, string $decision, string $remarks, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $logId <= 0 || !in_array($decision, ['Verified', 'Rejected'], true)) {
        return ['success' => false, 'message' => 'Invalid review request.'];
    }
    $log = cocurricularGetVolunteerLogById($logId);
    if (!$log) {
        return ['success' => false, 'message' => 'Volunteer log not found.'];
    }
    if (!cocurricularCanManageClubElections((int) $log['club_id'], $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You cannot verify volunteer hours for this club.'];
    }

    try {
        $pdo->prepare('
            UPDATE volunteer_hour_logs
            SET status = ?, verified_by = ?, verified_at = NOW(), remarks = ?, updated_at = NOW()
            WHERE id = ?
        ')->execute([$decision, $actorUserId, trim($remarks) !== '' ? trim($remarks) : null, $logId]);

        if ($decision === 'Verified') {
            cocurricularRecordActivityLog([
                'club_id'       => (int) $log['club_id'],
                'actor_user_id' => $actorUserId,
                'action_type'   => 'volunteer_verified',
                'title'         => 'Volunteer Hours Verified: ' . (string) $log['activity_title'],
                'summary'       => 'Verified ' . (float) $log['hours_logged'] . ' service hour(s) rendered on ' . (string) $log['service_date'] . '.',
            ]);
        }

        if (function_exists('cocurricularNotifyVolunteerReviewed')) {
            try {
                cocurricularNotifyVolunteerReviewed($logId);
            } catch (Throwable $e) {
                error_log('cocurricularNotifyVolunteerReviewed error: ' . $e->getMessage());
            }
        }

        return [
            'success' => true,
            'message' => $decision === 'Verified' ? 'Volunteer hours verified!' : 'Volunteer log rejected.',
        ];
    } catch (Throwable $e) {
        error_log('cocurricularReviewVolunteerLog error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to update volunteer log.'];
    }
}

/**
 * Bulk auto-credit volunteer hours to all 'Present' students of a finalized club event attendance session.
 */
function cocurricularAutoCreditEventVolunteerHours(int $eventId, float $hoursPerStudent, int $actorUserId, bool $isOsaAdmin): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $eventId <= 0) {
        return ['success' => false, 'message' => 'Please select a valid club event.'];
    }
    $ev = cocurricularGetEventById($eventId);
    if (!$ev) {
        return ['success' => false, 'message' => 'Event not found.'];
    }
    $clubId = (int) $ev['club_id'];
    if (!cocurricularCanManageClubElections($clubId, $actorUserId, $isOsaAdmin)) {
        return ['success' => false, 'message' => 'Unauthorized: You cannot credit volunteer hours for this club.'];
    }
    if ($hoursPerStudent <= 0 || $hoursPerStudent > 24) {
        return ['success' => false, 'message' => 'Credit hours must be between 0.5 and 24 hours.'];
    }

    try {
        $attStmt = $pdo->prepare("
            SELECT DISTINCT user_id
            FROM club_event_attendance_records
            WHERE event_id = ? AND attendance_status = 'Present'
        ");
        $attStmt->execute([$eventId]);
        $presentUserIds = array_map('intval', $attStmt->fetchAll(PDO::FETCH_COLUMN));

        if (empty($presentUserIds)) {
            return ['success' => false, 'message' => 'No Present attendees were found for this event.'];
        }

        $actTitle = 'Event Service Credit: ' . (string) $ev['title'];
        $serviceDate = (string) ($ev['event_date'] ?: date('Y-m-d'));

        $checkDup = $pdo->prepare('SELECT id FROM volunteer_hour_logs WHERE club_id = ? AND user_id = ? AND activity_title = ? AND service_date = ? LIMIT 1');
        $ins = $pdo->prepare('
            INSERT INTO volunteer_hour_logs (
                club_id, user_id, activity_title, service_date, hours_logged,
                proof_notes, status, verified_by, verified_at, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, "Verified", ?, NOW(), NOW(), NOW())
        ');

        $credited = 0;
        $skipped = 0;
        foreach ($presentUserIds as $uid) {
            $checkDup->execute([$clubId, $uid, $actTitle, $serviceDate]);
            if ($checkDup->fetchColumn()) {
                $skipped++;
                continue;
            }
            $ins->execute([
                $clubId,
                $uid,
                mb_substr($actTitle, 0, 191),
                $serviceDate,
                round($hoursPerStudent, 2),
                'Auto-credited from verified event attendance.',
                $actorUserId,
            ]);
            $credited++;
        }

        if ($credited > 0) {
            cocurricularRecordActivityLog([
                'club_id'       => $clubId,
                'event_id'      => $eventId,
                'actor_user_id' => $actorUserId,
                'action_type'   => 'volunteer_verified',
                'title'         => 'Auto-Credited Volunteer Hours: ' . (string) $ev['title'],
                'summary'       => "Auto-credited {$hoursPerStudent} verified volunteer hour(s) to {$credited} present attendee(s).",
            ]);
        }

        return [
            'success'  => true,
            'message'  => "Auto-credited {$hoursPerStudent} hr(s) to {$credited} attendee(s)" . ($skipped > 0 ? " ({$skipped} already credited)." : '.'),
            'credited' => $credited,
        ];
    } catch (Throwable $e) {
        error_log('cocurricularAutoCreditEventVolunteerHours error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Failed to auto-credit volunteer hours.'];
    }
}

function cocurricularGetVolunteerLeaderboard(?int $facultyUserId = null, int $clubId = 0, int $limit = 10): array
{
    $pdo = cocurricularDb();
    if (!$pdo) {
        return [];
    }
    $where = ["l.status = 'Verified'"];
    $params = [];
    if ($facultyUserId !== null && $facultyUserId > 0) {
        $where[] = 'c.adviser_id = ?';
        $params[] = $facultyUserId;
    }
    if ($clubId > 0) {
        $where[] = 'l.club_id = ?';
        $params[] = $clubId;
    }
    $whereSql = 'WHERE ' . implode(' AND ', $where);
    $safeLimit = max(1, min(50, $limit));

    try {
        $stmt = $pdo->prepare("
            SELECT l.user_id, SUM(l.hours_logged) AS total_hours, COUNT(*) AS sessions_count
            FROM volunteer_hour_logs l
            INNER JOIN clubs c ON c.id = l.club_id
            {$whereSql}
            GROUP BY l.user_id
            ORDER BY total_hours DESC, sessions_count DESC
            LIMIT {$safeLimit}
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            return [];
        }
        $usersMap = cocurricularFetchUsersMap(array_column($rows, 'user_id'));
        foreach ($rows as &$r) {
            $u = $usersMap[(int) $r['user_id']] ?? null;
            $r['student_name'] = $u['full_name'] ?? ('Student #' . $r['user_id']);
            $r['student_id'] = $u['student_id'] ?? '';
            $r['total_hours'] = round((float) $r['total_hours'], 2);
        }
        unset($r);
        return $rows;
    } catch (Throwable $e) {
        error_log('cocurricularGetVolunteerLeaderboard error: ' . $e->getMessage());
        return [];
    }
}

function cocurricularGetStudentClubVolunteerSummary(int $clubId, int $studentUserId): array
{
    $pdo = cocurricularDb();
    if (!$pdo || $clubId <= 0 || $studentUserId <= 0) {
        return ['verified_hours' => 0.0, 'pending_hours' => 0.0, 'logs_count' => 0];
    }
    try {
        $stmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN status = 'Verified' THEN hours_logged ELSE 0 END), 0) AS verified_hours,
                COALESCE(SUM(CASE WHEN status = 'Pending' THEN hours_logged ELSE 0 END), 0) AS pending_hours,
                COUNT(*) AS logs_count
            FROM volunteer_hour_logs
            WHERE club_id = ? AND user_id = ?
        ");
        $stmt->execute([$clubId, $studentUserId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'verified_hours' => round((float) ($r['verified_hours'] ?? 0), 2),
            'pending_hours'  => round((float) ($r['pending_hours'] ?? 0), 2),
            'logs_count'     => (int) ($r['logs_count'] ?? 0),
        ];
    } catch (Throwable $e) {
        return ['verified_hours' => 0.0, 'pending_hours' => 0.0, 'logs_count' => 0];
    }
}

/**
 * Aggregate 100% live database metrics for both the SMS 2 main dashboard (`dashboard/index.php`)
 * and the Co-Curricular overview dashboard (`modules/cocurricular/index.php`).
 * Uses real SQL date filtering for the selected reporting period — zero hardcoded/mock numbers.
 */
function cocurricularGetLiveDashboardData(string $periodKey = 'this_month'): array
{
    $sinceDate = match ($periodKey) {
        'this_week'    => date('Y-m-d', strtotime('-7 days')),
        'last_30_days' => date('Y-m-d', strtotime('-30 days')),
        'this_term'    => date('Y-m-d', strtotime('-120 days')),
        'ay_2025_2026' => '2025-06-01',
        default        => date('Y-m-01'),
    };
    $sinceDateTime = $sinceDate . ' 00:00:00';

    $data = [
        'period_key'                 => $periodKey,
        'period_since'               => $sinceDate,
        'total_clubs'                => 0,
        'active_clubs'               => 0,
        'unassigned_clubs'           => 0,
        'approved_members'           => 0,
        'distinct_approved_students' => 0,
        'pending_applications'       => 0,
        'events_total'               => 0,
        'events_in_period'           => 0,
        'events_published'           => 0,
        'events_completed'           => 0,
        'announcements_total'        => 0,
        'attendance_sessions_total'  => 0,
        'attendance_sessions_open'   => 0,
        'attendance_sessions_final'  => 0,
        'elections_total'            => 0,
        'elections_open'             => 0,
        'achievements_total'         => 0,
        'achievements_verified'      => 0,
        'achievements_pending'       => 0,
        'budgets_total'              => 0,
        'budgets_pending'            => 0,
        'budgets_approved_total'     => 0.0,
        'budgets_liquidated_total'   => 0.0,
        'interclub_threads_total'    => 0,
        'interclub_threads_open'     => 0,
        'volunteer_logs_total'       => 0,
        'volunteer_logs_pending'     => 0,
        'volunteer_logs_verified'    => 0,
        'volunteer_hours_verified'   => 0.0,
        'activity_logs_total'        => 0,
        'activity_logs_in_period'    => 0,
        'post_event_reports_total'   => 0,
        'clubs_by_category'          => [],
        'recent_activity'            => [],
    ];

    $pdo = cocurricularDb();
    if (!$pdo) {
        return $data;
    }

    try {
        // 1. Clubs summary + live distribution by category
        $clubRow = $pdo->query("
            SELECT
                COUNT(*) AS total_clubs,
                SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) AS active_clubs,
                SUM(CASE WHEN status = 'Active' AND (adviser_id IS NULL OR adviser_id = 0) THEN 1 ELSE 0 END) AS unassigned_clubs
            FROM clubs
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['total_clubs'] = (int) ($clubRow['total_clubs'] ?? 0);
        $data['active_clubs'] = (int) ($clubRow['active_clubs'] ?? 0);
        $data['unassigned_clubs'] = (int) ($clubRow['unassigned_clubs'] ?? 0);

        $catRows = $pdo->query("
            SELECT COALESCE(NULLIF(TRIM(category), ''), 'General') AS cat_label, COUNT(*) AS cnt
            FROM clubs
            WHERE status = 'Active'
            GROUP BY cat_label
            ORDER BY cnt DESC, cat_label ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $palette = ['#3b82f6', '#8b5cf6', '#22c55e', '#f59e0b', '#06b6d4'];
        if (!empty($catRows)) {
            $grouped = [];
            if (count($catRows) > 5) {
                $grouped = array_slice($catRows, 0, 4);
                $otherCnt = 0;
                foreach (array_slice($catRows, 4) as $extra) {
                    $otherCnt += (int) $extra['cnt'];
                }
                $grouped[] = ['cat_label' => 'Others', 'cnt' => $otherCnt];
            } else {
                $grouped = $catRows;
            }
            $catTotal = max(1, array_sum(array_map(static fn (array $r): int => (int) $r['cnt'], $grouped)));
            foreach ($grouped as $idx => $cr) {
                $c = (int) $cr['cnt'];
                $data['clubs_by_category'][] = [
                    'label' => (string) $cr['cat_label'],
                    'count' => $c,
                    'pct'   => round(($c / $catTotal) * 100) . '%',
                    'color' => $palette[$idx % count($palette)],
                ];
            }
        }

        // 2. Memberships & applications
        $memRow = $pdo->query("
            SELECT
                SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END) AS approved_members,
                COUNT(DISTINCT CASE WHEN status = 'Approved' THEN user_id END) AS distinct_approved,
                SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending_apps
            FROM club_membership_applications
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['approved_members'] = (int) ($memRow['approved_members'] ?? 0);
        $data['distinct_approved_students'] = (int) ($memRow['distinct_approved'] ?? 0);
        $data['pending_applications'] = (int) ($memRow['pending_apps'] ?? 0);

        // 3. Events (all-time + filtered by period)
        $evStmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total_ev,
                SUM(CASE WHEN event_date >= ? OR created_at >= ? THEN 1 ELSE 0 END) AS period_ev,
                SUM(CASE WHEN status = 'Published' THEN 1 ELSE 0 END) AS published_ev,
                SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed_ev
            FROM club_events
        ");
        $evStmt->execute([$sinceDate, $sinceDateTime]);
        $evRow = $evStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['events_total'] = (int) ($evRow['total_ev'] ?? 0);
        $data['events_in_period'] = (int) ($evRow['period_ev'] ?? 0);
        $data['events_published'] = (int) ($evRow['published_ev'] ?? 0);
        $data['events_completed'] = (int) ($evRow['completed_ev'] ?? 0);

        // 4. Announcements
        $data['announcements_total'] = (int) $pdo->query('SELECT COUNT(*) FROM club_announcements')->fetchColumn();

        // 5. Attendance sessions
        $attRow = $pdo->query("
            SELECT
                COUNT(*) AS total_sess,
                SUM(CASE WHEN status = 'Open' THEN 1 ELSE 0 END) AS open_sess,
                SUM(CASE WHEN status = 'Finalized' THEN 1 ELSE 0 END) AS final_sess
            FROM club_event_attendance
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['attendance_sessions_total'] = (int) ($attRow['total_sess'] ?? 0);
        $data['attendance_sessions_open'] = (int) ($attRow['open_sess'] ?? 0);
        $data['attendance_sessions_final'] = (int) ($attRow['final_sess'] ?? 0);

        // 6. Elections
        $elRow = $pdo->query("
            SELECT
                COUNT(*) AS total_el,
                SUM(CASE WHEN status IN ('Nomination', 'Open') THEN 1 ELSE 0 END) AS open_el
            FROM club_elections
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['elections_total'] = (int) ($elRow['total_el'] ?? 0);
        $data['elections_open'] = (int) ($elRow['open_el'] ?? 0);

        // 7. Achievements
        $achSummary = cocurricularGetAchievementSummary();
        $data['achievements_total'] = (int) ($achSummary['total'] ?? 0);
        $data['achievements_verified'] = (int) ($achSummary['verified'] ?? 0);
        $data['achievements_pending'] = (int) ($achSummary['pending'] ?? 0);

        // 8. Budgets
        $budgetSummary = cocurricularGetBudgetSummary();
        $data['budgets_total'] = (int) ($budgetSummary['total_count'] ?? 0);
        $data['budgets_pending'] = (int) ($budgetSummary['pending_count'] ?? 0);
        $data['budgets_approved_total'] = (float) ($budgetSummary['approved_total'] ?? 0);
        $data['budgets_liquidated_total'] = (float) ($budgetSummary['liquidated_total'] ?? 0);

        // 9. Inter-club communication
        $thRow = $pdo->query("
            SELECT
                COUNT(*) AS total_th,
                SUM(CASE WHEN status = 'Open' THEN 1 ELSE 0 END) AS open_th
            FROM interclub_threads
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['interclub_threads_total'] = (int) ($thRow['total_th'] ?? 0);
        $data['interclub_threads_open'] = (int) ($thRow['open_th'] ?? 0);

        // 10. Volunteer hours
        $volRow = $pdo->query("
            SELECT
                COUNT(*) AS total_vol,
                SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) AS pending_vol,
                SUM(CASE WHEN status = 'Verified' THEN 1 ELSE 0 END) AS verified_vol,
                COALESCE(SUM(CASE WHEN status = 'Verified' THEN hours_logged ELSE 0 END), 0) AS verified_hrs
            FROM volunteer_hour_logs
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['volunteer_logs_total'] = (int) ($volRow['total_vol'] ?? 0);
        $data['volunteer_logs_pending'] = (int) ($volRow['pending_vol'] ?? 0);
        $data['volunteer_logs_verified'] = (int) ($volRow['verified_vol'] ?? 0);
        $data['volunteer_hours_verified'] = round((float) ($volRow['verified_hrs'] ?? 0), 2);

        // 11. Activity logs (total + in selected period + recent 6)
        $actStmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total_logs,
                SUM(CASE WHEN logged_at >= ? THEN 1 ELSE 0 END) AS period_logs,
                SUM(CASE WHEN action_type = 'post_event_report' THEN 1 ELSE 0 END) AS post_reports
            FROM club_activity_logs
        ");
        $actStmt->execute([$sinceDateTime]);
        $actRow = $actStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['activity_logs_total'] = (int) ($actRow['total_logs'] ?? 0);
        $data['activity_logs_in_period'] = (int) ($actRow['period_logs'] ?? 0);
        $data['post_event_reports_total'] = (int) ($actRow['post_reports'] ?? 0);

        $recent = cocurricularFetchActivityLogs([], null, 6);
        foreach ($recent as $rl) {
            $type = (string) ($rl['action_type'] ?? '');
            $tone = match (true) {
                str_contains($type, 'approved') || str_contains($type, 'verified') || str_contains($type, 'finalized') => 'green',
                str_contains($type, 'rejected') => 'red',
                str_contains($type, 'budget') || str_contains($type, 'volunteer') => 'orange',
                str_contains($type, 'election') || str_contains($type, 'achievement') => 'purple',
                default => 'blue',
            };
            $icon = match (true) {
                str_contains($type, 'membership') => 'fa-user-check',
                str_contains($type, 'event')      => 'fa-calendar-check',
                str_contains($type, 'attendance') => 'fa-clipboard-check',
                str_contains($type, 'election')   => 'fa-vote-yea',
                str_contains($type, 'achievement')=> 'fa-trophy',
                str_contains($type, 'budget')     => 'fa-file-invoice-dollar',
                str_contains($type, 'interclub')  => 'fa-comments',
                str_contains($type, 'volunteer')  => 'fa-hands-helping',
                default                           => 'fa-clipboard-list',
            };
            $ts = strtotime((string) ($rl['logged_at'] ?? ''));
            $whenLabel = '';
            if ($ts !== false) {
                $diff = time() - $ts;
                if ($diff < 60) {
                    $whenLabel = 'Just now';
                } elseif ($diff < 3600) {
                    $whenLabel = floor($diff / 60) . ' min ago';
                } elseif ($diff < 86400) {
                    $whenLabel = floor($diff / 3600) . ' hr ago';
                } else {
                    $whenLabel = date('M j, g:i A', $ts);
                }
            }
            $clubPrefix = trim((string) ($rl['club_name'] ?? ''));
            $titleStr = trim((string) ($rl['title'] ?? 'Activity logged'));
            $data['recent_activity'][] = [
                'icon' => $icon,
                'tone' => $tone,
                'text' => $clubPrefix !== '' ? ($clubPrefix . ' — ' . $titleStr) : $titleStr,
                'when' => $whenLabel,
            ];
        }
    } catch (Throwable $e) {
        error_log('cocurricularGetLiveDashboardData error: ' . $e->getMessage());
    }

    return $data;
}

try {
    cocurricularEnsureDatabaseSchema();
} catch (Throwable $e) {
    // Non-fatal, schema self-healing will retry on subsequent requests
}
