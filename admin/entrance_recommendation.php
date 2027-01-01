<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/entrance_recommendation.php';
require_once '../includes/school_letterhead.php';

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
if ($applicationId <= 0) {
    header('Location: entrance_admissions.php?tab=applications');
    exit();
}

$data = entranceRecommendationLoadApplicationData($db, $applicationId);
if (!$data) {
    http_response_code(404);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Recommendation Not Available</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body class="bg-light">
        <main class="container py-5">
            <div class="card mx-auto shadow-sm border-0" style="max-width:560px;border-radius:16px;">
                <div class="card-body p-4 text-center">
                    <h1 class="h4 fw-bold mb-2">Recommendation Not Ready</h1>
                    <p class="text-muted mb-4">This candidate does not have a submitted student entrance exam result yet.</p>
                    <a href="entrance_admissions.php?tab=applications" class="btn btn-primary">Back to Candidate Applications</a>
                </div>
            </div>
        </main>
    </body>
    </html>
    <?php
    exit();
}

$app = $data['app'];
$subjects = $data['subjects'];
$overallPct = $data['overall_percentage'];
$settings = $data['settings'];
$eval = $data['evaluation'];

// Resolve school image paths relative to /admin/.
$assetUrl = static function (?string $raw): string {
    $path = trim((string)$raw);
    if ($path === '' || preg_match('#^(?:[a-z]+:)?//#i', $path)) return '';
    $path = preg_replace('#^(?:\.\./)+#', '', str_replace('\\', '/', $path));
    $candidate = '../' . ltrim($path, '/');
    $disk = realpath(__DIR__ . '/' . $candidate) ?: '';
    return ($disk !== '' && is_file($disk)) ? $candidate : '';
};

$logoUrl = $assetUrl($app['logo_path'] ?? '');
$principalSigUrl = $assetUrl($app['principal_signature_path'] ?? '');
$stampUrl = $assetUrl($app['school_stamp_path'] ?? '');

$schoolName = trim((string)($app['school_name'] ?: getSchoolName()));
$rcNumber = $settings['rc_number'] !== '' ? $settings['rc_number'] : '953785';
$schoolEmail = $settings['school_email'] !== '' ? $settings['school_email'] : 'info@famaiis.sch.ng';
$schoolWebsite = $settings['school_website'] !== '' ? $settings['school_website'] : 'www.famaiis.com';
$schoolAddress = $settings['school_full_address'] !== ''
    ? $settings['school_full_address']
    : "No 4, A Close Musa Danjuma\nStreet, Off 69 Road, Gwarimpa\n2, Abuja.";

$phoneRaw = trim((string)($app['school_phone'] ?? ''));
$phoneLines = array_values(array_filter(array_map('trim', preg_split('/[,;\r\n]+/', $phoneRaw) ?: [])));
if (!$phoneLines) {
    $phoneLines = ['(234) 812 216 4788', '(234) 803 -382 6103'];
}

// Letter & stamp dates (defaults to today in WAT; admin can override via ?date=YYYY-MM-DD)
$rawDateInput = trim((string)($_GET['date'] ?? ''));
$tz = examScheduleTimezone();
if ($rawDateInput !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDateInput)) {
    $dateInputValue = $rawDateInput;
} else {
    $dateInputValue = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
}
$dateObj = new DateTimeImmutable($dateInputValue, $tz);
$formattedLetterDate = entranceRecommendationOrdinalDate($dateInputValue);
$stampDate = $dateObj->format('M j, Y');

$officerName = $settings['officer_name'] !== ''
    ? $settings['officer_name']
    : (trim((string)($app['assigned_teacher_name'] ?? '')) ?: 'Examination Officer');
$officerTitle = $settings['officer_title'] !== '' ? $settings['officer_title'] : 'Examination Officer';

$cutoffLabel = entranceRecommendationFmtPct($eval['direct_cutoff']);
$resultPdfUrl = 'entrance_result_view.php?application_id=' . $applicationId . '&pdf=1';
$qaUrl = 'entrance_result_view.php?application_id=' . $applicationId;

