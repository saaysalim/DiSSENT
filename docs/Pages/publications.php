<?php
/*
 * Publications (public). Two columns since 11/12/2026:
 *   left  (about 35%): approved reports, newest first, 10 per page, search and organisation filter;
 *   right (about 65%): the selected report in full (category, title, byline, date, organisation,
 *         location, the text, the PDF with "Download PDF", and at the end one small line about
 *         the blockchain fingerprint with "Check the record").
 * publications.php?id=N selects a report: it works without JavaScript, can be shared, and the
 * Back button works. assets/JavaScript/publications.js loads a report into the right column
 * without leaving the page. Without ?id the newest report of the list is shown.
 * Phones and tablets (up to 900px): the list first; a chosen report fills the screen with
 * "Back to the list".
 * Withdrawn, pending and missing reports show their message instead (410 / 404).
 * publication.php?id=N (old links) redirects here. Logic in backend/publications.php.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/admin_tools.php';
require_once __DIR__ . '/../backend/publications.php';

$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$org = is_string($_GET['org'] ?? null) ? trim($_GET['org']) : '';
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => 100000))) ?: 1;
// A report chosen by its address (?id=N). Anything that is not a number counts as "not found".
$explicit = isset($_GET['id']);
$requested_id = $explicit ? (filter_var($_GET['id'], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) ?: 0) : 0;

$error = '';
$rows = array();
$total = 0;
$filters = array();
$selected = null;
$state = 'empty';   // ok | withdrawn | missing | empty | error

if (mb_strlen($search, 'UTF-8') > 255) {
    $error = 'Please use a shorter search, up to 255 characters.';
    $search = '';
}

try {
    $filters = publication_org_filters();
    if ($org !== '' && !isset($filters[$org])) {
        $org = '';
    }
    if ($error === '') {
        list($rows, $total) = publications_list($search, $org, $page);
    }
    if ($explicit) {
        $selected = $requested_id ? publication_get($requested_id) : null;
        $state = $selected ? 'ok' : ($requested_id && publication_is_withdrawn($requested_id) ? 'withdrawn' : 'missing');
    } elseif ($rows) {
        // The newest report of the list.
        $selected = publication_get((int) $rows[0]['id']);
        $state = $selected ? 'ok' : 'empty';
    }
} catch (Throwable $exception) {
    error_log('DiSSENT: publications page failed: ' . get_class($exception));
    $error = 'Publications could not be loaded. Please try again shortly.';
    $state = 'error';
}

if ($state === 'withdrawn') {
    http_response_code(410);
} elseif ($state === 'missing') {
    http_response_code(404);
} elseif ($state === 'error') {
    http_response_code(503);
}

$selected_id = $selected ? (int) $selected['id'] : 0;
$pages = max(1, (int) ceil($total / PUBLICATIONS_PER_PAGE));
// Address with the current search, filter and page; $id chooses a report.
$pub_link = static function ($id = null, $number = null) use ($search, $org, $page) {
    $number = $number ?? $page;
    $query = array_filter(array(
        'q' => $search,
        'org' => $org,
        'page' => $number > 1 ? $number : null,
        'id' => $id,
    ), static function ($v) {
        return $v !== null && $v !== '';
    });
    return 'publications.php' . ($query ? '?' . http_build_query($query) : '');
};

$has_pdf = $selected && publication_pdf_path($selected) !== null;
$page_title = $state === 'ok' && $explicit ? $selected['title'] . ' - Publications'
    : ($state === 'withdrawn' ? 'Report withdrawn - Publications' : ($state === 'missing' ? 'Publication not found' : 'Publications'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($page_title); ?> - DiSSENT</title>
    <meta name="description" content="<?php echo $state === 'ok' && $explicit ? e(publication_summary($selected['description'], 25)) : 'Read reports approved for publication on DiSSENT, newest first.'; ?>">
    <link rel="stylesheet" href="../assets/css/base.css?v=13">
    <link rel="stylesheet" href="../assets/css/publications.css?v=9">
    <script src="../assets/JavaScript/publications.js?v=2" defer></script>
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero page-hero--compact" aria-labelledby="publicationsHeading">
    <h1 id="publicationsHeading">Publications</h1>
    <p>Reports that a partner admin reviewed and approved for publication, newest first.</p>
</section>

<div class="pub-layout<?php echo $explicit ? ' is-reading' : ''; ?>" id="pubLayout" data-selected="<?php echo $selected_id; ?>">

    <!-- Left: the list -->
    <section class="pub-list-col" id="results" aria-labelledby="resultsHeading">
        <form class="publications-filter" method="GET" action="publications.php" role="search" aria-label="Search and filter publications">
            <div class="publications-filter__field">
                <label for="pubSearch">Search</label>
                <input id="pubSearch" type="search" name="q" maxlength="255" placeholder="Title, topic or author" value="<?php echo e($search); ?>">
            </div>
            <div class="publications-filter__field">
                <label for="pubOrg">Organisation</label>
                <select id="pubOrg" name="org">
                    <option value="">All organisations</option>
                    <?php foreach ($filters as $key => $label): ?>
                        <option value="<?php echo e($key); ?>"<?php echo $org === $key ? ' selected' : ''; ?>><?php echo e($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="publications-filter__actions">
                <button type="submit" class="btn-primary">Show</button>
                <?php if ($search !== '' || $org !== ''): ?>
                    <a class="publications-filter__clear" href="publications.php">Clear</a>
                <?php endif; ?>
            </div>
        </form>

        <h2 id="resultsHeading" class="publications-count">
            <?php if ($error === ''): ?>
                <?php echo $total === 1 ? '1 publication' : number_format($total) . ' publications'; ?><?php echo $search !== '' ? ' for &ldquo;' . e($search) . '&rdquo;' : ''; ?><?php echo $org !== '' ? ' from ' . e($filters[$org]) : ''; ?>
            <?php else: ?>
                Publications
            <?php endif; ?>
        </h2>

        <?php if ($error !== ''): ?>
            <div class="notice notice--error" role="alert"><?php echo e($error); ?></div>
        <?php elseif (!$rows): ?>
            <div class="publication-empty">
                <p><?php echo $search !== '' || $org !== '' ? 'No publications match. Try another word or organisation.' : 'Nothing has been published yet.'; ?></p>
            </div>
        <?php else: ?>
            <ol class="pub-list" id="pubList">
                <?php foreach ($rows as $row): $is_selected = (int) $row['id'] === $selected_id; ?>
                    <li class="pub-item<?php echo $is_selected ? ' is-selected' : ''; ?>" data-id="<?php echo (int) $row['id']; ?>">
                        <a class="pub-item__link" id="pub-<?php echo (int) $row['id']; ?>" href="<?php echo e($pub_link((int) $row['id'])); ?>"<?php echo $is_selected ? ' aria-current="true"' : ''; ?>><?php echo e($row['title']); ?></a>
                        <p class="pub-item__meta">
                            <span>By <?php echo e($row['byline']); ?></span>
                            <?php if (!empty($row['organisation'])): ?>
                                <span><?php echo e($row['organisation']); ?></span>
                            <?php endif; ?>
                            <span>Approved <?php echo e(admin_time($row['approved_at'])); ?></span>
                        </p>
                        <p class="pub-item__summary"><?php echo e(publication_summary($row['description'], 30)); ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>

            <?php if ($pages > 1): ?>
                <nav class="publication-pages" aria-label="Pages">
                    <?php if ($page > 1): ?>
                        <a href="<?php echo e($pub_link(null, $page - 1)); ?>" rel="prev">&larr; Newer</a>
                    <?php endif; ?>
                    <span>Page <?php echo (int) $page; ?> of <?php echo (int) $pages; ?></span>
                    <?php if ($page < $pages): ?>
                        <a href="<?php echo e($pub_link(null, $page + 1)); ?>" rel="next">Older &rarr;</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- Right: the selected report -->
    <section class="pub-reader" id="pubReader" aria-label="Selected report">
        <p class="pub-back"><a class="btn-secondary" href="<?php echo e($pub_link()); ?>">&larr; Back to the list</a></p>

        <?php if ($state === 'ok'): ?>
            <article class="publication-article" aria-labelledby="readerTitle">
                <p class="publication-article__category"><?php echo e($selected['category']); ?></p>
                <h2 id="readerTitle" class="publication-article__title" tabindex="-1"><?php echo e($selected['title']); ?></h2>
                <p class="publication-meta">
                    <span>By <?php echo e($selected['byline']); ?></span>
                    <span>Approved <?php echo e(admin_time($selected['approved_at'])); ?></span>
                    <?php if (!empty($selected['organisation'])): ?>
                        <span><?php echo e($selected['organisation']); ?></span>
                    <?php endif; ?>
                    <?php if (trim((string) $selected['location']) !== ''): ?>
                        <span><?php echo e($selected['location']); ?></span>
                    <?php endif; ?>
                </p>

                <div class="publication-article__body">
                    <?php foreach (preg_split('/\R{2,}/u', trim((string) $selected['description'])) as $paragraph): ?>
                        <p><?php echo nl2br(e($paragraph), false); ?></p>
                    <?php endforeach; ?>
                </div>

                <?php if ($has_pdf): $size = (int) $selected['file_size']; ?>
                    <?php /* A small box; the viewer stays closed until "Read the PDF" (11/12/2026). */ ?>
                    <section class="publication-pdf" aria-labelledby="pdfHeading">
                        <div class="publication-pdf__file">
                            <span class="publication-pdf__icon" aria-hidden="true">PDF</span>
                            <div>
                                <h3 id="pdfHeading">Supporting document</h3>
                                <p class="publication-pdf__name">Report document (PDF)<?php echo $size > 0 ? ' &middot; ' . ($size >= 1048576 ? number_format($size / 1048576, 1) . ' MB' : max(1, (int) round($size / 1024)) . ' KB') : ''; ?></p>
                            </div>
                        </div>
                        <p class="publication-pdf__actions">
                            <?php /* Without JavaScript this opens the PDF in a new tab; with it, the viewer below. */ ?>
                            <a class="btn-secondary publication-pdf__read" href="publication_file.php?id=<?php echo $selected_id; ?>" target="_blank" rel="noopener" aria-controls="pdfViewer" aria-expanded="false">Read the PDF</a>
                            <a class="btn-primary" href="publication_file.php?id=<?php echo $selected_id; ?>&amp;download=1">Download PDF</a>
                        </p>
                        <div class="publication-pdf__viewer" id="pdfViewer" hidden
                            data-src="publication_file.php?id=<?php echo $selected_id; ?>"
                            data-title="Supporting document for <?php echo e($selected['title']); ?>">
                            <p class="publication-pdf__note">If the document does not show here (some phones cannot show PDFs inside a page), use Download PDF.</p>
                        </div>
                    </section>
                <?php endif; ?>

                <?php $evidence = trim((string) $selected['evidence']); ?>
                <?php if ($evidence !== ''): ?>
                    <p class="publication-source">Source given by the author: <span class="publication-source__url"><?php echo e($evidence); ?></span></p>
                <?php endif; ?>

                <?php if (!empty($selected['block_hash'])): ?>
                    <?php /* The only link on this page that leaves it (with Download PDF). */ ?>
                    <p class="publication-fingerprint">
                        <span aria-hidden="true">&#10003;</span> Fingerprint recorded on the blockchain &middot;
                        <a href="verification.php?report_id=<?php echo $selected_id; ?>">Check the record</a>
                    </p>
                <?php endif; ?>
            </article>
        <?php elseif ($state === 'withdrawn'): ?>
            <div class="publication-missing">
                <h2 id="readerTitle" tabindex="-1">This report was withdrawn</h2>
                <p>It was taken off Publications after its author asked.</p>
                <p class="publication-fingerprint">
                    <span aria-hidden="true">&#10003;</span> Its fingerprint stays on the blockchain &middot;
                    <a href="verification.php?report_id=<?php echo (int) $requested_id; ?>">Check the record</a>
                </p>
            </div>
        <?php elseif ($state === 'missing'): ?>
            <div class="publication-missing">
                <h2 id="readerTitle" tabindex="-1">Publication not found</h2>
                <p>This report is not published, or the link is wrong. Only reports that were reviewed and approved appear here.</p>
            </div>
        <?php elseif ($state === 'error'): ?>
            <div class="publication-missing">
                <h2 id="readerTitle" tabindex="-1">This publication is not available right now</h2>
                <p>Please try again in a moment.</p>
            </div>
        <?php else: ?>
            <div class="publication-missing">
                <h2 id="readerTitle" tabindex="-1">Nothing to show yet</h2>
                <p>When a report is published, you can read it here.</p>
            </div>
        <?php endif; ?>
    </section>
</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
