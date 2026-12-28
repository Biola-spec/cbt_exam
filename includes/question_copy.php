<?php
/**
 * Shared helpers for copying questions (and linked comprehension passages)
 * from one exam_subject to another exam_subject of the SAME subject_id.
 */

function questionCopyNormalizeText(?string $html): string {
    $text = html_entity_decode((string)$html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = strip_tags($text);
    $text = preg_replace('/[\r\n\t\x{00A0}\x{200B}-\x{200D}\x{FEFF}]+/u', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return mb_strtolower(trim((string)$text), 'UTF-8');
}

function questionCopyNormalizeSubjectName(?string $name): string {
    $text = preg_replace('/\s+/u', ' ', trim((string)$name));
    return mb_strtolower((string)$text, 'UTF-8');
}

function questionCopySubjectsMatch(array $source, array $dest): bool {
    if ((int)($source['subject_id'] ?? 0) === (int)($dest['subject_id'] ?? 0) && (int)($dest['subject_id'] ?? 0) > 0) {
        return true;
    }
    $srcName = questionCopyNormalizeSubjectName($source['subject_name'] ?? '');
    $destName = questionCopyNormalizeSubjectName($dest['subject_name'] ?? '');
    return $srcName !== '' && $srcName === $destName;
}

function questionCopyCanAccessExamSubject(mysqli $mysqli, int $examSubjectId, int $userId, string $role): ?array {
    if ($examSubjectId <= 0 || $userId <= 0) {
        return null;
    }
    $stmt = $mysqli->prepare(
        "SELECT es.id, es.exam_id, es.class_id, es.subject_id,
                e.title AS exam_title, c.name AS class_name, s.name AS subject_name
         FROM exam_subjects es
         JOIN exams e ON e.id = es.exam_id
         JOIN classes c ON c.id = es.class_id
         JOIN subjects s ON s.id = es.subject_id
         WHERE es.id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $examSubjectId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$row) {
        return null;
    }
    if ($role === 'admin') {
        return $row;
    }
    if ($role !== 'teacher') {
        return null;
    }
    $chk = $mysqli->prepare(
        'SELECT 1 FROM teacher_allocations WHERE teacher_id = ? AND class_id = ? AND subject_id = ? LIMIT 1'
    );
    if ($chk) {
        $cid = (int)$row['class_id'];
        $sid = (int)$row['subject_id'];
        $chk->bind_param('iii', $userId, $cid, $sid);
        $chk->execute();
        $allowed = (bool)$chk->get_result()->fetch_row();
        $chk->close();
        if ($allowed) {
            return $row;
        }
    }
    // Also allow teachers assigned directly to an entrance / interview exam.
    $entChk = $mysqli->prepare(
        'SELECT 1 FROM entrance_exams WHERE exam_subject_id = ? AND teacher_id = ? LIMIT 1'
    );
    if ($entChk) {
        $esId = (int)$row['id'];
        $entChk->bind_param('ii', $esId, $userId);
        $entChk->execute();
        $allowed = (bool)$entChk->get_result()->fetch_row();
        $entChk->close();
        if ($allowed) {
            return $row;
        }
    }
    return null;
}

/**
 * List eligible source exam_subjects matching the same subject_id OR normalized subject name, with >= 1 question.
 */
function questionCopyListSources(
    mysqli $mysqli,
    int $destExamSubjectId,
    int $subjectId,
    int $destClassId,
    int $userId,
    string $role,
    bool $includeOtherClasses = false
): array {
    $subjectName = '';
    $sStmt = $mysqli->prepare('SELECT name FROM subjects WHERE id = ? LIMIT 1');
    if ($sStmt) {
        $sStmt->bind_param('i', $subjectId);
        $sStmt->execute();
        $subjectName = questionCopyNormalizeSubjectName($sStmt->get_result()->fetch_assoc()['name'] ?? '');
        $sStmt->close();
    }

    $params = [$subjectId];
    $types = 'i';
    $subjectMatchSql = 'es.subject_id = ?';
    if ($subjectName !== '') {
        $subjectMatchSql = '(es.subject_id = ? OR LOWER(TRIM(s.name)) = ?)';
        $types .= 's';
        $params[] = $subjectName;
    }

    $params[] = $destExamSubjectId;
    $types .= 'i';

    $classClause = '';
    if (!$includeOtherClasses) {
        $classClause = ' AND es.class_id = ?';
        $types .= 'i';
        $params[] = $destClassId;
    }

    $teacherClause = '';
    if ($role === 'teacher') {
        $teacherClause = ' AND (EXISTS (SELECT 1 FROM teacher_allocations ta WHERE ta.class_id = es.class_id AND ta.subject_id = es.subject_id AND ta.teacher_id = ?)
                                OR EXISTS (SELECT 1 FROM entrance_exams ee_acc WHERE ee_acc.exam_subject_id = es.id AND ee_acc.teacher_id = ?))';
        $types .= 'ii';
        $params[] = $userId;
        $params[] = $userId;
    }

    $sql = "SELECT es.id AS exam_subject_id, es.exam_id, es.class_id, es.subject_id,
                   e.title AS exam_title, e.academic_session, e.result_term,
                   c.name AS class_name,
                   (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = es.id) AS total_questions,
                   (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = es.id AND COALESCE(q.question_type, 'objective') = 'objective') AS objective_count,
                   (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = es.id AND q.question_type = 'theory') AS theory_count,
                   (SELECT COUNT(*) FROM comprehension_passages cp WHERE cp.exam_subject_id = es.id) AS passage_count
            FROM exam_subjects es
            JOIN exams e ON e.id = es.exam_id
            JOIN classes c ON c.id = es.class_id
            JOIN subjects s ON s.id = es.subject_id
            WHERE {$subjectMatchSql}
              AND es.id <> ?
              AND EXISTS (SELECT 1 FROM questions q_any WHERE q_any.exam_subject_id = es.id)
              {$classClause}
              {$teacherClause}
            ORDER BY (es.class_id = {$destClassId}) DESC, (es.subject_id = {$subjectId}) DESC, e.created_at DESC, e.title ASC, c.name ASC";

    $stmt = $mysqli->prepare($sql);
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Load source questions (with duplicate flag against destination and linked passage info).
 */
function questionCopyLoadSourceQuestions(mysqli $mysqli, int $sourceEsId, int $destEsId): array {
    // Existing normalized question texts in destination
    $destTexts = [];
    $dStmt = $mysqli->prepare('SELECT question_text FROM questions WHERE exam_subject_id = ?');
    if ($dStmt) {
        $dStmt->bind_param('i', $destEsId);
        $dStmt->execute();
        $res = $dStmt->get_result();
        while ($dr = $res->fetch_assoc()) {
            $norm = questionCopyNormalizeText($dr['question_text']);
            if ($norm !== '') {
                $destTexts[$norm] = true;
            }
        }
        $dStmt->close();
    }

    // Source passages
    $passages = [];
    $pStmt = $mysqli->prepare(
        'SELECT id, passage_title, passage_content, start_question_number, end_question_number
         FROM comprehension_passages
         WHERE exam_subject_id = ?
         ORDER BY start_question_number ASC'
    );
    if ($pStmt) {
        $pStmt->bind_param('i', $sourceEsId);
        $pStmt->execute();
        $passages = $pStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $pStmt->close();
    }

    // Source questions ordered identically to passage numbering
    $qStmt = $mysqli->prepare(
        "SELECT id, order_position, COALESCE(question_type, 'objective') AS question_type,
                question_text, option_a, option_b, option_c, option_d, option_e, option_f,
                correct_answer, theory_marks
         FROM questions
         WHERE exam_subject_id = ?
         ORDER BY COALESCE(order_position, id) ASC, id ASC"
    );
    if (!$qStmt) {
        return ['questions' => [], 'passages' => $passages];
    }
    $qStmt->bind_param('i', $sourceEsId);
    $qStmt->execute();
    $rows = $qStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $qStmt->close();

    $questions = [];
    foreach ($rows as $idx => $q) {
        $num = $idx + 1;
        $passageId = null;
        $passageTitle = '';
        foreach ($passages as $p) {
            if ($num >= (int)$p['start_question_number'] && $num <= (int)$p['end_question_number']) {
                $passageId = (int)$p['id'];
                $passageTitle = (string)($p['passage_title'] ?: 'Comprehension Passage');
                break;
            }
        }
        $norm = questionCopyNormalizeText($q['question_text']);
        $plain = html_entity_decode(strip_tags((string)$q['question_text']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim(preg_replace('/\s+/u', ' ', $plain));
        if (mb_strlen($plain) > 180) {
            $plain = mb_substr($plain, 0, 177) . '...';
        }
        $optCount = 0;
        foreach (['option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f'] as $col) {
            if (trim((string)($q[$col] ?? '')) !== '') {
                $optCount++;
            }
        }
        $questions[] = [
            'id' => (int)$q['id'],
            'number' => $num,
            'type' => (string)$q['question_type'],
            'preview' => $plain !== '' ? $plain : '[Image / Formula question]',
            'option_count' => $optCount,
            'correct_answer' => (string)($q['correct_answer'] ?? ''),
            'theory_marks' => $q['theory_marks'] !== null ? (float)$q['theory_marks'] : null,
            'passage_id' => $passageId,
            'passage_title' => $passageTitle,
            'is_duplicate' => ($norm !== '' && isset($destTexts[$norm])),
        ];
    }

    return ['questions' => $questions, 'passages' => $passages];
}

/**
 * Copy selected questions (and optionally linked comprehension passages) inside a DB transaction.
 */
function questionCopyExecute(
    mysqli $mysqli,
    int $sourceEsId,
    int $destEsId,
    array $selectedQuestionIds,
    int $userId,
    string $role,
    bool $skipDuplicates = true,
    bool $includePassages = true
): array {
    $source = questionCopyCanAccessExamSubject($mysqli, $sourceEsId, $userId, $role);
    $dest = questionCopyCanAccessExamSubject($mysqli, $destEsId, $userId, $role);

    if (!$source || !$dest) {
        return ['ok' => false, 'error' => 'You do not have permission to copy between those exam subjects.'];
    }
    if ((int)$source['id'] === (int)$dest['id']) {
        return ['ok' => false, 'error' => 'Source and destination exams must be different.'];
    }
    if (!questionCopySubjectsMatch($source, $dest)) {
        return ['ok' => false, 'error' => 'Questions can only be copied between exams of the same subject.'];
    }

    // If copying into a teacher interview section, link new questions to its entrance_exam_id.
    $destEntranceExamId = null;
    $entDestStmt = $mysqli->prepare("SELECT id FROM entrance_exams WHERE exam_subject_id = ? AND candidate_type = 'teacher' LIMIT 1");
    if ($entDestStmt) {
        $entDestStmt->bind_param('i', $destEsId);
        $entDestStmt->execute();
        $entRow = $entDestStmt->get_result()->fetch_assoc();
        $entDestStmt->close();
        if ($entRow) {
            $destEntranceExamId = (int)$entRow['id'];
        }
    }

    $selectedIds = array_values(array_unique(array_filter(array_map('intval', $selectedQuestionIds))));
    if (!$selectedIds) {
        return ['ok' => false, 'error' => 'Select at least one question to copy.'];
    }
    $selectedMap = array_fill_keys($selectedIds, true);

    $mysqli->begin_transaction();
    try {
        // Load destination existing texts + max order + question count
        $destTexts = [];
        $dStmt = $mysqli->prepare('SELECT question_text, order_position FROM questions WHERE exam_subject_id = ?');
        $dStmt->bind_param('i', $destEsId);
        $dStmt->execute();
        $dRes = $dStmt->get_result();
        $destCount = 0;
        $maxOrder = 0;
        while ($dr = $dRes->fetch_assoc()) {
            $destCount++;
            $pos = (int)($dr['order_position'] ?? 0);
            if ($pos > $maxOrder) {
                $maxOrder = $pos;
            }
            $norm = questionCopyNormalizeText($dr['question_text']);
            if ($norm !== '') {
                $destTexts[$norm] = true;
            }
        }
        $dStmt->close();
        if ($maxOrder < $destCount) {
            $maxOrder = $destCount;
        }

        // Load source passages
        $passages = [];
        if ($includePassages) {
            $pStmt = $mysqli->prepare(
                'SELECT id, passage_title, passage_content, start_question_number, end_question_number
                 FROM comprehension_passages WHERE exam_subject_id = ? ORDER BY start_question_number ASC'
            );
            $pStmt->bind_param('i', $sourceEsId);
            $pStmt->execute();
            $passages = $pStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $pStmt->close();
        }

        // Load source questions in authored order
        $qStmt = $mysqli->prepare(
            "SELECT id, COALESCE(question_type, 'objective') AS question_type,
                    question_text, option_a, option_b, option_c, option_d, option_e, option_f,
                    correct_answer, theory_marks, marking_scheme
             FROM questions
             WHERE exam_subject_id = ?
             ORDER BY COALESCE(order_position, id) ASC, id ASC"
        );
        $qStmt->bind_param('i', $sourceEsId);
        $qStmt->execute();
        $sourceRows = $qStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $qStmt->close();

        $insQ = $mysqli->prepare(
            'INSERT INTO questions
                (exam_subject_id, entrance_exam_id, order_position, question_type, question_text,
                 option_a, option_b, option_c, option_d, option_e, option_f,
                 correct_answer, theory_marks, marking_scheme, created_by)
             VALUES (?, NULLIF(?, 0), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $copied = 0;
        $skipped = 0;
        $passageRanges = []; // source_passage_id => ['passage' => row, 'start' => int, 'end' => int]
        $passageById = [];
        foreach ($passages as $p) {
            $passageById[(int)$p['id']] = $p;
        }

        foreach ($sourceRows as $idx => $q) {
            $qid = (int)$q['id'];
            if (!isset($selectedMap[$qid])) {
                continue;
            }
            $norm = questionCopyNormalizeText($q['question_text']);
            if ($skipDuplicates && $norm !== '' && isset($destTexts[$norm])) {
                $skipped++;
                continue;
            }

            $srcNum = $idx + 1;
            $newOrder = ++$maxOrder;
            $newSeqNum = ++$destCount;

            $qType = $q['question_type'] === 'theory' ? 'theory' : 'objective';
            $qText = (string)$q['question_text'];
            $optA = $q['option_a'];
            $optB = $q['option_b'];
            $optC = $q['option_c'];
            $optD = $q['option_d'];
            $optE = $q['option_e'];
            $optF = $q['option_f'];
            $correct = $q['correct_answer'];
            $theoryMarks = $q['theory_marks'];
            $scheme = $q['marking_scheme'];

            $bindEntranceId = (int)($destEntranceExamId ?? 0);
            $insQ->bind_param(
                'iiisssssssssssi',
                $destEsId,
                $bindEntranceId,
                $newOrder,
                $qType,
                $qText,
                $optA,
                $optB,
                $optC,
                $optD,
                $optE,
                $optF,
                $correct,
                $theoryMarks,
                $scheme,
                $userId
            );
            $insQ->execute();
            $copied++;
            if ($norm !== '') {
                $destTexts[$norm] = true;
            }

            // Track new destination question number range for any linked passage
            if ($includePassages && $passages) {
                foreach ($passages as $p) {
                    if ($srcNum >= (int)$p['start_question_number'] && $srcNum <= (int)$p['end_question_number']) {
                        $pid = (int)$p['id'];
                        if (!isset($passageRanges[$pid])) {
                            $passageRanges[$pid] = ['start' => $newSeqNum, 'end' => $newSeqNum];
                        } else {
                            $passageRanges[$pid]['end'] = $newSeqNum;
                        }
                        break;
                    }
                }
            }
        }
        $insQ->close();

        $passagesCopied = 0;
        if ($includePassages && !empty($passageRanges)) {
            $insP = $mysqli->prepare(
                'INSERT INTO comprehension_passages
                    (exam_subject_id, passage_title, passage_content, start_question_number, end_question_number, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($passageRanges as $pid => $range) {
                $pRow = $passageById[$pid] ?? null;
                if (!$pRow) {
                    continue;
                }
                $pTitle = $pRow['passage_title'];
                $pContent = (string)$pRow['passage_content'];
                $startN = (int)$range['start'];
                $endN = (int)$range['end'];
                $insP->bind_param('issiii', $destEsId, $pTitle, $pContent, $startN, $endN, $userId);
                $insP->execute();
                $passagesCopied++;
            }
            $insP->close();
        }

        $mysqli->commit();
        return [
            'ok' => true,
            'copied' => $copied,
            'skipped' => $skipped,
            'passages_copied' => $passagesCopied,
            'source_label' => $source['exam_title'] . ' (' . $source['class_name'] . ')',
        ];
    } catch (Throwable $e) {
        $mysqli->rollback();
        return ['ok' => false, 'error' => 'Failed to copy questions: ' . $e->getMessage()];
    }
}
