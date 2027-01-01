<?php
require_once '../config/database.php';
require_once '../config/session.php'; // Added this to ensure session functions are available
require_once '../includes/exam_schedule.php';
require_once '../includes/group_exams.php';
require_once '../includes/exam_tools.php';

$public_exam_access = isPublicExamSession();
if ((!$public_exam_access && !isLoggedIn()) || getUserRole() !== 'student') {
    header('Location: ../login.php');
    exit();
}

// Prevent browser caching to handle back button after submission
header("Cache-Control: no-cache, no-store, must-revalidate"); // HTTP 1.1.
header("Pragma: no-cache"); // HTTP 1.0.
header("Expires: 0"); // Proxies.

// Session-level block to prevent back button immediately after submission
$exam_subject_id = isset($_GET['exam_subject_id']) ? (int)$_GET['exam_subject_id'] : 0;
if ($exam_subject_id && isset($_SESSION['submitted_exam_id']) && $_SESSION['submitted_exam_id'] == $exam_subject_id) {
    header("Location: exam_completion.php?attempt_id=" . ($_SESSION['last_attempt_id'] ?? 0));
    exit();
}

// Simple cache for exam data
static $exam_cache = [];
static $exam_cache_time = [];
static $cache_expiry = 300; // 5 minutes

$error = '';
$exam_subject = null;
$questions = [];
$answers = [];
$current_question_index = isset($_GET['q']) ? (int)$_GET['q'] : 0;
$time_limit = 60; // This will be updated with the actual time limit from exam_subject
$time_remaining = 0;
$comprehension_passages = []; // Changed to array to store multiple passages
$current_passage = null; // Store the current passage for this question

// Function to sanitize HTML content while allowing safe tags like images
function sanitizeHtml($text) {
    // Preserve MathML structure so equations, fractions, roots, and matrices remain readable.
    $allowed_tags = '<p><br><strong><em><b><i><u><img><span><div><ul><ol><li><h1><h2><h3><h4><h5><h6><math><mrow><mi><mn><mo><mtext><ms><mspace><mfrac><msqrt><mroot><msup><msub><msubsup><munderover><munder><mover><mmultiscripts><mtable><mtr><mtd><mfenced><menclose><mstyle><mpadded><mphantom><merror><annotation><semantics><maction><maligngroup><malignmark><mprescripts><none><svg><g><rect><ellipse><circle><line><polygon><polyline><path><text><tspan>';
    $text = strip_tags($text, $allowed_tags);
    
    // Additional security: Remove any javascript or on* attributes
    $text = preg_replace('/(<[^>]+) on[a-zA-Z]*="[^"]*"/i', '$1', $text);
    $text = preg_replace("/(<[^>]+) on[a-zA-Z]*='[^']*'/i", '$1', $text);
    
    return $text;
}

// Function to ensure proper UTF-8 encoding for exam content
function ensureUtf8Encoding($content) {
    // If content is already UTF-8, return as is
    if (mb_check_encoding($content, 'UTF-8')) {
        return $content;
    }
    
    // Try to convert from common encodings
    $encodings = ['Windows-1252', 'ISO-8859-1'];
    foreach ($encodings as $encoding) {
        if (mb_check_encoding($content, $encoding)) {
            return mb_convert_encoding($content, 'UTF-8', $encoding);
        }
    }
    
    // Fallback
    return mb_convert_encoding($content, 'UTF-8', 'auto');
}

// Function to fully decode HTML entities (multiple levels if needed)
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

// Function to aggressively clean options for display
function cleanOptionDisplay($text) {
    $text = fullyDecodeHtml($text);
    $text = ensureUtf8Encoding($text);
    // Option labels are rendered separately as styled A/B/C badges below.
    $text = preg_replace('/^\s*\*{0,2}[A-F]\.\*{0,2}\s*/iu', '', $text);
    // Support simple bold notation sometimes included when options are pasted in.
    $text = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $text);
    $text = sanitizeHtml($text);
    // Aggressive Unicode-aware trim and whitespace collapse
    $text = preg_replace('/[\r\n\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    $text = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $text);
    return $text;
}

