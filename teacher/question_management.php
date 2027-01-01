<?php
require_once '../config/database.php';
require_once '../config/session.php'; // Added this to ensure session functions are available
require_once '../includes/question_copy.php';
require_once '../includes/group_exams.php';

// Check if user is logged in and is a teacher or admin
requireLogin();
if (!in_array(getUserRole(), ['teacher', 'admin'])) {
    header('Location: ../login.php');
    exit();
}

$message = '';
$import_report = null;
$questions = [];
$exam_subject = null;
$comprehension_passages = []; // Changed to array to store multiple passages

// Import uses POST/Redirect/GET so refreshing the result page cannot submit
// the uploaded file and insert the same questions again.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_SESSION['question_import_flash'])) {
    $flash = $_SESSION['question_import_flash'];
    unset($_SESSION['question_import_flash']);
    $message = $flash['message'] ?? '';
    $import_report = $flash['report'] ?? null;
}

// Rich question text is sent in an encoded payload because some shared hosts'
// ModSecurity rules reject legitimate HTML/editor markup in ordinary form
// fields before this page can process it. Decode only the known editor fields.
if (isset($_POST['question_payload']) && is_string($_POST['question_payload'])) {
    $payload_json = base64_decode($_POST['question_payload'], true);
    $payload = $payload_json !== false ? json_decode($payload_json, true) : null;
    if (is_array($payload)) {
        $unchanged_question_fields = array_values(array_intersect(
            ['question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'marking_scheme'],
            is_array($payload['_unchanged_fields'] ?? null) ? $payload['_unchanged_fields'] : []
        ));
        foreach (['question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'marking_scheme'] as $field) {
            if (isset($payload[$field]) && is_string($payload[$field])) {
                $_POST[$field] = $payload[$field];
            }
        }
    }
}
$unchanged_question_fields = $unchanged_question_fields ?? [];

try {
    $mysqli = getDBConnection();
    // Schema upgrades belong in deployment migrations. Running ALTER TABLE here
    // makes ordinary teacher page loads fail on hosted databases where the app
    // user correctly has no DDL privileges ("access denied").
    
    // Get parameters
    $exam_id = isset($_GET['exam_id']) ? (int)$_GET['exam_id'] : 0;
    $class_id = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;
    $subject_id = isset($_GET['subject_id']) ? (int)$_GET['subject_id'] : 0;
    $entrance_editor = (($_GET['entrance'] ?? '') === '1');
    if (!$entrance_editor) {
        $contextStmt = $mysqli->prepare("SELECT
            EXISTS(SELECT 1 FROM exam_subjects es WHERE es.exam_id=? AND es.class_id=? AND es.subject_id=? AND NOT EXISTS (SELECT 1 FROM entrance_exams ee WHERE ee.exam_subject_id=es.id)) AS is_regular,
            EXISTS(SELECT 1 FROM exam_subjects es JOIN entrance_exams ee ON ee.exam_subject_id=es.id WHERE es.exam_id=? AND es.class_id=? AND es.subject_id=?) AS is_entrance");
        $contextStmt->bind_param('iiiiii', $exam_id, $class_id, $subject_id, $exam_id, $class_id, $subject_id);
        $contextStmt->execute(); $context = $contextStmt->get_result()->fetch_assoc(); $contextStmt->close();
        $entrance_editor = !empty($context['is_entrance']) && empty($context['is_regular']);
    }
    
    // Validate parameters
    if (!$exam_id || !$class_id || !$subject_id) {
        header('Location: my_exams.php');
        exit();
    }
    
    // Get exam subject with explicit column names to avoid ambiguity
    $stmt = $mysqli->prepare("SELECT es.id as exam_subject_id, es.exam_id, es.subject_id, es.class_id, es.time_limit, es.created_at, es.resit_request_id,
                          e.title as exam_title, c.name as class_name, s.name as subject_name 
                          FROM exam_subjects es
                          JOIN exams e ON es.exam_id = e.id
                          JOIN classes c ON es.class_id = c.id
                          JOIN subjects s ON es.subject_id = s.id
                          WHERE es.exam_id = ? AND es.class_id = ? AND es.subject_id = ?
                            AND ".($entrance_editor
                                ? "EXISTS (SELECT 1 FROM entrance_exams entrance_match WHERE entrance_match.exam_subject_id = es.id)"
                                : "NOT EXISTS (SELECT 1 FROM entrance_exams entrance_match WHERE entrance_match.exam_subject_id = es.id)")."
                          ORDER BY es.id DESC LIMIT 1");
    $stmt->bind_param("iii", $exam_id, $class_id, $subject_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $exam_subject = $result->fetch_assoc();
    
    if (!$exam_subject) {
        header('Location: my_exams.php');
        exit();
    }

    // Match the access rule used by my_exams.php. Previously any teacher who
    // guessed an exam/class/subject URL could reach the editor, while some valid
    // teacher links were rejected by the entrance-only check below.
    if (getUserRole() === 'teacher') {
        $teacher_id = (int)getUserId();
        $allocationCheck = $mysqli->prepare("SELECT 1 FROM teacher_allocations WHERE teacher_id = ? AND class_id = ? AND subject_id = ? LIMIT 1");
        $allocationCheck->bind_param('iii', $teacher_id, $class_id, $subject_id);
        $allocationCheck->execute();
        $hasAllocation = (bool)$allocationCheck->get_result()->fetch_row();
        $allocationCheck->close();
        if ($hasAllocation && !empty($exam_subject['resit_request_id'])) {
            $resitCheck = $mysqli->prepare("SELECT 1 FROM resit_requests WHERE resit_exam_subject_id=? AND status='approved' LIMIT 1");
            $resit_subject_id = (int)$exam_subject['exam_subject_id'];
            $resitCheck->bind_param('i', $resit_subject_id);
            $resitCheck->execute();
            $hasAllocation = (bool)$resitCheck->get_result()->fetch_row();
            $resitCheck->close();
        }
        if (!$hasAllocation && empty($exam_subject['resit_request_id'])) {
            // Entrance exams can be assigned directly without a regular
            // class/subject allocation.
            $entranceAssignmentCheck = $mysqli->prepare("SELECT 1 FROM entrance_exams WHERE exam_subject_id = ? AND teacher_id = ? LIMIT 1");
            $entrance_subject_id = (int)$exam_subject['exam_subject_id'];
            $entranceAssignmentCheck->bind_param('ii', $entrance_subject_id, $teacher_id);
            $entranceAssignmentCheck->execute();
            $hasAllocation = (bool)$entranceAssignmentCheck->get_result()->fetch_row();
            $entranceAssignmentCheck->close();
        }
        if (!$hasAllocation) {
            http_response_code(403);
            exit('You are not assigned to this class and subject.');
        }
    }

    // Entrance exam questions are editable only by their assigned teacher (or an admin).
    $interview_exam_id = 0;
    $entranceCheck = $mysqli->prepare("SELECT id,teacher_id,candidate_type FROM entrance_exams WHERE exam_subject_id = ? LIMIT 1");
    if ($entranceCheck) {
        $entranceCheck->bind_param('i', $exam_subject['exam_subject_id']);
        $entranceCheck->execute();
        $entranceAssignment = $entranceCheck->get_result()->fetch_assoc();
        $entranceCheck->close();
        if ($entranceAssignment && $entranceAssignment['candidate_type'] === 'teacher') $interview_exam_id = (int)$entranceAssignment['id'];
        if ($entranceAssignment && getUserRole() === 'teacher' && (int)$entranceAssignment['teacher_id'] !== (int)getUserId()) {
            http_response_code(403);
            exit('This entrance exam is assigned to another teacher.');
        }
    }
    
    if (empty($_SESSION['question_copy_csrf'])) {
        $_SESSION['question_copy_csrf'] = bin2hex(random_bytes(32));
    }
    $dest_es_id = (int)$exam_subject['exam_subject_id'];
    $dest_attempt_count = 0;
    $attCntStmt = $mysqli->prepare('SELECT COUNT(*) AS cnt FROM exam_attempts WHERE exam_subject_id = ? AND submitted_at IS NOT NULL');
    if ($attCntStmt) {
        $attCntStmt->bind_param('i', $dest_es_id);
        $attCntStmt->execute();
        $dest_attempt_count = (int)($attCntStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $attCntStmt->close();
    }

    // AJAX: List source exams of the same subject
    if (isset($_GET['copy_action']) && $_GET['copy_action'] === 'list_sources') {
        header('Content-Type: application/json; charset=utf-8');
        $includeOther = isset($_GET['include_other_classes']) && $_GET['include_other_classes'] === '1';
        $sources = questionCopyListSources(
            $mysqli,
            $dest_es_id,
            (int)$exam_subject['subject_id'],
            (int)$exam_subject['class_id'],
            (int)getUserId(),
            (string)getUserRole(),
            $includeOther
        );
        echo json_encode(['ok' => true, 'sources' => $sources]);
        exit();
    }

    // AJAX: Preview questions from a chosen source exam_subject
    if (isset($_GET['copy_action']) && $_GET['copy_action'] === 'load_source') {
        header('Content-Type: application/json; charset=utf-8');
        $sourceEsId = (int)($_GET['source_es_id'] ?? 0);
        $srcAccess = questionCopyCanAccessExamSubject($mysqli, $sourceEsId, (int)getUserId(), (string)getUserRole());
        if (!$srcAccess || !questionCopySubjectsMatch($srcAccess, $exam_subject) || (int)$srcAccess['id'] === $dest_es_id) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Selected source exam is not accessible or is a different subject.']);
            exit();
        }
        $loaded = questionCopyLoadSourceQuestions($mysqli, $sourceEsId, $dest_es_id);
        echo json_encode([
            'ok' => true,
            'source' => $srcAccess,
            'questions' => $loaded['questions'],
            'passage_count' => count($loaded['passages']),
        ]);
        exit();
    }

    // POST: Copy selected questions into this exam_subject (PRG pattern)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'copy_questions') {
        $csrf = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($_SESSION['question_copy_csrf'], $csrf)) {
            $message = 'Invalid security token. Please refresh and try again.';
        } else {
            $sourceEsId = (int)($_POST['source_es_id'] ?? 0);
            $selectedQids = (array)($_POST['question_ids'] ?? []);
            $skipDups = isset($_POST['skip_duplicates']);
            $includePassages = isset($_POST['include_passages']);
            $copyRes = questionCopyExecute(
                $mysqli,
                $sourceEsId,
                $dest_es_id,
                $selectedQids,
                (int)getUserId(),
                (string)getUserRole(),
                $skipDups,
                $includePassages
            );
            if ($copyRes['ok']) {
                if (function_exists('groupExamSyncStudentEntranceExam')) {
                    groupExamSyncStudentEntranceExam($mysqli, (int)$exam_id);
                }
                $parts = [$copyRes['copied'] . ' question' . ($copyRes['copied'] === 1 ? '' : 's') . ' copied from ' . $copyRes['source_label']];
                if ($copyRes['skipped'] > 0) {
                    $parts[] = $copyRes['skipped'] . ' duplicate' . ($copyRes['skipped'] === 1 ? '' : 's') . ' skipped';
                }
                if ($copyRes['passages_copied'] > 0) {
                    $parts[] = $copyRes['passages_copied'] . ' comprehension passage' . ($copyRes['passages_copied'] === 1 ? '' : 's') . ' copied & remapped';
                }
                $_SESSION['question_import_flash'] = [
                    'message' => implode(' · ', $parts) . '.',
                    'report' => null,
                ];
                $redirectParams = http_build_query([
                    'exam_id' => $exam_id,
                    'class_id' => $class_id,
                    'subject_id' => $subject_id,
                ] + ($entrance_editor ? ['entrance' => '1'] : []));
                header('Location: question_management.php?' . $redirectParams);
                exit();
            } else {
                $message = $copyRes['error'];
            }
        }
    }

    // Get all comprehension passages for this exam subject
    $stmt = $mysqli->prepare("SELECT id, passage_title, passage_content, start_question_number, end_question_number FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number");
    $stmt->bind_param("i", $exam_subject['exam_subject_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $comprehension_passages[] = $row;
    }
    
    // Get questions for this exam subject
    $stmt = $mysqli->prepare("SELECT id, exam_subject_id, question_text, question_type, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by, created_at 
                          FROM questions 
                          WHERE exam_subject_id = ? 
                          ORDER BY COALESCE(order_position, id)");
    $stmt->bind_param("i", $exam_subject['exam_subject_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $questions[] = $row;
    }
    
    // Handle form submission for adding/updating comprehension passage
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
        if ($_POST['action'] == 'save_passage') {
            $passage_id = !empty($_POST['passage_id']) ? (int)$_POST['passage_id'] : 0;
            $passage_title = !empty($_POST['passage_title']) ? trim($_POST['passage_title']) : null;
            $passage_content = !empty($_POST['passage_content']) ? cleanWpsContent($_POST['passage_content']) : '';
            $start_question = !empty($_POST['start_question']) ? (int)$_POST['start_question'] : 1;
            $end_question = !empty($_POST['end_question']) ? (int)$_POST['end_question'] : 1;
            
            // Validate question range
            if ($start_question < 1 || $end_question < $start_question) {
                $message = 'Invalid question range. Start question must be at least 1 and end question must be greater than or equal to start question.';
            } else {
                // Check for overlapping passages
                $stmt_check = $mysqli->prepare("SELECT id, passage_title, start_question_number, end_question_number FROM comprehension_passages WHERE exam_subject_id = ? AND ((start_question_number <= ? AND end_question_number >= ?) OR (start_question_number <= ? AND end_question_number >= ?))");
                $stmt_check->bind_param("iiiii", $exam_subject['exam_subject_id'], $start_question, $start_question, $end_question, $end_question);
                $stmt_check->execute();
                $result_check = $stmt_check->get_result();
                
                // If updating, exclude current passage from check
                $has_overlap = false;
                while ($row = $result_check->fetch_assoc()) {
                    if ($passage_id == 0 || $row['id'] != $passage_id) {
                        $has_overlap = true;
                        break;
                    }
                }
                $stmt_check->close();
                
                if ($has_overlap) {
                    $message = 'This question range overlaps with another passage. Please choose a different range.';
                } else if (!empty($passage_content)) {
                    try {
                        // Use the robust database function with automatic reconnection
                        if ($passage_id > 0) {
                            // Update existing passage
                            $stmt = executeQueryWithReconnect($mysqli, 
                                "UPDATE comprehension_passages SET passage_title = ?, passage_content = ?, start_question_number = ?, end_question_number = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND exam_subject_id = ?", 
                                [$passage_title, $passage_content, $start_question, $end_question, $passage_id, $exam_subject['exam_subject_id']]);
                        } else {
                            // Insert new passage
                            $user_id = getUserId();
                            $stmt = executeQueryWithReconnect($mysqli, 
                                "INSERT INTO comprehension_passages (exam_subject_id, passage_title, passage_content, start_question_number, end_question_number, created_by) VALUES (?, ?, ?, ?, ?, ?)", 
                                [$exam_subject['exam_subject_id'], $passage_title, $passage_content, $start_question, $end_question, $user_id]);
                        }
                        
                        $message = 'Comprehension passage saved successfully';
                        
                        // Refresh passages data using the robust function
                        $stmt = executeQueryWithReconnect($mysqli, 
                            "SELECT id, passage_title, passage_content, start_question_number, end_question_number FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number", 
                            [$exam_subject['exam_subject_id']]);
                        $result = $stmt->get_result();
                        $comprehension_passages = [];
                        while ($row = $result->fetch_assoc()) {
                            $comprehension_passages[] = $row;
                        }
                    } catch (Exception $e) {
                        $message = 'Error saving comprehension passage: ' . $e->getMessage();
                    }
                } else {
                    $message = 'Passage content cannot be empty';
                }
            }
        } else if ($_POST['action'] == 'delete_passage' && !empty($_POST['passage_id'])) {
            // Delete passage
            $passage_id = (int)$_POST['passage_id'];
            try {
                $stmt = $mysqli->prepare("DELETE FROM comprehension_passages WHERE id = ? AND exam_subject_id = ?");
                $stmt->bind_param("ii", $passage_id, $exam_subject['exam_subject_id']);
                $stmt->execute();
                $message = 'Comprehension passage removed successfully';
                
                // Refresh passages data
                $stmt = $mysqli->prepare("SELECT id, passage_title, passage_content, start_question_number, end_question_number FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number");
                $stmt->bind_param("i", $exam_subject['exam_subject_id']);
                $stmt->execute();
                $result = $stmt->get_result();
                $comprehension_passages = [];
                while ($row = $result->fetch_assoc()) {
                    $comprehension_passages[] = $row;
                }
            } catch (Exception $e) {
                $message = 'Error removing comprehension passage: ' . $e->getMessage();
            }
        }
    }
    
    // Handle form submission for adding new question
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'add') {
        $question_text = questionEditorContent('question_text', $unchanged_question_fields);
        $question_type = ($_POST['question_type'] ?? 'objective') === 'theory' ? 'theory' : 'objective';
        // Preserve line breaks in options by not using trim() which removes them
        $option_a = $question_type === 'objective' ? questionEditorContent('option_a', $unchanged_question_fields) : null;
        $option_b = $question_type === 'objective' ? questionEditorContent('option_b', $unchanged_question_fields) : null;
        $option_c = $question_type === 'objective' ? questionEditorContent('option_c', $unchanged_question_fields) : null;
        $option_d = $question_type === 'objective' ? questionEditorContent('option_d', $unchanged_question_fields) : null;
        $option_e = !empty($_POST['option_e']) ? questionEditorContent('option_e', $unchanged_question_fields) : null;
        $option_f = !empty($_POST['option_f']) ? questionEditorContent('option_f', $unchanged_question_fields) : null;
        $correct_answer = $question_type === 'objective' ? ($_POST['correct_answer'] ?? null) : null;
        $theory_marks = $question_type === 'theory' ? max(0, (float)($_POST['theory_marks'] ?? 0)) : null;
        $marking_scheme = $question_type === 'theory' && !empty($_POST['marking_scheme']) ? questionEditorContent('marking_scheme', $unchanged_question_fields) : null;
        
        $is_valid_objective = $question_type === 'objective' && !empty($question_text) && !empty($option_a) && !empty($option_b) && !empty($option_c) && !empty($option_d) && !empty($correct_answer);
        $is_valid_theory = $question_type === 'theory' && !empty($question_text) && $theory_marks > 0;
        if ($is_valid_objective || $is_valid_theory) {
            try {
                $user_id = getUserId();
                // Get the next order position
                $stmt_pos = $mysqli->prepare("SELECT COALESCE(MAX(order_position), 0) + 1 as next_position FROM questions WHERE exam_subject_id = ?");
                $stmt_pos->bind_param("i", $exam_subject['exam_subject_id']);
                $stmt_pos->execute();
                $result_pos = $stmt_pos->get_result();
                $row_pos = $result_pos->fetch_assoc();
                $next_position = $row_pos['next_position'];
                $stmt_pos->close();
                
                $stmt = $mysqli->prepare("INSERT INTO questions (exam_subject_id, order_position, question_type, question_text, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by) 
                                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("iisssssssssdsi", $exam_subject['exam_subject_id'], $next_position, $question_type, $question_text, $option_a, $option_b, $option_c, $option_d, $option_e, $option_f, $correct_answer, $theory_marks, $marking_scheme, $user_id);
                $stmt->execute();
                if ($interview_exam_id) {
                    $questionId = (int)$stmt->insert_id;
                    $linkStmt = $mysqli->prepare('UPDATE questions SET entrance_exam_id=? WHERE id=?');
                    $linkStmt->bind_param('ii', $interview_exam_id, $questionId); $linkStmt->execute(); $linkStmt->close();
                }
                if (function_exists('groupExamSyncStudentEntranceExam')) {
                    groupExamSyncStudentEntranceExam($mysqli, (int)$exam_id);
                }
                $message = 'Question added successfully';
                
                // Refresh questions list
                $stmt = $mysqli->prepare("SELECT id, exam_subject_id, question_text, question_type, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by, created_at 
                                      FROM questions 
                                      WHERE exam_subject_id = ? 
                                      ORDER BY COALESCE(order_position, id)");
                $stmt->bind_param("i", $exam_subject['exam_subject_id']);
                $stmt->execute();
                $result = $stmt->get_result();
                $questions = [];
                while ($row = $result->fetch_assoc()) {
                    $questions[] = $row;
                }
            } catch (Exception $e) {
                $message = 'Error adding question: ' . $e->getMessage();
            }
        } else {
            $message = $question_type === 'theory' ? 'Question text and total theory marks are required' : 'All objective question fields are required';
        }
    } else if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'edit') {
        $question_id = (int)$_POST['question_id'];
        $question_text = questionEditorContent('question_text', $unchanged_question_fields);
        $question_type = ($_POST['question_type'] ?? 'objective') === 'theory' ? 'theory' : 'objective';
        $option_a = $question_type === 'objective' ? questionEditorContent('option_a', $unchanged_question_fields) : null;
        $option_b = $question_type === 'objective' ? questionEditorContent('option_b', $unchanged_question_fields) : null;
        $option_c = $question_type === 'objective' ? questionEditorContent('option_c', $unchanged_question_fields) : null;
        $option_d = $question_type === 'objective' ? questionEditorContent('option_d', $unchanged_question_fields) : null;
        $option_e = !empty($_POST['option_e']) ? questionEditorContent('option_e', $unchanged_question_fields) : null;
        $option_f = !empty($_POST['option_f']) ? questionEditorContent('option_f', $unchanged_question_fields) : null;
        $correct_answer = $question_type === 'objective' ? ($_POST['correct_answer'] ?? null) : null;
        $theory_marks = $question_type === 'theory' ? max(0, (float)($_POST['theory_marks'] ?? 0)) : null;
        $marking_scheme = $question_type === 'theory' && !empty($_POST['marking_scheme']) ? questionEditorContent('marking_scheme', $unchanged_question_fields) : null;
        
        $is_valid_objective = $question_type === 'objective' && !empty($question_id) && !empty($question_text) && !empty($option_a) && !empty($option_b) && !empty($option_c) && !empty($option_d) && !empty($correct_answer);
        $is_valid_theory = $question_type === 'theory' && !empty($question_id) && !empty($question_text) && $theory_marks > 0;
        if ($is_valid_objective || $is_valid_theory) {
            try {
                $stmt = $mysqli->prepare("UPDATE questions SET question_type = ?, question_text = ?, option_a = ?, option_b = ?, option_c = ?, option_d = ?, option_e = ?, option_f = ?, correct_answer = ?, theory_marks = ?, marking_scheme = ? WHERE id = ? AND exam_subject_id = ?");
                $stmt->bind_param("sssssssssdsii", $question_type, $question_text, $option_a, $option_b, $option_c, $option_d, $option_e, $option_f, $correct_answer, $theory_marks, $marking_scheme, $question_id, $exam_subject['exam_subject_id']);
                
                if ($stmt->execute()) {
                    if (function_exists('groupExamSyncStudentEntranceExam')) {
                        groupExamSyncStudentEntranceExam($mysqli, (int)$exam_id);
                    }
                    $message = 'Question updated successfully';
                } else {
                    $message = 'Error updating question: ' . $stmt->error;
                }
                $stmt->close();
                
                // Refresh questions list
                $stmt = $mysqli->prepare("SELECT id, exam_subject_id, question_text, question_type, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by, created_at 
                                      FROM questions 
                                      WHERE exam_subject_id = ? 
                                      ORDER BY COALESCE(order_position, id)");
                $stmt->bind_param("i", $exam_subject['exam_subject_id']);
                $stmt->execute();
                $result = $stmt->get_result();
                $questions = [];
                while ($row = $result->fetch_assoc()) {
                    $questions[] = $row;
                }
            } catch (Exception $e) {
                $message = 'Error updating question: ' . $e->getMessage();
            }
        } else {
            $message = $question_type === 'theory' ? 'Question text and total theory marks are required' : 'All required objective fields must be filled';
        }
    }
    
    // Handle deletion
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete') {
        $question_id = $_POST['question_id'];
        
        try {
            $stmt = $mysqli->prepare("DELETE FROM questions WHERE id = ? AND exam_subject_id = ?");
            $stmt->bind_param("ii", $question_id, $exam_subject['exam_subject_id']);
            $stmt->execute();
            if (function_exists('groupExamSyncStudentEntranceExam')) {
                groupExamSyncStudentEntranceExam($mysqli, (int)$exam_id);
            }
            $message = 'Question deleted successfully';
            
            // Refresh questions list
            $stmt = $mysqli->prepare("SELECT id, exam_subject_id, question_text, question_type, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by, created_at 
                                  FROM questions 
                                  WHERE exam_subject_id = ? 
                                  ORDER BY COALESCE(order_position, id)");
            $stmt->bind_param("i", $exam_subject['exam_subject_id']);
            $stmt->execute();
            $result = $stmt->get_result();
            $questions = [];
            while ($row = $result->fetch_assoc()) {
                $questions[] = $row;
            }
        } catch (Exception $e) {
            $message = 'Error deleting question: ' . $e->getMessage();
        }
    }
    
    // Handle delete all questions
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete_all') {
        try {
            $stmt = $mysqli->prepare("DELETE FROM questions WHERE exam_subject_id = ?");
            $stmt->bind_param("i", $exam_subject['exam_subject_id']);
            $stmt->execute();
            if (function_exists('groupExamSyncStudentEntranceExam')) {
                groupExamSyncStudentEntranceExam($mysqli, (int)$exam_id);
            }
            $message = 'All questions deleted successfully';
            
            // Refresh questions list (should be empty now)
            $questions = [];
        } catch (Exception $e) {
            $message = 'Error deleting all questions: ' . $e->getMessage();
        }
    }
    
    // Handle question import
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'import') {
        $import_type = ($_POST['import_type'] ?? 'objective') === 'theory' ? 'theory' : 'objective';
        $clear_existing = isset($_POST['clear_existing']);
        
        if (isset($_FILES['questions_file']) && $_FILES['questions_file']['error'] == 0) {
            $file_tmp = $_FILES['questions_file']['tmp_name'];
            $file_name = $_FILES['questions_file']['name'];
            $file_size = $_FILES['questions_file']['size'];
            $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            
            // Check file size (limit to 5MB)
            if ($file_size > 5 * 1024 * 1024) {
                $message = 'File is too large. Maximum file size is 5MB.';
            } else {
                // Check file extension
                $allowed_extensions = ['txt', 'doc', 'docx'];
                if (!in_array($file_ext, $allowed_extensions)) {
                    $message = 'Invalid file format. Please upload a TXT, DOC, or DOCX file.';
                } else {
                    // Create a temporary copy of the file to prevent "file changed" errors
                    $temp_file = tempnam(sys_get_temp_dir(), 'question_import_');
                    if (!copy($file_tmp, $temp_file)) {
                        $message = 'Failed to process the uploaded file. Please try again.';
                    } else {
                        // Read file content from the temporary copy
                        if ($file_ext == 'txt') {
                            $content = file_get_contents($temp_file);
                        } else {
                            // For DOC/DOCX files, try to extract text content
                            $content = extractTextFromWordDocument($temp_file, $file_ext);
                            if ($content === false) {
                                $message = 'Unable to extract text from the Word document. Please save your questions as a plain text file (.txt) instead.';
                                // Clean up temporary file
                                unlink($temp_file);
                                // Continue to show the form again
                            }
                        }
                        
                        // If we have content, process it
                        if (isset($content) && $content !== false) {
                            // Ensure proper UTF-8 encoding for all content
                            $content = ensureUtf8Encoding($content);
                            
                            // Remove BOM if present
                            $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
                            
                            // Clean content from WPS or other rich text editors
                            $content = cleanWpsContent($content);
                            $upload_passage = extractComprehensionPassageFromUpload($content);
                            
                            // Parse questions
                            $import_issues = [];
                            $imported_questions = parseQuestionsFromFile($content, $import_type, $import_issues);
                            error_log("Imported questions count: " . count($imported_questions));
                            
                            if (!empty($imported_questions)) {
                                // Never remove existing questions until the file has
                                // parsed into at least one valid question.
                                if ($clear_existing) {
                                    try {
                                        $exam_subject_id = (int)$exam_subject['exam_subject_id'];
                                        foreach ([
                                            'DELETE FROM questions WHERE exam_subject_id = ?',
                                            'DELETE FROM comprehension_passages WHERE exam_subject_id = ?',
                                            'DELETE FROM exam_attempts WHERE exam_subject_id = ?'
                                        ] as $delete_sql) {
                                            $delete_stmt = $mysqli->prepare($delete_sql);
                                            if (!$delete_stmt) throw new Exception($mysqli->error);
                                            $delete_stmt->bind_param('i', $exam_subject_id);
                                            if (!$delete_stmt->execute()) throw new Exception($delete_stmt->error);
                                            $delete_stmt->close();
                                        }
                                        $questions = [];
                                    } catch (Throwable $e) {
                                        $message = 'Could not clear existing exam data: ' . $e->getMessage();
                                        if (is_file($temp_file)) unlink($temp_file);
                                        throw $e;
                                    }
                                }

                                $imported_count = 0;
                                $detected_count = count($imported_questions) + count($import_issues);
                                $user_id = getUserId();
                                $failed_count = count($import_issues);
                                $saved_display_numbers = [];
                                $next_order_position = 1;
                                $next_display_number = 1;
                                $upload_passage_saved = false;
                                $upload_passage_save_error = false;
                                if (!$clear_existing) {
                                    $position_stmt = $mysqli->prepare("SELECT COALESCE(MAX(order_position), 0) + 1 AS next_position FROM questions WHERE exam_subject_id = ?");
                                    $position_stmt->bind_param('i', $exam_subject['exam_subject_id']);
                                    $position_stmt->execute();
                                    $next_order_position = (int)$position_stmt->get_result()->fetch_assoc()['next_position'];
                                    $position_stmt->close();
                                    $count_stmt = $mysqli->prepare("SELECT COUNT(*) AS question_count FROM questions WHERE exam_subject_id = ?");
                                    $count_stmt->bind_param('i', $exam_subject['exam_subject_id']);
                                    $count_stmt->execute();
                                    $next_display_number = (int)$count_stmt->get_result()->fetch_assoc()['question_count'] + 1;
                                    $count_stmt->close();
                                }
                                
                                // Define null variables to avoid pass by reference error
                                $null_value = null;
                                
                                // Insert each question into the database
                                foreach ($imported_questions as $index => $q) {
                                    try {
                                        $question_type = $q['question_type'] ?? 'objective';

                                        $stmt = $mysqli->prepare("INSERT INTO questions (exam_subject_id, order_position, question_type, question_text, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by) 
                                                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                                        if (!$stmt) {
                                            error_log("Failed to prepare statement for question " . ($index + 1) . ": " . $mysqli->error);
                                            $failed_count++;
                                            $import_issues[] = [
                                                'number' => $q['source_number'] ?? ($index + 1),
                                                'reason' => 'The database could not prepare this question for saving.',
                                                'kind' => 'save'
                                            ];
                                            continue;
                                        }
                                        
                                        $opt_e = !empty($q['option_e']) ? $q['option_e'] : null;
                                        $opt_f = !empty($q['option_f']) ? $q['option_f'] : null;
                                        $option_a = $question_type === 'objective' ? ($q['option_a'] ?? null) : null;
                                        $option_b = $question_type === 'objective' ? ($q['option_b'] ?? null) : null;
                                        $option_c = $question_type === 'objective' ? ($q['option_c'] ?? null) : null;
                                        $option_d = $question_type === 'objective' ? ($q['option_d'] ?? null) : null;
                                        $correct_answer = $question_type === 'objective' ? ($q['answer'] ?? null) : null;
                                        $theory_marks = $question_type === 'theory' ? (float)($q['theory_marks'] ?? 0) : null;
                                        $marking_scheme = $question_type === 'theory' ? ($q['marking_scheme'] ?? null) : null;
                                        $order_position = $next_order_position + (int)$index;
                                        $stmt->bind_param("iisssssssssdsi", $exam_subject['exam_subject_id'], $order_position, $question_type, $q['question'], $option_a, $option_b, $option_c, $option_d, $opt_e, $opt_f, $correct_answer, $theory_marks, $marking_scheme, $user_id);
                                        
                                        if ($stmt->execute()) {
                                            $imported_count++;
                                            $saved_display_numbers[] = $next_display_number + $imported_count - 1;
                                            if ($interview_exam_id) {
                                                $questionId = (int)$stmt->insert_id;
                                                $linkStmt = $mysqli->prepare('UPDATE questions SET entrance_exam_id=? WHERE id=?');
                                                $linkStmt->bind_param('ii', $interview_exam_id, $questionId); $linkStmt->execute(); $linkStmt->close();
                                            }
                                        } else {
                                            error_log("Failed to execute statement for question " . ($index + 1) . ": " . $stmt->error);
                                            $failed_count++;
                                            $import_issues[] = [
                                                'number' => $q['source_number'] ?? ($index + 1),
                                                'reason' => 'The database rejected this question: ' . $stmt->error,
                                                'kind' => 'save'
                                            ];
                                        }
                                        $stmt->close();
                                    } catch (Exception $e) {
                                        // Continue with other questions even if one fails
                                        error_log("Error importing question " . ($index + 1) . ": " . $e->getMessage());
                                        $failed_count++;
                                        $import_issues[] = [
                                            'number' => $q['source_number'] ?? ($index + 1),
                                            'reason' => 'The question could not be saved: ' . $e->getMessage(),
                                            'kind' => 'save'
                                        ];
                                    }
                                }

                                // Save a labeled passage that appears before the first
                                // numbered question in the uploaded document.
                                if ($upload_passage && $saved_display_numbers) {
                                    try {
                                        $passage_start = min($saved_display_numbers);
                                        $passage_end = max($saved_display_numbers);
                                        $passage_stmt = $mysqli->prepare("INSERT INTO comprehension_passages (exam_subject_id, passage_title, passage_content, start_question_number, end_question_number, created_by) VALUES (?, ?, ?, ?, ?, ?)");
                                        if (!$passage_stmt) throw new Exception($mysqli->error);
                                        $passage_stmt->bind_param('issiii', $exam_subject['exam_subject_id'], $upload_passage['title'], $upload_passage['content'], $passage_start, $passage_end, $user_id);
                                        if (!$passage_stmt->execute()) throw new Exception($passage_stmt->error);
                                        $passage_stmt->close();
                                        $upload_passage_saved = true;
                                    } catch (Throwable $e) {
                                        error_log('Unable to save comprehension passage from upload: ' . $e->getMessage());
                                        $upload_passage_save_error = true;
                                    }
                                }

                                $import_report = [
                                    'type' => $import_type,
                                    'detected' => $detected_count,
                                    'imported' => $imported_count,
                                    'issues' => $import_issues
                                ];
                                
                                if ($failed_count > 0) {
                                    $message = $imported_count . ' questions imported successfully. ' . $failed_count . ' questions failed to import.';
                                } else {
                                    $message = $imported_count . ' ' . $import_type . ' questions imported successfully.';
                                    if ($clear_existing) {
                                        $message = 'Cleared all existing questions. ' . $message;
                                    }
                                }
                                if ($upload_passage_saved) $message .= ' Comprehension passage imported and linked to these questions.';
                                if ($upload_passage_save_error) $message .= ' The questions imported, but the comprehension passage could not be saved.';
                                if (function_exists('groupExamSyncStudentEntranceExam')) {
                                    groupExamSyncStudentEntranceExam($mysqli, (int)$exam_id);
                                }
                                
                                // Refresh questions list
                                $stmt = $mysqli->prepare("SELECT id, exam_subject_id, question_text, question_type, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by, created_at 
                                                      FROM questions 
                                                      WHERE exam_subject_id = ? 
                                                      ORDER BY COALESCE(order_position, id)");
                                if ($stmt) {
                                    $stmt->bind_param("i", $exam_subject['exam_subject_id']);
                                    $stmt->execute();
                                    $result = $stmt->get_result();
                                    $questions = [];
                                    while ($row = $result->fetch_assoc()) {
                                        $questions[] = $row;
                                    }
                                    $stmt->close();
                                }
                            } else {
                                $import_report = [
                                    'type' => $import_type,
                                    'detected' => count($import_issues),
                                    'imported' => 0,
                                    'issues' => $import_issues
                                ];
                                $message = $import_type === 'theory'
                                    ? 'No valid theory questions found. Use numbered questions with a MARKS line for each question, and optionally add MARKING SCHEME.'
                                    : 'No valid objective questions found. Use numbered questions with A-D options and an ANSWER line for each question.';
                            }
                            
                            // Clean up temporary file
                            unlink($temp_file);
                        }
                    }
                }
            }
        } else {
            // Handle specific upload errors
            if (isset($_FILES['questions_file'])) {
                switch ($_FILES['questions_file']['error']) {
                    case UPLOAD_ERR_INI_SIZE:
                    case UPLOAD_ERR_FORM_SIZE:
                        $message = 'File is too large. Please upload a smaller file.';
                        break;
                    case UPLOAD_ERR_PARTIAL:
                        $message = 'File was only partially uploaded. Please try again.';
                        break;
                    case UPLOAD_ERR_NO_FILE:
                        $message = 'No file was uploaded. Please select a file to import.';
                        break;
                    case UPLOAD_ERR_NO_TMP_DIR:
                        $message = 'Missing temporary folder. Please contact the system administrator.';
                        break;
                    case UPLOAD_ERR_CANT_WRITE:
                        $message = 'Failed to write file to disk. Please contact the system administrator.';
                        break;
                    case UPLOAD_ERR_EXTENSION:
                        $message = 'File upload stopped by extension. Please try a different file format.';
                        break;
                    default:
                        $message = 'An unknown error occurred during file upload. Please try again.';
                        break;
                }
            } else {
                $message = 'Please select a file to import.';
            }
        }
    }
} catch (Exception $e) {
    $message = 'Error loading data: ' . $e->getMessage();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'import') {
    $_SESSION['question_import_flash'] = ['message' => $message, 'report' => $import_report];
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '#'));
    exit();
}

// Function to parse questions from file content
function extractComprehensionPassageFromUpload($content) {
    if (!preg_match('/^[ \t]*(?:<[^>]+>)*\d+[ \t]*[\.)]/mu', $content, $questionMatch, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $preamble = substr($content, 0, $questionMatch[0][1]);
    $lines = preg_split('/\n/', $preamble);
    $headingIndex = null;
    $title = 'Comprehension Passage';
    foreach ($lines as $index => $line) {
        $plain = trim(preg_replace('/\s+/u', ' ', strip_tags($line)));
        if (preg_match('/^(?:comprehension\s+)?passage(?:\s*[:\-]\s*(.*))?$/iu', $plain, $heading)) {
            $headingIndex = $index;
            if (!empty($heading[1])) $title = trim($heading[1]);
            break;
        }
    }
    if ($headingIndex === null) return null;
    $passageContent = trim(implode("\n", array_slice($lines, $headingIndex + 1)));
    if ($passageContent === '') return null;
    return ['title' => $title, 'content' => $passageContent];
}

function parseQuestionsFromFile($content, $import_type = 'objective', &$issues = null) {
    $questions = [];
    if (!is_array($issues)) $issues = [];
    $import_type = $import_type === 'theory' ? 'theory' : 'objective';
    
    // Add debug information
    error_log("Parsing content length: " . strlen($content));
    error_log("First 500 characters for parsing: " . substr($content, 0, 500));
    
    // Normalize line endings
    $content = str_replace(["\r\n", "\r"], "\n", $content);

    // Word can place the question, image, choices, and answer in one paragraph.
    // Split only explicit choice/answer markers, including labels joined directly
    // to the preceding choice text (for example, "SolomonD. PrinceE. Ahmad").
    $content = preg_replace_callback('/^(.*)$/mu', function ($match) {
        $line = $match[1];
        if (!preg_match('/^\s*\d+[\.)]/u', $line) && !preg_match('/\b(?:ANSWER|ANS)\b/i', $line)) {
            return $line;
        }

        // Only split inline A-D markers when the full ordered choice set is
        // present. A single terminal "A." or "B." can be part of math such
        // as "find 5A." or "find A + B." and must stay in the question stem.
        preg_match_all('/(?=([A-F])[ \t]*[\.)])/iu', $line, $label_matches, PREG_OFFSET_CAPTURE);
        $next_expected_label = 'A';
        foreach ($label_matches[1] as $label_match) {
            if (strtoupper($label_match[0]) === $next_expected_label) {
                $next_expected_label = chr(ord($next_expected_label) + 1);
                if ($next_expected_label === 'E') break;
            }
        }
        if ($next_expected_label !== 'E') {
            return $line;
        }

        $line = preg_replace('/[ \t]*(?=(?:[A-F][ \t]*[\.)]|(?:ANSWER|ANS)[ \t]*[:.\-]))/iu', "\n", $line);
        return $line;
    }, $content);

    // Some Word documents store the question, choices, and answer in one
    // paragraph. Expand the common compact A-D + ANSWER layout before parsing.
    $marker = '(?:<[^>]+>)*';
    $content = preg_replace_callback('/^([ \t]*\d+[\.)])\s*(.*?)\s*' . $marker . 'A\s*[\.)](?:<\/[^>]+>)*\s*(.*?)\s*' . $marker . 'B\s*[\.)](?:<\/[^>]+>)*\s*(.*?)\s*' . $marker . 'C\s*[\.)](?:<\/[^>]+>)*\s*(.*?)\s*' . $marker . 'D\s*[\.)](?:<\/[^>]+>)*\s*(.*?)\s*' . $marker . '(?:ANSWER|ANS)\s*[:\-]?(?:<\/[^>]+>)*\s*([A-F])\b\s*$/imu', function ($m) {
        return $m[1] . ' ' . trim($m[2]) . "\n"
            . 'A. ' . trim($m[3]) . "\n"
            . 'B. ' . trim($m[4]) . "\n"
            . 'C. ' . trim($m[5]) . "\n"
            . 'D. ' . trim($m[6]) . "\n"
            . 'ANSWER: ' . strtoupper($m[7]);
    }, $content);
    
    // Split content into lines
    $lines = explode("\n", $content);
    
    $current_question = [];
    $in_question = false;
    $question_lines = [];
    $option_lines = [];
    $in_options = false;
    $potential_answer_line = '';
    $tag_gap = '(?:\s|<[^>]+>)*';
    $question_start_pattern = '/^(?:\[ANSWER_MARKER\])?' . $tag_gap . '\d+' . $tag_gap . '[\.\)]/u';
    // Fix: Change the third tag_gap to \s* to prevent stripping HTML tags like <b>, <i>, <u> that start the question text
    $question_prefix_pattern = '/^(?:\[ANSWER_MARKER\])?(' . $tag_gap . ')\d+' . $tag_gap . '[\.\)]\s*/u';
    $option_start_pattern = '/^(?:\[ANSWER_MARKER\])?' . $tag_gap . '([A-F])' . $tag_gap . '[\.\)]/iu';
    
    for ($i = 0; $i < count($lines); $i++) {
        $line = $lines[$i];
        $trimmed_line = trim($line);
        
        // Skip completely empty lines
        if (empty($trimmed_line)) {
            // But keep track of potential answer lines that might be split across lines
            if (!empty($potential_answer_line)) {
                $potential_answer_line .= ' ';
            }
            continue;
        }
        
        // Check if this line starts a new question (allowing for leading HTML tags like <b> and [ANSWER_MARKER] and optional whitespace)
        if (preg_match($question_start_pattern, $trimmed_line)) {
            // If we were already processing a question, save it
            if ($in_question && !empty($current_question)) {
                // Process any remaining potential answer
                if (!empty($potential_answer_line) && empty($current_question['answer'])) {
                    if (stripos($potential_answer_line, 'answer:') !== false) {
                        $answer = trim(str_ireplace('answer:', '', $potential_answer_line));
                        $current_question['answer'] = strtoupper(trim(substr($answer, 0, 1)));
                    }
                }
                
                // Process accumulated question and option lines
                processQuestionLines($question_lines, $option_lines, $current_question);
                
                $parsed_question = buildImportedQuestion($current_question, $import_type);
                if ($parsed_question) {
                    $parsed_question['source_number'] = $current_question['_source_number'];
                    $questions[] = $parsed_question;
                } else {
                    $issues[] = [
                        'number' => $current_question['_source_number'],
                        'reason' => explainInvalidImportedQuestion($current_question, $import_type),
                        'kind' => 'invalid'
                    ];
                }
            }
            
            // Start a new question
            $in_question = true;
            $in_options = false;
            $potential_answer_line = '';
            $question_lines = [preg_replace($question_prefix_pattern, '$1', $trimmed_line)];
            $option_lines = [];
            $current_question = [
                'options' => [],
                'answer' => '',
                '_source_number' => (int)(preg_match('/^\s*(\d+)/u', strip_tags(str_replace('[ANSWER_MARKER]', '', $trimmed_line)), $number_match) ? $number_match[1] : count($questions) + count($issues) + 1)
            ];
            
            continue;
        }
        
        // If we're not in a question, skip this line
        if (!$in_question) {
            continue;
        }
        
        // Check if this is an explicit answer line (e.g., "ANSWER: B")
        $plain_line = strip_tags($trimmed_line);
        // Accept common answer separators, including the period used in files
        // like "Answer.D" (as well as Answer: D, Answer - D, and Answer D).
        if (preg_match('/^\s*(?:ans(?:wer)?|correct(?:\s+ans(?:wer)?)?)\s*[:.\-]?\s*(?:is\s+)?([A-F])\b/i', $plain_line, $ans_match)) {
            $current_question['answer'] = strtoupper($ans_match[1]);
            error_log("Detected answer via explicit line: " . $current_question['answer']);
            $in_options = false;
            $potential_answer_line = '';
            continue;
        }
        
        // If we have a partial "answer" word, store it for potential completion
        if (stripos($trimmed_line, 'ans') !== false || !empty($potential_answer_line)) {
            $potential_answer_line .= ' ' . $trimmed_line;
            // Limit the potential answer line to prevent it from growing too large
            if (strlen($potential_answer_line) > 100) {
                $potential_answer_line = '';
            }
        }
        
        // Check if this is the start of options (A, B, C, D, E, F) (allowing for leading HTML tags and [ANSWER_MARKER])
        if (preg_match($option_start_pattern, $trimmed_line)) {
            $in_options = true;
            $potential_answer_line = ''; // Reset potential answer line when we hit options
            $option_lines[] = $trimmed_line;
            continue;
        }
        
        // If we're in options section, continue collecting option lines
        if ($in_options) {
            $option_lines[] = $trimmed_line;
        } else {
            // Otherwise, it's part of the question text
            $question_lines[] = $line; // Keep original formatting
        }
    }
    
    // Don't forget the last question
    if ($in_question && !empty($current_question)) {
        // Process any remaining potential answer
        if (!empty($potential_answer_line) && empty($current_question['answer'])) {
            if (stripos($potential_answer_line, 'answer:') !== false) {
                $answer = trim(str_ireplace('answer:', '', $potential_answer_line));
                $current_question['answer'] = strtoupper(trim(substr($answer, 0, 1)));
            }
        }
        
        // Process accumulated question and option lines
        processQuestionLines($question_lines, $option_lines, $current_question);
        
        $parsed_question = buildImportedQuestion($current_question, $import_type);
        if ($parsed_question) {
            $parsed_question['source_number'] = $current_question['_source_number'];
            $questions[] = $parsed_question;
        } else {
            $issues[] = [
                'number' => $current_question['_source_number'],
                'reason' => explainInvalidImportedQuestion($current_question, $import_type),
                'kind' => 'invalid'
            ];
        }
    }
    
    // Add debug information
    error_log("Number of questions parsed: " . count($questions));

    if (!$questions && !$issues) {
        $issues[] = [
            'number' => 0,
            'reason' => 'No numbered questions were recognized. Check the question numbering and file format.',
            'kind' => 'invalid'
        ];
    }
    
    return $questions;
}

function explainInvalidImportedQuestion($question, $import_type) {
    $text = trim($question['question'] ?? '');
    if ($text === '') return 'Question text is missing.';

    if ($import_type === 'theory') {
        if (preg_match('/^\s*(?:marks|mark|score|theory\s*marks)\s*[:\-]\s*([0-9]+(?:\.[0-9]+)?)\s*$/im', $text, $marks) && (float)$marks[1] > 0) {
            return 'This question is not valid as a theory question. Check that the question text and marks are present.';
        }
        return 'Theory question is missing a valid MARKS value greater than zero.';
    }

    $missing = [];
    foreach (['A', 'B', 'C', 'D'] as $letter) {
        if (trim(strip_tags($question['options'][$letter] ?? '')) === '') $missing[] = $letter;
    }
    if ($missing) return 'Missing or empty answer option' . (count($missing) > 1 ? 's ' : ' ') . implode(', ', $missing) . '.';
    $answer = strtoupper(trim($question['answer'] ?? ''));
    if (!in_array($answer, ['A', 'B', 'C', 'D', 'E', 'F'], true)) return 'Correct answer is missing or is not a valid option letter.';
    return 'Question does not match the selected import type or is missing required content.';
}

function processQuestionLines($question_lines, $option_lines, &$current_question) {
    // Add debug information
    error_log("Processing question with " . count($question_lines) . " question lines and " . count($option_lines) . " option lines");

    // Accept Word layouts that put four unlabelled choices on separate lines
    // directly below a one-line question stem (as in some exam handouts).
    if (empty($option_lines) && count($question_lines) === 5) {
        $stem_lines = array_slice($question_lines, 0, 1);
        $choice_lines = array_slice($question_lines, 1, 4);
        $has_four_choices = count(array_filter($choice_lines, function ($line) { return trim(strip_tags($line)) !== ''; })) === 4;
        if ($has_four_choices) {
            $current_question['question'] = trim($stem_lines[0]);
            foreach (['A', 'B', 'C', 'D'] as $index => $letter) {
                $current_question['options'][$letter] = trim($choice_lines[$index]);
            }
            return;
        }
    }
    
    // Process question text
    $current_question['question'] = trim(implode("\n", $question_lines));
    error_log("Question text: " . substr($current_question['question'], 0, 100) . "...");
    
    // First, flatten all option lines into one searchable text, preserving line breaks
    $full_options_text = implode("\n", $option_lines);
    
    // Option labels begin at a line or HTML block boundary. Searching for
    // markers after any whitespace mistakes text such as "A.C Pigou" inside
    // option D for two additional options and can erase valid choices.
    $option_marker_pattern = '/(?:^|\n|<\/(?:p|div|li|tr)>)[\t ]*(?:\[ANSWER_MARKER\])?((?:<[^>]+>)*)[\t ]*([A-F])[\t ]*[\.\)](?:<\/[^>]+>)*[\t ]*/iu';
    
    $options_data = [];
    
    // Find all matches of option markers
    if (preg_match_all($option_marker_pattern, $full_options_text, $matches, PREG_OFFSET_CAPTURE)) {
        for ($i = 0; $i < count($matches[0]); $i++) {
            $marker_full_match = $matches[0][$i][0];
            $marker_offset = $matches[0][$i][1];
            $marker_tags = $matches[1][$i][0];
            $option_letter = strtoupper($matches[2][$i][0]);
            
            // Determine where the content for this option ends
            $content_start = $marker_offset + strlen($marker_full_match);
            if ($i < count($matches[0]) - 1) {
                $content_end = $matches[0][$i+1][1];
            } else {
                $content_end = strlen($full_options_text);
            }
            
            $option_content = substr($full_options_text, $content_start, $content_end - $content_start);
            
            // 1. Check for explicit ANSWER_MARKER
            $has_answer_marker = false;
            if (strpos($marker_full_match, '[ANSWER_MARKER]') !== false || strpos($option_content, '[ANSWER_MARKER]') !== false) {
                $has_answer_marker = true;
                $option_content = str_replace('[ANSWER_MARKER]', '', $option_content);
            }
            
            // 2. Check for bold tag
            $has_bold = (preg_match('/<(b|strong)>/i', $marker_full_match) || preg_match('/<(b|strong)>/i', $option_content));
            
            // 3. Check for color tag
            $color = '';
            if (preg_match('/<span[^>]*color:\s*#?([a-zA-Z0-9]+)[^>]*>/i', $marker_full_match, $c_match) || 
                preg_match('/<span[^>]*color:\s*#?([a-zA-Z0-9]+)[^>]*>/i', $option_content, $c_match)) {
                $color = strtolower($c_match[1]);
            }
            
            // Clean up the content
            $cleaned_content = preg_replace('/^[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+|[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+$/u', '', $option_content);
            $cleaned_content = preg_replace('/[\r\n\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', ' ', $cleaned_content);
            $cleaned_content = preg_replace('/\s+/u', ' ', $cleaned_content);
            
            $options_data[$option_letter] = [
                'has_answer_marker' => $has_answer_marker,
                'has_bold' => $has_bold,
                'color' => $color,
                'raw' => $cleaned_content,
                'marker' => $marker_tags
            ];
        }
        
        // Intelligent Answer Determination
        $determined_answer = '';
        
        // Add debug logging
        error_log("Option detection summary: Markers: " . json_encode($options_data));

        // 1. Check for ANSWER_MARKER uniqueness
        $marker_counts = 0; $last_marked = '';
        foreach ($options_data as $let => $data) {
            if ($data['has_answer_marker']) { $marker_counts++; $last_marked = $let; }
        }
        
        error_log("Marker counts: $marker_counts");

        if ($marker_counts === 1) {
            $determined_answer = $last_marked;
        } else {
            // 2. Check for bold uniqueness
            $bold_counts = 0; $last_bold = '';
            foreach ($options_data as $let => $data) {
                if ($data['has_bold']) { $bold_counts++; $last_bold = $let; }
            }
            
            error_log("Bold counts: $bold_counts");

            if ($bold_counts === 1) {
                $determined_answer = $last_bold;
            } else {
                // 3. Check for color uniqueness
                $color_freq = [];
                foreach ($options_data as $let => $data) {
                    if ($data['color'] !== '') {
                        if (!isset($color_freq[$data['color']])) $color_freq[$data['color']] = [];
                        $color_freq[$data['color']][] = $let;
                    }
                }
                $unique_colors = [];
                foreach ($color_freq as $c => $letters) {
                    if (count($letters) === 1) $unique_colors[] = $letters[0];
                }
                
                error_log("Unique colors found: " . count($unique_colors));

                if (count($unique_colors) === 1) {
                    $determined_answer = $unique_colors[0];
                }
            }
        }
        
        error_log("Determined answer for question: " . ($determined_answer ?: 'NONE'));

        
        // Assign determined answer
        if ($determined_answer !== '') {
            $current_question['answer'] = $determined_answer;
        }
        
        // Finalize option texts (stripping answer formatting if applicable)
        foreach ($options_data as $let => $data) {
            $cleaned_content = $data['raw'];
            $marker_tags = $data['marker'];
            
            if ($let === $determined_answer) {
                // Aggressively strip ALL bold or strong tags and color styles from the true answer
                $cleaned_content = preg_replace('/<\/?(b|strong|span|em|i|u)[^>]*>/iu', '', $cleaned_content);
                $marker_tags = ''; // Do not prepend anything for the correct answer
            }
            
            $final_content = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $cleaned_content);
            $secondary_marker_pattern = '/^' . $let . '\s*[\.\)]\s*/iu';
            $final_content = preg_replace($secondary_marker_pattern, '', $final_content);
            
            // Prepend formatting tags (like <b>, <i>, <u>) for distractors to preserve original Word styles
            if (!empty($marker_tags)) {
                $final_content = $marker_tags . $final_content;
            }
            
            $current_question['options'][$let] = trim($final_content);
        }
        
    } else {
        // Fallback for unexpected format - try to assign whatever we have to option A
        error_log("Failed to parse options with global pattern. Fallback engaged.");
        $current_question['options']['A'] = trim(implode("\n", $option_lines));
    }
    
    // Add debug information
    error_log("Parsed options: " . json_encode($current_question['options']));
    
    // Ensure all options are set, even if empty
    $required_options = ['A', 'B', 'C', 'D'];
    foreach ($required_options as $option) {
        if (!isset($current_question['options'][$option])) {
            $current_question['options'][$option] = '';
        }
    }
}

function buildImportedQuestion($current_question, $import_type = 'objective') {
    if (empty($current_question['question'])) {
        return null;
    }

    $question_text = trim($current_question['question']);
    $import_type = $import_type === 'theory' ? 'theory' : 'objective';
    $question_type = $import_type;
    $theory_marks = 0;
    $marking_scheme = '';

    if (preg_match('/^\s*(?:type|question\s*type)\s*[:\-]\s*(theory|essay)\s*$/im', $question_text)) {
        $question_type = 'theory';
    }
    if (preg_match('/^\s*(?:type|question\s*type)\s*[:\-]\s*objective\s*$/im', $question_text)) {
        $question_type = 'objective';
    }
    if (preg_match('/^\s*(?:marks|mark|score|theory\s*marks)\s*[:\-]\s*([0-9]+(?:\.[0-9]+)?)\s*$/im', $question_text, $marks_match)) {
        $theory_marks = (float)$marks_match[1];
        if ($theory_marks > 0) {
            $question_type = 'theory';
        }
    }
    if (preg_match('/^\s*(?:marking\s*(?:scheme|guide)|scheme|guide)\s*[:\-]\s*(.*)$/ims', $question_text, $scheme_match)) {
        $marking_scheme = trim($scheme_match[1]);
        $question_type = 'theory';
    }

    $question_text = preg_replace('/^\s*(?:type|question\s*type)\s*[:\-]\s*(?:theory|essay|objective)\s*$/im', '', $question_text);
    $question_text = preg_replace('/^\s*(?:marks|mark|score|theory\s*marks)\s*[:\-]\s*[0-9]+(?:\.[0-9]+)?\s*$/im', '', $question_text);
    $question_text = preg_replace('/^\s*(?:marking\s*(?:scheme|guide)|scheme|guide)\s*[:\-].*$/ims', '', $question_text);
    $question_text = trim($question_text);

    $has_options = isset($current_question['options']['A'], $current_question['options']['B'], $current_question['options']['C'], $current_question['options']['D'])
        && trim(strip_tags($current_question['options']['A'])) !== ''
        && trim(strip_tags($current_question['options']['B'])) !== ''
        && trim(strip_tags($current_question['options']['C'])) !== ''
        && trim(strip_tags($current_question['options']['D'])) !== '';

    if ($question_type !== $import_type) {
        return null;
    }

    if ($question_type === 'theory') {
        if ($question_text === '' || $theory_marks <= 0) {
            return null;
        }

        return [
            'question_type' => 'theory',
            'question' => $question_text,
            'option_a' => '',
            'option_b' => '',
            'option_c' => '',
            'option_d' => '',
            'option_e' => '',
            'option_f' => '',
            'answer' => null,
            'theory_marks' => $theory_marks,
            'marking_scheme' => $marking_scheme
        ];
    }

    if ($question_text !== '' && $has_options && !empty($current_question['answer'])) {
        return [
            'question_type' => 'objective',
            'question' => $question_text,
            'option_a' => $current_question['options']['A'],
            'option_b' => $current_question['options']['B'],
            'option_c' => $current_question['options']['C'],
            'option_d' => $current_question['options']['D'],
            'option_e' => isset($current_question['options']['E']) ? $current_question['options']['E'] : '',
            'option_f' => isset($current_question['options']['F']) ? $current_question['options']['F'] : '',
            'answer' => $current_question['answer'],
            'theory_marks' => null,
            'marking_scheme' => null
        ];
    }

    return null;
}

// Enhanced function to format mathematical content with better Unicode support
function formatMathematicalContent($content) {
    // Use sanitizeHtml to allow safe tags like <img>, then convert newlines
    // Fully decode entities to handle cases where content was stored escaped (even multiple times)
    $content = fullyDecodeHtml($content);
    
    $content = sanitizeHtml($content);
    
    // Handle mixed numbers like "2 1/2" - only simple cases with integer parts
    $content = preg_replace_callback(
        '/(?<!\d)(\d+)\s+(\d+)\/(\d+)(?!\d)/', 
        function($matches) {
            // Only convert if the fraction is simple (small numbers)
            if (strlen($matches[2]) <= 3 && strlen($matches[3]) <= 3) {
                return $matches[1] . '<math xmlns="http://www.w3.org/1998/Math/MathML" display="inline">' .
                       '<mfrac><mn>' . $matches[2] . '</mn><mn>' . $matches[3] . '</mn></mfrac>' .
                       '</math>';
            } else {
                // Keep original if numbers are too large (likely part of a larger expression)
                return $matches[0];
            }
        }, 
        $content
    );
    
    // Handle fractions in parentheses like "(a/b)" - only simple cases
    $content = preg_replace_callback(
        '/\((\d+(?:\.\d*)?)\/(\d+(?:\.\d*)?)\)/', 
        function($matches) {
            // Only convert if the fraction is simple (small numbers)
            if (strlen($matches[1]) <= 4 && strlen($matches[2]) <= 4) {
                return '(<math xmlns="http://www.w3.org/1998/Math/MathML" display="inline">' .
                       '<mfrac><mn>' . $matches[1] . '</mn><mn>' . $matches[2] . '</mn></mfrac>' .
                       '</math>)';
            } else {
                // Keep original if numbers are too large
                return $matches[0];
            }
        }, 
        $content
    );
    
    // Convert simple fractions in the format "a/b" to MathML fraction format
    // Only apply to simple fractions, not complex expressions
    $content = preg_replace_callback(
        '/(?<![\d\w\/\(\[\{\|\=\:])(\d+(?:\.\d*)?)\/(\d+(?:\.\d*)?)(?![\d\w\/\)\]\}\|\=\:])/', 
        function($matches) {
            // Only convert if the fraction is simple (small numbers)
            if (strlen($matches[1]) <= 4 && strlen($matches[2]) <= 4) {
                return '<math xmlns="http://www.w3.org/1998/Math/MathML" display="inline">' .
                       '<mfrac><mn>' . $matches[1] . '</mn><mn>' . $matches[2] . '</mn></mfrac>' .
                       '</math>';
            } else {
                // Keep original if numbers are too large (likely part of a larger expression)
                return $matches[0];
            }
        }, 
        $content
    );
    
    return $content;
}

// Function to clean content copied from WPS Office or other rich text editors
function cleanWpsContent($content) {
    // Remove null bytes and other control characters that might cause issues
    // Be careful not to remove characters that are part of base64 data
    $content = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $content);
    
    // Normalize line endings
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    
    // Remove any invisible Unicode characters that WPS might insert
    $content = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $content);
    
    // For image content, we need to be more careful with HTML entity decoding
    // For image content, we need to be more careful with HTML entity decoding
    // Always decode entities to ensure we have actual HTML tags
    $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    
    // Trim whitespace but preserve line breaks
    $content = rtrim($content);
    
    return $content;
}

// For untouched fields in an edit, keep the exact database HTML so the editor
// cannot rewrite table and matrix markup during an unrelated question update.
function questionEditorContent($field, array $unchangedFields = []) {
    $content = (string)($_POST[$field] ?? '');
    return in_array($field, $unchangedFields, true) ? $content : cleanWpsContent($content);
}

// Function to convert OMML (Office Math Markup Language) to MathML
function convertOMMLtoMathML($node) {
    if (!$node) return '';
    
    $mathml = '';
    
    // Mapping of OMML tags to MathML tags
    $tag_map = [
        'm:oMath' => 'math',
        'm:oMathPara' => 'math',
        'm:f' => 'mfrac',
        'm:num' => 'mrow',
        'm:den' => 'mrow',
        'm:sup' => 'msup',
        'm:sub' => 'msub',
        'm:sPre' => 'mmultiscripts',
        'm:sSub' => 'msub',
        'm:sSup' => 'msup',
        'm:sSubSup' => 'msubsup',
        'm:r' => 'mrow',
        'm:t' => 'mtext',
        'm:d' => 'mrow',
        'm:e' => 'mrow',
        'm:limLow' => 'munder',
        'm:limUpp' => 'mover',
        'm:m' => 'mtable',
        'm:mr' => 'mtr',
        'm:mtd' => 'mtd',
        'm:rad' => 'mroot',
        'm:deg' => 'mrow',
    ];

    $nodeName = $node->nodeName;
    
    // Handle text nodes specially
    if ($nodeName === 'm:t') {
        $text = $node->nodeValue;
        if (preg_match('/^\d+(\.\d+)?$/', trim($text))) {
            $targetTag = 'mn';
        } else if (preg_match('/^[a-zA-Z\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}]$/u', trim($text))) {
            // Handle single letters and Greek characters as identifiers
            $targetTag = 'mi';
        } else if (preg_match('/^[\+\-\*\/\=\(\)\[\]\{\}\>\<]$/', trim($text))) {
            $targetTag = 'mo';
        } else {
            $targetTag = 'mtext';
        }
        return "<$targetTag>" . htmlspecialchars($text) . "</$targetTag>";
    }

    if ($nodeName === 'm:mr') {
        $mathml = '<mtr>';
        foreach ($node->childNodes as $cell) {
            if ($cell->nodeName !== 'm:e') continue;
            $mathml .= '<mtd>';
            foreach ($cell->childNodes as $cellContent) {
                if ($cellContent->nodeType === XML_ELEMENT_NODE) {
                    $mathml .= convertOMMLtoMathML($cellContent);
                }
            }
            $mathml .= '</mtd>';
        }
        return $mathml . '</mtr>';
    }

    // Keep numeric fractions used as scalar coefficients inline (for example,
    // -1/2 B). Word stores these as m:f too, but a stacked mfrac makes the
    // coefficient read like a vertical numerator/denominator in the exam.
    if ($nodeName === 'm:f') {
        $numeratorNode = null;
        $denominatorNode = null;
        $fractionType = '';
        foreach ($node->childNodes as $child) {
            if ($child->nodeName === 'm:num') $numeratorNode = $child;
            if ($child->nodeName === 'm:den') $denominatorNode = $child;
            if ($child->nodeName === 'm:fPr') {
                foreach ($child->childNodes as $property) {
                    if ($property->nodeName === 'm:type') {
                        $fractionType = $property->getAttribute('m:val');
                        if ($fractionType === '') {
                            $fractionType = $property->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/math', 'val');
                        }
                        if ($fractionType === '') $fractionType = $property->getAttribute('val');
                    }
                }
            }
        }

        $inlineCoefficient = false;
        if ($fractionType === 'skw') {
            $inlineCoefficient = true;
        } elseif ($node->parentNode && $node->parentNode->nodeName === 'm:oMath') {
            $sibling = $node->nextSibling;
            while ($sibling && $sibling->nodeType !== XML_ELEMENT_NODE) $sibling = $sibling->nextSibling;
            if ($sibling && $sibling->nodeName === 'm:r' && preg_match('/^[A-Za-z]$/u', trim($sibling->nodeValue))) {
                $inlineCoefficient = true;
            }
        }

        $numerator = $numeratorNode ? convertOMMLtoMathML($numeratorNode) : '<mrow></mrow>';
        $denominator = $denominatorNode ? convertOMMLtoMathML($denominatorNode) : '<mrow></mrow>';
        if ($inlineCoefficient) {
            $numeratorText = trim($numeratorNode ? $numeratorNode->nodeValue : '');
            $denominatorText = trim($denominatorNode ? $denominatorNode->nodeValue : '');
            if (preg_match('/^\d+(?:\.\d+)?$/u', $numeratorText) && preg_match('/^\d+(?:\.\d+)?$/u', $denominatorText)) {
                return '<mtext>' . htmlspecialchars($numeratorText . '/' . $denominatorText, ENT_QUOTES, 'UTF-8') . '</mtext><mspace width="0.2em"/>';
            }
            return '<mrow>' . $numerator . '<mo>/</mo>' . $denominator . '<mspace width="0.2em"/></mrow>';
        }
        return '<mfrac>' . $numerator . $denominator . '</mfrac>';
    }

    // Handle delimiters (m:d) - opening and closing chars
    if ($nodeName === 'm:d') {
        $open = '(';
        $close = ')';
        foreach ($node->childNodes as $child) {
            if ($child->nodeName === 'm:dPr') {
                foreach ($child->childNodes as $dPrChild) {
                    if ($dPrChild->nodeName === 'm:begChr') {
                        $open = $dPrChild->getAttribute('m:val');
                        if ($open === '') {
                            $open = $dPrChild->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/math', 'val');
                        }
                        if ($open === '') {
                            $open = $dPrChild->getAttribute('val');
                        }
                    }
                    if ($dPrChild->nodeName === 'm:endChr') {
                        $close = $dPrChild->getAttribute('m:val');
                        if ($close === '') {
                            $close = $dPrChild->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/math', 'val');
                        }
                        if ($close === '') {
                            $close = $dPrChild->getAttribute('val');
                        }
                    }
                }
            }
        }
        $mathml .= '<mrow><mo>' . htmlspecialchars($open) . '</mo>';
        foreach ($node->childNodes as $child) {
            if ($child->nodeName === 'm:e') {
                $mathml .= convertOMMLtoMathML($child);
            }
        }
        $mathml .= '<mo>' . htmlspecialchars($close) . '</mo></mrow>';
        return $mathml;
    }

    // Handle n-ary operators (m:nary) like summation, integration
    if ($nodeName === 'm:nary') {
        $chr = '∑'; // Default operator
        $naryPr = null;
        $subNode = null;
        $supNode = null;
        $eNode = null;
        
        foreach ($node->childNodes as $child) {
            if ($child->nodeName === 'm:naryPr') $naryPr = $child;
            if ($child->nodeName === 'm:sub') $subNode = $child;
            if ($child->nodeName === 'm:sup') $supNode = $child;
            if ($child->nodeName === 'm:e') $eNode = $child;
        }
        
        if ($naryPr) {
            foreach ($naryPr->childNodes as $prChild) {
                if ($prChild->nodeName === 'm:chr') {
                    $chr = $prChild->getAttribute('m:val');
                    if ($chr === '') {
                        $chr = $prChild->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/math', 'val');
                    }
                    if ($chr === '') {
                        $chr = $prChild->getAttribute('val');
                    }
                }
            }
        }
        
        $isUnderOver = true;
        if ($chr === '∫' || $chr === '⌠' || $chr === '⌡') {
            $isUnderOver = false;
        }
        
        $limLoc = '';
        if ($naryPr) {
            foreach ($naryPr->childNodes as $prChild) {
                if ($prChild->nodeName === 'm:limLoc') {
                    $limLoc = $prChild->getAttribute('m:val');
                    if ($limLoc === '') {
                        $limLoc = $prChild->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/math', 'val');
                    }
                    if ($limLoc === '') {
                        $limLoc = $prChild->getAttribute('val');
                    }
                }
            }
        }
        if ($limLoc === 'subSup') {
            $isUnderOver = false;
        }
        
        $mathml = '';
        if ($subNode && $supNode) {
            $wrapperTag = $isUnderOver ? 'munderover' : 'msubsup';
            $mathml .= "<$wrapperTag>";
            $mathml .= "<mo>" . htmlspecialchars($chr) . "</mo>";
            $mathml .= convertOMMLtoMathML($subNode);
            $mathml .= convertOMMLtoMathML($supNode);
            $mathml .= "</$wrapperTag>";
        } else if ($subNode) {
            $wrapperTag = $isUnderOver ? 'munder' : 'msub';
            $mathml .= "<$wrapperTag>";
            $mathml .= "<mo>" . htmlspecialchars($chr) . "</mo>";
            $mathml .= convertOMMLtoMathML($subNode);
            $mathml .= "</$wrapperTag>";
        } else if ($supNode) {
            $wrapperTag = $isUnderOver ? 'mover' : 'msup';
            $mathml .= "<$wrapperTag>";
            $mathml .= "<mo>" . htmlspecialchars($chr) . "</mo>";
            $mathml .= convertOMMLtoMathML($supNode);
            $mathml .= "</$wrapperTag>";
        } else {
            $mathml .= "<mo>" . htmlspecialchars($chr) . "</mo>";
        }
        
        if ($eNode) {
            $mathml .= convertOMMLtoMathML($eNode);
        }
        
        return $mathml;
    }

    // Handle roots (m:rad) - distinguish square roots (msqrt) from roots with degrees (mroot)
    if ($nodeName === 'm:rad') {
        $degNode = null;
        $eNode = null;
        foreach ($node->childNodes as $child) {
            if ($child->nodeName === 'm:deg') $degNode = $child;
            if ($child->nodeName === 'm:e') $eNode = $child;
        }
        
        // Check if degree has text content
        $hasDegree = false;
        if ($degNode) {
            $degText = trim($degNode->nodeValue);
            if ($degText !== '') {
                $hasDegree = true;
            }
        }
        
        $mathml = '';
        if ($hasDegree) {
            $mathml .= '<mroot>';
            if ($eNode) {
                $mathml .= convertOMMLtoMathML($eNode);
            } else {
                $mathml .= '<mrow></mrow>';
            }
            $mathml .= convertOMMLtoMathML($degNode);
            $mathml .= '</mroot>';
        } else {
            $mathml .= '<msqrt>';
            if ($eNode) {
                $mathml .= convertOMMLtoMathML($eNode);
            } else {
                $mathml .= '<mrow></mrow>';
            }
            $mathml .= '</msqrt>';
        }
        return $mathml;
    }

    // Fix for nested sup/sub tags in OMML (also handles sub/sup under m:nary to map to mrow)
    if (($nodeName === 'm:sup' || $nodeName === 'm:sub') && $node->parentNode && ($node->parentNode->nodeName === 'm:sup' || $node->parentNode->nodeName === 'm:sub' || $node->parentNode->nodeName === 'm:sSup' || $node->parentNode->nodeName === 'm:sSub' || $node->parentNode->nodeName === 'm:sSubSup' || $node->parentNode->nodeName === 'm:nary')) {
        $targetTag = 'mrow';
    } else {
        $targetTag = isset($tag_map[$nodeName]) ? $tag_map[$nodeName] : '';
    }
    
    if ($targetTag) {
        $attrs = '';
        if ($targetTag === 'math') {
            $attrs = ' xmlns="http://www.w3.org/1998/Math/MathML" display="inline"';
        }
        $mathml .= "<$targetTag$attrs>";
    }

    foreach ($node->childNodes as $child) {
        if ($child->nodeType === XML_ELEMENT_NODE && $child->nodeName !== 'm:dPr') {
            $mathml .= convertOMMLtoMathML($child);
        }
    }

    if ($targetTag) {
        $mathml .= "</$targetTag>";
    }

    return $mathml;
}

// Render common Office DrawingML shapes as self-contained SVG diagrams.
function wordDrawingShapeToSvg($shape, $xpath, $themeColors = []) {
    $presetNode = $xpath->query('.//a:prstGeom/@prst', $shape)->item(0);
    $preset = $presetNode ? $presetNode->nodeValue : 'rect';
    $extent = $xpath->query('ancestor::wp:inline/wp:extent | ancestor::wp:anchor/wp:extent', $shape)->item(0);
    $width = $extent ? (int)round((int)$extent->getAttribute('cx') / 9525) : 240;
    $height = $extent ? (int)round((int)$extent->getAttribute('cy') / 9525) : 120;
    $width = max(20, min(1200, $width));
    $height = max(20, min(800, $height));
    $fill = wordDrawingColor($xpath, './/a:solidFill/*', $shape, $themeColors) ?: '#ffffff';
    $stroke = wordDrawingColor($xpath, './/a:ln/a:solidFill/*', $shape, $themeColors) ?: '#222222';
    $simple = ['rect', 'roundRect', 'ellipse', 'triangle', 'rtTriangle', 'diamond', 'parallelogram', 'hexagon', 'pentagon', 'line'];
    if (!in_array($preset, $simple, true)) return '';
    if ($preset === 'ellipse') {
        $geometry = '<ellipse cx="' . (int)($width / 2) . '" cy="' . (int)($height / 2) . '" rx="' . max(1, (int)($width / 2 - 2)) . '" ry="' . max(1, (int)($height / 2 - 2)) . '" fill="' . $fill . '" stroke="' . $stroke . '" stroke-width="2"/>';
    } elseif ($preset === 'line') {
        $geometry = '<line x1="2" y1="2" x2="' . ($width - 2) . '" y2="' . ($height - 2) . '" stroke="' . $stroke . '" stroke-width="3"/>';
    } elseif (in_array($preset, ['triangle', 'rtTriangle', 'diamond', 'parallelogram', 'hexagon', 'pentagon'], true)) {
        $points = $preset === 'diamond' ? "$width," . ($height / 2) . ' ' . ($width / 2) . ",2 2," . ($height / 2) . ' ' . ($width / 2) . ',' . ($height - 2)
            : ($preset === 'triangle' ? ($width / 2) . ',2 ' . ($width - 2) . ',' . ($height - 2) . ' 2,' . ($height - 2) : '2,2 ' . ($width - 2) . ',2 ' . ($width - 2) . ',' . ($height - 2) . ' 2,' . ($height - 2));
        $geometry = '<polygon points="' . $points . '" fill="' . $fill . '" stroke="' . $stroke . '" stroke-width="2"/>';
    } else {
        $geometry = '<rect x="2" y="2" width="' . ($width - 4) . '" height="' . ($height - 4) . '"' . ($preset === 'roundRect' ? ' rx="10"' : '') . ' fill="' . $fill . '" stroke="' . $stroke . '" stroke-width="2"/>';
    }
    $label = '';
    foreach ($xpath->query('.//a:t | .//w:t', $shape) as $textNode) $label .= $textNode->nodeValue;
    if (trim($label) !== '') {
        $label = htmlspecialchars($label, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $geometry .= '<text x="' . (int)($width / 2) . '" y="' . (int)($height / 2) . '" text-anchor="middle" dominant-baseline="middle" font-family="Arial,sans-serif" font-size="16" fill="#111111">' . $label . '</text>';
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="Question diagram">' . $geometry . '</svg>';
}

function wordDrawingColor($xpath, $query, $shape, $themeColors) {
    $colorNode = $xpath->query($query, $shape)->item(0);
    if (!$colorNode) return null;
    $value = $colorNode->getAttribute('val');
    if ($colorNode->localName === 'schemeClr') {
        $value = $themeColors[$value] ?? null;
    } elseif ($colorNode->localName === 'sysClr') {
        $value = $colorNode->getAttribute('lastClr') ?: $value;
    }
    $value = preg_replace('/[^0-9A-Fa-f]/', '', (string)$value);
    return strlen($value) === 6 ? '#' . $value : null;
}

function wordThemeColorMap($zip) {
    $themeXml = $zip->getFromName('word/theme/theme1.xml');
    if (!$themeXml) return [];
    $themeDom = new DOMDocument();
    if (!@$themeDom->loadXML($themeXml)) return [];
    $themeXpath = new DOMXPath($themeDom);
    $themeXpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
    $colors = [];
    foreach ($themeXpath->query('//a:clrScheme/*') as $entry) {
        $color = $themeXpath->query('./a:srgbClr/@val | ./a:sysClr/@lastClr', $entry)->item(0);
        if ($color) $colors[$entry->localName] = $color->nodeValue;
    }
    return $colors;
}

// Function to extract text from Word documents with formatting preservation
function extractTextFromWordDocument($file_path, $extension) {
    if ($extension === 'docx') {
        if (!class_exists('ZipArchive')) {
            error_log("ZipArchive class not available for DOCX processing");
            return file_get_contents($file_path);
        }
        
        $zip = new ZipArchive();
        if ($zip->open($file_path) === TRUE) {
            $theme_colors = wordThemeColorMap($zip);
            $xml_content = $zip->getFromName('word/document.xml');
            
            if ($xml_content === false) {
                $zip->close();
                return false;
            }

            $dom = new DOMDocument();
            // Suppress errors for malformed XML
            @$dom->loadXML($xml_content);
            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $xpath->registerNamespace('m', 'http://schemas.openxmlformats.org/officeDocument/2006/math');
            $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
            $xpath->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
            $xpath->registerNamespace('wps', 'http://schemas.microsoft.com/office/word/2010/wordprocessingShape');
            $xpath->registerNamespace('v', 'urn:schemas-microsoft-com:vml');

            // Load relationships to map image IDs to filenames
            $rels_content = $zip->getFromName('word/_rels/document.xml.rels');
            $image_map = [];
            if ($rels_content) {
                $rels_dom = new DOMDocument();
                @$rels_dom->loadXML($rels_content);
                $rels_xpath = new DOMXPath($rels_dom);
                $rels_xpath->registerNamespace('rel', 'http://schemas.openxmlformats.org/package/2006/relationships');
                $rels = $rels_xpath->query('//rel:Relationship');
                foreach ($rels as $rel) {
                    $image_map[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
                }
            }

            $html_content = "";
            // Query for both paragraphs and math containers (exclude raw inline m:oMath to avoid double-processing)
            $elements = $xpath->query('//w:p | //m:oMathPara');

            foreach ($elements as $element) {
                if ($element->nodeName === 'm:oMathPara') {
                    $html_content .= convertOMMLtoMathML($element) . "\n";
                    continue;
                }

                $p_text = "";
                // Get runs, drawings, and math blocks inside paragraph
                $runs = $xpath->query('.//w:r | .//m:oMath | .//w:drawing | .//w:pict', $element);
                $all_bold = true;
                $all_colored = true;
                $has_text = false;
                $unbolded_text = "";
                $uncolored_text = "";
                
                // Check paragraph-level run properties for inherited formatting
                $p_is_bold = false;
                $p_is_italic = false;
                $p_is_colored = false;
                $p_color_val = '';
                $pPr = $xpath->query('.//w:pPr', $element)->item(0);
                if ($pPr) {
                    $p_rPr = $xpath->query('.//w:rPr', $pPr)->item(0);
                    if ($p_rPr) {
                        $p_b = $xpath->query('.//w:b | .//w:bCs', $p_rPr)->item(0);
                        if ($p_b && (!$p_b->hasAttribute('w:val') || !in_array($p_b->getAttribute('w:val'), ['0', 'false', 'none']))) {
                            $p_is_bold = true;
                        }
                        $p_i = $xpath->query('.//w:i | .//w:iCs', $p_rPr)->item(0);
                        if ($p_i && (!$p_i->hasAttribute('w:val') || !in_array($p_i->getAttribute('w:val'), ['0', 'false', 'none']))) {
                            $p_is_italic = true;
                        }
                        $p_color = $xpath->query('.//w:color', $p_rPr)->item(0);
                        if ($p_color && $p_color->hasAttribute('w:val')) {
                            $c_val = strtolower($p_color->getAttribute('w:val'));
                            if ($c_val !== 'auto' && $c_val !== '000000' && $c_val !== 'black') {
                                $p_is_colored = true;
                                $p_color_val = $c_val;
                            }
                        }
                    }
                }

                foreach ($runs as $r) {
                    if ($r->nodeName === 'm:oMath') {
                        $p_text .= convertOMMLtoMathML($r);
                        continue;
                    }

                    // Handle Drawings/Images
                    if ($r->nodeName === 'w:drawing' || $r->nodeName === 'w:pict') {
                        $blip = $xpath->query('.//a:blip/@r:embed | .//v:imagedata/@r:id', $r)->item(0);
                        if ($blip) {
                            $rId = $blip->nodeValue;
                            if (isset($image_map[$rId])) {
                                $image_path = resolveWordDocumentPartPath($image_map[$rId]);
                                $image_data = $zip->getFromName($image_path);
                                if ($image_data) {
                                    $ext = pathinfo($image_map[$rId], PATHINFO_EXTENSION);
                                    // Only support web-safe images
                                    if (in_array(strtolower($ext), ['png', 'jpg', 'jpeg', 'gif', 'svg'])) {
                                        $filename = 'img_' . uniqid() . '.' . $ext;
                                        $upload_dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'questions' . DIRECTORY_SEPARATOR;
                                        if (!is_dir($upload_dir) && !mkdir($upload_dir, 0755, true) && !is_dir($upload_dir)) {
                                            error_log('Could not create question image directory: ' . $upload_dir);
                                        } elseif (file_put_contents($upload_dir . $filename, $image_data) !== false) {
                                            $p_text .= '<img src="../uploads/questions/' . $filename . '" class="img-fluid my-2 d-block" alt="Question Image">';
                                        } else {
                                            error_log('Could not save embedded Word image: ' . $filename);
                                        }
                                    }
                                }
                            }
                        } else {
                            foreach ($xpath->query('.//a:sp | .//wps:wsp', $r) as $shape) {
                                $p_text .= wordDrawingShapeToSvg($shape, $xpath, $theme_colors);
                            }
                        }
                        continue;
                    }

                    $has_text_node = false;
                    $texts = $xpath->query('.//w:t', $r);
                    if ($texts->length > 0) {
                        $has_text_node = true;
                    }
                    
                    $r_text = "";
                    
                    // Handle tabs and line breaks inside runs, even if there's no text
                    $tabs = $xpath->query('.//w:tab', $r);
                    for ($i = 0; $i < $tabs->length; $i++) {
                        $r_text .= "\t";
                    }
                    
                    $brs = $xpath->query('.//w:br', $r);
                    for ($i = 0; $i < $brs->length; $i++) {
                        $r_text .= "\n";
                    }

                    if (!$has_text_node && $r_text === "") {
                        continue;
                    }
                    
                    $has_text = true;

                    foreach ($texts as $t) {
                        $r_text .= $t->nodeValue;
                    }

                    // Preserve leading/trailing spaces for the run but trim for tag insertion
                    $leading_spaces = "";
                    if (preg_match('/^(\s+)/', $r_text, $sp_matches)) {
                        $leading_spaces = $sp_matches[1];
                    }
                    $trailing_spaces = "";
                    if (preg_match('/(\s+)$/', $r_text, $sp_matches)) {
                        $trailing_spaces = $sp_matches[1];
                    }
                    $inner_text = trim($r_text);

                    $is_r_bold = $p_is_bold;
                    $is_r_colored = $p_is_colored;
                    $r_color_val = $p_color_val;

                    // Check for formatting in run properties (w:rPr)
                    $rPr = $xpath->query('.//w:rPr', $r)->item(0);
                    if ($rPr) {
                        // Color check
                        $color = $xpath->query('.//w:color', $rPr)->item(0);
                        if ($color && $color->hasAttribute('w:val')) {
                            $color_val = strtolower($color->getAttribute('w:val'));
                            if ($color_val !== 'auto' && $color_val !== '000000' && $color_val !== 'black') {
                                $is_r_colored = true;
                                $r_color_val = $color_val;
                            } else {
                                $is_r_colored = false; // Override inherited
                            }
                        }
                        
                        // Bold check (update inner_text)
                        $b = $xpath->query('.//w:b | .//w:bCs', $rPr)->item(0);
                        if ($b) {
                            if (!$b->hasAttribute('w:val') || !in_array($b->getAttribute('w:val'), ['0', 'false', 'none'])) {
                                $is_r_bold = true;
                            } else {
                                $is_r_bold = false; // Override inherited
                            }
                        }
                        
                        // Italic check (update inner_text)
                        $i = $xpath->query('.//w:i | .//w:iCs', $rPr)->item(0);
                        $is_r_italic = $p_is_italic;
                        if ($i) {
                            if (!$i->hasAttribute('w:val') || !in_array($i->getAttribute('w:val'), ['0', 'false', 'none'])) {
                                $is_r_italic = true;
                            } else {
                                $is_r_italic = false; // Override inherited
                            }
                        }
                        if ($is_r_italic && $inner_text !== '') {
                            $inner_text = "<i>" . $inner_text . "</i>";
                        }

                        // Underline check (update inner_text)
                        if ($xpath->query('.//w:u', $rPr)->length > 0) {
                            if ($inner_text !== '') $inner_text = "<u>" . $inner_text . "</u>";
                        }
                    } else {
                        // No run properties, use inherited italic
                        if ($p_is_italic && $inner_text !== '') {
                            $inner_text = "<i>" . $inner_text . "</i>";
                        }
                    }

                    if ($is_r_bold && $inner_text !== '') {
                        $inner_text = "<b>" . $inner_text . "</b>";
                    }
                    if ($is_r_colored && $inner_text !== '') {
                        $inner_text = '<span style="color:#' . $r_color_val . '">' . $inner_text . '</span>';
                    }

                    if (trim($r_text) !== '') {
                        if (!$is_r_bold) {
                            $all_bold = false;
                            $unbolded_text .= $r_text;
                        }
                        if (!$is_r_colored) {
                            $all_colored = false;
                            $uncolored_text .= $r_text;
                        }
                    }
                    
                    if ($inner_text !== '') {
                        $p_text .= $leading_spaces . $inner_text . $trailing_spaces;
                    } else {
                        $p_text .= $r_text; // just spaces
                    }
                }

                // Check for automatic numbering
                $pPr = $xpath->query('.//w:pPr', $element)->item(0);
                if ($pPr) {
                    $numPr = $xpath->query('.//w:numPr', $pPr)->item(0);
                    if ($numPr) {
                        $ilvl = $xpath->query('.//w:ilvl', $numPr)->item(0);
                        if ($ilvl) {
                            $level = (int)$ilvl->getAttribute('w:val');
                            $plain_text = trim(strip_tags($p_text));
                            if ($level === 0 && !preg_match('/^\d+[\.\)]/i', $plain_text) && !preg_match('/^Question\s*\d+/i', $plain_text)) {
                                $p_text = "1. " . $p_text; 
                            } else if ($level === 1 && !preg_match('/^[A-F]\s*[\.\)]/i', $plain_text)) {
                                $p_text = "A. " . $p_text;
                            }
                        }
                    }
                }

                $is_option = preg_match('/^(?:<[^>]+>|\s)*[A-F](?:<[^>]+>|\s)*[\.\)]/i', trim($p_text));
                $is_essentially_all_bold = $all_bold || preg_match('/^\s*[A-F]\s*[\.\)]\s*$/i', trim($unbolded_text));
                $is_essentially_all_colored = $all_colored || preg_match('/^\s*[A-F]\s*[\.\)]\s*$/i', trim($uncolored_text));

                if ($has_text && $is_option && ($is_essentially_all_bold || $is_essentially_all_colored)) {
                    if (strpos($p_text, '[ANSWER_MARKER]') === false) {
                        $p_text = "[ANSWER_MARKER]" . $p_text;
                    }
                }
                
                $html_content .= $p_text . "\n";
            }
            $zip->close();
            return $html_content;
        }
    } else if ($extension === 'doc') {
        // Basic extraction for old .doc files (best effort)
        $file_content = file_get_contents($file_path);
        $lines = explode(chr(13), $file_content);
        $outtext = "";
        foreach ($lines as $thisline) {
            $pos = strpos($thisline, chr(0));
            if (($pos !== false) || (strlen($thisline) == 0)) {
            } else {
                $outtext .= $thisline . " ";
            }
        }
        $outtext = preg_replace("/[^a-zA-Z0-9\s\,\.\-\n\r\t@\/\_\(\)]/", "", $outtext);
        return $outtext;
    }
    
    return file_get_contents($file_path);
}

function resolveWordDocumentPartPath($target) {
    $target = str_replace('\\', '/', (string)$target);
    $parts = explode('/', (isset($target[0]) && $target[0] === '/') ? ltrim($target, '/') : 'word/' . $target);
    $normalized = [];
    foreach ($parts as $part) {
        if ($part === '' || $part === '.') continue;
        if ($part === '..') {
            if ($normalized) array_pop($normalized);
            continue;
        }
        $normalized[] = $part;
    }
    return implode('/', $normalized);
}

// Function to ensure content is in UTF-8 encoding
function ensureUtf8Encoding($content) {
    // Check if content is already UTF-8
    if (mb_check_encoding($content, 'UTF-8')) {
        return $content;
    }
    
    // Try to detect and convert encoding
    $encodings = ['Windows-1252', 'ISO-8859-1'];
    foreach ($encodings as $encoding) {
        if (mb_check_encoding($content, $encoding)) {
            return mb_convert_encoding($content, 'UTF-8', $encoding);
        }
    }
    
    // Fallback to ISO-8859-1 if all else fails
    return mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
}

// Function to fully decode HTML entities (handles double/triple encoding)
function fullyDecodeHtml($content) {
    $decoded = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // If decoding changed nothing, we're done
    if ($decoded === $content) {
        return $content;
    }
    // If it still has encoded tags, decode again (limit to 3 levels to prevent infinite loops)
    $levels = 0;
    while ($decoded !== $content && $levels < 3) {
        $content = $decoded;
        $decoded = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $levels++;
    }
    return $decoded;
}

// Function to sanitize HTML content while allowing safe tags like images
function sanitizeHtml($text) {
    // Allow only safe HTML tags (like img, p, br, strong, em, b, i, u)
    // Keep the full MathML structure used by imported equations, including tokens
    // that follow matrices and other grouped expressions.
    $allowed_tags = '<p><br><strong><em><b><i><u><img><span><div><ul><ol><li><h1><h2><h3><h4><h5><h6><table><thead><tbody><tfoot><tr><th><td><caption><math><mrow><mi><mn><mo><mtext><ms><mspace><mfrac><msqrt><mroot><msup><msub><msubsup><munderover><munder><mover><mmultiscripts><mtable><mtr><mtd><mfenced><menclose><mstyle><mpadded><mphantom><merror><annotation><semantics><maction><maligngroup><malignmark><mprescripts><none><svg><g><rect><ellipse><circle><line><polygon><polyline><path><text><tspan>';
    $text = strip_tags($text, $allowed_tags);
    
    // Additional security: Remove any javascript or on* attributes
    $text = preg_replace('/(<[^>]+) on[a-zA-Z]*="[^"]*"/i', '$1', $text);
    $text = preg_replace("/(<[^>]+) on[a-zA-Z]*='[^']*'/i", '$1', $text);
    
    // Remove color styles that might reveal answers
    $text = preg_replace('/style="[^"]*color:[^;"]*;?[^"]*"/i', '', $text);
    $text = preg_replace("/style='[^']*color:[^;']* ;?[^']*'/i", '', $text);
    
    return $text;
}

$active_tab = 'list';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $posted_action = (string)($_POST['action'] ?? '');
    if ($posted_action === 'import') $active_tab = 'import';
    elseif (in_array($posted_action, ['save_passage', 'delete_passage'], true)) $active_tab = 'passages';
    elseif (in_array($posted_action, ['add', 'edit'], true)) $active_tab = 'add';
    elseif ($posted_action === 'copy_questions') $active_tab = 'copy';
}
if (($_GET['tab'] ?? '') === 'copy') $active_tab = 'copy';


?>

<?php include '../includes/header.php'; ?>

<!-- TinyMCE is loaded via tinymce_setup.php -->
<?php require_once '../includes/tinymce_setup.php'; ?>

<div class="row">
    <div class="col-md-12">
        <div class="card mb-4">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h4 class="mb-0"><?php echo htmlspecialchars($exam_subject['exam_title']); ?> - Questions</h4>
                <?php if (getUserRole() === 'admin' && !empty($entrance_editor)): ?>
                    <a href="../admin/entrance_admissions.php?tab=<?php echo $interview_exam_id ? 'teachers' : 'students'; ?>" class="btn btn-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Back to Entrance Admissions</a>
                <?php else: ?>
                    <a href="dashboard.php" class="btn btn-light btn-sm">Back to Dashboard</a>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <p><strong>Subject:</strong> <?php echo htmlspecialchars($exam_subject['subject_name']); ?> | <strong>Class:</strong> <?php echo htmlspecialchars($exam_subject['class_name']); ?></p>
            </div>
        </div>

        <?php if ($message): ?>
            <?php if (!is_array($import_report)): ?><div class="alert alert-info alert-dismissible fade show" role="alert">
                <?php echo htmlspecialchars($message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div><?php endif; ?>
        <?php endif; ?>

        <?php if (is_array($import_report)): ?>
            <?php
                $report_issues = $import_report['issues'] ?? [];
                $duplicate_issues = count(array_filter($report_issues, function ($issue) { return ($issue['kind'] ?? '') === 'duplicate'; }));
                $save_issues = count(array_filter($report_issues, function ($issue) { return ($issue['kind'] ?? '') === 'save'; }));
                $invalid_issues = count($report_issues) - $duplicate_issues - $save_issues;
                $review_issues = array_values(array_filter($report_issues, function ($issue) { return ($issue['kind'] ?? '') !== 'duplicate'; }));
            ?>
            <section class="card border-0 shadow-sm mb-4" aria-labelledby="importReportTitle" style="border-radius:18px;overflow:hidden">
                <div class="card-header text-white py-3" style="background:linear-gradient(115deg,#173b68,#2467a5)">
                    <div class="d-flex align-items-center gap-3">
                        <span class="d-inline-flex align-items-center justify-content-center bg-white text-primary rounded-circle" style="width:44px;height:44px;font-size:1.2rem"><i class="fas fa-file-circle-check" aria-hidden="true"></i></span>
                        <div>
                            <h5 class="mb-1" id="importReportTitle">Import results</h5>
                            <div class="small opacity-75">Review what was saved and any questions that need attention.</div>
                        </div>
                    </div>
                </div>
                <div class="card-body p-3 p-md-4">
                    <div class="row g-3 mb-4">
                        <div class="col-6 col-lg-3"><div class="p-3 h-100 rounded-3" style="background:#f1f5f9"><div class="small text-muted">Questions detected</div><div class="fs-3 fw-bold"><?php echo (int)$import_report['detected']; ?></div></div></div>
                        <div class="col-6 col-lg-3"><div class="p-3 h-100 rounded-3" style="background:#eaf8f0"><div class="small text-success">Imported</div><div class="fs-3 fw-bold text-success"><?php echo (int)$import_report['imported']; ?></div></div></div>
                        <div class="col-6 col-lg-3"><div class="p-3 h-100 rounded-3" style="background:#fff7e6"><div class="small text-warning-emphasis">Duplicates</div><div class="fs-3 fw-bold text-warning-emphasis"><?php echo $duplicate_issues; ?></div></div></div>
                        <div class="col-6 col-lg-3"><div class="p-3 h-100 rounded-3" style="background:<?php echo $review_issues ? '#fff0f0' : '#eaf8f0'; ?>"><div class="small <?php echo $review_issues ? 'text-danger' : 'text-success'; ?>">Needs attention</div><div class="fs-3 fw-bold <?php echo $review_issues ? 'text-danger' : 'text-success'; ?>"><?php echo $invalid_issues + $save_issues; ?></div></div></div>
                    </div>

                    <?php if ($review_issues): ?>
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                            <h6 class="mb-0 fw-bold">Skipped or failed questions</h6>
                            <span class="badge rounded-pill text-bg-danger"><?php echo count($review_issues); ?> item<?php echo count($review_issues) === 1 ? '' : 's'; ?> to review</span>
                        </div>
                        <div class="list-group list-group-flush border rounded-3">
                            <?php foreach ($review_issues as $issue): ?>
                                <?php $is_duplicate = false; ?>
                                <div class="list-group-item px-3 py-3">
                                    <div class="d-flex gap-3 align-items-start">
                                        <span class="badge rounded-pill <?php echo $is_duplicate ? 'text-bg-warning' : 'text-bg-danger'; ?> mt-1"><?php echo (int)($issue['number'] ?? 0) > 0 ? 'Q' . (int)$issue['number'] : 'File'; ?></span>
                                        <div class="flex-grow-1">
                                            <div class="fw-semibold"><?php echo $is_duplicate ? 'Duplicate question' : (($issue['kind'] ?? '') === 'save' ? 'Could not save question' : 'Question needs correction'); ?></div>
                                            <div class="text-muted small mt-1"><?php echo htmlspecialchars($issue['reason'] ?? 'The importer could not process this question.', ENT_QUOTES, 'UTF-8'); ?></div>
                                        </div>
                                        <i class="fas <?php echo $is_duplicate ? 'fa-copy text-warning' : 'fa-circle-exclamation text-danger'; ?> mt-1" aria-hidden="true"></i>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php elseif ($duplicate_issues): ?>
                        <div class="rounded-3 p-3 d-flex align-items-center gap-3" style="background:#f1f5f9;color:#334155">
                            <i class="fas fa-copy fs-4 text-secondary" aria-hidden="true"></i>
                            <div><div class="fw-bold">Existing questions were kept</div><div class="small"><?php echo $duplicate_issues; ?> duplicate question<?php echo $duplicate_issues === 1 ? ' was' : 's were'; ?> already in this exam and skipped<?php echo (int)$import_report['imported'] > 0 ? '; ' . (int)$import_report['imported'] . ' new question' . ((int)$import_report['imported'] === 1 ? ' was' : 's were') . ' imported.' : '.'; ?></div></div>
                        </div>
                    <?php else: ?>
                        <div class="rounded-3 p-3 d-flex align-items-center gap-3" style="background:#eaf8f0;color:#176b3a">
                            <i class="fas fa-circle-check fs-4" aria-hidden="true"></i>
                            <div><div class="fw-bold">All detected questions imported</div><div class="small">No questions were skipped or rejected.</div></div>
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <ul class="nav nav-tabs mb-4" id="managementTabs" role="tablist">
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'list' ? 'active' : ''; ?>" id="list-tab" href="#list" role="tab" aria-selected="<?php echo $active_tab === 'list' ? 'true' : 'false'; ?>">Questions List</a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'add' ? 'active' : ''; ?>" id="add-tab" href="#add" role="tab" aria-selected="<?php echo $active_tab === 'add' ? 'true' : 'false'; ?>">Add Question</a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'passages' ? 'active' : ''; ?>" id="passages-tab" href="#passages" role="tab" aria-selected="<?php echo $active_tab === 'passages' ? 'true' : 'false'; ?>">Comprehension Passages</a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'import' ? 'active' : ''; ?>" id="import-tab" href="#import" role="tab" aria-selected="<?php echo $active_tab === 'import' ? 'true' : 'false'; ?>">Import Questions</a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo $active_tab === 'copy' ? 'active' : ''; ?>" id="copy-tab" href="#copy" role="tab" aria-selected="<?php echo $active_tab === 'copy' ? 'true' : 'false'; ?>"><i class="fas fa-copy me-1"></i>Copy from Another Exam</a>
            </li>
        </ul>

        <div class="tab-content" id="managementTabsContent">
            <!-- Questions List Tab -->
            <div class="tab-pane <?php echo $active_tab === 'list' ? 'active' : ''; ?>" id="list" role="tabpanel" style="display:<?php echo $active_tab === 'list' ? 'block' : 'none'; ?>">
                <?php if (count($questions) > 0): ?>
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5>Question Bank (<?php echo count($questions); ?>)</h5>
                        <form method="POST" data-confirm="Warning: This will delete ALL questions in this subject. Continue?">
                            <input type="hidden" name="action" value="delete_all">
                            <button type="submit" class="btn btn-sm btn-danger">Clear All Questions</button>
                        </form>
                    </div>
                    <?php foreach ($questions as $index => $question): ?>
                        <div class="card mb-3 question-container">
                            <div class="card-header d-flex justify-content-between align-items-center py-2 bg-light">
                                <span class="fw-bold">
                                    Question <?php echo $index + 1; ?>
                                    <span class="badge bg-<?php echo (($question['question_type'] ?? 'objective') === 'theory') ? 'warning text-dark' : 'primary'; ?> ms-2">
                                        <?php echo ucfirst($question['question_type'] ?? 'objective'); ?>
                                    </span>
                                </span>
                                <div class="btn-group">
                                    <button type="button" class="btn btn-sm btn-outline-primary edit-question" 
                                            data-id="<?php echo $question['id']; ?>"
                                            data-text="<?php echo base64_encode($question['question_text']); ?>"
                                            data-a="<?php echo base64_encode($question['option_a']); ?>"
                                            data-b="<?php echo base64_encode($question['option_b']); ?>"
                                            data-c="<?php echo base64_encode($question['option_c']); ?>"
                                            data-d="<?php echo base64_encode($question['option_d']); ?>"
                                            data-e="<?php echo !empty($question['option_e']) ? base64_encode($question['option_e']) : ''; ?>"
                                            data-f="<?php echo !empty($question['option_f']) ? base64_encode($question['option_f']) : ''; ?>"
                                            data-correct="<?php echo $question['correct_answer']; ?>"
                                            data-type="<?php echo htmlspecialchars($question['question_type'] ?? 'objective'); ?>"
                                            data-marks="<?php echo htmlspecialchars($question['theory_marks'] ?? ''); ?>"
                                            data-scheme="<?php echo !empty($question['marking_scheme']) ? base64_encode($question['marking_scheme']) : ''; ?>">
                                        <i class="fas fa-edit"></i> Edit
                                    </button>
                                    <form method="POST" class="d-inline" data-confirm="Delete this question?">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="question_id" value="<?php echo $question['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i> Delete</button>
                                    </form>
                                </div>
                            </div>
                            <div class="card-body">
                                <div class="question-text question-bank-content mb-3">
                                    <?php echo formatMathematicalContent($question['question_text']); ?>
                                </div>
                                <?php if (($question['question_type'] ?? 'objective') === 'theory'): ?>
                                    <div class="alert alert-warning mb-0">
                                        <div class="fw-bold mb-2">Total Marks: <?php echo number_format((float)($question['theory_marks'] ?? 0), 2); ?></div>
                                        <?php if (!empty($question['marking_scheme'])): ?>
                                            <div class="small text-muted mb-1">Marking guide / steps</div>
                                            <div><?php echo formatMathematicalContent($question['marking_scheme']); ?></div>
                                        <?php else: ?>
                                            <div class="text-muted">No marking guide added.</div>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                <div class="row g-2">
                                    <?php 
                                    $options = ['A' => $question['option_a'] ?? null, 'B' => $question['option_b'] ?? null, 'C' => $question['option_c'] ?? null, 'D' => $question['option_d'] ?? null, 'E' => $question['option_e'] ?? null, 'F' => $question['option_f'] ?? null];
                                    foreach ($options as $label => $val): 
                                        if (empty($val)) continue;
                                        $is_correct = ($question['correct_answer'] == $label);
                                    ?>
                                        <div class="col-md-6">
                                            <div class="p-2 border rounded <?php echo $is_correct ? 'bg-success text-white' : 'bg-light'; ?>">
                                                <strong><?php echo $label; ?>:</strong> <?php echo formatMathematicalContent($val); ?>
                                                <?php if ($is_correct): ?> <i class="fas fa-check-circle ms-1"></i> <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="text-center py-5">
                        <p class="text-muted">No questions found. Add them manually or import from a file.</p>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Add/Edit Question Tab -->
            <div class="tab-pane <?php echo $active_tab === 'add' ? 'active' : ''; ?>" id="add" role="tabpanel" style="display:<?php echo $active_tab === 'add' ? 'block' : 'none'; ?>">
                <div class="card" id="questionFormCard">
                    <div class="card-header">
                        <h5 class="mb-0" id="questionFormTitle">Add New Question</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" id="questionForm">
                            <input type="hidden" name="action" id="question_action" value="add">
                            <input type="hidden" name="question_id" id="form_question_id" value="">
                            <input type="hidden" name="question_payload" id="question_payload" value="">
                            
                            <div class="mb-3">
                                <label class="form-label">Question Text</label>
                                <textarea class="form-control" id="question_text" rows="4" data-cke-auto-init></textarea>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label">Question Type</label>
                                    <select class="form-select" name="question_type" id="question_type">
                                        <option value="objective">Objective</option>
                                        <option value="theory">Theory / Essay</option>
                                    </select>
                                </div>
                                <div class="col-md-4 theory-only d-none">
                                    <label class="form-label">Total Marks</label>
                                    <input type="number" class="form-control" name="theory_marks" id="theory_marks" min="0.01" step="0.01" placeholder="e.g. 10">
                                </div>
                            </div>

                            <div class="row g-3 mb-3 objective-only">
                                <div class="col-md-6">
                                    <label class="form-label">Option A</label>
                                    <textarea class="form-control" id="option_a" rows="2" data-cke-auto-init></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Option B</label>
                                    <textarea class="form-control" id="option_b" rows="2" data-cke-auto-init></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Option C</label>
                                    <textarea class="form-control" id="option_c" rows="2" data-cke-auto-init></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Option D</label>
                                    <textarea class="form-control" id="option_d" rows="2" data-cke-auto-init></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Option E (Optional)</label>
                                    <textarea class="form-control" id="option_e" rows="2" data-cke-auto-init></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Option F (Optional)</label>
                                    <textarea class="form-control" id="option_f" rows="2" data-cke-auto-init></textarea>
                                </div>
                            </div>

                            <div class="mb-3 theory-only d-none">
                                <label class="form-label">Marking Guide / Steps (Optional)</label>
                                <textarea class="form-control" id="marking_scheme" rows="4" data-cke-auto-init></textarea>
                            </div>

                            <div class="row align-items-end">
                                <div class="col-md-4 objective-only">
                                    <label class="form-label">Correct Answer</label>
                                    <select class="form-select" name="correct_answer" id="correct_answer" required>
                                        <option value="">Select Correct Option</option>
                                        <option value="A">A</option>
                                        <option value="B">B</option>
                                        <option value="C">C</option>
                                        <option value="D">D</option>
                                        <option value="E">E</option>
                                        <option value="F">F</option>
                                    </select>
                                </div>
                                <div class="col-md-8 text-end">
                                    <button type="button" id="cancelQuestionEdit" class="btn btn-secondary d-none me-2">Cancel Edit</button>
                                    <button type="submit" name="submit_question" id="submitQuestionBtn" class="btn btn-primary">Add Question</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Passages Tab -->
            <div class="tab-pane <?php echo $active_tab === 'passages' ? 'active' : ''; ?>" id="passages" role="tabpanel" style="display:<?php echo $active_tab === 'passages' ? 'block' : 'none'; ?>">
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Manage Comprehension Passages</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" class="needs-validation" onsubmit="return saveCKEditorContent();">
                            <input type="hidden" name="action" value="save_passage">
                            <input type="hidden" name="passage_id" id="passage_id" value="">
                            
                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label">Passage Title</label>
                                    <input type="text" class="form-control" name="passage_title" id="passage_title" required>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Start Question #</label>
                                    <input type="number" class="form-control" name="start_question" id="start_question" value="1" min="1" required>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">End Question #</label>
                                    <input type="number" class="form-control" name="end_question" id="end_question" value="5" min="1" required>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Passage Content</label>
                                <textarea class="form-control" name="passage_content" id="passage_content" rows="6" data-cke-auto-init></textarea>
                            </div>

                            <div class="d-flex justify-content-between">
                                <button type="button" id="cancel_edit" class="btn btn-secondary">Clear Form</button>
                                <button type="submit" class="btn btn-primary">Save Passage</button>
                            </div>
                        </form>
                    </div>
                </div>

                <h6>Current Passages</h6>
                <div class="table-responsive">
                    <table class="table table-bordered table-striped" id="passagesTable">
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Range</th>
                                <th>Content Preview</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($comprehension_passages)): ?>
                                <?php foreach ($comprehension_passages as $passage): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($passage['passage_title']); ?></td>
                                        <td>Q<?php echo $passage['start_question_number']; ?> - Q<?php echo $passage['end_question_number']; ?></td>
                                        <td><?php echo substr(strip_tags(fullyDecodeHtml($passage['passage_content'])), 0, 100); ?>...</td>
                                        <td>
                                            <button type="button" class="btn btn-sm btn-info text-white edit-passage" 
                                                    data-id="<?php echo $passage['id']; ?>"
                                                    data-title="<?php echo htmlspecialchars($passage['passage_title']); ?>"
                                                    data-content="<?php echo base64_encode(fullyDecodeHtml($passage['passage_content'])); ?>"
                                                    data-start="<?php echo $passage['start_question_number']; ?>"
                                                    data-end="<?php echo $passage['end_question_number']; ?>">
                                                Edit
                                            </button>
                                            <form method="POST" class="d-inline" data-confirm="Delete this passage?">
                                                <input type="hidden" name="action" value="delete_passage">
                                                <input type="hidden" name="passage_id" value="<?php echo $passage['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4" class="text-center">No passages added yet.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Import Tab -->
            <div class="tab-pane <?php echo $active_tab === 'import' ? 'active' : ''; ?>" id="import" role="tabpanel" style="display:<?php echo $active_tab === 'import' ? 'block' : 'none'; ?>">
                <div class="card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">Bulk Import Questions</h5>
                    </div>
                    <div class="card-body py-4">
                        <p class="text-muted">Import objective and theory questions separately. Objective questions use the class mark per question; theory questions use the MARKS value written on each imported question.</p>

                        <div class="row g-4">
                            <div class="col-lg-6">
                                <div class="border rounded p-3 h-100">
                                    <h6 class="fw-bold mb-3"><i class="fas fa-list-check me-1"></i> Objective Import</h6>
                                    <form method="POST" enctype="multipart/form-data" class="mb-3">
                                        <input type="hidden" name="action" value="import">
                                        <input type="hidden" name="import_type" value="objective">
                                        <div class="input-group mb-3">
                                            <input type="file" class="form-control" name="questions_file" required>
                                            <button class="btn btn-primary" type="submit">Import Objectives</button>
                                        </div>
                                        <div class="d-flex flex-wrap gap-3">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="clear_existing">
                                                <label class="form-check-label small text-danger">Clear Existing Before Import</label>
                                            </div>
                                        </div>
                                    </form>

                                    <div class="alert alert-info text-start mb-0">
                                        <h6>Objective Format</h6>
                                        <pre class="mb-0">1. What is the capital of France?
A. London
B. Paris
C. Berlin
D. Madrid
ANSWER: B</pre>
                                        <div class="small text-muted mt-2">Four unlabelled choices on separate lines are also accepted. Extra spaces around question numbers, option labels, and answers are okay.</div>
                                        <div class="small text-muted mt-2"><strong>Importing a passage:</strong> put a <code>Comprehension Passage: Title</code> heading and its text before Question 1. The passage will be linked to the questions in that upload.</div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-lg-6">
                                <div class="border rounded p-3 h-100">
                                    <h6 class="fw-bold mb-3"><i class="fas fa-pen-nib me-1"></i> Theory Import</h6>
                                    <form method="POST" enctype="multipart/form-data" class="mb-3">
                                        <input type="hidden" name="action" value="import">
                                        <input type="hidden" name="import_type" value="theory">
                                        <div class="input-group mb-3">
                                            <input type="file" class="form-control" name="questions_file" required>
                                            <button class="btn btn-warning" type="submit">Import Theory</button>
                                        </div>
                                        <div class="d-flex flex-wrap gap-3">
                                            <div class="form-check form-switch">
                                                <input class="form-check-input" type="checkbox" name="clear_existing">
                                                <label class="form-check-label small text-danger">Clear Existing Before Import</label>
                                            </div>
                                        </div>
                                    </form>

                                    <div class="alert alert-warning text-start mb-0">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <h6 class="mb-0">Theory Format</h6>
                                            <a href="../sample_theory_questions.txt" class="btn btn-sm btn-outline-dark" download>
                                                <i class="fas fa-download me-1"></i>Sample
                                            </a>
                                        </div>
                                        <pre class="mb-0">1. Explain photosynthesis.
MARKS: 10
MARKING SCHEME: Award 2 marks for sunlight, 2 for chlorophyll, 2 for carbon dioxide and water, 2 for glucose, and 2 for oxygen.

2. State three causes of soil erosion.
MARKS: 6
MARKING SCHEME: Award 2 marks for each correct cause explained.</pre>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
                    <!-- Copy from Another Exam Tab -->
            <div class="tab-pane <?php echo $active_tab === 'copy' ? 'active' : ''; ?>" id="copy" role="tabpanel" style="display:<?php echo $active_tab === 'copy' ? 'block' : 'none'; ?>">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0"><i class="fas fa-copy text-primary me-2"></i>Copy Questions from Another Exam</h5>
                            <small class="text-muted">Only exams for <strong><?php echo htmlspecialchars($exam_subject['subject_name']); ?></strong> are shown.</small>
                        </div>
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="copyIncludeOtherClasses">
                            <label class="form-check-label small fw-semibold" for="copyIncludeOtherClasses">Include other classes</label>
                        </div>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($dest_attempt_count)): ?>
                            <div class="alert alert-warning small">
                                <i class="fas fa-exclamation-triangle me-1"></i>
                                This exam subject already has <strong><?php echo (int)$dest_attempt_count; ?></strong> submitted attempt(s). Copying adds new questions to the end of the bank.
                            </div>
                        <?php endif; ?>

                        <div class="row g-3 align-items-end mb-3">
                            <div class="col-md-8">
                                <label class="form-label fw-semibold" for="copySourceSelect">Source Exam (<?php echo htmlspecialchars($exam_subject['subject_name']); ?>)</label>
                                <select class="form-select" id="copySourceSelect">
                                    <option value="">Loading available exams…</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold" for="copyTypeFilter">Filter Type</label>
                                <select class="form-select" id="copyTypeFilter" disabled>
                                    <option value="all">All Questions</option>
                                    <option value="objective">Objective Only</option>
                                    <option value="theory">Theory Only</option>
                                </select>
                            </div>
                        </div>
                        <div id="copyScopeNotice" class="alert alert-info small py-2" role="status" hidden></div>

                        <form method="POST" id="copyQuestionsForm" style="display:none;">
                            <input type="hidden" name="action" value="copy_questions">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['question_copy_csrf'] ?? ''); ?>">
                            <input type="hidden" name="source_es_id" id="copySourceEsIdInput" value="">
                            <div id="copySelectedInputs" hidden></div>

                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 bg-light border rounded p-2 mb-3">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <button type="button" class="btn btn-sm btn-outline-primary" id="copySelectAllBtn">Select All Visible</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="copyClearAllBtn">Deselect All Visible</button>
                                    <span class="badge bg-primary" id="copySelectedCount">0 selected</span>
                                </div>
                                <div class="d-flex align-items-center gap-3 flex-wrap">
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" name="skip_duplicates" id="copySkipDuplicates" value="1" checked>
                                        <label class="form-check-label small" for="copySkipDuplicates">Skip duplicates</label>
                                    </div>
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" name="include_passages" id="copyIncludePassages" value="1" checked>
                                        <label class="form-check-label small" for="copyIncludePassages">Include linked passages</label>
                                    </div>
                                </div>
                            </div>

                            <div class="table-responsive border rounded" style="max-height:460px;overflow-y:auto;">
                                <table class="table table-sm table-hover align-middle mb-0" id="copyQuestionsTable">
                                    <thead class="table-light sticky-top">
                                        <tr>
                                            <th style="width:42px;" class="text-center">#</th>
                                            <th style="width:52px;" class="text-center">Copy</th>
                                            <th>Question Preview</th>
                                            <th style="width:95px;" class="text-center">Type</th>
                                            <th style="width:95px;" class="text-center">Answer</th>
                                            <th style="width:120px;" class="text-center">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>

                            <div class="mt-3 d-flex justify-content-end">
                                <button type="submit" class="btn btn-success px-4 fw-semibold" id="copySubmitBtn" disabled>
                                    <i class="fas fa-copy me-1"></i>Copy Selected Questions
                                </button>
                            </div>
                        </form>

                        <div id="copyEmptyState" class="text-muted small py-3">
                            Choose a source exam above to preview and select questions to copy into <strong><?php echo htmlspecialchars($exam_subject['exam_title']); ?></strong>.
                        </div>
                    </div>
                </div>
            </div>
</div>
    </div>
</div>

<!-- Image Preview Modal -->
<div class="modal fade" id="imagePreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Image Preview</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center">
                <img id="previewImage" src="" alt="Preview" style="max-width: 100%; height: auto;">
                <div class="mt-3 text-muted small">
                    Click "Insert Image" to add this picture to your passage.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="confirmInsertImageBtn">
                    <i class="fas fa-check me-1"></i> Insert Image
                </button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    window.activateManagementTab = function(tabId) {
        document.querySelectorAll('#managementTabs .nav-link').forEach(function(link) {
            const selected = link.getAttribute('href') === '#' + tabId;
            link.classList.toggle('active', selected);
            link.setAttribute('aria-selected', selected ? 'true' : 'false');
        });
        document.querySelectorAll('#managementTabsContent .tab-pane').forEach(function(pane) {
            const selected = pane.id === tabId;
            pane.classList.toggle('active', selected);
            pane.style.display = selected ? 'block' : 'none';
        });
        // TinyMCE initializes while this tab is hidden; repaint its editors
        // after showing the form so the editing surface gets its real size.
        window.requestAnimationFrame(function() {
            if (window.tinymce) {
                tinymce.editors.forEach(function(editor) {
                    if (editor.getElement()?.closest('#add')) editor.execCommand('mceRepaint');
                });
            }
        });
    };
    document.querySelectorAll('#managementTabs .nav-link').forEach(function(link) {
        link.addEventListener('click', function(event) {
            event.preventDefault();
            window.activateManagementTab(link.getAttribute('href').slice(1));
        });
    });

    // Shared Robust Base64 Decoding for UTF-8
    const decodeBase64 = (str) => {
        if (!str) return '';
        try {
            const binary = atob(str);
            const bytes = new Uint8Array(binary.length);
            for (let i = 0; i < binary.length; i++) {
                bytes[i] = binary.charCodeAt(i);
            }
            return new TextDecoder('utf-8').decode(bytes);
        } catch (e) {
            try { return decodeURIComponent(escape(atob(str))); } catch (err) {
                try { return atob(str); } catch (f) { return ''; }
            }
        }
    };

    // Helper to set editor content (TinyMCE or CKEditor)
    const setEditorContent = (fieldId, value) => {
        const textarea = document.getElementById(fieldId);
        if (textarea) textarea.value = value;
        
        if (window.tinymce && tinymce.get(fieldId)) {
            tinymce.get(fieldId).setContent(value);
        }
        if (window.ckEditors && window.ckEditors[fieldId]) {
            window.ckEditors[fieldId].setData(value);
        }
        // Legacy window.editor support for passages
        if (fieldId === 'passage_content' && window.editor) {
            window.editor.setData(value);
        }
    };

    // --- Question Management Logic ---
    const questionForm = document.getElementById('questionForm');
    const questionAction = document.getElementById('question_action');
    const formQuestionId = document.getElementById('form_question_id');
    const questionFormTitle = document.getElementById('questionFormTitle');
    const submitQuestionBtn = document.getElementById('submitQuestionBtn');
    const cancelQuestionEdit = document.getElementById('cancelQuestionEdit');
    const questionTypeSelect = document.getElementById('question_type');
    const correctAnswerSelect = document.getElementById('correct_answer');
    const theoryMarksInput = document.getElementById('theory_marks');
    const richFields = ['question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'marking_scheme'];

    // Keep edits detectable if TinyMCE fails to load and the plain textareas
    // are used instead.
    richFields.forEach(id => {
        document.getElementById(id)?.addEventListener('input', () => {
            if (window.questionEditMode) window.questionEditDirtyFields.add(id);
        });
    });

    if (questionForm) {
        questionForm.addEventListener('submit', function() {
            // TinyMCE keeps edited content outside the textarea until save().
            if (window.tinymce) tinymce.triggerSave();
            const payload = {};
            richFields.forEach(id => {
                const editor = window.tinymce && tinymce.get(id);
                const field = document.getElementById(id);
                payload[id] = editor ? editor.getContent() : (field ? field.value : '');
                // TinyMCE normalizes HTML as it serializes it. Keep the exact
                // stored markup for fields the teacher did not edit.
                if (window.questionEditMode &&
                    Object.prototype.hasOwnProperty.call(window.questionEditOriginalFields, id) &&
                    !window.questionEditDirtyFields.has(id)) {
                    payload[id] = window.questionEditOriginalFields[id];
                }
            });
            payload._unchanged_fields = window.questionEditMode
                ? richFields.filter(id => !window.questionEditDirtyFields.has(id) &&
                    Object.prototype.hasOwnProperty.call(window.questionEditOriginalFields, id))
                : [];
            document.getElementById('question_payload').value = btoa(unescape(encodeURIComponent(JSON.stringify(payload))));
        });
    }

    function syncQuestionTypeFields() {
        const isTheory = questionTypeSelect && questionTypeSelect.value === 'theory';
        document.querySelectorAll('.objective-only').forEach(el => el.classList.toggle('d-none', isTheory));
        document.querySelectorAll('.theory-only').forEach(el => el.classList.toggle('d-none', !isTheory));
        if (correctAnswerSelect) correctAnswerSelect.required = !isTheory;
        if (theoryMarksInput) theoryMarksInput.required = isTheory;
    }

    if (questionTypeSelect) {
        if (!['objective', 'theory'].includes(questionTypeSelect.value)) {
            questionTypeSelect.value = 'objective';
        }
        questionTypeSelect.addEventListener('change', syncQuestionTypeFields);
        syncQuestionTypeFields();
    }

    // Use Event Delegation for Edit Question Buttons
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.edit-question');
        if (!btn) return;

        const id = btn.dataset.id;
        const text = decodeBase64(btn.dataset.text);
        const a = decodeBase64(btn.dataset.a);
        const b = decodeBase64(btn.dataset.b);
        const c = decodeBase64(btn.dataset.c);
        const d = decodeBase64(btn.dataset.d);
        const e_val = btn.dataset.e ? decodeBase64(btn.dataset.e) : '';
        const f_val = btn.dataset.f ? decodeBase64(btn.dataset.f) : '';
        const correct = btn.dataset.correct;
        const type = btn.dataset.type || 'objective';
        const marks = btn.dataset.marks || '';
        const scheme = btn.dataset.scheme ? decodeBase64(btn.dataset.scheme) : '';

        // Switch to the Add/Edit tab IMMEDIATELY
        window.activateManagementTab?.('add');

        // Set form to edit mode
        setTimeout(() => {
            window.questionEditMode = false;
            window.questionEditDirtyFields.clear();
            window.questionEditOriginalFields = {
                question_text: text,
                option_a: a,
                option_b: b,
                option_c: c,
                option_d: d,
                option_e: e_val,
                option_f: f_val,
                marking_scheme: scheme
            };
            questionAction.value = 'edit';
            formQuestionId.value = id;
            questionFormTitle.innerHTML = '<i class="fas fa-edit text-primary me-2"></i>Edit Question';
            submitQuestionBtn.innerHTML = '<i class="fas fa-save me-1"></i> Update Question';
            if (cancelQuestionEdit) cancelQuestionEdit.classList.remove('d-none');

            // Populate fields
            setEditorContent('question_text', text);
            setEditorContent('option_a', a);
            setEditorContent('option_b', b);
            setEditorContent('option_c', c);
            setEditorContent('option_d', d);
            setEditorContent('option_e', e_val);
            setEditorContent('option_f', f_val);
            setEditorContent('marking_scheme', scheme);

            if (questionTypeSelect) questionTypeSelect.value = type;
            if (theoryMarksInput) theoryMarksInput.value = marks;
            if (correctAnswerSelect) correctAnswerSelect.value = correct || '';
            syncQuestionTypeFields();
            window.questionEditMode = true;

            const formCard = document.getElementById('questionFormCard');
            if (formCard) formCard.scrollIntoView({ behavior: 'smooth' });
        }, 50);
    });

    if (cancelQuestionEdit) {
        cancelQuestionEdit.addEventListener('click', function() {
            window.questionEditMode = false;
            window.questionEditDirtyFields.clear();
            window.questionEditOriginalFields = {};
            questionAction.value = 'add';
            formQuestionId.value = '';
            questionFormTitle.innerHTML = '<i class="fas fa-plus-circle text-primary me-2"></i>Add New Question';
            submitQuestionBtn.innerHTML = '<i class="fas fa-plus me-1"></i> Add Question';
            this.classList.add('d-none');
            questionForm.reset();
            ['question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'marking_scheme'].forEach(id => setEditorContent(id, ''));
            if (questionTypeSelect) questionTypeSelect.value = 'objective';
            syncQuestionTypeFields();
        });
    }

    // --- Passage Management Logic ---
    document.addEventListener('click', function(e) {
        const btn = e.target.closest('.edit-passage');
        if (!btn) return;

        const id = btn.dataset.id;
        const title = btn.dataset.title;
        const content = decodeBase64(btn.dataset.content);
        const start = btn.dataset.start;
        const end = btn.dataset.end;

        document.getElementById('passage_id').value = id;
        document.getElementById('passage_title').value = title;
        setEditorContent('passage_content', content);
        document.getElementById('start_question').value = start;
        document.getElementById('end_question').value = end;

        document.querySelector('#passage_id').closest('form').scrollIntoView({ behavior: 'smooth' });
    });

    const cancelPassageBtn = document.getElementById('cancel_edit');
    if (cancelPassageBtn) {
        cancelPassageBtn.addEventListener('click', function() {
            document.getElementById('passage_id').value = '';
            document.getElementById('passage_title').value = '';
            setEditorContent('passage_content', '');
            document.getElementById('start_question').value = '1';
            document.getElementById('end_question').value = '1';
        });
    }

    // --- AJAX Passage Saving ---
    const passageForm = document.querySelector('form.needs-validation');
    if (passageForm) {
        passageForm.addEventListener('submit', function(e) {
            const actionInput = this.querySelector('input[name="action"]');
            if (actionInput && actionInput.value === 'save_passage') {
                e.preventDefault();
                
                // Final sync for editors
                if (window.tinymce && tinymce.get('passage_content')) tinymce.get('passage_content').save();
                
                const formData = new FormData(this);
                formData.append('exam_subject_id', <?php echo $exam_subject['exam_subject_id'] ?? 0; ?>);
                
                const submitBtn = this.querySelector('button[type="submit"]');
                const originalText = submitBtn.innerHTML;
                submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Saving...';
                submitBtn.disabled = true;
                
                fetch('../fix_passage_save.php', { method: 'POST', body: formData })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        alert(data.message);
                        cancelPassageBtn.click();
                        if (data.passages) updatePassagesList(data.passages);
                    } else {
                        alert('Error: ' + data.error);
                    }
                })
                .catch(err => alert('Error saving passage: ' + err.message))
                .finally(() => {
                    submitBtn.innerHTML = originalText;
                    submitBtn.disabled = false;
                });
            }
        });
    }

    window.updatePassagesList = function(passages) {
        const tbody = document.querySelector('#passagesTable tbody');
        if (!tbody) return;
        tbody.innerHTML = '';
        passages.forEach(p => {
            const row = document.createElement('tr');
            row.innerHTML = `
                <td>${p.passage_title || 'Untitled'}</td>
                <td>Q${p.start_question_number} - Q${p.end_question_number}</td>
                <td>${p.passage_content.replace(/<[^>]+>/g, '').substring(0, 100)}...</td>
                <td>
                    <button type="button" class="btn btn-sm btn-outline-primary edit-passage" 
                            data-id="${p.id}" data-title="${p.passage_title || ''}"
                            data-content="${btoa(p.passage_content)}"
                            data-start="${p.start_question_number}" data-end="${p.end_question_number}">
                        <i class="fas fa-edit"></i> Edit
                    </button>
                    <form method="POST" class="d-inline" data-confirm="Remove this passage?">
                        <input type="hidden" name="action" value="delete_passage">
                        <input type="hidden" name="passage_id" value="${p.id}">
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                    </form>
                </td>
            `;
            tbody.appendChild(row);
        });
    };
});
</script>

