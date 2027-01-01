<?php
/**
 * Shared exact school letterhead components (header, footer, fonts, and stamp CSS)
 * matching the official FAMA Islamic International School letterhead specification:
 * - School name: Poppins Bold, 56px ("FAMA") & 12px ("ISLAMIC INTERNATIONAL SCHOOL")
 * - Title banner / body: Roboto (10pt body)
 * - Unmodified raw school logo (no circular crop, no background removal, no border)
 * - Exact parallel diagonal cyan (#00b7ff) and navy (#00264d) SVG strokes
 * - Centered logo watermark
 * - Principal signature and date placed inside the school stamp box
 */

function schoolLetterheadCss(): string {
    return <<<'CSS'
:root {
    --lh-navy: #00264d;
    --lh-navy-bar: #1a335c;
    --lh-cyan: #00b7ff;
    --lh-cyan-text: #009fe3;
    --lh-ink: #111827;
}
* { box-sizing: border-box; }
body.lh-page {
    margin: 0;
    padding: 1.15rem 0.75rem 2.5rem;
    background: #e9eef5;
    color: var(--lh-ink);
    font-family: "Roboto", "Segoe UI", Arial, sans-serif;
    font-size: 10pt;
}

/* Non-print action toolbar */
.lh-toolbar {
    max-width: 210mm;
    margin: 0 auto 0.9rem;
    padding: 0.7rem 1rem;
    background: #fff;
    border: 1px solid #d4dde8;
    border-left: 4px solid var(--lh-navy);
    border-radius: 10px;
    box-shadow: 0 6px 18px rgba(0, 38, 77, 0.08);
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 0.65rem;
    font-family: "Roboto", "Segoe UI", sans-serif;
}
.lh-status-chip {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    padding: 0.28rem 0.72rem;
    border-radius: 999px;
    font-size: 0.78rem;
    font-weight: 700;
}
.lh-admit-banner {
    max-width: 210mm;
    margin: 0 auto 0.9rem;
}
.lh-scroll-wrap {
    width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}

/* Exact A4 sheet */
.lh-sheet {
    position: relative;
    isolation: isolate;
    width: 210mm;
    min-height: 297mm;
    margin: 0 auto;
    background: #fff;
    box-shadow: 0 12px 36px rgba(0, 38, 77, 0.16);
    overflow: hidden;
    display: flex;
    flex-direction: column;
    font-family: "Roboto", "Segoe UI", Arial, sans-serif;
    font-size: 10pt;
    line-height: 1.55;
    color: #111;
}

/* Subtle centered logo watermark */
.lh-watermark {
    position: absolute;
    z-index: 0;
    inset: 22% 16%;
    display: flex;
    align-items: center;
    justify-content: center;
    pointer-events: none;
    opacity: 0.09;
}
.lh-watermark img {
    display: block;
    max-width: 100%;
    max-height: 100%;
    width: auto;
    height: auto;
    object-fit: contain;
}

/* ---- TOP LETTERHEAD ---- */
.lh-header {
    position: relative;
    z-index: 2;
    width: 100%;
    height: 190px;
    flex-shrink: 0;
}
.lh-top-strokes {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 105px;
    display: block;
    pointer-events: none;
}
.lh-shield {
    position: absolute;
    top: 0;
    left: 40px;
    width: 202px;
    height: 184px;
    z-index: 3;
}
.lh-shield-bg {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    display: block;
}
.lh-shield-content {
    position: relative;
    z-index: 2;
    width: 100%;
    height: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-start;
    padding: 13px 6px 12px;
    text-align: center;
}
.lh-school-main {
    font-family: "Poppins", "Segoe UI", sans-serif;
    font-weight: 700;
    font-size: 62px;
    line-height: 0.84;
    letter-spacing: -0.015em;
    color: #ffffff;
    margin: 0;
    text-transform: uppercase;
    display: inline-block;
    transform: scaleX(0.76);
    transform-origin: center top;
}
.lh-school-sub {
    font-family: "Poppins", "Segoe UI", sans-serif;
    font-weight: 700;
    font-size: 12px;
    line-height: 1.05;
    letter-spacing: -0.03em;
    color: var(--lh-cyan);
    margin: 4px 0 4px;
    text-transform: uppercase;
    white-space: nowrap;
    display: inline-block;
    transform: scaleX(0.92);
    transform-origin: center top;
}
/* Raw untouched logo — no border-radius, no crop, no extra padding */
.lh-shield-logo {
    display: block;
    max-width: 96px;
    max-height: 82px;
    width: auto;
    height: auto;
    object-fit: contain;
    background: transparent;
    border: 0;
    border-radius: 0;
    padding: 0;
    margin-top: 2px;
}

.lh-rc {
    position: absolute;
    top: 80px;
    left: 492px;
    z-index: 4;
    font-family: "Roboto", "Segoe UI", sans-serif;
    font-size: 15px;
    font-weight: 500;
    color: #111;
    white-space: nowrap;
}
.lh-rc .rc-prefix {
    color: var(--lh-cyan);
    font-weight: 700;
}

/* Dark navy ribbon with white slanted parallelogram */
.lh-banner {
    position: absolute;
    top: 112px;
    left: 256px;
    right: 68px;
    height: 36px;
    background: var(--lh-navy-bar);
    display: flex;
    align-items: center;
    justify-content: center;
    z-index: 3;
}
.lh-banner-inner {
    width: 94%;
    height: 84%;
    background: #ffffff;
    clip-path: polygon(10% 0%, 100% 0%, 88% 100%, 0% 100%);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 28px;
}
.lh-banner-text {
    font-family: "Roboto", "Segoe UI", sans-serif;
    font-weight: 700;
    font-size: 14.5px;
    letter-spacing: 0.03em;
    color: #1c2c46;
    text-transform: uppercase;
    white-space: nowrap;
    margin: 0;
}

/* ---- DOCUMENT BODY ---- */
.lh-body {
    position: relative;
    z-index: 2;
    padding: 6px 52px 10px;
    flex: 1 1 auto;
    font-family: "Roboto", "Segoe UI", Arial, sans-serif;
    font-size: 10pt;
    line-height: 1.5;
    color: #111;
}
.lh-body p {
    margin: 0 0 10px;
}

/* ---- STAMP WITH PRINCIPAL SIGNATURE & DATE INSIDE ---- */
.report-stamp-box {
    position: relative;
    display: inline-block;
    width: 240px;
    max-width: 100%;
    line-height: 0;
    flex: 0 0 auto;
}
.report-stamp-box img.report-stamp {
    display: block;
    width: 100%;
    height: auto;
    max-width: none;
    max-height: none;
    object-fit: contain;
}
.report-stamp-date {
    position: absolute;
    left: 22%;
    right: 7%;
    bottom: 29.8%;
    font-family: "Roboto", "Segoe UI", Arial, sans-serif;
    font-size: 13.5px;
    font-weight: 700;
    line-height: 1;
    letter-spacing: 0.025em;
    color: #1c3d6b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: clip;
    pointer-events: none;
    z-index: 2;
}
.report-stamp-box img.report-stamp-signature {
    position: absolute;
    left: 23%;
    bottom: 12%;
    width: 50%;
    height: 16%;
    max-width: none;
    max-height: none;
    object-fit: contain;
    object-position: left center;
    mix-blend-mode: multiply;
    pointer-events: none;
    z-index: 3;
}
.report-authority-signature {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    padding: 6px 12px;
    border-top: 1px solid #374151;
}
.report-authority-signature img {
    display: block;
    max-width: 120px;
    max-height: 46px;
    object-fit: contain;
    mix-blend-mode: multiply;
}
.report-approval-label {
    font-family: "Roboto", "Segoe UI", sans-serif;
    font-size: 9pt;
    font-weight: 700;
    color: #00264d;
}

/* ---- FOOTER LETTERHEAD ---- */
.lh-footer {
    position: relative;
    z-index: 2;
    width: 100%;
    flex-shrink: 0;
    margin-top: auto;
}
.lh-footer-top {
    position: relative;
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    padding: 4px 52px 4px 0;
}
.lh-contacts {
    display: flex;
    flex-direction: column;
    gap: 6px;
    max-width: 410px;
}
.lh-contact-row {
    display: flex;
    align-items: center;
    gap: 11px;
}
.lh-icon-box {
    width: 78px;
    height: 30px;
    background: var(--lh-navy);
    display: flex;
    align-items: center;
    justify-content: flex-end;
    padding-right: 11px;
    color: #ffffff;
    flex-shrink: 0;
}
.lh-icon-box.is-cyan {
    background: var(--lh-cyan);
}
.lh-icon-box svg {
    width: 18px;
    height: 18px;
    display: block;
}
.lh-contact-text {
    font-family: "Roboto", "Segoe UI", Arial, sans-serif;
    font-size: 9.2pt;
    font-weight: 500;
    line-height: 1.2;
    color: #00264d;
}
.lh-contact-text.is-cyan {
    color: var(--lh-cyan-text);
}
/* Raw untouched footer logo */
.lh-footer-logo {
    display: block;
    max-width: 104px;
    max-height: 78px;
    width: auto;
    height: auto;
    object-fit: contain;
    background: transparent;
    border: 0;
    border-radius: 0;
    padding: 0;
    margin-bottom: 2px;
}
.lh-bottom-strokes {
    display: block;
    width: 100%;
    height: 68px;
    margin-top: -4px;
    pointer-events: none;
}

@page {
    size: A4 portrait;
    margin: 0;
}
@media print {
    html, body.lh-page {
        width: 210mm;
        height: 296mm;
        margin: 0 !important;
        padding: 0 !important;
        background: #fff !important;
    }
    .lh-sheet, .lh-sheet * {
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .no-print { display: none !important; }
    .lh-scroll-wrap {
        overflow: visible !important;
        margin: 0 !important;
        padding: 0 !important;
    }
    .lh-sheet {
        position: relative;
        display: block;
        width: 100%;
        height: 296mm;
        min-height: 0;
        max-height: 296mm;
        margin: 0;
        box-shadow: none;
        border-radius: 0;
        overflow: hidden;
        page-break-after: avoid;
        break-after: avoid;
    }
    .lh-header {
        width: 100%;
        height: 188px;
    }
    .lh-body {
        padding: 6px 48px 180px;
        font-size: 9.6pt;
        line-height: 1.44;
    }
    .report-stamp-box {
        width: 202px;
    }
    .lh-footer {
        position: absolute;
        left: 0;
        right: 0;
        bottom: 0;
        width: 100%;
        margin: 0;
        background: #fff;
    }
}
CSS;
}

function schoolLetterheadFontsHtml(): string {
    return '<link rel="preconnect" href="https://fonts.googleapis.com">'
         . '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
         . '<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@700;800&family=Roboto:wght@400;500;700&display=swap" rel="stylesheet">';
}

/**
 * Split school name into main headline ("FAMA") and subtitle ("ISLAMIC INTERNATIONAL SCHOOL").
 */
function schoolLetterheadSplitName(string $schoolName): array {
    $upper = strtoupper(trim(preg_replace('/\s+/', ' ', $schoolName)));
    if ($upper === '') {
        return ['FAMA', 'ISLAMIC INTERNATIONAL SCHOOL'];
    }
    // Keep the shield subtitle crisp like the official letterhead (e.g. drop trailing ", ABUJA" / "ABUJA" after "SCHOOL").
    $upper = preg_replace('/\b(SCHOOL)(?:[\s,.\-]+(?:ABUJA|FCT|GWARI[MN]PA(?:\s*(?:II|2))?|NIGERIA))+\.?$/i', '$1', $upper);
    $upper = trim((string)$upper, " \t\n\r\0\x0B,.-");
    $parts = explode(' ', $upper, 2);
    return [
        $parts[0],
        $parts[1] ?? '',
    ];
}

function schoolLetterheadRenderHeader(string $schoolName, string $logoUrl, string $rcNumber, string $bannerTitle): void {
    [$mainName, $subName] = schoolLetterheadSplitName($schoolName);
    $subLen = mb_strlen($subName, 'UTF-8');
    // Fit subtitle cleanly inside the 202px shield (190px inner width) across all fonts/browsers.
    if ($subLen > 28) {
        $subScale = round(max(0.55, 0.80 * (26 / $subLen)), 2);
        $subTracking = '-0.03em';
    } elseif ($subLen >= 22) {
        $subScale = 0.80;
        $subTracking = '-0.025em';
    } else {
        $subScale = 0.90;
        $subTracking = '-0.015em';
    }
    ?>
    <header class="lh-header">
        <!-- Exact top parallel strokes (SVG ensures identical angles on screen and print) -->
        <svg class="lh-top-strokes" viewBox="0 0 794 105" preserveAspectRatio="none" aria-hidden="true">
            <!-- Left thin cyan bar -->
            <polygon points="232,34 388,34 384,42 232,42" fill="#00b7ff"/>
            <!-- Left thick navy bar -->
            <polygon points="232,48 380,48 366,74 232,74" fill="#00264d"/>
            <!-- Diagonal cyan slash 1 -->
            <polygon points="408,0 452,0 396,105 352,105" fill="#00b7ff"/>
            <!-- Diagonal cyan slash 2 -->
            <polygon points="472,0 516,0 460,105 416,105" fill="#00b7ff"/>
            <!-- Right thick navy bar -->
            <polygon points="524,24 794,24 794,52 509,52" fill="#00264d"/>
            <!-- Right thin cyan bar -->
            <polygon points="505,60 794,60 794,68 501,68" fill="#00b7ff"/>
        </svg>

        <!-- Navy Shield Badge -->
        <div class="lh-shield">
            <svg class="lh-shield-bg" viewBox="0 0 202 184" preserveAspectRatio="none" aria-hidden="true">
                <path d="M 0 0 L 202 0 L 202 88 C 202 142 150 168 101 184 C 52 168 0 142 0 88 Z" fill="#00264d"/>
            </svg>
            <div class="lh-shield-content">
                <div class="lh-school-main"><?php echo htmlspecialchars($mainName); ?></div>
                <?php if ($subName !== ''): ?>
                    <div class="lh-school-sub" style="letter-spacing:<?php echo $subTracking; ?>;transform:scaleX(<?php echo $subScale; ?>);"><?php echo htmlspecialchars($subName); ?></div>
                <?php endif; ?>
                <?php if ($logoUrl !== ''): ?>
                    <img class="lh-shield-logo" src="<?php echo htmlspecialchars($logoUrl); ?>" alt="School Logo">
                <?php endif; ?>
            </div>
        </div>

        <!-- RC Number -->
        <?php if ($rcNumber !== ''): ?>
            <div class="lh-rc"><span class="rc-prefix">RC:</span> <?php echo htmlspecialchars($rcNumber); ?></div>
        <?php endif; ?>

        <!-- Title Banner Ribbon -->
        <div class="lh-banner">
            <div class="lh-banner-inner">
                <h1 class="lh-banner-text"><?php echo htmlspecialchars($bannerTitle); ?></h1>
            </div>
        </div>
    </header>
    <?php
}

function schoolLetterheadRenderFooter(array $phoneLines, string $email, string $website, string $address, string $logoUrl): void {
    ?>
    <footer class="lh-footer">
        <div class="lh-footer-top">
            <div class="lh-contacts">
                <div class="lh-contact-row">
                    <div class="lh-icon-box" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>
                        </svg>
                    </div>
                    <div class="lh-contact-text">
                        <?php foreach ($phoneLines as $line): ?>
                            <div><?php echo htmlspecialchars($line); ?></div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="lh-contact-row">
                    <div class="lh-icon-box is-cyan" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9"/>
                            <path d="M3 12h18"/>
                            <path d="M12 3a14 14 0 0 1 0 18"/>
                            <path d="M12 3a14 14 0 0 0 0 18"/>
                        </svg>
                    </div>
                    <div class="lh-contact-text is-cyan">
                        <?php if ($email !== ''): ?><div><?php echo htmlspecialchars($email); ?></div><?php endif; ?>
                        <?php if ($website !== ''): ?><div><?php echo htmlspecialchars($website); ?></div><?php endif; ?>
                    </div>
                </div>

                <div class="lh-contact-row">
                    <div class="lh-icon-box" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/>
                            <circle cx="12" cy="10" r="3"/>
                        </svg>
                    </div>
                    <div class="lh-contact-text">
                        <?php echo nl2br(htmlspecialchars($address)); ?>
                    </div>
                </div>
            </div>

            <?php if ($logoUrl !== ''): ?>
                <img class="lh-footer-logo" src="<?php echo htmlspecialchars($logoUrl); ?>" alt="School Logo">
            <?php endif; ?>
        </div>

        <!-- Exact bottom parallel strokes (matching header slope) -->
        <svg class="lh-bottom-strokes" viewBox="0 0 794 92" preserveAspectRatio="none" aria-hidden="true">
            <!-- Left thin cyan bar -->
            <polygon points="0,26 398,26 394,33 0,33" fill="#00b7ff"/>
            <!-- Left thick navy bar -->
            <polygon points="0,42 390,42 376,68 0,68" fill="#00264d"/>
            <!-- Diagonal cyan slash 1 -->
            <polygon points="430,0 474,0 425,92 381,92" fill="#00b7ff"/>
            <!-- Diagonal cyan slash 2 -->
            <polygon points="489,0 533,0 484,92 440,92" fill="#00b7ff"/>
            <!-- Right thick navy bar -->
            <polygon points="542,24 794,24 794,52 527,52" fill="#00264d"/>
            <!-- Right thin cyan bar -->
            <polygon points="523,60 794,60 794,67 519,67" fill="#00b7ff"/>
        </svg>
    </footer>
    <?php
}