try {
    $mysqli = getDBConnection();
    // Get current user ID and store in a variable to avoid pass by reference error
    $current_user_id = getUserId();
    
    // Get user details for sidebar
    $stmt = $mysqli->prepare("SELECT full_name, passport, class_id FROM users WHERE id = ? AND role = 'student'");
    $stmt->bind_param("i", $current_user_id);
    $stmt->execute();
    $current_user = $stmt->get_result()->fetch_assoc();
    $student_class_id = (int)($current_user['class_id'] ?? 0);

    // Validate exam_subject_id
    $exam_subject_id = isset($_GET['exam_subject_id']) ? (int)$_GET['exam_subject_id'] : 0;
    if (!$exam_subject_id) {
        header('Location: ' . ($public_exam_access ? 'public_exams.php' : 'dashboard.php?tab=available'));
        exit();
    }

    if (groupExamIsSubjectGrouped($mysqli, $exam_subject_id)) {
        http_response_code(403);
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Group Exam Required</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5"><div class="card mx-auto shadow-sm" style="max-width:560px"><div class="card-body p-4"><h1 class="h4 mb-3">Grouped Exam Subject</h1><div class="alert alert-warning mb-4">This subject belongs to a group exam and cannot be taken individually. Please open it from your Student Dashboard under <strong>Group Exams</strong>.</div><a class="btn btn-primary" href="dashboard.php?tab=available">Go to Available Exams</a></div></div></main></body></html>';
        exit();
    }
    
    // Create cache key
    $cache_key = "exam_data_{$exam_subject_id}_" . ($public_exam_access ? ($_SESSION['subject_code'] ?? '') : 'dashboard');
    $current_time = time();
    
    // Check cache first
    if (isset($exam_cache[$cache_key]) && 
        isset($exam_cache_time[$cache_key]) && 
        ($current_time - $exam_cache_time[$cache_key]) < $cache_expiry) {
        
        // Use cached data
        $cached_data = $exam_cache[$cache_key];
        $exam_subject = $cached_data['exam_subject'];
        $comprehension_passages = $cached_data['comprehension_passages'];
        
    } else {
        // Verify exam subject exists and user has access through subject code
        $resit_table_check = $mysqli->query("SHOW TABLES LIKE 'resit_requests'");
        $has_resit_table = $resit_table_check && $resit_table_check->num_rows > 0;
        $resit_column_check = $mysqli->query("SHOW COLUMNS FROM exam_subjects LIKE 'resit_request_id'");
        $resit_schema_available = $has_resit_table && $resit_column_check && $resit_column_check->num_rows > 0;
        $legacy_resit_clause = '';
        if ($resit_schema_available) {
            $legacy_resit_check = $mysqli->query("SHOW COLUMNS FROM resit_requests LIKE 'legacy_resit_exam_subject_id'");
            if ($legacy_resit_check && $legacy_resit_check->num_rows > 0) {
                $legacy_resit_clause = ' OR group_check.legacy_resit_exam_subject_id=es.id';
            }
        }
        $resit_request_select = $resit_schema_available ? 'es.resit_request_id' : 'NULL';
        $regular_exam_filter = "es.class_id = {$student_class_id} AND e.is_published = 1 AND es.is_published = 1";
        if (!$public_exam_access) {
            $safeStudentId = (int)$current_user_id;
            $regular_exam_filter = "(({$regular_exam_filter} AND NOT EXISTS (SELECT 1 FROM entrance_exams x WHERE x.exam_subject_id=es.id)) OR (e.is_published=1 AND es.is_published=1 AND EXISTS (SELECT 1 FROM entrance_applications ea JOIN entrance_exams root_ee ON root_ee.id=ea.entrance_exam_id JOIN exam_subjects root_es ON root_es.id=root_ee.exam_subject_id JOIN exam_subjects target_es ON target_es.exam_id=root_es.exam_id JOIN entrance_exams target_ee ON target_ee.exam_subject_id=target_es.id WHERE ea.user_id={$safeStudentId} AND ea.status IN ('pending','admitted') AND target_ee.exam_subject_id=es.id)))";
        }
        if ($public_exam_access) {
            $regular_exam_filter .= " AND s.subject_code = ?";
        }
        $student_access_filter = $resit_schema_available ? "
                              AND (
                                  (es.resit_request_id IS NULL AND NOT EXISTS (SELECT 1 FROM resit_requests group_check WHERE group_check.resit_exam_subject_id=es.id{$legacy_resit_clause}) AND {$regular_exam_filter})
                                  OR (
                                      EXISTS (
                                          SELECT 1 FROM resit_requests rr
                                          WHERE rr.resit_exam_subject_id = es.id
                                            AND rr.student_id = ?
                                            AND rr.status = 'approved'
                                      )
                                  )
                              )" : "AND {$regular_exam_filter}";
        $stmt = $mysqli->prepare("SELECT es.id as exam_subject_id, es.exam_id, es.subject_id, es.class_id, {$resit_request_select} as resit_request_id, es.time_limit, es.show_calculator, es.created_at,
                              e.title as exam_title, es.availability_start, es.availability_end, c.name as class_name, s.name as subject_name
                              FROM exam_subjects es
                              JOIN exams e ON es.exam_id = e.id
                              JOIN classes c ON es.class_id = c.id
                              JOIN subjects s ON es.subject_id = s.id
                              WHERE es.id = ? {$student_access_filter}");
        if ($public_exam_access && $resit_schema_available) {
            $stmt->bind_param("isi", $exam_subject_id, $_SESSION['subject_code'], $current_user_id);
        } elseif ($public_exam_access) {
            $stmt->bind_param("is", $exam_subject_id, $_SESSION['subject_code']);
        } elseif ($resit_schema_available) {
            $stmt->bind_param("ii", $exam_subject_id, $current_user_id);
        } else {
            $stmt->bind_param("i", $exam_subject_id);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        $exam_subject = $result->fetch_assoc();
        
        if (!$exam_subject) {
            header('Location: ' . ($public_exam_access ? 'public_exams.php' : 'dashboard.php?tab=available'));
            exit();
        }

        if ($resit_schema_available && !empty($exam_subject['resit_request_id'])) {
            $stmt = $mysqli->prepare("SELECT id FROM resit_requests
                                      WHERE resit_exam_subject_id = ? AND student_id = ? AND status = 'approved'
                                      LIMIT 1");
            $stmt->bind_param('ii', $exam_subject_id, $current_user_id);
            $stmt->execute();
            if (!$stmt->get_result()->fetch_assoc()) {
                header('Location: ' . ($public_exam_access ? 'public_exams.php' : 'dashboard.php?tab=available'));
                exit();
            }
            $stmt->close();
        }
        
        // Get all comprehension passages for this exam subject
        // Get all comprehension passages for this exam subject
        $stmt = $mysqli->prepare("SELECT id, passage_title, passage_content, start_question_number, end_question_number FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number");
        $stmt->bind_param("i", $exam_subject_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $comprehension_passages[] = $row;
        }
        
        // Cache the data
        $exam_cache[$cache_key] = [
            'exam_subject' => $exam_subject,
            'comprehension_passages' => $comprehension_passages
        ];
        $exam_cache_time[$cache_key] = $current_time;
    }

    // Get time limit
    $time_limit = $exam_subject['time_limit'];
    $interview_exam_id = 0;
    $interviewStmt = $mysqli->prepare("SELECT id FROM entrance_exams WHERE exam_subject_id=? AND candidate_type='teacher' LIMIT 1");
    $interviewStmt->bind_param('i', $exam_subject_id); $interviewStmt->execute();
    $interview_exam_id = (int)($interviewStmt->get_result()->fetch_assoc()['id'] ?? 0); $interviewStmt->close();

    // Load the complete interview as one exam, even if older question records
    // were saved under a different subject section inside that exam.
    $question_count_stmt = $interview_exam_id
        ? $mysqli->prepare("SELECT COUNT(DISTINCT q.id) AS question_count FROM questions q JOIN exam_subjects qes ON qes.id=q.exam_subject_id JOIN entrance_exams qee ON qee.exam_subject_id=qes.id WHERE qes.exam_id=? AND qee.candidate_type='teacher'")
        : $mysqli->prepare("SELECT COUNT(*) AS question_count FROM questions WHERE exam_subject_id = ?");
    $question_scope_id = $interview_exam_id ? (int)$exam_subject['exam_id'] : $exam_subject_id;
    $question_count_stmt->bind_param("i", $question_scope_id);
    $question_count_stmt->execute();
    $linked_question_count = (int)$question_count_stmt->get_result()->fetch_assoc()['question_count'];
    $question_count_stmt->close();
    if ($linked_question_count === 0) {
        http_response_code(409);
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Exam not ready</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5"><div class="card mx-auto" style="max-width:620px"><div class="card-body p-4"><h1 class="h4">' . htmlspecialchars($exam_subject['exam_title']) . '</h1><div class="alert alert-warning mt-3">This published exam section has no questions linked to it yet. Please contact the exam administrator.</div><a class="btn btn-primary" href="' . ($public_exam_access ? 'public_exams.php' : 'dashboard.php?tab=available') . '">Back to available exams</a></div></div></main></body></html>';
        exit();
    }

    // --- GET ATTEMPT LOGIC ---
    // Earlier logout handling incorrectly set submitted_at without calculating a score.
    // Restore those interrupted attempts so students can resume them; elapsed time
    // is still enforced below from the original started_at value.
    $stmt = $mysqli->prepare("UPDATE exam_attempts SET submitted_at=NULL, score_released_at=NULL
                              WHERE student_id=? AND exam_subject_id=?
                                AND submitted_at IS NOT NULL AND score IS NULL");
    $stmt->bind_param("ii", $current_user_id, $exam_subject_id);
    $stmt->execute();
    $stmt->close();

    // Check for a genuinely submitted attempt.
    $stmt = $mysqli->prepare("SELECT id, student_id, exam_id, exam_subject_id, started_at, submitted_at, score, total_questions FROM exam_attempts 
                          WHERE student_id = ? AND exam_subject_id = ? AND submitted_at IS NOT NULL");
    $stmt->bind_param("ii", $current_user_id, $exam_subject_id);
    $stmt->execute();
    $submitted_attempt = $stmt->get_result()->fetch_assoc();
    
    if ($submitted_attempt) {
        $stmt = $mysqli->prepare("SELECT id FROM exam_republish_log WHERE student_id = ? AND exam_subject_id = ? AND revoked_at IS NULL ORDER BY republished_at DESC LIMIT 1");
        $stmt->bind_param("ii", $current_user_id, $exam_subject_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) {
            header("Location: exam_completion.php?attempt_id=" . $submitted_attempt['id']);
            exit();
        }
    }

    // Check for active attempt
    $stmt = $mysqli->prepare("SELECT id, student_id, exam_id, exam_subject_id, started_at, submitted_at, score, total_questions FROM exam_attempts 
                          WHERE student_id = ? AND exam_subject_id = ? AND submitted_at IS NULL");
    $stmt->bind_param("ii", $current_user_id, $exam_subject_id);
    $stmt->execute();
    $attempt = $stmt->get_result()->fetch_assoc();

    // Repair an active attempt created by the old zero-question path. Once its
    // interview questions are linked, restart its clock and question total so
    // the candidate can continue with the now-valid exam.
    if ($attempt && (int)$attempt['total_questions'] === 0 && $linked_question_count > 0) {
        $stmt = $mysqli->prepare("UPDATE exam_attempts SET total_questions=?,started_at=NOW(),submitted_at=NULL,score=NULL,score_released_at=NULL WHERE id=? AND submitted_at IS NULL");
        $stmt->bind_param('ii', $linked_question_count, $attempt['id']);
        $stmt->execute();
        $stmt->close();
        $attempt['total_questions'] = $linked_question_count;
        $attempt['started_at'] = date('Y-m-d H:i:s');
    }

    $schedule_state = examScheduleState($exam_subject['availability_start'] ?? null, $exam_subject['availability_end'] ?? null);
    if ($schedule_state === 'upcoming' || (!$attempt && $schedule_state !== 'open')) {
        http_response_code(403);
        if ($schedule_state === 'upcoming') {
            $schedule_message = 'This exam is not open yet. It opens on ' . formatExamSchedule($exam_subject['availability_start']) . ' WAT.';
        } else {
            $schedule_message = 'The scheduled time for this exam has ended. Please contact your administrator if you need assistance.';
        }
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Exam unavailable</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light"><main class="container py-5"><div class="card mx-auto" style="max-width:620px"><div class="card-body p-4"><h1 class="h4">' . htmlspecialchars($exam_subject['exam_title']) . '</h1><div class="alert alert-warning mt-3 mb-4">' . htmlspecialchars($schedule_message) . '</div><a class="btn btn-primary" href="' . ($public_exam_access ? 'public_exams.php' : 'dashboard.php?tab=available') . '">Back to available exams</a></div></div></main></body></html>';
        exit();
    }
    
    if (!$attempt) {
        $stmt = $mysqli->prepare($interview_exam_id
            ? "SELECT COUNT(DISTINCT q.id) as count FROM questions q JOIN exam_subjects qes ON qes.id=q.exam_subject_id JOIN entrance_exams qee ON qee.exam_subject_id=qes.id WHERE qes.exam_id=? AND qee.candidate_type='teacher'"
            : "SELECT COUNT(*) as count FROM questions WHERE exam_subject_id = ?");
        $stmt->bind_param("i", $question_scope_id);
        $stmt->execute();
        $question_count = $stmt->get_result()->fetch_assoc()['count'];
        
        $stmt = $mysqli->prepare("INSERT INTO exam_attempts (student_id, exam_id, exam_subject_id, total_questions, started_at) VALUES (?, ?, ?, ?, NOW())");
        $stmt->bind_param("iiii", $current_user_id, $exam_subject['exam_id'], $exam_subject_id, $question_count);
        $stmt->execute();
        
        $attempt_id = $mysqli->insert_id;
        $stmt = $mysqli->prepare("SELECT id, student_id, exam_id, exam_subject_id, started_at, submitted_at, score, total_questions FROM exam_attempts WHERE id = ?");
        $stmt->bind_param("i", $attempt_id);
        $stmt->execute();
        $attempt = $stmt->get_result()->fetch_assoc();
    } else if ($attempt['started_at'] == null || $attempt['started_at'] == '0000-00-00 00:00:00') {
        $mysqli->query("UPDATE exam_attempts SET started_at = NOW() WHERE id = " . $attempt['id']);
        $attempt['started_at'] = date('Y-m-d H:i:s');
    }

    // --- GET QUESTIONS AND RANDOMIZE ---
    $all_questions = [];
    // Order by order_position to ensure original_number matches the teacher's intended sequence
    $stmt = $mysqli->prepare($interview_exam_id
        ? "SELECT DISTINCT q.id, q.exam_subject_id, q.question_text, q.question_type, q.option_a, q.option_b, q.option_c, q.option_d, q.option_e, q.option_f, q.correct_answer, q.theory_marks, q.marking_scheme, q.created_by, q.created_at, q.order_position FROM questions q JOIN exam_subjects qes ON qes.id=q.exam_subject_id JOIN entrance_exams qee ON qee.exam_subject_id=qes.id WHERE qes.exam_id=? AND qee.candidate_type='teacher' ORDER BY q.order_position ASC, q.id ASC"
        : "SELECT id, exam_subject_id, question_text, question_type, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, theory_marks, marking_scheme, created_by, created_at, order_position FROM questions WHERE exam_subject_id = ? ORDER BY order_position ASC, id ASC");
    $stmt->bind_param("i", $question_scope_id);
    $stmt->execute();
    $res = $stmt->get_result();
    $original_question_number = 1;
    while ($row = $res->fetch_assoc()) {
        // Passage ranges use the question numbers teachers see (starting at 1).
        // order_position is already stored as a 1-based value for new questions,
        // so adding one here shifted every passage range and hid the first question.
        $row['original_number'] = $original_question_number++;
        $all_questions[] = $row;
    }

    // Shuffle question blocks per attempt. Questions attached to the same
    // comprehension passage stay together and retain their authored order.
    mt_srand((int)$attempt['id']);
    $question_units = [];
    foreach ($all_questions as $question) {
        $unit_key = null;
        foreach ($comprehension_passages as $passage) {
            if ((int)$question['original_number'] >= (int)$passage['start_question_number'] &&
                (int)$question['original_number'] <= (int)$passage['end_question_number']) {
                $unit_key = 'passage_' . (int)$passage['id'];
                break;
            }
        }
        if ($unit_key === null) $unit_key = 'question_' . (int)$question['id'];
        if (!isset($question_units[$unit_key])) $question_units[$unit_key] = [];
        $question_units[$unit_key][] = $question;
    }
    $question_units = array_values($question_units);
    for ($i = count($question_units) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$question_units[$i], $question_units[$j]] = [$question_units[$j], $question_units[$i]];
    }
    $questions = [];
    foreach ($question_units as $unit) foreach ($unit as $question) $questions[] = $question;

    // --- GET ANSWERS ---
    $stmt = $mysqli->prepare("SELECT question_id, selected_answer, answer_text FROM student_answers WHERE attempt_id = ?");
    $stmt->bind_param("i", $attempt['id']);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $answers[$row['question_id']] = ($row['answer_text'] !== null && $row['answer_text'] !== '') ? $row['answer_text'] : $row['selected_answer'];
    }

    // Calculate time remaining
    $stmt = $mysqli->prepare("SELECT TIMESTAMPDIFF(SECOND, started_at, NOW()) as elapsed FROM exam_attempts WHERE id = ?");
    $stmt->bind_param("i", $attempt['id']);
    $stmt->execute();
    $elapsed = $stmt->get_result()->fetch_assoc()['elapsed'];
    $time_remaining = max(0, ($time_limit * 60) - (int)$elapsed);
    if (!empty($exam_subject['availability_end'])) {
        $schedule_end = examScheduleDateTime($exam_subject['availability_end']);
        if ($schedule_end) {
            $schedule_seconds_remaining = max(0, $schedule_end->getTimestamp() - examScheduleNow()->getTimestamp());
            $time_remaining = min($time_remaining, $schedule_seconds_remaining);
        }
    }

    // Passage detection
    if (!empty($comprehension_passages) && isset($questions[$current_question_index])) {
        $orig_num = $questions[$current_question_index]['original_number'];
        foreach ($comprehension_passages as $passage) {
            if ($orig_num >= $passage['start_question_number'] && $orig_num <= $passage['end_question_number']) {
                $current_passage = $passage;
                break;
            }
        }
    }
    
    // Check if time is up
    if ($time_remaining <= 0 && empty($_POST['submit_exam'])) {
        // Auto-submit exam if time is up
        // Calculate score
        $objective_score = 0;
        $total_answered = 0;
        
        // Prepare batch update statement for better performance
        $update_correct_stmt = $mysqli->prepare("UPDATE student_answers SET is_correct = 1 WHERE attempt_id = ? AND question_id = ?");
        $update_incorrect_stmt = $mysqli->prepare("UPDATE student_answers SET is_correct = 0 WHERE attempt_id = ? AND question_id = ?");
        
        foreach ($questions as $question) {
            if (isset($answers[$question['id']])) {
                $total_answered++;
                if (($question['question_type'] ?? 'objective') === 'theory') {
                    continue;
                }
                if ($answers[$question['id']] == $question['correct_answer']) {
                    // Update is_correct field in student_answers table
                    $update_correct_stmt->bind_param("ii", $attempt['id'], $question['id']);
                    $update_correct_stmt->execute();
                    $objective_score += 1;
                } else {
                    // Update is_correct field to 0 for incorrect answers
                    $update_incorrect_stmt->bind_param("ii", $attempt['id'], $question['id']);
                    $update_incorrect_stmt->execute();
                }
            }
        }
        
        // Close prepared statements
        $update_correct_stmt->close();
        $update_incorrect_stmt->close();
        
        // Get marks per question for this class with caching
        $marks_cache_key = "marks_{$exam_subject_id}";
        
        if (isset($exam_cache[$marks_cache_key]) && 
            isset($exam_cache_time[$marks_cache_key]) && 
            ($current_time - $exam_cache_time[$marks_cache_key]) < $cache_expiry) {
            
            // Use cached marks
            $marks_per_question = $exam_cache[$marks_cache_key];
            
        } else {
            $marks_per_question = 1.00; // Default value
            $stmt = $mysqli->prepare("SELECT COALESCE((SELECT ee.marks_per_question FROM entrance_exams ee WHERE ee.exam_subject_id = ? LIMIT 1), c.marks_per_question) AS marks_per_question FROM classes c WHERE c.id = ?");
            $stmt->bind_param("ii", $exam_subject_id, $exam_subject['class_id']);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $marks_per_question = (float)$row['marks_per_question'];
            }
            $stmt->close();
            
            // Cache the marks
            $exam_cache[$marks_cache_key] = $marks_per_question;
            $exam_cache_time[$marks_cache_key] = $current_time;
        }
        
        // Calculate total score based on marks per question
        $total_score = $objective_score * $marks_per_question;
        
        // Update attempt with score and submission time
        $stmt = $mysqli->prepare("UPDATE exam_attempts SET score = ?, submitted_at = NOW(), score_released_at = NOW() WHERE id = ?");
        $stmt->bind_param("di", $total_score, $attempt['id']);
        $stmt->execute();
        
        // Clear cache for this attempt
        $answers_cache_key = "answers_{$attempt['id']}";
        unset($exam_cache[$answers_cache_key]);
        unset($exam_cache_time[$answers_cache_key]);
        
        // Mark as submitted in session for immediate back-button blocking
        $_SESSION['submitted_exam_id'] = $exam_subject_id;
        $_SESSION['last_attempt_id'] = $attempt['id'];
        
        // Redirect to completion page
        header("Location: exam_completion.php?attempt_id=" . $attempt['id'] . "&time_up=1");
        exit();
    }
    
    // Handle answer submission - Save current answer whether submitting exam or not
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && (isset($_POST['answer']) || isset($_POST['answer_text']) || isset($_POST['next']) || isset($_POST['previous']) || !empty($_POST['submit_exam']) || isset($_POST['navigate_to']))) {
        
        // SECURITY CHECK: Ensure attempt is NOT already submitted
        if ($attempt && $attempt['submitted_at'] !== null && $attempt['submitted_at'] !== '0000-00-00 00:00:00') {
            header("Location: exam_completion.php?attempt_id=" . $attempt['id']);
            exit();
        }

        // Make sure we have a question_id
        if (!isset($_POST['question_id'])) {
            // If no question_id, redirect to current question
            header("Location: take_exam.php?exam_subject_id=$exam_subject_id&q=$current_question_index");
            exit();
        }
        
        $question_id = (int)$_POST['question_id'];
        $posted_question_type = 'objective';
        foreach ($questions as $posted_question) {
            if ((int)$posted_question['id'] === $question_id) {
                $posted_question_type = $posted_question['question_type'] ?? 'objective';
                break;
            }
        }
        $selected_answer = $_POST['answer'] ?? null;
        $answer_text = isset($_POST['answer_text']) ? trim($_POST['answer_text']) : null;
        $answer_to_save = $posted_question_type === 'theory' ? $answer_text : $selected_answer;
        
        // If we have an answer to save (either from form or already existing)
        if ($answer_to_save !== null && $answer_to_save !== '') {
            // Check if answer already exists in cache first
            $answer_cache_key = "answers_{$attempt['id']}";
            $answer_exists = isset($answers[$question_id]);
            
            if ($posted_question_type === 'theory') {
                if ($answer_exists) {
                    $stmt = $mysqli->prepare("UPDATE student_answers SET answer_text = ? WHERE attempt_id = ? AND question_id = ?");
                    $stmt->bind_param("sii", $answer_text, $attempt['id'], $question_id);
                } else {
                    $stmt = $mysqli->prepare("INSERT INTO student_answers (attempt_id, question_id, answer_text) VALUES (?, ?, ?)");
                    $stmt->bind_param("iis", $attempt['id'], $question_id, $answer_text);
                }
                $stmt->execute();
            } else {
                if ($answer_exists) {
                    // Update existing answer
                    $stmt = $mysqli->prepare("UPDATE student_answers SET selected_answer = ? WHERE attempt_id = ? AND question_id = ?");
                    $stmt->bind_param("sii", $selected_answer, $attempt['id'], $question_id);
                } else {
                    // Insert new answer
                    $stmt = $mysqli->prepare("INSERT INTO student_answers (attempt_id, question_id, selected_answer) 
                                          VALUES (?, ?, ?)");
                    $stmt->bind_param("iis", $attempt['id'], $question_id, $selected_answer);
                }
                $stmt->execute();
            }
            
            // Update answers array and cache
            $answers[$question_id] = $answer_to_save;
            
            // Update cache
            if (isset($exam_cache[$answer_cache_key])) {
                $exam_cache[$answer_cache_key][$question_id] = $answer_to_save;
            }
        } else {
            // If no answer was submitted but we're navigating, check if there's already an answer saved
            // We already have the answers loaded, so just use the existing value
            // No database query needed here
        }

        // Save answer clicks in the background without refreshing or moving the page.
        if (isset($_POST['save_answer_ajax'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['saved' => $answer_to_save !== null && $answer_to_save !== '']);
            exit();
        }
        
        // Handle navigation to specific question
        if (isset($_POST['navigate_to'])) {
            $target_question = (int)$_POST['navigate_to'];
            // Ensure target is within valid range
            if ($target_question >= 0 && $target_question < count($questions)) {
                header("Location: take_exam.php?exam_subject_id=$exam_subject_id&q=$target_question");
                exit();
            }
        }
        
        // If we're submitting the exam, continue to exam submission logic (don't redirect)
        if (empty($_POST['submit_exam']) && !isset($_POST['navigate_to'])) {
            // Redirect to next question or same question
            if (isset($_POST['next']) && $current_question_index < count($questions) - 1) {
                header("Location: take_exam.php?exam_subject_id=$exam_subject_id&q=" . ($current_question_index + 1));
                exit();
            } elseif (isset($_POST['previous']) && $current_question_index > 0) {
                header("Location: take_exam.php?exam_subject_id=$exam_subject_id&q=" . ($current_question_index - 1));
                exit();
            } else {
                header("Location: take_exam.php?exam_subject_id=$exam_subject_id&q=$current_question_index");
                exit();
            }
        }
    }
    
    // Handle exam submission - Check this AFTER handling answer submission
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && !empty($_POST['submit_exam'])) {
        // We already have the answers in our cache, no need to refresh from database
        
        // Calculate score
        $objective_score = 0;
        $total_answered = 0;
        
        // Prepare batch update statement for better performance
        $update_correct_stmt = $mysqli->prepare("UPDATE student_answers SET is_correct = 1 WHERE attempt_id = ? AND question_id = ?");
        $update_incorrect_stmt = $mysqli->prepare("UPDATE student_answers SET is_correct = 0 WHERE attempt_id = ? AND question_id = ?");
        
        foreach ($questions as $question) {
            if (isset($answers[$question['id']])) {
                $total_answered++;
                if (($question['question_type'] ?? 'objective') === 'theory') {
                    continue;
                }
                if ($answers[$question['id']] == $question['correct_answer']) {
                    // Update is_correct field in student_answers table
                    $update_correct_stmt->bind_param("ii", $attempt['id'], $question['id']);
                    $update_correct_stmt->execute();
                    $objective_score += 1;
                } else {
                    // Update is_correct field to 0 for incorrect answers
                    $update_incorrect_stmt->bind_param("ii", $attempt['id'], $question['id']);
                    $update_incorrect_stmt->execute();
                }
            }
        }
        
        // Close prepared statements
        $update_correct_stmt->close();
        $update_incorrect_stmt->close();
        
        // Get marks per question for this class with caching
        $marks_cache_key = "marks_{$exam_subject_id}";
        
        if (isset($exam_cache[$marks_cache_key]) && 
            isset($exam_cache_time[$marks_cache_key]) && 
            ($current_time - $exam_cache_time[$marks_cache_key]) < $cache_expiry) {
            
            // Use cached marks
            $marks_per_question = $exam_cache[$marks_cache_key];
            
        } else {
            $marks_per_question = 1.00; // Default value
            $stmt = $mysqli->prepare("SELECT COALESCE((SELECT ee.marks_per_question FROM entrance_exams ee WHERE ee.exam_subject_id = ? LIMIT 1), c.marks_per_question) AS marks_per_question FROM classes c WHERE c.id = ?");
            $stmt->bind_param("ii", $exam_subject_id, $exam_subject['class_id']);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $marks_per_question = (float)$row['marks_per_question'];
            }
            $stmt->close();
            
            // Cache the marks
            $exam_cache[$marks_cache_key] = $marks_per_question;
            $exam_cache_time[$marks_cache_key] = $current_time;
        }
        
        // Calculate total score based on marks per question
        $total_score = $objective_score * $marks_per_question;
        
        // Update attempt with score and submission time
        $stmt = $mysqli->prepare("UPDATE exam_attempts SET score = ?, submitted_at = NOW(), score_released_at = NOW() WHERE id = ?");
        $stmt->bind_param("di", $total_score, $attempt['id']);
        $stmt->execute();
        
        // Clear cache for this attempt
        $answers_cache_key = "answers_{$attempt['id']}";
        unset($exam_cache[$answers_cache_key]);
        unset($exam_cache_time[$answers_cache_key]);
        
        // Mark as submitted in session for immediate back-button blocking
        $_SESSION['submitted_exam_id'] = $exam_subject_id;
        $_SESSION['last_attempt_id'] = $attempt['id'];
        
        // Redirect to completion page
        header("Location: exam_completion.php?attempt_id=" . $attempt['id']);
        exit();
    }
} catch (Exception $e) {
    $error = 'Error: ' . $e->getMessage();
    if (function_exists('logMessage')) {
        logMessage("take_exam.php failed (exam_subject_id={$exam_subject_id}, user_id=" . (int)getUserId() . "): " . $e->getMessage(), 'ERROR');
    }
}

// Count unanswered questions - moved to global scope so it's always available
$unanswered_count = 0;
if (!empty($questions)) {
    foreach ($questions as $index => $q) {
        if (!isset($answers[$q['id']]) || empty($answers[$q['id']])) {
            $unanswered_count++;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Take Exam - CBT Exam System</title>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="preload" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" as="style" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></noscript>
    <link rel="preload" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" as="style" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet"></noscript>
    <link rel="stylesheet" href="../assets/css/system-notifications.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/system-notifications.css'); ?>">
    <script defer src="../assets/js/system-notifications.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/system-notifications.js'); ?>"></script>
    <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
    <meta http-equiv="Pragma" content="no-cache">
    <meta http-equiv="Expires" content="0">
    
    <style>
        body {
            background-color: #f4f7f6;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .exam-header {
            background-color: #fff;
            padding: 15px 0;
            border-bottom: 1px solid #dee2e6;
            margin-bottom: 30px;
        }
        .question-card {
            background: #fff;
            border-radius: 5px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
            margin-bottom: 30px;
        }
        .option-container {
            margin-bottom: 15px;
        }
        .option-label {
            display: block;
            padding: 15px;
            border: 1px solid #ddd;
            border-radius: 4px;
            cursor: pointer;
            transition: all 0.2s;
        }
        .option-label:hover {
            background-color: #f8f9fa;
        }
        .option-label.active {
            background-color: #e9ecef;
            border-color: #0d6efd;
            font-weight: bold;
        }
        .timer-box {
            font-size: 24px;
            font-weight: bold;
            color: #d9534f;
        }
        .q-nav-btn {
            width: 40px;
            height: 40px;
            margin: 2px;
            border-radius: 4px;
            font-weight: bold;
            color: #334155;
            background: #eef2f7;
            border: 1px solid #cbd5e1;
        }
        .q-nav-btn.answered {
            background-color: #087f5b;
            color: #fff;
            border-color: #087f5b;
        }
        .q-nav-btn.current {
            background-color: #174ea6;
            color: #fff;
            border: 2px solid #0d3270;
            box-shadow: 0 0 0 3px rgba(23,78,166,.18);
        }
        #calcContainer {
            display: none;
            position: fixed;
            top: 50px;
            right: 20px;
            width: 320px;
            z-index: 9999;
            background: rgba(30, 34, 45, 0.95);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.3);
            overflow: hidden;
            transition: opacity 0.3s ease, transform 0.3s ease;
        }
        #calcContainer .card {
            background: transparent;
            border: none;
        }
        #calcHeader {
            background: rgba(20, 24, 33, 0.8) !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            padding: 12px 16px;
            color: #fff !important;
            font-weight: 600;
        }
        #calcDisplay {
            font-family: 'Courier New', Courier, monospace;
            font-size: 22px;
            font-weight: bold;
            height: 60px;
            background: #141821 !important;
            color: #00ffcc !important;
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 8px;
            text-shadow: 0 0 10px rgba(0, 255, 204, 0.5);
            padding: 10px 15px;
            margin-bottom: 15px !important;
        }
        .calc-keys button {
            height: 42px;
            font-size: 14px;
            font-weight: 600;
            border-radius: 8px;
            border: none;
            transition: all 0.2s ease;
        }
        /* scientific keys */
        .calc-keys button.btn-sci {
            background: rgba(59, 130, 246, 0.2);
            color: #60a5fa;
            border: 1px solid rgba(59, 130, 246, 0.3);
        }
        .calc-keys button.btn-sci:hover {
            background: rgba(59, 130, 246, 0.4);
            color: #fff;
        }
        /* operator keys */
        .calc-keys button.btn-op {
            background: rgba(245, 158, 11, 0.2);
            color: #fbbf24;
            border: 1px solid rgba(245, 158, 11, 0.3);
        }
        .calc-keys button.btn-op:hover {
            background: rgba(245, 158, 11, 0.4);
            color: #fff;
        }
        /* number keys */
        .calc-keys button.btn-num {
            background: rgba(255, 255, 255, 0.08);
            color: #f3f4f6;
            border: 1px solid rgba(255, 255, 255, 0.05);
        }
        .calc-keys button.btn-num:hover {
            background: rgba(255, 255, 255, 0.18);
            color: #fff;
        }
        /* action keys */
        .calc-keys button.btn-ac {
            background: rgba(239, 68, 68, 0.2);
            color: #f87171;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }
        .calc-keys button.btn-ac:hover {
            background: rgba(239, 68, 68, 0.4);
            color: #fff;
            transform: scale(1.05);
        }
        .calc-keys button.btn-del {
            background: rgba(239, 68, 68, 0.2);
            color: #f87171;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }
        .calc-keys button.btn-del:hover {
            background: rgba(239, 68, 68, 0.4);
            color: #fff;
        }
        .calc-keys button.btn-eq {
            background: #16835e;
            color: #fff;
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
        }
        .calc-keys button.btn-eq:hover {
            background: #126b4d;
            box-shadow: 0 6px 16px rgba(16, 185, 129, 0.5);
        }
        #toggleCalc {
            background: var(--brand-navy);
            border: none;
            width: 60px;
            height: 60px;
            font-size: 24px;
            box-shadow: 0 4px 20px rgba(59, 130, 246, 0.4);
            transition: background-color 0.16s ease, box-shadow 0.16s ease;
        }
        #toggleCalc:hover {
            box-shadow: 0 6px 24px rgba(59, 130, 246, 0.6);
        }
    </style>
    <link href="../assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/style.css'); ?>" rel="stylesheet">
    <style>
        body { background: #f4f7fc; color: #172b4d; }
        .exam-header { position: sticky; top: 0; z-index: 1020; padding: .8rem 0; margin-bottom: 1.25rem; background: rgba(255,255,255,.96); backdrop-filter: blur(12px); box-shadow: 0 4px 18px rgba(31,55,90,.07); }
        .exam-header h4 { color: #173b67; font-size: 1.05rem; font-weight: 750; }
        .exam-header p { font-size: .82rem; }
        .timer-box { font-size: 1.05rem; color: #b5473b; }
        .question-card, .exam-sidebar-card, .passage-card { border: 1px solid #e1e8f1; border-radius: 16px; box-shadow: 0 10px 28px rgba(33,58,92,.08); overflow: hidden; }
        .question-card { margin-bottom: 1.25rem; }
        .question-card .card-body { padding: clamp(1rem, 3vw, 2rem) !important; }
        .question-card h5 { font-size: .95rem; font-weight: 750; }
        .question-text { color: #203754; font-size: 1.05rem; line-height: 1.7; }
        .question-text math, .option-copy math { display: inline-block; max-width: 100%; overflow-x: auto; overflow-y: hidden; vertical-align: middle; }
        .question-text math[display="block"], .option-copy math[display="block"] { display: block; max-width: 100%; overflow-x: auto; overflow-y: hidden; }
        .question-text mtable, .option-copy mtable { max-width: 100%; }
        .student-question-layout { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(280px, .85fr); gap: clamp(1rem, 2vw, 1.75rem); align-items: start; }
        .student-question-layout .question-text { min-width: 0; }
        .student-question-layout .question-answer-panel { min-width: 0; }
        .student-question-layout .question-text img { float: left; display: block; width: auto; height: auto; max-width: min(100%, 340px); max-height: 260px; object-fit: contain; margin: .15rem 1rem .65rem 0; border-radius: 10px; }
        .student-question-layout .question-text svg { float: left; display: block; max-width: min(100%, 340px); max-height: 260px; height: auto; margin: .15rem 1rem .65rem 0; }
        .student-question-layout .question-text::after { content: ""; display: block; clear: both; }
        .option-container { margin-bottom: .7rem; }
        .option-label { position: relative; display: flex; align-items: center; gap: .8rem; padding: .75rem .9rem; border: 1px solid #dce5ef; border-radius: 12px; background: #fff; line-height: 1.5; }
        .option-label input { position: absolute; width: 1px; height: 1px; opacity: 0; }
        .option-key { display: inline-flex; flex: 0 0 34px; width: 34px; height: 34px; align-items: center; justify-content: center; border: 1px solid #cbd5e1; border-radius: 10px; background: #f1f5f9; color: #334155; font-size: .84rem; font-weight: 800; }
        .option-copy { flex: 1; min-width: 0; color: #253b56; font-size: .95rem; }
        .option-copy img { display: block; width: auto; height: auto; max-width: min(100%, 240px); max-height: 150px; object-fit: contain; border-radius: 8px; margin: .35rem 0; }
        .option-copy svg { max-width: min(100%, 240px); max-height: 150px; height: auto; }
        .option-label:hover { border-color: #8bb7e0; background: #f7fbff; }
        .option-label:focus-within { outline: 3px solid rgba(40,119,183,.24); outline-offset: 2px; }
        .option-label.active { border-color: #2877b7; background: #edf6ff; color: #123e67; box-shadow: 0 0 0 2px rgba(40,119,183,.1); }
        .option-label.active .option-key { border-color: #175c9f; background: #175c9f; color: #fff; }
        .option-label.active::after { content: '✓'; display: inline-flex; width: 23px; height: 23px; align-items: center; justify-content: center; border-radius: 50%; background: #d9f2e5; color: #087f5b; font-weight: 900; }
        #answerSaveStatus { min-height: 1rem; font-size: .72rem; text-align: right; color: #64748b; }
        .exam-sidebar-card { position: sticky; top: 100px; }
        .exam-sidebar-card .card-header { padding: .6rem .8rem; font-size: .85rem; font-weight: 700; }
        .exam-sidebar-card .card-body { padding: .7rem; }
        .exam-sidebar-card img { width: 68px !important; height: 68px !important; margin-bottom: .55rem !important; }
        .exam-sidebar-card h6 { font-size: .82rem; }
        .exam-sidebar-card .card-header { background: #174ea6 !important; color: #fff !important; }
        .question-nav { display: grid; grid-template-columns: repeat(6, 34px); justify-content: start; gap: .35rem; max-height: 205px; overflow-y: auto; padding: .15rem; }
        .q-nav-btn { width: 34px; height: 34px; min-height: 34px; aspect-ratio: auto; margin: 0; padding: 0; border-radius: 8px; font-size: .74rem; font-weight: 750; transition: transform .12s ease, box-shadow .12s ease; }
        .q-nav-btn:hover { color: #102e5e; background: #dbeafe; border-color: #5b8bd3; transform: translateY(-1px); }
        .q-nav-btn.answered:hover, .q-nav-btn.current:hover { color: #fff; filter: brightness(.92); }
        .question-nav-legend { display: flex; flex-wrap: wrap; gap: .4rem .8rem; margin-top: .85rem; color: #475569; font-size: .7rem; }
        .question-nav-legend span { display: inline-flex; align-items: center; gap: .3rem; }
        .question-nav-legend i { width: 10px; height: 10px; border-radius: 3px; background: #eef2f7; border: 1px solid #cbd5e1; }
        .question-nav-legend .legend-answered { background: #087f5b; border-color: #087f5b; }
        .question-nav-legend .legend-current { background: #174ea6; border-color: #174ea6; }
        .passage-card .card-header { background: #eaf4fb !important; color: #174e78 !important; padding: .85rem 1rem; }
        .passage-card .card-body { max-height: min(42vh, 360px) !important; overflow-y: auto; line-height: 1.7; }
        .passage-card .card-body img { display: block; width: auto; height: auto; max-width: min(100%, 460px); max-height: 260px; object-fit: contain; border-radius: 10px; margin: .6rem 0; }
        .passage-card .card-body svg { max-width: min(100%, 460px); max-height: 260px; height: auto; }
        @media (max-width: 767.98px) {
            .exam-header { margin-bottom: .75rem; }
            .exam-header .text-end { text-align: left !important; margin-top: .5rem; }
            .exam-sidebar-card { position: static; }
            .exam-header .container, body > .container { padding-left: .8rem; padding-right: .8rem; }
            .question-text { font-size: .98rem; }
            .student-question-layout { grid-template-columns: minmax(0, 1fr); }
            .student-question-layout .question-text img,
            .student-question-layout .question-text svg { max-width: 100%; max-height: 220px; }
            .option-label { padding: .75rem; }
        }
    </style>
    
    <script>
        // Prevent back button after submission by forcing a reload if loaded from cache
        window.onpageshow = function(event) {
            if (event.persisted) {
                window.location.reload();
            }
        };
        
        // Disable right click and some keyboard shortcuts for exam security
        document.addEventListener('contextmenu', event => event.preventDefault());

        // Prevent Backspace from acting as a "Back" button
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Backspace') {
                var activeElement = document.activeElement;
                var isInput = activeElement.tagName === 'INPUT' || activeElement.tagName === 'TEXTAREA' || activeElement.isContentEditable;
                if (!isInput) {
                    e.preventDefault();
                }
            }
        });
    </script>
    <link rel="stylesheet" href="../assets/css/exam-workspace.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/exam-workspace.css'); ?>">
</head>
<body class="exam-workspace">
    <div class="exam-header">
        <div class="container">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <div class="exam-kicker">Exam workspace</div>
                    <h1 style="color:#fff;"><?php echo htmlspecialchars($exam_subject['exam_title'] ?? 'Exam Unavailable'); ?></h1>
                    <p class="text-muted mb-0"><?php echo $exam_subject ? htmlspecialchars($exam_subject['subject_name']) . ' | Question ' . ($current_question_index + 1) . ' of ' . count($questions) : 'Unable to load exam details'; ?></p>
                </div>
                <div class="col-md-4 text-end">
                    <div id="timerDisplay" class="timer-box">
                        <i class="fas fa-clock"></i> <span id="timeRemaining">--:--:--</span>
                    </div>
                </div>
            </div>
            <div class="exam-progress-track" role="progressbar" aria-label="Question position" aria-valuenow="<?php echo $current_question_index + 1; ?>" aria-valuemin="0" aria-valuemax="<?php echo max(1, count($questions)); ?>">
                <span style="width:<?php echo min(100, 100 * ($current_question_index + 1) / max(1, count($questions))); ?>%"></span>
            </div>
        </div>
    </div>

    <details class="mobile-question-map">
        <summary>Question navigation</summary>
        <div class="question-nav">
            <?php foreach ($questions as $index => $q):
                $answered = isset($answers[$q['id']]) && $answers[$q['id']] !== '';
                $state = $index === $current_question_index ? 'current' : ($answered ? 'answered' : 'unanswered'); ?>
                <button type="button" class="btn q-nav-btn <?php echo $state; ?>" onclick="navigateToQuestion(<?php echo $index; ?>)" aria-label="Question <?php echo $index + 1; ?>, <?php echo $state; ?>"><?php echo $index + 1; ?></button>
            <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-danger btn-sm" onclick="confirmFinishExam()">Submit Exam</button>
    </details>

    <div class="container mb-5">
        <div class="row">
            <!-- Left Sidebar -->
            <div class="col-md-3 order-2 order-md-1">
                <div class="card mb-4 exam-sidebar-card">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">Candidate Info</h5>
                    </div>
                    <div class="card-body text-center">
                        <img src="<?php echo !empty($current_user['passport']) ? '../' . $current_user['passport'] : '../assets/images/default-passport.png'; ?>" 
                             class="img-thumbnail rounded-circle mb-3" 
                             style="width: 100px; height: 100px; object-fit: <?php echo !empty($current_user['passport']) ? 'cover' : 'contain; background: #fff; padding: 10px'; ?>;">
                        <h6><?php echo htmlspecialchars($current_user['full_name']); ?></h6>
                        <hr>
                        <div class="question-nav">
                            <?php foreach ($questions as $index => $q): 
                                $is_answered = isset($answers[$q['id']]) && !empty($answers[$q['id']]);
                                $is_current = $index == $current_question_index;
                                $btn_class = $is_current ? 'current' : ($is_answered ? 'answered' : 'unanswered');
                            ?>
                                <button type="button" 
                                        class="btn q-nav-btn <?php echo $btn_class; ?>"
                                        aria-current="<?php echo $is_current ? 'true' : 'false'; ?>"
                                        aria-label="Question <?php echo $index + 1; ?>, <?php echo $is_current ? 'current' : ($is_answered ? 'answered' : 'not answered'); ?>"
                                        onclick="navigateToQuestion(<?php echo $index; ?>)">
                                    <?php echo $index + 1; ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <div class="question-nav-legend" aria-label="Question status key"><span><i class="legend-current"></i>Current</span><span><i class="legend-answered"></i>Answered</span><span><i></i>Not answered</span></div>
                        <hr>
                        <button type="button" class="btn btn-danger w-100" onclick="confirmFinishExam()">
                            Submit Exam
                        </button>
                    </div>
                </div>
            </div>

            <!-- Main Content Area -->
            <div class="col-md-9 order-1 order-md-2">
                <?php if (!empty($error)): ?>
                    <div class="card question-card border-danger">
                        <div class="card-body p-4">
                            <h5 class="text-danger mb-3"><i class="fas fa-exclamation-triangle me-2"></i>Unable to load this exam</h5>
                            <div class="alert alert-danger mb-3" role="alert"><?php echo htmlspecialchars($error); ?></div>
                            <a href="<?php echo $public_exam_access ? 'public_exams.php' : 'dashboard.php?tab=available'; ?>" class="btn btn-primary">Back to Available Exams</a>
                        </div>
                    </div>
                <?php elseif ($exam_subject && count($questions) > 0): 
                    $current_question = $questions[$current_question_index] ?? null;
                    if ($current_question): ?>
                    
                    <?php if ($current_passage): ?>
                        <div class="card mb-4 passage-card">
                            <div class="card-header bg-info text-white">
                                <h5 class="mb-0"><?php echo htmlspecialchars($current_passage['passage_title'] ?: 'Comprehension Passage'); ?></h5>
                            </div>
                            <div class="card-body" style="max-height: 300px; overflow-y: auto;">
                                <?php echo fullyDecodeHtml($current_passage['passage_content']); ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="card question-card">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between mb-3">
                                <h5 class="text-primary">Question <?php echo $current_question_index + 1; ?></h5>
                            </div>

                            <div class="student-question-layout">
                            <div class="question-text">
                                <?php echo fullyDecodeHtml($current_question['question_text']); ?>
                            </div>

                            <form id="questionForm" class="question-answer-panel" method="POST">
                                <input type="hidden" name="question_id" value="<?php echo $current_question['id']; ?>">
                                
                                <?php if (($current_question['question_type'] ?? 'objective') === 'theory'): ?>
                                    <div class="mb-3">
                                        <label for="answer_text" class="form-label fw-bold">Your Answer</label>
                                        <textarea class="form-control" id="answer_text" name="answer_text" rows="10"><?php echo htmlspecialchars($answers[$current_question['id']] ?? ''); ?></textarea>
                                        <div class="form-text">This theory answer will be marked by your teacher after submission.</div>
                                    </div>
                                <?php else: ?>
                                    <div id="answerSaveStatus" class="mb-2" aria-live="polite"></div>
                                    <div class="options-list">
                                        <?php 
                                        $options = [
                                            'A' => $current_question['option_a'],
                                            'B' => $current_question['option_b'],
                                            'C' => $current_question['option_c'],
                                            'D' => $current_question['option_d']
                                        ];
                                        if (!empty($current_question['option_e'])) $options['E'] = $current_question['option_e'];
                                        if (!empty($current_question['option_f'])) $options['F'] = $current_question['option_f'];

                                        foreach ($options as $key => $val): 
                                            if (empty(trim(strip_tags($val)))) continue;
                                            $is_selected = (isset($answers[$current_question['id']]) && $answers[$current_question['id']] == $key);
                                        ?>
                                            <div class="option-container">
                                                <label class="option-label <?php echo $is_selected ? 'active' : ''; ?>">
                                                    <input type="radio" name="answer" value="<?php echo $key; ?>" <?php echo $is_selected ? 'checked' : ''; ?>>
                                                    <span class="option-key"><?php echo $key; ?></span>
                                                    <span class="option-copy"><?php echo cleanOptionDisplay($val); ?></span>
                                                </label>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>

                                <div class="d-flex justify-content-between mt-4 border-top pt-3">
                                    <?php if ($current_question_index > 0): ?>
                                        <button type="submit" name="previous" class="btn btn-secondary">
                                            <i class="fas fa-arrow-left"></i> Previous
                                        </button>
                                    <?php else: ?>
                                        <div></div>
                                    <?php endif; ?>
                                    
                                    <?php if ($current_question_index < count($questions) - 1): ?>
                                        <button type="submit" name="next" class="btn btn-primary">
                                            Next <i class="fas fa-arrow-right"></i>
                                        </button>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-success" onclick="confirmFinishExam()">
                                            Submit Exam <i class="fas fa-check"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <input type="hidden" name="submit_exam" id="finalSubmitInput" value="0">
                            </form>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Scientific Calculator UI -->
    <?php if ($exam_subject && isset($exam_subject['show_calculator']) && $exam_subject['show_calculator']): ?>
    <div>
        <button type="button" id="toggleCalc" aria-label="Open scientific calculator" aria-expanded="false" aria-controls="calcContainer">
            <i class="fas fa-calculator" aria-hidden="true"></i>
        </button>
    </div>

    <div id="calcContainer" role="dialog" aria-label="Scientific calculator">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center" id="calcHeader" style="cursor: move;">
                <h6 class="mb-0 text-white"><i class="fas fa-calculator me-2"></i>Calculator</h6>
                <div class="d-flex align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-light" value="angle" id="calcAngleMode">DEG</button>
                    <button type="button" class="btn-close btn-close-white" id="closeCalc" aria-label="Close calculator"></button>
                </div>
            </div>
            <div class="card-body p-3">
                <input type="text" id="calcDisplay" class="form-control mb-3 text-end" value="0" readonly>
                <div class="calc-keys d-grid" style="grid-template-columns: repeat(4, 1fr); gap: 5px;">
                    <button type="button" class="btn-sci" value="sin">sin</button>
                    <button type="button" class="btn-sci" value="cos">cos</button>
                    <button type="button" class="btn-sci" value="tan">tan</button>
                    <button type="button" class="btn-sci" value="log">log</button>
                    
                    <button type="button" class="btn-sci" value="sqrt">√</button>
                    <button type="button" class="btn-sci" value="pow">x²</button>
                    <button type="button" class="btn-sci" value="pi">π</button>
                    <button type="button" class="btn-sci" value="exp">exp</button>

                    <button type="button" class="btn-ac clear-btn" value="all-clear">AC</button>
                    <button type="button" class="btn-op" value="/">÷</button>
                    <button type="button" class="btn-op" value="*">×</button>
                    <button type="button" class="btn-op" value="-">-</button>

                    <button type="button" class="btn-num" value="7">7</button>
                    <button type="button" class="btn-num" value="8">8</button>
                    <button type="button" class="btn-num" value="9">9</button>
                    <button type="button" class="btn-op" value="+">+</button>

                    <button type="button" class="btn-num" value="4">4</button>
                    <button type="button" class="btn-num" value="5">5</button>
                    <button type="button" class="btn-num" value="6">6</button>
                    <button type="button" class="btn-sci" value="(">(</button>

                    <button type="button" class="btn-num" value="1">1</button>
                    <button type="button" class="btn-num" value="2">2</button>
                    <button type="button" class="btn-num" value="3">3</button>
                    <button type="button" class="btn-sci" value=")">)</button>

                    <button type="button" class="btn-num" value="0">0</button>
                    <button type="button" class="btn-num" value=".">.</button>
                    <button type="button" class="btn-del" value="backspace">DEL</button>
                    <button type="button" class="btn-eq" value="=">=</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

<script>
// Time limit countdown
var timeRemaining = <?php echo $time_remaining; ?>;
var timerElement = document.getElementById('timeRemaining');
var unansweredCount = <?php echo $unanswered_count ?? 0; ?>;

function updateTimer() {
    if (!document.getElementById('questionForm')) {
        timerElement.textContent = 'Time: --:--:--';
        return;
    }

    var hours = Math.floor(timeRemaining / 3600);
    var minutes = Math.floor((timeRemaining % 3600) / 60);
    var seconds = timeRemaining % 60;
    
    // Format time as HH:MM:SS
    var formattedTime = 
        (hours < 10 ? '0' : '') + hours + ':' +
        (minutes < 10 ? '0' : '') + minutes + ':' +
        (seconds < 10 ? '0' : '') + seconds;
    
    timerElement.textContent = 'Time: ' + formattedTime;
    
    if (timeRemaining <= 0) {
        // Time is up, auto-submit
        document.getElementById('questionForm').submit();
    } else {
        timeRemaining--;
        setTimeout(updateTimer, 1000);
    }
}

// Start the timer
updateTimer();

function confirmFinishExam() {
    var currentUnansweredCount = unansweredCount;
    var isCurrentAnsweredInDB = <?php echo (isset($current_question) && isset($answers[$current_question['id']]) && !empty($answers[$current_question['id']])) ? 'true' : 'false'; ?>;
    var isCurrentAnsweredNow = document.querySelector('input[name="answer"]:checked') !== null;
    
    if (!isCurrentAnsweredInDB && isCurrentAnsweredNow) {
        currentUnansweredCount--;
    }
    
    var message = 'Are you sure you want to submit this exam?';
    
    if (currentUnansweredCount > 0) {
        message = 'You have ' + currentUnansweredCount + ' unanswered questions. Are you sure you want to submit the exam?';
    }
    
    window.AppNotifications.confirm(message, {
        title: 'Submit this exam?',
        confirmText: 'Submit exam',
        cancelText: 'Review answers',
        type: 'warning'
    }).then(function (proceed) {
        if (!proceed) return;
        document.getElementById('finalSubmitInput').value = '1';
        document.getElementById('questionForm').submit();
    });
}

// Calculator Logic
<?php if ($exam_subject && isset($exam_subject['show_calculator']) && $exam_subject['show_calculator']): ?>
const calculator = {
    expression: '',
    result: null,
    angleMode: 'deg',
};

function updateDisplay() {
    const display = document.querySelector('#calcDisplay');
    if (display) {
        display.value = calculator.result !== null
            ? math.format(calculator.result, {precision: 12})
            : calculator.expression || '0';
    }
}

function handleInput(val) {
    if (calculator.result !== null) {
        // If we just got a result and start typing a number, start fresh
        if (!isNaN(val) || val === '.' || val === '(' || val === 'pi' || ['sin', 'cos', 'tan', 'log', 'sqrt', 'exp'].includes(val)) {
            calculator.expression = '';
        } else {
            // If it's an operator, continue from result
            calculator.expression = calculator.result.toString();
        }
        calculator.result = null;
    }

    if (['sin', 'cos', 'tan', 'log', 'sqrt', 'exp'].includes(val)) {
        calculator.expression += val + '(';
    } else if (val === 'pi') {
        calculator.expression += 'pi';
    } else if (val === 'pow') {
        calculator.expression += '^2';
    } else if (val === '*') {
        calculator.expression += '*';
    } else if (val === '/') {
        calculator.expression += '/';
    } else {
        calculator.expression += val;
    }
    updateDisplay();
}

function handleBackspace() {
    if (calculator.result !== null) {
        resetCalculator();
        return;
    }
    
    let expr = calculator.expression;
    if (expr.length > 0) {
        // Smart backspace: delete trig/log functions with their opening parenthesis entirely
        const funcEnds = ['sin(', 'cos(', 'tan(', 'log(', 'sqrt(', 'exp('];
        let foundFunc = false;
        for (const func of funcEnds) {
            if (expr.endsWith(func)) {
                calculator.expression = expr.substring(0, expr.length - func.length);
                foundFunc = true;
                break;
            }
        }
        
        if (!foundFunc) {
            calculator.expression = expr.substring(0, expr.length - 1);
        }
    }
    updateDisplay();
}

function calculateResult() {
    if (!calculator.expression) return;
    if (typeof math === 'undefined') {
        const display = document.querySelector('#calcDisplay');
        if (display) display.value = 'Loading calculator…';
        loadCalculatorLibrary().then(() => {
            updateDisplay();
            calculateResult();
        }).catch(() => {
            updateDisplay();
            alert('Calculator functions could not load. Check your internet connection.');
        });
        return;
    }
    try {
        const angleScale = calculator.angleMode === 'deg' ? Math.PI / 180 : 1;
        const scope = {
            sin: value => Math.sin(value * angleScale),
            cos: value => Math.cos(value * angleScale),
            tan: value => {
                const radians = value * angleScale;
                if (Math.abs(Math.cos(radians)) < 1e-12) throw new Error('Tangent is undefined at this angle');
                return Math.tan(radians);
            },
            log: value => Math.log10(value),
        };
        const result = math.evaluate(calculator.expression, scope);
        if (typeof result !== 'number' || !Number.isFinite(result)) throw new Error('Result is not a finite number');
        calculator.result = result;
        calculator.expression = result.toString();
        updateDisplay();
    } catch (error) {
        alert(error.message === 'Tangent is undefined at this angle' ? error.message : 'Invalid expression');
    }
}

function resetCalculator() {
    calculator.expression = '';
    calculator.result = null;
    updateDisplay();
}

let calculatorLibraryPromise = null;
function loadCalculatorLibrary() {
    if (typeof math !== 'undefined') return Promise.resolve();
    if (!calculatorLibraryPromise) {
        calculatorLibraryPromise = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = 'https://cdnjs.cloudflare.com/ajax/libs/mathjs/10.6.4/math.min.js';
            script.onload = resolve;
            script.onerror = reject;
            document.head.appendChild(script);
        });
    }
    return calculatorLibraryPromise;
}

const keys = document.querySelector('.calc-keys');
document.getElementById('calcAngleMode')?.addEventListener('click', event => {
    calculator.angleMode = calculator.angleMode === 'deg' ? 'rad' : 'deg';
    event.currentTarget.textContent = calculator.angleMode.toUpperCase();
});
if (keys) {
    keys.addEventListener('click', (event) => {
        const { target } = event;
        if (!target.matches('button')) return;

        const val = target.value;

        if (val === 'all-clear' || target.classList.contains('clear-btn')) {
            resetCalculator();
            return;
        }

        if (val === 'backspace' || val === 'delete') {
            handleBackspace();
            return;
        }

        if (val === '=') {
            calculateResult();
            return;
        }

        if (val === 'angle') {
            calculator.angleMode = calculator.angleMode === 'deg' ? 'rad' : 'deg';
            const angleButton = document.getElementById('calcAngleMode');
            if (angleButton) angleButton.textContent = calculator.angleMode.toUpperCase();
            return;
        }

        handleInput(val);
    });
}

// Floating calculator, draggable with mouse, touch or pen.
const calcContainer = document.getElementById('calcContainer');
const calcHeader = document.getElementById('calcHeader');
const toggleCalc = document.getElementById('toggleCalc');
const closeCalc = document.getElementById('closeCalc');

if (calcContainer && toggleCalc && calcHeader) {
    let drag = null;
    const positionKey = 'exam-calculator-ui-<?php echo (int)$exam_subject['exam_subject_id']; ?>';
    function saveCalculatorPosition(open) {
        try {
            sessionStorage.setItem(positionKey, JSON.stringify({
                open, left: calcContainer.style.left, top: calcContainer.style.top
            }));
        } catch (_) {}
    }
    function placeCalculator(left, top) {
        const rect = calcContainer.getBoundingClientRect();
        calcContainer.style.right = 'auto';
        calcContainer.style.bottom = 'auto';
        calcContainer.style.left = Math.max(8, Math.min(left, window.innerWidth - rect.width - 8)) + 'px';
        calcContainer.style.top = Math.max(8, Math.min(top, window.innerHeight - rect.height - 8)) + 'px';
    }
    function setCalculatorOpen(open) {
        calcContainer.style.display = open ? 'block' : 'none';
        toggleCalc.setAttribute('aria-expanded', String(open));
        if (open) {
            if (calcContainer.style.left) {
                const rect = calcContainer.getBoundingClientRect();
                placeCalculator(rect.left, rect.top);
            }
            loadCalculatorLibrary().catch(() => alert('Calculator functions could not load. Check your internet connection.'));
        }
        saveCalculatorPosition(open);
    }
    toggleCalc.addEventListener('click', () => setCalculatorOpen(calcContainer.style.display !== 'block'));
    closeCalc?.addEventListener('click', () => setCalculatorOpen(false));
    calcHeader.addEventListener('pointerdown', e => {
        if (e.target.closest('button') || e.button !== 0) return;
        const rect = calcContainer.getBoundingClientRect();
        drag = { id: e.pointerId, x: e.clientX - rect.left, y: e.clientY - rect.top };
        calcHeader.setPointerCapture(e.pointerId);
    });
    calcHeader.addEventListener('pointermove', e => {
        if (drag && drag.id === e.pointerId) placeCalculator(e.clientX - drag.x, e.clientY - drag.y);
    });
    const stopDrag = () => {
        if (drag) saveCalculatorPosition(true);
        drag = null;
    };
    calcHeader.addEventListener('pointerup', stopDrag);
    calcHeader.addEventListener('pointercancel', stopDrag);
    window.addEventListener('resize', () => {
        if (calcContainer.style.display === 'block' && calcContainer.style.left) {
            const rect = calcContainer.getBoundingClientRect();
            placeCalculator(rect.left, rect.top);
        }
    });
    try {
        const saved = JSON.parse(sessionStorage.getItem(positionKey) || 'null');
        if (saved && /^\d+(?:\.\d+)?px$/.test(saved.left) && /^\d+(?:\.\d+)?px$/.test(saved.top)) {
            calcContainer.style.left = saved.left;
            calcContainer.style.top = saved.top;
            calcContainer.style.right = 'auto';
            calcContainer.style.bottom = 'auto';
        }
        if (saved?.open) setCalculatorOpen(true);
    } catch (_) {}
}
<?php endif; ?>

// Function to navigate to a specific question
function navigateToQuestion(index) {
    // Create a hidden form to submit the navigation request
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = '';
    
    // Add question index input
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'navigate_to';
    input.value = index;
    form.appendChild(input);
    
    // Add current question input to maintain state
    var currentInput = document.createElement('input');
    currentInput.type = 'hidden';
    currentInput.name = 'question_id';
    currentInput.value = document.querySelector('input[name="question_id"]').value;
    form.appendChild(currentInput);
    
    // Add answer if one is selected
    var selectedAnswer = document.querySelector('input[name="answer"]:checked');
    if (selectedAnswer) {
        var answerInput = document.createElement('input');
        answerInput.type = 'hidden';
        answerInput.name = 'answer';
        answerInput.value = selectedAnswer.value;
        form.appendChild(answerInput);
    }
    
    document.body.appendChild(form);
    form.submit();
}

// Add event listeners to navigation buttons
document.addEventListener('DOMContentLoaded', function() {
    var nextButton = document.querySelector('button[name="next"]');
    var previousButton = document.querySelector('button[name="previous"]');
    var submitButton = document.querySelector('button[name="submit_exam"]');
    var form = document.getElementById('questionForm');

    document.querySelectorAll('.option-label input[type="radio"]').forEach(function(option) {
        option.addEventListener('change', function() {
            document.querySelectorAll('.option-label').forEach(function(label) { label.classList.remove('active'); });
            option.closest('.option-label')?.classList.add('active');
            var answerForm = option.form;
            var status = document.getElementById('answerSaveStatus');
            if (!answerForm) return;
            var payload = new FormData(answerForm);
            payload.set('answer', option.value);
            payload.set('save_answer_ajax', '1');
            if (status) status.textContent = 'Saving answer…';
            fetch(window.location.href, { method: 'POST', body: payload, credentials: 'same-origin' })
                .then(function(response) { if (!response.ok) throw new Error('save failed'); return response.json(); })
                .then(function(result) { if (status) status.textContent = result.saved ? 'Answer saved' : 'Could not save answer'; })
                .catch(function() { if (status) status.textContent = 'Answer will save when you continue'; });
        });
    });
    
    if (nextButton) {
        nextButton.addEventListener('click', function(e) {
            // Always allow navigation to next question, no confirmation needed
            // The form will submit normally
        });
    }
    
    if (previousButton) {
        previousButton.addEventListener('click', function(e) {
            // Always allow navigation to previous question, no confirmation needed
            // The form will submit normally
        });
    }
});
</script>
<?php
$showFourFig = ($exam_subject && !empty($mysqli)) ? examToolsGetFourFigure($mysqli, 'subject', (int)$exam_subject['exam_subject_id']) : false;
$fourFigShowFab = true;
$fourFigHasCalc = ($exam_subject && !empty($exam_subject['show_calculator']));
if ($showFourFig) {
    include '../includes/four_figure_table.php';
}
?>
</body>
</html>
