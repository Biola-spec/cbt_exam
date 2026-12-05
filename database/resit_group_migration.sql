-- Run after resit_workflow.sql. This script adds missing subject schedule columns.
-- Consolidates previously approved individual resit papers into one shared
-- exam subject per original class/subject while retaining old attempt IDs.

SET @has_legacy_resit_exam_subject_id = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'resit_requests'
      AND COLUMN_NAME = 'legacy_resit_exam_subject_id'
);
SET @legacy_resit_subject_sql = IF(@has_legacy_resit_exam_subject_id = 0,
    'ALTER TABLE resit_requests ADD COLUMN legacy_resit_exam_subject_id INT NULL AFTER resit_exam_subject_id',
    'SELECT 1');
PREPARE legacy_resit_subject_stmt FROM @legacy_resit_subject_sql;
EXECUTE legacy_resit_subject_stmt;
DEALLOCATE PREPARE legacy_resit_subject_stmt;

SET @has_subject_availability_start = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exam_subjects'
      AND COLUMN_NAME = 'availability_start'
);
SET @subject_availability_start_sql = IF(@has_subject_availability_start = 0,
    'ALTER TABLE exam_subjects ADD COLUMN availability_start DATETIME NULL AFTER time_limit',
    'SELECT 1');
PREPARE subject_availability_start_stmt FROM @subject_availability_start_sql;
EXECUTE subject_availability_start_stmt;
DEALLOCATE PREPARE subject_availability_start_stmt;

SET @has_subject_availability_end = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'exam_subjects'
      AND COLUMN_NAME = 'availability_end'
);
SET @subject_availability_end_sql = IF(@has_subject_availability_end = 0,
    'ALTER TABLE exam_subjects ADD COLUMN availability_end DATETIME NULL AFTER availability_start',
    'SELECT 1');
PREPARE subject_availability_end_stmt FROM @subject_availability_end_sql;
EXECUTE subject_availability_end_stmt;
DEALLOCATE PREPARE subject_availability_end_stmt;

DROP TEMPORARY TABLE IF EXISTS tmp_resit_group_migration;
CREATE TEMPORARY TABLE tmp_resit_group_migration (
    source_exam_subject_id INT NOT NULL PRIMARY KEY,
    canonical_request_id INT NOT NULL,
    group_exam_id INT NOT NULL,
    group_exam_subject_id INT NOT NULL
) ENGINE=InnoDB;

INSERT INTO tmp_resit_group_migration (source_exam_subject_id, canonical_request_id, group_exam_id, group_exam_subject_id)
SELECT approved.exam_subject_id, approved.id, approved.resit_exam_id, approved.resit_exam_subject_id
FROM resit_requests approved
JOIN (
    SELECT exam_subject_id, MIN(id) AS canonical_request_id
    FROM resit_requests
    WHERE status='approved'
      AND resit_exam_id IS NOT NULL
      AND resit_exam_subject_id IS NOT NULL
    GROUP BY exam_subject_id
) first_approved ON first_approved.canonical_request_id=approved.id;

-- Keep each old individual subject reachable for historical attempt lookup.
UPDATE resit_requests rr
JOIN tmp_resit_group_migration gm ON gm.source_exam_subject_id=rr.exam_subject_id
SET rr.legacy_resit_exam_subject_id = CASE
        WHEN rr.resit_exam_subject_id IS NOT NULL
         AND rr.resit_exam_subject_id <> gm.group_exam_subject_id
        THEN COALESCE(rr.legacy_resit_exam_subject_id, rr.resit_exam_subject_id)
        ELSE rr.legacy_resit_exam_subject_id END,
    rr.resit_exam_id = gm.group_exam_id,
    rr.resit_exam_subject_id = gm.group_exam_subject_id
WHERE rr.resit_exam_subject_id IS NOT NULL;

