<?php
/* "Back to top" (plan phase 5): a small round button with an up arrow on every page. It only
   appears after about one screen of scrolling, so short pages never show it. Without
   JavaScript it is a normal link at the end of the page (assets/JavaScript/app.js). */
?>
<a href="#main-content" class="back-to-top" id="backToTop" aria-label="Back to top" title="Back to top">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
        <path d="M12 19V5"></path>
        <path d="M5 12l7-7 7 7"></path>
    </svg>
</a>

<?php
/* "Need help?" (plan phase 2): opens the help assistant on every page. On the Help page it
   jumps to the box at the top. Without JavaScript it is a link to help.php. */
require_once __DIR__ . '/../backend/help.php';
$dissent_on_help = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'help.php';
?>
<a href="help.php#helpAssistant" class="help-launcher" id="helpLauncher" aria-label="Need help?"<?php echo $dissent_on_help ? '' : ' aria-controls="helpPanel" aria-expanded="false"'; ?>>
    <span class="help-launcher__icon" aria-hidden="true">?</span><span class="help-launcher__text" aria-hidden="true">Need help?</span>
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

<script src="../assets/JavaScript/app.js?v=7"></script>
<script src="../assets/JavaScript/help.js?v=3"></script>
