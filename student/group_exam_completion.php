<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/group_exams.php';

$isGroupCodeSession = groupExamIsGroupCodeSession();
if (!isLoggedIn() && !$isGroupCodeSession) {
    header('Location: ../login.php');
    exit();
}
$role = getUserRole();
if (!in_array($role, ['student', 'admin', 'teacher'], true)) {
    header('Location: ../login.php');
    exit();
}

$mysqli = getDBConnection();
$groupAttemptId = (int)($_GET['group_attempt_id'] ?? 0);
$timeUp = isset($_GET['time_up']) && $_GET['time_up'] === '1';

if ($role === 'teacher' && (!$mysqli || !groupExamTeacherCanViewAttempt($mysqli, $groupAttemptId, (int)getUserId()))) {
    http_response_code(403);
    exit('You are not allocated to this group exam.');
}

$data = ($mysqli && $groupAttemptId > 0)
    ? groupExamLoadCompletionSummary($mysqli, $groupAttemptId, (int)getUserId(), in_array($role, ['admin', 'teacher'], true))
    : null;

if (!$data || ($isGroupCodeSession && (int)$data['attempt']['group_id'] !== groupExamSessionGroupId())) {
    header('Location: ' . ($isGroupCodeSession ? 'public_exams.php' : ($role === 'student' ? 'dashboard.php?tab=available' : '../login.php')));
    exit();
}

$ga = $data['attempt'];
$subjects = $data['subjects'];
$sum = $data['summary'];

$logoPath = trim((string)($ga['logo_path'] ?? getSchoolLogo() ?? ''));
$logoUrl = '';
if ($logoPath !== '') {
    $cleanLogo = preg_replace('#^(?:\.\./)+#', '', str_replace('\\', '/', $logoPath));
    $candidate = '../' . ltrim($cleanLogo, '/');
    if (file_exists(__DIR__ . '/' . $candidate)) {
        $logoUrl = $candidate;
    }
}
$passportUrl = !empty($ga['student_passport'])
    ? '../' . ltrim((string)$ga['student_passport'], '/')
    : '../assets/images/default-passport.png';

$overallPassed = $sum['overall_grade']
    ? ((int)$sum['overall_grade']['is_passing'] === 1)
    : ($sum['average_percentage'] >= 50.0);

