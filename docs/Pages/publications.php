<?php
/*
 * Publications (public, plan phase 1, 10/12/2026): approved reports only, newest first,
 * 10 per page, search (the header search box also comes here) and an organisation filter.
 * Logic in backend/publications.php.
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

$error = '';
$rows = array();
$total = 0;
$filters = array();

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
} catch (Throwable $exception) {
    error_log('DiSSENT: publications page failed: ' . get_class($exception));
    $error = 'Publications could not be loaded. Please try again shortly.';
}

$pages = max(1, (int) ceil($total / PUBLICATIONS_PER_PAGE));
$page_link = static function ($number) use ($search, $org) {
    $query = array_filter(array('q' => $search, 'org' => $org, 'page' => $number > 1 ? $number : null), static function ($v) {
        return $v !== null && $v !== '';
    });
    return 'publications.php' . ($query ? '?' . http_build_query($query) : '') . '#results';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Publications - DiSSENT</title>
    <meta name="description" content="Read reports approved for publication on DiSSENT, newest first.">
    <link rel="stylesheet" href="../assets/css/base.css?v=10">
    <link rel="stylesheet" href="../assets/css/publications.css?v=6">
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero page-hero--compact" aria-labelledby="publicationsHeading">
    <h1 id="publicationsHeading">Publications</h1>
    <p>Reports that a partner admin reviewed and approved for publication, newest first.</p>
</section>

<div class="publications-page">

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
        <button type="submit" class="btn-primary">Show</button>
        <?php if ($search !== '' || $org !== ''): ?>
            <a class="publications-filter__clear" href="publications.php">Clear</a>
        <?php endif; ?>
    </form>

    <section id="results" aria-labelledby="resultsHeading">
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
            <ol class="publication-list">
                <?php foreach ($rows as $row): ?>
                    <li class="publication-card">
                        <article aria-labelledby="pub-<?php echo (int) $row['id']; ?>">
                            <h3 id="pub-<?php echo (int) $row['id']; ?>">
                                <a href="publication.php?id=<?php echo (int) $row['id']; ?>"><?php echo e($row['title']); ?></a>
                            </h3>
                            <p class="publication-meta">
                                <span>By <?php echo e($row['byline']); ?></span>
                                <?php if (!empty($row['organisation'])): ?>
                                    <span><?php echo e($row['organisation']); ?></span>
                                <?php endif; ?>
                                <span>Approved <?php echo e(admin_time($row['approved_at'])); ?></span>
                            </p>
                            <p class="publication-summary"><?php echo e(publication_summary($row['description'], 40)); ?></p>
                            <a class="publication-read" href="publication.php?id=<?php echo (int) $row['id']; ?>">Read report<span class="visually-hidden">: <?php echo e($row['title']); ?></span></a>
                        </article>
                    </li>
                <?php endforeach; ?>
            </ol>

            <?php if ($pages > 1): ?>
                <nav class="publication-pages" aria-label="Pages">
                    <?php if ($page > 1): ?>
                        <a href="<?php echo e($page_link($page - 1)); ?>" rel="prev">&larr; Newer</a>
                    <?php endif; ?>
                    <span>Page <?php echo (int) $page; ?> of <?php echo (int) $pages; ?></span>
                    <?php if ($page < $pages): ?>
                        <a href="<?php echo e($page_link($page + 1)); ?>" rel="next">Older &rarr;</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
