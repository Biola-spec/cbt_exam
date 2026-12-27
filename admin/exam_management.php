<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
require_once '../includes/exam_schedule.php';
require_once '../includes/group_exams.php';
requireLogin();
if (getUserRole() !== 'admin') { http_response_code(403); exit('Forbidden'); }

$mysqli = getDBConnection();
$resitExamManagementFilter = '';
$groupExamManagementFilter = '';
if ($mysqli) {
    $resitColumnCheck = $mysqli->query("SHOW COLUMNS FROM exam_subjects LIKE 'resit_request_id'");
    if ($resitColumnCheck && $resitColumnCheck->num_rows > 0) {
        // Resit groups and their old individual subjects remain in the database
        // for teacher work and historical attempts, but are not managed here.
        $resitExamManagementFilter = " AND NOT EXISTS (
            SELECT 1 FROM exam_subjects resit_es
            WHERE resit_es.exam_id=e.id AND resit_es.resit_request_id IS NOT NULL
        )";
    }
    // Group exams wrap individual class exam_subjects — keep all exams visible here
    // so other classes whose subjects were NOT grouped remain manageable normally.
}
$resitExamManagementFilter .= $groupExamManagementFilter;
$resultSessions = [];
if ($mysqli) {
    $sessionResult = $mysqli->query('SELECT id, name, is_current FROM academic_sessions ORDER BY is_current DESC, name DESC');
    if ($sessionResult) while ($sessionRow = $sessionResult->fetch_assoc()) $resultSessions[] = $sessionRow;
}

if (isset($_GET['action']) && $_GET['action'] === 'get_result_components') {
    header('Content-Type: application/json');
    $sessionId = (int)($_GET['session_id'] ?? 0);
    $classId = (int)($_GET['class_id'] ?? 0);
    $components = [];
    if ($mysqli && $sessionId > 0) {
        if ($classId > 0) {
            $stmt = $mysqli->prepare('SELECT ca_count, exam_count FROM class_result_settings WHERE class_id=? AND session_id=?');
            $stmt->bind_param('ii', $classId, $sessionId);
            $stmt->execute();
            $settings = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$settings) $settings = ['ca_count' => 3, 'exam_count' => 1];
            $customLabels = [];
            $stmt = $mysqli->prepare('SELECT component_type, component_number, label FROM class_result_component_names WHERE class_id=? AND session_id=?');
            $stmt->bind_param('ii', $classId, $sessionId);
            $stmt->execute();
            $labelRows = $stmt->get_result();
            while ($labelRow = $labelRows->fetch_assoc()) $customLabels[$labelRow['component_type']][(int)$labelRow['component_number']] = $labelRow['label'];
            $stmt->close();
        } else {
            $stmt = $mysqli->prepare('SELECT MAX(crs.ca_count) AS ca_count, MAX(crs.exam_count) AS exam_count FROM academic_sessions a LEFT JOIN class_result_settings crs ON crs.session_id=a.id WHERE a.id=? GROUP BY a.id');
            $stmt->bind_param('i', $sessionId);
            $stmt->execute();
            $settings = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $customLabels = [];
        }
        if ($settings) {
            $counts = ['ca' => $settings['ca_count'] === null ? 3 : (int)$settings['ca_count'], 'exam' => $settings['exam_count'] === null ? 1 : (int)$settings['exam_count']];
            foreach ($counts as $type => $count) {
                for ($number = 1; $number <= $count; $number++) {
                    $defaultLabel = ($type === 'ca' ? 'CA ' : 'Exam ') . $number;
                    $components[] = [
                        'value' => $type . ':' . $number,
                        'label' => $customLabels[$type][$number] ?? $defaultLabel,
                    ];
                }
            }
        }
    }
    echo json_encode($components);
    exit();
}

function examResultComponentAvailableForClass(mysqli $mysqli, int $classId, int $sessionId, string $type, int $number): bool {
    if ($classId < 1 || $sessionId < 1 || !in_array($type, ['ca', 'exam'], true)) return false;
    $stmt = $mysqli->prepare('SELECT ca_count, exam_count FROM class_result_settings WHERE class_id=? AND session_id=?');
    $stmt->bind_param('ii', $classId, $sessionId);
    $stmt->execute();
    $settings = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $default = $type === 'ca' ? 3 : 1;
    $count = $settings ? (int)$settings[$type . '_count'] : $default;
    return $number >= 1 && $number <= $count;
}

function parseExamResultComponent($value): array {
    $parts = explode(':', (string)$value, 2);
    return [isset($parts[0]) ? (string)$parts[0] : '', isset($parts[1]) ? (int)$parts[1] : 0];
}

// Handle AJAX request for subjects based on class
if (isset($_GET['action']) && $_GET['action'] == 'get_subjects' && isset($_GET['class_id'])) {
    header('Content-Type: application/json');
    $class_id = (int)$_GET['class_id'];
    $subjects = [];
    
    if ($class_id > 0) {
        try {
            if ($mysqli) {
                $stmt = $mysqli->prepare("SELECT s.id, s.name 
                                         FROM subjects s
                                         JOIN subject_class_link scl ON s.id = scl.subject_id
                                         WHERE scl.class_id = ?
                                         ORDER BY s.name");
                $stmt->bind_param("i", $class_id);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $subjects[] = $row;
                }
                $stmt->close();
            }
        } catch (Exception $e) {
            // Return empty array on error
        }
    }
    
    echo json_encode($subjects);
    exit();
}

$message = '';
$exams = [];
$classes = [];
$subjects = [];

try {
    $mysqli = getDBConnection();
    if ($mysqli) {
            // Refresh exams list
            $stmt = $mysqli->prepare("SELECT e.id, e.title, e.academic_session, e.result_session_id, e.result_term, e.result_component_type, e.result_component_number, e.description, e.is_published, e.published_at, e.created_by, e.created_at FROM exams e WHERE NOT EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id) {$resitExamManagementFilter} ORDER BY e.created_at DESC");
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $exams[] = $row;
        }
        $stmt->close();
        
        // Load classes
        $stmt = $mysqli->prepare("SELECT id, name FROM classes ORDER BY name");
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $classes[] = $row;
        }
        $stmt->close();
        
        // Load subjects that are linked to at least one class
        $stmt = $mysqli->prepare("SELECT DISTINCT s.id, s.name 
                                 FROM subjects s
                                 JOIN subject_class_link scl ON s.id = scl.subject_id
                                 ORDER BY s.name");
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $subjects[] = $row;
        }
        $stmt->close();
    }
} catch (Exception $e) {
    $message = 'Error loading data: ' . $e->getMessage();
}


// Handle creation of new exam
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'create') {
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $academic_session = trim($_POST['academic_session'] ?? '');
    $result_term = (int)($_POST['result_term'] ?? 0);
    $validSessionNames = array_column($resultSessions, 'name');
    if ($academic_session === '' || !in_array($academic_session, $validSessionNames, true)) $academic_session = null;
    if (!empty($title) && $result_term >= 1 && $result_term <= 3) {
        $createTransaction = false;
        try {
            if ($mysqli) {
                $user_id = getUserId();
                if ($user_id) {
                    $mysqli->begin_transaction();
                    $createTransaction = true;
                    $stmt = $mysqli->prepare('INSERT INTO exams (title, academic_session, result_term, description, created_by) VALUES (?, ?, ?, ?, ?)');
                    $stmt->bind_param('ssisi', $title, $academic_session, $result_term, $description, $user_id);
                    $stmt->execute();
                    $stmt->close();
                    $mysqli->commit();
                    $createTransaction = false;
                    $message = 'Exam created. Add its class subjects and set an access schedule for each subject.';
                } else {
                    $message = 'Error: User not found in database';
                }
                
                // Refresh exams list
                $stmt = $mysqli->prepare("SELECT e.id, e.title, e.academic_session, e.result_session_id, e.result_term, e.result_component_type, e.result_component_number, e.description, e.is_published, e.published_at, e.created_by, e.created_at FROM exams e WHERE NOT EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id) {$resitExamManagementFilter} ORDER BY e.created_at DESC");
                $stmt->execute();
                $result = $stmt->get_result();
                $exams = [];
                while ($row = $result->fetch_assoc()) {
                    $exams[] = $row;
                }
                $stmt->close();
            }
        } catch (Exception $e) {
            if ($mysqli && $createTransaction) $mysqli->rollback();
            $message = 'Error creating exam: ' . $e->getMessage();
        }
    } else {
        $message = empty($title) ? 'Exam title is required' : 'Select a valid term for the exam';
    }
}

// Handle updating of exam title and description
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'edit_exam') {
    $exam_id = (int)$_POST['exam_id'];
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $academic_session = trim($_POST['academic_session'] ?? '');
    $result_term = (int)($_POST['result_term'] ?? 0);
    $validSessionNames = array_column($resultSessions, 'name');
    if ($academic_session === '' || !in_array($academic_session, $validSessionNames, true)) $academic_session = null;
    
    if ($exam_id > 0 && !empty($title) && $result_term >= 1 && $result_term <= 3) {
        try {
            if ($mysqli) {
                $stmt = $mysqli->prepare("UPDATE exams SET title = ?, academic_session = ?, result_term = ?, description = ? WHERE id = ?");
                $stmt->bind_param("ssisi", $title, $academic_session, $result_term, $description, $exam_id);
                $stmt->execute();
                $stmt->close();
                $message = 'Exam updated successfully';
                
                // Refresh exams list
                $stmt = $mysqli->prepare("SELECT e.id, e.title, e.academic_session, e.result_session_id, e.result_term, e.result_component_type, e.result_component_number, e.description, e.is_published, e.published_at, e.created_by, e.created_at FROM exams e WHERE NOT EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id) {$resitExamManagementFilter} ORDER BY e.created_at DESC");
                $stmt->execute();
                $result = $stmt->get_result();
                $exams = [];
                while ($row = $result->fetch_assoc()) {
                    $exams[] = $row;
                }
                $stmt->close();
            }
        } catch (Exception $e) {
            $message = 'Error updating exam: ' . $e->getMessage();
        }
    } else {
        $message = 'Exam title is required';
    }
}

