<?php
/**
 * SkillBridge Campus - Shared Footer Layout
 */

declare(strict_types=1);
?>
    </div><!-- /.container -->
</main>

<footer class="site-footer">
    <div class="container footer-inner">
        <div>
            <strong><?= e(APP_NAME) ?></strong>
            <span class="muted"> &mdash; Free University Peer-to-Peer Skills Sharing &amp; Open Learning</span>
        </div>
        <div class="footer-links">
            <a href="<?= e(app_url('browse.php')) ?>">Browse Skills</a>
            <?php if (is_student()): ?>
                <a href="<?= e(app_url('student/dashboard.php')) ?>">Student Dashboard</a>
                <a href="<?= e(app_url('student/report_user.php')) ?>">Report Misconduct</a>
            <?php elseif (is_admin()): ?>
                <a href="<?= e(app_url('admin/dashboard.php')) ?>">Admin Dashboard</a>
            <?php else: ?>
                <a href="<?= e(app_url('login.php')) ?>">Student Login</a>
                <a href="<?= e(app_url('register.php')) ?>">Student Registration</a>
            <?php endif; ?>
        </div>
    </div>
</footer>

<script src="<?= e(app_url('js/app.js')) ?>"></script>
</body>
</html>
