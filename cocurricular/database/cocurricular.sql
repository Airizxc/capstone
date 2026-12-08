-- =============================================================================
-- BCP SMS 2 - Co-Curricular Module Full Schema & Fresh Demo Data
-- Compatible with HostForge single-DB auto-migration and local XAMPP dual-DB
-- =============================================================================

SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
SET FOREIGN_KEY_CHECKS = 0;

-- Table: clubs
CREATE TABLE IF NOT EXISTS `clubs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_name` varchar(191) NOT NULL,
  `category` varchar(120) NOT NULL,
  `description` text NOT NULL,
  `adviser_id` int(10) unsigned DEFAULT NULL,
  `adviser` varchar(150) NOT NULL,
  `adviser_email` varchar(190) DEFAULT NULL,
  `contact_phone` varchar(60) DEFAULT NULL,
  `status` enum('Active','Pending','Inactive') NOT NULL DEFAULT 'Active',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_club_name` (`club_name`),
  KEY `idx_club_status` (`status`),
  KEY `idx_club_category` (`category`),
  KEY `idx_club_adviser_id` (`adviser_id`),
  CONSTRAINT `fk_club_adviser_user` FOREIGN KEY (`adviser_id`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_officers
CREATE TABLE IF NOT EXISTS `club_officers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `officer_name` varchar(150) NOT NULL,
  `position` varchar(120) NOT NULL,
  `election_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_officer_club` (`club_id`),
  KEY `idx_officer_user` (`user_id`),
  KEY `idx_officer_election` (`election_id`),
  CONSTRAINT `fk_officer_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_membership_applications
CREATE TABLE IF NOT EXISTS `club_membership_applications` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `student_id` varchar(40) NOT NULL,
  `reason_for_joining` text NOT NULL,
  `areas_of_interest` text NOT NULL,
  `preferred_participation` varchar(120) NOT NULL,
  `agreement` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('Pending','Approved','Rejected','Resigned','Removed') NOT NULL DEFAULT 'Pending',
  `active_membership_token` varchar(20) GENERATED ALWAYS AS (case when `status` in ('Pending','Approved') then 'ACTIVE' else NULL end) VIRTUAL,
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` datetime DEFAULT NULL,
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `resigned_at` datetime DEFAULT NULL,
  `removed_by` int(10) unsigned DEFAULT NULL,
  `removed_at` datetime DEFAULT NULL,
  `removal_reason` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_active_membership` (`club_id`,`user_id`,`active_membership_token`),
  KEY `idx_membership_club` (`club_id`),
  KEY `idx_membership_user` (`user_id`),
  KEY `fk_application_reviewed_by` (`reviewed_by`),
  KEY `fk_application_removed_by` (`removed_by`),
  KEY `idx_membership_status` (`status`),
  CONSTRAINT `fk_application_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_application_removed_by` FOREIGN KEY (`removed_by`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_application_reviewed_by` FOREIGN KEY (`reviewed_by`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_announcements
CREATE TABLE IF NOT EXISTS `club_announcements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `title` varchar(191) NOT NULL,
  `content` text NOT NULL,
  `posted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `attachment_path` varchar(255) DEFAULT NULL,
  `is_ai_generated` tinyint(1) NOT NULL DEFAULT 0,
  `ai_model` varchar(60) DEFAULT NULL,
  `ai_generated_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_announcement_club` (`club_id`),
  KEY `idx_announcement_pinned_date` (`club_id`,`is_pinned`,`posted_at`),
  CONSTRAINT `fk_announcement_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_events
CREATE TABLE IF NOT EXISTS `club_events` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `title` varchar(191) NOT NULL,
  `description` text NOT NULL,
  `event_type` varchar(120) NOT NULL,
  `event_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `venue` varchar(191) DEFAULT NULL,
  `image_path` varchar(255) DEFAULT NULL,
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('Draft','Published','Completed','Cancelled') NOT NULL DEFAULT 'Draft',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_event_club_date` (`club_id`,`event_date`),
  KEY `idx_event_status` (`status`),
  KEY `idx_event_created_by` (`created_by`),
  CONSTRAINT `fk_event_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_event_participants
CREATE TABLE IF NOT EXISTS `club_event_participants` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` int(10) unsigned NOT NULL,
  `club_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `registered_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` datetime DEFAULT NULL,
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `rejection_note` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_event_participant_event` (`event_id`),
  KEY `idx_event_participant_club` (`club_id`),
  KEY `idx_event_participant_status` (`event_id`,`status`),
  KEY `idx_event_participant_user_event` (`user_id`,`event_id`),
  CONSTRAINT `fk_event_participant_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_event_participant_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_event_participant_user` FOREIGN KEY (`user_id`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_event_attendance
CREATE TABLE IF NOT EXISTS `club_event_attendance` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` int(10) unsigned NOT NULL,
  `opened_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `status` enum('Not Started','Open','Closed') NOT NULL DEFAULT 'Not Started',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `location` varchar(191) DEFAULT NULL,
  `session_date` date DEFAULT NULL,
  `session_start_time` time DEFAULT NULL,
  `session_end_time` time DEFAULT NULL,
  `attendance_open_at` datetime DEFAULT NULL,
  `attendance_deadline` datetime DEFAULT NULL,
  `attendance_method` enum('QR Code','Attendance Code','QR + Attendance Code') NOT NULL DEFAULT 'QR Code',
  `access_token` varchar(64) DEFAULT NULL,
  `attendance_code` varchar(12) DEFAULT NULL,
  `finalized_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_access_token` (`access_token`),
  UNIQUE KEY `uq_attendance_code` (`attendance_code`),
  KEY `idx_attendance_created_by` (`created_by`),
  KEY `idx_attendance_event` (`event_id`),
  CONSTRAINT `fk_attendance_created_by` FOREIGN KEY (`created_by`) REFERENCES `sms2_db`.`users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_event_attendance_records
CREATE TABLE IF NOT EXISTS `club_event_attendance_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `attendance_id` int(10) unsigned NOT NULL,
  `event_id` int(10) unsigned NOT NULL,
  `participant_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `attendance_status` enum('Not Marked','Present','Absent') NOT NULL DEFAULT 'Not Marked',
  `marked_at` datetime DEFAULT NULL,
  `marked_by` int(10) unsigned DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_record_participant` (`attendance_id`,`participant_id`),
  UNIQUE KEY `uq_attendance_record_user` (`attendance_id`,`user_id`),
  KEY `idx_attendance_record_event` (`event_id`),
  KEY `idx_attendance_record_participant` (`participant_id`),
  KEY `idx_attendance_record_marked_by` (`marked_by`),
  KEY `fk_attendance_record_user` (`user_id`),
  CONSTRAINT `fk_attendance_record_attendance` FOREIGN KEY (`attendance_id`) REFERENCES `club_event_attendance` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_record_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_record_marked_by` FOREIGN KEY (`marked_by`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_record_participant` FOREIGN KEY (`participant_id`) REFERENCES `club_event_participants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_record_user` FOREIGN KEY (`user_id`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_elections
CREATE TABLE IF NOT EXISTS `club_elections` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `title` varchar(191) NOT NULL,
  `school_year` varchar(40) NOT NULL DEFAULT '',
  `description` text DEFAULT NULL,
  `nomination_start_at` datetime DEFAULT NULL,
  `nomination_end_at` datetime DEFAULT NULL,
  `voting_start_at` datetime DEFAULT NULL,
  `voting_end_at` datetime DEFAULT NULL,
  `status` enum('Draft','Nomination','Open','Voting','Closed','Finalized','Cancelled') NOT NULL DEFAULT 'Draft',
  `finalized_at` datetime DEFAULT NULL,
  `finalized_by` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_election_club_status` (`club_id`,`status`),
  KEY `idx_election_created_by` (`created_by`),
  CONSTRAINT `fk_election_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_election_positions
CREATE TABLE IF NOT EXISTS `club_election_positions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `election_id` int(10) unsigned NOT NULL,
  `position_name` varchar(120) NOT NULL,
  `max_winners` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_election_position_name` (`election_id`,`position_name`),
  KEY `idx_election_pos_sort` (`election_id`,`sort_order`),
  CONSTRAINT `fk_election_pos_election` FOREIGN KEY (`election_id`) REFERENCES `club_elections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_election_candidates
CREATE TABLE IF NOT EXISTS `club_election_candidates` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `election_id` int(10) unsigned NOT NULL,
  `position_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `manifesto` text DEFAULT NULL,
  `platform` text DEFAULT NULL,
  `status` enum('Pending','Approved','Disqualified','Rejected','Withdrawn') NOT NULL DEFAULT 'Pending',
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_remarks` text DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_election_candidate_user` (`election_id`,`user_id`),
  KEY `idx_candidate_position_status` (`position_id`,`status`),
  KEY `idx_candidate_user` (`user_id`),
  CONSTRAINT `fk_candidate_election` FOREIGN KEY (`election_id`) REFERENCES `club_elections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_candidate_position` FOREIGN KEY (`position_id`) REFERENCES `club_election_positions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_election_votes
CREATE TABLE IF NOT EXISTS `club_election_votes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `election_id` int(10) unsigned NOT NULL,
  `position_id` int(10) unsigned NOT NULL,
  `candidate_id` int(10) unsigned NOT NULL,
  `voter_user_id` int(10) unsigned NOT NULL,
  `voted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_election_vote_once` (`election_id`,`position_id`,`voter_user_id`),
  KEY `idx_vote_candidate` (`candidate_id`),
  KEY `idx_vote_voter` (`voter_user_id`),
  KEY `fk_vote_position` (`position_id`),
  CONSTRAINT `fk_vote_candidate` FOREIGN KEY (`candidate_id`) REFERENCES `club_election_candidates` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vote_election` FOREIGN KEY (`election_id`) REFERENCES `club_elections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vote_position` FOREIGN KEY (`position_id`) REFERENCES `club_election_positions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_activity_logs
CREATE TABLE IF NOT EXISTS `club_activity_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned DEFAULT NULL,
  `event_id` int(10) unsigned DEFAULT NULL,
  `actor_user_id` int(10) unsigned DEFAULT NULL,
  `action_type` varchar(60) NOT NULL,
  `title` varchar(191) NOT NULL,
  `summary` text NOT NULL,
  `remarks` text DEFAULT NULL,
  `turnout_present` int(10) unsigned DEFAULT NULL,
  `turnout_total` int(10) unsigned DEFAULT NULL,
  `attachment_path` varchar(255) DEFAULT NULL,
  `logged_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_actlog_club_date` (`club_id`,`logged_at`),
  KEY `idx_actlog_event` (`event_id`),
  KEY `idx_actlog_type` (`action_type`),
  KEY `idx_actlog_actor` (`actor_user_id`),
  CONSTRAINT `fk_actlog_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_actlog_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_achievements
CREATE TABLE IF NOT EXISTS `club_achievements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `event_id` int(10) unsigned DEFAULT NULL,
  `title` varchar(191) NOT NULL,
  `level` enum('School','District','Regional','National','International') NOT NULL DEFAULT 'School',
  `category` varchar(100) NOT NULL DEFAULT 'Competition',
  `award_rank` varchar(120) NOT NULL DEFAULT 'Winner',
  `achieved_date` date NOT NULL,
  `issuing_body` varchar(191) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `certificate_path` varchar(255) DEFAULT NULL,
  `status` enum('Pending','Verified','Rejected') NOT NULL DEFAULT 'Pending',
  `verified_by` int(10) unsigned DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `verification_remarks` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ach_club_status` (`club_id`,`status`),
  KEY `idx_ach_level` (`level`),
  KEY `idx_ach_date` (`achieved_date`),
  KEY `idx_ach_event` (`event_id`),
  CONSTRAINT `fk_ach_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ach_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_achievement_recipients
CREATE TABLE IF NOT EXISTS `club_achievement_recipients` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `achievement_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `role_note` varchar(120) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ach_recipient` (`achievement_id`,`user_id`),
  KEY `idx_ach_recipient_user` (`user_id`),
  CONSTRAINT `fk_ach_recipient_achievement` FOREIGN KEY (`achievement_id`) REFERENCES `club_achievements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_budget_requests
CREATE TABLE IF NOT EXISTS `club_budget_requests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `event_id` int(10) unsigned DEFAULT NULL,
  `title` varchar(191) NOT NULL,
  `purpose` text NOT NULL,
  `requested_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `approved_amount` decimal(12,2) DEFAULT NULL,
  `actual_spent` decimal(12,2) DEFAULT NULL,
  `needed_date` date NOT NULL,
  `status` enum('Draft','Submitted','Adviser_Approved','OSA_Approved','Rejected','Liquidated') NOT NULL DEFAULT 'Submitted',
  `submitted_by` int(10) unsigned NOT NULL,
  `adviser_reviewed_by` int(10) unsigned DEFAULT NULL,
  `adviser_reviewed_at` datetime DEFAULT NULL,
  `osa_reviewed_by` int(10) unsigned DEFAULT NULL,
  `osa_reviewed_at` datetime DEFAULT NULL,
  `liquidated_by` int(10) unsigned DEFAULT NULL,
  `liquidated_at` datetime DEFAULT NULL,
  `receipt_path` varchar(255) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_budget_club_status` (`club_id`,`status`),
  KEY `idx_budget_event` (`event_id`),
  KEY `idx_budget_needed` (`needed_date`),
  CONSTRAINT `fk_budget_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_budget_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: club_budget_items
CREATE TABLE IF NOT EXISTS `club_budget_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `budget_request_id` int(10) unsigned NOT NULL,
  `item_name` varchar(191) NOT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `unit_cost` decimal(12,2) NOT NULL DEFAULT 0.00,
  `subtotal` decimal(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_budget_item_req` (`budget_request_id`),
  CONSTRAINT `fk_budget_item_req` FOREIGN KEY (`budget_request_id`) REFERENCES `club_budget_requests` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: interclub_threads
CREATE TABLE IF NOT EXISTS `interclub_threads` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `subject` varchar(191) NOT NULL,
  `sender_club_id` int(10) unsigned DEFAULT NULL,
  `sender_user_id` int(10) unsigned NOT NULL,
  `thread_type` enum('Collaboration','Joint Event','Inquiry','Official Notice') NOT NULL DEFAULT 'Collaboration',
  `is_broadcast` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('Open','Closed') NOT NULL DEFAULT 'Open',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_interclub_sender_club` (`sender_club_id`),
  KEY `idx_interclub_status_upd` (`status`,`updated_at`),
  CONSTRAINT `fk_interclub_sender_club` FOREIGN KEY (`sender_club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: interclub_recipients
CREATE TABLE IF NOT EXISTS `interclub_recipients` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `thread_id` int(10) unsigned NOT NULL,
  `target_club_id` int(10) unsigned NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_interclub_recipient` (`thread_id`,`target_club_id`),
  KEY `idx_interclub_rec_club` (`target_club_id`,`is_read`),
  CONSTRAINT `fk_interclub_rec_club` FOREIGN KEY (`target_club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_interclub_rec_thread` FOREIGN KEY (`thread_id`) REFERENCES `interclub_threads` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: interclub_messages
CREATE TABLE IF NOT EXISTS `interclub_messages` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `thread_id` int(10) unsigned NOT NULL,
  `sender_club_id` int(10) unsigned DEFAULT NULL,
  `sender_user_id` int(10) unsigned NOT NULL,
  `message` text NOT NULL,
  `attachment_path` varchar(255) DEFAULT NULL,
  `sent_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_interclub_msg_thread` (`thread_id`,`sent_at`),
  KEY `fk_interclub_msg_club` (`sender_club_id`),
  CONSTRAINT `fk_interclub_msg_club` FOREIGN KEY (`sender_club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_interclub_msg_thread` FOREIGN KEY (`thread_id`) REFERENCES `interclub_threads` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: volunteer_opportunities
CREATE TABLE IF NOT EXISTS `volunteer_opportunities` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `club_id` int(10) unsigned NOT NULL,
  `event_id` int(10) unsigned DEFAULT NULL,
  `title` varchar(191) NOT NULL,
  `description` text DEFAULT NULL,
  `service_date` date NOT NULL,
  `location` varchar(191) DEFAULT NULL,
  `max_hours` decimal(5,2) NOT NULL DEFAULT 4.00,
  `status` enum('Open','Closed') NOT NULL DEFAULT 'Open',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_vol_opp_club_status` (`club_id`,`status`),
  KEY `idx_vol_opp_date` (`service_date`),
  KEY `fk_vol_opp_event` (`event_id`),
  CONSTRAINT `fk_vol_opp_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vol_opp_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: volunteer_hour_logs
CREATE TABLE IF NOT EXISTS `volunteer_hour_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `club_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `activity_title` varchar(191) NOT NULL,
  `service_date` date NOT NULL,
  `hours_logged` decimal(5,2) NOT NULL DEFAULT 0.00,
  `proof_notes` text DEFAULT NULL,
  `proof_path` varchar(255) DEFAULT NULL,
  `status` enum('Pending','Verified','Rejected') NOT NULL DEFAULT 'Pending',
  `verified_by` int(10) unsigned DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_vol_log_club_status` (`club_id`,`status`),
  KEY `idx_vol_log_user_status` (`user_id`,`status`),
  KEY `idx_vol_log_opp` (`opportunity_id`),
  CONSTRAINT `fk_vol_log_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vol_log_opp` FOREIGN KEY (`opportunity_id`) REFERENCES `volunteer_opportunities` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: cocurricular_notifications
CREATE TABLE IF NOT EXISTS `cocurricular_notifications` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `title` varchar(191) NOT NULL,
  `message` text NOT NULL,
  `type` varchar(60) NOT NULL,
  `related_id` int(10) unsigned DEFAULT NULL,
  `related_module` varchar(60) NOT NULL DEFAULT 'cocurricular',
  `destination_url` varchar(255) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_cocurricular_notif_user` (`user_id`,`is_read`,`created_at`),
  KEY `idx_cocurricular_notif_type_rel` (`type`,`related_id`),
  CONSTRAINT `fk_cocurricular_notif_user` FOREIGN KEY (`user_id`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: cocurricular_fcm_tokens
CREATE TABLE IF NOT EXISTS `cocurricular_fcm_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `fcm_token` varchar(255) NOT NULL,
  `device_type` varchar(50) DEFAULT 'web',
  `user_agent` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_fcm_token` (`user_id`,`fcm_token`),
  KEY `idx_cocurricular_fcm_user` (`user_id`,`is_active`),
  CONSTRAINT `fk_cocurricular_fcm_user` FOREIGN KEY (`user_id`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Dynamic User Resolution (works on both HostForge single-DB and XAMPP dual-DB)
-- =============================================================================
SET @cc_osa_id   = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key = 'osa' AND status = 'active' ORDER BY id ASC LIMIT 1), 5);
SET @cc_staff_id = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key = 'staff' AND status = 'active' ORDER BY id ASC LIMIT 1), @cc_osa_id);
SET @cc_acad_id  = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key = 'acad_officer' AND status = 'active' ORDER BY id ASC LIMIT 1), @cc_osa_id);

SET @cc_adv1_id  = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key IN ('adviser','faculty','panel') AND status = 'active' ORDER BY FIELD(role_key,'adviser','faculty','panel'), id ASC LIMIT 1), @cc_osa_id);
SET @cc_adv2_id  = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key IN ('adviser','faculty','panel') AND status = 'active' AND id <> @cc_adv1_id ORDER BY FIELD(role_key,'adviser','faculty','panel'), id ASC LIMIT 1), @cc_adv1_id);
SET @cc_adv3_id  = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key IN ('adviser','faculty','panel') AND status = 'active' AND id NOT IN (@cc_adv1_id, @cc_adv2_id) ORDER BY FIELD(role_key,'adviser','faculty','panel'), id ASC LIMIT 1), @cc_adv2_id);
SET @cc_adv4_id  = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key IN ('adviser','faculty','panel') AND status = 'active' AND id NOT IN (@cc_adv1_id, @cc_adv2_id, @cc_adv3_id) ORDER BY FIELD(role_key,'adviser','faculty','panel'), id ASC LIMIT 1), @cc_adv3_id);

