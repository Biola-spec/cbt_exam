-- Full Group Exam Feature Migration (idempotent, safe for online/cPanel phpMyAdmin)
-- Group exams work by grouping EXISTING `exam_subjects` rows for a chosen class
-- into a single tabbed JAMB-style sitting, without creating duplicate exams.
-- Other classes whose subjects are not moved into a group continue taking exams normally.

-- 1. Ensure required columns exist on `exam_subjects`
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_subjects' AND COLUMN_NAME = 'availability_start');
SET @sql = IF(@has_col = 0, 'ALTER TABLE `exam_subjects` ADD COLUMN `availability_start` DATETIME NULL AFTER `time_limit`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_subjects' AND COLUMN_NAME = 'availability_end');
SET @sql = IF(@has_col = 0, 'ALTER TABLE `exam_subjects` ADD COLUMN `availability_end` DATETIME NULL AFTER `availability_start`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_subjects' AND COLUMN_NAME = 'show_calculator');
SET @sql = IF(@has_col = 0, 'ALTER TABLE `exam_subjects` ADD COLUMN `show_calculator` TINYINT(1) NULL DEFAULT 0 AFTER `availability_end`', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. Group Exam Tables
CREATE TABLE IF NOT EXISTS `exam_groups` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `exam_id` INT(11) NULL DEFAULT NULL,
  `title` VARCHAR(255) NOT NULL,
  `group_code` VARCHAR(32) DEFAULT NULL,
  `description` TEXT DEFAULT NULL,
  `class_id` INT(11) NOT NULL,
  `duration_minutes` INT(11) NOT NULL,
  `availability_start` DATETIME NOT NULL,
  `availability_end` DATETIME NOT NULL,
  `show_calculator` TINYINT(1) NOT NULL DEFAULT 0,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` INT(11) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exam_groups_exam` (`exam_id`),
  UNIQUE KEY `uq_exam_groups_code` (`group_code`),
  KEY `idx_exam_groups_class_enabled` (`class_id`, `is_enabled`),
  KEY `idx_exam_groups_window` (`availability_start`, `availability_end`),
  KEY `idx_exam_groups_creator` (`created_by`),
  CONSTRAINT `fk_exam_groups_exam` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_exam_groups_class` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_exam_groups_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- If an older version created `exam_groups.exam_id` as NOT NULL, relax it safely.
ALTER TABLE `exam_groups` MODIFY `exam_id` INT(11) NULL DEFAULT NULL;

-- Ensure `exam_groups.group_code` exists on existing installations.
SET @has_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_groups' AND COLUMN_NAME = 'group_code');
SET @sql = IF(@has_col = 0, 'ALTER TABLE `exam_groups` ADD COLUMN `group_code` VARCHAR(32) NULL AFTER `title`, ADD UNIQUE KEY `uq_exam_groups_code` (`group_code`)', 'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS `exam_group_items` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `group_id` INT(11) NOT NULL,
  `exam_subject_id` INT(11) NOT NULL,
  `question_count` INT(11) NOT NULL,
  `tab_order` INT(11) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_item_membership` (`group_id`, `exam_subject_id`),
  KEY `idx_group_item_subject` (`exam_subject_id`),
  KEY `idx_group_items_group_order` (`group_id`, `tab_order`),
  CONSTRAINT `fk_group_items_group` FOREIGN KEY (`group_id`) REFERENCES `exam_groups` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_group_items_exam_subject` FOREIGN KEY (`exam_subject_id`) REFERENCES `exam_subjects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `exam_group_attempts` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `group_id` INT(11) NOT NULL,
  `student_id` INT(11) NOT NULL,
  `started_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `submitted_at` DATETIME DEFAULT NULL,
  `status` ENUM('in_progress','submitted','auto_submitted') NOT NULL DEFAULT 'in_progress',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_attempt_student` (`group_id`, `student_id`),
  KEY `idx_group_attempts_expiry` (`status`, `expires_at`),
  KEY `idx_group_attempts_student` (`student_id`),
  CONSTRAINT `fk_group_attempts_group` FOREIGN KEY (`group_id`) REFERENCES `exam_groups` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_group_attempts_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `exam_group_attempt_questions` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `group_attempt_id` INT(11) NOT NULL,
  `attempt_id` INT(11) NOT NULL,
  `question_id` INT(11) NOT NULL,
  `display_order` INT(11) NOT NULL,
  `option_order` VARCHAR(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_group_q_attempt_question` (`attempt_id`, `question_id`),
  UNIQUE KEY `uq_group_q_attempt_order` (`attempt_id`, `display_order`),
  KEY `idx_group_q_group_attempt` (`group_attempt_id`),
  CONSTRAINT `fk_group_q_group_attempt` FOREIGN KEY (`group_attempt_id`) REFERENCES `exam_group_attempts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_group_q_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `exam_attempts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_group_q_question` FOREIGN KEY (`question_id`) REFERENCES `questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Link existing per-subject attempts to their group sitting
SET @has_group_attempt_col = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_attempts' AND COLUMN_NAME = 'group_attempt_id'
);
SET @add_group_attempt_col_sql = IF(@has_group_attempt_col = 0,
  'ALTER TABLE `exam_attempts` ADD COLUMN `group_attempt_id` INT(11) NULL AFTER `exam_subject_id`, ADD KEY `idx_exam_attempts_group_attempt` (`group_attempt_id`), ADD CONSTRAINT `fk_exam_attempts_group_attempt` FOREIGN KEY (`group_attempt_id`) REFERENCES `exam_group_attempts` (`id`) ON DELETE SET NULL',
  'SELECT 1');
PREPARE add_group_attempt_col_stmt FROM @add_group_attempt_col_sql;
EXECUTE add_group_attempt_col_stmt;
DEALLOCATE PREPARE add_group_attempt_col_stmt;
