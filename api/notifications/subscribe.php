<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../includes/notifications.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!isLoggedIn() || !in_array(getUserRole(), ['student','admin','teacher','admin_teacher'], true)) {
    http_response_code(401); echo json_encode(['error' => 'Sign in first.']); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required.']); exit; }
if (empty($_SESSION['pwa_notification_csrf'])) $_SESSION['pwa_notification_csrf'] = bin2hex(random_bytes(32));
if (!hash_equals($_SESSION['pwa_notification_csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    http_response_code(403); echo json_encode(['error' => 'Invalid notification request.']); exit;
}
$payload = json_decode((string)file_get_contents('php://input'), true);
$endpoint = trim((string)($payload['endpoint'] ?? ''));
$keys = $payload['keys'] ?? [];
$publicKey = trim((string)($keys['p256dh'] ?? ''));
$authSecret = trim((string)($keys['auth'] ?? ''));
$host = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
$allowedHost = $host === 'fcm.googleapis.com'
    || $host === 'fcmregistrations.googleapis.com'
    || $host === 'web.push.apple.com'
    || $host === 'push.services.mozilla.com'
    || str_ends_with($host, '.push.services.mozilla.com')
    || str_ends_with($host, '.notify.windows.com');
if (strlen($endpoint) > 2048 || !str_starts_with($endpoint, 'https://') || !$allowedHost || $publicKey === '' || $authSecret === '') {
    http_response_code(400); echo json_encode(['error' => 'The browser returned an unsupported push subscription.']); exit;
}
$mysqli = getDBConnection();
if (!$mysqli || !pwaNotificationsReady($mysqli)) { http_response_code(503); echo json_encode(['error' => 'Notifications are not configured yet.']); exit; }
$userId = (int)getUserId();
$endpointHash = hash('sha256', $endpoint);
$stmt = $mysqli->prepare('INSERT INTO pwa_push_subscriptions (user_id,endpoint_hash,endpoint_url,public_key,auth_secret) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),endpoint_url=VALUES(endpoint_url),public_key=VALUES(public_key),auth_secret=VALUES(auth_secret),updated_at=NOW()');
$stmt->bind_param('issss', $userId, $endpointHash, $endpoint, $publicKey, $authSecret);
$stmt->execute();
$stmt->close();
echo json_encode(['ok' => true]);
