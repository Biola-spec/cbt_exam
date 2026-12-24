<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
require_once '../includes/class_broadsheet.php';
requireLogin();
if (getUserRole() !== 'admin') { header('Location: ../login.php'); exit(); }

$mysqli = getDBConnection();
if (!$mysqli) die('Database connection failed.');

$sessions = cumulativeResultSessions($mysqli);
$selectedSession = (int)($_GET['session_id'] ?? 0);
if (!$selectedSession) {
    foreach ($sessions as $s) {
        if ((int)$s['is_current'] === 1) {
            $selectedSession = (int)$s['id'];
            break;
        }
    }
}
if (!$selectedSession && $sessions) $selectedSession = (int)$sessions[0]['id'];

$classes = cumulativeResultClasses($mysqli, $selectedSession);
$selectedClass = (int)($_GET['class_id'] ?? 0);
$validClassIds = array_map(static fn(array $c): int => (int)$c['id'], $classes);
if (!$selectedClass && $classes) {
    $selectedClass = (int)$classes[0]['id'];
} elseif ($selectedClass && !in_array($selectedClass, $validClassIds, true)) {
    $selectedClass = $classes ? (int)$classes[0]['id'] : 0;
}

$mode = ($_GET['mode'] ?? 'term') === 'cumulative' ? 'cumulative' : 'term';
$selectedTerm = max(1, min(3, (int)($_GET['term'] ?? 1)));
$hasTermsParam = isset($_GET['terms']);
$selectedTerms = $hasTermsParam ? cumulativeNormalizeTerms($_GET['terms']) : [1, 2, 3];
$approvedOnly = ($_GET['status'] ?? 'all') === 'approved';
$validationError = '';

if ($mode === 'cumulative' && $hasTermsParam && count($selectedTerms) < 2) {
    $validationError = 'Select at least 2 terms for a cumulative broadsheet.';
}

$broadsheet = null;
if ($validationError === '' && $selectedSession > 0 && $selectedClass > 0) {
    $broadsheet = classBroadsheetLoad($mysqli, $selectedSession, $selectedClass, $mode, $selectedTerm, $selectedTerms, $approvedOnly);
}

// Export CSV / Excel download when ?export=csv
if (($_GET['export'] ?? '') === 'csv' && $broadsheet) {
    $safeClass = preg_replace('/[^A-Za-z0-9_-]+/', '_', $broadsheet['class']);
    $safeSession = preg_replace('/[^A-Za-z0-9_-]+/', '_', $broadsheet['session']);
    $safeScope = $broadsheet['mode'] === 'term'
        ? 'Term' . $broadsheet['term']
        : 'Cumulative_' . implode('_', array_map(static fn(int $t): string => 'T' . $t, $broadsheet['terms']));
    $filename = "Broadsheet_{$safeClass}_{$safeScope}_{$safeSession}.csv";

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM for clean Excel opening
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [$broadsheet['school']['name'], '', 'Date:', $broadsheet['generated_at']]);
    fputcsv($out, ['Class Level:', $broadsheet['class'], 'Term and Session:', $broadsheet['term_session_label']]);
    fputcsv($out, [
        'No. of students:', $broadsheet['stats']['student_count'],
        'Class Average:', broadsheetFormatNumber($broadsheet['stats']['class_average']),
        'Highest Average in Class:', broadsheetFormatNumber($broadsheet['stats']['highest_average']),
        'Lowest Average in Class:', broadsheetFormatNumber($broadsheet['stats']['lowest_average']),
    ]);
    fputcsv($out, []);

    $headers = ['S/NO', 'Admission No.', 'Full Name'];
    foreach ($broadsheet['subjects'] as $subj) {
        $headers[] = $subj['short_label'] . ' (' . $subj['name'] . ')';
    }
    array_push($headers, 'No. of Subjects', 'TOTAL', 'Average', 'Position', 'Grade');
    fputcsv($out, $headers);

    foreach ($broadsheet['rows'] as $i => $row) {
        $csvRow = [$i + 1, $row['admission_number'], $row['full_name']];
        foreach ($broadsheet['subjects'] as $subj) {
            $val = $row['scores'][(int)$subj['id']] ?? null;
            $csvRow[] = $val === null ? '-' : broadsheetFormatNumber((float)$val);
        }
        array_push(
            $csvRow,
            $row['subject_count'],
            broadsheetFormatNumber((float)$row['total']),
            broadsheetFormatNumber((float)$row['average']),
            $row['position'],
            $row['grade']
        );
        fputcsv($out, $csvRow);
    }
    fclose($out);
    exit();
}

