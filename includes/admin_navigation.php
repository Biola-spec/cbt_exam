<?php
$currentAdminPage = basename((string)($_SERVER['PHP_SELF'] ?? ''));
$currentAdminTab = (string)($_GET['tab'] ?? 'home');
$adminNavigationItems = [
    ['add_teacher.php', '', 'Add Teacher', 'fa-user-plus'],
    ['promote_students.php', '', 'Bulk Promote Class', 'fa-level-up-alt'],
    ['class_broadsheet.php', '', 'Class Broadsheet', 'fa-table'],
    ['dashboard.php', 'performance_summary', 'Class Performance Summary', 'fa-chart-line'],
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
<div class="card admin-navigation-card" id="admin-navigation-card">
    <div class="card-header d-flex align-items-center justify-content-between gap-2">
        <h5 class="mb-0"><i class="fas fa-cogs me-2"></i>Navigation</h5>
        <button type="button" class="btn btn-sm btn-outline-secondary admin-sidebar-toggle no-print" id="admin-sidebar-toggle" aria-expanded="true" aria-controls="admin-navigation-list">
            <i class="fas fa-eye-slash" aria-hidden="true"></i>
            <span class="admin-sidebar-toggle-label">Hide</span>
        </button>
    </div>
    <div class="list-group list-group-flush" id="admin-navigation-list">
        <?php foreach ($adminNavigationItems as [$page, $tab, $label, $icon]):
            $active = $currentAdminPage === $page && ($page !== 'dashboard.php' || $currentAdminTab === $tab);
        ?>
        <a href="<?=$page?><?=($page === 'dashboard.php' && $tab !== '') ? '?tab='.rawurlencode($tab) : ''?>" class="list-group-item list-group-item-action <?=$active ? 'active' : ''?>" <?=$active ? 'aria-current="page"' : ''?>>
            <i class="fas <?=$icon?>" aria-hidden="true"></i>
            <span class="admin-nav-label"><?=$label?></span>
            <?php if ($page === 'dashboard.php' && $tab === 'results' && !empty($results_count)): ?><span class="badge bg-primary admin-nav-badge"><?= (int)$results_count ?></span><?php endif; ?>
            <?php if ($page === 'resit_requests.php' && !empty($pending_resit_count)): ?><span class="badge bg-warning text-dark admin-nav-badge"><?= (int)$pending_resit_count ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>
</div>
<script>
(() => {
    const storageKey = 'adminSidebarHidden';
    const card = document.getElementById('admin-navigation-card');
    const toggle = document.getElementById('admin-sidebar-toggle');
    if (!card || !toggle) return;
    const icon = toggle.querySelector('i');
    const label = toggle.querySelector('.admin-sidebar-toggle-label');
    const layout = card.closest('.admin-shared-layout') || card.closest('.row');

    function applyState(hidden) {
        card.classList.toggle('is-collapsed', hidden);
        if (layout) layout.classList.toggle('admin-sidebar-hidden', hidden);
        toggle.setAttribute('aria-expanded', hidden ? 'false' : 'true');
        if (icon) icon.className = hidden ? 'fas fa-bars' : 'fas fa-eye-slash';
        if (label) label.textContent = hidden ? 'Show' : 'Hide';
    }

    let initialHidden = false;
    try { initialHidden = localStorage.getItem(storageKey) === '1'; } catch (e) {}
    applyState(initialHidden);

    toggle.addEventListener('click', () => {
        const nextHidden = !card.classList.contains('is-collapsed');
        applyState(nextHidden);
        try { localStorage.setItem(storageKey, nextHidden ? '1' : '0'); } catch (e) {}
    });
})();
</script>
