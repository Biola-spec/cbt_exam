<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/group_exams.php';

$isGroupCodeSession = groupExamIsGroupCodeSession();
if (!isLoggedIn() && !$isGroupCodeSession) {
    http_response_code(401);
    exit('Unauthorized');
}
$role = getUserRole();
if (!in_array($role, ['student', 'admin', 'teacher'], true)) {
    http_response_code(403);
    exit('Forbidden');
}

$groupAttemptId = (int)($_GET['group_attempt_id'] ?? 0);
$mysqli = getDBConnection();
if ($role === 'teacher' && (!$mysqli || !groupExamTeacherCanViewAttempt($mysqli, $groupAttemptId, (int)getUserId()))) {
    http_response_code(403);
    exit('You are not allocated to this group exam.');
}
$data = ($mysqli && $groupAttemptId > 0)
    ? groupExamLoadCompletionSummary($mysqli, $groupAttemptId, (int)getUserId(), in_array($role, ['admin', 'teacher'], true))
    : null;

if (!$data || ($isGroupCodeSession && (int)$data['attempt']['group_id'] !== groupExamSessionGroupId())) {
    http_response_code(404);
    exit('Group exam results are not available.');
}

$pdf = groupExamBuildPdf($data);
$safeTitle = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string)$data['attempt']['title']);
$filename = 'group-exam-result-' . trim($safeTitle, '-') . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdf));
header('X-Content-Type-Options: nosniff');
echo $pdf;
