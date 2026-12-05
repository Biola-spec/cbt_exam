-- Add admin-configurable access windows per exam subject.
SET @has_subject_availability_start = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_subjects' AND COLUMN_NAME = 'availability_start'
);
SET @subject_availability_start_sql = IF(@has_subject_availability_start = 0,
    'ALTER TABLE exam_subjects ADD COLUMN availability_start DATETIME NULL AFTER time_limit',
    'SELECT 1');
PREPARE subject_availability_start_stmt FROM @subject_availability_start_sql;
EXECUTE subject_availability_start_stmt;
DEALLOCATE PREPARE subject_availability_start_stmt;

SET @has_subject_availability_end = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exam_subjects' AND COLUMN_NAME = 'availability_end'
);
SET @subject_availability_end_sql = IF(@has_subject_availability_end = 0,
    'ALTER TABLE exam_subjects ADD COLUMN availability_end DATETIME NULL AFTER availability_start',
    'SELECT 1');
PREPARE subject_availability_end_stmt FROM @subject_availability_end_sql;
EXECUTE subject_availability_end_stmt;
DEALLOCATE PREPARE subject_availability_end_stmt;

-- If the previous exam-level schedule columns exist, copy each window to its subjects without overwriting a subject-specific value.
SET @has_legacy_exam_schedule = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams'
      AND COLUMN_NAME IN ('availability_start', 'availability_end')
);
SET @copy_exam_schedule_sql = IF(@has_legacy_exam_schedule = 2,
    'UPDATE exam_subjects es JOIN exams e ON e.id=es.exam_id SET es.availability_start=e.availability_start, es.availability_end=e.availability_end WHERE es.availability_start IS NULL AND es.availability_end IS NULL AND e.availability_start IS NOT NULL AND e.availability_end IS NOT NULL',
    'SELECT 1');
PREPARE copy_exam_schedule_stmt FROM @copy_exam_schedule_sql;
EXECUTE copy_exam_schedule_stmt;
DEALLOCATE PREPARE copy_exam_schedule_stmt;
