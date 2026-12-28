<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/exam_schedule.php';
require_once '../includes/group_exams.php';
require_once '../includes/simple_pdf.php';

requireLogin();
if (getUserRole() !== 'admin') {
    http_response_code(403);
    exit('Forbidden');
}

$db = getDBConnection();
if (!$db) {
    http_response_code(503);
    exit('Database unavailable.');
}

$applicationId = (int)($_GET['application_id'] ?? 0);
$isPdf = (($_GET['pdf'] ?? '') === '1');
$isDownload = (($_GET['download'] ?? '') === '1');
$isSummary = (($_GET['summary'] ?? '') === '1');

if ($applicationId <= 0) {
    header('Location: entrance_admissions.php');
    exit();
}

$appStmt = $db->prepare(
    "SELECT ea.id AS application_id, ea.user_id, ea.status, ea.candidate_type, ea.target_class_id,
            u.full_name AS student_name, u.email AS student_email, u.admission_number,
            c.name AS class_name, c.marks_per_question AS class_marks_per_question,
            e.id AS exam_id, e.title AS exam_title, e.academic_session,
            sc.school_name, sc.school_address, sc.school_phone
     FROM entrance_applications ea
     JOIN users u ON u.id = ea.user_id
     JOIN classes c ON c.id = ea.target_class_id
     JOIN entrance_exams root_ee ON root_ee.id = ea.entrance_exam_id
     JOIN exam_subjects root_es ON root_es.id = root_ee.exam_subject_id
     JOIN exams e ON e.id = root_es.exam_id
     LEFT JOIN school_config sc ON sc.id = (SELECT MAX(id) FROM school_config)
     WHERE ea.id = ?
     LIMIT 1"
);
$appStmt->bind_param('i', $applicationId);
$appStmt->execute();
$app = $appStmt->get_result()->fetch_assoc() ?: null;
$appStmt->close();

if (!$app) {
    http_response_code(404);
    exit('Entrance candidate application not found.');
}

$backTab = $app['candidate_type'] === 'teacher' ? 'teachers' : 'students';
$studentId = (int)$app['user_id'];
$examId = (int)$app['exam_id'];

// Redirect grouped student entrance exam attempts to the dedicated group review/PDF endpoints.
if (groupExamTablesReady($db)) {
    $gaStmt = $db->prepare(
        "SELECT ga.id
         FROM exam_group_attempts ga
         JOIN exam_groups eg ON eg.id = ga.group_id
         WHERE eg.exam_id = ? AND ga.student_id = ? AND ga.status <> 'in_progress'
         ORDER BY ga.id DESC
         LIMIT 1"
    );
    $gaStmt->bind_param('ii', $examId, $studentId);
    $gaStmt->execute();
    $gaRow = $gaStmt->get_result()->fetch_assoc() ?: null;
    $gaStmt->close();
    if ($gaRow) {
        $gaId = (int)$gaRow['id'];
        if ($isPdf) {
            header('Location: ../student/group_exam_pdf.php?group_attempt_id=' . $gaId);
        } elseif ($isSummary) {
            header('Location: ../student/group_exam_completion.php?group_attempt_id=' . $gaId);
        } else {
            $dl = $isDownload ? '&download=1' : '';
            header('Location: ../student/group_exam_review.php?group_attempt_id=' . $gaId . '&from=entrance&tab=' . $backTab . $dl);
        }
        exit();
    }
}

// Load latest submitted attempt per subject section in this entrance exam.
$attStmt = $db->prepare(
    "SELECT a.id AS attempt_id, a.exam_subject_id, a.started_at, a.submitted_at, a.score, a.total_questions,
            es.time_limit, es.availability_start, es.availability_end,
            s.name AS subject_name,
            ee.candidate_type, ee.marks_per_question AS entrance_marks_per_question
     FROM exam_attempts a
     JOIN exam_subjects es ON es.id = a.exam_subject_id
     JOIN entrance_exams ee ON ee.exam_subject_id = es.id
     JOIN subjects s ON s.id = es.subject_id
     WHERE a.student_id = ?
       AND es.exam_id = ?
       AND a.submitted_at IS NOT NULL
       AND a.id = (
           SELECT MAX(a2.id)
           FROM exam_attempts a2
           WHERE a2.student_id = a.student_id
             AND a2.exam_subject_id = a.exam_subject_id
             AND a2.submitted_at IS NOT NULL
       )
     ORDER BY es.id ASC"
);
$attStmt->bind_param('ii', $studentId, $examId);
$attStmt->execute();
$attempts = $attStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$attStmt->close();

