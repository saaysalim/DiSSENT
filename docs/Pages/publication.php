<?php
/*
 * One published report as an article (public, plan phase 1, 10/12/2026).
 * Only approved reports; anything else (pending, rejected, missing) gets the same friendly
 * "not found" page with status 404, so nobody can tell which report ids exist.
 * The PDF (only when the author agreed) is embedded and downloadable through
 * publication_file.php.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/admin_tools.php';
require_once __DIR__ . '/../backend/publications.php';

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
$publication = null;
$load_failed = false;
$withdrawn = false;

try {
    $publication = $id ? publication_get($id) : null;
    // Addition A: a withdrawn report shows only that it was withdrawn (no content).
    $withdrawn = !$publication && $id && publication_is_withdrawn($id);
} catch (Throwable $exception) {
    error_log('DiSSENT: publication page failed: ' . get_class($exception));
    $load_failed = true;
}

if (!$publication) {
    http_response_code($load_failed ? 503 : ($withdrawn ? 410 : 404));
}

$has_pdf = $publication && publication_pdf_path($publication) !== null;
$evidence = $publication ? trim((string) $publication['evidence']) : '';
$evidence_ok = $evidence !== '' && filter_var($evidence, FILTER_VALIDATE_URL) !== false
    && in_array(strtolower((string) parse_url($evidence, PHP_URL_SCHEME)), array('http', 'https'), true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $publication ? e($publication['title']) : ($withdrawn ? 'Report withdrawn' : 'Publication not found'); ?> - DiSSENT</title>
    <meta name="description" content="<?php echo $publication ? e(publication_summary($publication['description'], 25)) : 'This publication could not be found.'; ?>">
    <link rel="stylesheet" href="../assets/css/base.css?v=10">
    <link rel="stylesheet" href="../assets/css/publications.css?v=6">
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">
<div class="publications-page">

    <p class="publication-back"><a href="publications.php">&larr; All publications</a></p>

    <?php if ($withdrawn): ?>
        <section class="publication-missing" aria-labelledby="missingHeading">
            <h1 id="missingHeading">This report was withdrawn</h1>
            <p>It was taken off Publications after its author asked. Its fingerprint stays on the blockchain and can still be checked on the Verification page.</p>
            <p><a class="btn-primary" href="publications.php">Browse publications</a>
               <a class="btn-secondary" href="verification.php?report_id=<?php echo (int) $id; ?>">Check the blockchain record</a></p>
        </section>
    <?php elseif (!$publication): ?>
        <section class="publication-missing" aria-labelledby="missingHeading">
            <h1 id="missingHeading"><?php echo $load_failed ? 'This publication is not available right now' : 'Publication not found'; ?></h1>
            <p>
                <?php echo $load_failed
                    ? 'Please try again in a moment.'
                    : 'This report is not published, or the link is wrong. Only reports that were reviewed and approved appear here.'; ?>
            </p>
            <a class="btn-primary" href="publications.php">Browse publications</a>
        </section>
    <?php else: ?>
        <article class="publication-article" aria-labelledby="articleTitle">
            <header class="publication-article__head">
                <p class="publication-article__category"><?php echo e($publication['category']); ?></p>
                <h1 id="articleTitle"><?php echo e($publication['title']); ?></h1>
                <p class="publication-meta">
                    <span>By <?php echo e($publication['byline']); ?></span>
                    <?php if (!empty($publication['organisation'])): ?>
                        <span><?php echo e($publication['organisation']); ?></span>
                    <?php endif; ?>
                    <span>Approved <?php echo e(admin_time($publication['approved_at'])); ?></span>
                    <?php if (trim((string) $publication['location']) !== ''): ?>
                        <span><?php echo e($publication['location']); ?></span>
                    <?php endif; ?>
                </p>
                <?php if (!empty($publication['block_hash'])): ?>
                    <p class="publication-verified">
                        <a href="verification.php?report_id=<?php echo (int) $publication['id']; ?>">
                            <span aria-hidden="true">&#10003;</span> Verified on the blockchain
                        </a>
                        <span class="publication-verified__note">The report&rsquo;s fingerprint is recorded, which shows the text was not changed after approval. It does not prove that the report is true.</span>
                    </p>
                <?php endif; ?>
            </header>

            <div class="publication-article__body">
                <?php foreach (preg_split('/\R{2,}/u', trim((string) $publication['description'])) as $paragraph): ?>
                    <p><?php echo nl2br(e($paragraph), false); ?></p>
                <?php endforeach; ?>
            </div>

            <?php if ($evidence_ok): ?>
                <p class="publication-source">Source link given by the author:
                    <a href="<?php echo e($evidence); ?>" target="_blank" rel="noopener noreferrer nofollow">open in a new tab</a>
                </p>
            <?php endif; ?>

            <?php if ($has_pdf): ?>
                <section class="publication-pdf" aria-labelledby="pdfHeading">
                    <h2 id="pdfHeading">Supporting document (PDF)</h2>
                    <iframe class="publication-pdf__frame" src="publication_file.php?id=<?php echo (int) $publication['id']; ?>"
                        title="Supporting document for <?php echo e($publication['title']); ?>" loading="lazy"></iframe>
                    <p class="publication-pdf__actions">
                        <a class="btn-primary" href="publication_file.php?id=<?php echo (int) $publication['id']; ?>&amp;download=1">Download PDF<?php $size = (int) $publication['file_size']; echo $size > 0 ? ' (' . ($size >= 1048576 ? number_format($size / 1048576, 1) . ' MB' : max(1, (int) round($size / 1024)) . ' KB') . ')' : ''; ?></a>
                    </p>
                    <p class="publication-pdf__note">If the document does not show above (some phones cannot show PDFs inside a page), use Download PDF.</p>
                </section>
            <?php endif; ?>
        </article>
    <?php endif; ?>
</div>
</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
