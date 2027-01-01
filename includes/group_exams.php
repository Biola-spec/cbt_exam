<?php
require_once __DIR__ . '/exam_schedule.php';
require_once __DIR__ . '/results_sheet.php';
require_once __DIR__ . '/exam_tools.php';

/**
 * Check whether the group-exam migration tables exist in the current database.
 */
function groupExamTablesReady(mysqli $mysqli): bool {
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $needed = ['exam_groups', 'exam_group_items', 'exam_group_attempts', 'exam_group_attempt_questions'];
    $found = 0;
    $stmt = $mysqli->prepare(
        "SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?)"
    );
    if (!$stmt) {
        $ready = false;
        return false;
    }
    $stmt->bind_param('ssss', $needed[0], $needed[1], $needed[2], $needed[3]);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $found = (int)($row['cnt'] ?? 0);
    $ready = ($found === 4);
    return $ready;
}

/** Retake permissions are an optional upgrade and must not hide existing group exams. */
function groupExamRetakeOverridesReady(mysqli $mysqli): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    $stmt = $mysqli->prepare("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='exam_group_retake_overrides'");
    if (!$stmt) return $ready = false;
    $stmt->execute();
    $ready = (int)($stmt->get_result()->fetch_assoc()['cnt'] ?? 0) === 1;
    $stmt->close();
    return $ready;
}

function groupExamNowString(): string {
    return examScheduleNow()->format('Y-m-d H:i:s');
}

function groupExamNormalizeCode(?string $code): string {
    $clean = strtoupper(trim((string)$code));
    return preg_replace('/[^A-Z0-9_-]/', '', $clean);
}

function groupExamGenerateCode(mysqli $mysqli): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $maxIdx = strlen($alphabet) - 1;
    $checkStmt = $mysqli->prepare('SELECT 1 FROM exam_groups WHERE group_code = ? LIMIT 1');
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 6; $i++) {
            $suffix .= $alphabet[random_int(0, $maxIdx)];
        }
        $code = 'GRP-' . $suffix;
        if (!$checkStmt) {
            return $code;
        }
        $checkStmt->bind_param('s', $code);
        $checkStmt->execute();
        if (!$checkStmt->get_result()->fetch_row()) {
            $checkStmt->close();
            return $code;
        }
    }
    if ($checkStmt) {
        $checkStmt->close();
    }
    return 'GRP-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
}

function groupExamEnsureGroupCode(mysqli $mysqli, int $groupId): string {
    $stmt = $mysqli->prepare('SELECT group_code FROM exam_groups WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param('i', $groupId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($row && !empty($row['group_code'])) {
        return (string)$row['group_code'];
    }
    $newCode = groupExamGenerateCode($mysqli);
    $upd = $mysqli->prepare('UPDATE exam_groups SET group_code = ? WHERE id = ? AND (group_code IS NULL OR group_code = \'\')');
    if ($upd) {
        $upd->bind_param('si', $newCode, $groupId);
        $upd->execute();
        $upd->close();
    }
    return $newCode;
}

