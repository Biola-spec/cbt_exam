-- Add the class teacher's required approval comment to existing result periods.
SET @has_submission_comment = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'result_periods' AND COLUMN_NAME = 'submission_comment'
);
SET @submission_comment_sql = IF(@has_submission_comment = 0,
    'ALTER TABLE result_periods ADD COLUMN submission_comment TEXT NULL AFTER submitted_at',
    'SELECT 1');
PREPARE submission_comment_stmt FROM @submission_comment_sql;
EXECUTE submission_comment_stmt;
DEALLOCATE PREPARE submission_comment_stmt;

SET @has_score_submission_comment = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'term_scores' AND COLUMN_NAME = 'submission_comment'
);
SET @score_submission_comment_sql = IF(@has_score_submission_comment = 0,
    'ALTER TABLE term_scores ADD COLUMN submission_comment TEXT NULL AFTER release_status',
    'SELECT 1');
PREPARE score_submission_comment_stmt FROM @score_submission_comment_sql;
EXECUTE score_submission_comment_stmt;
DEALLOCATE PREPARE score_submission_comment_stmt;
