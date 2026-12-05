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
$sessionId = (int)($_GET['session_id'] ?? 0);
if (!$sessionId) foreach ($sessions as $session) if ((int)$session['is_current'] === 1) { $sessionId = (int)$session['id']; break; }
$classId = (int)($_GET['class_id'] ?? 0);
$term = (int)($_GET['term'] ?? 1);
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

$subjects = [];
$students = [];
$components = [];
$scoreMap = [];
$releaseMap = [];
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

    $stmt = $mysqli->prepare('SELECT status FROM result_periods WHERE class_id=? AND session_id=? AND term=?');
    $stmt->bind_param('iii', $classId, $sessionId, $term); $stmt->execute(); $period = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if ($period) $periodStatus = ucfirst($period['status']);

    if ($subjects) {
        $sql = "SELECT ts.student_id,ts.subject_id,ts.release_status,tsi.component_type,tsi.component_number,tsi.score
            FROM term_scores ts JOIN result_periods rp ON rp.id=ts.period_id
            LEFT JOIN term_score_items tsi ON tsi.term_score_id=ts.id
            JOIN users u ON u.id=ts.student_id AND u.is_active=1
            WHERE rp.class_id=? AND rp.session_id=? AND rp.term=?";
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param('iii', $classId, $sessionId, $term); $stmt->execute(); $rows = $stmt->get_result();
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
<div class="dashboard-header"><div class="container"><div class="row align-items-center"><div class="col"><h1 class="dashboard-title"><i class="fas fa-clipboard-check me-2"></i>Class Score Review</h1><p class="mb-0">Review saved scores for your class before submitting subject sheets for approval.</p></div></div></div></div>
<div class="card shadow-sm mb-4"><div class="card-body"><form method="get" class="row g-3 align-items-end">
    <div class="col-md-4"><label class="form-label">Session</label><select class="form-select" name="session_id" required><?php foreach ($sessions as $session): ?><option value="<?php echo (int)$session['id']; ?>" <?php echo (int)$session['id']===$sessionId?'selected':''; ?>><?php echo htmlspecialchars($session['name']); ?></option><?php endforeach; ?></select></div>
    <div class="col-md-4"><label class="form-label">Class</label><select class="form-select" name="class_id" required><?php foreach ($classes as $id=>$name): ?><option value="<?php echo $id; ?>" <?php echo $id===$classId?'selected':''; ?>><?php echo htmlspecialchars($name); ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label">Term</label><select class="form-select" name="term"><?php for($i=1;$i<=3;$i++): ?><option value="<?php echo $i; ?>" <?php echo $i===$term?'selected':''; ?>><?php echo htmlspecialchars(termLabel($i)); ?></option><?php endfor; ?></select></div>
    <div class="col-md-2"><button class="btn btn-primary w-100">View scores</button></div>
</form></div></div>
<?php if (!$classes): ?><div class="alert alert-warning">You are not assigned as a class teacher.</div>
<?php elseif ($classId && $sessionId): ?>
<div class="alert alert-info">Result period status: <strong><?php echo htmlspecialchars($periodStatus); ?></strong>. This review includes saved scores for active students. Select a subject to open its score sheet, check or complete scores, and submit it for approval.</div>
<?php if (!$subjects): ?><div class="alert alert-warning">No subjects are allocated to this class.</div>
<?php elseif (!$students): ?><div class="alert alert-warning">No active students are enrolled in this class.</div>
<?php else: ?>
<div class="card"><div class="card-header d-flex justify-content-between"><strong><?php echo htmlspecialchars($classes[$classId]); ?> · <?php echo htmlspecialchars(termLabel($term)); ?></strong><span><?php echo count($students); ?> active students</span></div><div class="table-responsive"><table class="table table-bordered table-sm align-middle mb-0"><thead class="table-light"><tr><th>Student</th><?php foreach($subjects as $subId=>$subjectName): ?><th class="text-center"><a href="term_scores.php?session_id=<?php echo $sessionId; ?>&class_id=<?php echo $classId; ?>&subject_id=<?php echo $subId; ?>&term=<?php echo $term; ?>"><?php echo htmlspecialchars($subjectName); ?></a><div class="small text-muted">Score / Status</div></th><?php endforeach; ?><th>Total</th></tr></thead><tbody>
<?php foreach ($students as $studentId=>$student): $grandTotal=0; $grandMax=0; ?><tr><th><?php echo htmlspecialchars($student['full_name']); ?><?php if(!empty($student['admission_number'])): ?><div class="small text-muted"><?php echo htmlspecialchars($student['admission_number']); ?></div><?php endif; ?></th>
<?php foreach ($subjects as $subId=>$subjectName): $studentScore=$scoreMap[$studentId][$subId]??[]; $subjectTotal=0; $subjectMax=0; foreach(['ca'=>$caCount,'exam'=>$examCount] as $type=>$count) for($n=1;$n<=$count;$n++){ $component=$components[$type][$n]??['label'=>($type==='ca'?'CA ':'Exam ').$n,'max'=>100]; $subjectMax+=$component['max']; $raw=$studentScore[$type][$n]??null; if($raw!==null)$subjectTotal+=(float)$raw; } $grandTotal+=$subjectTotal; $grandMax+=$subjectMax; $scoreStatus=$releaseMap[$studentId][$subId]??''; ?>
<td class="text-center"><strong><?php echo $scoreStatus!==''?number_format($subjectTotal,2).' / '.number_format($subjectMax,2):'—'; ?></strong><div><span class="badge bg-<?php echo $scoreStatus==='approved'?'success':($scoreStatus==='submitted'?'primary':($scoreStatus==='draft'?'secondary':'light text-dark')); ?>"><?php echo $scoreStatus?htmlspecialchars(ucfirst($scoreStatus)):'No scores'; ?></span></div><?php if($scoreStatus==='draft'||$scoreStatus==='recalled'): ?><a class="small" href="term_scores.php?session_id=<?php echo $sessionId; ?>&class_id=<?php echo $classId; ?>&subject_id=<?php echo $subId; ?>&term=<?php echo $term; ?>">Review sheet</a><?php endif; ?></td>
<?php endforeach; ?><td><strong><?php echo number_format($grandTotal,2); ?> / <?php echo number_format($grandMax,2); ?></strong></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php endif; ?>
<?php include '../includes/footer.php'; ?>
