<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../includes/notifications.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!isLoggedIn()) { http_response_code(401); echo json_encode(['error' => 'Sign in first.']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); exit; }
if (empty($_SESSION['pwa_notification_csrf'])) $_SESSION['pwa_notification_csrf'] = bin2hex(random_bytes(32));
if (!hash_equals($_SESSION['pwa_notification_csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(403); echo json_encode(['error' => 'Invalid notification request.']); exit;
}
$payload = json_decode((string)file_get_contents('php://input'), true);
$endpoint = trim((string)($payload['endpoint'] ?? ''));
if ($endpoint === '') { http_response_code(400); echo json_encode(['error' => 'Subscription endpoint required.']); exit; }
$mysqli = getDBConnection();
if ($mysqli) {
    $endpointHash = hash('sha256', $endpoint);
    $userId = (int)getUserId();
    $stmt = $mysqli->prepare('DELETE FROM pwa_push_subscriptions WHERE user_id=? AND endpoint_hash=?');
    $stmt->bind_param('is', $userId, $endpointHash);
    $stmt->execute();
    $stmt->close();
}
echo json_encode(['ok' => true]);
