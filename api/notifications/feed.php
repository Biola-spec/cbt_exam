<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../includes/notifications.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!isLoggedIn() || getUserRole() !== 'student') {
    http_response_code(401);
    echo json_encode(['error' => 'Sign in as a student to view notifications.']);
    exit;
}
$mysqli = getDBConnection();
if (!$mysqli || !pwaNotificationsReady($mysqli)) {
    http_response_code(503);
    echo json_encode(['error' => 'Notifications are not configured yet.']);
    exit;
}
if (empty($_SESSION['pwa_notification_csrf'])) $_SESSION['pwa_notification_csrf'] = bin2hex(random_bytes(32));
$userId = (int)getUserId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $payload = json_decode((string)file_get_contents('php://input'), true);
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!$token || !hash_equals($_SESSION['pwa_notification_csrf'], $token)) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid notification request. Refresh the page and try again.']);
        exit;
    }
    $action = $payload['action'] ?? '';
    if ($action === 'read_all') {
        $stmt = $mysqli->prepare('UPDATE student_notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
    } elseif ($action === 'read') {
        $notificationId = (int)($payload['id'] ?? 0);
        if ($notificationId > 0) {
            $stmt = $mysqli->prepare('UPDATE student_notifications SET read_at=NOW() WHERE id=? AND user_id=? AND read_at IS NULL');
            $stmt->bind_param('ii', $notificationId, $userId);
            $stmt->execute();
            $stmt->close();
        }
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Unknown notification action.']);
        exit;
    }
}

try {
    pwaSyncStudentNotifications($mysqli, $userId);
    $stmt = $mysqli->prepare('SELECT id,type,title,body,action_url,created_at,read_at FROM student_notifications WHERE user_id=? ORDER BY id DESC LIMIT 30');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $countStmt = $mysqli->prepare('SELECT COUNT(*) AS total FROM student_notifications WHERE user_id=? AND read_at IS NULL');
    $countStmt->bind_param('i', $userId);
    $countStmt->execute();
    $unread = (int)$countStmt->get_result()->fetch_assoc()['total'];
    $countStmt->close();
    echo json_encode([
        'items' => $items,
        'unread_count' => $unread,
        'latest_id' => $items ? (int)$items[0]['id'] : 0,
        'csrf' => $_SESSION['pwa_notification_csrf'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['error' => 'Notifications are temporarily unavailable.']);
}