-- Reuse the first approved paper as the generated group and apply its shared schedule.
UPDATE exam_subjects group_es
JOIN tmp_resit_group_migration gm ON gm.group_exam_subject_id=group_es.id
JOIN resit_requests schedule_rr ON schedule_rr.id=gm.canonical_request_id
JOIN exam_subjects source_es ON source_es.id=gm.source_exam_subject_id
JOIN exams source_exam ON source_exam.id=source_es.exam_id
LEFT JOIN exam_class_result_links source_link ON source_link.exam_id=source_exam.id AND source_link.class_id=source_es.class_id
SET group_es.time_limit=COALESCE(NULLIF(group_es.time_limit,0), NULLIF(source_es.time_limit,0), 30),
    group_es.result_session_id=COALESCE(source_link.result_session_id, source_es.result_session_id, source_exam.result_session_id),
    group_es.result_term=COALESCE(source_link.result_term, source_es.result_term, source_exam.result_term),
    group_es.result_component_type=COALESCE(source_link.result_component_type, source_es.result_component_type, source_exam.result_component_type),
    group_es.result_component_number=COALESCE(source_link.result_component_number, source_es.result_component_number, source_exam.result_component_number),
    group_es.availability_start=COALESCE(
        CONCAT(schedule_rr.resit_date, ' ', schedule_rr.resit_start_time),
        group_es.availability_start
    ),
    group_es.availability_end=COALESCE(
        CONCAT(schedule_rr.resit_date, ' ', schedule_rr.resit_end_time),
        group_es.availability_end
    ),
    group_es.is_published=1,
    group_es.published_at=COALESCE(group_es.published_at, NOW());

UPDATE exams group_exam
JOIN tmp_resit_group_migration gm ON gm.group_exam_id=group_exam.id
JOIN exam_subjects group_es ON group_es.id=gm.group_exam_subject_id
JOIN exam_subjects source_es ON source_es.id=gm.source_exam_subject_id
JOIN subjects subj ON subj.id=source_es.subject_id
JOIN classes cls ON cls.id=source_es.class_id
JOIN exams source_exam ON source_exam.id=source_es.exam_id
LEFT JOIN exam_class_result_links source_link ON source_link.exam_id=source_exam.id AND source_link.class_id=source_es.class_id
LEFT JOIN academic_sessions source_session ON source_session.id=COALESCE(source_link.result_session_id,source_es.result_session_id,source_exam.result_session_id)
SET group_exam.title=CONCAT('Resit Group - ', subj.name, ' - ', cls.name),
    group_exam.description=CONCAT('Shared resit group for ', source_exam.title, ' / ', subj.name, ' (', cls.name, ')'),
    group_exam.academic_session=COALESCE(NULLIF(source_exam.academic_session,''), source_session.name),
    group_exam.result_session_id=COALESCE(source_link.result_session_id, source_es.result_session_id, source_exam.result_session_id),
    group_exam.result_term=COALESCE(source_link.result_term, source_es.result_term, source_exam.result_term),
    group_exam.result_component_type=COALESCE(source_link.result_component_type, source_es.result_component_type, source_exam.result_component_type),
    group_exam.result_component_number=COALESCE(source_link.result_component_number, source_es.result_component_number, source_exam.result_component_number),
    group_exam.is_published=1,
    group_exam.published_at=COALESCE(group_exam.published_at, NOW());

UPDATE resit_requests rr
JOIN tmp_resit_group_migration gm ON gm.source_exam_subject_id=rr.exam_subject_id
JOIN resit_requests schedule_rr ON schedule_rr.id=gm.canonical_request_id
SET rr.resit_date=schedule_rr.resit_date,
    rr.resit_start_time=schedule_rr.resit_start_time,
    rr.resit_end_time=schedule_rr.resit_end_time,
    rr.venue=schedule_rr.venue
WHERE rr.status='approved';

DROP TEMPORARY TABLE IF EXISTS tmp_resit_group_migration;
