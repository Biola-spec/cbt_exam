<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/group_exams.php';
require_once '../includes/entrance_recommendation.php';
requireLogin();
if (getUserRole() !== 'admin') { http_response_code(403); exit('Forbidden'); }

$db = getDBConnection();
$message = '';
if (!$db) { http_response_code(503); exit('Database unavailable.'); }
entranceRecommendationEnsureTable($db);
entranceRecommendationEnsureApplicationColumns($db);
$rawTab = (string)($_GET['tab'] ?? 'students');
$activeTab = in_array($rawTab, ['students', 'student_exams', 'applications', 'recommendation', 'teachers'], true) ? $rawTab : 'students';
$candidateType = $activeTab === 'teachers' ? 'teacher' : 'student';
$showCreateSection = in_array($activeTab, ['students', 'teachers'], true);
$showExamsSection = in_array($activeTab, ['student_exams', 'teachers'], true);
$showApplicationsSection = in_array($activeTab, ['applications', 'teachers'], true);
$groupTablesReady = groupExamTablesReady($db);

function entranceScheduleFromPost(): array {
    $start = parseExamScheduleFields($_POST['start_date'] ?? '', $_POST['start_time'] ?? '', true);
    $end = parseExamScheduleFields($_POST['end_date'] ?? '', $_POST['end_time'] ?? '', true);
    $startAt = examScheduleDateTime($start);
    $endAt = examScheduleDateTime($end);
    if (!$startAt || !$endAt || $endAt <= $startAt) {
        throw new RuntimeException('End date and time must be later than the start date and time.');
    }
    return [$start, $end];
}