/** Keep a multi-subject entrance or teacher interview exam backed by the normal one-sitting group exam flow. */
function groupExamSyncStudentEntranceExam(mysqli $mysqli, int $examId): ?int {
    if ($examId <= 0 || !groupExamTablesReady($mysqli)) return null;
    $stmt = $mysqli->prepare("SELECT e.title,e.is_published,ee.candidate_type,ee.target_class_id,es.id AS exam_subject_id,es.time_limit,es.availability_start,es.availability_end,es.show_calculator,
        (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id=es.id AND COALESCE(q.question_type,'objective')='objective') AS question_count
        FROM exams e JOIN exam_subjects es ON es.exam_id=e.id JOIN entrance_exams ee ON ee.exam_subject_id=es.id
        WHERE e.id=? AND ee.candidate_type IN ('student','teacher') ORDER BY es.id");
    $stmt->bind_param('i',$examId); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    $hasReadyObjectiveBank = count($rows) >= 2;
    foreach ($rows as $row) if ((int)$row['question_count'] < 1) $hasReadyObjectiveBank = false;
    if (!$hasReadyObjectiveBank) {
        $existingStmt=$mysqli->prepare('SELECT id FROM exam_groups WHERE exam_id=? LIMIT 1'); $existingStmt->bind_param('i',$examId); $existingStmt->execute(); $existingGroup=$existingStmt->get_result()->fetch_assoc(); $existingStmt->close();
        if ($existingGroup) {
            $existingId=(int)$existingGroup['id']; $attemptStmt=$mysqli->prepare('SELECT COUNT(*) AS n FROM exam_group_attempts WHERE group_id=?'); $attemptStmt->bind_param('i',$existingId); $attemptStmt->execute(); $attemptCount=(int)$attemptStmt->get_result()->fetch_assoc()['n']; $attemptStmt->close();
            if ($attemptCount===0) { $deleteGroup=$mysqli->prepare('DELETE FROM exam_groups WHERE id=?'); $deleteGroup->bind_param('i',$existingId); $deleteGroup->execute(); $deleteGroup->close(); }
        }
        return null;
    }
    $isTeacherInterview = ($rows[0]['candidate_type'] ?? 'student') === 'teacher';
    $classId=(int)$rows[0]['target_class_id'];
    $duration=0;
    $starts=[];
    $ends=[];
    $showCalc=0;
    $showFourFig=false;
    foreach($rows as $row){
        if(!$isTeacherInterview && (int)$row['target_class_id']!==$classId) return null;
        $duration+=(int)$row['time_limit'];
        if(!empty($row['availability_start'])) $starts[]=(string)$row['availability_start'];
        if(!empty($row['availability_end'])) $ends[]=(string)$row['availability_end'];
        if(!empty($row['show_calculator'])) $showCalc=1;
        if(examToolsGetFourFigure($mysqli,'subject',(int)$row['exam_subject_id'])) $showFourFig=true;
    }
    $duration=max(1,$duration);
    $enabled=(int)$rows[0]['is_published'];
    $start=$starts?min($starts):'2000-01-01 00:00:00';
    $end=$ends?max($ends):'2099-12-31 23:59:59';
    $title=(string)$rows[0]['title'];
    $desc=$isTeacherInterview ? 'Teacher interview examination' : 'Student entrance examination';
    $stmt=$mysqli->prepare('SELECT id FROM exam_groups WHERE exam_id=? LIMIT 1'); $stmt->bind_param('i',$examId); $stmt->execute(); $group=$stmt->get_result()->fetch_assoc(); $stmt->close();
    if($group){
        $groupId=(int)$group['id'];
        $attemptCheck=$mysqli->prepare('SELECT COUNT(*) AS n FROM exam_group_attempts WHERE group_id=?'); $attemptCheck->bind_param('i',$groupId); $attemptCheck->execute(); $hasAttempts=(int)$attemptCheck->get_result()->fetch_assoc()['n']>0; $attemptCheck->close();
        if($hasAttempts){
            $updateMeta=$mysqli->prepare('UPDATE exam_groups SET title=?,duration_minutes=?,availability_start=?,availability_end=?,show_calculator=?,is_enabled=? WHERE id=?');
            $updateMeta->bind_param('sissiii',$title,$duration,$start,$end,$showCalc,$enabled,$groupId); $updateMeta->execute(); $updateMeta->close();
            examToolsSetFourFigure($mysqli,'group',$groupId,$showFourFig);
            $itemUpsert=$mysqli->prepare('INSERT INTO exam_group_items (group_id,exam_subject_id,question_count,tab_order) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE question_count=VALUES(question_count),tab_order=VALUES(tab_order)');
            foreach($rows as $index=>$row){ $subjectId=(int)$row['exam_subject_id']; $count=(int)$row['question_count']; $order=$index+1; $itemUpsert->bind_param('iiii',$groupId,$subjectId,$count,$order); $itemUpsert->execute(); }
            $itemUpsert->close();
            return $groupId;
        }
        $update=$mysqli->prepare('UPDATE exam_groups SET title=?,description=?,class_id=?,duration_minutes=?,availability_start=?,availability_end=?,show_calculator=?,is_enabled=? WHERE id=?');
        $update->bind_param('ssiissiii',$title,$desc,$classId,$duration,$start,$end,$showCalc,$enabled,$groupId); $update->execute(); $update->close();
        examToolsSetFourFigure($mysqli,'group',$groupId,$showFourFig);
        $delete=$mysqli->prepare('DELETE FROM exam_group_items WHERE group_id=?'); $delete->bind_param('i',$groupId); $delete->execute(); $delete->close();
    }else{
        $code=groupExamGenerateCode($mysqli); $creator=(int)($mysqli->query('SELECT id FROM users WHERE role=\'admin\' ORDER BY id LIMIT 1')->fetch_assoc()['id']??0);
        $insert=$mysqli->prepare('INSERT INTO exam_groups (exam_id,title,group_code,description,class_id,duration_minutes,availability_start,availability_end,show_calculator,is_enabled,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,NULLIF(?,0))');
        $insert->bind_param('isssiissiii',$examId,$title,$code,$desc,$classId,$duration,$start,$end,$showCalc,$enabled,$creator); $insert->execute(); $groupId=(int)$insert->insert_id; $insert->close();
        examToolsSetFourFigure($mysqli,'group',$groupId,$showFourFig);
    }
    $itemInsert=$mysqli->prepare('INSERT INTO exam_group_items (group_id,exam_subject_id,question_count,tab_order) VALUES (?,?,?,?)');
    foreach($rows as $index=>$row){ $subjectId=(int)$row['exam_subject_id']; $count=(int)$row['question_count']; $order=$index+1; $itemInsert->bind_param('iiii',$groupId,$subjectId,$count,$order); $itemInsert->execute(); }
    $itemInsert->close();
    return $groupId;
}

function groupExamIsGroupCodeSession(): bool {
    return function_exists('isPublicExamSession')
        && isPublicExamSession()
        && !empty($_SESSION['group_code'])
        && !empty($_SESSION['group_exam_id']);
}

function groupExamSessionGroupId(): int {
    return groupExamIsGroupCodeSession() ? (int)$_SESSION['group_exam_id'] : 0;
}

function groupExamAuthenticateByCode(mysqli $mysqli, string $email, string $rawCode): ?array {
    $email = strtolower(trim($email));
    $code = groupExamNormalizeCode($rawCode);
    if ($email === '' || $code === '' || !groupExamTablesReady($mysqli)) {
        return null;
    }
    $stmt = $mysqli->prepare(
        "SELECT u.id, u.email, u.full_name, u.role, eg.id AS group_id, eg.title AS group_title, eg.group_code
         FROM users u
         JOIN exam_groups eg ON eg.class_id = u.class_id
         WHERE LOWER(u.email) = ?
           AND u.role = 'student'
           AND u.is_active = 1
           AND u.class_id IS NOT NULL
           AND UPPER(eg.group_code) = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('ss', $email, $code);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function groupExamScheduleState(array $group, ?DateTimeImmutable $now = null): string {
    if (empty($group['is_enabled'])) {
        return 'paused';
    }
    return examScheduleState(
        $group['availability_start'] ?? null,
        $group['availability_end'] ?? null,
        $now ?: examScheduleNow()
    );
}

function groupExamIsSubjectGrouped(mysqli $mysqli, int $examSubjectId): bool {
    if ($examSubjectId <= 0 || !groupExamTablesReady($mysqli)) {
        return false;
    }
    $stmt = $mysqli->prepare('SELECT 1 FROM exam_group_items WHERE exam_subject_id = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $examSubjectId);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $exists;
}

function groupExamIsExamGrouped(mysqli $mysqli, int $examId): bool {
    if ($examId <= 0 || !groupExamTablesReady($mysqli)) {
        return false;
    }
    $stmt = $mysqli->prepare('SELECT 1 FROM exam_groups WHERE exam_id = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $examId);
    $stmt->execute();
    $exists = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $exists;
}

function groupExamGetByExamId(mysqli $mysqli, int $examId): ?array {
    if ($examId <= 0 || !groupExamTablesReady($mysqli)) {
        return null;
    }
    $stmt = $mysqli->prepare('SELECT * FROM exam_groups WHERE exam_id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $examId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function groupExamSanitizeHtml(string $text): string {
    $allowed_tags = '<p><br><strong><em><b><i><u><img><span><div><ul><ol><li><h1><h2><h3><h4><h5><h6><math><mrow><mi><mn><mo><mtext><ms><mspace><mfrac><msqrt><mroot><msup><msub><msubsup><munderover><munder><mover><mmultiscripts><mtable><mtr><mtd><mfenced><menclose><mstyle><mpadded><mphantom><merror><annotation><semantics><maction><maligngroup><malignmark><mprescripts><none><svg><g><rect><ellipse><circle><line><polygon><polyline><path><text><tspan><table><thead><tbody><tfoot><tr><th><td><sup><sub>';
    $text = strip_tags($text, $allowed_tags);
    $text = preg_replace('/(<[^>]+) on[a-zA-Z]*\s*=\s*"[^"]*"/i', '$1', $text);
    $text = preg_replace("/(<[^>]+) on[a-zA-Z]*\s*=\s*'[^']*'/i", '$1', $text);
    $text = preg_replace('/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '$1=$2#$2', $text);
    return $text;
}

function groupExamEnsureUtf8(string $content): string {
    if (mb_check_encoding($content, 'UTF-8')) {
        return $content;
    }
    foreach (['Windows-1252', 'ISO-8859-1'] as $encoding) {
        if (mb_check_encoding($content, $encoding)) {
            return mb_convert_encoding($content, 'UTF-8', $encoding);
        }
    }
    return mb_convert_encoding($content, 'UTF-8', 'auto');
}

function groupExamDecodeHtml(string $content): string {
    $decoded = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $levels = 0;
    while ($decoded !== $content && $levels < 3) {
        $content = $decoded;
        $decoded = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $levels++;
    }
    return $decoded;
}

function groupExamCleanQuestionHtml(?string $text): string {
    $text = (string)$text;
    $text = groupExamDecodeHtml($text);
    $text = groupExamEnsureUtf8($text);
    return groupExamSanitizeHtml($text);
}

function groupExamCleanOptionHtml(?string $text): string {
    $text = (string)$text;
    $text = groupExamDecodeHtml($text);
    $text = groupExamEnsureUtf8($text);
    $text = preg_replace('/^\s*\*{0,2}[A-F]\.\*{0,2}\s*/iu', '', $text);
    $text = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $text);
    $text = groupExamSanitizeHtml($text);
    $text = preg_replace('/[\r\n\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    $text = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $text);
    return $text;
}

function groupExamOptionHasContent(?string $value): bool {
    $raw = (string)$value;
    if (trim($raw) === '') {
        return false;
    }
    if (preg_match('/<(img|svg|math)\b/i', $raw)) {
        return true;
    }
    $decoded = groupExamDecodeHtml($raw);
    if (preg_match('/<(img|svg|math)\b/i', $decoded)) {
        return true;
    }
    $plain = strip_tags($decoded);
    $plain = preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', '', $plain);
    return $plain !== '';
}

function groupExamAvailableOptionLetters(array $question): array {
    $map = [
        'A' => 'option_a',
        'B' => 'option_b',
        'C' => 'option_c',
        'D' => 'option_d',
        'E' => 'option_e',
        'F' => 'option_f',
    ];
    $letters = [];
    foreach ($map as $letter => $col) {
        if (array_key_exists($col, $question) && groupExamOptionHasContent($question[$col])) {
            $letters[] = $letter;
        }
    }
    return $letters;
}

function groupExamShuffleArray(array &$items): void {
    $count = count($items);
    for ($i = $count - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        if ($i !== $j) {
            $tmp = $items[$i];
            $items[$i] = $items[$j];
            $items[$j] = $tmp;
        }
    }
}

function groupExamBuildOptionOrder(array $question): string {
    $letters = groupExamAvailableOptionLetters($question);
    // Ensure the correct answer is always included if present
    $correct = strtoupper(trim((string)($question['correct_answer'] ?? '')));
    if (in_array($correct, ['A', 'B', 'C', 'D', 'E', 'F'], true) && !in_array($correct, $letters, true)) {
        $letters[] = $correct;
    }
    if (empty($letters)) {
        return 'ABCD';
    }
    groupExamShuffleArray($letters);
    return implode('', $letters);
}

/**
 * Sync moved `exam_subjects` rows' schedule, duration, calculator, and auto-publish state
 * with the group's settings. Does NOT touch any other classes' subjects in the same exam.
 */
function groupExamSyncBackingExam(mysqli $mysqli, int $groupId): void {
    $stmt = $mysqli->prepare('SELECT * FROM exam_groups WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('i', $groupId);
    $stmt->execute();
    $group = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$group) {
        return;
    }

    $pubFlag = (int)$group['is_enabled'] === 1 ? 1 : 0;
    // A subject may belong to several groups. Group timing and calculator
    // settings are read from exam_groups for each sitting.
    if ($pubFlag === 1) {
        $stmt = $mysqli->prepare(
            'UPDATE exam_subjects es
             JOIN exam_group_items egi ON egi.exam_subject_id = es.id
             SET es.is_published = 1, es.published_at = COALESCE(es.published_at, NOW())
             WHERE egi.group_id = ?'
        );
        if ($stmt) {
            $stmt->bind_param('i', $groupId);
            $stmt->execute();
            $stmt->close();
        }
    }

    // Ensure parent exam rows for moved subjects are published when group is enabled
    // so existing teacher/student result pages recognize them without manual toggling.
    if ($pubFlag === 1) {
        $stmt = $mysqli->prepare(
            'UPDATE exams e
             JOIN exam_subjects es ON es.exam_id = e.id
             JOIN exam_group_items egi ON egi.exam_subject_id = es.id
             SET e.is_published = 1, e.published_at = COALESCE(e.published_at, NOW())
             WHERE egi.group_id = ?'
        );
        if ($stmt) {
            $stmt->bind_param('i', $groupId);
            $stmt->execute();
            $stmt->close();
        }
    }
}

/**
 * Look up the group (if any) that a specific `exam_subject_id` belongs to.
 */
function groupExamGetForSubject(mysqli $mysqli, int $examSubjectId): ?array {
    if ($examSubjectId <= 0 || !groupExamTablesReady($mysqli)) {
        return null;
    }
    $stmt = $mysqli->prepare(
        'SELECT eg.id, eg.title, eg.class_id, eg.duration_minutes, eg.availability_start, eg.availability_end, eg.is_enabled, egi.question_count
         FROM exam_group_items egi
         JOIN exam_groups eg ON eg.id = egi.group_id
         WHERE egi.exam_subject_id = ?
         LIMIT 1'
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $examSubjectId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

function groupExamStudentAccessSql(string $userAlias='u', string $groupAlias='eg'): string {
    return "({$userAlias}.class_id={$groupAlias}.class_id OR EXISTS (
        SELECT 1 FROM entrance_applications ea
        JOIN entrance_exams root_ee ON root_ee.id=ea.entrance_exam_id
        JOIN exam_subjects root_es ON root_es.id=root_ee.exam_subject_id
        WHERE ea.user_id={$userAlias}.id AND ea.candidate_type IN ('student','teacher')
          AND ea.status IN ('pending','admitted')
          AND (ea.candidate_type='teacher' OR ea.target_class_id={$groupAlias}.class_id)
          AND root_es.exam_id={$groupAlias}.exam_id
    ))";
}

/**
 * Verify that an active student belongs to the group's class.
 */
function groupExamEnsureAccess(mysqli $mysqli, int $groupId, int $studentId): ?array {
    if ($groupId <= 0 || $studentId <= 0 || !groupExamTablesReady($mysqli)) {
        return null;
    }
    $stmt = $mysqli->prepare(
        "SELECT eg.*, c.name AS class_name, c.marks_per_question,
                (SELECT e.academic_session FROM exam_group_items egi
                 JOIN exam_subjects es ON es.id = egi.exam_subject_id
                 JOIN exams e ON e.id = es.exam_id
                 WHERE egi.group_id = eg.id ORDER BY egi.tab_order ASC LIMIT 1) AS academic_session,
                (SELECT e.result_term FROM exam_group_items egi
                 JOIN exam_subjects es ON es.id = egi.exam_subject_id
                 JOIN exams e ON e.id = es.exam_id
                 WHERE egi.group_id = eg.id ORDER BY egi.tab_order ASC LIMIT 1) AS result_term
         FROM exam_groups eg
         JOIN classes c ON c.id = eg.class_id
         JOIN users u ON u.id = ? AND u.role = 'student' AND u.is_active = 1 AND " . groupExamStudentAccessSql() . "
         WHERE eg.id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('ii', $studentId, $groupId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Teachers can view a group's result when allocated to at least one subject in that class. */
function groupExamTeacherCanViewAttempt(mysqli $mysqli, int $groupAttemptId, int $teacherId): bool {
    if ($groupAttemptId <= 0 || $teacherId <= 0 || !groupExamTablesReady($mysqli)) return false;
    $stmt = $mysqli->prepare("SELECT 1
        FROM exam_group_attempts ga
        JOIN exam_groups eg ON eg.id=ga.group_id
        JOIN exam_group_items egi ON egi.group_id=eg.id
        JOIN exam_subjects es ON es.id=egi.exam_subject_id AND es.class_id=eg.class_id
        JOIN teacher_allocations ta ON ta.class_id=es.class_id AND ta.subject_id=es.subject_id
        WHERE ga.id=? AND ta.teacher_id=? LIMIT 1");
    if (!$stmt) return false;
    $stmt->bind_param('ii', $groupAttemptId, $teacherId);
    $stmt->execute();
    $allowed = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $allowed;
}

/**
 * Fetch group items (existing moved exam_subjects) along with parent exam title and bank counts.
 */
function groupExamGetItems(mysqli $mysqli, int $groupId): array {
    $stmt = $mysqli->prepare(
        "SELECT egi.id, egi.group_id, egi.exam_subject_id, egi.question_count, egi.tab_order,
                es.exam_id, es.subject_id, es.class_id,
                e.title AS exam_title, e.academic_session, e.result_term,
                s.name AS subject_name, s.subject_code,
                (SELECT COUNT(*) FROM questions q
                 WHERE q.exam_subject_id = egi.exam_subject_id
                   AND COALESCE(q.question_type, 'objective') = 'objective') AS bank_objective_count,
                (SELECT COUNT(*) FROM questions q
                 WHERE q.exam_subject_id = egi.exam_subject_id) AS bank_total_count
         FROM exam_group_items egi
         JOIN exam_subjects es ON es.id = egi.exam_subject_id
         JOIN exams e ON e.id = es.exam_id
         JOIN subjects s ON s.id = es.subject_id
         WHERE egi.group_id = ?
         ORDER BY egi.tab_order ASC, s.name ASC"
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $groupId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Fetch all group exams for a student's class, with attempt state and readiness.
 */
function groupExamListForStudent(mysqli $mysqli, int $studentId): array {
    if ($studentId <= 0 || !groupExamTablesReady($mysqli)) {
        return [];
    }
    groupExamFinalizeExpired($mysqli, $studentId, null);

    $stmt = $mysqli->prepare('SELECT class_id FROM users WHERE id = ? AND role = \'student\' AND is_active = 1 LIMIT 1');
    $stmt->bind_param('i', $studentId);
    $stmt->execute();
    $stu = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $classId = (int)($stu['class_id'] ?? 0);
    if ($classId <= 0) {
        return [];
    }

    $overrideSelect = groupExamRetakeOverridesReady($mysqli)
        ? '(SELECT 1 FROM exam_group_retake_overrides gro WHERE gro.group_id=eg.id AND gro.student_id=? AND gro.revoked_at IS NULL AND gro.consumed_at IS NULL LIMIT 1) AS has_retake_override'
        : '0 AS has_retake_override';
    $stmt = $mysqli->prepare(
        "SELECT eg.*, c.name AS class_name,
                (SELECT e.academic_session FROM exam_group_items egi
                 JOIN exam_subjects es ON es.id = egi.exam_subject_id
                 JOIN exams e ON e.id = es.exam_id
                 WHERE egi.group_id = eg.id ORDER BY egi.tab_order ASC LIMIT 1) AS academic_session,
                (SELECT e.result_term FROM exam_group_items egi
                 JOIN exam_subjects es ON es.id = egi.exam_subject_id
                 JOIN exams e ON e.id = es.exam_id
                 WHERE egi.group_id = eg.id ORDER BY egi.tab_order ASC LIMIT 1) AS result_term,
                ga.id AS group_attempt_id, ga.status AS attempt_status,
                ga.started_at AS attempt_started_at, ga.expires_at AS attempt_expires_at,
                ga.submitted_at AS attempt_submitted_at,
                $overrideSelect
         FROM exam_groups eg
         JOIN classes c ON c.id = eg.class_id
         LEFT JOIN exam_group_attempts ga ON ga.id = (
             SELECT MAX(latest.id) FROM exam_group_attempts latest WHERE latest.group_id=eg.id AND latest.student_id=?
         )
         WHERE eg.class_id = ?
           AND NOT EXISTS (SELECT 1 FROM entrance_exams entrance_group_exam JOIN exam_subjects entrance_group_subject ON entrance_group_subject.id=entrance_group_exam.exam_subject_id WHERE entrance_group_subject.exam_id=eg.exam_id AND entrance_group_exam.candidate_type='student')
           AND (eg.is_enabled = 1 OR ga.id IS NOT NULL)
         ORDER BY eg.availability_start DESC, eg.id DESC"
    );
    if (groupExamRetakeOverridesReady($mysqli)) $stmt->bind_param('iii', $studentId, $studentId, $classId);
    else $stmt->bind_param('ii', $studentId, $classId);
    $stmt->execute();
    $groups = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $now = examScheduleNow();
    foreach ($groups as &$group) {
        $items = groupExamGetItems($mysqli, (int)$group['id']);
        $group['items'] = $items;
        $group['subject_count'] = count($items);
        $group['total_questions'] = 0;
        $group['questions_ready'] = count($items) >= 2;
        $group['unready_subjects'] = [];
        foreach ($items as $item) {
            $group['total_questions'] += (int)$item['question_count'];
            if ((int)$item['bank_objective_count'] < (int)$item['question_count']) {
                $group['questions_ready'] = false;
                $group['unready_subjects'][] = $item['subject_name'];
            }
        }
        $group['show_four_figure_table'] = examToolsGetFourFigure($mysqli, 'group', (int)$group['id']) ? 1 : 0;
        $group['schedule_state'] = groupExamScheduleState($group, $now);

        if (!empty($group['has_retake_override'])) {
            $group['ui_status'] = 'available';
        } elseif (!empty($group['attempt_status']) && in_array($group['attempt_status'], ['submitted', 'auto_submitted'], true)) {
            $group['ui_status'] = 'completed';
        } elseif (!empty($group['attempt_status']) && $group['attempt_status'] === 'in_progress') {
            $group['ui_status'] = 'in_progress';
        } elseif ($group['schedule_state'] === 'paused') {
            $group['ui_status'] = 'paused';
        } elseif ($group['schedule_state'] === 'upcoming') {
            $group['ui_status'] = 'upcoming';
        } elseif ($group['schedule_state'] === 'closed') {
            $group['ui_status'] = 'closed';
        } elseif (!$group['questions_ready']) {
            $group['ui_status'] = 'preparing';
        } else {
            $group['ui_status'] = 'available';
        }
    }
    unset($group);
    return $groups;
}

/**
 * Draw `$drawCount` objective questions while keeping comprehension passage blocks together.
 */
function groupExamDrawAndShuffleQuestions(array $allQuestions, array $passages, int $drawCount): array {
    // Assign 1-based original question number matching teacher's authored sequence
    $units = [];
    foreach ($allQuestions as $idx => $q) {
        $origNum = $idx + 1;
        $unitKey = null;
        foreach ($passages as $passage) {
            if ($origNum >= (int)$passage['start_question_number'] && $origNum <= (int)$passage['end_question_number']) {
                $unitKey = 'passage_' . (int)$passage['id'];
                break;
            }
        }
        if ($unitKey === null) {
            $unitKey = 'question_' . (int)$q['id'];
        }
        if (!isset($units[$unitKey])) {
            $units[$unitKey] = [];
        }
        $units[$unitKey][] = $q;
    }

    $unitList = array_values($units);
    groupExamShuffleArray($unitList);

    $selected = [];
    $overflow = [];
    foreach ($unitList as $unit) {
        if (count($selected) >= $drawCount) {
            break;
        }
        if (count($selected) + count($unit) <= $drawCount) {
            foreach ($unit as $q) {
                $selected[] = $q;
            }
        } else {
            $overflow[] = $unit;
        }
    }

    // If skipped passage units left us slightly short of $drawCount, fill the remainder.
    if (count($selected) < $drawCount) {
        foreach ($overflow as $unit) {
            foreach ($unit as $q) {
                if (count($selected) >= $drawCount) {
                    break 2;
                }
                $selected[] = $q;
            }
        }
    }

    return $selected;
}

/**
 * Find the matching comprehension passage for a 1-based original question number.
 */
function groupExamFindPassageForQuestion(int $origNum, array $passages): ?array {
    foreach ($passages as $passage) {
        if ($origNum >= (int)$passage['start_question_number'] && $origNum <= (int)$passage['end_question_number']) {
            return $passage;
        }
    }
    return null;
}

/**
 * Start a new group attempt or return the existing one (never resets timer).
 * Returns ['ok' => bool, 'error' => string, 'attempt' => array|null, 'group' => array|null].
 */
function groupExamStartOrLoadAttempt(mysqli $mysqli, int $groupId, int $studentId): array {
    $group = groupExamEnsureAccess($mysqli, $groupId, $studentId);
    if (!$group) {
        return ['ok' => false, 'error' => 'You do not have access to this group exam.', 'attempt' => null, 'group' => null];
    }

    // Finalize any expired attempt for this student/group first.
    groupExamFinalizeExpired($mysqli, $studentId, $groupId);

    // Keep an active sitting. A completed sitting is reused until an admin
    // grants a fresh, unused group retake override.
    $stmt = $mysqli->prepare('SELECT * FROM exam_group_attempts WHERE group_id = ? AND student_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('ii', $groupId, $studentId);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if ($existing && $existing['status'] === 'in_progress') {
        return ['ok' => true, 'error' => '', 'attempt' => $existing, 'group' => $group];
    }
    $retakeOverride = null;
    if (groupExamRetakeOverridesReady($mysqli)) {
        $overrideStmt = $mysqli->prepare('SELECT id, granted_at FROM exam_group_retake_overrides WHERE group_id=? AND student_id=? AND revoked_at IS NULL AND consumed_at IS NULL ORDER BY id DESC LIMIT 1');
        $overrideStmt->bind_param('ii', $groupId, $studentId);
        $overrideStmt->execute();
        $retakeOverride = $overrideStmt->get_result()->fetch_assoc() ?: null;
        $overrideStmt->close();
    }
    if ($existing && !$retakeOverride) {
        return ['ok' => true, 'error' => '', 'attempt' => $existing, 'group' => $group];
    }

    // Check automatic schedule window for new starts.
    $now = examScheduleNow();
    $state = groupExamScheduleState($group, $now);
    if (!$retakeOverride && $state === 'paused') {
        return ['ok' => false, 'error' => 'This group exam is currently paused by the administrator.', 'attempt' => null, 'group' => $group];
    }
    if (!$retakeOverride && $state === 'upcoming') {
        return ['ok' => false, 'error' => 'This group exam has not opened yet. It opens on ' . formatExamSchedule($group['availability_start']) . ' WAT.', 'attempt' => null, 'group' => $group];
    }
    if (!$retakeOverride && $state === 'closed') {
        return ['ok' => false, 'error' => 'This group exam has closed. The scheduled window ended on ' . formatExamSchedule($group['availability_end']) . ' WAT.', 'attempt' => null, 'group' => $group];
    }

    $items = groupExamGetItems($mysqli, $groupId);
    if (count($items) < 2) {
        return ['ok' => false, 'error' => 'This group exam does not have at least two subjects configured yet.', 'attempt' => null, 'group' => $group];
    }
    foreach ($items as $item) {
        if ((int)$item['bank_objective_count'] < (int)$item['question_count']) {
            return [
                'ok' => false,
                'error' => htmlspecialchars($item['subject_name']) . ' does not have enough objective questions yet (' . (int)$item['bank_objective_count'] . ' of ' . (int)$item['question_count'] . '). Please inform your administrator.',
                'attempt' => null,
                'group' => $group,
            ];
        }
    }

    $endAt = $retakeOverride ? null : examScheduleDateTime($group['availability_end']);
    $durationEndTs = $now->getTimestamp() + ((int)$group['duration_minutes'] * 60);
    $expiresTs = $endAt ? min($durationEndTs, $endAt->getTimestamp()) : $durationEndTs;
    if ($expiresTs <= $now->getTimestamp()) {
        return ['ok' => false, 'error' => 'This group exam window has ended.', 'attempt' => null, 'group' => $group];
    }
    $startedStr = $now->format('Y-m-d H:i:s');
    $expiresStr = (new DateTimeImmutable('@' . $expiresTs))->setTimezone(examScheduleTimezone())->format('Y-m-d H:i:s');

    $mysqli->begin_transaction();
    try {
        $groupLock = $mysqli->prepare('SELECT id FROM exam_groups WHERE id=? FOR UPDATE');
        $groupLock->bind_param('i', $groupId);
        $groupLock->execute();
        $groupLock->get_result()->fetch_row();
        $groupLock->close();

        $latestStmt = $mysqli->prepare('SELECT * FROM exam_group_attempts WHERE group_id=? AND student_id=? ORDER BY id DESC LIMIT 1');
        $latestStmt->bind_param('ii', $groupId, $studentId);
        $latestStmt->execute();
        $latestAttempt = $latestStmt->get_result()->fetch_assoc() ?: null;
        $latestStmt->close();
        if ($latestAttempt && $latestAttempt['status'] === 'in_progress') {
            $mysqli->commit();
            return ['ok' => true, 'error' => '', 'attempt' => $latestAttempt, 'group' => $group];
        }

        $retakeOverride = null;
        if (groupExamRetakeOverridesReady($mysqli)) {
            $overrideStmt = $mysqli->prepare('SELECT id, granted_at FROM exam_group_retake_overrides WHERE group_id=? AND student_id=? AND revoked_at IS NULL AND consumed_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $overrideStmt->bind_param('ii', $groupId, $studentId);
            $overrideStmt->execute();
            $retakeOverride = $overrideStmt->get_result()->fetch_assoc() ?: null;
            $overrideStmt->close();
        }
        if ($latestAttempt && !$retakeOverride) {
            $mysqli->commit();
            return ['ok' => true, 'error' => '', 'attempt' => $latestAttempt, 'group' => $group];
        }

        $stmt = $mysqli->prepare(
            "INSERT INTO exam_group_attempts (group_id, student_id, started_at, expires_at, status)
             VALUES (?, ?, ?, ?, 'in_progress')"
        );
        $stmt->bind_param('iiss', $groupId, $studentId, $startedStr, $expiresStr);
        $stmt->execute();
        $groupAttemptId = (int)$mysqli->insert_id;
        $stmt->close();
        if ($retakeOverride) {
            $consume = $mysqli->prepare('UPDATE exam_group_retake_overrides SET consumed_at=NOW() WHERE id=? AND consumed_at IS NULL AND revoked_at IS NULL');
            $overrideId = (int)$retakeOverride['id'];
            $consume->bind_param('i', $overrideId);
            $consume->execute();
            $consumed = $consume->affected_rows === 1;
            $consume->close();
            if (!$consumed) throw new RuntimeException('This retake permission was already used. Refresh the exam list.');
        }

        $insertSubjectAttempt = $mysqli->prepare(
            'INSERT INTO exam_attempts (student_id, exam_id, exam_subject_id, group_attempt_id, started_at, total_questions)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $insertDrawnQ = $mysqli->prepare(
            'INSERT INTO exam_group_attempt_questions (group_attempt_id, attempt_id, question_id, display_order, option_order)
             VALUES (?, ?, ?, ?, ?)'
        );
        $loadQuestions = $mysqli->prepare(
            "SELECT id, option_a, option_b, option_c, option_d, option_e, option_f, correct_answer, order_position
             FROM questions
             WHERE exam_subject_id = ? AND COALESCE(question_type, 'objective') = 'objective'
             ORDER BY order_position ASC, id ASC"
        );
        $loadPassages = $mysqli->prepare(
            'SELECT id, start_question_number, end_question_number
             FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number ASC'
        );
        $loadOrigOrder = $mysqli->prepare(
            'SELECT id FROM questions WHERE exam_subject_id = ? ORDER BY order_position ASC, id ASC'
        );

        foreach ($items as $item) {
            $examSubjectId = (int)$item['exam_subject_id'];
            $drawCount = (int)$item['question_count'];
            // Preserve the moved subject's ORIGINAL exam_id so results & broadsheets stay in that exam.
            $examId = (int)$item['exam_id'];

            $insertSubjectAttempt->bind_param('iiiisi', $studentId, $examId, $examSubjectId, $groupAttemptId, $startedStr, $drawCount);
            $insertSubjectAttempt->execute();
            $subjectAttemptId = (int)$mysqli->insert_id;

            // Map question IDs to 1-based position in the full authored sequence (matching teacher passage ranges).
            $loadOrigOrder->bind_param('i', $examSubjectId);
            $loadOrigOrder->execute();
            $origRows = $loadOrigOrder->get_result()->fetch_all(MYSQLI_ASSOC);
            $origPosById = [];
            foreach ($origRows as $idx => $origRow) {
                $origPosById[(int)$origRow['id']] = $idx + 1;
            }

            $loadPassages->bind_param('i', $examSubjectId);
            $loadPassages->execute();
            $passages = $loadPassages->get_result()->fetch_all(MYSQLI_ASSOC);

            $loadQuestions->bind_param('i', $examSubjectId);
            $loadQuestions->execute();
            $allQuestions = $loadQuestions->get_result()->fetch_all(MYSQLI_ASSOC);

            // Group by passage unit using authored position numbers.
            $units = [];
            foreach ($allQuestions as $q) {
                $pos = $origPosById[(int)$q['id']] ?? 0;
                $passage = $pos > 0 ? groupExamFindPassageForQuestion($pos, $passages) : null;
                $unitKey = $passage ? ('passage_' . (int)$passage['id']) : ('question_' . (int)$q['id']);
                if (!isset($units[$unitKey])) {
                    $units[$unitKey] = [];
                }
                $units[$unitKey][] = $q;
            }
            $unitList = array_values($units);
            groupExamShuffleArray($unitList);

            $drawn = [];
            $overflow = [];
            foreach ($unitList as $unit) {
                if (count($drawn) >= $drawCount) {
                    break;
                }
                if (count($drawn) + count($unit) <= $drawCount) {
                    foreach ($unit as $q) {
                        $drawn[] = $q;
                    }
                } else {
                    $overflow[] = $unit;
                }
            }
            if (count($drawn) < $drawCount) {
                foreach ($overflow as $unit) {
                    foreach ($unit as $q) {
                        if (count($drawn) >= $drawCount) {
                            break 2;
                        }
                        $drawn[] = $q;
                    }
                }
            }

            $displayOrder = 1;
            foreach ($drawn as $q) {
                $qid = (int)$q['id'];
                $optionOrder = groupExamBuildOptionOrder($q);
                $insertDrawnQ->bind_param('iiiis', $groupAttemptId, $subjectAttemptId, $qid, $displayOrder, $optionOrder);
                $insertDrawnQ->execute();
                $displayOrder++;
            }
        }

        $insertSubjectAttempt->close();
        $insertDrawnQ->close();
        $loadQuestions->close();
        $loadPassages->close();
        $loadOrigOrder->close();
        $mysqli->commit();

        $stmt = $mysqli->prepare('SELECT * FROM exam_group_attempts WHERE id = ? LIMIT 1');
        $stmt->bind_param('i', $groupAttemptId);
        $stmt->execute();
        $created = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return ['ok' => true, 'error' => '', 'attempt' => $created, 'group' => $group];
    } catch (Throwable $e) {
        $mysqli->rollback();
        // Handle concurrent duplicate start gracefully.
        $stmt = $mysqli->prepare('SELECT * FROM exam_group_attempts WHERE group_id = ? AND student_id = ? ORDER BY id DESC LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('ii', $groupId, $studentId);
            $stmt->execute();
            $retry = $stmt->get_result()->fetch_assoc() ?: null;
            $stmt->close();
            if ($retry) {
                return ['ok' => true, 'error' => '', 'attempt' => $retry, 'group' => $group];
            }
        }
        return ['ok' => false, 'error' => 'Could not start the group exam: ' . $e->getMessage(), 'attempt' => null, 'group' => $group];
    }
}

/**
 * Load the sanitized, client-safe exam payload for an in-progress group sitting.
 * Correct answers and canonical option mappings are NEVER included in the returned array.
 */
function groupExamLoadSittingPayload(mysqli $mysqli, int $groupAttemptId, int $studentId): ?array {
    $stmt = $mysqli->prepare(
        "SELECT ga.*, eg.title, eg.description, eg.class_id, eg.duration_minutes,
                eg.availability_start, eg.availability_end, eg.show_calculator, eg.exam_id,
                c.name AS class_name, u.full_name AS student_name, u.passport AS student_passport
         FROM exam_group_attempts ga
         JOIN exam_groups eg ON eg.id = ga.group_id
         JOIN classes c ON c.id = eg.class_id
         JOIN users u ON u.id = ga.student_id AND u.role = 'student' AND u.is_active = 1 AND " . groupExamStudentAccessSql() . "
         WHERE ga.id = ? AND ga.student_id = ?
         LIMIT 1"
    );
    $stmt->bind_param('ii', $groupAttemptId, $studentId);
    $stmt->execute();
    $sitting = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$sitting) {
        return null;
    }
    $sitting['show_four_figure_table'] = examToolsGetFourFigure($mysqli, 'group', (int)$sitting['group_id']) ? 1 : 0;

    // Check expiry on server.
    $now = examScheduleNow();
    $expiresAt = examScheduleDateTime($sitting['expires_at']);
    if ($sitting['status'] === 'in_progress' && $expiresAt && $now >= $expiresAt) {
        groupExamFinalizeAttempt($mysqli, $groupAttemptId, true);
        $sitting['status'] = 'auto_submitted';
        return ['sitting' => $sitting, 'expired' => true, 'subjects' => [], 'remaining_seconds' => 0];
    }
    if ($sitting['status'] !== 'in_progress') {
        return ['sitting' => $sitting, 'expired' => true, 'subjects' => [], 'remaining_seconds' => 0];
    }

    $remainingSeconds = $expiresAt ? max(0, $expiresAt->getTimestamp() - $now->getTimestamp()) : 0;

    $subjStmt = $mysqli->prepare(
        "SELECT ea.id AS attempt_id, ea.exam_subject_id, ea.total_questions,
                s.id AS subject_id, s.name AS subject_name, egi.tab_order
         FROM exam_attempts ea
         JOIN exam_subjects es ON es.id = ea.exam_subject_id
         JOIN subjects s ON s.id = es.subject_id
         JOIN exam_group_items egi ON egi.exam_subject_id = es.id AND egi.group_id = ?
         WHERE ea.group_attempt_id = ? AND ea.student_id = ?
         ORDER BY egi.tab_order ASC, s.name ASC"
    );
    $groupId = (int)$sitting['group_id'];
    $subjStmt->bind_param('iii', $groupId, $groupAttemptId, $studentId);
    $subjStmt->execute();
    $subjectRows = $subjStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $subjStmt->close();

    $qStmt = $mysqli->prepare(
        "SELECT gaq.question_id, gaq.display_order, gaq.option_order,
                q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.option_e, q.option_f,
                sa.selected_answer
         FROM exam_group_attempt_questions gaq
         JOIN questions q ON q.id = gaq.question_id
         LEFT JOIN student_answers sa ON sa.attempt_id = gaq.attempt_id AND sa.question_id = gaq.question_id
         WHERE gaq.attempt_id = ?
         ORDER BY gaq.display_order ASC"
    );
    $origOrderStmt = $mysqli->prepare(
        'SELECT id FROM questions WHERE exam_subject_id = ? ORDER BY order_position ASC, id ASC'
    );
    $passageStmt = $mysqli->prepare(
        'SELECT id, passage_title, passage_content, start_question_number, end_question_number
         FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number ASC'
    );

    $displayLetters = ['A', 'B', 'C', 'D', 'E', 'F'];
    $optionColMap = [
        'A' => 'option_a', 'B' => 'option_b', 'C' => 'option_c',
        'D' => 'option_d', 'E' => 'option_e', 'F' => 'option_f',
    ];

    $subjects = [];
    foreach ($subjectRows as $sRow) {
        $attemptId = (int)$sRow['attempt_id'];
        $examSubjectId = (int)$sRow['exam_subject_id'];

        $origOrderStmt->bind_param('i', $examSubjectId);
        $origOrderStmt->execute();
        $origRows = $origOrderStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $origPosById = [];
        foreach ($origRows as $idx => $oRow) {
            $origPosById[(int)$oRow['id']] = $idx + 1;
        }

        $passageStmt->bind_param('i', $examSubjectId);
        $passageStmt->execute();
        $passagesRaw = $passageStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $passages = [];
        foreach ($passagesRaw as $pRaw) {
            $passages[(int)$pRaw['id']] = [
                'id' => (int)$pRaw['id'],
                'title' => (string)($pRaw['passage_title'] ?: 'Comprehension Passage'),
                'content' => groupExamCleanQuestionHtml($pRaw['passage_content']),
                'start' => (int)$pRaw['start_question_number'],
                'end' => (int)$pRaw['end_question_number'],
            ];
        }

        $qStmt->bind_param('i', $attemptId);
        $qStmt->execute();
        $qRows = $qStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $questions = [];
        $answeredCount = 0;
        foreach ($qRows as $qRow) {
            $orderStr = strtoupper(trim((string)$qRow['option_order']));
            $options = [];
            $selectedDisplay = null;
            $canonicalSaved = strtoupper(trim((string)($qRow['selected_answer'] ?? '')));

            $len = strlen($orderStr);
            for ($i = 0; $i < $len && $i < 6; $i++) {
                $origKey = $orderStr[$i];
                if (!isset($optionColMap[$origKey])) {
                    continue;
                }
                $dispKey = $displayLetters[$i];
                $options[] = [
                    'key' => $dispKey,
                    'html' => groupExamCleanOptionHtml($qRow[$optionColMap[$origKey]] ?? ''),
                ];
                if ($canonicalSaved !== '' && $canonicalSaved === $origKey) {
                    $selectedDisplay = $dispKey;
                }
            }
            if ($selectedDisplay !== null) {
                $answeredCount++;
            }

            $qid = (int)$qRow['question_id'];
            $origPos = $origPosById[$qid] ?? 0;
            $passageId = null;
            if ($origPos > 0) {
                foreach ($passages as $pId => $pInfo) {
                    if ($origPos >= $pInfo['start'] && $origPos <= $pInfo['end']) {
                        $passageId = $pId;
                        break;
                    }
                }
            }

            $questions[] = [
                'id' => $qid,
                'number' => (int)$qRow['display_order'],
                'html' => groupExamCleanQuestionHtml($qRow['question_text']),
                'options' => $options,
                'selected' => $selectedDisplay,
                'passage_id' => $passageId,
            ];
        }

        // Send only passage id, title, content for passages actually used by drawn questions
        $usedPassages = [];
        foreach ($questions as $qItem) {
            if ($qItem['passage_id'] !== null && isset($passages[$qItem['passage_id']])) {
                $p = $passages[$qItem['passage_id']];
                $usedPassages[(string)$p['id']] = [
                    'title' => $p['title'],
                    'html' => $p['content'],
                ];
            }
        }

        $subjects[] = [
            'attempt_id' => $attemptId,
            'exam_subject_id' => $examSubjectId,
            'subject_name' => (string)$sRow['subject_name'],
            'total_questions' => count($questions),
            'answered_count' => $answeredCount,
            'questions' => $questions,
            'passages' => $usedPassages,
        ];
    }

    $qStmt->close();
    $origOrderStmt->close();
    $passageStmt->close();

    return [
        'sitting' => $sitting,
        'expired' => false,
        'server_now_epoch' => $now->getTimestamp(),
        'expires_epoch' => $expiresAt ? $expiresAt->getTimestamp() : $now->getTimestamp(),
        'remaining_seconds' => $remainingSeconds,
        'subjects' => $subjects,
    ];
}

/**
 * Auto-save one student answer, translating displayed option letter to canonical letter server-side.
 * Rejects saves after expiry or after submission.
 */
function groupExamSaveAnswer(
    mysqli $mysqli,
    int $groupAttemptId,
    int $studentId,
    int $attemptId,
    int $questionId,
    string $displayOption
): array {
    $displayOption = strtoupper(trim($displayOption));
    $displayLetters = ['A', 'B', 'C', 'D', 'E', 'F'];
    $dispIndex = array_search($displayOption, $displayLetters, true);
    if ($dispIndex === false) {
        return ['ok' => false, 'http' => 400, 'code' => 'invalid_option', 'error' => 'Invalid option selected.'];
    }

    $shouldAutoFinalize = false;
    $mysqli->begin_transaction();
    try {
        $stmt = $mysqli->prepare(
            "SELECT ga.id, ga.group_id, ga.student_id, ga.expires_at, ga.status
             FROM exam_group_attempts ga
             JOIN exam_groups eg ON eg.id = ga.group_id
             JOIN users u ON u.id = ga.student_id AND u.role = 'student' AND u.is_active = 1 AND " . groupExamStudentAccessSql() . "
             WHERE ga.id = ? AND ga.student_id = ?
             LIMIT 1 FOR UPDATE"
        );
        $stmt->bind_param('ii', $groupAttemptId, $studentId);
        $stmt->execute();
        $ga = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();

        if (!$ga) {
            $mysqli->rollback();
            return ['ok' => false, 'http' => 403, 'code' => 'forbidden', 'error' => 'Access denied for this exam sitting.'];
        }

        if ($ga['status'] !== 'in_progress') {
            $mysqli->rollback();
            return ['ok' => false, 'http' => 409, 'code' => 'already_submitted', 'error' => 'This exam has already been submitted.'];
        }

        $now = examScheduleNow();
        $expiresAt = examScheduleDateTime($ga['expires_at']);
        if (!$expiresAt || $now >= $expiresAt) {
            $mysqli->rollback();
            $shouldAutoFinalize = true;
        } else {
            // Confirm question belongs to this attempt and retrieve frozen option_order.
            $qStmt = $mysqli->prepare(
                "SELECT gaq.option_order
                 FROM exam_group_attempt_questions gaq
                 JOIN exam_attempts ea ON ea.id = gaq.attempt_id
                 WHERE gaq.group_attempt_id = ? AND gaq.attempt_id = ? AND gaq.question_id = ?
                   AND ea.student_id = ? AND ea.submitted_at IS NULL
                 LIMIT 1"
            );
            $qStmt->bind_param('iiii', $groupAttemptId, $attemptId, $questionId, $studentId);
            $qStmt->execute();
            $qRow = $qStmt->get_result()->fetch_assoc() ?: null;
            $qStmt->close();

            if (!$qRow) {
                $mysqli->rollback();
                return ['ok' => false, 'http' => 404, 'code' => 'question_not_found', 'error' => 'Question does not belong to this sitting.'];
            }

            $optionOrder = strtoupper(trim((string)$qRow['option_order']));
            if ($dispIndex >= strlen($optionOrder)) {
                $mysqli->rollback();
                return ['ok' => false, 'http' => 400, 'code' => 'invalid_option', 'error' => 'Selected option is not available for this question.'];
            }
            $canonicalLetter = $optionOrder[$dispIndex];
            $nowStr = $now->format('Y-m-d H:i:s');

            $saveStmt = $mysqli->prepare(
                "INSERT INTO student_answers (attempt_id, question_id, selected_answer, answered_at)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE selected_answer = VALUES(selected_answer), answered_at = VALUES(answered_at)"
            );
            $saveStmt->bind_param('iiss', $attemptId, $questionId, $canonicalLetter, $nowStr);
            $saveStmt->execute();
            $saveStmt->close();

            $cntStmt = $mysqli->prepare(
                "SELECT COUNT(*) AS answered
                 FROM student_answers sa
                 JOIN exam_group_attempt_questions gaq ON gaq.attempt_id = sa.attempt_id AND gaq.question_id = sa.question_id
                 WHERE sa.attempt_id = ? AND sa.selected_answer IS NOT NULL AND sa.selected_answer <> ''"
            );
            $cntStmt->bind_param('i', $attemptId);
            $cntStmt->execute();
            $answeredCount = (int)($cntStmt->get_result()->fetch_assoc()['answered'] ?? 0);
            $cntStmt->close();

            $mysqli->commit();
            return [
                'ok' => true,
                'http' => 200,
                'saved' => true,
                'answered_count' => $answeredCount,
                'remaining_seconds' => max(0, $expiresAt->getTimestamp() - $now->getTimestamp()),
                'server_now_epoch' => $now->getTimestamp(),
            ];
        }
    } catch (Throwable $e) {
        $mysqli->rollback();
        return ['ok' => false, 'http' => 500, 'code' => 'server_error', 'error' => 'Could not save answer.'];
    }

    if ($shouldAutoFinalize) {
        groupExamFinalizeAttempt($mysqli, $groupAttemptId, true);
        return ['ok' => false, 'http' => 409, 'code' => 'expired', 'error' => 'Time has expired. Your exam has been automatically submitted.'];
    }

    return ['ok' => false, 'http' => 500, 'code' => 'unknown', 'error' => 'Unable to process request.'];
}

/**
 * Transactionally and idempotently score and finalize all subjects in a group sitting.
 */
function groupExamFinalizeAttempt(mysqli $mysqli, int $groupAttemptId, bool $isAutoSubmit = false): ?array {
    $mysqli->begin_transaction();
    try {
        $stmt = $mysqli->prepare(
            "SELECT ga.*, eg.class_id,
                    COALESCE((SELECT MIN(ee.marks_per_question) FROM entrance_exams ee JOIN exam_subjects esx ON esx.id = ee.exam_subject_id WHERE esx.exam_id = eg.exam_id), c.marks_per_question) AS marks_per_question
             FROM exam_group_attempts ga
             JOIN exam_groups eg ON eg.id = ga.group_id
             JOIN classes c ON c.id = eg.class_id
             WHERE ga.id = ?
             LIMIT 1 FOR UPDATE"
        );
        $stmt->bind_param('i', $groupAttemptId);
        $stmt->execute();
        $ga = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();

        if (!$ga) {
            $mysqli->rollback();
            return null;
        }
        if ($ga['status'] !== 'in_progress') {
            $mysqli->commit();
            return $ga;
        }

        $now = examScheduleNow();
        $expiresAt = examScheduleDateTime($ga['expires_at']);
        if ($expiresAt && $now >= $expiresAt) {
            $submittedStr = $expiresAt->format('Y-m-d H:i:s');
            $finalStatus = 'auto_submitted';
        } else {
            $submittedStr = $now->format('Y-m-d H:i:s');
            $finalStatus = $isAutoSubmit ? 'auto_submitted' : 'submitted';
        }
        $marksPerQuestion = (float)($ga['marks_per_question'] ?? 1.0);

        $attStmt = $mysqli->prepare(
            'SELECT id, total_questions FROM exam_attempts WHERE group_attempt_id = ? ORDER BY id ASC'
        );
        $attStmt->bind_param('i', $groupAttemptId);
        $attStmt->execute();
        $attempts = $attStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $attStmt->close();

        $qScoreStmt = $mysqli->prepare(
            "SELECT gaq.question_id, q.correct_answer, sa.id AS answer_row_id, sa.selected_answer
             FROM exam_group_attempt_questions gaq
             JOIN questions q ON q.id = gaq.question_id
             LEFT JOIN student_answers sa ON sa.attempt_id = gaq.attempt_id AND sa.question_id = gaq.question_id
             WHERE gaq.attempt_id = ?"
        );
        $updCorrect = $mysqli->prepare('UPDATE student_answers SET is_correct = ? WHERE id = ?');
        $updAttempt = $mysqli->prepare(
            'UPDATE exam_attempts SET score = ?, submitted_at = ?, score_released_at = ?, total_questions = ? WHERE id = ?'
        );

        foreach ($attempts as $att) {
            $attemptId = (int)$att['id'];
            $qScoreStmt->bind_param('i', $attemptId);
            $qScoreStmt->execute();
            $rows = $qScoreStmt->get_result()->fetch_all(MYSQLI_ASSOC);

            $correctCount = 0;
            $drawnCount = count($rows);
            foreach ($rows as $r) {
                if (empty($r['answer_row_id']) || empty($r['selected_answer'])) {
                    continue;
                }
                $isCorrect = (strtoupper(trim((string)$r['selected_answer'])) === strtoupper(trim((string)$r['correct_answer']))) ? 1 : 0;
                $ansRowId = (int)$r['answer_row_id'];
                $updCorrect->bind_param('ii', $isCorrect, $ansRowId);
                $updCorrect->execute();
                if ($isCorrect === 1) {
                    $correctCount++;
                }
            }

            $score = round($correctCount * $marksPerQuestion, 2);
            $totalQ = $drawnCount > 0 ? $drawnCount : (int)$att['total_questions'];
            $updAttempt->bind_param('dssii', $score, $submittedStr, $submittedStr, $totalQ, $attemptId);
            $updAttempt->execute();
        }

        $qScoreStmt->close();
        $updCorrect->close();
        $updAttempt->close();

        $updGa = $mysqli->prepare(
            'UPDATE exam_group_attempts SET status = ?, submitted_at = ? WHERE id = ?'
        );
        $updGa->bind_param('ssi', $finalStatus, $submittedStr, $groupAttemptId);
        $updGa->execute();
        $updGa->close();

        $mysqli->commit();
        $ga['status'] = $finalStatus;
        $ga['submitted_at'] = $submittedStr;
        return $ga;
    } catch (Throwable $e) {
        $mysqli->rollback();
        error_log('groupExamFinalizeAttempt failed for #' . $groupAttemptId . ': ' . $e->getMessage());
        return null;
    }
}

/**
 * Sweep and finalize all expired in-progress group exam attempts on the server.
 */
function groupExamFinalizeExpired(mysqli $mysqli, ?int $studentId = null, ?int $groupId = null): int {
    if (!groupExamTablesReady($mysqli)) {
        return 0;
    }
    $nowStr = groupExamNowString();
    $sql = "SELECT id FROM exam_group_attempts WHERE status = 'in_progress' AND expires_at <= ?";
    $types = 's';
    $params = [$nowStr];
    if ($studentId !== null && $studentId > 0) {
        $sql .= ' AND student_id = ?';
        $types .= 'i';
        $params[] = $studentId;
    }
    if ($groupId !== null && $groupId > 0) {
        $sql .= ' AND group_id = ?';
        $types .= 'i';
        $params[] = $groupId;
    }
    $sql .= ' ORDER BY expires_at ASC LIMIT 200';

    $stmt = $mysqli->prepare($sql);
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
    $stmt->close();

    $finalized = 0;
    foreach ($ids as $id) {
        $res = groupExamFinalizeAttempt($mysqli, (int)$id, true);
        if ($res && $res['status'] !== 'in_progress') {
            $finalized++;
        }
    }
    return $finalized;
}

/**
 * Load completion summary for instant result page and PDF export.
 */
function groupExamLoadCompletionSummary(mysqli $mysqli, int $groupAttemptId, int $viewerUserId, bool $allowStaff = false): ?array {
    if ($groupAttemptId <= 0 || !groupExamTablesReady($mysqli)) {
        return null;
    }
    // Ensure expired attempt is finalized before rendering.
    groupExamFinalizeExpired($mysqli, $allowStaff ? null : $viewerUserId, null);

    $sql = "SELECT ga.*, eg.title, eg.description, eg.duration_minutes, eg.exam_id,
                   eg.availability_start, eg.availability_end, eg.show_calculator,
                   c.name AS class_name,
                   COALESCE((SELECT MIN(ee.marks_per_question) FROM entrance_exams ee JOIN exam_subjects esx ON esx.id = ee.exam_subject_id WHERE esx.exam_id = eg.exam_id), c.marks_per_question) AS marks_per_question,
                   COALESCE(e.academic_session, (SELECT ex.academic_session FROM exam_group_items egi JOIN exam_subjects esx ON esx.id = egi.exam_subject_id JOIN exams ex ON ex.id = esx.exam_id WHERE egi.group_id = eg.id ORDER BY egi.tab_order ASC LIMIT 1)) AS academic_session,
                   COALESCE(e.result_term, (SELECT ex.result_term FROM exam_group_items egi JOIN exam_subjects esx ON esx.id = egi.exam_subject_id JOIN exams ex ON ex.id = esx.exam_id WHERE egi.group_id = eg.id ORDER BY egi.tab_order ASC LIMIT 1)) AS result_term,
                   u.full_name AS student_name, u.email AS student_email,
                   u.admission_number, u.passport AS student_passport,
                   sc.school_name, sc.school_address, sc.school_phone, sc.logo_path
            FROM exam_group_attempts ga
            JOIN exam_groups eg ON eg.id = ga.group_id
            LEFT JOIN exams e ON e.id = eg.exam_id
            JOIN classes c ON c.id = eg.class_id
            JOIN users u ON u.id = ga.student_id
            LEFT JOIN school_config sc ON sc.id = (SELECT MAX(id) FROM school_config)
            WHERE ga.id = ?";
    if (!$allowStaff) {
        $sql .= ' AND ga.student_id = ?';
    }
    $sql .= ' LIMIT 1';

    $stmt = $mysqli->prepare($sql);
    if ($allowStaff) {
        $stmt->bind_param('i', $groupAttemptId);
    } else {
        $stmt->bind_param('ii', $groupAttemptId, $viewerUserId);
    }
    $stmt->execute();
    $ga = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$ga || $ga['status'] === 'in_progress') {
        return null;
    }

    $scale = resultSheetGetScale($mysqli);
    $marksPerQuestion = (float)($ga['marks_per_question'] ?? 1.0);
    $groupId = (int)$ga['group_id'];

    $subjStmt = $mysqli->prepare(
        "SELECT ea.id AS attempt_id, ea.exam_subject_id, ea.score, ea.total_questions, ea.submitted_at,
                e.title AS exam_title, s.name AS subject_name, egi.tab_order,
                (SELECT COUNT(*) FROM exam_group_attempt_questions gaq WHERE gaq.attempt_id = ea.id) AS drawn_count,
                (SELECT COUNT(*) FROM student_answers sa
                 JOIN exam_group_attempt_questions gaq ON gaq.attempt_id = sa.attempt_id AND gaq.question_id = sa.question_id
                 WHERE sa.attempt_id = ea.id AND sa.selected_answer IS NOT NULL AND sa.selected_answer <> '') AS answered_count,
                (SELECT COUNT(*) FROM student_answers sa
                 JOIN exam_group_attempt_questions gaq ON gaq.attempt_id = sa.attempt_id AND gaq.question_id = sa.question_id
                 WHERE sa.attempt_id = ea.id AND sa.is_correct = 1) AS correct_count,
                (SELECT COUNT(*) FROM student_answers sa
                 JOIN exam_group_attempt_questions gaq ON gaq.attempt_id = sa.attempt_id AND gaq.question_id = sa.question_id
                 WHERE sa.attempt_id = ea.id AND sa.selected_answer IS NOT NULL AND sa.selected_answer <> '' AND sa.is_correct = 0) AS wrong_count
         FROM exam_attempts ea
         JOIN exam_subjects es ON es.id = ea.exam_subject_id
         JOIN exams e ON e.id = es.exam_id
         JOIN subjects s ON s.id = es.subject_id
         JOIN exam_group_items egi ON egi.exam_subject_id = es.id AND egi.group_id = ?
         WHERE ea.group_attempt_id = ?
         ORDER BY egi.tab_order ASC, s.name ASC"
    );
    $subjStmt->bind_param('ii', $groupId, $groupAttemptId);
    $subjStmt->execute();
    $subjects = $subjStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $subjStmt->close();

    $totalScore = 0.0;
    $totalMax = 0.0;
    $totalQuestions = 0;
    $totalAnswered = 0;
    $totalCorrect = 0;
    $totalWrong = 0;
    $passedCount = 0;
    $failedCount = 0;
    $pctSum = 0.0;

    foreach ($subjects as &$subj) {
        $drawn = max((int)$subj['drawn_count'], (int)$subj['total_questions']);
        $maxScore = $drawn * $marksPerQuestion;
        $score = (float)($subj['score'] ?? 0.0);
        $pct = $maxScore > 0 ? round(($score / $maxScore) * 100, 2) : 0.0;
        $grade = resultSheetGrade($scale, $pct);
        $isPassing = $grade ? ((int)$grade['is_passing'] === 1) : ($pct >= 50.0);

        $subj['drawn_count'] = $drawn;
        $subj['unanswered_count'] = max(0, $drawn - (int)$subj['answered_count']);
        $subj['max_score'] = $maxScore;
        $subj['score'] = $score;
        $subj['percentage'] = $pct;
        $subj['grade'] = $grade;
        $subj['passed'] = $isPassing;

        $totalScore += $score;
        $totalMax += $maxScore;
        $totalQuestions += $drawn;
        $totalAnswered += (int)$subj['answered_count'];
        $totalCorrect += (int)$subj['correct_count'];
        $totalWrong += (int)$subj['wrong_count'];
        $pctSum += $pct;
        if ($isPassing) {
            $passedCount++;
        } else {
            $failedCount++;
        }
    }
    unset($subj);

    $subjectCount = count($subjects);
    $overallPct = $totalMax > 0 ? round(($totalScore / $totalMax) * 100, 2) : 0.0;
    $overallGrade = resultSheetGrade($scale, $overallPct);

    $durationUsedSeconds = 0;
    $startedDt = examScheduleDateTime($ga['started_at']);
    $submittedDt = examScheduleDateTime($ga['submitted_at']);
    if ($startedDt && $submittedDt) {
        $durationUsedSeconds = max(0, $submittedDt->getTimestamp() - $startedDt->getTimestamp());
    }

    return [
        'attempt' => $ga,
        'subjects' => $subjects,
        'summary' => [
            'subject_count' => $subjectCount,
            'passed_count' => $passedCount,
            'failed_count' => $failedCount,
            'total_questions' => $totalQuestions,
            'total_answered' => $totalAnswered,
            'total_correct' => $totalCorrect,
            'total_wrong' => $totalWrong,
            'total_unanswered' => max(0, $totalQuestions - $totalAnswered),
            'total_score' => $totalScore,
            'total_max_score' => $totalMax,
            'average_percentage' => $subjectCount > 0 ? round($pctSum / $subjectCount, 2) : 0.0,
            'overall_percentage' => $overallPct,
            'overall_grade' => $overallGrade,
            'duration_used_seconds' => $durationUsedSeconds,
        ],
    ];
}

/**
 * Load printable Q&A review data for every question across all subjects in a completed group attempt.
 * Preserves the exact question & option order the student saw.
 */
function groupExamLoadReviewData(mysqli $mysqli, int $groupAttemptId, int $viewerUserId, bool $allowStaff = false): ?array {
    $summary = groupExamLoadCompletionSummary($mysqli, $groupAttemptId, $viewerUserId, $allowStaff);
    if (!$summary) {
        return null;
    }

    $displayLetters = ['A', 'B', 'C', 'D', 'E', 'F'];
    $optionColMap = [
        'A' => 'option_a', 'B' => 'option_b', 'C' => 'option_c',
        'D' => 'option_d', 'E' => 'option_e', 'F' => 'option_f',
    ];

    $qStmt = $mysqli->prepare(
        "SELECT gaq.question_id, gaq.display_order, gaq.option_order,
                q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.option_e, q.option_f,
                q.correct_answer, sa.selected_answer, sa.is_correct
         FROM exam_group_attempt_questions gaq
         JOIN questions q ON q.id = gaq.question_id
         LEFT JOIN student_answers sa ON sa.attempt_id = gaq.attempt_id AND sa.question_id = gaq.question_id
         WHERE gaq.attempt_id = ?
         ORDER BY gaq.display_order ASC"
    );
    $origOrderStmt = $mysqli->prepare(
        'SELECT id FROM questions WHERE exam_subject_id = ? ORDER BY order_position ASC, id ASC'
    );
    $passageStmt = $mysqli->prepare(
        'SELECT id, passage_title, passage_content, start_question_number, end_question_number
         FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number ASC'
    );

    foreach ($summary['subjects'] as &$subj) {
        $attemptId = (int)$subj['attempt_id'];
        $examSubjectId = (int)$subj['exam_subject_id'];

        $origOrderStmt->bind_param('i', $examSubjectId);
        $origOrderStmt->execute();
        $origPosById = [];
        foreach ($origOrderStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $idx => $oRow) {
            $origPosById[(int)$oRow['id']] = $idx + 1;
        }

        $passageStmt->bind_param('i', $examSubjectId);
        $passageStmt->execute();
        $passages = [];
        foreach ($passageStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $pRaw) {
            $passages[(int)$pRaw['id']] = [
                'id' => (int)$pRaw['id'],
                'title' => (string)($pRaw['passage_title'] ?: 'Comprehension Passage'),
                'html' => groupExamCleanQuestionHtml($pRaw['passage_content']),
                'start' => (int)$pRaw['start_question_number'],
                'end' => (int)$pRaw['end_question_number'],
            ];
        }

        $qStmt->bind_param('i', $attemptId);
        $qStmt->execute();
        $qRows = $qStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $questions = [];
        foreach ($qRows as $qRow) {
            $orderStr = strtoupper(trim((string)$qRow['option_order']));
            $savedCanon = strtoupper(trim((string)($qRow['selected_answer'] ?? '')));
            $correctCanon = strtoupper(trim((string)($qRow['correct_answer'] ?? '')));
            $options = [];
            $selectedDisplay = '';
            $correctDisplay = '';

            $len = strlen($orderStr);
            for ($i = 0; $i < $len && $i < 6; $i++) {
                $origKey = $orderStr[$i];
                if (!isset($optionColMap[$origKey])) {
                    continue;
                }
                $dispKey = $displayLetters[$i];
                $isSelected = ($savedCanon !== '' && $savedCanon === $origKey);
                $isCorrectOpt = ($correctCanon !== '' && $correctCanon === $origKey);
                if ($isSelected) {
                    $selectedDisplay = $dispKey;
                }
                if ($isCorrectOpt) {
                    $correctDisplay = $dispKey;
                }
                $options[] = [
                    'key' => $dispKey,
                    'html' => groupExamCleanOptionHtml($qRow[$optionColMap[$origKey]] ?? ''),
                    'is_selected' => $isSelected,
                    'is_correct' => $isCorrectOpt,
                ];
            }

            if ($savedCanon === '') {
                $status = 'unanswered';
            } elseif ($savedCanon === $correctCanon) {
                $status = 'correct';
            } else {
                $status = 'wrong';
            }

            $qid = (int)$qRow['question_id'];
            $origPos = $origPosById[$qid] ?? 0;
            $passage = null;
            if ($origPos > 0) {
                foreach ($passages as $pInfo) {
                    if ($origPos >= $pInfo['start'] && $origPos <= $pInfo['end']) {
                        $passage = $pInfo;
                        break;
                    }
                }
            }

            $questions[] = [
                'number' => (int)$qRow['display_order'],
                'html' => groupExamCleanQuestionHtml($qRow['question_text']),
                'options' => $options,
                'selected_display' => $selectedDisplay,
                'correct_display' => $correctDisplay,
                'status' => $status,
                'passage' => $passage,
            ];
        }
        $subj['questions'] = $questions;
    }
    unset($subj);

    $qStmt->close();
    $origOrderStmt->close();
    $passageStmt->close();

    return $summary;
}

/**
 * Dependency-free PDF generator for group exam result slips (reuses resultPdfText from simple_pdf.php).
 */
function groupExamBuildPdf(array $data): string {
    require_once __DIR__ . '/simple_pdf.php';

    $ga = $data['attempt'];
    $subjects = $data['subjects'];
    $sum = $data['summary'];

    $pages = [];
    $page = '';
    $y = 800;

    $addText = static function (&$content, float $x, float $y, string $text, float $size = 10, bool $bold = false, string $rgb = '0.12 0.18 0.28'): void {
        $font = $bold ? 'F2' : 'F1';
        $content .= sprintf("q\n%s rg\nBT\n/%s %.1f Tf\n1 0 0 1 %.1f %.1f Tm\n(%s) Tj\nET\nQ\n", $rgb, $font, $size, $x, $y, resultPdfText($text));
    };
    $drawRect = static function (&$content, float $x, float $y, float $w, float $h, string $rgb): void {
        $content .= sprintf("q\n%s rg\n%.1f %.1f %.1f %.1f re f\nQ\n", $rgb, $x, $y, $w, $h);
    };
    $drawLine = static function (&$content, float $x1, float $y1, float $x2, float $y2, string $rgb = '0.78 0.83 0.88'): void {
        $content .= sprintf("q\n%s RG\n0.6 w\n%.1f %.1f m %.1f %.1f l S\nQ\n", $rgb, $x1, $y1, $x2, $y2);
    };

    $startPage = static function (&$content, &$y, bool $first) use (&$pages, $ga, $addText, $drawRect, $drawLine): void {
        if ($content !== '') {
            $pages[] = $content;
        }
        $content = '';
        $y = 800;
        if ($first) {
            $drawRect($content, 0, 742, 595, 100, '0.09 0.24 0.49');
            $addText($content, 38, 804, (string)($ga['school_name'] ?: 'CBT Exam System'), 17, true, '1 1 1');
            $addText($content, 38, 782, 'GROUP EXAMINATION RESULT SLIP', 10.5, true, '0.84 0.91 1');
            $contact = trim(implode(' | ', array_filter([
                trim((string)($ga['school_address'] ?? '')),
                trim((string)($ga['school_phone'] ?? '')),
            ])));
            if ($contact !== '') {
                $addText($content, 38, 760, substr($contact, 0, 95), 8.5, false, '0.85 0.90 0.97');
            }
            $y = 716;

            $addText($content, 38, $y, 'Student: ' . $ga['student_name'], 10, true);
            $addText($content, 320, $y, 'Admission No: ' . ($ga['admission_number'] ?: 'Not recorded'), 9.5, false);
            $y -= 16;
            $addText($content, 38, $y, 'Class: ' . $ga['class_name'], 9.5, false);
            $addText($content, 320, $y, 'Examination: ' . substr((string)$ga['title'], 0, 42), 9.5, false);
            $y -= 16;
            $statusLabel = $ga['status'] === 'auto_submitted' ? 'Auto-submitted (Time Up)' : 'Submitted';
            $addText($content, 38, $y, 'Session: ' . ($ga['academic_session'] ?: 'Not recorded'), 9.5, false);
            $addText($content, 320, $y, 'Status: ' . $statusLabel, 9.5, false);
            $y -= 16;
            $addText($content, 38, $y, 'Submitted: ' . ($ga['submitted_at'] ? formatExamSchedule($ga['submitted_at']) . ' WAT' : ''), 9.5, false);
            $addText($content, 320, $y, 'Printed: ' . date('M j, Y'), 9.5, false);
            $y -= 12;
            $drawLine($content, 38, $y, 557, $y, '0.09 0.24 0.49');
            $y -= 24;
        } else {
            $addText($content, 38, $y, $ga['title'] . ' - Results (continued)', 12, true);
            $y -= 24;
        }

        $drawRect($content, 38, $y - 6, 519, 22, '0.91 0.94 0.98');
        $addText($content, 44, $y + 1, '#', 8.5, true);
        $addText($content, 66, $y + 1, 'Subject', 8.5, true);
        $addText($content, 240, $y + 1, 'Answered', 8.5, true);
        $addText($content, 305, $y + 1, 'Score / Max', 8.5, true);
        $addText($content, 392, $y + 1, 'Percent', 8.5, true);
        $addText($content, 445, $y + 1, 'Grade', 8.5, true);
        $addText($content, 490, $y + 1, 'Remark', 8.5, true);
        $y -= 20;
    };

    $startPage($page, $y, true);

    foreach ($subjects as $idx => $s) {
        $subjName = (string)$s['subject_name'];
        $nameLines = explode("\n", wordwrap($subjName, 28, "\n", true));
        $rowHeight = max(22, count($nameLines) * 11 + 8);
        if ($y - $rowHeight < 110) {
            $startPage($page, $y, false);
        }
        if ($idx % 2 === 1) {
            $drawRect($page, 38, $y - $rowHeight + 6, 519, $rowHeight, '0.97 0.98 1.0');
        }
        $addText($page, 44, $y - 2, (string)($idx + 1), 8.5, false);
        foreach ($nameLines as $li => $line) {
            $addText($page, 66, $y - 2 - ($li * 11), $line, 8.5, true);
        }
        $addText($page, 240, $y - 2, $s['answered_count'] . ' / ' . $s['drawn_count'], 8.5, false);
        $addText($page, 305, $y - 2, number_format($s['score'], 2) . ' / ' . number_format($s['max_score'], 2), 8.5, true);
        $pctRgb = $s['passed'] ? '0.03 0.50 0.36' : '0.72 0.16 0.16';
        $addText($page, 392, $y - 2, number_format($s['percentage'], 1) . '%', 8.5, true, $pctRgb);
        $addText($page, 445, $y - 2, $s['grade']['grade_letter'] ?? '-', 8.5, true);
        $addText($page, 490, $y - 2, substr((string)($s['grade']['remark'] ?? ($s['passed'] ? 'Pass' : 'Fail')), 0, 14), 8, false);
        $drawLine($page, 38, $y - $rowHeight + 6, 557, $y - $rowHeight + 6);
        $y -= $rowHeight;
    }

    if ($y < 120) {
        $startPage($page, $y, false);
    }
    $y -= 16;
    $drawRect($page, 38, $y - 54, 519, 64, '0.94 0.97 1.0');
    $addText($page, 50, $y - 10, 'OVERALL SUMMARY', 9.5, true, '0.09 0.24 0.49');
    $addText(
        $page, 50, $y - 27,
        'Total Score: ' . number_format($sum['total_score'], 2) . ' / ' . number_format($sum['total_max_score'], 2)
        . '    |    Average: ' . number_format($sum['average_percentage'], 2) . '%'
        . '    |    Overall Grade: ' . ($sum['overall_grade']['grade_letter'] ?? '-'),
        9, true
    );
    $addText(
        $page, 50, $y - 43,
        'Subjects: ' . $sum['subject_count']
        . ' (Passed: ' . $sum['passed_count'] . ', Failed: ' . $sum['failed_count'] . ')'
        . '    |    Correct: ' . $sum['total_correct']
        . '    |    Wrong: ' . $sum['total_wrong']
        . '    |    Unanswered: ' . $sum['total_unanswered'],
        8.5, false
    );

    $pages[] = $page;

    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    $pageRefs = [];
    foreach ($pages as $i => $stream) {
        $pageObj = 5 + $i * 2;
        $contentObj = $pageObj + 1;
        $pageRefs[] = "$pageObj 0 R";
        $objects[$pageObj] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $contentObj 0 R >>";
        $objects[$contentObj] = '<< /Length ' . strlen($stream) . ">>\nstream\n" . $stream . "endstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageRefs) . '] /Count ' . count($pages) . ' >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0];
    $maxObj = max(array_keys($objects));
    for ($i = 1; $i <= $maxObj; $i++) {
        $offsets[$i] = strlen($pdf);
        $pdf .= "$i 0 obj\n" . ($objects[$i] ?? 'null') . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . ($maxObj + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= $maxObj; $i++) {
        $pdf .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
    }
    return $pdf . "trailer\n<< /Size " . ($maxObj + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
}
