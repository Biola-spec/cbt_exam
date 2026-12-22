<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
require_once '../includes/early_years.php';require_once '../includes/early_years_release.php';
require_once '../includes/family_access.php';
require_once '../includes/term_result_sheet.php';
if (empty($_SESSION['early_years_family_id'])) { header('Location: ../login.php?tab=parent'); exit; }
$db = getDBConnection(); $familyId = (int)$_SESSION['early_years_family_id'];
if (!$db || !familyAccessEnsureSchema($db)) { http_response_code(503); exit('Family results are temporarily unavailable. Please contact the school administrator.'); }
$stmt = $db->prepare("SELECT l.student_type,l.student_id,
    CASE WHEN l.student_type='early_years' THEN ey.full_name ELSE u.full_name END full_name,
    CASE WHEN l.student_type='early_years' THEN ey.passport_path ELSE NULL END passport_path,
    CASE WHEN l.student_type='early_years' THEN eyc.name ELSE c.name END class_name
    FROM family_student_links l
    LEFT JOIN early_years_students ey ON l.student_type='early_years' AND ey.id=l.student_id
    LEFT JOIN early_years_classes eyc ON eyc.id=ey.class_id
    LEFT JOIN users u ON l.student_type='student' AND u.id=l.student_id AND u.role='student'
    LEFT JOIN classes c ON c.id=u.class_id
    WHERE l.family_id=? AND ((l.student_type='early_years' AND ey.id IS NOT NULL) OR (l.student_type='student' AND u.id IS NOT NULL))
    ORDER BY full_name");
$stmt->bind_param('i',$familyId); $stmt->execute(); $children=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
$earlyChildren=array_values(array_filter($children,static fn($child)=>$child['student_type']==='early_years'));
$schoolChildren=array_values(array_filter($children,static fn($child)=>$child['student_type']==='student'));
$schoolStudentId=(int)($_GET['student_id']??($schoolChildren[0]['student_id']??0));
$earlyStudentId=(int)($_GET['ey_student_id']??($earlyChildren[0]['student_id']??0));
$activeSection=($_GET['section']??'')==='school'?'school':'early_years';
$sessions=termResultsSessionRows($db);
$schoolStudent=null;foreach($schoolChildren as $child)if((int)$child['student_id']===$schoolStudentId){$schoolStudent=$child;break;}
$earlyStudent=null;foreach($earlyChildren as $child)if((int)$child['student_id']===$earlyStudentId){$earlyStudent=$child;break;}
$error='';
$schoolPeriods=$schoolStudent?termResultPeriods($db,$schoolStudentId):[];
$schoolSessions=[];
foreach($sessions as $session){$schoolSessions[(int)$session['id']]=$session['name'];}
$schoolSessionId=(int)($_GET['school_session_id']??0);
$schoolTerm=(int)($_GET['school_term']??0);
$schoolPeriod=null;
foreach($schoolPeriods as $period){if((int)$period['session_id']===$schoolSessionId&&(int)$period['term']===$schoolTerm){$schoolPeriod=$period;break;}}
$sessionId=(int)($_GET['session_id']??0);
if(!$sessionId)foreach($sessions as $session)if((int)$session['is_current']){$sessionId=(int)$session['id'];break;}
if(!$sessionId&&$sessions)$sessionId=(int)$sessions[0]['id'];
$term=max(1,min(3,(int)($_GET['term']??1)));$type=($_GET['report_type']??'half_term')==='end_term'?'end_term':'half_term';
$earlyReport=$earlyStudent&&$sessionId?earlyYearsReport($db,$earlyStudentId,$sessionId,$term,$type):null;
$endTermNotices=[];
foreach($schoolChildren as $child){
    try{$releasedPeriods=termResultPeriods($db,(int)$child['student_id']);$latestPeriod=$releasedPeriods[0]??null;if($latestPeriod){$endTermNotices[]=['key'=>'school:'.(int)$child['student_id'].':'.(int)$latestPeriod['id'],'name'=>$child['full_name'],'section'=>'Primary & Secondary','period'=>termLabel((int)$latestPeriod['term']).' · '.$latestPeriod['session_name'],'url'=>'../student/term_results.php?student_id='.(int)$child['student_id'].'&period_id='.(int)$latestPeriod['id']];}}catch(Throwable $e){}
}
if($earlyChildren){$releasedEarly=$db->prepare("SELECT r.session_id,r.term,ac.name session_name FROM early_years_reports r LEFT JOIN academic_sessions ac ON ac.id=r.session_id WHERE r.student_id=? AND r.report_type='end_term' AND r.release_status='approved' ORDER BY r.released_at DESC,r.id DESC LIMIT 1");foreach($earlyChildren as $child){$earlyChildId=(int)$child['student_id'];$releasedEarly->bind_param('i',$earlyChildId);$releasedEarly->execute();$releasedRow=$releasedEarly->get_result()->fetch_assoc();if($releasedRow){$endTermNotices[]=['key'=>'early_years:'.$earlyChildId.':'.(int)$releasedRow['session_id'].':'.(int)$releasedRow['term'],'name'=>$child['full_name'],'section'=>'Early Years','period'=>termLabel((int)$releasedRow['term']).' · '.($releasedRow['session_name']??''),'url'=>'report.php?student_id='.$earlyChildId.'&session_id='.(int)$releasedRow['session_id'].'&term='.(int)$releasedRow['term'].'&report_type=end_term'];}}$releasedEarly->close();}
$endTermNoticeKey=implode('|',array_column($endTermNotices,'key'));
$body_class='parent-portal';
$hasSectionParameter = array_key_exists('section', $_GET);
include '../includes/header.php';
?>
<style>
.parent-section-tabs{gap:.5rem;padding:.55rem;margin-bottom:1.25rem;border:1px solid #e3eaf4;border-radius:17px;background:linear-gradient(130deg,#f8fbff,#edf4ff);box-shadow:0 8px 24px rgba(30,60,100,.07)}
.parent-section-tabs .nav-link{display:flex;align-items:center;justify-content:center;gap:.6rem;padding:.8rem 1rem;border:0;border-radius:12px;color:#52647d;font-weight:700}.parent-section-tabs .nav-link i{color:#3470ca}
.parent-section-tabs .nav-link.active{color:#fff;background:linear-gradient(120deg,#2463c5,#4b86e8);box-shadow:0 7px 18px rgba(36,99,197,.2)}.parent-section-tabs .nav-link.active i{color:#fff}
.parent-section-panel{padding-top:.3rem}.parent-section-card{border:1px solid #e5ebf4;border-radius:16px;box-shadow:0 7px 22px rgba(33,52,80,.05)}
.parent-term-results-card{position:relative;overflow:hidden;border:1px solid #9cc4ff;border-radius:18px;background:linear-gradient(120deg,#f0f7ff,#fff 58%,#e9f2ff);box-shadow:0 12px 30px rgba(39,103,191,.13)}
.parent-term-results-card:before{position:absolute;top:-42px;right:-28px;width:150px;height:150px;border-radius:50%;background:rgba(63,132,226,.1);content:""}
.parent-term-results-card .card-body{position:relative;display:flex;align-items:center;gap:1rem;padding:1.2rem 1.35rem}
.parent-term-results-icon{display:grid;flex:0 0 52px;width:52px;height:52px;place-items:center;border-radius:15px;background:#dcecff;color:#2464bd;font-size:1.35rem}
.parent-term-results-copy{flex:1;min-width:0}.parent-term-results-kicker{display:flex;align-items:center;gap:.45rem;color:#2361ad;font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.parent-term-results-title{margin:.16rem 0 .2rem;color:#18385f;font-size:1.15rem;font-weight:800}.parent-term-results-copy p{margin:0;color:#62738a;font-size:.9rem}
.parent-term-results-button{position:relative;white-space:nowrap;padding:.65rem .95rem;border:0;background:#2568c4;color:#fff;font-weight:700;box-shadow:0 5px 13px rgba(37,104,196,.2)}.parent-term-results-button:hover{background:#1b549f;color:#fff}
.latest-results-modal{--release-ink:#142943;--release-muted:#64748b;font-family:"Segoe UI Variable","Aptos","Segoe UI",system-ui,sans-serif;letter-spacing:-.012em}
.latest-results-modal .modal-dialog{max-width:620px}
.latest-results-modal .modal-content{overflow:hidden;border:1px solid rgba(210,223,239,.8);border-radius:25px;background:#fff;box-shadow:0 28px 90px rgba(16,39,75,.3)}
.latest-results-modal .modal-header{position:relative;display:block;padding:2rem 2rem 1.65rem 6.4rem;border:0;background:radial-gradient(circle at 90% 10%,rgba(255,255,255,.25),transparent 30%),linear-gradient(130deg,#123d77,#246bc0 60%,#50a4df);color:#fff}
.latest-results-modal .release-hero-icon{position:absolute;top:2rem;left:2rem;display:grid;width:3.25rem;height:3.25rem;place-items:center;border:1px solid rgba(255,255,255,.32);border-radius:18px;background:rgba(255,255,255,.16);font-size:1.35rem}
.latest-results-modal .modal-header:after{position:absolute;right:82px;bottom:-38px;width:120px;height:120px;border:1px solid rgba(255,255,255,.18);border-radius:50%;content:""}
.latest-results-modal .modal-header .btn-close{position:absolute;top:1.15rem;right:1.15rem;filter:brightness(0) invert(1);opacity:.85}
.latest-results-modal .release-kicker{display:inline-flex;align-items:center;gap:.45rem;margin-bottom:.65rem;padding:.35rem .65rem;border:1px solid rgba(255,255,255,.3);border-radius:999px;background:rgba(255,255,255,.13);font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.latest-results-modal .modal-title{color:#fff;font-family:"Segoe UI Variable Display","Aptos Display","Segoe UI",system-ui,sans-serif;font-size:clamp(1.5rem,4vw,2rem);font-weight:760;letter-spacing:-.045em;line-height:1.12}.latest-results-modal .modal-header p{position:relative;z-index:1;max-width:440px;margin:.55rem 0 0;color:rgba(255,255,255,.9);font-size:.97rem;line-height:1.5}
.latest-results-modal .modal-body{padding:1.25rem;background:linear-gradient(180deg,#f3f7fc,#fff)}.latest-results-modal .release-result{display:flex;align-items:center;gap:.9rem;margin-bottom:.75rem;padding:1rem;border:1px solid #e1e9f3;border-radius:17px;background:#fff;box-shadow:0 7px 20px rgba(29,55,89,.07)}
.latest-results-modal .release-result:last-child{margin-bottom:0}.latest-results-modal .release-avatar{display:grid;flex:0 0 46px;width:46px;height:46px;place-items:center;border-radius:14px;background:#e8f2ff;color:#2464bd;font-size:1.15rem}
.latest-results-modal .release-copy{flex:1;min-width:0}.latest-results-modal .release-child{display:block;color:var(--release-ink);font-size:1.02rem;font-weight:720;letter-spacing:-.025em}.latest-results-modal .release-section{display:inline-block;margin:.25rem 0;padding:.19rem .55rem;border-radius:999px;background:#eff4fa;color:#63748a;font-size:.69rem;font-weight:700;letter-spacing:.015em}
.latest-results-modal .release-period{display:block;color:var(--release-muted);font-size:.88rem;font-weight:550}.latest-results-modal .release-link{flex:0 0 auto;border:0;border-radius:11px;background:linear-gradient(135deg,#2468bd,#368de0);color:#fff;font-weight:700;letter-spacing:-.01em;box-shadow:0 5px 12px rgba(34,104,197,.2);transition:transform .18s ease,box-shadow .18s ease}.latest-results-modal .release-link:hover{transform:translateY(-1px);background:linear-gradient(135deg,#1d579f,#2879c8);color:#fff;box-shadow:0 8px 18px rgba(34,104,197,.25)}
.latest-results-modal .modal-footer{justify-content:center;padding:.85rem 1.25rem 1.1rem;border:0;background:#f5f8fc}.latest-results-modal .dismiss-link{border:0;color:#6d7d90;font-weight:700}
@media(max-width:575px){.latest-results-modal .modal-dialog{margin:.75rem}.latest-results-modal .modal-header{padding:1.45rem 1.1rem 1.25rem 4.7rem}.latest-results-modal .release-hero-icon{top:1.45rem;left:1.1rem;width:2.8rem;height:2.8rem;border-radius:15px}.latest-results-modal .modal-body{padding:.8rem}.latest-results-modal .release-result{gap:.65rem;padding:.75rem}.latest-results-modal .release-avatar{flex-basis:40px;width:40px;height:40px}.latest-results-modal .release-link{padding:.45rem .6rem;font-size:.8rem}}
@media(max-width:575px){.parent-section-tabs .nav-link{flex-direction:column;gap:.25rem;padding:.65rem .3rem;font-size:.82rem}}
@media(max-width:575px){.parent-term-results-card .card-body{align-items:flex-start;flex-wrap:wrap;padding:1rem}.parent-term-results-icon{width:44px;height:44px;flex-basis:44px}.parent-term-results-copy{flex-basis:calc(100% - 60px)}.parent-term-results-button{width:100%;justify-content:center}}
</style>
<main class="container py-4">
<div class="d-flex justify-content-between align-items-center mb-4"><div><div class="small text-uppercase text-primary fw-bold">Family access</div><h1 class="h3">Family results dashboard</h1><p class="text-muted mb-0">Welcome, <?=htmlspecialchars($_SESSION['early_years_family_label']??'Family')?>.</p></div><a class="btn btn-outline-secondary" href="parent_logout.php">Sign out</a></div>
<ul class="nav nav-pills nav-fill parent-section-tabs" role="tablist" aria-label="Student sections">
<li class="nav-item"><button class="nav-link <?=$activeSection==='early_years'?'active':''?>" id="early-years-tab" data-bs-toggle="tab" data-bs-target="#early-years-panel" type="button" role="tab"><i class="fas fa-child"></i> Early Years <span class="badge rounded-pill bg-light text-primary"><?=count($earlyChildren)?></span></button></li>
<li class="nav-item"><button class="nav-link <?=$activeSection==='school'?'active':''?>" id="school-sections-tab" data-bs-toggle="tab" data-bs-target="#school-sections-panel" type="button" role="tab"><i class="fas fa-user-graduate"></i> Primary &amp; Secondary Section <span class="badge rounded-pill bg-light text-primary"><?=count($schoolChildren)?></span></button></li>
</ul>
<div class="tab-content">
<section class="tab-pane fade <?=$activeSection==='early_years'?'show active':''?> parent-section-panel" id="early-years-panel" role="tabpanel" aria-labelledby="early-years-tab">
<?php if(!$earlyChildren):?><div class="card card-body parent-section-card text-muted">No Early Years pupils are linked to this family code.</div><?php else:?>
<div class="row g-3 mb-4"><?php foreach($earlyChildren as $child):?><div class="col-md-6 col-xl-4"><article class="card h-100 parent-section-card"><div class="card-body d-flex align-items-center gap-3"><div class="rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center" style="width:48px;height:48px"><i class="fas fa-child"></i></div><div class="flex-grow-1"><h2 class="h6 mb-1"><?=htmlspecialchars($child['full_name'])?></h2><div class="small text-muted"><?=htmlspecialchars($child['class_name']?:'Class not assigned')?></div></div></div><div class="card-footer bg-white border-0 pt-0"><a class="btn btn-outline-primary btn-sm" href="parent_portal.php?section=early_years&amp;ey_student_id=<?=(int)$child['student_id']?>#early-years-panel">View result</a></div></article></div><?php endforeach;?></div>
<form class="card card-body parent-section-card mb-4"><input type="hidden" name="section" value="early_years"><div class="row g-3 align-items-end"><div class="col-md-4"><label class="form-label">Early Years pupil</label><select class="form-select" name="ey_student_id"><?php foreach($earlyChildren as $child):?><option value="<?=$child['student_id']?>" <?=$earlyStudentId===(int)$child['student_id']?'selected':''?>><?=htmlspecialchars($child['full_name'].' · '.($child['class_name']?:'Class not assigned'))?></option><?php endforeach;?></select></div><div class="col-md-3"><label class="form-label">Session</label><select class="form-select" name="session_id"><?php foreach($sessions as $session):?><option value="<?=$session['id']?>" <?=$sessionId===(int)$session['id']?'selected':''?>><?=htmlspecialchars($session['name'])?></option><?php endforeach;?></select></div><div class="col-md-2"><label class="form-label">Term</label><select class="form-select" name="term"><?php for($i=1;$i<=3;$i++):?><option value="<?=$i?>" <?=$term===$i?'selected':''?>><?=htmlspecialchars(termLabel($i))?></option><?php endfor;?></select></div><div class="col-md-2"><label class="form-label">Report</label><select class="form-select" name="report_type"><option value="half_term" <?=$type==='half_term'?'selected':''?>>Half term</option><option value="end_term" <?=$type==='end_term'?'selected':''?>>End of term</option></select></div><div class="col-md-1"><button class="btn btn-primary w-100">View</button></div></div></form>
<?php if($earlyReport&&$earlyReport['report_data']&&($earlyReport['release_status']??'')==='approved'):?><div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2"><span><?=htmlspecialchars($earlyReport['full_name'])?> · <?=htmlspecialchars($earlyReport['session_name']??'')?> · <?=htmlspecialchars(termLabel($term))?> · <?=$type==='half_term'?'Half term':'End of term'?></span><a class="btn btn-success parent-report-link" data-report-title="<?=htmlspecialchars($earlyReport['full_name'].' · '.($earlyReport['session_name']??'').' · '.termLabel($term),ENT_QUOTES)?>" href="report.php?student_id=<?=$earlyStudentId?>&amp;session_id=<?=$sessionId?>&amp;term=<?=$term?>&amp;report_type=<?=htmlspecialchars($type)?>">Open / print report</a></div><?php else:?><div class="alert alert-secondary">Result not released yet.</div><?php endif;?>
<?php endif;?></section>
<section class="tab-pane fade <?=$activeSection==='school'?'show active':''?> parent-section-panel" id="school-sections-panel" role="tabpanel" aria-labelledby="school-sections-tab">
<?php if(!$schoolChildren):?><div class="card card-body parent-section-card text-muted">No Primary &amp; Secondary students are linked to this family code.</div><?php else:?>
<div class="row g-3 mb-4"><?php foreach($schoolChildren as $child):?><div class="col-md-6 col-xl-4"><article class="card h-100 parent-section-card"><div class="card-body d-flex align-items-center gap-3"><div class="rounded-circle bg-primary-subtle text-primary d-flex align-items-center justify-content-center" style="width:48px;height:48px"><i class="fas fa-user-graduate"></i></div><div class="flex-grow-1"><h2 class="h6 mb-1"><?=htmlspecialchars($child['full_name'])?></h2><div class="small text-muted"><?=htmlspecialchars($child['class_name']?:'Class not assigned')?></div></div></div><div class="card-footer bg-white border-0 pt-0"><a class="btn btn-outline-primary btn-sm" href="parent_portal.php?section=school&amp;student_id=<?=(int)$child['student_id']?>#school-sections-panel">View result</a></div></article></div><?php endforeach;?></div>
<form class="card card-body parent-section-card mb-4"><input type="hidden" name="section" value="school"><div class="row g-3 align-items-end"><div class="col-md-4"><label class="form-label" for="school_student_id">Child</label><select class="form-select" id="school_student_id" name="student_id"><?php foreach($schoolChildren as $child):?><option value="<?=$child['student_id']?>" <?=$schoolStudentId===(int)$child['student_id']?'selected':''?>><?=htmlspecialchars($child['full_name'].' · '.($child['class_name']?:'Class not assigned'))?></option><?php endforeach;?></select></div><div class="col-md-3"><label class="form-label" for="school_session_id">Academic session</label><select class="form-select" id="school_session_id" name="school_session_id"><option value="0">Select session</option><?php foreach($schoolSessions as $id=>$name):?><option value="<?=$id?>" <?=$schoolSessionId===$id?'selected':''?>><?=htmlspecialchars($name)?></option><?php endforeach;?></select></div><div class="col-md-3"><label class="form-label" for="school_term">Term</label><select class="form-select" id="school_term" name="school_term"><option value="0">Select term</option><?php for($i=1;$i<=3;$i++):?><option value="<?=$i?>" <?=$schoolTerm===$i?'selected':''?>><?=htmlspecialchars(termLabel($i))?></option><?php endfor;?></select></div><div class="col-md-2"><button class="btn btn-primary w-100">Find result</button></div></div></form>
<?php if($schoolPeriod):?><div class="alert alert-success d-flex justify-content-between align-items-center flex-wrap gap-2"><span><strong><?=htmlspecialchars($schoolStudent['full_name'])?></strong> · <?=htmlspecialchars($schoolPeriod['session_name'])?> · <?=htmlspecialchars(termLabel((int)$schoolPeriod['term']))?> · <?=(int)$schoolPeriod['subject_count']?> released subjects</span><a class="btn btn-success parent-report-link" data-report-title="<?=htmlspecialchars($schoolStudent['full_name'].' · '.$schoolPeriod['session_name'].' · '.termLabel((int)$schoolPeriod['term']),ENT_QUOTES)?>" href="../student/term_results.php?student_id=<?=$schoolStudentId?>&amp;period_id=<?=(int)$schoolPeriod['id']?>">Open / print report</a></div><?php elseif($schoolSessionId&&$schoolTerm):?><div class="alert alert-secondary">No approved end-of-term result is available for that session and term yet.</div><?php else:?><div class="alert alert-info">Choose a session and term to find an approved end-of-term result.</div><?php endif;?>
<?php if($error):?><div class="alert alert-warning"><?=htmlspecialchars($error)?></div><?php endif;?>
<?php endif;?></section>
</div>
</main>
<?php if($endTermNotices): ?>
<div class="modal fade latest-results-modal no-print" id="parent-end-term-notice" tabindex="-1" aria-labelledby="latest-results-title" aria-hidden="true" data-notice-key="<?=htmlspecialchars($endTermNoticeKey,ENT_QUOTES)?>">
<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button><span class="release-hero-icon" aria-hidden="true"><i class="fas fa-award"></i></span><span class="release-kicker"><i class="fas fa-sparkles"></i> Latest approved release</span><h2 class="modal-title" id="latest-results-title">Your child’s result is ready</h2><p>The school has released the latest end-of-term result. Choose a report below to view or print it.</p></div><div class="modal-body" aria-live="polite"><?php foreach($endTermNotices as $notice): ?><article class="release-result"><span class="release-avatar" aria-hidden="true"><i class="fas <?=$notice['section']==='Early Years'?'fa-child':'fa-user-graduate'?>"></i></span><div class="release-copy"><strong class="release-child"><?=htmlspecialchars($notice['name'])?></strong><span class="release-section"><?=htmlspecialchars($notice['section'])?></span><span class="release-period"><?=htmlspecialchars($notice['period'])?> result is out</span></div><a class="btn release-link parent-report-link" data-report-title="<?=htmlspecialchars($notice['name'].' · '.$notice['period'],ENT_QUOTES)?>" href="<?=htmlspecialchars($notice['url'],ENT_QUOTES)?>">View result <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i></a></article><?php endforeach; ?></div><div class="modal-footer"><button type="button" class="btn dismiss-link" data-bs-dismiss="modal">Maybe later</button></div></div></div></div>
<script>
document.addEventListener('DOMContentLoaded',()=>{const root=document.getElementById('parent-end-term-notice');if(!root||!window.bootstrap?.Modal)return;bootstrap.Modal.getOrCreateInstance(root).show();});
</script>
<?php endif; ?>
<script>
document.querySelectorAll('#school-sections-panel form,#early-years-panel form').forEach(form=>form.addEventListener('submit',()=>{sessionStorage.setItem('familyResultsTab',form.closest('#school-sections-panel')?'school-sections-tab':'early-years-tab');}));
document.querySelectorAll('#school-sections-tab,#early-years-tab').forEach(tab=>tab.addEventListener('shown.bs.tab',()=>sessionStorage.setItem('familyResultsTab',tab.id)));
const savedFamilyTab=sessionStorage.getItem('familyResultsTab');if(!<?=json_encode($hasSectionParameter)?>&&savedFamilyTab==='school-sections-tab')bootstrap.Tab.getOrCreateInstance(document.getElementById(savedFamilyTab)).show();
</script>
<?php include '../includes/footer.php'; ?>
