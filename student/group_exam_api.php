<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/group_exams.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

$isGroupCodeSession = groupExamIsGroupCodeSession();
if ((!isLoggedIn() && !$isGroupCodeSession) || getUserRole() !== 'student') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'code' => 'unauthorized', 'error' => 'Session expired. Please sign in again.']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'code' => 'method_not_allowed', 'error' => 'POST required.']);
    exit();
}

$mysqli = getDBConnection();
if (!$mysqli || !groupExamTablesReady($mysqli)) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'code' => 'unavailable', 'error' => 'Group exam service is unavailable.']);
    exit();
}

$csrf = (string)($_POST['csrf_token'] ?? '');
if (empty($_SESSION['group_exam_csrf']) || !hash_equals($_SESSION['group_exam_csrf'], $csrf)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'code' => 'invalid_csrf', 'error' => 'Security token expired. Please refresh the page.']);
    exit();
}

$studentId = (int)getUserId();
$action = (string)($_POST['action'] ?? ($_GET['action'] ?? ''));
$groupAttemptId = (int)($_POST['group_attempt_id'] ?? 0);

if ($groupAttemptId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'code' => 'invalid_attempt', 'error' => 'Invalid exam sitting.']);
    exit();
}
if ($isGroupCodeSession) {
    $scopeStmt = $mysqli->prepare('SELECT 1 FROM exam_group_attempts WHERE id = ? AND group_id = ? AND student_id = ? LIMIT 1');
    $scopeGid = groupExamSessionGroupId();
    $scopeStmt->bind_param('iii', $groupAttemptId, $scopeGid, $studentId);
    $scopeStmt->execute();
    $inScope = (bool)$scopeStmt->get_result()->fetch_row();
    $scopeStmt->close();
    if (!$inScope) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'code' => 'forbidden', 'error' => 'This group code does not match that exam sitting.']);
        exit();
    }
}

if ($action === 'save_answer') {
    $attemptId = (int)($_POST['attempt_id'] ?? 0);
    $questionId = (int)($_POST['question_id'] ?? 0);
    $displayOption = (string)($_POST['option'] ?? '');
    $res = groupExamSaveAnswer($mysqli, $groupAttemptId, $studentId, $attemptId, $questionId, $displayOption);
    http_response_code((int)($res['http'] ?? 200));
    unset($res['http']);
    echo json_encode($res);
    exit();
}

if ($action === 'sync_time') {
    $stmt = $mysqli->prepare(
        "SELECT ga.id, ga.status, ga.expires_at
         FROM exam_group_attempts ga
         JOIN exam_groups eg ON eg.id = ga.group_id
         JOIN users u ON u.id = ga.student_id AND u.role = 'student' AND u.is_active = 1 AND " . groupExamStudentAccessSql() . "
         WHERE ga.id = ? AND ga.student_id = ? LIMIT 1"
    );
    $stmt->bind_param('ii', $groupAttemptId, $studentId);
    $stmt->execute();
    $ga = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    if (!$ga) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'code' => 'forbidden', 'error' => 'Access denied.']);
        exit();
    }

    $now = examScheduleNow();
    $expiresAt = examScheduleDateTime($ga['expires_at']);
    if ($ga['status'] === 'in_progress' && (!$expiresAt || $now >= $expiresAt)) {
        $final = groupExamFinalizeAttempt($mysqli, $groupAttemptId, true);
        if (!$final || $final['status'] === 'in_progress') {
            http_response_code(500);
            echo json_encode(['ok' => false, 'code' => 'submit_failed', 'error' => 'Time is up, but the result could not be finalized yet. Please keep this page open while it retries.']);
            exit();
        }
        echo json_encode([
            'ok' => true,
            'expired' => true,
            'status' => 'auto_submitted',
            'remaining_seconds' => 0,
            'redirect' => 'group_exam_completion.php?group_attempt_id=' . $groupAttemptId . '&time_up=1',
        ]);
        exit();
    }
    if ($ga['status'] !== 'in_progress') {
        echo json_encode([
            'ok' => true,
            'expired' => true,
            'status' => $ga['status'],
            'remaining_seconds' => 0,
            'redirect' => 'group_exam_completion.php?group_attempt_id=' . $groupAttemptId,
        ]);
        exit();
    }

    echo json_encode([
        'ok' => true,
        'expired' => false,
        'status' => 'in_progress',
        'server_now_epoch' => $now->getTimestamp(),
        'expires_epoch' => $expiresAt->getTimestamp(),
        'remaining_seconds' => max(0, $expiresAt->getTimestamp() - $now->getTimestamp()),
    ]);
    exit();
}

if ($action === 'submit') {
    $stmt = $mysqli->prepare(
        "SELECT ga.id, ga.status, ga.expires_at
         FROM exam_group_attempts ga
         JOIN exam_groups eg ON eg.id = ga.group_id
         JOIN users u ON u.id = ga.student_id AND u.role = 'student' AND u.is_active = 1 AND " . groupExamStudentAccessSql() . "
         WHERE ga.id = ? AND ga.student_id = ? LIMIT 1"
    );
    $stmt->bind_param('ii', $groupAttemptId, $studentId);
    $stmt->execute();
    $ga = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    if (!$ga) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'code' => 'forbidden', 'error' => 'Access denied.']);
        exit();
    }

    $isAuto = isset($_POST['auto']) && $_POST['auto'] === '1';
    $final = groupExamFinalizeAttempt($mysqli, $groupAttemptId, $isAuto);
    if (!$final || $final['status'] === 'in_progress') {
        http_response_code(500);
        echo json_encode(['ok' => false, 'code' => 'submit_failed', 'error' => 'Could not submit exam. Please try again.']);
        exit();
    }

    $timeUpFlag = $final['status'] === 'auto_submitted' ? '&time_up=1' : '';
    echo json_encode([
        'ok' => true,
        'status' => $final['status'],
        'redirect' => 'group_exam_completion.php?group_attempt_id=' . $groupAttemptId . $timeUpFlag,
    ]);
    exit();
}

http_response_code(400);
echo json_encode(['ok' => false, 'code' => 'unknown_action', 'error' => 'Unknown action.']);