// Handle adding subject to exam
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'add_subject') {
    $exam_id = $_POST['exam_id'];
    $class_id = $_POST['class_id'];
    $subject_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['subject_ids'] ?? ($_POST['subject_id'] ?? []))))));
    // Use default time limit from school configuration if not provided
    $time_limit = isset($_POST['time_limit']) ? (int)$_POST['time_limit'] : 60;
    
    if ($mysqli && !empty($exam_id) && !empty($class_id) && !empty($subject_ids)) {
        try {
            $availability_start = parseExamScheduleFields($_POST['availability_start_date'] ?? '', $_POST['availability_start_time'] ?? '', true);
            $availability_end = parseExamScheduleFields($_POST['availability_end_date'] ?? '', $_POST['availability_end_time'] ?? '', true);
            if ($availability_end <= $availability_start) throw new InvalidArgumentException('The subject end date and time must be after its start date and time.');
            $mysqli = getDBConnection();
            if ($mysqli) {
                $mysqli->begin_transaction();
                $exists = $mysqli->prepare('SELECT 1 FROM subject_class_link WHERE class_id=? AND subject_id=?');
                $check = $mysqli->prepare('SELECT 1 FROM exam_subjects WHERE exam_id=? AND class_id=? AND subject_id=?');
                $insert = $mysqli->prepare('INSERT INTO exam_subjects (exam_id,class_id,subject_id,time_limit,availability_start,availability_end) VALUES (?,?,?,?,?,?)');
                $added = 0; $skipped = 0;
                foreach ($subject_ids as $subject_id) {
                    $exists->bind_param('ii', $class_id, $subject_id); $exists->execute();
                    if (!$exists->get_result()->fetch_row()) { $skipped++; continue; }
                    $check->bind_param('iii', $exam_id, $class_id, $subject_id); $check->execute();
                    if ($check->get_result()->fetch_row()) { $skipped++; continue; }
                    $insert->bind_param('iiiiss', $exam_id, $class_id, $subject_id, $time_limit, $availability_start, $availability_end); $insert->execute(); $added++;
                }
                $exists->close(); $check->close(); $insert->close();
                $mysqli->commit();
                $message = $added . ' subject(s) added with the selected access window.' . ($skipped ? " $skipped already added or not linked to this class." : '') . ' You can edit each subject schedule separately.';
            }
        } catch (Exception $e) {
            $message = 'Error adding subject to exam: ' . $e->getMessage();
        }
    } else {
        $message = 'Please select a class, at least one subject, and a valid access window.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'link_class_result_component' && !isset($_POST['clear_class_result_component'])) {
    $examId = (int)($_POST['exam_id'] ?? 0);
    $classId = (int)($_POST['class_id'] ?? 0);
    $sessionId = (int)($_POST['result_session_id'] ?? 0);
    $termValue = (int)($_POST['result_term'] ?? 0);
    [$componentType, $componentNumber] = parseExamResultComponent($_POST['result_component'] ?? '');
    if ($mysqli && $examId > 0 && $classId > 0 && $termValue >= 1 && $termValue <= 3 && examResultComponentAvailableForClass($mysqli, $classId, $sessionId, $componentType, $componentNumber)) {
        $stmt = $mysqli->prepare('SELECT 1 FROM exam_subjects WHERE exam_id=? AND class_id=? LIMIT 1');
        $stmt->bind_param('ii', $examId, $classId);
        $stmt->execute();
        $classIsInExam = (bool)$stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($classIsInExam) {
            $stmt = $mysqli->prepare('INSERT INTO exam_class_result_links (exam_id,class_id,result_session_id,result_term,result_component_type,result_component_number) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE result_session_id=VALUES(result_session_id),result_term=VALUES(result_term),result_component_type=VALUES(result_component_type),result_component_number=VALUES(result_component_number)');
            $stmt->bind_param('iiiisi', $examId, $classId, $sessionId, $termValue, $componentType, $componentNumber);
            $stmt->execute();
            $stmt->close();
            $message = 'Report-card component link saved. Teachers enter term scores manually on the term score sheet.';
        } else {
            $message = 'Add a subject for this class to the exam before setting a class-specific component.';
        }
    } else {
        $message = 'That component is not configured for the selected class and session.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['clear_class_result_component'] ?? '') === '1') {
    $examId = (int)($_POST['exam_id'] ?? 0);
    $classId = (int)($_POST['class_id'] ?? 0);
    if ($mysqli && $examId > 0 && $classId > 0) {
        $stmt = $mysqli->prepare('DELETE FROM exam_class_result_links WHERE exam_id=? AND class_id=?');
        $stmt->bind_param('ii', $examId, $classId);
        $stmt->execute();
        $stmt->close();
        $message = 'The class report-card link was cleared. Term scores remain manually entered by teachers.';
    }
}

// Handle updating time limit for existing exam subject
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'update_time_limit') {
    $exam_subject_id = (int)($_POST['exam_subject_id'] ?? 0);
    // Use default time limit from school configuration if not provided
    $time_limit = isset($_POST['time_limit']) ? (int)$_POST['time_limit'] : 60;
    
    if ($exam_subject_id > 0 && $time_limit >= 1 && $time_limit <= 300) {
        try {
            $scheduleFields = [
                trim((string)($_POST['availability_start_date'] ?? '')),
                trim((string)($_POST['availability_start_time'] ?? '')),
                trim((string)($_POST['availability_end_date'] ?? '')),
                trim((string)($_POST['availability_end_time'] ?? '')),
            ];
            $scheduleProvided = count(array_filter($scheduleFields, static function ($value) { return $value !== ''; })) > 0;
            $mysqli = getDBConnection();
            if ($mysqli) {
                if ($scheduleProvided) {
                    $availability_start = parseExamScheduleFields($scheduleFields[0], $scheduleFields[1], true);
                    $availability_end = parseExamScheduleFields($scheduleFields[2], $scheduleFields[3], true);
                    if ($availability_end <= $availability_start) throw new InvalidArgumentException('The subject end date and time must be after the start date and time.');
                    $stmt = $mysqli->prepare("UPDATE exam_subjects SET time_limit = ?, availability_start = ?, availability_end = ? WHERE id = ?");
                    $stmt->bind_param("issi", $time_limit, $availability_start, $availability_end, $exam_subject_id);
                } else {
                    $stmt = $mysqli->prepare("UPDATE exam_subjects SET time_limit = ? WHERE id = ?");
                    $stmt->bind_param("ii", $time_limit, $exam_subject_id);
                }
                $stmt->execute();
                $stmt->close();
                $message = $scheduleProvided ? 'Subject time limit and access schedule updated successfully.' : 'Subject time limit updated successfully.';
            }
        } catch (Exception $e) {
            $message = 'Error updating subject settings: ' . $e->getMessage();
        }
    } else {
        $message = 'Enter a valid time limit between 1 and 300 minutes.';
    }
}

// Handle publish/unpublish exam
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'publish') {
    $exam_id = $_POST['exam_id'];
    $is_published = $_POST['is_published'];
    
    try {
        $mysqli = getDBConnection();
        if ($mysqli) {
            if ($is_published) {
                // Unpublish exam
                $stmt = $mysqli->prepare("UPDATE exams SET is_published = 0, published_at = NULL WHERE id = ?");
                $stmt->bind_param("i", $exam_id);
                $stmt->execute();
                $stmt->close();
                $message = 'Exam unpublished successfully';
            } else {
                // Publish exam
                $stmt = $mysqli->prepare("UPDATE exams SET is_published = 1, published_at = NOW() WHERE id = ?");
                $stmt->bind_param("i", $exam_id);
                $stmt->execute();
                $stmt->close();
                $message = 'Exam published successfully';
            }
            
            // Refresh exams list
            $stmt = $mysqli->prepare("SELECT e.id, e.title, e.academic_session, e.result_session_id, e.result_term, e.result_component_type, e.result_component_number, e.description, e.is_published, e.published_at, e.created_by, e.created_at FROM exams e WHERE NOT EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id) {$resitExamManagementFilter} ORDER BY e.created_at DESC");
            $stmt->execute();
            $result = $stmt->get_result();
            $exams = [];
            while ($row = $result->fetch_assoc()) {
                $exams[] = $row;
            }
            $stmt->close();
        }
    } catch (Exception $e) {
        $message = 'Error updating exam status: ' . $e->getMessage();
    }
}

// Handle publish/unpublish exam subject
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'publish_all_subjects') {
    $examId = (int)($_POST['exam_id'] ?? 0);
    $publish = (int)($_POST['publish'] ?? 0) === 1;
    if ($mysqli && $examId > 0) {
        $stmt = $mysqli->prepare($publish
            ? 'UPDATE exam_subjects SET is_published=1, published_at=COALESCE(published_at,NOW()) WHERE exam_id=?'
            : 'UPDATE exam_subjects SET is_published=0, published_at=NULL WHERE exam_id=?');
        $stmt->bind_param('i', $examId);
        $stmt->execute();
        $changed = $stmt->affected_rows;
        $stmt->close();
        $message = $publish ? 'All subjects in this exam are published.' : 'All subjects in this exam are unpublished.';
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'publish_subject') {
    $exam_subject_id = $_POST['exam_subject_id'];
    $is_published = $_POST['is_published'];
    
    try {
        $mysqli = getDBConnection();
        if ($mysqli) {
            if ($is_published) {
                // Unpublish exam subject
                $stmt = $mysqli->prepare("UPDATE exam_subjects SET is_published = 0, published_at = NULL WHERE id = ?");
                $stmt->bind_param("i", $exam_subject_id);
                $stmt->execute();
                $stmt->close();
                $message = 'Subject unpublished successfully';
            } else {
                // Publish exam subject
                $stmt = $mysqli->prepare("UPDATE exam_subjects SET is_published = 1, published_at = NOW() WHERE id = ?");
                $stmt->bind_param("i", $exam_subject_id);
                $stmt->execute();
                $stmt->close();
                $message = 'Subject published successfully';
            }
        }
    } catch (Exception $e) {
        $message = 'Error updating subject status: ' . $e->getMessage();
    }
}

// Handle deletion of exam subject
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete_subject') {
    $exam_subject_id = $_POST['exam_subject_id'];
    
    try {
        $mysqli = getDBConnection();
        if ($mysqli) {
            $stmt = $mysqli->prepare("DELETE FROM exam_subjects WHERE id = ?");
            $stmt->bind_param("i", $exam_subject_id);
            $stmt->execute();
            $stmt->close();
            $message = 'Subject removed from exam successfully';
        }
    } catch (Exception $e) {
        $message = 'Error removing subject from exam: ' . $e->getMessage();
    }
}

// Handle deletion of exam
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete') {
    $exam_id = $_POST['exam_id'];
    
    try {
        $mysqli = getDBConnection();
        if ($mysqli) {
            // First delete all exam_subjects for this exam
            $stmt = $mysqli->prepare("DELETE FROM exam_subjects WHERE exam_id = ?");
            $stmt->bind_param("i", $exam_id);
            $stmt->execute();
            $stmt->close();
            
            // Then delete the exam
            $stmt = $mysqli->prepare("DELETE FROM exams WHERE id = ?");
            $stmt->bind_param("i", $exam_id);
            $stmt->execute();
            $stmt->close();
            
            $message = 'Exam deleted successfully';
            
            // Refresh exams list
            $stmt = $mysqli->prepare("SELECT e.id, e.title, e.academic_session, e.result_session_id, e.result_term, e.result_component_type, e.result_component_number, e.description, e.is_published, e.published_at, e.created_by, e.created_at FROM exams e WHERE NOT EXISTS (SELECT 1 FROM entrance_exams ee JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE es.exam_id=e.id) {$resitExamManagementFilter} ORDER BY e.created_at DESC");
            $stmt->execute();
            $result = $stmt->get_result();
            $exams = [];
            while ($row = $result->fetch_assoc()) {
                $exams[] = $row;
            }
            $stmt->close();
        }
    } catch (Exception $e) {
        $message = 'Error deleting exam: ' . $e->getMessage();
    }
}

// Handle toggle subject calculator
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'toggle_subject_calculator') {
    $exam_subject_id = (int)$_POST['exam_subject_id'];
    $show_calculator = (int)$_POST['show_calculator'];
    
    try {
        $mysqli = getDBConnection();
        if ($mysqli) {
            $stmt = $mysqli->prepare("UPDATE exam_subjects SET show_calculator = ? WHERE id = ?");
            $stmt->bind_param("ii", $show_calculator, $exam_subject_id);
            $stmt->execute();
            $stmt->close();
            $message = 'Subject calculator setting updated successfully';
        }
    } catch (Exception $e) {
        $message = 'Error updating subject calculator setting: ' . $e->getMessage();
    }
}