$assetUrl = static function (?string $path): string {
    $path = trim((string)$path);
    if ($path === '' || preg_match('#^(?:[a-z]+:)?//#i', $path)) return '';
    $path = preg_replace('#^(?:\.\./)+#', '', str_replace('\\', '/', $path));
    return '../' . ltrim($path, '/');
};

$exportQuery = $_GET;
$exportQuery['export'] = 'csv';
$csvUrl = 'class_broadsheet.php?' . http_build_query($exportQuery);

// Compute dynamic font size for many subjects so landscape A4 fits cleanly without overflowing horizontally
$subjectCount = $broadsheet ? count($broadsheet['subjects']) : 0;
$printFontSize = $subjectCount >= 18 ? '6.4pt' : ($subjectCount >= 14 ? '7pt' : ($subjectCount >= 10 ? '7.8pt' : '8.5pt'));
$printCellPad = $subjectCount >= 18 ? '3px 2px' : ($subjectCount >= 14 ? '4px 3px' : '5px 4px');

include '../includes/header.php';
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@600;700;800&family=Source+Sans+3:wght@400;600;700&display=swap" rel="stylesheet">
<style>
.broadsheet-page{--bs-ink:#1c2733;--bs-blue:#1765d1;--bs-navy:#2a5b9a;--bs-line:#d8dfe6;--bs-border:#dfe6ec;color:var(--bs-ink);font-family:"Source Sans 3","Segoe UI",system-ui,sans-serif}
.broadsheet-page .bs-toolbar-card{background:linear-gradient(120deg,#f2f9fe,#fff 65%,#e7f3fc);border:1px solid #d0e0f0;border-left:5px solid var(--bs-navy);border-radius:12px;padding:1.15rem 1.35rem}
.broadsheet-page .bs-kicker{font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:#2e6fb2}
.broadsheet-page h1{font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:1.5rem;font-weight:800;color:#1b3e6e;margin:.2rem 0}
.broadsheet-page .bs-filter{background:#fff;border:1px solid #d6e4f2;border-radius:12px;padding:1rem 1.25rem}
.broadsheet-page .term-check-pill{display:inline-flex;align-items:center;gap:.4rem;padding:.38rem .7rem;border:1px solid #c6daed;border-radius:7px;background:#f8fbff;font-weight:600;font-size:.84rem;cursor:pointer;user-select:none}
.broadsheet-page .term-check-pill:has(input:checked){background:#e3f1fc;border-color:var(--bs-navy);color:#1b3e6e}

/* Broadsheet white sheet matching the attached PDF */
.broadsheet-page .bs-sheet-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
.broadsheet-page .bs-sheet{background:#fff;border:1px solid #dce4ec;border-radius:10px;box-shadow:0 8px 26px rgba(24,48,79,.07);padding:1.5rem 1.75rem;min-width:1080px}
.broadsheet-page .bs-header{display:flex;justify-content:space-between;align-items:flex-end;gap:1.5rem;padding-bottom:.95rem;border-bottom:1px solid #e6ecf2;margin-bottom:.95rem}
.broadsheet-page .bs-brand{display:flex;flex-direction:column;align-items:flex-start;gap:.45rem}
.broadsheet-page .bs-logo{display:block;max-width:110px;max-height:84px;width:auto;height:auto;object-fit:contain;border:0;background:transparent}
.broadsheet-page .bs-school-name{font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:1.05rem;font-weight:800;letter-spacing:.01em;color:#111c26;text-transform:uppercase;margin:0}
.broadsheet-page .bs-date{text-align:right;font-size:.9rem;line-height:1.35;color:#1d2834;white-space:nowrap}
.broadsheet-page .bs-date-label{display:block;font-weight:600;color:#445261}
.broadsheet-page .bs-date-value{font-weight:700;color:#111c26}

.broadsheet-page .bs-meta-row{display:flex;flex-wrap:wrap;gap:.65rem 1.65rem;font-size:.9rem;margin-bottom:.75rem;color:#222f3c}
.broadsheet-page .bs-meta-row strong{color:var(--bs-blue);font-weight:700;margin-right:.25rem}

.broadsheet-page .bs-table-wrap{box-sizing:border-box;width:100%;border:1px solid #cfd8e1;border-radius:4px;overflow:hidden}
.broadsheet-page .bs-table{width:100%;border-collapse:collapse;margin:0;background:#fff;font-size:.82rem;line-height:1.25}
.broadsheet-page .bs-table th,.broadsheet-page .bs-table td{border:1px solid var(--bs-line);padding:.44rem .42rem;vertical-align:middle;box-sizing:border-box}
.broadsheet-page .bs-table thead th{background:#f8fafc;color:#1a2430;font-family:"Plus Jakarta Sans","Segoe UI",sans-serif;font-size:.76rem;font-weight:700;line-height:1.18;text-align:left;border-bottom:1.5px solid #cbd5e1;white-space:nowrap}
.broadsheet-page .bs-table thead th.bs-wrap-head{white-space:normal;min-width:64px}
.broadsheet-page .bs-table thead th.bs-subject-head{text-align:center;padding-left:.28rem;padding-right:.28rem}
.broadsheet-page .bs-table thead th.bs-num-head{text-align:center}
.broadsheet-page .bs-table tbody tr:nth-child(even) td{background:#fcfdfe}
.broadsheet-page .bs-table tbody tr:hover td{background:#f1f7fd}
.broadsheet-page .bs-table td.bs-sno{text-align:center;width:36px;color:#334155;font-variant-numeric:tabular-nums}
.broadsheet-page .bs-table td.bs-adm{white-space:nowrap;font-size:.78rem;color:#2d3c4c}
.broadsheet-page .bs-table td.bs-name{font-weight:600;color:#111c26;min-width:140px;overflow-wrap:break-word}
.broadsheet-page .bs-table td.bs-score{text-align:left;font-variant-numeric:tabular-nums;white-space:nowrap;color:#1d2834}
.broadsheet-page .bs-table td.bs-score.is-empty{color:#8fa0b2;text-align:center}
.broadsheet-page .bs-table td.bs-stat{text-align:left;font-variant-numeric:tabular-nums;white-space:nowrap;color:#162230;font-weight:600}
.broadsheet-page .bs-table td.bs-grade{font-weight:700;color:#163861;white-space:nowrap}
.broadsheet-page .bs-legend{margin-top:.8rem;padding-top:.55rem;border-top:1px dashed #d6e0ea;font-size:.72rem;color:#4a5a6a;line-height:1.45}
.broadsheet-page .bs-legend strong{color:#1b3e6e}

@page{size:A4 landscape;margin:7mm}
@media print{
 html,body{display:block!important;width:auto!important;height:auto!important;min-height:0!important;background:#fff!important;margin:0!important;padding:0!important;overflow:visible!important}
 .navbar,nav,footer,.admin-shared-sidebar,.admin-navigation-card,.system-toast-stack,.system-dialog-backdrop,.no-print,.broadsheet-page .bs-toolbar-card,.broadsheet-page .bs-filter{display:none!important}
 .admin-shared-layout,.admin-shared-content{display:block!important;width:100%!important;max-width:none!important;min-height:0!important;margin:0!important;padding:0!important;gap:0!important;background:#fff!important}
 .broadsheet-page,.broadsheet-page.container-fluid{display:block!important;padding:0!important;margin:0!important;width:100%!important;max-width:none!important}
 .broadsheet-page .bs-sheet-wrap{overflow:visible!important;width:100%!important;margin:0!important;padding:0!important}
 .broadsheet-page .bs-sheet{border:0!important;border-radius:0!important;box-shadow:none!important;padding:0!important;margin:0!important;min-width:0!important;width:100%!important;background:#fff!important}
 .broadsheet-page .bs-header{padding-bottom:3mm!important;margin-bottom:3mm!important}
 .broadsheet-page .bs-logo{max-width:26mm!important;max-height:19mm!important}
 .broadsheet-page .bs-school-name{font-size:10.5pt!important}
 .broadsheet-page .bs-date{font-size:8pt!important}
 .broadsheet-page .bs-meta-row{font-size:8pt!important;margin-bottom:2.2mm!important;gap:1.5mm 6mm!important}
 .broadsheet-page .bs-meta-row strong,.broadsheet-page .bs-table,.broadsheet-page .bs-table *{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}
 .broadsheet-page .bs-table-wrap{border-radius:0!important;overflow:visible!important}
 .broadsheet-page .bs-table{width:100%!important;font-size:<?php echo $printFontSize; ?>!important;line-height:1.18!important}
 .broadsheet-page .bs-table thead{display:table-header-group!important}
 .broadsheet-page .bs-table tr{break-inside:avoid!important;page-break-inside:avoid!important}
 .broadsheet-page .bs-table th,.broadsheet-page .bs-table td{padding:<?php echo $printCellPad; ?>!important;border-color:#cbd5e1!important}
 .broadsheet-page .bs-table thead th{font-size:<?php echo $printFontSize; ?>!important;background:#f8fafc!important}
 .broadsheet-page .bs-table thead th.bs-wrap-head{min-width:0!important}
 .broadsheet-page .bs-table td.bs-adm{font-size:inherit!important}
 .broadsheet-page .bs-table td.bs-name{min-width:0!important}
 .broadsheet-page .bs-legend{font-size:6.2pt!important;margin-top:2.5mm!important;padding-top:1.5mm!important}
}
</style>

<main class="container-fluid py-4 broadsheet-page">
    <header class="bs-toolbar-card d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3 no-print">
        <div>
            <div class="bs-kicker">Academic Reports · Admin Only</div>
            <h1>Class Broadsheet</h1>
            <p class="text-muted mb-0">View, print (landscape PDF), or download Excel/CSV master broadsheets for any term or cumulative session.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($broadsheet): ?>
                <a class="btn btn-outline-success" href="<?php echo htmlspecialchars($csvUrl); ?>"><i class="fas fa-file-csv me-1"></i> Download Excel (CSV)</a>
                <button type="button" class="btn btn-primary" onclick="window.print()"><i class="fas fa-file-pdf me-1"></i> Print / Save PDF</button>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="cumulative_results.php<?php echo $selectedSession ? '?session_id=' . $selectedSession . ($selectedClass ? '&class_id=' . $selectedClass : '') : ''; ?>"><i class="fas fa-layer-group me-1"></i> Cumulative Results</a>
            <a class="btn btn-outline-secondary" href="dashboard.php"><i class="fas fa-arrow-left me-1"></i> Admin Dashboard</a>
        </div>
    </header>

    <?php if (!$sessions): ?>
        <div class="alert alert-warning no-print">No academic sessions exist yet. Create a session in Term Results &amp; Release first.</div>
    <?php else: ?>
        <form method="get" class="bs-filter mb-4 no-print" id="broadsheet-filter-form">
            <div class="row g-3 align-items-end">
                <div class="col-md-2">
                    <label class="form-label fw-semibold" for="bs-session">Academic Session</label>
                    <select class="form-select" id="bs-session" name="session_id" onchange="this.form.submit()">
                        <?php foreach ($sessions as $s): ?>
                            <option value="<?php echo (int)$s['id']; ?>" <?php echo (int)$s['id'] === $selectedSession ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($s['name']); ?><?php echo (int)$s['is_current'] === 1 ? ' (Current)' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold" for="bs-class">Class</label>
                    <select class="form-select" id="bs-class" name="class_id" onchange="this.form.submit()">
                        <?php if (!$classes): ?>
                            <option value="0">No classes found</option>
                        <?php else: foreach ($classes as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>" <?php echo (int)$c['id'] === $selectedClass ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['name']); ?>
                            </option>
                        <?php endforeach; endif; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold" for="bs-mode">Broadsheet Type</label>
                    <select class="form-select" id="bs-mode" name="mode" onchange="toggleBroadsheetMode()">
                        <option value="term" <?php echo $mode === 'term' ? 'selected' : ''; ?>>Single Term</option>
                        <option value="cumulative" <?php echo $mode === 'cumulative' ? 'selected' : ''; ?>>Cumulative (2–3 Terms)</option>
                    </select>
                </div>
                <div class="col-md-3" id="bs-single-term-group"<?php echo $mode === 'cumulative' ? ' style="display:none"' : ''; ?>>
                    <label class="form-label fw-semibold" for="bs-term">Term</label>
                    <select class="form-select" id="bs-term" name="term">
                        <?php for ($t = 1; $t <= 3; $t++): ?>
                            <option value="<?php echo $t; ?>" <?php echo $t === $selectedTerm ? 'selected' : ''; ?>><?php echo htmlspecialchars(termLabel($t)); ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-md-3" id="bs-multi-term-group"<?php echo $mode !== 'cumulative' ? ' style="display:none"' : ''; ?>>
                    <span class="form-label fw-semibold d-block">Terms to Average</span>
                    <div class="d-flex flex-wrap gap-1">
                        <?php for ($t = 1; $t <= 3; $t++): ?>
                            <label class="term-check-pill">
                                <input class="form-check-input m-0" type="checkbox" name="terms[]" value="<?php echo $t; ?>" <?php echo in_array($t, $selectedTerms, true) ? 'checked' : ''; ?>>
                                <span>T<?php echo $t; ?></span>
                            </label>
                        <?php endfor; ?>
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold" for="bs-status">Score Status</label>
                    <select class="form-select" id="bs-status" name="status">
                        <option value="all" <?php echo !$approvedOnly ? 'selected' : ''; ?>>All recorded</option>
                        <option value="approved" <?php echo $approvedOnly ? 'selected' : ''; ?>>Approved only</option>
                    </select>
                </div>
                <div class="col-md-1">
                    <button class="btn btn-primary w-100" type="submit" title="Load broadsheet"><i class="fas fa-search"></i><span class="d-md-none ms-1">Load</span></button>
                </div>
            </div>
        </form>

        <?php if ($validationError): ?>
            <div class="alert alert-warning no-print"><?php echo htmlspecialchars($validationError); ?></div>
        <?php elseif (!$broadsheet): ?>
            <div class="alert alert-info no-print">
                No <?php echo $approvedOnly ? 'approved ' : 'recorded '; ?>term scores were found for this class, session, and selection yet.
            </div>
        <?php else: $logo = $assetUrl($broadsheet['school']['logo_path']); ?>
            <?php if ($broadsheet['has_unreleased']): ?>
                <div class="alert alert-warning py-2 mb-3 no-print">
                    <i class="fas fa-exclamation-triangle me-1"></i>
                    This broadsheet currently includes <strong>draft/submitted</strong> scores that have not yet been released to students.
                </div>
            <?php endif; ?>

            <div class="bs-sheet-wrap">
                <section class="bs-sheet" aria-label="Class Broadsheet">
                    <header class="bs-header">
                        <div class="bs-brand">
                            <?php if ($logo): ?><img class="bs-logo" src="<?php echo htmlspecialchars($logo); ?>" alt="School logo"><?php endif; ?>
                            <h2 class="bs-school-name"><?php echo htmlspecialchars($broadsheet['school']['name']); ?></h2>
                        </div>
                        <div class="bs-date">
                            <span class="bs-date-label">Date:</span>
                            <span class="bs-date-value"><?php echo htmlspecialchars($broadsheet['generated_at']); ?></span>
                        </div>
                    </header>

                    <div class="bs-meta-row">
                        <span><strong>Class Level:</strong> <?php echo htmlspecialchars($broadsheet['class']); ?></span>
                        <span><strong>Term and Session:</strong> <?php echo htmlspecialchars($broadsheet['term_session_label']); ?></span>
                    </div>
                    <div class="bs-meta-row">
                        <span><strong>No. of students:</strong> <?php echo (int)$broadsheet['stats']['student_count']; ?></span>
                        <span><strong>Class Average:</strong> <?php echo broadsheetFormatNumber($broadsheet['stats']['class_average']); ?></span>
                        <span><strong>Highest Average in Class:</strong> <?php echo broadsheetFormatNumber($broadsheet['stats']['highest_average']); ?></span>
                        <span><strong>Lowest Average in Class:</strong> <?php echo broadsheetFormatNumber($broadsheet['stats']['lowest_average']); ?></span>
                    </div>

                    <div class="bs-table-wrap">
                        <table class="bs-table">
                            <thead>
                                <tr>
                                    <th class="bs-num-head">S/NO</th>
                                    <th class="bs-wrap-head">Admission No.</th>
                                    <th>Full Name</th>
                                    <?php foreach ($broadsheet['subjects'] as $subj): ?>
                                        <th class="bs-subject-head" title="<?php echo htmlspecialchars($subj['name']); ?>"><?php echo htmlspecialchars($subj['short_label']); ?></th>
                                    <?php endforeach; ?>
                                    <th class="bs-wrap-head bs-num-head">No. of Subjects</th>
                                    <th class="bs-num-head">TOTAL</th>
                                    <th class="bs-num-head">Average</th>
                                    <th class="bs-num-head">Position</th>
                                    <th class="bs-num-head">Grade</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($broadsheet['rows'] as $i => $row): ?>
                                    <tr>
                                        <td class="bs-sno"><?php echo $i + 1; ?></td>
                                        <td class="bs-adm"><?php echo htmlspecialchars($row['admission_number']); ?></td>
                                        <td class="bs-name"><?php echo htmlspecialchars($row['full_name']); ?></td>
                                        <?php foreach ($broadsheet['subjects'] as $subj):
                                            $val = $row['scores'][(int)$subj['id']] ?? null;
                                        ?>
                                            <?php if ($val === null): ?>
                                                <td class="bs-score is-empty">_</td>
                                            <?php else: ?>
                                                <td class="bs-score"><?php echo htmlspecialchars(broadsheetFormatNumber((float)$val)); ?></td>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                        <td class="bs-stat"><?php echo (int)$row['subject_count']; ?></td>
                                        <td class="bs-stat"><?php echo htmlspecialchars(broadsheetFormatNumber((float)$row['total'])); ?></td>
                                        <td class="bs-stat"><?php echo htmlspecialchars(broadsheetFormatNumber((float)$row['average'])); ?></td>
                                        <td class="bs-stat"><?php echo htmlspecialchars($row['position']); ?></td>
                                        <td class="bs-grade"><?php echo htmlspecialchars($row['grade'] !== '' ? $row['grade'] : '-'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($broadsheet['subjects']): ?>
                        <div class="bs-legend">
                            <strong>Subject Key:</strong>
                            <?php echo implode(' &nbsp;&bull;&nbsp; ', array_map(
                                static fn(array $s): string => '<strong>' . htmlspecialchars($s['short_label']) . '</strong> = ' . htmlspecialchars($s['name']),
                                $broadsheet['subjects']
                            )); ?>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>
<script>
function toggleBroadsheetMode() {
    const mode = document.getElementById('bs-mode')?.value;
    const singleGroup = document.getElementById('bs-single-term-group');
    const multiGroup = document.getElementById('bs-multi-term-group');
    if (singleGroup) singleGroup.style.display = mode === 'cumulative' ? 'none' : '';
    if (multiGroup) multiGroup.style.display = mode === 'cumulative' ? '' : 'none';
}

document.getElementById('broadsheet-filter-form')?.addEventListener('submit', function (e) {
    const mode = document.getElementById('bs-mode')?.value;
    if (mode === 'cumulative') {
        const checked = this.querySelectorAll('input[name="terms[]"]:checked').length;
        if (checked < 2) {
            e.preventDefault();
            window.AppNotifications?.show('Select at least 2 terms for a cumulative broadsheet.', { type: 'warning', title: 'Please check' });
        }
    }
});
</script>
<?php include '../includes/footer.php'; ?>
