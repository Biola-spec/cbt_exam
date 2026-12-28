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
if ($role === 'teacher' && (!$mysqli || !groupExamTeacherCanViewAttempt($mysqli, $groupAttemptId, (int)getUserId()))) {
    http_response_code(403);
    exit('You are not allocated to this group exam.');
}
$data = ($mysqli && $groupAttemptId > 0)
    ? groupExamLoadReviewData($mysqli, $groupAttemptId, (int)getUserId(), in_array($role, ['admin', 'teacher'], true))
    : null;

if (!$data || ($isGroupCodeSession && (int)$data['attempt']['group_id'] !== groupExamSessionGroupId())) {
    http_response_code(404);
    exit('Review is not available for this group exam attempt.');
}

$ga = $data['attempt'];
$subjects = $data['subjects'];
$sum = $data['summary'];
$fromEntrance = ($role === 'admin' && ($_GET['from'] ?? '') === 'entrance');
$entranceTab = (($_GET['tab'] ?? 'students') === 'teachers') ? 'teachers' : 'students';
$isDownload = (($_GET['download'] ?? '') === '1');
$backLink = $fromEntrance
    ? '../admin/entrance_admissions.php?tab=' . $entranceTab
    : 'group_exam_completion.php?group_attempt_id=' . $groupAttemptId;
