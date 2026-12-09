-- Run once to associate teacher interview questions directly with their exam.
ALTER TABLE questions
    ADD COLUMN entrance_exam_id INT NULL AFTER exam_subject_id,
    ADD KEY idx_questions_entrance_exam (entrance_exam_id),
    ADD CONSTRAINT fk_questions_entrance_exam FOREIGN KEY (entrance_exam_id) REFERENCES entrance_exams(id) ON DELETE CASCADE;

-- Preserve existing teacher interview questions and attach them to their exam.
UPDATE questions q
JOIN entrance_exams ee ON ee.exam_subject_id=q.exam_subject_id AND ee.candidate_type='teacher'
SET q.entrance_exam_id=ee.id;
