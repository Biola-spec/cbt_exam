<?php
require_once '../config/database.php';
require_once '../config/session.php';

$message = '';
$teachers = [];
$staff_members = [];
$classes = [];
$subjects = [];
$class_subjects = [];
$allocations = [];
$editing_allocation = null;

try {
    $mysqli = getDBConnection();
    
    // Handle AJAX request for subjects based on class
    if (isset($_GET['action']) && $_GET['action'] == 'get_subjects' && isset($_GET['class_id'])) {
        header('Content-Type: application/json');
        $class_id = (int)$_GET['class_id'];
        $subjects = [];
        
        if ($class_id > 0) {
            $stmt = $mysqli->prepare("SELECT s.id, s.name, s.description, s.created_at 
                                     FROM subjects s
                                     JOIN subject_class_link scl ON s.id = scl.subject_id
                                     WHERE scl.class_id = ?
                                     ORDER BY s.name");
            $stmt->bind_param("i", $class_id);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $subjects[] = $row;
            }
            $stmt->close();
        }
        
        echo json_encode($subjects);
        exit();
    }
    
    // Check if we're editing an allocation
    if (isset($_GET['action']) && $_GET['action'] == 'edit' && isset($_GET['id'])) {
        $edit_id = (int)$_GET['id'];
        $stmt = $mysqli->prepare("SELECT id, teacher_id, class_id, subject_id FROM teacher_allocations WHERE id = ?");
        $stmt->bind_param("i", $edit_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $editing_allocation = $result->fetch_assoc();
        $stmt->close();
    }
    
    // Handle form submission for adding allocation
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'add') {
        $teacher_id = (int)$_POST['teacher_id'];
        $pairs = [];
        $invalid_row = false;
        if (isset($_POST['selected_allocations'])) {
            $selected = is_array($_POST['selected_allocations']) ? $_POST['selected_allocations'] : [];
            foreach ($selected as $selection) {
                if (!is_string($selection) || !preg_match('/^(\d+):(\d+)$/', $selection, $match)) {
                    $invalid_row = true;
                    break;
                }
                $class_id = (int)$match[1];
                $subject_id = (int)$match[2];
                $pairs[$class_id . ':' . $subject_id] = [$class_id, $subject_id];
            }
        } else {
            // Continue to accept the prior row-based form while deployments roll forward.
            $class_ids = $_POST['class_id'] ?? [];
            $subject_ids = $_POST['subject_id'] ?? [];
            if (!is_array($class_ids)) $class_ids = [$class_ids];
            if (!is_array($subject_ids)) $subject_ids = [$subject_ids];
            $row_count = max(count($class_ids), count($subject_ids));
            for ($i = 0; $i < $row_count; $i++) {
                $class_id = (int)($class_ids[$i] ?? 0);
                $subject_id = (int)($subject_ids[$i] ?? 0);
                if (!$class_id && !$subject_id) continue;
                if (!$class_id || !$subject_id) {
                    $invalid_row = true;
                    break;
                }
                $pairs[$class_id . ':' . $subject_id] = [$class_id, $subject_id];
            }
        }

        if (!$teacher_id || $invalid_row || !$pairs) {
            $message = 'Select a teacher and choose both a class and subject for every allocation row.';
        } else {
            $transaction_started = false;
            try {
                // Reject invalid class/subject combinations before inserting any rows.
                $linkCheck = $mysqli->prepare("SELECT 1 FROM subject_class_link WHERE class_id = ? AND subject_id = ? LIMIT 1");
                foreach ($pairs as [$class_id, $subject_id]) {
                    $linkCheck->bind_param('ii', $class_id, $subject_id);
                    $linkCheck->execute();
                    if (!$linkCheck->get_result()->fetch_row()) {
                        throw new Exception('One or more selected subjects are not available for their selected classes.');
                    }
                }
                $linkCheck->close();

                $current_user_id = (int)getUserId();
                $insert = $mysqli->prepare("INSERT IGNORE INTO teacher_allocations (teacher_id, class_id, subject_id, allocated_by) VALUES (?, ?, ?, ?)");
                $mysqli->begin_transaction();
                $transaction_started = true;
                $added = 0;
                $already_assigned = 0;
                foreach ($pairs as [$class_id, $subject_id]) {
                    $insert->bind_param('iiii', $teacher_id, $class_id, $subject_id, $current_user_id);
                    if (!$insert->execute()) throw new Exception($insert->error);
                    if ($insert->affected_rows === 1) $added++;
                    else $already_assigned++;
                }
                $mysqli->commit();
                $transaction_started = false;
                $insert->close();
                $message = $added . ' allocation' . ($added === 1 ? '' : 's') . ' added successfully.';
                if ($already_assigned) $message .= ' ' . $already_assigned . ' already existed and were skipped.';
            } catch (Throwable $e) {
                if ($transaction_started) $mysqli->rollback();
                $message = 'Error allocating teacher: ' . $e->getMessage();
            }
        }
    }
    
    // Handle form submission for editing allocation
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'edit') {
        $allocation_id = (int)$_POST['allocation_id'];
        $teacher_id = (int)$_POST['teacher_id'];
        $class_id = (int)$_POST['class_id'];
        $subject_id = (int)$_POST['subject_id'];
        
        if ($allocation_id && $teacher_id && $class_id && $subject_id) {
            // Check if another allocation with the same combination already exists
            $stmt = $mysqli->prepare("SELECT id FROM teacher_allocations WHERE teacher_id = ? AND class_id = ? AND subject_id = ? AND id != ?");
            $stmt->bind_param("iiii", $teacher_id, $class_id, $subject_id, $allocation_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows > 0) {
                $message = 'This allocation already exists.';
            } else {
                // Update allocation
                $stmt = $mysqli->prepare("UPDATE teacher_allocations SET teacher_id = ?, class_id = ?, subject_id = ? WHERE id = ?");
                $stmt->bind_param("iiii", $teacher_id, $class_id, $subject_id, $allocation_id);
                
                if ($stmt->execute()) {
                    $message = 'Teacher allocation updated successfully.';
                    $editing_allocation = null; // Clear editing mode
                } else {
                    $message = 'Error updating allocation: ' . $stmt->error;
                }
                $stmt->close();
            }
        } else {
            $message = 'Please select all fields.';
        }
    }
    
    // Handle form submission for deleting allocation
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete') {
        $allocation_id = (int)$_POST['allocation_id'];
        
        if ($allocation_id) {
            $stmt = $mysqli->prepare("DELETE FROM teacher_allocations WHERE id = ?");
            $stmt->bind_param("i", $allocation_id);
            
            if ($stmt->execute()) {
                $message = 'Allocation removed successfully.';
            } else {
                $message = 'Error removing allocation: ' . $stmt->error;
            }
            $stmt->close();
        }
    }
    
    // Handle form submission for deleting teacher
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'delete_teacher') {
        $teacher_id = (int)$_POST['teacher_id'];
        
        if ($teacher_id) {
            // Start transaction
            $mysqli->begin_transaction();
            
            try {
                // Find the email for this teacher ID first, before deleting the user
                $teacher_email = null;
                $email_stmt = $mysqli->prepare("SELECT email FROM users WHERE id = ?");
                if ($email_stmt) {
                    $email_stmt->bind_param("i", $teacher_id);
                    $email_stmt->execute();
                    $result = $email_stmt->get_result();
                    if ($row = $result->fetch_assoc()) {
                        $teacher_email = $row['email'];
                    }
                    $email_stmt->close();
                }

                // Delete all allocations for this teacher
                $stmt = $mysqli->prepare("DELETE FROM teacher_allocations WHERE teacher_id = ?");
                $stmt->bind_param("i", $teacher_id);
                $stmt->execute();
                $stmt->close();
                
                // Clear user references in dependent tables before deleting user record to avoid foreign key failures
                $tables_to_nullify = [
                    'comprehension_passages' => 'created_by',
                    'questions'              => 'created_by',
                    'exams'                  => 'created_by',
                    'teacher_allocations'   => 'allocated_by',
                    'exam_republish_log'     => 'republished_by',
                    'student_answers'        => 'marked_by',
                    'school_config'          => 'updated_by',
                    'calendar_events'        => 'created_by',
                    'passkeys'               => 'created_by'
                ];

                foreach ($tables_to_nullify as $table => $col) {
                    $tbl_check = $mysqli->query("SHOW TABLES LIKE '$table'");
                    if ($tbl_check && $tbl_check->num_rows > 0) {
                        $col_check = $mysqli->query("SHOW COLUMNS FROM `$table` LIKE '$col'");
                        if ($col_check && $col_check->num_rows > 0) {
                            if ($null_stmt = $mysqli->prepare("UPDATE `$table` SET `$col` = NULL WHERE `$col` = ?")) {
                                $null_stmt->bind_param("i", $teacher_id);
                                $null_stmt->execute();
                                $null_stmt->close();
                            }
                        }
                    }
                }

                // Delete the user from users table (allow admin or teacher)
                $stmt = $mysqli->prepare("DELETE FROM users WHERE id = ? AND role IN ('teacher', 'admin', 'admin_teacher')");
                $stmt->bind_param("i", $teacher_id);
                
                if ($stmt->execute()) {
                    if ($stmt->affected_rows > 0) {
                        // Also remove from users.json file
                        $users = [];
                        if ($teacher_email && file_exists('../users.json')) {
                            $users = json_decode(file_get_contents('../users.json'), true);
                            
                            // Remove the teacher from users.json
                            if (isset($users[$teacher_email])) {
                                unset($users[$teacher_email]);
                                file_put_contents('../users.json', json_encode($users, JSON_PRETTY_PRINT));
                            }
                        }
                        
                        $message = 'Teacher deleted successfully.';
                    } else {
                        $message = 'Teacher not found or could not be deleted.';
                    }
                } else {
                    throw new Exception('Error deleting teacher: ' . $stmt->error);
                }
                $stmt->close();
                
                // Commit transaction
                $mysqli->commit();
            } catch (Exception $e) {
                // Rollback transaction
                $mysqli->rollback();
                $message = 'Error deleting teacher: ' . $e->getMessage();
            }
        }
    }
    
    // Keep the allocation selector complete; filters apply only to the staff table.
    $stmt = $mysqli->prepare("SELECT id, email, full_name, role FROM users WHERE role IN ('teacher', 'admin', 'admin_teacher') ORDER BY full_name");
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $teachers[] = $row;
        }
        $stmt->close();
    }

    // Load staff filtering in the browser so matches update as the admin types.
    $search = isset($_GET['search']) ? trim($_GET['search']) : '';
    $letter = isset($_GET['letter']) ? strtoupper(trim($_GET['letter'])) : '';
    $section = isset($_GET['section']) ? $_GET['section'] : 'staff';
    if (!in_array($section, ['staff', 'allocate', 'allocations'], true)) {
        $section = 'staff';
    }
    if (!preg_match('/^[A-Z]$/', $letter)) {
        $letter = '';
    }
    
    $staff_members = $teachers;
    
    // Load classes
    $stmt = $mysqli->prepare("SELECT id, name, description, created_at FROM classes ORDER BY name");
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $classes[] = $row;
        }
        $stmt->close();
    } else {
        throw new Exception("Failed to prepare statement for loading classes: " . $mysqli->error);
    }

    // Preload class/subject pairs so the multi-allocation selector is instant.
    $stmt = $mysqli->prepare("SELECT scl.class_id, scl.subject_id, s.name AS subject_name FROM subject_class_link scl JOIN subjects s ON s.id = scl.subject_id ORDER BY s.name");
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $class_subjects[(int)$row['class_id']][] = $row;
        }
        $stmt->close();
    } else {
        throw new Exception("Failed to load class subjects: " . $mysqli->error);
    }
    
    // Load all subjects (initial load)
    $stmt = $mysqli->prepare("SELECT id, name, description, created_at FROM subjects ORDER BY name");
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $subjects[] = $row;
        }
        $stmt->close();
    } else {
        throw new Exception("Failed to prepare statement for loading subjects: " . $mysqli->error);
    }
    
    // Load allocations with related data - use DISTINCT to prevent duplicates
    $stmt = $mysqli->prepare("SELECT DISTINCT ta.id, ta.teacher_id, ta.class_id, ta.subject_id, ta.allocated_at, ta.allocated_by,
                              u.full_name as teacher_name, c.name as class_name, s.name as subject_name 
                          FROM teacher_allocations ta
                          JOIN users u ON ta.teacher_id = u.id
                          JOIN classes c ON ta.class_id = c.id
                          JOIN subjects s ON ta.subject_id = s.id
                          ORDER BY u.full_name, c.name, s.name");
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $allocations[] = $row;
        }
        $stmt->close();
    } else {
        throw new Exception("Failed to prepare statement for loading allocations: " . $mysqli->error);
    }
} catch (Exception $e) {
    $message = 'Error loading data: ' . $e->getMessage();
}
?>