$usedSeconds = (int)$sum['duration_used_seconds'];
$usedFormatted = sprintf('%dh %02dm %02ds', intdiv($usedSeconds, 3600), intdiv($usedSeconds % 3600, 60), $usedSeconds % 60);
$avgPct = max(0, min(100, (float)$sum['average_percentage']));
$ringCircumference = 2 * M_PI * 52;
$ringOffset = $ringCircumference * (1 - ($avgPct / 100));
$backUrl = $isGroupCodeSession ? 'public_exams.php' : ($role === 'student' ? 'dashboard.php?tab=available' : ($role === 'teacher' ? '../teacher/dashboard.php?tab=results' : '../admin/dashboard.php?tab=results'));
$overallGradeLetter = (string)($sum['overall_grade']['grade_letter'] ?? '-');
$overallRemark = (string)($sum['overall_grade']['remark'] ?? ($overallPassed ? 'Passed' : 'Needs Improvement'));
$isAutoSubmitted = $timeUp || $ga['status'] === 'auto_submitted';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo htmlspecialchars($ga['title']); ?> · Result Slip</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --ink: #0f1f3d;
            --muted: #5f708d;
            --navy: #0e2a5c;
            --blue: #2563eb;
            --emerald: #059669;
            --emerald-soft: #ecfdf5;
            --crimson: #dc2626;
            --crimson-soft: #fef2f2;
            --amber: #d97706;
            --amber-soft: #fffbeb;
            --canvas: #eef3fa;
            --border: #dde6f2;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: 'Plus Jakarta Sans', 'Segoe UI', system-ui, sans-serif;
            color: var(--ink);
            background:
                radial-gradient(950px 460px at 5% 0%, rgba(37, 99, 235, 0.08), transparent 60%),
                radial-gradient(780px 420px at 95% 0%, rgba(5, 150, 105, 0.08), transparent 58%),
                var(--canvas);
            -webkit-font-smoothing: antialiased;
        }
        .shell {
            max-width: 1020px;
            margin: 0 auto;
            padding: 1.5rem 1rem 3.5rem;
        }
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.75rem;
            flex-wrap: wrap;
            margin-bottom: 1.15rem;
        }
        .tool-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            padding: 0.56rem 1.05rem;
            border-radius: 999px;
            font-size: 0.86rem;
            font-weight: 700;
            text-decoration: none;
            border: 1px solid transparent;
            transition: transform 0.14s ease, box-shadow 0.16s ease;
            cursor: pointer;
        }
        .tool-pill:hover { transform: translateY(-1px); }
        .tool-ghost { background: #fff; color: var(--ink); border-color: var(--border); box-shadow: 0 2px 8px rgba(15, 31, 61, 0.05); }
        .tool-primary { background: linear-gradient(135deg, #1d4ed8, #2563eb); color: #fff; box-shadow: 0 6px 18px rgba(37, 99, 235, 0.25); }
        .tool-success { background: linear-gradient(135deg, #059669, #10b981); color: #fff; box-shadow: 0 6px 18px rgba(5, 150, 105, 0.25); }
        .tool-dark { background: #0f172a; color: #fff; box-shadow: 0 6px 16px rgba(15, 23, 42, 0.2); }

        .sheet {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 26px;
            overflow: hidden;
            box-shadow: 0 22px 60px rgba(14, 42, 92, 0.11);
        }

        /* Hero Banner */
        .hero {
            position: relative;
            padding: 2rem 2.25rem 2.2rem;
            background:
                radial-gradient(500px 260px at 88% 15%, rgba(96, 165, 250, 0.28), transparent 65%),
                radial-gradient(420px 240px at 10% 90%, rgba(52, 211, 153, 0.2), transparent 65%),
                linear-gradient(135deg, #0b224a 0%, #133b84 55%, #1d4ed8 100%);
            color: #fff;
            overflow: hidden;
        }
        .hero-grid {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1.5rem;
            flex-wrap: wrap;
        }
        .hero-left {
            flex: 1 1 380px;
            min-width: 0;
        }
        .school-row {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1rem;
        }
        .school-logo {
            width: 48px;
            height: 48px;
            border-radius: 13px;
            object-fit: contain;
            background: #fff;
            padding: 4px;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.2);
        }
        .school-kicker {
            font-size: 0.7rem;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: rgba(255, 255, 255, 0.72);
            font-weight: 700;
        }
        .school-name { font-size: 0.96rem; font-weight: 700; color: #fff; }
        .exam-title {
            font-size: clamp(1.35rem, 2.8vw, 1.85rem);
            font-weight: 800;
            letter-spacing: -0.02em;
            margin: 0 0 0.75rem;
            line-height: 1.2;
        }
        .hero-badges { display: flex; flex-wrap: wrap; gap: 0.45rem; margin-bottom: 1.15rem; }
        .h-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.3rem 0.75rem;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 700;
            background: rgba(255, 255, 255, 0.15);
            border: 1px solid rgba(255, 255, 255, 0.22);
            color: #fff;
        }
        .h-badge.pass { background: #10b981; border-color: #6ee7b7; }
        .h-badge.fail { background: #ef4444; border-color: #fca5a5; }
        .student-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.7rem;
            padding: 0.45rem 0.95rem 0.45rem 0.45rem;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.12);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }
        .student-chip img {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid rgba(255, 255, 255, 0.85);
            background: #fff;
        }

        /* Circular Score Ring */
        .ring-card {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 1rem 1.35rem;
            border-radius: 22px;
            background: rgba(255, 255, 255, 0.11);
            border: 1px solid rgba(255, 255, 255, 0.22);
            backdrop-filter: blur(8px);
            min-width: 176px;
        }
        .score-ring { position: relative; width: 124px; height: 124px; }
        .score-ring svg { width: 124px; height: 124px; transform: rotate(-90deg); }
        .score-ring-center {
            position: absolute;
            inset: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            line-height: 1.1;
        }
        .score-ring-pct { font-size: 1.5rem; font-weight: 800; font-family: 'JetBrains Mono', monospace; }
        .score-ring-grade { font-size: 0.76rem; font-weight: 700; color: rgba(255, 255, 255, 0.85); margin-top: 0.2rem; }
        .ring-caption { font-size: 0.74rem; color: rgba(255, 255, 255, 0.8); margin-top: 0.45rem; font-weight: 600; }

        /* Body */
        .sheet-body { padding: 1.65rem 2rem 2rem; }

        /* KPI Strip */
        .kpi-row {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0.85rem;
            margin-bottom: 1.35rem;
        }
        .kpi {
            padding: 1rem 1.05rem;
            border-radius: 16px;
            background: #f8fbff;
            border: 1px solid var(--border);
            display: flex;
            align-items: center;
            gap: 0.8rem;
        }
        .kpi-icon {
            width: 42px;
            height: 42px;
            flex: 0 0 42px;
            border-radius: 13px;
            display: grid;
            place-items: center;
            font-size: 1rem;
        }
        .kpi-icon.blue { background: #e8f1ff; color: #1d4ed8; }
        .kpi-icon.green { background: var(--emerald-soft); color: var(--emerald); }
        .kpi-icon.red { background: var(--crimson-soft); color: var(--crimson); }
        .kpi-icon.amber { background: var(--amber-soft); color: var(--amber); }
        .kpi-label { font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); font-weight: 700; }
        .kpi-val { font-size: 1.35rem; font-weight: 800; line-height: 1.15; font-family: 'JetBrains Mono', monospace; color: var(--ink); }
        .kpi-sub { font-size: 0.72rem; color: var(--muted); }

        /* Info Strip */
        .meta-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 0.75rem 1.25rem;
            padding: 1rem 1.2rem;
            border-radius: 16px;
            background: #f9fbfe;
            border: 1px dashed #cdd9ea;
            margin-bottom: 1.65rem;
        }
        .meta-grid small { display: block; font-size: 0.69rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); font-weight: 700; }
        .meta-grid strong { font-size: 0.88rem; color: var(--ink); }

        /* Subject Cards */
        .section-title {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 0.9rem;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        .section-title h2 { font-size: 1.05rem; font-weight: 800; margin: 0; color: var(--ink); }
        .subject-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 0.95rem;
        }
        .subj-card {
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 1.1rem 1.2rem;
            background: #fff;
            transition: box-shadow 0.16s ease, transform 0.14s ease;
        }
        .subj-card:hover { box-shadow: 0 10px 24px rgba(15, 31, 61, 0.07); transform: translateY(-1px); }
        .subj-card.is-pass { border-top: 3px solid var(--emerald); }
        .subj-card.is-fail { border-top: 3px solid var(--crimson); }
        .subj-head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 0.6rem;
            margin-bottom: 0.7rem;
        }
        .subj-name { font-size: 0.98rem; font-weight: 800; color: var(--ink); line-height: 1.25; }
        .subj-score-line {
            font-family: 'JetBrains Mono', monospace;
            font-size: 0.8rem;
            color: var(--muted);
            margin-top: 0.15rem;
        }
        .grade-chip {
            min-width: 44px;
            text-align: center;
            padding: 0.28rem 0.6rem;
            border-radius: 10px;
            font-weight: 800;
            font-size: 0.84rem;
        }
        .grade-chip.pass { background: var(--emerald-soft); color: var(--emerald); }
        .grade-chip.fail { background: var(--crimson-soft); color: var(--crimson); }
        .subj-bar-wrap {
            display: flex;
            align-items: center;
            gap: 0.65rem;
            margin-bottom: 0.75rem;
        }
        .subj-bar {
            flex: 1;
            height: 9px;
            border-radius: 999px;
            background: #e8eef6;
            overflow: hidden;
        }
        .subj-bar > span { display: block; height: 100%; border-radius: 999px; }
        .subj-pct { font-family: 'JetBrains Mono', monospace; font-size: 0.86rem; font-weight: 700; min-width: 50px; text-align: right; }
        .subj-stats {
            display: flex;
            flex-wrap: wrap;
            gap: 0.4rem;
            font-size: 0.73rem;
            font-weight: 700;
        }
        .stat-dot {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.2rem 0.58rem;
            border-radius: 999px;
        }
        .stat-dot.ok { background: var(--emerald-soft); color: #065f46; }
        .stat-dot.no { background: var(--crimson-soft); color: #991b1b; }
        .stat-dot.sk { background: #f1f5f9; color: #475569; }
        .stat-dot.rm { background: #eff6ff; color: #1e40af; margin-left: auto; }

        /* Print CTA */
        .footer-cta {
            margin-top: 1.75rem;
            padding-top: 1.25rem;
            border-top: 1px solid #edf2f8;
            display: flex;
            justify-content: center;
            flex-wrap: wrap;
            gap: 0.65rem;
        }
        .print-sig {
            display: none;
            margin-top: 2rem;
            padding-top: 1rem;
            border-top: 1px solid #cbd5e1;
            font-size: 0.78rem;
            color: #475569;
            justify-content: space-between;
        }

        @media (max-width: 820px) {
            .kpi-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .subject-grid { grid-template-columns: 1fr; }
            .meta-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .sheet-body { padding: 1.25rem 1.1rem 1.5rem; }
            .hero { padding: 1.5rem 1.25rem 1.65rem; }
            .ring-card { width: 100%; flex-direction: row; justify-content: space-between; padding: 0.85rem 1.2rem; }
            .ring-caption { margin-top: 0; }
        }
        @media (max-width: 480px) {
            .kpi-row { grid-template-columns: 1fr; }
            .meta-grid { grid-template-columns: 1fr; }
            .toolbar { justify-content: stretch; }
            .toolbar .tool-pill { flex: 1 1 auto; justify-content: center; }
        }
        @page { size: A4 portrait; margin: 10mm; }
        @media print {
            body { background: #fff !important; }
            .no-print { display: none !important; }
            .shell { max-width: none; padding: 0; }
            .sheet { border: 1px solid #cbd5e1; box-shadow: none; border-radius: 0; }
            .hero { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .subj-card, .kpi, .stat-dot, .grade-chip, .subj-bar > span, .h-badge {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .subj-card { break-inside: avoid; }
            .print-sig { display: flex; }
        }
    </style>
</head>
<body>
<div class="shell">
    <!-- Top Actions -->
    <div class="toolbar no-print">
        <a href="<?php echo htmlspecialchars($backUrl); ?>" class="tool-pill tool-ghost">
            <i class="fas fa-arrow-left"></i> Back
        </a>
        <div class="d-flex flex-wrap gap-2">
            <a href="group_exam_review.php?group_attempt_id=<?php echo $groupAttemptId; ?>" class="tool-pill tool-primary">
                <i class="fas fa-list-check"></i> View Correct &amp; Wrong Answers
            </a>
            <a href="group_exam_pdf.php?group_attempt_id=<?php echo $groupAttemptId; ?>" class="tool-pill tool-success">
                <i class="fas fa-file-pdf"></i> Download PDF
            </a>
            <button type="button" class="tool-pill tool-dark" onclick="window.print()">
                <i class="fas fa-print"></i> Print Slip
            </button>
        </div>
    </div>

    <article class="sheet">
        <!-- Hero -->
        <header class="hero">
            <div class="hero-grid">
                <div class="hero-left">
                    <div class="school-row">
                        <?php if ($logoUrl !== ''): ?>
                            <img src="<?php echo htmlspecialchars($logoUrl); ?>" alt="School logo" class="school-logo">
                        <?php endif; ?>
                        <div>
                            <div class="school-kicker">Official CBT Result Slip</div>
                            <div class="school-name"><?php echo htmlspecialchars($ga['school_name'] ?: getSchoolName()); ?></div>
                        </div>
                    </div>
                    <h1 class="exam-title"><?php echo htmlspecialchars($ga['title']); ?></h1>
                    <div class="hero-badges">
                        <span class="h-badge <?php echo $overallPassed ? 'pass' : 'fail'; ?>">
                            <i class="fas fa-<?php echo $overallPassed ? 'circle-check' : 'circle-exclamation'; ?>"></i>
                            <?php echo $overallPassed ? 'PASSED' : 'NEEDS IMPROVEMENT'; ?>
                        </span>
                        <span class="h-badge">
                            <i class="fas fa-<?php echo $isAutoSubmitted ? 'clock' : 'check-double'; ?>"></i>
                            <?php echo $isAutoSubmitted ? 'Auto-submitted on Timeout' : 'Submitted'; ?>
                        </span>
                        <?php if (!empty($ga['academic_session'])): ?>
                            <span class="h-badge"><i class="fas fa-calendar"></i><?php echo htmlspecialchars($ga['academic_session']); ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="student-chip">
                        <img src="<?php echo htmlspecialchars($passportUrl); ?>" alt="Student photo" onerror="this.src='../assets/images/default-passport.png'">
                        <div>
                            <div class="fw-bold" style="font-size:0.95rem;line-height:1.2;"><?php echo htmlspecialchars($ga['student_name']); ?></div>
                            <div style="font-size:0.76rem;color:rgba(255,255,255,0.78);"><?php echo htmlspecialchars($ga['class_name']); ?><?php echo !empty($ga['admission_number']) ? ' · ' . htmlspecialchars($ga['admission_number']) : ''; ?></div>
                        </div>
                    </div>
                </div>

                <div class="ring-card">
                    <div class="score-ring" aria-label="Average score <?php echo number_format($avgPct, 1); ?> percent">
                        <svg viewBox="0 0 120 120">
                            <circle cx="60" cy="60" r="52" fill="none" stroke="rgba(255,255,255,0.2)" stroke-width="10"/>
                            <circle cx="60" cy="60" r="52" fill="none"
                                    stroke="<?php echo $overallPassed ? '#34d399' : '#fca5a5'; ?>"
                                    stroke-width="10" stroke-linecap="round"
                                    stroke-dasharray="<?php echo number_format($ringCircumference, 2, '.', ''); ?>"
                                    stroke-dashoffset="<?php echo number_format($ringOffset, 2, '.', ''); ?>"/>
                        </svg>
                        <div class="score-ring-center">
                            <span class="score-ring-pct"><?php echo number_format($avgPct, 1); ?>%</span>
                            <span class="score-ring-grade">Grade <?php echo htmlspecialchars($overallGradeLetter); ?></span>
                        </div>
                    </div>
                    <div class="ring-caption"><?php echo htmlspecialchars($overallRemark); ?></div>
                </div>
            </div>
        </header>

        <div class="sheet-body">
            <?php if ($isAutoSubmitted): ?>
                <div class="alert alert-warning rounded-4 border-0 d-flex align-items-center gap-2 mb-4 no-print">
                    <i class="fas fa-clock fa-lg"></i>
                    <span>Time is up. Your exam has been submitted.</span>
                </div>
            <?php endif; ?>

            <!-- KPIs -->
            <section class="kpi-row" aria-label="Score summary">
                <div class="kpi">
                    <div class="kpi-icon blue"><i class="fas fa-award"></i></div>
                    <div>
                        <div class="kpi-label">Total Score</div>
                        <div class="kpi-val"><?php echo number_format($sum['total_score'], 1); ?></div>
                        <div class="kpi-sub">out of <?php echo number_format($sum['total_max_score'], 1); ?> marks</div>
                    </div>
                </div>
                <div class="kpi">
                    <div class="kpi-icon green"><i class="fas fa-check"></i></div>
                    <div>
                        <div class="kpi-label">Correct</div>
                        <div class="kpi-val text-success"><?php echo (int)$sum['total_correct']; ?></div>
                        <div class="kpi-sub">of <?php echo (int)$sum['total_questions']; ?> questions</div>
                    </div>
                </div>
                <div class="kpi">
                    <div class="kpi-icon red"><i class="fas fa-xmark"></i></div>
                    <div>
                        <div class="kpi-label">Wrong / Skipped</div>
                        <div class="kpi-val text-danger"><?php echo (int)$sum['total_wrong']; ?></div>
                        <div class="kpi-sub"><?php echo (int)$sum['total_unanswered']; ?> unanswered</div>
                    </div>
                </div>
                <div class="kpi">
                    <div class="kpi-icon amber"><i class="fas fa-stopwatch"></i></div>
                    <div>
                        <div class="kpi-label">Time Used</div>
                        <div class="kpi-val" style="font-size:1.05rem;"><?php echo htmlspecialchars($usedFormatted); ?></div>
                        <div class="kpi-sub">limit <?php echo (int)$ga['duration_minutes']; ?> mins</div>
                    </div>
                </div>
            </section>

            <!-- Meta -->
            <section class="meta-grid">
                <div>
                    <small>Started (WAT)</small>
                    <strong><?php echo htmlspecialchars(formatExamSchedule($ga['started_at'])); ?></strong>
                </div>
                <div>
                    <small>Submitted (WAT)</small>
                    <strong><?php echo htmlspecialchars(formatExamSchedule($ga['submitted_at'])); ?></strong>
                </div>
                <div>
                    <small>Subjects Outcome</small>
                    <strong>
                        <span class="text-success"><?php echo (int)$sum['passed_count']; ?> passed</span> ·
                        <span class="text-danger"><?php echo (int)$sum['failed_count']; ?> failed</span>
                    </strong>
                </div>
            </section>

            <!-- Subject Breakdown Cards -->
            <div class="section-title">
                <h2><i class="fas fa-layer-group me-2 text-primary"></i>Performance by Subject</h2>
                <span class="small text-muted fw-semibold"><?php echo (int)$sum['subject_count']; ?> subjects graded</span>
            </div>

            <div class="subject-grid">
                <?php foreach ($subjects as $s):
                    $isPass = !empty($s['passed']);
                    $barColor = $isPass ? 'linear-gradient(90deg,#10b981,#059669)' : 'linear-gradient(90deg,#f87171,#dc2626)';
                    $pctW = min(100, max(0, (float)$s['percentage']));
                    $remark = (string)($s['grade']['remark'] ?? ($isPass ? 'Pass' : 'Fail'));
                ?>
                    <div class="subj-card <?php echo $isPass ? 'is-pass' : 'is-fail'; ?>">
                        <div class="subj-head">
                            <div>
                                <div class="subj-name"><?php echo htmlspecialchars($s['subject_name']); ?></div>
                                <div class="subj-score-line">
                                    <?php echo number_format($s['score'], 2); ?> / <?php echo number_format($s['max_score'], 2); ?> marks
                                </div>
                            </div>
                            <span class="grade-chip <?php echo $isPass ? 'pass' : 'fail'; ?>">
                                <?php echo htmlspecialchars($s['grade']['grade_letter'] ?? '-'); ?>
                            </span>
                        </div>
                        <div class="subj-bar-wrap">
                            <div class="subj-bar">
                                <span style="width:<?php echo $pctW; ?>%;background:<?php echo $barColor; ?>;"></span>
                            </div>
                            <span class="subj-pct <?php echo $isPass ? 'text-success' : 'text-danger'; ?>">
                                <?php echo number_format($s['percentage'], 1); ?>%
                            </span>
                        </div>
                        <div class="subj-stats">
                            <span class="stat-dot ok"><i class="fas fa-check"></i><?php echo (int)$s['correct_count']; ?> Correct</span>
                            <span class="stat-dot no"><i class="fas fa-times"></i><?php echo (int)$s['wrong_count']; ?> Wrong</span>
                            <span class="stat-dot sk"><?php echo (int)$s['unanswered_count']; ?> Skipped</span>
                            <span class="stat-dot rm"><?php echo htmlspecialchars($remark); ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="footer-cta no-print">
                <a href="group_exam_review.php?group_attempt_id=<?php echo $groupAttemptId; ?>" class="tool-pill tool-primary px-4 py-2">
                    <i class="fas fa-list-check"></i> View Correct &amp; Wrong Answers
                </a>
                <a href="group_exam_pdf.php?group_attempt_id=<?php echo $groupAttemptId; ?>" class="tool-pill tool-success px-4 py-2">
                    <i class="fas fa-download"></i> Download Result PDF
                </a>
                <button type="button" class="tool-pill tool-dark px-4 py-2" onclick="window.print()">
                    <i class="fas fa-print"></i> Print Result
                </button>
            </div>

            <div class="print-sig">
                <span>Generated electronically · <?php echo date('M j, Y g:i A'); ?></span>
                <span><?php echo htmlspecialchars($ga['school_name'] ?: getSchoolName()); ?></span>
            </div>
        </div>
    </article>
</div>
<script>
if (window.history.replaceState) {
    window.history.replaceState(null, null, window.location.href);
}
window.history.pushState(null, null, window.location.href);
window.onpopstate = function () {
    window.history.pushState(null, null, window.location.href);
};
</script>
</body>
</html>
