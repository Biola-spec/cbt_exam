<?php
$currentAdminPage = basename((string)($_SERVER['PHP_SELF'] ?? ''));
$currentAdminTab = (string)($_GET['tab'] ?? 'home');
$adminNavigationItems = [
    ['add_teacher.php', '', 'Add Teacher', 'fa-user-plus'],
    ['dashboard.php', 'performance_summary', 'Class Performance Summary', 'fa-chart-line'],
    ['promote_students.php', '', 'Bulk Promote Class', 'fa-level-up-alt'],
    ['dashboard.php', 'classes', 'Classes', 'fa-book'],
    ['cumulative_results.php', '', 'Cumulative Results', 'fa-layer-group'],
    ['early_years.php', '', 'Early Years Reports', 'fa-child'],
    ['entrance_admissions.php', '', 'Entrance admissions', 'fa-user-check'],
    ['dashboard.php', 'exams', 'Exam Management', 'fa-file-alt'],
    ['dashboard.php', 'results', 'Exam Results', 'fa-chart-bar'],
    ['family_access.php', '', 'Family Access Codes', 'fa-users'],
    ['dashboard.php', 'grades', 'Grade Settings', 'fa-sliders-h'],
    ['dashboard.php', 'home', 'Overview', 'fa-house'],
    ['report_card_settings.php', '', 'Report Card Settings', 'fa-star-half-alt'],
    ['resit_requests.php', '', 'Resit Requests', 'fa-clipboard-check'],
    ['dashboard.php', 'school', 'School Settings', 'fa-cog'],
    ['dashboard.php', 'students', 'Students', 'fa-user-graduate'],
    ['dashboard.php', 'subjects', 'Subjects', 'fa-book-open'],
    ['dashboard.php', 'teachers', 'Teacher Allocation', 'fa-chalkboard-teacher'],
    ['dashboard.php', 'teacher_stats', 'Teacher Statistics', 'fa-chart-pie'],
    ['term_results.php', '', 'Term Results &amp; Release', 'fa-clipboard-check'],
    ['view_questions.php', '', 'View Questions', 'fa-question-circle'],
];
?>
<div class="card admin-navigation-card">
    <div class="card-header"><h5 class="mb-0"><i class="fas fa-cogs me-2"></i>Navigation</h5></div>
    <div class="list-group list-group-flush">
        <?php foreach ($adminNavigationItems as [$page, $tab, $label, $icon]):
            $active = $currentAdminPage === $page && ($page !== 'dashboard.php' || $currentAdminTab === $tab);
        ?>
        <a href="<?=$page?><?=($page === 'dashboard.php' && $tab !== '') ? '?tab='.rawurlencode($tab) : ''?>" class="list-group-item list-group-item-action <?=$active ? 'active' : ''?>" <?=$active ? 'aria-current="page"' : ''?>>
            <i class="fas <?=$icon?> me-2"></i><?=$label?>
            <?php if ($page === 'dashboard.php' && $tab === 'results' && !empty($results_count)): ?><span class="badge bg-primary float-end"><?= (int)$results_count ?></span><?php endif; ?>
            <?php if ($page === 'resit_requests.php' && !empty($pending_resit_count)): ?><span class="badge bg-warning text-dark float-end"><?= (int)$pending_resit_count ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>
</div>
