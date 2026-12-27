<?php
/**
 * Server-side timeout finalizer for Group Exams.
 * Run via CLI cron / Windows Task Scheduler (e.g. every 1 minute):
 *   php cron/finalize_group_exams.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/group_exams.php';

$db = getDBConnection();
if (!$db) {
    fwrite(STDERR, "Database connection failed.\n");
    exit(1);
}
if (!groupExamTablesReady($db)) {
    fwrite(STDERR, "Group exam tables are not installed. Import database/group_exams.sql first.\n");
    exit(1);
}

$total = 0;
do {
    $count = groupExamFinalizeExpired($db);
    $total += $count;
} while ($count >= 200);

echo '[' . groupExamNowString() . " WAT] Finalized {$total} expired group exam attempt(s).\n";