SET @cc_adv1_name  = COALESCE((SELECT full_name FROM `sms2_db`.`users` WHERE id = @cc_adv1_id LIMIT 1), 'Dr. Roberto M. Santos');
SET @cc_adv1_email = COALESCE((SELECT email FROM `sms2_db`.`users` WHERE id = @cc_adv1_id LIMIT 1), 'rsantos@bestlink.edu.ph');
SET @cc_adv2_name  = COALESCE((SELECT full_name FROM `sms2_db`.`users` WHERE id = @cc_adv2_id LIMIT 1), 'Dr. Jobert Valentino');
SET @cc_adv2_email = COALESCE((SELECT email FROM `sms2_db`.`users` WHERE id = @cc_adv2_id LIMIT 1), 'jobertvalentino@bestlink.edu.ph');
SET @cc_adv3_name  = COALESCE((SELECT full_name FROM `sms2_db`.`users` WHERE id = @cc_adv3_id LIMIT 1), 'Dr. Jonathan Estrada');
SET @cc_adv3_email = COALESCE((SELECT email FROM `sms2_db`.`users` WHERE id = @cc_adv3_id LIMIT 1), 'jonathanestrada@bestlink.edu.ph');
SET @cc_adv4_name  = COALESCE((SELECT full_name FROM `sms2_db`.`users` WHERE id = @cc_adv4_id LIMIT 1), 'Dr. Michelle Guevarra');
SET @cc_adv4_email = COALESCE((SELECT email FROM `sms2_db`.`users` WHERE id = @cc_adv4_id LIMIT 1), 'michelleguevarra@bestlink.edu.ph');

