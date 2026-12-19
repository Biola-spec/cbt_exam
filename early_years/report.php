<?php
require_once '../config/database.php';require_once '../config/session.php';require_once '../includes/term_results.php';require_once '../includes/early_years.php';require_once '../includes/early_years_release.php';require_once '../includes/family_access.php';
if(empty($_SESSION['early_years_family_id'])){header('Location: parent_login.php');exit;}$db=getDBConnection();if(!$db||!familyAccessEnsureSchema($db)){http_response_code(503);exit('Family report is temporarily unavailable. Please contact the school administrator.');}$familyId=(int)$_SESSION['early_years_family_id'];$studentId=(int)($_GET['student_id']??0);$sessionId=(int)($_GET['session_id']??0);$term=(int)($_GET['term']??1);$type=($_GET['report_type']??'half_term')==='end_term'?'end_term':'half_term';$s=$db->prepare("SELECT 1 FROM family_student_links WHERE family_id=? AND student_type='early_years' AND student_id=?");$s->bind_param('ii',$familyId,$studentId);$s->execute();$allowed=(bool)$s->get_result()->fetch_row();$s->close();$report=$allowed&&$sessionId&&$term>=1&&$term<=3?earlyYearsReport($db,$studentId,$sessionId,$term,$type):null;if($report&&($report['release_status']??'')!=='approved')$report=null;$body_class='ey-print-page';include '../includes/header.php';
?>
<link rel="stylesheet" href="../assets/early_years/report.css?v=17">
<link rel="stylesheet" href="../assets/early_years/half-term.css?v=3">
<link rel="stylesheet" href="../assets/early_years/end-term.css?v=7">
<style>
.ey-mobile-download{display:none}
@media(max-width:767.98px){
 body.ey-print-page{padding-top:0!important;background:#edf2f8!important}
 .ey-mobile-report-main{width:100%!important;max-width:none!important;margin:0!important;padding:.65rem .5rem 1rem!important}
 .ey-report-controls{gap:.65rem}
 .ey-mobile-report-stage{position:relative;overflow:hidden;margin:.6rem auto 0;background:#fff;border-radius:3px;box-shadow:0 12px 32px rgba(20,45,75,.18)}
 .ey-mobile-report-stage .ey-report{position:absolute!important;top:0!important;left:0!important;width:210mm!important;height:auto!important;min-height:297mm!important;max-width:none!important;margin:0!important;overflow:visible!important;transform-origin:top left;box-shadow:none!important;border-radius:0!important}
 .ey-desktop-print{display:none!important}.ey-mobile-download{display:inline-flex!important;align-items:center;gap:.4rem}
}
@media print{.ey-mobile-report-stage{overflow:visible!important;margin:0!important;box-shadow:none!important}.ey-mobile-report-stage .ey-report{position:relative!important;left:auto!important;top:auto!important;transform:none!important}}
</style>
<main class="container py-3 ey-mobile-report-main"><div class="d-flex justify-content-between mb-2 no-print ey-report-controls"><a class="btn btn-outline-secondary" href="parent_portal.php?child=early_years:<?=$studentId?>&amp;session_id=<?=$sessionId?>&amp;term=<?=$term?>&amp;report_type=<?=htmlspecialchars($type)?>">Back to reports</a><button class="btn btn-primary ey-desktop-print" onclick="window.print()">Print report</button><button class="btn btn-primary ey-mobile-download" onclick="window.print()"><i class="fas fa-download" aria-hidden="true"></i>Download</button></div><?php if($report&&$report['report_data']):$report['data']=json_decode($report['report_data'],true)?:[];?><div class="ey-mobile-report-stage" id="ey-mobile-report-stage"><div class="ey-mobile-report-sheet"><?php earlyYearsRenderReport($report,$type,true);?></div></div><?php else:?><div class="alert alert-warning">Report not found or not available to this family code.</div><?php endif;?></main>
<script>
(()=>{const stage=document.getElementById('ey-mobile-report-stage');const sheet=stage?.querySelector('.ey-report');if(!stage||!sheet)return;const layoutMobile=()=>{if(!window.matchMedia('(max-width: 767.98px)').matches)return;const scale=(window.innerWidth-24)/794;const reportHeight=Math.max(1123,sheet.scrollHeight);stage.style.width=(794*scale)+'px';stage.style.height=(reportHeight*scale)+'px';sheet.style.transform='scale('+scale+')';};window.addEventListener('resize',layoutMobile);window.addEventListener('beforeprint',()=>{sheet.style.transform='none';stage.style.width='';stage.style.height='';});window.addEventListener('afterprint',layoutMobile);layoutMobile();})();
</script>
<link rel="stylesheet" href="../assets/css/school-report-print.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/school-report-print.css'); ?>">
<script src="../assets/js/school-report-print.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/school-report-print.js'); ?>"></script>
<?php include '../includes/footer.php';?>
