<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';

requireLogin();
if (!in_array(getUserRole(), ['teacher', 'admin'], true)) { header('Location: ../login.php'); exit(); }
$mysqli = getDBConnection();
$teacherId = (int)getUserId();
$isAdmin = getUserRole() === 'admin';
$sessions = termResultsSessionRows($mysqli);
$sessionId = (int)($_REQUEST['session_id'] ?? 0);
if (!$sessionId) foreach ($sessions as $session) if ((int)$session['is_current'] === 1) { $sessionId = (int)$session['id']; break; }
$classId = (int)($_REQUEST['class_id'] ?? 0);
$term = (int)($_REQUEST['term'] ?? 1);
if ($term < 1 || $term > 3) $term = 1;

$classes = [];
if ($isAdmin) {
    $classResult = $mysqli->query('SELECT id,name FROM classes ORDER BY name');
    while ($row = $classResult->fetch_assoc()) $classes[(int)$row['id']] = $row['name'];
} else {
    $stmt = $mysqli->prepare('SELECT c.id,c.name FROM class_teacher_assignments cta JOIN classes c ON c.id=cta.class_id WHERE cta.teacher_id=? ORDER BY c.name');
    $stmt->bind_param('i', $teacherId); $stmt->execute(); $rows = $stmt->get_result();
    while ($row = $rows->fetch_assoc()) $classes[(int)$row['id']] = $row['name'];
    $stmt->close();
}
if (!$classId && $classes) $classId = (int)array_key_first($classes);
if (!isset($classes[$classId])) $classId = 0;
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $transactionActive = false;
    $studentId = (int)($_POST['student_id'] ?? 0);
    $comment = trim((string)($_POST['student_comment'] ?? ''));
    try {
        if (!termResultsVerifyCsrf($_POST['csrf_token'] ?? '')) throw new RuntimeException('Your session expired. Refresh and try again.');
        if (!$classId || !$sessionId || !isset($classes[$classId])) throw new RuntimeException('Choose a class assigned to you.');
        if ($comment === '' || mb_strlen($comment) > 2000) throw new RuntimeException('Enter a comment of up to 2,000 characters before submitting.');
        $check = $mysqli->prepare("SELECT id FROM users WHERE id=? AND class_id=? AND role='student' AND is_active=1");
        $check->bind_param('ii', $studentId, $classId); $check->execute(); $validStudent = (bool)$check->get_result()->fetch_row(); $check->close();
        if (!$validStudent) throw new RuntimeException('That student is not enrolled in the selected class.');
        $periodStmt = $mysqli->prepare('SELECT id FROM result_periods WHERE class_id=? AND session_id=? AND term=?');
        $periodStmt->bind_param('iii', $classId, $sessionId, $term); $periodStmt->execute(); $periodId = (int)($periodStmt->get_result()->fetch_assoc()['id'] ?? 0); $periodStmt->close();
        if (!$periodId) throw new RuntimeException('There are no saved results to submit for this student.');
        $scoreStmt = $mysqli->prepare("SELECT COUNT(*) AS score_count, SUM(release_status='approved') AS approved_count FROM term_scores ts WHERE ts.period_id=? AND ts.student_id=? AND EXISTS (SELECT 1 FROM term_score_items tsi WHERE tsi.term_score_id=ts.id AND tsi.score IS NOT NULL)");
        $scoreStmt->bind_param('ii', $periodId, $studentId); $scoreStmt->execute(); $scoreSummary = $scoreStmt->get_result()->fetch_assoc(); $scoreStmt->close();
        if ((int)$scoreSummary['score_count'] === 0) throw new RuntimeException('This student has no saved scores to submit.');
        if ((int)$scoreSummary['approved_count'] > 0) throw new RuntimeException('This student already has an approved result. Ask the administrator to recall it before resubmitting.');
        $mysqli->begin_transaction();
        $transactionActive = true;
        $update = $mysqli->prepare("UPDATE term_scores ts SET ts.release_status='submitted', ts.released_by=NULL, ts.released_at=NULL, ts.submission_comment=? WHERE ts.period_id=? AND ts.student_id=? AND ts.release_status IN ('draft','recalled','submitted') AND EXISTS (SELECT 1 FROM term_score_items tsi WHERE tsi.term_score_id=ts.id AND tsi.score IS NOT NULL)");
        $update->bind_param('sii', $comment, $periodId, $studentId); $update->execute(); $update->close();
        $periodUpdate = $mysqli->prepare("UPDATE result_periods SET status='submitted', submitted_at=NOW() WHERE id=?");
        $periodUpdate->bind_param('i', $periodId); $periodUpdate->execute(); $periodUpdate->close();
        $mysqli->commit();
        $transactionActive = false;
        $message = 'This student’s pre-result and comment were submitted for approval.';
    } catch (Throwable $e) {
        if ($transactionActive) $mysqli->rollback();
        $message = $e instanceof mysqli_sql_exception ? 'Could not submit this pre-result. Check the term-results database migration.' : $e->getMessage();
    }
}

