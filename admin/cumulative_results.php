<?php
require_once '../config/database.php';
require_once '../config/session.php';
require_once '../includes/term_results.php';
require_once '../includes/cumulative_result_sheet.php';
requireLogin();
if (getUserRole() !== 'admin') { header('Location: ../login.php'); exit(); }

$mysqli = getDBConnection();
if (!$mysqli) die('Database connection failed.');

$sessions = cumulativeResultSessions($mysqli);
$selectedSession = (int)($_GET['session_id'] ?? 0);
if (!$selectedSession) {
    foreach ($sessions as $s) {
        if ((int)$s['is_current'] === 1) {
            $selectedSession = (int)$s['id'];
            break;
        }
    }
}
if (!$selectedSession && $sessions) $selectedSession = (int)$sessions[0]['id'];

$classes = cumulativeResultClasses($mysqli, $selectedSession);
$selectedClass = (int)($_GET['class_id'] ?? 0);
$validClassIds = array_map(static fn(array $c): int => (int)$c['id'], $classes);
if (!$selectedClass && $classes) {
    $selectedClass = (int)$classes[0]['id'];
} elseif ($selectedClass && !in_array($selectedClass, $validClassIds, true)) {
    $selectedClass = $classes ? (int)$classes[0]['id'] : 0;
}

$approvedOnly = ($_GET['status'] ?? 'all') === 'approved';
$availableTerms = ($selectedSession && $selectedClass)
    ? cumulativeAvailableTermsForClass($mysqli, $selectedSession, $selectedClass, $approvedOnly)
    : [];

$hasTermsParam = isset($_GET['terms']);
$selectedTerms = $hasTermsParam ? cumulativeNormalizeTerms($_GET['terms']) : [1, 2, 3];
$validationError = '';
if ($hasTermsParam && count($selectedTerms) < 2) {
    $validationError = 'Select at least 2 terms to generate a cumulative session result.';
}

$students = ($selectedSession && $selectedClass && count($selectedTerms) >= 2)
    ? cumulativeResultStudents($mysqli, $selectedSession, $selectedClass, $selectedTerms, $approvedOnly)
    : [];

$selectedSessionName = '';
foreach ($sessions as $s) {
    if ((int)$s['id'] === $selectedSession) { $selectedSessionName = (string)$s['name']; break; }
}
$selectedClassName = '';
foreach ($classes as $c) {
    if ((int)$c['id'] === $selectedClass) { $selectedClassName = (string)$c['name']; break; }
}

$termQuery = implode('&', array_map(static fn(int $t): string => 'terms[]=' . $t, $selectedTerms));
$statusQuery = $approvedOnly ? '&status=approved' : '&status=all';