SET @cc_stu1_id    = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key = 'student' AND status = 'active' ORDER BY id ASC LIMIT 1), 9);
SET @cc_stu1_name  = COALESCE((SELECT full_name FROM `sms2_db`.`users` WHERE id = @cc_stu1_id LIMIT 1), 'Student User');
SET @cc_stu1_email = COALESCE((SELECT email FROM `sms2_db`.`users` WHERE id = @cc_stu1_id LIMIT 1), 's230000001@bestlink.edu.ph');
SET @cc_stu1_num   = COALESCE(NULLIF((SELECT student_id FROM `sms2_db`.`users` WHERE id = @cc_stu1_id LIMIT 1), ''), 'S230000001');

SET @cc_stu2_id    = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key = 'student' AND status = 'active' AND id <> @cc_stu1_id ORDER BY id ASC LIMIT 1), @cc_stu1_id);
SET @cc_stu2_name  = COALESCE((SELECT full_name FROM `sms2_db`.`users` WHERE id = @cc_stu2_id LIMIT 1), @cc_stu1_name);
SET @cc_stu2_email = COALESCE((SELECT email FROM `sms2_db`.`users` WHERE id = @cc_stu2_id LIMIT 1), @cc_stu1_email);
SET @cc_stu2_num   = COALESCE(NULLIF((SELECT student_id FROM `sms2_db`.`users` WHERE id = @cc_stu2_id LIMIT 1), ''), 'S230000002');