$backLabel = $fromEntrance ? 'Back to Entrance Admissions' : 'Back to Score Summary';
if ($isDownload) {
    $safeName = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $ga['student_name'] . '-' . $ga['title']), '-');
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="qa-review-' . ($safeName ?: 'exam') . '.html"');
    header('X-Content-Type-Options: nosniff');
    ob_start();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($ga['title']); ?> - Questions &amp; Answers Review</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body {
            background: #eef2f8;
            color: #172b4d;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .review-shell {
            max-width: 1020px;
            margin: 1.5rem auto 3rem;
            padding: 0 1rem;
        }
        .review-header {
            background: linear-gradient(125deg, #102d60, #1e54a8);
            color: #fff;
            border-radius: 16px;
            padding: 1.5rem 1.75rem;
            box-shadow: 0 10px 28px rgba(16, 45, 96, 0.18);
            margin-bottom: 1.25rem;
        }
        .filter-bar {
            background: #fff;
            border: 1px solid #d9e2ef;
            border-radius: 12px;
            padding: 0.75rem 1rem;
            margin-bottom: 1.25rem;
        }
        .subject-section {
            background: #fff;
            border: 1px solid #d9e2ef;
            border-radius: 14px;
            margin-bottom: 1.5rem;
            overflow: hidden;
            box-shadow: 0 6px 18px rgba(16, 45, 96, 0.05);
        }
        .subject-section-head {
            background: #f1f5fb;
            border-bottom: 1px solid #d9e2ef;
            padding: 0.9rem 1.25rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        .q-review-card {
            padding: 1.15rem 1.25rem;
            border-bottom: 1px solid #e6ecf4;
            border-left: 5px solid #cbd5e1;
        }
        .q-review-card:last-child { border-bottom: 0; }
        .q-review-card.is-correct { border-left-color: #087f5b; }
        .q-review-card.is-wrong { border-left-color: #dc2626; }
        .q-review-card.is-unanswered { border-left-color: #94a3b8; }
        .q-review-text {
            font-size: 0.98rem;
            line-height: 1.6;
            margin-bottom: 0.75rem;
        }
        .q-review-text img, .q-review-text svg, .opt-item img, .opt-item svg {
            max-width: 100%;
            height: auto;
        }
        .passage-mini {
            background: #f3f8fe;
            border: 1px solid #cce0f5;
            border-radius: 8px;
            padding: 0.65rem 0.9rem;
            font-size: 0.88rem;
            margin-bottom: 0.75rem;
        }
        .opt-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 0.45rem;
        }
        .opt-item {
            display: flex;
            align-items: flex-start;
            gap: 0.5rem;
            padding: 0.5rem 0.7rem;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            background: #fafcff;
            font-size: 0.9rem;
        }
        .opt-item.opt-correct {
            background: #e6f7f0;
            border-color: #087f5b;
            color: #064e3b;
            font-weight: 600;
        }
        .opt-item.opt-wrong {
            background: #fdecec;
            border-color: #dc2626;
            color: #7f1d1d;
            font-weight: 600;
        }
        .opt-letter {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 24px;
            height: 24px;
            flex: 0 0 24px;
            border-radius: 6px;
            background: #e2e8f0;
            color: #1e293b;
            font-weight: 800;
            font-size: 0.78rem;
        }
        .opt-correct .opt-letter { background: #087f5b; color: #fff; }
        .opt-wrong .opt-letter { background: #dc2626; color: #fff; }
        @media (max-width: 767.98px) {
            .opt-grid { grid-template-columns: 1fr; }
        }
        @page { size: A4 portrait; margin: 10mm; }
        @media print {
            body { background: #fff !important; font-size: 11px; }
            .no-print { display: none !important; }
            .review-shell { max-width: none; margin: 0; padding: 0; }
            .review-header {
                background: #102d60 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                box-shadow: none;
                border-radius: 0;
            }
            .subject-section {
                box-shadow: none;
                border-radius: 0;
                page-break-before: auto;
            }
            .subject-section.print-break { page-break-before: always; }
            .q-review-card { break-inside: avoid; }
            .opt-correct, .opt-wrong, .opt-letter, .badge {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            /* Always show every question when printing */
            .q-review-card.filtered-hidden { display: block !important; }
            .subject-section.filtered-hidden { display: block !important; }
        }
    </style>
</head>
<body>
<div class="review-shell">
    <!-- Actions -->
    <?php if (!$isDownload): ?>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
        <a href="<?php echo htmlspecialchars($backLink); ?>" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-left me-1"></i> <?php echo htmlspecialchars($backLabel); ?>
        </a>
        <div class="d-flex flex-wrap gap-2">
            <a href="group_exam_pdf.php?group_attempt_id=<?php echo $groupAttemptId; ?>" class="btn btn-success">
                <i class="fas fa-file-pdf me-1"></i> Download Result PDF
            </a>
            <a href="group_exam_review.php?group_attempt_id=<?php echo $groupAttemptId; ?>&amp;download=1" class="btn btn-outline-primary">
                <i class="fas fa-download me-1"></i> Download Q &amp; A
            </a>
            <button type="button" class="btn btn-primary fw-semibold" onclick="window.print()">
                <i class="fas fa-print me-1"></i> Print Questions &amp; Answers
            </button>
        </div>
    </div>
    <?php endif; ?>

    <!-- Header -->
    <div class="review-header">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <div class="small text-uppercase opacity-75 fw-semibold"><?php echo htmlspecialchars($ga['school_name'] ?: getSchoolName()); ?></div>
                <h1 class="h4 fw-bold mb-1"><?php echo htmlspecialchars($ga['title']); ?> — Answer Review</h1>
                <div class="small opacity-90">
                    <strong><?php echo htmlspecialchars($ga['student_name']); ?></strong>
                    &middot; <?php echo htmlspecialchars($ga['class_name']); ?>
                    &middot; Submitted <?php echo htmlspecialchars(formatExamSchedule($ga['submitted_at'])); ?> WAT
                </div>
            </div>
            <div class="text-end">
                <div class="fs-4 fw-bold"><?php echo number_format($sum['total_score'], 1); ?> / <?php echo number_format($sum['total_max_score'], 1); ?> (<?php echo number_format($sum['average_percentage'], 1); ?>%)</div>
                <div class="small">
                    <span class="badge bg-success"><?php echo (int)$sum['total_correct']; ?> Correct</span>
                    <span class="badge bg-danger ms-1"><?php echo (int)$sum['total_wrong']; ?> Wrong</span>
                    <span class="badge bg-secondary ms-1"><?php echo (int)$sum['total_unanswered']; ?> Unanswered</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter Controls -->
    <div class="filter-bar d-flex justify-content-between align-items-center flex-wrap gap-2 no-print">
        <div class="btn-group btn-group-sm" role="group" aria-label="Filter questions">
            <button type="button" class="btn btn-outline-primary active" data-filter="all">All (<?php echo (int)$sum['total_questions']; ?>)</button>
            <button type="button" class="btn btn-outline-success" data-filter="correct">Correct (<?php echo (int)$sum['total_correct']; ?>)</button>
            <button type="button" class="btn btn-outline-danger" data-filter="wrong">Wrong (<?php echo (int)$sum['total_wrong']; ?>)</button>
            <button type="button" class="btn btn-outline-secondary" data-filter="unanswered">Unanswered (<?php echo (int)$sum['total_unanswered']; ?>)</button>
        </div>
        <div class="d-flex flex-wrap gap-1">
            <?php foreach ($subjects as $idx => $s): ?>
                <a href="#subj-<?php echo $idx; ?>" class="btn btn-sm btn-light border"><?php echo htmlspecialchars($s['subject_name']); ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Subject Sections -->
    <?php foreach ($subjects as $sIdx => $s):
        $lastPassageId = null;
    ?>
        <section class="subject-section <?php echo $sIdx > 0 ? 'print-break' : ''; ?>" id="subj-<?php echo $sIdx; ?>">
            <div class="subject-section-head">
                <div>
                    <h2 class="h5 fw-bold mb-0"><?php echo htmlspecialchars($s['subject_name']); ?></h2>
                    <small class="text-muted">
                        Score: <strong><?php echo number_format($s['score'], 2); ?> / <?php echo number_format($s['max_score'], 2); ?></strong>
                        (<?php echo number_format($s['percentage'], 1); ?>%)
                    </small>
                </div>
                <div class="d-flex gap-1 flex-wrap">
                    <span class="badge bg-success"><?php echo (int)$s['correct_count']; ?> Correct</span>
                    <span class="badge bg-danger"><?php echo (int)$s['wrong_count']; ?> Wrong</span>
                    <span class="badge bg-secondary"><?php echo (int)$s['unanswered_count']; ?> Skipped</span>
                </div>
            </div>

            <?php foreach ($s['questions'] as $q):
                $cardClass = 'is-' . $q['status'];
                $statusBadge = match ($q['status']) {
                    'correct' => '<span class="badge bg-success"><i class="fas fa-check me-1"></i>Correct</span>',
                    'wrong' => '<span class="badge bg-danger"><i class="fas fa-times me-1"></i>Wrong</span>',
                    default => '<span class="badge bg-secondary"><i class="fas fa-minus me-1"></i>Unanswered</span>',
                };
            ?>
                <div class="q-review-card <?php echo $cardClass; ?>" data-status="<?php echo htmlspecialchars($q['status']); ?>">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold text-primary">Question <?php echo (int)$q['number']; ?></span>
                        <?php echo $statusBadge; ?>
                    </div>

                    <?php if ($q['passage'] && $q['passage']['id'] !== $lastPassageId):
                        $lastPassageId = $q['passage']['id'];
                    ?>
                        <div class="passage-mini">
                            <strong class="d-block text-primary mb-1"><?php echo htmlspecialchars($q['passage']['title']); ?></strong>
                            <?php echo $q['passage']['html']; ?>
                        </div>
                    <?php elseif (!$q['passage']):
                        $lastPassageId = null;
                    endif; ?>

                    <div class="q-review-text"><?php echo $q['html']; ?></div>

                    <div class="opt-grid">
                        <?php foreach ($q['options'] as $opt):
                            $optCls = 'opt-item';
                            if ($opt['is_correct']) $optCls .= ' opt-correct';
                            elseif ($opt['is_selected'] && !$opt['is_correct']) $optCls .= ' opt-wrong';
                        ?>
                            <div class="<?php echo $optCls; ?>">
                                <span class="opt-letter"><?php echo htmlspecialchars($opt['key']); ?></span>
                                <div class="flex-grow-1">
                                    <?php echo $opt['html']; ?>
                                    <?php if ($opt['is_correct']): ?>
                                        <span class="badge bg-success ms-1" style="font-size:0.65rem;">Correct Answer</span>
                                    <?php endif; ?>
                                    <?php if ($opt['is_selected'] && !$opt['is_correct']): ?>
                                        <span class="badge bg-danger ms-1" style="font-size:0.65rem;">Your Answer</span>
                                    <?php elseif ($opt['is_selected'] && $opt['is_correct']): ?>
                                        <span class="badge bg-success ms-1" style="font-size:0.65rem;">Your Answer</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="small text-muted mt-2">
                        Your Answer: <strong><?php echo $q['selected_display'] !== '' ? htmlspecialchars($q['selected_display']) : 'Not answered'; ?></strong>
                        &middot;
                        Correct Answer: <strong class="text-success"><?php echo htmlspecialchars($q['correct_display']); ?></strong>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
</div>

<script>
(() => {
    const buttons = document.querySelectorAll('[data-filter]');
    buttons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const filter = btn.dataset.filter;
            buttons.forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');

            document.querySelectorAll('.subject-section').forEach((sec) => {
                let visibleCount = 0;
                sec.querySelectorAll('.q-review-card').forEach((card) => {
                    const show = (filter === 'all' || card.dataset.status === filter);
                    card.style.display = show ? '' : 'none';
                    card.classList.toggle('filtered-hidden', !show);
                    if (show) visibleCount++;
                });
                sec.style.display = visibleCount > 0 ? '' : 'none';
                sec.classList.toggle('filtered-hidden', visibleCount === 0);
            });
        });
    });
})();
</script>
</body>
</html>
<?php if ($isDownload) { $html = ob_get_clean(); echo $html; } ?>
