<?php

require_once __DIR__ . '/cumulative_result_sheet.php';

/**
 * Format an integer rank with English ordinal suffix (1st, 2nd, 3rd, 13th, 21st...).
 */
function broadsheetOrdinal(int $rank): string {
    $mod100 = $rank % 100;
    if ($mod100 >= 11 && $mod100 <= 13) {
        return $rank . 'th';
    }
    $suffix = [1 => 'st', 2 => 'nd', 3 => 'rd'][$rank % 10] ?? 'th';
    return $rank . $suffix;
}

/**
 * Format a numeric value cleanly (up to 2 decimals, stripping trailing zeros).
 */
function broadsheetFormatNumber(?float $value): string {
    if ($value === null) return '';
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
}

/**
 * Build a crisp uppercase abbreviation for a broadsheet column header.
 */
function broadsheetAbbreviateSubject(string $name, string $code = ''): string {
    $cleanName = trim(preg_replace('/\s+/', ' ', $name));
    $upperName = strtoupper($cleanName);

    // Common school subject abbreviations matching traditional broadsheets
    $known = [
        'MATHEMATICS' => 'MTH',
        'MATHS' => 'MTH',
        'GENERAL MATHEMATICS' => 'MTH',
        'ENGLISH LANGUAGE' => 'ENG',
        'ENGLISH STUDIES' => 'ENG',
        'ENGLISH' => 'ENG',
        'BASIC SCIENCE' => 'BSC',
        'BASIC TECHNOLOGY' => 'BTECH',
        'BUSINESS STUDIES' => 'BUS',
        'CIVIC EDUCATION' => 'CIV',
        'COMPUTER STUDIES' => 'COMP',
        'AGRICULTURAL SCIENCE' => 'AGR',
        'AGRIC SCIENCE' => 'AGR',
        'HOME ECONOMICS' => 'HEC',
        'SOCIAL STUDIES' => 'SOS',
        'SOCIAL STUDIES & CITIZENSHIP' => 'SSC',
        'PHYSICAL AND HEALTH EDUCATION' => 'PHE',
        'PHYSICAL & HEALTH EDUCATION' => 'PHE',
        'CHRISTIAN RELIGIOUS STUDIES' => 'CRS',
        'ISLAMIC RELIGIOUS STUDIES' => 'IRS',
        'ISLAMIC STUDIES' => 'IRS',
        'CULTURAL AND CREATIVE ARTS' => 'CCA',
        'CULTURAL & CREATIVE ARTS' => 'CCA',
        'CREATIVE ARTS' => 'CCA',
        'LITERATURE IN ENGLISH' => 'LIT',
        'LITERATURE' => 'LIT',
        'ECONOMICS' => 'ECO',
        'GOVERNMENT' => 'GOV',
        'GEOGRAPHY' => 'GEO',
        'HISTORY' => 'HIS',
        'FRENCH' => 'FRE',
        'ARABIC' => 'ARABIC',
        'HAUSA' => 'HAU',
        'YORUBA' => 'YOR',
        'IGBO' => 'IGB',
        'BIOLOGY' => 'BIO',
        'CHEMISTRY' => 'CHM',
        'PHYSICS' => 'PHY',
        'FURTHER MATHEMATICS' => 'FMTH',
        'FINANCIAL ACCOUNTING' => 'ACC',
        'COMMERCE' => 'COM',
        'MARKETING' => 'MKT',
        'TECHNICAL DRAWING' => 'TD',
        'DATA PROCESSING' => 'DP',
        'QUANTITATIVE REASONING' => 'QR',
        'VERBAL REASONING' => 'VR',
        'HANDWRITING' => 'HWR',
        'PHONICS' => 'PHN',
        'QURAN' => 'QUR',
        'QUR\'AN' => 'QUR',
        'TAJWEED' => 'TAJ',
        'ISLAMIC' => 'IRS',
        'INTENSIVE READING' => 'INT',
        'CRAFT' => 'CRAF',
        'CRAFTS' => 'CRAF',
        'DICTION' => 'DICT',
        'DIGITAL TECHNOLOGY' => 'DT',
        'SCIENCE' => 'SCI',
    ];
    if (isset($known[$upperName])) {
        return $known[$upperName];
    }

    // Already short name (e.g., IRS, ICT, CCA, PHE, Metu, Wantu)
    if (strlen($upperName) <= 6 && !str_contains($upperName, ' ')) {
        return $upperName;
    }

    // Short alpha-only subject code (ignore codes with trailing numbers like CIV001)
    $cleanCode = strtoupper(trim($code));
    if ($cleanCode !== '' && preg_match('/^[A-Z]{2,5}$/', $cleanCode)) {
        return $cleanCode;
    }

    // Multi-word: take initials up to 4 chars (or first 4 chars of single word)
    $words = preg_split('/[\s&\/\-]+/', $upperName);
    $words = array_values(array_filter($words, static fn(string $w): bool => $w !== '' && !in_array($w, ['AND', 'OF', 'IN', 'THE', 'TO', 'FOR'], true)));
    if (count($words) >= 2) {
        $initials = '';
        foreach ($words as $w) {
            $initials .= substr($w, 0, 1);
            if (strlen($initials) >= 4) break;
        }
        return $initials;
    }

    return substr($upperName, 0, 4);
}

