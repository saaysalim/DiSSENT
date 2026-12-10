<?php
/* "Back to top" on long pages only (not Messaging, which scrolls inside its own box,
   and not short pages such as Login or Register). Without JavaScript it is a normal
   link; with JavaScript it floats in the corner after about 1.5 screens of scrolling
   (assets/JavaScript/app.js). */
$dissent_long_pages = array(
    'help.php', 'user_guide.php', 'terms.php', 'privacy.php', 'about.php',
    'media_center.php', 'verification.php', 'reports.php', 'dashboard.php', 'admin.php'
);
if (in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), $dissent_long_pages, true)): ?>
<a href="#main-content" class="back-to-top" id="backToTop">Back to top</a>
<?php endif; ?>

<?php
/* "Need help?" (plan phase 2): opens the help assistant on every page. On the Help page it
   jumps to the box at the top. Without JavaScript it is a link to help.php. */
require_once __DIR__ . '/../backend/help.php';
$dissent_on_help = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'help.php';
?>
<a href="help.php#helpAssistant" class="help-launcher" id="helpLauncher"<?php echo $dissent_on_help ? '' : ' aria-controls="helpPanel" aria-expanded="false"'; ?>>
    <span aria-hidden="true">?</span> Need help?
</a>
<?php if (!$dissent_on_help): ?>
<section class="help-panel" id="helpPanel" aria-labelledby="helpPanelHeading" hidden>
    <div class="help-panel__head">
        <h2 id="helpPanelHeading">How can I help you?</h2>
        <button type="button" class="help-panel__close" data-help-close aria-label="Close the help assistant">&times;</button>
    </div>
    <?php echo help_box_html('panel'); ?>
    <p class="help-panel__more"><a href="help.php">Open the Help page</a></p>
</section>
<?php endif; ?>

<footer>
    <nav class="footer-links" aria-label="Footer">
        <a href="about.php">About</a>
        <a href="contact_us.php">Contact</a>
        <a href="media_center.php">Media Centre</a>
        <a href="publications.php">Publications</a>
        <a href="help.php">Help</a>
        <a href="user_guide.php">User guide</a>
        <a href="terms.php">Terms of use</a>
        <a href="privacy.php">Privacy notice</a>
    </nav>

    <p>&copy; <?php echo date("Y"); ?> DiSSENT. All rights reserved.</p>
</footer>

<script src="../assets/JavaScript/app.js?v=5"></script>
<script src="../assets/JavaScript/help.js?v=1"></script>
