<?php
/*
 * Partner organisations and their partner admins (01/12/2026).
 * Used by Pages/organisations.php (super admin only) and database/seed/partner_admins.php.
 * New partner admin accounts get a random password nobody knows and a "set your password"
 * email (the normal password-reset link, valid 60 minutes). No password is ever shown.
 */
require_once __DIR__ . '/mailer.php';

function organisations_query($sql, $types = '', array $values = array())
{
    global $conn;

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt || ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Organisation database operation failed.');
    }
    return $stmt;
}

// All organisations with their partner admins and number of journalists.
function organisations_overview()
{
    $stmt = organisations_query(
        "SELECT o.id, o.slug, o.name,
                (SELECT COUNT(*) FROM users j WHERE j.organisation_id = o.id AND j.role = 'journalist') AS journalists
         FROM organisations o ORDER BY o.name"
    );
    $organisations = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    $stmt = organisations_query(
        "SELECT id, fullname, email, organisation_id FROM users WHERE role = 'partner_admin' ORDER BY fullname"
    );
    $admins = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    foreach ($organisations as &$organisation) {
        $organisation['admins'] = array_values(array_filter($admins, function ($a) use ($organisation) {
            return (int) $a['organisation_id'] === (int) $organisation['id'];
        }));
    }
    unset($organisation);

    return $organisations;
}

/*
 * The functions below return array(ok, message, audit). audit (only when something
 * changed) says what to write to the audit log: organisation_id, target_type, target_id, details.
 */
function organisation_create($name)
{
    $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
    if ($name === '' || mb_strlen($name, 'UTF-8') > 120 || preg_match('//u', $name) !== 1) {
        return array(false, 'Please enter the organisation name (up to 120 characters).');
    }

    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    $slug = substr($slug !== '' ? $slug : 'organisation', 0, 30);

    $stmt = organisations_query('SELECT COUNT(*) FROM organisations WHERE slug = ? OR name = ?', 'ss', array($slug, $name));
    $exists = (int) mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] > 0;
    mysqli_stmt_close($stmt);
    if ($exists) {
        return array(false, 'An organisation with this name already exists.');
    }

    global $conn;
    mysqli_stmt_close(organisations_query('INSERT INTO organisations (slug, name) VALUES (?, ?)', 'ss', array($slug, $name)));
    $id = (int) mysqli_insert_id($conn);
    return array(true, 'Organisation "' . $name . '" was added.',
        array('organisation_id' => $id, 'target_type' => 'organisation', 'target_id' => $id, 'details' => $name));
}

/*
 * Make someone a partner admin of an organisation.
 * New email: a new account with a random password and a "set your password" email.
 * Existing member ('user'): becomes partner admin (their password stays the same).
 * Returns array(ok, message).
 */
function partner_admin_add($organisation_id, $fullname, $email)
{
    $fullname = trim(preg_replace('/\s+/u', ' ', (string) $fullname));
    $email = strtolower(trim((string) $email));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        return array(false, 'Please type their full email address, e.g. name@example.com');
    }

    $stmt = organisations_query('SELECT name FROM organisations WHERE id = ?', 'i', array((int) $organisation_id));
    $organisation = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$organisation) {
        return array(false, 'Please choose an organisation.');
    }

    $stmt = organisations_query('SELECT id, role, organisation_id FROM users WHERE email = ?', 's', array($email));
    $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    if ($existing) {
        if ($existing['role'] === 'partner_admin' && (int) $existing['organisation_id'] === (int) $organisation_id) {
            return array(true, $email . ' is already a partner admin of ' . $organisation[0] . '.');
        }
        if ($existing['role'] !== 'user') {
            return array(false, 'This account cannot become a partner admin (it is a ' . str_replace('_', ' ', $existing['role']) . ' account).');
        }
        mysqli_stmt_close(organisations_query(
            "UPDATE users SET role = 'partner_admin', organisation_id = ? WHERE id = ? AND role = 'user'",
            'ii',
            array((int) $organisation_id, (int) $existing['id'])
        ));
        return array(true, $email . ' is now a partner admin of ' . $organisation[0] . '. Their password stays the same.',
            array('organisation_id' => (int) $organisation_id, 'target_type' => 'user', 'target_id' => (int) $existing['id'], 'details' => $email . ', existing member'));
    }

    if ($fullname === '' || mb_strlen($fullname, 'UTF-8') > 255 || preg_match('//u', $fullname) !== 1) {
        return array(false, 'Please enter their full name.');
    }

    // Random password nobody knows; the email link sets the real one.
    $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    $category = 'Media Organisation';
    global $conn;
    mysqli_stmt_close(organisations_query(
        "INSERT INTO users (fullname, email, password, role, organisation, organisation_id, consent_at)
         VALUES (?, ?, ?, 'partner_admin', ?, ?, CURRENT_TIMESTAMP)",
        'ssssi',
        array($fullname, $email, $hash, $category, (int) $organisation_id)
    ));
    $new_id = (int) mysqli_insert_id($conn);

    $sent = send_password_reset_email($email, app_page_url('reset_password.php?token=' . create_password_reset($email)));

    return array(true, 'Partner admin ' . $email . ' was added to ' . $organisation[0] . '. '
        . ($sent ? 'They were sent an email to choose a password (the link works for 60 minutes).'
                 : 'The email could not be sent; they can use "Forgot password" on the login page.'),
        array('organisation_id' => (int) $organisation_id, 'target_type' => 'user', 'target_id' => $new_id, 'details' => $email . ', new account'));
}

// Back to an ordinary member. Returns array(ok, message).
function partner_admin_remove($user_id)
{
    $stmt = organisations_query("SELECT email, organisation_id FROM users WHERE id = ? AND role = 'partner_admin'", 'i', array((int) $user_id));
    $before = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);

    $stmt = organisations_query(
        "UPDATE users SET role = 'user', organisation_id = NULL WHERE id = ? AND role = 'partner_admin'",
        'i',
        array((int) $user_id)
    );
    $changed = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);

    return $changed === 1 && $before
        ? array(true, 'The partner admin is now an ordinary member.',
            array('organisation_id' => (int) $before['organisation_id'], 'target_type' => 'user', 'target_id' => (int) $user_id, 'details' => $before['email']))
        : array(false, 'This account is not a partner admin.');
}
