-- Optional idempotent migration to store Nigerian 4-Figure Table toggle in the database.
-- Safe to run multiple times on MySQL / MariaDB (cPanel phpMyAdmin).

SET @has_es_4fig = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_subjects' AND COLUMN_NAME = 'show_four_figure_table'
);
SET @sql_es_4fig = IF(@has_es_4fig = 0,
    'ALTER TABLE `exam_subjects` ADD COLUMN `show_four_figure_table` TINYINT(1) NOT NULL DEFAULT 0 AFTER `show_calculator`',
    'SELECT 1');
PREPARE s1 FROM @sql_es_4fig; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @has_eg_4fig = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_groups' AND COLUMN_NAME = 'show_four_figure_table'
);
SET @sql_eg_4fig = IF(@has_eg_4fig = 0,
    'ALTER TABLE `exam_groups` ADD COLUMN `show_four_figure_table` TINYINT(1) NOT NULL DEFAULT 0 AFTER `show_calculator`',
    'SELECT 1');
PREPARE s2 FROM @sql_eg_4fig; EXECUTE s2; DEALLOCATE PREPARE s2;
