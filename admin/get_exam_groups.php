<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/group_exams.php';

header('Content-Type: application/json; charset=utf-8');
if (!isLoggedIn() || getUserRole() !== 'admin') {
    http_response_code(403);
    echo json_encode([]);
    exit();
}

$classId = (int)($_GET['class_id'] ?? 0);
$examId = (int)($_GET['exam_id'] ?? 0);
$db = getDBConnection();
if (!$db || $classId <= 0 || $examId <= 0 || !groupExamTablesReady($db)) {
    echo json_encode([]);
    exit();
}

$stmt = $db->prepare(
    "SELECT eg.id, eg.title, eg.class_id, eg.exam_id, c.name AS class_name,
            COUNT(DISTINCT egi.exam_subject_id) AS subject_count
     FROM exam_groups eg
     JOIN classes c ON c.id=eg.class_id
     JOIN exam_group_items egi ON egi.group_id=eg.id
     JOIN exam_subjects es ON es.id=egi.exam_subject_id
     JOIN exams e ON e.id=es.exam_id
     WHERE eg.class_id=? AND es.exam_id=? AND e.is_published=1
     GROUP BY eg.id, eg.title, eg.class_id, eg.exam_id, c.name
     HAVING subject_count >= 2
     ORDER BY eg.title"
);
$stmt->bind_param('ii', $classId, $examId);
$stmt->execute();
echo json_encode($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
$stmt->close();