// --- IN-PLACE GROUP EXAM HANDLERS (under each exam & class) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mysqli && groupExamTablesReady($mysqli)) {
    $gAction = (string)($_POST['action'] ?? '');

    if ($gAction === 'create_class_group') {
        $gExamId = (int)($_POST['exam_id'] ?? 0);
        $gClassId = (int)($_POST['class_id'] ?? 0);
        $gTitle = trim((string)($_POST['group_title'] ?? ''));
        $gDesc = trim((string)($_POST['group_description'] ?? ''));
        $gDuration = (int)($_POST['duration_minutes'] ?? 0);
        $gCalc = isset($_POST['show_calculator']) ? 1 : 0;
        $gEnabled = isset($_POST['is_enabled']) ? 1 : 0;
        $selectedEs = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['exam_subject_ids'] ?? [])))));
        $postedCounts = (array)($_POST['question_counts'] ?? []);
        $postedOrders = (array)($_POST['tab_orders'] ?? []);

        try {
            if ($gTitle === '') throw new InvalidArgumentException('Enter a name for this group.');
            if ($gClassId <= 0 || $gExamId <= 0) throw new InvalidArgumentException('Invalid exam or class.');
            if ($gDuration < 1 || $gDuration > 600) throw new InvalidArgumentException('Duration must be between 1 and 600 minutes.');
            if (count($selectedEs) < 2) throw new InvalidArgumentException('Select at least 2 subjects to move into the group.');

            $gStart = parseExamScheduleFields($_POST['start_date'] ?? '', $_POST['start_time'] ?? '', true);
            $gEnd = parseExamScheduleFields($_POST['end_date'] ?? '', $_POST['end_time'] ?? '', true);
            if ($gEnd <= $gStart) throw new InvalidArgumentException('End date and time must be after start date and time.');

            $chk = $mysqli->prepare(
                "SELECT es.id, es.exam_id, es.class_id, s.name AS subject_name,
                        (SELECT egi.group_id FROM exam_group_items egi WHERE egi.exam_subject_id = es.id LIMIT 1) AS existing_group_id
                 FROM exam_subjects es
                 JOIN subjects s ON s.id = es.subject_id
                 WHERE es.id = ? LIMIT 1"
            );
            $specs = [];
            foreach ($selectedEs as $esId) {
                $chk->bind_param('i', $esId);
                $chk->execute();
                $row = $chk->get_result()->fetch_assoc();
                if (!$row || (int)$row['exam_id'] !== $gExamId || (int)$row['class_id'] !== $gClassId) {
                    $chk->close();
                    throw new InvalidArgumentException('One of the selected subjects does not belong to this exam and class.');
                }
                $qCnt = max(1, min(500, (int)($postedCounts[$esId] ?? 1)));
                $tOrd = max(1, (int)($postedOrders[$esId] ?? 1));
                $specs[] = ['es_id' => $esId, 'name' => $row['subject_name'], 'q_count' => $qCnt, 'tab_order' => $tOrd];
            }
            $chk->close();
            usort($specs, static fn($a, $b) => ($a['tab_order'] <=> $b['tab_order']) ?: strcasecmp($a['name'], $b['name']));

            $userId = (int)getUserId();
            $mysqli->begin_transaction();
            $gCodeRaw = groupExamNormalizeCode((string)($_POST['group_code'] ?? ''));
            if ($gCodeRaw !== '') {
                $cChk = $mysqli->prepare('SELECT 1 FROM exam_groups WHERE UPPER(group_code) = ? LIMIT 1');
                $cChk->bind_param('s', $gCodeRaw);
                $cChk->execute();
                if ($cChk->get_result()->fetch_row()) {
                    $cChk->close();
                    throw new InvalidArgumentException("Group code '{$gCodeRaw}' is already in use.");
                }
                $cChk->close();
                $gCode = $gCodeRaw;
            } else {
                $gCode = groupExamGenerateCode($mysqli);
            }
            $insG = $mysqli->prepare(
                'INSERT INTO exam_groups (exam_id, title, group_code, description, class_id, duration_minutes, availability_start, availability_end, show_calculator, is_enabled, created_by)
                 VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insG->bind_param('sssiissiii', $gTitle, $gCode, $gDesc, $gClassId, $gDuration, $gStart, $gEnd, $gCalc, $gEnabled, $userId);
            $insG->execute();
            $newGroupId = (int)$mysqli->insert_id;
            $insG->close();

            $insI = $mysqli->prepare('INSERT INTO exam_group_items (group_id, exam_subject_id, question_count, tab_order) VALUES (?, ?, ?, ?)');
            foreach ($specs as $idx => $sp) {
                $ord = $idx + 1;
                $insI->bind_param('iiii', $newGroupId, $sp['es_id'], $sp['q_count'], $ord);
                $insI->execute();
            }
            $insI->close();
            $mysqli->commit();
            groupExamSyncBackingExam($mysqli, $newGroupId);
            $message = "Group '{$gTitle}' created (Code: {$gCode}) with " . count($specs) . " subject(s) moved in. Students can enter this code in the Subject Code login box or open it from their dashboard.";
        } catch (Throwable $e) {
            try { $mysqli->rollback(); } catch (Throwable $ignored) {}
            $message = 'Error creating group: ' . $e->getMessage();
        }
    } elseif ($gAction === 'move_subject_to_group') {
        $targetGroupId = (int)($_POST['group_id'] ?? 0);
        $esId = (int)($_POST['exam_subject_id'] ?? 0);
        $qCount = max(1, min(500, (int)($_POST['question_count'] ?? 1)));
        try {
            $gStmt = $mysqli->prepare('SELECT id, title, class_id, (SELECT COUNT(*) FROM exam_group_attempts ga WHERE ga.group_id = exam_groups.id) AS att_cnt, (SELECT es.exam_id FROM exam_group_items i JOIN exam_subjects es ON es.id=i.exam_subject_id WHERE i.group_id=exam_groups.id ORDER BY i.tab_order LIMIT 1) AS source_exam_id FROM exam_groups WHERE id = ? LIMIT 1');
            $gStmt->bind_param('i', $targetGroupId);
            $gStmt->execute();
            $grp = $gStmt->get_result()->fetch_assoc();
            $gStmt->close();
            if (!$grp) throw new InvalidArgumentException('Group not found.');
            if ((int)$grp['att_cnt'] > 0) throw new InvalidArgumentException('Cannot move subjects into a group that students have already started.');

            $sStmt = $mysqli->prepare('SELECT class_id, exam_id FROM exam_subjects WHERE id = ? LIMIT 1');
            $sStmt->bind_param('i', $esId);
            $sStmt->execute();
            $sRow = $sStmt->get_result()->fetch_assoc();
            $sStmt->close();
            if (!$sRow || (int)$sRow['class_id'] !== (int)$grp['class_id']) {
                throw new InvalidArgumentException("Subject does not belong to this group's class.");
            }
            if (!empty($grp['source_exam_id']) && (int)$sRow['exam_id'] !== (int)$grp['source_exam_id']) {
                throw new InvalidArgumentException("Subject does not belong to this group's examination.");
            }
            $membership = $mysqli->prepare('SELECT 1 FROM exam_group_items WHERE group_id = ? AND exam_subject_id = ? LIMIT 1');
            $membership->bind_param('ii', $targetGroupId, $esId);
            $membership->execute();
            $alreadyIncluded = (bool)$membership->get_result()->fetch_row();
            $membership->close();
            if ($alreadyIncluded) throw new InvalidArgumentException('This subject is already in the selected group.');

            $oStmt = $mysqli->prepare('SELECT COALESCE(MAX(tab_order), 0) AS mx FROM exam_group_items WHERE group_id = ?');
            $oStmt->bind_param('i', $targetGroupId);
            $oStmt->execute();
            $nextOrd = (int)($oStmt->get_result()->fetch_assoc()['mx'] ?? 0) + 1;
            $oStmt->close();
            $ins = $mysqli->prepare('INSERT INTO exam_group_items (group_id, exam_subject_id, question_count, tab_order) VALUES (?, ?, ?, ?)');
            $ins->bind_param('iiii', $targetGroupId, $esId, $qCount, $nextOrd);
            $ins->execute();
            $ins->close();
            groupExamSyncBackingExam($mysqli, $targetGroupId);
            $message = "Subject added to group '{$grp['title']}'.";
        } catch (Throwable $e) {
            $message = 'Error adding subject to group: ' . $e->getMessage();
        }
    } elseif ($gAction === 'ungroup_subject') {
        $esId = (int)($_POST['exam_subject_id'] ?? 0);
        try {
            $groupId = (int)($_POST['group_id'] ?? 0);
            $fStmt = $mysqli->prepare('SELECT egi.id AS item_id, egi.group_id, (SELECT COUNT(*) FROM exam_group_attempts ga WHERE ga.group_id = egi.group_id) AS att_cnt, (SELECT COUNT(*) FROM exam_group_items x WHERE x.group_id = egi.group_id) AS item_cnt FROM exam_group_items egi WHERE egi.exam_subject_id = ? AND egi.group_id = ? LIMIT 1');
            $fStmt->bind_param('ii', $esId, $groupId);
            $fStmt->execute();
            $found = $fStmt->get_result()->fetch_assoc();
            $fStmt->close();
            if (!$found) throw new InvalidArgumentException('Subject is not in a group.');
            if ((int)$found['att_cnt'] > 0) throw new InvalidArgumentException('Cannot ungroup after students have started this group exam.');
            if ((int)$found['item_cnt'] <= 2) {
                throw new InvalidArgumentException('A group must keep at least 2 subjects. Delete the group to return all its subjects to normal exams.');
            }
            $del = $mysqli->prepare('DELETE FROM exam_group_items WHERE id = ?');
            $del->bind_param('i', $found['item_id']);
            $del->execute();
            $del->close();
            $message = 'Subject removed from the selected group.';
        } catch (Throwable $e) {
            $message = 'Error ungrouping subject: ' . $e->getMessage();
        }
    } elseif ($gAction === 'delete_class_group') {
        $gId = (int)($_POST['group_id'] ?? 0);
        try {
            $aStmt = $mysqli->prepare('SELECT COUNT(*) AS cnt FROM exam_group_attempts WHERE group_id = ?');
            $aStmt->bind_param('i', $gId);
            $aStmt->execute();
            $attCnt = (int)($aStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
            $aStmt->close();
            if ($attCnt > 0) throw new InvalidArgumentException('Cannot delete a group that already has student attempts.');
            $del = $mysqli->prepare('DELETE FROM exam_groups WHERE id = ?');
            $del->bind_param('i', $gId);
            $del->execute();
            $del->close();
            $message = 'Group deleted. All subjects were returned to normal individual exams (no questions were deleted).';
        } catch (Throwable $e) {
            $message = 'Error deleting group: ' . $e->getMessage();
        }
    } elseif ($gAction === 'toggle_class_group_calc') {
        $gId = (int)($_POST['group_id'] ?? 0);
        $val = (int)($_POST['show_calculator'] ?? 0) === 1 ? 1 : 0;
        $upd = $mysqli->prepare('UPDATE exam_groups SET show_calculator = ? WHERE id = ?');
        $upd->bind_param('ii', $val, $gId);
        $upd->execute();
        $upd->close();
        groupExamSyncBackingExam($mysqli, $gId);
        $message = $val ? 'Scientific calculator turned ON for this group.' : 'Scientific calculator turned OFF for this group.';
    } elseif ($gAction === 'update_class_group') {
        $gId = (int)($_POST['group_id'] ?? 0);
        $gTitle = trim((string)($_POST['group_title'] ?? ''));
        $gDuration = (int)($_POST['duration_minutes'] ?? 0);
        $gCalc = isset($_POST['show_calculator']) ? 1 : 0;
        $gEnabled = isset($_POST['is_enabled']) ? 1 : 0;
        $postedCounts = (array)($_POST['question_counts'] ?? []);
        $postedOrders = (array)($_POST['tab_orders'] ?? []);
        try {
            if ($gId <= 0) throw new InvalidArgumentException('Invalid group.');
            if ($gTitle === '') throw new InvalidArgumentException('Enter a name for this group.');
            if ($gDuration < 1 || $gDuration > 600) throw new InvalidArgumentException('Duration must be between 1 and 600 minutes.');
            $gStart = parseExamScheduleFields($_POST['start_date'] ?? '', $_POST['start_time'] ?? '', true);
            $gEnd = parseExamScheduleFields($_POST['end_date'] ?? '', $_POST['end_time'] ?? '', true);
            if ($gEnd <= $gStart) throw new InvalidArgumentException('End date and time must be after start date and time.');

            $aStmt = $mysqli->prepare('SELECT COUNT(*) AS cnt FROM exam_group_attempts WHERE group_id = ?');
            $aStmt->bind_param('i', $gId);
            $aStmt->execute();
            $gLocked = ((int)($aStmt->get_result()->fetch_assoc()['cnt'] ?? 0)) > 0;
            $aStmt->close();

            $mysqli->begin_transaction();
            $gCodeRaw = groupExamNormalizeCode((string)($_POST['group_code'] ?? ''));
            if ($gCodeRaw !== '') {
                $cChk = $mysqli->prepare('SELECT 1 FROM exam_groups WHERE UPPER(group_code) = ? AND id <> ? LIMIT 1');
                $cChk->bind_param('si', $gCodeRaw, $gId);
                $cChk->execute();
                if ($cChk->get_result()->fetch_row()) {
                    $cChk->close();
                    throw new InvalidArgumentException("Group code '{$gCodeRaw}' is already in use by another group.");
                }
                $cChk->close();
                $gCode = $gCodeRaw;
            } else {
                $gCode = groupExamGenerateCode($mysqli);
            }
            $upd = $mysqli->prepare('UPDATE exam_groups SET title = ?, group_code = ?, duration_minutes = ?, availability_start = ?, availability_end = ?, show_calculator = ?, is_enabled = ? WHERE id = ?');
            $upd->bind_param('ssissiii', $gTitle, $gCode, $gDuration, $gStart, $gEnd, $gCalc, $gEnabled, $gId);
            $upd->execute();
            $upd->close();

            if (!$gLocked && !empty($postedCounts)) {
                $updItem = $mysqli->prepare('UPDATE exam_group_items SET question_count = ?, tab_order = ? WHERE id = ? AND group_id = ?');
                foreach ($postedCounts as $itemIdRaw => $cntRaw) {
                    $itemId = (int)$itemIdRaw;
                    $cnt = max(1, min(500, (int)$cntRaw));
                    $ord = max(1, (int)($postedOrders[$itemIdRaw] ?? 1));
                    $updItem->bind_param('iiii', $cnt, $ord, $itemId, $gId);
                    $updItem->execute();
                }
                $updItem->close();
            }

            $addEsIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['add_exam_subject_ids'] ?? [])))));
            if (!$gLocked && !empty($addEsIds)) {
                $clsChk = $mysqli->prepare('SELECT class_id FROM exam_groups WHERE id = ? LIMIT 1');
                $clsChk->bind_param('i', $gId);
                $clsChk->execute();
                $gClassCheck = (int)($clsChk->get_result()->fetch_assoc()['class_id'] ?? 0);
                $clsChk->close();

                $oStmt = $mysqli->prepare('SELECT COALESCE(MAX(tab_order), 0) AS mx FROM exam_group_items WHERE group_id = ?');
                $oStmt->bind_param('i', $gId);
                $oStmt->execute();
                $nextOrd = (int)($oStmt->get_result()->fetch_assoc()['mx'] ?? 0) + 1;
                $oStmt->close();

                $chkEs = $mysqli->prepare("SELECT es.class_id, (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = es.id AND COALESCE(q.question_type, 'objective') = 'objective') AS bank_obj FROM exam_subjects es WHERE es.id = ? LIMIT 1");
                $insAdd = $mysqli->prepare('INSERT IGNORE INTO exam_group_items (group_id, exam_subject_id, question_count, tab_order) VALUES (?, ?, ?, ?)');
                foreach ($addEsIds as $addEsId) {
                    $chkEs->bind_param('i', $addEsId);
                    $chkEs->execute();
                    $esMeta = $chkEs->get_result()->fetch_assoc();
                    if (!$esMeta || (int)$esMeta['class_id'] !== $gClassCheck) continue;
                    $defDraw = max(1, (int)($esMeta['bank_obj'] ?: 40));
                    $insAdd->bind_param('iiii', $gId, $addEsId, $defDraw, $nextOrd);
                    $insAdd->execute();
                    $nextOrd++;
                }
                $chkEs->close();
                $insAdd->close();
            }

            $mysqli->commit();
            groupExamSyncBackingExam($mysqli, $gId);
            $message = "Group '{$gTitle}' updated successfully.";
        } catch (Throwable $e) {
            try { $mysqli->rollback(); } catch (Throwable $ignored) {}
            $message = 'Error updating group: ' . $e->getMessage();
        }
    } elseif ($gAction === 'toggle_class_group_enabled') {
        $gId = (int)($_POST['group_id'] ?? 0);
        $val = (int)($_POST['is_enabled'] ?? 0) === 1 ? 1 : 0;
        $upd = $mysqli->prepare('UPDATE exam_groups SET is_enabled = ? WHERE id = ?');
        $upd->bind_param('ii', $val, $gId);
        $upd->execute();
        $upd->close();
        groupExamSyncBackingExam($mysqli, $gId);
        $message = $val ? 'Group enabled — follows start/end schedule automatically.' : 'Group paused.';
    }
}
?>
<h5><i class="fas fa-file-alt me-2"></i>Exam Management</h5>

