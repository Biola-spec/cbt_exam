    <?php if (empty($show_admin_sidebar)): ?></div> <!-- End container --><?php endif; ?>

    <footer>
        <div class="container text-center">
            <p class="mb-0">&copy; 2025 <span class="school-name-full"><?php echo htmlspecialchars(getSchoolName()); ?></span><span class="school-name-mobile">FAMAIIS</span>. All rights reserved.</p>
            <p class="mb-0 text-muted"><small>Developed By Ahmad Abiola</small></p>
        </div>
    </footer>
    <?php if (!empty($show_admin_sidebar)): ?></div></div><?php endif; ?>

    <?php $defer_public_exam_scripts = function_exists('isPublicExamSession') && isPublicExamSession(); ?>
    <script <?php echo $defer_public_exam_scripts ? 'defer' : ''; ?> src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo $base_url; ?>assets/js/system-notifications.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/system-notifications.js'); ?>"></script>
    <!-- CKEditor Math Plugin JS (Kept Katex in case of other formula dependencies) -->
    <script <?php echo $defer_public_exam_scripts ? 'defer' : ''; ?> src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.js"></script>
    <script <?php echo $defer_public_exam_scripts ? 'defer' : ''; ?> src="<?php echo $base_url; ?>assets/js/main.js"></script>
    <?php
    $pwa_push_public_key = '';
    if (isLoggedIn() && getUserRole() === 'student') {
        $pwa_config = require __DIR__ . '/../config/push.php';
        $pwa_push_public_key = (string)($pwa_config['public_key'] ?? '');
    }
    ?>
    <script>window.FAMA_PWA = <?php echo json_encode(['baseUrl' => $base_url, 'loggedInStudent' => isLoggedIn() && getUserRole() === 'student', 'pushPublicKey' => $pwa_push_public_key], JSON_UNESCAPED_SLASHES); ?>;</script>
    <?php $pwa_script_path = __DIR__ . '/../assets/js/pwa.js'; ?>
    <script defer src="<?php echo $base_url; ?>assets/js/pwa.js?v=<?php echo is_file($pwa_script_path) ? filemtime($pwa_script_path) : '1'; ?>"></script>
    <?php if (isLoggedIn() && getUserRole() === 'student'): ?><script defer src="<?php echo $base_url; ?>assets/js/student-notifications.js"></script><?php endif; ?>
</body>
</html>