if (!$attempts) {
    http_response_code(404);
    exit('No submitted exam attempts were found for this candidate.');
}

$subjects = [];
$totalScore = 0.0;
$totalMaxScore = 0.0;
$totalQuestions = 0;
$totalCorrect = 0;
$totalWrong = 0;
$totalUnanswered = 0;
$totalTheory = 0;
$latestSubmittedAt = '';

foreach ($attempts as $att) {
    $attemptId = (int)$att['attempt_id'];
    $examSubjectId = (int)$att['exam_subject_id'];
    $isTeacherInterview = ($att['candidate_type'] === 'teacher');
    $marksPerQ = (float)($att['entrance_marks_per_question'] ?? $app['class_marks_per_question'] ?? 1.0);
    if ($marksPerQ <= 0) {
        $marksPerQ = 1.0;
    }

    if (!empty($att['submitted_at']) && $att['submitted_at'] > $latestSubmittedAt) {
        $latestSubmittedAt = (string)$att['submitted_at'];
    }

    // Load comprehension passages for this section.
    $pStmt = $db->prepare(
        'SELECT id, passage_title, passage_content, start_question_number, end_question_number
         FROM comprehension_passages
         WHERE exam_subject_id = ?
         ORDER BY start_question_number ASC'
    );
    $pStmt->bind_param('i', $examSubjectId);
    $pStmt->execute();
    $passages = [];
    foreach ($pStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $pRaw) {
        $passages[] = [
            'id' => (int)$pRaw['id'],
            'title' => (string)($pRaw['passage_title'] ?: 'Comprehension Passage'),
            'html' => groupExamCleanQuestionHtml($pRaw['passage_content']),
            'start' => (int)$pRaw['start_question_number'],
            'end' => (int)$pRaw['end_question_number'],
        ];
    }
    $pStmt->close();

    // Load all questions (matching take_exam.php scoping for teacher interviews) + candidate answers.
    if ($isTeacherInterview) {
        $qStmt = $db->prepare(
            "SELECT DISTINCT q.id, q.question_text, q.question_type, q.option_a, q.option_b, q.option_c, q.option_d, q.option_e, q.option_f,
                    q.correct_answer, q.theory_marks, q.order_position,
                    sa.selected_answer, sa.answer_text, sa.is_correct
             FROM questions q
             JOIN exam_subjects qes ON qes.id = q.exam_subject_id
             JOIN entrance_exams qee ON qee.exam_subject_id = qes.id
             LEFT JOIN student_answers sa ON sa.attempt_id = ? AND sa.question_id = q.id
             WHERE qes.exam_id = ? AND qee.candidate_type = 'teacher'
             ORDER BY q.order_position ASC, q.id ASC"
        );
        $qStmt->bind_param('ii', $attemptId, $examId);
    } else {
        $qStmt = $db->prepare(
            "SELECT q.id, q.question_text, q.question_type, q.option_a, q.option_b, q.option_c, q.option_d, q.option_e, q.option_f,
                    q.correct_answer, q.theory_marks, q.order_position,
                    sa.selected_answer, sa.answer_text, sa.is_correct
             FROM questions q
             LEFT JOIN student_answers sa ON sa.attempt_id = ? AND sa.question_id = q.id
             WHERE q.exam_subject_id = ?
             ORDER BY q.order_position ASC, q.id ASC"
        );
        $qStmt->bind_param('ii', $attemptId, $examSubjectId);
    }
    $qStmt->execute();
    $qRows = $qStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $qStmt->close();

    $questions = [];
    $secCorrect = 0;
    $secWrong = 0;
    $secUnanswered = 0;
    $secTheory = 0;
    $secMaxScore = 0.0;

    foreach ($qRows as $idx => $qRow) {
        $num = $idx + 1;
        $qType = strtolower((string)($qRow['question_type'] ?? 'objective'));
        $isTheory = ($qType === 'theory');
        $passage = null;
        foreach ($passages as $p) {
            if ($num >= $p['start'] && $num <= $p['end']) {
                $passage = $p;
                break;
            }
        }

        if ($isTheory) {
            $secMaxScore += (float)($qRow['theory_marks'] ?? 0);
            $secTheory++;
            $answerText = trim((string)($qRow['answer_text'] ?? ''));
            $status = $answerText !== '' ? 'theory' : 'unanswered';
            if ($answerText === '') {
                $secUnanswered++;
            }
            $questions[] = [
                'number' => $num,
                'is_theory' => true,
                'html' => groupExamCleanQuestionHtml($qRow['question_text']),
                'passage' => $passage,
                'answer_text' => $answerText,
                'theory_marks' => (float)($qRow['theory_marks'] ?? 0),
                'options' => [],
                'selected_answer' => '',
                'correct_answer' => '',
                'status' => $status,
            ];
            continue;
        }

        $secMaxScore += $marksPerQ;
        $selected = strtoupper(trim((string)($qRow['selected_answer'] ?? '')));
        $correct = strtoupper(trim((string)($qRow['correct_answer'] ?? '')));
        if ($selected === '') {
            $status = 'unanswered';
            $secUnanswered++;
        } elseif ($selected === $correct) {
            $status = 'correct';
            $secCorrect++;
        } else {
            $status = 'wrong';
            $secWrong++;
        }

        $options = [];
        foreach (['A' => 'option_a', 'B' => 'option_b', 'C' => 'option_c', 'D' => 'option_d', 'E' => 'option_e', 'F' => 'option_f'] as $key => $col) {
            if (!groupExamOptionHasContent($qRow[$col] ?? '')) {
                continue;
            }
            $options[] = [
                'key' => $key,
                'html' => groupExamCleanOptionHtml($qRow[$col]),
                'is_correct' => ($key === $correct),
                'is_selected' => ($key === $selected),
            ];
        }

        $questions[] = [
            'number' => $num,
            'is_theory' => false,
            'html' => groupExamCleanQuestionHtml($qRow['question_text']),
            'passage' => $passage,
            'answer_text' => '',
            'theory_marks' => 0,
            'options' => $options,
            'selected_answer' => $selected,
            'correct_answer' => $correct,
            'status' => $status,
        ];
    }

    $secScore = (float)($att['score'] ?? 0);
    $secPct = $secMaxScore > 0 ? ($secScore / $secMaxScore) * 100 : 0.0;
    $subjects[] = [
        'subject_name' => $isTeacherInterview ? 'Interview Exam' : (string)$att['subject_name'],
        'score' => $secScore,
        'max_score' => $secMaxScore,
        'percentage' => $secPct,
        'time_limit' => (int)$att['time_limit'],
        'submitted_at' => (string)$att['submitted_at'],
        'correct_count' => $secCorrect,
        'wrong_count' => $secWrong,
        'unanswered_count' => $secUnanswered,
        'theory_count' => $secTheory,
        'answered_count' => count($questions) - $secUnanswered,
        'question_count' => count($questions),
        'questions' => $questions,
    ];

    $totalScore += $secScore;
    $totalMaxScore += $secMaxScore;
    $totalQuestions += count($questions);
    $totalCorrect += $secCorrect;
    $totalWrong += $secWrong;
    $totalUnanswered += $secUnanswered;
    $totalTheory += $secTheory;
}

