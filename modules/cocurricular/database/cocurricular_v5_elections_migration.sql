-- Co-Curricular Module Schema Migration v5
-- Task A: Club Officer Elections Foundation
-- Database: cocurricular_db

USE `cocurricular_db`;

-- 1. Club Elections Master Table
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Election Positions Table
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Election Candidates Table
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Election Votes Table (1 vote per voter per position per election)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Idempotent Upgrade Guards for Pre-Existing Election Tables
ALTER TABLE `club_elections`
  MODIFY COLUMN `status` ENUM('Draft','Nomination','Open','Voting','Closed','Finalized','Cancelled') NOT NULL DEFAULT 'Draft';

ALTER TABLE `club_election_candidates`
  MODIFY COLUMN `status` ENUM('Pending','Approved','Disqualified','Rejected','Withdrawn') NOT NULL DEFAULT 'Pending';

SET @dbname = DATABASE();

SET @stmt_manifesto = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'club_election_candidates' AND COLUMN_NAME = 'manifesto') > 0,
  'SELECT 1',
  'ALTER TABLE `club_election_candidates` ADD COLUMN `manifesto` TEXT DEFAULT NULL AFTER `user_id`'
));
PREPARE s1 FROM @stmt_manifesto; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @stmt_remarks = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'club_election_candidates' AND COLUMN_NAME = 'review_remarks') > 0,
  'SELECT 1',
  'ALTER TABLE `club_election_candidates` ADD COLUMN `review_remarks` TEXT DEFAULT NULL AFTER `reviewed_at`'
));
PREPARE s2 FROM @stmt_remarks; EXECUTE s2; DEALLOCATE PREPARE s2;

SET @stmt_platform = (SELECT IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'club_election_candidates' AND COLUMN_NAME = 'platform') > 0,
  'ALTER TABLE `club_election_candidates` MODIFY COLUMN `platform` TEXT DEFAULT NULL',
  'SELECT 1'
));
PREPARE s3 FROM @stmt_platform; EXECUTE s3; DEALLOCATE PREPARE s3;
