<?php
require_once __DIR__ . '/../config/database.php';

function pwaPushConfig(): array {
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/../config/push.php';
        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (is_file($autoload)) require_once $autoload;
    }
    return $config;
}

function pwaNotificationsReady(mysqli $mysqli): bool {
    static $ready = null;
    if ($ready === null) {
        $check = $mysqli->query("SHOW TABLES LIKE 'student_notifications'");
        $ready = $check && $check->num_rows > 0;
        if ($check) $check->close();
    }
    return $ready;
}

function pwaTableExists(mysqli $mysqli, string $table): bool {
    $safeTable = $mysqli->real_escape_string($table);
    $result = $mysqli->query("SHOW TABLES LIKE '$safeTable'");
    $exists = $result && $result->num_rows > 0;
    if ($result) $result->close();
    return $exists;
}

function pwaColumnExists(mysqli $mysqli, string $table, string $column): bool {
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $safeColumn = $mysqli->real_escape_string($column);
    $result = $mysqli->query("SHOW COLUMNS FROM `$safeTable` LIKE '$safeColumn'");
    $exists = $result && $result->num_rows > 0;
    if ($result) $result->close();
    return $exists;
}

function pwaNotificationInstallTime(mysqli $mysqli): string {
    $result = $mysqli->query("SELECT setting_value FROM pwa_notification_settings WHERE setting_key='installed_at' LIMIT 1");
    $row = $result ? $result->fetch_assoc() : null;
    if ($result) $result->close();
    return $row['setting_value'] ?? date('Y-m-d H:i:s');
}

function pwaSafeNotificationUrl(?string $url): string {
    $url = trim((string)$url);
    if ($url === '' || str_starts_with($url, '//') || str_starts_with($url, '\\')) return 'student/dashboard.php';
    $parts = parse_url($url);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || str_contains($url, "\r") || str_contains($url, "\n")) {
        return 'student/dashboard.php';
    }
    return ltrim($url, '/');
}

function pwaCreateStudentNotification(mysqli $mysqli, int $userId, string $eventKey, string $type, string $title, string $body, string $url): bool {
    if ($userId <= 0 || !pwaNotificationsReady($mysqli)) return false;
    $eventKey = substr($eventKey, 0, 191);
    $title = mb_substr(trim($title), 0, 180, 'UTF-8');
    $body = mb_substr(trim($body), 0, 2000, 'UTF-8');
    $url = pwaSafeNotificationUrl($url);
    $stmt = $mysqli->prepare('INSERT IGNORE INTO student_notifications (user_id,event_key,type,title,body,action_url) VALUES (?,?,?,?,?,?)');
    if (!$stmt) return false;
    $stmt->bind_param('isssss', $userId, $eventKey, $type, $title, $body, $url);
    $stmt->execute();
    $created = $stmt->affected_rows > 0;
    $stmt->close();
    return $created;
}

