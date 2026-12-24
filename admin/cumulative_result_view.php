<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
require_once '../includes/cumulative_result_sheet.php';
requireLogin();
if (getUserRole() !== 'admin') { header('Location: ../login.php'); exit(); }

$mysqli = getDBConnection();
if (!$mysqli) die('Database connection failed.');

$sessionId = (int)($_GET['session_id'] ?? 0);
$classId = (int)($_GET['class_id'] ?? 0);
$studentId = (int)($_GET['student_id'] ?? 0);
$allInClass = ($_GET['all'] ?? '') === '1';
$approvedOnly = ($_GET['status'] ?? 'all') === 'approved';
$selectedTerms = isset($_GET['terms']) ? cumulativeNormalizeTerms($_GET['terms']) : [1, 2, 3];

$assetUrl = static function (?string $path): string {
    $path = trim((string)$path);
    if ($path === '' || preg_match('#^(?:[a-z]+:)?//#i', $path)) return '';
    $path = preg_replace('#^(?:\.\./)+#', '', str_replace('\\', '/', $path));
    return '../' . ltrim($path, '/');
};

$error = '';
$reports = [];

if ($sessionId <= 0) {
    $error = 'Select an academic session to view cumulative results.';
} elseif (count($selectedTerms) < 2) {
    $error = 'Select at least 2 terms to generate a cumulative session result.';
} elseif ($allInClass && $classId > 0) {
    $students = cumulativeResultStudents($mysqli, $sessionId, $classId, $selectedTerms, $approvedOnly);
    foreach ($students as $student) {
        $sheet = cumulativeResultSheetLoad($mysqli, (int)$student['id'], $sessionId, $selectedTerms, $classId, $approvedOnly);
        if ($sheet) $reports[] = $sheet;
    }
    if (!$reports) $error = 'No cumulative result sheets found for the selected class and terms.';
} elseif ($studentId > 0) {
    $sheet = cumulativeResultSheetLoad($mysqli, $studentId, $sessionId, $selectedTerms, $classId > 0 ? $classId : null, $approvedOnly);
    if ($sheet) {
        $reports[] = $sheet;
    } else {
        $error = 'No recorded scores found for this student in the selected session and terms.';
    }
} else {
    $error = 'Choose a student or print all class sheets.';
}

$termCount = count($selectedTerms);
$termQuery = implode('&', array_map(static fn(int $t): string => 'terms[]=' . $t, $selectedTerms));
$statusQuery = $approvedOnly ? '&status=approved' : '&status=all';
$backUrl = 'cumulative_results.php' . ($sessionId ? '?session_id=' . $sessionId . ($classId ? '&class_id=' . $classId : '') . '&' . $termQuery . $statusQuery : '');
$termsLabel = implode(' + ', array_map('cumulativeTermShortLabel', $selectedTerms));
$stampDate = date('M j, Y');

