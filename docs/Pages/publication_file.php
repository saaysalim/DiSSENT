<?php
/*
 * The PDF of a published report (plan phase 1, 10/12/2026).
 *   publication_file.php?id=N             shown inside publications.php
 *   publication_file.php?id=N&download=1  "Download PDF"
 * Only for APPROVED reports whose author agreed to publish the PDF (reports.pdf_public).
 * The file is read from the private folder outside the website; there is no direct path.
 * Only PDFs whose metadata was removed (exiftool + qpdf, backend/pdf_clean.php) are served.
 */
// No session: public file, nobody needs to be logged in.
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/publications.php';

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
$path = null;

try {
    $publication = $id ? publication_get($id) : null;
    $path = $publication ? publication_pdf_path($publication) : null;
} catch (Throwable $exception) {
    error_log('DiSSENT: publication PDF failed: ' . get_class($exception));
}

if ($path === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Document not found.');
}

$download = ($_GET['download'] ?? '') === '1';

// This response may be shown inside publications.php (same site only).
header_remove('Content-Security-Policy');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/pdf');
// A neutral file name: the original name could identify the author.
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="dissent-report-' . (int) $id . '.pdf"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: public, max-age=300');
readfile($path);
exit();