SET @cc_stu3_id    = COALESCE((SELECT id FROM `sms2_db`.`users` WHERE role_key = 'student' AND status = 'active' AND id NOT IN (@cc_stu1_id, @cc_stu2_id) ORDER BY id ASC LIMIT 1), @cc_stu2_id);
SET @cc_stu3_name  = COALESCE((SELECT full_name FROM `sms2_db`.`users` WHERE id = @cc_stu3_id LIMIT 1), @cc_stu2_name);
SET @cc_stu3_email = COALESCE((SELECT email FROM `sms2_db`.`users` WHERE id = @cc_stu3_id LIMIT 1), @cc_stu2_email);
SET @cc_stu3_num   = COALESCE(NULLIF((SELECT student_id FROM `sms2_db`.`users` WHERE id = @cc_stu3_id LIMIT 1), ''), 'S230000003');

-- 1. Seed 6 Accredited BCP Clubs
INSERT IGNORE INTO `clubs` (`id`, `club_name`, `category`, `description`, `adviser`, `adviser_id`, `adviser_email`, `contact_phone`, `status`) VALUES
(1, 'BCP Computing & Innovation Society', 'Academic', 'Premier student organization for software engineering, AI research, cybersecurity clinics, and intercollegiate hackathons at Bestlink College of the Philippines.', @cc_adv1_name, @cc_adv1_id, @cc_adv1_email, '0917-510-2041', 'Active'),
(2, 'BCP Civic Service & Red Cross Youth', 'Community Service', 'Student-led humanitarian and civic volunteer corps coordinating campus blood drives, barangay literacy outreach, and disaster preparedness training.', @cc_adv2_name, @cc_adv2_id, @cc_adv2_email, '0917-510-2042', 'Active'),
(3, 'BCP Business & Entrepreneurship Council', 'Business', 'Incubates student-led startups, financial literacy seminars, case competitions, and industry leadership summits across business and management programs.', @cc_adv2_name, @cc_adv2_id, @cc_adv2_email, '0917-510-2043', 'Active'),
(4, 'BCP Performing Arts & Cultural Guild', 'Arts & Culture', 'Official cultural ensemble representing Bestlink College in collegiate music, chorale, contemporary dance, and theatrical stage productions.', @cc_adv1_name, @cc_adv1_id, @cc_adv1_email, '0917-510-2044', 'Active'),
(5, 'BCP Varsity Athletics & Wellness Club', 'Athletics', 'Promotes collegiate sportsmanship, intramural tournaments, fitness conditioning, and inter-school athletic competitions.', @cc_adv3_name, @cc_adv3_id, @cc_adv3_email, '0917-510-2045', 'Active'),
(6, 'BCP Campus Journalism & Media Circle', 'Leadership', 'Student publication, campus broadcasting, documentary photography, and digital media storytelling organization awaiting final accreditation.', @cc_adv4_name, @cc_adv4_id, @cc_adv4_email, '0917-510-2046', 'Pending');

-- 2. Seed Student Club Memberships (Approved, Pending, Rejected)
INSERT IGNORE INTO `club_membership_applications` (`id`, `club_id`, `user_id`, `student_id`, `reason_for_joining`, `areas_of_interest`, `preferred_participation`, `agreement`, `status`, `submitted_at`, `reviewed_at`, `reviewed_by`, `rejection_reason`) VALUES
(1, 1, @cc_stu1_id, @cc_stu1_num, 'Passionate about full-stack web engineering, capstone leadership, and mentoring junior IT students.', 'Web Development, AI Systems, UI/UX Architecture', 'Leadership roles', 1, 'Approved', DATE_SUB(NOW(), INTERVAL 60 DAY), DATE_SUB(NOW(), INTERVAL 58 DAY), @cc_adv1_id, NULL),
(2, 2, @cc_stu1_id, @cc_stu1_num, 'Committed to community digital literacy outreach and campus civic drives.', 'Community Outreach, First Aid, Digital Tutoring', 'Volunteer work', 1, 'Approved', DATE_SUB(NOW(), INTERVAL 55 DAY), DATE_SUB(NOW(), INTERVAL 53 DAY), @cc_adv2_id, NULL),
(3, 3, @cc_stu1_id, @cc_stu1_num, 'Interested in tech entrepreneurship and startup pitch workshops.', 'Tech Startups, Product Strategy, Pitch Decks', 'Project team', 1, 'Pending', DATE_SUB(NOW(), INTERVAL 2 DAY), NULL, NULL, NULL),
(4, 4, @cc_stu1_id, @cc_stu1_num, 'Schedule conflicted with evening rehearsal requirements during capstone semester.', 'Stage Production, Acoustic Music', 'Event support', 1, 'Rejected', DATE_SUB(NOW(), INTERVAL 40 DAY), DATE_SUB(NOW(), INTERVAL 38 DAY), @cc_adv1_id, 'Audition slots for this semester are currently full. Please re-apply next recruitment cycle.');