<script>
(() => {
    const copyTab = document.getElementById('copy-tab');
    const sourceSelect = document.getElementById('copySourceSelect');
    const includeOther = document.getElementById('copyIncludeOtherClasses');
    const typeFilter = document.getElementById('copyTypeFilter');
    const form = document.getElementById('copyQuestionsForm');
    const sourceEsInput = document.getElementById('copySourceEsIdInput');
    const tbody = document.querySelector('#copyQuestionsTable tbody');
    const emptyState = document.getElementById('copyEmptyState');
    const selectedBadge = document.getElementById('copySelectedCount');
    const submitBtn = document.getElementById('copySubmitBtn');
    const selectAllBtn = document.getElementById('copySelectAllBtn');
    const clearAllBtn = document.getElementById('copyClearAllBtn');
    const scopeNotice = document.getElementById('copyScopeNotice');
    if (!sourceSelect || !form) return;

    let loadedSources = false;
    let currentQuestions = [];
    let selectedIds = new Set();
    let sourceRequest = 0;
    let listRequest = 0;
    const baseUrl = window.location.pathname + '?' + new URLSearchParams({
        exam_id: <?php echo json_encode((string)$exam_id); ?>,
        class_id: <?php echo json_encode((string)$class_id); ?>,
        subject_id: <?php echo json_encode((string)$subject_id); ?>,
        entrance: <?php echo json_encode($entrance_editor ? '1' : '0'); ?>
    }).toString();

    function esc(s) {
        const d = document.createElement('div');
        d.textContent = s ?? '';
        return d.innerHTML;
    }

    function updateCount() {
        const checked = selectedIds.size;
        selectedBadge.textContent = checked + ' selected';
        submitBtn.disabled = checked === 0;
        const inputs = document.getElementById('copySelectedInputs');
        inputs.replaceChildren();
        selectedIds.forEach(id => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'question_ids[]';
            input.value = id;
            inputs.appendChild(input);
        });
    }

    async function fetchSources(allowFallback = true) {
        const request = ++listRequest;
        ++sourceRequest;
        currentQuestions = [];
        selectedIds.clear();
        updateCount();
        sourceSelect.innerHTML = '<option value="">Loading available exams…</option>';
        form.style.display = 'none';
        typeFilter.disabled = true;
        scopeNotice.hidden = true;
        emptyState.style.display = 'block';
        emptyState.innerHTML = 'Choose a source exam above to preview and select questions.';
        try {
            const url = baseUrl + '&copy_action=list_sources&include_other_classes=' + (includeOther.checked ? '1' : '0');
            const resp = await fetch(url, { credentials: 'same-origin' });
            if (!resp.ok) throw new Error('Server returned HTTP ' + resp.status);
            const data = await resp.json();
            if (request !== listRequest) return;
            if (data.ok === false) throw new Error(data.error || 'Could not load source exams');
            let list = data.sources || [];
            if (!list.length && !includeOther.checked && allowFallback) {
                const expandedResponse = await fetch(baseUrl + '&copy_action=list_sources&include_other_classes=1', { credentials: 'same-origin' });
                if (!expandedResponse.ok) throw new Error('Server returned HTTP ' + expandedResponse.status);
                const expandedData = await expandedResponse.json();
                if (request !== listRequest) return;
                list = expandedData.sources || [];
                if (list.length) {
                    includeOther.checked = true;
                    scopeNotice.textContent = 'No other source exams were found in this class. Showing the same subject from other classes.';
                    scopeNotice.hidden = false;
                }
            }
            if (!list.length) {
                sourceSelect.innerHTML = '<option value="">No other exams found with questions for this subject</option>';
                scopeNotice.textContent = 'No other question banks were found for this subject in the available classes.';
                scopeNotice.hidden = false;
                loadedSources = true;
                return;
            }
            let opts = '<option value="">— Select source exam —</option>';
            list.forEach((s) => {
                const count = Number(s.total_questions);
                const label = [s.exam_title, s.academic_session, s.class_name, count + (count === 1 ? ' question' : ' questions')].filter(Boolean).join(' · ');
                opts += '<option value="' + s.exam_subject_id + '">' + esc(label) + '</option>';
            });
            sourceSelect.innerHTML = opts;
            loadedSources = true;
        } catch (err) {
            if (request !== listRequest) return;
            sourceSelect.innerHTML = '<option value="">Failed to load source exams</option>';
        }
    }

    function renderRows() {
        const filter = typeFilter.value;
        const skipDups = document.getElementById('copySkipDuplicates').checked;
        tbody.innerHTML = '';
        let visible = 0;
        currentQuestions.forEach((q) => {
            if (filter !== 'all' && q.type !== filter) return;
            visible++;
            const tr = document.createElement('tr');
            tr.dataset.qtype = q.type;
            if (q.is_duplicate) tr.classList.add('table-warning');
            const ans = q.type === 'theory' ? (q.theory_marks !== null ? q.theory_marks + ' mks' : 'Theory') : (q.correct_answer || '-');
            const passageTag = q.passage_title ? ' <span class="badge bg-info text-dark ms-1">' + esc(q.passage_title) + '</span>' : '';
            const statusBadge = q.is_duplicate
                ? '<span class="badge bg-warning text-dark">Already exists</span>'
                : '<span class="badge bg-success-subtle text-success border border-success-subtle">New</span>';
            const shouldCheck = selectedIds.has(String(q.id));
            tr.innerHTML =
                '<td class="text-center small text-muted">' + q.number + '</td>' +
                '<td class="text-center"><input type="checkbox" class="form-check-input copy-q-chk" value="' + q.id + '" ' + (shouldCheck ? 'checked' : '') + '></td>' +
                '<td class="small">' + esc(q.preview) + passageTag + '</td>' +
                '<td class="text-center"><span class="badge ' + (q.type === 'theory' ? 'bg-secondary' : 'bg-primary-subtle text-primary') + '">' + esc(q.type) + '</span></td>' +
                '<td class="text-center small fw-semibold">' + esc(ans) + '</td>' +
                '<td class="text-center">' + statusBadge + '</td>';
            tbody.appendChild(tr);
        });
        tbody.querySelectorAll('input.copy-q-chk').forEach(chk => chk.addEventListener('change', () => {
            if (chk.checked) selectedIds.add(chk.value);
            else selectedIds.delete(chk.value);
            updateCount();
        }));
        if (visible === 0) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">No questions match this filter.</td></tr>';
        }
        updateCount();
    }

    async function loadSource(sourceEsId) {
        const request = ++sourceRequest;
        currentQuestions = [];
        selectedIds.clear();
        updateCount();
        if (!sourceEsId) {
            form.style.display = 'none';
            typeFilter.disabled = true;
            emptyState.style.display = 'block';
            return;
        }
        emptyState.style.display = 'block';
        emptyState.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Loading questions…';
        form.style.display = 'none';
        try {
            const resp = await fetch(baseUrl + '&copy_action=load_source&source_es_id=' + encodeURIComponent(sourceEsId), { credentials: 'same-origin' });
            const data = await resp.json();
            if (request !== sourceRequest) return;
            if (!data.ok) throw new Error(data.error || 'Could not load source exam');
            currentQuestions = data.questions || [];
            selectedIds = new Set(currentQuestions.filter(q => !q.is_duplicate).map(q => String(q.id)));
            sourceEsInput.value = sourceEsId;
            typeFilter.value = 'all';
            typeFilter.disabled = false;
            emptyState.style.display = 'none';
            form.style.display = 'block';
            renderRows();
        } catch (err) {
            if (request !== sourceRequest) return;
            emptyState.innerHTML = '<div class="alert alert-danger mb-0 small">' + esc(err.message) + '</div>';
        }
    }

    if (copyTab) {
        copyTab.addEventListener('click', () => { if (!loadedSources) fetchSources(); });
    }
    includeOther.addEventListener('change', () => { loadedSources = false; fetchSources(false); });
    sourceSelect.addEventListener('change', () => loadSource(sourceSelect.value));
    typeFilter.addEventListener('change', renderRows);
    document.getElementById('copySkipDuplicates').addEventListener('change', () => {
        const skip = document.getElementById('copySkipDuplicates').checked;
        if (skip) {
            currentQuestions.filter(q => q.is_duplicate).forEach(q => selectedIds.delete(String(q.id)));
        }
        renderRows();
    });
    selectAllBtn.addEventListener('click', () => {
        const skip = document.getElementById('copySkipDuplicates').checked;
        const filter = typeFilter.value;
        currentQuestions.filter(q => (filter === 'all' || q.type === filter) && !(skip && q.is_duplicate))
            .forEach(q => selectedIds.add(String(q.id)));
        renderRows();
    });
    clearAllBtn.addEventListener('click', () => {
        const filter = typeFilter.value;
        currentQuestions.filter(q => filter === 'all' || q.type === filter)
            .forEach(q => selectedIds.delete(String(q.id)));
        renderRows();
    });

    form.addEventListener('submit', (e) => {
        if (selectedIds.size === 0) {
            e.preventDefault();
            alert('Please select at least one question to copy.');
        }
    });

    if (<?php echo json_encode($active_tab === 'copy'); ?>) {
        fetchSources();
    }
})();
</script>
<?php include '../includes/footer.php'; ?>
