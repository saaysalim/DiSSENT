<?php
/*
 * "Export CSV" of the audit log (super admin only, 01/12/2026).
 * Same filters as the Admin page (organisation, action, dates); every row, not grouped.
 * Times are UTC. Cells that a spreadsheet would run as a formula start with a quote.
 */
session_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/admin_tools.php';

require_role(ADMIN_PAGE_ROLES);
session_write_close();

try {
    $rows = admin_audit_rows(admin_audit_filters($_GET), 5000);
} catch (Throwable $error) {
    error_log('DiSSENT: audit export failed.');
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('The audit log could not be exported. Please try again.');
}

// Stops spreadsheet formula injection (=, +, -, @, tab, carriage return at the start).
$cell = function ($value) {
    $value = (string) $value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
};

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="dissent-audit-log-' . gmdate('Y-m-d-Hi') . '-UTC.csv"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 for Excel
fputcsv($out, array('Date and time (UTC)', 'Who', 'Role', 'Organisation', 'Action', 'About', 'Reason'));
foreach ($rows as $row) {
    fputcsv($out, array_map($cell, array(
        date('d/m/Y H:i', strtotime((string) $row['action_at'])),
        $row['admin_name'] ?? 'Deleted account',
        $row['admin_role'] ?? '',
        $row['organisation_name'] ?? ($row['report_id'] !== null ? 'Shared queue' : 'Site'),
        $row['action'],
        admin_audit_subject($row),
        $row['reason'] ?? '',
    )));
}
fclose($out);
