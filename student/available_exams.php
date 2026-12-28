<?php
require_once '../config/database.php';
require_once '../config/session.php'; // Added this to ensure session functions are available
require_once '../includes/exam_schedule.php';
require_once '../includes/group_exams.php';

$public_exam_access = isPublicExamSession();
if ((!$public_exam_access && !isLoggedIn()) || getUserRole() !== 'student') {
    header('Location: ../login.php');
    exit();
}

if ($public_exam_access && groupExamIsGroupCodeSession()) {
    $db = getDBConnection();
    $studentId = (int)getUserId();
    $scopedGroupId = groupExamSessionGroupId();
    $allGroups = ($db && groupExamTablesReady($db)) ? groupExamListForStudent($db, $studentId) : [];
    $scopedGroups = array_values(array_filter($allGroups, static fn($g) => (int)$g['id'] === $scopedGroupId));
    if (!$scopedGroups) {
        echo '<div class="alert alert-warning">This group exam is not available for your account or class.</div>';
        return;
    }
    foreach ($scopedGroups as $grp):
        $uiStatus = $grp['ui_status'];
        $statusBadge = match ($uiStatus) {
            'completed' => ['bg-success', ($grp['attempt_status'] === 'auto_submitted' ? 'Auto-submitted' : 'Completed')],
            'in_progress' => ['bg-warning text-dark', 'In Progress'],
            'available' => ['bg-primary', 'Open Now'],
            'upcoming' => ['bg-info text-dark', 'Upcoming'],
            'closed' => ['bg-secondary', 'Closed'],
            'preparing' => ['bg-warning text-dark', 'Preparing Questions'],
            default => ['bg-secondary', 'Paused'],
        };
        $subjectNames = array_map(static fn($it) => $it['subject_name'] . ' (' . (int)$it['question_count'] . 'Q)', $grp['items']);
    ?>
    <div class="card shadow-sm <?php echo $uiStatus === 'completed' ? 'border-success' : ($uiStatus === 'in_progress' ? 'border-warning' : 'border-primary'); ?>">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                <h4 class="card-title mb-0 fw-bold"><?php echo htmlspecialchars($grp['title']); ?></h4>
                <span class="badge <?php echo $statusBadge[0]; ?>"><?php echo htmlspecialchars($statusBadge[1]); ?></span>
            </div>
            <p class="text-muted mb-2">
                <i class="fas fa-users me-1"></i><?php echo htmlspecialchars($grp['class_name']); ?>
                &middot; <i class="fas fa-clock ms-1 me-1"></i><?php echo (int)$grp['duration_minutes']; ?> minutes shared timer
                <?php if (!empty($grp['show_calculator'])): ?>&middot; <i class="fas fa-calculator ms-1 me-1 text-primary"></i>Scientific Calculator<?php endif; ?>
                <?php if (!empty($grp['show_four_figure_table'])): ?>&middot; <i class="fas fa-table ms-1 me-1 text-success"></i>4-Figure Table<?php endif; ?>
            </p>
            <div class="d-flex flex-wrap gap-1 mb-3">
                <?php foreach ($subjectNames as $sn): ?><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($sn); ?></span><?php endforeach; ?>
            </div>
            <p class="small text-muted mb-3"><i class="fas fa-calendar-alt me-1"></i><?php echo htmlspecialchars(formatExamSchedule($grp['availability_start']) . ' – ' . formatExamSchedule($grp['availability_end']) . ' WAT'); ?></p>
            <?php if ($uiStatus === 'completed'): ?>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="group_exam_completion.php?group_attempt_id=<?php echo (int)$grp['group_attempt_id']; ?>" class="btn btn-success btn-lg"><i class="fas fa-poll me-1"></i>View Score &amp; PDF</a>
                    <a href="group_exam_review.php?group_attempt_id=<?php echo (int)$grp['group_attempt_id']; ?>" class="btn btn-outline-primary btn-lg"><i class="fas fa-list-check me-1"></i>View Q&amp;A</a>
                </div>
            <?php elseif ($uiStatus === 'in_progress'): ?>
                <a href="take_group_exam.php?group_id=<?php echo (int)$grp['id']; ?>" class="btn btn-warning btn-lg fw-semibold"><i class="fas fa-play me-1"></i>Continue your Exam</a>
            <?php elseif ($uiStatus === 'available'): ?>
                <a href="take_group_exam.php?group_id=<?php echo (int)$grp['id']; ?>" class="btn btn-primary btn-lg fw-semibold"><i class="fas fa-play me-1"></i>Start your Exam</a>
            <?php elseif ($uiStatus === 'upcoming'): ?>
                <button type="button" class="btn btn-outline-secondary btn-lg" disabled><i class="fas fa-lock me-1"></i>Opens <?php echo htmlspecialchars(formatExamSchedule($grp['availability_start'])); ?> WAT</button>
            <?php elseif ($uiStatus === 'preparing'): ?>
                <button type="button" class="btn btn-outline-warning text-dark btn-lg" disabled><i class="fas fa-hourglass-half me-1"></i>Preparing questions (<?php echo htmlspecialchars(implode(', ', $grp['unready_subjects'])); ?>)</button>
            <?php elseif ($uiStatus === 'paused'): ?>
                <button type="button" class="btn btn-outline-secondary btn-lg" disabled><i class="fas fa-pause me-1"></i>Paused by administrator</button>
            <?php else: ?>
                <button type="button" class="btn btn-outline-secondary btn-lg" disabled><i class="fas fa-lock me-1"></i>Exam window closed</button>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach;
    return;
}