$statusColor = match ($eval['status']) {
    'direct' => '#087f5b',
    'intervention' => '#b45309',
    default => '#b91c1c',
};
$statusBg = match ($eval['status']) {
    'direct' => '#e6f7f0',
    'intervention' => '#fef3c7',
    default => '#fee2e2',
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($eval['headline']); ?></title>
    <?php echo schoolLetterheadFontsHtml(); ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        <?php echo schoolLetterheadCss(); ?>
        .rec-headline {
            font-family: "Roboto", "Segoe UI", sans-serif;
            font-size: 10.5pt;
            font-weight: 700;
            text-transform: uppercase;
            text-align: center;
            color: #00264d;
            margin: 0 0 6px;
            letter-spacing: 0.02em;
        }
        .rec-date-row {
            text-align: right;
            font-size: 10pt;
            font-weight: 500;
            color: #111;
            margin-bottom: 8px;
        }
        .rec-to {
            font-weight: 700;
            color: #00264d;
            margin-bottom: 8px;
        }
        .rec-body p {
            text-align: justify;
            margin: 0 0 9px;
            font-size: 10pt;
            line-height: 1.5;
        }
        .rec-section-heading {
            font-family: "Roboto", "Segoe UI", sans-serif;
            font-size: 10pt;
            font-weight: 700;
            color: #00264d;
            margin: 12px 0 5px;
        }
        .scores-table {
            width: 100%;
            border-collapse: collapse;
            margin: 6px 0 12px;
            font-family: "Roboto", "Segoe UI", sans-serif;
            font-size: 10pt;
        }
        .scores-table th,
        .scores-table td {
            border: 0.9pt solid #4b5563;
            padding: 7px 11px;
            text-align: left;
            color: #111;
        }
        .scores-table thead th {
            background: #e2e8f0;
            color: #00264d;
            font-weight: 700;
        }
        .scores-table th:nth-child(1), .scores-table td:nth-child(1) { width: 44%; }
        .scores-table th:nth-child(2), .scores-table td:nth-child(2) { width: 30%; font-variant-numeric: tabular-nums; }
        .scores-table th:nth-child(3), .scores-table td:nth-child(3) { width: 26%; font-variant-numeric: tabular-nums; }
        .scores-table tr.is-below td:nth-child(2) { color: #b91c1c; font-weight: 700; }
        .scores-table tr.is-pass td:nth-child(2) { color: #065f46; font-weight: 700; }
        .scores-table tr.total-row td { background: #f1f5f9; font-weight: 700; color: #00264d; }

        .rec-sign-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            gap: 24px;
            margin-top: 16px;
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .officer-sign {
            font-size: 10pt;
            line-height: 1.45;
            color: #111;
            padding-bottom: 6px;
        }
        .officer-sign .officer-name {
            font-weight: 700;
            color: #00264d;
        }
        .officer-sign .officer-role {
            color: #374151;
        }
        @media print {
            .rec-headline { margin: 0 0 4px; }
            .rec-date-row { margin-bottom: 6px; }
            .rec-to { margin-bottom: 6px; }
            .rec-body p { margin: 0 0 7px; font-size: 9.4pt; line-height: 1.42; }
            .rec-section-heading { margin: 8px 0 4px; }
            .scores-table { margin: 4px 0 9px; font-size: 9.4pt; }
            .scores-table th, .scores-table td { padding: 5px 9px; }
            .rec-sign-row { margin-top: 10px; }
        }
    </style>
</head>
<body class="lh-page">
    <div class="lh-toolbar no-print">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="entrance_admissions.php?tab=applications" class="btn btn-sm btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i>Back
            </a>
            <span class="lh-status-chip" style="color:<?php echo $statusColor; ?>;background:<?php echo $statusBg; ?>;border:1px solid <?php echo $statusColor; ?>33;">
                <i class="fas fa-<?php echo $eval['status'] === 'direct' ? 'check-circle' : ($eval['status'] === 'intervention' ? 'chalkboard-teacher' : 'level-down-alt'); ?>"></i>
                <?php echo htmlspecialchars($eval['label']); ?>
            </span>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <form method="get" class="d-flex align-items-center gap-1 m-0">
                <input type="hidden" name="application_id" value="<?php echo $applicationId; ?>">
                <label for="letterDate" class="small text-muted mb-0">Date:</label>
                <input type="date" id="letterDate" name="date" value="<?php echo htmlspecialchars($dateInputValue); ?>" class="form-control form-control-sm" style="width:auto;" onchange="this.form.submit()">
            </form>
            <a href="<?php echo htmlspecialchars($qaUrl); ?>" class="btn btn-sm btn-outline-primary">
                <i class="fas fa-list-check me-1"></i>Q &amp; A
            </a>
            <a href="<?php echo htmlspecialchars($resultPdfUrl); ?>" class="btn btn-sm btn-outline-success">
                <i class="fas fa-file-pdf me-1"></i>Result PDF
            </a>
            <button type="button" class="btn btn-sm btn-primary fw-semibold" onclick="window.print()">
                <i class="fas fa-print me-1"></i>Print / Save PDF
            </button>
        </div>
    </div>

    <div class="lh-scroll-wrap">
        <article class="lh-sheet">
            <?php if ($logoUrl !== ''): ?>
                <div class="lh-watermark" aria-hidden="true">
                    <img src="<?php echo htmlspecialchars($logoUrl); ?>" alt="">
                </div>
            <?php endif; ?>

            <?php schoolLetterheadRenderHeader($schoolName, $logoUrl, $rcNumber, 'ADMISSION RECOMMENDATION'); ?>

            <main class="lh-body rec-body">
                <h2 class="rec-headline"><?php echo htmlspecialchars($eval['headline']); ?></h2>
                <div class="rec-date-row"><?php echo htmlspecialchars($formattedLetterDate); ?></div>

                <div class="rec-to">To: The Principal,</div>

                <p><?php echo htmlspecialchars($eval['opening']); ?></p>

                <div class="rec-section-heading">Findings</div>
                <p><?php echo htmlspecialchars($eval['findings_intro']); ?></p>

                <table class="scores-table">
                    <thead>
                        <tr>
                            <th>Subject</th>
                            <th>Score</th>
                            <th>Cut-off Mark</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($subjects as $subj):
                            $pct = (float)$subj['percentage'];
                            $isBelow = $pct < $eval['direct_cutoff'];
                        ?>
                            <tr class="<?php echo $isBelow ? 'is-below' : 'is-pass'; ?>">
                                <td><?php echo htmlspecialchars($subj['subject_name']); ?></td>
                                <td><?php echo htmlspecialchars(entranceRecommendationFmtPct($pct)); ?></td>
                                <td><?php echo htmlspecialchars($cutoffLabel); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="total-row">
                            <td>Total</td>
                            <td><?php echo htmlspecialchars(entranceRecommendationFmtPct($overallPct)); ?></td>
                            <td><?php echo htmlspecialchars($cutoffLabel); ?></td>
                        </tr>
                    </tbody>
                </table>

                <div class="rec-section-heading">Recommendation</div>
                <?php foreach ($eval['recommendation_paragraphs'] as $para): ?>
                    <p><?php echo htmlspecialchars($para); ?></p>
                <?php endforeach; ?>

                <p style="margin-top:10px;">I respectfully submit this for your consideration and approval.</p>

                <div class="rec-sign-row">
                    <div class="officer-sign">
                        <div>Yours faithfully,</div>
                        <div style="height:26px;"></div>
                        <div class="officer-name"><?php echo htmlspecialchars($officerName); ?></div>
                        <div class="officer-role"><?php echo htmlspecialchars($officerTitle); ?></div>
                    </div>

                    <div aria-label="School stamp and principal signature">
                        <?php if ($stampUrl !== ''): ?>
                            <div class="report-stamp-box">
                                <img class="report-stamp" src="<?php echo htmlspecialchars($stampUrl); ?>" alt="School stamp">
                                <span class="report-stamp-date"><?php echo htmlspecialchars($stampDate); ?></span>
                                <?php if ($principalSigUrl !== ''): ?>
                                    <img class="report-stamp-signature" src="<?php echo htmlspecialchars($principalSigUrl); ?>" alt="Principal signature">
                                <?php endif; ?>
                            </div>
                        <?php elseif ($principalSigUrl !== ''): ?>
                            <div class="report-authority-signature">
                                <img src="<?php echo htmlspecialchars($principalSigUrl); ?>" alt="Principal signature">
                                <span class="report-approval-label">Principal &middot; <?php echo htmlspecialchars($stampDate); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </main>

            <?php schoolLetterheadRenderFooter($phoneLines, $schoolEmail, $schoolWebsite, $schoolAddress, $logoUrl); ?>
        </article>
    </div>
</body>
</html>