function distributeEntranceDuration(int $totalMinutes, int $sectionCount): array {
    if ($sectionCount < 1) {
        throw new RuntimeException('Select at least one subject.');
    }
    if ($totalMinutes < $sectionCount) {
        throw new RuntimeException('Total duration must be at least ' . $sectionCount . ' minute(s) (1 minute per subject).');
    }
    $base = intdiv($totalMinutes, $sectionCount);
    $rem = $totalMinutes % $sectionCount;
    $slices = [];
    for ($i = 0; $i < $sectionCount; $i++) {
        $slices[] = $base + ($i < $rem ? 1 : 0);
    }
    return $slices;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create_entrance_exam') {
            $title = trim((string)($_POST['title'] ?? ''));
            $classId = (int)($_POST['class_id'] ?? 0);
            $subjectIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['subject_ids'] ?? [])))));
            $teacherId = (int)($_POST['teacher_id'] ?? 0);
            $examCandidateType = (string)($_POST['candidate_type'] ?? 'student');
            $timeLimit = max(1, min(600, (int)($_POST['time_limit'] ?? 60)));
            $marksPerQuestion = max(0.01, min(1000, (float)($_POST['marks_per_question'] ?? 1)));
            $showCalculator = isset($_POST['show_calculator']) ? 1 : 0;
            $showFourFigure = isset($_POST['show_four_figure_table']);
            [$availabilityStart, $availabilityEnd] = entranceScheduleFromPost();
            if ($examCandidateType === 'teacher') {
                // Keep a single hidden scoring class context for legacy exam tables.
                // Interview candidates are never enrolled in this class.
                $defaultContext = $db->query('SELECT scl.class_id,scl.subject_id FROM subject_class_link scl JOIN classes c ON c.id=scl.class_id JOIN subjects s ON s.id=scl.subject_id ORDER BY c.id,scl.subject_id LIMIT 1')->fetch_assoc();
                $classId = (int)($defaultContext['class_id'] ?? 0);
                if (!$classId) {
                    $firstClass = $db->query('SELECT id FROM classes ORDER BY id LIMIT 1')->fetch_assoc();
                    $classId = (int)($firstClass['id'] ?? 0);
                }
                if (!$subjectIds && $defaultContext) {
                    $subjectIds = [(int)$defaultContext['subject_id']];
                }
                if ($title === '' || !$classId || !$subjectIds || !$teacherId) {
                    throw new RuntimeException('Complete the interview fields and select at least one subject/section.');
                }
            } else {
                if ($title === '' || !$classId || !$subjectIds || !$teacherId || !in_array($examCandidateType, ['student','teacher'], true)) {
                    throw new RuntimeException('Complete all entrance exam fields and select at least one subject.');
                }
                $check = $db->prepare('SELECT 1 FROM subject_class_link WHERE class_id=? AND subject_id=? LIMIT 1');
                foreach ($subjectIds as $subjectId) {
                    $check->bind_param('ii', $classId, $subjectId); $check->execute();
                    if (!$check->get_result()->fetch_row()) throw new RuntimeException('Every selected subject must be linked to the target class.');
                }
                $check->close();
            }
            $durationSlices = distributeEntranceDuration($timeLimit, count($subjectIds));
            $db->begin_transaction();
            $userId = (int)getUserId();
            $description = $examCandidateType === 'teacher' ? 'Teacher interview examination' : 'Entrance examination';
            $stmt = $db->prepare('INSERT INTO exams (title, description, created_by) VALUES (?, ?, ?)');
            $stmt->bind_param('ssi', $title, $description, $userId); $stmt->execute(); $examId = $stmt->insert_id; $stmt->close();
            foreach ($subjectIds as $idx => $subjectId) {
                $sectionMinutes = $durationSlices[$idx];
                $stmt = $db->prepare('INSERT INTO exam_subjects (exam_id, subject_id, class_id, time_limit, availability_start, availability_end, show_calculator) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $stmt->bind_param('iiiissi', $examId, $subjectId, $classId, $sectionMinutes, $availabilityStart, $availabilityEnd, $showCalculator); $stmt->execute(); $examSubjectId = $stmt->insert_id; $stmt->close();
                examToolsSetFourFigure($db, 'subject', (int)$examSubjectId, $showFourFigure);
                $stmt = $db->prepare('INSERT INTO entrance_exams (exam_subject_id, target_class_id, teacher_id, created_by, candidate_type, marks_per_question) VALUES (?, ?, ?, ?, ?, ?)');
                $stmt->bind_param('iiiisd', $examSubjectId, $classId, $teacherId, $userId, $examCandidateType, $marksPerQuestion); $stmt->execute(); $stmt->close();
            }
            $db->commit();
            groupExamSyncStudentEntranceExam($db, (int)$examId);
            $message = $examCandidateType === 'teacher'
                ? 'Teacher interview exam created with ' . count($subjectIds) . ' section(s) (' . $timeLimit . ' minutes total) and assigned.'
                : 'Entrance exam created with ' . count($subjectIds) . ' subject section(s) (' . $timeLimit . ' minutes total) and assigned to the selected teacher.';
        } elseif ($action === 'update_teacher_exam') {
            $examId = (int)($_POST['exam_id'] ?? 0); $title = trim((string)($_POST['title'] ?? '')); $teacherId = (int)($_POST['teacher_id'] ?? 0);
            $postedSubjectIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['subject_ids'] ?? [])))));
            $timeLimit = max(1, min(600, (int)($_POST['time_limit'] ?? 60))); $marksPerQuestion = max(0.01, min(1000, (float)($_POST['marks_per_question'] ?? 1)));
            $showCalculator = isset($_POST['show_calculator']) ? 1 : 0;
            $showFourFigure = isset($_POST['show_four_figure_table']);
            [$availabilityStart, $availabilityEnd] = entranceScheduleFromPost();
            if (!$examId || $title === '' || !$teacherId) throw new RuntimeException('Enter an exam title and select an assigned teacher.');
            $teacherCheck = $db->prepare("SELECT id FROM users WHERE id=? AND role IN ('teacher','admin','admin_teacher')"); $teacherCheck->bind_param('i',$teacherId); $teacherCheck->execute(); $validTeacher=(bool)$teacherCheck->get_result()->fetch_row(); $teacherCheck->close();
            if (!$validTeacher) throw new RuntimeException('Select a valid teacher or administrator.');
            $db->begin_transaction();
            $currentStmt = $db->prepare("SELECT ee.id AS entrance_id,ee.target_class_id,es.id AS subject_row_id,es.subject_id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=? AND ee.candidate_type='teacher' FOR UPDATE");
            $currentStmt->bind_param('i', $examId); $currentStmt->execute(); $currentRows = $currentStmt->get_result()->fetch_all(MYSQLI_ASSOC); $currentStmt->close();
            if (!$currentRows) throw new RuntimeException('Teacher interview exam not found.');
            $attemptCheck = $db->prepare('SELECT COUNT(*) AS n FROM exam_attempts a JOIN exam_subjects es ON es.id=a.exam_subject_id WHERE es.exam_id=?');
            $attemptCheck->bind_param('i', $examId); $attemptCheck->execute(); $attemptCount = (int)$attemptCheck->get_result()->fetch_assoc()['n']; $attemptCheck->close();
            $currentBySubject = []; foreach ($currentRows as $row) $currentBySubject[(int)$row['subject_id']] = $row;
            $classId = (int)$currentRows[0]['target_class_id'];
            $currentSubjectIds = array_map('intval', array_keys($currentBySubject)); sort($currentSubjectIds);
            $subjectIds = $postedSubjectIds ? $postedSubjectIds : $currentSubjectIds;
            $submittedSubjectIds = $subjectIds; sort($submittedSubjectIds);
            $structuralChange = $currentSubjectIds !== $submittedSubjectIds;
            if ($attemptCount > 0 && $structuralChange) {
                throw new RuntimeException('This interview exam has attempts. Its sections cannot be changed, but you can still update the title, duration, marks, schedule, and assigned teacher.');
            }
            $durationSlices = distributeEntranceDuration($timeLimit, count($subjectIds));
            $sliceBySubject = [];
            foreach ($submittedSubjectIds as $idx => $sid) $sliceBySubject[$sid] = $durationSlices[$idx];
            $removedRows = [];
            $updateExam = $db->prepare('UPDATE exams SET title=?,is_published=IF(?,0,is_published),published_at=IF(?,NULL,published_at) WHERE id=?');
            $structuralFlag = (int)$structuralChange; $updateExam->bind_param('siii', $title, $structuralFlag, $structuralFlag, $examId); $updateExam->execute(); $updateExam->close();
            if ($structuralChange) {
                $unpublishSections = $db->prepare('UPDATE exam_subjects SET is_published=0,published_at=NULL WHERE exam_id=?');
                $unpublishSections->bind_param('i', $examId); $unpublishSections->execute(); $unpublishSections->close();
            }
            $keep = array_fill_keys($subjectIds, true);
            foreach ($currentRows as $row) {
                $subjectId = (int)$row['subject_id'];
                if (!isset($keep[$subjectId])) { $removedRows[] = $row; continue; }
                $sectionMinutes = $sliceBySubject[$subjectId];
                $updateSection = $db->prepare('UPDATE exam_subjects es JOIN entrance_exams ee ON ee.exam_subject_id=es.id SET es.time_limit=?,es.availability_start=?,es.availability_end=?,es.show_calculator=?,ee.teacher_id=?,ee.marks_per_question=? WHERE es.id=?');
                $rowId = (int)$row['subject_row_id']; $updateSection->bind_param('issiidi', $sectionMinutes, $availabilityStart, $availabilityEnd, $showCalculator, $teacherId, $marksPerQuestion, $rowId); $updateSection->execute(); $updateSection->close();
                examToolsSetFourFigure($db, 'subject', $rowId, $showFourFigure);
                unset($keep[$subjectId]);
            }
            $adminId = (int)getUserId();
            foreach (array_keys($keep) as $subjectId) {
                $sectionMinutes = $sliceBySubject[(int)$subjectId];
                $insertSection = $db->prepare('INSERT INTO exam_subjects (exam_id,subject_id,class_id,time_limit,availability_start,availability_end,show_calculator) VALUES (?,?,?,?,?,?,?)');
                $insertSection->bind_param('iiiissi', $examId, $subjectId, $classId, $sectionMinutes, $availabilityStart, $availabilityEnd, $showCalculator); $insertSection->execute(); $subjectRowId = (int)$insertSection->insert_id; $insertSection->close();
                examToolsSetFourFigure($db, 'subject', $subjectRowId, $showFourFigure);
                $insertEntrance = $db->prepare("INSERT INTO entrance_exams (exam_subject_id,target_class_id,teacher_id,created_by,candidate_type,marks_per_question) VALUES (?,?,?,?,'teacher',?)");
                $insertEntrance->bind_param('iiiid', $subjectRowId, $classId, $teacherId, $adminId, $marksPerQuestion); $insertEntrance->execute(); $insertEntrance->close();
            }
            $rootCheck = $db->prepare("SELECT ee.id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=? AND ee.candidate_type='teacher' ORDER BY es.id LIMIT 1");
            $rootCheck->bind_param('i', $examId); $rootCheck->execute(); $rootRow = $rootCheck->get_result()->fetch_assoc(); $rootCheck->close();
            if (!$rootRow) throw new RuntimeException('At least one interview section must remain in the exam.');
            $newRootEntranceId = (int)$rootRow['id'];
            $updateApps = $db->prepare("UPDATE entrance_applications SET entrance_exam_id=?,target_class_id=? WHERE candidate_type='teacher' AND entrance_exam_id IN (SELECT id FROM (SELECT ee.id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=? AND ee.candidate_type='teacher') exam_sections)");
            $updateApps->bind_param('iii', $newRootEntranceId, $classId, $examId); $updateApps->execute(); $updateApps->close();
            foreach ($removedRows as $row) {
                $deleteSection = $db->prepare('DELETE FROM exam_subjects WHERE id=?'); $rowId = (int)$row['subject_row_id']; $deleteSection->bind_param('i', $rowId); $deleteSection->execute(); $deleteSection->close();
            }
            $db->commit();
            groupExamSyncStudentEntranceExam($db, $examId);
            $message = 'Interview exam updated (' . $timeLimit . ' minutes total).' . ($structuralChange ? ' Removed sections and their questions were deleted, and the exam was unpublished until all sections have questions.' : '');
        } elseif ($action === 'update_student_entrance_exam') {
            $examId = (int)($_POST['exam_id'] ?? 0);
            $title = trim((string)($_POST['title'] ?? ''));
            $postedClassId = (int)($_POST['class_id'] ?? 0);
            $postedSubjectIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['subject_ids'] ?? [])))));
            $teacherId = (int)($_POST['teacher_id'] ?? 0);
            $timeLimit = max(1, min(600, (int)($_POST['time_limit'] ?? 60)));
            $showCalculator = isset($_POST['show_calculator']) ? 1 : 0;
            $showFourFigure = isset($_POST['show_four_figure_table']);
            [$availabilityStart, $availabilityEnd] = entranceScheduleFromPost();
            if (!$examId || $title === '' || !$teacherId) throw new RuntimeException('Enter the exam title and select an assigned teacher.');
            $teacherCheck = $db->prepare("SELECT id FROM users WHERE id=? AND role IN ('teacher','admin','admin_teacher')");
            $teacherCheck->bind_param('i', $teacherId); $teacherCheck->execute();
            if (!$teacherCheck->get_result()->fetch_row()) throw new RuntimeException('Select a valid teacher or administrator.');
            $teacherCheck->close();
            $db->begin_transaction();
            $lock = $db->prepare("SELECT e.id FROM exams e WHERE e.id=? AND EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id AND ee.candidate_type='student') FOR UPDATE");
            $lock->bind_param('i', $examId); $lock->execute(); $found = $lock->get_result()->fetch_row(); $lock->close();
            if (!$found) throw new RuntimeException('Student entrance exam not found.');
            $attemptCheck = $db->prepare('SELECT COUNT(*) AS n FROM exam_attempts a JOIN exam_subjects es ON es.id=a.exam_subject_id WHERE es.exam_id=?');
            $attemptCheck->bind_param('i', $examId); $attemptCheck->execute(); $attemptCount = (int)$attemptCheck->get_result()->fetch_assoc()['n']; $attemptCheck->close();
            $currentStmt = $db->prepare("SELECT ee.id AS entrance_id,ee.target_class_id,es.id AS subject_row_id,es.subject_id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=? AND ee.candidate_type='student' FOR UPDATE");
            $currentStmt->bind_param('i', $examId); $currentStmt->execute(); $currentRows = $currentStmt->get_result()->fetch_all(MYSQLI_ASSOC); $currentStmt->close();
            if (!$currentRows) throw new RuntimeException('This student entrance exam has no subject sections.');
            $currentBySubject = []; foreach ($currentRows as $row) $currentBySubject[(int)$row['subject_id']] = $row;
            $currentClassId = (int)$currentRows[0]['target_class_id'];
            $currentSubjectIds = array_map('intval', array_keys($currentBySubject)); sort($currentSubjectIds);
            // If class/subjects were locked or left untouched, keep the existing values intact.
            $classId = $postedClassId > 0 ? $postedClassId : $currentClassId;
            $subjectIds = $postedSubjectIds ? $postedSubjectIds : $currentSubjectIds;
            $submittedSubjectIds = $subjectIds; sort($submittedSubjectIds);
            $structuralChange = $currentSubjectIds !== $submittedSubjectIds || $currentClassId !== $classId;
            if ($attemptCount > 0 && $structuralChange) {
                throw new RuntimeException('This entrance exam has attempts. Its class and subjects cannot be changed, but you can still update the title, duration, schedule, and assigned teacher.');
            }
            if ($structuralChange) {
                $classCheck = $db->prepare('SELECT 1 FROM subject_class_link WHERE class_id=? AND subject_id=? LIMIT 1');
                foreach ($subjectIds as $subjectId) {
                    $classCheck->bind_param('ii', $classId, $subjectId); $classCheck->execute();
                    if (!$classCheck->get_result()->fetch_row()) throw new RuntimeException('Every selected subject must be assigned to the target class.');
                }
                $classCheck->close();
            }
            $durationSlices = distributeEntranceDuration($timeLimit, count($subjectIds));
            $sliceBySubject = [];
            foreach ($submittedSubjectIds as $idx => $sid) $sliceBySubject[$sid] = $durationSlices[$idx];
            $newRootEntranceId = 0;
            foreach ($subjectIds as $subjectId) if (isset($currentBySubject[$subjectId])) { $newRootEntranceId = (int)$currentBySubject[$subjectId]['entrance_id']; break; }
            $removedRows = [];
            $updateExam = $db->prepare('UPDATE exams SET title=?,is_published=IF(?,0,is_published),published_at=IF(?,NULL,published_at) WHERE id=?');
            $structuralFlag = (int)$structuralChange; $updateExam->bind_param('siii', $title, $structuralFlag, $structuralFlag, $examId); $updateExam->execute(); $updateExam->close();
            if ($structuralChange) { $unpublishSections = $db->prepare('UPDATE exam_subjects SET is_published=0,published_at=NULL WHERE exam_id=?'); $unpublishSections->bind_param('i', $examId); $unpublishSections->execute(); $unpublishSections->close(); }
            $keep = array_fill_keys($subjectIds, true);
            foreach ($currentRows as $row) {
                $subjectId = (int)$row['subject_id'];
                if (!isset($keep[$subjectId])) {
                    $removedRows[] = $row;
                    continue;
                }
                $sectionMinutes = $sliceBySubject[$subjectId];
                $updateSection = $db->prepare('UPDATE exam_subjects es JOIN entrance_exams ee ON ee.exam_subject_id=es.id SET es.class_id=?,es.time_limit=?,es.availability_start=?,es.availability_end=?,es.show_calculator=?,ee.target_class_id=?,ee.teacher_id=? WHERE es.id=?');
                $rowId = (int)$row['subject_row_id']; $updateSection->bind_param('iissiiii', $classId, $sectionMinutes, $availabilityStart, $availabilityEnd, $showCalculator, $classId, $teacherId, $rowId); $updateSection->execute(); $updateSection->close();
                examToolsSetFourFigure($db, 'subject', $rowId, $showFourFigure);
                unset($keep[$subjectId]);
            }
            foreach (array_keys($keep) as $subjectId) {
                $sectionMinutes = $sliceBySubject[(int)$subjectId];
                $insertSection = $db->prepare('INSERT INTO exam_subjects (exam_id,subject_id,class_id,time_limit,availability_start,availability_end,show_calculator) VALUES (?,?,?,?,?,?,?)');
                $insertSection->bind_param('iiiissi', $examId, $subjectId, $classId, $sectionMinutes, $availabilityStart, $availabilityEnd, $showCalculator); $insertSection->execute(); $subjectRowId = (int)$insertSection->insert_id; $insertSection->close();
                examToolsSetFourFigure($db, 'subject', $subjectRowId, $showFourFigure);
                $insertEntrance = $db->prepare("INSERT INTO entrance_exams (exam_subject_id,target_class_id,teacher_id,created_by,candidate_type,marks_per_question) VALUES (?,?,?,?,'student',1)");
                $adminId = (int)getUserId(); $insertEntrance->bind_param('iiii', $subjectRowId, $classId, $teacherId, $adminId); $insertEntrance->execute();
                if (!$newRootEntranceId) $newRootEntranceId = (int)$insertEntrance->insert_id;
                $insertEntrance->close();
            }
            $rootCheck = $db->prepare("SELECT ee.id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=? AND ee.candidate_type='student' ORDER BY es.id LIMIT 1");
            $rootCheck->bind_param('i', $examId); $rootCheck->execute(); $rootRow = $rootCheck->get_result()->fetch_assoc(); $rootCheck->close();
            if (!$rootRow) throw new RuntimeException('At least one student subject section must remain in the exam.');
            $newRootEntranceId = (int)$rootRow['id'];
            $updateApps = $db->prepare("UPDATE entrance_applications SET entrance_exam_id=?,target_class_id=? WHERE candidate_type='student' AND entrance_exam_id IN (SELECT id FROM (SELECT ee.id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=? AND ee.candidate_type='student') exam_sections)");
            // Repoint applications before deleting removed entrance sections (their FK cascades applications).
            $updateApps->bind_param('iii', $newRootEntranceId, $classId, $examId); $updateApps->execute(); $updateApps->close();
            foreach ($removedRows as $row) {
                $deleteSection = $db->prepare('DELETE FROM exam_subjects WHERE id=?'); $rowId = (int)$row['subject_row_id']; $deleteSection->bind_param('i', $rowId); $deleteSection->execute(); $deleteSection->close();
            }
            $db->commit();
            groupExamSyncStudentEntranceExam($db, $examId);
            $message = 'Student entrance exam updated (' . $timeLimit . ' minutes total).' . ($structuralChange ? ' Removed subject sections and their question banks were deleted, and the exam was unpublished until its sections are ready.' : ' Target class and subjects were preserved.');
        } elseif ($action === 'save_recommendation_settings') {
            $directVal = (float)($_POST['rec_direct_cutoff'] ?? 50);
            $intVal = (float)($_POST['rec_intervention_min'] ?? 40);
            $stepVal = (float)($_POST['rec_step_down_max'] ?? 39);
            if ($directVal < 1 || $directVal > 100) throw new RuntimeException('Direct cut-off must be between 1% and 100%.');
            if ($intVal < 0 || $intVal > $directVal) throw new RuntimeException('Intervention minimum must be between 0% and the Direct cut-off.');
            if ($stepVal < 0 || $stepVal >= $directVal) throw new RuntimeException('One step backward grade must be between 0% and below the Direct cut-off.');
            if ($stepVal >= $intVal && $intVal < $directVal) {
                throw new RuntimeException('One step backward grade must be below the Intervention minimum (e.g., 39% when Intervention starts at 40%).');
            }
            entranceRecommendationSaveSettings($db, $_POST, (int)getUserId());
            $message = 'Global placement grade & recommendation settings saved.';
        } elseif ($action === 'create_candidate') {
            $name = trim((string)($_POST['full_name'] ?? ''));
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            $password = trim((string)($_POST['password'] ?? ''));
            $entranceExamId = (int)($_POST['entrance_exam_id'] ?? 0);
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8 || !$entranceExamId) throw new RuntimeException('Enter a name, valid email, password of at least 8 characters, and entrance exam.');
            $stmt = $db->prepare('SELECT ee.id,ee.target_class_id,ee.candidate_type FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=? ORDER BY es.id LIMIT 1'); $stmt->bind_param('i', $entranceExamId); $stmt->execute();
            $entrance = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$entrance) throw new RuntimeException('Selected entrance exam was not found.');
            if ($candidateType === 'teacher') {
                $readyStmt=$db->prepare("SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id JOIN exams e ON e.id=es.exam_id WHERE e.id=? AND ee.candidate_type='teacher' AND e.is_published=1 AND es.is_published=1 AND EXISTS(SELECT 1 FROM questions q WHERE q.entrance_exam_id=ee.id) LIMIT 1");
                $readyStmt->bind_param('i',$entranceExamId); $readyStmt->execute(); $ready=(bool)$readyStmt->get_result()->fetch_row(); $readyStmt->close();
                if (!$ready) throw new RuntimeException('Select an interview exam that is published and contains questions.');
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $db->begin_transaction();
            $stmt = $db->prepare("INSERT INTO users (email,password,full_name,role) VALUES (?,?,?,'student')");
            $stmt->bind_param('sss', $email, $hash, $name); $stmt->execute(); $studentId = $stmt->insert_id; $stmt->close();
            $classId = (int)$entrance['target_class_id'];
            $rootEntranceId = (int)$entrance['id'];
            $appCandidateType = (string)$entrance['candidate_type'];
            $stmt = $db->prepare("INSERT INTO entrance_applications (user_id,target_class_id,entrance_exam_id,status,candidate_type) VALUES (?,?,?,'pending',?)");
            $stmt->bind_param('iiis', $studentId, $classId, $rootEntranceId, $appCandidateType); $stmt->execute(); $stmt->close();
            $db->commit(); $_SESSION['entrance_credential_flash'] = ['name'=>$name,'email'=>$email,'password'=>$password]; $message = 'Candidate account created. Share these login details with the candidate.';
        } elseif ($action === 'update_candidate') {
            $studentId = (int)($_POST['student_id'] ?? 0); $name = trim((string)($_POST['full_name'] ?? '')); $email = strtolower(trim((string)($_POST['email'] ?? ''))); $password = trim((string)($_POST['password'] ?? ''));
            if (!$studentId || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || ($password !== '' && strlen($password) < 8)) throw new RuntimeException('Enter a valid name and email. A new password must be at least 8 characters.');
            $stmt = $db->prepare('SELECT id FROM entrance_applications WHERE user_id=?'); $stmt->bind_param('i', $studentId); $stmt->execute(); $exists = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$exists) throw new RuntimeException('Entrance candidate not found.');
            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT); $stmt = $db->prepare("UPDATE users SET full_name=?,email=?,password=? WHERE id=? AND role='student'"); $stmt->bind_param('sssi', $name, $email, $hash, $studentId);
            } else { $stmt = $db->prepare("UPDATE users SET full_name=?,email=? WHERE id=? AND role='student'"); $stmt->bind_param('ssi', $name, $email, $studentId); }
            $stmt->execute(); $stmt->close();
            if ($password !== '') $_SESSION['entrance_credential_flash'] = ['name'=>$name,'email'=>$email,'password'=>$password];
            $message = $password !== '' ? 'Candidate details and password updated. Share the new login details.' : 'Candidate details updated.';
        } elseif ($action === 'update_candidate_exam') {
            if ($candidateType !== 'teacher') throw new RuntimeException('Exam reassignment is only available for teacher interview candidates.');
            $applicationId = (int)($_POST['application_id'] ?? 0); $examId = (int)($_POST['exam_id'] ?? 0);
            if (!$applicationId || !$examId) throw new RuntimeException('Select a published interview exam.');
            $stmt = $db->prepare("SELECT ee.id,ee.target_class_id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id JOIN exams e ON e.id=es.exam_id WHERE e.id=? AND ee.candidate_type='teacher' AND e.is_published=1 AND es.is_published=1 AND EXISTS (SELECT 1 FROM questions q WHERE q.entrance_exam_id=ee.id) ORDER BY ee.id LIMIT 1");
            $stmt->bind_param('i',$examId); $stmt->execute(); $targetExam=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$targetExam) throw new RuntimeException('That interview exam is not published with questions yet.');
            $stmt = $db->prepare("SELECT COUNT(*) AS attempt_count FROM exam_attempts a JOIN exam_subjects es ON es.id=a.exam_subject_id JOIN entrance_exams ee ON ee.exam_subject_id=es.id WHERE a.student_id=(SELECT user_id FROM entrance_applications WHERE id=? AND candidate_type='teacher') AND ee.candidate_type='teacher'");
            $stmt->bind_param('i',$applicationId); $stmt->execute(); $attemptCount=(int)$stmt->get_result()->fetch_assoc()['attempt_count']; $stmt->close();
            if ($attemptCount > 0) throw new RuntimeException('This candidate already has an interview attempt, so the assigned exam cannot be changed.');
            $targetEntranceId=(int)$targetExam['id']; $targetClassId=(int)$targetExam['target_class_id'];
            $stmt = $db->prepare("UPDATE entrance_applications SET entrance_exam_id=?,target_class_id=? WHERE id=? AND candidate_type='teacher'");
            $stmt->bind_param('iii',$targetEntranceId,$targetClassId,$applicationId); $stmt->execute(); $updated=$stmt->affected_rows; $stmt->close();
            if ($updated < 1) throw new RuntimeException('Interview candidate was not found or is already assigned to that exam.');
            $message = 'Candidate assigned to the selected published interview exam.';
        } elseif ($action === 'update_student_candidate_exam') {
            if ($candidateType !== 'student') throw new RuntimeException('Student entrance class changes are only available on the Student tab.');
            $applicationId = (int)($_POST['application_id'] ?? 0); $examId = (int)($_POST['exam_id'] ?? 0);
            if (!$applicationId || !$examId) throw new RuntimeException('Select a student entrance exam and class.');
            $db->begin_transaction();
            $appStmt = $db->prepare("SELECT ea.user_id,ea.status,es.exam_id FROM entrance_applications ea JOIN entrance_exams root_ee ON root_ee.id=ea.entrance_exam_id JOIN exam_subjects es ON es.id=root_ee.exam_subject_id WHERE ea.id=? AND ea.candidate_type='student' FOR UPDATE");
            $appStmt->bind_param('i',$applicationId); $appStmt->execute(); $application=$appStmt->get_result()->fetch_assoc(); $appStmt->close();
            if (!$application) throw new RuntimeException('Student application was not found.');
            $studentId=(int)$application['user_id'];
            $activeAttemptStmt=$db->prepare('SELECT COUNT(*) AS n FROM exam_attempts a JOIN exam_subjects es ON es.id=a.exam_subject_id WHERE a.student_id=? AND es.exam_id=? AND a.submitted_at IS NULL');
            $currentExamId=(int)$application['exam_id']; $activeAttemptStmt->bind_param('ii',$studentId,$currentExamId); $activeAttemptStmt->execute(); $activeAttemptCount=(int)$activeAttemptStmt->get_result()->fetch_assoc()['n']; $activeAttemptStmt->close();
            if($activeAttemptCount>0) throw new RuntimeException('This candidate is still taking the exam. Change the class after the sitting has been submitted.');
            $examStmt=$db->prepare("SELECT ee.id,ee.target_class_id FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id JOIN exams e ON e.id=es.exam_id WHERE e.id=? AND ee.candidate_type='student' ORDER BY es.id LIMIT 1");
            $examStmt->bind_param('i',$examId); $examStmt->execute(); $target=$examStmt->get_result()->fetch_assoc(); $examStmt->close();
            if (!$target) throw new RuntimeException('Selected student entrance exam was not found.');
            $rootId=(int)$target['id']; $classId=(int)$target['target_class_id'];
            $update=$db->prepare("UPDATE entrance_applications SET entrance_exam_id=?,target_class_id=? WHERE id=? AND candidate_type='student'");
            $update->bind_param('iii',$rootId,$classId,$applicationId); $update->execute(); $update->close();
            if ($application['status']==='admitted') { $updateUser=$db->prepare("UPDATE users SET class_id=? WHERE id=? AND role='student'"); $updateUser->bind_param('ii',$classId,$studentId); $updateUser->execute(); $updateUser->close(); }
            $db->commit();
            $message = 'Candidate assigned to the selected entrance exam and target class. Previous exam attempts and scores were kept in the result history.';
        } elseif ($action === 'grant_entrance_retake') {
            $applicationId=(int)($_POST['application_id']??0);
            if(!$applicationId) throw new RuntimeException('Select a candidate application.');
            if(!groupExamRetakeOverridesReady($db)) throw new RuntimeException('The group retake database update is not installed yet. Apply database/group_exam_overrides.sql first.');
            $stmt=$db->prepare("SELECT ea.user_id,ea.status,ea.candidate_type,es.exam_id FROM entrance_applications ea JOIN entrance_exams ee ON ee.id=ea.entrance_exam_id JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE ea.id=? AND ea.candidate_type=?");
            $stmt->bind_param('is',$applicationId,$candidateType); $stmt->execute(); $candidate=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if(!$candidate) throw new RuntimeException('Candidate application was not found.');
            if(!in_array($candidate['status'],['pending','admitted'],true)) throw new RuntimeException('A rejected applicant cannot retake the exam.');
            $examId=(int)$candidate['exam_id']; $studentId=(int)$candidate['user_id']; $group=groupExamGetByExamId($db,$examId);
            if(!$group) throw new RuntimeException('This exam is not set up as a multi-subject grouped exam yet.');
            $groupId=(int)$group['id'];
            $attemptStmt=$db->prepare("SELECT COUNT(*) AS submitted_count,SUM(submitted_at IS NULL) AS active_count FROM exam_attempts a JOIN exam_subjects es ON es.id=a.exam_subject_id WHERE a.student_id=? AND es.exam_id=?");
            $attemptStmt->bind_param('ii',$studentId,$examId); $attemptStmt->execute(); $attempts=$attemptStmt->get_result()->fetch_assoc(); $attemptStmt->close();
            if((int)$attempts['submitted_count']<1 || (int)$attempts['active_count']>0) throw new RuntimeException('Retake access is available after the candidate has submitted the exam.');
            $activeStmt=$db->prepare('SELECT id FROM exam_group_retake_overrides WHERE group_id=? AND student_id=? AND revoked_at IS NULL AND consumed_at IS NULL LIMIT 1');
            $activeStmt->bind_param('ii',$groupId,$studentId); $activeStmt->execute(); $active=$activeStmt->get_result()->fetch_row(); $activeStmt->close();
            if($active) throw new RuntimeException('This candidate already has an unused retake permission.');
            $adminId=(int)getUserId(); $reason=$candidateType==='teacher'?'Administrator approved interview examination retake.':'Administrator approved entrance examination retake.';
            $insert=$db->prepare('INSERT INTO exam_group_retake_overrides (group_id,student_id,granted_by,reason) VALUES (?,?,?,?)');
            $insert->bind_param('iiis',$groupId,$studentId,$adminId,$reason); $insert->execute(); $insert->close();
            $message=($candidateType==='teacher'?'Interview':'Entrance').' examination retake approved. The candidate can start the full grouped exam again.';
        } elseif ($action === 'review_application') {
            $applicationId = (int)($_POST['application_id'] ?? 0);
            $decision = (string)($_POST['decision'] ?? '');
            $postedClassId = (int)($_POST['admitted_class_id'] ?? 0);
            if (!$applicationId || !in_array($decision, ['admitted','rejected'], true)) throw new RuntimeException('Invalid admission decision.');
            $db->begin_transaction();
            $stmt = $db->prepare('SELECT user_id,target_class_id,candidate_type FROM entrance_applications WHERE id=? FOR UPDATE');
            $stmt->bind_param('i', $applicationId); $stmt->execute(); $app = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$app) throw new RuntimeException('Application not found.');
            if ($app['candidate_type'] !== 'student') throw new RuntimeException('Teacher interview candidates are not admitted into student classes. Review their exam score only.');
            $studentId = (int)$app['user_id'];
            $classId = $postedClassId > 0 ? $postedClassId : (int)$app['target_class_id'];
            $adminId = (int)getUserId();
            if ($decision === 'admitted') {
                $clsChk = $db->prepare('SELECT id, name FROM classes WHERE id=? LIMIT 1');
                $clsChk->bind_param('i', $classId); $clsChk->execute(); $chosenClass = $clsChk->get_result()->fetch_assoc(); $clsChk->close();
                if (!$chosenClass) throw new RuntimeException('Select a valid class to admit this candidate into.');
                $stmt = $db->prepare("UPDATE users SET class_id=? WHERE id=? AND role='student'");
                $stmt->bind_param('ii', $classId, $studentId); $stmt->execute(); $stmt->close();
                $stmt = $db->prepare('UPDATE entrance_applications SET status=?,admitted_class_id=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?');
                $stmt->bind_param('siii', $decision, $classId, $adminId, $applicationId); $stmt->execute(); $stmt->close();
                $db->commit();
                header('Location: entrance_admission_letter.php?application_id=' . $applicationId . '&admitted=1');
                exit();
            } else {
                $stmt = $db->prepare("UPDATE users SET class_id=NULL WHERE id=? AND role='student'");
                $stmt->bind_param('i', $studentId); $stmt->execute(); $stmt->close();
                $stmt = $db->prepare('UPDATE entrance_applications SET status=?,admitted_class_id=NULL,reviewed_by=?,reviewed_at=NOW() WHERE id=?');
                $stmt->bind_param('sii', $decision, $adminId, $applicationId); $stmt->execute(); $stmt->close();
                $db->commit();
                $message = 'Candidate application rejected.';
            }
        } elseif ($action === 'publish_entrance_exam') {
            $examId = (int)($_POST['exam_id'] ?? 0);
            $publish = (int)($_POST['publish'] ?? 0) === 1;
            if (!$examId) throw new RuntimeException('Select a valid entrance exam.');
            $stmt = $db->prepare('SELECT e.id FROM exams e WHERE e.id=? AND EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id AND ee.candidate_type=?)');
            $stmt->bind_param('is', $examId, $candidateType); $stmt->execute(); $exam = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$exam) throw new RuntimeException('Entrance exam not found.');
            if ($publish) {
                $stmt = $db->prepare('SELECT COUNT(DISTINCT es.id) AS missing FROM exam_subjects es JOIN entrance_exams ee ON ee.exam_subject_id=es.id WHERE es.exam_id=? AND ee.candidate_type=? AND NOT EXISTS (SELECT 1 FROM questions q WHERE q.exam_subject_id=es.id)');
                $stmt->bind_param('is', $examId, $candidateType); $stmt->execute(); $missingSections = (int)$stmt->get_result()->fetch_assoc()['missing']; $stmt->close();
                if ($missingSections > 0) throw new RuntimeException('Add at least one question to every subject before publishing this entrance exam.');
            }
            $db->begin_transaction();
            $publishedAt = $publish ? 'NOW()' : 'NULL';
            $stmt = $db->prepare("UPDATE exam_subjects es JOIN entrance_exams ee ON ee.exam_subject_id=es.id SET es.is_published=?,es.published_at={$publishedAt} WHERE es.exam_id=? AND ee.candidate_type=?");
            $published = (int)$publish; $stmt->bind_param('iis', $published, $examId, $candidateType); $stmt->execute(); $stmt->close();
            $stmt = $db->prepare("UPDATE exams SET is_published=?,published_at={$publishedAt} WHERE id=?");
            $stmt->bind_param('ii', $published, $examId); $stmt->execute(); $stmt->close();
            $db->commit();
            groupExamSyncStudentEntranceExam($db, $examId);
            $message = $publish ? 'Exam published. Candidates can now start all sections.' : 'Exam unpublished.';
        } elseif ($action === 'delete_entrance_exam') {
            $examId = (int)($_POST['exam_id'] ?? 0);
            if (!$examId) throw new RuntimeException('Select a valid entrance exam.');
            $stmt = $db->prepare("SELECT (SELECT COUNT(*) FROM entrance_applications ea JOIN entrance_exams ee ON ee.id=ea.entrance_exam_id JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id) AS application_count,(SELECT COUNT(*) FROM exam_attempts a JOIN exam_subjects es ON es.id=a.exam_subject_id WHERE es.exam_id=e.id) AS attempt_count FROM exams e WHERE e.id=? AND EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id)");
            $stmt->bind_param('i', $examId); $stmt->execute(); $usage = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$usage) throw new RuntimeException('Entrance exam not found.');
            if ((int)$usage['application_count'] > 0 || (int)$usage['attempt_count'] > 0) throw new RuntimeException('This exam has candidates or attempts. Delete eligible pending candidates first; exams with attempts are retained to preserve results.');
            $stmt = $db->prepare('DELETE FROM exams WHERE id=?'); $stmt->bind_param('i', $examId); $stmt->execute(); $stmt->close();
            $message = 'Unused entrance exam deleted.';
        } elseif ($action === 'delete_candidate') {
            $applicationId = (int)($_POST['application_id'] ?? 0);
            if (!$applicationId) throw new RuntimeException('Select a valid candidate.');
            $stmt = $db->prepare('SELECT ea.user_id FROM entrance_applications ea WHERE ea.id=?');
            $stmt->bind_param('i', $applicationId); $stmt->execute(); $candidate = $stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$candidate) throw new RuntimeException('Candidate application not found.');
            $studentId = (int)$candidate['user_id'];
            $db->begin_transaction();
            $stmt = $db->prepare("DELETE FROM users WHERE id=? AND role='student'"); $stmt->bind_param('i', $studentId); $stmt->execute(); $stmt->close();
            $db->commit();
            $message = 'Candidate account, application and exam records deleted.';
        }
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $ignored) {}
        $message = $e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062 ? 'That email address is already in use.' : $e->getMessage();
    }
}

