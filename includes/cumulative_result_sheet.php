<?php

/**
 * Normalize and validate selected term numbers for cumulative results.
 * Returns a sorted unique list of ints in [1, 2, 3].
 */
function cumulativeNormalizeTerms($rawTerms): array {
    if (!is_array($rawTerms)) {
        $rawTerms = [$rawTerms];
    }
    $valid = [];
    foreach ($rawTerms as $t) {
        $num = (int)$t;
        if ($num >= 1 && $num <= 3) {
            $valid[$num] = $num;
        }
    }
    ksort($valid);
    return array_values($valid);
}

/**
 * Short uppercase term header label matching the cumulative sheet format.
 */
function cumulativeTermHeader(int $term): string {
    return [1 => '1ST TERM', 2 => '2ND TERM', 3 => '3RD TERM'][$term] ?? 'TERM ' . $term;
}

/**
 * Short term label for badges and summaries.
 */
function cumulativeTermShortLabel(int $term): string {
    return [1 => '1st Term', 2 => '2nd Term', 3 => '3rd Term'][$term] ?? 'Term ' . $term;
}

/**
 * Look up grade letter and remark using the same rounding rule as term_result_sheet.php.
 */
function cumulativeLookupGrade(float $score, array $gradeScale): array {
    $lookupScore = (float)round($score, 0, PHP_ROUND_HALF_UP);
    foreach ($gradeScale as $grade) {
        if ($lookupScore >= (float)$grade['minimum_score'] && $lookupScore <= (float)$grade['maximum_score']) {
            return [
                'letter' => (string)$grade['grade_letter'],
                'remark' => (string)$grade['remark'],
            ];
        }
    }
    return ['letter' => '', 'remark' => ''];
}

/**
 * Format a numeric term score without unnecessary trailing zeros (up to 2 decimals).
 */
function cumulativeFormatTermScore(?float $value): string {
    if ($value === null) return '-';
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
}

/**
 * Load all academic sessions ordered by current/newest first.
 */
