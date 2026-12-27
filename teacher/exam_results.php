<?php
// Only initialize if not already included
if (!isset($included_from_dashboard)) {
    require_once '../config/database.php';
    require_once '../config/session.php'; // Added this to ensure session functions are available
    
    // Check if user is logged in and is a teacher or admin
    requireLogin();
    if (!in_array(getUserRole(), ['teacher', 'admin'])) {
        header('Location: ../login.php');
        exit();
    }
}

$message = '';
$results = [];
$group_results = [];
$classes = [];
$selected_class_id = isset($_GET['class_id']) ? (int)$_GET['class_id'] : 0;

try {
    $mysqli = getDBConnection();
    ensureTheoryExamSchema($mysqli);
    require_once __DIR__ . '/../includes/group_exams.php';
    if (groupExamTablesReady($mysqli)) { groupExamFinalizeExpired($mysqli); }
    
    // Get current user ID and store in a variable to avoid pass by reference error
    $current_user_id = getUserId();
    
    // Get classes allocated to this teacher
    $stmt = $mysqli->prepare("SELECT DISTINCT c.id, c.name 
                          FROM classes c
                          JOIN teacher_allocations ta ON c.id = ta.class_id
                          WHERE ta.teacher_id = ?
                          ORDER BY c.name");
    $stmt->bind_param("i", $current_user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $classes[] = $row;
    }
    
    // Build the query based on whether a class is selected
    $sql = "SELECT ea.*, e.title as exam_title, c.name as class_name, c.marks_per_question, s.name as subject_name, u.full_name as student_name,
            CASE WHEN ea.group_attempt_id IS NOT NULL THEN ea.total_questions ELSE (SELECT COUNT(*) FROM questions q WHERE q.exam_subject_id = ea.exam_subject_id AND COALESCE(q.question_type, 'objective') = 'objective') END AS objective_questions,
            (SELECT COALESCE(SUM(q.theory_marks), 0) FROM questions q WHERE q.exam_subject_id = ea.exam_subject_id AND q.question_type = 'theory') AS theory_total_marks,
            (SELECT COUNT(*) FROM student_answers sa JOIN questions q ON sa.question_id = q.id WHERE sa.attempt_id = ea.id AND q.question_type = 'theory' AND COALESCE(sa.answer_text, '') <> '' AND sa.marked_at IS NULL) AS unmarked_theory_count
            FROM exam_attempts ea
            JOIN exams e ON ea.exam_id = e.id
            JOIN exam_subjects es ON ea.exam_subject_id = es.id
            JOIN classes c ON es.class_id = c.id
            JOIN subjects s ON es.subject_id = s.id
            JOIN users u ON ea.student_id = u.id
            JOIN teacher_allocations ta ON es.class_id = ta.class_id AND es.subject_id = ta.subject_id
            WHERE ta.teacher_id = ? AND ea.submitted_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM entrance_exams ee WHERE ee.exam_subject_id=es.id)";
    
    $params = array($current_user_id);
    $types = "i";
    
    if ($selected_class_id > 0) {
        $sql .= " AND c.id = ?";
        $params[] = $selected_class_id;
        $types .= "i";
    }
    
    $sql .= " ORDER BY ea.submitted_at DESC";
    
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $results[] = $row;
    }

    if (groupExamTablesReady($mysqli)) {
        $groupSql = "SELECT ga.id AS group_attempt_id, ga.status, ga.submitted_at,
                eg.title AS group_title, c.name AS class_name, u.full_name AS student_name,
                COUNT(DISTINCT es.id) AS subject_count,
                COALESCE(SUM(ea.score),0) AS total_score,
                COALESCE(SUM(ea.total_questions),0) AS total_questions,
                COALESCE(SUM(ea.total_questions * c.marks_per_question),0) AS max_score
            FROM exam_group_attempts ga
            JOIN exam_groups eg ON eg.id=ga.group_id
            JOIN classes c ON c.id=eg.class_id
            JOIN users u ON u.id=ga.student_id
            JOIN exam_group_items egi ON egi.group_id=eg.id
            JOIN exam_subjects es ON es.id=egi.exam_subject_id
            JOIN teacher_allocations ta ON ta.class_id=es.class_id AND ta.subject_id=es.subject_id
            JOIN exam_attempts ea ON ea.group_attempt_id=ga.id AND ea.exam_subject_id=es.id
            WHERE ta.teacher_id=? AND ga.status IN ('submitted','auto_submitted') AND ga.submitted_at IS NOT NULL";
        $groupParams = [$current_user_id];
        $groupTypes = 'i';
        if ($selected_class_id > 0) {
            $groupSql .= ' AND c.id=?';
            $groupParams[] = $selected_class_id;
            $groupTypes .= 'i';
        }
        $groupSql .= ' GROUP BY ga.id,ga.status,ga.submitted_at,eg.title,c.name,u.full_name ORDER BY ga.submitted_at DESC';
        $groupStmt = $mysqli->prepare($groupSql);
        $groupStmt->bind_param($groupTypes, ...$groupParams);
        $groupStmt->execute();
        $groupResult = $groupStmt->get_result();
        while ($row = $groupResult->fetch_assoc()) $group_results[] = $row;
        $groupStmt->close();
    }
} catch (Exception $e) {
    $message = 'Error loading results: ' . $e->getMessage();
}
?>

<h5>Exam Results</h5>