/**
 * Assign unique column header labels across all subjects in a broadsheet.
 */
function broadsheetAssignLabels(array $subjects): array {
    $used = [];
    foreach ($subjects as &$subject) {
        $base = broadsheetAbbreviateSubject((string)$subject['name'], (string)($subject['code'] ?? ''));
        $label = $base;
        $suffix = 2;
        while (isset($used[$label])) {
            $label = $base . $suffix;
            $suffix++;
        }
        $used[$label] = true;
        $subject['short_label'] = $label;
    }
    unset($subject);
    return $subjects;
}

/**
 * Load class broadsheet data for either:
 * - mode = 'term' (single term: $term in [1,2,3])
 * - mode = 'cumulative' (average across 2 or 3 selected terms in $selectedTerms, Option B)
 */
function classBroadsheetLoad(
    mysqli $mysqli,
    int $sessionId,
    int $classId,
    string $mode = 'term',
    int $term = 1,
    array $selectedTerms = [1, 2, 3],
    bool $approvedOnly = false
): ?array {
    if ($sessionId <= 0 || $classId <= 0) {
        return null;
    }
    $mode = $mode === 'cumulative' ? 'cumulative' : 'term';
    if ($mode === 'term') {
        $term = max(1, min(3, $term));
        $activeTerms = [$term];
    } else {
        $activeTerms = cumulativeNormalizeTerms($selectedTerms);
        if (count($activeTerms) < 2) {
            return null;
        }
    }

    // Load session, class, school config
    $stmt = $mysqli->prepare("SELECT sess.name AS session_name, c.name AS class_name,
            COALESCE(sc.school_name, '') AS school_name,
            COALESCE(sc.school_address, '') AS school_address,
            COALESCE(sc.school_phone, '') AS school_phone,
            COALESCE(sc.logo_path, '') AS logo_path
        FROM academic_sessions sess
        JOIN classes c ON c.id = ?
        LEFT JOIN school_config sc ON sc.id = (SELECT MAX(id) FROM school_config)
        WHERE sess.id = ?
        LIMIT 1");
    $stmt->bind_param('ii', $classId, $sessionId);
    $stmt->execute();
    $meta = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$meta) return null;

    $releaseFilter = $approvedOnly
        ? "ts.release_status = 'approved'"
        : "ts.release_status IN ('approved','submitted','draft','recalled')";

    // Find matching result periods
    $placeholders = implode(',', array_fill(0, count($activeTerms), '?'));
    $types = 'ii' . str_repeat('i', count($activeTerms));
    $params = array_merge([$sessionId, $classId], $activeTerms);
    $stmt = $mysqli->prepare("SELECT id, term FROM result_periods WHERE session_id = ? AND class_id = ? AND term IN ({$placeholders}) ORDER BY term, id DESC");
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $pRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $periodsByTerm = [];
    foreach ($pRows as $pr) {
        $t = (int)$pr['term'];
        if (!isset($periodsByTerm[$t])) {
            $periodsByTerm[$t] = (int)$pr['id'];
        }
    }
    if (!$periodsByTerm) {
        return null;
    }

    // Compute maximum component total for this class & session
    $settingsStmt = $mysqli->prepare('SELECT COALESCE(ca_count, 3) AS ca_count, COALESCE(exam_count, 1) AS exam_count FROM class_result_settings WHERE class_id = ? AND session_id = ?');
    $settingsStmt->bind_param('ii', $classId, $sessionId);
    $settingsStmt->execute();
    $sRow = $settingsStmt->get_result()->fetch_assoc() ?: ['ca_count' => 3, 'exam_count' => 1];
    $settingsStmt->close();
    $counts = ['ca' => (int)$sRow['ca_count'], 'exam' => (int)$sRow['exam_count']];

    $compMax = [];
    $compStmt = $mysqli->prepare('SELECT component_type, component_number, max_score FROM class_result_component_names WHERE class_id = ? AND session_id = ?');
    $compStmt->bind_param('ii', $classId, $sessionId);
    $compStmt->execute();
    $cRes = $compStmt->get_result();
    while ($c = $cRes->fetch_assoc()) {
        $compMax[$c['component_type']][(int)$c['component_number']] = (float)$c['max_score'];
    }
    $compStmt->close();
    $termMaximum = 0.0;
    foreach ($counts as $type => $cnt) {
        for ($n = 1; $n <= $cnt; $n++) {
            $termMaximum += $compMax[$type][$n] ?? 100.0;
        }
    }

    // Load grade scale
    $gradeScale = [];
    $gradeRes = $mysqli->query('SELECT minimum_score, maximum_score, grade_letter, remark FROM grade_settings ORDER BY minimum_score');
    if ($gradeRes) {
        while ($g = $gradeRes->fetch_assoc()) {
            $gradeScale[] = $g;
        }
    }

    // Load all recorded student-subject totals across the active periods
    $periodIds = array_values($periodsByTerm);
    $pPlaceholders = implode(',', array_fill(0, count($periodIds), '?'));
    $pTypes = str_repeat('i', count($periodIds));
    $sql = "SELECT rp.term, ts.student_id, u.full_name, u.admission_number,
            subj.id AS subject_id, subj.name AS subject_name, COALESCE(subj.subject_code, '') AS subject_code,
            SUM(tsi.score) AS total_score,
            MAX(CASE WHEN ts.release_status <> 'approved' THEN 1 ELSE 0 END) AS has_unreleased
        FROM term_scores ts
        JOIN result_periods rp ON rp.id = ts.period_id
        JOIN users u ON u.id = ts.student_id
        JOIN subjects subj ON subj.id = ts.subject_id
        JOIN term_score_items tsi ON tsi.term_score_id = ts.id AND tsi.score IS NOT NULL
        WHERE ts.period_id IN ({$pPlaceholders}) AND {$releaseFilter}
        GROUP BY rp.term, ts.student_id, u.full_name, u.admission_number, subj.id, subj.name, subj.subject_code
        ORDER BY subj.name, subj.id, u.full_name";
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($pTypes, ...$periodIds);
    $stmt->execute();
    $res = $stmt->get_result();

    $subjects = [];
    $studentMap = [];
    $hasUnreleased = false;
    $termsWithData = [];

    while ($row = $res->fetch_assoc()) {
        $t = (int)$row['term'];
        $termsWithData[$t] = $t;
        if ((int)$row['has_unreleased'] === 1) {
            $hasUnreleased = true;
        }
        $subId = (int)$row['subject_id'];
        if (!isset($subjects[$subId])) {
            $subjects[$subId] = [
                'id' => $subId,
                'name' => (string)$row['subject_name'],
                'code' => (string)$row['subject_code'],
            ];
        }
        $stuId = (int)$row['student_id'];
        if (!isset($studentMap[$stuId])) {
            $studentMap[$stuId] = [
                'id' => $stuId,
                'full_name' => (string)$row['full_name'],
                'admission_number' => trim((string)($row['admission_number'] ?? '')) !== '' ? trim((string)$row['admission_number']) : '-',
                'raw_scores' => [],
                'scores' => [],
            ];
        }
        $rawTotal = (float)$row['total_score'];
        $normalizedScore = $termMaximum > 0
            ? ($rawTotal / $termMaximum) * 100.0
            : $rawTotal;
        $studentMap[$stuId]['raw_scores'][$subId][$t] = [
            'raw' => $rawTotal,
            'pct' => $normalizedScore,
        ];
    }
    $stmt->close();

    // Also include ALL subjects allocated/linked to this class so every subject
    // appears in the broadsheet header (even if no scores are entered for it yet).
    $taStmt = $mysqli->prepare("SELECT DISTINCT s.id AS subject_id, s.name AS subject_name, COALESCE(s.subject_code, '') AS subject_code
        FROM teacher_allocations ta
        JOIN subjects s ON s.id = ta.subject_id
        WHERE ta.class_id = ?
        ORDER BY s.name, s.id");
    $taStmt->bind_param('i', $classId);
    $taStmt->execute();
    $taRes = $taStmt->get_result();
    while ($subRow = $taRes->fetch_assoc()) {
        $subId = (int)$subRow['subject_id'];
        if (!isset($subjects[$subId])) {
            $subjects[$subId] = [
                'id' => $subId,
                'name' => (string)$subRow['subject_name'],
                'code' => (string)$subRow['subject_code'],
            ];
        }
    }
    $taStmt->close();

    // Track subject names already present so subject_class_link adds any remaining
    // class subjects without duplicating the same subject name (e.g. CIV001 + CIV002).
    $existingSubjectNames = [];
    foreach ($subjects as $s) {
        $existingSubjectNames[strtolower(trim((string)$s['name']))] = true;
    }

    $sclStmt = $mysqli->prepare("SELECT DISTINCT s.id AS subject_id, s.name AS subject_name, COALESCE(s.subject_code, '') AS subject_code
        FROM subject_class_link scl
        JOIN subjects s ON s.id = scl.subject_id
        WHERE scl.class_id = ?
        ORDER BY s.name, s.id");
    $sclStmt->bind_param('i', $classId);
    $sclStmt->execute();
    $sclRes = $sclStmt->get_result();
    while ($subRow = $sclRes->fetch_assoc()) {
        $subId = (int)$subRow['subject_id'];
        $nameKey = strtolower(trim((string)$subRow['subject_name']));
        if (!isset($subjects[$subId]) && !isset($existingSubjectNames[$nameKey])) {
            $subjects[$subId] = [
                'id' => $subId,
                'name' => (string)$subRow['subject_name'],
                'code' => (string)$subRow['subject_code'],
            ];
            $existingSubjectNames[$nameKey] = true;
        }
    }
    $sclStmt->close();

    if (!$studentMap || !$subjects) {
        return null;
    }

    ksort($termsWithData);

    // Assign unique short column labels and sort A-Z by header label (matching the broadsheet layout)
    $subjects = array_values(broadsheetAssignLabels($subjects));
    usort($subjects, static fn(array $a, array $b): int => strcasecmp($a['short_label'], $b['short_label']));

    // Compute per-student scores, subject count, total, average, and grade
    $rows = [];
    foreach ($studentMap as $stu) {
        $scores = [];
        $total = 0.0;
        $pctTotal = 0.0;
        $subjectCount = 0;

        foreach ($subjects as $subj) {
            $subId = (int)$subj['id'];
            if (empty($stu['raw_scores'][$subId])) {
                $scores[$subId] = null;
                continue;
            }
            $entries = $stu['raw_scores'][$subId];
            if ($mode === 'term') {
                $entry = reset($entries);
                $val = $entry['pct'];
                $pct = $entry['pct'];
            } else {
                // Option B: average only across selected terms with recorded score
                $sumPct = 0.0;
                $cnt = 0;
                foreach ($activeTerms as $t) {
                    if (isset($entries[$t])) {
                        $sumPct += $entries[$t]['pct'];
                        $cnt++;
                    }
                }
                if ($cnt === 0) {
                    $scores[$subId] = null;
                    continue;
                }
                $val = $sumPct / $cnt;
                $pct = $val;
            }
            $scores[$subId] = $val;
            $total += $val;
            $pctTotal += $pct;
            $subjectCount++;
        }

        if ($subjectCount === 0) continue;

        $average = $total / $subjectCount;
        $averagePct = $pctTotal / $subjectCount;
        $gradeInfo = cumulativeLookupGrade($averagePct, $gradeScale);

        $rows[] = [
            'id' => $stu['id'],
            'admission_number' => $stu['admission_number'],
            'full_name' => $stu['full_name'],
            'scores' => $scores,
            'subject_count' => $subjectCount,
            'total' => $total,
            'average' => $average,
            'average_pct' => $averagePct,
            'sort_avg' => round($average, 2),
            'sort_total' => round($total, 2),
            'grade' => $gradeInfo['letter'],
            'remark' => $gradeInfo['remark'],
            'rank' => 0,
            'position' => '',
        ];
    }

    if (!$rows) return null;

    // Sort by Average DESC, then TOTAL DESC, then Full Name ASC
    usort($rows, static function (array $a, array $b): int {
        if ($b['sort_avg'] <=> $a['sort_avg']) return $b['sort_avg'] <=> $a['sort_avg'];
        if ($b['sort_total'] <=> $a['sort_total']) return $b['sort_total'] <=> $a['sort_total'];
        return strcasecmp($a['full_name'], $b['full_name']);
    });

    // Standard competition ranking (1st, 2nd, 3rd, 13th, 13th, 15th...)
    $prevAvg = null;
    $currentRank = 0;
    foreach ($rows as $idx => &$row) {
        if ($prevAvg === null || $row['sort_avg'] !== $prevAvg) {
            $currentRank = $idx + 1;
            $prevAvg = $row['sort_avg'];
        }
        $row['rank'] = $currentRank;
        $row['position'] = broadsheetOrdinal($currentRank);
    }
    unset($row);

    $averages = array_column($rows, 'average');
    $studentCount = count($rows);
    $classAverage = $studentCount > 0 ? array_sum($averages) / $studentCount : 0.0;
    $highestAverage = $studentCount > 0 ? max($averages) : 0.0;
    $lowestAverage = $studentCount > 0 ? min($averages) : 0.0;

    $termSessionLabel = $mode === 'term'
        ? termLabel($term) . ' ' . $meta['session_name'] . ' Session'
        : 'Cumulative (' . implode(', ', array_map('cumulativeTermShortLabel', $activeTerms)) . ') ' . $meta['session_name'] . ' Session';

    return [
        'school' => [
            'name' => $meta['school_name'] ?: 'School',
            'address' => (string)$meta['school_address'],
            'phone' => (string)$meta['school_phone'],
            'logo_path' => (string)$meta['logo_path'],
        ],
        'session_id' => $sessionId,
        'session' => (string)$meta['session_name'],
        'class_id' => $classId,
        'class' => (string)$meta['class_name'],
        'mode' => $mode,
        'term' => $term,
        'terms' => $activeTerms,
        'terms_with_data' => array_values($termsWithData),
        'term_session_label' => $termSessionLabel,
        'term_maximum' => $termMaximum,
        'has_unreleased' => $hasUnreleased,
        'subjects' => $subjects,
        'rows' => $rows,
        'stats' => [
            'student_count' => $studentCount,
            'class_average' => $classAverage,
            'highest_average' => $highestAverage,
            'lowest_average' => $lowestAverage,
        ],
        'generated_at' => date('jS M Y, g:i:s a'),
    ];
}
