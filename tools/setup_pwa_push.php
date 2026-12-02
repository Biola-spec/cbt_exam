<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../vendor/autoload.php';
$keyFile = __DIR__ . '/../config/push.local.php';
if (is_file($keyFile)) { fwrite(STDERR, "Push keys already exist at config/push.local.php; remove that file first if rotating keys.\n"); exit(1); }
$keys = Minishlink\WebPush\VAPID::createVapidKeys();
$subject = getenv('PUSH_VAPID_SUBJECT') ?: 'mailto:admin@example.com';
$contents = "<?php\n// Keep this private file out of source control.\nreturn [\n".
    "    'subject' => ".var_export($subject, true).",\n".
    "    'public_key' => ".var_export($keys['publicKey'], true).",\n".
    "    'private_key' => ".var_export($keys['privateKey'], true).",\n".
    "];\n";
if (file_put_contents($keyFile, $contents, LOCK_EX) === false) { fwrite(STDERR, "Could not write config/push.local.php.\n"); exit(1); }
@chmod($keyFile, 0600);
echo "VAPID keys saved to config/push.local.php. Set PUSH_VAPID_SUBJECT to a valid mailto: or HTTPS contact before deployment. Do not share the private key.\n";
