-- Replace the former Locomotor skill group with Cognitive while preserving existing categories.
ALTER TABLE class_report_categories
    MODIFY domain ENUM('affective','psychomotor','locomotor','cognitive') NOT NULL;

UPDATE class_report_categories
SET domain='cognitive'
WHERE domain='locomotor';

ALTER TABLE class_report_categories
    MODIFY domain ENUM('cognitive','affective','psychomotor') NOT NULL;