if (!$public_exam_access) {
    $db = getDBConnection();
    $candidateId = (int)getUserId();
    $appStmt = $db->prepare("SELECT ea.id,ea.status,ea.candidate_type,e.id AS exam_id,e.title,e.description,c.name AS class_name,COUNT(DISTINCT ee.exam_subject_id) AS subject_count,COUNT(DISTINCT CASE WHEN es.is_published=1 AND EXISTS (SELECT 1 FROM questions ready_q WHERE ready_q.exam_subject_id=es.id) THEN ee.exam_subject_id END) AS published_subjects,(SELECT COALESCE(SUM(es_sum.time_limit),0) FROM exam_subjects es_sum JOIN entrance_exams ee_sum ON ee_sum.exam_subject_id=es_sum.id WHERE es_sum.exam_id=e.id) AS total_time_limit,(SELECT MIN(es_sched.availability_start) FROM exam_subjects es_sched JOIN entrance_exams ee_sched ON ee_sched.exam_subject_id=es_sched.id WHERE es_sched.exam_id=e.id) AS availability_start,(SELECT MAX(es_sched.availability_end) FROM exam_subjects es_sched JOIN entrance_exams ee_sched ON ee_sched.exam_subject_id=es_sched.id WHERE es_sched.exam_id=e.id) AS availability_end,(SELECT COUNT(DISTINCT a.exam_subject_id) FROM exam_attempts a JOIN exam_subjects done_es ON done_es.id=a.exam_subject_id JOIN entrance_exams done_ee ON done_ee.exam_subject_id=done_es.id WHERE a.student_id=? AND done_es.exam_id=e.id AND a.submitted_at IS NOT NULL) AS completed_subjects,(SELECT COUNT(DISTINCT a.exam_subject_id) FROM exam_attempts a JOIN exam_subjects active_es ON active_es.id=a.exam_subject_id JOIN entrance_exams active_ee ON active_ee.exam_subject_id=active_es.id WHERE a.student_id=? AND active_es.exam_id=e.id AND a.submitted_at IS NULL) AS in_progress_subjects,(SELECT COUNT(*) FROM questions q JOIN exam_subjects qes ON qes.id=q.exam_subject_id JOIN entrance_exams qee ON qee.exam_subject_id=qes.id WHERE qes.exam_id=e.id AND qee.candidate_type='teacher') AS question_count FROM entrance_applications ea JOIN entrance_exams root_ee ON root_ee.id=ea.entrance_exam_id JOIN exam_subjects root_es ON root_es.id=root_ee.exam_subject_id JOIN exams e ON e.id=root_es.exam_id JOIN classes c ON c.id=ea.target_class_id JOIN entrance_exams ee ON ee.exam_subject_id IN (SELECT x.exam_subject_id FROM entrance_exams x JOIN exam_subjects xs ON xs.id=x.exam_subject_id WHERE xs.exam_id=e.id) JOIN exam_subjects es ON es.id=ee.exam_subject_id WHERE ea.user_id=? AND ea.status IN ('pending','admitted') AND e.is_published=1 GROUP BY ea.id,ea.status,ea.candidate_type,e.id,e.title,e.description,c.name HAVING published_subjects > 0");
    $appStmt->bind_param('iii',$candidateId,$candidateId,$candidateId); $appStmt->execute(); $candidateExams=$appStmt->get_result()->fetch_all(MYSQLI_ASSOC); $appStmt->close();
    $statusStmt=$db->prepare('SELECT status,candidate_type FROM entrance_applications WHERE user_id=?'); $statusStmt->bind_param('i',$candidateId); $statusStmt->execute(); $candidateApplication=$statusStmt->get_result()->fetch_assoc()?:null; $candidateStatus=$candidateApplication['status']??null; $candidateType=$candidateApplication['candidate_type']??'student'; $statusStmt->close();
    foreach ($candidateExams as $candidateExam) groupExamSyncStudentEntranceExam($db, (int)$candidateExam['exam_id']);
    if ($candidateStatus !== null) {
        if ($candidateStatus === 'rejected') {
            echo '<div class="alert alert-danger">Your entrance application was not admitted. You can still view any results already released below.</div>';
        } else {
            if ($candidateType === 'teacher') echo '<h5>Teacher Interview Exam</h5><p class="text-muted">Complete your interview exam in one timed sitting and review your score. This account is for the interview exam only and will not be enrolled in a student class.</p>';
            else echo '<h5>Entrance Examination</h5><p class="text-muted">Take all published subjects together in one timed sitting. Your account will join the class only after the admin admits you.</p>';
            if (!$candidateExams) echo '<div class="alert alert-info">'.($candidateType==='teacher'?'Your interview exam will appear here after the administrator publishes it with questions.':'Your entrance exam will appear here after the administrator publishes at least one subject section with questions.').'</div>';
            foreach ($candidateExams as $exam) {
                $examLabel = $candidateType === 'teacher' ? 'Interview Exam' : 'Entrance Exam';
                $completed=(int)$exam['completed_subjects']; $total=(int)$exam['subject_count']; $done=$completed >= $total; $label=$done?('View '.($candidateType==='teacher'?'Interview':'Entrance').' Results'):((int)$exam['in_progress_subjects']>0?('Continue '.$examLabel):('Start '.$examLabel));
                $url='take_entrance_exam.php?exam_id='.(int)$exam['exam_id'];
                $group = groupExamGetByExamId($db, (int)$exam['exam_id']);
                $hasRetakeOverride=false;
                if ($group) {
                    if (groupExamRetakeOverridesReady($db)) {
                        $retakeStmt=$db->prepare('SELECT id FROM exam_group_retake_overrides WHERE group_id=? AND student_id=? AND revoked_at IS NULL AND consumed_at IS NULL LIMIT 1');
                        $retakeGroupId=(int)$group['id']; $retakeStmt->bind_param('ii',$retakeGroupId,$candidateId); $retakeStmt->execute(); $hasRetakeOverride=(bool)$retakeStmt->get_result()->fetch_row(); $retakeStmt->close();
                    }
                    $legacyAttemptStmt=$db->prepare('SELECT COUNT(*) AS n FROM exam_attempts a JOIN exam_subjects es ON es.id=a.exam_subject_id WHERE a.student_id=? AND es.exam_id=? AND a.group_attempt_id IS NULL');
                    $examIdForLegacy=(int)$exam['exam_id']; $legacyAttemptStmt->bind_param('ii',$candidateId,$examIdForLegacy); $legacyAttemptStmt->execute(); $hasLegacyAttempts=(int)$legacyAttemptStmt->get_result()->fetch_assoc()['n']>0; $legacyAttemptStmt->close();
                    if ($hasLegacyAttempts && !$hasRetakeOverride) $group=null;
                }
                if ($group) {
                    $groupAttemptStmt=$db->prepare('SELECT id,status FROM exam_group_attempts WHERE group_id=? AND student_id=? ORDER BY id DESC LIMIT 1');
                    $groupId=(int)$group['id']; $groupAttemptStmt->bind_param('ii',$groupId,$candidateId); $groupAttemptStmt->execute(); $groupAttempt=$groupAttemptStmt->get_result()->fetch_assoc(); $groupAttemptStmt->close();
                    if ($groupAttempt && $groupAttempt['status'] !== 'in_progress' && !$hasRetakeOverride) { $url='group_exam_completion.php?group_attempt_id='.(int)$groupAttempt['id']; $label='View '.($candidateType==='teacher'?'Interview':'Entrance').' Results'; }
                    else { $url='take_group_exam.php?group_id='.$groupId; $label=$groupAttempt&&$groupAttempt['status']==='in_progress'?('Continue '.$examLabel):($hasRetakeOverride?('Retake '.$examLabel):('Start '.$examLabel)); }
                }
                $displayDuration = $group ? (int)$group['duration_minutes'] : (int)$exam['total_time_limit'];
                $schedStart = !empty($exam['availability_start']) ? $exam['availability_start'] : ($group['availability_start'] ?? null);
                $schedEnd = !empty($exam['availability_end']) ? $exam['availability_end'] : ($group['availability_end'] ?? null);
                if ($schedStart === '2000-01-01 00:00:00' && $schedEnd === '2099-12-31 23:59:59') { $schedStart = null; $schedEnd = null; }
                $schedState = examScheduleState($schedStart, $schedEnd);
                $scheduleHtml = '';
                $examToolsList = [];
                if ($group) {
                    if (!empty($group['show_calculator'])) $examToolsList[] = '<i class="fas fa-calculator text-primary me-1"></i>Calculator';
                    if (examToolsGetFourFigure($db, 'group', (int)$group['id'])) $examToolsList[] = '<i class="fas fa-table text-success me-1"></i>4-Figure Table';
                } else {
                    $examFlags = examToolsGetExamFlags($db, (int)$exam['exam_id']);
                    if (!empty($examFlags['show_calculator'])) $examToolsList[] = '<i class="fas fa-calculator text-primary me-1"></i>Calculator';
                    if (!empty($examFlags['show_four_figure_table'])) $examToolsList[] = '<i class="fas fa-table text-success me-1"></i>4-Figure Table';
                }
                $examToolsHtml = $examToolsList ? ' &middot; ' . implode(' &middot; ', $examToolsList) : '';
                if ($schedStart && $schedEnd) {
                    $badgeCls = $schedState === 'open' ? 'bg-success' : ($schedState === 'upcoming' ? 'bg-warning text-dark' : 'bg-secondary');
                    $scheduleHtml = '<p class="small text-muted mb-2"><i class="fas fa-clock me-1"></i>Duration: <strong>'.$displayDuration.' minutes</strong> &middot; <i class="fas fa-calendar-alt ms-1 me-1"></i>'.htmlspecialchars(formatExamSchedule($schedStart)).' &ndash; '.htmlspecialchars(formatExamSchedule($schedEnd)).' WAT <span class="badge '.$badgeCls.' ms-1">'.ucfirst($schedState).'</span>'.$examToolsHtml.'</p>';
                } else {
                    $scheduleHtml = '<p class="small text-muted mb-2"><i class="fas fa-clock me-1"></i>Duration: <strong>'.$displayDuration.' minutes</strong>'.$examToolsHtml.'</p>';
                }
                $examSummary = $candidateType==='teacher'
                    ? ($group ? 'Teacher interview exam · '.(int)$exam['subject_count'].' sections · one timed sitting' : 'Teacher interview exam · '.(int)$exam['question_count'].' questions')
                    : ($group ? (int)$exam['subject_count'].' subjects · one timed sitting' : 'Student entrance exam · '.(int)$exam['published_subjects'].' of '.(int)$exam['subject_count'].' subject sections available');
                echo '<div class="card mb-3"><div class="card-body"><h5 class="card-title">'.htmlspecialchars($exam['title']).'</h5><p class="mb-2">'.htmlspecialchars($examSummary).'</p>'.$scheduleHtml.($candidateType==='teacher'||$group?'':'<p class="small text-muted">'.(int)$exam['completed_subjects'].' of '.(int)$exam['subject_count'].' subject sections completed</p>').'<a class="btn btn-primary" href="'.htmlspecialchars($url).'">'.htmlspecialchars($label).'</a></div></div>';
            }
            if ($candidateStatus === 'admitted' && $candidateType === 'student') echo '<div class="alert alert-success">You have been admitted. Your class access is now active. <a href="../login.php?exam_access=1" class="alert-link">Open a regular published exam</a>.</div>';
        }
        echo '<a class="btn btn-outline-primary" href="dashboard.php?tab=results">View examination results</a>';
        return;
    }
    $student_groups = groupExamTablesReady($db) ? groupExamListForStudent($db, $candidateId) : [];
    if ($student_groups): ?>
        <div class="mb-4">
            <h5 class="mb-3"><i class="fas fa-layer-group me-2 text-primary"></i>Exams</h5>
            <div class="row g-3">
                <?php foreach ($student_groups as $grp):
                    $uiStatus = $grp['ui_status'];
                    $statusBadge = match ($uiStatus) {
                        'completed' => ['bg-success', ($grp['attempt_status'] === 'auto_submitted' ? 'Auto-submitted' : 'Completed')],
                        'in_progress' => ['bg-warning text-dark', 'In Progress'],
                        'available' => ['bg-primary', 'Open Now'],
                        'upcoming' => ['bg-info text-dark', 'Upcoming'],
                        'closed' => ['bg-secondary', 'Closed'],
                        'preparing' => ['bg-warning text-dark', 'Preparing Questions'],
                        default => ['bg-secondary', 'Paused'],
                    };
                    $subjectNames = array_map(static fn($it) => $it['subject_name'] . ' (' . (int)$it['question_count'] . 'Q)', $grp['items']);
                ?>
                <div class="col-md-6">
                    <div class="card h-100 shadow-sm <?php echo $uiStatus === 'completed' ? 'border-success' : ($uiStatus === 'in_progress' ? 'border-warning' : 'border-primary'); ?>">
                        <div class="card-body d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <h5 class="card-title mb-0 fw-bold"><?php echo htmlspecialchars($grp['title']); ?></h5>
                                <span class="badge <?php echo $statusBadge[0]; ?>"><?php echo htmlspecialchars($statusBadge[1]); ?></span>
                            </div>
                            <p class="small text-muted mb-2">
                                <i class="fas fa-users me-1"></i><?php echo htmlspecialchars($grp['class_name']); ?>
                                &middot; <i class="fas fa-clock ms-1 me-1"></i><?php echo (int)$grp['duration_minutes']; ?> minutes shared timer
                                <?php if (!empty($grp['show_calculator'])): ?>
                                    &middot; <i class="fas fa-calculator ms-1 me-1 text-primary" title="Scientific calculator enabled"></i>Calc
                                <?php endif; ?>
                                <?php if (!empty($grp['show_four_figure_table'])): ?>
                                    &middot; <i class="fas fa-table ms-1 me-1 text-success" title="Nigerian 4-Figure Table enabled"></i>4-Fig
                                <?php endif; ?>
                            </p>
                            <div class="mb-2">
                                <span class="small fw-semibold text-secondary d-block mb-1">
                                    <?php echo (int)$grp['subject_count']; ?> subjects &middot; <?php echo (int)$grp['total_questions']; ?> total questions:
                                </span>
                                <div class="d-flex flex-wrap gap-1">
                                    <?php foreach ($subjectNames as $sn): ?>
                                        <span class="badge bg-light text-dark border"><?php echo htmlspecialchars($sn); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <p class="small text-muted mb-3">
                                <i class="fas fa-calendar-alt me-1"></i><?php echo htmlspecialchars(formatExamSchedule($grp['availability_start']) . ' – ' . formatExamSchedule($grp['availability_end']) . ' WAT'); ?>
                            </p>
                            <?php if (!empty($grp['description'])): ?>
                                <p class="small mb-3"><?php echo htmlspecialchars($grp['description']); ?></p>
                            <?php endif; ?>
                            <div class="mt-auto">
                                <?php if ($uiStatus === 'completed'): ?>
                                    <div class="d-flex gap-2">
                                        <a href="group_exam_completion.php?group_attempt_id=<?php echo (int)$grp['group_attempt_id']; ?>" class="btn btn-success flex-grow-1">
                                            <i class="fas fa-poll me-1"></i>View Score &amp; PDF
                                        </a>
                                        <a href="group_exam_review.php?group_attempt_id=<?php echo (int)$grp['group_attempt_id']; ?>" class="btn btn-outline-primary">
                                            <i class="fas fa-list-check me-1"></i>Q&amp;A
                                        </a>
                                    </div>
                                <?php elseif ($uiStatus === 'in_progress'): ?>
                                    <a href="take_group_exam.php?group_id=<?php echo (int)$grp['id']; ?>" class="btn btn-warning w-100 fw-semibold">
                                        <i class="fas fa-play me-1"></i>Continue your Exam
                                    </a>
                                <?php elseif ($uiStatus === 'available'): ?>
                                    <a href="take_group_exam.php?group_id=<?php echo (int)$grp['id']; ?>" class="btn btn-primary w-100 fw-semibold">
                                        <i class="fas fa-play me-1"></i>Start your Exam
                                    </a>
                                <?php elseif ($uiStatus === 'upcoming'): ?>
                                    <button type="button" class="btn btn-outline-secondary w-100" disabled>
                                        <i class="fas fa-lock me-1"></i>Opens <?php echo htmlspecialchars(formatExamSchedule($grp['availability_start'])); ?> WAT
                                    </button>
                                <?php elseif ($uiStatus === 'preparing'): ?>
                                    <button type="button" class="btn btn-outline-warning text-dark w-100" disabled>
                                        <i class="fas fa-hourglass-half me-1"></i>Preparing questions (<?php echo htmlspecialchars(implode(', ', $grp['unready_subjects'])); ?>)
                                    </button>
                                <?php elseif ($uiStatus === 'paused'): ?>
                                    <button type="button" class="btn btn-outline-secondary w-100" disabled>
                                        <i class="fas fa-pause me-1"></i>Paused by administrator
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-outline-secondary w-100" disabled>
                                        <i class="fas fa-lock me-1"></i>Exam window closed
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
    <div class="alert alert-primary border-0 shadow-sm p-4">
        <h5 class="alert-heading"><i class="fas fa-lock me-2"></i>Individual subject exam</h5>
        <p class="mb-3">To start a single (non-grouped) subject exam, enter the subject code provided for that published subject.</p>
        <a class="btn btn-primary" href="../login.php?exam_access=1"><i class="fas fa-key me-2"></i>Enter Subject Code</a>
    </div>
    <?php
    return;
}

