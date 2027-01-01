<?php
require_once __DIR__ . '/exam_schedule.php';
require_once __DIR__ . '/group_exams.php';

/**
 * Ensure the single global entrance recommendation settings table exists.
 */
function entranceRecommendationEnsureTable(mysqli $db): void {
    static $ready = false;
    if ($ready) {
        return;
    }
    $db->query("CREATE TABLE IF NOT EXISTS entrance_recommendation_settings (
        id TINYINT UNSIGNED NOT NULL DEFAULT 1,
        direct_cutoff DECIMAL(5,2) NOT NULL DEFAULT 50.00,
        intervention_min DECIMAL(5,2) NOT NULL DEFAULT 40.00,
        max_intervention_subjects INT(11) NOT NULL DEFAULT 2,
        step_down_max DECIMAL(5,2) NOT NULL DEFAULT 39.00,
        officer_name VARCHAR(150) NOT NULL DEFAULT '',
        officer_title VARCHAR(150) NOT NULL DEFAULT 'Examination Officer',
        office_banner VARCHAR(150) NOT NULL DEFAULT 'OFFICE OF THE EXAMINATION OFFICER',
        rc_number VARCHAR(50) NOT NULL DEFAULT '953785',
        school_email VARCHAR(150) NOT NULL DEFAULT 'info@famaiis.sch.ng',
        school_website VARCHAR(150) NOT NULL DEFAULT 'www.famaiis.sch.ng',
        school_full_address VARCHAR(255) NOT NULL DEFAULT 'No 4, A Close Musa Danjuma Street, Off 69 Road, Gwarimpa 2, Abuja.',
        bank_name VARCHAR(150) NOT NULL DEFAULT 'Jaiz bank',
        bank_account_name VARCHAR(150) NOT NULL DEFAULT 'Fama Islamic International School',
        bank_account_number VARCHAR(50) NOT NULL DEFAULT '0000102602',
        updated_by INT(11) DEFAULT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    // Upgrade older installations smoothly.
    $colsToAdd = [
        'bank_name' => "VARCHAR(150) NOT NULL DEFAULT 'Jaiz bank'",
        'bank_account_name' => "VARCHAR(150) NOT NULL DEFAULT 'Fama Islamic International School'",
        'bank_account_number' => "VARCHAR(50) NOT NULL DEFAULT '0000102602'",
    ];
    foreach ($colsToAdd as $col => $def) {
        $chk = $db->query("SHOW COLUMNS FROM entrance_recommendation_settings LIKE '{$col}'");
        if ($chk && $chk->num_rows === 0) {
            $db->query("ALTER TABLE entrance_recommendation_settings ADD COLUMN `{$col}` {$def}");
        }
    }

    $ready = true;
}

/**
 * Ensure entrance_applications tracks the actual admitted_class_id chosen by the admin
 * (preserving the original target_class_id for history and recommendations).
 */
function entranceRecommendationEnsureApplicationColumns(mysqli $db): void {
    static $ready = false;
    if ($ready) {
        return;
    }
    $chk = $db->query("SHOW COLUMNS FROM entrance_applications LIKE 'admitted_class_id'");
    if ($chk && $chk->num_rows === 0) {
        $db->query("ALTER TABLE entrance_applications ADD COLUMN `admitted_class_id` INT(11) DEFAULT NULL AFTER `target_class_id`");
    }
    $ready = true;
}

/**
 * Compute a numeric progression rank for standard Nigerian school class names
 * so the system automatically detects "one step backward" (e.g., SSS 1 -> JSS 3).
 */
function entranceRecommendationClassRank(string $className): ?int {
    $norm = strtoupper(preg_replace('/\s+/', ' ', trim($className)));
    if (preg_match('/\b(EARLY YEARS|NURSERY|KG|KINDERGARTEN|PRE[\s-]?SCHOOL|RECEPTION)\b/', $norm)) {
        return 0;
    }
    if (preg_match('/\b(?:YEAR|PRIMARY|PRY|GRADE|BASIC)\s*([1-6])\b/', $norm, $m)) {
        return (int)$m[1]; // 1..6
    }
    if (preg_match('/\bJSS?\s*([1-3])\b/', $norm, $m)) {
        return 6 + (int)$m[1]; // 7..9
    }
    if (preg_match('/\bSSS?\s*([1-3])\b/', $norm, $m)) {
        return 9 + (int)$m[1]; // 10..12
    }
    return null;
}

/**
 * Automatically detect the class immediately below the target class.
 */
function entranceRecommendationSuggestStepDownClass(array $classes, int $targetClassId, string $targetClassName): ?array {
    $targetRank = entranceRecommendationClassRank($targetClassName);
    if ($targetRank === null) {
        return null;
    }
    $best = null;
    $bestRank = -1;
    foreach ($classes as $cls) {
        $cid = (int)$cls['id'];
        if ($cid === $targetClassId) {
            continue;
        }
        $rank = entranceRecommendationClassRank((string)$cls['name']);
        if ($rank !== null && $rank < $targetRank && $rank > $bestRank) {
            $bestRank = $rank;
            $best = ['id' => $cid, 'name' => (string)$cls['name']];
        }
    }
    return $best;
}

/**
 * Human-readable fallback label when no explicit previous class exists in `classes`.
 */
function entranceRecommendationFallbackLowerLabel(string $targetClassName): string {
    $norm = strtoupper(preg_replace('/\s+/', ' ', trim($targetClassName)));
    if (preg_match('/\bSSS?\s*3\b/', $norm)) return 'SSS 2';
    if (preg_match('/\bSSS?\s*2\b/', $norm)) return 'SSS 1';
    if (preg_match('/\bSSS?\s*1\b/', $norm)) return 'JSS 3';
    if (preg_match('/\bJSS?\s*3\b/', $norm)) return 'JSS 2';
    if (preg_match('/\bJSS?\s*2\b/', $norm)) return 'JSS 1';
    if (preg_match('/\bJSS?\s*1\b/', $norm)) return 'Primary 6';
    if (preg_match('/\b(YEAR|PRIMARY|PRY|GRADE|BASIC)\s*([2-6])\b/', $norm, $m)) {
        return ucfirst(strtolower($m[1])) . ' ' . ((int)$m[2] - 1);
    }
    return 'one class lower';
}

/**
 * Default global recommendation settings.
 */
function entranceRecommendationDefaults(): array {
    return [
        'direct_cutoff' => 50.00,
        'intervention_min' => 40.00,
        'max_intervention_subjects' => 2,
        'step_down_max' => 39.00,
        'officer_name' => '',
        'officer_title' => 'Examination Officer',
        'office_banner' => 'OFFICE OF THE EXAMINATION OFFICER',
        'rc_number' => '953785',
        'school_email' => 'info@famaiis.sch.ng',
        'school_website' => 'www.famaiis.sch.ng',
        'school_full_address' => 'No 4, A Close Musa Danjuma Street, Off 69 Road, Gwarimpa 2, Abuja.',
        'bank_name' => 'Jaiz bank',
        'bank_account_name' => 'Fama Islamic International School',
        'bank_account_number' => '0000102602',
    ];
}

/**
 * Load the single global recommendation settings (applies to all student entrance exams).
 */
function entranceRecommendationGetSettings(mysqli $db): array {
    entranceRecommendationEnsureTable($db);
    $defaults = entranceRecommendationDefaults();
    $res = $db->query('SELECT * FROM entrance_recommendation_settings WHERE id = 1 LIMIT 1');
    $row = $res ? ($res->fetch_assoc() ?: null) : null;
    if (!$row) {
        return $defaults;
    }
    $direct = max(1.0, min(100.0, (float)$row['direct_cutoff']));
    $intMin = max(0.0, min($direct, (float)$row['intervention_min']));
    $stepMax = max(0.0, min($direct - 0.1, (float)$row['step_down_max']));
    return [
        'direct_cutoff' => $direct,
        'intervention_min' => $intMin,
        'max_intervention_subjects' => max(0, min(20, (int)$row['max_intervention_subjects'])),
        'step_down_max' => $stepMax,
        'officer_name' => trim((string)$row['officer_name']),
        'officer_title' => trim((string)$row['officer_title']) ?: $defaults['officer_title'],
        'office_banner' => trim((string)$row['office_banner']) ?: $defaults['office_banner'],
        'rc_number' => trim((string)$row['rc_number']),
        'school_email' => trim((string)$row['school_email']),
        'school_website' => trim((string)$row['school_website']),
        'school_full_address' => trim((string)$row['school_full_address']),
        'bank_name' => trim((string)($row['bank_name'] ?? '')) ?: $defaults['bank_name'],
        'bank_account_name' => trim((string)($row['bank_account_name'] ?? '')) ?: $defaults['bank_account_name'],
        'bank_account_number' => trim((string)($row['bank_account_number'] ?? '')) ?: $defaults['bank_account_number'],
    ];
}

/**
 * Validate and save the single global recommendation settings.
 */
function entranceRecommendationSaveSettings(mysqli $db, array $input, int $adminId): void {
    entranceRecommendationEnsureTable($db);
    $defaults = entranceRecommendationDefaults();
    $directCutoff = isset($input['rec_direct_cutoff']) && $input['rec_direct_cutoff'] !== ''
        ? max(1.0, min(100.0, round((float)$input['rec_direct_cutoff'], 2)))
        : $defaults['direct_cutoff'];
    $interventionMin = isset($input['rec_intervention_min']) && $input['rec_intervention_min'] !== ''
        ? max(0.0, min($directCutoff, round((float)$input['rec_intervention_min'], 2)))
        : min($directCutoff, $defaults['intervention_min']);
    $maxIntervention = isset($input['rec_max_intervention_subjects']) && $input['rec_max_intervention_subjects'] !== ''
        ? max(0, min(20, (int)$input['rec_max_intervention_subjects']))
        : $defaults['max_intervention_subjects'];
    $stepDownMax = isset($input['rec_step_down_max']) && $input['rec_step_down_max'] !== ''
        ? max(0.0, min($directCutoff - 0.1, round((float)$input['rec_step_down_max'], 2)))
        : max(0.0, min($directCutoff - 0.1, $interventionMin - 1.0));

    $officerName = mb_substr(trim((string)($input['rec_officer_name'] ?? '')), 0, 150);
    $officerTitle = mb_substr(trim((string)($input['rec_officer_title'] ?? '')) ?: $defaults['officer_title'], 0, 150);
    $officeBanner = mb_substr(trim((string)($input['rec_office_banner'] ?? '')) ?: $defaults['office_banner'], 0, 150);
    $rcNumber = mb_substr(trim((string)($input['rec_rc_number'] ?? $defaults['rc_number'])), 0, 50);
    $schoolEmail = mb_substr(trim((string)($input['rec_school_email'] ?? $defaults['school_email'])), 0, 150);
    $schoolWebsite = mb_substr(trim((string)($input['rec_school_website'] ?? $defaults['school_website'])), 0, 150);
    $schoolFullAddress = mb_substr(trim((string)($input['rec_school_full_address'] ?? $defaults['school_full_address'])), 0, 255);
    $bankName = mb_substr(trim((string)($input['rec_bank_name'] ?? '')) ?: $defaults['bank_name'], 0, 150);
    $bankAccountName = mb_substr(trim((string)($input['rec_bank_account_name'] ?? '')) ?: $defaults['bank_account_name'], 0, 150);
    $bankAccountNumber = mb_substr(trim((string)($input['rec_bank_account_number'] ?? '')) ?: $defaults['bank_account_number'], 0, 50);
    $updatedByParam = $adminId > 0 ? $adminId : null;
    $id = 1;

    $stmt = $db->prepare(
        'INSERT INTO entrance_recommendation_settings
            (id, direct_cutoff, intervention_min, max_intervention_subjects, step_down_max,
             officer_name, officer_title, office_banner, rc_number, school_email, school_website, school_full_address,
             bank_name, bank_account_name, bank_account_number, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            direct_cutoff = VALUES(direct_cutoff),
            intervention_min = VALUES(intervention_min),
            max_intervention_subjects = VALUES(max_intervention_subjects),
            step_down_max = VALUES(step_down_max),
            officer_name = VALUES(officer_name),
            officer_title = VALUES(officer_title),
            office_banner = VALUES(office_banner),
            rc_number = VALUES(rc_number),
            school_email = VALUES(school_email),
            school_website = VALUES(school_website),
            school_full_address = VALUES(school_full_address),
            bank_name = VALUES(bank_name),
            bank_account_name = VALUES(bank_account_name),
            bank_account_number = VALUES(bank_account_number),
            updated_by = VALUES(updated_by)'
    );
    $stmt->bind_param(
        'iddidssssssssssi',
        $id,
        $directCutoff,
        $interventionMin,
        $maxIntervention,
        $stepDownMax,
        $officerName,
        $officerTitle,
        $officeBanner,
        $rcNumber,
        $schoolEmail,
        $schoolWebsite,
        $schoolFullAddress,
        $bankName,
        $bankAccountName,
        $bankAccountNumber,
        $updatedByParam
    );
    $stmt->execute();
    $stmt->close();
}

/**
 * Format a list of strings as natural English: "A", "A and B", "A, B and C".
 */
function entranceRecommendationJoinList(array $items): string {
    $items = array_values(array_filter(array_map('trim', $items), static fn($v) => $v !== ''));
    $n = count($items);
    if ($n === 0) return '';
    if ($n === 1) return $items[0];
    if ($n === 2) return $items[0] . ' and ' . $items[1];
    $last = array_pop($items);
    return implode(', ', $items) . ' and ' . $last;
}

/**
 * Spell out small numbers (0..10) for formal letter prose.
 */
function entranceRecommendationNumberWord(int $n): string {
    static $words = [
        0 => 'none', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four',
        5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten',
    ];
    return $words[$n] ?? (string)$n;
}

/**
 * Format a date string like "30th December, 2026".
 */
function entranceRecommendationOrdinalDate(?string $dateStr = null): string {
    $tz = examScheduleTimezone();
    $dt = null;
    if ($dateStr !== null && trim($dateStr) !== '') {
        try {
            $dt = new DateTimeImmutable(trim($dateStr), $tz);
        } catch (Throwable $e) {
            $dt = null;
        }
    }
    if (!$dt) {
        $dt = new DateTimeImmutable('now', $tz);
    }
    $day = (int)$dt->format('j');
    $suffix = match (true) {
        $day % 100 >= 11 && $day % 100 <= 13 => 'th',
        $day % 10 === 1 => 'st',
        $day % 10 === 2 => 'nd',
        $day % 10 === 3 => 'rd',
        default => 'th',
    };
    return $day . $suffix . ' ' . $dt->format('F, Y');
}

/**
 * Format a percentage cleanly (e.g. 50 -> "50%", 47.5 -> "47.5%").
 */
function entranceRecommendationFmtPct(float $val): string {
    $rounded = round($val, 1);
    if (abs($rounded - round($rounded)) < 0.05) {
        return (int)round($rounded) . '%';
    }
    return number_format($rounded, 1) . '%';
}

/**
 * Gender-aware pronouns for the recommendation letter.
 */
function entranceRecommendationPronouns(?string $gender): array {
    $g = strtolower(trim((string)$gender));
    if ($g === 'male') {
        return ['subj' => 'he', 'Subj' => 'He', 'poss' => 'his', 'obj' => 'him'];
    }
    if ($g === 'female') {
        return ['subj' => 'she', 'Subj' => 'She', 'poss' => 'her', 'obj' => 'her'];
    }
    return ['subj' => 'the candidate', 'Subj' => 'The candidate', 'poss' => 'their', 'obj' => 'the candidate'];
}

/**
 * Title-case an all-caps or all-lowercase name nicely.
 */
function entranceRecommendationTitleName(string $fullName): string {
    $clean = preg_replace('/\s+/', ' ', trim($fullName));
    if ($clean === '') return 'Candidate';
    if ($clean === strtoupper($clean) || $clean === strtolower($clean)) {
        return mb_convert_case($clean, MB_CASE_TITLE, 'UTF-8');
    }
    return $clean;
}

/**
 * Short display name used in follow-up sentences.
 */
function entranceRecommendationShortName(string $fullName): string {
    $titled = entranceRecommendationTitleName($fullName);
    $parts = explode(' ', $titled);
    if (count($parts) >= 2) {
        return $parts[1];
    }
    return $parts[0] ?? 'The candidate';
}

/**
 * Evaluate a student's entrance exam scores against the global thresholds
 * and build structured letter prose matching the school's official recommendation format.
 */
function entranceRecommendationEvaluate(
    array $subjects,
    float $overallPct,
    array $settings,
    string $fullName,
    ?string $gender,
    string $targetClassName,
    string $stepDownClassName
): array {
    $directCutoff = (float)($settings['direct_cutoff'] ?? 50.0);
    $interventionMin = min($directCutoff, (float)($settings['intervention_min'] ?? 40.0));
    $maxIntervention = max(0, (int)($settings['max_intervention_subjects'] ?? 2));
    $stepDownMax = min($directCutoff - 0.1, (float)($settings['step_down_max'] ?? max(0.0, $interventionMin - 1.0)));

    $belowCutoff = [];
    $interventionBand = [];
    $severeSubjects = [];

    foreach ($subjects as $subj) {
        $name = (string)$subj['subject_name'];
        $pct = (float)$subj['percentage'];
        if ($pct < $directCutoff) {
            $belowCutoff[] = $name;
            if ($pct <= $stepDownMax || $pct < $interventionMin) {
                $severeSubjects[] = $name;
            } else {
                $interventionBand[] = $name;
            }
        }
    }

    $belowCount = count($belowCutoff);
    $severeCount = count($severeSubjects);
    $totalSubjects = count($subjects);

    if ($belowCount === 0 && $overallPct >= $directCutoff) {
        $status = 'direct';
        $label = 'Direct Placement (' . $targetClassName . ')';
        $shortLabel = 'Admit to ' . $targetClassName;
        $badgeClass = 'success';
        $recommendedClass = $targetClassName;
    } elseif (
        $maxIntervention > 0
        && $overallPct > $stepDownMax
        && $overallPct >= $interventionMin
        && $severeCount === 0
        && $belowCount >= 1
        && $belowCount <= $maxIntervention
    ) {
        $status = 'intervention';
        $listShort = entranceRecommendationJoinList($interventionBand);
        $label = 'Intervention Class (' . $listShort . ')';
        $shortLabel = 'Intervention: ' . $listShort;
        $badgeClass = 'warning text-dark';
        $recommendedClass = $targetClassName;
    } else {
        $status = 'step_down';
        $label = 'Step Back to ' . $stepDownClassName;
        $shortLabel = 'Step Back → ' . $stepDownClassName;
        $badgeClass = 'danger';
        $recommendedClass = $stepDownClassName;
    }

    $displayName = entranceRecommendationTitleName($fullName);
    $shortName = entranceRecommendationShortName($fullName);
    $p = entranceRecommendationPronouns($gender);
    $cutoffLabel = entranceRecommendationFmtPct($directCutoff);
    $intLabel = entranceRecommendationFmtPct($interventionMin);
    $stepLabel = entranceRecommendationFmtPct($stepDownMax);
    $totalWord = entranceRecommendationNumberWord($totalSubjects);
    $belowWord = entranceRecommendationNumberWord($belowCount);
    $belowList = entranceRecommendationJoinList($belowCutoff);
    $subjectPlural = $belowCount === 1 ? 'subject' : 'subjects';
    $verbBe = $belowCount === 1 ? 'is' : 'are';
    $wasWere = $belowCount === 1 ? 'was' : 'were';

    $headline = 'RECOMMENDATION ON ' . strtoupper($targetClassName) . ' ADMISSION PLACEMENT: ' . strtoupper($fullName);

    if ($status === 'direct') {
        $opening = "{$displayName} recently sat the school’s entrance examination for admission into {$targetClassName}. After reviewing {$p['poss']} results against the school’s admission standards, I write to recommend that {$p['subj']} be offered direct admission into {$targetClassName}.";
        $findingsIntro = "The school requires a minimum of {$cutoffLabel} in each subject for direct placement into {$targetClassName}. {$shortName} met or exceeded this cut-off mark across all {$totalWord} subjects, as shown below:";
        $recParagraphs = [
            "{$shortName} demonstrated strong readiness for the {$targetClassName} curriculum, achieving an overall score of " . entranceRecommendationFmtPct($overallPct) . " against the required cut-off mark of {$cutoffLabel}.",
            "I therefore recommend that {$p['subj']} be admitted directly into {$targetClassName}. I also suggest that {$p['poss']} parents or guardian be informed of this placement decision and encouraged to support {$p['poss']} continued academic progress.",
        ];
    } elseif ($status === 'intervention') {
        $opening = "{$displayName} recently sat the school’s entrance examination for admission into {$targetClassName}. After reviewing {$p['poss']} results against the school’s admission standards, I write to recommend that {$p['subj']} be admitted into {$targetClassName} with targeted intervention classes in {$belowList}.";
        $findingsIntro = "The school requires a minimum of {$cutoffLabel} in each subject for direct placement into {$targetClassName}, with targeted intervention support considered for scores between {$intLabel} and {$cutoffLabel}. {$shortName}’s score in {$belowWord} of the {$totalWord} subjects {$wasWere} slightly below the direct cut-off, as shown below:";
        $recParagraphs = [
            "{$shortName} met the overall admission benchmark with " . entranceRecommendationFmtPct($overallPct) . ", but {$belowList} {$verbBe} foundational to the {$targetClassName} curriculum and require focused reinforcement. Providing structured intervention classes in {$belowList} will enable {$p['obj']} to close these learning gaps quickly while progressing with {$p['poss']} peers.",
            "I therefore recommend that {$p['subj']} be placed in {$targetClassName} and enrolled in targeted intervention classes for {$belowList}, with a progress review at the end of the first term. I also suggest that {$p['poss']} parents or guardian be informed of this arrangement and its rationale.",
        ];
    } else {
        $opening = "{$displayName} recently sat the school’s entrance examination for admission into {$targetClassName}. After reviewing {$p['poss']} results against the school’s admission standards, I write to recommend that {$p['subj']} be admitted into {$stepDownClassName} instead of {$targetClassName}.";
        if ($belowCount > 0) {
            $findingsIntro = "The school requires a minimum of {$cutoffLabel} in each subject for direct placement into {$targetClassName} (intervention: {$intLabel} to below {$cutoffLabel} in up to " . entranceRecommendationNumberWord($maxIntervention) . " " . ($maxIntervention === 1 ? 'subject' : 'subjects') . "; one step backward: {$stepLabel} and below). {$shortName}’s scores in {$belowWord} of the {$totalWord} subjects {$wasWere} below this cut-off, as shown below:";
            $recParagraphs = [
                "{$belowList} {$verbBe} foundational to the {$targetClassName} curriculum and to the external examinations the class will sit. Placing {$shortName} in {$targetClassName} with these gaps could leave {$p['obj']} struggling to keep pace and could affect {$p['poss']} final results. Admitting {$p['obj']} to {$stepDownClassName} will give {$p['obj']} time to strengthen these {$subjectPlural} and build a solid base before advancing.",
                "I therefore recommend that {$p['subj']} be placed one class lower, in {$stepDownClassName}, with a review of {$p['poss']} progress at the end of the second term. I also suggest that {$p['poss']} parents or guardian be informed of this decision and the reasons for it.",
            ];
        } else {
            $findingsIntro = "The school requires a minimum overall score of {$cutoffLabel} for direct placement into {$targetClassName} (one step backward threshold: {$stepLabel} and below). {$shortName}’s overall result was " . entranceRecommendationFmtPct($overallPct) . ", as shown below:";
            $recParagraphs = [
                "Placing {$shortName} directly in {$targetClassName} may leave {$p['obj']} struggling to keep pace with the curriculum. Admitting {$p['obj']} to {$stepDownClassName} will provide the time needed to build a stronger academic foundation.",
                "I therefore recommend that {$p['subj']} be placed one class lower, in {$stepDownClassName}, with a review of {$p['poss']} progress at the end of the second term. I also suggest that {$p['poss']} parents or guardian be informed of this decision and the reasons for it.",
            ];
        }
    }

    return [
        'status' => $status,
        'label' => $label,
        'short_label' => $shortLabel,
        'badge_class' => $badgeClass,
        'recommended_class' => $recommendedClass,
        'below_cutoff_subjects' => $belowCutoff,
        'intervention_subjects' => $interventionBand,
        'severe_subjects' => $severeSubjects,
        'overall_pct' => $overallPct,
        'direct_cutoff' => $directCutoff,
        'intervention_min' => $interventionMin,
        'step_down_max' => $stepDownMax,
        'max_intervention_subjects' => $maxIntervention,
        'headline' => $headline,
        'opening' => $opening,
        'findings_intro' => $findingsIntro,
        'recommendation_paragraphs' => $recParagraphs,
    ];
}

/**
 * Load all data needed to evaluate and render a student entrance recommendation letter.
 * Automatically detects the student's target class and computes one step backward.
 */
function entranceRecommendationLoadApplicationData(mysqli $db, int $applicationId): ?array {
    if ($applicationId <= 0) {
        return null;
    }
    entranceRecommendationEnsureTable($db);

    $stmt = $db->prepare(
        "SELECT ea.id AS application_id, ea.user_id, ea.status AS application_status,
                ea.candidate_type, ea.target_class_id,
                u.full_name AS student_name, u.email AS student_email, u.gender,
                u.admission_number, u.passport AS student_passport,
                c.name AS target_class_name, c.marks_per_question AS class_marks_per_question,
                e.id AS exam_id, e.title AS exam_title, e.academic_session,
                (SELECT t.full_name FROM users t WHERE t.id = root_ee.teacher_id LIMIT 1) AS assigned_teacher_name,
                sc.school_name, sc.school_address, sc.school_phone,
                sc.logo_path, sc.principal_signature_path, sc.school_stamp_path
         FROM entrance_applications ea
         JOIN users u ON u.id = ea.user_id
         JOIN classes c ON c.id = ea.target_class_id
         JOIN entrance_exams root_ee ON root_ee.id = ea.entrance_exam_id
         JOIN exam_subjects root_es ON root_es.id = root_ee.exam_subject_id
         JOIN exams e ON e.id = root_es.exam_id
         LEFT JOIN school_config sc ON sc.id = (SELECT MAX(id) FROM school_config)
         WHERE ea.id = ? AND ea.candidate_type = 'student'
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $applicationId);
    $stmt->execute();
    $app = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$app) {
        return null;
    }

    $examId = (int)$app['exam_id'];
    $studentId = (int)$app['user_id'];
    $targetClassId = (int)$app['target_class_id'];
    $targetClassName = (string)$app['target_class_name'];

    $subjects = [];
    $totalScore = 0.0;
    $totalMaxScore = 0.0;
    $overallPct = 0.0;
    $submittedAt = '';

    // Prefer grouped attempt summary when present (matches group_exam_pdf.php exactly).
    $usedGroup = false;
    if (groupExamTablesReady($db)) {
        $gaStmt = $db->prepare(
            "SELECT ga.id FROM exam_group_attempts ga
             JOIN exam_groups eg ON eg.id = ga.group_id
             WHERE eg.exam_id = ? AND ga.student_id = ? AND ga.status <> 'in_progress'
             ORDER BY ga.id DESC LIMIT 1"
        );
        if ($gaStmt) {
            $gaStmt->bind_param('ii', $examId, $studentId);
            $gaStmt->execute();
            $gaRow = $gaStmt->get_result()->fetch_assoc() ?: null;
            $gaStmt->close();
            if ($gaRow) {
                $summary = groupExamLoadCompletionSummary($db, (int)$gaRow['id'], 0, true);
                if ($summary && !empty($summary['subjects'])) {
                    $usedGroup = true;
                    foreach ($summary['subjects'] as $s) {
                        $subjects[] = [
                            'subject_name' => (string)$s['subject_name'],
                            'score' => (float)$s['score'],
                            'max_score' => (float)$s['max_score'],
                            'percentage' => (float)$s['percentage'],
                            'correct_count' => (int)($s['correct_count'] ?? 0),
                            'total_questions' => (int)($s['drawn_count'] ?? 0),
                        ];
                    }
                    $totalScore = (float)$summary['summary']['total_score'];
                    $totalMaxScore = (float)$summary['summary']['total_max_score'];
                    $overallPct = (float)$summary['summary']['overall_percentage'];
                    $submittedAt = (string)($summary['attempt']['submitted_at'] ?? '');
                }
            }
        }
    }

    // Fallback for single-subject or non-grouped entrance exams.
    if (!$usedGroup) {
        $attStmt = $db->prepare(
            "SELECT a.id AS attempt_id, a.exam_subject_id, a.score, a.total_questions, a.submitted_at,
                    s.name AS subject_name, ee.marks_per_question AS entrance_marks_per_question,
                    (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = es.id AND COALESCE(q.question_type,'objective') = 'objective') AS obj_count,
                    (SELECT COALESCE(SUM(q.theory_marks), 0) FROM questions q WHERE q.exam_subject_id = es.id AND q.question_type = 'theory') AS theory_max
             FROM exam_attempts a
             JOIN exam_subjects es ON es.id = a.exam_subject_id
             JOIN entrance_exams ee ON ee.exam_subject_id = es.id
             JOIN subjects s ON s.id = es.subject_id
             WHERE a.student_id = ? AND es.exam_id = ? AND a.submitted_at IS NOT NULL
               AND a.id = (
                   SELECT MAX(a2.id) FROM exam_attempts a2
                   WHERE a2.student_id = a.student_id AND a2.exam_subject_id = a.exam_subject_id AND a2.submitted_at IS NOT NULL
               )
             ORDER BY es.id ASC"
        );
        $attStmt->bind_param('ii', $studentId, $examId);
        $attStmt->execute();
        $rows = $attStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $attStmt->close();
        if (!$rows) {
            return null;
        }
        foreach ($rows as $row) {
            $marksPerQ = (float)($row['entrance_marks_per_question'] ?? $app['class_marks_per_question'] ?? 1.0);
            if ($marksPerQ <= 0) $marksPerQ = 1.0;
            $maxObj = max((int)$row['obj_count'], (int)$row['total_questions']) * $marksPerQ;
            $maxScore = $maxObj > 0 || (float)$row['theory_max'] > 0
                ? ((int)$row['obj_count'] * $marksPerQ + (float)$row['theory_max'])
                : $maxObj;
            if ($maxScore <= 0) {
                $maxScore = max(1, (int)$row['total_questions']) * $marksPerQ;
            }
            $score = (float)($row['score'] ?? 0.0);
            $pct = $maxScore > 0 ? round(($score / $maxScore) * 100, 2) : 0.0;
            $subjects[] = [
                'subject_name' => (string)$row['subject_name'],
                'score' => $score,
                'max_score' => $maxScore,
                'percentage' => $pct,
                'correct_count' => 0,
                'total_questions' => max((int)$row['obj_count'], (int)$row['total_questions']),
            ];
            $totalScore += $score;
            $totalMaxScore += $maxScore;
            if (!empty($row['submitted_at']) && $row['submitted_at'] > $submittedAt) {
                $submittedAt = (string)$row['submitted_at'];
            }
        }
        $overallPct = $totalMaxScore > 0 ? round(($totalScore / $totalMaxScore) * 100, 2) : 0.0;
    }

    if (!$subjects) {
        return null;
    }

    $classes = $db->query('SELECT id, name FROM classes ORDER BY name')->fetch_all(MYSQLI_ASSOC);
    $settings = entranceRecommendationGetSettings($db);

    // Always auto-detect one step backward from the student's target class.
    $suggested = entranceRecommendationSuggestStepDownClass($classes, $targetClassId, $targetClassName);
    if ($suggested) {
        $stepDownClassId = $suggested['id'];
        $stepDownClassName = $suggested['name'];
    } else {
        $stepDownClassId = null;
        $stepDownClassName = entranceRecommendationFallbackLowerLabel($targetClassName);
    }

    $evaluation = entranceRecommendationEvaluate(
        $subjects,
        $overallPct,
        $settings,
        (string)$app['student_name'],
        $app['gender'] ?? null,
        $targetClassName,
        $stepDownClassName
    );

    return [
        'app' => $app,
        'subjects' => $subjects,
        'total_score' => $totalScore,
        'total_max_score' => $totalMaxScore,
        'overall_percentage' => $overallPct,
        'submitted_at' => $submittedAt,
        'settings' => $settings,
        'step_down_class_id' => $stepDownClassId,
        'step_down_class_name' => $stepDownClassName,
        'evaluation' => $evaluation,
    ];
}

/**
 * Load all data needed to render a student's printable Notification of Admission letter.
 */
function entranceAdmissionLoadNotificationData(mysqli $db, int $applicationId): ?array {
    if ($applicationId <= 0) {
        return null;
    }
    entranceRecommendationEnsureTable($db);
    entranceRecommendationEnsureApplicationColumns($db);

    $stmt = $db->prepare(
        "SELECT ea.id AS application_id, ea.user_id, ea.status AS application_status,
                ea.candidate_type, ea.target_class_id, ea.admitted_class_id, ea.reviewed_at,
                u.full_name AS student_name, u.email AS student_email, u.gender,
                u.admission_number, u.passport AS student_passport, u.class_id AS current_class_id,
                tc.name AS target_class_name,
                COALESCE(ac.name, uc.name, tc.name) AS admitted_class_name,
                e.id AS exam_id, e.title AS exam_title, e.academic_session,
                sc.school_name, sc.school_address, sc.school_phone,
                sc.logo_path, sc.principal_signature_path, sc.school_stamp_path
         FROM entrance_applications ea
         JOIN users u ON u.id = ea.user_id
         JOIN classes tc ON tc.id = ea.target_class_id
         LEFT JOIN classes ac ON ac.id = ea.admitted_class_id
         LEFT JOIN classes uc ON uc.id = u.class_id
         JOIN entrance_exams root_ee ON root_ee.id = ea.entrance_exam_id
         JOIN exam_subjects root_es ON root_es.id = root_ee.exam_subject_id
         JOIN exams e ON e.id = root_es.exam_id
         LEFT JOIN school_config sc ON sc.id = (SELECT MAX(id) FROM school_config)
         WHERE ea.id = ? AND ea.candidate_type = 'student'
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $applicationId);
    $stmt->execute();
    $app = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$app) {
        return null;
    }

    // Resolve academic session (exam value -> current academic session -> year/year+1 fallback).
    $sessionName = trim((string)($app['academic_session'] ?? ''));
    if ($sessionName === '') {
        $sessRes = $db->query('SELECT name FROM academic_sessions ORDER BY is_current DESC, id DESC LIMIT 1');
        $sessRow = $sessRes ? ($sessRes->fetch_assoc() ?: null) : null;
        $sessionName = trim((string)($sessRow['name'] ?? ''));
    }
    if ($sessionName === '') {
        $year = (int)date('Y');
        $sessionName = $year . '/' . ($year + 1);
    }

    // Derive default parent greeting name from student's surname (e.g. "ZARA BINTA YAHAYA" -> "Mr. Yahaya").
    $cleanName = preg_replace('/\s+/', ' ', trim((string)$app['student_name']));
    $parts = $cleanName !== '' ? explode(' ', $cleanName) : ['Parent'];
    $lastName = end($parts) ?: 'Parent';
    $defaultParentGreeting = 'Mr. ' . entranceRecommendationTitleName((string)$lastName);

    // Derive city/location from school_address (e.g. "GWARIMPA II, ABUJA" -> "Abuja").
    $addr = trim((string)($app['school_address'] ?? ''));
    $location = 'Abuja';
    if ($addr !== '') {
        $addrParts = array_values(array_filter(array_map('trim', explode(',', $addr))));
        if ($addrParts) {
            $location = entranceRecommendationTitleName(rtrim((string)end($addrParts), '. '));
        }
    }

    $settings = entranceRecommendationGetSettings($db);

    return [
        'app' => $app,
        'settings' => $settings,
        'academic_session' => $sessionName,
        'default_parent_greeting' => $defaultParentGreeting,
        'location' => $location,
        'pronouns' => entranceRecommendationPronouns($app['gender'] ?? null),
    ];
}