$classes = $db->query('SELECT id,name FROM classes ORDER BY name')->fetch_all(MYSQLI_ASSOC);
$teachers = $db->query("SELECT id,full_name,role FROM users WHERE role IN ('teacher','admin','admin_teacher') ORDER BY full_name")->fetch_all(MYSQLI_ASSOC);
$subjects = $db->query('SELECT id,name FROM subjects ORDER BY name,id')->fetch_all(MYSQLI_ASSOC);
$subjectNameCounts = [];
foreach ($subjects as $sRow) {
    $normNm = mb_strtolower(trim((string)$sRow['name']), 'UTF-8');
    $subjectNameCounts[$normNm] = ($subjectNameCounts[$normNm] ?? 0) + 1;
}
$classSubjectIds = [];
$classNamesById = [];
foreach ($classes as $cRow) $classNamesById[(int)$cRow['id']] = (string)$cRow['name'];
$classSubjectResult = $db->query('SELECT class_id,subject_id FROM subject_class_link');
while ($classSubjectRow = $classSubjectResult->fetch_assoc()) $classSubjectIds[(int)$classSubjectRow['subject_id']][] = (int)$classSubjectRow['class_id'];
$entranceExams = $db->query("SELECT e.id AS exam_id, MIN(ee.id) AS id, e.title, MIN(ee.target_class_id) AS target_class_id, c.name AS class_name, GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ', ') AS subject_names, GROUP_CONCAT(DISTINCT u.full_name ORDER BY u.full_name SEPARATOR ', ') AS teacher_name, MIN(ee.teacher_id) AS teacher_id, MIN(ee.marks_per_question) AS marks_per_question, SUM(es.time_limit) AS time_limit, MAX(es.show_calculator) AS show_calculator, MIN(es.availability_start) AS availability_start, MAX(es.availability_end) AS availability_end, COUNT(DISTINCT es.id) AS subject_count, SUM((SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id=es.id)) AS question_count, MIN(es.is_published) AS is_published,(SELECT COUNT(*) FROM entrance_applications a JOIN entrance_exams ar ON ar.id=a.entrance_exam_id JOIN exam_subjects ars ON ars.id=ar.exam_subject_id WHERE ars.exam_id=e.id) AS application_count,(SELECT COUNT(*) FROM exam_attempts a JOIN exam_subjects ats ON ats.id=a.exam_subject_id WHERE ats.exam_id=e.id) AS attempt_count FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id JOIN exams e ON e.id=es.exam_id JOIN classes c ON c.id=ee.target_class_id JOIN subjects s ON s.id=es.subject_id JOIN users u ON u.id=ee.teacher_id WHERE ee.candidate_type='".$db->real_escape_string($candidateType)."' GROUP BY e.id,e.title,c.name ORDER BY MAX(ee.created_at) DESC")->fetch_all(MYSQLI_ASSOC);
$entranceExamSubjects = [];
$entranceExamSections = [];
$examSubjectRows = $db->query("SELECT es.exam_id,es.class_id,es.subject_id,s.name AS subject_name,(SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id=es.id) AS question_count FROM exam_subjects es JOIN entrance_exams ee ON ee.exam_subject_id=es.id JOIN subjects s ON s.id=es.subject_id WHERE ee.candidate_type='".$db->real_escape_string($candidateType)."' ORDER BY es.id ASC");
while ($examSubjectRow = $examSubjectRows->fetch_assoc()) {
    $eId = (int)$examSubjectRow['exam_id'];
    $entranceExamSubjects[$eId][] = (int)$examSubjectRow['subject_id'];
    $entranceExamSections[$eId][] = $examSubjectRow;
}
$publishedInterviewExams = array_values(array_filter($entranceExams, fn($exam) => (int)$exam['is_published'] === 1 && (int)$exam['question_count'] > 0));
foreach ($entranceExams as $examRow) groupExamSyncStudentEntranceExam($db, (int)$examRow['exam_id']);
$groupAttemptSelect = $groupTablesReady
    ? "(SELECT ga.id FROM exam_group_attempts ga JOIN exam_groups eg ON eg.id=ga.group_id WHERE eg.exam_id=es.exam_id AND ga.student_id=u.id AND ga.status<>'in_progress' ORDER BY ga.id DESC LIMIT 1) AS group_attempt_id"
    : "NULL AS group_attempt_id";