<!-- Class Filter Form -->
<form method="GET" class="mb-4">
    <input type="hidden" name="tab" value="results">
    <div class="row">
        <div class="col-md-4">
            <label for="class_id" class="form-label">Filter by Class:</label>
            <select name="class_id" id="class_id" class="form-select">
                <option value="0">All Classes</option>
                <?php foreach ($classes as $class): ?>
                    <option value="<?php echo $class['id']; ?>" <?php echo ($selected_class_id == $class['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($class['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-6 d-flex align-items-end justify-content-md-end mt-3 mt-md-0">
            <button type="submit" class="btn btn-primary">Filter</button>
            <?php if ($selected_class_id > 0): ?>
                <a href="?tab=results" class="btn btn-secondary ms-2">Clear</a>
                <a href="export_class_excel.php?class_id=<?php echo $selected_class_id; ?>" class="btn btn-success ms-3" title="Download Excel Broadsheet containing all students and subject scores for this class">
                    <i class="fas fa-file-excel me-1"></i> Download Class Excel
                </a>
            <?php endif; ?>
        </div>
    </div>
</form>

<?php if ($message): ?>
    <div class="alert alert-info"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>

<?php if (count($results) > 0): ?>
    <div class="table-responsive">
        <table class="table table-striped">
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Exam</th>
                    <th>Class - Subject</th>
                    <th>Score / Max Marks</th>
                    <th>Questions</th>
                    <th>Percentage</th>
                    <th>Submitted At</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($results as $result): ?>
                    <?php 
                    $marks_per_question = (float)$result['marks_per_question'];
                    $objective_questions = (int)($result['objective_questions'] ?? $result['total_questions']);
                    $theory_total_marks = (float)($result['theory_total_marks'] ?? 0);
                    $max_possible_score = ($objective_questions * $marks_per_question) + $theory_total_marks;
                    if ($max_possible_score <= 0) {
                        $max_possible_score = (float)$result['total_questions'] * $marks_per_question;
                    }
                    $percentage = 0;
                    if ($max_possible_score > 0) {
                        $percentage = ($result['score'] / $max_possible_score) * 100;
                    }
                    ?>
                    <tr>
                        <td><?php echo htmlspecialchars($result['student_name']); ?></td>
                        <td><?php echo htmlspecialchars($result['exam_title']); ?></td>
                        <td><?php echo htmlspecialchars($result['class_name']); ?> - <?php echo htmlspecialchars($result['subject_name']); ?></td>
                        <td><strong><?php echo number_format((float)$result['score'], 2); ?></strong> / <?php echo number_format($max_possible_score, 2); ?></td>
                        <td><?php echo $result['total_questions']; ?></td>
                        <td>
                            <strong class="<?php echo $percentage >= 50 ? 'text-success' : 'text-danger'; ?>">
                                <?php echo round($percentage, 2) . '%'; ?>
                            </strong>
                        </td>
                        <td><?php echo date('M j, Y g:i A', strtotime($result['submitted_at'])); ?></td>
                        <td>
                            <?php if ((int)($result['unmarked_theory_count'] ?? 0) > 0): ?>
                                <a href="mark_theory.php?attempt_id=<?php echo $result['id']; ?>" class="btn btn-sm btn-warning" title="Mark Theory">
                                    <i class="fas fa-pen"></i> <?php echo (int)$result['unmarked_theory_count']; ?>
                                </a>
                            <?php elseif ((float)($result['theory_total_marks'] ?? 0) > 0): ?>
                                <a href="mark_theory.php?attempt_id=<?php echo $result['id']; ?>" class="btn btn-sm btn-outline-success" title="Review Theory Marks">
                                    <i class="fas fa-check"></i>
                                </a>
                            <?php endif; ?>
                            <a href="../student/print_exam_result.php?attempt_id=<?php echo $result['id']; ?>" class="btn btn-sm btn-outline-primary" title="Print Results" target="_blank">
                                <i class="fas fa-print"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php elseif (!$group_results): ?>
    <div class="alert alert-info">
        <p>No exam results available yet.</p>
        <p>Students need to complete exams before results will appear here.</p>
    </div>
<?php endif; ?>

<?php if ($group_results): ?>
    <section class="mt-4">
        <h5><i class="fas fa-layer-group text-primary me-2"></i>Group Exam Results</h5>
        <div class="table-responsive">
            <table class="table table-striped align-middle">
                <thead><tr><th>Student</th><th>Exam</th><th>Class</th><th>Subjects</th><th>Score</th><th>Percentage</th><th>Submitted At</th><th>Result</th></tr></thead>
                <tbody>
                <?php foreach ($group_results as $groupResult):
                    $groupPct = (float)$groupResult['max_score'] > 0 ? (float)$groupResult['total_score'] * 100 / (float)$groupResult['max_score'] : 0;
                ?>
                    <tr>
                        <td><?php echo htmlspecialchars($groupResult['student_name']); ?></td>
                        <td><?php echo htmlspecialchars($groupResult['group_title']); ?><?php if ($groupResult['status'] === 'auto_submitted'): ?> <span class="badge bg-warning text-dark">Time expired</span><?php endif; ?></td>
                        <td><?php echo htmlspecialchars($groupResult['class_name']); ?></td>
                        <td><?php echo (int)$groupResult['subject_count']; ?></td>
                        <td><?php echo number_format((float)$groupResult['total_score'], 2); ?> / <?php echo number_format((float)$groupResult['max_score'], 2); ?></td>
                        <td><strong class="<?php echo $groupPct >= 50 ? 'text-success' : 'text-danger'; ?>"><?php echo number_format($groupPct, 2); ?>%</strong></td>
                        <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($groupResult['submitted_at']))); ?></td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-outline-primary" target="_blank" href="../student/group_exam_completion.php?group_attempt_id=<?php echo (int)$groupResult['group_attempt_id']; ?>">View result</a>
                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="../student/group_exam_review.php?group_attempt_id=<?php echo (int)$groupResult['group_attempt_id']; ?>">Review</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
