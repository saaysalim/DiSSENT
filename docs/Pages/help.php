<?php
/*
 * Help (public, plan phase 2, 10/12/2026). Replaces the FAQ page (faq.php now redirects here).
 * Top: the help assistant "How can I help you?" (backend/help.php, assets/JavaScript/help.js).
 * Below: every question and answer from faq_items() in backend/content.php, each with its own
 * anchor (help.php#<id>) so the assistant can link to it.
 * Without JavaScript the assistant still works: the form is sent to help.php (POST).
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/help.php';

$help_sections = help_sections();

// A question asked without JavaScript (POST, so it is not written to the web server's log).
$help_question = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && is_string($_POST['q'] ?? null) ? trim($_POST['q']) : '';
$help_result = $help_question !== '' ? help_answer($help_question) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Help - DiSSENT</title>
    <meta name="description" content="Help for DiSSENT: joining, reports, messaging, verification, staying safe and your privacy, with a help assistant.">
    <link rel="stylesheet" href="../assets/css/base.css?v=10">
    <link rel="stylesheet" href="../assets/css/faq.css?v=4">
    <link rel="stylesheet" href="../assets/css/help.css?v=1">
    <script src="../assets/JavaScript/faq.js?v=3" defer></script>
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="faq-hero">
    <h1 id="helpHeading">Help</h1>
    <p>Answers about joining DiSSENT, reports, messaging, verification, staying safe and your privacy.</p>
</section>

<div class="faq-page">

    <section class="help-assistant" id="helpAssistant" aria-labelledby="helpAssistantHeading">
        <h2 id="helpAssistantHeading">How can I help you?</h2>
        <p class="help-assistant__intro">Ask a question in your own words. You get the best answers from this page, with links.</p>
        <?php echo help_box_html('page', $help_question, $help_result); ?>
    </section>

    <div class="faq-search" role="search">
        <label for="faqSearch">Or search the questions</label>
        <input
            type="search"
            id="faqSearch"
            placeholder="Try: password, upload, rejected"
            autocomplete="off"
            aria-describedby="faqSearchStatus"
            hidden
        >
        <p id="faqSearchStatus" class="faq-search__status" aria-live="polite"></p>
    </div>

    <nav class="faq-topics" aria-label="Help topics">
        <ul>
            <?php foreach ($help_sections as $section): ?>
                <li><a href="#<?php echo e($section['id']); ?>"><?php echo e($section['title']); ?></a></li>
            <?php endforeach; ?>
        </ul>
    </nav>

    <?php foreach ($help_sections as $section): ?>
        <section class="faq-section" id="<?php echo e($section['id']); ?>" aria-labelledby="<?php echo e($section['id']); ?>-title">
            <h2 id="<?php echo e($section['id']); ?>-title"><?php echo e($section['title']); ?></h2>

            <?php foreach ($section['items'] as $item): ?>
                <details class="faq-item" id="<?php echo e($item['id']); ?>">
                    <summary><?php echo e($item['q']); ?></summary>

                    <div class="faq-answer">
                        <p><?php echo e($item['a']); ?></p>

                        <?php if (!empty($item['steps'])): ?>
                            <ol>
                                <?php foreach ($item['steps'] as $step): ?>
                                    <li><?php echo e($step); ?></li>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>

                        <?php if (!empty($item['links'])): ?>
                            <p class="faq-links">
                                <?php foreach ($item['links'] as $href => $label): ?>
                                    <a href="<?php echo e($href); ?>"><?php echo e($label); ?></a>
                                <?php endforeach; ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </details>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>

    <p id="faqNoResults" class="faq-empty" hidden>
        No questions match your search. Try another word, ask the help assistant above, or
        <a href="contact_us.php">contact the team</a>.
    </p>

    <aside class="faq-contact" id="contact">
        <h2>Still need help?</h2>
        <p>The <a href="user_guide.php">User guide</a> explains each task step by step. If your question is not answered, send us a message.</p>
        <a href="contact_us.php" class="btn-primary">Contact us</a>
    </aside>

</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