function cumulativeResultSessions(mysqli $mysqli): array {
    $rows = [];
    $res = $mysqli->query('SELECT id, name, is_current FROM academic_sessions ORDER BY is_current DESC, name DESC');
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/**
 * Load classes that have result periods in the given session.
 */
function cumulativeResultClasses(mysqli $mysqli, int $sessionId): array {
    if ($sessionId <= 0) return [];
    $stmt = $mysqli->prepare("SELECT DISTINCT c.id, c.name
        FROM result_periods rp
        JOIN classes c ON c.id = rp.class_id
        WHERE rp.session_id = ?
        ORDER BY c.name");
    $stmt->bind_param('i', $sessionId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Load available term numbers that have at least one recorded score for a session/class.
 */
function cumulativeAvailableTermsForClass(mysqli $mysqli, int $sessionId, int $classId, bool $approvedOnly = false): array {
    if ($sessionId <= 0 || $classId <= 0) return [];
    $releaseFilter = $approvedOnly
        ? "ts.release_status = 'approved'"
        : "ts.release_status IN ('approved','submitted','draft','recalled')";
    $stmt = $mysqli->prepare("SELECT DISTINCT rp.term
        FROM result_periods rp
        JOIN term_scores ts ON ts.period_id = rp.id AND {$releaseFilter}
        WHERE rp.session_id = ? AND rp.class_id = ?
          AND EXISTS (
              SELECT 1 FROM term_score_items tsi
              WHERE tsi.term_score_id = ts.id AND tsi.score IS NOT NULL
          )
        ORDER BY rp.term");
    $stmt->bind_param('ii', $sessionId, $classId);
    $stmt->execute();
    $res = $stmt->get_result();
    $terms = [];
    while ($row = $res->fetch_assoc()) {
        $terms[] = (int)$row['term'];
    }
    $stmt->close();
    return $terms;
}

/**
 * Load the list of students with recorded scores in a session/class,
 * along with per-term availability and cumulative average for the selected terms.
 */
function cumulativeResultStudents(mysqli $mysqli, int $sessionId, int $classId, array $selectedTerms, bool $approvedOnly = false): array {
    $selectedTerms = cumulativeNormalizeTerms($selectedTerms);
    if ($sessionId <= 0 || $classId <= 0) return [];

    $releaseFilter = $approvedOnly
        ? "ts.release_status = 'approved'"
        : "ts.release_status IN ('approved','submitted','draft','recalled')";

    $stmt = $mysqli->prepare("SELECT DISTINCT u.id, u.full_name, u.admission_number
        FROM term_scores ts
        JOIN result_periods rp ON rp.id = ts.period_id
        JOIN users u ON u.id = ts.student_id
        WHERE rp.session_id = ? AND rp.class_id = ? AND {$releaseFilter}
          AND EXISTS (
              SELECT 1 FROM term_score_items tsi
              WHERE tsi.term_score_id = ts.id AND tsi.score IS NOT NULL
          )
        ORDER BY u.full_name, u.id");
    $stmt->bind_param('ii', $sessionId, $classId);
    $stmt->execute();
    $baseStudents = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (!$baseStudents) return [];

    // Fetch per-student term availability & release status summary in one query
    $statusStmt = $mysqli->prepare("SELECT ts.student_id, rp.term,
            SUM(CASE WHEN ts.release_status = 'approved' THEN 1 ELSE 0 END) AS approved_count,
            COUNT(*) AS total_count
        FROM term_scores ts
        JOIN result_periods rp ON rp.id = ts.period_id
        WHERE rp.session_id = ? AND rp.class_id = ? AND {$releaseFilter}
          AND EXISTS (
              SELECT 1 FROM term_score_items tsi
              WHERE tsi.term_score_id = ts.id AND tsi.score IS NOT NULL
          )
        GROUP BY ts.student_id, rp.term");
    $statusStmt->bind_param('ii', $sessionId, $classId);
    $statusStmt->execute();
    $termMeta = [];
    $res = $statusStmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $sid = (int)$row['student_id'];
        $t = (int)$row['term'];
        $termMeta[$sid][$t] = [
            'approved' => ((int)$row['approved_count'] === (int)$row['total_count']),
            'subjects' => (int)$row['total_count'],
        ];
    }
    $statusStmt->close();

    $students = [];
    foreach ($baseStudents as $row) {
        $sid = (int)$row['id'];
        $sheet = count($selectedTerms) >= 2
            ? cumulativeResultSheetLoad($mysqli, $sid, $sessionId, $selectedTerms, $classId, $approvedOnly)
            : null;
        $students[] = [
            'id' => $sid,
            'full_name' => $row['full_name'],
            'admission_number' => $row['admission_number'] ?: 'Not recorded',
            'terms' => $termMeta[$sid] ?? [],
            'subject_count' => $sheet ? (int)$sheet['summary']['subjects'] : 0,
            'overall_average' => $sheet ? $sheet['summary']['overall_average'] : null,
            'overall_grade' => $sheet ? $sheet['summary']['overall_grade'] : '',
            'has_cumulative' => $sheet !== null,
        ];
    }
    return $students;
}

/**
 * Load a single student's cumulative result sheet for a session across 2 or 3 selected terms.
 * Option B averaging: per-subject average divides ONLY by selected terms with a recorded score.
 */
function cumulativeResultSheetLoad(
    mysqli $mysqli,
    int $studentId,
    int $sessionId,
    array $selectedTerms,
    ?int $classId = null,
    bool $approvedOnly = false
): ?array {
    $selectedTerms = cumulativeNormalizeTerms($selectedTerms);
    if ($studentId <= 0 || $sessionId <= 0 || count($selectedTerms) < 2) {
        return null;
    }

    $releaseFilter = $approvedOnly
        ? "ts.release_status = 'approved'"
        : "ts.release_status IN ('approved','submitted','draft','recalled')";

    // Load student, session, school config
    $stmt = $mysqli->prepare("SELECT u.id AS student_id, u.full_name, u.admission_number, u.passport, u.class_id AS current_class_id,
            sess.name AS session_name,
            COALESCE(sc.school_name, '') AS school_name,
            COALESCE(sc.school_address, '') AS school_address,
            COALESCE(sc.school_phone, '') AS school_phone,
            COALESCE(sc.logo_path, '') AS logo_path,
            COALESCE(sc.head_signature_path, '') AS head_signature_path,
            COALESCE(sc.principal_signature_path, '') AS principal_signature_path,
            COALESCE(sc.school_stamp_path, '') AS school_stamp_path
        FROM users u
        JOIN academic_sessions sess ON sess.id = ?
        LEFT JOIN school_config sc ON sc.id = (SELECT MAX(id) FROM school_config)
        WHERE u.id = ?
        LIMIT 1");
    $stmt->bind_param('ii', $sessionId, $studentId);
    $stmt->execute();
    $base = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$base) return null;

    // Determine matching result_periods for the selected terms
    $placeholders = implode(',', array_fill(0, count($selectedTerms), '?'));
    $types = 'ii' . str_repeat('i', count($selectedTerms));
    $params = array_merge([$sessionId, $studentId], $selectedTerms);
    $classClause = '';
    if ($classId !== null && $classId > 0) {
        $classClause = ' AND rp.class_id = ?';
        $types .= 'i';
        $params[] = $classId;
    }

    $sql = "SELECT DISTINCT rp.id AS period_id, rp.class_id, rp.term, c.name AS class_name
        FROM result_periods rp
        JOIN classes c ON c.id = rp.class_id
        JOIN term_scores ts ON ts.period_id = rp.id AND ts.student_id = ? AND {$releaseFilter}
        WHERE rp.session_id = ? AND rp.term IN ({$placeholders}){$classClause}
          AND EXISTS (
              SELECT 1 FROM term_score_items tsi
              WHERE tsi.term_score_id = ts.id AND tsi.score IS NOT NULL
          )
        ORDER BY rp.term, rp.id DESC";
    // Reorder first two params to match SQL (? student_id, ? session_id)
    $params[0] = $studentId;
    $params[1] = $sessionId;

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $periodRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (!$periodRows) return null;

    // Keep one period per term (most recent matching period)
    $periodsByTerm = [];
    foreach ($periodRows as $pr) {
        $t = (int)$pr['term'];
        if (!isset($periodsByTerm[$t])) {
            $periodsByTerm[$t] = $pr;
        }
    }
    ksort($periodsByTerm);

    // Resolve class & signatories from explicit $classId or latest period's class
    $latestPeriod = end($periodsByTerm);
    $resolvedClassId = ($classId !== null && $classId > 0) ? $classId : (int)$latestPeriod['class_id'];
    $resolvedClassName = (string)$latestPeriod['class_name'];

    $sigStmt = $mysqli->prepare("SELECT c.name AS class_name,
            head_sig.title AS head_teacher_title, head_u.full_name AS head_teacher_name,
            head_sig.signature_path AS head_teacher_staff_signature_path,
            prin_sig.title AS principal_title, prin_u.full_name AS principal_name,
            prin_sig.signature_path AS principal_staff_signature_path
        FROM classes c
        LEFT JOIN class_report_signatories head_sig ON head_sig.class_id = c.id AND head_sig.position = 'head_teacher'
        LEFT JOIN users head_u ON head_u.id = head_sig.staff_id
        LEFT JOIN class_report_signatories prin_sig ON prin_sig.class_id = c.id AND prin_sig.position = 'principal'
        LEFT JOIN users prin_u ON prin_u.id = prin_sig.staff_id
        WHERE c.id = ?
        LIMIT 1");
    $sigStmt->bind_param('i', $resolvedClassId);
    $sigStmt->execute();
    $sigRow = $sigStmt->get_result()->fetch_assoc() ?: [];
    $sigStmt->close();

    if (!empty($sigRow['class_name'])) {
        $resolvedClassName = (string)$sigRow['class_name'];
    }

    $signatoryPosition = !empty($sigRow['principal_name']) ? 'principal' : 'head_teacher';
    $signatoryTitle = $signatoryPosition === 'principal'
        ? ($sigRow['principal_title'] ?? 'Principal')
        : ($sigRow['head_teacher_title'] ?? 'Head Teacher');
    $signatoryName = $signatoryPosition === 'principal'
        ? ($sigRow['principal_name'] ?? '')
        : ($sigRow['head_teacher_name'] ?? '');
    $signatoryStaffSig = $signatoryPosition === 'principal'
        ? ($sigRow['principal_staff_signature_path'] ?? '')
        : ($sigRow['head_teacher_staff_signature_path'] ?? '');
    $signatorySchoolSig = $signatoryPosition === 'principal'
        ? $base['principal_signature_path']
        : $base['head_signature_path'];
    $principalSignaturePath = ($sigRow['principal_staff_signature_path'] ?? '') ?: ($base['principal_signature_path'] ?? '');

    // Load grade scale
    $gradeScale = [];
    $gradeRes = $mysqli->query('SELECT minimum_score, maximum_score, grade_letter, remark FROM grade_settings ORDER BY minimum_score');
    if ($gradeRes) {
        while ($g = $gradeRes->fetch_assoc()) {
            $gradeScale[] = $g;
        }
    }

    // Cache component maximum total per (class_id, session_id)
    $maxCache = [];
    $getMaxTotal = static function (int $cId) use ($mysqli, $sessionId, &$maxCache): float {
        if (isset($maxCache[$cId])) return $maxCache[$cId];
        $settingsStmt = $mysqli->prepare('SELECT COALESCE(ca_count, 3) AS ca_count, COALESCE(exam_count, 1) AS exam_count FROM class_result_settings WHERE class_id = ? AND session_id = ?');
        $settingsStmt->bind_param('ii', $cId, $sessionId);
        $settingsStmt->execute();
        $sRow = $settingsStmt->get_result()->fetch_assoc() ?: ['ca_count' => 3, 'exam_count' => 1];
        $settingsStmt->close();
        $counts = ['ca' => (int)$sRow['ca_count'], 'exam' => (int)$sRow['exam_count']];

        $compMax = [];
        $compStmt = $mysqli->prepare('SELECT component_type, component_number, max_score FROM class_result_component_names WHERE class_id = ? AND session_id = ?');
        $compStmt->bind_param('ii', $cId, $sessionId);
        $compStmt->execute();
        $cRes = $compStmt->get_result();
        while ($c = $cRes->fetch_assoc()) {
            $compMax[$c['component_type']][(int)$c['component_number']] = (float)$c['max_score'];
        }
        $compStmt->close();

        $totalMax = 0.0;
        foreach ($counts as $type => $cnt) {
            for ($n = 1; $n <= $cnt; $n++) {
                $totalMax += $compMax[$type][$n] ?? 100.0;
            }
        }
        $maxCache[$cId] = $totalMax;
        return $totalMax;
    };

    // Fetch subject totals per term
    $subjects = [];
    $termsWithData = [];
    $hasUnreleasedScores = false;

    foreach ($periodsByTerm as $term => $periodRow) {
        $pid = (int)$periodRow['period_id'];
        $pClassId = (int)$periodRow['class_id'];
        $termMaximum = $getMaxTotal($pClassId);

        $stmt = $mysqli->prepare("SELECT subj.id AS subject_id, subj.name AS subject_name,
                SUM(tsi.score) AS total_score,
                MAX(CASE WHEN ts.release_status <> 'approved' THEN 1 ELSE 0 END) AS has_unreleased
            FROM term_scores ts
            JOIN subjects subj ON subj.id = ts.subject_id
            JOIN term_score_items tsi ON tsi.term_score_id = ts.id AND tsi.score IS NOT NULL
            WHERE ts.period_id = ? AND ts.student_id = ? AND {$releaseFilter}
            GROUP BY subj.id, subj.name
            ORDER BY subj.name, subj.id");
        $stmt->bind_param('ii', $pid, $studentId);
        $stmt->execute();
        $res = $stmt->get_result();
        $foundInTerm = false;
        while ($row = $res->fetch_assoc()) {
            $foundInTerm = true;
            if ((int)$row['has_unreleased'] === 1) {
                $hasUnreleasedScores = true;
            }
            $sid = (int)$row['subject_id'];
            if (!isset($subjects[$sid])) {
                $subjects[$sid] = [
                    'id' => $sid,
                    'name' => (string)$row['subject_name'],
                    'terms' => [],
                    'average' => null,
                    'average_grade' => '',
                    'average_remark' => '',
                    'recorded_term_count' => 0,
                ];
            }
            $rawTotal = (float)$row['total_score'];
            $percentage = $termMaximum > 0 ? ($rawTotal / $termMaximum) * 100.0 : $rawTotal;
            $gradeInfo = cumulativeLookupGrade($percentage, $gradeScale);
            $subjects[$sid]['terms'][$term] = [
                'score' => $percentage,
                'raw_total' => $rawTotal,
                'maximum' => $termMaximum,
                'grade' => $gradeInfo['letter'],
                'remark' => $gradeInfo['remark'],
            ];
        }
        $stmt->close();
        if ($foundInTerm) {
            $termsWithData[] = $term;
        }
    }

    if (!$subjects) return null;

    // Sort subjects alphabetically (case-insensitive)
    uasort($subjects, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

    // Option B: divide each subject's average ONLY by the selected terms where it has a score
    $subjectAverageSum = 0.0;
    $subjectCount = 0;
    foreach ($subjects as &$subject) {
        $sum = 0.0;
        $cnt = 0;
        foreach ($selectedTerms as $t) {
            if (isset($subject['terms'][$t])) {
                $sum += $subject['terms'][$t]['score'];
                $cnt++;
            }
        }
        if ($cnt > 0) {
            $avg = $sum / $cnt;
            $g = cumulativeLookupGrade($avg, $gradeScale);
            $subject['average'] = $avg;
            $subject['average_grade'] = $g['letter'];
            $subject['average_remark'] = $g['remark'];
            $subject['recorded_term_count'] = $cnt;
            $subjectAverageSum += $avg;
            $subjectCount++;
        }
    }
    unset($subject);

    $overallAverage = $subjectCount > 0 ? ($subjectAverageSum / $subjectCount) : null;
    $overallGrade = '';
    $overallRemark = '';
    if ($overallAverage !== null) {
        $og = cumulativeLookupGrade($overallAverage, $gradeScale);
        $overallGrade = $og['letter'];
        $overallRemark = $og['remark'];
    }

    return [
        'student' => [
            'id' => (int)$base['student_id'],
            'name' => (string)$base['full_name'],
            'admission_number' => $base['admission_number'] ?: 'Not recorded',
            'passport' => (string)($base['passport'] ?? ''),
        ],
        'school' => [
            'name' => $base['school_name'] ?: 'School',
            'address' => (string)$base['school_address'],
            'phone' => (string)$base['school_phone'],
            'logo_path' => (string)$base['logo_path'],
            'signatory_signature_path' => $signatoryStaffSig ?: ($signatoryName ? '' : $signatorySchoolSig),
            'principal_signature_path' => $principalSignaturePath,
            'stamp_path' => (string)$base['school_stamp_path'],
        ],
        'signatory' => [
            'position' => $signatoryPosition,
            'title' => $signatoryTitle,
            'name' => $signatoryName,
        ],
        'session_id' => $sessionId,
        'session' => (string)$base['session_name'],
        'class_id' => $resolvedClassId,
        'class' => $resolvedClassName,
        'terms' => $selectedTerms,
        'terms_with_data' => $termsWithData,
        'has_unreleased' => $hasUnreleasedScores,
        'grade_scale' => array_reverse($gradeScale),
        'subjects' => array_values($subjects),
        'summary' => [
            'subjects' => $subjectCount,
            'overall_average' => $overallAverage,
            'overall_grade' => $overallGrade,
            'overall_remark' => $overallRemark,
        ],
    ];
}
