-- Run once to configure objective marks separately for teacher interview exams.
ALTER TABLE entrance_exams
    ADD COLUMN marks_per_question DECIMAL(8,2) NOT NULL DEFAULT 1.00 AFTER candidate_type;