$overallPct = $totalMaxScore > 0 ? ($totalScore / $totalMaxScore) * 100 : 0.0;

if ($isPdf) {
    $pages = [];
    $page = '';
    $y = 800;

    $addText = static function (&$content, float $x, float $y, string $text, float $size = 10, bool $bold = false, string $rgb = '0.12 0.18 0.28'): void {
        $font = $bold ? 'F2' : 'F1';
        $content .= sprintf("q\n%s rg\nBT\n/%s %.1f Tf\n1 0 0 1 %.1f %.1f Tm\n(%s) Tj\nET\nQ\n", $rgb, $font, $size, $x, $y, resultPdfText($text));
    };
    $drawRect = static function (&$content, float $x, float $y, float $w, float $h, string $rgb): void {
        $content .= sprintf("q\n%s rg\n%.1f %.1f %.1f %.1f re f\nQ\n", $rgb, $x, $y, $w, $h);
    };
    $drawLine = static function (&$content, float $x1, float $y1, float $x2, float $y2, string $rgb = '0.78 0.83 0.88'): void {
        $content .= sprintf("q\n%s RG\n0.6 w\n%.1f %.1f m %.1f %.1f l S\nQ\n", $rgb, $x1, $y1, $x2, $y2);
    };

    $schoolName = (string)($app['school_name'] ?: getSchoolName());
    $examTitle = (string)$app['exam_title'];
    $drawRect($page, 0, 742, 595, 100, '0.09 0.24 0.49');
    $addText($page, 38, 804, $schoolName, 17, true, '1 1 1');
    $heading = $app['candidate_type'] === 'teacher' ? 'TEACHER INTERVIEW EXAM RESULT SLIP' : 'ENTRANCE EXAMINATION RESULT SLIP';
    $addText($page, 38, 782, $heading, 10.5, true, '0.84 0.91 1');
    $contact = trim(implode(' | ', array_filter([
        trim((string)($app['school_address'] ?? '')),
        trim((string)($app['school_phone'] ?? '')),
    ])));
    if ($contact !== '') {
        $addText($page, 38, 760, substr($contact, 0, 95), 8.5, false, '0.85 0.90 0.97');
    }

    $y = 716;
    $addText($page, 38, $y, 'Candidate: ' . $app['student_name'], 10, true);
    $addText($page, 320, $y, 'Email: ' . $app['student_email'], 9.5, false);
    $y -= 16;
    $addText($page, 38, $y, 'Examination: ' . substr($examTitle, 0, 44), 9.5, false);
    $addText($page, 320, $y, $app['candidate_type'] === 'teacher' ? 'Type: Teacher Interview' : 'Target Class: ' . $app['class_name'], 9.5, false);
    $y -= 16;
    $addText($page, 38, $y, 'Submitted: ' . ($latestSubmittedAt ? formatExamSchedule($latestSubmittedAt) . ' WAT' : 'Not recorded'), 9.5, false);
    $addText($page, 320, $y, 'Printed: ' . date('M j, Y'), 9.5, false);
    $y -= 12;
    $drawLine($page, 38, $y, 557, $y, '0.09 0.24 0.49');
    $y -= 24;

    $drawRect($page, 38, $y - 6, 519, 22, '0.91 0.94 0.98');
    $addText($page, 44, $y + 1, '#', 8.5, true);
    $addText($page, 66, $y + 1, 'Section', 8.5, true);
    $addText($page, 250, $y + 1, 'Answered', 8.5, true);
    $addText($page, 320, $y + 1, 'Correct', 8.5, true);
    $addText($page, 380, $y + 1, 'Score / Max', 8.5, true);
    $addText($page, 475, $y + 1, 'Percent', 8.5, true);
    $y -= 20;

    foreach ($subjects as $idx => $s) {
        if ($idx % 2 === 1) {
            $drawRect($page, 38, $y - 16, 519, 22, '0.97 0.98 1.0');
        }
        $addText($page, 44, $y - 2, (string)($idx + 1), 8.5, false);
        $addText($page, 66, $y - 2, substr($s['subject_name'], 0, 32), 8.5, true);
        $addText($page, 250, $y - 2, $s['answered_count'] . ' / ' . $s['question_count'], 8.5, false);
        $addText($page, 320, $y - 2, (string)$s['correct_count'], 8.5, false);
        $addText($page, 380, $y - 2, number_format($s['score'], 2) . ' / ' . number_format($s['max_score'], 2), 8.5, true);
        $pctRgb = $s['percentage'] >= 50 ? '0.03 0.50 0.36' : '0.72 0.16 0.16';
        $addText($page, 475, $y - 2, number_format($s['percentage'], 1) . '%', 8.5, true, $pctRgb);
        $drawLine($page, 38, $y - 16, 557, $y - 16);
        $y -= 22;
    }

    $y -= 16;
    $drawRect($page, 38, $y - 54, 519, 64, '0.94 0.97 1.0');
    $addText($page, 50, $y - 10, 'OVERALL SUMMARY', 9.5, true, '0.09 0.24 0.49');
    $addText($page, 50, $y - 27, 'Total Score: ' . number_format($totalScore, 2) . ' / ' . number_format($totalMaxScore, 2) . '    |    Percentage: ' . number_format($overallPct, 2) . '%', 9.5, true);
    $addText($page, 50, $y - 43, 'Questions: ' . $totalQuestions . '    |    Correct: ' . $totalCorrect . '    |    Wrong: ' . $totalWrong . '    |    Unanswered: ' . $totalUnanswered . ($totalTheory > 0 ? '    |    Theory: ' . $totalTheory : ''), 8.5, false);

    $pages[] = $page;

    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    $pageRefs = [];
    foreach ($pages as $i => $stream) {
        $pageObj = 5 + $i * 2;
        $contentObj = $pageObj + 1;
        $pageRefs[] = "$pageObj 0 R";
        $objects[$pageObj] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $contentObj 0 R >>";
        $objects[$contentObj] = '<< /Length ' . strlen($stream) . ">>\nstream\n" . $stream . "endstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageRefs) . '] /Count ' . count($pages) . ' >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0];
    $maxObj = max(array_keys($objects));
    for ($i = 1; $i <= $maxObj; $i++) {
        $offsets[$i] = strlen($pdf);
        $pdf .= "$i 0 obj\n" . ($objects[$i] ?? 'null') . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . ($maxObj + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= $maxObj; $i++) {
        $pdf .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
    }
    $pdf .= "trailer\n<< /Size " . ($maxObj + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";

    $safeTitle = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $app['student_name'] . '-' . $app['exam_title']), '-');
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="entrance-result-' . ($safeTitle ?: 'candidate') . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit();
}

if ($isDownload) {
    $safeName = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $app['student_name'] . '-' . $app['exam_title']), '-');
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="entrance-qa-' . ($safeName ?: 'candidate') . '.html"');
    header('X-Content-Type-Options: nosniff');
    ob_start();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($app['exam_title']); ?> - Candidate Q &amp; A</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background: #eef2f8; color: #172b4d; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .review-shell { max-width: 1020px; margin: 1.5rem auto 3rem; padding: 0 1rem; }
        .review-header { background: linear-gradient(125deg, #102d60, #1e54a8); color: #fff; border-radius: 16px; padding: 1.5rem 1.75rem; box-shadow: 0 10px 28px rgba(16, 45, 96, 0.18); margin-bottom: 1.25rem; }
        .filter-bar { background: #fff; border: 1px solid #d9e2ef; border-radius: 12px; padding: 0.75rem 1rem; margin-bottom: 1.25rem; }
        .subject-section { background: #fff; border: 1px solid #d9e2ef; border-radius: 14px; margin-bottom: 1.5rem; overflow: hidden; box-shadow: 0 6px 18px rgba(16, 45, 96, 0.05); }
        .subject-section-head { background: #f1f5fb; border-bottom: 1px solid #d9e2ef; padding: 0.9rem 1.25rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; }
        .q-review-card { padding: 1.15rem 1.25rem; border-bottom: 1px solid #e6ecf4; border-left: 5px solid #cbd5e1; }
        .q-review-card:last-child { border-bottom: 0; }
        .q-review-card.is-correct { border-left-color: #087f5b; }
        .q-review-card.is-wrong { border-left-color: #dc2626; }
        .q-review-card.is-unanswered { border-left-color: #94a3b8; }
        .q-review-card.is-theory { border-left-color: #2563eb; }
        .q-review-text { font-size: 0.98rem; line-height: 1.6; margin-bottom: 0.75rem; }
        .q-review-text img, .q-review-text svg, .opt-item img, .opt-item svg { max-width: 100%; height: auto; }
        .passage-mini { background: #f3f8fe; border: 1px solid #cce0f5; border-radius: 8px; padding: 0.65rem 0.9rem; font-size: 0.88rem; margin-bottom: 0.75rem; }
        .opt-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.45rem; }
        .opt-item { display: flex; align-items: flex-start; gap: 0.5rem; padding: 0.5rem 0.7rem; border-radius: 8px; border: 1px solid #e2e8f0; background: #fafcff; font-size: 0.9rem; }
        .opt-item.opt-correct { background: #e6f7f0; border-color: #087f5b; color: #064e3b; font-weight: 600; }
        .opt-item.opt-wrong { background: #fdecec; border-color: #dc2626; color: #7f1d1d; font-weight: 600; }
        .opt-letter { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; flex: 0 0 24px; border-radius: 6px; background: #e2e8f0; color: #1e293b; font-weight: 800; font-size: 0.78rem; }
        .opt-correct .opt-letter { background: #087f5b; color: #fff; }
        .opt-wrong .opt-letter { background: #dc2626; color: #fff; }
        @media (max-width: 767.98px) { .opt-grid { grid-template-columns: 1fr; } }
        @page { size: A4 portrait; margin: 10mm; }
        @media print {
            body { background: #fff !important; font-size: 11px; }
            .no-print { display: none !important; }
            .review-shell { max-width: none; margin: 0; padding: 0; }
            .review-header { background: #102d60 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; box-shadow: none; border-radius: 0; }
            .subject-section { box-shadow: none; border-radius: 0; }
            .subject-section.print-break { page-break-before: always; }
            .q-review-card { break-inside: avoid; }
            .opt-correct, .opt-wrong, .opt-letter, .badge { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .q-review-card.filtered-hidden, .subject-section.filtered-hidden { display: block !important; }
        }
    </style>
</head>
<body>
<div class="review-shell">
    <?php if (!$isDownload): ?>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
        <a href="entrance_admissions.php?tab=<?php echo $backTab; ?>" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-left me-1"></i> Back to Entrance Admissions
        </a>
        <div class="d-flex flex-wrap gap-2">
            <a href="entrance_result_view.php?application_id=<?php echo $applicationId; ?>&amp;pdf=1" class="btn btn-success">
                <i class="fas fa-file-pdf me-1"></i> Download Result PDF
            </a>
            <?php if ($isSummary): ?>
                <a href="entrance_result_view.php?application_id=<?php echo $applicationId; ?>" class="btn btn-outline-primary">
                    <i class="fas fa-list-check me-1"></i> View Full Q &amp; A
                </a>
                <button type="button" class="btn btn-primary fw-semibold" onclick="window.print()">
                    <i class="fas fa-print me-1"></i> Print Summary
                </button>
            <?php else: ?>
                <a href="entrance_result_view.php?application_id=<?php echo $applicationId; ?>&amp;summary=1" class="btn btn-outline-secondary">
                    <i class="fas fa-chart-pie me-1"></i> Summary
                </a>
                <a href="entrance_result_view.php?application_id=<?php echo $applicationId; ?>&amp;download=1" class="btn btn-outline-primary">
                    <i class="fas fa-download me-1"></i> Download Q &amp; A
                </a>
                <button type="button" class="btn btn-primary fw-semibold" onclick="window.print()">
                    <i class="fas fa-print me-1"></i> Print Questions &amp; Answers
                </button>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="review-header">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <div class="small text-uppercase opacity-75 fw-semibold"><?php echo htmlspecialchars($app['school_name'] ?: getSchoolName()); ?></div>
                <h1 class="h4 fw-bold mb-1"><?php echo htmlspecialchars($app['exam_title']); ?> &mdash; <?php echo $isSummary ? 'Score Summary' : 'Q &amp; A Review'; ?></h1>
                <div class="small opacity-90">
                    <strong><?php echo htmlspecialchars($app['student_name']); ?></strong> (<?php echo htmlspecialchars($app['student_email']); ?>)
                    &middot; <?php echo $app['candidate_type'] === 'teacher' ? 'Teacher Interview' : htmlspecialchars($app['class_name']); ?>
                    &middot; Submitted <?php echo htmlspecialchars($latestSubmittedAt ? formatExamSchedule($latestSubmittedAt) . ' WAT' : 'Not recorded'); ?>
                </div>
            </div>
            <div class="text-end">
                <div class="fs-4 fw-bold"><?php echo number_format($totalScore, 2); ?> / <?php echo number_format($totalMaxScore, 2); ?> (<?php echo number_format($overallPct, 1); ?>%)</div>
                <div class="small">
                    <span class="badge bg-success"><?php echo $totalCorrect; ?> Correct</span>
                    <span class="badge bg-danger ms-1"><?php echo $totalWrong; ?> Wrong</span>
                    <span class="badge bg-secondary ms-1"><?php echo $totalUnanswered; ?> Unanswered</span>
                    <?php if ($totalTheory > 0): ?><span class="badge bg-info text-dark ms-1"><?php echo $totalTheory; ?> Theory</span><?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($isSummary): ?>
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm h-100"><div class="card-body text-center"><div class="small text-muted text-uppercase fw-bold">Total Score</div><div class="fs-3 fw-bold text-primary"><?php echo number_format($totalScore, 2); ?></div><div class="small text-muted">out of <?php echo number_format($totalMaxScore, 2); ?></div></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm h-100"><div class="card-body text-center"><div class="small text-muted text-uppercase fw-bold">Percentage</div><div class="fs-3 fw-bold <?php echo $overallPct >= 50 ? 'text-success' : 'text-danger'; ?>"><?php echo number_format($overallPct, 1); ?>%</div><div class="small text-muted"><?php echo $overallPct >= 50 ? 'Pass' : 'Below 50%'; ?></div></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm h-100"><div class="card-body text-center"><div class="small text-muted text-uppercase fw-bold">Correct / Wrong</div><div class="fs-3 fw-bold"><span class="text-success"><?php echo $totalCorrect; ?></span> / <span class="text-danger"><?php echo $totalWrong; ?></span></div><div class="small text-muted">of <?php echo $totalQuestions; ?> questions</div></div></div></div>
        <div class="col-6 col-md-3"><div class="card border-0 shadow-sm h-100"><div class="card-body text-center"><div class="small text-muted text-uppercase fw-bold">Unanswered</div><div class="fs-3 fw-bold text-secondary"><?php echo $totalUnanswered; ?></div><div class="small text-muted"><?php echo $totalTheory > 0 ? $totalTheory . ' theory' : 'objective exam'; ?></div></div></div></div>
    </div>
    <div class="subject-section">
        <div class="subject-section-head">
            <h2 class="h5 fw-bold mb-0">Section Breakdown</h2>
            <span class="badge bg-primary-subtle text-primary"><?php echo count($subjects); ?> section(s)</span>
        </div>
        <div class="table-responsive">
            <table class="table table-striped align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>Section</th>
                        <th>Answered</th>
                        <th>Correct</th>
                        <th>Wrong</th>
                        <th>Score / Max</th>
                        <th>Percent</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($subjects as $idx => $s): ?>
                    <tr>
                        <td><?php echo $idx + 1; ?></td>
                        <td><strong><?php echo htmlspecialchars($s['subject_name']); ?></strong></td>
                        <td><?php echo (int)$s['answered_count']; ?> / <?php echo (int)$s['question_count']; ?></td>
                        <td><span class="badge bg-success"><?php echo (int)$s['correct_count']; ?></span></td>
                        <td><span class="badge bg-danger"><?php echo (int)$s['wrong_count']; ?></span></td>
                        <td><strong><?php echo number_format($s['score'], 2); ?></strong> / <?php echo number_format($s['max_score'], 2); ?></td>
                        <td><strong class="<?php echo $s['percentage'] >= 50 ? 'text-success' : 'text-danger'; ?>"><?php echo number_format($s['percentage'], 1); ?>%</strong></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php else: ?>
    <?php if (!$isDownload): ?>
    <div class="filter-bar d-flex justify-content-between align-items-center flex-wrap gap-2 no-print">
        <div class="btn-group btn-group-sm" role="group">
            <button type="button" class="btn btn-outline-primary active" data-filter="all">All (<?php echo $totalQuestions; ?>)</button>
            <button type="button" class="btn btn-outline-success" data-filter="correct">Correct (<?php echo $totalCorrect; ?>)</button>
            <button type="button" class="btn btn-outline-danger" data-filter="wrong">Wrong (<?php echo $totalWrong; ?>)</button>
            <button type="button" class="btn btn-outline-secondary" data-filter="unanswered">Unanswered (<?php echo $totalUnanswered; ?>)</button>
            <?php if ($totalTheory > 0): ?><button type="button" class="btn btn-outline-info" data-filter="theory">Theory (<?php echo $totalTheory; ?>)</button><?php endif; ?>
        </div>
        <div class="d-flex flex-wrap gap-1">
            <?php foreach ($subjects as $idx => $s): ?>
                <a href="#subj-<?php echo $idx; ?>" class="btn btn-sm btn-light border"><?php echo htmlspecialchars($s['subject_name']); ?></a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php foreach ($subjects as $sIdx => $s):
        $lastPassageId = null;
    ?>
        <section class="subject-section <?php echo $sIdx > 0 ? 'print-break' : ''; ?>" id="subj-<?php echo $sIdx; ?>">
            <div class="subject-section-head">
                <div>
                    <h2 class="h5 fw-bold mb-0"><?php echo htmlspecialchars($s['subject_name']); ?></h2>
                    <small class="text-muted">
                        Score: <strong><?php echo number_format($s['score'], 2); ?> / <?php echo number_format($s['max_score'], 2); ?></strong>
                        (<?php echo number_format($s['percentage'], 1); ?>%) &middot; <?php echo (int)$s['time_limit']; ?> min
                    </small>
                </div>
                <div class="d-flex gap-1 flex-wrap">
                    <span class="badge bg-success"><?php echo (int)$s['correct_count']; ?> Correct</span>
                    <span class="badge bg-danger"><?php echo (int)$s['wrong_count']; ?> Wrong</span>
                    <span class="badge bg-secondary"><?php echo (int)$s['unanswered_count']; ?> Skipped</span>
                </div>
            </div>

            <?php foreach ($s['questions'] as $q):
                $badge = match ($q['status']) {
                    'correct' => '<span class="badge bg-success"><i class="fas fa-check me-1"></i>Correct</span>',
                    'wrong' => '<span class="badge bg-danger"><i class="fas fa-times me-1"></i>Wrong</span>',
                    'theory' => '<span class="badge bg-primary">Theory (' . number_format($q['theory_marks'], 1) . ' marks)</span>',
                    default => '<span class="badge bg-secondary"><i class="fas fa-minus me-1"></i>Unanswered</span>',
                };
            ?>
                <div class="q-review-card is-<?php echo htmlspecialchars($q['status']); ?>" data-status="<?php echo htmlspecialchars($q['status']); ?>">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold text-primary">Question <?php echo (int)$q['number']; ?></span>
                        <?php echo $badge; ?>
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

                    <?php if ($q['is_theory']): ?>
                        <div class="border rounded p-3 bg-light">
                            <div class="small fw-bold text-muted mb-1">Candidate Answer:</div>
                            <div><?php echo $q['answer_text'] !== '' ? nl2br(htmlspecialchars($q['answer_text'])) : '<em class="text-muted">Not answered</em>'; ?></div>
                        </div>
                    <?php else: ?>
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
                                        <?php if ($opt['is_correct']): ?><span class="badge bg-success ms-1" style="font-size:0.65rem;">Correct Answer</span><?php endif; ?>
                                        <?php if ($opt['is_selected']): ?><span class="badge bg-<?php echo $opt['is_correct'] ? 'success' : 'danger'; ?> ms-1" style="font-size:0.65rem;">Candidate Answer</span><?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="small text-muted mt-2">
                            Candidate Answer: <strong><?php echo $q['selected_answer'] !== '' ? htmlspecialchars($q['selected_answer']) : 'Not answered'; ?></strong>
                            &middot;
                            Correct Answer: <strong class="text-success"><?php echo htmlspecialchars($q['correct_answer']); ?></strong>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php if (!$isDownload): ?>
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
<?php endif; ?>
</body>
</html>
<?php if ($isDownload) { $html = ob_get_clean(); echo $html; } ?>