<style>
.teacher-management { color: var(--ink); }
.teacher-management .teacher-section-tabs { gap: .45rem; padding: .35rem; border: 1px solid var(--line); border-radius: 12px; background: var(--surface); }
.teacher-management .teacher-section-tabs .nav-link { padding: .62rem 1rem; border-radius: 8px; color: var(--muted); font-weight: 700; }
.teacher-management .teacher-section-tabs .nav-link:hover { color: var(--brand-navy); background: var(--brand-sky-soft); }
.teacher-management .teacher-section-tabs .nav-link.active { color: #fff; background: var(--brand-navy); }
.teacher-management .teacher-section-header { color: var(--brand-navy-deep); background: var(--brand-sky-soft); border-bottom: 1px solid var(--line); }
.teacher-management .teacher-section-heading { margin: 0; color: var(--brand-navy-deep); font-family: var(--font-display); font-size: 1.2rem; font-weight: 800; line-height: 1.35; }
.teacher-management .form-label { color: var(--brand-navy-deep); font-weight: 700; }
</style>

                <?php if ($message): ?>
                    <div class="alert alert-info"><?php echo htmlspecialchars($message); ?></div>
                <?php endif; ?>

                <div class="no-print d-flex justify-content-end mb-3">
                    <button type="button" class="btn btn-outline-primary" onclick="window.print()"><i class="fas fa-print me-1"></i> Print / Save Teacher Information</button>
                </div>
                <div class="teacher-management">
                <nav class="nav teacher-section-tabs mb-3 no-print" aria-label="Teacher page sections">
                    <a class="nav-link <?php echo $section === 'staff' ? 'active' : ''; ?>" href="dashboard.php?tab=teachers&amp;section=staff"><i class="fas fa-users me-1"></i> Staff</a>
                    <a class="nav-link <?php echo $section === 'allocate' ? 'active' : ''; ?>" href="dashboard.php?tab=teachers&amp;section=allocate"><i class="fas fa-user-plus me-1"></i> New Allocation</a>
                    <a class="nav-link <?php echo $section === 'allocations' ? 'active' : ''; ?>" href="dashboard.php?tab=teachers&amp;section=allocations"><i class="fas fa-tasks me-1"></i> Current Allocations</a>
                </nav>
                <section aria-label="Staff management" <?php echo $section !== 'staff' ? 'hidden' : ''; ?>>
                <form method="GET" action="dashboard.php" class="card card-body bg-light mb-3 no-print" id="staff-search">
                    <input type="hidden" name="tab" value="teachers">
                    <input type="hidden" name="section" value="staff">
                    <?php if ($letter !== ''): ?><input type="hidden" name="letter" value="<?php echo htmlspecialchars($letter, ENT_QUOTES, 'UTF-8'); ?>"><?php endif; ?>
                    <label for="staff-search-input" class="form-label fw-bold mb-2">Find a teacher or staff member</label>
                    <div class="input-group">
                        <input type="search" class="form-control" id="staff-search-input" name="search" value="<?php echo htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search by name or email">
                        <button class="btn btn-primary" type="submit"><i class="fas fa-search me-1"></i>Search</button>
                        <?php if ($search !== '' || $letter !== ''): ?>
                            <a class="btn btn-outline-secondary" href="dashboard.php?tab=teachers">Clear</a>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-1 mt-3" aria-label="Filter staff by first letter">
                        <span class="small text-muted me-1">First letter:</span>
                        <a class="btn btn-sm <?php echo $letter === '' ? 'btn-primary' : 'btn-outline-primary'; ?>" href="dashboard.php?tab=teachers<?php echo $search !== '' ? '&search=' . rawurlencode($search) : ''; ?>">All</a>
                        <?php foreach (range('A', 'Z') as $alphabet_letter): ?>
                            <a class="btn btn-sm <?php echo $letter === $alphabet_letter ? 'btn-primary' : 'btn-outline-primary'; ?>" href="dashboard.php?tab=teachers&amp;letter=<?php echo $alphabet_letter; ?><?php echo $search !== '' ? '&amp;search=' . rawurlencode($search) : ''; ?>"><?php echo $alphabet_letter; ?></a>
                        <?php endforeach; ?>
                    </div>
                </form>
                <!-- Staff Management Table -->
                    <div class="card">
                        <div class="card-header teacher-section-header d-flex justify-content-between align-items-center">
                            <h2 class="teacher-section-heading"><i class="fas fa-users-cog me-2"></i>Staff Management</h2>
                            <a href="add_teacher.php" class="btn btn-sm btn-primary no-print">
                                <i class="fas fa-user-plus me-1"></i>Add New Staff
                            </a>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Full Name</th>
                                            <th>Email/Username</th>
                                            <th>Role</th>
                                            <th class="text-center no-print">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (count($staff_members) > 0): ?>
                                            <?php foreach ($staff_members as $staff): ?>
                                                <tr class="staff-search-row" data-staff-letter="<?php echo htmlspecialchars(strtoupper(substr($staff['full_name'], 0, 1)), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <td><strong><?php echo htmlspecialchars($staff['full_name']); ?></strong></td>
                                                    <td><?php echo htmlspecialchars($staff['email']); ?></td>
                                                    <td>
                                                        <span class="badge <?php echo in_array($staff['role'], ['admin', 'admin_teacher'], true) ? 'bg-danger' : 'bg-success'; ?>">
                                                            <?php echo $staff['role'] === 'admin_teacher' ? 'Teacher & Admin' : ucfirst($staff['role']); ?>
                                                        </span>
                                                    </td>
                                                    <td class="text-center no-print">
                                                        <div class="btn-group btn-group-sm">
                                                            <a href="edit_teacher.php?id=<?php echo $staff['id']; ?>" class="btn btn-primary" title="Edit Staff Member">
                                                                <i class="fas fa-user-edit"></i> Edit
                                                            </a>
                                                            <form method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this staff member? All their allocations will be removed.');">
                                                                <input type="hidden" name="action" value="delete_teacher">
                                                                <input type="hidden" name="teacher_id" value="<?php echo $staff['id']; ?>">
                                                                <button type="submit" class="btn btn-outline-danger" title="Delete Staff Member">
                                                                    <i class="fas fa-trash"></i>
                                                                </button>
                                                            </form>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="4" class="text-center py-3">No staff members found.</td>
                                            </tr>
                                        <?php endif; ?>
                                        <?php if (count($staff_members) > 0): ?><tr id="staff-no-search-results" hidden><td colspan="4" class="text-center py-3">No matching staff members.</td></tr><?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php if (count($staff_members) > 0): ?>
                <script>
                (function () {
                    const input = document.getElementById('staff-search-input');
                    const rows = Array.from(document.querySelectorAll('.staff-search-row'));
                    const noResults = document.getElementById('staff-no-search-results');
                    const initialLetter = <?php echo json_encode($letter); ?>;
                    function filterStaff() {
                        const query = input.value.trim().toLocaleLowerCase();
                        let visible = 0;
                        rows.forEach(function (row) {
                            const name = row.cells[0].textContent.toLocaleLowerCase();
                            const email = row.cells[1].textContent.toLocaleLowerCase();
                            const matchesText = !query || name.includes(query) || email.includes(query);
                            const matchesLetter = !initialLetter || row.dataset.staffLetter === initialLetter;
                            row.hidden = !(matchesText && matchesLetter);
                            if (!row.hidden) visible++;
                        });
                        noResults.hidden = visible > 0;
                    }
                    input.addEventListener('input', filterStaff);
                    filterStaff();
                })();
                </script>
                <?php endif; ?>

                </section>
                <section aria-label="New teacher allocation" <?php echo $section !== 'allocate' ? 'hidden' : ''; ?>>
                <div class="row">
                    <?php if ($editing_allocation): ?>
                        <div class="col-md-4">
                            <div class="card bg-light"><div class="card-body">
                                <h2 class="teacher-section-heading mb-3">Edit Allocation</h2>
                                <form method="POST">
                                    <input type="hidden" name="action" value="edit">
                                    <input type="hidden" name="allocation_id" value="<?php echo (int)$editing_allocation['id']; ?>">
                                    <div class="mb-3"><label class="form-label">Teacher</label><select class="form-select" name="teacher_id" required>
                                        <option value="">Select Teacher</option>
                                        <?php foreach ($teachers as $teacher): ?><option value="<?php echo (int)$teacher['id']; ?>" <?php echo ((int)$editing_allocation['teacher_id'] === (int)$teacher['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($teacher['full_name']); ?> (<?php echo ucfirst($teacher['role']); ?>)</option><?php endforeach; ?>
                                    </select></div>
                                    <div class="mb-3"><label class="form-label">Class</label><select class="form-select" id="class_id" name="class_id" required>
                                        <option value="">Select Class</option>
                                        <?php foreach ($classes as $class): ?><option value="<?php echo (int)$class['id']; ?>" <?php echo ((int)$editing_allocation['class_id'] === (int)$class['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($class['name']); ?></option><?php endforeach; ?>
                                    </select></div>
                                    <div class="mb-3"><label class="form-label">Subject</label><select class="form-select" id="subject_id" name="subject_id" required>
                                        <option value="">Select Subject</option>
                                        <?php foreach ($subjects as $subject): ?><option value="<?php echo (int)$subject['id']; ?>" <?php echo ((int)$editing_allocation['subject_id'] === (int)$subject['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($subject['name']); ?></option><?php endforeach; ?>
                                    </select></div>
                                    <div class="d-grid gap-2"><button type="submit" class="btn btn-primary">Update Allocation</button><a href="dashboard.php?tab=teachers&amp;section=allocate" class="btn btn-secondary">Cancel</a></div>
                                </form>
                            </div></div>
                        </div>
                    <?php else: ?>
                        <form method="POST" id="multiAllocationForm" class="row g-3">
                            <input type="hidden" name="action" value="add">
                            <div class="col-lg-4">
                                <div class="card bg-light h-100"><div class="card-body">
                                    <h2 class="teacher-section-heading mb-3">New Allocation</h2>
                                    <label class="form-label" for="multi_teacher_id">Teacher</label>
                                    <select class="form-select mb-3" id="multi_teacher_id" name="teacher_id" required>
                                        <option value="">Select Teacher</option>
                                        <?php foreach ($teachers as $teacher): ?><option value="<?php echo (int)$teacher['id']; ?>"><?php echo htmlspecialchars($teacher['full_name']); ?> (<?php echo ucfirst($teacher['role']); ?>)</option><?php endforeach; ?>
                                    </select>
                                    <p class="text-muted small">Choose a teacher, then click every subject to assign. You can select subjects from several classes.</p>
                                    <div class="d-grid"><button type="submit" class="btn btn-primary"><i class="fas fa-user-plus me-1"></i>Save Selected Allocations <span class="badge text-bg-light ms-1" id="allocationSelectionCount">0</span></button></div>
                                </div></div>
                            </div>
                            <div class="col-lg-8">
                                <div class="card h-100"><div class="card-header"><h2 class="teacher-section-heading mb-0">Choose Classes and Subjects</h2></div>
                                    <div class="card-body"><div class="row g-3">
                                        <?php foreach ($classes as $class): ?>
                                            <div class="col-md-6">
                                                <div class="border rounded h-100 p-3">
                                                    <h3 class="h6 fw-bold mb-2"><?php echo htmlspecialchars($class['name']); ?></h3>
                                                    <?php $class_options = $class_subjects[(int)$class['id']] ?? []; ?>
                                                    <?php if ($class_options): ?>
                                                        <?php foreach ($class_options as $class_option): ?>
                                                            <label class="d-flex align-items-center gap-2 py-1 mb-0">
                                                                <input class="form-check-input allocation-choice m-0" type="checkbox" name="selected_allocations[]" value="<?php echo (int)$class['id']; ?>:<?php echo (int)$class_option['subject_id']; ?>">
                                                                <span><?php echo htmlspecialchars($class_option['subject_name']); ?></span>
                                                            </label>
                                                        <?php endforeach; ?>
                                                    <?php else: ?>
                                                        <span class="text-muted small">No subjects linked to this class.</span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div></div>
                                </div>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
                </section>

                <!-- Current Allocations Table -->
                <section class="admin-print-area" id="teacher-information-print" aria-label="Current subject allocations" <?php echo $section !== 'allocations' ? 'hidden' : ''; ?>>
                        <div class="card mb-4">
                            <div class="card-header teacher-section-header">
                                <h2 class="teacher-section-heading"><i class="fas fa-tasks me-2"></i>Current Subject Allocations</h2>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Teacher</th>
                                                <th>Class</th>
                                                <th>Subject</th>
                                                <th class="text-center no-print">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (count($allocations) > 0): ?>
                                                <?php foreach ($allocations as $allocation): ?>
                                                    <tr>
                                                        <td><?php echo htmlspecialchars($allocation['teacher_name']); ?></td>
                                                        <td><?php echo htmlspecialchars($allocation['class_name']); ?></td>
                                                        <td><?php echo htmlspecialchars($allocation['subject_name']); ?></td>
                                                        <td class="text-center no-print">
                                                            <div class="btn-group btn-group-sm">
                        <a href="dashboard.php?tab=teachers&amp;section=allocate&amp;action=edit&amp;id=<?php echo $allocation['id']; ?>" class="btn btn-info text-white" title="Edit Allocation">
                                                                    <i class="fas fa-edit"></i>
                                                                </a>
                                                                <form method="POST" class="d-inline" onsubmit="return confirm('Delete this allocation?');">
                                                                    <input type="hidden" name="action" value="delete">
                                                                    <input type="hidden" name="allocation_id" value="<?php echo $allocation['id']; ?>">
                                                                    <button type="submit" class="btn btn-danger" title="Delete Allocation">
                                                                        <i class="fas fa-trash"></i>
                                                                    </button>
                                                                </form>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="4" class="text-center py-3">No allocations found.</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>


                </section>
                </div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const subjectUrl = 'teacher_allocation.php?action=get_subjects&class_id=';
    function loadSubjects(classSelect, subjectSelect, selectedId = null) {
        const classId = classSelect.value;
        subjectSelect.innerHTML = '<option value="">' + (classId ? 'Loading subjects...' : 'Select class first') + '</option>';
        subjectSelect.disabled = true;
        if (!classId) return;
        fetch(subjectUrl + encodeURIComponent(classId))
            .then(response => {
                if (!response.ok) throw new Error('Request failed');
                return response.json();
            })
            .then(subjects => {
                subjectSelect.innerHTML = '<option value="">Select Subject</option>';
                subjects.forEach(subject => {
                    const option = document.createElement('option');
                    option.value = subject.id;
                    option.textContent = subject.name;
                    if (selectedId !== null && subject.id == selectedId) option.selected = true;
                    subjectSelect.appendChild(option);
                });
                subjectSelect.disabled = false;
            })
            .catch(error => {
                console.error('Error fetching subjects:', error);
                subjectSelect.innerHTML = '<option value="">Could not load subjects</option>';
                subjectSelect.disabled = false;
            });
    }

    const editClass = document.getElementById('class_id');
    const editSubject = document.getElementById('subject_id');
    if (editClass && editSubject) {
        const editingSubjectId = <?php echo $editing_allocation ? (int)$editing_allocation['subject_id'] : 'null'; ?>;
        editClass.addEventListener('change', () => loadSubjects(editClass, editSubject));
        <?php if ($editing_allocation): ?>
        loadSubjects(editClass, editSubject, editingSubjectId);
        <?php endif; ?>
    }

    const multiAllocationForm = document.getElementById('multiAllocationForm');
    if (multiAllocationForm) {
        const choices = multiAllocationForm.querySelectorAll('.allocation-choice');
        const countBadge = document.getElementById('allocationSelectionCount');
        function updateSelectionCount() {
            countBadge.textContent = multiAllocationForm.querySelectorAll('.allocation-choice:checked').length;
        }
        choices.forEach(choice => choice.addEventListener('change', updateSelectionCount));
        multiAllocationForm.addEventListener('submit', function(event) {
            if (!multiAllocationForm.querySelector('.allocation-choice:checked')) {
                event.preventDefault();
                alert('Click at least one subject on the right before saving.');
            }
        });
    }
});
</script>
