<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/exam_schedule.php';
require_once '../includes/group_exams.php';

$isGroupCodeSession = groupExamIsGroupCodeSession();
if ((!isLoggedIn() && !$isGroupCodeSession) || getUserRole() !== 'student') {
    header('Location: ../login.php');
    exit();
}

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$mysqli = getDBConnection();
if (!$mysqli || !groupExamTablesReady($mysqli)) {
    http_response_code(503);
    exit('Group exams are not available right now.');
}

$studentId = (int)getUserId();
$groupId = (int)($_GET['group_id'] ?? 0);
if ($isGroupCodeSession && $groupId !== groupExamSessionGroupId()) {
    header('Location: public_exams.php');
    exit();
}

function renderGroupExamNotice(string $title, string $message, string $badge = 'warning', string $backUrl = 'dashboard.php?tab=available'): void {
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php echo htmlspecialchars($title); ?></title>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
        <style>
            body { font-family: 'Plus Jakarta Sans', 'Segoe UI', system-ui, sans-serif; background: radial-gradient(circle at top left, #e8f0ff, #f5f7fb 55%); min-height: 100vh; display: flex; align-items: center; }
        </style>
    </head>
    <body>
    <main class="container py-5">
        <div class="card mx-auto border-0 shadow-lg" style="max-width:540px;border-radius:24px;">
            <div class="card-body p-4 p-md-5 text-center">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle mb-3 bg-<?php echo htmlspecialchars($badge); ?>-subtle text-<?php echo htmlspecialchars($badge); ?>" style="width:72px;height:72px;">
                    <i class="fas fa-circle-info fa-2x"></i>
                </div>
                <h1 class="h4 fw-bold mb-2"><?php echo htmlspecialchars($title); ?></h1>
                <p class="text-muted mb-4"><?php echo $message; ?></p>
                <a href="<?php echo htmlspecialchars($backUrl); ?>" class="btn btn-primary px-4 py-2 rounded-pill fw-semibold">
                    <i class="fas fa-arrow-left me-2"></i>Back to Available Exams
                </a>
            </div>
        </div>
    </main>
    </body>
    </html>
    <?php
    exit();
}

if ($groupId <= 0) {
    header('Location: ' . ($isGroupCodeSession ? 'public_exams.php' : 'dashboard.php?tab=available'));
    exit();
}

$backUrl = $isGroupCodeSession ? 'public_exams.php' : 'dashboard.php?tab=available';
$startResult = groupExamStartOrLoadAttempt($mysqli, $groupId, $studentId);
if (!$startResult['ok'] || empty($startResult['attempt'])) {
    http_response_code(403);
    renderGroupExamNotice('Group Exam Unavailable', htmlspecialchars($startResult['error']), 'warning', $backUrl);
}

$groupAttempt = $startResult['attempt'];
$groupAttemptId = (int)$groupAttempt['id'];

if ($groupAttempt['status'] !== 'in_progress') {
    $timeUp = $groupAttempt['status'] === 'auto_submitted' ? '&time_up=1' : '';
    header('Location: group_exam_completion.php?group_attempt_id=' . $groupAttemptId . $timeUp);
    exit();
}

$payload = groupExamLoadSittingPayload($mysqli, $groupAttemptId, $studentId);
if (!$payload) {
    http_response_code(403);
    renderGroupExamNotice('Access Denied', 'You do not have permission to access this exam sitting.', 'danger', $backUrl);
}
if (!empty($payload['expired'])) {
    $timeUp = ($payload['sitting']['status'] ?? '') === 'auto_submitted' ? '&time_up=1' : '';
    header('Location: group_exam_completion.php?group_attempt_id=' . $groupAttemptId . $timeUp);
    exit();
}

if (empty($_SESSION['group_exam_csrf'])) {
    $_SESSION['group_exam_csrf'] = bin2hex(random_bytes(32));
}

$sitting = $payload['sitting'];
$showCalc = !empty($sitting['show_calculator']);
$showFourFig = !empty($sitting['show_four_figure_table']);
$passportUrl = !empty($sitting['student_passport']) ? '../' . ltrim((string)$sitting['student_passport'], '/') : '../assets/images/default-passport.png';

$clientState = [
    'group_attempt_id' => $groupAttemptId,
    'csrf_token' => $_SESSION['group_exam_csrf'],
    'api_url' => 'group_exam_api.php',
    'completion_url' => 'group_exam_completion.php?group_attempt_id=' . $groupAttemptId,
    'remaining_seconds' => (int)$payload['remaining_seconds'],
    'server_now_epoch' => (int)$payload['server_now_epoch'],
    'expires_epoch' => (int)$payload['expires_epoch'],
    'subjects' => $payload['subjects'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo htmlspecialchars($sitting['title']); ?> · CBT Exam</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --ink: #0f1f3d;
            --ink-muted: #5b6c88;
            --brand: #13408a;
            --brand-2: #2563eb;
            --brand-soft: #eff5ff;
            --emerald: #059669;
            --emerald-soft: #ecfdf5;
            --amber: #d97706;
            --crimson: #dc2626;
            --surface: #ffffff;
            --canvas: #f1f5fb;
            --border: #dfe7f2;
            --shadow-sm: 0 2px 10px rgba(15, 31, 61, 0.05);
            --shadow-md: 0 12px 32px rgba(15, 31, 61, 0.08);
            --shadow-lg: 0 24px 60px rgba(10, 22, 46, 0.24);
            --radius-lg: 20px;
            --radius-md: 14px;
        }
        * { box-sizing: border-box; }
        html, body { height: 100%; }
        body {
            margin: 0;
            background:
                radial-gradient(900px 420px at 0% 0%, rgba(37, 99, 235, 0.07), transparent 60%),
                radial-gradient(760px 360px at 100% 0%, rgba(5, 150, 105, 0.06), transparent 60%),
                var(--canvas);
            color: var(--ink);
            font-family: 'Plus Jakarta Sans', 'Segoe UI', system-ui, -apple-system, sans-serif;
            padding-bottom: 5.5rem;
            -webkit-font-smoothing: antialiased;
        }

        /* Top Sticky Glass Header */
        .cbt-header {
            position: sticky;
            top: 0;
            z-index: 1030;
            background: rgba(12, 34, 74, 0.94);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            color: #fff;
            border-bottom: 1px solid rgba(255, 255, 255, 0.12);
            box-shadow: 0 8px 28px rgba(9, 24, 52, 0.18);
        }
        .cbt-header-top {
            max-width: 1360px;
            margin: 0 auto;
            padding: 0.7rem 1.15rem 0.55rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.85rem;
        }
        .cbt-brand {
            display: flex;
            align-items: center;
            gap: 0.7rem;
            min-width: 0;
            flex: 1;
        }
        .cbt-brand-icon {
            width: 38px;
            height: 38px;
            flex: 0 0 38px;
            border-radius: 12px;
            background: linear-gradient(135deg, #3b82f6, #1d4ed8);
            display: grid;
            place-items: center;
            box-shadow: 0 4px 14px rgba(59, 130, 246, 0.45);
            font-size: 0.95rem;
        }
        .cbt-title {
            font-size: 0.98rem;
            font-weight: 700;
            margin: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            letter-spacing: -0.01em;
        }
        .cbt-subtitle {
            font-size: 0.74rem;
            color: rgba(255, 255, 255, 0.72);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .cbt-header-actions {
            display: flex;
            align-items: center;
            gap: 0.55rem;
            flex-shrink: 0;
        }
        .cbt-tool-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            height: 38px;
            padding: 0 0.85rem;
            border-radius: 11px;
            border: 1px solid rgba(255, 255, 255, 0.2);
            background: rgba(255, 255, 255, 0.1);
            color: #fff;
            font-size: 0.82rem;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s, border-color 0.15s, transform 0.12s;
        }
        .cbt-tool-btn:hover { background: rgba(255, 255, 255, 0.2); border-color: rgba(255,255,255,0.35); transform: translateY(-1px); }
        .cbt-timer {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            height: 38px;
            padding: 0 0.95rem;
            border-radius: 11px;
            background: rgba(255, 255, 255, 0.13);
            border: 1.5px solid rgba(255, 255, 255, 0.28);
            font-family: 'JetBrains Mono', ui-monospace, monospace;
            font-size: 1rem;
            font-weight: 700;
            letter-spacing: 0.03em;
            color: #fff;
            min-width: 126px;
            justify-content: center;
            transition: background 0.25s, border-color 0.25s, color 0.25s;
        }
        .cbt-timer.warning {
            background: #f59e0b;
            border-color: #fde68a;
            color: #111827;
        }
        .cbt-timer.danger {
            background: #ef4444;
            border-color: #fecaca;
            color: #fff;
            animation: timerPulse 1s ease-in-out infinite;
        }
        @keyframes timerPulse {
            0%, 100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.45); }
            50% { box-shadow: 0 0 0 7px rgba(239, 68, 68, 0); }
        }

        /* Overall thin progress strip under header */
        .cbt-progress-strip {
            height: 3px;
            background: rgba(255, 255, 255, 0.14);
            width: 100%;
            overflow: hidden;
        }
        .cbt-progress-strip > span {
            display: block;
            height: 100%;
            width: 0%;
            background: linear-gradient(90deg, #34d399, #60a5fa);
            transition: width 0.35s ease;
        }

        /* Subject Tabs Pill Strip */
        .cbt-tabs-wrap {
            max-width: 1360px;
            margin: 0 auto;
            padding: 0.55rem 1.15rem 0.65rem;
            overflow-x: auto;
            scrollbar-width: none;
            -webkit-overflow-scrolling: touch;
        }
        .cbt-tabs-wrap::-webkit-scrollbar { display: none; }
        .cbt-tabs {
            display: inline-flex;
            gap: 0.45rem;
            min-width: 100%;
        }
        .cbt-tab {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.48rem 0.9rem;
            border-radius: 999px;
            border: 1px solid rgba(255, 255, 255, 0.16);
            background: rgba(255, 255, 255, 0.08);
            color: rgba(255, 255, 255, 0.88);
            font-size: 0.83rem;
            font-weight: 600;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.16s ease;
        }
        .cbt-tab:hover { background: rgba(255, 255, 255, 0.18); color: #fff; }
        .cbt-tab.active {
            background: #fff;
            color: var(--ink);
            border-color: #fff;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.18);
            font-weight: 700;
        }
        .cbt-tab-badge {
            font-size: 0.7rem;
            font-weight: 700;
            padding: 0.16rem 0.48rem;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.16);
            color: inherit;
            font-variant-numeric: tabular-nums;
        }
        .cbt-tab.active .cbt-tab-badge {
            background: var(--brand-soft);
            color: var(--brand);
        }
        .cbt-tab-badge.complete {
            background: var(--emerald) !important;
            color: #fff !important;
        }

        /* Main Workspace Grid */
        .cbt-main {
            max-width: 1360px;
            margin: 1.25rem auto 0;
            padding: 0 1.15rem;
            display: grid;
            grid-template-columns: minmax(0, 1fr) 318px;
            gap: 1.25rem;
            align-items: start;
        }
        .surface-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-md);
            overflow: hidden;
        }

        /* Question Card */
        .q-card-inner { padding: clamp(1.1rem, 2.6vw, 1.9rem); }
        .q-meta-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding-bottom: 1rem;
            margin-bottom: 1.25rem;
            border-bottom: 1px solid #edf2f8;
            flex-wrap: wrap;
        }
        .q-subject-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.32rem 0.75rem;
            border-radius: 999px;
            background: var(--brand-soft);
            color: var(--brand);
            font-size: 0.78rem;
            font-weight: 700;
        }
        .q-counter {
            font-size: 0.92rem;
            font-weight: 700;
            color: var(--ink);
        }
        .q-counter span { color: var(--ink-muted); font-weight: 500; }
        .save-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            font-size: 0.75rem;
            font-weight: 600;
            padding: 0.28rem 0.68rem;
            border-radius: 999px;
            background: #f1f5f9;
            color: var(--ink-muted);
            transition: all 0.2s;
        }
        .save-pill::before {
            content: '';
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #94a3b8;
        }
        .save-pill.saving { background: #fef3c7; color: #92400e; }
        .save-pill.saving::before { background: #f59e0b; }
        .save-pill.saved { background: var(--emerald-soft); color: #065f46; }
        .save-pill.saved::before { background: var(--emerald); }
        .save-pill.error { background: #fee2e2; color: #991b1b; }
        .save-pill.error::before { background: var(--crimson); }

        .passage-card {
            background: linear-gradient(180deg, #f3f8ff, #f9fbff);
            border: 1px solid #cfe0f9;
            border-left: 4px solid var(--brand-2);
            border-radius: var(--radius-md);
            padding: 1rem 1.2rem;
            margin-bottom: 1.25rem;
            max-height: 260px;
            overflow-y: auto;
            font-size: 0.95rem;
            line-height: 1.7;
        }
        .passage-card img { display: block; width: auto; height: auto; max-width: min(100%, 460px); max-height: 260px; object-fit: contain; border-radius: 10px; margin: 0.6rem 0; }
        .passage-card svg { max-width: min(100%, 460px); max-height: 260px; height: auto; }

        .q-stem {
            font-size: clamp(1rem, 1.45vw, 1.14rem);
            line-height: 1.74;
            color: var(--ink);
            font-weight: 500;
            margin-bottom: 1.4rem;
            animation: qFade 0.18s ease;
        }
        @keyframes qFade {
            from { opacity: 0.45; transform: translateY(4px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .q-stem img { display: block; width: auto; height: auto; max-width: min(100%, 420px); max-height: 280px; object-fit: contain; border-radius: 10px; margin: 0.65rem 0; }
        .q-stem svg { max-width: min(100%, 420px); max-height: 280px; height: auto; border-radius: 10px; margin: 0.4rem 0; }
        .q-stem math, .opt-text math { display: inline-block; max-width: 100%; overflow-x: auto; vertical-align: middle; }

        /* Modern Option Cards */
        .options-stack { display: flex; flex-direction: column; gap: 0.7rem; }
        .opt-card {
            position: relative;
            display: flex;
            align-items: center;
            gap: 0.9rem;
            width: 100%;
            text-align: left;
            padding: 0.9rem 1.05rem;
            border-radius: var(--radius-md);
            border: 1.5px solid #dce5f0;
            background: #fff;
            cursor: pointer;
            transition: border-color 0.14s ease, background 0.14s ease, transform 0.1s ease, box-shadow 0.14s ease;
        }
        .opt-card:hover {
            border-color: #7aa7ee;
            background: #f6faff;
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(37, 99, 235, 0.08);
        }
        .opt-card:active { transform: translateY(0); }
        .opt-card.selected {
            border-color: var(--brand-2);
            background: linear-gradient(90deg, #edf4ff, #f5f9ff);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14);
        }
        .opt-key {
            flex: 0 0 38px;
            width: 38px;
            height: 38px;
            border-radius: 11px;
            background: #f1f5f9;
            border: 1px solid #d5dfec;
            color: #334155;
            font-weight: 800;
            font-size: 0.9rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: all 0.14s ease;
        }
        .opt-card.selected .opt-key {
            background: linear-gradient(135deg, var(--brand), var(--brand-2));
            border-color: var(--brand-2);
            color: #fff;
            box-shadow: 0 4px 10px rgba(37, 99, 235, 0.28);
        }
        .opt-text {
            flex: 1;
            min-width: 0;
            font-size: 0.98rem;
            line-height: 1.52;
            color: #1e293b;
        }
        .opt-text img { display: block; width: auto; height: auto; max-width: min(100%, 240px); max-height: 150px; object-fit: contain; border-radius: 8px; margin: 0.35rem 0; }
        .opt-text svg { max-width: min(100%, 240px); max-height: 150px; height: auto; }
        .opt-tick {
            flex: 0 0 26px;
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: #d1fae5;
            color: var(--emerald);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.78rem;
            font-weight: 900;
            opacity: 0;
            transform: scale(0.7);
            transition: all 0.16s ease;
        }
        .opt-card.selected .opt-tick { opacity: 1; transform: scale(1); }

        /* Action Footer Inside Question Card */
        .q-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            margin-top: 1.6rem;
            padding-top: 1.15rem;
            border-top: 1px solid #edf2f8;
            flex-wrap: wrap;
        }
        .nav-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.65rem 1.25rem;
            border-radius: 12px;
            font-weight: 700;
            font-size: 0.9rem;
            transition: transform 0.12s, box-shadow 0.15s;
        }
        .nav-btn:not(:disabled):hover { transform: translateY(-1px); }
        .shortcut-strip {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-size: 0.74rem;
            color: var(--ink-muted);
            background: #f6f9fd;
            border: 1px solid #e4ecf5;
            border-radius: 999px;
            padding: 0.35rem 0.85rem;
        }
        .shortcut-strip kbd {
            background: #fff;
            border: 1px solid #cbd5e1;
            border-bottom-width: 2px;
            color: var(--ink);
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.68rem;
            padding: 0.05rem 0.34rem;
            border-radius: 5px;
            font-weight: 700;
        }

        /* Sidebar */
        .cbt-sidebar { position: sticky; top: 124px; }
        .cand-head {
            display: flex;
            align-items: center;
            gap: 0.8rem;
            padding: 1rem 1.15rem;
            background: linear-gradient(135deg, #f8fbff, #eef4fd);
            border-bottom: 1px solid var(--border);
        }
        .cand-avatar {
            width: 50px;
            height: 50px;
            border-radius: 14px;
            object-fit: cover;
            border: 2px solid #fff;
            box-shadow: 0 4px 12px rgba(15, 31, 61, 0.14);
            background: #fff;
        }
        .cand-name { font-size: 0.9rem; font-weight: 700; color: var(--ink); line-height: 1.25; }
        .cand-class { font-size: 0.75rem; color: var(--ink-muted); }
        .sidebar-body { padding: 1.1rem 1.15rem; }
        .grid-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.75rem;
        }
        .grid-title { font-size: 0.82rem; font-weight: 700; color: var(--ink); }
        .grid-pill {
            font-size: 0.73rem;
            font-weight: 700;
            padding: 0.18rem 0.55rem;
            border-radius: 999px;
            background: var(--emerald-soft);
            color: var(--emerald);
            font-variant-numeric: tabular-nums;
        }
        .q-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 0.42rem;
            max-height: 300px;
            overflow-y: auto;
            padding: 2px;
        }
        .q-num-btn {
            height: 38px;
            border-radius: 10px;
            border: 1px solid #d5dfec;
            background: #f5f8fc;
            color: #3b4c68;
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.12s ease;
            font-variant-numeric: tabular-nums;
        }
        .q-num-btn:hover { border-color: var(--brand-2); color: var(--brand-2); background: var(--brand-soft); transform: translateY(-1px); }
        .q-num-btn.answered {
            background: var(--emerald);
            border-color: var(--emerald);
            color: #fff;
        }
        .q-num-btn.current {
            background: linear-gradient(135deg, var(--brand), var(--brand-2));
            border-color: var(--brand);
            color: #fff;
            box-shadow: 0 4px 10px rgba(37, 99, 235, 0.3);
        }
        .legend-row {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem 0.85rem;
            margin-top: 0.85rem;
            font-size: 0.72rem;
            color: var(--ink-muted);
        }
        .legend-row span { display: inline-flex; align-items: center; gap: 0.32rem; }
        .legend-row i {
            width: 10px;
            height: 10px;
            border-radius: 3px;
            display: inline-block;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
        }
        .legend-row .l-cur { background: var(--brand-2); border-color: var(--brand-2); }
        .legend-row .l-ans { background: var(--emerald); border-color: var(--emerald); }

        .total-meter {
            margin: 1rem 0 0.85rem;
            padding: 0.75rem 0.85rem;
            border-radius: 12px;
            background: #f7faff;
            border: 1px solid #e4ecf6;
        }
        .total-meter-bar {
            height: 7px;
            border-radius: 999px;
            background: #e2e8f0;
            overflow: hidden;
            margin-top: 0.45rem;
        }
        .total-meter-bar > span {
            display: block;
            height: 100%;
            width: 0%;
            border-radius: 999px;
            background: linear-gradient(90deg, var(--brand-2), var(--emerald));
            transition: width 0.3s ease;
        }
        .submit-all-btn {
            width: 100%;
            padding: 0.72rem 1rem;
            border: 0;
            border-radius: 12px;
            background: linear-gradient(135deg, #dc2626, #b91c1c);
            color: #fff;
            font-weight: 700;
            font-size: 0.9rem;
            box-shadow: 0 6px 18px rgba(220, 38, 38, 0.25);
            cursor: pointer;
            transition: transform 0.12s, box-shadow 0.16s;
        }
        .submit-all-btn:hover { transform: translateY(-1px); box-shadow: 0 10px 22px rgba(220, 38, 38, 0.32); }

        /* Mobile Bottom Quick-Bar */
        .mobile-dock {
            display: none;
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            z-index: 1025;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(12px);
            border-top: 1px solid var(--border);
            padding: 0.55rem 0.75rem calc(0.55rem + env(safe-area-inset-bottom));
            gap: 0.5rem;
            box-shadow: 0 -6px 24px rgba(15, 31, 61, 0.08);
        }

        /* Responsive Scientific Calculator */
        #calcFab {
            position: fixed;
            right: 20px;
            bottom: 20px;
            z-index: 1045;
            width: 56px;
            height: 56px;
            border-radius: 18px;
            border: 0;
            background: linear-gradient(135deg, #0f172a, #1e3a8a);
            color: #fff;
            font-size: 1.25rem;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.35);
            cursor: pointer;
            transition: transform 0.15s, box-shadow 0.15s;
        }
        #calcFab:hover { transform: translateY(-2px) scale(1.03); box-shadow: 0 14px 32px rgba(15, 23, 42, 0.42); }
        #calcBackdrop {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 1049;
            background: rgba(9, 17, 34, 0.38);
            backdrop-filter: blur(2px);
        }
        #calcPanel {
            position: fixed;
            right: 20px;
            bottom: 86px;
            z-index: 1050;
            width: min(320px, calc(100vw - 24px));
            max-height: calc(100dvh - 96px);
            overflow: hidden;
            border-radius: 18px;
            background: linear-gradient(180deg, #131b2e 0%, #0d1321 100%);
            border: 1px solid rgba(255, 255, 255, 0.14);
            box-shadow: var(--shadow-lg);
            color: #fff;
            opacity: 0;
            pointer-events: none;
            transform: translateY(14px) scale(0.97);
            transition: opacity 0.18s ease, transform 0.18s ease;
            touch-action: none;
        }
        #calcPanel.open {
            opacity: 1;
            pointer-events: auto;
            transform: translateY(0) scale(1);
        }
        .calc-handle {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.5rem 0.75rem;
            background: rgba(255, 255, 255, 0.05);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            cursor: grab;
            user-select: none;
            touch-action: none;
        }
        .calc-handle:active { cursor: grabbing; }
        .calc-screen {
            margin: 0.55rem 0.7rem 0.45rem;
            padding: 0.42rem 0.7rem;
            border-radius: 11px;
            background: #070b14;
            border: 1px solid rgba(148, 163, 184, 0.22);
            box-shadow: inset 0 2px 10px rgba(0, 0, 0, 0.45);
        }
        .calc-expr {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.78rem;
            color: #94a3b8;
            min-height: 1.15rem;
            text-align: right;
            overflow-x: auto;
            white-space: nowrap;
        }
        .calc-main-val {
            font-family: 'JetBrains Mono', monospace;
            font-size: clamp(1.2rem, 4vw, 1.5rem);
            font-weight: 700;
            color: #5eead4;
            text-align: right;
            overflow-x: auto;
            white-space: nowrap;
            line-height: 1.25;
        }
        .calc-meta-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0 0.7rem 0.45rem;
        }
        .calc-mode-pill {
            border: 1px solid rgba(96, 165, 250, 0.45);
            background: rgba(59, 130, 246, 0.18);
            color: #93c5fd;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 700;
            padding: 0.18rem 0.62rem;
            cursor: pointer;
        }
        .calc-status { font-size: 0.67rem; color: #94a3b8; }
        .calc-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 0.32rem;
            padding: 0 0.7rem 0.65rem;
        }
        .calc-key {
            height: clamp(34px, 4.8vh, 40px);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 9px;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: clamp(0.74rem, 2.2vw, 0.84rem);
            font-weight: 700;
            color: #f1f5f9;
            background: rgba(255, 255, 255, 0.08);
            cursor: pointer;
            transition: transform 0.08s ease, background 0.12s ease;
            touch-action: manipulation;
        }
        .calc-key:hover { background: rgba(255, 255, 255, 0.16); }
        .calc-key:active { transform: scale(0.95); }
        .calc-key.fn { background: rgba(59, 130, 246, 0.18); border-color: rgba(59, 130, 246, 0.28); color: #bfdbfe; font-size: 0.78rem; }
        .calc-key.op { background: rgba(245, 158, 11, 0.2); border-color: rgba(245, 158, 11, 0.32); color: #fde68a; font-size: 1.05rem; }
        .calc-key.danger { background: rgba(239, 68, 68, 0.22); border-color: rgba(239, 68, 68, 0.34); color: #fecaca; font-size: 0.78rem; }
        .calc-key.eq {
            background: linear-gradient(135deg, #10b981, #059669);
            border-color: #34d399;
            color: #fff;
            font-size: 1.15rem;
            box-shadow: 0 4px 14px rgba(16, 185, 129, 0.35);
        }
        .calc-key.span-2 { grid-column: span 2; }

        .submit-subject-list { display: grid; gap: 0.65rem; }
        .submit-subject-card {
            padding: 0.75rem;
            border: 1px solid #e1e8f0;
            border-radius: 13px;
            background: linear-gradient(145deg, #fff, #f8fbff);
        }
        .submit-subject-title { margin-bottom: 0.55rem; color: #183456; font-size: 0.92rem; font-weight: 750; }
        .submit-count-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.5rem; }
        .submit-count-cell { display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; padding: 0.48rem 0.6rem; border-radius: 9px; background: #f0f5fb; }
        .submit-count-label { color: #61728a; font-size: 0.76rem; font-weight: 650; }
        .submit-count-value { color: #243c5a; font-size: 0.92rem; font-weight: 800; font-variant-numeric: tabular-nums; }
        .submit-count-cell.is-answered { background: #ecfdf5; }
        .submit-count-cell.is-answered .submit-count-value { color: #07805b; }
        .submit-count-cell.is-skipped.has-skipped { background: #fff1f2; }
        .submit-count-cell.is-skipped.has-skipped .submit-count-value { color: #dc3545; }
        @media (max-width: 575.98px) {
            .submit-subject-list { gap: 0.5rem; }
            .submit-subject-card { padding: 0.65rem; }
            .submit-count-grid { gap: 0.4rem; }
            .submit-count-cell { display: block; padding: 0.42rem 0.5rem; }
            .submit-count-label, .submit-count-value { display: block; }
            .submit-count-label { margin-bottom: 0.1rem; }
        }

        /* Breakpoints */
        @media (max-width: 991.98px) {
            .cbt-main { grid-template-columns: minmax(0, 1fr); }
            .cbt-sidebar { position: static; }
            .cbt-header-top { padding: 0.6rem 0.85rem 0.45rem; }
            .cbt-tabs-wrap { padding: 0.45rem 0.85rem 0.55rem; }
            .cbt-main { padding: 0 0.85rem; margin-top: 0.9rem; }
            .mobile-dock { display: flex; }
            #calcFab { bottom: 72px; right: 14px; width: 50px; height: 50px; border-radius: 15px; }
        }
        @media (max-width: 575.98px) {
            .cbt-brand-icon { display: none; }
            .cbt-timer { min-width: 108px; font-size: 0.88rem; padding: 0 0.65rem; height: 34px; }
            .cbt-tool-btn span { display: none; }
            .cbt-tool-btn { height: 34px; padding: 0 0.6rem; }
            .shortcut-strip { display: none; }
            .opt-card { padding: 0.8rem 0.85rem; gap: 0.7rem; }
            .opt-key { flex: 0 0 34px; width: 34px; height: 34px; }
            .q-footer { display: none; }
            /* Compact floating calculator */
            #calcPanel {
                left: auto;
                right: 10px;
                bottom: calc(76px + env(safe-area-inset-bottom));
                width: min(310px, calc(100vw - 20px));
                max-height: calc(100dvh - 92px);
                transform: translateY(10px) scale(0.96);
                border-radius: 16px;
            }
            .calc-handle { padding: 0.42rem 0.65rem; }
            #calcBackdrop.open { display: none; }
            .calc-screen { margin: 0.45rem 0.55rem 0.35rem; padding: 0.36rem 0.55rem; }
            .calc-expr { min-height: .9rem; font-size: .68rem; }
            .calc-main-val { font-size: 1.18rem; }
            .calc-meta-row { padding: 0 0.6rem 0.35rem; }
            .calc-status { display: none; }
            .calc-grid { gap: 0.25rem; padding: 0 0.55rem 0.55rem; }
            .calc-key { height: 31px; border-radius: 8px; font-size: .75rem; }
            .calc-key.fn, .calc-key.danger { font-size: .68rem; }
            .calc-key.op { font-size: .9rem; }
            .calc-key.eq { font-size: 1rem; }
        }
    </style>
    <link rel="stylesheet" href="../assets/css/exam-workspace.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/exam-workspace.css'); ?>">
</head>
<body class="group-exam-workspace">

<header class="cbt-header">
    <div class="cbt-header-top">
        <div class="cbt-brand">
            <div class="cbt-brand-icon"><i class="fas fa-layer-group"></i></div>
            <div style="min-width:0;">
                <h1 class="cbt-title"><?php echo htmlspecialchars($sitting['title']); ?></h1>
                <div class="cbt-subtitle"><?php echo htmlspecialchars($sitting['class_name']); ?> · <?php echo htmlspecialchars($sitting['student_name']); ?></div>
            </div>
        </div>
        <div class="cbt-header-actions">
            <?php if ($showCalc): ?>
                <button type="button" class="cbt-tool-btn" id="headerCalcBtn" title="Toggle Scientific Calculator">
                    <i class="fas fa-calculator"></i><span>Calculator</span>
                </button>
            <?php endif; ?>
            <?php if ($showFourFig): ?>
                <button type="button" class="cbt-tool-btn" data-open-four-fig="1" title="Toggle Nigerian 4-Figure Table" aria-expanded="false" aria-controls="fourFigPanel">
                    <i class="fas fa-table"></i><span>4-Fig Table</span>
                </button>
            <?php endif; ?>
            <div class="cbt-timer" id="timerBox" aria-live="polite" title="Remaining time">
                <i class="fas fa-clock"></i>
                <span id="timerText">--:--:--</span>
            </div>
        </div>
    </div>
    <div class="cbt-progress-strip" aria-hidden="true"><span id="headerProgressBar"></span></div>
    <div class="cbt-tabs-wrap">
        <nav class="cbt-tabs" id="subjectTabsBar" aria-label="Subject tabs" role="tablist"></nav>
    </div>
</header>

<main class="cbt-main">
    <!-- Question Surface -->
    <section class="surface-card">
        <div class="q-card-inner">
            <div id="passageContainer" style="display:none;"></div>

            <div class="q-meta-bar">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="q-subject-pill"><i class="fas fa-book-open"></i><span id="subjectBadge">Subject</span></span>
                    <div class="q-counter" id="questionNumberLabel">Question 1 <span>of 1</span></div>
                </div>
                <div class="save-pill" id="saveStatus" aria-live="polite">Ready</div>
            </div>

            <div class="q-stem" id="questionText"></div>
            <div class="options-stack" id="optionsContainer" role="radiogroup" aria-label="Answer options"></div>

            <div class="q-footer">
                <button type="button" class="btn btn-outline-secondary nav-btn" id="prevBtn">
                    <i class="fas fa-arrow-left"></i> Previous
                </button>
                <div class="shortcut-strip">
                    <kbd>A</kbd>–<kbd id="maxOptionKey">D</kbd> Answer
                    <span>·</span><kbd>P</kbd> Prev
                    <span>·</span><kbd>N</kbd> Next
                    <span>·</span><kbd>S</kbd> Submit
                </div>
                <button type="button" class="btn btn-primary nav-btn" id="nextBtn">
                    Next <i class="fas fa-arrow-right"></i>
                </button>
            </div>
        </div>
    </section>

    <!-- Candidate & Numbered Grid Sidebar -->
    <aside class="cbt-sidebar" id="gridSidebar">
        <div class="surface-card">
            <div class="cand-head">
                <img class="cand-avatar" src="<?php echo htmlspecialchars($passportUrl); ?>" alt="Passport" onerror="this.src='../assets/images/default-passport.png'">
                <div style="min-width:0;">
                    <div class="cand-name text-truncate"><?php echo htmlspecialchars($sitting['student_name']); ?></div>
                    <div class="cand-class"><?php echo htmlspecialchars($sitting['class_name']); ?></div>
                </div>
            </div>
            <div class="sidebar-body">
                <div class="grid-head">
                    <span class="grid-title" id="gridSubjectTitle">Questions</span>
                    <span class="grid-pill" id="gridAnsweredBadge">0 / 0</span>
                </div>
                <div class="q-grid" id="questionGrid"></div>
                <div class="legend-row">
                    <span><i class="l-cur"></i>Current</span>
                    <span><i class="l-ans"></i>Answered</span>
                    <span><i></i>Unanswered</span>
                </div>
                <div class="total-meter">
                    <div class="d-flex justify-content-between align-items-center small">
                        <span class="text-muted fw-semibold">Overall Progress</span>
                        <strong id="totalAnsweredLabel">0 / 0</strong>
                    </div>
                    <div class="total-meter-bar"><span id="totalProgressBar"></span></div>
                </div>
                <button type="button" class="submit-all-btn" id="openSubmitBtn">
                    <i class="fas fa-paper-plane me-2"></i>Submit All Subjects (S)
                </button>
            </div>
        </div>
    </aside>
</main>

<!-- Mobile Sticky Bottom Controls -->
<div class="mobile-dock">
    <button type="button" class="btn btn-outline-secondary flex-fill fw-semibold rounded-3" id="mPrevBtn"><i class="fas fa-arrow-left me-1"></i>Prev</button>
    <a href="#gridSidebar" class="btn btn-light border fw-semibold rounded-3 px-3" title="Jump to question grid"><i class="fas fa-grip"></i></a>
    <button type="button" class="btn btn-primary flex-fill fw-semibold rounded-3" id="mNextBtn">Next<i class="fas fa-arrow-right ms-1"></i></button>
    <button type="button" class="btn btn-danger fw-semibold rounded-3 px-3" id="mSubmitBtn" title="Submit"><i class="fas fa-check"></i></button>
</div>

<!-- Submit Confirmation Modal -->
<div class="modal fade" id="submitModal" tabindex="-1" aria-labelledby="submitModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius:20px;overflow:hidden;">
            <div class="modal-header border-0 text-white" style="background:linear-gradient(125deg,#0f2a5e,#1d4ed8);">
                <h5 class="modal-title fw-bold" id="submitModalLabel"><i class="fas fa-check-circle me-2"></i>Ready to Submit?</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <p class="text-muted small mb-3">Review your answered count for each subject. Once submitted, all subjects are scored immediately and cannot be changed.</p>
                <div class="submit-subject-list" id="submitSummaryList" aria-live="polite"></div>
                <div class="alert alert-warning small rounded-3 mt-3 mb-0" id="submitUnansweredWarn" style="display:none;"></div>
            </div>
            <div class="modal-footer border-0 bg-light px-4 py-3">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-3" data-bs-dismiss="modal">Keep Working</button>
                <button type="button" class="btn btn-success rounded-pill px-4 fw-bold" id="confirmSubmitBtn">
                    <i class="fas fa-paper-plane me-1"></i>Yes, Submit Exam
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Responsive Offline Scientific Calculator -->
<?php if ($showCalc): ?>
<button type="button" id="calcFab" title="Open Scientific Calculator" aria-label="Open Scientific Calculator">
    <i class="fas fa-calculator"></i>
</button>
<div id="calcBackdrop" aria-hidden="true"></div>
<div id="calcPanel" role="dialog" aria-label="Scientific Calculator" tabindex="-1">
    <div class="calc-handle" id="calcHandle">
        <span class="fw-bold small d-inline-flex align-items-center gap-2"><i class="fas fa-grip-lines opacity-50 d-none d-sm-inline"></i><i class="fas fa-calculator text-info"></i>Scientific Calculator</span>
        <button type="button" class="btn-close btn-close-white" id="closeCalc" aria-label="Close calculator"></button>
    </div>
    <div class="calc-screen">
        <div class="calc-expr" id="calcExpr">&nbsp;</div>
        <div class="calc-main-val" id="calcDisplay">0</div>
    </div>
    <div class="calc-meta-row">
        <div class="d-flex align-items-center gap-2">
            <button type="button" class="calc-mode-pill" id="calcAngleMode">DEG</button>
            <button type="button" class="calc-mode-pill" id="calcResetPos" title="Reset position" style="background:rgba(255,255,255,0.06);border-color:rgba(255,255,255,0.16);color:#cbd5e1;"><i class="fas fa-rotate-left"></i></button>
        </div>
        <span class="calc-status" id="calcStatus">Ready · keyboard supported</span>
    </div>
    <div class="calc-grid" id="calcGrid">
        <button type="button" class="calc-key fn" data-val="sin(">sin</button>
        <button type="button" class="calc-key fn" data-val="cos(">cos</button>
        <button type="button" class="calc-key fn" data-val="tan(">tan</button>
        <button type="button" class="calc-key fn" data-val="log(">log</button>
        <button type="button" class="calc-key fn" data-val="ln(">ln</button>

        <button type="button" class="calc-key fn" data-val="sqrt(">√x</button>
        <button type="button" class="calc-key fn" data-val="^2">x²</button>
        <button type="button" class="calc-key fn" data-val="^">xʸ</button>
        <button type="button" class="calc-key fn" data-val="pi">π</button>
        <button type="button" class="calc-key fn" data-val="exp(">eˣ</button>

        <button type="button" class="calc-key fn" data-val="(">(</button>
        <button type="button" class="calc-key fn" data-val=")">)</button>
        <button type="button" class="calc-key fn" data-val="%">%</button>
        <button type="button" class="calc-key danger" data-val="DEL">DEL</button>
        <button type="button" class="calc-key danger" data-val="AC">AC</button>

        <button type="button" class="calc-key" data-val="7">7</button>
        <button type="button" class="calc-key" data-val="8">8</button>
        <button type="button" class="calc-key" data-val="9">9</button>
        <button type="button" class="calc-key op" data-val="/">÷</button>
        <button type="button" class="calc-key fn" data-val="ANS">ANS</button>

        <button type="button" class="calc-key" data-val="4">4</button>
        <button type="button" class="calc-key" data-val="5">5</button>
        <button type="button" class="calc-key" data-val="6">6</button>
        <button type="button" class="calc-key op" data-val="*">×</button>
        <button type="button" class="calc-key fn" data-val="!">n!</button>

        <button type="button" class="calc-key" data-val="1">1</button>
        <button type="button" class="calc-key" data-val="2">2</button>
        <button type="button" class="calc-key" data-val="3">3</button>
        <button type="button" class="calc-key op" data-val="-">−</button>
        <button type="button" class="calc-key op" data-val="+">+</button>

        <button type="button" class="calc-key span-2" data-val="0">0</button>
        <button type="button" class="calc-key" data-val=".">.</button>
        <button type="button" class="calc-key eq span-2" data-val="=">=</button>
    </div>
</div>
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(() => {
    const STATE = <?php echo json_encode($clientState, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const subjects = STATE.subjects || [];
    const tabMemory = subjects.map(() => 0);
    let activeTab = 0;
    let remainingSeconds = Math.max(0, Number(STATE.remaining_seconds) || 0);
    let localSyncAnchorMs = Date.now();
    let deadlineSeconds = remainingSeconds;
    let isSubmitting = false;
    let isExpired = false;

    const tabsBar = document.getElementById('subjectTabsBar');
    const timerBox = document.getElementById('timerBox');
    const timerText = document.getElementById('timerText');
    const passageContainer = document.getElementById('passageContainer');
    const subjectBadge = document.getElementById('subjectBadge');
    const questionNumberLabel = document.getElementById('questionNumberLabel');
    const saveStatus = document.getElementById('saveStatus');
    const questionText = document.getElementById('questionText');
    const optionsContainer = document.getElementById('optionsContainer');
    const prevBtn = document.getElementById('prevBtn');
    const nextBtn = document.getElementById('nextBtn');
    const mPrevBtn = document.getElementById('mPrevBtn');
    const mNextBtn = document.getElementById('mNextBtn');
    const mSubmitBtn = document.getElementById('mSubmitBtn');
    const maxOptionKeyEl = document.getElementById('maxOptionKey');
    const gridSubjectTitle = document.getElementById('gridSubjectTitle');
    const gridAnsweredBadge = document.getElementById('gridAnsweredBadge');
    const questionGrid = document.getElementById('questionGrid');
    const totalAnsweredLabel = document.getElementById('totalAnsweredLabel');
    const totalProgressBar = document.getElementById('totalProgressBar');
    const headerProgressBar = document.getElementById('headerProgressBar');
    const openSubmitBtn = document.getElementById('openSubmitBtn');
    const submitModalEl = document.getElementById('submitModal');
    const submitModal = new bootstrap.Modal(submitModalEl);
    const confirmSubmitBtn = document.getElementById('confirmSubmitBtn');

    function setSaveStatus(text, cls) {
        saveStatus.textContent = text;
        saveStatus.className = 'save-pill ' + (cls || '');
    }

    function escapeHtml(str) {
        const d = document.createElement('div');
        d.textContent = str ?? '';
        return d.innerHTML;
    }

    function computeTotals() {
        let totalAns = 0;
        let totalQ = 0;
        subjects.forEach((s) => {
            let ans = 0;
            s.questions.forEach((q) => { if (q.selected) ans++; });
            s.answered_count = ans;
            totalAns += ans;
            totalQ += s.questions.length;
        });
        totalAnsweredLabel.textContent = totalAns + ' / ' + totalQ;
        const pct = totalQ > 0 ? Math.round((totalAns / totalQ) * 100) : 0;
        totalProgressBar.style.width = pct + '%';
        headerProgressBar.style.width = pct + '%';
    }

    function renderTabs() {
        tabsBar.innerHTML = '';
        subjects.forEach((s, idx) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'cbt-tab' + (idx === activeTab ? ' active' : '');
            btn.setAttribute('role', 'tab');
            btn.setAttribute('aria-selected', idx === activeTab ? 'true' : 'false');

            const nameSpan = document.createElement('span');
            nameSpan.textContent = s.subject_name;

            const badge = document.createElement('span');
            const isComplete = s.questions.length > 0 && s.answered_count >= s.questions.length;
            badge.className = 'cbt-tab-badge' + (isComplete ? ' complete' : '');
            badge.textContent = s.answered_count + '/' + s.questions.length;

            btn.appendChild(nameSpan);
            btn.appendChild(badge);
            btn.addEventListener('click', () => switchTab(idx));
            tabsBar.appendChild(btn);
        });
    }

    function renderGrid() {
        const subj = subjects[activeTab];
        const qIdx = tabMemory[activeTab] || 0;
        gridSubjectTitle.textContent = subj.subject_name;
        gridAnsweredBadge.textContent = subj.answered_count + ' / ' + subj.questions.length;
        questionGrid.innerHTML = '';

        subj.questions.forEach((q, idx) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            let cls = 'q-num-btn';
            if (idx === qIdx) cls += ' current';
            else if (q.selected) cls += ' answered';
            btn.className = cls;
            btn.textContent = String(idx + 1);
            btn.setAttribute('aria-label', 'Question ' + (idx + 1) + (q.selected ? ', answered' : ', unanswered'));
            btn.addEventListener('click', () => {
                tabMemory[activeTab] = idx;
                renderQuestion();
                renderGrid();
                if (window.innerWidth < 992) window.scrollTo({ top: 0, behavior: 'smooth' });
            });
            questionGrid.appendChild(btn);
        });
    }

    function renderQuestion() {
        const subj = subjects[activeTab];
        const qIdx = tabMemory[activeTab] || 0;
        const q = subj.questions[qIdx];
        if (!q) return;

        subjectBadge.textContent = subj.subject_name;
        questionNumberLabel.innerHTML = 'Question ' + (qIdx + 1) + ' <span>of ' + subj.questions.length + '</span>';

        if (q.passage_id && subj.passages && subj.passages[String(q.passage_id)]) {
            const p = subj.passages[String(q.passage_id)];
            passageContainer.style.display = 'block';
            passageContainer.innerHTML = '<div class="passage-card"><div class="fw-bold small text-primary mb-2"><i class="fas fa-book-reader me-1"></i>' +
                escapeHtml(p.title) + '</div>' + p.html + '</div>';
        } else {
            passageContainer.style.display = 'none';
            passageContainer.innerHTML = '';
        }

        // Trigger gentle fade animation on question change
        questionText.style.animation = 'none';
        void questionText.offsetWidth;
        questionText.style.animation = '';
        questionText.innerHTML = q.html;

        optionsContainer.innerHTML = '';
        const letters = [];
        q.options.forEach((opt) => {
            letters.push(opt.key);
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'opt-card' + (q.selected === opt.key ? ' selected' : '');
            btn.setAttribute('role', 'radio');
            btn.setAttribute('aria-checked', q.selected === opt.key ? 'true' : 'false');
            btn.dataset.key = opt.key;

            const k = document.createElement('span');
            k.className = 'opt-key';
            k.textContent = opt.key;

            const copy = document.createElement('span');
            copy.className = 'opt-text';
            copy.innerHTML = opt.html;

            const tick = document.createElement('span');
            tick.className = 'opt-tick';
            tick.innerHTML = '&#10003;';

            btn.appendChild(k);
            btn.appendChild(copy);
            btn.appendChild(tick);
            btn.addEventListener('click', () => selectOption(opt.key));
            optionsContainer.appendChild(btn);
        });

        if (maxOptionKeyEl && letters.length) maxOptionKeyEl.textContent = letters[letters.length - 1];
        const atStart = qIdx <= 0;
        const atEnd = qIdx >= subj.questions.length - 1;
        prevBtn.disabled = atStart;
        nextBtn.disabled = atEnd;
        mPrevBtn.disabled = atStart;
        mNextBtn.disabled = atEnd;
    }

    function switchTab(idx) {
        if (idx < 0 || idx >= subjects.length) return;
        activeTab = idx;
        renderTabs();
        renderQuestion();
        renderGrid();
    }

    function goPrev() {
        const cur = tabMemory[activeTab] || 0;
        if (cur > 0) {
            tabMemory[activeTab] = cur - 1;
            renderQuestion();
            renderGrid();
        }
    }

    function goNext() {
        const cur = tabMemory[activeTab] || 0;
        if (cur < subjects[activeTab].questions.length - 1) {
            tabMemory[activeTab] = cur + 1;
            renderQuestion();
            renderGrid();
        }
    }

    async function selectOption(displayKey) {
        if (isExpired || isSubmitting) return;
        const subj = subjects[activeTab];
        const qIdx = tabMemory[activeTab] || 0;
        const q = subj.questions[qIdx];
        if (!q || !q.options.some((o) => o.key === displayKey)) return;

        const previous = q.selected;
        q.selected = displayKey;
        computeTotals();
        renderTabs();
        renderGrid();
        optionsContainer.querySelectorAll('.opt-card').forEach((b) => {
            const active = b.dataset.key === displayKey;
            b.classList.toggle('selected', active);
            b.setAttribute('aria-checked', active ? 'true' : 'false');
        });
        setSaveStatus('Saving…', 'saving');

        try {
            const fd = new FormData();
            fd.append('action', 'save_answer');
            fd.append('csrf_token', STATE.csrf_token);
            fd.append('group_attempt_id', String(STATE.group_attempt_id));
            fd.append('attempt_id', String(subj.attempt_id));
            fd.append('question_id', String(q.id));
            fd.append('option', displayKey);

            const resp = await fetch(STATE.api_url, { method: 'POST', body: fd, credentials: 'same-origin' });
            const data = await resp.json().catch(() => ({}));

            if (resp.status === 409 && (data.code === 'expired' || data.code === 'already_submitted')) {
                handleExpiredRedirect(data.code === 'expired');
                return;
            }
            if (!resp.ok || !data.ok) throw new Error(data.error || 'Save failed');
            if (typeof data.remaining_seconds === 'number') resetTimerAnchor(data.remaining_seconds);
            setSaveStatus('Saved', 'saved');
        } catch (err) {
            q.selected = previous;
            computeTotals();
            renderTabs();
            renderGrid();
            optionsContainer.querySelectorAll('.opt-card').forEach((b) => {
                const active = b.dataset.key === previous;
                b.classList.toggle('selected', active);
                b.setAttribute('aria-checked', active ? 'true' : 'false');
            });
            setSaveStatus('Not saved — retry', 'error');
        }
    }

    function openSubmitModal() {
        if (isExpired || isSubmitting) return;
        computeTotals();
        const summaryList = document.getElementById('submitSummaryList');
        summaryList.innerHTML = '';
        let totalUnanswered = 0;
        subjects.forEach((s) => {
            const unans = Math.max(0, s.questions.length - s.answered_count);
            totalUnanswered += unans;
            const card = document.createElement('article');
            card.className = 'submit-subject-card';
            const title = document.createElement('h6');
            title.className = 'submit-subject-title';
            title.textContent = s.subject_name;
            const counts = document.createElement('div');
            counts.className = 'submit-count-grid';

            const answered = document.createElement('div');
            answered.className = 'submit-count-cell is-answered';
            const answeredLabel = document.createElement('span');
            answeredLabel.className = 'submit-count-label';
            answeredLabel.textContent = 'Answered';
            const answeredValue = document.createElement('strong');
            answeredValue.className = 'submit-count-value';
            answeredValue.textContent = String(s.answered_count);
            answered.append(answeredLabel, answeredValue);

            const unanswered = document.createElement('div');
            unanswered.className = 'submit-count-cell is-skipped' + (unans > 0 ? ' has-skipped' : '');
            const unansweredLabel = document.createElement('span');
            unansweredLabel.className = 'submit-count-label';
            unansweredLabel.textContent = 'Unanswered';
            const unansweredValue = document.createElement('strong');
            unansweredValue.className = 'submit-count-value';
            unansweredValue.textContent = String(unans);
            unanswered.append(unansweredLabel, unansweredValue);

            counts.append(answered, unanswered);
            card.append(title, counts);
            summaryList.appendChild(card);
        });
        const warn = document.getElementById('submitUnansweredWarn');
        if (totalUnanswered > 0) {
            warn.style.display = 'block';
            warn.innerHTML = '<i class="fas fa-triangle-exclamation me-1"></i>You have <strong>' + totalUnanswered + '</strong> unanswered question(s). Unanswered questions score 0.';
        } else {
            warn.style.display = 'none';
        }
        submitModal.show();
    }

    async function submitAll(auto = false) {
        if (isSubmitting) return;
        isSubmitting = true;
        confirmSubmitBtn.disabled = true;
        confirmSubmitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Submitting…';
        try {
            const fd = new FormData();
            fd.append('action', 'submit');
            fd.append('csrf_token', STATE.csrf_token);
            fd.append('group_attempt_id', String(STATE.group_attempt_id));
            if (auto) fd.append('auto', '1');
            const resp = await fetch(STATE.api_url, { method: 'POST', body: fd, credentials: 'same-origin' });
            const data = await resp.json().catch(() => ({}));
            if (!resp.ok || !data.ok || !data.redirect) {
                throw new Error(data.error || 'Submission is still being processed.');
            }
            window.location.replace(data.redirect);
        } catch (err) {
            isSubmitting = false;
            if (auto) {
                setSaveStatus('Submitting result… please keep this page open', 'error');
                confirmSubmitBtn.disabled = true;
                confirmSubmitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Submitting…';
                window.setTimeout(() => submitAll(true), 2000);
            } else {
                confirmSubmitBtn.disabled = false;
                confirmSubmitBtn.innerHTML = '<i class="fas fa-paper-plane me-1"></i>Yes, Submit Exam';
                alert(err.message || 'Network error while submitting. Please try again.');
            }
        }
    }

    function handleExpiredRedirect(isTimeUp) {
        if (isExpired) return;
        isExpired = true;
        timerText.textContent = '00:00:00';
        timerBox.className = 'cbt-timer danger';
        setSaveStatus('Time expired…', 'error');
        window.location.replace(STATE.completion_url + (isTimeUp ? '&time_up=1' : ''));
    }

    function resetTimerAnchor(secs) {
        deadlineSeconds = Math.max(0, secs);
        localSyncAnchorMs = Date.now();
    }

    function formatTime(totalSecs) {
        const s = Math.max(0, Math.floor(totalSecs));
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        const r = s % 60;
        return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0') + ':' + String(r).padStart(2, '0');
    }

    function tickTimer() {
        if (isExpired || isSubmitting) return;
        const elapsed = Math.floor((Date.now() - localSyncAnchorMs) / 1000);
        remainingSeconds = Math.max(0, deadlineSeconds - elapsed);
        timerText.textContent = formatTime(remainingSeconds);
        timerBox.className = remainingSeconds <= 60 ? 'cbt-timer danger' : (remainingSeconds <= 300 ? 'cbt-timer warning' : 'cbt-timer');
        if (remainingSeconds <= 0) submitAll(true);
    }

    async function syncServerClock() {
        if (isExpired || isSubmitting) return;
        try {
            const fd = new FormData();
            fd.append('action', 'sync_time');
            fd.append('csrf_token', STATE.csrf_token);
            fd.append('group_attempt_id', String(STATE.group_attempt_id));
            const resp = await fetch(STATE.api_url, { method: 'POST', body: fd, credentials: 'same-origin' });
            const data = await resp.json().catch(() => ({}));
            if (data.expired) { handleExpiredRedirect(data.status === 'auto_submitted'); return; }
            if (typeof data.remaining_seconds === 'number') resetTimerAnchor(data.remaining_seconds);
        } catch (err) {}
    }

    prevBtn.addEventListener('click', goPrev);
    nextBtn.addEventListener('click', goNext);
    mPrevBtn.addEventListener('click', goPrev);
    mNextBtn.addEventListener('click', goNext);
    openSubmitBtn.addEventListener('click', openSubmitModal);
    mSubmitBtn.addEventListener('click', openSubmitModal);
    confirmSubmitBtn.addEventListener('click', () => submitAll(false));

    // Keyboard shortcuts (paused when calculator panel has focus or submit modal is open)
    const calcPanelRef = document.getElementById('calcPanel');
    document.addEventListener('keydown', (e) => {
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        const tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (e.target && e.target.isContentEditable)) return;
        if (submitModalEl.classList.contains('show')) return;
        if (calcPanelRef && calcPanelRef.classList.contains('open') && calcPanelRef.contains(document.activeElement)) return;

        const key = (e.key || '').toUpperCase();
        if (['A', 'B', 'C', 'D', 'E', 'F'].includes(key)) {
            const subj = subjects[activeTab];
            const q = subj && subj.questions[tabMemory[activeTab] || 0];
            if (q && q.options.some((o) => o.key === key)) { e.preventDefault(); selectOption(key); }
        } else if (key === 'N') { e.preventDefault(); goNext(); }
        else if (key === 'P') { e.preventDefault(); goPrev(); }
        else if (key === 'S') { e.preventDefault(); openSubmitModal(); }
    });

    window.addEventListener('beforeunload', (e) => {
        if (!isSubmitting && !isExpired) { e.preventDefault(); e.returnValue = ''; }
    });
    window.addEventListener('pageshow', (e) => { if (e.persisted) window.location.reload(); });

    computeTotals();
    renderTabs();
    renderQuestion();
    renderGrid();
    tickTimer();
    setInterval(tickTimer, 1000);
    setInterval(syncServerClock, 30000);

    <?php if ($showCalc): ?>
    // Responsive, draggable (Pointer Events), keyboard-enabled offline Scientific Calculator
    const calcPanel = document.getElementById('calcPanel');
    const calcBackdrop = document.getElementById('calcBackdrop');
    const calcHandle = document.getElementById('calcHandle');
    const calcExprEl = document.getElementById('calcExpr');
    const calcDisplay = document.getElementById('calcDisplay');
    const calcStatus = document.getElementById('calcStatus');
    const calcFab = document.getElementById('calcFab');
    const headerCalcBtn = document.getElementById('headerCalcBtn');
    const closeCalc = document.getElementById('closeCalc');
    const angleBtn = document.getElementById('calcAngleMode');
    const resetPosBtn = document.getElementById('calcResetPos');

    let expr = '';
    let lastAns = '0';
    let angleMode = 'DEG';
    let offX = 0, offY = 0;

    function setCalcOpen(open) {
        calcPanel.classList.toggle('open', open);
        calcBackdrop.classList.remove('open');
        if (open) {
            clampPanelToViewport();
            setTimeout(() => calcPanel.focus(), 60);
        }
    }
    function toggleCalc() { setCalcOpen(!calcPanel.classList.contains('open')); }

    if (calcFab) calcFab.addEventListener('click', toggleCalc);
    if (headerCalcBtn) headerCalcBtn.addEventListener('click', toggleCalc);
    if (closeCalc) closeCalc.addEventListener('click', () => setCalcOpen(false));
    calcBackdrop.addEventListener('click', () => setCalcOpen(false));

    angleBtn.addEventListener('click', () => {
        angleMode = angleMode === 'DEG' ? 'RAD' : 'DEG';
        angleBtn.textContent = angleMode;
    });

    resetPosBtn.addEventListener('click', () => {
        offX = 0; offY = 0;
        calcPanel.style.transform = '';
    });

    function factorial(n) {
        if (!Number.isInteger(n) || n < 0 || n > 170) throw new Error('Invalid n!');
        let res = 1;
        for (let i = 2; i <= n; i++) res *= i;
        return res;
    }

    function tokenize(input) {
        const s = input.replace(/\s+/g, '');
        const tokens = [];
        let i = 0;
        while (i < s.length) {
            const ch = s[i];
            if ((ch >= '0' && ch <= '9') || ch === '.') {
                let num = '';
                while (i < s.length && ((s[i] >= '0' && s[i] <= '9') || s[i] === '.')) num += s[i++];
                if (num.split('.').length > 2) throw new Error('Bad number');
                tokens.push({ type: 'num', val: parseFloat(num) });
            } else if (/[a-zA-Z]/.test(ch)) {
                let id = '';
                while (i < s.length && /[a-zA-Z]/.test(s[i])) id += s[i++];
                tokens.push({ type: 'id', val: id.toLowerCase() });
            } else if ('+-*/^()%!'.includes(ch)) {
                tokens.push({ type: 'op', val: ch });
                i++;
            } else throw new Error('Invalid input');
        }
        return tokens;
    }

    function evalExpr(raw) {
        const tokens = tokenize(raw);
        let pos = 0;
        const peek = () => tokens[pos];
        const next = () => tokens[pos++];
        const toRad = (v) => angleMode === 'DEG' ? (v * Math.PI / 180) : v;

        function parseExpression() {
            let val = parseTerm();
            while (peek() && peek().type === 'op' && (peek().val === '+' || peek().val === '-')) {
                const op = next().val;
                val = op === '+' ? val + parseTerm() : val - parseTerm();
            }
            return val;
        }
        function parseTerm() {
            let val = parsePower();
            while (peek() && peek().type === 'op' && (peek().val === '*' || peek().val === '/')) {
                const op = next().val;
                const rhs = parsePower();
                if (op === '/') { if (rhs === 0) throw new Error('Divide by zero'); val /= rhs; }
                else val *= rhs;
            }
            return val;
        }
        function parsePower() {
            let base = parsePostfix();
            if (peek() && peek().type === 'op' && peek().val === '^') {
                next();
                return Math.pow(base, parsePower());
            }
            return base;
        }
        function parsePostfix() {
            let val = parseUnary();
            while (peek() && peek().type === 'op' && (peek().val === '!' || peek().val === '%')) {
                const op = next().val;
                val = op === '!' ? factorial(val) : val / 100;
            }
            return val;
        }
        function parseUnary() {
            if (peek() && peek().type === 'op' && peek().val === '-') { next(); return -parseUnary(); }
            if (peek() && peek().type === 'op' && peek().val === '+') { next(); return parseUnary(); }
            return parsePrimary();
        }
        function parsePrimary() {
            const t = next();
            if (!t) throw new Error('Syntax error');
            if (t.type === 'num') return t.val;
            if (t.type === 'id') {
                if (t.val === 'pi') return Math.PI;
                if (t.val === 'e') return Math.E;
                if (t.val === 'ans') return parseFloat(lastAns) || 0;
                if (!peek() || peek().type !== 'op' || peek().val !== '(') throw new Error('Expected (');
                next();
                const arg = parseExpression();
                if (!peek() || peek().type !== 'op' || peek().val !== ')') throw new Error('Missing )');
                next();
                switch (t.val) {
                    case 'sin': return Math.sin(toRad(arg));
                    case 'cos': return Math.cos(toRad(arg));
                    case 'tan':
                        if (angleMode === 'DEG' && Math.abs(((arg % 180) + 180) % 180 - 90) < 1e-9) throw new Error('Undefined tan');
                        return Math.tan(toRad(arg));
                    case 'log': if (arg <= 0) throw new Error('Domain error'); return Math.log10(arg);
                    case 'ln': if (arg <= 0) throw new Error('Domain error'); return Math.log(arg);
                    case 'sqrt': if (arg < 0) throw new Error('Domain error'); return Math.sqrt(arg);
                    case 'exp': return Math.exp(arg);
                    default: throw new Error('Unknown fn');
                }
            }
            if (t.type === 'op' && t.val === '(') {
                const val = parseExpression();
                if (!peek() || peek().type !== 'op' || peek().val !== ')') throw new Error('Missing )');
                next();
                return val;
            }
            throw new Error('Syntax error');
        }

        const result = parseExpression();
        if (pos < tokens.length) throw new Error('Syntax error');
        if (!Number.isFinite(result)) throw new Error('Math error');
        return result;
    }

    function pressCalc(val) {
        if (val === 'AC') {
            expr = '';
            calcExprEl.innerHTML = '&nbsp;';
            calcDisplay.textContent = '0';
            calcStatus.textContent = 'Ready · keyboard supported';
        } else if (val === 'DEL') {
            expr = expr.slice(0, -1);
            calcDisplay.textContent = expr || '0';
        } else if (val === '=') {
            if (!expr) return;
            try {
                const open = (expr.match(/\(/g) || []).length;
                const close = (expr.match(/\)/g) || []).length;
                const closed = expr + ')'.repeat(Math.max(0, open - close));
                const res = evalExpr(closed);
                const formatted = Math.abs(res) < 1e-12 ? '0' : String(Number(res.toPrecision(10)));
                calcExprEl.textContent = closed + ' =';
                lastAns = formatted;
                expr = formatted;
                calcDisplay.textContent = formatted;
                calcStatus.textContent = 'OK';
            } catch (err) {
                calcStatus.textContent = err.message || 'Error';
            }
        } else {
            expr += val;
            calcDisplay.textContent = expr;
            calcStatus.textContent = 'Typing…';
        }
    }

    document.getElementById('calcGrid').addEventListener('click', (e) => {
        const btn = e.target.closest('button');
        if (!btn) return;
        pressCalc(btn.dataset.val);
    });

    // Keyboard input while calculator panel is focused
    calcPanel.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { setCalcOpen(false); return; }
        if (/^[0-9+\-*/().^%!]$/.test(e.key)) { e.preventDefault(); pressCalc(e.key); }
        else if (e.key === 'Enter' || e.key === '=') { e.preventDefault(); pressCalc('='); }
        else if (e.key === 'Backspace') { e.preventDefault(); pressCalc('DEL'); }
        else if (e.key.toLowerCase() === 'c' && !e.ctrlKey) { e.preventDefault(); pressCalc('AC'); }
    });

    // Pointer Events drag (mouse + touch + pen), clamped to viewport
    let dragging = false, startX = 0, startY = 0, baseX = 0, baseY = 0;
    function clampPanelToViewport() {
        const rect = calcPanel.getBoundingClientRect();
        const pad = 8;
        if (rect.left < pad) offX += (pad - rect.left);
        if (rect.right > window.innerWidth - pad) offX -= (rect.right - (window.innerWidth - pad));
        if (rect.top < pad) offY += (pad - rect.top);
        if (rect.bottom > window.innerHeight - pad) offY -= (rect.bottom - (window.innerHeight - pad));
        calcPanel.style.transform = `translate3d(${offX}px, ${offY}px, 0)`;
    }
    calcHandle.addEventListener('pointerdown', (e) => {
        if (e.target.closest('button')) return;
        dragging = true;
        startX = e.clientX;
        startY = e.clientY;
        baseX = offX;
        baseY = offY;
        calcHandle.setPointerCapture?.(e.pointerId);
    });
    calcHandle.addEventListener('pointermove', (e) => {
        if (!dragging) return;
        offX = baseX + (e.clientX - startX);
        offY = baseY + (e.clientY - startY);
        calcPanel.style.transform = `translate3d(${offX}px, ${offY}px, 0)`;
    });
    calcHandle.addEventListener('pointerup', () => {
        if (!dragging) return;
        dragging = false;
        clampPanelToViewport();
    });
    calcHandle.addEventListener('pointercancel', () => { dragging = false; });
    window.addEventListener('resize', () => {
        calcBackdrop.classList.remove('open');
        if (calcPanel.classList.contains('open')) clampPanelToViewport();
    });
    <?php endif; ?>
})();
</script>
<?php
if ($showFourFig) {
    $fourFigShowFab = true;
    $fourFigHasCalc = $showCalc;
    include '../includes/four_figure_table.php';
}
?>
</body>
</html>
