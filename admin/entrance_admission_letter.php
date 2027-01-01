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

$data = entranceAdmissionLoadNotificationData($db, $applicationId);
if (!$data || ($data['app']['application_status'] ?? '') !== 'admitted') {
    http_response_code(404);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Admission Notification Unavailable</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body class="bg-light">
        <main class="container py-5">
            <div class="card mx-auto shadow-sm border-0" style="max-width:560px;border-radius:16px;">
                <div class="card-body p-4 text-center">
                    <h1 class="h4 fw-bold mb-2">Notification Not Ready</h1>
                    <p class="text-muted mb-4">This candidate has not been admitted yet. Admit the candidate with their assigned class to generate the Notification of Admission letter.</p>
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
$settings = $data['settings'];
$sessionName = $data['academic_session'];
$p = $data['pronouns'];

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

$schoolNameRaw = trim((string)($app['school_name'] ?: getSchoolName()));
$schoolNameProse = entranceRecommendationTitleName($schoolNameRaw);
$schoolNameProse = preg_replace('/^Fama\b/i', 'FAMA', $schoolNameProse);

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

$studentNameUpper = strtoupper(trim((string)$app['student_name']));
$admittedClassName = trim((string)$app['admitted_class_name']);

// Letter & stamp dates (defaults to reviewed_at or today in WAT; editable from toolbar)
$tz = examScheduleTimezone();
$rawDateInput = trim((string)($_GET['date'] ?? ''));
if ($rawDateInput !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDateInput)) {
    $dateInputValue = $rawDateInput;
} elseif (!empty($app['reviewed_at'])) {
    try {
        $dateInputValue = (new DateTimeImmutable((string)$app['reviewed_at'], $tz))->format('Y-m-d');
    } catch (Throwable $e) {
        $dateInputValue = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    }
} else {
    $dateInputValue = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
}
$dateObj = new DateTimeImmutable($dateInputValue, $tz);
$formattedLetterDate = entranceRecommendationOrdinalDate($dateInputValue);
$stampDate = $dateObj->format('M j, Y');

// Parent greeting override (optional ?parent=...)
$parentInput = trim((string)($_GET['parent'] ?? ''));
$parentGreeting = $parentInput !== '' ? $parentInput : $data['default_parent_greeting'];
$location = $data['location'];

$bankName = $settings['bank_name'] !== '' ? $settings['bank_name'] : 'Jaiz bank';
$bankAccountName = $settings['bank_account_name'] !== '' ? $settings['bank_account_name'] : 'Fama Islamic International School';
$bankAccountNumber = $settings['bank_account_number'] !== '' ? $settings['bank_account_number'] : '0000102602';

