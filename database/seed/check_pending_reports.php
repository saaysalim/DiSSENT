<?php
/*
 * One-off AI check of reports that are already waiting for review (partner review workflow).
 *
 * What it does
 *   - Finds reports with status Pending (or the older Verified) that have NO row in
 *     report_ai_checks yet, and runs the same automatic check that new reports get
 *     (report_check_run() in docs/backend/report_check.php).
 *   - Saves only the check's result (flagged or not, reasons, citations, steps).
 *
 * What it never does
 *   - It does not approve, reject or publish anything, does not record anything on the
 *     blockchain and sends no email. A partner admin still decides every report.
 *   - It never prints or logs report text: only report numbers and the outcome.
 *
 * Safety
 *   - Refuses to run unless AI_ENABLED=1 and AI_SERVICE_URL points to the local dissent-ai
 *     container (http://ai:8000 inside Docker), so the text does not leave this computer.
 *   - Safe to run again: reports that already have a check are skipped.
 *   - If the AI does not answer, the result is saved as "failed" and the report counts as
 *     flagged ("Needs extra review"), as designed.
 *
 * Back up the database first (README, "Back up the database first"), then run from DiSSENT-clean:
 *   Get-Content .\database\seed\check_pending_reports.php | docker exec -i dissent-web php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

require '/var/www/html/backend/db.php';
require '/var/www/html/backend/content.php';
require '/var/www/html/backend/report_check.php';

$ai_url = rtrim((string) (getenv('AI_SERVICE_URL') ?: 'http://ai:8000'), '/');
$ai_host = strtolower((string) parse_url($ai_url, PHP_URL_HOST));
if (getenv('AI_ENABLED') !== '1' || !in_array($ai_host, array('ai', 'dissent-ai'), true)) {
    fwrite(fopen('php://stderr', 'w'), "Stopped: AI_ENABLED must be 1 and AI_SERVICE_URL must point to the local dissent-ai container (http://ai:8000).\n"
        . 'Now: AI_ENABLED=' . (getenv('AI_ENABLED') === false ? '(not set)' : getenv('AI_ENABLED')) . ', AI service host=' . ($ai_host !== '' ? $ai_host : '(none)') . "\n");
    exit(1);
}

$rows = db_rows(
    "SELECT r.id, r.title, r.description, r.location, r.evidence
     FROM reports r LEFT JOIN report_ai_checks c ON c.report_id = r.id
     WHERE r.status IN ('Pending', 'Verified') AND c.id IS NULL
     ORDER BY r.id"
);
$already = (int) db_rows(
    "SELECT COUNT(*) AS n FROM reports r JOIN report_ai_checks c ON c.report_id = r.id WHERE r.status IN ('Pending', 'Verified')"
)[0]['n'];

$flagged = 0;
$failed = 0;
foreach ($rows as $row) {
    $result = report_check_run($row);
    $flagged += $result['flagged'] ? 1 : 0;
    $failed += $result['status'] === 'ok' ? 0 : 1;
    // Only the number and the outcome, never the text.
    echo 'Report #' . (int) $row['id'] . ': '
        . ($result['status'] !== 'ok' ? 'the AI did not answer - counted as "Needs extra review"'
            : ($result['flagged'] ? 'Needs extra review' : 'no concerns found')) . "\n";
}

echo "\nSummary (checker " . compliance_checker_name() . ', AI service ' . $ai_url . ")\n"
    . '  Checked now:            ' . count($rows) . "\n"
    . '  Needs extra review:     ' . $flagged . ' (including failed)' . "\n"
    . '  AI did not answer:      ' . $failed . "\n"
    . '  Skipped (already had a check): ' . $already . "\n"
    . "Nothing was approved, rejected, published, recorded on the blockchain or emailed.\n";
