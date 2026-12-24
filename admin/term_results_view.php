<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
requireLogin();
if (getUserRole() !== 'admin') { header('Location: ../login.php'); exit(); }
$mysqli=getDBConnection();
$periodId=(int)($_GET['period_id']??0);
$period=null; $scores=[]; $error=''; $componentMaxima=['ca'=>[],'exam'=>[]]; $componentLabels=['ca'=>[],'exam'=>[]];
$releaseCounts=['approved'=>0,'submitted'=>0,'draft'=>0,'recalled'=>0];
$message=trim($_GET['message']??'');
$sessions=[]; $periodOptions=[]; $classes=[]; $students=[];
$selectedSession=(int)($_GET['session_id']??0); $selectedTerm=(int)($_GET['term']??0);
$selectedClass=(int)($_GET['class_id']??0); $selectedStudent=(int)($_GET['student_id']??0);
try {
    if(!$mysqli) throw new RuntimeException('Database connection failed.');
    $list=$mysqli->query('SELECT id,name FROM academic_sessions ORDER BY name DESC'); while($r=$list->fetch_assoc()) $sessions[]=$r;
    $list=$mysqli->query('SELECT rp.id,rp.session_id,rp.class_id,rp.term,c.name AS class_name FROM result_periods rp JOIN classes c ON c.id=rp.class_id ORDER BY rp.session_id DESC,rp.term,c.name'); while($r=$list->fetch_assoc()) $periodOptions[]=$r;
    if(!$selectedSession && $periodId) foreach($periodOptions as $p) if((int)$p['id']===$periodId){$selectedSession=(int)$p['session_id'];$selectedTerm=(int)$p['term'];$selectedClass=(int)$p['class_id'];break;}
    if(!$selectedSession && $sessions) $selectedSession=(int)$sessions[0]['id'];
    foreach($periodOptions as $p) if((int)$p['session_id']===$selectedSession && (!$selectedTerm || (int)$p['term']===$selectedTerm) && (!$selectedClass || (int)$p['class_id']===$selectedClass)) { $classes[(int)$p['class_id']]=$p['class_name']; }
    if($selectedClass){
        $stmt=$mysqli->prepare("SELECT DISTINCT u.id,u.full_name FROM users u WHERE u.role='student' AND (u.class_id=? OR EXISTS (SELECT 1 FROM term_scores ts JOIN result_periods rp ON rp.id=ts.period_id WHERE ts.student_id=u.id AND rp.class_id=? AND (?=0 OR rp.session_id=?) AND (?=0 OR rp.term=?))) ORDER BY u.full_name");
        $stmt->bind_param('iiiiii',$selectedClass,$selectedClass,$selectedSession,$selectedSession,$selectedTerm,$selectedTerm);
        $stmt->execute();$rs=$stmt->get_result();while($r=$rs->fetch_assoc())$students[]=$r;$stmt->close();
    }
    if(isset($_GET['session_id']) || isset($_GET['term']) || isset($_GET['class_id'])) {
        foreach($periodOptions as $p) if((int)$p['session_id']===$selectedSession && (!$selectedTerm || (int)$p['term']===$selectedTerm) && (!$selectedClass || (int)$p['class_id']===$selectedClass)) { $periodId=(int)$p['id']; break; }
    }
    $stmt=$mysqli->prepare('SELECT rp.id,rp.session_id,rp.class_id,rp.term,rp.status,c.name AS class_name,s.name AS session_name,COALESCE(crs.ca_count,3) AS ca_count,COALESCE(crs.exam_count,1) AS exam_count
        FROM result_periods rp JOIN classes c ON c.id=rp.class_id JOIN academic_sessions s ON s.id=rp.session_id
        LEFT JOIN class_result_settings crs ON crs.class_id=rp.class_id AND crs.session_id=rp.session_id WHERE rp.id=?');
    $stmt->bind_param('i',$periodId);$stmt->execute();$period=$stmt->get_result()->fetch_assoc();$stmt->close();
    if(!$period) throw new RuntimeException('Result sheet not found.');
    foreach(['ca'=>(int)$period['ca_count'],'exam'=>(int)$period['exam_count']] as $type=>$count) for($i=1;$i<=$count;$i++) {
        $componentMaxima[$type][$i]=100.0;
        $componentLabels[$type][$i]=($type==='ca'?'CA ':'Exam ').$i;
    }
    $stmt=$mysqli->prepare('SELECT component_type,component_number,label,max_score FROM class_result_component_names WHERE class_id=? AND session_id=?');
    $stmt->bind_param('ii',$period['class_id'],$period['session_id']);$stmt->execute();$configResult=$stmt->get_result();
    while($item=$configResult->fetch_assoc()) {
        $componentMaxima[$item['component_type']][(int)$item['component_number']]=(float)$item['max_score'];
        $componentLabels[$item['component_type']][(int)$item['component_number']]=$item['label'];
    }
    $stmt->close();
    $stmt=$mysqli->prepare("SELECT ts.id AS term_score_id,ts.student_id,ts.subject_id,ts.release_status,u.full_name,subj.name AS subject_name,ctr.remark AS class_teacher_remark,tsi.component_type,tsi.component_number,tsi.score,
        COALESCE(cn.label,IF(tsi.component_type='ca',CONCAT('CA ',tsi.component_number),CONCAT('Exam ',tsi.component_number))) AS component_label,
        COALESCE(cn.max_score,100) AS component_maximum
        FROM term_scores ts JOIN users u ON u.id=ts.student_id JOIN subjects subj ON subj.id=ts.subject_id
        LEFT JOIN class_term_remarks ctr ON ctr.class_id=? AND ctr.session_id=? AND ctr.term=? AND ctr.student_id=ts.student_id
        LEFT JOIN term_score_items tsi ON tsi.term_score_id=ts.id
        LEFT JOIN class_result_component_names cn ON cn.class_id=? AND cn.session_id=? AND cn.component_type=tsi.component_type AND cn.component_number=tsi.component_number
        WHERE ts.period_id=? AND (?=0 OR ts.student_id=?) ORDER BY u.full_name,subj.name,tsi.component_type,tsi.component_number");
    $stmt->bind_param('iiiiiiii',$period['class_id'],$period['session_id'],$period['term'],$period['class_id'],$period['session_id'],$periodId,$selectedStudent,$selectedStudent);$stmt->execute();$res=$stmt->get_result();
    while($row=$res->fetch_assoc()) {
        $key=$row['term_score_id'];
        if(!isset($scores[$key])) {
            $scores[$key]=['id'=>(int)$row['term_score_id'],'student_id'=>(int)$row['student_id'],'student'=>$row['full_name'],'subject'=>$row['subject_name'],'class_teacher_remark'=>$row['class_teacher_remark']??'','ca'=>[],'exam'=>[],'total'=>0,'filled'=>0,'maximum'=>array_sum($componentMaxima['ca'])+array_sum($componentMaxima['exam']),'release_status'=>$row['release_status']];
            $releaseCounts[$row['release_status']]=(int)($releaseCounts[$row['release_status']]??0)+1;
        }
        if($row['component_type']) {
            $type=$row['component_type'];$number=(int)$row['component_number'];$value=$row['score']===null?null:(float)$row['score'];
            $scores[$key][$type][$number]=['label'=>$row['component_label'],'score'=>$value,'maximum'=>(float)$row['component_maximum']];
            if($value!==null){$scores[$key]['total']+=$value;$scores[$key]['filled']++;}
        }
    }
    $stmt->close();
    $requiredPerScore=(int)$period['ca_count']+(int)$period['exam_count'];
    $expectedStmt=$mysqli->prepare("SELECT (SELECT COUNT(*) FROM users WHERE role='student' AND class_id=?) * (SELECT COUNT(DISTINCT subject_id) FROM teacher_allocations WHERE class_id=?) AS expected_rows");
    $expectedStmt->bind_param('ii',$period['class_id'],$period['class_id']);$expectedStmt->execute();
    $expectedRows=(int)$expectedStmt->get_result()->fetch_assoc()['expected_rows'];$expectedStmt->close();
    if($selectedStudent) $expectedRows=$expectedRows?min(1,$expectedRows):0;
    $filledComponents=array_sum(array_column($scores,'filled'));
    $expectedComponents=$expectedRows*$requiredPerScore;
    $progressPercent=$expectedComponents?min(100,round($filledComponents/$expectedComponents*100)):0;
} catch(Throwable $e){$error=$e->getMessage();}
if(!$error && $selectedStudent && $period){$_GET['admin_preview']='1';$_GET['student_id']=(string)$selectedStudent;$_GET['period_id']=(string)$period['id'];include '../student/term_results.php';exit;}
include '../includes/header.php';
?>
<style>
.term-review{--review-ink:#1d2b34;--review-muted:#6c7a83;--review-line:#e3e9ec;--review-teal:#137c72;color:var(--review-ink)}
.term-review .review-heading{padding:1.5rem 1.6rem;background:#f5faf9;border:1px solid #dcebe8;border-radius:10px}
.term-review .review-kicker{font-size:.72rem;font-weight:700;color:var(--review-teal);text-transform:uppercase;letter-spacing:.08em}
.term-review h1{font-size:1.65rem;font-weight:700;margin:.35rem 0}
.term-review .review-meta{color:var(--review-muted);margin:0}
.term-review .review-status{border-radius:20px;padding:.45rem .8rem;font-weight:700;text-transform:capitalize}
.term-review .review-status.draft{background:#fff2d8;color:#805a12}
.term-review .review-status.submitted{background:#e5f2ff;color:#235c91}
.term-review .review-status.approved{background:#e4f4ee;color:#20654d}
.term-review .review-status.recalled{background:#edf0f2;color:#56636b}
.term-review .review-progress{background:#fff;border:1px solid var(--review-line);border-radius:10px;padding:1rem 1.2rem}
.term-review .progress{height:8px;background:#e8efee}
.term-review .progress-bar{background:var(--review-teal)}
.term-review .review-table{border:1px solid var(--review-line);border-radius:10px;overflow:hidden;background:#fff}
.term-review .review-table thead th{font-size:.76rem;text-transform:uppercase;color:#596972;background:#f4f7f8;border-bottom:1px solid var(--review-line);white-space:nowrap}
.term-review .review-table td{vertical-align:top;min-width:105px}
.term-review .score-list{font-size:.84rem;line-height:1.3;min-width:58px;width:68px;max-width:76px;padding:.4rem .2rem!important;text-align:center;white-space:nowrap;border-right:2px solid #d6dee8!important;background:#fbfcfe;color:#243b5a;font-variant-numeric:tabular-nums}
.term-review .review-table thead th.component-header{min-width:62px;width:70px;max-width:78px;padding:.5rem .25rem;white-space:normal;overflow-wrap:anywhere;font-size:.7rem}
.term-review .class-teacher-comment{min-width:220px;max-width:320px;white-space:normal;line-height:1.45;color:#35465c}
.term-review .review-table thead th.component-header{text-align:center;border-right:2px solid #d6dee8}
.term-review .review-table thead th small{font-size:.68rem;font-weight:500;text-transform:none}
.term-review .release-action{min-width:118px}
.term-review .release-badge{display:inline-block;min-width:94px;text-align:center;border-radius:20px;padding:.35rem .65rem;font-size:.78rem;font-weight:700}
.term-review .release-badge.approved{background:#e4f4ee;color:#20654d}
.term-review .release-badge.submitted{background:#e5f2ff;color:#235c91}
.term-review .release-badge.draft{background:#fff2d8;color:#805a12}
.term-review .release-badge.recalled{background:#edf0f2;color:#56636b}
.term-review .student-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:.65rem}
.term-review .student-list-link{display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.8rem 1rem;border:1px solid var(--review-line);border-radius:9px;background:#fff;color:var(--review-ink);text-decoration:none;transition:border-color .15s,background .15s,transform .15s}
.term-review .student-list-link:hover,.term-review .student-list-link:focus-visible{border-color:var(--review-teal);background:#f5faf9;color:var(--review-teal);transform:translateY(-1px)}
.term-review .student-list-link .student-list-name{font-weight:650}
@media(max-width:767px){.term-review .review-heading{padding:1rem}.term-review h1{font-size:1.35rem}.term-review .review-actions{position:static}}
</style>
<main class="container-fluid py-4 term-review">
    <form method="get" class="review-progress mb-3" aria-label="Choose results">
        <div class="row g-3 align-items-end">
            <div class="col-sm-6 col-lg-4"><label class="form-label" for="filter-session">Session</label><select class="form-select" id="filter-session" name="session_id" onchange="this.form.submit()"><option value="">Select session</option><?php foreach($sessions as $s):?><option value="<?php echo (int)$s['id'];?>" <?php echo (int)$s['id']===$selectedSession?'selected':'';?>><?php echo htmlspecialchars($s['name']);?></option><?php endforeach;?></select></div>
            <div class="col-sm-6 col-lg-4"><label class="form-label" for="filter-term">Term</label><select class="form-select" id="filter-term" name="term" onchange="this.form.submit()"><option value="">Select term</option><?php foreach([1,2,3] as $t):$hasTerm=false;foreach($periodOptions as $p)if((int)$p['session_id']===$selectedSession&&(int)$p['term']===$t)$hasTerm=true;if($hasTerm):?><option value="<?php echo $t;?>" <?php echo $t===$selectedTerm?'selected':'';?>><?php echo htmlspecialchars(termLabel($t));?></option><?php endif;endforeach;?></select></div>
            <div class="col-sm-6 col-lg-4"><label class="form-label" for="filter-class">Class</label><select class="form-select" id="filter-class" name="class_id" onchange="this.form.submit()"><option value="">Select class</option><?php foreach($classes as $id=>$name):?><option value="<?php echo $id;?>" <?php echo (int)$id===$selectedClass?'selected':'';?>><?php echo htmlspecialchars($name);?></option><?php endforeach;?></select></div>
        </div>
    </form>
    <header class="review-heading d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
        <div><div class="review-kicker">Academic results / Review</div><h1><?php echo $period?htmlspecialchars($period['class_name'].' · '.termLabel((int)$period['term'])):'Review term result';?></h1><p class="review-meta"><?php echo $period?htmlspecialchars($period['session_name'].' session · '.count($scores).' student-subject rows'):'';?></p></div>
        <div class="d-flex align-items-center gap-2"><a class="btn btn-outline-secondary" href="term_results.php<?php echo $period?'?session_id='.(int)$period['session_id']:'';?>"><i class="fas fa-arrow-left me-1"></i> Results overview</a><?php if($period):?><span class="review-status submitted">Individual release</span><?php endif;?></div>
    </header>
    <?php if($message):?><div class="alert alert-info"><?php echo htmlspecialchars($message);?></div><?php endif;?>
    <?php if($period && !$selectedStudent):?><section class="review-progress mb-3" aria-label="Students in this class"><div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3"><div><strong>Students</strong><div class="small text-muted">Select a name to open the student's original report card.</div></div><span class="badge text-bg-light"><?php echo count($students);?> students</span></div><?php if(!$students):?><div class="text-muted">No students are assigned to this class.</div><?php else:?><div class="student-list"><?php foreach($students as $student):?><a class="student-list-link" href="term_results_view.php?period_id=<?php echo (int)$period['id'];?>&amp;student_id=<?php echo (int)$student['id'];?>"><span class="student-list-name"><?php echo htmlspecialchars($student['full_name']);?></span><span class="small fw-semibold">View report <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i></span></a><?php endforeach;?></div><?php endif;?></section><?php endif;?>
    <?php if($error):?><div class="alert alert-warning"><?php echo htmlspecialchars($error);?></div><?php else:?>
        <section class="review-progress mb-3" aria-label="Score completion">
            <div class="d-flex justify-content-between align-items-center gap-3 mb-2"><div><strong>Score completion</strong><div class="small text-muted">A result can be released when all configured components for that student and subject are entered.</div></div><strong><?php echo number_format($filledComponents); ?> / <?php echo number_format($expectedComponents); ?></strong></div>
            <div class="progress" role="progressbar" aria-valuenow="<?php echo $progressPercent;?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:<?php echo $progressPercent;?>%"></div></div>
            <div class="small text-muted mt-2"><?php echo (int)$releaseCounts['approved'];?> released · <?php echo (int)$releaseCounts['submitted'];?> awaiting release · <?php echo (int)$releaseCounts['draft'];?> draft · <?php echo (int)$releaseCounts['recalled'];?> recalled</div>
        </section>
        <?php if($period && !$selectedStudent && ((int)$releaseCounts['submitted']+(int)$releaseCounts['draft'])>0):?><form method="post" action="term_results.php?session_id=<?php echo (int)$period['session_id'];?>" class="d-flex justify-content-end mb-3" data-confirm="Release all complete draft and submitted results for this class and term? Incomplete results will stay pending."><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken());?>"><input type="hidden" name="action" value="bulk_release"><input type="hidden" name="period_id" value="<?php echo (int)$period['id'];?>"><input type="hidden" name="return_to" value="review"><input type="hidden" name="student_id" value="0"><button class="btn btn-success"><i class="fas fa-check-double me-1"></i> Release all complete results</button></form><?php endif;?>
        <?php if(!$scores):?><div class="alert alert-info">No scores have been entered yet.</div><?php else:?>
            <section class="review-table"><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><?php if(!$selectedStudent):?><th>Student</th><?php endif;?><th>Subject</th><th>Class teacher comment</th><?php foreach(['ca'=>(int)$period['ca_count'],'exam'=>(int)$period['exam_count']] as $componentType=>$componentCount):for($componentNumber=1;$componentNumber<=$componentCount;$componentNumber++):?><th class="component-header"><?php echo htmlspecialchars($componentLabels[$componentType][$componentNumber]);?><small class="d-block text-muted">Max <?php echo htmlspecialchars((string)$componentMaxima[$componentType][$componentNumber]);?></small></th><?php endfor;endforeach;?><th>Entered</th><th>Total</th><th>Percent</th><th>Release</th><th>Action</th></tr></thead><tbody>
            <?php foreach($scores as $score):$maximum=$score['maximum'];$percent=$maximum?($score['total']/$maximum*100):0;$isComplete=(int)$score['filled']===$requiredPerScore;$releaseStatus=$score['release_status'];?><tr><?php if(!$selectedStudent):?><td class="fw-semibold"><?php echo htmlspecialchars($score['student']);?></td><?php endif;?><td><?php echo htmlspecialchars($score['subject']);?></td><td class="class-teacher-comment"><?php echo $score['class_teacher_remark']!==''?nl2br(htmlspecialchars($score['class_teacher_remark'])):'<span class="text-muted">No comment entered</span>';?></td><?php foreach(['ca'=>(int)$period['ca_count'],'exam'=>(int)$period['exam_count']] as $componentType=>$componentCount):for($componentNumber=1;$componentNumber<=$componentCount;$componentNumber++):$component=$score[$componentType][$componentNumber]??null;?><td class="score-list"><?php echo !$component||$component['score']===null?'—':rtrim(rtrim(number_format($component['score'],2,'.',''),'0'),'.');?></td><?php endfor;endforeach;?><td><?php echo (int)$score['filled'];?> / <?php echo $requiredPerScore;?></td><td class="fw-semibold"><?php echo number_format($score['total'],2);?></td><td><?php echo number_format($percent,1);?>%</td><td><span class="release-badge <?php echo htmlspecialchars($releaseStatus);?>"><?php echo htmlspecialchars($releaseStatus==='approved'?'Released':($releaseStatus==='submitted'?'Awaiting release':ucfirst($releaseStatus)));?></span></td><td class="text-nowrap">
                <?php if($isComplete&&$releaseStatus!=='approved'):?><form method="post" action="term_results.php?session_id=<?php echo (int)$period['session_id'];?>"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken());?>"><input type="hidden" name="action" value="score_status"><input type="hidden" name="period_id" value="<?php echo (int)$period['id'];?>"><input type="hidden" name="score_id" value="<?php echo $score['id'];?>"><input type="hidden" name="student_id" value="<?php echo $selectedStudent;?>"><input type="hidden" name="next_status" value="approved"><input type="hidden" name="return_to" value="review"><button class="btn btn-sm btn-success release-action mb-1"><i class="fas fa-check me-1"></i> Release</button></form><?php endif;?><?php if(in_array($releaseStatus,['approved','submitted'],true)):?><form method="post" action="term_results.php?session_id=<?php echo (int)$period['session_id'];?>" data-confirm="Recall this result for this student only?"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken());?>"><input type="hidden" name="action" value="score_status"><input type="hidden" name="period_id" value="<?php echo (int)$period['id'];?>"><input type="hidden" name="score_id" value="<?php echo $score['id'];?>"><input type="hidden" name="student_id" value="<?php echo $selectedStudent;?>"><input type="hidden" name="next_status" value="recalled"><input type="hidden" name="return_to" value="review"><button class="btn btn-sm btn-outline-danger release-action"><i class="fas fa-undo me-1"></i> Recall to teacher</button></form><?php elseif(!$isComplete):?><button class="btn btn-sm btn-outline-secondary release-action" disabled title="Complete every configured score first">Incomplete</button><?php endif;?>
                </td></tr><?php endforeach;?>
            </tbody></table></div></section>
        <?php endif;?>
        <?php if($period):?><p class="small text-muted mt-3 mb-0">Release and recall actions apply only to the student-subject row they appear beside.</p><?php endif;?>
    <?php endif;?>
</main>
<?php if(!$error && $selectedStudent && $period): ?>
<style>
.student-report-dialog{width:min(1100px,96vw);max-width:96vw;max-height:94vh;padding:0;border:0;border-radius:16px;background:#fff;box-shadow:0 20px 70px #102a4355}
.student-report-dialog::backdrop{background:rgba(15,30,48,.58)}
.student-report-dialog .report-dialog-header,.student-report-dialog .report-dialog-footer{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.8rem 1rem;background:#fff}
.student-report-dialog .report-dialog-header{border-bottom:1px solid #dce5ee}.student-report-dialog .report-dialog-footer{justify-content:flex-end;border-top:1px solid #dce5ee}
.student-report-dialog iframe{display:block;width:100%;height:72vh;border:0;background:#fff}
</style>
<dialog class="student-report-dialog" id="studentReportDialog" aria-labelledby="studentReportTitle">
    <div class="report-dialog-header"><h2 class="h5 mb-0" id="studentReportTitle">Student report card</h2><button type="button" class="btn-close" aria-label="Close report card" onclick="this.closest('dialog').close()"></button></div>
    <iframe title="Student report card" src="../student/term_results.php?admin_preview=1&amp;report_embed=1&amp;student_id=<?php echo $selectedStudent;?>&amp;period_id=<?php echo (int)$period['id'];?>"></iframe>
    <div class="report-dialog-footer"><button type="button" class="btn btn-outline-secondary" onclick="this.closest('dialog').close()">Close report card</button></div>
</dialog>
<script>document.addEventListener('DOMContentLoaded',function(){var dialog=document.getElementById('studentReportDialog');if(dialog){document.body.appendChild(dialog);dialog.showModal();}});</script>
<?php endif; ?>
<?php include '../includes/footer.php'; ?>
