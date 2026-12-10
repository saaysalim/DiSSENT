<?php
/*
 * Removing metadata from report PDFs (plan phase 1, 10/12/2026;
 * migration 2026-12-10_pdf_cleaning.sql; exiftool and qpdf in docker/web/Dockerfile).
 *
 * 1. exiftool -all:all= removes the document properties (author, title, software, dates) and
 *    the XMP metadata. For PDFs exiftool only adds an "update" on top, so the old values could
 *    still be recovered from the file;
 * 2. qpdf therefore rewrites the whole file: only objects that are still used are kept, so the
 *    old metadata is gone for good;
 * 3. exiftool checks the result: no PDF properties and no XMP may be left.
 * Only then is the cleaned file put in place of the original. If any step fails, the original
 * is kept for the reviewers, the document is marked clean_failed and it is never published.
 */

const PDF_CLEAN_TIMEOUT = 30;   // seconds per tool run

// Runs a program without a shell. Returns array(exit code, output).
function pdf_clean_run(array $command)
{
    $pipes = array();
    $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($process)) {
        return array(-1, '');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $start = time();
    do {
        $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if ($status['running'] && time() - $start > PDF_CLEAN_TIMEOUT) {
            proc_terminate($process);
            break;
        }
        if ($status['running']) {
            usleep(50000);
        }
    } while ($status['running']);
    $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return array($status['running'] ? -1 : (int) $status['exitcode'], $output);
}

// True when exiftool and qpdf are installed.
function pdf_clean_available()
{
    return is_executable('/usr/bin/exiftool') && is_executable('/usr/bin/qpdf');
}

/*
 * Removes all metadata from the PDF at $path (in place). Returns true when the file is clean.
 * Never logs or returns the metadata itself.
 */
function pdf_clean_file($path)
{
    if (!pdf_clean_available() || !is_file($path)) {
        return false;
    }
    $dir = dirname($path);
    $tag = bin2hex(random_bytes(6));
    $step1 = $dir . '/.clean-' . $tag . '-1.pdf';
    $step2 = $dir . '/.clean-' . $tag . '-2.pdf';

    try {
        if (!copy($path, $step1)) {
            return false;
        }
        list($code) = pdf_clean_run(array('/usr/bin/exiftool', '-q', '-q', '-all:all=', '-overwrite_original', $step1));
        if ($code !== 0) {
            return false;
        }
        // qpdf: 0 = fine, 3 = fine with warnings; anything else is a failure.
        list($code) = pdf_clean_run(array('/usr/bin/qpdf', $step1, $step2));
        if (!in_array($code, array(0, 3), true) || !is_file($step2) || filesize($step2) === 0) {
            return false;
        }
        // Check: no document properties and no XMP left.
        list($code, $json) = pdf_clean_run(array('/usr/bin/exiftool', '-j', '-G1', '-a', '-PDF:all', '-XMP:all', $step2));
        $tags = json_decode($json, true);
        if ($code !== 0 || !is_array($tags) || !isset($tags[0]) || !is_array($tags[0])) {
            return false;
        }
        foreach (array_keys($tags[0]) as $key) {
            if (preg_match('/^(PDF|XMP[-\w]*):/', $key) && !preg_match('/^PDF:(PDFVersion|Linearized|PageCount|Encryption)$/', $key)) {
                return false;
            }
        }
        if (strncmp((string) file_get_contents($step2, false, null, 0, 5), '%PDF-', 5) !== 0) {
            return false;
        }
        return rename($step2, $path);
    } finally {
        foreach (array($step1, $step2) as $temp) {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}

/*
 * Cleans the PDF of a report once (report_documents.cleaned_at / clean_failed).
 * Returns 'clean' (cleaned now or before), 'failed' or 'none' (no PDF).
 */
function report_pdf_clean($report_id)
{
    global $conn;

    $report_id = (int) $report_id;
    $stmt = mysqli_prepare($conn, 'SELECT stored_name, cleaned_at, clean_failed FROM report_documents WHERE report_id = ? LIMIT 1');
    if (!$stmt) {
        return 'failed';
    }
    mysqli_stmt_bind_param($stmt, 'i', $report_id);
    mysqli_stmt_execute($stmt);
    $doc = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if (!$doc) {
        return 'none';
    }
    if ($doc['cleaned_at'] !== null) {
        return 'clean';
    }
    if ((int) $doc['clean_failed'] === 1) {
        // Failed before: make sure it stays unpublished, whoever asked to publish it.
        $stmt = mysqli_prepare($conn, 'UPDATE reports SET pdf_public = 0 WHERE id = ?');
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $report_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
        return 'failed';
    }

    $path = null;
    if (preg_match('/\A[a-f0-9]{48}\.pdf\z/', (string) $doc['stored_name'])) {
        $path = dirname(__DIR__, 2) . '/private/report-documents/' . $doc['stored_name'];
    }
    $clean = $path !== null && pdf_clean_file($path);

    if ($clean) {
        clearstatcache(true, $path);
        $size = (int) filesize($path);
        $stmt = mysqli_prepare($conn, 'UPDATE report_documents SET cleaned_at = CURRENT_TIMESTAMP, clean_failed = 0, file_size = ? WHERE report_id = ?');
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'ii', $size, $report_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
        return 'clean';
    }

    error_log('DiSSENT: PDF of report ' . $report_id . ' could not be cleaned; it will not be published.');
    // Keep the original for the reviewers, but never publish it.
    foreach (array('UPDATE report_documents SET clean_failed = 1 WHERE report_id = ?', 'UPDATE reports SET pdf_public = 0 WHERE id = ?') as $sql) {
        $stmt = mysqli_prepare($conn, $sql);
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $report_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
    }
    return 'failed';
}

// The sentence the author sees when their PDF could not be cleaned.
const PDF_CLEAN_FAILED_MESSAGE = 'Your PDF could not be cleaned of hidden details (such as the author name in its properties), so it will not be published. The reviewers can still open it. To publish a PDF, save it again (for example "Print to PDF") and send the report again.';