function pwaSyncStudentNotifications(mysqli $mysqli, int $userId): void {
    if ($userId <= 0 || !pwaNotificationsReady($mysqli)) return;
    $installTime = pwaNotificationInstallTime($mysqli);

    $studentStmt = $mysqli->prepare('SELECT class_id FROM users WHERE id=? AND role=\'student\' LIMIT 1');
    $studentStmt->bind_param('i', $userId);
    $studentStmt->execute();
    $student = $studentStmt->get_result()->fetch_assoc();
    $studentStmt->close();
    if (!$student) return;
    $classId = (int)($student['class_id'] ?? 0);

    // Administrator announcements are materialized once per student and event.
    $announcementStmt = $mysqli->prepare("SELECT id,title,body,action_url FROM admin_announcements
        WHERE is_active=1 AND created_at >= ? AND (recipient_type='all' OR (recipient_type='class' AND recipient_id=?) OR (recipient_type='student' AND recipient_id=?))
        ORDER BY id DESC LIMIT 100");
    $announcementStmt->bind_param('sii', $installTime, $classId, $userId);
    $announcementStmt->execute();
    $announcements = $announcementStmt->get_result();
    while ($row = $announcements->fetch_assoc()) {
        pwaCreateStudentNotification($mysqli, $userId, 'announcement:' . (int)$row['id'], 'announcement', $row['title'], $row['body'], $row['action_url']);
    }
    $announcementStmt->close();

    // Current exams and newly granted retakes. Already submitted papers do not
    // keep generating availability alerts unless a newer retake is authorized.
    $resitSchemaAvailable = pwaTableExists($mysqli, 'resit_requests') && pwaColumnExists($mysqli, 'exam_subjects', 'resit_request_id');
    $resitRequestSelect = $resitSchemaAvailable ? 'es.resit_request_id' : 'NULL';
    $resitRequestAccess = $resitSchemaAvailable ? "AND (es.resit_request_id IS NULL AND NOT EXISTS (SELECT 1 FROM resit_requests group_check WHERE group_check.resit_exam_subject_id=es.id OR group_check.legacy_resit_exam_subject_id=es.id) OR EXISTS (SELECT 1 FROM resit_requests rr WHERE rr.resit_exam_subject_id=es.id AND rr.student_id=u.id AND rr.status='approved'))" : '';
    $resitVisibility = $resitSchemaAvailable ? 'OR (EXISTS (SELECT 1 FROM resit_requests group_check WHERE group_check.resit_exam_subject_id=es.id) AND EXISTS (SELECT 1 FROM questions q WHERE q.exam_subject_id=es.id))' : '';
    $examStmt = $mysqli->prepare("SELECT es.id AS exam_subject_id, es.exam_id, $resitRequestSelect AS resit_request_id,
            e.title AS exam_title, s.name AS subject_name, e.published_at AS exam_published_at,
            es.published_at AS subject_published_at,
            (SELECT MAX(r.republished_at) FROM exam_republish_log r WHERE r.student_id=u.id AND r.exam_subject_id=es.id AND r.revoked_at IS NULL) AS retake_at,
            (SELECT MAX(a.submitted_at) FROM exam_attempts a WHERE a.student_id=u.id AND a.exam_subject_id=es.id AND a.submitted_at IS NOT NULL) AS submitted_at,
            (SELECT a.id FROM exam_attempts a WHERE a.student_id=u.id AND a.exam_subject_id=es.id AND a.submitted_at IS NULL ORDER BY a.started_at DESC LIMIT 1) AS active_attempt,
            (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id=es.id) AS question_count,
            (SELECT MAX(q.created_at) FROM questions q WHERE q.exam_subject_id=es.id) AS question_ready_at
        FROM users u
        JOIN exam_subjects es ON es.class_id=u.class_id
        JOIN exams e ON e.id=es.exam_id
        JOIN subjects s ON s.id=es.subject_id
        WHERE u.id=? AND u.role='student'
          AND ((e.is_published=1 AND es.is_published=1) $resitVisibility)
          $resitRequestAccess
          AND NOT EXISTS (SELECT 1 FROM entrance_exams ee WHERE ee.exam_subject_id=es.id)");
    $examStmt->bind_param('i', $userId);
    $examStmt->execute();
    $exams = $examStmt->get_result();
    while ($exam = $exams->fetch_assoc()) {
        if (!empty($exam['active_attempt'])) continue;
        $retakeAt = $exam['retake_at'];
        $submittedAt = $exam['submitted_at'];
        if ($submittedAt && (!$retakeAt || strtotime($retakeAt) <= strtotime($submittedAt))) continue;
        $publishTimes = array_filter([$exam['subject_published_at'], $exam['exam_published_at']]);
        usort($publishTimes, static fn($left, $right) => strtotime($left) <=> strtotime($right));
        $publishedAt = $publishTimes ? end($publishTimes) : null;
        $eventAt = $retakeAt && (!$submittedAt || strtotime($retakeAt) > strtotime($submittedAt)) ? $retakeAt : $publishedAt;
        if (!$eventAt && !empty($exam['resit_request_id']) && (int)$exam['question_count'] > 0) $eventAt = $exam['question_ready_at'];
        if (!$eventAt || $eventAt < $installTime) continue;
        $version = preg_replace('/[^0-9]/', '', (string)$eventAt);
        $eventKey = 'exam:' . (int)$exam['exam_subject_id'] . ':' . $version;
        $isResit = !empty($exam['resit_request_id']);
        $type = $isResit ? 'resit' : 'exam';
        $title = $isResit ? 'Your resit paper is ready' : 'A new exam is available';
        $body = $exam['exam_title'] . ' · ' . $exam['subject_name'];
        $url = 'student/dashboard.php?tab=available';
        pwaCreateStudentNotification($mysqli, $userId, $eventKey, $type, $title, $body, $url);
    }
    $examStmt->close();

    // A resit decision is useful even before the teacher has prepared its paper.
    try {
        $resitStmt = $mysqli->prepare("SELECT id,status,admin_note,resit_date,reviewed_at FROM resit_requests
            WHERE student_id=? AND status IN ('approved','rejected') AND reviewed_at >= ? ORDER BY reviewed_at DESC LIMIT 100");
        $resitStmt->bind_param('is', $userId, $installTime);
        $resitStmt->execute();
        $resits = $resitStmt->get_result();
        while ($resit = $resits->fetch_assoc()) {
            $approved = $resit['status'] === 'approved';
            $title = $approved ? 'Your resit request was approved' : 'Your resit request was declined';
            $body = $approved ? 'Your approved resit details are available in the student dashboard.' : ($resit['admin_note'] ?: 'Open the student dashboard to review the decision.');
            pwaCreateStudentNotification($mysqli, $userId, 'resit-decision:' . (int)$resit['id'] . ':' . $resit['status'], 'resit', $title, $body, 'student/dashboard.php?tab=available');
        }
        $resitStmt->close();
    } catch (Throwable $e) {
        // Resit workflows are an optional database feature on older installs.
    }

    // Exam results are announced only when the score is first released. The
    // migration leaves old attempts without score_released_at to avoid replaying
    // historical results when this feature is first installed.
    try {
        $examResultStmt = $mysqli->prepare("SELECT ea.id,ea.exam_id,e.title FROM exam_attempts ea JOIN exams e ON e.id=ea.exam_id
            WHERE ea.student_id=? AND ea.submitted_at IS NOT NULL AND ea.score IS NOT NULL AND ea.score_released_at >= ?
            ORDER BY ea.score_released_at DESC LIMIT 100");
        $examResultStmt->bind_param('is', $userId, $installTime);
        $examResultStmt->execute();
        $examResults = $examResultStmt->get_result();
        while ($result = $examResults->fetch_assoc()) {
            pwaCreateStudentNotification($mysqli, $userId, 'exam-result:' . (int)$result['id'], 'exam_result', 'An examination result is ready', $result['title'] . ' results are available.', 'student/result_sheet.php?exam_id=' . (int)$result['exam_id']);
        }
        $examResultStmt->close();
    } catch (Throwable $e) {
        // score_released_at is added by the PWA migration.
    }

    // Approved term scores also generate one alert per student subject result.
    try {
        $termStmt = $mysqli->prepare("SELECT ts.id,ts.released_at,sub.name AS subject_name,ss.name AS session_name,rp.term
            FROM term_scores ts JOIN result_periods rp ON rp.id=ts.period_id
            JOIN academic_sessions ss ON ss.id=rp.session_id JOIN subjects sub ON sub.id=ts.subject_id
            WHERE ts.student_id=? AND ts.release_status='approved' AND ts.released_at >= ?
            ORDER BY ts.released_at DESC LIMIT 100");
        $termStmt->bind_param('is', $userId, $installTime);
        $termStmt->execute();
        $termResults = $termStmt->get_result();
        while ($result = $termResults->fetch_assoc()) {
            $body = $result['subject_name'] . ' · ' . $result['session_name'] . ' · Term ' . (int)$result['term'];
            pwaCreateStudentNotification($mysqli, $userId, 'term-result:' . (int)$result['id'], 'term_result', 'An academic result has been released', $body, 'student/term_results.php');
        }
        $termStmt->close();
    } catch (Throwable $e) {
        // Manual term results are an optional database feature on older installs.
    }
}

function pwaDispatchPendingPush(mysqli $mysqli, int $userId): int {
    $config = pwaPushConfig();
    if (empty($config['public_key']) || empty($config['private_key']) || empty($config['subject']) || !class_exists('Minishlink\\WebPush\\WebPush')) return 0;
    if (!pwaNotificationsReady($mysqli)) return 0;

    $pendingStmt = $mysqli->prepare('SELECT id,title,body,action_url FROM student_notifications WHERE user_id=? AND push_sent_at IS NULL ORDER BY id DESC LIMIT 50');
    $pendingStmt->bind_param('i', $userId);
    $pendingStmt->execute();
    $pending = $pendingStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $pendingStmt->close();
    if (!$pending) return 0;

    $subscriptionsStmt = $mysqli->prepare('SELECT id,endpoint_hash,endpoint_url,public_key,auth_secret FROM pwa_push_subscriptions WHERE user_id=?');
    $subscriptionsStmt->bind_param('i', $userId);
    $subscriptionsStmt->execute();
    $subscriptions = $subscriptionsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $subscriptionsStmt->close();
    if (!$subscriptions) return 0;

    $latest = $pending[0];
    $payload = json_encode([
        'id' => (int)$latest['id'],
        'title' => count($pending) > 1 ? count($pending) . ' new FAMA CBT updates' : $latest['title'],
        'body' => count($pending) > 1 ? $latest['title'] . ' and ' . (count($pending) - 1) . ' more.' : $latest['body'],
        'url' => $latest['action_url'],
        'tag' => 'fama-student-' . $userId,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payload === false) return 0;

    try {
        $webPush = new Minishlink\WebPush\WebPush([
            'VAPID' => [
                'subject' => $config['subject'],
                'publicKey' => $config['public_key'],
                'privateKey' => $config['private_key'],
            ],
        ], ['TTL' => 86400, 'urgency' => 'normal', 'batchSize' => 100]);
        foreach ($subscriptions as $subscription) {
            $webPush->queueNotification(Minishlink\WebPush\Subscription::create([
                'endpoint' => $subscription['endpoint_url'],
                'publicKey' => $subscription['public_key'],
                'authToken' => $subscription['auth_secret'],
                'contentEncoding' => 'aes128gcm',
            ]), $payload);
        }
        $expiredHashes = [];
        $deliverySucceeded = false;
        foreach ($webPush->flush() as $report) {
            if ($report->isSuccess()) $deliverySucceeded = true;
            if ($report->isSubscriptionExpired()) {
                $expiredHashes[] = hash('sha256', $report->getEndpoint());
            }
        }
        if ($expiredHashes) {
            $deleteStmt = $mysqli->prepare('DELETE FROM pwa_push_subscriptions WHERE endpoint_hash=?');
            foreach ($expiredHashes as $endpointHash) {
                $deleteStmt->bind_param('s', $endpointHash);
                $deleteStmt->execute();
            }
            $deleteStmt->close();
        }
        if (!$deliverySucceeded) return 0;
        $updateStmt = $mysqli->prepare('UPDATE student_notifications SET push_sent_at=NOW() WHERE user_id=? AND id=? AND push_sent_at IS NULL');
        $sent = 0;
        foreach ($pending as $notification) {
            $notificationId = (int)$notification['id'];
            $updateStmt->bind_param('ii', $userId, $notificationId);
            $updateStmt->execute();
            $sent += $updateStmt->affected_rows;
        }
        $updateStmt->close();
        return $sent;
    } catch (Throwable $e) {
        error_log('PWA push dispatch failed: ' . $e->getMessage());
        return 0;
    }
}