<?php if ($message): ?>
    <div class="alert alert-info alert-dismissible fade show" role="alert">
        <?php echo htmlspecialchars($message); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- Information Panel -->
<div class="card mb-4 bg-light">
    <div class="card-body">
        <h6><i class="fas fa-info-circle me-2"></i>How Exam Management Works</h6>
        <p class="mb-2">To make exams available to teachers:</p>
        <ol class="mb-0">
            <li>Create the exam</li>
            <li>Add class subjects and set their access windows individually</li>
            <li>Link a report-card component for each class, then publish the subjects</li>
        </ol>
        <p class="mb-0 mt-2"><strong>Note:</strong> Each class and subject has its own student access window. Existing subjects without a schedule keep their current availability until an admin sets one. To let a class take multiple subjects together in tabs under one shared timer, expand an exam and click <strong>Create Group</strong> next to that class.</p>
    </div>
</div>

<!-- Add Exam Form -->
<div class="card mb-4">
    <div class="card-header">
        <h6 class="mb-0"><i class="fas fa-plus-circle me-2"></i>Create New Exam</h6>
    </div>
    <div class="card-body">
        <form method="POST">
            <input type="hidden" name="action" value="create">
            <div class="row">
                <div class="col-md-4">
                    <div class="mb-3">
                        <label for="title" class="form-label">Exam Title</label>
                        <input type="text" class="form-control" id="title" name="title" required>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="mb-3">
                        <label for="description" class="form-label">Description</label>
                        <input type="text" class="form-control" id="description" name="description">
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="mb-3">
                        <label for="academic_session" class="form-label">Academic Session</label>
                        <select class="form-select" id="academic_session" name="academic_session" required>
                            <option value="">Select academic session</option>
                            <?php foreach ($resultSessions as $session): ?>
                                <option value="<?php echo htmlspecialchars($session['name'], ENT_QUOTES); ?>" <?php echo !empty($session['is_current']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($session['name']); ?><?php echo !empty($session['is_current']) ? ' (Current)' : ''; ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Choose a session configured in Academic Sessions.</div>
                    </div>
                </div>
                                <div class="col-md-4">
                                    <div class="mb-3">
                                        <label for="result_term" class="form-label">Term</label>
                                        <select class="form-select" id="result_term" name="result_term" required>
                                            <option value="">Select term</option>
                                            <option value="1">First term</option>
                                            <option value="2">2nd Term</option>
                                            <option value="3">3rd Term</option>
                                        </select>
                                    </div>
                                </div>
            </div>
            <button type="submit" class="btn btn-primary">
                <i class="fas fa-plus me-1"></i> Create Exam
            </button>
        </form>
    </div>
</div>

<!-- Exams List -->
<div class="card">
    <div class="card-header">
        <h6 class="mb-0"><i class="fas fa-list me-2"></i>Existing Exams (<?php echo count($exams); ?>)</h6>
    </div>
    <div class="card-body">
        <?php if (count($exams) > 0): ?>
            <div class="accordion" id="examsAccordion">
                <?php foreach ($exams as $exam): ?>
                    <div class="accordion-item">
                        <h2 class="accordion-header" id="heading<?php echo $exam['id']; ?>">
                            <button class="accordion-button <?php echo $exam === reset($exams) ? '' : 'collapsed'; ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapse<?php echo $exam['id']; ?>" aria-expanded="<?php echo $exam === reset($exams) ? 'true' : 'false'; ?>" aria-controls="collapse<?php echo $exam['id']; ?>">
                                <div class="d-flex justify-content-between align-items-center w-100">
                                    <span>
                                        <strong><?php echo htmlspecialchars($exam['title']); ?></strong>
                                        <?php if (!empty($exam['academic_session'])): ?>
                                            <span class="badge bg-info ms-2"><?php echo htmlspecialchars($exam['academic_session']); ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary ms-2">No session</span>
                                        <?php endif; ?>
                                        <?php $examTermLabels = [1 => 'First term', 2 => '2nd Term', 3 => '3rd Term']; ?>
                                        <span class="badge bg-primary ms-1"><?php echo htmlspecialchars($examTermLabels[(int)($exam['result_term'] ?? 0)] ?? 'No term'); ?></span>
                                    </span>
                                    <span>
                                        <?php if ($exam['is_published']): ?>
                                            <span class="badge bg-success">Published</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning">Draft</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </button>
                        </h2>
                        <div id="collapse<?php echo $exam['id']; ?>" class="accordion-collapse collapse <?php echo $exam === reset($exams) ? 'show' : ''; ?>" aria-labelledby="heading<?php echo $exam['id']; ?>" data-bs-parent="#examsAccordion">
                            <div class="accordion-body">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <div class="d-flex align-items-center">
                                        <small class="text-muted">
                                            <?php if ($exam['is_published']): ?>
                                                Published: <?php echo date('M j, Y g:i A', strtotime($exam['published_at'])); ?>
                                            <?php else: ?>
                                                Created: <?php echo date('M j, Y g:i A', strtotime($exam['created_at'])); ?>
                                            <?php endif; ?>
                                        </small>
                                    </div>
                                    <div>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="action" value="publish">
                                            <input type="hidden" name="exam_id" value="<?php echo $exam['id']; ?>">
                                            <input type="hidden" name="is_published" value="<?php echo $exam['is_published'] ? '1' : '0'; ?>">
                                            <button type="submit" class="btn btn-<?php echo $exam['is_published'] ? 'warning' : 'success'; ?> btn-sm">
                                                <i class="fas fa-<?php echo $exam['is_published'] ? 'eye-slash' : 'eye'; ?> me-1"></i>
                                                <?php echo $exam['is_published'] ? 'Unpublish' : 'Publish'; ?>
                                            </button>
                                        </form>
                                        <form method="POST" class="d-inline" data-confirm="Are you sure you want to delete this exam and all its subjects?">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="exam_id" value="<?php echo $exam['id']; ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">
                                                <i class="fas fa-trash me-1"></i> Delete
                                            </button>
                                        </form>
                                        <!-- Edit Exam Button -->
                                        <button type="button" class="btn btn-primary btn-sm ms-1" data-bs-toggle="modal" data-bs-target="#editExamModal<?php echo $exam['id']; ?>">
                                            <i class="fas fa-edit me-1"></i> Edit
                                        </button>
                                    </div>
                                </div>

                                <?php
                                $examClassMappings = [];
                                $classMapStmt = $mysqli->prepare('SELECT DISTINCT c.id AS class_id, c.name AS class_name, ecl.result_session_id AS override_session_id, ecl.result_term AS override_term, ecl.result_component_type AS override_component_type, ecl.result_component_number AS override_component_number FROM exam_subjects es JOIN classes c ON c.id=es.class_id LEFT JOIN exam_class_result_links ecl ON ecl.exam_id=es.exam_id AND ecl.class_id=es.class_id WHERE es.exam_id=? ORDER BY c.name');
                                $classMapStmt->bind_param('i', $exam['id']);
                                $classMapStmt->execute();
                                $classMapResult = $classMapStmt->get_result();
                                while ($classMapRow = $classMapResult->fetch_assoc()) $examClassMappings[] = $classMapRow;
                                $classMapStmt->close();
                                ?>
                                <?php if ($examClassMappings): ?>
                                    <div class="mb-3">
                                        <div class="fw-semibold mb-1">Report-card component by class</div>
                                        <div class="form-text mb-2">Set the session, term and component separately for each class. A class link applies to all subjects in that class. Custom component names and maximum scores come from the class's result settings. Teachers enter term scores manually; CBT scores do not fill or replace them.</div>
                                        <div class="row row-cols-1 row-cols-xl-2 g-2">
                                            <?php foreach ($examClassMappings as $classMapping):
                                                $classLinked = $classMapping['override_session_id'] !== null;
                                                $classSession = $classLinked ? (int)$classMapping['override_session_id'] : 0;
                                                $classTerm = $classLinked ? (int)$classMapping['override_term'] : 1;
                                                $classComponent = $classLinked ? ($classMapping['override_component_type'] . ':' . $classMapping['override_component_number']) : '';
                                            ?>
                                                <div class="col">
                                                    <form method="POST" class="result-component-form border rounded p-2 h-100" data-component-select="class_result_component_<?php echo (int)$exam['id']; ?>_<?php echo (int)$classMapping['class_id']; ?>" data-current-component="<?php echo htmlspecialchars($classComponent, ENT_QUOTES); ?>">
                                                        <input type="hidden" name="action" value="link_class_result_component">
                                                        <input type="hidden" name="exam_id" value="<?php echo (int)$exam['id']; ?>">
                                                        <input type="hidden" name="class_id" value="<?php echo (int)$classMapping['class_id']; ?>">
                                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                                            <strong><?php echo htmlspecialchars($classMapping['class_name']); ?></strong>
                                                            <span class="badge bg-<?php echo $classLinked ? 'success' : 'secondary'; ?>"><?php echo $classLinked ? 'Linked' : 'Not linked'; ?></span>
                                                        </div>
                                                        <div class="row g-2">
                                                            <div class="col-5">
                                                                <label class="form-label small mb-1" for="class_result_session_<?php echo (int)$exam['id']; ?>_<?php echo (int)$classMapping['class_id']; ?>">Session</label>
                                                                <select class="form-select form-select-sm result-session-select" id="class_result_session_<?php echo (int)$exam['id']; ?>_<?php echo (int)$classMapping['class_id']; ?>" name="result_session_id" required>
                                                                    <option value="">Select session</option>
                                                                    <?php foreach ($resultSessions as $resultSession): ?>
                                                                        <option value="<?php echo (int)$resultSession['id']; ?>" <?php echo $classSession === (int)$resultSession['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($resultSession['name']); ?></option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            </div>
                                                            <div class="col-3">
                                                                <label class="form-label small mb-1" for="class_result_term_<?php echo (int)$exam['id']; ?>_<?php echo (int)$classMapping['class_id']; ?>">Term</label>
                                                                <select class="form-select form-select-sm" id="class_result_term_<?php echo (int)$exam['id']; ?>_<?php echo (int)$classMapping['class_id']; ?>" name="result_term" required>
                                                                    <?php for ($termOption = 1; $termOption <= 3; $termOption++): ?><option value="<?php echo $termOption; ?>" <?php echo $classTerm === $termOption ? 'selected' : ''; ?>><?php echo htmlspecialchars(termLabel($termOption)); ?></option><?php endfor; ?>
                                                                </select>
                                                            </div>
                                                            <div class="col-4">
                                                                <label class="form-label small mb-1" for="class_result_component_<?php echo (int)$exam['id']; ?>_<?php echo (int)$classMapping['class_id']; ?>">Component</label>
                                                                <select class="form-select form-select-sm result-component-select" id="class_result_component_<?php echo (int)$exam['id']; ?>_<?php echo (int)$classMapping['class_id']; ?>" name="result_component" required disabled><option value="">Loading…</option></select>
                                                            </div>
                                                        </div>
                                                        <div class="d-flex gap-2 mt-2">
                                                            <button type="submit" class="btn btn-sm btn-outline-primary">Save class link</button>
                                                            <?php if ($classLinked): ?><button type="submit" name="clear_class_result_component" value="1" formnovalidate class="btn btn-sm btn-outline-secondary">Clear class link</button><?php endif; ?>
                                                        </div>
                                                    </form>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                
                                <!-- Add Subject to Exam Form -->
                                <div class="card mb-3">
                                    <div class="card-header">
                                        <h6 class="mb-0"><i class="fas fa-plus-circle me-2"></i>Add Subject to Exam</h6>
                                    </div>
                                    <div class="card-body">
                                        <form method="POST">
                                            <input type="hidden" name="action" value="add_subject">
                                            <input type="hidden" name="exam_id" value="<?php echo $exam['id']; ?>">
                                            <div class="row">
                                                <div class="col-md-5">
                                                    <div class="mb-3">
                                                        <label for="class_id_<?php echo $exam['id']; ?>" class="form-label">Class</label>
                                                        <select class="form-select class-select" id="class_id_<?php echo $exam['id']; ?>" name="class_id" data-exam-id="<?php echo $exam['id']; ?>" required>
                                                            <option value="">Select Class</option>
                                                            <?php foreach ($classes as $class): ?>
                                                                <option value="<?php echo $class['id']; ?>"><?php echo htmlspecialchars($class['name']); ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="col-md-5">
                                                    <div class="mb-3">
                                                        <label class="form-label">Subjects</label>
                                                        <div class="subject-select" id="subject_id_<?php echo $exam['id']; ?>" aria-live="polite">
                                                            <span class="text-muted small">Select a class to load subjects.</span>
                                                        </div>
                                                        <div class="form-text">Choose individual subjects or use Select all.</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-2">
                                                    <div class="mb-3">
                                                        <label for="time_limit_<?php echo $exam['id']; ?>" class="form-label">Time (min)</label>
                                                        <input type="number" class="form-control" id="time_limit_<?php echo $exam['id']; ?>" name="time_limit" value="60" min="1" max="300">
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label">Student access window for the selected subjects (WAT)</label>
                                                <div class="row g-2">
                                                    <div class="col-md-6"><div class="input-group"><span class="input-group-text">Starts</span><input type="date" class="form-control" name="availability_start_date" required aria-label="Subject access start date"><input type="time" class="form-control" name="availability_start_time" required aria-label="Subject access start time"></div></div>
                                                    <div class="col-md-6"><div class="input-group"><span class="input-group-text">Ends</span><input type="date" class="form-control" name="availability_end_date" required aria-label="Subject access end date"><input type="time" class="form-control" name="availability_end_time" required aria-label="Subject access end time"></div></div>
                                                </div>
                                                <div class="form-text">This window is applied to every selected subject. You can edit each subject’s schedule separately after adding it.</div>
                                            </div>
                                            <button type="submit" class="btn btn-primary">
                                                <i class="fas fa-plus me-1"></i> Add Subject
                                            </button>
                                        </form>
                                    </div>
                                </div>
                                
                                <!-- Exam Subjects List -->
                                <?php
                                // Get subjects for this exam
                                $exam_subjects = [];
                                if ($mysqli) {
                                    $groupColSelect = groupExamTablesReady($mysqli)
                                        ? ", (SELECT egi_m.group_id FROM exam_group_items egi_m WHERE egi_m.exam_subject_id = es.id LIMIT 1) AS group_id,
                                             (SELECT eg_m.title FROM exam_group_items egi_m JOIN exam_groups eg_m ON eg_m.id = egi_m.group_id WHERE egi_m.exam_subject_id = es.id LIMIT 1) AS group_title,
                                             (SELECT egi_m.question_count FROM exam_group_items egi_m WHERE egi_m.exam_subject_id = es.id LIMIT 1) AS group_question_count,
                                             (SELECT egi_m.tab_order FROM exam_group_items egi_m WHERE egi_m.exam_subject_id = es.id LIMIT 1) AS group_tab_order,
                                             (SELECT COUNT(*) FROM questions q_obj WHERE q_obj.exam_subject_id = es.id AND COALESCE(q_obj.question_type, 'objective') = 'objective') AS bank_objective_count"
                                        : ", NULL AS group_id, NULL AS group_title, NULL AS group_question_count, NULL AS group_tab_order, 0 AS bank_objective_count";
                                    $stmt = $mysqli->prepare("SELECT es.id, es.class_id, es.subject_id, es.time_limit, es.availability_start, es.availability_end, es.show_calculator, es.is_published, es.published_at, es.created_at,
                                                              c.name as class_name, s.name as subject_name{$groupColSelect}
                                                              FROM exam_subjects es
                                                              JOIN classes c ON es.class_id = c.id
                                                              JOIN subjects s ON es.subject_id = s.id
                                                              WHERE es.exam_id = ?
                                                              ORDER BY c.name, s.name");
                                    $stmt->bind_param("i", $exam['id']);
                                    $stmt->execute();
                                    $result = $stmt->get_result();
                                    while ($row = $result->fetch_assoc()) {
                                        $exam_subjects[] = $row;
                                    }
                                    $stmt->close();
                                }
                                $publishedSubjectCount = count(array_filter($exam_subjects, static function ($subject) { return (int)$subject['is_published'] === 1; }));
                                $draftSubjectCount = count($exam_subjects) - $publishedSubjectCount;
                                ?>
                                
                                <?php if (count($exam_subjects) > 0): ?>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                        <div class="me-auto d-flex flex-wrap align-items-center gap-2">
                                            <span class="badge bg-success"><?php echo $publishedSubjectCount; ?> published</span>
                                            <span class="badge bg-secondary"><?php echo $draftSubjectCount; ?> unpublished</span>
                                            <span class="small text-muted">of <?php echo count($exam_subjects); ?> subjects</span>
                                        </div>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="action" value="publish_all_subjects">
                                            <input type="hidden" name="exam_id" value="<?php echo (int)$exam['id']; ?>">
                                            <input type="hidden" name="publish" value="1">
                                            <button type="submit" class="btn btn-sm btn-success" <?php echo $draftSubjectCount === 0 ? 'disabled' : ''; ?>><i class="fas fa-eye me-1"></i><?php echo $draftSubjectCount === 0 ? 'All published' : 'Publish ' . $draftSubjectCount . ' remaining'; ?></button>
                                        </form>
                                        <form method="POST" class="d-inline" data-confirm="Unpublish every subject in this exam?">
                                            <input type="hidden" name="action" value="publish_all_subjects">
                                            <input type="hidden" name="exam_id" value="<?php echo (int)$exam['id']; ?>">
                                            <input type="hidden" name="publish" value="0">
                                            <button type="submit" class="btn btn-sm btn-outline-warning" <?php echo $publishedSubjectCount === 0 ? 'disabled' : ''; ?>><i class="fas fa-eye-slash me-1"></i>Unpublish <?php echo $publishedSubjectCount; ?> published</button>
                                        </form>
                                    </div>
                                    <?php
                                    $examSubjectsByClass = [];
                                    $groupsByClassForExam = [];
                                    $groupReadyHere = groupExamTablesReady($mysqli);
                                    foreach ($exam_subjects as $esItem) {
                                        $cid = (int)$esItem['class_id'];
                                        $examSubjectsByClass[$cid] ??= ['class_id' => $cid, 'class_name' => $esItem['class_name'], 'ungrouped' => [], 'grouped' => []];
                                        if (empty($esItem['group_id'])) $examSubjectsByClass[$cid]['ungrouped'][] = $esItem;
                                    }
                                    if ($groupReadyHere) {
                                        $members = $mysqli->prepare('SELECT es.id, es.exam_id, es.class_id, es.subject_id, s.name AS subject_name, egi.group_id, egi.question_count AS group_question_count, egi.tab_order AS group_tab_order FROM exam_group_items egi JOIN exam_subjects es ON es.id=egi.exam_subject_id JOIN subjects s ON s.id=es.subject_id WHERE es.exam_id=? ORDER BY egi.group_id, egi.tab_order');
                                        $members->bind_param('i', $exam['id']);
                                        $members->execute();
                                        $memberRows = $members->get_result()->fetch_all(MYSQLI_ASSOC);
                                        $members->close();
                                        foreach ($memberRows as $member) {
                                            $cid = (int)$member['class_id'];
                                            $gid = (int)$member['group_id'];
                                            $examSubjectsByClass[$cid]['grouped'][] = $member;
                                            $groupsByClassForExam[$cid][$gid] = $gid;
                                        }
                                    }
                                    $groupMetaMap = [];
                                    if ($groupReadyHere) {
                                        $allGids = [];
                                        foreach ($groupsByClassForExam as $gArr) foreach ($gArr as $gid) $allGids[$gid] = $gid;
                                        if ($allGids) {
                                            $idList = implode(',', array_map('intval', array_values($allGids)));
                                            $gRes = $mysqli->query("SELECT eg.*, (SELECT COUNT(*) FROM exam_group_attempts ga WHERE ga.group_id = eg.id) AS total_attempts FROM exam_groups eg WHERE eg.id IN ({$idList})");
                                            if ($gRes) {
                                                while ($gr = $gRes->fetch_assoc()) {
                                                    $gr['schedule_state'] = groupExamScheduleState($gr);
                                                    $groupMetaMap[(int)$gr['id']] = $gr;
                                                }
                                            }
                                        }
                                    }
                                    ?>
                                    <?php if ($groupReadyHere && !empty($examSubjectsByClass)): ?>
                                        <div class="card border-primary-subtle mb-3">
                                            <div class="card-header bg-light d-flex justify-content-between align-items-center flex-wrap gap-2 py-2">
                                                <span class="fw-semibold small text-primary">
                                                    <i class="fas fa-layer-group me-1"></i>Subject Groups by Class (Students take grouped subjects together in tabs)
                                                </span>
                                                <span class="small text-muted">Ungrouped classes take their exams normally</span>
                                            </div>
                                            <div class="card-body p-2">
                                                <?php foreach ($examSubjectsByClass as $cid => $cData):
                                                    $classGroupIds = $groupsByClassForExam[$cid] ?? [];
                                                    $ungroupedCount = count($cData['ungrouped']);
                                                    $modalId = 'createGroupModal_' . (int)$exam['id'] . '_' . (int)$cid;
                                                ?>
                                                    <div class="border rounded p-2 mb-2 bg-white">
                                                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                                            <div>
                                                                <strong><?php echo htmlspecialchars($cData['class_name']); ?></strong>
                                                                <span class="badge bg-light text-dark border ms-1"><?php echo $ungroupedCount; ?> not grouped</span>
                                                                <?php if (!empty($classGroupIds)): ?>
                                                                    <span class="badge bg-info text-dark ms-1"><?php echo count($classGroupIds); ?> group<?php echo count($classGroupIds) === 1 ? '' : 's'; ?></span>
                                                                    <span class="badge bg-primary ms-1"><?php echo count($cData['grouped']); ?> grouped</span>
                                                                <?php endif; ?>
                                                            </div>
                                                            <?php if (count($cData['ungrouped']) + count(array_unique(array_column($cData['grouped'], 'id'))) >= 2): ?>
                                                                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#<?php echo $modalId; ?>">
                                                                    <i class="fas fa-folder-plus me-1"></i><?php echo !empty($classGroupIds) ? 'Create Another Group' : 'Create Group'; ?>
                                                                </button>
                                                            <?php elseif ($ungroupedCount === 1 && empty($classGroupIds)): ?>
                                                                <span class="small text-muted">Add 1 more subject to create a group</span>
                                                            <?php elseif ($ungroupedCount === 1 && !empty($classGroupIds)): ?>
                                                                <span class="small text-muted">1 ungrouped subject left (move into an existing group or add 1 more)</span>
                                                            <?php endif; ?>
                                                        </div>

                                                        <?php foreach ($classGroupIds as $gid):
                                                            $gm = $groupMetaMap[$gid] ?? null;
                                                            if (!$gm) continue;
                                                            $gLocked = (int)$gm['total_attempts'] > 0;
                                                            $gSubjects = array_values(array_filter($cData['grouped'], static fn($x) => (int)$x['group_id'] === $gid));
                                                            usort($gSubjects, static fn($a, $b) => ((int)$a['group_tab_order'] <=> (int)$b['group_tab_order']));
                                                            $stBadge = match ($gm['schedule_state']) {
                                                                'open' => ['bg-success', 'Open Now'],
                                                                'upcoming' => ['bg-info text-dark', 'Upcoming'],
                                                                'closed' => ['bg-secondary', 'Closed'],
                                                                default => ['bg-warning text-dark', 'Paused'],
                                                            };
                                                        ?>
                                                            <div class="border border-primary-subtle rounded bg-light p-2 mt-2">
                                                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                                                    <div class="small">
                                                                        <?php $dispCode = !empty($gm['group_code']) ? $gm['group_code'] : groupExamEnsureGroupCode($mysqli, $gid); ?>
                                                                        <strong class="text-primary"><i class="fas fa-layer-group me-1"></i><?php echo htmlspecialchars($gm['title']); ?></strong>
                                                                        <span class="badge <?php echo $stBadge[0]; ?> ms-1"><?php echo $stBadge[1]; ?></span>
                                                                        <span class="badge bg-dark ms-1 user-select-all" title="Students enter this code in the Subject Code login box"><i class="fas fa-key me-1"></i>Code: <?php echo htmlspecialchars($dispCode); ?></span>
                                                                        <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-decoration-none" title="Copy group code" onclick="navigator.clipboard?.writeText('<?php echo htmlspecialchars($dispCode, ENT_QUOTES); ?>');this.textContent='Copied!';setTimeout(()=>this.innerHTML='<i class=\'fas fa-copy\'></i>',1500);"><i class="fas fa-copy"></i></button>
                                                                        <span class="text-muted ms-1">
                                                                            <?php echo (int)$gm['duration_minutes']; ?> mins &middot;
                                                                            <?php echo htmlspecialchars(formatExamSchedule($gm['availability_start']) . ' – ' . formatExamSchedule($gm['availability_end']) . ' WAT'); ?> &middot;
                                                                            Calc: <?php echo !empty($gm['show_calculator']) ? 'ON' : 'OFF'; ?>
                                                                        </span>
                                                                    </div>
                                                                    <div class="d-flex gap-1 flex-wrap">
                                                                        <form method="POST" class="d-inline">
                                                                            <input type="hidden" name="action" value="toggle_class_group_calc">
                                                                            <input type="hidden" name="group_id" value="<?php echo $gid; ?>">
                                                                            <input type="hidden" name="show_calculator" value="<?php echo !empty($gm['show_calculator']) ? '0' : '1'; ?>">
                                                                            <button type="submit" class="btn btn-sm btn-outline-secondary py-0 px-2" title="Toggle scientific calculator">
                                                                                <i class="fas fa-calculator me-1"></i><?php echo !empty($gm['show_calculator']) ? 'Calc OFF' : 'Calc ON'; ?>
                                                                            </button>
                                                                        </form>
                                                                        <form method="POST" class="d-inline">
                                                                            <input type="hidden" name="action" value="toggle_class_group_enabled">
                                                                            <input type="hidden" name="group_id" value="<?php echo $gid; ?>">
                                                                            <input type="hidden" name="is_enabled" value="<?php echo !empty($gm['is_enabled']) ? '0' : '1'; ?>">
                                                                            <button type="submit" class="btn btn-sm btn-outline-<?php echo !empty($gm['is_enabled']) ? 'warning' : 'success'; ?> py-0 px-2">
                                                                                <?php echo !empty($gm['is_enabled']) ? 'Pause' : 'Resume'; ?>
                                                                            </button>
                                                                        </form>
                                                                        <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" data-bs-toggle="modal" data-bs-target="#editGroupModal_<?php echo $gid; ?>">Edit</button>
                                                                        <?php if (!$gLocked): ?>
                                                                            <form method="POST" class="d-inline" data-confirm="Delete this group and return its subjects to normal individual exams?">
                                                                                <input type="hidden" name="action" value="delete_class_group">
                                                                                <input type="hidden" name="group_id" value="<?php echo $gid; ?>">
                                                                                <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2" title="Delete group"><i class="fas fa-trash"></i></button>
                                                                            </form>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </div>
                                                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                                                    <?php foreach ($gSubjects as $gs): ?>
                                                                        <div class="bg-white text-dark border rounded d-inline-flex align-items-center flex-wrap gap-2 py-1 px-2 small">
                                                                            <strong><?php echo htmlspecialchars($gs['subject_name']); ?></strong>
                                                                            <span class="text-muted">(<?php echo (int)$gs['group_question_count']; ?>Q)</span>
                                                                            <?php $manageUrl = '../teacher/question_management.php?' . http_build_query(['exam_id'=>(int)$gs['exam_id'], 'class_id'=>(int)$gs['class_id'], 'subject_id'=>(int)$gs['subject_id']]); ?>
                                                                            <a class="btn btn-sm btn-outline-primary py-0" href="<?php echo htmlspecialchars($manageUrl, ENT_QUOTES); ?>">View Questions</a>
                                                                            <a class="btn btn-sm btn-primary py-0" href="<?php echo htmlspecialchars($manageUrl . '&tab=copy', ENT_QUOTES); ?>"><i class="fas fa-copy me-1"></i>Copy Questions</a>
                                                                            <?php if (!$gLocked && count($gSubjects) > 2): ?>
                                                                                <form method="POST" class="d-inline m-0 p-0">
                                                                                    <input type="hidden" name="action" value="ungroup_subject">
                                                                                    <input type="hidden" name="exam_subject_id" value="<?php echo (int)$gs['id']; ?>">
                                                                    <input type="hidden" name="group_id" value="<?php echo $gid; ?>">
                                                                                    <button type="submit" class="btn btn-link btn-sm text-danger p-0 ms-1" style="line-height:1;font-size:.75rem;text-decoration:none;" title="Move out of group">&times;</button>
                                                                                </form>
                                                                            <?php endif; ?>
                                                                        </div>
                                                                    <?php endforeach; ?>
                                                                </div>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <div class="row row-cols-1 row-cols-md-2 g-3">
                                        <?php foreach ($exam_subjects as $exam_subject): ?>
                                            <div class="col">
                                                <div class="card h-100">
                                                    <div class="card-body">
                                                        <h6 class="card-title mb-1">
                                                            <?php echo htmlspecialchars($exam_subject['class_name']); ?>
                                                        </h6>
                                                        <p class="card-text small mb-2"><?php echo htmlspecialchars($exam_subject['subject_name']); ?></p>
                                                        <p class="card-text small mb-2">
                                                            <span class="badge bg-info small"><?php echo $exam_subject['time_limit']; ?> minutes</span>
                                                        </p>
                                                        <p class="card-text small mb-2">
                                                            <i class="fas fa-calendar-alt me-1"></i>
                                                            <?php if (!empty($exam_subject['availability_start']) && !empty($exam_subject['availability_end'])): ?>
                                                                <?php echo htmlspecialchars(formatExamSchedule($exam_subject['availability_start']) . ' – ' . formatExamSchedule($exam_subject['availability_end']) . ' WAT'); ?>
                                                            <?php else: ?>
                                                                No access window set; existing availability is unchanged.
                                                            <?php endif; ?>
                                                        </p>
                                                        <div class="mb-2">
                                                            <?php if ($exam_subject['is_published']): ?>
                                                                <span class="badge bg-success small">Published</span>
                                                                <small class="text-muted d-block"><?php echo date('M j, Y', strtotime($exam_subject['published_at'])); ?></small>
                                                            <?php else: ?>
                                                                <span class="badge bg-warning small">Draft</span>
                                                                <small class="text-muted d-block"><?php echo date('M j, Y', strtotime($exam_subject['created_at'])); ?></small>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if ($groupReadyHere):
                                                            $cid = (int)$exam_subject['class_id'];
                                                            $memberships = array_values(array_filter($examSubjectsByClass[$cid]['grouped'] ?? [], static fn($m) => (int)$m['id'] === (int)$exam_subject['id']));
                                                            $memberIds = array_map(static fn($m) => (int)$m['group_id'], $memberships);
                                                            $targets = array_values(array_filter($groupsByClassForExam[$cid] ?? [], static fn($gid) => !in_array((int)$gid, $memberIds, true) && isset($groupMetaMap[$gid]) && (int)$groupMetaMap[$gid]['total_attempts'] === 0));
                                                        ?>
                                                            <?php foreach ($memberships as $membership): $gid = (int)$membership['group_id']; ?>
                                                                <div class="d-flex justify-content-between align-items-center bg-light border rounded px-2 py-1 mb-2 small">
                                                                    <span class="text-primary fw-semibold"><?php echo htmlspecialchars($groupMetaMap[$gid]['title'] ?? 'Group'); ?> (<?php echo (int)$membership['group_question_count']; ?>Q)</span>
                                                                    <?php if (isset($groupMetaMap[$gid]) && (int)$groupMetaMap[$gid]['total_attempts'] === 0 && count(array_filter($examSubjectsByClass[$cid]['grouped'], static fn($m) => (int)$m['group_id'] === $gid)) > 2): ?>
                                                                        <form method="POST" class="m-0">
                                                                            <input type="hidden" name="action" value="ungroup_subject">
                                                                            <input type="hidden" name="exam_subject_id" value="<?php echo (int)$exam_subject['id']; ?>">
                                                                            <input type="hidden" name="group_id" value="<?php echo $gid; ?>">
                                                                            <button type="submit" class="btn btn-link btn-sm text-danger p-0">Remove</button>
                                                                        </form>
                                                                    <?php endif; ?>
                                                                </div>
                                                            <?php endforeach; ?>
                                                            <?php if ($targets): ?>
                                                                <form method="POST" class="d-flex gap-1 align-items-center mb-2">
                                                                    <input type="hidden" name="action" value="move_subject_to_group">
                                                                    <input type="hidden" name="exam_subject_id" value="<?php echo (int)$exam_subject['id']; ?>">
                                                                    <select name="group_id" class="form-select form-select-sm" required>
                                                                        <option value="">Add to another group...</option>
                                                                        <?php foreach ($targets as $gid): ?>
                                                                            <option value="<?php echo (int)$gid; ?>"><?php echo htmlspecialchars($groupMetaMap[$gid]['title']); ?></option>
                                                                        <?php endforeach; ?>
                                                                    </select>
                                                                    <input type="number" name="question_count" class="form-control form-control-sm" style="width:68px;" min="1" max="500" value="<?php echo max(1, (int)($exam_subject['bank_objective_count'] ?: 40)); ?>" title="Questions to draw">
                                                                    <button type="submit" class="btn btn-sm btn-outline-primary">Add</button>
                                                                </form>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                        <div class="btn-group btn-group-sm w-100" role="group">
                                                            <form method="POST" class="d-inline">
                                                                <input type="hidden" name="action" value="publish_subject">
                                                                <input type="hidden" name="exam_subject_id" value="<?php echo $exam_subject['id']; ?>">
                                                                <input type="hidden" name="is_published" value="<?php echo $exam_subject['is_published'] ? '1' : '0'; ?>">
                                                                <button type="submit" class="btn btn-<?php echo $exam_subject['is_published'] ? 'warning' : 'success'; ?>">
                                                                    <i class="fas fa-<?php echo $exam_subject['is_published'] ? 'eye-slash' : 'eye'; ?> me-1"></i>
                                                                    <?php echo $exam_subject['is_published'] ? 'Unpublish' : 'Publish'; ?>
                                                                </button>
                                                            </form>
                                                            <!-- Edit Time Limit and Subject Schedule Button -->
                                                            <button type="button" class="btn btn-info" data-bs-toggle="modal" data-bs-target="#editTimeLimitModal<?php echo $exam_subject['id']; ?>">
                                                                <i class="fas fa-clock me-1"></i> Time &amp; Schedule
                                                            </button>
                                                            <form method="POST" class="d-inline" data-confirm="Are you sure you want to remove this subject from the exam?">
                                                                <input type="hidden" name="action" value="delete_subject">
                                                                <input type="hidden" name="exam_subject_id" value="<?php echo $exam_subject['id']; ?>">
                                                                <button type="submit" class="btn btn-danger">
                                                                    <i class="fas fa-trash me-1"></i> Remove
                                                                </button>
                                                            </form>
                                                            <form method="POST" class="d-inline ms-1">
                                                                <input type="hidden" name="action" value="toggle_subject_calculator">
                                                                <input type="hidden" name="exam_subject_id" value="<?php echo $exam_subject['id']; ?>">
                                                                <input type="hidden" name="show_calculator" value="<?php echo $exam_subject['show_calculator'] ? '0' : '1'; ?>">
                                                                <button type="submit" class="btn btn-<?php echo $exam_subject['show_calculator'] ? 'success' : 'outline-info'; ?> btn-sm" title="<?php echo $exam_subject['show_calculator'] ? 'Disable' : 'Enable'; ?> Calculator">
                                                                    <i class="fas fa-calculator"></i>
                                                                </button>
                                                            </form>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="alert alert-info small">
                                        <i class="fas fa-info-circle me-2"></i> No subjects added to this exam yet. Add subjects to make this exam available to teachers.
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="text-center py-5">
                <i class="fas fa-file-alt fa-3x text-muted mb-3"></i>
                <p class="text-muted">No exams found. Create a new exam to get started.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Create Group Modals (per exam & class) -->
<?php if ($mysqli && groupExamTablesReady($mysqli)): ?>
    <?php foreach ($exams as $exam):
        $mStmt = $mysqli->prepare("SELECT es.id, es.class_id, es.subject_id, es.availability_start, es.availability_end, es.time_limit,
                                          c.name AS class_name, s.name AS subject_name,
                                          (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = es.id AND COALESCE(q.question_type, 'objective') = 'objective') AS bank_obj
                                   FROM exam_subjects es
                                   JOIN classes c ON c.id = es.class_id
                                   JOIN subjects s ON s.id = es.subject_id
                                   WHERE es.exam_id = ?
                                   ORDER BY c.name, s.name");
        $mStmt->bind_param('i', $exam['id']);
        $mStmt->execute();
        $ungroupedRows = $mStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $mStmt->close();

        $byClass = [];
        foreach ($ungroupedRows as $ur) {
            $byClass[(int)$ur['class_id']][] = $ur;
        }
        foreach ($byClass as $cid => $rows):
            if (count($rows) < 2) continue;
            $first = $rows[0];
            $modalId = 'createGroupModal_' . (int)$exam['id'] . '_' . (int)$cid;
            $defStartDate = !empty($first['availability_start']) ? substr($first['availability_start'], 0, 10) : date('Y-m-d');
            $defStartTime = !empty($first['availability_start']) ? substr($first['availability_start'], 11, 5) : '08:00';
            $defEndDate = !empty($first['availability_end']) ? substr($first['availability_end'], 0, 10) : date('Y-m-d');
            $defEndTime = !empty($first['availability_end']) ? substr($first['availability_end'], 11, 5) : '18:00';
            $cntStmt = $mysqli->prepare("SELECT COUNT(DISTINCT eg.id) AS gcnt FROM exam_groups eg JOIN exam_group_items egi ON egi.group_id = eg.id JOIN exam_subjects es ON es.id = egi.exam_subject_id WHERE es.exam_id = ? AND es.class_id = ?");
            $cntStmt->bind_param('ii', $exam['id'], $cid);
            $cntStmt->execute();
            $nextGroupNum = (int)($cntStmt->get_result()->fetch_assoc()['gcnt'] ?? 0) + 1;
            $cntStmt->close();
            $defTitle = $first['class_name'] . ' - ' . $exam['title'] . ' Group ' . $nextGroupNum;
            $precheckAll = (count($rows) === 2);
    ?>
        <div class="modal fade" id="<?php echo $modalId; ?>" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <form method="POST">
                        <input type="hidden" name="action" value="create_class_group">
                        <input type="hidden" name="exam_id" value="<?php echo (int)$exam['id']; ?>">
                        <input type="hidden" name="class_id" value="<?php echo (int)$cid; ?>">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="fas fa-layer-group me-2 text-primary"></i>Create Group — <?php echo htmlspecialchars($first['class_name']); ?></h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="row g-2 mb-3">
                                <div class="col-md-5">
                                    <label class="form-label small fw-semibold">Group Name *</label>
                                    <input type="text" class="form-control form-control-sm" name="group_title" required value="<?php echo htmlspecialchars($defTitle); ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small fw-semibold">Group Code (optional)</label>
                                    <input type="text" class="form-control form-control-sm text-uppercase" name="group_code" maxlength="32" placeholder="Auto-generated if blank">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold">Duration (mins) *</label>
                                    <input type="number" class="form-control form-control-sm" name="duration_minutes" min="1" max="600" required value="<?php echo max(10, (int)($first['time_limit'] ?: 60)); ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold">Start Date (WAT) *</label>
                                    <input type="date" class="form-control form-control-sm" name="start_date" required value="<?php echo htmlspecialchars($defStartDate); ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold">Start Time *</label>
                                    <input type="time" class="form-control form-control-sm" name="start_time" required value="<?php echo htmlspecialchars($defStartTime); ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold">End Date (WAT) *</label>
                                    <input type="date" class="form-control form-control-sm" name="end_date" required value="<?php echo htmlspecialchars($defEndDate); ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-semibold">End Time *</label>
                                    <input type="time" class="form-control form-control-sm" name="end_time" required value="<?php echo htmlspecialchars($defEndTime); ?>">
                                </div>
                                <div class="col-md-6">
                                    <div class="form-check form-switch mt-1">
                                        <input class="form-check-input" type="checkbox" role="switch" id="calc_<?php echo $modalId; ?>" name="show_calculator" value="1" checked>
                                        <label class="form-check-label small fw-semibold" for="calc_<?php echo $modalId; ?>">Enable Scientific Calculator</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-check form-switch mt-1">
                                        <input class="form-check-input" type="checkbox" role="switch" id="en_<?php echo $modalId; ?>" name="is_enabled" value="1" checked>
                                        <label class="form-check-label small fw-semibold" for="en_<?php echo $modalId; ?>">Auto-open &amp; auto-close by schedule</label>
                                    </div>
                                </div>
                            </div>

                            <h6 class="small fw-bold mb-2">Select subjects for this group (minimum 2). The same subject can also appear in other groups.</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width:42px;" class="text-center">Move</th>
                                            <th>Subject</th>
                                            <th style="width:110px;">Bank (Obj.)</th>
                                            <th style="width:120px;">Questions Drawn</th>
                                            <th style="width:85px;">Tab Order</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($rows as $idx => $ur):
                                        $esId = (int)$ur['id'];
                                        $bankObj = (int)$ur['bank_obj'];
                                    ?>
                                        <tr>
                                            <td class="text-center">
                                                <input type="checkbox" class="form-check-input" name="exam_subject_ids[]" value="<?php echo $esId; ?>" <?php echo $precheckAll ? 'checked' : ''; ?>>
                                            </td>
                                            <td><strong><?php echo htmlspecialchars($ur['subject_name']); ?></strong></td>
                                            <td>
                                                <span class="badge <?php echo $bankObj > 0 ? 'bg-success' : 'bg-warning text-dark'; ?>">
                                                    <?php echo $bankObj; ?> obj.
                                                </span>
                                            </td>
                                            <td>
                                                <input type="number" class="form-control form-control-sm" name="question_counts[<?php echo $esId; ?>]" min="1" max="500" value="<?php echo $bankObj > 0 ? $bankObj : 40; ?>">
                                            </td>
                                            <td>
                                                <input type="number" class="form-control form-control-sm" name="tab_orders[<?php echo $esId; ?>]" min="1" max="50" value="<?php echo $idx + 1; ?>">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="form-text mt-2">Other classes in this exam are not affected — they will continue taking their exams normally.</div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-layer-group me-1"></i>Create Group</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    <?php endforeach; ?>
<?php endif; ?>

<!-- Edit Group Modals -->
<?php if ($mysqli && groupExamTablesReady($mysqli)):
    $allGroupsRes = $mysqli->query("SELECT eg.*, c.name AS class_name, (SELECT COUNT(*) FROM exam_group_attempts ga WHERE ga.group_id = eg.id) AS total_attempts FROM exam_groups eg JOIN classes c ON c.id = eg.class_id ORDER BY eg.id DESC");
    if ($allGroupsRes):
        while ($eg = $allGroupsRes->fetch_assoc()):
            $gid = (int)$eg['id'];
            $gLocked = (int)$eg['total_attempts'] > 0;
            $gItems = groupExamGetItems($mysqli, $gid);
            $eStartDate = substr($eg['availability_start'], 0, 10);
            $eStartTime = substr($eg['availability_start'], 11, 5);
            $eEndDate = substr($eg['availability_end'], 0, 10);
            $eEndTime = substr($eg['availability_end'], 11, 5);
?>
    <div class="modal fade" id="editGroupModal_<?php echo $gid; ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="action" value="update_class_group">
                    <input type="hidden" name="group_id" value="<?php echo $gid; ?>">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-edit me-2 text-primary"></i>Edit Group — <?php echo htmlspecialchars($eg['class_name']); ?></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-2 mb-3">
                            <?php $editDispCode = !empty($eg['group_code']) ? $eg['group_code'] : groupExamEnsureGroupCode($mysqli, $gid); ?>
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold">Group Name *</label>
                                <input type="text" class="form-control form-control-sm" name="group_title" required value="<?php echo htmlspecialchars($eg['title']); ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Group Code</label>
                                <input type="text" class="form-control form-control-sm text-uppercase" name="group_code" maxlength="32" value="<?php echo htmlspecialchars($editDispCode); ?>" placeholder="Leave blank to regenerate">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">Duration (mins) *</label>
                                <input type="number" class="form-control form-control-sm" name="duration_minutes" min="1" max="600" required value="<?php echo (int)$eg['duration_minutes']; ?>">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">Start Date (WAT) *</label>
                                <input type="date" class="form-control form-control-sm" name="start_date" required value="<?php echo htmlspecialchars($eStartDate); ?>">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">Start Time *</label>
                                <input type="time" class="form-control form-control-sm" name="start_time" required value="<?php echo htmlspecialchars($eStartTime); ?>">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">End Date (WAT) *</label>
                                <input type="date" class="form-control form-control-sm" name="end_date" required value="<?php echo htmlspecialchars($eEndDate); ?>">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold">End Time *</label>
                                <input type="time" class="form-control form-control-sm" name="end_time" required value="<?php echo htmlspecialchars($eEndTime); ?>">
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch mt-1">
                                    <input class="form-check-input" type="checkbox" role="switch" id="ecalc_<?php echo $gid; ?>" name="show_calculator" value="1" <?php echo !empty($eg['show_calculator']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label small fw-semibold" for="ecalc_<?php echo $gid; ?>">Enable Scientific Calculator</label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch mt-1">
                                    <input class="form-check-input" type="checkbox" role="switch" id="een_<?php echo $gid; ?>" name="is_enabled" value="1" <?php echo !empty($eg['is_enabled']) ? 'checked' : ''; ?>>
                                    <label class="form-check-label small fw-semibold" for="een_<?php echo $gid; ?>">Auto-open &amp; auto-close by schedule</label>
                                </div>
                            </div>
                        </div>
                        <?php if ($gItems): ?>
                            <h6 class="small fw-bold mb-2">Subjects in this group<?php echo $gLocked ? ' (locked — students already started)' : ''; ?>:</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light"><tr><th>Subject</th><th>Bank (Obj.)</th><th style="width:130px;">Questions Drawn</th><th style="width:90px;">Tab Order</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($gItems as $gi): ?>
                                        <tr>
                                            <td><strong><?php echo htmlspecialchars($gi['subject_name']); ?></strong></td>
                                            <td><span class="badge <?php echo (int)$gi['bank_objective_count'] >= (int)$gi['question_count'] ? 'bg-success' : 'bg-warning text-dark'; ?>"><?php echo (int)$gi['bank_objective_count']; ?> obj.</span></td>
                                            <td><input type="number" class="form-control form-control-sm" name="question_counts[<?php echo (int)$gi['id']; ?>]" min="1" max="500" value="<?php echo (int)$gi['question_count']; ?>" <?php echo $gLocked ? 'disabled' : ''; ?>></td>
                                            <td><input type="number" class="form-control form-control-sm" name="tab_orders[<?php echo (int)$gi['id']; ?>]" min="1" max="50" value="<?php echo (int)$gi['tab_order']; ?>" <?php echo $gLocked ? 'disabled' : ''; ?>></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                        <?php
                        if (!$gLocked && !empty($gItems)):
                            $gExamIds = array_values(array_unique(array_map(static fn($x) => (int)$x['exam_id'], $gItems)));
                            if ($gExamIds):
                                $inExams = implode(',', $gExamIds);
                                $gClassIdModal = (int)$eg['class_id'];
                                $ugRes = $mysqli->query("SELECT es.id, s.name AS subject_name, e.title AS exam_title, (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = es.id AND COALESCE(q.question_type, 'objective') = 'objective') AS bank_obj FROM exam_subjects es JOIN subjects s ON s.id = es.subject_id JOIN exams e ON e.id = es.exam_id WHERE es.class_id = {$gClassIdModal} AND es.exam_id IN ({$inExams}) AND NOT EXISTS (SELECT 1 FROM exam_group_items egi WHERE egi.exam_subject_id = es.id AND egi.group_id = {$gid}) ORDER BY s.name");
                                $ungroupedForEdit = $ugRes ? $ugRes->fetch_all(MYSQLI_ASSOC) : [];
                                if ($ungroupedForEdit):
                        ?>
                            <div class="mt-3 pt-3 border-top">
                                <h6 class="small fw-bold mb-2 text-primary"><i class="fas fa-plus-circle me-1"></i>Add subjects from this class &amp; exam (including subjects in other groups):</h6>
                                <div class="d-flex flex-wrap gap-2">
                                    <?php foreach ($ungroupedForEdit as $ug): ?>
                                        <label class="border rounded px-2 py-1 bg-light small d-inline-flex align-items-center gap-1" style="cursor:pointer;">
                                            <input type="checkbox" class="form-check-input m-0" name="add_exam_subject_ids[]" value="<?php echo (int)$ug['id']; ?>">
                                            <strong><?php echo htmlspecialchars($ug['subject_name']); ?></strong>
                                            <span class="text-muted">(<?php echo (int)$ug['bank_obj']; ?> obj.)</span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; endif; endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save me-1"></i>Save Group</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php
        endwhile;
    endif;
endif;
?>

<!-- Edit Subject Time Limit and Schedule Modals -->
<?php foreach ($exams as $exam): ?>
    <?php
    // Get subjects for this exam
    $exam_subjects = [];
    if ($mysqli) {
        $stmt = $mysqli->prepare("SELECT es.id, es.class_id, es.subject_id, es.time_limit, es.availability_start, es.availability_end, es.is_published, es.published_at, es.created_at,
                                  c.name as class_name, s.name as subject_name
                                  FROM exam_subjects es
                                  JOIN classes c ON es.class_id = c.id
                                  JOIN subjects s ON es.subject_id = s.id
                                  WHERE es.exam_id = ?
                                  ORDER BY c.name, s.name");
        $stmt->bind_param("i", $exam['id']);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $exam_subjects[] = $row;
        }
        $stmt->close();
    }
    ?>
    <?php foreach ($exam_subjects as $exam_subject): ?>
        <div class="modal fade" id="editTimeLimitModal<?php echo $exam_subject['id']; ?>" tabindex="-1" aria-labelledby="editTimeLimitModalLabel<?php echo $exam_subject['id']; ?>" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form method="POST">
                        <input type="hidden" name="action" value="update_time_limit">
                        <input type="hidden" name="exam_subject_id" value="<?php echo $exam_subject['id']; ?>">
                        <div class="modal-header">
                            <h5 class="modal-title" id="editTimeLimitModalLabel<?php echo $exam_subject['id']; ?>">Edit Subject Time &amp; Schedule</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label for="time_limit_<?php echo $exam_subject['id']; ?>" class="form-label">
                                    Time Limit for <?php echo htmlspecialchars($exam_subject['class_name']); ?> - <?php echo htmlspecialchars($exam_subject['subject_name']); ?>
                                </label>
                                <input type="number" class="form-control" id="time_limit_<?php echo $exam_subject['id']; ?>" name="time_limit" 
                                       value="<?php echo $exam_subject['time_limit']; ?>" min="1" max="300" required>
                                <div class="form-text">Enter time limit in minutes (1-300)</div>
                            </div>
                            <hr>
                            <p class="mb-2"><strong>Student access window (WAT)</strong></p>
                            <div class="mb-3">
                                <label class="form-label">Starts</label>
                                <div class="row g-2"><div class="col-sm-7"><input type="date" class="form-control" name="availability_start_date" value="<?php echo htmlspecialchars($exam_subject['availability_start'] ? substr($exam_subject['availability_start'], 0, 10) : ''); ?>"></div><div class="col-sm-5"><input type="time" class="form-control" name="availability_start_time" value="<?php echo htmlspecialchars($exam_subject['availability_start'] ? substr($exam_subject['availability_start'], 11, 5) : ''); ?>"></div></div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Ends</label>
                                <div class="row g-2"><div class="col-sm-7"><input type="date" class="form-control" name="availability_end_date" value="<?php echo htmlspecialchars($exam_subject['availability_end'] ? substr($exam_subject['availability_end'], 0, 10) : ''); ?>"></div><div class="col-sm-5"><input type="time" class="form-control" name="availability_end_time" value="<?php echo htmlspecialchars($exam_subject['availability_end'] ? substr($exam_subject['availability_end'], 11, 5) : ''); ?>"></div></div>
                                <div class="form-text">Leave all four fields blank to keep the current schedule unchanged; otherwise enter both start and end dates and times.</div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary">Save Time &amp; Schedule</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endforeach; ?>

<!-- Edit Exam Modals -->
<?php foreach ($exams as $exam): ?>
    <div class="modal fade" id="editExamModal<?php echo $exam['id']; ?>" tabindex="-1" aria-labelledby="editExamModalLabel<?php echo $exam['id']; ?>" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="action" value="edit_exam">
                    <input type="hidden" name="exam_id" value="<?php echo $exam['id']; ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="editExamModalLabel<?php echo $exam['id']; ?>">Edit Exam Details</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="edit_title_<?php echo $exam['id']; ?>" class="form-label">Exam Title</label>
                            <input type="text" class="form-control" id="edit_title_<?php echo $exam['id']; ?>" name="title" value="<?php echo htmlspecialchars($exam['title']); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label for="edit_description_<?php echo $exam['id']; ?>" class="form-label">Description</label>
                            <input type="text" class="form-control" id="edit_description_<?php echo $exam['id']; ?>" name="description" value="<?php echo htmlspecialchars($exam['description']); ?>">
                        </div>
                        <div class="mb-3">
                            <label for="edit_session_<?php echo $exam['id']; ?>" class="form-label">Academic Session</label>
                            <select class="form-select" id="edit_session_<?php echo $exam['id']; ?>" name="academic_session" required>
                                <option value="">Select academic session</option>
                                <?php foreach ($resultSessions as $session): ?>
                                    <option value="<?php echo htmlspecialchars($session['name'], ENT_QUOTES); ?>" <?php echo ($exam['academic_session'] ?? '') === $session['name'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($session['name']); ?><?php echo !empty($session['is_current']) ? ' (Current)' : ''; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="edit_term_<?php echo $exam['id']; ?>" class="form-label">Term</label>
                            <select class="form-select" id="edit_term_<?php echo $exam['id']; ?>" name="result_term" required>
                                <?php $examTermLabels = [1 => 'First term', 2 => '2nd Term', 3 => '3rd Term']; ?>
                                <?php foreach ($examTermLabels as $termValue => $termName): ?>
                                    <option value="<?php echo $termValue; ?>" <?php echo (int)($exam['result_term'] ?? 0) === $termValue ? 'selected' : ''; ?>><?php echo htmlspecialchars($termName); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<style>
.subject-select { border: 1px solid #d8e0e7; border-radius: .65rem; padding: .8rem; background: #f8fafc; min-height: 58px; }
.subject-select .subject-picker-heading { display:flex; justify-content:space-between; align-items:center; gap:.75rem; padding:0 .15rem .65rem; margin-bottom:.65rem; border-bottom:1px solid #e2e8f0; }
.subject-select .subject-picker-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(170px,1fr)); gap:.55rem; max-height:245px; overflow-y:auto; padding:.1rem; }
.subject-select .subject-option { position:relative; display:flex; align-items:center; gap:.7rem; min-height:52px; padding:.7rem .8rem; margin:0; border:1px solid #d8e0e7; border-radius:.55rem; background:#fff; cursor:pointer; transition:border-color .15s,background-color .15s,box-shadow .15s; }
.subject-select .subject-option:hover { border-color:#80bdff; box-shadow:0 2px 8px rgba(35,75,110,.1); }
.subject-select .subject-option:has(input:checked) { border-color:#167b70; background:#eaf6f3; box-shadow:inset 0 0 0 1px #167b70; }
.subject-select .subject-option input { width:1.2rem; height:1.2rem; flex:0 0 auto; margin:0; cursor:pointer; accent-color:#167b70; }
.subject-select .subject-option span { font-weight:500; line-height:1.25; }
.subject-select .select-all-option { font-weight:600; }
@media(max-width:575px) { .subject-select .subject-picker-grid { grid-template-columns:1fr; max-height:300px; } }
</style>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // TELEPORT MODALS: Move all modals to the end of body to prevent backdrop/z-index issues
    // This fixes the "frozen screen" issue where the backdrop appears but the modal is trapped inside a card
    var modals = document.querySelectorAll('.modal');
    modals.forEach(function(modal) {
        document.body.appendChild(modal);
    });

    // Handle class selection to load subjects
    document.querySelectorAll('.class-select').forEach(function(select) {
        select.addEventListener('change', function() {
            var classId = this.value;
            var examId = this.getAttribute('data-exam-id');
            var subjectSelect = document.getElementById('subject_id_' + examId);
            
            // Clear existing checkboxes
            subjectSelect.innerHTML = '<span class="text-muted small">Loading subjects…</span>';
            
            if (classId) {
                // Fetch subjects for this class
                fetch('exam_management.php?action=get_subjects&class_id=' + encodeURIComponent(classId))
                    .then(response => response.json())
                    .then(subjects => {
                        var heading = document.createElement('div');
                        heading.className = 'subject-picker-heading';
                        var count = document.createElement('span');
                        count.className = 'small text-muted';
                        count.textContent = subjects.length + (subjects.length === 1 ? ' subject' : ' subjects');
                        heading.appendChild(count);
                        if (subjects.length) {
                            var selectAllLabel = document.createElement('label');
                            selectAllLabel.className = 'subject-option select-all-option py-1 px-2';
                            var selectAll = document.createElement('input');
                            selectAll.type = 'checkbox';
                            selectAll.className = 'select-all-subjects';
                            selectAll.setAttribute('aria-label', 'Select all subjects');
                            var selectAllText = document.createElement('span');
                            selectAllText.textContent = 'Select all';
                            selectAllLabel.appendChild(selectAll);
                            selectAllLabel.appendChild(selectAllText);
                            heading.appendChild(selectAllLabel);
                        }
                        subjectSelect.innerHTML = '';
                        subjectSelect.appendChild(heading);
                        var grid = document.createElement('div');
                        grid.className = 'subject-picker-grid';
                        subjects.forEach(function(subject) {
                            var row = document.createElement('label');
                            row.className = 'subject-option';
                            var checkbox = document.createElement('input');
                            checkbox.type = 'checkbox';
                            checkbox.className = 'subject-option-input';
                            checkbox.name = 'subject_ids[]';
                            checkbox.value = subject.id;
                            checkbox.id = 'subject_' + examId + '_' + subject.id;
                            var label = document.createElement('span');
                            label.textContent = subject.name;
                            row.appendChild(checkbox);
                            row.appendChild(label);
                            grid.appendChild(row);
                        });
                        subjectSelect.appendChild(grid);
                        if (!subjects.length) subjectSelect.innerHTML = '<span class="text-muted small">No subjects are linked to this class.</span>';

                        var allToggle = subjectSelect.querySelector('.select-all-subjects');
                        var subjectCheckboxes = Array.from(subjectSelect.querySelectorAll('.subject-option-input'));
                        function syncSelectAll() {
                            if (!allToggle) return;
                            var checkedCount = subjectCheckboxes.filter(function(box) { return box.checked; }).length;
                            allToggle.checked = checkedCount === subjectCheckboxes.length && checkedCount > 0;
                            allToggle.indeterminate = checkedCount > 0 && checkedCount < subjectCheckboxes.length;
                        }
                        if (allToggle) allToggle.addEventListener('change', function() {
                            subjectCheckboxes.forEach(function(box) { box.checked = allToggle.checked; });
                        });
                        subjectCheckboxes.forEach(function(box) { box.addEventListener('change', syncSelectAll); });
                    })
                    .catch(error => {
                        console.error('Error loading subjects:', error);
                    });
            }
            var form = this.closest('.result-component-form');
            if (form) loadResultComponents(form);
        });
    });

    document.querySelectorAll('form').forEach(function(form) {
        if (!form.querySelector('.subject-select')) return;
        form.addEventListener('submit', function(event) {
            if (!form.querySelector('.subject-select input[name="subject_ids[]"]:checked')) {
                event.preventDefault();
                alert('Select at least one subject.');
            }
        });
    });

    function loadResultComponents(form) {
        var sessionSelect = form.querySelector('.result-session-select');
        var componentSelect = document.getElementById(form.getAttribute('data-component-select'));
        var sessionId = sessionSelect ? sessionSelect.value : '';
        var currentComponent = form.getAttribute('data-current-component') || componentSelect.value || '';
        componentSelect.innerHTML = '<option value="">Select result session first</option>';
        componentSelect.disabled = true;
        if (!sessionId) return;
        var classSelect = form.querySelector('[name="class_id"]');
        var classId = classSelect ? classSelect.value : '';
        var url = 'exam_management.php?action=get_result_components&session_id=' + encodeURIComponent(sessionId);
        if (classId) url += '&class_id=' + encodeURIComponent(classId);
        fetch(url)
            .then(function(response) { return response.json(); })
            .then(function(components) {
                componentSelect.innerHTML = '<option value="">Select component</option>';
                components.forEach(function(component) {
                    var option = document.createElement('option');
                    option.value = component.value;
                    option.textContent = component.label;
                    componentSelect.appendChild(option);
                });
                if (currentComponent) componentSelect.value = currentComponent;
                componentSelect.disabled = components.length === 0;
                if (components.length === 0) componentSelect.innerHTML = '<option value="">No components configured</option>';
                form.removeAttribute('data-current-component');
            })
            .catch(function() {
                componentSelect.innerHTML = '<option value="">Could not load components</option>';
            });
    }

    document.querySelectorAll('.result-component-form').forEach(function(form) {
        var sessionSelect = form.querySelector('.result-session-select');
        if (sessionSelect) sessionSelect.addEventListener('change', function() { loadResultComponents(form); });
        loadResultComponents(form);
    });
});
</script>

