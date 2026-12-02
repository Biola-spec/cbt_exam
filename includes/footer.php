    </div> <!-- End container -->

    <footer>
        <div class="container text-center">
            <p class="mb-0">&copy; 2025 <?php echo htmlspecialchars(getSchoolName()); ?>. All rights reserved.</p>
            <p class="mb-0 text-muted"><small>Developed By Ahmad Abiola</small></p>
        </div>
    </footer>

    <?php $defer_public_exam_scripts = function_exists('isPublicExamSession') && isPublicExamSession(); ?>
    <script <?php echo $defer_public_exam_scripts ? 'defer' : ''; ?> src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- CKEditor Math Plugin JS (Kept Katex in case of other formula dependencies) -->
    <script <?php echo $defer_public_exam_scripts ? 'defer' : ''; ?> src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.js"></script>
    <script <?php echo $defer_public_exam_scripts ? 'defer' : ''; ?> src="<?php echo $base_url; ?>assets/js/main.js"></script>
</body>
</html>
