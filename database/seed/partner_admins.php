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
require '/var/www/html/backend/mailer.php';

$accounts = array(
    'mict' => array('email' => 'mict-admin@example.com', 'name' => 'MiCT Partner Admin (test)'),
    'echo' => array('email' => 'echo-admin@example.com', 'name' => 'ECHO Partner Admin (test)'),
);

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^(mict|echo)=(.+)$/', $arg, $m) && filter_var($m[2], FILTER_VALIDATE_EMAIL)) {
        $accounts[$m[1]]['email'] = strtolower($m[2]);
    }
}

foreach ($accounts as $slug => $account) {
    $stmt = mysqli_prepare($conn, 'SELECT id FROM organisations WHERE slug = ?');
    if (!$stmt) {
        fwrite(STDERR, "Run the migration 2026-12-01_partner_review.sql first.\n");
        exit(1);
    }
    mysqli_stmt_bind_param($stmt, 's', $slug);
    mysqli_stmt_execute($stmt);
    $organisation_id = (int) (mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0);
    mysqli_stmt_close($stmt);

    if ($organisation_id === 0) {
        fwrite(STDERR, "Organisation '$slug' not found.\n");
        continue;
    }

    $email = $account['email'];
    $stmt = mysqli_prepare($conn, 'SELECT id, role FROM users WHERE email = ?');
    mysqli_stmt_bind_param($stmt, 's', $email);
    mysqli_stmt_execute($stmt);
    $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if ($existing && !in_array($existing['role'], array('partner_admin', 'user'), true)) {
        echo "$email is a '{$existing['role']}' account: left unchanged.\n";
        continue;
    }

    if ($existing) {
        $stmt = mysqli_prepare($conn, "UPDATE users SET role = 'partner_admin', organisation_id = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'ii', $organisation_id, $existing['id']);
        $status = 'already existed';
    } else {
        // Random password nobody knows; the email link sets the real one.
        $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $category = 'Media Organisation';
        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO users (fullname, email, password, role, organisation, organisation_id, consent_at)
             VALUES (?, ?, ?, 'partner_admin', ?, ?, CURRENT_TIMESTAMP)"
        );
        mysqli_stmt_bind_param($stmt, 'ssssi', $account['name'], $email, $hash, $category, $organisation_id);
        $status = 'created';
    }

    if (!mysqli_stmt_execute($stmt)) {
        fwrite(STDERR, "Could not save $email.\n");
        continue;
    }
    mysqli_stmt_close($stmt);

    $token = create_password_reset($email);
    $sent = send_password_reset_email($email, app_page_url('reset_password.php?token=' . $token));

    echo strtoupper($slug) . " partner admin $email: $status; "
        . ($sent ? 'password link sent (see Mailpit).' : 'the email could not be sent; use "Forgot password" on the login page.') . "\n";
}