-- 3. Seed Club Officer Elections (Finalized, Open, Nomination)
INSERT IGNORE INTO `club_elections` (`id`, `club_id`, `title`, `school_year`, `description`, `nomination_start_at`, `nomination_end_at`, `voting_start_at`, `voting_end_at`, `status`, `finalized_at`, `finalized_by`, `created_by`) VALUES
(1, 1, 'AY 2026-2027 Executive Board Election', '2026-2027', 'Annual general election for the Executive Board of BCP Computing & Innovation Society.', DATE_SUB(NOW(), INTERVAL 50 DAY), DATE_SUB(NOW(), INTERVAL 45 DAY), DATE_SUB(NOW(), INTERVAL 44 DAY), DATE_SUB(NOW(), INTERVAL 40 DAY), 'Finalized', DATE_SUB(NOW(), INTERVAL 39 DAY), @cc_adv1_id, @cc_adv1_id),
(2, 2, 'AY 2026-2027 Civic Corps Officer Election', '2026-2027', 'Live digital ballot for Civic Service & Red Cross Youth chapter leadership.', DATE_SUB(NOW(), INTERVAL 10 DAY), DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 5 DAY), 'Open', NULL, NULL, @cc_adv2_id),
(3, 4, 'AY 2026-2027 Cultural Guild Officer Nominations', '2026-2027', 'Open nomination period for Performing Arts & Cultural Guild officers.', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 7 DAY), DATE_ADD(NOW(), INTERVAL 8 DAY), DATE_ADD(NOW(), INTERVAL 14 DAY), 'Nomination', NULL, NULL, @cc_adv1_id);

INSERT IGNORE INTO `club_election_positions` (`id`, `election_id`, `position_name`, `max_winners`, `sort_order`) VALUES
(1, 1, 'President', 1, 1),
(2, 1, 'Vice President', 1, 2),
(3, 1, 'Secretary', 1, 3),
(4, 2, 'President', 1, 1),
(5, 2, 'Vice President', 1, 2),
(6, 3, 'President', 1, 1),
(7, 3, 'Vice President', 1, 2),
(8, 3, 'Production Manager', 1, 3);

INSERT IGNORE INTO `club_election_candidates` (`id`, `election_id`, `position_id`, `user_id`, `manifesto`, `platform`, `status`, `reviewed_by`, `reviewed_at`) VALUES
(1, 1, 1, @cc_stu1_id, 'Expand peer coding bootcamps, intercollegiate hackathon funding, and industry mentorship.', 'Innovation First & Open-Source Labs', 'Approved', @cc_adv1_id, DATE_SUB(NOW(), INTERVAL 43 DAY)),
(2, 2, 5, @cc_stu1_id, 'Digitize volunteer hour tracking and partner with computing clubs for community digital literacy.', 'Connected Civic Action', 'Approved', @cc_adv2_id, DATE_SUB(NOW(), INTERVAL 3 DAY));

INSERT IGNORE INTO `club_election_votes` (`id`, `election_id`, `position_id`, `candidate_id`, `voter_user_id`, `voted_at`) VALUES
(1, 1, 1, 1, @cc_stu1_id, DATE_SUB(NOW(), INTERVAL 41 DAY));

-- 4. Seed Official Club Officers
INSERT IGNORE INTO `club_officers` (`id`, `club_id`, `user_id`, `officer_name`, `position`, `election_id`) VALUES
(1, 1, @cc_stu1_id, @cc_stu1_name, 'President', 1),
(2, 1, NULL, 'Camille Joy Villanueva', 'Vice President', 1),
(3, 1, NULL, 'Rafael Miguel Bautista', 'Secretary', 1),
(4, 2, NULL, 'Clarisse Anne Mendoza', 'President', NULL),
(5, 3, NULL, 'Patricia Mae Dizon', 'President', NULL),
(6, 4, NULL, 'Gabriel Luis Soriano', 'President', NULL),
(7, 5, NULL, 'Marco Antonio Reyes', 'Team Captain', NULL);

-- 5. Seed Club Announcements & Events
INSERT IGNORE INTO `club_announcements` (`id`, `club_id`, `title`, `content`, `posted_at`, `is_pinned`) VALUES
(1, 1, 'BCP Innovation Week & Hackathon Registration Now Open', 'Form your 3-member teams for the upcoming BCP Campus Innovation Hackathon! Mentorship sessions begin next week at the Computer Studies Laboratory.', DATE_SUB(NOW(), INTERVAL 2 DAY), 1),
(2, 1, 'Git, Cloud Deployment & API Security Study Jam', 'Join our weekend peer workshop covering Git workflows, PHP/PDO security best practices, and responsive UI design. Certificates of participation will be issued.', DATE_SUB(NOW(), INTERVAL 6 DAY), 1),
(3, 2, 'Barangay Kaligayahan Clean-Up & First-Aid Orientation', 'All approved Civic Service members are invited to our Saturday outreach activity. Verified volunteer service hours will be credited upon completion.', DATE_SUB(NOW(), INTERVAL 1 DAY), 1),
(4, 3, 'Call for Student Startup Pitch Decks — Q2 Demo Day', 'Prepare your 5-minute startup pitch deck for the BCP Young Founders Demo Day. Faculty mentors are available for pitch coaching every Wednesday.', DATE_SUB(NOW(), INTERVAL 4 DAY), 1),
(5, 4, 'Open Auditions & Production Crew Sign-Up for Cultural Night', 'Singers, dancers, musicians, and technical stage crew are welcome to register for the upcoming BCP Cultural Showcase.', DATE_SUB(NOW(), INTERVAL 5 DAY), 1);

INSERT IGNORE INTO `club_events` (`id`, `club_id`, `title`, `description`, `event_type`, `event_date`, `start_time`, `end_time`, `venue`, `is_pinned`, `status`, `created_by`) VALUES
(1, 1, 'BCP Annual Tech Summit & Web Dev Bootcamp', 'Full-day hands-on engineering bootcamp covering modern web architecture, database security, and collaborative capstone workflows.', 'Workshop', DATE_SUB(CURDATE(), INTERVAL 18 DAY), '09:00:00', '16:00:00', 'MV Building 3rd Floor, Auditorium', 0, 'Published', @cc_adv1_id),
(2, 2, 'Barangay Kaligayahan Community Literacy & Outreach', 'Youth volunteers conducted reading sessions, school supply distribution, and basic first-aid awareness for elementary learners.', 'Outreach', DATE_SUB(CURDATE(), INTERVAL 11 DAY), '08:00:00', '12:00:00', 'Barangay Kaligayahan Multi-Purpose Hall', 0, 'Published', @cc_adv2_id),
(3, 1, 'General Assembly & AI Engineering Seminar', 'Mid-semester general assembly featuring guest industry speakers on applied AI tools and ethical software engineering.', 'Seminar', CURDATE(), '08:00:00', '21:00:00', 'BCP Main Campus, AVR Room 204', 1, 'Published', @cc_adv1_id),
(4, 1, 'Intercollegiate Coding Challenge Qualifiers', 'Timed algorithmic and web application sprint to select BCP representatives for the NCR Intercollegiate Hackathon.', 'Competition', DATE_ADD(CURDATE(), INTERVAL 9 DAY), '13:00:00', '17:30:00', 'CCS Innovation Lab 401', 1, 'Published', @cc_adv1_id),
(5, 2, 'Campus Blood Donation & Wellness Drive', 'Coordinated blood donation campaign in partnership with Philippine Red Cross Quezon City Chapter.', 'Community Service', DATE_ADD(CURDATE(), INTERVAL 14 DAY), '08:30:00', '15:00:00', 'BCP Covered Court', 1, 'Published', @cc_adv2_id),
(6, 3, 'Founders Week Business Pitch & Expo', 'Student entrepreneurs showcase prototypes and business plans to invited alumni investors and faculty panelists.', 'Exhibition', DATE_ADD(CURDATE(), INTERVAL 25 DAY), '09:00:00', '16:00:00', 'BCP Main Lobby & Activity Center', 0, 'Draft', @cc_adv2_id),
(7, 4, 'BCP Freshmen Cultural Showcase & Music Night', 'Evening showcase of student choir, contemporary dance, acoustic ensembles, and stage theater productions.', 'Cultural', DATE_SUB(CURDATE(), INTERVAL 28 DAY), '17:00:00', '20:30:00', 'BCP Covered Court & Main Stage', 0, 'Completed', @cc_adv1_id);