$message = '';
$available_exams = [];

try {
    $mysqli = getDBConnection();
    
    // Get current user ID and store in a variable to avoid pass by reference error
    $current_user_id = getUserId();
    
    // Get the student's class_id
    $stmt = $mysqli->prepare("SELECT class_id FROM users WHERE id = ?");
    $stmt->bind_param("i", $current_user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $student = $result->fetch_assoc();
    $student_class_id = $student['class_id'];
    
    $resit_schema_available = false;
    $table_check = $mysqli->query("SHOW TABLES LIKE 'resit_requests'");
    $column_check = $mysqli->query("SHOW COLUMNS FROM exam_subjects LIKE 'resit_request_id'");
    $resit_schema_available = $table_check && $table_check->num_rows > 0 && $column_check && $column_check->num_rows > 0;
    $resit_venue_select = $resit_schema_available
        ? "(SELECT rr.venue FROM resit_requests rr WHERE rr.resit_exam_subject_id=es.id AND rr.student_id=" . (int)$current_user_id . " AND rr.status='approved' ORDER BY rr.requested_at DESC LIMIT 1) AS resit_venue"
        : 'NULL AS resit_venue';
    $student_subject_filter = $public_exam_access ? ($resit_schema_available ? "
               AND (
                   (es.resit_request_id IS NULL AND NOT EXISTS (SELECT 1 FROM resit_requests group_check WHERE group_check.resit_exam_subject_id=es.id OR group_check.legacy_resit_exam_subject_id=es.id) AND s.subject_code = ?)
                   OR (
                       EXISTS (
                           SELECT 1 FROM resit_requests rr
                           WHERE rr.resit_exam_subject_id = es.id
                             AND rr.student_id = ?
                             AND rr.status = 'approved'
                       )
                   )
               )" : "AND s.subject_code = ?") : ($resit_schema_available ? "
               AND (es.resit_request_id IS NULL AND NOT EXISTS (SELECT 1 FROM resit_requests group_check WHERE group_check.resit_exam_subject_id=es.id OR group_check.legacy_resit_exam_subject_id=es.id) OR EXISTS (
                   SELECT 1 FROM resit_requests rr
                   WHERE rr.resit_exam_subject_id=es.id AND rr.student_id = ? AND rr.status = 'approved'
               ))" : "");
    $exam_visibility_filter = $resit_schema_available ? "
               AND (
                   (e.is_published = 1 AND es.is_published = 1)
                   OR (
                       EXISTS (
                           SELECT 1 FROM resit_requests group_check WHERE group_check.resit_exam_subject_id=es.id
                       )
                       AND EXISTS (
                           SELECT 1 FROM questions rq
                           WHERE rq.exam_subject_id = es.id
                       )
                   )
               )" : "
               AND e.is_published = 1
               AND es.is_published = 1";

    // NEW ROBUST QUERY: Get exams with their latest attempt status and retake permission comparison
    $query = "SELECT 
                es.id as exam_subject_id, es.time_limit, 
                e.title, e.description, e.published_at, es.availability_start, es.availability_end,
                {$resit_venue_select},
                c.name as class_name, s.name as subject_name,
                (SELECT id FROM exam_attempts 
                 WHERE student_id = ? AND exam_subject_id = es.id AND submitted_at IS NOT NULL 
                 ORDER BY submitted_at DESC LIMIT 1) as submitted_attempt_id,
                (SELECT submitted_at FROM exam_attempts 
                 WHERE student_id = ? AND exam_subject_id = es.id AND submitted_at IS NOT NULL 
                 ORDER BY submitted_at DESC LIMIT 1) as last_submitted_at,
                (SELECT id FROM exam_attempts 
                 WHERE student_id = ? AND exam_subject_id = es.id AND submitted_at IS NULL 
                 ORDER BY started_at DESC LIMIT 1) as in_progress_attempt_id,
                 (SELECT republished_at FROM exam_republish_log
                  WHERE student_id = ? AND exam_subject_id = es.id AND revoked_at IS NULL
                  ORDER BY republished_at DESC LIMIT 1) as last_retake_at
              FROM exam_subjects es
              JOIN exams e ON es.exam_id = e.id
              JOIN classes c ON es.class_id = c.id
              JOIN subjects s ON es.subject_id = s.id
               WHERE 1 = 1" . $exam_visibility_filter . "
               AND es.class_id = ?
               " . $student_subject_filter . "
               AND NOT EXISTS (SELECT 1 FROM entrance_exams entrance_filter WHERE entrance_filter.exam_subject_id=es.id)
               AND NOT EXISTS (SELECT 1 FROM exam_group_items group_filter WHERE group_filter.exam_subject_id=es.id)
               ORDER BY e.published_at DESC";

    $stmt = $mysqli->prepare($query);
    if ($public_exam_access && $resit_schema_available) {
        $stmt->bind_param("iiiiisi", $current_user_id, $current_user_id, $current_user_id, $current_user_id, $student_class_id, $_SESSION['subject_code'], $current_user_id);
    } elseif ($public_exam_access) {
        $stmt->bind_param("iiiiis", $current_user_id, $current_user_id, $current_user_id, $current_user_id, $student_class_id, $_SESSION['subject_code']);
    } elseif ($resit_schema_available) {
        $stmt->bind_param("iiiiii", $current_user_id, $current_user_id, $current_user_id, $current_user_id, $student_class_id, $current_user_id);
    } else {
        $stmt->bind_param("iiiii", $current_user_id, $current_user_id, $current_user_id, $current_user_id, $student_class_id);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $schedule_now = examScheduleNow();
    
    while ($row = $result->fetch_assoc()) {
        $has_submitted = !empty($row['submitted_attempt_id']);
        $has_retake_permission = false;
        
        // Retake permission is only valid if it was granted AFTER the last submission
        if (!empty($row['last_retake_at'])) {
            if (!$has_submitted || strtotime($row['last_retake_at']) > strtotime($row['last_submitted_at'])) {
                $has_retake_permission = true;
            }
        }
        
        // Determine status
        $row['schedule_state'] = examScheduleState($row['availability_start'], $row['availability_end'], $schedule_now);
        $has_active_attempt = !empty($row['in_progress_attempt_id']);
        if ($has_submitted && !$has_retake_permission) {
            $row['status'] = 'completed';
            $row['attempt_id'] = $row['submitted_attempt_id'];
        } elseif ($row['schedule_state'] === 'upcoming') {
            $row['status'] = 'upcoming';
        } elseif ($row['schedule_state'] === 'closed') {
            $row['status'] = $has_active_attempt ? 'closed_in_progress' : 'closed';
        } elseif ($has_active_attempt) {
            $row['status'] = 'in_progress';
        } else {
            $row['status'] = 'available';
        }
        $available_exams[] = $row;
    }
} catch (Exception $e) {
    $message = 'Error loading exams: ' . $e->getMessage();
}
?>

<h5>Available Exams</h5>

<?php if ($message): ?>
    <div class="alert alert-info"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>

<?php if (count($available_exams) > 0): ?>
    <div class="row">
        <?php foreach ($available_exams as $exam): ?>
            <div class="col-md-6 mb-4">
                <div class="card <?php echo $exam['status'] === 'completed' ? 'bg-light' : ''; ?>">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h5 class="card-title mb-0"><?php echo htmlspecialchars($exam['title']); ?></h5>
                            <?php if ($exam['status'] === 'completed'): ?>
                                <span class="badge bg-success">Completed</span>
                            <?php elseif ($exam['status'] === 'in_progress'): ?>
                                <span class="badge bg-warning text-dark">In Progress</span>
                            <?php elseif ($exam['status'] === 'upcoming'): ?>
                                <span class="badge bg-info text-dark">Upcoming</span>
                            <?php elseif ($exam['status'] === 'closed'): ?>
                                <span class="badge bg-secondary">Closed</span>
                            <?php elseif ($exam['status'] === 'closed_in_progress'): ?>
                                <span class="badge bg-danger">Time Window Ended</span>
                            <?php else: ?>
                                <span class="badge bg-primary">Available</span>
                            <?php endif; ?>
                        </div>
                        
                        <p class="card-text mb-1"><?php echo htmlspecialchars($exam['class_name']); ?> - <?php echo htmlspecialchars($exam['subject_name']); ?></p>
                        
                        <p class="card-text mb-1">
                            <small class="text-muted">
                                <i class="fas fa-clock me-1"></i> <?php echo $exam['time_limit']; ?> minutes
                            </small>
                        </p>
                        <?php if (!empty($exam['availability_start']) && !empty($exam['availability_end'])): ?>
                            <p class="card-text mb-1"><small class="text-muted"><i class="fas fa-calendar-alt me-1"></i><?php echo htmlspecialchars(formatExamSchedule($exam['availability_start']) . ' – ' . formatExamSchedule($exam['availability_end']) . ' WAT'); ?></small></p>
                        <?php endif; ?>
                        <?php if (!empty($exam['resit_venue'])): ?>
                            <p class="card-text mb-1"><small class="text-muted"><i class="fas fa-map-marker-alt me-1"></i>Resit venue: <?php echo htmlspecialchars($exam['resit_venue']); ?></small></p>
                        <?php endif; ?>
                        
                        <div class="mt-3">
                            <?php if ($exam['status'] === 'completed'): ?>
                                <a href="exam_completion.php?attempt_id=<?php echo $exam['attempt_id']; ?>" 
                                   class="btn btn-outline-success w-100">
                                    <i class="fas fa-poll me-1"></i> View Result
                                </a>
                            <?php elseif ($exam['status'] === 'in_progress'): ?>
                                <a href="take_exam.php?exam_subject_id=<?php echo $exam['exam_subject_id']; ?>" 
                                   class="btn btn-warning w-100">
                                    <i class="fas fa-play me-1"></i> Continue Exam
                                </a>
                            <?php elseif ($exam['status'] === 'upcoming'): ?>
                                <button type="button" class="btn btn-outline-secondary w-100" disabled>
                                    <i class="fas fa-lock me-1"></i> Opens <?php echo htmlspecialchars(formatExamSchedule($exam['availability_start'])); ?> WAT
                                </button>
                            <?php elseif ($exam['status'] === 'closed'): ?>
                                <button type="button" class="btn btn-outline-secondary w-100" disabled>
                                    <i class="fas fa-lock me-1"></i> Exam window closed
                                </button>
                            <?php elseif ($exam['status'] === 'closed_in_progress'): ?>
                                <a href="take_exam.php?exam_subject_id=<?php echo $exam['exam_subject_id']; ?>" class="btn btn-danger w-100">
                                    <i class="fas fa-stop me-1"></i> Finalize Exam
                                </a>
                            <?php else: ?>
                                <a href="take_exam.php?exam_subject_id=<?php echo $exam['exam_subject_id']; ?>" 
                                   class="btn btn-primary w-100">
                                    <i class="fas fa-play me-1"></i> Start Exam
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="alert alert-info">
        <p>You don't have any available exams at the moment.</p>
        <p>Please contact your administrator or teacher for access to exams.</p>
    </div>
<?php endif; ?>
