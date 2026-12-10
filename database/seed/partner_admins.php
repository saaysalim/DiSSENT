<?php
/*
 * Local test setup: one partner admin for MiCT and one for ECHO (01/12/2026).
 *
 * No password is stored here or printed. Each account gets a random password that nobody
 * knows, and a "Reset your DiSSENT password" email (Mailpit locally, valid 60 minutes).
 * Open the link in Mailpit (http://127.0.0.1:8025) and choose a password.
 * Safe to run again: existing accounts keep their password and get a new link.
 *
 * Run (PowerShell, from DiSSENT-clean), after the migration 2026-12-01_partner_review.sql:
 *   Get-Content .\database\seed\partner_admins.php | docker exec -i dissent-web php
 * Other email addresses (optional):
 *   Get-Content .\database\seed\partner_admins.php | docker exec -i dissent-web php -- mict=you@example.org echo=other@example.org
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

// Used by app_page_url() for the link in the email.
$_SERVER['SCRIPT_NAME'] = '/Pages/seed.php';

require '/var/www/html/backend/db.php';
require '/var/www/html/backend/content.php';
require_once '/var/www/html/backend/mailer.php';

$accounts = array(
    'mict' => array('email' => 'mict-admin@example.com', 'name' => 'MiCT Partner Admin (test)'),
    'echo' => array('email' => 'echo-admin@example.com', 'name' => 'ECHO Partner Admin (test)'),
);

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^(mict|echo)=(.+)$/', $arg, $m) && filter_var($m[2], FILTER_VALIDATE_EMAIL)) {
        $accounts[$m[1]]['email'] = strtolower($m[2]);
    }
}

require_once '/var/www/html/backend/organisations.php';

foreach ($accounts as $slug => $account) {
    $stmt = mysqli_prepare($conn, 'SELECT id FROM organisations WHERE slug = ?');
    if (!$stmt) {
        fwrite(fopen('php://stderr', 'w'), "Run the migration 2026-12-01_partner_review.sql first.
");
        exit(1);
    }
    mysqli_stmt_bind_param($stmt, 's', $slug);
    mysqli_stmt_execute($stmt);
    $organisation_id = (int) (mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0);
    mysqli_stmt_close($stmt);

    if ($organisation_id === 0) {
        fwrite(fopen('php://stderr', 'w'), "Organisation '$slug' not found.
");
        continue;
    }

    // Same code as the Organisations page. An existing partner admin gets a fresh password link.
    list($ok, $message) = partner_admin_add($organisation_id, $account['name'], $account['email']);
    if ($ok && strpos($message, 'already a partner admin') !== false) {
        $sent = send_password_reset_email($account['email'], app_page_url('reset_password.php?token=' . create_password_reset($account['email'])));
        $message .= $sent ? ' A new password link was sent (see Mailpit).' : ' The email could not be sent.';
    }
    echo strtoupper($slug) . ': ' . $message . "
";
}