-- 6. Seed Event Participants & Attendance Sessions (2 Finalized + 1 Open Live Session)
INSERT IGNORE INTO `club_event_participants` (`id`, `event_id`, `club_id`, `user_id`, `status`, `registered_at`, `reviewed_at`, `reviewed_by`) VALUES
(1, 1, 1, @cc_stu1_id, 'Approved', DATE_SUB(NOW(), INTERVAL 22 DAY), DATE_SUB(NOW(), INTERVAL 21 DAY), @cc_adv1_id),
(2, 2, 2, @cc_stu1_id, 'Approved', DATE_SUB(NOW(), INTERVAL 15 DAY), DATE_SUB(NOW(), INTERVAL 14 DAY), @cc_adv2_id),
(3, 3, 1, @cc_stu1_id, 'Approved', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), @cc_adv1_id),
(4, 4, 1, @cc_stu1_id, 'Approved', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY), @cc_adv1_id);

INSERT IGNORE INTO `club_event_attendance` (`id`, `event_id`, `opened_at`, `closed_at`, `status`, `location`, `session_date`, `session_start_time`, `session_end_time`, `attendance_open_at`, `attendance_deadline`, `attendance_method`, `access_token`, `attendance_code`, `finalized_at`, `created_by`) VALUES
(1, 1, DATE_SUB(NOW(), INTERVAL 18 DAY), DATE_SUB(NOW(), INTERVAL 18 DAY), 'Closed', 'MV Building 3rd Floor, Auditorium', DATE_SUB(CURDATE(), INTERVAL 18 DAY), '09:00:00', '16:00:00', DATE_SUB(NOW(), INTERVAL 18 DAY), DATE_SUB(NOW(), INTERVAL 18 DAY), 'Attendance Code', 'bcptechsummit2026token0000000001', 'TECH2026', DATE_SUB(NOW(), INTERVAL 18 DAY), @cc_adv1_id),
(2, 2, DATE_SUB(NOW(), INTERVAL 11 DAY), DATE_SUB(NOW(), INTERVAL 11 DAY), 'Closed', 'Barangay Kaligayahan Multi-Purpose Hall', DATE_SUB(CURDATE(), INTERVAL 11 DAY), '08:00:00', '12:00:00', DATE_SUB(NOW(), INTERVAL 11 DAY), DATE_SUB(NOW(), INTERVAL 11 DAY), 'Attendance Code', 'bcpcivicoutreach26token000000002', 'CIVIC2026', DATE_SUB(NOW(), INTERVAL 11 DAY), @cc_adv2_id),
(3, 3, NOW(), NULL, 'Open', 'BCP Main Campus, AVR Room 204', CURDATE(), '08:00:00', '21:00:00', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 'Attendance Code', 'bcpaiseminar2026token00000000003', 'AISEM26', NULL, @cc_adv1_id);

INSERT IGNORE INTO `club_event_attendance_records` (`id`, `attendance_id`, `event_id`, `participant_id`, `user_id`, `attendance_status`, `marked_at`, `marked_by`) VALUES
(1, 1, 1, 1, @cc_stu1_id, 'Present', DATE_SUB(NOW(), INTERVAL 18 DAY), @cc_stu1_id),
(2, 2, 2, 2, @cc_stu1_id, 'Present', DATE_SUB(NOW(), INTERVAL 11 DAY), @cc_stu1_id),
(3, 3, 3, 3, @cc_stu1_id, 'Not Marked', NULL, NULL);

-- 7. Seed Club Achievement Records (3 Verified + 1 Pending)
INSERT IGNORE INTO `club_achievements` (`id`, `club_id`, `event_id`, `title`, `level`, `category`, `award_rank`, `achieved_date`, `issuing_body`, `description`, `status`, `verified_by`, `verified_at`, `verification_remarks`, `created_by`) VALUES
(1, 1, 1, 'NCR Intercollegiate Software Innovation Hackathon', 'Regional', 'Academic & Tech', '1st Place / Champion', DATE_SUB(CURDATE(), INTERVAL 16 DAY), 'Philippine Society of IT Educators (PSITE-NCR)', 'Awarded First Place for developing an accessible campus services platform with real-time notifications and analytics.', 'Verified', @cc_osa_id, DATE_SUB(NOW(), INTERVAL 14 DAY), 'Official certificate and event photos verified by OSA.', @cc_adv1_id),
(2, 2, 2, 'Quezon City Youth Civic Leadership Citation', 'District', 'Community Service', 'Outstanding Youth Organization', DATE_SUB(CURDATE(), INTERVAL 9 DAY), 'Quezon City Local Youth Development Office', 'Recognized for sustained community literacy drives and student-led disaster preparedness workshops in Novaliches.', 'Verified', @cc_osa_id, DATE_SUB(NOW(), INTERVAL 8 DAY), 'Verified against Barangay Kaligayahan endorsement letter.', @cc_adv2_id),
(3, 1, NULL, 'Philippine National Collegiate Web & AI Summit', 'National', 'Innovation', 'Best Capstone Technical Architecture', DATE_SUB(CURDATE(), INTERVAL 34 DAY), 'ICT Educators Council of the Philippines', 'Recognized for modular security architecture and clean responsive web standards.', 'Verified', @cc_acad_id, DATE_SUB(NOW(), INTERVAL 30 DAY), 'Endorsed by Academic Affairs Office.', @cc_adv1_id),
(4, 4, NULL, 'Metro Manila Inter-School Chorale & Cultural Festival', 'Regional', 'Arts & Culture', '2nd Runner-Up', DATE_SUB(CURDATE(), INTERVAL 4 DAY), 'Association of Collegiate Performing Arts', 'Strong ensemble performance representing Bestlink College of the Philippines.', 'Pending', NULL, NULL, NULL, @cc_adv1_id);

INSERT IGNORE INTO `club_achievement_recipients` (`id`, `achievement_id`, `user_id`, `role_note`) VALUES
(1, 1, @cc_stu1_id, 'Team Lead & Full-Stack Developer'),
(2, 2, @cc_stu1_id, 'Logistics & Digital Media Volunteer'),
(3, 3, @cc_stu1_id, 'Lead Systems Architect');

