<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
requireLogin();
if (!in_array(getUserRole(), ['teacher', 'admin'], true)) { header('Location: ../login.php'); exit(); }
$mysqli = getDBConnection();
if (!$mysqli) die('<div class="alert alert-danger">Database connection failed.</div>');
$teacherId = (int)getUserId();
$message = '';
$sessions = termResultsSessionRows($mysqli);
$selectedSession = (int)($_GET['session_id'] ?? ($_POST['session_id'] ?? 0));
if (!$selectedSession) foreach ($sessions as $session) if ((int)$session['is_current'] === 1) $selectedSession = (int)$session['id'];
$classId = (int)($_GET['class_id'] ?? ($_POST['class_id'] ?? 0));
$subjectId = (int)($_GET['subject_id'] ?? ($_POST['subject_id'] ?? 0));
$term = (int)($_GET['term'] ?? ($_POST['term'] ?? 1));
if ($term < 1 || $term > 3) $term = 1;

$stmt = $mysqli->prepare('SELECT DISTINCT c.id AS class_id, c.name AS class_name, s.id AS subject_id, s.name AS subject_name
    FROM teacher_allocations ta JOIN classes c ON c.id=ta.class_id JOIN subjects s ON s.id=ta.subject_id
    WHERE ta.teacher_id=? UNION SELECT DISTINCT c.id,c.name,s.id,s.name FROM class_teacher_assignments cta JOIN classes c ON c.id=cta.class_id JOIN teacher_allocations ta ON ta.class_id=c.id JOIN subjects s ON s.id=ta.subject_id WHERE cta.teacher_id=? ORDER BY class_name,subject_name');
$stmt->bind_param('ii', $teacherId,$teacherId); $stmt->execute(); $allocationResult=$stmt->get_result(); $allocations=[];
while ($row=$allocationResult->fetch_assoc()) $allocations[]=$row;
$stmt->close();
$classes=[];
foreach ($allocations as $allocation) {
    $allocationClassId=(int)$allocation['class_id'];
    if (!isset($classes[$allocationClassId])) $classes[$allocationClassId]=$allocation['class_name'];
}
$isAssigned = false;
foreach ($allocations as $allocation) if ((int)$allocation['class_id']===$classId && (int)$allocation['subject_id']===$subjectId) $isAssigned=true;
$isClassTeacher=false;
if($classId){$classTeacherStmt=$mysqli->prepare('SELECT 1 FROM class_teacher_assignments WHERE class_id=? AND teacher_id=? LIMIT 1');$classTeacherStmt->bind_param('ii',$classId,$teacherId);$classTeacherStmt->execute();$isClassTeacher=(bool)$classTeacherStmt->get_result()->fetch_row();$classTeacherStmt->close();}

function completedResitScores(mysqli $mysqli, int $classId, int $subjectId, int $sessionId, int $term, array $maxScores): array {
    $scores=[];
    $stmt=$mysqli->prepare("SELECT ea.student_id, ea.score, ea.total_questions, rr.penalty_percentage,
            resit_link.result_component_type, resit_link.result_component_number,
            c.marks_per_question,
            (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id=es.id AND COALESCE(q.question_type,'objective')='objective') AS objective_questions,
            (SELECT COALESCE(SUM(q.theory_marks),0) FROM questions q WHERE q.exam_subject_id=es.id AND q.question_type='theory') AS theory_total_marks
        FROM exam_subjects es
        JOIN exam_attempts ea ON ea.exam_subject_id=es.id AND ea.submitted_at IS NOT NULL AND ea.score IS NOT NULL
        JOIN resit_requests rr ON rr.student_id=ea.student_id AND rr.status='approved'
            AND (rr.resit_exam_subject_id=es.id OR rr.legacy_resit_exam_subject_id=es.id)
        JOIN exam_class_result_links resit_link ON resit_link.exam_id=rr.exam_id AND resit_link.class_id=es.class_id
        JOIN classes c ON c.id=es.class_id
        WHERE es.class_id=? AND es.subject_id=? AND resit_link.result_session_id=? AND resit_link.result_term=?
        ORDER BY ea.submitted_at DESC, ea.id DESC");
    $stmt->bind_param('iiii',$classId,$subjectId,$sessionId,$term); $stmt->execute(); $res=$stmt->get_result();
    while($row=$res->fetch_assoc()) {
        $type=$row['result_component_type']; $number=(int)$row['result_component_number']; $studentId=(int)$row['student_id'];
        if(!isset($maxScores[$type][$number]) || isset($scores[$studentId][$type][$number])) continue;
        $creditedScore=(float)$row['score']*(1-((float)$row['penalty_percentage']/100));
        $scores[$studentId][$type][$number]=round($creditedScore,2);
    }
    $stmt->close();
    return $scores;
}

function completedLinkedExamScores(mysqli $mysqli, int $classId, int $subjectId, int $sessionId, int $term): array {
    $scores=[];
    $stmt=$mysqli->prepare("SELECT ea.student_id,
            COALESCE(resit_link.result_component_type,ecl.result_component_type) AS component_type,
            COALESCE(resit_link.result_component_number,ecl.result_component_number) AS component_number,
            ea.score, COALESCE(rr.penalty_percentage,0) AS penalty_percentage,
            (rr.id IS NOT NULL) AS is_resit,
            EXISTS (
                SELECT 1 FROM exam_republish_log erl
                WHERE erl.student_id=ea.student_id
                  AND erl.exam_subject_id=ea.exam_subject_id
                  AND erl.republished_at<=ea.submitted_at
            ) AS is_override
        FROM exam_subjects es
        JOIN exams e ON e.id=es.exam_id
        LEFT JOIN exam_class_result_links ecl ON ecl.exam_id=e.id AND ecl.class_id=es.class_id
        JOIN (
            SELECT student_id, exam_subject_id, MAX(id) AS attempt_id
            FROM exam_attempts WHERE submitted_at IS NOT NULL
            GROUP BY student_id, exam_subject_id
        ) latest ON latest.exam_subject_id=es.id
        JOIN exam_attempts ea ON ea.id=latest.attempt_id
        LEFT JOIN resit_requests rr ON rr.status='approved' AND rr.student_id=ea.student_id
            AND (rr.resit_exam_subject_id=es.id OR rr.legacy_resit_exam_subject_id=es.id)
        LEFT JOIN exam_class_result_links resit_link ON resit_link.exam_id=rr.exam_id AND resit_link.class_id=es.class_id
        WHERE es.class_id=? AND es.subject_id=?
            AND (rr.id IS NOT NULL OR NOT EXISTS (
                SELECT 1 FROM resit_requests any_rr
                WHERE any_rr.resit_exam_subject_id=es.id OR any_rr.legacy_resit_exam_subject_id=es.id
            ))
            AND COALESCE(resit_link.result_session_id,ecl.result_session_id)=?
            AND COALESCE(resit_link.result_term,ecl.result_term)=?
            AND COALESCE(resit_link.result_component_type,ecl.result_component_type) IS NOT NULL
        ORDER BY is_resit DESC, ea.submitted_at DESC, ea.id DESC");
    $stmt->bind_param('iiii',$classId,$subjectId,$sessionId,$term); $stmt->execute(); $res=$stmt->get_result();
    while($row=$res->fetch_assoc()) {
        $studentId=(int)$row['student_id']; $type=$row['component_type']; $number=(int)$row['component_number'];
        if(array_key_exists($number,$scores[$studentId][$type] ?? [])) continue;
        $scores[$studentId][$type][$number]=[
            'score'=>$row['score']===null ? null : round((float)$row['score']*(1-((float)$row['penalty_percentage']/100)),2),
            'is_override'=>(int)$row['is_override']===1,
        ];
    }
    $stmt->close();
    return $scores;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!termResultsVerifyCsrf($_POST['csrf_token'] ?? '')) $message='Your session expired. Refresh and try again.';
    elseif (!$isAssigned || !$selectedSession || !in_array($selectedSession, array_map(fn($s)=>(int)$s['id'], $sessions), true)) $message='Choose a class, subject and session assigned to you.';
    elseif (($_POST['save_action']??'')==='submit' && getUserRole()!=='admin' && !$isClassTeacher) $message='Only the assigned class teacher can submit this class’s scores for approval.';
    else {
        $transactionActive=false;
        try {
            $stmt=$mysqli->prepare('SELECT ca_count, exam_count FROM class_result_settings WHERE class_id=? AND session_id=?');
            $stmt->bind_param('ii',$classId,$selectedSession); $stmt->execute(); $config=$stmt->get_result()->fetch_assoc(); $stmt->close();
            $caCount=$config ? (int)$config['ca_count'] : 3;
            $examCount=$config ? (int)$config['exam_count'] : 1;
            $maxScores=['ca'=>[],'exam'=>[]];
            foreach(['ca'=>$caCount,'exam'=>$examCount] as $type=>$count) for($i=1;$i<=$count;$i++) $maxScores[$type][$i]=100.0;
            $stmt=$mysqli->prepare('SELECT component_type,component_number,max_score FROM class_result_component_names WHERE class_id=? AND session_id=?');
            $stmt->bind_param('ii',$classId,$selectedSession); $stmt->execute(); $maxRes=$stmt->get_result();
            while($item=$maxRes->fetch_assoc()) $maxScores[$item['component_type']][(int)$item['component_number']]=(float)$item['max_score']; $stmt->close();
            $authoritativeResitScores=completedResitScores($mysqli,$classId,$subjectId,$selectedSession,$term,$maxScores);
            $lockedLinkedScores=completedLinkedExamScores($mysqli,$classId,$subjectId,$selectedSession,$term);
            $submitted = ($_POST['save_action'] ?? '') === 'submit';
            $submissionComment = trim((string)($_POST['submission_comment'] ?? ''));
            if ($submitted && ($submissionComment === '' || mb_strlen($submissionComment) > 2000)) throw new RuntimeException('Enter a comment of up to 2,000 characters before submitting for approval.');
            $studentsStmt=$mysqli->prepare("SELECT id FROM users WHERE role='student' AND is_active=1 AND class_id=? ORDER BY full_name");
            $studentsStmt->bind_param('i',$classId); $studentsStmt->execute(); $studentRes=$studentsStmt->get_result(); $studentIds=[];
            while($student=$studentRes->fetch_assoc()) $studentIds[]=(int)$student['id'];
            $studentsStmt->close();
            if (!$studentIds) throw new RuntimeException('There are no students enrolled in this class.');

            $mysqli->begin_transaction();
            $transactionActive=true;
            $stmt=$mysqli->prepare('INSERT INTO result_periods (class_id,session_id,term,status) VALUES (?,?,?,\'draft\') ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
            $stmt->bind_param('iii',$classId,$selectedSession,$term); $stmt->execute(); $periodId=(int)$mysqli->insert_id; $stmt->close();
            $stmt=$mysqli->prepare('SELECT status FROM result_periods WHERE id=? FOR UPDATE');
            $stmt->bind_param('i',$periodId); $stmt->execute(); $period=$stmt->get_result()->fetch_assoc(); $stmt->close();
            $stmt=$mysqli->prepare("SELECT COUNT(*) AS released_count FROM term_scores WHERE period_id=? AND subject_id=? AND release_status='approved'");
            $stmt->bind_param('ii',$periodId,$subjectId); $stmt->execute(); $releasedCount=(int)$stmt->get_result()->fetch_assoc()['released_count']; $stmt->close();
            $existingComponentValues=[];
            $stmt=$mysqli->prepare('SELECT ts.student_id,tsi.component_type,tsi.component_number,tsi.score FROM term_scores ts JOIN term_score_items tsi ON tsi.term_score_id=ts.id WHERE ts.period_id=? AND ts.subject_id=?');
            $stmt->bind_param('ii',$periodId,$subjectId); $stmt->execute(); $existingRes=$stmt->get_result();
            while($existingRow=$existingRes->fetch_assoc()) $existingComponentValues[(int)$existingRow['student_id']][$existingRow['component_type']][(int)$existingRow['component_number']]=$existingRow['score'];
            $stmt->close();

            $componentValues=[]; $studentCompleteness=[]; $complete=true;
            foreach ($studentIds as $studentId) {
                $studentCompleteness[$studentId]=true;
                foreach (['ca'=>$caCount,'exam'=>$examCount] as $type=>$count) {
                    for ($number=1;$number<=$count;$number++) {
                        $raw=$_POST['scores'][$studentId][$type][$number] ?? '';
                        if ($raw === '') { $componentValues[$studentId][$type][$number]=null; $complete=false; $studentCompleteness[$studentId]=false; continue; }
                        if (!is_numeric($raw) || (float)$raw<0 || (float)$raw>$maxScores[$type][$number]) throw new RuntimeException('A score is outside its configured maximum.');
                        $componentValues[$studentId][$type][$number]=(float)$raw;
                    }
                }
            }
            $scoreStmt=$mysqli->prepare('INSERT INTO term_scores (period_id,student_id,subject_id,teacher_id) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE teacher_id=VALUES(teacher_id)');
            $componentStmt=$mysqli->prepare('INSERT INTO term_score_items (term_score_id,component_type,component_number,score) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE score=VALUES(score)');
            $releaseStmt=$mysqli->prepare('UPDATE term_scores SET release_status=?,released_by=NULL,released_at=NULL WHERE id=?');
            foreach($studentIds as $studentId) {
                $scoreStmt->bind_param('iiii',$periodId,$studentId,$subjectId,$teacherId); $scoreStmt->execute();
                $scoreId=(int)$mysqli->insert_id;
                if (!$scoreId) {
                    $lookup=$mysqli->prepare('SELECT id FROM term_scores WHERE period_id=? AND student_id=? AND subject_id=?');
                    $lookup->bind_param('iii',$periodId,$studentId,$subjectId); $lookup->execute(); $scoreId=(int)$lookup->get_result()->fetch_assoc()['id']; $lookup->close();
                }
                foreach($componentValues[$studentId] as $type=>$items) foreach($items as $number=>$value) {
                    $componentStmt->bind_param('isid',$scoreId,$type,$number,$value); $componentStmt->execute();
                }
                $rowStatus=$submitted?'submitted':'draft';
                $releaseStmt->bind_param('si',$rowStatus,$scoreId); $releaseStmt->execute();
            }
            $scoreStmt->close(); $componentStmt->close(); $releaseStmt->close();
            $nextStatus = $submitted ? 'submitted' : 'draft';
            $stmt=$mysqli->prepare('UPDATE result_periods SET status=?, submitted_at=?, submission_comment=? WHERE id=?');
            $submittedAt=$nextStatus==='submitted'?date('Y-m-d H:i:s'):null;
            $commentToSave=$submitted?$submissionComment:null;
            $stmt->bind_param('sssi',$nextStatus,$submittedAt,$commentToSave,$periodId); $stmt->execute(); $stmt->close();
            $mysqli->commit();
            $transactionActive=false;
            $message=$nextStatus==='submitted'?'Scores submitted for admin approval. Blank score cells will remain marked incomplete for review.':'Draft saved.';
        } catch(Throwable $e) {
            if ($transactionActive) $mysqli->rollback();
            if ($e instanceof mysqli_sql_exception) logMessage('Term score save failed: ' . $e->getMessage(), 'ERROR');
            $message=$e instanceof mysqli_sql_exception?'Scores could not be saved. Confirm the term-results database tables have been installed.':$e->getMessage();
        }
    }
}

$students=[]; $config=['ca_count'=>3,'exam_count'=>1]; $status='Not started'; $saved=[]; $importedScores=[]; $resitScores=[]; $lockedLinkedScores=[]; $releaseStates=[]; $labels=['ca'=>[],'exam'=>[]]; $maxScores=['ca'=>[],'exam'=>[]];
if ($isAssigned && $selectedSession) {
    $stmt=$mysqli->prepare('SELECT ca_count,exam_count FROM class_result_settings WHERE class_id=? AND session_id=?');
    $stmt->bind_param('ii',$classId,$selectedSession); $stmt->execute(); $row=$stmt->get_result()->fetch_assoc(); if($row)$config=$row; $stmt->close();
    foreach (['ca'=>(int)$config['ca_count'],'exam'=>(int)$config['exam_count']] as $type=>$count) for($i=1;$i<=$count;$i++) { $labels[$type][$i]=($type==='ca'?'CA ':'Exam ').$i; $maxScores[$type][$i]=100; }
    $stmt=$mysqli->prepare('SELECT component_type,component_number,label,max_score FROM class_result_component_names WHERE class_id=? AND session_id=?');
    $stmt->bind_param('ii',$classId,$selectedSession); $stmt->execute(); $res=$stmt->get_result();
    while($row=$res->fetch_assoc()) { $labels[$row['component_type']][(int)$row['component_number']]=$row['label']; $maxScores[$row['component_type']][(int)$row['component_number']]=(float)$row['max_score']; } $stmt->close();
    $resitScores=completedResitScores($mysqli,$classId,$subjectId,$selectedSession,$term,$maxScores);
    $lockedLinkedScores=completedLinkedExamScores($mysqli,$classId,$subjectId,$selectedSession,$term);
    $stmt=$mysqli->prepare('SELECT id,full_name FROM users WHERE role=\'student\' AND is_active=1 AND class_id=? ORDER BY full_name');
    $stmt->bind_param('i',$classId); $stmt->execute(); $res=$stmt->get_result(); while($row=$res->fetch_assoc())$students[]=$row; $stmt->close();
    $stmt=$mysqli->prepare('SELECT id,status FROM result_periods WHERE class_id=? AND session_id=? AND term=?');
    $stmt->bind_param('iii',$classId,$selectedSession,$term); $stmt->execute(); $period=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if($period) {
        $status=ucfirst($period['status']);
        $stmt=$mysqli->prepare('SELECT ts.student_id,ts.release_status,tsi.component_type,tsi.component_number,tsi.score FROM term_scores ts LEFT JOIN term_score_items tsi ON tsi.term_score_id=ts.id WHERE ts.period_id=? AND ts.subject_id=?');
        $stmt->bind_param('ii',$period['id'],$subjectId); $stmt->execute(); $res=$stmt->get_result();
        while($row=$res->fetch_assoc()){$studentKey=(int)$row['student_id'];$releaseStates[$studentKey]=$row['release_status'];if($row['component_type'])$saved[$studentKey][$row['component_type']][(int)$row['component_number']]=$row['score'];} $stmt->close();
    }
    $stmt=$mysqli->prepare("SELECT ea.student_id, ea.score, ea.total_questions, ea.submitted_at,
            COALESCE(resit_link.result_component_type,ecl.result_component_type) AS result_component_type,
            COALESCE(resit_link.result_component_number,ecl.result_component_number) AS result_component_number,
            COALESCE(rr.penalty_percentage,0) AS penalty_percentage,
            (rr.id IS NOT NULL) AS is_resit,
            c.marks_per_question,
            (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id=es.id AND COALESCE(q.question_type,'objective')='objective') AS objective_questions,
            (SELECT COALESCE(SUM(q.theory_marks),0) FROM questions q WHERE q.exam_subject_id=es.id AND q.question_type='theory') AS theory_total_marks
        FROM exam_subjects es
        JOIN exams e ON e.id=es.exam_id
        LEFT JOIN exam_class_result_links ecl ON ecl.exam_id=e.id AND ecl.class_id=es.class_id
        JOIN classes c ON c.id=es.class_id
        JOIN (
            SELECT student_id, exam_subject_id, MAX(id) AS attempt_id
            FROM exam_attempts WHERE submitted_at IS NOT NULL
            GROUP BY student_id, exam_subject_id
        ) latest ON latest.exam_subject_id=es.id
        JOIN exam_attempts ea ON ea.id=latest.attempt_id
        LEFT JOIN resit_requests rr ON rr.status='approved' AND rr.student_id=ea.student_id
            AND (rr.resit_exam_subject_id=es.id OR rr.legacy_resit_exam_subject_id=es.id)
        LEFT JOIN exam_class_result_links resit_link ON resit_link.exam_id=rr.exam_id AND resit_link.class_id=es.class_id
        WHERE es.class_id=? AND es.subject_id=?
            AND (rr.id IS NOT NULL OR NOT EXISTS (
                SELECT 1 FROM resit_requests any_rr
                WHERE any_rr.resit_exam_subject_id=es.id OR any_rr.legacy_resit_exam_subject_id=es.id
            ))
            AND COALESCE(resit_link.result_session_id,ecl.result_session_id)=?
            AND COALESCE(resit_link.result_term,ecl.result_term)=?
            AND ea.score IS NOT NULL
            AND COALESCE(resit_link.result_component_type,ecl.result_component_type) IS NOT NULL
        ORDER BY is_resit DESC, ea.submitted_at DESC, ea.id DESC");
    $stmt->bind_param('iiii',$classId,$subjectId,$selectedSession,$term); $stmt->execute(); $importRes=$stmt->get_result();
    while($row=$importRes->fetch_assoc()) {
        $studentKey=(int)$row['student_id']; $type=$row['result_component_type']; $number=(int)$row['result_component_number'];
        if(!isset($maxScores[$type][$number]) || (int)$row['is_resit']===1 || isset($resitScores[$studentKey][$type][$number]) || array_key_exists($number,$saved[$studentKey][$type] ?? []) || isset($importedScores[$studentKey][$type][$number])) continue;
        $creditedScore=(float)$row['score']*(1-((float)$row['penalty_percentage']/100));
        $importedScores[$studentKey][$type][$number]=round($creditedScore,2);
    }
    $stmt->close();
}
$hasReleasedScores=in_array('approved',$releaseStates,true);
$chosenAllocation=null; foreach($allocations as $allocation) if((int)$allocation['class_id']===$classId && (int)$allocation['subject_id']===$subjectId)$chosenAllocation=$allocation;
include '../includes/header.php';
?>
<style>
.term-score-entry{--entry-line:#e1e8eb;--entry-teal:#137c72;color:#1d2b34}
.term-score-entry .entry-heading{padding:1.25rem 1.4rem;background:#f5faf9;border:1px solid #dcebe8;border-radius:10px}
.term-score-entry h1{font-size:1.55rem;font-weight:700}
.term-score-entry .card{border:1px solid var(--entry-line);border-radius:10px;box-shadow:0 4px 18px rgba(28,45,53,.045);overflow:hidden}
.term-score-entry .card-header{background:#f7f9fa;border-bottom:1px solid var(--entry-line)}
.term-score-entry .table thead th{position:sticky;top:0;background:#f1f5f6;z-index:1;white-space:nowrap}
.term-score-entry .table tbody th{background:#fff;position:sticky;left:0;z-index:1}
.term-score-entry input[type=number]{min-height:32px}
.term-score-entry .score-sheet-wrap{border:1px solid #d8dee8;border-radius:12px;background:#fff;overflow:auto;max-height:70vh}
.term-score-entry .score-sheet{min-width:760px;border-color:#d8dee8}
.term-score-entry .score-sheet thead th{height:48px;padding:.65rem .55rem;background:#f4f5f8;color:#35445d;text-align:center;font-size:.78rem;font-weight:600;border-color:#d8dee8}
.term-score-entry .score-sheet thead th.student-column{text-align:left;min-width:280px;background:#fff}
.term-score-entry .score-sheet tbody th,.term-score-entry .score-sheet tbody td{height:60px;padding:.5rem .55rem;border-color:#d8dee8}
.term-score-entry .score-sheet tbody th{min-width:280px;font-weight:500;z-index:2}
.term-score-entry .student-identity{display:flex;align-items:center;gap:.7rem}
.term-score-entry .student-avatar{display:grid;place-items:center;flex:0 0 34px;width:34px;height:34px;border-radius:50%;background:#eef0f5;color:#78849a}
.term-score-entry .student-name{color:#34445f;font-size:.84rem;font-weight:600}
.term-score-entry .student-id{margin-top:.1rem;color:#8792a5;font-size:.7rem}
.term-score-entry .score-sheet .score-cell{text-align:center}
.term-score-entry .score-input{width:74px;min-width:74px;max-width:74px;height:38px;margin:auto;padding:.3rem .4rem;text-align:center;border-color:transparent;background:transparent;color:#263957;font-size:.95rem;box-shadow:none}
.term-score-entry .score-input:hover{border-color:#d8dee8;background:#fff}
.term-score-entry .score-input:focus{border-color:#4384ee;background:#fff;box-shadow:0 0 0 .15rem rgba(13,110,253,.12)}
.term-score-entry .score-total{min-width:84px;text-align:center;color:#263957;font-size:.9rem;font-weight:600;background:#f7f8fa}
.term-score-entry .score-sheet thead .total-heading{background:#f7f8fa}
.term-score-entry .score-max{display:block;color:#9aa3b1;font-size:.68rem;font-weight:400}
.term-score-entry .release-cell{min-width:140px;text-align:center}
.term-score-entry .mobile-component-picker{display:none}
@media(max-width:767px){.term-score-entry .mobile-component-picker{display:block;padding:1rem;background:#fff;border-bottom:1px solid var(--entry-line)}.term-score-entry .score-sheet{min-width:0;width:100%;table-layout:fixed}.term-score-entry .score-sheet .component-column,.term-score-entry .score-sheet .release-cell{display:none}.term-score-entry .score-sheet tbody th{min-width:0;width:56%}.term-score-entry .score-sheet tbody td.score-cell{width:24%}.term-score-entry .score-sheet tbody td.score-total{min-width:0;width:20%}.term-score-entry .score-sheet tbody th,.term-score-entry .score-sheet tbody td{height:56px;padding:.35rem}.term-score-entry .score-sheet .score-input{width:100%;min-width:0;max-width:100%;height:42px;border:1px solid #d8dee8;background:#fff}.term-score-entry .student-identity{gap:.45rem}.term-score-entry .student-avatar{width:28px;height:28px;flex-basis:28px}.term-score-entry .student-name{font-size:.76rem}}
.term-score-entry .score-error{display:none;color:#b02a37;font-size:.72rem;line-height:1.15;max-width:120px;margin-top:.2rem}
.term-score-entry .score-input.is-invalid+.score-error{display:block}
.term-score-entry .score-filter-panel{padding:1.4rem;border:1px solid #dce9e6;border-radius:16px;background:linear-gradient(135deg,#fff 0%,#f4faf8 100%);box-shadow:0 10px 28px rgba(22,67,61,.08)}
.term-score-entry .filter-kicker{display:inline-flex;align-items:center;gap:.45rem;padding:.35rem .7rem;border-radius:999px;background:#e4f3ef;color:#14766b;font-size:.72rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase}
.term-score-entry .filter-title{margin:.7rem 0 .2rem;font-size:1.15rem;font-weight:700;color:#20343a}
.term-score-entry .filter-description{margin:0;color:#6b7b80;font-size:.9rem}
.term-score-entry .filter-steps{display:inline-flex;align-items:center;gap:.45rem;padding:.55rem .8rem;border:1px solid #dce9e6;border-radius:10px;background:rgba(255,255,255,.8);color:#587076;font-size:.78rem;font-weight:600}
.term-score-entry .filter-step-number{display:inline-grid;place-items:center;width:21px;height:21px;border-radius:50%;background:#e7f3f0;color:#11766b;font-size:.7rem}
.term-score-entry .filter-field-label{display:block;margin-bottom:.45rem;color:#40575c;font-size:.78rem;font-weight:700}
.term-score-entry .score-filter-panel .form-select{min-height:44px;border-color:#d5e1df;border-radius:9px;background-color:#fff}
.term-score-entry .score-filter-panel .form-select:focus{border-color:#38a397;box-shadow:0 0 0 .2rem rgba(25,135,124,.13)}
.term-score-entry .load-score-button{min-height:44px;border:0;border-radius:9px;background:linear-gradient(135deg,#16877b,#116c63);box-shadow:0 5px 12px rgba(17,108,99,.2);font-weight:700;letter-spacing:.01em}
.term-score-entry .load-score-button:hover{background:linear-gradient(135deg,#11786e,#0c5e56);box-shadow:0 7px 15px rgba(17,108,99,.25);transform:translateY(-1px)}
@media(max-width:767px){.term-score-entry h1{font-size:1.3rem}.term-score-entry .entry-heading{padding:1rem}}
@media(max-width:767px){.term-score-entry .score-filter-panel{padding:1rem}.term-score-entry .filter-steps{font-size:.72rem;flex-wrap:wrap}}
@media print{
    @page{size:A4 landscape;margin:8mm}
    html,body{width:100%!important;height:auto!important;min-height:0!important;margin:0!important;padding:0!important;overflow:visible!important;background:#fff!important}
    body>.wrapper,body>header,body>nav,body>footer,body>.main-footer{display:none!important}
    main.term-score-entry{display:block!important;width:100%!important;max-width:none!important;margin:0!important;padding:0!important}
    main.term-score-entry>*:not(#term-score-print-area){display:none!important}
    body *{visibility:hidden!important}
    #term-score-print-area,#term-score-print-area *{visibility:visible!important}
    #term-score-print-area{position:static!important;display:block!important;width:100%!important;height:auto!important;min-height:0!important;max-height:none!important;max-width:none!important;margin:0!important;padding:0!important;border:0!important;border-radius:0!important;box-shadow:none!important;overflow:visible!important;transform:none!important;background:#fff!important;break-before:auto!important;break-after:auto!important;page-break-before:auto!important;page-break-after:auto!important}
    #term-score-print-area .card-header{display:block!important;padding:0 0 5mm!important;border:0!important;background:#fff!important;color:#111!important}
    #term-score-print-area .card-header h5{font-size:14pt!important;margin:0 0 2mm!important}
    #term-score-print-area .card-header .text-muted{font-size:9pt!important;color:#333!important}
    #term-score-print-area .no-print{display:none!important}
    #term-score-print-area .mobile-component-picker{display:none!important}
    #term-score-print-area .score-sheet-wrap{display:block!important;width:100%!important;height:auto!important;min-height:0!important;max-height:none!important;overflow:visible!important;border:0!important;border-radius:0!important;background:#fff!important}
    #term-score-print-area .score-sheet{width:100%!important;height:auto!important;min-height:0!important;max-height:none!important;min-width:0!important;max-width:none!important;table-layout:fixed!important;font-size:7pt!important;border-collapse:collapse!important;break-before:auto!important;break-after:auto!important;page-break-before:auto!important;page-break-after:auto!important}
    #term-score-print-area .score-sheet .component-column,#term-score-print-area .score-sheet .release-cell{display:table-cell!important}
    #term-score-print-area .score-sheet .student-column{width:25%!important}
    #term-score-print-area .score-sheet .total-heading,#term-score-print-area .score-sheet .score-total{width:8%!important}
    #term-score-print-area .score-sheet .release-cell{width:13%!important}
    #term-score-print-area .score-sheet th,#term-score-print-area .score-sheet td{padding:2px!important;white-space:normal!important;overflow-wrap:anywhere!important;vertical-align:middle!important}
    #term-score-print-area .score-sheet thead{display:table-header-group!important}
    #term-score-print-area .score-sheet tfoot{display:table-footer-group!important}
    #term-score-print-area .student-avatar,#term-score-print-area .student-id{display:none!important}
    #term-score-print-area .student-identity{display:block!important}
    #term-score-print-area .student-name{font-size:7pt!important;color:#111!important}
    #term-score-print-area .score-max{font-size:6pt!important;color:#333!important}
    #term-score-print-area input[type=number]{display:block!important;min-width:0!important;width:100%!important;max-width:100%!important;min-height:0!important;height:auto!important;padding:1px!important;border:0!important;background:transparent!important;box-shadow:none!important;font-size:7pt!important;color:#111!important;appearance:textfield}
    #term-score-print-area input[type=number]::-webkit-inner-spin-button,#term-score-print-area input[type=number]::-webkit-outer-spin-button{appearance:none;margin:0}
    #term-score-print-area .score-sheet tbody,#term-score-print-area .score-sheet tr{break-inside:auto!important;page-break-inside:auto!important;break-after:auto!important;page-break-after:auto!important}
}
</style>
<main class="container-fluid py-4 term-score-entry">
    <div class="entry-heading d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><div><div class="text-uppercase small fw-bold text-success">Teacher workspace</div><h1 class="mb-1">Manual Term Scores</h1><p class="text-muted mb-0">Enter marks for your assigned class and subject.</p></div><a class="btn btn-outline-secondary" href="dashboard.php"><i class="fas fa-arrow-left me-1"></i> Teacher dashboard</a></div>
    <?php if($message):?><div class="alert alert-info"><?php echo htmlspecialchars($message);?></div><?php endif;?>
    <form method="get" class="score-filter-panel mb-4">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
            <div><span class="filter-kicker"><i class="fas fa-sliders-h"></i> Score sheet setup</span><h2 class="filter-title">Choose what to load</h2><p class="filter-description">Select a class first to see its assigned subjects.</p></div>
            <div class="filter-steps"><span class="filter-step-number">1</span> Session <span class="text-muted">›</span> <span class="filter-step-number">2</span> Class <span class="text-muted">›</span> <span class="filter-step-number">3</span> Subject <span class="text-muted">›</span> <span class="filter-step-number">4</span> Term</div>
        </div>
        <div class="row g-3 align-items-end">
            <div class="col-md-6 col-xl-2"><label class="filter-field-label" for="session_id"><i class="far fa-calendar-alt me-1 text-success"></i> Academic session</label><select class="form-select" id="session_id" name="session_id" required><?php foreach($sessions as $session):?><option value="<?php echo (int)$session['id'];?>" <?php echo (int)$session['id']===$selectedSession?'selected':'';?>><?php echo htmlspecialchars($session['name'].((int)$session['is_current']?' · Current':''));?></option><?php endforeach;?></select></div>
            <div class="col-md-6 col-xl-3"><label class="filter-field-label" for="class_id"><i class="fas fa-chalkboard me-1 text-success"></i> Class</label><select class="form-select" id="class_id" name="class_id" required><option value="">Select class</option><?php foreach($classes as $allocationClassId=>$className):?><option value="<?php echo $allocationClassId;?>" <?php echo $allocationClassId===$classId?'selected':'';?>><?php echo htmlspecialchars($className);?></option><?php endforeach;?></select></div>
            <div class="col-md-6 col-xl-3"><label class="filter-field-label" for="subject_id"><i class="fas fa-book-open me-1 text-success"></i> Subject</label><select class="form-select" id="subject_id" name="subject_id" required <?php echo $classId ? '' : 'disabled';?>><option value="">Select subject</option><?php foreach($allocations as $allocation):?><option value="<?php echo (int)$allocation['subject_id'];?>" data-class="<?php echo (int)$allocation['class_id'];?>" <?php echo (int)$allocation['class_id']===$classId && (int)$allocation['subject_id']===$subjectId?'selected':'';?>><?php echo htmlspecialchars($allocation['subject_name']);?></option><?php endforeach;?></select></div>
            <div class="col-md-6 col-xl-2"><label class="filter-field-label" for="term"><i class="fas fa-layer-group me-1 text-success"></i> Term</label><select class="form-select" id="term" name="term"><?php for($i=1;$i<=3;$i++):?><option value="<?php echo $i;?>" <?php echo $term===$i?'selected':'';?>><?php echo htmlspecialchars(termLabel($i));?></option><?php endfor;?></select></div>
            <div class="col-12 col-xl-2"><button class="btn btn-success load-score-button w-100"><i class="fas fa-arrow-right me-2"></i> Load score sheet</button></div>
    </div></form>
    <script>
    (function(){
        const classSelect=document.getElementById('class_id');
        const subjectSelect=document.getElementById('subject_id');
        const subjectOptions=Array.from(subjectSelect.querySelectorAll('option[data-class]'));
        function updateSubjects(keepSelection){
            const previousSubject=keepSelection ? subjectSelect.value : '';
            subjectSelect.innerHTML='<option value="">Select subject</option>';
            subjectOptions.forEach(function(option){
                if(option.dataset.class===classSelect.value) subjectSelect.appendChild(option);
            });
            subjectSelect.disabled=!classSelect.value;
            if(previousSubject && subjectSelect.querySelector('option[value="'+previousSubject+'"]')) subjectSelect.value=previousSubject;
        }
        classSelect.addEventListener('change',function(){updateSubjects(false);});
        updateSubjects(true);
        const filterForm=classSelect.form;
        const sessionSelect=document.getElementById('session_id');
        const termSelect=document.getElementById('term');
        function loadWhenReady(){
            if(sessionSelect.value && classSelect.value && subjectSelect.value && termSelect.value){
                if(filterForm.requestSubmit)filterForm.requestSubmit();
                else filterForm.submit();
            }
        }
        [sessionSelect,classSelect,subjectSelect,termSelect].forEach(function(select){
            select.addEventListener('change',loadWhenReady);
        });
    })();
    </script>
    <?php if(!$sessions):?><div class="alert alert-warning">The administrator has not created an academic session yet.</div>
    <?php elseif(!$allocations):?><div class="alert alert-warning">No class and subject have been assigned to you.</div>
    <?php elseif($chosenAllocation):?>
    <form method="post" class="card" id="term-score-print-area"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><div><h5 class="mb-1"><?php echo htmlspecialchars($chosenAllocation['class_name'].' · '.$chosenAllocation['subject_name']);?></h5><span class="text-muted"><?php echo htmlspecialchars(termLabel($term));?> · <?php echo (int)$config['ca_count'];?> CA and <?php echo (int)$config['exam_count'];?> exam components</span></div><div class="d-flex align-items-center gap-2"><span class="badge bg-<?php echo strtolower($status)==='approved'?'success':(strtolower($status)==='submitted'?'warning text-dark':'secondary');?>"><?php echo htmlspecialchars($status);?></span><button type="button" class="btn btn-outline-primary btn-sm no-print" onclick="window.print()"><i class="fas fa-print me-1"></i> Print / Save PDF</button></div></div>
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken());?>"><input type="hidden" name="session_id" value="<?php echo $selectedSession;?>"><input type="hidden" name="class_id" value="<?php echo $classId;?>"><input type="hidden" name="subject_id" value="<?php echo $subjectId;?>"><input type="hidden" name="term" value="<?php echo $term;?>">
        <div class="mobile-component-picker"><label for="mobile-score-component" class="form-label fw-semibold mb-2">Choose score component</label><select class="form-select" id="mobile-score-component"><?php foreach(["ca"=>(int)$config["ca_count"],"exam"=>(int)$config["exam_count"]] as $mobileType=>$mobileCount):for($mobileNumber=1;$mobileNumber<=$mobileCount;$mobileNumber++):?><option value="<?php echo $mobileType."-".$mobileNumber;?>"><?php echo htmlspecialchars($labels[$mobileType][$mobileNumber]);?></option><?php endfor;endforeach;?></select><div class="form-text">Choose one component. The student list stays in place as you switch.</div></div><div class="score-sheet-wrap"><table class="table table-bordered table-sm align-middle mb-0 score-sheet"><thead class="table-light"><tr><th class="student-column">Students</th><?php foreach(['ca'=>(int)$config['ca_count'],'exam'=>(int)$config['exam_count']] as $type=>$count):for($i=1;$i<=$count;$i++):?><th class="component-column" data-component="<?php echo $type."-".$i;?>"><?php echo htmlspecialchars($labels[$type][$i]);?><span class="score-max">Maximum <?php echo htmlspecialchars((string)$maxScores[$type][$i]);?></span></th><?php endfor;endforeach;?><th class="total-heading">TOTAL<span class="score-max">/<?php echo htmlspecialchars((string)array_sum($maxScores['ca'])+array_sum($maxScores['exam']));?></span></th><th class="release-cell">Release status</th></tr></thead><tbody>
        <?php foreach($students as $student):
            $studentId=(int)$student['id'];
            $rowReleaseStatus=$releaseStates[$studentId]??'draft';
        ?>
        <tr>
            <th><div class="student-identity"><span class="student-avatar"><i class="far fa-user"></i></span><div><div class="student-name"><?php echo htmlspecialchars($student['full_name']);?></div><div class="student-id">Student</div></div></div></th>
            <?php foreach(['ca'=>(int)$config['ca_count'],'exam'=>(int)$config['exam_count']] as $type=>$count): for($i=1;$i<=$count;$i++):
                $hasResit=isset($resitScores[$studentId][$type][$i]);
                $isLinkedTaken=array_key_exists($i,$lockedLinkedScores[$studentId][$type]??[]);
                $linkedScore=$lockedLinkedScores[$studentId][$type][$i]??null;
                $isOverride=$isLinkedTaken&&!empty($linkedScore['is_override']);
                $hasSaved=array_key_exists($i,$saved[$studentId][$type]??[]);
                if($hasResit) $value=$resitScores[$studentId][$type][$i];
                elseif($isOverride) $value=$linkedScore['score']??'';
                elseif($hasSaved) $value=$saved[$studentId][$type][$i];
                elseif($isLinkedTaken&&$linkedScore['score']!==null) $value=$linkedScore['score'];
                else $value=$importedScores[$studentId][$type][$i]??'';
                $wasImported=!$hasResit&&!$isOverride&&!$hasSaved&&isset($importedScores[$studentId][$type][$i]);
            ?>
            <td class="score-cell component-column" data-component="<?php echo $type."-".$i;?>">
                <input class="form-control form-control-sm score-input" type="number" min="0" max="<?php echo htmlspecialchars((string)$maxScores[$type][$i]);?>" step="0.01" name="scores[<?php echo $studentId;?>][<?php echo $type;?>][<?php echo $i;?>]" value="<?php echo htmlspecialchars((string)$value);?>" aria-label="<?php echo htmlspecialchars($student['full_name'].' '.$labels[$type][$i]);?>" <?php if($isOverride):?>title="Authorized CBT override score; editable."<?php elseif($wasImported):?>title="Imported from the linked CBT exam; editable."<?php endif;?> />
                <?php if($isOverride):?><div class="small text-primary mt-1">Authorized override</div><?php endif;?>
                <div class="score-error">Maximum score: <?php echo htmlspecialchars((string)$maxScores[$type][$i]);?>.</div>
            </td>
            <?php endfor; endforeach;?>
            <td class="score-total" data-score-total>0.00</td>
            <td class="release-cell"><?php if($rowReleaseStatus==='approved'):?><span class="badge bg-success">Released</span><?php elseif($rowReleaseStatus==='submitted'):?><span class="badge bg-primary">Awaiting admin</span><?php elseif($rowReleaseStatus==='recalled'):?><span class="badge bg-secondary">Recalled</span><?php else:?><span class="badge bg-light text-dark">Not submitted</span><?php endif;?></td>
        </tr>
        <?php endforeach;?>
        </tbody></table></div>
        <div class="card-footer no-print"><label class="form-label fw-semibold" for="submission-comment">Comment for approval <span class="text-danger">*</span></label><textarea class="form-control mb-2" id="submission-comment" name="submission_comment" rows="2" maxlength="2000" placeholder="Add a comment for the administrator before submitting these scores for approval." required></textarea><?php if($hasReleasedScores):?><div class="small text-muted">Score fields are editable. Saving changes clears the existing release and returns the scores to draft or submits them for approval.</div><?php endif;?><div class="d-flex gap-2 justify-content-end mt-2"><button class="btn btn-outline-primary" name="save_action" value="draft" formnovalidate><i class="fas fa-save me-1"></i> Save scores</button><?php if($isClassTeacher||getUserRole()==='admin'):?><button class="btn btn-success" name="save_action" value="submit"><i class="fas fa-paper-plane me-1"></i> Submit for approval</button><?php endif;?></div></div></form>
    <script>
    (function(){
        const componentSelect=document.getElementById('mobile-score-component');
        const componentCells=Array.from(document.querySelectorAll('#term-score-print-area .component-column'));
        if(componentSelect){
            if(componentSelect.options.length)componentSelect.value=componentSelect.options[0].value;
            function showSelectedComponent(){
                const mobile=window.matchMedia('(max-width: 767px)').matches;
                componentCells.forEach(function(cell){cell.style.display=(!mobile||cell.dataset.component===componentSelect.value)?'table-cell':'none';});
            }
            componentSelect.addEventListener('change',showSelectedComponent);
            window.addEventListener('resize',showSelectedComponent);
            showSelectedComponent();
        }
        document.querySelectorAll('#term-score-print-area .score-input').forEach(function(input){
            function showMaximumError(){
                const exceedsMaximum=input.value!=='' && Number(input.value)>Number(input.max);
                input.classList.toggle('is-invalid',exceedsMaximum);
                input.setCustomValidity(exceedsMaximum ? 'Maximum score: '+input.max+'.' : '');
            }
            input.addEventListener('input',showMaximumError);
            input.addEventListener('input',updateRowTotal);
            showMaximumError();
        });
        function updateRowTotal(event){
            const row=event.currentTarget.closest('tr');
            const total=Array.from(row.querySelectorAll('.score-input')).reduce(function(sum,input){
                return sum+(input.value!=='' && Number.isFinite(Number(input.value)) ? Number(input.value) : 0);
            },0);
            row.querySelector('[data-score-total]').textContent=total.toFixed(2);
        }
        document.querySelectorAll('#term-score-print-area tbody tr').forEach(function(row){
            const inputs=Array.from(row.querySelectorAll('.score-input'));
            const total=inputs.reduce(function(sum,input){return sum+(input.value!=='' && Number.isFinite(Number(input.value))?Number(input.value):0);},0);
            row.querySelector('[data-score-total]').textContent=total.toFixed(2);
        });
    })();
    </script>
    <?php endif;?>
</main>
<?php include '../includes/footer.php'; ?>
