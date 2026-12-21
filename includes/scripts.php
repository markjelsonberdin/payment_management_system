<?php
/**
 * SMS 2 - Scripts
 */
?>
<!-- Bootstrap JS (local) -->
<script src="<?= BASE_URL ?>/assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<!-- SMS 2 App -->
<?php if (empty($omitThemeJs)): ?>
<script src="<?= BASE_URL ?>/assets/js/theme.js"></script>
<?php endif; ?>
<?php if (empty($omitAppChromeJs)): ?>
<script src="<?= BASE_URL ?>/assets/js/ph-clock.js"></script>
<script src="<?= BASE_URL ?>/assets/js/sidebar.js"></script>
<script src="<?= BASE_URL ?>/assets/js/app.js"></script>
<?php if (strpos($_SERVER['REQUEST_URI'] ?? '', '/student-portal/') !== false): ?>
<script>document.body.classList.add('student-portal');</script>
<?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/sms-confirm.js"></script>
<script src="<?= BASE_URL ?>/assets/js/sms-popup.js?v=4"></script>
<script src="<?= BASE_URL ?>/assets/js/pms-api-client.js?v=1"></script>
<script src="<?= BASE_URL ?>/assets/js/pms-ui.js?v=1"></script>
<script src="<?= BASE_URL ?>/assets/js/sms-security-ui.js?v=5"></script>
<!-- Global Search -->
<script src="<?= BASE_URL ?>/assets/js/search.js"></script>
<?php endif; ?>


<!-- Global fix for Bootstrap modal backdrop freezing -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.modal').forEach(function(modal) {
        if (modal.parentElement !== document.body) {
            document.body.appendChild(modal);
        }
    });
});
</script>
</body>
</html>