-- 8. Seed Itemized Budget Requests (Liquidated, OSA_Approved, Adviser_Approved, Draft)
INSERT IGNORE INTO `club_budget_requests` (`id`, `club_id`, `event_id`, `title`, `purpose`, `requested_amount`, `approved_amount`, `actual_spent`, `needed_date`, `status`, `submitted_by`, `adviser_reviewed_by`, `adviser_reviewed_at`, `osa_reviewed_by`, `osa_reviewed_at`, `liquidated_by`, `liquidated_at`, `remarks`) VALUES
(1, 1, 1, 'BCP Annual Tech Summit & Web Dev Bootcamp Budget', 'Venue sound equipment, speaker tokens, printed certificates, and participant workshop kits.', 18500.00, 18000.00, 17450.00, DATE_SUB(CURDATE(), INTERVAL 18 DAY), 'Liquidated', @cc_adv1_id, @cc_adv1_id, DATE_SUB(NOW(), INTERVAL 30 DAY), @cc_osa_id, DATE_SUB(NOW(), INTERVAL 26 DAY), @cc_adv1_id, DATE_SUB(NOW(), INTERVAL 12 DAY), 'All official receipts submitted; PHP 550.00 unspent balance returned to Finance.'),
(2, 2, 5, 'Campus Blood Donation & Wellness Drive Supplies', 'Donor recovery refreshments, Red Cross logistics, sanitation kits, and directional signage.', 12000.00, 12000.00, NULL, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'OSA_Approved', @cc_adv2_id, @cc_adv2_id, DATE_SUB(NOW(), INTERVAL 8 DAY), @cc_osa_id, DATE_SUB(NOW(), INTERVAL 4 DAY), NULL, NULL, 'Approved for disbursement prior to drive date.'),
(3, 1, 4, 'Intercollegiate Coding Challenge Qualifiers', 'Lab workstation network switches, judge honoraria, and competition medals.', 9800.00, NULL, NULL, DATE_ADD(CURDATE(), INTERVAL 9 DAY), 'Adviser_Approved', @cc_adv1_id, @cc_adv1_id, DATE_SUB(NOW(), INTERVAL 2 DAY), NULL, NULL, NULL, NULL, 'Reviewed and forwarded for OSA Administrator approval.'),
(4, 3, 6, 'Founders Week Business Pitch & Expo', 'Exhibit booth panels, pitch timers, and startup showcase materials.', 15200.00, NULL, NULL, DATE_ADD(CURDATE(), INTERVAL 25 DAY), 'Draft', @cc_adv2_id, NULL, NULL, NULL, NULL, NULL, NULL, 'Draft budget proposal awaiting final adviser endorsement.');

INSERT IGNORE INTO `club_budget_items` (`id`, `budget_request_id`, `item_name`, `quantity`, `unit_cost`, `subtotal`) VALUES
(1, 1, 'Guest Industry Speaker Honoraria & Plaques', 3, 2000.00, 6000.00),
(2, 1, 'Workshop Printed Kits & Certificates (150 pax)', 150, 45.00, 6750.00),
(3, 1, 'Event Meals & Refreshments for Facilitators', 25, 230.00, 5750.00),
(4, 2, 'Donor Recovery Meals & Electrolyte Drinks', 80, 95.00, 7600.00),
(5, 2, 'Medical Sanitation Kits & Safety Supplies', 10, 290.00, 2900.00),
(6, 2, 'Tarpaulin Banners & Directional Signage', 3, 500.00, 1500.00),
(7, 3, 'Competition Medals & Winner Trophies', 12, 350.00, 4200.00),
(8, 3, 'Network Patch Cables & Backup Peripherals', 1, 2600.00, 2600.00),
(9, 3, 'Panel Judge Tokens & Refreshments', 4, 750.00, 3000.00),
(10, 4, 'Modular Startup Exhibit Booth Panels', 8, 1400.00, 11200.00),
(11, 4, 'Printed Pitch Program Brochures', 200, 20.00, 4000.00);

-- 9. Seed Inter-Club Communication Threads & Messages
INSERT IGNORE INTO `interclub_threads` (`id`, `subject`, `sender_club_id`, `sender_user_id`, `thread_type`, `is_broadcast`, `status`, `created_at`, `updated_at`) VALUES
(1, 'BCP Foundation Week — Joint Club Showcase Coordination', NULL, @cc_osa_id, 'Official Notice', 1, 'Open', DATE_SUB(NOW(), INTERVAL 3 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY)),
(2, 'Joint Digital Literacy & Civic Outreach Collaboration', 1, @cc_adv1_id, 'Collaboration', 0, 'Open', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY)),
(3, 'Shared Stage & Technical Support for Founders Demo Day', 3, @cc_adv2_id, 'Joint Event', 0, 'Open', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY));

