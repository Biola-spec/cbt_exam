<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#193b73">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="FAMAIIS">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <title><?php echo htmlspecialchars(getSchoolName()); ?></title>
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Source+Sans+3:ital,wght@0,400;0,500;0,600;0,700;1,400&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" media="print" onload="this.media='all'">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet" media="print" onload="this.media='all'">
    <!-- CKEditor Math Plugin CSS -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.css" media="print" onload="this.media='all'">
    <noscript>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&family=Source+Sans+3:ital,wght@0,400;0,500;0,600;0,700;1,400&display=swap" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.css">
    </noscript>
    
    <?php
    // Determine the base URL dynamically to ensure assets load properly from subdirectories
    $base_url = '';
    $current_dir = dirname($_SERVER['PHP_SELF']);
    if (strpos($current_dir, '/admin') !== false || strpos($current_dir, '/teacher') !== false || strpos($current_dir, '/student') !== false || strpos($current_dir, '/early_years') !== false) {
        $base_url = '../';
    }
    ?>
    <link rel="manifest" href="<?php echo $base_url; ?>manifest.webmanifest">
    <link rel="apple-touch-icon" href="<?php echo $base_url; ?>assets/pwa/icon-192.png">
    <link rel="stylesheet" href="<?php echo $base_url; ?>assets/css/pwa-notifications.css">
    <link href="<?php echo $base_url; ?>assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/style.css'); ?>" rel="stylesheet">
    <link href="<?php echo $base_url; ?>assets/css/system-notifications.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/system-notifications.css'); ?>" rel="stylesheet">
    <style>
        .user-profile-photo { width: 32px; height: 32px; object-fit: cover; border-radius: 50%; }
        .dashboard-profile-photo { width: 52px; height: 52px; object-fit: cover; border-radius: 50%; border: 2px solid rgba(255,255,255,.8); background: #e8eef8; }
        .dashboard-profile-welcome { display: inline-flex; align-items: center; gap: .75rem; margin-top: .75rem; }
        .school-name-mobile { display: none; }
        @media (max-width: 991.98px) { .user-profile-photo { width: 28px; height: 28px; } }
        @media (max-width: 767.98px) { .school-name-full { display: none; } .school-name-mobile { display: inline; } .navbar-brand { max-width: calc(100% - 4.5rem); overflow: hidden; white-space: nowrap; text-overflow: ellipsis; } }
    </style>
    <?php if (isLoggedIn() && getUserRole() === 'admin' && basename((string)($_SERVER['PHP_SELF'] ?? '')) !== 'dashboard.php'): ?>
    <style>
        .admin-shared-layout{display:flex;align-items:flex-start;gap:1.25rem;min-height:calc(100vh - 60px);padding:1.25rem;background:#f8f9fa}
        .admin-shared-sidebar{position:sticky;top:1rem;flex:0 0 258px;width:258px}
        .admin-shared-content{flex:1;min-width:0}
        .admin-navigation-card{overflow:hidden;border:1px solid #e0eaf1;border-radius:11px;box-shadow:0 3px 12px rgba(16,42,67,.04)}
        .admin-navigation-card .card-header{background:#fff;border-bottom:1px solid #e0eaf1;padding:.8rem 1rem}
        .admin-navigation-card .list-group{padding:.4rem}
        .admin-navigation-card .list-group-item{margin:2px 0;padding:.58rem .62rem;border:0;border-radius:7px!important;color:#405a70;font-size:.84rem;font-weight:580;line-height:1.4;transition:color .16s ease,background .16s ease,transform .16s ease}
        .admin-navigation-card .list-group-item i{width:1.2rem;color:#6b8ca4;text-align:center}
        .admin-navigation-card .list-group-item:hover{color:var(--brand-navy);background:var(--brand-sky-soft)}
        .admin-navigation-card .list-group-item.active{background:var(--brand-navy);border-color:var(--brand-navy);color:#fff;font-weight:720;box-shadow:0 4px 10px rgba(11,37,69,.12)}
        .admin-navigation-card .list-group-item.active i{color:var(--brand-sky-bright)}
        .admin-navigation-card .list-group-item .badge{font-size:.72rem}
        @media(max-width:767.98px){.admin-shared-layout{display:block;padding:.75rem}.admin-shared-sidebar{position:static;width:auto;margin-bottom:1rem}.admin-shared-content>.container{max-width:100%}}
        @media(max-width:420px){.admin-navigation-card .list-group-item{padding:.6rem .48rem;font-size:.81rem}}
    </style>
    <?php endif; ?>
</head>
<body class="<?php echo isset($body_class) ? htmlspecialchars($body_class) : ''; ?>">
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center" href="<?php echo $base_url; ?>index.php">
                <?php
                $school_logo = getSchoolLogo();
                if (!empty($school_logo)) {
                    $logo_path = str_replace('\\', '/', trim($school_logo));
                    if (!preg_match('~^(?:https?:)?//~i', $logo_path)) {
                        while (strpos($logo_path, '../') === 0) $logo_path = substr($logo_path, 3);
                        $logo_file = __DIR__ . '/../' . ltrim($logo_path, '/');
                        if (is_file($logo_file)) {
                            $logo_src = (strpos($logo_path, '/') === 0 ? '' : $base_url) . ltrim($logo_path, '/');
                            echo '<img src="' . htmlspecialchars($logo_src, ENT_QUOTES) . '" alt="Logo" style="height: 30px; margin-right: 10px;">';
                        }
                    } else {
                        echo '<img src="' . htmlspecialchars($logo_path, ENT_QUOTES) . '" alt="Logo" style="height: 30px; margin-right: 10px;">';
                    }
                }
                echo '<span class="school-name-full">' . htmlspecialchars(getSchoolName()) . '</span><span class="school-name-mobile">FAMAIIS</span>';
                ?>
            </a>
            
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <?php if (isLoggedIn()): ?>
                        <?php
                        // The session stores identity only; load the current profile photo from the users table.
                        $user_photo = '';
                        $is_default_user_photo = false;
                        if (getUserId()) {
                            require_once __DIR__ . '/../config/database.php';
                            $photo_db = getDBConnection();
                            if ($photo_db) {
                                $photo_stmt = $photo_db->prepare('SELECT passport FROM users WHERE id = ? LIMIT 1');
                                if ($photo_stmt) {
                                    $photo_user_id = (int)getUserId();
                                    $photo_stmt->bind_param('i', $photo_user_id);
                                    $photo_stmt->execute();
                                    $photo_row = $photo_stmt->get_result()->fetch_assoc();
                                    $photo_stmt->close();
                                    if (!empty($photo_row['passport'])) {
                                        $stored_photo = str_replace('\\', '/', trim($photo_row['passport']));
                                        while (strpos($stored_photo, '../') === 0) $stored_photo = substr($stored_photo, 3);
                                        if (strpos($stored_photo, 'uploads/') === 0 && is_file(__DIR__ . '/../' . $stored_photo)) {
                                            $user_photo = $base_url . $stored_photo;
                                        }
                                    }
                                }
                            }
                        }
                        if ($user_photo === '' && getUserRole() === 'student') {
                            $user_photo = $base_url . 'assets/images/default-passport.png';
                            $is_default_user_photo = true;
                        }
                        ?>
                        <?php if (getUserRole() === 'admin'): ?>
                            <li class="nav-item">
                                <a class="nav-link" href="<?php echo $base_url; ?>admin/dashboard.php">Admin Dashboard</a>
                            </li>
                            <li class="nav-item"><a class="nav-link" href="<?php echo $base_url; ?>admin/notifications.php">Send notice</a></li>
                        <?php elseif (getUserRole() === 'teacher'): ?>
                            <li class="nav-item">
                                <a class="nav-link" href="<?php echo $base_url; ?>teacher/dashboard.php">Teacher Dashboard</a>
                            </li>
                        <?php elseif (getUserRole() === 'student'): ?>
                            <li class="nav-item">
                                <a class="nav-link" href="<?php echo $base_url; ?>student/dashboard.php">Student Dashboard</a>
                            </li>
                        <?php endif; ?>
                        <?php if (($_SESSION['role'] ?? null) === 'admin_teacher'): ?>
                            <li class="nav-item">
                                <a class="nav-link" href="<?php echo $base_url; ?>portal_switch.php?portal=<?php echo getUserRole() === 'admin' ? 'teacher' : 'admin'; ?>">
                                    Switch to <?php echo getUserRole() === 'admin' ? 'Teacher' : 'Admin'; ?> Portal
                                </a>
                            </li>
                        <?php endif; ?>
                        
                        <li class="nav-item d-lg-none">
                            <span class="nav-link text-light border-bottom pb-2 mb-2 d-flex align-items-center gap-2">
                                <?php if ($user_photo): ?><img src="<?php echo htmlspecialchars($user_photo); ?>" alt="Profile photo" class="user-profile-photo"<?php echo $is_default_user_photo ? ' style="object-fit:contain;background:#fff;padding:2px"' : ''; ?> onerror="this.hidden=true"><?php endif; ?>
                                <?php echo htmlspecialchars(getUserName()); ?>
                            </span>
                        </li>
                        <li class="nav-item">
                            <span class="nav-link text-light border-start ms-2 ps-3 d-none d-lg-inline-flex align-items-center gap-2">
                                <?php if ($user_photo): ?><img src="<?php echo htmlspecialchars($user_photo); ?>" alt="Profile photo" class="user-profile-photo"<?php echo $is_default_user_photo ? ' style="object-fit:contain;background:#fff;padding:2px"' : ''; ?> onerror="this.hidden=true"><?php endif; ?>
                                <?php echo htmlspecialchars(getUserName()); ?>
                            </span>
                        </li>
                        <li class="nav-item">
                            <button type="button" class="btn btn-sm btn-outline-light mt-1 me-lg-2" id="pwa-install-button" hidden>Install app</button>
                        </li>
                        <?php if (getUserRole() === 'student'): ?>
                        <li class="nav-item dropdown" id="student-notification-root">
                            <button class="btn btn-sm btn-outline-light mt-1 me-lg-2 dropdown-toggle" id="student-notification-toggle" data-bs-toggle="dropdown" aria-expanded="false" type="button">
                                <i class="fa-regular fa-bell"></i> Alerts <span class="badge bg-danger" id="student-notification-count" hidden>0</span>
                            </button>
                            <div class="dropdown-menu dropdown-menu-end p-3 student-notification-menu" aria-labelledby="student-notification-toggle">
                                <div class="d-flex justify-content-between align-items-center mb-2"><strong>Notifications</strong><button class="btn btn-sm btn-link p-0" type="button" id="student-notification-read-all">Mark all read</button></div>
                                <div id="student-notification-list" aria-live="polite"><p class="text-muted small mb-0">Loading…</p></div>
                                <hr class="my-2">
                                <div class="d-flex gap-2 flex-wrap">
                                    <button class="btn btn-sm btn-primary" type="button" id="student-notification-enable">Enable alerts</button>
                                    <button class="btn btn-sm btn-outline-secondary" type="button" id="student-notification-sound" aria-pressed="false">Sound: off</button>
                                </div>
                                <small class="text-muted d-block mt-2" id="student-notification-status">Alerts appear here while the site is open.</small>
                            </div>
                        </li>
                        <?php endif; ?>
                        <li class="nav-item">
                            <form method="POST" action="<?php echo $base_url; ?>logout.php" class="d-block d-lg-inline">
                                <button type="submit" class="btn btn-link nav-link text-danger border-0 w-100 text-start text-lg-center" style="text-decoration: none;">
                                    <i class="fas fa-sign-out-alt me-2 d-lg-none"></i>Logout
                                </button>
                            </form>
                        </li>
                    <?php else: ?>
                        <li class="nav-item"><button type="button" class="btn btn-sm btn-outline-light mt-1 me-lg-2" id="pwa-install-button" hidden>Install app</button></li>
                        <li class="nav-item">
                            <a class="nav-link" href="<?php echo $base_url; ?>login.php">Login</a>
                        </li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </nav>
    <?php
    $show_admin_sidebar = isLoggedIn() && getUserRole() === 'admin'
        && strpos(str_replace('\\', '/', (string)($_SERVER['PHP_SELF'] ?? '')), '/admin/') !== false
        && basename((string)($_SERVER['PHP_SELF'] ?? '')) !== 'dashboard.php';
    if ($show_admin_sidebar):
    ?>
    <div class="admin-shared-layout">
        <aside class="admin-shared-sidebar"><?php include __DIR__ . '/admin_navigation.php'; ?></aside>
        <div class="admin-shared-content">
    <?php else: ?>
    <div class="container mt-4">
    <?php endif; ?>
