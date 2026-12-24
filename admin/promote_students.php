<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
requireLogin();
if (getUserRole() !== 'admin') { header('Location: ../login.php'); exit(); }

$mysqli = getDBConnection();
if (!$mysqli) die('Database connection failed.');

$hasClassId = false;
if ($res = $mysqli->query("SHOW COLUMNS FROM users LIKE 'class_id'")) {
    $hasClassId = $res->num_rows > 0;
    $res->free();
}
$hasIsActive = false;
if ($res = $mysqli->query("SHOW COLUMNS FROM users LIKE 'is_active'")) {
    $hasIsActive = $res->num_rows > 0;
    $res->free();
}

$classes = [];
if ($res = $mysqli->query('SELECT id, name FROM classes ORDER BY name')) {
    while ($row = $res->fetch_assoc()) $classes[] = $row;
    $res->free();
}
$classMap = [];
foreach ($classes as $c) {
    $classMap[(int)$c['id']] = (string)$c['name'];
}

$sourceClassId = (int)($_REQUEST['source_class_id'] ?? 0);
$targetClassId = (int)($_POST['target_class_id'] ?? 0);
$showInactive = ($_GET['show_inactive'] ?? '') === '1';

$message = '';
$messageType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!termResultsVerifyCsrf($_POST['csrf_token'] ?? '')) {
        $message = 'Your session expired. Refresh the page and try again.';
        $messageType = 'warning';
    } elseif (!$hasClassId) {
        $message = 'Student class assignment column (users.class_id) is missing.';
        $messageType = 'danger';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['student_ids'] ?? [])))));

        try {
            if ($sourceClassId <= 0 || !isset($classMap[$sourceClassId])) {
                throw new RuntimeException('Select a valid source class.');
            }
            if (!$selectedIds) {
                throw new RuntimeException('Select at least one student to update.');
            }

            if ($action === 'promote') {
                if ($targetClassId <= 0 || !isset($classMap[$targetClassId])) {
                    throw new RuntimeException('Select a valid destination class.');
                }
                if ($targetClassId === $sourceClassId) {
                    throw new RuntimeException('Destination class must be different from the source class.');
                }

                $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
                $types = 'ii' . str_repeat('i', count($selectedIds));
                $params = array_merge([$targetClassId, $sourceClassId], $selectedIds);

                $mysqli->begin_transaction();
                $stmt = $mysqli->prepare("UPDATE users SET class_id = ? WHERE role = 'student' AND class_id = ? AND id IN ({$placeholders})");
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $affected = $stmt->affected_rows;
                $stmt->close();
                $mysqli->commit();

                $message = sprintf(
                    'Promoted %d student%s from %s to %s. All previous session and term results remain safely preserved.',
                    $affected,
                    $affected === 1 ? '' : 's',
                    $classMap[$sourceClassId],
                    $classMap[$targetClassId]
                );
                $messageType = 'success';
            } elseif ($action === 'graduate') {
                if (!$hasIsActive) {
                    throw new RuntimeException('The users.is_active column is missing. Cannot deactivate students.');
                }
                $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
                $types = 'i' . str_repeat('i', count($selectedIds));
                $params = array_merge([$sourceClassId], $selectedIds);

                $mysqli->begin_transaction();
                $stmt = $mysqli->prepare("UPDATE users SET is_active = 0 WHERE role = 'student' AND class_id = ? AND id IN ({$placeholders})");
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $affected = $stmt->affected_rows;
                $stmt->close();
                $mysqli->commit();

                $message = sprintf(
                    'Marked %d student%s from %s as graduated / inactive. Their accounts are disabled while all past term and cumulative results remain preserved.',
                    $affected,
                    $affected === 1 ? '' : 's',
                    $classMap[$sourceClassId]
                );
                $messageType = 'success';
            } else {
                throw new RuntimeException('Unknown promotion action.');
            }
        } catch (Throwable $e) {
            if ($mysqli->errno) {
                $mysqli->rollback();
            }
            $message = $e->getMessage();
            $messageType = 'warning';
        }
    }
}