INSERT IGNORE INTO `interclub_recipients` (`id`, `thread_id`, `target_club_id`, `is_read`, `read_at`) VALUES
(1, 1, 1, 1, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(2, 1, 2, 1, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(3, 1, 3, 0, NULL),
(4, 1, 4, 0, NULL),
(5, 1, 5, 0, NULL),
(6, 2, 2, 1, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(7, 3, 4, 0, NULL);

INSERT IGNORE INTO `interclub_messages` (`id`, `thread_id`, `sender_club_id`, `sender_user_id`, `message`, `sent_at`) VALUES
(1, 1, NULL, @cc_osa_id, 'Good day Club Advisers and Student Leaders! Please submit your booth requirements, finalized event schedules, and verified member counts for BCP Foundation Week on or before Friday.', DATE_SUB(NOW(), INTERVAL 3 DAY)),
(2, 1, 1, @cc_adv1_id, 'Noted, Office of Student Affairs! Computing & Innovation Society has finalized our interactive AI & web project booth layout and student volunteer roster.', DATE_SUB(NOW(), INTERVAL 2 DAY)),
(3, 2, 1, @cc_adv1_id, 'Hello Civic Service & Red Cross Youth team! Our officers would love to co-host a Saturday Basic Digital Literacy workshop alongside your next Barangay Kaligayahan outreach.', DATE_SUB(NOW(), INTERVAL 2 DAY)),
(4, 2, 2, @cc_adv2_id, 'We would be glad to collaborate! Let us align our volunteer headcount and share transport logistics during next week''s planning sync.', DATE_SUB(NOW(), INTERVAL 1 DAY)),
(5, 3, 3, @cc_adv2_id, 'Hi Cultural Guild team — would your stage technical crew be available to assist with lighting and audio transitions during our Founders Week Demo Day?', DATE_SUB(NOW(), INTERVAL 2 DAY));

-- 10. Seed Volunteer Drives & Volunteer Hour Logs
INSERT IGNORE INTO `volunteer_opportunities` (`id`, `club_id`, `event_id`, `title`, `description`, `service_date`, `location`, `max_hours`, `status`, `created_by`) VALUES
(1, 2, 5, 'Campus Blood Donation Drive — Donor Usher & Registration', 'Assist Red Cross nurses with student donor intake, queuing, and post-donation refreshment care.', DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'BCP Covered Court', 4.00, 'Open', @cc_adv2_id),
(2, 1, NULL, 'Freshmen Coding Clinic — Peer Lab Mentors', 'Guide first-year BSIT students through HTML, CSS, Git basics, and database design exercises.', DATE_ADD(CURDATE(), INTERVAL 6 DAY), 'CCS Computer Lab 302', 3.00, 'Open', @cc_adv1_id),
(3, 2, NULL, 'Novaliches Community Clean-Up & Eco-Drive', 'Saturday morning neighborhood clean-up, waste segregation campaign, and seedling distribution.', DATE_ADD(CURDATE(), INTERVAL 20 DAY), 'Brgy. Kaligayahan Plaza', 4.50, 'Open', @cc_adv2_id);

INSERT IGNORE INTO `volunteer_hour_logs` (`id`, `opportunity_id`, `club_id`, `user_id`, `activity_title`, `service_date`, `hours_logged`, `proof_notes`, `status`, `verified_by`, `verified_at`, `remarks`) VALUES
(1, NULL, 2, @cc_stu1_id, 'Barangay Kaligayahan Community Literacy & Outreach', DATE_SUB(CURDATE(), INTERVAL 11 DAY), 4.00, 'Facilitated elementary reading tables and assisted with school kit distribution.', 'Verified', @cc_adv2_id, DATE_SUB(NOW(), INTERVAL 10 DAY), 'Attendance confirmed against signed outreach logbook.'),
(2, NULL, 1, @cc_stu1_id, 'Tech Summit Registration & Technical Setup Crew', DATE_SUB(CURDATE(), INTERVAL 18 DAY), 3.00, 'Managed projector setup, check-in desk, and attendee Wi-Fi support.', 'Verified', @cc_adv1_id, DATE_SUB(NOW(), INTERVAL 17 DAY), 'Verified by Faculty Adviser.'),
(3, 2, 1, @cc_stu1_id, 'Peer Lab Tutoring — Intro to Web Security', DATE_SUB(CURDATE(), INTERVAL 1 DAY), 2.50, 'Assisted 14 freshmen students with PDO prepared statement lab exercises.', 'Pending', NULL, NULL, NULL);

-- 11. Seed Activity Audit Logs & Notifications
INSERT IGNORE INTO `club_activity_logs` (`id`, `club_id`, `event_id`, `actor_user_id`, `action_type`, `title`, `summary`, `remarks`, `turnout_present`, `turnout_total`, `logged_at`) VALUES
(1, 1, 1, @cc_adv1_id, 'Post_Event_Report', 'Post-Event Report: BCP Annual Tech Summit & Web Dev Bootcamp', 'Successfully conducted full-day engineering bootcamp with high student engagement and completed hands-on capstone demos.', '142 certificates issued; 18 student teams formed for the regional hackathon.', 142, 150, DATE_SUB(NOW(), INTERVAL 18 DAY)),
(2, 2, 2, @cc_adv2_id, 'Post_Event_Report', 'Post-Event Report: Barangay Kaligayahan Community Literacy & Outreach', 'Delivered literacy tutorials, hygiene kits, and basic first-aid orientation to local youth beneficiaries.', '65 elementary learners assisted; barangay commendation received.', 65, 70, DATE_SUB(NOW(), INTERVAL 11 DAY)),
(3, 1, NULL, @cc_osa_id, 'Achievement', 'Verified Regional Award: NCR Intercollegiate Software Innovation Hackathon', 'Recorded 1st Place Regional Hackathon win and credited participating student developers.', 'Added to verified student co-curricular portfolios.', 3, 3, DATE_SUB(NOW(), INTERVAL 14 DAY)),
(4, 2, NULL, @cc_adv2_id, 'Volunteer', 'Verified Student Volunteer Hours — Barangay Outreach', 'Reviewed and certified student community service hours for outreach volunteers.', 'Verified hours credited to student service ledgers.', 12, 12, DATE_SUB(NOW(), INTERVAL 10 DAY)),
(5, 2, 5, @cc_osa_id, 'Budget', 'Approved Budget Proposal: Campus Blood Donation & Wellness Drive Supplies', 'OSA Administrator approved PHP 12,000.00 civic service supply allocation.', 'Ready for procurement and liquidation after event completion.', 80, 80, DATE_SUB(NOW(), INTERVAL 4 DAY)),
(6, 1, 3, @cc_adv1_id, 'Event_Published', 'Published Event: General Assembly & AI Engineering Seminar', 'Opened event registration and live attendance session (Code: AISEM26).', 'Student participants approved and notified.', 85, 90, DATE_SUB(NOW(), INTERVAL 3 DAY)),
(7, 3, NULL, @cc_adv2_id, 'Meeting', 'General Assembly & Q2 Startup Planning Meeting', 'Aligned student startup teams on pitch deck rubric and mentor consultation slots.', '10 student teams confirmed for Demo Day draft schedule.', 38, 45, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(8, 1, NULL, @cc_adv1_id, 'Election', 'Finalized AY 2026-2027 Executive Board Election', 'Certified election tallies and synchronized elected student officers to club roster.', 'Executive Board formally inducted.', 46, 50, DATE_SUB(NOW(), INTERVAL 39 DAY));

INSERT IGNORE INTO `cocurricular_notifications` (`id`, `user_id`, `title`, `message`, `type`, `related_id`, `related_module`, `destination_url`, `is_read`, `created_at`) VALUES
(1, @cc_stu1_id, 'Live Attendance Open: General Assembly & AI Engineering Seminar', 'Attendance check-in is now open at AVR Room 204. Use attendance code AISEM26 to record your presence.', 'attendance_open', 3, 'cocurricular', '/modules/cocurricular/pages/student-attendance.php', 0, NOW()),
(2, @cc_stu1_id, 'Voting Now Open: Civic Corps Officer Election', 'Cast your ballot for BCP Civic Service & Red Cross Youth AY 2026-2027 officers before the deadline.', 'election_open', 2, 'cocurricular', '/modules/cocurricular/pages/club-officer-elections.php', 0, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(3, @cc_stu1_id, 'Club Achievement Verified on Your Portfolio', 'Your team''s 1st Place win at NCR Intercollegiate Software Innovation Hackathon is now verified.', 'achievement_verified', 1, 'cocurricular', '/modules/cocurricular/pages/student-portfolio.php', 1, DATE_SUB(NOW(), INTERVAL 14 DAY)),
(4, @cc_adv1_id, 'Pending Volunteer Hours Awaiting Verification', 'A student submitted 2.50 volunteer hours for Peer Lab Tutoring — Intro to Web Security.', 'volunteer_pending', 3, 'cocurricular', '/modules/cocurricular/pages/volunteer-hour-tracking.php', 0, DATE_SUB(NOW(), INTERVAL 1 DAY)),
(5, @cc_osa_id, 'Budget Proposal Forwarded for OSA Approval', 'Intercollegiate Coding Challenge Qualifiers (PHP 9,800.00) has been endorsed by the Faculty Adviser.', 'budget_review', 3, 'cocurricular', '/modules/cocurricular/pages/budget-requests.php', 0, DATE_SUB(NOW(), INTERVAL 2 DAY)),
(6, @cc_osa_id, 'New Club Accreditation Pending Review', 'BCP Campus Journalism & Media Circle is awaiting final OSA accreditation review.', 'club_pending', 6, 'cocurricular', '/modules/cocurricular/pages/club-registration-portal.php', 0, DATE_SUB(NOW(), INTERVAL 3 DAY));

SET FOREIGN_KEY_CHECKS = 1;
