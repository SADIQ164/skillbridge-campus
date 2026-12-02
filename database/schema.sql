-- ============================================================================
-- SkillBridge Campus - Relational MySQL Database Schema
-- Minimum Supported Database Version: MySQL 8.0.16+ (or MariaDB 10.4+ in XAMPP)
-- Strictly 10 Core Tables and 15 Foreign Key Relationships
-- Safe for normal installation (uses CREATE TABLE IF NOT EXISTS; no DROP TABLE)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `skillbridge_campus`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `skillbridge_campus`;

-- ----------------------------------------------------------------------------
-- TABLE 1: users
-- Stores Students and Administrators. student_id, department, and level are
-- required for Students at registration and nullable for Administrator accounts.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `user_id` INT NOT NULL AUTO_INCREMENT,
  `student_id` VARCHAR(30) NULL,
  `full_name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(100) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `phone` VARCHAR(20) NULL,
  `department` VARCHAR(100) NULL,
  `level` VARCHAR(20) NULL,
  `role` VARCHAR(20) NOT NULL DEFAULT 'Student',
  `account_status` VARCHAR(20) NOT NULL DEFAULT 'Active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uq_users_student_id` (`student_id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role_status` (`role`, `account_status`),
  CONSTRAINT `chk_users_role`
    CHECK (`role` IN ('Student', 'Administrator')),
  CONSTRAINT `chk_users_account_status`
    CHECK (`account_status` IN ('Active', 'Inactive', 'Suspended'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 2: skill_categories
-- Managed exclusively by Administrators. Supports deactivation instead of
-- deleting categories referenced by existing skills or listings.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `skill_categories` (
  `category_id` INT NOT NULL AUTO_INCREMENT,
  `category_name` VARCHAR(100) NOT NULL,
  `description` TEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'Active',
  PRIMARY KEY (`category_id`),
  UNIQUE KEY `uq_skill_categories_name` (`category_name`),
  KEY `idx_skill_categories_status` (`status`),
  CONSTRAINT `chk_skill_categories_status`
    CHECK (`status` IN ('Active', 'Inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 3: skills
-- Catalog of skills inside categories. Prevents duplicate skill names within
-- the same category.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `skills` (
  `skill_id` INT NOT NULL AUTO_INCREMENT,
  `category_id` INT NOT NULL,
  `skill_name` VARCHAR(100) NOT NULL,
  `description` TEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'Active',
  PRIMARY KEY (`skill_id`),
  UNIQUE KEY `uq_skills_category_name` (`category_id`, `skill_name`),
  KEY `idx_skills_name` (`skill_name`),
  KEY `idx_skills_status` (`status`),
  CONSTRAINT `chk_skills_status`
    CHECK (`status` IN ('Active', 'Inactive')),
  -- FK 1: skill_categories.category_id -> skills.category_id
  CONSTRAINT `fk_skills_category`
    FOREIGN KEY (`category_id`) REFERENCES `skill_categories` (`category_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 4: student_skill_listings
-- Skills offered by students. UNIQUE(user_id, skill_id) enforces one listing
-- per student per skill; deactivated listings can be reactivated in place.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `student_skill_listings` (
  `listing_id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `skill_id` INT NOT NULL,
  `proficiency_level` VARCHAR(30) NOT NULL,
  `description` TEXT NULL,
  `availability` VARCHAR(100) NULL,
  `accepts_open_learning` BOOLEAN NOT NULL DEFAULT TRUE,
  `accepts_skill_exchange` BOOLEAN NOT NULL DEFAULT FALSE,
  `status` VARCHAR(20) NOT NULL DEFAULT 'Active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`listing_id`),
  UNIQUE KEY `uq_listings_user_skill` (`user_id`, `skill_id`),
  KEY `idx_listings_skill_status` (`skill_id`, `status`),
  KEY `idx_listings_user_status` (`user_id`, `status`),
  CONSTRAINT `chk_listings_proficiency`
    CHECK (`proficiency_level` IN ('Beginner', 'Intermediate', 'Advanced')),
  CONSTRAINT `chk_listings_status`
    CHECK (`status` IN ('Active', 'Inactive', 'Suspended')),
  CONSTRAINT `chk_listings_arrangement`
    CHECK (`accepts_open_learning` = 1 OR `accepts_skill_exchange` = 1),
  -- FK 2: skills.skill_id -> student_skill_listings.skill_id
  CONSTRAINT `fk_listings_skill`
    FOREIGN KEY (`skill_id`) REFERENCES `skills` (`skill_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  -- FK 3: users.user_id -> student_skill_listings.user_id
  CONSTRAINT `fk_listings_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 5: learning_requests
-- Supports Open Learning (offered_listing_id IS NULL, no listing required)
-- and Skill Exchange (offered_listing_id IS NOT NULL).
-- active_lock_key enforces max one active request (Pending, Accepted, In Progress)
-- per (requester_id, listing_id) while allowing new requests after Rejected,
-- Cancelled, or Completed.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `learning_requests` (
  `request_id` INT NOT NULL AUTO_INCREMENT,
  `requester_id` INT NOT NULL,
  `listing_id` INT NOT NULL,
  `offered_listing_id` INT NULL,
  `request_type` VARCHAR(20) NOT NULL,
  `request_message` TEXT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'Pending',
  `active_lock_key` VARCHAR(64)
    GENERATED ALWAYS AS (
      CASE
        WHEN `status` IN ('Pending', 'Accepted', 'In Progress')
          THEN CONCAT(`requester_id`, ':', `listing_id`)
        ELSE NULL
      END
    ) STORED,
  `request_date` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `uq_requests_active_lock` (`active_lock_key`),
  KEY `idx_requests_requester_status` (`requester_id`, `status`),
  KEY `idx_requests_listing_status` (`listing_id`, `status`),
  KEY `idx_requests_offered_listing` (`offered_listing_id`),
  CONSTRAINT `chk_requests_type`
    CHECK (`request_type` IN ('Open Learning', 'Skill Exchange')),
  CONSTRAINT `chk_requests_status`
    CHECK (`status` IN ('Pending', 'Accepted', 'Rejected', 'In Progress', 'Completed', 'Cancelled')),
  CONSTRAINT `chk_requests_offered_rule`
    CHECK (
      (`request_type` = 'Open Learning' AND `offered_listing_id` IS NULL) OR
      (`request_type` = 'Skill Exchange' AND `offered_listing_id` IS NOT NULL)
    ),
  CONSTRAINT `chk_requests_distinct_listings`
    CHECK (`offered_listing_id` IS NULL OR `offered_listing_id` <> `listing_id`),
  -- FK 4: users.user_id -> learning_requests.requester_id
  CONSTRAINT `fk_requests_requester`
    FOREIGN KEY (`requester_id`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  -- FK 5: student_skill_listings.listing_id -> learning_requests.listing_id
  CONSTRAINT `fk_requests_listing`
    FOREIGN KEY (`listing_id`) REFERENCES `student_skill_listings` (`listing_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  -- FK 6: student_skill_listings.listing_id -> learning_requests.offered_listing_id
  CONSTRAINT `fk_requests_offered_listing`
    FOREIGN KEY (`offered_listing_id`) REFERENCES `student_skill_listings` (`listing_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 6: learning_sessions
-- Multiple sessions can belong to one accepted/in-progress learning_request.
-- Includes in-table change/cancellation proposal fields so agreed sessions
-- cannot be overwritten unilaterally without the other participant's approval.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `learning_sessions` (
  `session_id` INT NOT NULL AUTO_INCREMENT,
  `request_id` INT NOT NULL,
  `session_date` DATE NOT NULL,
  `start_time` TIME NOT NULL,
  `end_time` TIME NOT NULL,
  `session_mode` VARCHAR(20) NOT NULL,
  `session_status` VARCHAR(20) NOT NULL DEFAULT 'Scheduled',
  `meeting_link` VARCHAR(255) NULL,
  `location_details` VARCHAR(255) NULL,
  `change_type` VARCHAR(20) NULL,
  `proposed_date` DATE NULL,
  `proposed_start_time` TIME NULL,
  `proposed_end_time` TIME NULL,
  `proposed_mode` VARCHAR(20) NULL,
  `proposed_meeting_link` VARCHAR(255) NULL,
  `proposed_location_details` VARCHAR(255) NULL,
  `change_reason` TEXT NULL,
  `change_requested_by` INT NULL,
  `change_request_status` VARCHAR(20) NOT NULL DEFAULT 'None',
  PRIMARY KEY (`session_id`),
  KEY `idx_sessions_request_status` (`request_id`, `session_status`),
  KEY `idx_sessions_date` (`session_date`, `session_status`),
  KEY `idx_sessions_change_requester` (`change_requested_by`),
  CONSTRAINT `chk_sessions_mode`
    CHECK (`session_mode` IN ('Online', 'Physical')),
  CONSTRAINT `chk_sessions_status`
    CHECK (`session_status` IN ('Scheduled', 'In Progress', 'Completed', 'Cancelled')),
  CONSTRAINT `chk_sessions_time_range`
    CHECK (`end_time` > `start_time`),
  CONSTRAINT `chk_sessions_change_type`
    CHECK (`change_type` IS NULL OR `change_type` IN ('Reschedule', 'Cancel')),
  CONSTRAINT `chk_sessions_proposed_mode`
    CHECK (`proposed_mode` IS NULL OR `proposed_mode` IN ('Online', 'Physical')),
  CONSTRAINT `chk_sessions_change_status`
    CHECK (`change_request_status` IN ('None', 'Pending', 'Approved', 'Rejected')),
  CONSTRAINT `chk_sessions_proposed_time_range`
    CHECK (
      `proposed_start_time` IS NULL OR
      `proposed_end_time` IS NULL OR
      `proposed_end_time` > `proposed_start_time`
    ),
  -- FK 7: learning_requests.request_id -> learning_sessions.request_id
  CONSTRAINT `fk_sessions_request`
    FOREIGN KEY (`request_id`) REFERENCES `learning_requests` (`request_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 7: reviews
-- Immediate post-session reviews (eligible as soon as session_status = 'Completed').
-- One review per recipient per completed session; no self-reviews.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `reviews` (
  `review_id` INT NOT NULL AUTO_INCREMENT,
  `session_id` INT NOT NULL,
  `reviewer_id` INT NOT NULL,
  `recipient_id` INT NOT NULL,
  `rating` INT NOT NULL,
  `comment` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`review_id`),
  UNIQUE KEY `uq_reviews_session_pair` (`session_id`, `reviewer_id`, `recipient_id`),
  KEY `idx_reviews_recipient` (`recipient_id`, `created_at`),
  CONSTRAINT `chk_reviews_rating`
    CHECK (`rating` BETWEEN 1 AND 5),
  CONSTRAINT `chk_reviews_distinct_users`
    CHECK (`reviewer_id` <> `recipient_id`),
  -- FK 8: learning_sessions.session_id -> reviews.session_id
  CONSTRAINT `fk_reviews_session`
    FOREIGN KEY (`session_id`) REFERENCES `learning_sessions` (`session_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  -- FK 9: users.user_id -> reviews.reviewer_id
  CONSTRAINT `fk_reviews_reviewer`
    FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  -- FK 10: users.user_id -> reviews.recipient_id
  CONSTRAINT `fk_reviews_recipient`
    FOREIGN KEY (`recipient_id`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 8: notifications
-- In-app notifications for all platform lifecycle and moderation events.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notifications` (
  `notification_id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `message` TEXT NOT NULL,
  `notification_type` VARCHAR(50) NOT NULL,
  `is_read` BOOLEAN NOT NULL DEFAULT FALSE,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`notification_id`),
  KEY `idx_notifications_user_read` (`user_id`, `is_read`, `created_at`),
  -- FK 11: users.user_id -> notifications.user_id
  CONSTRAINT `fk_notifications_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 9: skill_verifications
-- Optional skill verification records. Latest record determines Verified badge.
-- Evidence files are stored outside the public web root.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `skill_verifications` (
  `verification_id` INT NOT NULL AUTO_INCREMENT,
  `listing_id` INT NOT NULL,
  `reviewed_by` INT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'Pending',
  `evidence_path` VARCHAR(255) NOT NULL,
  `evidence_notes` TEXT NULL,
  `verification_date` TIMESTAMP NULL,
  `remarks` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`verification_id`),
  KEY `idx_verifications_listing_latest` (`listing_id`, `verification_id`),
  KEY `idx_verifications_status` (`status`, `created_at`),
  KEY `idx_verifications_reviewer` (`reviewed_by`),
  CONSTRAINT `chk_verifications_status`
    CHECK (`status` IN ('Pending', 'Approved', 'Rejected')),
  -- FK 12: student_skill_listings.listing_id -> skill_verifications.listing_id
  CONSTRAINT `fk_verifications_listing`
    FOREIGN KEY (`listing_id`) REFERENCES `student_skill_listings` (`listing_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  -- FK 13: users.user_id -> skill_verifications.reviewed_by
  CONSTRAINT `fk_verifications_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- TABLE 10: user_reports
-- Student misconduct reports investigated by Administrators.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_reports` (
  `report_id` INT NOT NULL AUTO_INCREMENT,
  `reporter_id` INT NOT NULL,
  `reported_user_id` INT NOT NULL,
  `reason` VARCHAR(100) NOT NULL,
  `description` TEXT NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'Pending',
  `reviewed_by` INT NULL,
  `admin_notes` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`report_id`),
  KEY `idx_reports_status_created` (`status`, `created_at`),
  KEY `idx_reports_reported_user` (`reported_user_id`),
  KEY `idx_reports_reviewed_by` (`reviewed_by`),
  CONSTRAINT `chk_reports_status`
    CHECK (`status` IN ('Pending', 'Under Review', 'Resolved', 'Dismissed')),
  CONSTRAINT `chk_reports_distinct_users`
    CHECK (`reporter_id` <> `reported_user_id`),
  -- FK 14: users.user_id -> user_reports.reporter_id
  CONSTRAINT `fk_reports_reporter`
    FOREIGN KEY (`reporter_id`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  -- FK 15: users.user_id -> user_reports.reported_user_id
  CONSTRAINT `fk_reports_reported_user`
    FOREIGN KEY (`reported_user_id`) REFERENCES `users` (`user_id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
