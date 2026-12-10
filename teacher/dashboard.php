<?php
require_once '../config/session.php';
require_once '../config/database.php';

// Check if user is logged in and is a teacher or admin
requireLogin();
if (!in_array(getUserRole(), ['teacher', 'admin'])) {
    header('Location: ../login.php');
    exit();
}

$active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'exams';
$body_class = 'teacher-dashboard-page';
$termReleaseSummary = ['released' => 0, 'awaiting' => 0, 'not_submitted' => 0];
try {
    $termDb = getDBConnection();
    if ($termDb) {
        $termTeacherId = (int)getUserId();
        $termStmt = $termDb->prepare("SELECT
            SUM(release_status='approved') AS released,
            SUM(release_status='submitted') AS awaiting,
            SUM(release_status IN ('draft','recalled')) AS not_submitted
            FROM term_scores WHERE teacher_id=?");
        $termStmt->bind_param('i', $termTeacherId);
        $termStmt->execute();
        $termReleaseSummary = array_merge($termReleaseSummary, $termStmt->get_result()->fetch_assoc() ?: []);
        $termStmt->close();
    }
} catch (Throwable $e) {
    // Keep the existing dashboard available if the term-results tables are not installed yet.
}
$teacherClasses = [];
$hasClassDuties = getUserRole() === 'admin';
try {
    $teacherDb = getDBConnection();
    if ($teacherDb) {
        $teacherId = (int)getUserId();
        $stmt = $teacherDb->prepare('SELECT ta.class_id,c.name class_name,s.name subject_name FROM teacher_allocations ta JOIN classes c ON c.id=ta.class_id JOIN subjects s ON s.id=ta.subject_id WHERE ta.teacher_id=? ORDER BY c.name,s.name');
        $stmt->bind_param('i', $teacherId); $stmt->execute(); $rows = $stmt->get_result();
        while ($row = $rows->fetch_assoc()) {
            $id=(int)$row['class_id'];
            if (!isset($teacherClasses[$id])) $teacherClasses[$id]=['name'=>$row['class_name'],'subjects'=>[],'class_teacher'=>false,'report_signatory'=>false,'students'=>[]];
            $teacherClasses[$id]['subjects'][]=$row['subject_name'];
        }
        $stmt->close();
        $stmt = $teacherDb->prepare('SELECT cta.class_id,c.name class_name FROM class_teacher_assignments cta JOIN classes c ON c.id=cta.class_id WHERE cta.teacher_id=? ORDER BY c.name');
        $stmt->bind_param('i', $teacherId); $stmt->execute(); $rows = $stmt->get_result();
        while ($row = $rows->fetch_assoc()) {
            $id=(int)$row['class_id'];
            if (!isset($teacherClasses[$id])) $teacherClasses[$id]=['name'=>$row['class_name'],'subjects'=>[],'class_teacher'=>false,'report_signatory'=>false,'students'=>[]];
            $teacherClasses[$id]['class_teacher']=true;
            $hasClassDuties = true;
        }
        $stmt->close();
        $stmt = $teacherDb->prepare('SELECT crs.class_id,c.name class_name FROM class_report_signatories crs JOIN classes c ON c.id=crs.class_id WHERE crs.staff_id=? ORDER BY c.name');
        $stmt->bind_param('i', $teacherId); $stmt->execute(); $rows = $stmt->get_result();
        while ($row = $rows->fetch_assoc()) {
            $id=(int)$row['class_id'];
            if (!isset($teacherClasses[$id])) $teacherClasses[$id]=['name'=>$row['class_name'],'subjects'=>[],'class_teacher'=>false,'report_signatory'=>false,'students'=>[]];
            $teacherClasses[$id]['report_signatory']=true;
            $hasClassDuties = true;
        }
        $stmt->close();
        $stmt = $teacherDb->prepare("SELECT DISTINCT u.id,u.full_name,u.class_id FROM users u WHERE u.role='student' AND u.is_active=1 AND (EXISTS(SELECT 1 FROM class_teacher_assignments cta WHERE cta.class_id=u.class_id AND cta.teacher_id=?) OR EXISTS(SELECT 1 FROM teacher_allocations ta WHERE ta.class_id=u.class_id AND ta.teacher_id=?) OR EXISTS(SELECT 1 FROM class_report_signatories crs WHERE crs.class_id=u.class_id AND crs.staff_id=?)) ORDER BY u.full_name");
        $stmt->bind_param('iii', $teacherId, $teacherId, $teacherId); $stmt->execute(); $rows = $stmt->get_result();
        while ($row = $rows->fetch_assoc()) {
            $classId=(int)$row['class_id']; if(isset($teacherClasses[$classId])) $teacherClasses[$classId]['students'][]=$row;
        }
        $stmt->close();
        uasort($teacherClasses, static fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
    }
} catch (Throwable $e) {
    $teacherClasses = [];
    $hasClassDuties = getUserRole() === 'admin';
}
?>

<?php include '../includes/header.php'; ?>

<div class="dashboard-header">
    <div class="container">
        <div class="row align-items-center">
            <div class="col-md-6">
                <h1 class="dashboard-title">Teacher Dashboard</h1>
                <p class="mb-0">Manage your exams and questions</p>
                <div class="dashboard-profile-welcome">
                    <?php if (!empty($user_photo)): ?><img src="<?php echo htmlspecialchars($user_photo); ?>" alt="<?php echo htmlspecialchars(getUserName()); ?> passport photograph" class="dashboard-profile-photo" onerror="this.hidden=true"><?php endif; ?>
                    <span>Signed in as <strong><?php echo htmlspecialchars(getUserName()); ?></strong></span>
                </div>
            </div>
            <div class="col-md-6 text-md-end">
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0">
                        <li class="breadcrumb-item"><a href="home.php">Home</a></li>
                        <li class="breadcrumb-item active" aria-current="page">
                            <?php 
                            switch ($active_tab) {
                                case 'exams': echo 'My Exams'; break;
                                case 'results': echo 'Exam Results'; break;
                                case 'performance_summary': echo 'Class Performance Summary'; break;
                                default: echo 'Dashboard';
                            }
                            ?>
                        </li>
                    </ol>
                </nav>
            </div>
        </div>
    </div>
</div>

<style>
.teacher-assignments{border:1px solid #e5ebf4;border-radius:18px;box-shadow:0 8px 24px rgba(31,54,88,.06)}
.teacher-assignments>.card-header{border-bottom:1px solid #edf1f7;border-radius:18px 18px 0 0;padding:.85rem 1rem}
.teacher-class-card{height:100%;padding:1rem;border:1px solid #e4eaf3;border-radius:15px;background:linear-gradient(145deg,#fff 45%,#f7faff);transition:transform .18s ease,box-shadow .18s ease,border-color .18s ease}
.teacher-class-card:hover{transform:translateY(-2px);border-color:#c9d9f0;box-shadow:0 9px 20px rgba(36,72,120,.09)}
.teacher-class-icon{display:grid;width:38px;height:38px;place-items:center;border-radius:12px;background:#edf4ff;color:#2863b5}
.teacher-subject-chip{display:inline-flex;margin:.15rem .15rem .15rem 0;padding:.22rem .55rem;border-radius:999px;background:#edf4ff;color:#385b89;font-size:.75rem;font-weight:650}
.teacher-roster-modal .modal-content{overflow:hidden;border:0;border-radius:20px;box-shadow:0 24px 70px rgba(20,40,70,.2)}
.teacher-roster-modal .modal-header{padding:1.25rem 1.4rem;border:0;background:linear-gradient(120deg,#174a8b,#347cce);color:#fff}
.teacher-roster-modal .btn-close{filter:invert(1) grayscale(1) brightness(2)}
.teacher-roster-modal .modal-body{padding:1.25rem 1.4rem}
@media(prefers-reduced-motion:reduce){.teacher-class-card{transition:none}.teacher-class-card:hover{transform:none}}
</style>
<div class="container mt-3">
    <section class="card teacher-assignments">
        <div class="card-header bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div><h2 class="h6 mb-0 fw-bold"><i class="fas fa-chalkboard me-2 text-primary"></i>My Classes and Subjects</h2><div class="small text-muted mt-1">Your assigned classes, subjects, and pupil rosters</div></div>
            <?php if ($hasClassDuties): ?><a class="btn btn-sm btn-outline-primary" href="class_duties.php">Class duties</a><?php endif; ?>
        </div>
        <div class="card-body p-3">
            <?php if (!$teacherClasses): ?>
                <div class="text-muted">No classes or subjects are currently assigned to you.</div>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($teacherClasses as $class): ?>
                        <div class="col-md-6 col-xl-4">
                            <article class="teacher-class-card">
                                <div class="d-flex align-items-center gap-2 mb-3">
                                    <div class="teacher-class-icon"><i class="fas fa-users" aria-hidden="true"></i></div>
                                    <div class="flex-grow-1"><h3 class="h6 fw-bold mb-0"><?=htmlspecialchars($class['name'])?></h3><div class="small text-muted">Class assignment</div></div>
                                    <?php if ($class['class_teacher']): ?><span class="badge rounded-pill bg-success-subtle text-success">Class teacher</span><?php endif; ?>
                                    <?php if ($class['report_signatory']): ?><span class="badge rounded-pill bg-primary-subtle text-primary">Report signatory</span><?php endif; ?>
                                </div>
                                <div class="small text-muted mb-2">Assigned subjects</div>
                                <div class="mb-3"><?php if($class['subjects']): foreach(array_unique($class['subjects']) as $subject): ?><span class="teacher-subject-chip"><?=htmlspecialchars($subject)?></span><?php endforeach; else: ?><span class="small text-muted">Class teacher assignment</span><?php endif; ?></div>
                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#teacherClassRosterModal" data-class-name="<?=htmlspecialchars($class['name'],ENT_QUOTES)?>" data-roster="<?=htmlspecialchars(json_encode(array_column($class['students'],'full_name'),JSON_INVALID_UTF8_SUBSTITUTE),ENT_QUOTES)?>"><i class="fas fa-user-group me-1"></i>View students <span class="badge bg-primary ms-1"><?=count($class['students'])?></span></button>
                            </article>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<div class="modal fade teacher-roster-modal" id="teacherClassRosterModal" tabindex="-1" aria-labelledby="teacherRosterTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><div><div class="small text-white-50">Class roster</div><h2 class="modal-title h5 mb-0" id="teacherRosterTitle">Students</h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body"><div class="d-flex justify-content-between align-items-center gap-2 mb-3"><span class="small text-muted" id="teacherRosterCount"></span><input type="search" class="form-control form-control-sm" id="teacherRosterSearch" placeholder="Search students" style="max-width:220px" aria-label="Search students"></div><div class="list-group list-group-flush" id="teacherRosterList"></div><div class="text-center text-muted py-4 d-none" id="teacherRosterEmpty">No students are enrolled in this class yet.</div></div>
        </div>
    </div>
</div>
<script>
(()=>{
 const modal=document.getElementById('teacherClassRosterModal');if(!modal)return;
 const title=document.getElementById('teacherRosterTitle'),count=document.getElementById('teacherRosterCount'),search=document.getElementById('teacherRosterSearch'),list=document.getElementById('teacherRosterList'),empty=document.getElementById('teacherRosterEmpty');let names=[];
 function render(){const query=search.value.trim().toLocaleLowerCase();const filtered=names.filter(name=>name.toLocaleLowerCase().includes(query));list.replaceChildren();filtered.forEach((name,index)=>{const item=document.createElement('div');item.className='list-group-item d-flex align-items-center gap-3 px-0';const number=document.createElement('span');number.className='badge rounded-pill bg-light text-primary';number.textContent=String(index+1);const text=document.createElement('span');text.className='fw-semibold';text.textContent=name;item.append(number,text);list.append(item);});empty.classList.toggle('d-none',filtered.length>0);count.textContent=`${filtered.length} of ${names.length} students`;}
 modal.addEventListener('show.bs.modal',event=>{const button=event.relatedTarget;title.textContent=button.dataset.className+' students';try{names=JSON.parse(button.dataset.roster||'[]');}catch(error){names=[];}search.value='';render();});
 search.addEventListener('input',render);
})();
</script>

<div class="container mt-3">
    <div class="alert alert-light border d-flex justify-content-between align-items-center flex-wrap gap-2 mb-0">
        <div><strong>Term result updates</strong><div class="small text-muted">
            <?php echo (int)$termReleaseSummary['released']; ?> released by admin ·
            <?php echo (int)$termReleaseSummary['awaiting']; ?> awaiting admin release ·
            <?php echo (int)$termReleaseSummary['not_submitted']; ?> not submitted or recalled
        </div></div>
        <a class="btn btn-sm btn-outline-primary" href="term_scores.php"><i class="fas fa-clipboard-list me-1"></i> Open score sheets</a>
        <a class="btn btn-sm btn-outline-primary" href="early_years.php"><i class="fas fa-child me-1"></i> Early Years reports</a>
    </div>
</div>

<div class="row">
    <div class="col-md-3">
        <div class="card shadow-sm">
            <div class="card-header">
                <h5 class="mb-0"><i class="fas fa-cogs me-2"></i> Navigation</h5>
            </div>
            <div class="list-group list-group-flush">
                <a href="dashboard.php?tab=exams" class="list-group-item list-group-item-action <?php echo $active_tab === 'exams' ? 'active' : ''; ?>">
                    <i class="fas fa-file-alt me-2"></i> My Exams
                </a>
                <a href="entrance_exams.php" class="list-group-item list-group-item-action">
                    <i class="fas fa-user-graduate me-2"></i> Entrance Exams
                </a>
                <a href="dashboard.php?tab=results" class="list-group-item list-group-item-action <?php echo $active_tab === 'results' ? 'active' : ''; ?>">
                    <i class="fas fa-chart-bar me-2"></i> Exam Results
                </a>
                <a href="term_scores.php" class="list-group-item list-group-item-action">
                    <i class="fas fa-edit me-2"></i> Enter Term Scores
                </a>
                <?php if ($hasClassDuties): ?><a href="class_score_review.php" class="list-group-item list-group-item-action">
                    <i class="fas fa-clipboard-check me-2"></i> Class Score Review
                </a><?php endif; ?>
                <?php if ($hasClassDuties): ?><a href="class_duties.php" class="list-group-item list-group-item-action">
                    <i class="fas fa-calendar-check me-2"></i> Class Duties
                </a><?php endif; ?>
                <a href="dashboard.php?tab=performance_summary" class="list-group-item list-group-item-action <?php echo $active_tab === 'performance_summary' ? 'active' : ''; ?>">
                    <i class="fas fa-chart-line me-2"></i> Class Performance Summary
                </a>
                <a href="student_broadsheet.php" class="list-group-item list-group-item-action">
                    <i class="fas fa-table me-2"></i> Student Broadsheet
                </a>
            </div>
        </div>
    </div>
    
    <div class="col-md-9">
        <div class="card shadow-sm fade-in">
            <div class="card-header">
                <h4 class="mb-0">
                    <?php 
                    switch ($active_tab) {
                        case 'exams': echo '<i class="fas fa-file-alt me-2"></i> My Exams'; break;
                        case 'results': echo '<i class="fas fa-chart-bar me-2"></i> Exam Results'; break;
                        case 'performance_summary': echo '<i class="fas fa-chart-line me-2"></i> Class Performance Summary'; break;
                        default: echo '<i class="fas fa-tachometer-alt me-2"></i> Dashboard';
                    }
                    ?>
                </h4>
            </div>
            <div class="card-body">
                <?php
                if ($active_tab == 'exams'):
                    // Fetch the exams allocated to this teacher (not created by them)
                    $exams = [];
                    try {
                        $conn = getDBConnection();
                        // Get the current user ID and store in a variable to avoid pass by reference error
                        $current_user_id = getUserId();
                        // Get exams that are allocated to this teacher through teacher_allocations table
                        $resitTeacherAccess = getUserRole() === 'admin' ? '1=1' : 'ta.teacher_id IS NOT NULL';
                        $stmt = $conn->prepare("SELECT DISTINCT e.id, e.title, e.academic_session, e.result_term, e.result_session_id, session.name AS result_session_name, e.is_published, e.created_at 
                                              FROM exams e
                                              JOIN exam_subjects es ON e.id = es.exam_id
                                              LEFT JOIN teacher_allocations ta ON es.class_id = ta.class_id AND es.subject_id = ta.subject_id AND ta.teacher_id = ?
                                              LEFT JOIN academic_sessions session ON session.id = e.result_session_id
                                              WHERE {$resitTeacherAccess}
                                                AND (NOT EXISTS (SELECT 1 FROM resit_requests group_check WHERE group_check.resit_exam_subject_id=es.id OR group_check.legacy_resit_exam_subject_id=es.id)
                                                     OR EXISTS (SELECT 1 FROM resit_requests approved_member WHERE approved_member.resit_exam_subject_id=es.id AND approved_member.status='approved'))
                                                AND NOT EXISTS (SELECT 1 FROM entrance_exams ee WHERE ee.exam_subject_id=es.id)
                                              ORDER BY e.created_at DESC");
                        $stmt->bind_param("i", $current_user_id);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        while ($row = $result->fetch_assoc()) {
                            $exams[] = $row;
                        }
                        $stmt->close();
                    } catch (Exception $e) {
                        // Handle error silently
                    }
                    ?>
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white border-0">
                            <h5 class="mb-0"><i class="fas fa-file-alt text-primary me-2"></i>My Exams</h5>
                        </div>
                        <div class="card-body">
                            <?php if (count($exams) > 0): ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle teacher-exams-table">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Exam Title</th>
                                                <th>Session</th>
                                                <th>Term</th>
                                                <th>Created</th>
                                                <th>Status</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($exams as $exam): ?>
                                                <tr>
                                                    <td data-label="Exam Title" class="teacher-exam-title-cell">
                                                        <strong class="teacher-exam-title"><?php echo htmlspecialchars($exam['title']); ?></strong>
                                                    </td>
                                                    <td data-label="Session" class="teacher-exam-session"><?php echo htmlspecialchars($exam['result_session_name'] ?: ($exam['academic_session'] ?? '—')); ?></td>
                                                    <td data-label="Term" class="teacher-exam-term"><?php
                                                        $termLabels = [1 => 'First term', 2 => '2nd Term', 3 => '3rd Term'];
                                                        $termValue = (int)($exam['result_term'] ?? 0);
                                                        echo htmlspecialchars($termLabels[$termValue] ?? '—');
                                                    ?></td>
                                                    <td data-label="Created"><?php echo date('M j, Y', strtotime($exam['created_at'])); ?></td>
                                                    <td data-label="Status">
                                                        <?php if ($exam['is_published']): ?>
                                                            <span class="badge bg-success">Published</span>
                                                        <?php else: ?>
                                                            <span class="badge bg-secondary">Draft</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td data-label="Actions" class="teacher-exam-actions">
                                                        <a href="my_exams.php?exam_id=<?php echo $exam['id']; ?>" class="btn btn-primary btn-sm">
                                                            <i class="fas fa-edit me-1"></i>Manage
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-5">
                                    <i class="fas fa-file-alt fa-3x text-muted mb-3"></i>
                                    <p class="text-muted">No exams allocated to you yet.</p>
                                    <p class="text-muted">Please contact your administrator to assign exams to your classes and subjects.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- Import Questions Help Card -->
                    <div class="card border-0 shadow-sm mt-4">
                        <div class="card-header bg-white border-0">
                            <h5 class="mb-0"><i class="fas fa-question-circle text-primary me-2"></i>Need Help Importing Questions?</h5>
                        </div>
                        <div class="card-body">
                            <p>Download our sample questions file to see the correct format for importing questions:</p>
                            <a href="../sample_questions.txt" class="btn btn-success" download>
                                <i class="fas fa-download me-1"></i>Download Sample Questions File
                            </a>
                            <p class="mt-3 mb-0"><small class="text-muted">The file shows the correct format for importing multiple-choice questions with answers.</small></p>
                        </div>
                    </div>
                <?php elseif ($active_tab == 'results'): ?>
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white border-0">
                            <h5 class="mb-0"><i class="fas fa-chart-bar text-primary me-2"></i>Exam Results</h5>
                        </div>
                        <div class="card-body">
                            <?php 
                            $included_from_dashboard = true;
                            include 'exam_results.php'; 
                            ?>
                        </div>
                    </div>
                <?php elseif ($active_tab == 'performance_summary'): ?>
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white border-0">
                            <h5 class="mb-0"><i class="fas fa-chart-line text-primary me-2"></i>Class Performance Summary</h5>
                        </div>
                        <div class="card-body">
                            <?php 
                            $included_from_dashboard = true;
                            include 'class_performance_summary.php'; 
                            ?>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="animate-fade-in text-center py-4">
                        <div class="mb-4">
                            <div class="d-inline-flex align-items-center justify-content-center bg-primary-soft rounded-circle mb-3" style="width: 80px; height: 80px;">
                                <i class="fas fa-chalkboard-teacher fa-2x text-primary"></i>
                            </div>
                            <h3 class="fw-800">Welcome Back, <?php echo explode(' ', getUserName())[0]; ?>!</h3>
                            <p class="text-muted">You have full access to your assigned academic modules</p>
                        </div>
                        
                        <div class="row g-4 mt-2">
                            <div class="col-md-4">
                                <a href="dashboard.php?tab=exams" class="card h-100 border-0 shadow-sm text-decoration-none hover-lift">
                                    <div class="card-body p-4">
                                        <div class="stat-icon bg-primary-soft text-primary mb-3">
                                            <i class="fas fa-file-alt"></i>
                                        </div>
                                        <h5 class="fw-bold text-dark">My Exams</h5>
                                        <p class="small text-muted mb-0">Manage questions and configurations for your exams</p>
                                    </div>
                                </a>
                            </div>
                            <div class="col-md-4">
                                <a href="dashboard.php?tab=results" class="card h-100 border-0 shadow-sm text-decoration-none hover-lift">
                                    <div class="card-body p-4">
                                        <div class="stat-icon bg-success-soft text-success mb-3">
                                            <i class="fas fa-chart-bar"></i>
                                        </div>
                                        <h5 class="fw-bold text-dark">Exam Results</h5>
                                        <p class="small text-muted mb-0">Review student scores and individual attempt details</p>
                                    </div>
                                </a>
                            </div>
                            <div class="col-md-4">
                                <a href="dashboard.php?tab=performance_summary" class="card h-100 border-0 shadow-sm text-decoration-none hover-lift">
                                    <div class="card-body p-4">
                                        <div class="stat-icon bg-info-soft text-info mb-3">
                                            <i class="fas fa-chart-line"></i>
                                        </div>
                                        <h5 class="fw-bold text-dark">Performance</h5>
                                        <p class="small text-muted mb-0">View aggregate class performance summaries</p>
                                    </div>
                                </a>
                            </div>
                            <?php if ($hasClassDuties): ?><div class="col-md-4">
                                <a href="class_duties.php" class="card h-100 border-0 shadow-sm text-decoration-none hover-lift">
                                    <div class="card-body p-4">
                                        <div class="stat-icon bg-success-soft text-success mb-3"><i class="fas fa-calendar-check"></i></div>
                                        <h5 class="fw-bold text-dark">Class Duties</h5>
                                        <p class="small text-muted mb-0">Take daily attendance and write term remarks for assigned classes</p>
                                    </div>
                                </a>
                            </div><?php endif; ?>
                            <div class="col-md-4">
                                <a href="student_broadsheet.php" class="card h-100 border-0 shadow-sm text-decoration-none hover-lift">
                                    <div class="card-body p-4">
                                        <div class="stat-icon bg-warning-soft text-warning mb-3">
                                            <i class="fas fa-table"></i>
                                        </div>
                                        <h5 class="fw-bold text-dark">Student Broadsheet</h5>
                                        <p class="small text-muted mb-0">View each student’s score for an assigned subject</p>
                                    </div>
                                </a>
                            </div>
                        </div>

                        <div class="mt-4">
                            <?php
                            $calendar_widget_id = 'teacher_home_calendar';
                            $show_dropdown_toggle = true;
                            $calendar_collapsed_default = true;
                            include '../includes/school_calendar.php';
                            ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include '../includes/footer.php'; ?>
