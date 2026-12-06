<?php
require_once '../config/database.php';
require_once '../config/session.php';

requireLogin();
if (getUserRole() !== 'admin') {
    header('Location: ../login.php');
    exit();
}

$mysqli = getDBConnection();
$message = isset($_GET['message']) ? $_GET['message'] : '';
$message_type = 'info';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        $message = 'Invalid session token. Please refresh and try again.';
        $message_type = 'danger';
    } else {
        $request_id = (int)($_POST['request_id'] ?? 0);
        $decision = $_POST['decision'] ?? '';
        $admin_note = trim($_POST['admin_note'] ?? '');
        $resit_date = trim($_POST['resit_date'] ?? '');
        $resit_start_time = trim($_POST['resit_start_time'] ?? '');
        $resit_end_time = trim($_POST['resit_end_time'] ?? '');
        $resit_duration_minutes = filter_var($_POST['resit_duration_minutes'] ?? null, FILTER_VALIDATE_INT);
        $venue = trim($_POST['venue'] ?? '');
        $penalty_percentage = filter_var($_POST['penalty_percentage'] ?? null, FILTER_VALIDATE_FLOAT);

        try {
            $mysqli->begin_transaction();
            $stmt = $mysqli->prepare("SELECT rr.*, e.title AS exam_title, s.name AS subject_name,
                                             c.name AS class_name, u.full_name AS student_name
                                      FROM resit_requests rr
                                      JOIN exams e ON e.id = rr.exam_id
                                      JOIN exam_subjects es ON es.id = rr.exam_subject_id
                                      JOIN subjects s ON s.id = es.subject_id
                                      JOIN classes c ON c.id = es.class_id
                                      JOIN users u ON u.id = rr.student_id
                                      WHERE rr.id = ?
                                      FOR UPDATE");
            $stmt->bind_param('i', $request_id);
            $stmt->execute();
            $request = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$request) {
                throw new Exception('This request does not exist.');
            }

            if ($decision === 'approve') {
                if ($penalty_percentage === false || $penalty_percentage < 0 || $penalty_percentage > 100) {
                    throw new Exception('Penalty percentage must be between 0 and 100.');
                }
                if ($resit_date === '' || $resit_start_time === '' || $resit_end_time === '' || $venue === '') {
                    throw new Exception('Date, start time, end time, and venue are required for approval.');
                }
                if ($resit_duration_minutes === false || $resit_duration_minutes < 1 || $resit_duration_minutes > 600) {
                    throw new Exception('Resit duration must be between 1 and 600 minutes.');
                }
                if ($resit_end_time <= $resit_start_time) {
                    throw new Exception('The resit end time must be after the start time.');
                }

                $stmt = $mysqli->prepare("SELECT es.subject_id, es.class_id, es.time_limit, e.description,
                                                  COALESCE(NULLIF(e.academic_session, ''), source_session.name) AS academic_session,
                                                  COALESCE(source_link.result_session_id, es.result_session_id, e.result_session_id) AS result_session_id,
                                                  COALESCE(source_link.result_term, es.result_term, e.result_term) AS result_term,
                                                  COALESCE(source_link.result_component_type, es.result_component_type, e.result_component_type) AS result_component_type,
                                                  COALESCE(source_link.result_component_number, es.result_component_number, e.result_component_number) AS result_component_number
                                          FROM exam_subjects es
                                          JOIN exams e ON e.id = es.exam_id
                                          LEFT JOIN exam_class_result_links source_link ON source_link.exam_id=e.id AND source_link.class_id=es.class_id
                                          LEFT JOIN academic_sessions source_session ON source_session.id=COALESCE(source_link.result_session_id,es.result_session_id,e.result_session_id)
                                          WHERE es.id = ? FOR UPDATE");
                $stmt->bind_param('i', $request['exam_subject_id']);
                $stmt->execute();
                $source = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$source) {
                    throw new Exception('The original exam subject could not be found.');
                }

                $admin_id = (int)getUserId();
                // One shared resit paper is created per original exam subject. Every
                // approved student in this class/subject uses this question set.
                $groupStmt = $mysqli->prepare("SELECT rr.resit_exam_id, rr.resit_exam_subject_id
                    FROM resit_requests rr
                    WHERE rr.exam_subject_id=? AND rr.status='approved'
                      AND rr.resit_exam_id IS NOT NULL AND rr.resit_exam_subject_id IS NOT NULL
                    ORDER BY rr.id ASC LIMIT 1 FOR UPDATE");
                $groupStmt->bind_param('i', $request['exam_subject_id']);
                $groupStmt->execute();
                $group = $groupStmt->get_result()->fetch_assoc();
                $groupStmt->close();

                $resit_exam_id = (int)($group['resit_exam_id'] ?? 0);
                $resit_exam_subject_id = (int)($group['resit_exam_subject_id'] ?? 0);
                if ($resit_exam_id <= 0 || $resit_exam_subject_id <= 0) {
                    $resit_title = 'Resit Group - ' . $request['subject_name'] . ' - ' . $request['class_name'];
                    $resit_description = 'Shared resit group for ' . $request['exam_title'] . ' / ' . $request['subject_name'] . ' (' . $request['class_name'] . ')';
                    $stmt = $mysqli->prepare("INSERT INTO exams (title, academic_session, result_session_id, result_term, result_component_type, result_component_number, description, is_published, created_by)
                                              VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)");
                    $stmt->bind_param('ssiisisi', $resit_title, $source['academic_session'], $source['result_session_id'], $source['result_term'], $source['result_component_type'], $source['result_component_number'], $resit_description, $admin_id);
                    $stmt->execute();
                    $resit_exam_id = $mysqli->insert_id;
                    $stmt->close();

                    $stmt = $mysqli->prepare("INSERT INTO exam_subjects (exam_id, subject_id, class_id, resit_request_id, time_limit, result_session_id, result_term, result_component_type, result_component_number, is_published)
                                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)");
                    $stmt->bind_param('iiiiiiisi', $resit_exam_id, $source['subject_id'], $source['class_id'], $request_id, $resit_duration_minutes, $source['result_session_id'], $source['result_term'], $source['result_component_type'], $source['result_component_number']);
                    $stmt->execute();
                    $resit_exam_subject_id = $mysqli->insert_id;
                    $stmt->close();
                }

                // Preserve older individual papers for their historical scores,
                // while routing the request to the shared group for future attempts.
                $stmt = $mysqli->prepare("UPDATE resit_requests
                    SET legacy_resit_exam_subject_id = CASE
                            WHEN resit_exam_subject_id IS NOT NULL AND resit_exam_subject_id <> ?
                            THEN COALESCE(legacy_resit_exam_subject_id, resit_exam_subject_id)
                            ELSE legacy_resit_exam_subject_id END
                    WHERE id=?");
                $stmt->bind_param('ii', $resit_exam_subject_id, $request_id);
                $stmt->execute();
                $stmt->close();
                $stmt = $mysqli->prepare("UPDATE resit_requests
                    SET legacy_resit_exam_subject_id = CASE
                            WHEN resit_exam_subject_id IS NOT NULL AND resit_exam_subject_id <> ?
                            THEN COALESCE(legacy_resit_exam_subject_id, resit_exam_subject_id)
                            ELSE legacy_resit_exam_subject_id END,
                        resit_exam_id=?, resit_exam_subject_id=?
                    WHERE exam_subject_id=? AND id<>? AND resit_exam_subject_id IS NOT NULL");
                $stmt->bind_param('iiiii', $resit_exam_subject_id, $resit_exam_id, $resit_exam_subject_id, $request['exam_subject_id'], $request_id);
                $stmt->execute();
                $stmt->close();

                // Approval publishes the scheduled group for shared teacher setup.
                $stmt = $mysqli->prepare("UPDATE exams SET is_published=1, published_at=COALESCE(published_at,NOW()) WHERE id=?");
                $stmt->bind_param('i', $resit_exam_id);
                $stmt->execute();
                $stmt->close();
                $availability_start = $resit_date . ' ' . $resit_start_time . ':00';
                $availability_end = $resit_date . ' ' . $resit_end_time . ':00';
                $stmt = $mysqli->prepare("UPDATE exam_subjects SET time_limit=?, availability_start=?, availability_end=?, is_published=1, published_at=COALESCE(published_at,NOW()) WHERE id=?");
                $stmt->bind_param('issi', $resit_duration_minutes, $availability_start, $availability_end, $resit_exam_subject_id);
                $stmt->execute();
                $stmt->close();
                $resit_title = 'Resit Group - ' . $request['subject_name'] . ' - ' . $request['class_name'];
                $resit_description = 'Shared resit group for ' . $request['exam_title'] . ' / ' . $request['subject_name'] . ' (' . $request['class_name'] . ')';
                $stmt = $mysqli->prepare("UPDATE exams
                    SET title=?, description=?, academic_session=?, result_session_id=?, result_term=?,
                        result_component_type=?, result_component_number=?
                    WHERE id=?");
                $stmt->bind_param('sssiisii', $resit_title, $resit_description, $source['academic_session'], $source['result_session_id'], $source['result_term'], $source['result_component_type'], $source['result_component_number'], $resit_exam_id);
                $stmt->execute();
                $stmt->close();
                $stmt = $mysqli->prepare("UPDATE exam_subjects
                    SET result_session_id=?, result_term=?, result_component_type=?, result_component_number=?
                    WHERE id=?");
                $stmt->bind_param('iisii', $source['result_session_id'], $source['result_term'], $source['result_component_type'], $source['result_component_number'], $resit_exam_subject_id);
                $stmt->execute();
                $stmt->close();

                $stmt = $mysqli->prepare("UPDATE resit_requests
                                          SET status = 'approved', admin_note = ?, resit_date = ?,
                                              resit_start_time = ?, resit_end_time = ?, venue = ?,
                                              penalty_percentage = ?,
                                              approved_by = ?, reviewed_at = NOW(),
                                              resit_exam_id = ?, resit_exam_subject_id = ?
                                          WHERE id = ?");
                $stmt->bind_param('sssssdiiii', $admin_note, $resit_date, $resit_start_time, $resit_end_time, $venue, $penalty_percentage, $admin_id, $resit_exam_id, $resit_exam_subject_id, $request_id);
                $stmt->execute();
                $stmt->close();
                // One schedule applies to every student approved for this group.
                $stmt = $mysqli->prepare("UPDATE resit_requests SET resit_date=?, resit_start_time=?, resit_end_time=?, venue=?
                    WHERE resit_exam_subject_id=? AND status='approved'");
                $stmt->bind_param('ssssi', $resit_date, $resit_start_time, $resit_end_time, $venue, $resit_exam_subject_id);
                $stmt->execute();
                $stmt->close();
                $mysqli->commit();
                $message = 'Resit group approved and published for the assigned teacher to prepare one shared question set.';
                $message_type = 'success';
            } elseif ($decision === 'reject') {
                $groupSubjectId = (int)($request['resit_exam_subject_id'] ?? 0);
                $stmt = $mysqli->prepare("UPDATE resit_requests SET status = 'rejected', admin_note = ?, approved_by = ?, reviewed_at = NOW() WHERE id = ?");
                $admin_id = (int)getUserId();
                $stmt->bind_param('sii', $admin_note, $admin_id, $request_id);
                $stmt->execute();
                $stmt->close();
                if ($groupSubjectId > 0) {
                    $activeStmt = $mysqli->prepare("SELECT COUNT(*) AS active_count FROM resit_requests WHERE resit_exam_subject_id=? AND status='approved'");
                    $activeStmt->bind_param('i', $groupSubjectId);
                    $activeStmt->execute();
                    $activeGroup = $activeStmt->get_result()->fetch_assoc();
                    $activeStmt->close();
                    if ((int)($activeGroup['active_count'] ?? 0) === 0) {
                        $unpublishStmt = $mysqli->prepare("UPDATE exam_subjects SET is_published=0 WHERE id=?");
                        $unpublishStmt->bind_param('i', $groupSubjectId);
                        $unpublishStmt->execute();
                        $unpublishStmt->close();
                        $unpublishStmt = $mysqli->prepare("UPDATE exams e JOIN exam_subjects es ON es.exam_id=e.id SET e.is_published=0 WHERE es.id=?");
                        $unpublishStmt->bind_param('i', $groupSubjectId);
                        $unpublishStmt->execute();
                        $unpublishStmt->close();
                    }
                }
                $mysqli->commit();
                $message = 'Resit rejection saved.';
                $message_type = 'success';
            } else {
                throw new Exception('Invalid decision.');
            }
        } catch (Exception $e) {
            $mysqli->rollback();
            $message = 'Unable to process request: ' . $e->getMessage();
            $message_type = 'danger';
        }
    }
}

$requests = [];
try {
    $stmt = $mysqli->prepare("SELECT rr.*, e.title AS exam_title, s.name AS subject_name,
                                     c.name AS class_name, u.full_name AS student_name,
                                     t.full_name AS teacher_name,
                                     res.is_published AS resit_subject_published, res.time_limit AS resit_duration_minutes,
                                     (SELECT COUNT(*) FROM questions rq
                                      WHERE rq.exam_subject_id = rr.resit_exam_subject_id) AS resit_question_count
                              FROM resit_requests rr
                              JOIN exams e ON e.id = rr.exam_id
                              JOIN exam_subjects es ON es.id = rr.exam_subject_id
                              JOIN subjects s ON s.id = es.subject_id
                              JOIN classes c ON c.id = es.class_id
                              JOIN users u ON u.id = rr.student_id
                              JOIN users t ON t.id = rr.requested_by
                              LEFT JOIN exam_subjects res ON res.id = rr.resit_exam_subject_id
                              ORDER BY FIELD(rr.status, 'pending', 'approved', 'rejected'), rr.requested_at DESC");
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $requests[] = $row;
    }
    $stmt->close();
} catch (Exception $e) {
    $database_name = 'unknown';
    if ($mysqli instanceof mysqli) {
        $database_result = $mysqli->query('SELECT DATABASE()');
        if ($database_result) {
            $database_name = (string)$database_result->fetch_row()[0];
        }
    }
    error_log('Resit requests query failed for database ' . $database_name . ': ' . $e->getMessage());
    $message = 'Resit requests could not be loaded from database ' . $database_name . ': ' . $e->getMessage();
    $message_type = 'danger';
}
$approved_request_count = 0;
foreach ($requests as $request) {
    if ($request['status'] === 'approved') {
        $approved_request_count++;
    }
}
?>

<?php include '../includes/header.php'; ?>

<style>
    .resit-print-meta,
    .print-only,
    .print-only-row {
        display: none;
    }

    @media print {
        @page {
            size: A4 landscape;
            margin: 12mm;
        }

        body {
            background: #fff !important;
            color: #111 !important;
            font-size: 10pt;
        }

        body > nav,
        body > footer,
        .no-print,
        .admin-shared-sidebar {
            display: none !important;
        }

        .admin-shared-layout {
            display: block !important;
            min-height: 0 !important;
            padding: 0 !important;
            background: #fff !important;
        }

        .admin-shared-content {
            width: 100% !important;
            margin: 0 !important;
        }

        .container {
            width: 100% !important;
            max-width: none !important;
            margin: 0 !important;
            padding: 0 !important;
        }

        .dashboard-header {
            margin: 0 0 8mm !important;
            padding: 0 0 4mm !important;
            background: #fff !important;
            border-bottom: 2px solid #26364a;
            color: #111 !important;
        }

        .dashboard-header .dashboard-title,
        .dashboard-header p {
            color: #111 !important;
        }

        .dashboard-header .dashboard-title {
            font-size: 22pt;
        }

        .resit-print-meta,
        .print-only {
            display: block !important;
        }

        .resit-requests-table tr.print-excluded-row {
            display: none !important;
        }

        .resit-requests-table tr.print-only-row {
            display: table-row !important;
        }

        .resit-print-meta {
            margin-top: 2mm;
            font-size: 9pt;
        }

        .card {
            border: 0 !important;
            box-shadow: none !important;
        }

        .card-body {
            padding: 0 !important;
        }

        .alert,
        .resit-edit-form,
        button,
        a.btn {
            display: none !important;
        }

        .table-responsive {
            overflow: visible !important;
        }

        .table {
            width: 100% !important;
            table-layout: fixed;
            border-collapse: collapse !important;
            font-size: 9pt;
        }

        .table th,
        .table td {
            padding: 6px !important;
            border: 1px solid #444 !important;
            background: #fff !important;
            color: #111 !important;
            overflow-wrap: anywhere;
            vertical-align: top;
        }

        .table th:nth-child(1) { width: 16%; }
        .table th:nth-child(2) { width: 17%; }
        .table th:nth-child(3) { width: 24%; }
        .table th:nth-child(4) { width: 16%; }
        .table th:nth-child(5) { width: 8%; }
        .table th:nth-child(6) { width: 19%; }

        .table tr {
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .badge {
            border: 1px solid #777 !important;
            background: #fff !important;
            color: #111 !important;
        }
    }
</style>

<div class="dashboard-header">
    <div class="container">
        <div class="row align-items-center">
            <div class="col-md-8">
                <div class="print-only small fw-bold mb-1"><?php echo htmlspecialchars(getSchoolName()); ?></div>
                <h1 class="dashboard-title"><i class="fas fa-clipboard-check me-2"></i> Resit Requests</h1>
                <p class="mb-0">Review teacher requests and schedule shared resit groups for each class subject</p>
            </div>
            <div class="col-md-4 text-md-end no-print">
                <button type="button" class="btn btn-light btn-sm me-2" onclick="window.print()"><i class="fas fa-print me-1"></i> Print requests</button>
                <a href="dashboard.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i> Admin Dashboard</a>
            </div>
        </div>
        <div class="resit-print-meta">Printed <?php echo htmlspecialchars(date('F j, Y g:i A')); ?> · <?php echo $approved_request_count; ?> approved resit request<?php echo $approved_request_count === 1 ? '' : 's'; ?></div>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-body">
        <?php if ($message): ?><div class="alert alert-<?php echo $message_type; ?>"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
        <div class="alert alert-info">
            Approval publishes one resit group for the class and subject. The assigned teacher prepares one shared question set; only approved students can take it during the scheduled window.
        </div>
        <div class="table-responsive">
            <table class="table table-bordered align-middle resit-requests-table">
                <thead class="table-light">
                    <tr><th>Student</th><th>Exam / Subject</th><th>Reason</th><th>Teacher</th><th>Status</th><th><span class="no-print">Schedule / Action</span><span class="print-only">Schedule</span></th></tr>
                </thead>
                <tbody>
                <?php if ($requests): ?>
                    <?php foreach ($requests as $request): ?>
                        <tr class="<?php echo $request['status'] === 'approved' ? 'print-approved-row' : 'print-excluded-row'; ?>">
                            <td><strong><?php echo htmlspecialchars($request['student_name']); ?></strong><div class="small text-muted"><?php echo htmlspecialchars($request['class_name']); ?></div></td>
                            <td><?php echo htmlspecialchars($request['exam_title']); ?><div class="small text-muted"><?php echo htmlspecialchars($request['subject_name']); ?></div></td>
                            <td><?php echo nl2br(htmlspecialchars(trim((string)($request['reason'] ?? '')) ?: 'No reason provided')); ?></td>
                            <td><?php echo htmlspecialchars($request['teacher_name']); ?><div class="small text-muted"><?php echo htmlspecialchars($request['requested_at']); ?></div></td>
                            <td><span class="badge bg-<?php echo $request['status'] === 'pending' ? 'warning text-dark' : ($request['status'] === 'approved' ? 'success' : 'danger'); ?>"><?php echo ucfirst($request['status']); ?></span></td>
                            <td>
                                <?php if ($request['status'] === 'pending'): ?><span class="print-only">Not scheduled</span><?php endif; ?>
                                <?php if ($request['status'] !== 'pending'): ?>
                                    <div class="mb-2">
                                        <div><?php echo $request['resit_date'] ? htmlspecialchars(date('M j, Y', strtotime($request['resit_date']))) : 'No schedule'; ?></div>
                                        <?php if ($request['status'] === 'approved'): ?><div class="small">Duration: <?php echo (int)($request['resit_duration_minutes'] ?: 30); ?> minutes · Penalty: <?php echo number_format((float)$request['penalty_percentage'], 2); ?>%</div><?php endif; ?>
                                        <div class="small text-muted"><?php echo $request['resit_start_time'] ? htmlspecialchars(date('g:i A', strtotime($request['resit_start_time'])) . ' - ' . date('g:i A', strtotime($request['resit_end_time'])) . ' · ' . $request['venue']) : ''; ?></div>
                                    </div>
                                    <button type="button" class="btn btn-outline-primary btn-sm mb-2 no-print" onclick="document.getElementById('resit-edit-<?php echo (int)$request['id']; ?>').style.display=''; this.style.display='none';"><i class="fas fa-edit me-1"></i> Edit</button>
                                <?php endif; ?>
                                <?php if ($request['status'] === 'pending' || $request['status'] === 'approved' || $request['status'] === 'rejected'): ?>
                                    <form method="POST" id="resit-edit-<?php echo (int)$request['id']; ?>" class="row g-2 resit-edit-form no-print" style="<?php echo $request['status'] === 'pending' ? '' : 'display:none;'; ?>">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                        <input type="hidden" name="request_id" value="<?php echo (int)$request['id']; ?>">
                                        <div class="col-md-6"><input type="date" name="resit_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($request['resit_date'] ?? ''); ?>"></div>
                                        <div class="col-md-3"><input type="time" name="resit_start_time" class="form-control form-control-sm" value="<?php echo htmlspecialchars($request['resit_start_time'] ?? ''); ?>"></div>
                                        <div class="col-md-3"><input type="time" name="resit_end_time" class="form-control form-control-sm" value="<?php echo htmlspecialchars($request['resit_end_time'] ?? ''); ?>"></div>
                                        <div class="col-md-4"><label class="form-label small mb-1">Duration (minutes)</label><input type="number" name="resit_duration_minutes" class="form-control form-control-sm" min="1" max="600" value="<?php echo (int)($request['resit_duration_minutes'] ?: 30); ?>" required></div>
                                        <div class="col-md-7"><input type="text" name="venue" class="form-control form-control-sm" placeholder="Venue" value="<?php echo htmlspecialchars($request['venue'] ?? ''); ?>"></div>
                                        <div class="col-md-5"><input type="text" name="admin_note" class="form-control form-control-sm" placeholder="Note (optional)" value="<?php echo htmlspecialchars($request['admin_note'] ?? ''); ?>"></div>
                                        <div class="col-md-5"><label class="form-label small mb-1">Penalty (%)</label><input type="number" name="penalty_percentage" class="form-control form-control-sm" min="0" max="100" step="0.01" value="<?php echo htmlspecialchars((string)($request['penalty_percentage'] ?? '0')); ?>" required></div>
                                        <div class="col-12 d-flex gap-2"><button name="decision" value="approve" class="btn btn-success btn-sm"><i class="fas fa-check me-1"></i> <?php echo $request['status'] === 'approved' ? 'Save Approval' : 'Approve & Schedule'; ?></button><button name="decision" value="reject" class="btn btn-outline-danger btn-sm"><i class="fas fa-times me-1"></i> <?php echo $request['status'] === 'rejected' ? 'Save Rejection' : 'Reject'; ?></button></div>
                                    </form>
                                    <?php if ($request['status'] === 'approved' && (int)$request['resit_question_count'] === 0): ?><div class="small text-warning mt-1">Awaiting teacher question setup</div><?php elseif ($request['status'] === 'approved' && !$request['resit_subject_published']): ?><div class="small text-success mt-1">Questions ready - available to the approved student</div><?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr class="print-excluded-row"><td colspan="6" class="text-center text-muted py-5">No resit requests found.</td></tr>
                <?php endif; ?>
                <?php if ($approved_request_count === 0): ?>
                    <tr class="print-only-row"><td colspan="6" class="text-center text-muted py-5">No approved resit requests to print.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