include '../includes/header.php';
?>
<style>
.cumulative-admin{--cu-ink:#1e3a5c;--cu-muted:#5c7490;--cu-navy:#2a5b9a;--cu-sky-soft:#f2f9fe;--cu-line:#d6e4f2;color:var(--cu-ink)}
.cumulative-admin .cu-hero{background:linear-gradient(120deg,#f2f9fe,#fff 65%,#e7f3fc);border:1px solid var(--cu-line);border-left:5px solid var(--cu-navy);border-radius:12px;padding:1.25rem 1.5rem}
.cumulative-admin .cu-kicker{font-size:.72rem;font-weight:800;letter-spacing:.08em;text-transform:uppercase;color:#2e6fb2}
.cumulative-admin h1{font-size:1.55rem;font-weight:800;color:#1b3e6e;margin:.25rem 0}
.cumulative-admin .cu-filter{background:#fff;border:1px solid var(--cu-line);border-radius:12px;padding:1.1rem 1.25rem}
.cumulative-admin .term-check-group{display:flex;flex-wrap:wrap;gap:.6rem;align-items:center}
.cumulative-admin .term-check-pill{display:inline-flex;align-items:center;gap:.45rem;padding:.45rem .8rem;border:1px solid #c6daed;border-radius:8px;background:#f8fbff;font-weight:600;font-size:.88rem;cursor:pointer;user-select:none;transition:all .15s ease}
.cumulative-admin .term-check-pill:hover{border-color:#2a5b9a;background:#edf6fd}
.cumulative-admin .term-check-pill input:checked + span{color:#1b3e6e}
.cumulative-admin .term-check-pill:has(input:checked){background:#e3f1fc;border-color:#2a5b9a;box-shadow:0 0 0 1px rgba(42,91,154,.15)}
.cumulative-admin .term-badge{display:inline-flex;align-items:center;gap:.25rem;padding:.2rem .5rem;border-radius:999px;font-size:.72rem;font-weight:700}
.cumulative-admin .term-badge.is-approved{background:#e4f4ee;color:#1e624a}
.cumulative-admin .term-badge.is-draft{background:#fff2d8;color:#805a12}
.cumulative-admin .term-badge.is-missing{background:#f0f3f7;color:#8c9aaa}
.cumulative-admin .grade-pill{display:inline-block;min-width:30px;padding:.2rem .45rem;border-radius:6px;background:#e8f2fc;color:#1b3e6e;font-weight:800;font-size:.82rem;text-align:center}
.cumulative-admin .table thead th{font-size:.74rem;letter-spacing:.04em;text-transform:uppercase;color:#39587a;background:#f3f8fc;border-bottom:2px solid #cfe0f0}
</style>
<main class="container-fluid py-4 cumulative-admin">
    <header class="cu-hero d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <div class="cu-kicker">Academic Reports · Admin Only</div>
            <h1>Session Cumulative Results</h1>
            <p class="text-muted mb-0">Generate 2-term or 3-term cumulative subject summaries per academic session. Averages divide only by selected terms with recorded scores.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <?php if ($students && count($selectedTerms) >= 2): ?>
                <a class="btn btn-primary" href="cumulative_result_view.php?session_id=<?php echo $selectedSession; ?>&amp;class_id=<?php echo $selectedClass; ?>&amp;<?php echo $termQuery . $statusQuery; ?>&amp;all=1">
                    <i class="fas fa-print me-1"></i> Print All Class Sheets
                </a>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="term_results.php<?php echo $selectedSession ? '?session_id=' . $selectedSession : ''; ?>">
                <i class="fas fa-clipboard-check me-1"></i> Term Results
            </a>
            <a class="btn btn-outline-secondary" href="dashboard.php">
                <i class="fas fa-arrow-left me-1"></i> Admin Dashboard
            </a>
        </div>
    </header>

    <?php if (!$sessions): ?>
        <div class="alert alert-warning">No academic sessions exist yet. Create a session in Term Results &amp; Release first.</div>
    <?php else: ?>
        <form method="get" class="cu-filter mb-4" id="cumulative-filter-form">
            <div class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label class="form-label fw-semibold" for="cu-session">Academic Session</label>
                    <select class="form-select" id="cu-session" name="session_id" onchange="this.form.submit()">
                        <?php foreach ($sessions as $s): ?>
                            <option value="<?php echo (int)$s['id']; ?>" <?php echo (int)$s['id'] === $selectedSession ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($s['name']); ?><?php echo (int)$s['is_current'] === 1 ? ' (Current)' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold" for="cu-class">Class</label>
                    <select class="form-select" id="cu-class" name="class_id" onchange="this.form.submit()">
                        <?php if (!$classes): ?>
                            <option value="0">No classes with results</option>
                        <?php else: foreach ($classes as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>" <?php echo (int)$c['id'] === $selectedClass ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['name']); ?>
                            </option>
                        <?php endforeach; endif; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <span class="form-label fw-semibold d-block">Terms to Include <span class="text-muted fw-normal small">(pick any 2 or all 3)</span></span>
                    <div class="term-check-group">
                        <?php for ($t = 1; $t <= 3; $t++): $hasData = in_array($t, $availableTerms, true); ?>
                            <label class="term-check-pill">
                                <input class="form-check-input m-0" type="checkbox" name="terms[]" value="<?php echo $t; ?>" <?php echo in_array($t, $selectedTerms, true) ? 'checked' : ''; ?>>
                                <span><?php echo htmlspecialchars(cumulativeTermShortLabel($t)); ?></span>
                                <?php if ($hasData): ?>
                                    <i class="fas fa-circle text-success" style="font-size:.5rem" title="Has recorded scores"></i>
                                <?php endif; ?>
                            </label>
                        <?php endfor; ?>
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label fw-semibold" for="cu-status">Score Status</label>
                    <select class="form-select" id="cu-status" name="status">
                        <option value="all" <?php echo !$approvedOnly ? 'selected' : ''; ?>>All recorded</option>
                        <option value="approved" <?php echo $approvedOnly ? 'selected' : ''; ?>>Approved only</option>
                    </select>
                </div>
                <div class="col-md-1">
                    <button class="btn btn-primary w-100" type="submit"><i class="fas fa-filter"></i><span class="d-md-none ms-1">Apply</span></button>
                </div>
            </div>
        </form>

        <div class="alert alert-warning d-none" id="cu-client-error" role="alert">
            Please select at least 2 terms to generate a cumulative session result.
        </div>

        <?php if ($validationError): ?>
            <div class="alert alert-warning"><?php echo htmlspecialchars($validationError); ?></div>
        <?php elseif (!$classes): ?>
            <div class="alert alert-info">No classes have term result sheets in <strong><?php echo htmlspecialchars($selectedSessionName); ?></strong> yet.</div>
        <?php elseif (!$students): ?>
            <div class="alert alert-info">
                No recorded <?php echo $approvedOnly ? 'approved ' : ''; ?>scores were found for <strong><?php echo htmlspecialchars($selectedClassName); ?></strong> in <strong><?php echo htmlspecialchars($selectedSessionName); ?></strong>.
            </div>
        <?php else: ?>
            <?php if (count(array_intersect($selectedTerms, $availableTerms)) < 2): ?>
                <div class="alert alert-info d-flex align-items-center gap-2">
                    <i class="fas fa-info-circle"></i>
                    <span>
                        Currently only <strong><?php echo count(array_intersect($selectedTerms, $availableTerms)); ?></strong> of the selected terms has recorded scores for this class.
                        You can still preview the cumulative sheet now — unrecorded terms display as <strong>&ndash;</strong> and averages divide only by recorded terms.
                    </span>
                </div>
            <?php endif; ?>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2 py-3">
                    <div>
                        <strong class="text-primary"><?php echo htmlspecialchars($selectedClassName); ?></strong>
                        <span class="text-muted mx-1">&middot;</span>
                        <span><?php echo htmlspecialchars($selectedSessionName); ?></span>
                        <span class="text-muted mx-1">&middot;</span>
                        <span class="small text-muted"><?php echo implode(', ', array_map('cumulativeTermShortLabel', $selectedTerms)); ?></span>
                    </div>
                    <span class="badge bg-light text-dark border"><?php echo count($students); ?> student<?php echo count($students) === 1 ? '' : 's'; ?></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width:52px">#</th>
                                <th>Student</th>
                                <th>Admission No.</th>
                                <th>Recorded Terms</th>
                                <th class="text-center">Subjects</th>
                                <th class="text-center">Cumulative Avg</th>
                                <th class="text-center">Grade</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $i => $student): ?>
                                <tr>
                                    <td class="text-muted"><?php echo $i + 1; ?></td>
                                    <td class="fw-semibold"><?php echo htmlspecialchars($student['full_name']); ?></td>
                                    <td class="text-muted small"><?php echo htmlspecialchars($student['admission_number']); ?></td>
                                    <td>
                                        <div class="d-flex flex-wrap gap-1">
                                            <?php foreach ($selectedTerms as $t):
                                                $meta = $student['terms'][$t] ?? null;
                                                $cls = !$meta ? 'is-missing' : ($meta['approved'] ? 'is-approved' : 'is-draft');
                                                $title = !$meta ? 'No scores recorded' : ($meta['approved'] ? 'Approved' : 'Includes draft/submitted');
                                            ?>
                                                <span class="term-badge <?php echo $cls; ?>" title="<?php echo htmlspecialchars($title); ?>">T<?php echo $t; ?><?php echo $meta ? ($meta['approved'] ? ' ✓' : ' •') : ''; ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                    <td class="text-center"><?php echo (int)$student['subject_count']; ?></td>
                                    <td class="text-center fw-bold" style="font-variant-numeric:tabular-nums">
                                        <?php echo $student['overall_average'] !== null ? number_format((float)$student['overall_average'], 2) : '-'; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($student['overall_grade'] !== ''): ?>
                                            <span class="grade-pill"><?php echo htmlspecialchars($student['overall_grade']); ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <?php if ($student['has_cumulative']): ?>
                                            <a class="btn btn-sm btn-outline-primary" href="cumulative_result_view.php?student_id=<?php echo (int)$student['id']; ?>&amp;session_id=<?php echo $selectedSession; ?>&amp;class_id=<?php echo $selectedClass; ?>&amp;<?php echo $termQuery . $statusQuery; ?>">
                                                <i class="fas fa-file-alt me-1"></i> View / Print
                                            </a>
                                        <?php else: ?>
                                            <span class="small text-muted">No scores in selected terms</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>
<script>
document.getElementById('cumulative-filter-form')?.addEventListener('submit', function (e) {
    const checked = this.querySelectorAll('input[name="terms[]"]:checked').length;
    const err = document.getElementById('cu-client-error');
    if (checked < 2) {
        e.preventDefault();
        err?.classList.remove('d-none');
        window.AppNotifications?.show('Please select at least 2 terms to generate a cumulative session result.', { type: 'warning', title: 'Please check' });
    } else {
        err?.classList.add('d-none');
    }
});
</script>
<?php include '../includes/footer.php'; ?>
