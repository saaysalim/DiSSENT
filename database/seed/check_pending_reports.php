<?php
/*
 * One-off: runs the automatic check (step 5) for reports that are waiting for review
 * but were submitted before the check existed. It only adds rows to report_ai_checks;
 * reports are not changed, approved or rejected. The text goes to the same check as new
 * reports (the local AI service when AI_ENABLED=1, otherwise the rules). Safe to run again:
 * reports that already have a result are skipped.
 *
 * Run (PowerShell, from DiSSENT-clean), after the migration 2026-12-01_partner_review.sql:
 *   Get-Content .\database\seed\check_pending_reports.php | docker exec -i dissent-web php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

require '/var/www/html/backend/db.php';
require '/var/www/html/backend/content.php';
require '/var/www/html/backend/report_check.php';

$rows = db_rows(
    "SELECT r.id, r.title, r.description, r.location, r.evidence
     FROM reports r LEFT JOIN report_ai_checks c ON c.report_id = r.id
     WHERE r.status IN ('Pending', 'Verified') AND c.id IS NULL
     ORDER BY r.id"
);

$flagged = 0;
foreach ($rows as $row) {
    $result = report_check_run($row);
    $flagged += $result['flagged'] ? 1 : 0;
    // Only the id and the outcome, never the text.
    echo 'Report #' . (int) $row['id'] . ': ' . ($result['flagged'] ? 'needs extra review' : 'no concerns found') . ($result['status'] === 'ok' ? '' : ' (the check did not work)') . "\n";
}

echo count($rows) . ' report(s) checked, ' . $flagged . ' need extra review. Checker: ' . compliance_checker_name() . "\n";