$students = [];
$sourceCountMap = [];
if ($hasClassId) {
    $countSql = $hasIsActive
        ? "SELECT class_id, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_count, COUNT(*) AS total_count FROM users WHERE role = 'student' AND class_id IS NOT NULL GROUP BY class_id"
        : "SELECT class_id, COUNT(*) AS active_count, COUNT(*) AS total_count FROM users WHERE role = 'student' AND class_id IS NOT NULL GROUP BY class_id";
    if ($res = $mysqli->query($countSql)) {
        while ($row = $res->fetch_assoc()) {
            $sourceCountMap[(int)$row['class_id']] = [
                'active' => (int)$row['active_count'],
                'total' => (int)$row['total_count'],
            ];
        }
        $res->free();
    }

    if ($sourceClassId > 0 && isset($classMap[$sourceClassId])) {
        $activeClause = ($hasIsActive && !$showInactive) ? ' AND is_active = 1' : '';
        $selectActive = $hasIsActive ? 'is_active' : '1 AS is_active';
        $stmt = $mysqli->prepare("SELECT id, full_name, admission_number, {$selectActive} FROM users WHERE role = 'student' AND class_id = ?{$activeClause} ORDER BY full_name, id");
        $stmt->bind_param('i', $sourceClassId);
        $stmt->execute();
        $students = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

// Suggest the next class automatically in the destination dropdown (e.g. JSS 1 -> JSS 2)
$suggestedTargetId = 0;
if ($sourceClassId > 0 && isset($classMap[$sourceClassId])) {
    $srcName = trim($classMap[$sourceClassId]);
    $suggestions = [
        'JSS 1' => 'JSS 2',
        'JSS 2' => 'JSS 3',
        'JSS 3' => 'SSS 1',
        'SSS 1' => 'SSS 2',
        'SSS 2' => 'SSS 3',
    ];
    if (isset($suggestions[strtoupper($srcName)])) {
        $wanted = strtoupper($suggestions[strtoupper($srcName)]);
        foreach ($classMap as $cid => $cname) {
            if (strtoupper(trim($cname)) === $wanted) {
                $suggestedTargetId = $cid;
                break;
            }
        }
    }
}

include '../includes/header.php';
?>
<style>
.promote-page{--pr-navy:#2a5b9a;--pr-deep:#1b3e6e;--pr-line:#d6e4f2;color:#1e3a5c}
.promote-page .pr-hero{background:linear-gradient(120deg,#f2f9fe,#fff 65%,#e7f3fc);border:1px solid var(--pr-line);border-left:5px solid var(--pr-navy);border-radius:12px;padding:1.25rem 1.5rem}
.promote-page .pr-kicker{font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:#2e6fb2}
.promote-page h1{font-size:1.55rem;font-weight:800;color:var(--pr-deep);margin:.25rem 0}
.promote-page .pr-card{background:#fff;border:1px solid var(--pr-line);border-radius:12px;box-shadow:0 6px 20px rgba(27,62,110,.05)}
.promote-page .table thead th{font-size:.74rem;letter-spacing:.04em;text-transform:uppercase;color:#39587a;background:#f3f8fc;border-bottom:2px solid #cfe0f0}
.promote-page .student-row{cursor:pointer}
.promote-page .student-row:hover{background:#f7fbff}
</style>
<main class="container-fluid py-4 promote-page">
    <header class="pr-hero d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <div class="pr-kicker">Academic Transitions · Admin Only</div>
            <h1>Bulk Promote Class</h1>
            <p class="text-muted mb-0">Promote an entire class (or selected students) to the next class while preserving all previous term and cumulative results.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a class="btn btn-outline-primary" href="cumulative_results.php"><i class="fas fa-layer-group me-1"></i> Cumulative Results</a>
            <a class="btn btn-outline-secondary" href="dashboard.php?tab=students"><i class="fas fa-arrow-left me-1"></i> Students</a>
        </div>
    </header>

    <div class="alert alert-info d-flex align-items-start gap-2 mb-4" role="note">
        <i class="fas fa-info-circle mt-1"></i>
        <div>
            <strong>Moving from 1st Term to 2nd Term (or 3rd Term) in the same session?</strong>
            You do <strong>not</strong> need to promote students. Keep them in their current class and simply create/score the new term in <em>Term Results &amp; Release</em>.
            Only use this tool at the <strong>end of an academic session</strong> when advancing to a new class — and always deactivate graduating students instead of deleting them so past records stay intact.
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?php echo htmlspecialchars($messageType); ?> alert-dismissible fade show" role="alert">
            <?php echo htmlspecialchars($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <form method="get" class="pr-card p-3 p-md-4 mb-4">
        <div class="row g-3 align-items-end">
            <div class="col-md-5">
                <label class="form-label fw-semibold" for="source_class_id">Select Class to Promote From</label>
                <select class="form-select" id="source_class_id" name="source_class_id" onchange="this.form.submit()">
                    <option value="0">-- Choose source class --</option>
                    <?php foreach ($classes as $c):
                        $cid = (int)$c['id'];
                        $counts = $sourceCountMap[$cid] ?? ['active' => 0, 'total' => 0];
                    ?>
                        <option value="<?php echo $cid; ?>" <?php echo $cid === $sourceClassId ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($c['name']); ?> (<?php echo $counts['active']; ?> active<?php echo $counts['total'] > $counts['active'] ? ', ' . $counts['total'] . ' total' : ''; ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="show_inactive" name="show_inactive" value="1" <?php echo $showInactive ? 'checked' : ''; ?> onchange="this.form.submit()">
                    <label class="form-check-label" for="show_inactive">Include inactive / graduated students</label>
                </div>
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-outline-primary w-100"><i class="fas fa-users me-1"></i> Load Students</button>
            </div>
        </div>
    </form>

    <?php if ($sourceClassId > 0 && isset($classMap[$sourceClassId])): ?>
        <?php if (!$students): ?>
            <div class="alert alert-secondary">No <?php echo $showInactive ? '' : 'active '; ?>students are currently assigned to <strong><?php echo htmlspecialchars($classMap[$sourceClassId]); ?></strong>.</div>
        <?php else: ?>
            <form method="post" id="bulk-promote-form" class="pr-card overflow-hidden">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(termResultsCsrfToken()); ?>">
                <input type="hidden" name="source_class_id" value="<?php echo $sourceClassId; ?>">
                <input type="hidden" name="action" id="promote-action-input" value="promote">

                <div class="p-3 p-md-4 border-bottom bg-light d-flex justify-content-between align-items-end flex-wrap gap-3">
                    <div>
                        <h2 class="h5 mb-1 fw-bold"><?php echo htmlspecialchars($classMap[$sourceClassId]); ?> &mdash; <?php echo count($students); ?> student<?php echo count($students) === 1 ? '' : 's'; ?></h2>
                        <div class="small text-muted">Uncheck any student who should repeat this class or stay behind.</div>
                    </div>
                    <div class="d-flex align-items-end flex-wrap gap-2">
                        <div>
                            <label class="form-label small fw-semibold mb-1" for="target_class_id">Promote selected to</label>
                            <select class="form-select" id="target_class_id" name="target_class_id" style="min-width:200px">
                                <option value="0">-- Choose destination class --</option>
                                <?php foreach ($classes as $c):
                                    $cid = (int)$c['id'];
                                    if ($cid === $sourceClassId) continue;
                                ?>
                                    <option value="<?php echo $cid; ?>" <?php echo $cid === $suggestedTargetId ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($c['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="button" class="btn btn-primary" onclick="submitBulkPromote('promote')">
                            <i class="fas fa-level-up-alt me-1"></i> Promote Selected (<span class="selected-count"><?php echo count($students); ?></span>)
                        </button>
                        <?php if ($hasIsActive): ?>
                            <button type="button" class="btn btn-outline-danger" onclick="submitBulkPromote('graduate')">
                                <i class="fas fa-user-graduate me-1"></i> Mark Graduated
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:46px" class="text-center">
                                    <input class="form-check-input" type="checkbox" id="select-all-students" checked aria-label="Select all students">
                                </th>
                                <th style="width:52px">#</th>
                                <th>Student Name</th>
                                <th>Admission No.</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $i => $student): ?>
                                <tr class="student-row" onclick="if (event.target.tagName !== 'INPUT') { const cb = this.querySelector('input[type=checkbox]'); cb.checked = !cb.checked; updateSelectedCount(); }">
                                    <td class="text-center">
                                        <input class="form-check-input student-checkbox" type="checkbox" name="student_ids[]" value="<?php echo (int)$student['id']; ?>" checked aria-label="Select <?php echo htmlspecialchars($student['full_name']); ?>">
                                    </td>
                                    <td class="text-muted"><?php echo $i + 1; ?></td>
                                    <td class="fw-semibold"><?php echo htmlspecialchars($student['full_name']); ?></td>
                                    <td class="text-muted small"><?php echo htmlspecialchars($student['admission_number'] ?: 'Not recorded'); ?></td>
                                    <td>
                                        <?php if ((int)$student['is_active'] === 1): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Inactive / Graduated</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</main>
<script>
const selectAllBox = document.getElementById('select-all-students');
const studentBoxes = () => Array.from(document.querySelectorAll('.student-checkbox'));

function updateSelectedCount() {
    const boxes = studentBoxes();
    const checked = boxes.filter(b => b.checked).length;
    document.querySelectorAll('.selected-count').forEach(el => { el.textContent = String(checked); });
    if (selectAllBox) {
        selectAllBox.checked = boxes.length > 0 && checked === boxes.length;
        selectAllBox.indeterminate = checked > 0 && checked < boxes.length;
    }
}

selectAllBox?.addEventListener('change', function () {
    studentBoxes().forEach(b => { b.checked = this.checked; });
    updateSelectedCount();
});
document.addEventListener('change', function (e) {
    if (e.target.classList?.contains('student-checkbox')) updateSelectedCount();
});

async function submitBulkPromote(action) {
    const form = document.getElementById('bulk-promote-form');
    const checked = studentBoxes().filter(b => b.checked).length;
    if (checked === 0) {
        if (window.AppNotifications?.show) {
            window.AppNotifications.show('Select at least one student first.', { type: 'warning', title: 'Please check' });
        }
        return;
    }
    if (action === 'promote') {
        const target = document.getElementById('target_class_id');
        const targetId = target ? parseInt(target.value, 10) : 0;
        if (!targetId) {
            if (window.AppNotifications?.show) {
                window.AppNotifications.show('Choose a destination class first.', { type: 'warning', title: 'Please check' });
            }
            target?.focus();
            return;
        }
        const targetName = target.options[target.selectedIndex].text.trim();
        const message = `Promote ${checked} selected student${checked === 1 ? '' : 's'} to ${targetName}? All past term and cumulative results will remain preserved.`;
        const confirmed = window.AppNotifications?.confirm
            ? await window.AppNotifications.confirm(message, {
                type: 'warning',
                title: 'Confirm class promotion',
                confirmText: 'Promote students',
                cancelText: 'Cancel',
            })
            : false;
        if (!confirmed) return;
    } else if (action === 'graduate') {
        const message = `Mark ${checked} selected student${checked === 1 ? '' : 's'} as graduated / inactive? Their past term and cumulative results will NOT be deleted.`;
        const confirmed = window.AppNotifications?.confirm
            ? await window.AppNotifications.confirm(message, {
                type: 'danger',
                title: 'Confirm graduation',
                confirmText: 'Mark graduated',
                cancelText: 'Cancel',
            })
            : false;
        if (!confirmed) return;
    }
    document.getElementById('promote-action-input').value = action;
    form.submit();
}
</script>
<?php include '../includes/footer.php'; ?>
