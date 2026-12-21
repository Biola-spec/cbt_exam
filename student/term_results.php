<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
require_once '../includes/term_result_sheet.php';
$familyView = !empty($_SESSION['early_years_family_id']);
$adminPreview = getUserRole()==='admin' && ($_GET['admin_preview']??'')==='1';
$reportEmbed = $adminPreview && ($_GET['report_embed']??'')==='1';
if (!$familyView && !$adminPreview) requireLogin();
if (getUserRole() !== 'student' && !$familyView && !$adminPreview) { header('Location: ../login.php'); exit(); }

$mysqli = getDBConnection();
$viewStudentId = ($familyView || $adminPreview) ? (int)($_GET['student_id'] ?? 0) : (int)getUserId();
if ($familyView && $mysqli && $viewStudentId > 0) {
    require_once '../includes/family_access.php';
    if (!familyAccessEnsureSchema($mysqli)) { http_response_code(503); exit('Family results are temporarily unavailable.'); }
    $familyId = (int)$_SESSION['early_years_family_id'];
    $access = $mysqli->prepare("SELECT 1 FROM family_student_links WHERE family_id=? AND student_type='student' AND student_id=?");
    $access->bind_param('ii', $familyId, $viewStudentId); $access->execute(); $authorized = (bool)$access->get_result()->fetch_row(); $access->close();
    if (!$authorized) { http_response_code(403); exit('This student is not linked to your family code.'); }
} elseif ($familyView) { http_response_code(403); exit('Choose a linked student to view results.'); }
$reports = [];
$adminResultActions=[];
$error = '';
$maxComponentCount = 0;
$wideReport = false;
$printTableFontSize = '9pt';
$assetUrl = static function (?string $path): string {
    $path = trim((string)$path);
    if ($path === '' || preg_match('#^(?:[a-z]+:)?//#i', $path)) return '';
    $path = preg_replace('#^(?:\.\./)+#', '', str_replace('\\', '/', $path));
    return '../' . ltrim($path, '/');
};
try {
    if (!$mysqli) throw new RuntimeException('Database connection failed.');
    if($adminPreview){
        $periodId=(int)($_GET['period_id']??0);$check=$mysqli->prepare("SELECT 1 FROM result_periods rp JOIN users u ON u.class_id=rp.class_id WHERE rp.id=? AND u.id=? AND u.role='student'");$check->bind_param('ii',$periodId,$viewStudentId);$check->execute();$allowed=(bool)$check->get_result()->fetch_row();$check->close();if(!$allowed)throw new RuntimeException('Student report not found.');$report=termResultSheetLoad($mysqli,$viewStudentId,$periodId,true);if($report){$maxComponentCount=count($report['components']);$reports[]=$report;}
        $actionStmt=$mysqli->prepare("SELECT ts.id,subj.name AS subject_name,ts.release_status,COALESCE(crs.ca_count,3)+COALESCE(crs.exam_count,1) AS required_items,(SELECT COUNT(*) FROM term_score_items tsi WHERE tsi.term_score_id=ts.id) AS actual_items,(SELECT COUNT(*) FROM term_score_items tsi WHERE tsi.term_score_id=ts.id AND tsi.score IS NULL) AS blank_items FROM term_scores ts JOIN subjects subj ON subj.id=ts.subject_id JOIN result_periods rp ON rp.id=ts.period_id LEFT JOIN class_result_settings crs ON crs.class_id=rp.class_id AND crs.session_id=rp.session_id WHERE ts.period_id=? AND ts.student_id=? AND EXISTS(SELECT 1 FROM term_score_items recorded WHERE recorded.term_score_id=ts.id AND recorded.score IS NOT NULL) ORDER BY subj.name");$actionStmt->bind_param('ii',$periodId,$viewStudentId);$actionStmt->execute();$adminResultActions=$actionStmt->get_result()->fetch_all(MYSQLI_ASSOC);$actionStmt->close();
    } else foreach (termResultPeriods($mysqli, $viewStudentId) as $period) {
        $requestedPeriodId=(int)($_GET['period_id']??0);
        if ($requestedPeriodId>0 && (int)$period['id']!==$requestedPeriodId) continue;
        $report = termResultSheetLoad($mysqli, $viewStudentId, (int)$period['id']);
        if ($report) {
            $maxComponentCount = max($maxComponentCount, count($report['components']));
            $reports[] = $report;
        }
    }
} catch (Throwable $e) {
    $error = 'Released results are temporarily unavailable. Please try again later.';
}
$wideReport = $maxComponentCount > 7;
$printTableFontSize = $maxComponentCount > 9 ? '7pt' : '8pt';
if ($reportEmbed) {
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Student report card</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@600;700;800&family=Source+Sans+3:wght@400;600;700&display=swap" rel="stylesheet"><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css"></head><body class="report-embed"><?php
} else {
    include '../includes/header.php';
}
?>
<style>
.report-embed{margin:0;padding:0;background:#fff}.report-embed .no-print{display:none!important}.report-embed .term-report-page{padding:0!important;background:#fff}.report-embed .report-paper{margin:0 auto;box-shadow:none;border-radius:0}
.term-report-page{
 --rc-navy-deep:#1e4273;
 --rc-navy:#2a5b9a;
 --rc-navy-mid:#4084c4;
 --rc-sky:#4dbdf0;
 --rc-sky-bright:#a8e4fc;
 --rc-sky-soft:#f2f9fe;
 --rc-sky-tint:#e3f3fc;
 --rc-sky-border:#bedbf0;
 --rc-ink:#1e3a5c;
 --rc-muted:#527394;
 --rc-line:#c9dced;
 --report-ink:var(--rc-ink);
 --report-muted:var(--rc-muted);
 --report-line:var(--rc-line);
 color:var(--rc-ink);
 font-family:"Source Sans 3","Segoe UI",system-ui,sans-serif;
}
.term-report-page .report-toolbar{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-bottom:1rem}
.term-report-page .report-toolbar h1{color:var(--rc-navy-deep);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-weight:800}
.term-report-page .report-paper-toolbar{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;padding:.7rem 1rem;margin-bottom:1rem;border-radius:10px;background:var(--rc-sky-soft);border:1px solid var(--rc-sky-border);border-left:4px solid var(--rc-navy)}
.term-report-page .report-paper-toolbar strong{color:var(--rc-navy-deep);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.95rem}
.term-report-page .report-paper-toolbar .btn-primary{background:linear-gradient(135deg,var(--rc-navy),var(--rc-navy-mid))!important;border-color:var(--rc-navy)!important;font-weight:600;box-shadow:0 4px 12px rgba(20,58,110,.22)}
.term-report-page .report-paper-toolbar .btn-primary:hover{background:linear-gradient(135deg,var(--rc-navy-deep),var(--rc-navy))!important}
.term-report-page .report-paper{position:relative;isolation:isolate;box-sizing:border-box;max-width:1000px;margin:0 auto 1.75rem;padding:1.35rem;background:#fff;border:1.5px solid var(--rc-sky-border);border-top:5px solid var(--rc-navy);border-radius:12px;box-shadow:0 12px 32px rgba(30,66,115,.09);overflow:hidden}
.term-report-page .report-watermark{position:absolute;z-index:0;inset:18% 10%;display:flex;align-items:center;justify-content:center;pointer-events:none;opacity:.13}
.term-report-page .report-watermark img{display:block;width:100%;height:100%;max-width:100%;max-height:100%;object-fit:contain;margin:auto}
.term-report-page .report-content{position:relative;z-index:1;display:flex;flex-direction:column;flex:1 1 auto;min-height:100%}
.term-report-page .report-bottom{clear:both;margin-top:auto;padding-top:.5rem}

/* School brand header - Navy blue & sky blue banner */
.term-report-page .report-brand{position:relative;overflow:hidden;display:grid;grid-template-columns:104px minmax(0,1fr) 104px;align-items:center;gap:1rem;padding:1.05rem 1.25rem;text-align:center;color:#fff;background-color:#2f6aa8;background-image:linear-gradient(115deg,#214a80 0%,#2f6aa8 55%,#4aa1db 100%);border:0;border-bottom:4.5px solid var(--rc-sky-bright);border-radius:8px 8px 0 0}
.term-report-page .report-brand::before{content:"";position:absolute;right:-40px;top:-45px;width:210px;height:150px;border-radius:50%;background:radial-gradient(circle,rgba(125,216,250,.28) 0%,rgba(41,176,232,.08) 55%,transparent 75%);pointer-events:none}
.term-report-page .report-brand::after{content:"";position:absolute;left:-30px;bottom:-55px;width:180px;height:120px;border-radius:50%;background:radial-gradient(circle,rgba(41,176,232,.22) 0%,transparent 72%);pointer-events:none}
.term-report-page .report-brand>div{position:relative;z-index:1;display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:0}
.term-report-page .report-logo-frame{display:flex;align-items:center;justify-content:center;width:88px;height:88px;padding:5px;border-radius:50%;background:#fff;border:2.5px solid var(--rc-sky-bright);box-shadow:0 4px 14px rgba(5,18,38,.32)}
.term-report-page .report-brand img.report-logo{display:block;max-width:100%;max-height:100%;width:auto;height:auto;object-fit:contain}
.term-report-page .student-photo{width:82px;height:94px;object-fit:cover;object-position:center;border:2.5px solid var(--rc-sky-bright);border-radius:8px;background:#fff;box-shadow:0 4px 14px rgba(5,18,38,.32)}
.term-report-page .report-brand .student-photo{display:block;box-sizing:border-box;width:82px;height:94px;max-width:none;max-height:none;object-fit:cover;object-position:center}
.term-report-page .school-name{font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:1.95rem;font-weight:800;line-height:1.1;letter-spacing:-.01em;margin:0;color:#fff;overflow-wrap:anywhere;text-shadow:0 1px 2px rgba(0,0,0,.18)}
.term-report-page .school-contact{font-size:.78rem;line-height:1.3;color:#e4f4ff;margin-top:.28rem;font-weight:500}
.term-report-page .report-title{display:inline-block;margin:.52rem 0 0;padding:.28rem 1rem;border-radius:999px;background:#1e76b8;border:1px solid #b6e8ff;color:#fff;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.76rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase;box-shadow:0 2px 8px rgba(30,66,115,.16)}

/* Student name strip */
.term-report-page .student-name{margin:0;padding:.58rem 1rem;text-align:center;text-transform:uppercase;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:1.35rem;font-weight:800;letter-spacing:.04em;color:var(--rc-navy-deep);background:linear-gradient(90deg,var(--rc-sky-tint) 0%,#f2f9fe 50%,var(--rc-sky-tint) 100%);border:1px solid var(--rc-sky-border);border-top:0;border-left:5px solid var(--rc-navy);border-right:5px solid var(--rc-navy);border-bottom:2px solid var(--rc-sky)}

/* Metadata grid */
.term-report-page .report-meta{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));background:#f6fbff;border:1px solid var(--rc-sky-border);border-top:0;border-radius:0 0 8px 8px;overflow:hidden;margin-bottom:.95rem}
.term-report-page .report-meta div{padding:.52rem .75rem;border-right:1px solid #d1e5f3;border-bottom:1px solid #d1e5f3;min-height:50px;font-size:.9rem;font-weight:600;color:var(--rc-navy-deep)}
.term-report-page .report-meta div:nth-child(3n){border-right:0}
.term-report-page .report-meta div:nth-last-child(-n+3){border-bottom:0}
.term-report-page .report-meta strong{display:block;font-size:.66rem;font-weight:700;line-height:1.2;letter-spacing:.07em;text-transform:uppercase;color:#3471ab;margin-bottom:.16rem}

/* Main body: scores + summary + remarks wrap cleanly around the right-hand side panel */
.term-report-page .report-main-grid{display:block}
.term-report-page .report-main-grid::after{content:"";display:block;clear:both}
.term-report-page .report-main-grid .report-table-wrap{width:auto;overflow:hidden}
.term-report-page .report-main-grid .report-summary{margin-top:.45rem}
.term-report-page .report-main-grid .report-comment{margin-top:.45rem;overflow:hidden}

/* Subject scores table */
.term-report-page .report-table-wrap{border:1px solid var(--rc-navy);border-radius:3px;overflow:hidden}
.term-report-page .report-table{position:relative;z-index:2;width:100%;max-width:100%;border-collapse:collapse;margin:0;table-layout:fixed;background:transparent}
.term-report-page .report-table th,.term-report-page .report-table td{box-sizing:border-box;border:1px solid var(--rc-line);padding:.28rem .32rem;vertical-align:middle;line-height:1.2}
.term-report-page .report-table thead th{background-color:#2f66a6!important;background-image:linear-gradient(180deg,#3b78bc 0%,#2a5b9a 100%)!important;color:#fff!important;border-color:rgba(190,224,247,.38);border-bottom:1.5px solid var(--rc-sky);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.66rem;font-weight:700;letter-spacing:.03em;text-align:center;text-transform:uppercase;vertical-align:bottom;white-space:normal}
.term-report-page .report-table thead tr:first-child th{border-top:0}
.term-report-page .report-table thead th:first-child{border-left:0}
.term-report-page .report-table thead th:last-child{border-right:0}
.term-report-page .report-table tbody tr td{background:rgba(255,255,255,.55);font-size:.78rem}
.term-report-page .report-table tbody tr:nth-child(even) td{background:rgba(232,245,253,.42)}
.term-report-page .report-table tbody tr td:first-child{border-left:0}
.term-report-page .report-table tbody tr td:last-child{border-right:0}
.term-report-page .report-table tbody tr:last-child td{border-bottom:0}
.term-report-page .report-table th.component-header{padding:.3rem .12rem;line-height:1.05}
.term-report-page .report-table thead th.vertical-header{padding:.35rem .1rem .22rem;vertical-align:bottom;text-align:center}
.term-report-page .report-table th.vertical-header .vertical-th-inner{display:block;writing-mode:vertical-rl;transform:rotate(180deg);white-space:nowrap;font-size:.62rem;font-weight:700;line-height:1.05;text-align:left;margin:0 auto}
.term-report-page .report-table th.vertical-header .vertical-th-max{display:block;margin-top:.22rem;padding-top:.14rem;border-top:1px solid rgba(190,224,247,.32);font-size:.6rem;font-weight:700;color:#dcf4ff;line-height:1;text-align:center}
.term-report-page .report-table td.numeric{text-align:center;font-variant-numeric:tabular-nums;white-space:nowrap;padding:.28rem .18rem}
.term-report-page .report-table td.total-cell{background:rgba(214,238,252,.4)!important;color:var(--rc-navy-deep);font-weight:700}
.term-report-page .report-table tbody tr:nth-child(even) td.total-cell{background:rgba(198,230,250,.48)!important}
.term-report-page .report-table td.grade-cell{text-align:center;padding:.28rem .16rem}
.term-report-page .grade-badge{display:inline;min-width:0;padding:0;border:0;border-radius:0;background:transparent;color:var(--rc-navy-deep);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.76rem;font-weight:700;line-height:1.1}
.term-report-page .grade-badge.is-empty{color:var(--rc-muted);font-weight:400}
.term-report-page .report-table td.remark-cell{text-align:left;white-space:normal;overflow-wrap:break-word;word-break:normal;color:#274463;font-size:.71rem;padding:.28rem .26rem}
.term-report-page .report-table .subject-cell{min-width:0;font-weight:600;color:var(--rc-navy-deep);overflow-wrap:anywhere}

/* Summary strip */
.term-report-page .report-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));margin-top:.6rem;border:1px solid var(--rc-sky-border);border-left:3.5px solid var(--rc-navy);border-radius:6px;overflow:hidden;background:rgba(247,251,255,.6)}
.term-report-page .report-summary div{display:flex;flex-direction:column;justify-content:center;padding:.34rem .55rem;border-right:1px solid #d5e6f3;text-align:center;color:var(--rc-navy-deep);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.82rem;font-weight:700;line-height:1.2;font-variant-numeric:tabular-nums}
.term-report-page .report-summary div:last-child{border-right:0}
.term-report-page .report-summary strong{display:block;font-family:"Source Sans 3","Segoe UI",sans-serif;font-size:.57rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#3471ab;margin-bottom:.08rem}
.term-report-page .report-summary .summary-sub{font-family:"Source Sans 3","Segoe UI",sans-serif;font-size:.7rem;font-weight:500;color:var(--rc-muted);margin-left:.18rem}
.term-report-page .report-summary div.summary-highlight{background:rgba(228,242,252,.65);color:var(--rc-navy-deep)}
.term-report-page .report-summary div.summary-highlight strong{color:var(--rc-navy)}

/* Attendance strip */
.term-report-page .report-attendance{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));margin-top:.45rem;border:1px solid var(--rc-sky-border);border-left:3.5px solid var(--rc-sky);border-radius:6px;overflow:hidden;background:rgba(247,251,255,.6)}
.term-report-page .report-attendance div{padding:.28rem .55rem;border-right:1px solid #d5e6f3;text-align:center;font-weight:700;color:var(--rc-navy-deep);font-size:.76rem;line-height:1.2}
.term-report-page .report-attendance div:last-child{border-right:0}
.term-report-page .report-attendance strong{display:block;font-size:.55rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#3471ab;margin-bottom:.06rem}

/* Skill ratings side tables */
.term-report-page .report-skills{float:right;width:222px;margin:0 0 .45rem .6rem;display:flex;flex-direction:column;gap:.45rem}
.term-report-page .skill-card{border:1px solid var(--rc-navy);border-radius:2px;overflow:hidden;background:rgba(255,255,255,.58)}
.term-report-page .report-skills table{width:100%;border-collapse:collapse;table-layout:fixed;font-size:.66rem;line-height:1.15}
.term-report-page .report-skills th,.term-report-page .report-skills td{border:1px solid #c3d7e8;padding:.16rem .25rem;vertical-align:middle}
.term-report-page .report-skills thead th{background:#2f66a6;color:#fff;border-color:rgba(190,224,247,.38);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.58rem;font-weight:700;text-align:center;padding:.2rem .12rem}
.term-report-page .report-skills thead tr:first-child th{border-top:0}
.term-report-page .report-skills thead th:first-child{border-left:0}
.term-report-page .report-skills thead th:last-child{border-right:0}
.term-report-page .report-skills tbody td:first-child{border-left:0}
.term-report-page .report-skills tbody td:last-child{border-right:0}
.term-report-page .report-skills tbody tr:last-child td{border-bottom:0}
.term-report-page .report-skills thead th.skill-name-col{text-align:left;padding-left:.32rem;letter-spacing:.04em;text-transform:uppercase}
.term-report-page .report-skills .skill-name-col{text-align:left;color:var(--rc-ink);overflow-wrap:anywhere}
.term-report-page .report-skills th.skill-rating-col,.term-report-page .report-skills td.skill-rating-cell{width:18px;padding:.12rem 0;text-align:center;white-space:nowrap}
.term-report-page .skill-tick{display:inline-block;color:var(--rc-navy-deep);font-size:.72rem;font-weight:800;line-height:1}
.term-report-page .report-skills table.grade-scale-table{font-size:.63rem;line-height:1.15}
.term-report-page .report-skills table.grade-scale-table .gs-letter{width:28px;font-weight:700;text-align:center;color:var(--rc-navy-deep);white-space:nowrap}
.term-report-page .report-skills table.grade-scale-table .gs-range{width:68px;text-align:center;color:var(--rc-ink);white-space:nowrap;font-variant-numeric:tabular-nums}
.term-report-page .report-skills table.grade-scale-table .gs-remark{text-align:left;color:var(--rc-ink);text-transform:uppercase;overflow-wrap:anywhere}
.term-report-page .rating-indices{margin-top:.1rem;padding:.15rem .1rem 0;font-size:.6rem;line-height:1.32;color:var(--rc-ink)}
.term-report-page .rating-indices h5{margin:0 0 .18rem;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.66rem;font-weight:800;color:var(--rc-navy-deep);text-decoration:underline;text-underline-offset:2px}
.term-report-page .rating-indices p{margin:0 0 .12rem;padding-left:.65rem;text-indent:-.65rem}

/* Remarks & signatures */
.term-report-page .report-comment{min-height:38px;margin-top:.75rem;padding:.48rem .75rem;background:rgba(247,251,255,.6);border:1px solid var(--rc-sky-border);border-left:4px solid var(--rc-sky);border-radius:7px;font-size:.76rem;line-height:1.32;color:var(--rc-ink)}
.term-report-page .report-comment>strong{color:var(--rc-navy-deep);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.68rem;text-transform:uppercase;letter-spacing:.04em;margin-right:.35rem}
.term-report-page .report-comment.report-authority-remark{border-left-color:var(--rc-navy);background:rgba(242,248,253,.62)}
.term-report-page .report-approval-assets{clear:both;display:flex;justify-content:flex-end;align-items:flex-end;gap:1rem;min-height:74px;margin-top:.65rem}
.term-report-page .report-approval-assets.is-empty{min-height:0;margin-top:0}
.term-report-page .report-approval-assets img{display:block;max-width:74px;max-height:70px;object-fit:contain}
.term-report-page .report-approval-assets img.report-stamp{max-width:74px;max-height:70px}
.term-report-page .report-approval-label{font-size:.66rem;font-weight:700;color:var(--rc-navy);white-space:nowrap}
.term-report-page .report-authority-signature{display:flex;align-items:center;gap:.55rem;margin-top:.45rem;padding-top:.38rem;border-top:1px dashed var(--rc-sky-border)}
.term-report-page .report-authority-signature img{display:block;max-width:96px;max-height:42px;object-fit:contain}
.term-report-page .report-signatures{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:2.5rem;margin-top:1.7rem}
.term-report-page .signature-line{border-top:1.5px solid var(--rc-navy);padding-top:.35rem;text-align:center;font-size:.82rem;color:var(--rc-navy-deep)}
.term-report-page .report-signatory{display:flex;min-height:60px;flex-direction:column;justify-content:flex-end;align-items:center}
.term-report-page .report-signature-assets{display:flex;height:46px;align-items:center;justify-content:center;gap:.5rem;margin-bottom:.2rem}
.term-report-page .report-signature-assets img{display:block;max-width:120px;max-height:42px;object-fit:contain}
.term-report-page .report-signature-assets img.report-stamp{max-width:58px;max-height:46px}
.term-report-page .report-signatory-caption{display:block;font-size:.78rem;font-weight:700;color:var(--rc-navy)}

/* Footer bar */
.term-report-page .report-footer{clear:both;margin-top:1rem;padding:.5rem .8rem;text-align:center;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.72rem;font-weight:600;letter-spacing:.03em;color:var(--rc-navy-deep);background:var(--rc-sky-soft);border-top:2.5px solid var(--rc-navy);border-radius:0 0 7px 7px}
.term-report-page .report-footer .footer-dot{color:var(--rc-sky);margin:0 .35rem;font-weight:800}

@media screen and (max-width:767px){
 .term-report-page .report-paper{padding:.75rem;border-radius:8px}
 .term-report-page .report-brand{grid-template-columns:64px minmax(0,1fr) 62px;gap:.5rem;padding:.75rem .65rem}
 .term-report-page .report-logo-frame{width:56px;height:56px;padding:3px}
 .term-report-page .student-photo{width:54px;height:62px}
 .term-report-page .report-brand .student-photo{width:54px;height:62px;max-width:none;max-height:none}
 .term-report-page .school-name{font-size:1.18rem;line-height:1.1}
 .term-report-page .report-title{font-size:.6rem;padding:.18rem .55rem;letter-spacing:.06em}
 .term-report-page .student-name{font-size:1.05rem;padding:.45rem .6rem}
 .term-report-page .report-meta{grid-template-columns:repeat(2,minmax(0,1fr))}
 .term-report-page .report-meta div:nth-child(3n){border-right:1px solid #d1e5f3}
 .term-report-page .report-meta div:nth-child(2n){border-right:0}
 .term-report-page .report-meta div:nth-last-child(-n+3){border-bottom:1px solid #d1e5f3}
 .term-report-page .report-meta div:nth-last-child(-n+2){border-bottom:0}
 .term-report-page .report-main-grid{display:flex;flex-direction:column}
 .term-report-page .report-skills{float:none;width:auto;margin:.55rem 0 0;order:2}
 .term-report-page .report-table-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
 .term-report-page .report-summary{grid-template-columns:repeat(2,minmax(0,1fr))}
 .term-report-page .report-summary div:nth-child(2){border-right:0}
 .term-report-page .report-summary div:nth-child(-n+2){border-bottom:1px solid var(--rc-sky-border)}
}
@page{size:A4 portrait;margin:2mm}
@media print{
 html,body{margin:0!important;background:#fff!important}
 .term-report-page .report-paper,.term-report-page .report-paper *{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}
 .term-report-page{padding:0!important;width:100%!important;max-width:none!important}
 .term-report-page .report-toolbar,.term-report-page .report-paper-toolbar,.term-report-page .no-print,.navbar,nav,footer{display:none!important}
 .term-report-page .report-paper{position:relative;display:flex;flex-direction:column;width:100%;height:289mm;max-width:none;margin:0;padding:2.5mm;box-sizing:border-box;border:1.25px solid #2a5b9a;border-top:3.5px solid #214a80;border-radius:0;box-shadow:none;break-after:page;break-inside:avoid;page-break-inside:avoid;overflow:visible}
 .term-report-page .report-watermark{position:absolute;z-index:0;inset:18% 10%;opacity:.14;print-color-adjust:exact;-webkit-print-color-adjust:exact}
 .term-report-page .report-watermark img{print-color-adjust:exact;-webkit-print-color-adjust:exact}
 .term-report-page .report-paper:last-child{break-after:auto}
 body.print-one .term-report-page .report-paper.print-active{position:relative!important;display:flex!important;flex-direction:column!important;width:100%!important;height:289mm!important;max-height:none!important;margin:0!important;break-before:avoid!important;page-break-before:avoid!important;break-after:auto!important;page-break-after:auto!important;break-inside:avoid-page!important;page-break-inside:avoid!important}
 .term-report-page .report-content{display:flex;flex-direction:column;flex:1 1 auto;min-height:100%;width:100%;zoom:1;transform:none}
 .term-report-page .report-bottom{clear:both;margin-top:auto;padding-top:1.8mm}
 .term-report-page .report-brand,.term-report-page .report-meta,.term-report-page .report-summary,.term-report-page .report-signatures,.term-report-page .report-comment,.term-report-page .skill-card{break-inside:avoid}
 .term-report-page .report-main-grid{display:block}
 .term-report-page .report-main-grid::after{content:"";display:block;clear:both}
 .term-report-page .report-main-grid .report-summary{margin-top:1.4mm}
 .term-report-page .report-main-grid .report-comment{margin-top:1.2mm;overflow:hidden}
 .term-report-page .report-table-wrap{border-radius:2px;border-width:.75pt;width:auto!important;overflow:hidden!important}
 .term-report-page .report-table{display:table;width:100%!important;min-width:0!important;max-width:100%!important;font-size:<?php echo $printTableFontSize; ?>;line-height:1.05;table-layout:fixed}
 .term-report-page .table-responsive{display:block;width:auto!important;max-width:100%!important;overflow:hidden!important}
 .term-report-page .report-table th,.term-report-page .report-table td{min-width:0!important;padding:2.1px 2.5px;overflow-wrap:normal;word-break:normal}
 .term-report-page .report-table tbody tr td{font-size:7pt}
 .term-report-page .report-table td.numeric{padding:2.1px 1.6px}
 .term-report-page .report-table td.remark-cell{font-size:6.4pt;padding:2.1px 2px}
 .term-report-page .report-table .subject-cell{min-width:0!important}
 .term-report-page .grade-badge{min-width:0;padding:0;border:0;background:transparent;font-size:7pt;border-radius:0}
 .term-report-page .report-brand{grid-template-columns:20mm minmax(0,1fr) 20mm;gap:2.5mm;padding:2.4mm 3mm;border-radius:3px 3px 0 0;border-bottom:3px solid #4dbdf0;font-size:7pt}
 .term-report-page .report-logo-frame{width:17mm;height:17mm;padding:1mm;border-width:1.5px;box-shadow:none}
 .term-report-page .student-photo{width:16mm;height:18.5mm;border-width:1.5px;border-radius:4px;box-shadow:none}
 .term-report-page .report-brand .student-photo{width:16mm;height:18.5mm;max-width:none;max-height:none}
 .term-report-page .school-name{font-size:var(--school-name-print-size,18pt);font-weight:800;line-height:1.06;white-space:normal;overflow:visible;overflow-wrap:normal;text-shadow:none}
 .term-report-page .school-contact{font-size:6.2pt;margin-top:.5mm;line-height:1.18}
 .term-report-page .report-title{font-size:6.6pt;margin-top:1.1mm;padding:.6mm 3mm;box-shadow:none;letter-spacing:.08em}
 .term-report-page .student-name{font-size:12.5pt;font-weight:800;letter-spacing:.03em;text-transform:uppercase;padding:1.4mm 2mm;border-left-width:4px;border-right-width:4px;border-bottom-width:1.5px}
 .term-report-page .report-meta{margin-bottom:2.2mm;grid-template-columns:repeat(3,minmax(0,1fr));border-radius:0 0 4px 4px}
 .term-report-page .report-meta div{min-height:0;padding:1.4mm 2mm;font-size:7.6pt;overflow-wrap:anywhere}
 .term-report-page .report-meta strong{font-size:6pt;margin-bottom:.3mm}
 .term-report-page .report-summary{grid-template-columns:repeat(4,minmax(0,1fr));margin-top:1.5mm;border-radius:3px;border-width:.75pt;border-left-width:2.5pt}
 .term-report-page .report-summary div{padding:.9mm 1.4mm;font-size:6.8pt;border-right:.5pt solid #d5e6f3;border-bottom:0}
 .term-report-page .report-summary div:last-child{border-right:0}
 .term-report-page .report-summary strong{font-size:4.7pt;margin-bottom:.2mm}
 .term-report-page .report-summary .summary-sub{font-size:5.6pt;margin-left:.6mm}
 .term-report-page .report-comment{min-height:6mm;margin-top:1.8mm;padding:1.3mm 2.2mm;border-radius:4px;border-left-width:3px;font-size:6.4pt;line-height:1.18}
 .term-report-page .report-comment>strong{font-size:5.8pt}
 .term-report-page .report-approval-assets{min-height:16mm;margin-top:1.5mm;gap:4mm}
 .term-report-page .report-approval-assets.is-empty{min-height:0;margin-top:0}
 .term-report-page .report-approval-assets img{max-width:19mm;max-height:16mm}
 .term-report-page .report-approval-assets img.report-stamp{max-width:19mm;max-height:16mm}
 .term-report-page .report-approval-label{font-size:5.5pt}
 .term-report-page .report-authority-signature{gap:2mm;margin-top:1mm;padding-top:.8mm}
 .term-report-page .report-authority-signature img{max-width:24mm;max-height:11mm}
 .term-report-page .report-signatures{margin-top:5mm;gap:5mm}
 .term-report-page .report-signatory{min-height:16mm}
 .term-report-page .report-signature-assets{height:11mm;margin-bottom:1mm}
 .term-report-page .report-signature-assets img{max-width:30mm;max-height:10mm}
 .term-report-page .report-signature-assets img.report-stamp{max-width:15mm;max-height:11mm}
 .term-report-page .report-signatory-caption{font-size:6pt}
 .term-report-page .report-table thead th{font-size:inherit;border-bottom-width:2px}
 .term-report-page .report-table td.numeric{white-space:nowrap!important;word-break:normal!important;overflow-wrap:normal!important}
 .term-report-page .report-table th.component-header{height:auto;vertical-align:bottom;text-align:center;padding:1.5px 1px!important;font-size:5.8pt;line-height:1.05}
 .term-report-page .report-table thead th.vertical-header{height:auto;vertical-align:bottom;text-align:center;padding:1.6mm .6px .9mm!important}
 .term-report-page .report-table th.vertical-header .vertical-th-inner{display:block;max-width:none;writing-mode:vertical-rl;transform:rotate(180deg);white-space:nowrap;overflow-wrap:normal;word-break:normal;font-size:5.6pt;line-height:1.05;text-align:left;margin:0 auto}
 .term-report-page .report-table th.vertical-header .vertical-th-max{display:block;margin-top:.8mm;padding-top:.5mm;border-top:.5pt solid rgba(190,224,247,.32);font-size:5.4pt;font-weight:700;color:#dcf4ff;line-height:1;text-align:center}
 .term-report-page .report-footer{font-size:6.2pt;margin-top:2.2mm;padding:1.3mm 2mm;border-top-width:2px;border-radius:0 0 3px 3px}
 .term-report-page .report-attendance{font-size:6.6pt;margin-top:1.2mm}
 .term-report-page .report-attendance{border-radius:3px;border-left-width:2.5pt}
 .term-report-page .report-attendance div{padding:.75mm 1.3mm;font-size:6.2pt}
 .term-report-page .report-attendance strong{font-size:4.5pt;margin-bottom:.15mm}
 .term-report-page .report-skills{float:right;width:54mm;margin:0 0 1.4mm 2mm;display:flex;flex-direction:column;gap:1.8mm}
 .term-report-page .skill-card{border-radius:2px;border-width:.75pt}
 .term-report-page .report-skills table{font-size:5.4pt;line-height:1.08}
 .term-report-page .report-skills th,.term-report-page .report-skills td{padding:.45mm .8mm;border-width:.5pt}
 .term-report-page .report-skills thead th{padding:.55mm .4mm;font-size:4.8pt}
 .term-report-page .report-skills thead th.skill-name-col{padding-left:1mm}
 .term-report-page .report-skills th.skill-rating-col,.term-report-page .report-skills td.skill-rating-cell{width:4.2mm;padding:.35mm 0}
 .term-report-page .skill-tick{font-size:5.8pt}
 .term-report-page .report-skills table.grade-scale-table{font-size:5pt;line-height:1.08}
 .term-report-page .report-skills table.grade-scale-table .gs-letter{width:6.2mm}
 .term-report-page .report-skills table.grade-scale-table .gs-range{width:17mm}
 .term-report-page .rating-indices{margin-top:.6mm;padding:.3mm .3mm 0;font-size:4.8pt;line-height:1.25}
 .term-report-page .rating-indices h5{margin:0 0 .5mm;font-size:5.4pt}
 .term-report-page .rating-indices p{margin:0 0 .35mm;padding-left:2.2mm;text-indent:-2.2mm}
 .term-report-page .report-table tbody tr{break-inside:avoid}
 .term-report-page .report-paper.has-many-subjects .report-table th,
 .term-report-page .report-paper.has-many-subjects .report-table td{padding-top:.8px;padding-bottom:.8px}
 .term-report-page .report-paper.has-many-subjects .report-skills{display:flex;flex-direction:column}
 .term-report-page .report-paper.has-very-many-subjects .report-table td,
 .term-report-page .report-paper.has-very-many-subjects .report-table th{padding-top:.3px;padding-bottom:.3px}
 .term-report-page .report-paper.has-very-many-subjects .report-skills td{padding-top:.25mm;padding-bottom:.25mm}
 .term-report-page .report-paper.has-very-many-subjects .report-meta div{padding-top:.8mm;padding-bottom:.8mm}
 .term-report-page .report-paper.has-very-many-subjects .report-approval-assets.is-empty{display:none}
 /* Adaptive full-page A4 vertical scaling when there are fewer or medium subjects */
 .term-report-page .report-paper.has-few-subjects .report-brand{grid-template-columns:25mm minmax(0,1fr) 25mm;padding:4mm 4.5mm;gap:3.5mm}
 .term-report-page .report-paper.has-few-subjects .report-logo-frame{width:22mm;height:22mm}
 .term-report-page .report-paper.has-few-subjects .student-photo,
 .term-report-page .report-paper.has-few-subjects .report-brand .student-photo{width:21mm;height:24mm}
 .term-report-page .report-paper.has-few-subjects .school-contact{font-size:7.6pt;margin-top:1mm}
 .term-report-page .report-paper.has-few-subjects .report-title{font-size:7.8pt;margin-top:1.8mm;padding:.9mm 4mm}
 .term-report-page .report-paper.has-few-subjects .student-name{font-size:14.5pt;padding:2.4mm 3mm}
 .term-report-page .report-paper.has-few-subjects .report-meta{margin-bottom:3.5mm}
 .term-report-page .report-paper.has-few-subjects .report-meta div{padding:2.4mm 3mm;font-size:9pt}
 .term-report-page .report-paper.has-few-subjects .report-meta strong{font-size:6.8pt;margin-bottom:.6mm}
 .term-report-page .report-paper.has-few-subjects .report-table tbody tr td{font-size:8.6pt;padding:3mm 2.8px}
 .term-report-page .report-paper.has-few-subjects .report-table td.numeric{padding:3mm 2px}
 .term-report-page .report-paper.has-few-subjects .report-table td.remark-cell{font-size:7.8pt;padding:3mm 2.5px}
 .term-report-page .report-paper.has-few-subjects .grade-badge{font-size:8.6pt}
 .term-report-page .report-paper.has-few-subjects .report-table thead th.vertical-header{padding:2.5mm 1px 1.4mm!important}
 .term-report-page .report-paper.has-few-subjects .report-table th.vertical-header .vertical-th-inner{font-size:6.8pt}
 .term-report-page .report-paper.has-few-subjects .report-table th.vertical-header .vertical-th-max{font-size:6.4pt;margin-top:1.2mm;padding-top:.8mm}
 .term-report-page .report-paper.has-few-subjects .report-summary{margin-top:3.2mm}
 .term-report-page .report-paper.has-few-subjects .report-summary div{padding:2.4mm 2mm;font-size:8.8pt}
 .term-report-page .report-paper.has-few-subjects .report-summary strong{font-size:5.8pt;margin-bottom:.5mm}
 .term-report-page .report-paper.has-few-subjects .report-summary .summary-sub{font-size:7.2pt}
 .term-report-page .report-paper.has-few-subjects .report-attendance{margin-top:2.8mm}
 .term-report-page .report-paper.has-few-subjects .report-attendance div{padding:2mm 1.8mm;font-size:8pt}
 .term-report-page .report-paper.has-few-subjects .report-attendance strong{font-size:5.6pt;margin-bottom:.4mm}
 .term-report-page .report-paper.has-few-subjects .report-main-grid .report-comment{margin-top:2.8mm;padding:2.8mm 3.5mm;font-size:8pt;line-height:1.38;min-height:14mm}
 .term-report-page .report-paper.has-few-subjects .report-comment>strong{font-size:7pt}
 .term-report-page .report-paper.has-few-subjects .report-authority-signature{margin-top:2.2mm;padding-top:1.8mm}
 .term-report-page .report-paper.has-few-subjects .report-authority-signature img{max-width:34mm;max-height:16mm}
 .term-report-page .report-paper.has-few-subjects .report-approval-label{font-size:6.8pt}
 .term-report-page .report-paper.has-few-subjects .report-skills{width:62mm;gap:3mm;margin:0 0 2.5mm 3mm}
 .term-report-page .report-paper.has-few-subjects .report-skills table{font-size:6.8pt;line-height:1.25}
 .term-report-page .report-paper.has-few-subjects .report-skills th,
 .term-report-page .report-paper.has-few-subjects .report-skills td{padding:1.15mm 1.4mm}
 .term-report-page .report-paper.has-few-subjects .report-skills thead th{padding:1.2mm .6mm;font-size:6pt}
 .term-report-page .report-paper.has-few-subjects .report-skills th.skill-rating-col,
 .term-report-page .report-paper.has-few-subjects .report-skills td.skill-rating-cell{width:5mm;padding:.8mm 0}
 .term-report-page .report-paper.has-few-subjects .skill-tick{font-size:7pt}
 .term-report-page .report-paper.has-few-subjects .report-skills table.grade-scale-table{font-size:6.4pt;line-height:1.22}
 .term-report-page .report-paper.has-few-subjects .report-skills table.grade-scale-table .gs-letter{width:7.5mm}
 .term-report-page .report-paper.has-few-subjects .report-skills table.grade-scale-table .gs-range{width:20mm}
 .term-report-page .report-paper.has-few-subjects .rating-indices{margin-top:1.2mm;font-size:6pt;line-height:1.38}
 .term-report-page .report-paper.has-few-subjects .rating-indices h5{font-size:6.8pt;margin-bottom:.8mm}
 .term-report-page .report-paper.has-few-subjects .rating-indices p{margin-bottom:.65mm}
 .term-report-page .report-paper.has-few-subjects .report-approval-assets img,
 .term-report-page .report-paper.has-few-subjects .report-approval-assets img.report-stamp{max-width:24mm;max-height:22mm}
 .term-report-page .report-paper.has-few-subjects .report-footer{font-size:7.2pt;padding:2mm 3mm;margin-top:2.5mm}
 .term-report-page .report-paper.has-few-subjects.has-many-skills .report-skills th,
 .term-report-page .report-paper.has-few-subjects.has-many-skills .report-skills td{padding:.65mm 1mm}
 .term-report-page .report-paper.has-few-subjects.has-many-skills .report-skills{gap:2mm}
 .term-report-page .report-paper.has-medium-subjects .report-brand{padding:3.2mm 3.8mm}
 .term-report-page .report-paper.has-medium-subjects .report-logo-frame{width:20mm;height:20mm}
 .term-report-page .report-paper.has-medium-subjects .student-photo,
 .term-report-page .report-paper.has-medium-subjects .report-brand .student-photo{width:19mm;height:22mm}
 .term-report-page .report-paper.has-medium-subjects .student-name{font-size:13.5pt;padding:2mm 2.5mm}
 .term-report-page .report-paper.has-medium-subjects .report-meta{margin-bottom:2.8mm}
 .term-report-page .report-paper.has-medium-subjects .report-meta div{padding:1.9mm 2.4mm;font-size:8.4pt}
 .term-report-page .report-paper.has-medium-subjects .report-table tbody tr td{font-size:7.9pt;padding:2mm 2.5px}
 .term-report-page .report-paper.has-medium-subjects .report-table td.numeric{padding:2mm 1.8px}
 .term-report-page .report-paper.has-medium-subjects .report-table td.remark-cell{font-size:7.2pt;padding:2mm 2.2px}
 .term-report-page .report-paper.has-medium-subjects .grade-badge{font-size:7.9pt}
 .term-report-page .report-paper.has-medium-subjects .report-table thead th.vertical-header{padding:2.2mm .8px 1.2mm!important}
 .term-report-page .report-paper.has-medium-subjects .report-table th.vertical-header .vertical-th-inner{font-size:6.2pt}
 .term-report-page .report-paper.has-medium-subjects .report-table th.vertical-header .vertical-th-max{font-size:6pt}
 .term-report-page .report-paper.has-medium-subjects .report-summary{margin-top:2.4mm}
 .term-report-page .report-paper.has-medium-subjects .report-summary div{padding:1.7mm 1.8mm;font-size:7.8pt}
 .term-report-page .report-paper.has-medium-subjects .report-summary strong{font-size:5.3pt}
 .term-report-page .report-paper.has-medium-subjects .report-attendance{margin-top:2mm}
 .term-report-page .report-paper.has-medium-subjects .report-attendance div{padding:1.5mm 1.6mm;font-size:7.2pt}
 .term-report-page .report-paper.has-medium-subjects .report-attendance strong{font-size:5.2pt}
 .term-report-page .report-paper.has-medium-subjects .report-main-grid .report-comment{margin-top:2.2mm;padding:2.2mm 3mm;font-size:7.3pt;line-height:1.3;min-height:10mm}
 .term-report-page .report-paper.has-medium-subjects .report-comment>strong{font-size:6.5pt}
 .term-report-page .report-paper.has-medium-subjects .report-authority-signature img{max-width:29mm;max-height:14mm}
 .term-report-page .report-paper.has-medium-subjects .report-skills{width:58mm;gap:2.4mm;margin:0 0 2mm 2.5mm}
 .term-report-page .report-paper.has-medium-subjects .report-skills table{font-size:6.1pt;line-height:1.18}
 .term-report-page .report-paper.has-medium-subjects .report-skills th,
 .term-report-page .report-paper.has-medium-subjects .report-skills td{padding:.8mm 1.1mm}
 .term-report-page .report-paper.has-medium-subjects .report-skills thead th{padding:.85mm .5mm;font-size:5.4pt}
 .term-report-page .report-paper.has-medium-subjects .report-skills th.skill-rating-col,
 .term-report-page .report-paper.has-medium-subjects .report-skills td.skill-rating-cell{width:4.6mm;padding:.55mm 0}
 .term-report-page .report-paper.has-medium-subjects .report-skills table.grade-scale-table{font-size:5.8pt}
 .term-report-page .report-paper.has-medium-subjects .rating-indices{font-size:5.5pt;line-height:1.32}
 .term-report-page .report-paper.has-medium-subjects .rating-indices h5{font-size:6.1pt}
 .term-report-page .report-paper.has-medium-subjects .report-footer{font-size:6.8pt;padding:1.7mm 2.5mm;margin-top:2.2mm}
 body.print-one .term-report-page .report-paper:not(.print-active){display:none!important}
}
body.print-one .term-report-page .report-paper:not(.print-active){display:none}
</style>
<?php if($familyView && isset($_GET['report_canvas'])): ?>
<style media="screen">
html,body{margin:0!important;padding:0!important;min-width:794px!important;background:#fff!important}
.navbar,nav,footer,.no-print{display:none!important}
.term-report-page{width:794px!important;max-width:none!important;margin:0!important;padding:0!important}
.term-report-page .report-paper{display:flex;flex-direction:column;width:794px!important;min-height:1123px;max-width:none!important;box-sizing:border-box!important;margin:0 0 12px!important;padding:24px!important;box-shadow:none!important}
</style>
<?php elseif($familyView): ?>
<style>
.term-mobile-preview{display:none}
@media screen and (max-width:767.98px){
 .term-mobile-preview-enabled .report-paper{display:none!important}
 .term-mobile-preview{display:block;margin:.75rem auto;max-width:100%}
 .term-mobile-preview-actions{display:flex;justify-content:flex-end;margin-bottom:.6rem}
 .term-mobile-preview-stage{position:relative;overflow:hidden;margin:auto;background:#fff;box-shadow:0 8px 24px rgba(20,40,65,.16)}
 .term-mobile-preview-stage iframe{position:absolute;top:0;left:0;width:794px;height:1123px;border:0;background:#fff;transform-origin:top left}
}
@media print{.term-mobile-preview{display:none!important}}
</style>
<?php endif; ?>
<main class="container-fluid py-4 term-report-page">
    <div class="report-toolbar no-print">
        <div><h1 class="h3 mb-1"><?php echo $adminPreview?'Student report card preview':'My Term Results';?></h1><p class="text-muted mb-0"><?php echo $adminPreview?'Admin review preview':'Released academic reports, organized by session and term.';?></p></div>
        <a class="btn btn-outline-secondary" href="<?php echo $adminPreview ? '../admin/term_results_view.php?period_id='.(int)($_GET['period_id']??0).'&student_id=0' : ($familyView ? '../early_years/parent_portal.php?student_id=' . $viewStudentId : 'dashboard.php'); ?>"><i class="fas fa-arrow-left me-1"></i> <?php echo $adminPreview?'Back to result review':($familyView ? 'Family results' : 'Student dashboard'); ?></a>
    </div>
    <?php if($adminPreview):$allSubjectsComplete=count($adminResultActions)>0;$hasSubmissions=false;$hasRecallTargets=false;$incompleteSubjects=[];foreach($adminResultActions as $resultAction){$complete=(int)$resultAction['actual_items']===(int)$resultAction['required_items']&&(int)$resultAction['blank_items']===0;$allSubjectsComplete=$allSubjectsComplete&&$complete&&$resultAction['release_status']!=='draft'&&$resultAction['release_status']!=='recalled';if(!$complete)$incompleteSubjects[]=$resultAction['subject_name'].' ('.max(0,(int)$resultAction['actual_items']-(int)$resultAction['blank_items']).' of '.(int)$resultAction['required_items'].' scores entered)';$hasSubmissions=$hasSubmissions||$resultAction['release_status']==='submitted';$hasRecallTargets=$hasRecallTargets||in_array($resultAction['release_status'],['draft','approved','submitted'],true);} ?><section class="card card-body mb-3 no-print"><h2 class="h6 mb-2">Review this student's results</h2><p class="small text-muted mb-2">Release or recall all subject results together for this student. The report card below shows every recorded score; unentered components appear as “-”. Subjects with no scores entered are omitted because the student is not taking them.</p><?php if($incompleteSubjects):?><div class="alert alert-warning py-2 mb-3"><strong>Incomplete subjects:</strong> <?php echo htmlspecialchars(implode(', ',$incompleteSubjects)); ?>. Review their visible scores below, then recall the report to the class teacher for completion.</div><?php endif;?><div class="d-flex gap-2"><?php if($allSubjectsComplete&&$hasSubmissions):?><form method="post" action="../admin/term_results.php" data-confirm="Release all subject results for this student?"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken());?>"><input type="hidden" name="action" value="student_release"><input type="hidden" name="period_id" value="<?php echo (int)($_GET['period_id']??0);?>"><input type="hidden" name="student_id" value="<?php echo $viewStudentId;?>"><input type="hidden" name="return_to" value="review"><button class="btn btn-success">Release all subjects</button></form><?php elseif(!$allSubjectsComplete&&!$incompleteSubjects):?><span class="badge bg-warning text-dark align-self-center">Submitted scores need review before release</span><?php endif;?><?php if($hasRecallTargets):?><form method="post" action="../admin/term_results.php" data-confirm="Return all scored subjects to the class teacher for correction?"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken());?>"><input type="hidden" name="action" value="student_recall"><input type="hidden" name="period_id" value="<?php echo (int)($_GET['period_id']??0);?>"><input type="hidden" name="student_id" value="<?php echo $viewStudentId;?>"><input type="hidden" name="return_to" value="review"><button class="btn btn-outline-danger">Recall all subjects</button></form><?php endif;?></div></section><?php endif;?>    <?php if ($error): ?><div class="alert alert-warning"><?php echo htmlspecialchars($error); ?></div>
    <?php elseif (!$reports): ?><div class="alert alert-info">No term results have been released for you yet.</div>
    <?php else: foreach ($reports as $index => $report):
        $reportId = 'term-report-' . $index;
        $schoolNameLength = max(1, function_exists('mb_strlen') ? mb_strlen($report['school']['name']) : strlen($report['school']['name']));
        $schoolNamePrintSize = min(18, max(10, 18 * 32 / $schoolNameLength));
        $reportSubjectCount = (int)$report['summary']['subjects'];
        $reportSkillCount = count($report['ratings']['cognitive']) + count($report['ratings']['affective']) + count($report['ratings']['psychomotor']);
        $densityClasses = [];
        if ($reportSubjectCount > 30 || $reportSkillCount > 24) {
            $densityClasses[] = 'has-many-subjects';
            $densityClasses[] = 'has-very-many-subjects';
        } elseif ($reportSubjectCount > 18 || $reportSkillCount > 16) {
            $densityClasses[] = 'has-many-subjects';
        } elseif ($reportSubjectCount <= 8) {
            $densityClasses[] = 'has-few-subjects';
            if ($reportSkillCount > 12) $densityClasses[] = 'has-many-skills';
        } elseif ($reportSubjectCount <= 14) {
            $densityClasses[] = 'has-medium-subjects';
        }
        $densityClassAttr = $densityClasses ? ' ' . implode(' ', $densityClasses) : '';
    ?>
        <article class="report-paper<?php echo $densityClassAttr; ?>" id="<?php echo $reportId; ?>">
            <?php $watermark = $assetUrl($report['school']['logo_path']); if ($watermark): ?><div class="report-watermark" aria-hidden="true"><img src="<?php echo htmlspecialchars($watermark); ?>" alt=""></div><?php endif; ?>
            <div class="report-content">
            <div class="report-paper-toolbar no-print">
                <div><strong><?php echo htmlspecialchars($report['session']); ?> · <?php echo htmlspecialchars(termLabel($report['term'])); ?></strong><div class="small text-muted"><?php echo (int)$report['summary']['subjects']; ?> released subjects</div></div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-primary" onclick="printTermReport('<?php echo $reportId; ?>')"><i class="fas fa-print me-1"></i> Print / Save PDF</button>
                </div>
            </div>
            <header class="report-brand">
                <div><?php $logo = $assetUrl($report['school']['logo_path']); if ($logo): ?><div class="report-logo-frame"><img class="report-logo" src="<?php echo htmlspecialchars($logo); ?>" alt="School logo"></div><?php endif; ?></div>
                <div><h2 class="school-name" style="--school-name-print-size:<?php echo number_format($schoolNamePrintSize, 1, '.', ''); ?>pt"><?php echo htmlspecialchars($report['school']['name']); ?></h2><div class="school-contact"><?php if ($report['school']['address'] !== ''): ?><div><?php echo htmlspecialchars($report['school']['address']); ?></div><?php endif; ?><?php if ($report['school']['phone'] !== ''): ?><div><?php echo htmlspecialchars($report['school']['phone']); ?></div><?php endif; ?></div><div class="report-title">STUDENT ACADEMIC REPORT CARD</div></div>
                <div><?php $photo = $assetUrl($report['student']['passport']); if ($photo): ?><img class="student-photo" src="<?php echo htmlspecialchars($photo); ?>" alt="Student photograph"><?php endif; ?></div>
            </header>
            <h3 class="student-name"><?php echo htmlspecialchars($report['student']['name']); ?></h3>
            <section class="report-meta" aria-label="Student and term details">
                <div><strong>Admission number</strong><?php echo htmlspecialchars($report['student']['admission_number']); ?></div>
                <div><strong>Class</strong><?php echo htmlspecialchars($report['class']); ?></div>
                <div><strong>Academic session</strong><?php echo htmlspecialchars($report['session']); ?></div>
                <div><strong>Term</strong><?php echo htmlspecialchars(termLabel($report['term'])); ?></div>
                <div><strong>Subjects reported</strong><?php echo (int)$report['summary']['subjects']; ?></div>
                <div><strong>Printed</strong><?php echo date('M j, Y'); ?></div>
            </section>
            <?php
                $hasSkillRatings = (bool)($report['ratings']['cognitive'] || $report['ratings']['affective'] || $report['ratings']['psychomotor']);
                $hasGradeScale = !empty($report['grade_scale']);
                $hasSidePanel = $hasSkillRatings || $hasGradeScale;
                $formatScaleNum = static fn($value): string => rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.');
            ?>
            <div class="report-main-grid<?php echo $hasSidePanel ? '' : ' no-skills'; ?>">
            <?php if ($hasSidePanel): ?><aside class="report-skills" aria-label="Skill ratings, grade scale, and rating indices">
                <?php if ($hasSkillRatings): foreach (['cognitive' => 'Cognitive', 'affective' => 'Affective', 'psychomotor' => 'Psychomotor'] as $domain => $heading): if (!$report['ratings'][$domain]) continue; ?><div class="skill-card"><table><thead><tr><th class="skill-name-col"><?php echo $heading; ?></th><?php for ($scale = 1; $scale <= 5; $scale++): ?><th class="skill-rating-col"><?php echo $scale; ?></th><?php endfor; ?></tr></thead><tbody><?php foreach ($report['ratings'][$domain] as $rating): $ratingScore = (int)$rating['score']; ?><tr><td class="skill-name-col"><?php echo htmlspecialchars($rating['label']); ?></td><?php for ($scale = 1; $scale <= 5; $scale++): $isChecked = $ratingScore === $scale; ?><td class="skill-rating-cell"><?php if ($isChecked): ?><span class="skill-tick" role="img" aria-label="Rated <?php echo $scale; ?>">&#10003;</span><?php endif; ?></td><?php endfor; ?></tr><?php endforeach; ?></tbody></table></div><?php endforeach; endif; ?>
                <?php if ($hasGradeScale): ?><div class="skill-card"><table class="grade-scale-table"><thead><tr><th colspan="3" class="skill-name-col">Grade Scale</th></tr></thead><tbody><?php foreach ($report['grade_scale'] as $gradeItem): ?><tr><td class="gs-letter"><?php echo htmlspecialchars($gradeItem['grade_letter']); ?></td><td class="gs-range"><?php echo htmlspecialchars($formatScaleNum($gradeItem['minimum_score']) . '-' . $formatScaleNum($gradeItem['maximum_score']) . '%'); ?></td><td class="gs-remark"><?php echo htmlspecialchars($gradeItem['remark']); ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
                <?php if ($hasSkillRatings): ?><div class="rating-indices"><h5>Rating Indices</h5><p>5 - Maintains an Excellent degree of Observable (Obv) traits</p><p>4 - Maintains a High level of Obv traits</p><p>3 - Acceptable level of Obv traits</p><p>2 - Shows Minimal regard for Obv traits</p><p>1 - Has No regard for Observable traits</p></div><?php endif; ?>
            </aside><?php endif; ?>
            <div class="table-responsive report-table-wrap">
                <table class="report-table">
                    <colgroup>
                        <col style="width:5%">
                        <col style="width:<?php echo $wideReport ? '28' : '32'; ?>%">
                        <?php $componentColumnWidth = ($wideReport ? 40 : 34) / max(1, count($report['components'])); foreach ($report['components'] as $_component): ?><col style="width:<?php echo number_format($componentColumnWidth, 4, '.', ''); ?>%"><?php endforeach; ?>
                        <col style="width:<?php echo $wideReport ? '10' : '11'; ?>%">
                        <col style="width:6%">
                        <col style="width:<?php echo $wideReport ? '11' : '12'; ?>%">
                    </colgroup>
                    <thead><tr><th>S/N</th><th class="text-start">Subjects</th>
                    <?php foreach ($report['components'] as $component): ?><th class="component-header vertical-header"><span class="vertical-th-inner"><?php echo htmlspecialchars($component['label']); ?></span><span class="vertical-th-max"><?php echo htmlspecialchars(rtrim(rtrim(number_format($component['maximum'], 2, '.', ''), '0'), '.')); ?></span></th><?php endforeach; ?>
                    <?php $totalMaximum = array_sum(array_column($report['components'], 'maximum')); ?>
                    <th class="component-header vertical-header"><span class="vertical-th-inner">Total</span><span class="vertical-th-max"><?php echo htmlspecialchars(rtrim(rtrim(number_format($totalMaximum, 2, '.', ''), '0'), '.')); ?></span></th><th class="vertical-header"><span class="vertical-th-inner">Grade</span></th><th class="vertical-header"><span class="vertical-th-inner">Remark</span></th></tr></thead>
                    <tbody>
                    <?php $printedSubjectIndex = 0; foreach ($report['subjects'] as $subject): if (!$subject['has_score']) continue; $printedSubjectIndex++; $gradeText = trim((string)($subject['grade'] ?? '')); ?><tr>
                        <td class="numeric"><?php echo $printedSubjectIndex; ?></td>
                        <td class="subject-cell"><?php echo htmlspecialchars($subject['name']); ?></td>
                        <?php foreach ($report['components'] as $component): $componentScore = $subject['scores'][$component['type']][$component['number']] ?? null; ?>
                            <td class="numeric"><?php echo $componentScore === null ? '-' : htmlspecialchars(rtrim(rtrim(number_format($componentScore, 2, '.', ''), '0'), '.')); ?></td>
                        <?php endforeach; ?>
                        <td class="numeric total-cell"><?php echo $subject['has_score'] ? htmlspecialchars(rtrim(rtrim(number_format($subject['total'], 2, '.', ''), '0'), '.')) : '-'; ?></td>
                        <td class="grade-cell"><span class="grade-badge<?php echo $gradeText === '' ? ' is-empty' : ''; ?>"><?php echo htmlspecialchars($gradeText !== '' ? $gradeText : '-'); ?></span></td>
                        <td class="remark-cell"><?php echo htmlspecialchars($subject['grade_remark'] ?: '-'); ?></td>
                    </tr><?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
                $formatSummaryNum = static fn($value): string => rtrim(rtrim(number_format((float)$value, 2, '.', ','), '0'), '.');
            ?>
            <section class="report-summary" aria-label="Term summary">
                <div><strong>Total score</strong><?php if ($report['summary']['maximum'] > 0): ?><span><?php echo $formatSummaryNum($report['summary']['total']); ?> <span class="summary-sub">out of <?php echo $formatSummaryNum($report['summary']['maximum']); ?></span></span><?php else: ?>-<?php endif; ?></div>
                <div><strong>Average score</strong><?php echo $report['summary']['average'] === null ? '-' : number_format($report['summary']['average'], 1) . '%'; ?></div>
                <div class="summary-highlight"><strong>Overall grade</strong><?php echo htmlspecialchars($report['summary']['grade'] ?: '-'); ?></div>
                <div><strong>Subjects</strong><?php echo (int)$report['summary']['subjects']; ?></div>
            </section>
            <?php if ($report['attendance']['school_days_open'] > 0): ?><section class="report-attendance" aria-label="Attendance summary">
                <div><strong>Days school opened</strong><?php echo $report['attendance']['school_days_open']; ?></div>
                <div><strong>Days present</strong><?php echo $report['attendance']['days_present'] === null ? 'Not entered' : $report['attendance']['days_present']; ?></div>
                <div><strong>Days absent</strong><?php echo $report['attendance']['days_absent'] === null ? 'Not entered' : $report['attendance']['days_absent']; ?></div>
            </section><?php endif; ?>
            <?php if (trim($report['class_teacher_remark']) !== ''): ?><div class="report-comment"><strong>Class teacher's remark:</strong> <?php echo nl2br(htmlspecialchars($report['class_teacher_remark'])); ?></div><?php endif; ?>
            <?php $signature = $assetUrl($report['school']['signatory_signature_path']); $stamp = $assetUrl($report['school']['stamp_path']); ?>
            <?php if (trim($report['authority_remark']) !== '' || $signature !== ''): ?><div class="report-comment report-authority-remark">
                <?php if (trim($report['authority_remark']) !== ''): ?><strong><?php echo htmlspecialchars($report['signatory']['title']); ?>'s remark:</strong> <?php echo nl2br(htmlspecialchars($report['authority_remark'])); ?><?php endif; ?>
                <?php if ($signature !== ''): ?><div class="report-authority-signature"><span class="report-approval-label"><?php echo htmlspecialchars($report['signatory']['title']); ?> signature:</span><img src="<?php echo htmlspecialchars($signature); ?>" alt="<?php echo htmlspecialchars($report['signatory']['title']); ?> signature"></div><?php endif; ?>
            </div><?php endif; ?>
            </div>
            <div class="report-bottom">
            <div class="report-approval-assets<?php echo $stamp === '' ? ' is-empty' : ''; ?>" aria-label="School stamp">
                <?php if ($stamp !== ''): ?><img class="report-stamp" src="<?php echo htmlspecialchars($stamp); ?>" alt="School stamp"><?php endif; ?>
            </div>
            <div class="report-footer"><?php echo htmlspecialchars($report['school']['name']); ?><span class="footer-dot">&bull;</span><?php echo htmlspecialchars($report['session']); ?><span class="footer-dot">&bull;</span><?php echo htmlspecialchars(termLabel($report['term'])); ?></div>
            </div>
            </div>
        </article>
    <?php endforeach; endif; ?>
</main>
<?php if($familyView && !isset($_GET['report_canvas'])): ?>
<script>
(()=>{
    const main=document.querySelector('.term-report-page');
    if(!main||!main.querySelector('.report-paper'))return;
    const mobile=window.matchMedia('(max-width: 767.98px)');
    const preview=document.createElement('section');
    preview.className='term-mobile-preview';
    preview.innerHTML='<div class="term-mobile-preview-actions"><button type="button" class="btn btn-primary" disabled><i class="fas fa-download me-1" aria-hidden="true"></i>Download</button></div><div class="term-mobile-preview-stage"><iframe title="A4 report card preview"></iframe></div>';
    main.insertBefore(preview,main.querySelector('.report-paper'));
    const stage=preview.querySelector('.term-mobile-preview-stage'),frame=preview.querySelector('iframe'),button=preview.querySelector('button');
    let loaded=false;
    const resize=()=>{
        main.classList.toggle('term-mobile-preview-enabled',mobile.matches);
        if(!mobile.matches)return;
        if(!frame.getAttribute('src')){const url=new URL(window.location.href);url.searchParams.set('report_canvas','1');frame.src=url.href;}
        const scale=Math.min(1,(stage.parentElement.clientWidth-16)/794);
        let height=1123;
        if(loaded){try{height=Math.max(height,frame.contentDocument.documentElement.scrollHeight,frame.contentDocument.body.scrollHeight);}catch(e){}}
        frame.style.height=height+'px';frame.style.transform='scale('+scale+')';
        stage.style.width=(794*scale)+'px';stage.style.height=(height*scale)+'px';
    };
    frame.addEventListener('load',()=>{loaded=true;button.disabled=false;resize();});
    button.addEventListener('click',()=>{if(loaded){frame.contentWindow.focus();frame.contentWindow.print();}});
    window.addEventListener('resize',resize);mobile.addEventListener('change',resize);resize();
})();
</script>
<?php endif; ?>
<script>
function printTermReport(id) {
    document.body.classList.add('print-one');
    document.querySelectorAll('.report-paper').forEach(function (paper) {
        paper.classList.toggle('print-active', paper.id === id);
    });
    window.__activeTermReportId = id;
    window.print();
}
window.addEventListener('beforeprint', function () {
    var visiblePapers = Array.from(document.querySelectorAll('.term-report-page .report-paper'));
    if (visiblePapers.length === 1) {
        document.body.classList.add('print-one');
        visiblePapers[0].classList.add('print-active');
        window.__activeTermReportId = visiblePapers[0].id;
    }
});
window.addEventListener('afterprint', function () {
    document.body.classList.remove('print-one');
    document.querySelectorAll('.report-paper').forEach(function (paper) {
        paper.classList.remove('print-active');
    });
    window.__activeTermReportId = null;
});
</script>
<link rel="stylesheet" href="../assets/css/school-report-print.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/school-report-print.css'); ?>">
<script src="../assets/js/school-report-print.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/school-report-print.js'); ?>"></script>
<?php if($reportEmbed): ?></body></html><?php else: include '../includes/footer.php'; endif; ?>
