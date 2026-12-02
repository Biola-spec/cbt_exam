<?php
// Public key is safe to send to browsers. Keep the matching private key in
// config/push.local.php or the PUSH_VAPID_PRIVATE_KEY environment variable.
$local = __DIR__ . '/push.local.php';
$localConfig = is_file($local) ? require $local : [];
$localConfig = is_array($localConfig) ? $localConfig : [];

return [
    'subject' => getenv('PUSH_VAPID_SUBJECT') ?: ($localConfig['subject'] ?? ''),
    'public_key' => getenv('PUSH_VAPID_PUBLIC_KEY') ?: ($localConfig['public_key'] ?? ''),
    'private_key' => getenv('PUSH_VAPID_PRIVATE_KEY') ?: ($localConfig['private_key'] ?? ''),
];