$applications = $db->query("SELECT ea.id,ea.status,ea.candidate_type,ea.created_at,ea.target_class_id,ea.admitted_class_id,u.id AS user_id,u.full_name,u.email,u.class_id AS current_class_id,c.name AS class_name,COALESCE(ac.name,uc.name,c.name) AS admitted_class_name,e.id AS exam_id,e.title AS exam_title,ea.entrance_exam_id,{$groupAttemptSelect},(SELECT COUNT(DISTINCT a.exam_subject_id) FROM exam_attempts a JOIN exam_subjects sx ON sx.id=a.exam_subject_id JOIN entrance_exams ex ON ex.exam_subject_id=sx.id WHERE a.student_id=u.id AND sx.exam_id=es.exam_id AND a.submitted_at IS NOT NULL) AS completed_subjects,(SELECT COUNT(*) FROM entrance_exams ex JOIN exam_subjects sx ON sx.id=ex.exam_subject_id WHERE sx.exam_id=es.exam_id) AS subject_count,(SELECT COUNT(*) FROM exam_attempts a WHERE a.student_id=u.id) AS attempt_count,(SELECT SUM(a.score) FROM exam_attempts a JOIN exam_subjects sx ON sx.id=a.exam_subject_id WHERE a.student_id=u.id AND sx.exam_id=es.exam_id AND a.submitted_at IS NOT NULL AND a.id=(SELECT MAX(a2.id) FROM exam_attempts a2 WHERE a2.student_id=u.id AND a2.exam_subject_id=a.exam_subject_id AND a2.submitted_at IS NOT NULL)) AS score_total FROM entrance_applications ea JOIN users u ON u.id=ea.user_id JOIN classes c ON c.id=ea.target_class_id LEFT JOIN classes ac ON ac.id=ea.admitted_class_id LEFT JOIN classes uc ON uc.id=u.class_id JOIN entrance_exams ee ON ee.id=ea.entrance_exam_id JOIN exam_subjects es ON es.id=ee.exam_subject_id JOIN exams e ON e.id=es.exam_id WHERE ea.candidate_type='".$db->real_escape_string($candidateType)."' ORDER BY FIELD(ea.status,'pending','admitted','rejected'),ea.created_at DESC")->fetch_all(MYSQLI_ASSOC);
$entranceRecSettings = entranceRecommendationGetSettings($db);
$entranceAppRecommendations = [];
if ($candidateType === 'student') {
    foreach ($applications as $appRow) {
        if ((int)$appRow['completed_subjects'] > 0) {
            $loadedRec = entranceRecommendationLoadApplicationData($db, (int)$appRow['id']);
            if ($loadedRec) {
                $entranceAppRecommendations[(int)$appRow['id']] = $loadedRec;
            }
        }
    }
}
$pendingCount = count(array_filter($applications, fn($row) => $row['status'] === 'pending'));
$admittedCount = count(array_filter($applications, fn($row) => $row['status'] === 'admitted'));
$rejectedCount = count(array_filter($applications, fn($row) => $row['status'] === 'rejected'));
$credentialFlash = $_SESSION['entrance_credential_flash'] ?? null;
unset($_SESSION['entrance_credential_flash']);
?>
<?php include '../includes/header.php'; ?>
<style>
.admissions-page{--admissions-ink:var(--ink);--admissions-muted:var(--muted);--admissions-blue:var(--brand-navy);max-width:1440px;color:var(--admissions-ink);padding-bottom:2rem}
.admissions-hero{position:relative;overflow:hidden;padding:2rem 2.2rem;border:1px solid rgba(61,184,216,.25);border-radius:var(--radius-xl);background:var(--brand-navy);color:#fff;box-shadow:var(--shadow-soft)}
.admissions-hero h1{font-family:var(--font-display);font-size:clamp(1.6rem,3vw,2.1rem);font-weight:800;letter-spacing:-.035em}.admissions-hero p{color:rgba(255,255,255,.8)}
.admissions-hero .btn{position:relative;z-index:1;border:1px solid rgba(255,255,255,.48);color:#fff;border-radius:11px;background:rgba(255,255,255,.08);backdrop-filter:blur(8px)}.admissions-hero .btn:hover{background:#fff;color:var(--brand-navy)}
.admissions-tabs{gap:.5rem;padding:.35rem;border:1px solid var(--line);border-radius:12px;background:#fff;box-shadow:0 4px 12px rgba(26,36,104,.04)}.admissions-tabs .nav-link{padding:.62rem 1rem;border-radius:8px;color:var(--muted);font-weight:700;transition:background-color .15s ease,color .15s ease}.admissions-tabs .nav-link:hover{background:var(--brand-sky-soft);color:var(--brand-navy)}.admissions-tabs .nav-link.active{background:var(--brand-navy);color:#fff;box-shadow:none}
.admission-stat{height:100%;padding:1.15rem 1.3rem;border:1px solid var(--line);border-radius:12px;background:var(--surface);box-shadow:0 4px 12px rgba(26,36,104,.045)}.admission-stat span{display:block;color:var(--admissions-muted);font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}.admission-stat strong{display:block;margin-top:.2rem;font-family:var(--font-display);font-size:1.7rem;line-height:1.2;color:var(--brand-navy)}.admission-stat.pending strong{color:#b87913}.admission-stat.admitted strong{color:var(--brand-green)}.admission-stat.rejected strong{color:var(--brand-red)}
.admissions-page .card{border:1px solid var(--line);border-radius:12px;background:var(--surface);box-shadow:0 5px 16px rgba(26,36,104,.05);overflow:hidden}.admissions-page .card-header{padding:1.1rem 1.35rem;background:#f7fbfe;border-bottom:1px solid var(--line)}.admissions-page .card-header h2{font-family:var(--font-display);font-weight:800;color:var(--brand-navy-deep)}.admissions-page .card-body{padding:1.4rem}
.admissions-page .form-label{font-size:.86rem;font-weight:700;color:var(--brand-navy-deep)}.admissions-page .form-control,.admissions-page .form-select{min-height:45px;border-color:#cfd8ee;border-radius:11px;background-color:#fff}.admissions-page .form-control:focus,.admissions-page .form-select:focus{border-color:var(--brand-sky);box-shadow:0 0 0 .22rem rgba(61,184,216,.18)}.admissions-page .btn{border-radius:10px;font-weight:700}.admissions-page .btn-primary{background:var(--brand-navy);border-color:var(--brand-navy)}.admissions-page .btn-primary:hover{background:var(--brand-navy-deep);border-color:var(--brand-navy-deep)}.admissions-page .btn-success{background:var(--brand-green);border-color:var(--brand-green)}.admissions-page .btn-outline-primary{color:var(--brand-navy);border-color:var(--brand-navy)}.admissions-page .btn-outline-primary:hover{color:#fff;background:var(--brand-navy)}
.admissions-page .table{margin:0}.admissions-page .table thead th{padding:.85rem .9rem;background:var(--brand-sky-soft);color:var(--brand-navy-deep);border-bottom:1px solid var(--line);font-size:.72rem;letter-spacing:.06em;text-transform:uppercase;white-space:nowrap}.admissions-page .table td{padding:.85rem .9rem;border-color:#e8ecf7;vertical-align:middle}.admissions-page .table tbody tr{transition:background .15s ease}.admissions-page .table tbody tr:hover{background:#f6fbfd}.admissions-page .badge{padding:.44em .7em;border-radius:20px;font-weight:700}
.app-meta-line{display:block;font-size:.8rem;color:var(--muted);line-height:1.4}
.app-meta-admitted{display:inline-flex;align-items:center;gap:.25rem;margin-top:.2rem;font-size:.78rem;font-weight:700;color:#087f5b}
.app-progress-chip{display:inline-flex;align-items:center;gap:.3rem;padding:.3em .65em;border-radius:8px;background:#f1f5fb;border:1px solid #d5e1f0;color:#1e3a5c;font-size:.78rem;font-weight:700;white-space:nowrap}
.app-progress-chip.is-done{background:#e6f7f0;border-color:#b2e2cf;color:#065f46}
.app-rec-badge{display:inline-block;margin-top:.3rem;padding:.26em .58em;border-radius:6px;font-size:.69rem;font-weight:700;line-height:1.25;white-space:nowrap}
.app-print-grid{display:grid;grid-template-columns:repeat(2,minmax(92px,1fr));gap:.35rem;max-width:230px}
.app-print-grid .btn{display:inline-flex;align-items:center;justify-content:center;gap:.3rem;font-size:.76rem;padding:.32rem .5rem;border-radius:8px;white-space:nowrap}
.app-print-grid .btn-span-2{grid-column:span 2}
.app-actions-col{width:1%;white-space:nowrap}
.candidate-actions{position:relative}.candidate-actions summary{cursor:pointer;list-style:none;padding:.5rem .78rem;border:1px solid #cfd8ee;border-radius:10px;color:var(--brand-navy);font-size:.84rem;font-weight:700;white-space:nowrap;transition:all .15s ease}.candidate-actions summary::-webkit-details-marker{display:none}.candidate-actions summary:hover,.candidate-actions[open] summary{border-color:var(--brand-sky);background:var(--brand-sky-soft)}.candidate-action-panel{position:relative;z-index:2;width:min(340px,80vw);margin-top:.4rem;padding:1rem;border:1px solid var(--line);border-radius:15px;background:#fff;box-shadow:var(--shadow-soft)}.candidate-action-panel .form-label{margin-bottom:.25rem;font-size:.75rem}
.subject-picker{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:.55rem;padding:.85rem;border:1px solid var(--line);border-radius:14px;background:var(--brand-sky-soft);max-height:190px;overflow:auto}.subject-choice{display:flex;align-items:center;gap:.55rem;padding:.6rem .68rem;border:1px solid #dfe8f2;border-radius:10px;background:#fff;color:var(--muted);font-size:.86rem;cursor:pointer;transition:all .15s ease}.subject-choice:hover{border-color:var(--brand-sky)}.subject-choice[hidden]{display:none!important}.subject-choice:has(input:checked){border-color:var(--brand-sky);background:#e8f8fc;color:var(--brand-navy-deep);box-shadow:0 0 0 2px rgba(61,184,216,.1)}.subject-choice input{accent-color:var(--brand-navy);width:16px;height:16px}
@media(max-width:767px){.admissions-hero{padding:1.5rem;border-radius:17px}.admission-stat{padding:.9rem}.admissions-page .card-body{padding:1.1rem}.subject-picker{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
<div class="container py-4 admissions-page">
    <div class="admissions-hero d-flex justify-content-between align-items-center gap-3 mb-4"><div><div class="text-uppercase small fw-bold opacity-75 mb-2">Entrance workspace</div><h1 class="mb-1"><?php
        echo match ($activeTab) {
            'student_exams' => 'Student entrance exams',
            'applications' => 'Candidate applications',
            'recommendation' => 'Recommendation Settings',
            'teachers' => 'Teacher interview exams',
            default => 'Student admissions',
        };
    ?></h1><p class="mb-0"><?php
        echo match ($activeTab) {
            'student_exams' => 'Manage student entrance exams, questions, schedules, and publication status.',
            'applications' => 'Review submitted results, auto-generated placement recommendations, and admission decisions.',
            'recommendation' => 'Configure placement grade cut-offs, intervention bands, step-down class, and letterhead details for each student entrance exam.',
            'teachers' => 'Manage teacher interview exams and review scores. Interview candidates are not enrolled in classes.',
            default => 'Create student entrance exams and generate candidate login accounts.',
        };
    ?></p></div><a class="btn" href="dashboard.php"><i class="fas fa-arrow-left me-2"></i>Admin dashboard</a></div>
    <ul class="nav nav-pills admissions-tabs flex-wrap mb-4"><li class="nav-item"><a class="nav-link <?php echo $activeTab==='students'?'active':''; ?>" href="entrance_admissions.php?tab=students"><i class="fas fa-user-plus me-2"></i>Student</a></li><li class="nav-item"><a class="nav-link <?php echo $activeTab==='student_exams'?'active':''; ?>" href="entrance_admissions.php?tab=student_exams"><i class="fas fa-file-alt me-2"></i>Student Entrance Exams<?php if($candidateType==='student'): ?> <span class="badge <?php echo $activeTab==='student_exams'?'bg-light text-dark':'bg-secondary-subtle text-secondary'; ?> ms-1"><?php echo count($entranceExams); ?></span><?php endif; ?></a></li><li class="nav-item"><a class="nav-link <?php echo $activeTab==='applications'?'active':''; ?>" href="entrance_admissions.php?tab=applications"><i class="fas fa-users me-2"></i>Candidate Applications<?php if($candidateType==='student'): ?> <span class="badge <?php echo $activeTab==='applications'?'bg-light text-dark':'bg-secondary-subtle text-secondary'; ?> ms-1"><?php echo count($applications); ?></span><?php endif; ?></a></li><li class="nav-item"><a class="nav-link <?php echo $activeTab==='recommendation'?'active':''; ?>" href="entrance_admissions.php?tab=recommendation"><i class="fas fa-award me-2"></i>Recommendation Settings</a></li><li class="nav-item"><a class="nav-link <?php echo $activeTab==='teachers'?'active':''; ?>" href="entrance_admissions.php?tab=teachers"><i class="fas fa-chalkboard-teacher me-2"></i>Teacher Interview</a></li></ul>
    <?php if ($message): ?><div class="alert alert-info"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
    <?php if ($credentialFlash): ?><div class="alert alert-success border-0 shadow-sm"><strong><i class="fas fa-key me-2"></i>Candidate login details</strong><div class="mt-2"><?php echo htmlspecialchars($credentialFlash['name']); ?> · <?php echo htmlspecialchars($credentialFlash['email']); ?> <span class="mx-2">|</span> Password: <code class="fs-6"><?php echo htmlspecialchars($credentialFlash['password']); ?></code></div><small>Copy these details now. The password is shown only once.</small></div><?php endif; ?>
    <?php if ($activeTab === 'recommendation'):
        $recCfg = $entranceRecSettings;
        $stepDownPreview = [];
        foreach ($classes as $clsRow) {
            if (stripos((string)$clsRow['name'], 'interview') !== false) continue;
            $sug = entranceRecommendationSuggestStepDownClass($classes, (int)$clsRow['id'], (string)$clsRow['name']);
            $stepDownPreview[] = [
                'target' => (string)$clsRow['name'],
                'lower' => $sug ? $sug['name'] : entranceRecommendationFallbackLowerLabel((string)$clsRow['name']),
                'is_auto_db' => (bool)$sug,
            ];
        }
    ?>
        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h2 class="h5 mb-0"><i class="fas fa-award me-2 text-primary"></i>Global Entrance Recommendation Settings</h2>
                    <small class="text-muted">One shared setting applies to all student entrance exams. One step backward class is detected automatically from the student's target class.</small>
                </div>
                <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">
                    Direct &ge;<?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$recCfg['direct_cutoff'])); ?>
                    &middot; Int. &ge;<?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$recCfg['intervention_min'])); ?>
                    &middot; Step Back &le;<?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$recCfg['step_down_max'])); ?>
                </span>
            </div>
            <div class="card-body">
                <form method="post" action="entrance_admissions.php?tab=recommendation">
                    <input type="hidden" name="action" value="save_recommendation_settings">

                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <div class="h-100 border border-success-subtle rounded-3 p-3 bg-success-subtle">
                                <div class="fw-bold text-success mb-2"><i class="fas fa-check-circle me-1"></i>Direct Placement</div>
                                <label class="form-label small fw-semibold" for="rec_direct_cutoff">Minimum score / cut-off (%)</label>
                                <input class="form-control" id="rec_direct_cutoff" type="number" name="rec_direct_cutoff" min="1" max="100" step="0.5" value="<?php echo htmlspecialchars((string)(float)$recCfg['direct_cutoff']); ?>" required>
                                <div class="form-text text-success-emphasis mt-2">Students scoring at or above this mark in every subject and overall are recommended directly into their target class.</div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="h-100 border border-warning-subtle rounded-3 p-3 bg-warning-subtle">
                                <div class="fw-bold text-warning-emphasis mb-2"><i class="fas fa-chalkboard-teacher me-1"></i>Intervention Class</div>
                                <div class="row g-2">
                                    <div class="col-7">
                                        <label class="form-label small fw-semibold" for="rec_intervention_min">Minimum score (%)</label>
                                        <input class="form-control" id="rec_intervention_min" type="number" name="rec_intervention_min" min="0" max="100" step="0.5" value="<?php echo htmlspecialchars((string)(float)$recCfg['intervention_min']); ?>" required>
                                    </div>
                                    <div class="col-5">
                                        <label class="form-label small fw-semibold" for="rec_max_intervention_subjects">Max subjects</label>
                                        <input class="form-control" id="rec_max_intervention_subjects" type="number" name="rec_max_intervention_subjects" min="0" max="20" value="<?php echo (int)$recCfg['max_intervention_subjects']; ?>" required>
                                    </div>
                                </div>
                                <div class="form-text text-warning-emphasis mt-2">Scores between this minimum and below the direct cut-off on up to the max subjects trigger targeted intervention classes.</div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="h-100 border border-danger-subtle rounded-3 p-3 bg-danger-subtle">
                                <div class="fw-bold text-danger mb-2"><i class="fas fa-level-down-alt me-1"></i>One Step Backward</div>
                                <label class="form-label small fw-semibold" for="rec_step_down_max">Maximum score / threshold (%)</label>
                                <input class="form-control" id="rec_step_down_max" type="number" name="rec_step_down_max" min="0" max="99.9" step="0.5" value="<?php echo htmlspecialchars((string)(float)$recCfg['step_down_max']); ?>" required>
                                <div class="form-text text-danger-emphasis mt-2">Any subject or overall score at or below this grade (or more than max intervention subjects below direct cut-off) recommends one class lower.</div>
                            </div>
                        </div>
                    </div>

                    <?php if ($stepDownPreview): ?>
                    <div class="border rounded-3 p-3 mb-4 bg-light">
                        <div class="fw-bold small text-uppercase text-muted mb-2"><i class="fas fa-sitemap me-1"></i>Auto-Detected One Step Backward Classes</div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($stepDownPreview as $sd): ?>
                                <span class="badge bg-white text-dark border px-3 py-2 fw-semibold">
                                    <?php echo htmlspecialchars($sd['target']); ?>
                                    <i class="fas fa-arrow-right mx-1 text-danger"></i>
                                    <?php echo htmlspecialchars($sd['lower']); ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-text mt-2">Detected automatically from each student's target class. No manual per-exam class selection needed.</div>
                    </div>
                    <?php endif; ?>

                    <div class="fw-bold small text-uppercase text-muted mb-2"><i class="fas fa-user-tie me-1"></i>Signatory Details</div>
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <label class="form-label" for="rec_officer_name">Examination Officer name</label>
                            <input class="form-control" id="rec_officer_name" type="text" name="rec_officer_name" maxlength="150" value="<?php echo htmlspecialchars($recCfg['officer_name']); ?>" placeholder="e.g. Ahmad Abiola O.">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="rec_officer_title">Officer title</label>
                            <input class="form-control" id="rec_officer_title" type="text" name="rec_officer_title" maxlength="150" value="<?php echo htmlspecialchars($recCfg['officer_title']); ?>">
                        </div>
                    </div>

                    <div class="fw-bold small text-uppercase text-muted mb-2"><i class="fas fa-university me-1"></i>Bank Payment Details (for Admission Notification)</div>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="rec_bank_name">Bank name</label>
                            <input class="form-control" id="rec_bank_name" type="text" name="rec_bank_name" maxlength="150" value="<?php echo htmlspecialchars($recCfg['bank_name']); ?>" placeholder="e.g. Jaiz bank">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="rec_bank_account_name">Account name</label>
                            <input class="form-control" id="rec_bank_account_name" type="text" name="rec_bank_account_name" maxlength="150" value="<?php echo htmlspecialchars($recCfg['bank_account_name']); ?>" placeholder="e.g. Fama Islamic International School">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="rec_bank_account_number">Account number</label>
                            <input class="form-control" id="rec_bank_account_number" type="text" name="rec_bank_account_number" maxlength="50" value="<?php echo htmlspecialchars($recCfg['bank_account_number']); ?>" placeholder="e.g. 0000102602">
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-4 pt-3 border-top">
                        <small class="text-muted">School heading, logo, watermark, principal signature, and school stamp are fetched automatically from <strong>School Settings</strong>. Changes apply immediately to all generated recommendation letters.</small>
                        <button type="submit" class="btn btn-primary px-4"><i class="fas fa-save me-1"></i>Save Recommendation Settings</button>
                    </div>
                </form>
            </div>
        </div>
    <?php else: ?>
    <?php if ($showCreateSection): ?>
    <div class="row g-3 mb-4"><div class="col-4"><div class="admission-stat pending"><span><?php echo $candidateType==='teacher'?'Interview applicants':'Awaiting decision'; ?></span><strong><?php echo $pendingCount; ?></strong></div></div><div class="col-4"><div class="admission-stat admitted"><span><?php echo $candidateType==='teacher'?'Exams completed':'Admitted'; ?></span><strong><?php echo $candidateType==='teacher'?count(array_filter($applications,fn($row)=>(int)$row['completed_subjects']>=(int)$row['subject_count'])):$admittedCount; ?></strong></div></div><div class="col-4"><div class="admission-stat rejected"><span><?php echo $candidateType==='teacher'?'Exams not started':'Not admitted'; ?></span><strong><?php echo $candidateType==='teacher'?count(array_filter($applications,fn($row)=>(int)$row['completed_subjects']===0)):$rejectedCount; ?></strong></div></div></div>
    <div class="row g-4">
        <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Create <?php echo $candidateType==='teacher'?'teacher interview exam':'student entrance exam'; ?></h2></div><div class="card-body"><form method="post"><input type="hidden" name="action" value="create_entrance_exam"><input type="hidden" name="candidate_type" value="<?php echo htmlspecialchars($candidateType); ?>"><label class="form-label">Exam title</label><input class="form-control mb-3" name="title" required><?php if($candidateType==='student'): ?><div class="mb-3"><label class="form-label">Target class</label><select class="form-select" name="class_id" id="entrance_target_class" required><option value="">Select class</option><?php foreach($classes as $r): ?><option value="<?php echo (int)$r['id']; ?>"><?php echo htmlspecialchars($r['name']); ?></option><?php endforeach; ?></select></div><label class="form-label">Subjects included</label><div class="subject-picker mb-1" id="entrance_subject_picker"><?php foreach($subjects as $r): ?><label class="subject-choice" data-class-ids="<?php echo htmlspecialchars(implode(',', $classSubjectIds[(int)$r['id']] ?? [])); ?>" hidden><input type="checkbox" name="subject_ids[]" value="<?php echo (int)$r['id']; ?>"><span><?php echo htmlspecialchars($r['name']); ?></span></label><?php endforeach; ?></div><div id="entrance_subject_hint" class="form-text mb-3">Select a class to see its assigned subjects.</div><?php else: ?><label class="form-label">Interview subjects / sections <span class="text-muted fw-normal">(pick 2+ for a grouped interview exam)</span></label><div class="subject-picker mb-1"><?php foreach($subjects as $r): $sid=(int)$r['id']; $normNm=mb_strtolower(trim((string)$r['name']),'UTF-8'); $linkedNames=array_values(array_filter(array_map(fn($cid)=>$classNamesById[$cid]??'',$classSubjectIds[$sid]??[]))); ?><label class="subject-choice"><input type="checkbox" name="subject_ids[]" value="<?php echo $sid; ?>"><span><?php echo htmlspecialchars($r['name']); ?><?php if(($subjectNameCounts[$normNm]??1)>1 && $linkedNames): ?> <small class="text-muted">(<?php echo htmlspecialchars($linkedNames[0]); ?>)</small><?php endif; ?></span></label><?php endforeach; ?></div><div class="form-text mb-3">Select 2 or more sections to run as one grouped timed sitting with tabs (no class enrollment is made).</div><?php endif; ?><div class="row"><div class="col-md-6 mb-3"><label class="form-label">Assigned teacher</label><select class="form-select" name="teacher_id" required><option value="">Select teacher or admin</option><?php foreach($teachers as $r): ?><option value="<?php echo (int)$r['id']; ?>"><?php echo htmlspecialchars($r['full_name'].' · '.ucfirst($r['role'])); ?></option><?php endforeach; ?></select></div><div class="col-md-3 mb-3"><label class="form-label">Total duration (min)</label><input class="form-control" type="number" name="time_limit" min="1" max="600" value="60" required></div><?php if($candidateType==='teacher'): ?><div class="col-md-3 mb-3"><label class="form-label">Marks per question</label><input class="form-control" type="number" name="marks_per_question" min="0.01" max="1000" step="0.01" value="1" required></div><?php endif; ?></div><div class="row"><div class="col-6 col-md-3 mb-3"><label class="form-label">Start date</label><input class="form-control" type="date" name="start_date" required></div><div class="col-6 col-md-3 mb-3"><label class="form-label">Start time</label><input class="form-control" type="time" name="start_time" required></div><div class="col-6 col-md-3 mb-3"><label class="form-label">End date</label><input class="form-control" type="date" name="end_date" required></div><div class="col-6 col-md-3 mb-3"><label class="form-label">End time</label><input class="form-control" type="time" name="end_time" required></div></div><div class="form-text mb-2">All exam dates and times use Nigeria time (WAT / Africa/Lagos). Total duration applies to the entire exam sitting.</div><div class="d-flex flex-wrap gap-4 mb-3"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="create_entrance_calc" name="show_calculator" value="1"><label class="form-check-label fw-semibold" for="create_entrance_calc"><i class="fas fa-calculator me-1 text-primary"></i>Enable Scientific Calculator</label></div><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="create_entrance_ff" name="show_four_figure_table" value="1"><label class="form-check-label fw-semibold" for="create_entrance_ff"><i class="fas fa-table me-1 text-success"></i>Enable Nigerian 4-Figure Table</label></div></div><button class="btn btn-primary"><i class="fas fa-plus me-2"></i><?php echo $candidateType==='teacher'?'Create interview exam':'Create grouped exam'; ?></button></form></div></div></div>
        <div class="col-lg-6"><div class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Create <?php echo $candidateType==='teacher'?'interview candidate':'student candidate'; ?> login</h2></div><div class="card-body"><form method="post"><input type="hidden" name="action" value="create_candidate"><label class="form-label">Candidate name</label><input class="form-control mb-3" name="full_name" required><label class="form-label">Email/login</label><input class="form-control mb-3" name="email" type="email" required><label class="form-label">Password to give candidate</label><div class="input-group mb-3"><input class="form-control entrance-password" name="password" minlength="8" required><button class="btn btn-outline-primary generate-entrance-password" type="button">Generate</button></div><label class="form-label">Entrance exam</label><select class="form-select mb-3" name="entrance_exam_id" required><option value="">Select exam</option><?php foreach($candidateType==='teacher'?$publishedInterviewExams:$entranceExams as $r): ?><option value="<?php echo (int)$r['exam_id']; ?>"><?php echo htmlspecialchars($candidateType==='teacher'?$r['title']:$r['title'].' - '.$r['class_name'].' ('.$r['subject_count'].' subjects)'); ?></option><?php endforeach; ?></select><button class="btn btn-success" <?php echo !($candidateType==='teacher'?$publishedInterviewExams:$entranceExams) ? 'disabled' : ''; ?>>Create candidate</button></form><small class="text-muted d-block mt-2">Generated passwords use the normal student format: Famaiis followed by three digits. <?php echo $candidateType==='teacher'?'Interview candidates take the exam and view scores; no class admission is needed.':'Candidates remain outside the class roster until admitted.'; ?></small></div></div></div>
    </div>
    <?php endif; ?>
    <?php if ($showExamsSection): ?>
    <div class="card <?php echo $activeTab==='teachers'?'mt-4':''; ?>"><div class="card-header"><h2 class="h5 mb-0"><?php echo $candidateType==='teacher'?'Teacher interview exams':'Student entrance exams'; ?></h2></div><div class="table-responsive"><table class="table table-striped mb-0"><thead><tr><th>Exam</th><th><?php echo $candidateType==='teacher'?'Sections &amp; marks':'Target class and subjects'; ?></th><th>Timer &amp; schedule (WAT)</th><th>Assigned staff</th><th>Questions</th><th>Published</th><th>Actions</th></tr></thead><tbody><?php foreach($entranceExams as $r): $rSchedState = examScheduleState($r['availability_start'] ?? null, $r['availability_end'] ?? null); $rStartDt = examScheduleDateTime($r['availability_start'] ?? null); $rEndDt = examScheduleDateTime($r['availability_end'] ?? null); $rowSections = $entranceExamSections[(int)$r['exam_id']] ?? []; ?><tr><td><strong><?php echo htmlspecialchars($r['title']); ?></strong></td><td><?php if($candidateType==='teacher'): ?><?php echo htmlspecialchars((int)$r['subject_count'] > 1 ? $r['subject_names'] : 'Single interview exam'); ?><br><small><?php echo (int)$r['subject_count']; ?> section(s) · <?php echo htmlspecialchars((string)$r['marks_per_question']); ?> marks/question</small><?php else: ?><?php echo htmlspecialchars($r['class_name'].' / '.$r['subject_names']); ?><br><small><?php echo (int)$r['subject_count']; ?> subject sections</small><?php $recS = $entranceRecSettings; ?><div class="mt-1"><a href="entrance_admissions.php?tab=recommendation" class="badge bg-info-subtle text-info-emphasis border border-info-subtle text-decoration-none" title="Edit global placement grade thresholds">Direct &ge;<?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$recS['direct_cutoff'])); ?> &middot; Int. &ge;<?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$recS['intervention_min'])); ?> &middot; Step &le;<?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$recS['step_down_max'])); ?></a></div><?php endif; ?></td><td><strong><?php echo (int)$r['time_limit']; ?> min</strong> total<br><?php if($rStartDt && $rEndDt): ?><small class="text-muted"><?php echo htmlspecialchars(formatExamSchedule($r['availability_start'])); ?> &ndash;<br><?php echo htmlspecialchars(formatExamSchedule($r['availability_end'])); ?></small><br><span class="badge bg-<?php echo $rSchedState==='open'?'success':($rSchedState==='upcoming'?'warning text-dark':'secondary'); ?>"><?php echo ucfirst($rSchedState); ?></span><?php else: ?><span class="badge bg-danger-subtle text-danger">No schedule set</span><?php endif; ?><?php $rToolFlags = examToolsGetExamFlags($db, (int)$r['exam_id']); if($rToolFlags['show_calculator'] || $rToolFlags['show_four_figure_table']): ?><div class="mt-1 d-flex flex-wrap gap-1"><?php if($rToolFlags['show_calculator']): ?><span class="badge bg-primary-subtle text-primary"><i class="fas fa-calculator me-1"></i>Calc</span><?php endif; ?><?php if($rToolFlags['show_four_figure_table']): ?><span class="badge bg-success-subtle text-success"><i class="fas fa-table me-1"></i>4-Fig</span><?php endif; ?></div><?php endif; ?></td><td><?php echo htmlspecialchars($r['teacher_name']); ?></td><td><strong><?php echo (int)$r['question_count']; ?></strong><?php if(count($rowSections) > 1): ?><div class="mt-1 d-flex flex-wrap gap-1"><?php foreach($rowSections as $sec): ?><a class="badge text-bg-light border text-decoration-none" href="../teacher/question_management.php?exam_id=<?php echo (int)$sec['exam_id']; ?>&amp;class_id=<?php echo (int)$sec['class_id']; ?>&amp;subject_id=<?php echo (int)$sec['subject_id']; ?>&amp;entrance=1" title="Manage <?php echo htmlspecialchars($sec['subject_name']); ?> questions"><?php echo htmlspecialchars($sec['subject_name']); ?>: <?php echo (int)$sec['question_count']; ?></a><?php endforeach; ?></div><?php endif; ?></td><td><span class="badge bg-<?php echo $r['is_published']?'success':'secondary'; ?>"><?php echo $r['is_published']?'Published':'Draft'; ?></span></td><td class="text-nowrap"><?php if(count($rowSections) === 1): $onlySec=$rowSections[0]; ?><a class="btn btn-sm btn-outline-info me-1 mb-1" href="../teacher/question_management.php?exam_id=<?php echo (int)$onlySec['exam_id']; ?>&amp;class_id=<?php echo (int)$onlySec['class_id']; ?>&amp;subject_id=<?php echo (int)$onlySec['subject_id']; ?>&amp;entrance=1"><i class="fas fa-list-check me-1"></i>Questions</a><?php elseif(count($rowSections) > 1): ?><div class="btn-group me-1 mb-1"><button type="button" class="btn btn-sm btn-outline-info dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-list-check me-1"></i>Questions</button><ul class="dropdown-menu"><?php foreach($rowSections as $sec): ?><li><a class="dropdown-item" href="../teacher/question_management.php?exam_id=<?php echo (int)$sec['exam_id']; ?>&amp;class_id=<?php echo (int)$sec['class_id']; ?>&amp;subject_id=<?php echo (int)$sec['subject_id']; ?>&amp;entrance=1"><?php echo htmlspecialchars($sec['subject_name']); ?> <span class="badge bg-secondary ms-1"><?php echo (int)$sec['question_count']; ?></span></a></li><?php endforeach; ?></ul></div><?php endif; ?><button type="button" class="btn btn-sm btn-primary me-1 mb-1" data-bs-toggle="modal" data-bs-target="#editEntranceExamModal-<?php echo (int)$r['exam_id']; ?>"><i class="fas fa-pen me-1"></i>Edit exam</button><form method="post" class="d-inline me-1"><input type="hidden" name="action" value="publish_entrance_exam"><input type="hidden" name="exam_id" value="<?php echo (int)$r['exam_id']; ?>"><input type="hidden" name="publish" value="<?php echo $r['is_published']?0:1; ?>"><button class="btn btn-sm btn-outline-<?php echo $r['is_published']?'warning':'success'; ?> mb-1"><?php echo $r['is_published']?'Unpublish':'Publish'; ?></button></form><?php if((int)$r['application_count']===0&&(int)$r['attempt_count']===0): ?><form method="post" class="d-inline" data-confirm="Delete this unused entrance exam and its subject sections?"><input type="hidden" name="action" value="delete_entrance_exam"><input type="hidden" name="exam_id" value="<?php echo (int)$r['exam_id']; ?>"><button class="btn btn-sm btn-outline-danger mb-1"><i class="fas fa-trash me-1"></i>Delete</button></form><?php else: ?><button class="btn btn-sm btn-outline-secondary mb-1" disabled title="Exam has candidates or attempts">In use</button><?php endif; ?></td></tr><?php endforeach; ?><?php if(!$entranceExams): ?><tr><td colspan="7" class="text-muted">No exams created yet.</td></tr><?php endif; ?></tbody></table></div></div>
    <?php foreach($entranceExams as $r):
        $rStartDt = examScheduleDateTime($r['availability_start'] ?? null);
        $rEndDt = examScheduleDateTime($r['availability_end'] ?? null);
        $rStartDate = $rStartDt ? $rStartDt->format('Y-m-d') : '';
        $rStartTime = $rStartDt ? $rStartDt->format('H:i') : '';
        $rEndDate = $rEndDt ? $rEndDt->format('Y-m-d') : '';
        $rEndTime = $rEndDt ? $rEndDt->format('H:i') : '';
        $isLocked = (int)$r['attempt_count'] > 0;
        $currentSubjectList = $entranceExamSubjects[(int)$r['exam_id']] ?? [];
    ?>
    <div class="modal fade" id="editEntranceExamModal-<?php echo (int)$r['exam_id']; ?>" tabindex="-1" aria-labelledby="editEntranceExamLabel-<?php echo (int)$r['exam_id']; ?>" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <form method="post" class="modal-content border-0 shadow-lg student-entrance-edit-form" style="border-radius:16px;overflow:hidden;" data-original-class="<?php echo (int)$r['target_class_id']; ?>" data-locked="<?php echo $isLocked ? '1' : '0'; ?>">
                <div class="modal-header text-white" style="background:var(--brand-navy);">
                    <div>
                        <h5 class="modal-title mb-0 fw-bold text-white" id="editEntranceExamLabel-<?php echo (int)$r['exam_id']; ?>" style="color:#fff !important;">
                            <i class="fas fa-pen-to-square me-2"></i>Edit <?php echo $candidateType==='teacher'?'Interview Exam':'Entrance Exam'; ?>
                        </h5>
                        <small class="text-white-50"><?php echo htmlspecialchars($r['title']); ?></small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                        <input type="hidden" name="action" value="<?php echo $candidateType==='teacher'?'update_teacher_exam':'update_student_entrance_exam'; ?>">
                        <input type="hidden" name="exam_id" value="<?php echo (int)$r['exam_id']; ?>">
                        <?php if($candidateType==='student' && $isLocked): ?>
                            <div class="alert alert-info py-2 px-3 small mb-3">
                                <i class="fas fa-lock me-1"></i> Candidates already have attempts on this exam. <strong>Target class and subjects are locked</strong> and preserved automatically — you can freely update the title, timer, schedule, and assigned teacher.
                            </div>
                        <?php endif; ?>
                        <div class="row g-3">
                            <div class="col-md-8">
                                <label class="form-label">Exam title</label>
                                <input class="form-control" name="title" value="<?php echo htmlspecialchars($r['title']); ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Total duration (minutes)</label>
                                <input class="form-control" type="number" name="time_limit" min="<?php echo $candidateType==='student' ? max(1, count($currentSubjectList)) : 1; ?>" max="600" value="<?php echo (int)$r['time_limit']; ?>" required>
                            </div>
                            <div class="col-md-<?php echo $candidateType==='teacher'?'6':'12'; ?>">
                                <label class="form-label">Assigned teacher</label>
                                <select class="form-select" name="teacher_id" required>
                                    <?php foreach($teachers as $teacher): ?>
                                        <option value="<?php echo (int)$teacher['id']; ?>" <?php echo (int)$teacher['id']===(int)$r['teacher_id']?'selected':''; ?>><?php echo htmlspecialchars($teacher['full_name'].' · '.ucfirst($teacher['role'])); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php if($candidateType==='teacher'): ?>
                            <div class="col-md-6">
                                <label class="form-label">Marks per question</label>
                                <input class="form-control" type="number" name="marks_per_question" min="0.01" max="1000" step="0.01" value="<?php echo htmlspecialchars((string)$r['marks_per_question']); ?>" required>
                            </div>
                            <?php endif; ?>
                        </div>
                        <div class="border rounded-3 p-3 mt-3 bg-light">
                            <div class="fw-bold small text-uppercase text-muted mb-2"><i class="fas fa-calendar-alt me-1"></i>Schedule window (Nigeria time / WAT)</div>
                            <div class="row g-3">
                                <div class="col-6 col-md-3"><label class="form-label">Start date</label><input class="form-control" type="date" name="start_date" value="<?php echo htmlspecialchars($rStartDate); ?>" required></div>
                                <div class="col-6 col-md-3"><label class="form-label">Start time</label><input class="form-control" type="time" name="start_time" value="<?php echo htmlspecialchars($rStartTime); ?>" required></div>
                                <div class="col-6 col-md-3"><label class="form-label">End date</label><input class="form-control" type="date" name="end_date" value="<?php echo htmlspecialchars($rEndDate); ?>" required></div>
                                <div class="col-6 col-md-3"><label class="form-label">End time</label><input class="form-control" type="time" name="end_time" value="<?php echo htmlspecialchars($rEndTime); ?>" required></div>
                            </div>
                        </div>
                        <?php $editToolFlags = examToolsGetExamFlags($db, (int)$r['exam_id']); ?>
                        <div class="border rounded-3 p-3 mt-3 bg-light">
                            <div class="fw-bold small text-uppercase text-muted mb-2"><i class="fas fa-toolbox me-1"></i>Candidate exam tools</div>
                            <div class="d-flex flex-wrap gap-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="edit_calc_<?php echo (int)$r['exam_id']; ?>" name="show_calculator" value="1" <?php echo !empty($editToolFlags['show_calculator']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="edit_calc_<?php echo (int)$r['exam_id']; ?>"><i class="fas fa-calculator me-1 text-primary"></i>Enable Scientific Calculator</label>
                                </div>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="edit_ff_<?php echo (int)$r['exam_id']; ?>" name="show_four_figure_table" value="1" <?php echo !empty($editToolFlags['show_four_figure_table']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="edit_ff_<?php echo (int)$r['exam_id']; ?>"><i class="fas fa-table me-1 text-success"></i>Enable Nigerian 4-Figure Table</label>
                                </div>
                            </div>
                        </div>
                        <?php if($candidateType==='student'): ?>
                        <div class="mt-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label mb-0">Target class <?php if($isLocked): ?><span class="badge bg-secondary ms-1"><i class="fas fa-lock me-1"></i>Locked</span><?php endif; ?></label>
                            </div>
                            <?php if($isLocked): ?>
                                <input type="hidden" name="class_id" value="<?php echo (int)$r['target_class_id']; ?>">
                            <?php endif; ?>
                            <select class="form-select mb-3 entrance-edit-class" <?php echo $isLocked ? 'disabled' : 'name="class_id" required'; ?>>
                                <?php foreach($classes as $editClass): ?>
                                    <option value="<?php echo (int)$editClass['id']; ?>" <?php echo (int)$editClass['id']===(int)$r['target_class_id']?'selected':''; ?>><?php echo htmlspecialchars($editClass['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label mb-0">Subjects included <?php if($isLocked): ?><span class="badge bg-secondary ms-1"><i class="fas fa-lock me-1"></i>Locked</span><?php endif; ?></label>
                                <span class="badge bg-primary-subtle text-primary entrance-edit-subject-count"><?php echo count($currentSubjectList); ?> selected</span>
                            </div>
                            <?php if($isLocked): ?>
                                <?php foreach($currentSubjectList as $lockedSid): ?>
                                    <input type="hidden" name="subject_ids[]" value="<?php echo (int)$lockedSid; ?>">
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <div class="subject-picker entrance-edit-picker" style="max-height:240px;">
                                <?php foreach($subjects as $editSubject):
                                    $sid = (int)$editSubject['id'];
                                    $isChecked = in_array($sid, $currentSubjectList, true);
                                    $linkedClasses = $classSubjectIds[$sid] ?? [];
                                    $isLinkedToCurrent = in_array((int)$r['target_class_id'], $linkedClasses, true);
                                ?>
                                    <label class="subject-choice" data-class-ids="<?php echo htmlspecialchars(implode(',', $linkedClasses)); ?>" data-original="<?php echo $isChecked ? '1' : '0'; ?>" <?php echo ($isChecked || $isLinkedToCurrent) ? '' : 'hidden'; ?>>
                                        <input type="checkbox" <?php echo $isLocked ? 'disabled' : 'name="subject_ids[]"'; ?> value="<?php echo $sid; ?>" <?php echo $isChecked ? 'checked' : ''; ?>>
                                        <span><?php echo htmlspecialchars($editSubject['name']); ?><?php if($isChecked && !$isLinkedToCurrent): ?> <small class="text-muted">(kept)</small><?php endif; ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <?php if(!$isLocked): ?>
                                <div class="form-text mt-1">Leave the target class and subjects untouched to keep them exactly as they are. Removing a subject also deletes its questions and unpublishes the exam.</div>
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        <div class="mt-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label mb-0">Interview subjects / sections <?php if($isLocked): ?><span class="badge bg-secondary ms-1"><i class="fas fa-lock me-1"></i>Locked</span><?php endif; ?></label>
                                <span class="badge bg-primary-subtle text-primary entrance-edit-subject-count"><?php echo count($currentSubjectList); ?> selected</span>
                            </div>
                            <?php if($isLocked): ?>
                                <?php foreach($currentSubjectList as $lockedSid): ?>
                                    <input type="hidden" name="subject_ids[]" value="<?php echo (int)$lockedSid; ?>">
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <div class="subject-picker entrance-edit-picker" style="max-height:240px;">
                                <?php foreach($subjects as $editSubject):
                                    $sid = (int)$editSubject['id'];
                                    $isChecked = in_array($sid, $currentSubjectList, true);
                                    $normNm = mb_strtolower(trim((string)$editSubject['name']), 'UTF-8');
                                    $linkedNames = array_values(array_filter(array_map(fn($cid)=>$classNamesById[$cid]??'',$classSubjectIds[$sid]??[])));
                                ?>
                                    <label class="subject-choice" data-original="<?php echo $isChecked ? '1' : '0'; ?>">
                                        <input type="checkbox" <?php echo $isLocked ? 'disabled' : 'name="subject_ids[]"'; ?> value="<?php echo $sid; ?>" <?php echo $isChecked ? 'checked' : ''; ?>>
                                        <span><?php echo htmlspecialchars($editSubject['name']); ?><?php if(($subjectNameCounts[$normNm]??1)>1 && $linkedNames): ?> <small class="text-muted">(<?php echo htmlspecialchars($linkedNames[0]); ?>)</small><?php endif; ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="form-text mt-1">Select 2+ sections to run as a grouped multi-tab interview exam. Untouched sections are preserved automatically.</div>
                        </div>
                        <?php endif; ?>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary px-4"><i class="fas fa-save me-1"></i>Save changes</button>
                </div>
            </form>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($showApplicationsSection): ?>
    <?php if ($activeTab === 'applications'): ?>
    <div class="row g-3 mb-4"><div class="col-4"><div class="admission-stat pending"><span>Awaiting decision</span><strong><?php echo $pendingCount; ?></strong></div></div><div class="col-4"><div class="admission-stat admitted"><span>Admitted</span><strong><?php echo $admittedCount; ?></strong></div></div><div class="col-4"><div class="admission-stat rejected"><span>Not admitted</span><strong><?php echo $rejectedCount; ?></strong></div></div></div>
    <?php endif; ?>
    <div class="card <?php echo $activeTab==='teachers'?'mt-4':''; ?>"><div class="card-header"><h2 class="h5 mb-0"><?php echo $candidateType==='teacher'?'Teacher interview applicants':'Candidate applications'; ?></h2></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Candidate</th><th><?php echo $candidateType==='teacher'?'Interview exam':'Entrance exam'; ?></th><th>Progress</th><th>Total score</th><th><?php echo $candidateType==='teacher'?'Interview status':'Admission status'; ?></th><th>Results &amp; Print</th><th class="app-actions-col text-end">Actions</th></tr></thead><tbody><?php foreach($applications as $r): $hasSubmitted = (int)$r['completed_subjects'] > 0; $isComplete = (int)$r['subject_count'] > 0 && (int)$r['completed_subjects'] >= (int)$r['subject_count']; $gaId = (int)($r['group_attempt_id'] ?? 0); $resultUrl = $gaId > 0 ? '../student/group_exam_completion.php?group_attempt_id='.$gaId : 'entrance_result_view.php?application_id='.(int)$r['id'].'&summary=1'; $qaUrl = $gaId > 0 ? '../student/group_exam_review.php?group_attempt_id='.$gaId.'&from=entrance&tab='.urlencode($activeTab) : 'entrance_result_view.php?application_id='.(int)$r['id']; $pdfUrl = $gaId > 0 ? '../student/group_exam_pdf.php?group_attempt_id='.$gaId : 'entrance_result_view.php?application_id='.(int)$r['id'].'&pdf=1'; ?><tr><td><strong class="d-block"><?php echo htmlspecialchars($r['full_name']); ?></strong><span class="app-meta-line"><?php echo htmlspecialchars($r['email']); ?></span><span class="app-meta-line"><?php echo $candidateType==='teacher'?'Interview candidate · not enrolled':'Target: '.htmlspecialchars($r['class_name']); ?></span><?php if($candidateType==='student' && $r['status']==='admitted' && !empty($r['admitted_class_name'])): ?><span class="app-meta-admitted"><i class="fas fa-check-circle"></i>Admitted: <?php echo htmlspecialchars($r['admitted_class_name']); ?></span><?php endif; ?></td><td><span class="fw-semibold text-dark" style="font-size:.88rem;line-height:1.35;display:inline-block;max-width:190px;"><?php echo htmlspecialchars($r['exam_title']); ?></span></td><td><?php if($candidateType==='teacher'): ?><span class="app-progress-chip <?php echo $hasSubmitted?'is-done':''; ?>"><?php echo $hasSubmitted?'Submitted':'Not started'; ?></span><?php else: ?><span class="app-progress-chip <?php echo $isComplete?'is-done':''; ?>"><?php echo (int)$r['completed_subjects'].' / '.(int)$r['subject_count']; ?> submitted</span><?php endif; ?></td><td><div class="fw-bold text-dark"><?php echo $r['score_total']===null?'—':htmlspecialchars(number_format((float)$r['score_total'],2)); ?></div><?php if($candidateType==='student' && isset($entranceAppRecommendations[(int)$r['id']])): $ev=$entranceAppRecommendations[(int)$r['id']]['evaluation']; ?><span class="app-rec-badge bg-<?php echo htmlspecialchars($ev['badge_class']); ?>"><?php echo htmlspecialchars($ev['short_label']); ?></span><?php endif; ?></td><td><?php if($candidateType==='teacher'): ?><span class="badge bg-<?php echo $isComplete?'success':'info text-dark'; ?>"><?php echo $isComplete?'Completed':'Applicant'; ?></span><?php else: ?><span class="badge bg-<?php echo $r['status']==='admitted'?'success':($r['status']==='rejected'?'danger':'warning text-dark'); ?>"><?php echo htmlspecialchars(ucfirst($r['status'])); ?></span><?php endif; ?></td><td><?php if($hasSubmitted || ($candidateType==='student' && $r['status']==='admitted')): ?><div class="app-print-grid"><?php if($hasSubmitted): ?><a class="btn btn-outline-primary" href="<?php echo htmlspecialchars($qaUrl); ?>" title="View Q & A and Print"><i class="fas fa-print"></i>Q &amp; A</a><a class="btn btn-outline-secondary" href="<?php echo htmlspecialchars($resultUrl); ?>" title="Score summary">Summary</a><a class="btn btn-outline-success<?php echo $candidateType==='student'?'':' btn-span-2'; ?>" href="<?php echo htmlspecialchars($pdfUrl); ?>" title="Download Result PDF"><i class="fas fa-file-pdf"></i>PDF</a><?php if($candidateType==='student'): ?><a class="btn btn-dark" href="entrance_recommendation.php?application_id=<?php echo (int)$r['id']; ?>" target="_blank" title="Auto-generated Recommendation Letter"><i class="fas fa-file-signature"></i>Recommend</a><?php endif; ?><?php endif; ?><?php if($candidateType==='student' && $r['status']==='admitted'): ?><a class="btn btn-success btn-span-2" href="entrance_admission_letter.php?application_id=<?php echo (int)$r['id']; ?>" target="_blank" title="Printable Notification of Admission"><i class="fas fa-envelope-open-text"></i>Admission Letter</a><?php endif; ?></div><?php else: ?><span class="text-muted small">Not submitted</span><?php endif; ?></td><td class="app-actions-col text-end"><button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#manageCandidateModal-<?php echo (int)$r['id']; ?>"><i class="fas fa-user-cog me-1"></i>Manage</button></td></tr><?php endforeach; ?><?php if(!$applications): ?><tr><td colspan="7" class="text-muted">No applicants yet.</td></tr><?php endif; ?></tbody></table></div></div>
    <?php foreach($applications as $r):
        $hasSubmitted = (int)$r['completed_subjects'] > 0;
        $statusBadge = $candidateType==='teacher'
            ? ((int)$r['completed_subjects']>=(int)$r['subject_count'] ? '<span class="badge bg-success">Exam completed</span>' : '<span class="badge bg-info text-dark">Interview applicant</span>')
            : '<span class="badge bg-'.($r['status']==='admitted'?'success':($r['status']==='rejected'?'danger':'warning text-dark')).'">'.htmlspecialchars(ucfirst($r['status'])).'</span>';
    ?>
    <div class="modal fade" id="manageCandidateModal-<?php echo (int)$r['id']; ?>" tabindex="-1" aria-labelledby="manageCandidateLabel-<?php echo (int)$r['id']; ?>" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="border-radius:16px;overflow:hidden;">
                <div class="modal-header text-white" style="background:var(--brand-navy);">
                    <div>
                        <h5 class="modal-title mb-0 fw-bold text-white" id="manageCandidateLabel-<?php echo (int)$r['id']; ?>" style="color:#fff !important;">
                            <i class="fas fa-user-pen me-2"></i>Manage Candidate
                        </h5>
                        <small class="text-white-50"><?php echo htmlspecialchars($r['full_name'].' · '.$r['email']); ?></small>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                        <div>
                            <div class="fw-bold"><?php echo htmlspecialchars($r['exam_title']); ?></div>
                            <small class="text-muted"><?php echo $candidateType==='teacher'?'Teacher interview candidate':('Target class: '.htmlspecialchars($r['class_name'])); ?> &middot; Score: <strong><?php echo $r['score_total']===null?'-':htmlspecialchars(number_format((float)$r['score_total'],2)); ?></strong></small>
                        </div>
                        <?php echo $statusBadge; ?>
                    </div>

                    <div class="border rounded-3 p-3 mb-3">
                        <h6 class="fw-bold mb-3 text-primary"><i class="fas fa-id-card me-2"></i>Candidate Details &amp; Password</h6>
                        <form method="post">
                            <input type="hidden" name="action" value="update_candidate">
                            <input type="hidden" name="student_id" value="<?php echo (int)$r['user_id']; ?>">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label">Full name</label>
                                    <input class="form-control" name="full_name" value="<?php echo htmlspecialchars($r['full_name']); ?>" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Email / login</label>
                                    <input class="form-control" type="email" name="email" value="<?php echo htmlspecialchars($r['email']); ?>" required>
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Replace password <span class="text-muted fw-normal">(leave blank to keep current password)</span></label>
                                    <div class="input-group">
                                        <input class="form-control entrance-password" name="password" minlength="8" placeholder="Minimum 8 characters">
                                        <button class="btn btn-outline-primary generate-entrance-password" type="button">Generate</button>
                                    </div>
                                </div>
                            </div>
                            <div class="mt-3 text-end">
                                <button class="btn btn-primary px-4"><i class="fas fa-save me-1"></i>Save candidate</button>
                            </div>
                        </form>
                    </div>

                    <div class="border rounded-3 p-3 mb-3 bg-light">
                        <?php if($candidateType==='teacher'): ?>
                            <h6 class="fw-bold mb-3 text-primary"><i class="fas fa-file-signature me-2"></i>Assigned Interview Exam</h6>
                            <form method="post" class="row g-2 align-items-end">
                                <input type="hidden" name="action" value="update_candidate_exam">
                                <input type="hidden" name="application_id" value="<?php echo (int)$r['id']; ?>">
                                <div class="col-md-8">
                                    <label class="form-label">Interview exam</label>
                                    <select class="form-select" name="exam_id" required>
                                        <?php foreach($publishedInterviewExams as $interviewExam): ?>
                                            <option value="<?php echo (int)$interviewExam['exam_id']; ?>" <?php echo (int)$interviewExam['exam_id']===(int)$r['exam_id']?'selected':''; ?>><?php echo htmlspecialchars($interviewExam['title']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <button class="btn btn-outline-primary w-100">Save assignment</button>
                                </div>
                            </form>
                        <?php else: ?>
                            <h6 class="fw-bold mb-3 text-primary"><i class="fas fa-school me-2"></i>Assigned Entrance Class / Exam</h6>
                            <form method="post" class="row g-2 align-items-end">
                                <input type="hidden" name="action" value="update_student_candidate_exam">
                                <input type="hidden" name="application_id" value="<?php echo (int)$r['id']; ?>">
                                <div class="col-md-8">
                                    <label class="form-label">Entrance class &amp; exam</label>
                                    <select class="form-select" name="exam_id" required>
                                        <?php foreach($entranceExams as $studentEntranceExam): ?>
                                            <option value="<?php echo (int)$studentEntranceExam['exam_id']; ?>" <?php echo (int)$studentEntranceExam['exam_id']===(int)$r['exam_id']?'selected':''; ?>><?php echo htmlspecialchars($studentEntranceExam['class_name'].' · '.$studentEntranceExam['title']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <button class="btn btn-outline-primary w-100">Save assignment</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>

                    <?php if($candidateType==='student' && isset($entranceAppRecommendations[(int)$r['id']])):
                        $mRec = $entranceAppRecommendations[(int)$r['id']];
                        $mEval = $mRec['evaluation'];
                    ?>
                    <div class="border rounded-3 p-3 mb-3 bg-light">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                            <h6 class="fw-bold mb-0 text-primary"><i class="fas fa-file-signature me-2"></i>Auto-Generated Recommendation</h6>
                            <span class="badge bg-<?php echo htmlspecialchars($mEval['badge_class']); ?>"><?php echo htmlspecialchars($mEval['label']); ?></span>
                        </div>
                        <p class="small text-muted mb-2">
                            Overall: <strong><?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$mRec['overall_percentage'])); ?></strong>
                            &middot; Cut-off: <strong><?php echo htmlspecialchars(entranceRecommendationFmtPct((float)$mEval['direct_cutoff'])); ?></strong>
                            <?php if(!empty($mEval['below_cutoff_subjects'])): ?>
                                &middot; Below cut-off: <strong><?php echo htmlspecialchars(implode(', ', $mEval['below_cutoff_subjects'])); ?></strong>
                            <?php endif; ?>
                        </p>
                        <a class="btn btn-sm btn-dark" href="entrance_recommendation.php?application_id=<?php echo (int)$r['id']; ?>" target="_blank">
                            <i class="fas fa-print me-1"></i>Open &amp; Print Recommendation Letter
                        </a>
                    </div>
                    <?php endif; ?>

                    <?php if(($candidateType==='student' && (in_array($r['status'], ['pending','admitted'], true) || ($r['status']!=='rejected' && $hasSubmitted))) || ($candidateType==='teacher' && $hasSubmitted)):
                        $defaultAdmitClassId = (int)($r['admitted_class_id'] ?: $r['target_class_id']);
                        $recSuggestedName = '';
                        if ($candidateType === 'student' && $r['status'] === 'pending' && isset($entranceAppRecommendations[(int)$r['id']])) {
                            $recDataForSelect = $entranceAppRecommendations[(int)$r['id']];
                            $recSuggestedName = (string)($recDataForSelect['evaluation']['recommended_class'] ?? '');
                            foreach ($classes as $clsOpt) {
                                if (strcasecmp(trim((string)$clsOpt['name']), trim($recSuggestedName)) === 0) {
                                    $defaultAdmitClassId = (int)$clsOpt['id'];
                                    break;
                                }
                            }
                        }
                    ?>
                    <div class="border rounded-3 p-3 mb-3">
                        <h6 class="fw-bold mb-3 text-primary"><i class="fas fa-gavel me-2"></i><?php echo $candidateType==='teacher'?'Interview Retake':'Admission Decision &amp; Retake Actions'; ?></h6>
                        <?php if($candidateType==='student' && in_array($r['status'], ['pending','admitted'], true)): ?>
                            <form method="post" class="mb-3">
                                <input type="hidden" name="action" value="review_application">
                                <input type="hidden" name="application_id" value="<?php echo (int)$r['id']; ?>">
                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="admit_class_<?php echo (int)$r['id']; ?>">
                                        <?php echo $r['status']==='admitted' ? 'Update admitted class' : 'Select class to admit student into'; ?>
                                        <?php if($recSuggestedName !== ''): ?>
                                            <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle ms-1">Recommended: <?php echo htmlspecialchars($recSuggestedName); ?></span>
                                        <?php endif; ?>
                                    </label>
                                    <select class="form-select" id="admit_class_<?php echo (int)$r['id']; ?>" name="admitted_class_id" required>
                                        <?php foreach($classes as $clsOpt): ?>
                                            <option value="<?php echo (int)$clsOpt['id']; ?>" <?php echo (int)$clsOpt['id'] === $defaultAdmitClassId ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($clsOpt['name']); ?><?php echo (int)$clsOpt['id']===(int)$r['target_class_id']?' (Applied class)':''; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text">After clicking <strong><?php echo $r['status']==='admitted' ? 'Update & Open Letter' : 'Admit to Class'; ?></strong>, the printable Notification of Admission letter will open immediately.</div>
                                </div>
                                <div class="d-flex flex-wrap gap-2">
                                    <button class="btn btn-success" name="decision" value="admitted">
                                        <i class="fas fa-check me-1"></i><?php echo $r['status']==='admitted' ? 'Update Class &amp; Open Notification' : 'Admit to Class'; ?>
                                    </button>
                                    <?php if($r['status']==='admitted'): ?>
                                        <a class="btn btn-outline-success" href="entrance_admission_letter.php?application_id=<?php echo (int)$r['id']; ?>" target="_blank">
                                            <i class="fas fa-print me-1"></i>Print Notification of Admission
                                        </a>
                                    <?php else: ?>
                                        <button class="btn btn-outline-danger" name="decision" value="rejected"><i class="fas fa-times me-1"></i>Reject</button>
                                    <?php endif; ?>
                                </div>
                            </form>
                        <?php endif; ?>
                        <?php if($r['status']!=='rejected' && $hasSubmitted): ?>
                            <form method="post" data-confirm="Allow this candidate to retake the full <?php echo $candidateType==='teacher'?'interview':'entrance'; ?> exam? Their previous scores will remain in the result history.">
                                <input type="hidden" name="action" value="grant_entrance_retake">
                                <input type="hidden" name="application_id" value="<?php echo (int)$r['id']; ?>">
                                <button class="btn btn-warning"><i class="fas fa-rotate-right me-1"></i>Allow <?php echo $candidateType==='teacher'?'interview':'entrance'; ?> retake</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div class="border border-danger-subtle rounded-3 p-3 bg-danger-subtle">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="fw-bold text-danger">Delete candidate</div>
                                <small class="text-danger-emphasis">Permanently removes this account, application, and all exam records.</small>
                            </div>
                            <form method="post" data-confirm="Delete this candidate account, application, and all exam records?">
                                <input type="hidden" name="action" value="delete_candidate">
                                <input type="hidden" name="application_id" value="<?php echo (int)$r['id']; ?>">
                                <button class="btn btn-outline-danger"><i class="fas fa-trash me-1"></i>Delete candidate</button>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>
<script>
document.querySelectorAll('.generate-entrance-password').forEach(function(button){button.addEventListener('click',function(){var input=button.closest('.input-group').querySelector('.entrance-password');input.value='Famaiis'+(100+crypto.getRandomValues(new Uint32Array(1))[0]%900);input.type='text';input.focus();});});
var entranceClass=document.getElementById('entrance_target_class');
var entrancePicker=document.getElementById('entrance_subject_picker');
var entranceHint=document.getElementById('entrance_subject_hint');
function filterEntranceSubjects(){
    if(!entranceClass||!entrancePicker)return;
    var selectedClass=entranceClass.value;var visibleCount=0;
    entrancePicker.querySelectorAll('.subject-choice').forEach(function(choice){
        var classIds=(choice.dataset.classIds||'').split(',');
        var show=!!selectedClass&&classIds.indexOf(selectedClass)!==-1;
        choice.hidden=!show;
        if(!show)choice.querySelector('input').checked=false;
        if(show)visibleCount++;
    });
    entranceHint.textContent=!selectedClass?'Select a class to see its assigned subjects.':(visibleCount?'Select one or more subjects for this class.':'No subjects are assigned to this class yet.');
}
if(entranceClass)entranceClass.addEventListener('change',filterEntranceSubjects);
filterEntranceSubjects();
document.querySelectorAll('.student-entrance-edit-form').forEach(function(form){
    var classSelect=form.querySelector('.entrance-edit-class');
    var picker=form.querySelector('.entrance-edit-picker');
    var countBadge=form.querySelector('.entrance-edit-subject-count');
    var isLocked=form.dataset.locked==='1';
    var originalClass=form.dataset.originalClass||'';
    if(!picker)return;
    function updateSubjectCount(){
        if(!countBadge)return;
        var count=picker.querySelectorAll('input[type="checkbox"]:checked').length;
        countBadge.textContent=count+' selected';
    }
    function filterEditSubjects(clearUnlinked){
        if(!classSelect||isLocked)return;
        var selectedClass=classSelect.value;
        var isOriginalClass=(selectedClass===originalClass);
        picker.querySelectorAll('.subject-choice').forEach(function(choice){
            var classIds=(choice.dataset.classIds||'').split(',');
            var linked=classIds.indexOf(selectedClass)!==-1;
            var isOriginal=choice.dataset.original==='1';
            var input=choice.querySelector('input[type="checkbox"]');
            var keepVisible=linked||(isOriginalClass&&isOriginal);
            choice.hidden=!keepVisible;
            if(!keepVisible && clearUnlinked && input){
                input.checked=false;
            }
        });
        updateSubjectCount();
    }
    picker.querySelectorAll('input[type="checkbox"]').forEach(function(input){
        input.addEventListener('change',updateSubjectCount);
    });
    if(classSelect && !isLocked){
        classSelect.addEventListener('change',function(){
            filterEditSubjects(true);
        });
        // Preserve already-selected subjects on initial load.
        filterEditSubjects(false);
    }
    updateSubjectCount();
});
</script>
<?php include '../includes/footer.php'; ?>