$subjects = [];
$students = [];
$components = [];
$scoreMap = [];
$releaseMap = [];
$periodId = 0;
$periodStatus = 'Not started';
$caCount = 3; $examCount = 1;
if ($classId && $sessionId) {
    $stmt = $mysqli->prepare('SELECT s.id,s.name FROM teacher_allocations ta JOIN subjects s ON s.id=ta.subject_id WHERE ta.class_id=? GROUP BY s.id,s.name ORDER BY s.name');
    $stmt->bind_param('i', $classId); $stmt->execute(); $rows = $stmt->get_result();
    while ($row = $rows->fetch_assoc()) $subjects[(int)$row['id']] = $row['name'];
    $stmt->close();

    $stmt = $mysqli->prepare("SELECT ca_count,exam_count FROM class_result_settings WHERE class_id=? AND session_id=?");
    $stmt->bind_param('ii', $classId, $sessionId); $stmt->execute(); $settings = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if ($settings) { $caCount = (int)$settings['ca_count']; $examCount = (int)$settings['exam_count']; }
    foreach (['ca' => $caCount, 'exam' => $examCount] as $type => $count) {
        for ($n = 1; $n <= $count; $n++) $components[$type][$n] = ['label' => ($type === 'ca' ? 'CA ' : 'Exam ') . $n, 'max' => 100.0];
    }
    $stmt = $mysqli->prepare('SELECT component_type,component_number,label,max_score FROM class_result_component_names WHERE class_id=? AND session_id=?');
    $stmt->bind_param('ii', $classId, $sessionId); $stmt->execute(); $rows = $stmt->get_result();
    while ($row = $rows->fetch_assoc()) $components[$row['component_type']][(int)$row['component_number']] = ['label' => $row['label'], 'max' => (float)$row['max_score']];
    $stmt->close();

    $stmt = $mysqli->prepare("SELECT id,full_name,admission_number FROM users WHERE role='student' AND is_active=1 AND class_id=? ORDER BY full_name");
    $stmt->bind_param('i', $classId); $stmt->execute(); $rows = $stmt->get_result();
    while ($row = $rows->fetch_assoc()) $students[(int)$row['id']] = $row;
    $stmt->close();

    $stmt = $mysqli->prepare('SELECT id,status FROM result_periods WHERE class_id=? AND session_id=? AND term=?');
    $stmt->bind_param('iii', $classId, $sessionId, $term); $stmt->execute(); $period = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if ($period) { $periodId = (int)$period['id']; $periodStatus = ucfirst($period['status']); }

    if ($subjects && $periodId) {
        $sql = "SELECT ts.student_id,ts.subject_id,ts.release_status,tsi.component_type,tsi.component_number,tsi.score
            FROM term_scores ts
            LEFT JOIN term_score_items tsi ON tsi.term_score_id=ts.id
            JOIN users u ON u.id=ts.student_id AND u.is_active=1
            WHERE ts.period_id=? ORDER BY ts.student_id,ts.subject_id,tsi.component_type,tsi.component_number";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param('i', $periodId); $stmt->execute(); $rows = $stmt->get_result();
        while ($row = $rows->fetch_assoc()) {
            $sid=(int)$row['student_id']; $subid=(int)$row['subject_id'];
            $releaseMap[$sid][$subid] = $row['release_status'];
            if ($row['component_type'] !== null) $scoreMap[$sid][$subid][$row['component_type']][(int)$row['component_number']] = $row['score'];
        }
        $stmt->close();
    }
}
include '../includes/header.php';
?>
<style>
.pre-result-modal .modal-content{border:0;border-radius:1rem;overflow:hidden;box-shadow:0 1.25rem 3rem rgba(20,35,55,.22)}
.pre-result-modal .modal-header,.pre-result-modal .modal-footer{padding:1.15rem 1.35rem}
.pre-result-modal .modal-body{padding:1rem 1.35rem 1.25rem}
.pre-result-avatar{display:grid;place-items:center;width:3rem;height:3rem;border-radius:1rem;background:#e8f1ff;color:#2463c7;font-size:1.25rem}
.pre-result-table-wrap{border:1px solid #dce5ef;border-radius:.75rem;overflow:hidden}
.pre-result-modal .table{min-width:720px}
.pre-result-groups th{background:#edf4fc;color:#31465f;font-size:.85rem}
.pre-result-components th{background:#f7f9fc;color:#42546b;font-size:.78rem;white-space:nowrap}
.pre-result-components small{color:#8190a3;font-size:.68rem}
.pre-result-modal tbody th{background:#fbfcfe;color:#26384d;font-weight:600}
.pre-result-modal tbody td{font-variant-numeric:tabular-nums;color:#183b68}
.pre-result-note{padding:.75rem .9rem;border-radius:.65rem;background:#f4f8fc;color:#64758b;font-size:.83rem}
.pre-result-submit-form{display:flex;align-items:center;gap:.65rem;width:min(100%,620px)}
.pre-result-submit-form textarea{min-width:240px;resize:vertical}
@media(max-width:767.98px){.pre-result-modal .modal-header,.pre-result-modal .modal-body,.pre-result-modal .modal-footer{padding-left:1rem;padding-right:1rem}.pre-result-modal .modal-footer{align-items:stretch;flex-direction:column}.pre-result-submit-form{align-items:stretch;flex-direction:column;width:100%}.pre-result-submit-form textarea{min-width:0}.pre-result-submit-form .btn{width:100%}}
.student-preview-list{border:1px solid #e2e8f0;border-radius:.8rem;overflow:hidden}
.student-preview-list .card-header{padding:.7rem 1rem;background:#f7f9fc}
.student-preview-list .list-group{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr));gap:.5rem;padding:.65rem}
.student-preview-list .list-group-item{padding:.6rem .8rem!important;border:1px solid #e5ebf2!important;border-radius:.65rem!important;background:#fff;min-width:0}
.student-preview-list .list-group-item:hover{background:#f8fbff;border-color:#cddcf0!important}
.student-preview-list .btn{padding:.35rem .65rem}
@media(max-width:575.98px){.student-preview-list .list-group{grid-template-columns:1fr;padding:.5rem;gap:.4rem}.student-preview-list .list-group-item{padding:.55rem .65rem!important}}
</style>
<div class="dashboard-header"><div class="container"><div class="row align-items-center"><div class="col"><h1 class="dashboard-title"><i class="fas fa-clipboard-check me-2"></i>Class Score Review</h1><p class="mb-0">Review saved scores for your class before submitting subject sheets for approval.</p></div></div></div></div>
<?php if ($message): ?><div class="container-fluid"><div class="alert alert-info" role="status"><?php echo htmlspecialchars($message); ?></div></div><?php endif; ?>
<div class="card shadow-sm mb-4"><div class="card-body"><form method="get" class="row g-3 align-items-end">
    <div class="col-md-4"><label class="form-label">Session</label><select class="form-select" name="session_id" required><?php foreach ($sessions as $session): ?><option value="<?php echo (int)$session['id']; ?>" <?php echo (int)$session['id']===$sessionId?'selected':''; ?>><?php echo htmlspecialchars($session['name']); ?></option><?php endforeach; ?></select></div>
    <div class="col-md-4"><label class="form-label">Class</label><select class="form-select" name="class_id" required><?php foreach ($classes as $id=>$name): ?><option value="<?php echo $id; ?>" <?php echo $id===$classId?'selected':''; ?>><?php echo htmlspecialchars($name); ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label">Term</label><select class="form-select" name="term"><?php for($i=1;$i<=3;$i++): ?><option value="<?php echo $i; ?>" <?php echo $i===$term?'selected':''; ?>><?php echo htmlspecialchars(termLabel($i)); ?></option><?php endfor; ?></select></div>
    <div class="col-md-2"><button class="btn btn-primary w-100">View scores</button></div>
</form></div></div>
<?php if (!$classes): ?><div class="alert alert-warning">You are not assigned as a class teacher.</div>
<?php elseif ($classId && $sessionId): ?>
<div class="alert alert-info">Select a student to preview their pre-result. Add a comment in the preview before submitting it for approval.</div>
<?php if (!$subjects): ?><div class="alert alert-warning">No subjects are allocated to this class.</div>
<?php elseif (!$students): ?><div class="alert alert-warning">No active students are enrolled in this class.</div>
<?php else: ?>
<section class="card student-preview-list"><div class="card-header d-flex justify-content-between align-items-center"><strong><?php echo htmlspecialchars($classes[$classId]); ?> · <?php echo htmlspecialchars(termLabel($term)); ?></strong><span class="small text-muted"><?php echo count($students); ?> students</span></div><div class="list-group list-group-flush">
<?php foreach ($students as $studentId=>$student): ?><div class="list-group-item d-flex justify-content-between align-items-center gap-3 py-3"><div><div class="fw-semibold"><?php echo htmlspecialchars($student['full_name']); ?></div><?php if(!empty($student['admission_number'])): ?><small class="text-muted"><?php echo htmlspecialchars($student['admission_number']); ?></small><?php endif; ?></div><button type="button" class="btn btn-outline-primary btn-sm text-nowrap" data-bs-toggle="modal" data-bs-target="#pre-result-<?php echo $studentId; ?>"><i class="fas fa-eye me-1"></i> Preview result</button></div><?php endforeach; ?>
</div></section>
<?php foreach ($students as $studentId=>$student): $studentCanSubmit=false; foreach($subjects as $subId=>$subjectName) if(in_array($releaseMap[$studentId][$subId]??'', ['draft','recalled','submitted'], true) && !empty($scoreMap[$studentId][$subId])) $studentCanSubmit=true; ?><div class="modal fade pre-result-modal" id="pre-result-<?php echo $studentId; ?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content"><div class="modal-header border-0 pb-0"><div class="d-flex align-items-center gap-3"><div class="pre-result-avatar"><i class="fas fa-user-graduate"></i></div><div><div class="text-uppercase small fw-bold text-primary">Student pre-result</div><h2 class="modal-title h5 mb-1"><?php echo htmlspecialchars($student['full_name']); ?></h2><div class="small text-muted"><?php echo htmlspecialchars($classes[$classId]); ?> · <?php echo htmlspecialchars(termLabel($term)); ?><?php if(!empty($student['admission_number'])): ?> · <?php echo htmlspecialchars($student['admission_number']); ?><?php endif; ?></div></div></div><button type="button" class="btn-close align-self-start" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="pre-result-table-wrap"><div class="table-responsive"><table class="table table-sm table-bordered align-middle text-center mb-0"><thead><tr class="pre-result-groups"><th rowspan="2">Subject</th><th colspan="<?php echo $caCount; ?>">CA</th><th colspan="<?php echo $examCount; ?>">Exam</th><th rowspan="2">Total</th><th rowspan="2">Status</th></tr><tr class="pre-result-components"><?php foreach(['ca'=>$caCount,'exam'=>$examCount] as $type=>$count): for($n=1;$n<=$count;$n++): $component=$components[$type][$n]??['label'=>($type==='ca'?'CA ':'Exam ').$n,'max'=>100]; ?><th><?php echo htmlspecialchars($component['label']); ?><small class="d-block">Max <?php echo rtrim(rtrim(number_format((float)$component['max'],2,'.',''),'0'),'.'); ?></small></th><?php endfor; endforeach; ?></tr></thead><tbody><?php foreach($subjects as $subId=>$subjectName): $studentScore=$scoreMap[$studentId][$subId]??[]; $subjectTotal=0; $hasScores=false; $scoreStatus=$releaseMap[$studentId][$subId]??''; ?><tr><th class="text-start"><?php echo htmlspecialchars($subjectName); ?></th><?php foreach(['ca'=>$caCount,'exam'=>$examCount] as $type=>$count): for($n=1;$n<=$count;$n++): $raw=$studentScore[$type][$n]??null; if($raw!==null){$subjectTotal+=(float)$raw;$hasScores=true;} ?><td><?php echo $raw===null?'—':rtrim(rtrim(number_format((float)$raw,2,'.',''),'0'),'.'); ?></td><?php endfor; endforeach; ?><td class="fw-bold"><?php echo $hasScores?number_format($subjectTotal,2):'—'; ?></td><td><span class="badge rounded-pill bg-<?php echo $scoreStatus==='approved'?'success':($scoreStatus==='submitted'?'primary':($scoreStatus==='draft'?'secondary':'light text-dark')); ?>"><?php echo htmlspecialchars($scoreStatus?ucfirst($scoreStatus):'Not started'); ?></span></td></tr><?php endforeach; ?></tbody></table></div></div><div class="pre-result-note mt-3"><i class="fas fa-info-circle me-2"></i>Each CA and Exam remains in its configured position. Blank cells mean no score has been entered.</div></div><div class="modal-footer border-0 pt-0"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><?php if(!$isAdmin && $studentCanSubmit): ?><form method="post" class="pre-result-submit-form"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken()); ?>"><input type="hidden" name="session_id" value="<?php echo $sessionId; ?>"><input type="hidden" name="class_id" value="<?php echo $classId; ?>"><input type="hidden" name="term" value="<?php echo $term; ?>"><input type="hidden" name="student_id" value="<?php echo $studentId; ?>"><label class="visually-hidden" for="student-comment-<?php echo $studentId; ?>">Comment for approval</label><textarea class="form-control" id="student-comment-<?php echo $studentId; ?>" name="student_comment" rows="2" maxlength="2000" placeholder="Comment for approval (required)" required></textarea><button type="submit" class="btn btn-success text-nowrap"><i class="fas fa-paper-plane me-1"></i> Submit for approval</button></form><?php elseif(!$studentCanSubmit): ?><span class="small text-muted">No unapproved scores to submit.</span><?php endif; ?></div></div></div></div><?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>
<?php include '../includes/footer.php'; ?>