$justAdmitted = (($_GET['admitted'] ?? '') === '1');
$recUrl = 'entrance_recommendation.php?application_id=' . $applicationId;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NOTIFICATION OF ADMISSION: <?php echo htmlspecialchars($studentNameUpper); ?></title>
    <?php echo schoolLetterheadFontsHtml(); ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        <?php echo schoolLetterheadCss(); ?>
        .adm-name-banner {
            font-family: "Roboto", "Segoe UI", sans-serif;
            font-size: 13pt;
            font-weight: 700;
            text-align: center;
            text-transform: uppercase;
            color: #111;
            margin: 6px 0 18px;
            letter-spacing: 0.02em;
        }
        .adm-name-banner .lbl {
            color: #1c2c46;
        }
        .adm-date-row {
            text-align: right;
            font-size: 10pt;
            font-weight: 500;
            color: #111;
            margin-bottom: 14px;
        }
        .adm-recipient {
            margin-bottom: 16px;
            line-height: 1.5;
            font-size: 10pt;
            color: #111;
        }
        .adm-subject-heading {
            font-family: "Roboto", "Segoe UI", sans-serif;
            font-size: 11.5pt;
            font-weight: 700;
            text-align: center;
            text-transform: uppercase;
            color: #00264d;
            letter-spacing: 0.03em;
            margin: 14px 0 18px;
        }
        .adm-body p {
            margin: 0 0 12px;
            font-size: 10pt;
            line-height: 1.6;
        }
        .adm-list {
            margin: 8px 0 22px;
            padding-left: 24px;
            font-size: 10pt;
            line-height: 1.6;
        }
        .adm-list li {
            margin-bottom: 13px;
            text-align: justify;
        }
        .adm-list li p {
            margin: 7px 0 0;
        }
        .adm-welcome {
            text-align: center;
            font-size: 10pt;
            color: #111;
            margin: 22px 0 14px;
        }
        .adm-congrats {
            font-size: 10.5pt;
            font-weight: 700;
            color: #00264d;
            margin: 8px 0 0;
        }
        .adm-principal-row {
            display: flex;
            justify-content: flex-end;
            align-items: flex-end;
            margin-top: 24px;
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .principal-stamp-wrap {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 3px;
        }
        .principal-label {
            font-family: "Roboto", "Segoe UI", sans-serif;
            font-size: 9.5pt;
            font-weight: 700;
            letter-spacing: 0.05em;
            color: #00264d;
            text-transform: uppercase;
        }
        @media print {
            .adm-name-banner { margin: 2px 0 12px; }
            .adm-date-row { margin-bottom: 10px; }
            .adm-recipient { margin-bottom: 12px; line-height: 1.4; }
            .adm-subject-heading { margin: 10px 0 12px; }
            .adm-body p { margin: 0 0 9px; font-size: 9.6pt; line-height: 1.48; }
            .adm-list { margin: 6px 0 14px; font-size: 9.6pt; line-height: 1.48; }
            .adm-list li { margin-bottom: 9px; }
            .adm-welcome { margin: 14px 0 8px; }
            .adm-principal-row { margin-top: 14px; }
        }
    </style>
</head>
<body class="lh-page">
    <?php if ($justAdmitted): ?>
        <div class="alert alert-success lh-admit-banner no-print d-flex align-items-center gap-2 shadow-sm">
            <i class="fas fa-check-circle fa-lg"></i>
            <div>
                <strong>Candidate admitted into <?php echo htmlspecialchars($admittedClassName); ?>.</strong>
                The printable Notification of Admission letter is ready below.
            </div>
        </div>
    <?php endif; ?>

    <div class="lh-toolbar no-print">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="entrance_admissions.php?tab=applications" class="btn btn-sm btn-outline-secondary">
                <i class="fas fa-arrow-left me-1"></i>Back
            </a>
            <span class="lh-status-chip" style="color:#087f5b;background:#e6f7f0;border:1px solid #087f5b33;">
                <i class="fas fa-check-circle"></i>
                Admitted: <?php echo htmlspecialchars($admittedClassName); ?>
            </span>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <form method="get" class="d-flex align-items-center gap-2 flex-wrap m-0">
                <input type="hidden" name="application_id" value="<?php echo $applicationId; ?>">
                <div class="d-flex align-items-center gap-1">
                    <label for="parentInput" class="small text-muted mb-0">Parent:</label>
                    <input type="text" id="parentInput" name="parent" value="<?php echo htmlspecialchars($parentGreeting); ?>" class="form-control form-control-sm" style="width:140px;" placeholder="e.g. Mr. Yahaya">
                </div>
                <div class="d-flex align-items-center gap-1">
                    <label for="letterDate" class="small text-muted mb-0">Date:</label>
                    <input type="date" id="letterDate" name="date" value="<?php echo htmlspecialchars($dateInputValue); ?>" class="form-control form-control-sm" style="width:auto;">
                </div>
                <button type="submit" class="btn btn-sm btn-outline-secondary">Update</button>
            </form>
            <a href="<?php echo htmlspecialchars($recUrl); ?>" class="btn btn-sm btn-outline-dark">
                <i class="fas fa-file-signature me-1"></i>Recommendation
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

            <?php schoolLetterheadRenderHeader($schoolNameRaw, $logoUrl, $rcNumber, 'NOTIFICATION OF ADMISSION'); ?>

            <main class="lh-body adm-body">
                <div class="adm-name-banner"><span class="lbl">NAME:</span> <?php echo htmlspecialchars($studentNameUpper); ?></div>

                <div class="adm-date-row"><?php echo htmlspecialchars($formattedLetterDate); ?></div>

                <div class="adm-recipient">
                    <div><?php echo htmlspecialchars(rtrim($parentGreeting, ',')); ?>,</div>
                    <div><?php echo htmlspecialchars($location); ?>.</div>
                    <div>Assalamu Alaikum Sir/Ma,</div>
                </div>

                <h2 class="adm-subject-heading">NOTIFICATION OF ADMISSION</h2>

                <p>We are pleased to inform you that your ward: <strong><?php echo htmlspecialchars($studentNameUpper); ?></strong>,</p>

                <ol class="adm-list">
                    <li>
                        Sequel to <?php echo htmlspecialchars($p['poss']); ?> performance at the <strong><?php echo htmlspecialchars($sessionName); ?></strong> Academic Session entrance assessment, the management is pleased to inform you that <?php echo htmlspecialchars($p['subj']); ?> has been offered admission into <strong><?php echo htmlspecialchars($admittedClassName); ?></strong> at <?php echo htmlspecialchars($schoolNameProse); ?>.
                    </li>
                    <li>
                        School fees should be paid into the school’s <strong><?php echo htmlspecialchars($bankName); ?></strong> account (Account Name: <strong><?php echo htmlspecialchars($bankAccountName); ?></strong>, Account Number <strong><?php echo htmlspecialchars($bankAccountNumber); ?></strong>).
                        <p>Make available evidence of payment to the school management in order to collect your receipt.</p>
                    </li>
                    <li>
                        That you agree to comply to school policies and guidelines.
                    </li>
                </ol>

                <p class="adm-welcome">We welcome you into the <?php echo htmlspecialchars($schoolNameProse); ?> family,</p>

                <p class="adm-congrats">Congratulations!</p>

                <div class="adm-principal-row">
                    <div class="principal-stamp-wrap">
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
                                <span class="report-approval-label"><?php echo htmlspecialchars($stampDate); ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="principal-label">PRINCIPAL</div>
                    </div>
                </div>
            </main>

            <?php schoolLetterheadRenderFooter($phoneLines, $schoolEmail, $schoolWebsite, $schoolAddress, $logoUrl); ?>
        </article>
    </div>
</body>
</html>
