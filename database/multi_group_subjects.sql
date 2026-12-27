-- Allow the same exam subject to be included in more than one group.
-- Existing memberships and student attempts are retained.
SET @db = DATABASE();
SET @has_idx = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='exam_group_items' AND INDEX_NAME='idx_group_item_subject');
SET @sql = IF(@has_idx=0, 'ALTER TABLE exam_group_items ADD INDEX idx_group_item_subject (exam_subject_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_idx = (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='exam_group_items' AND INDEX_NAME='uq_group_item_membership');
SET @sql = IF(@has_idx=0, 'ALTER TABLE exam_group_items ADD UNIQUE KEY uq_group_item_membership (group_id, exam_subject_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Remove any single-column unique index on exam_subject_id.
SET @old_idx = (SELECT INDEX_NAME FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=@db AND TABLE_NAME='exam_group_items' AND NON_UNIQUE=0
  GROUP BY INDEX_NAME HAVING COUNT(*)=1 AND MAX(COLUMN_NAME)='exam_subject_id' LIMIT 1);
SET @sql = IF(@old_idx IS NULL, 'SELECT 1', CONCAT('ALTER TABLE exam_group_items DROP INDEX `', REPLACE(@old_idx,'`','``'), '`'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