include '../includes/header.php';
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@600;700;800&family=Source+Sans+3:wght@400;600;700&display=swap" rel="stylesheet">
<style>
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
 --rc-line:#b9cee2;
 color:var(--rc-ink);
 font-family:"Source Sans 3","Segoe UI",system-ui,sans-serif;
}
.term-report-page .report-toolbar{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-bottom:1rem}
.term-report-page .report-toolbar h1{color:var(--rc-navy-deep);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-weight:800}
.term-report-page .cu-controls-bar{background:var(--rc-sky-soft);border:1px solid var(--rc-sky-border);border-left:4px solid var(--rc-navy);border-radius:10px;padding:.75rem 1rem;margin-bottom:1.1rem}
.term-report-page .cu-term-pill{display:inline-flex;align-items:center;gap:.35rem;padding:.3rem .65rem;border:1px solid #c3d8ec;border-radius:7px;background:#fff;font-size:.82rem;font-weight:600;cursor:pointer;user-select:none}
.term-report-page .cu-term-pill:has(input:checked){background:#e3f1fc;border-color:var(--rc-navy);color:var(--rc-navy-deep)}
.term-report-page .report-scroll-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
.term-report-page .report-paper{position:relative;isolation:isolate;box-sizing:border-box;width:100%;min-width:860px;max-width:980px;margin:0 auto 1.75rem;padding:1.35rem;background:#fff;border:1.5px solid var(--rc-sky-border);border-top:5px solid var(--rc-navy);border-radius:12px;box-shadow:0 12px 32px rgba(30,66,115,.09);overflow:hidden;display:flex;flex-direction:column}
.term-report-page .report-watermark{position:absolute;z-index:0;inset:18% 12%;display:flex;align-items:center;justify-content:center;pointer-events:none;opacity:.13}
.term-report-page .report-watermark img{display:block;width:100%;height:100%;max-width:100%;max-height:100%;object-fit:contain;margin:auto}
.term-report-page .report-content{position:relative;z-index:1;display:flex;flex-direction:column;flex:1 1 auto;min-height:100%}
.term-report-page .report-paper-toolbar{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;padding:.65rem .95rem;margin-bottom:.95rem;border-radius:9px;background:var(--rc-sky-soft);border:1px solid var(--rc-sky-border);border-left:4px solid var(--rc-navy);flex:0 0 auto}
.term-report-page .report-paper-toolbar strong{color:var(--rc-navy-deep);font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.94rem}
.term-report-page .report-brand{position:relative;flex:0 0 auto;overflow:hidden;display:grid;grid-template-columns:104px minmax(0,1fr) 104px;align-items:center;gap:1rem;padding:1rem 1.25rem;text-align:center;color:#fff;background-color:#2f6aa8;background-image:linear-gradient(115deg,#214a80 0%,#2f6aa8 55%,#4aa1db 100%);border:0;border-bottom:4.5px solid var(--rc-sky-bright);border-radius:8px 8px 0 0}
.term-report-page .report-brand::before{content:"";position:absolute;right:-40px;top:-45px;width:210px;height:150px;border-radius:50%;background:radial-gradient(circle,rgba(125,216,250,.28) 0%,rgba(41,176,232,.08) 55%,transparent 75%);pointer-events:none}
.term-report-page .report-brand::after{content:"";position:absolute;left:-30px;bottom:-55px;width:180px;height:120px;border-radius:50%;background:radial-gradient(circle,rgba(41,176,232,.22) 0%,transparent 72%);pointer-events:none}
.term-report-page .report-brand>div{position:relative;z-index:1;display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:0}
.term-report-page .report-brand img.report-logo{display:block;max-width:100px;max-height:86px;width:auto;height:auto;object-fit:contain;border:0;border-radius:0;background:transparent;padding:0;box-shadow:none}
.term-report-page .report-brand .student-photo{display:block;box-sizing:border-box;width:82px;height:94px;object-fit:cover;object-position:center;border:2.5px solid var(--rc-sky-bright);border-radius:8px;background:#fff;box-shadow:0 4px 14px rgba(5,18,38,.32)}
.term-report-page .report-brand .student-photo.is-default{object-fit:contain;padding:8px;background:#fff}
.term-report-page .school-name{font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:1.85rem;font-weight:800;line-height:1.1;letter-spacing:-.01em;margin:0;color:#fff;overflow-wrap:anywhere;text-shadow:0 1px 2px rgba(0,0,0,.18)}
.term-report-page .school-contact{font-size:.78rem;line-height:1.3;color:#e4f4ff;margin-top:.26rem;font-weight:500}
.term-report-page .report-title{display:inline-block;margin:.5rem 0 0;padding:.26rem 1rem;border-radius:999px;background:#1e76b8;border:1px solid #b6e8ff;color:#fff;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.74rem;font-weight:800;letter-spacing:.09em;text-transform:uppercase}

/* Session heading strip matching the attached layout */
.term-report-page .cumulative-heading-strip{flex:0 0 auto;display:flex;justify-content:center;align-items:baseline;gap:2.5rem;flex-wrap:wrap;margin:0;padding:.62rem 1rem;text-transform:uppercase;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:1.25rem;font-weight:800;letter-spacing:.035em;color:#112f56;background:linear-gradient(90deg,var(--rc-sky-tint) 0%,#f2f9fe 50%,var(--rc-sky-tint) 100%);border:1px solid var(--rc-sky-border);border-top:0;border-left:5px solid var(--rc-navy);border-right:5px solid var(--rc-navy);border-bottom:2px solid var(--rc-sky)}
.term-report-page .cumulative-heading-strip .cu-class-tag{font-size:1.25rem;font-weight:800;color:var(--rc-navy-deep)}

.term-report-page .report-meta{flex:0 0 auto;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));background:#f6fbff;border:1px solid var(--rc-sky-border);border-top:0;border-radius:0 0 8px 8px;overflow:hidden;margin-bottom:1rem}
.term-report-page .report-meta div{padding:.48rem .75rem;border-right:1px solid #d1e5f3;font-size:.88rem;font-weight:700;color:var(--rc-navy-deep)}
.term-report-page .report-meta div:last-child{border-right:0}
.term-report-page .report-meta strong{display:block;font-size:.64rem;font-weight:700;line-height:1.2;letter-spacing:.07em;text-transform:uppercase;color:#3471ab;margin-bottom:.14rem}

.term-report-page .report-main-body{flex:0 0 auto}

/* Cumulative table matching the attached reference screenshot */
.term-report-page .cumulative-table-wrap{border:1px solid #9bb6d1;border-radius:3px;overflow:hidden;background:transparent}
.term-report-page .cumulative-table{position:relative;z-index:2;width:100%;border-collapse:collapse;table-layout:fixed;margin:0;background:transparent}
.term-report-page .cumulative-table th,.term-report-page .cumulative-table td{box-sizing:border-box;border:1px solid #a9bfd4;padding:.46rem .5rem;vertical-align:middle;line-height:1.25}
.term-report-page .cumulative-table thead th{background:#d4e3fc;color:#112f56;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.74rem;font-weight:800;letter-spacing:.03em;text-transform:uppercase;text-align:left;border-bottom:1.5px solid #6e94be}
.term-report-page .cumulative-table thead th.num-col,.term-report-page .cumulative-table thead th.grd-col{text-align:center}
.term-report-page .cumulative-table tbody tr td{background:rgba(255,255,255,.52);font-size:.86rem;color:#132a45;font-variant-numeric:tabular-nums}
.term-report-page .cumulative-table tbody tr:nth-child(even) td{background:rgba(229,237,247,.52)}
.term-report-page .cumulative-table tbody td.subject-col{font-weight:600;text-transform:uppercase;color:#132a45;overflow-wrap:anywhere}
.term-report-page .cumulative-table tbody td.num-col{text-align:left;padding-left:.65rem;white-space:nowrap}
.term-report-page .cumulative-table tbody td.grd-col{text-align:left;padding-left:.65rem;font-weight:700;color:#163861;white-space:nowrap}
.term-report-page .cumulative-table tbody td.avg-col{font-weight:700;color:#0e305a;background:rgba(216,232,250,.48)!important}
.term-report-page .cumulative-table tbody tr:nth-child(even) td.avg-col{background:rgba(202,223,247,.55)!important}
.term-report-page .cumulative-table tbody td.is-empty{color:#7c90a5}

.term-report-page .report-summary{flex:0 0 auto;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));margin-top:.85rem;border:1px solid var(--rc-sky-border);border-left:4px solid var(--rc-navy);border-radius:6px;overflow:hidden;background:rgba(247,251,255,.72)}
.term-report-page .report-summary div{padding:.55rem .65rem;border-right:1px solid #d5e6f3;text-align:center;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.94rem;font-weight:800;color:var(--rc-navy-deep);font-variant-numeric:tabular-nums}
.term-report-page .report-summary div:last-child{border-right:0}
.term-report-page .report-summary strong{display:block;font-family:"Source Sans 3","Segoe UI",sans-serif;font-size:.62rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#3471ab;margin-bottom:.12rem}
.term-report-page .report-summary div.summary-highlight{background:rgba(224,240,253,.72)}

.term-report-page .cu-note{flex:0 0 auto;margin-top:.5rem;font-size:.74rem;color:var(--rc-muted)}

/* Bottom stamp + signature + date matching report card */
.term-report-page .report-bottom{clear:both;flex:0 0 auto;margin-top:auto;padding-top:.9rem}
.term-report-page .report-approval-assets{display:flex;justify-content:flex-end;align-items:flex-end;gap:1.25rem;min-height:0}
.term-report-page .report-approval-assets.is-empty{min-height:0}
.term-report-page .report-stamp-box{position:relative;display:inline-block;width:250px;max-width:100%;line-height:0;flex:0 0 auto}
.term-report-page .report-approval-assets .report-stamp-box img.report-stamp{display:block;width:100%;height:auto;max-width:none;max-height:none;object-fit:contain}
.term-report-page .report-stamp-date{position:absolute;left:22%;right:7%;bottom:29.8%;font-family:"Plus Jakarta Sans","Segoe UI",Arial,sans-serif;font-size:14px;font-weight:800;line-height:1;letter-spacing:.025em;color:#234b7d;white-space:nowrap;overflow:hidden;text-overflow:clip;pointer-events:none;z-index:2}
.term-report-page .report-approval-assets .report-stamp-box img.report-stamp-signature{position:absolute;left:23%;bottom:12%;width:50%;height:16%;max-width:none;max-height:none;object-fit:contain;object-position:left center;mix-blend-mode:multiply;pointer-events:none;z-index:3}
.term-report-page .report-authority-signature{display:flex;align-items:center;gap:.55rem;padding:.4rem .6rem;border-top:1px dashed var(--rc-sky-border)}
.term-report-page .report-authority-signature img{display:block;max-width:110px;max-height:46px;object-fit:contain;mix-blend-mode:multiply}
.term-report-page .report-approval-label{font-size:.7rem;font-weight:700;color:var(--rc-navy);white-space:nowrap}
.term-report-page .report-footer{clear:both;margin-top:.85rem;padding:.5rem .8rem;text-align:center;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.72rem;font-weight:600;letter-spacing:.03em;color:var(--rc-navy-deep);background:var(--rc-sky-soft);border-top:2.5px solid var(--rc-navy);border-radius:0 0 7px 7px}
.term-report-page .report-footer .footer-dot{color:var(--rc-sky);margin:0 .35rem;font-weight:800}

@page{size:A4 portrait;margin:5mm}
@media print{
 html,body{margin:0!important;background:#fff!important}
 .term-report-page .report-paper,.term-report-page .report-paper *{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}
 .term-report-page{padding:0!important;width:100%!important;max-width:none!important}
 .term-report-page .report-scroll-wrap{width:100%!important;overflow:visible!important;margin:0!important;padding:0!important}
 .term-report-page .report-toolbar,.term-report-page .cu-controls-bar,.term-report-page .report-paper-toolbar,.term-report-page .no-print,.navbar,nav,footer{display:none!important}
 .term-report-page .report-paper{position:relative;display:flex;flex-direction:column;width:100%;min-width:0;height:auto;min-height:285mm;max-width:none;margin:0;padding:3mm;box-sizing:border-box;border:1.25px solid #2a5b9a;border-top:3.5px solid #214a80;border-radius:0;box-shadow:none;break-inside:avoid;page-break-inside:avoid;overflow:visible}
 .term-report-page .report-watermark{position:absolute;z-index:0;inset:20% 12%;opacity:.14}
 .term-report-page .report-content{display:flex;flex-direction:column;flex:1 1 auto;min-height:100%;width:100%}
 .term-report-page .report-brand{flex:0 0 auto;grid-template-columns:22mm minmax(0,1fr) 22mm;gap:2.8mm;padding:2.8mm 3.2mm;border-radius:3px 3px 0 0;border-bottom:3px solid #4dbdf0}
 .term-report-page .report-brand img.report-logo{max-width:22mm;max-height:19mm}
 .term-report-page .report-brand .student-photo{width:18mm;height:21mm;border-width:1.5px;border-radius:4px;box-shadow:none}
 .term-report-page .school-name{font-size:var(--school-name-print-size,17pt);line-height:1.06;text-shadow:none}
 .term-report-page .school-contact{font-size:6.5pt;margin-top:.6mm;line-height:1.2}
 .term-report-page .report-title{font-size:6.8pt;margin-top:1.2mm;padding:.65mm 3mm}
 .term-report-page .cumulative-heading-strip{flex:0 0 auto;font-size:12pt;padding:2mm 3mm;gap:8mm;border-left-width:4px;border-right-width:4px;border-bottom-width:1.5px}
 .term-report-page .cumulative-heading-strip .cu-class-tag{font-size:12pt}
 .term-report-page .report-meta{flex:0 0 auto;margin-bottom:3mm;border-radius:0 0 4px 4px}
 .term-report-page .report-meta div{padding:1.6mm 2.2mm;font-size:8pt}
 .term-report-page .report-meta strong{font-size:5.6pt;margin-bottom:.3mm}
 .term-report-page .cumulative-table th,.term-report-page .cumulative-table td{padding:2mm 2.2mm;border-width:.75pt;line-height:1.2}
 .term-report-page .cumulative-table thead th{font-size:6.6pt;border-bottom-width:1.2pt}
 .term-report-page .cumulative-table tbody tr td{font-size:7.6pt}
 .term-report-page .cumulative-table tbody td.num-col,.term-report-page .cumulative-table tbody td.grd-col{padding-left:2.4mm}
 .term-report-page .report-paper.has-many-subjects .cumulative-table th,.term-report-page .report-paper.has-many-subjects .cumulative-table td{padding:1.15mm 1.8mm}
 .term-report-page .report-paper.has-many-subjects .cumulative-table tbody tr td{font-size:7pt}
 .term-report-page .report-paper.has-very-many-subjects .cumulative-table th,.term-report-page .report-paper.has-very-many-subjects .cumulative-table td{padding:.75mm 1.5mm}
 .term-report-page .report-paper.has-very-many-subjects .cumulative-table tbody tr td{font-size:6.5pt}
 .term-report-page .report-summary{flex:0 0 auto;margin-top:3mm;border-radius:3px}
 .term-report-page .report-summary div{padding:1.8mm 2mm;font-size:8.2pt}
 .term-report-page .report-summary strong{font-size:5.3pt}
 .term-report-page .cu-note{font-size:6pt;margin-top:1.5mm}
 .term-report-page .report-bottom{flex:0 0 auto;margin-top:auto;padding-top:3mm}
 .term-report-page .report-stamp-box{width:54mm}
 .term-report-page .report-stamp-date{font-size:8.7pt}
 .term-report-page .report-paper.has-many-subjects .report-stamp-box{width:46mm}
 .term-report-page .report-paper.has-many-subjects .report-stamp-date{font-size:7.4pt}
 .term-report-page .report-paper.has-very-many-subjects .report-stamp-box{width:38mm}
 .term-report-page .report-paper.has-very-many-subjects .report-stamp-date{font-size:6.2pt}
 .term-report-page .report-footer{font-size:6.4pt;margin-top:2.5mm;padding:1.5mm 2.2mm;border-radius:0 0 3px 3px}
 body.print-one .term-report-page .report-paper:not(.print-active){display:none!important}
}
body.print-one .term-report-page .report-paper:not(.print-active){display:none}
</style>

<main class="container-fluid py-4 term-report-page">
    <div class="report-toolbar no-print">
        <div>
            <h1 class="h3 mb-1">Session Cumulative Result<?php echo count($reports) > 1 ? ' Sheets' : ' Sheet'; ?></h1>
            <p class="text-muted mb-0"><?php echo htmlspecialchars($termsLabel); ?> &middot; Admin view</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($reports): ?>
                <button type="button" class="btn btn-primary" onclick="printAllCumulative()"><i class="fas fa-print me-1"></i> Print / Save PDF<?php echo count($reports) > 1 ? ' (All ' . count($reports) . ')' : ''; ?></button>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="<?php echo htmlspecialchars($backUrl); ?>"><i class="fas fa-arrow-left me-1"></i> Back to Cumulative Results</a>
        </div>
    </div>

    <?php if (!$error && ($studentId > 0 || ($allInClass && $classId > 0))): ?>
        <form method="get" class="cu-controls-bar no-print d-flex align-items-center justify-content-between flex-wrap gap-3" id="cu-switch-form">
            <input type="hidden" name="session_id" value="<?php echo $sessionId; ?>">
            <?php if ($classId > 0): ?><input type="hidden" name="class_id" value="<?php echo $classId; ?>"><?php endif; ?>
            <?php if ($allInClass): ?><input type="hidden" name="all" value="1"><?php else: ?><input type="hidden" name="student_id" value="<?php echo $studentId; ?>"><?php endif; ?>
            <input type="hidden" name="status" value="<?php echo $approvedOnly ? 'approved' : 'all'; ?>">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <span class="small fw-bold text-uppercase text-muted me-1">Terms:</span>
                <?php for ($t = 1; $t <= 3; $t++): ?>
                    <label class="cu-term-pill">
                        <input class="form-check-input m-0" type="checkbox" name="terms[]" value="<?php echo $t; ?>" <?php echo in_array($t, $selectedTerms, true) ? 'checked' : ''; ?>>
                        <span><?php echo htmlspecialchars(cumulativeTermShortLabel($t)); ?></span>
                    </label>
                <?php endfor; ?>
                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="fas fa-sync-alt me-1"></i> Update</button>
            </div>
            <div class="small text-muted">
                Averages divide only by selected terms where a score is recorded.
            </div>
        </form>
        <div class="alert alert-warning d-none no-print" id="cu-switch-error" role="alert">
            Select at least 2 terms to display the cumulative result sheet.
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-warning"><?php echo htmlspecialchars($error); ?></div>
    <?php else: foreach ($reports as $index => $report):
        $reportId = 'cumulative-report-' . $index;
        $subjectCount = count($report['subjects']);
        $densityClasses = [];
        if ($subjectCount > 24) {
            $densityClasses[] = 'has-many-subjects';
            $densityClasses[] = 'has-very-many-subjects';
        } elseif ($subjectCount > 17) {
            $densityClasses[] = 'has-many-subjects';
        }
        $densityClassAttr = $densityClasses ? ' ' . implode(' ', $densityClasses) : '';
        $schoolNameLength = max(1, function_exists('mb_strlen') ? mb_strlen($report['school']['name']) : strlen($report['school']['name']));
        $schoolNamePrintSize = min(17, max(10, 17 * 32 / $schoolNameLength));

        $logo = $assetUrl($report['school']['logo_path']);
        $defaultPhoto = '../assets/images/default-passport.png';
        $rawPhoto = $assetUrl($report['student']['passport']);
        $photoFile = $rawPhoto !== '' ? __DIR__ . '/' . $rawPhoto : '';
        $hasPhoto = $rawPhoto !== '' && is_file($photoFile);
        $photo = $hasPhoto ? $rawPhoto : $defaultPhoto;

        $signature = $assetUrl($report['school']['signatory_signature_path']);
        $principalSignature = $assetUrl($report['school']['principal_signature_path']);
        $stamp = $assetUrl($report['school']['stamp_path']);
        $stampSignature = $principalSignature !== '' ? $principalSignature : $signature;
        $showSeparateSignature = $stamp === '' && $stampSignature !== '';

        // Column widths matching attached screenshot (SUBJECT widest, equal TERM/GRD pairs + AVERAGE/GRD)
        $subjectWidth = $termCount === 3 ? 28 : 34;
        $scoreColWidth = $termCount === 3 ? 9.5 : 12;
        $gradeColWidth = $termCount === 3 ? 8.5 : 10;
        $avgColWidth = $termCount === 3 ? 10 : 12;
        $avgGrdWidth = $termCount === 3 ? 8 : 10;
    ?>
        <div class="report-scroll-wrap">
            <article class="report-paper<?php echo $densityClassAttr; ?>" id="<?php echo $reportId; ?>">
                <?php if ($logo): ?><div class="report-watermark" aria-hidden="true"><img src="<?php echo htmlspecialchars($logo); ?>" alt=""></div><?php endif; ?>
                <div class="report-content">
                    <div class="report-paper-toolbar no-print">
                        <div>
                            <strong><?php echo htmlspecialchars($report['student']['name']); ?></strong>
                            <span class="text-muted mx-1">&middot;</span>
                            <span class="small text-muted"><?php echo htmlspecialchars($report['class']); ?> &middot; <?php echo htmlspecialchars($report['session']); ?> &middot; <?php echo htmlspecialchars($termsLabel); ?></span>
                            <?php if ($report['has_unreleased']): ?>
                                <span class="badge bg-warning text-dark ms-2">Includes draft/submitted scores</span>
                            <?php endif; ?>
                        </div>
                        <button type="button" class="btn btn-sm btn-primary" onclick="printSingleCumulative('<?php echo $reportId; ?>')"><i class="fas fa-print me-1"></i> Print this sheet</button>
                    </div>

                    <header class="report-brand">
                        <div><?php if ($logo): ?><img class="report-logo" src="<?php echo htmlspecialchars($logo); ?>" alt="School logo"><?php endif; ?></div>
                        <div>
                            <h2 class="school-name" style="--school-name-print-size:<?php echo number_format($schoolNamePrintSize, 1, '.', ''); ?>pt"><?php echo htmlspecialchars($report['school']['name']); ?></h2>
                            <div class="school-contact">
                                <?php if ($report['school']['address'] !== ''): ?><div><?php echo htmlspecialchars($report['school']['address']); ?></div><?php endif; ?>
                                <?php if ($report['school']['phone'] !== ''): ?><div><?php echo htmlspecialchars($report['school']['phone']); ?></div><?php endif; ?>
                            </div>
                            <div class="report-title">CUMULATIVE ACADEMIC RESULT SHEET</div>
                        </div>
                        <div><img class="student-photo<?php echo $hasPhoto ? '' : ' is-default'; ?>" src="<?php echo htmlspecialchars($photo); ?>" alt="Student photograph" onerror="if(!this.dataset.fallback){this.dataset.fallback='1';this.src='<?php echo $defaultPhoto; ?>';this.classList.add('is-default');}"></div>
                    </header>

                    <div class="cumulative-heading-strip">
                        <span>SESSION: <?php echo htmlspecialchars($report['session']); ?> ACADEMIC SESSION</span>
                        <span class="cu-class-tag"><?php echo htmlspecialchars($report['class']); ?></span>
                    </div>

                    <section class="report-meta" aria-label="Student summary">
                        <div><strong>Student Name</strong><?php echo htmlspecialchars($report['student']['name']); ?></div>
                        <div><strong>Admission Number</strong><?php echo htmlspecialchars($report['student']['admission_number']); ?></div>
                        <div><strong>Terms Covered</strong><?php echo htmlspecialchars($termsLabel); ?></div>
                        <div><strong>Printed</strong><?php echo htmlspecialchars($stampDate); ?></div>
                    </section>

                    <div class="report-main-body">
                        <div class="cumulative-table-wrap">
                            <table class="cumulative-table">
                                <colgroup>
                                    <col style="width:<?php echo $subjectWidth; ?>%">
                                    <?php foreach ($report['terms'] as $_t): ?>
                                        <col style="width:<?php echo $scoreColWidth; ?>%">
                                        <col style="width:<?php echo $gradeColWidth; ?>%">
                                    <?php endforeach; ?>
                                    <col style="width:<?php echo $avgColWidth; ?>%">
                                    <col style="width:<?php echo $avgGrdWidth; ?>%">
                                </colgroup>
                                <thead>
                                    <tr>
                                        <th>SUBJECT</th>
                                        <?php foreach ($report['terms'] as $t): ?>
                                            <th class="num-col"><?php echo htmlspecialchars(cumulativeTermHeader($t)); ?></th>
                                            <th class="grd-col">GRD</th>
                                        <?php endforeach; ?>
                                        <th class="num-col">AVERAGE</th>
                                        <th class="grd-col">GRD</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($report['subjects'] as $subject): ?>
                                        <tr>
                                            <td class="subject-col"><?php echo htmlspecialchars($subject['name']); ?></td>
                                            <?php foreach ($report['terms'] as $t): $termEntry = $subject['terms'][$t] ?? null; ?>
                                                <?php if ($termEntry !== null): ?>
                                                    <td class="num-col"><?php echo htmlspecialchars(cumulativeFormatTermScore((float)$termEntry['score'])); ?></td>
                                                    <td class="grd-col"><?php echo htmlspecialchars($termEntry['grade'] !== '' ? $termEntry['grade'] : '-'); ?></td>
                                                <?php else: ?>
                                                    <td class="num-col is-empty">-</td>
                                                    <td class="grd-col is-empty">-</td>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                            <td class="num-col avg-col"><?php echo $subject['average'] !== null ? number_format((float)$subject['average'], 2) : '-'; ?></td>
                                            <td class="grd-col avg-col"><?php echo htmlspecialchars($subject['average_grade'] !== '' ? $subject['average_grade'] : '-'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <section class="report-summary" aria-label="Session cumulative summary">
                            <div><strong>Overall Average</strong><?php echo $report['summary']['overall_average'] !== null ? number_format((float)$report['summary']['overall_average'], 2) . '%' : '-'; ?></div>
                            <div class="summary-highlight"><strong>Overall Grade</strong><?php echo htmlspecialchars($report['summary']['overall_grade'] ?: '-'); ?></div>
                            <div><strong>Subjects Reported</strong><?php echo (int)$report['summary']['subjects']; ?></div>
                            <div><strong>Terms Included</strong><?php echo count($report['terms']); ?> (<?php echo implode(', ', array_map(static fn(int $t): string => 'T' . $t, $report['terms'])); ?>)</div>
                        </section>

                        <div class="cu-note">Note: Each subject average is calculated using only the selected term(s) with recorded scores.</div>
                    </div>

                    <div class="report-bottom">
                        <div class="report-approval-assets<?php echo ($stamp === '' && !$showSeparateSignature) ? ' is-empty' : ''; ?>" aria-label="School stamp and signature">
                            <?php if ($stamp !== ''): ?>
                                <div class="report-stamp-box">
                                    <img class="report-stamp" src="<?php echo htmlspecialchars($stamp); ?>" alt="School stamp">
                                    <span class="report-stamp-date"><?php echo htmlspecialchars($stampDate); ?></span>
                                    <?php if ($stampSignature !== ''): ?>
                                        <img class="report-stamp-signature" src="<?php echo htmlspecialchars($stampSignature); ?>" alt="Principal signature">
                                    <?php endif; ?>
                                </div>
                            <?php elseif ($showSeparateSignature): ?>
                                <div class="report-authority-signature">
                                    <span class="report-approval-label"><?php echo htmlspecialchars($report['signatory']['title']); ?> signature:</span>
                                    <img src="<?php echo htmlspecialchars($stampSignature); ?>" alt="Signature">
                                    <span class="report-approval-label ms-2">Date: <?php echo htmlspecialchars($stampDate); ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="report-footer"><?php echo htmlspecialchars($report['school']['name']); ?><span class="footer-dot">&bull;</span><?php echo htmlspecialchars($report['session']); ?><span class="footer-dot">&bull;</span>Cumulative Result (<?php echo htmlspecialchars($termsLabel); ?>)</div>
                    </div>
                </div>
            </article>
        </div>
    <?php endforeach; endif; ?>
</main>
<script>
document.getElementById('cu-switch-form')?.addEventListener('submit', function (e) {
    const checked = this.querySelectorAll('input[name="terms[]"]:checked').length;
    const err = document.getElementById('cu-switch-error');
    if (checked < 2) {
        e.preventDefault();
        err?.classList.remove('d-none');
        window.AppNotifications?.show('Select at least 2 terms to display the cumulative result sheet.', { type: 'warning', title: 'Please check' });
    } else {
        err?.classList.add('d-none');
    }
});
function printSingleCumulative(id) {
    document.body.classList.add('print-one');
    document.querySelectorAll('.report-paper').forEach(function (paper) {
        paper.classList.toggle('print-active', paper.id === id);
    });
    window.print();
}
function printAllCumulative() {
    document.body.classList.remove('print-one');
    document.querySelectorAll('.report-paper').forEach(function (paper) {
        paper.classList.remove('print-active');
    });
    window.print();
}
window.addEventListener('afterprint', function () {
    document.body.classList.remove('print-one');
    document.querySelectorAll('.report-paper').forEach(function (paper) {
        paper.classList.remove('print-active');
    });
});
</script>
<link rel="stylesheet" href="../assets/css/school-report-print.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/school-report-print.css'); ?>">
<script src="../assets/js/school-report-print.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/school-report-print.js'); ?>"></script>
<?php include '../includes/footer.php'; ?>
