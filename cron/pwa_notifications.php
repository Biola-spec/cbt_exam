<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/notifications.php';
$db = getDBConnection();
if (!$db || !pwaNotificationsReady($db)) { fwrite(STDERR, "PWA notification migration is not installed or the database is unavailable.\n"); exit(1); }
$lastId = 0;
$processed = 0;
do {
    $stmt = $db->prepare("SELECT id FROM users WHERE role='student' AND id>? ORDER BY id ASC LIMIT 200");
    $stmt->bind_param('i', $lastId);
    $stmt->execute();
    $students = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($students as $student) {
        $lastId = (int)$student['id'];
        try {
            pwaSyncStudentNotifications($db, $lastId);
            pwaDispatchPendingPush($db, $lastId);
            $processed++;
        } catch (Throwable $e) {
            error_log('PWA notification cron failed for student '.$lastId.': '.$e->getMessage());
        }
    }
} while (count($students) === 200);
echo 'Processed '.$processed." students.\n";
