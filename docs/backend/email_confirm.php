<?php
/*
 * Email confirmation (phase 7, 10/12/2026; migration 2026-12-10_independent_journalists.sql).
 *
 * After registering, the member gets a link that confirms their email address. The link
 * works once and for EMAIL_CONFIRM_HOURS hours; the database keeps only a SHA-256 hash of
 * its token (email_confirmations.token_hash), like organisation invites.
 * Until the address is confirmed (users.email_confirmed_at IS NULL) the member can log in,
 * but cannot submit reports or send message requests. "Resend link" sends a new link
 * (the older ones stop working), at most EMAIL_CONFIRM_RESENDS_PER_HOUR times an hour.
 * Accounts created through an organisation invite are confirmed straight away (the invite
 * link was emailed to that address). Accounts that existed before phase 7 count as confirmed.
 */
require_once __DIR__ . '/mailer.php';

const EMAIL_CONFIRM_HOURS = 24;
const EMAIL_CONFIRM_RESENDS_PER_HOUR = 3;

function email_confirm_query($sql, $types = '', array $values = array())
{
    global $conn;

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt || ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Email confirmation database operation failed.');
    }
    return $stmt;
}

/*
 * Makes a new link for this account and emails it. Earlier unused links stop working.
 * $welcome: true right after registering (the email also says "Welcome").
 * Returns true when the email was sent.
 */
function email_confirm_send($user_id, $email, $fullname, $welcome = false)
{
    $user_id = (int) $user_id;

    mysqli_stmt_close(email_confirm_query(
        'DELETE FROM email_confirmations WHERE user_id = ? AND used_at IS NULL',
        'i',
        array($user_id)
    ));

    $token = bin2hex(random_bytes(32));
    mysqli_stmt_close(email_confirm_query(
        'INSERT INTO email_confirmations (user_id, token_hash, expires_at)
         VALUES (?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ' . EMAIL_CONFIRM_HOURS . ' HOUR))',
        'is',
        array($user_id, hash('sha256', $token))
    ));

    return send_email_confirmation_email($email, $fullname, app_page_url('confirm_email.php?token=' . $token), $welcome);
}

/*
 * Uses a link. Returns the account id when the link was valid (the address is now
 * confirmed), or 0 when it is not valid (wrong, already used, replaced or expired).
 */
function email_confirm_use($token)
{
    global $conn;

    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return 0;
    }
    $hash = hash('sha256', $token);

    mysqli_begin_transaction($conn);
    try {
        $stmt = email_confirm_query(
            'SELECT id, user_id FROM email_confirmations
             WHERE token_hash = ? AND used_at IS NULL AND expires_at > CURRENT_TIMESTAMP
             LIMIT 1 FOR UPDATE',
            's',
            array($hash)
        );
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$row) {
            mysqli_rollback($conn);
            return 0;
        }

        mysqli_stmt_close(email_confirm_query('UPDATE email_confirmations SET used_at = CURRENT_TIMESTAMP WHERE id = ?', 'i', array((int) $row['id'])));
        mysqli_stmt_close(email_confirm_query(
            "UPDATE users SET email_confirmed_at = COALESCE(email_confirmed_at, CURRENT_TIMESTAMP) WHERE id = ? AND role <> 'deleted'",
            'i',
            array((int) $row['user_id'])
        ));
        mysqli_commit($conn);
        return (int) $row['user_id'];
    } catch (Throwable $error) {
        try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
        throw $error;
    }
}

/*
 * "Resend link" for the logged-in account. Returns array(ok, message).
 */
function email_confirm_resend(array $account)
{
    if (!empty($account['email_confirmed'])) {
        return array(true, 'Your email address is already confirmed.');
    }

    $stmt = email_confirm_query('SELECT email, fullname FROM users WHERE id = ?', 'i', array((int) $account['id']));
    $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$user) {
        return array(false, 'The link could not be sent. Please try again later.');
    }

    if (email_confirm_resends_last_hour((int) $account['id']) >= EMAIL_CONFIRM_RESENDS_PER_HOUR) {
        return array(false, 'You asked for several links in the last hour. Please check your inbox and spam folder, or try again in an hour.');
    }

    auth_record_attempt('confirm_resend', 'user-' . (int) $account['id']);
    $sent = email_confirm_send((int) $account['id'], (string) $user['email'], (string) $user['fullname']);

    return $sent
        ? array(true, 'We sent a new confirmation link to ' . $user['email'] . '. It works for ' . EMAIL_CONFIRM_HOURS . ' hours. Check your spam folder too.')
        : array(false, 'The email could not be sent. Please try again later.');
}

// Times "Resend link" was used in the last hour (recorded in auth_attempts, kept one day).
function email_confirm_resends_last_hour($user_id)
{
    $kind = 'confirm_resend';
    $hash = auth_email_hash('user-' . (int) $user_id);
    $stmt = email_confirm_query(
        'SELECT COUNT(*) FROM auth_attempts WHERE kind = ? AND email_hash = ? AND created_at >= NOW() - INTERVAL 1 HOUR',
        'ss',
        array($kind, $hash)
    );
    $count = (int) mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];
    mysqli_stmt_close($stmt);
    return $count;
}

/*
 * The box shown to members who have not confirmed yet, with "Resend link".
 * $what: what they cannot do yet, e.g. 'submit reports'. $return: page to come back to.
 */
function email_confirm_notice_html($what, $return)
{
    // Answer to "Resend link" (set by confirm_email.php), shown once inside the box.
    $flash = $_SESSION['confirm_notice'] ?? null;
    unset($_SESSION['confirm_notice']);
    $flash_html = is_array($flash) && count($flash) === 2 && is_string($flash[1])
        ? '<p class="confirm-email-notice__result' . ($flash[0] ? '' : ' confirm-email-notice__result--error') . '" role="' . ($flash[0] ? 'status' : 'alert') . '">' . e($flash[1]) . '</p>'
        : '';

    return '<div class="notice notice--info confirm-email-notice" id="confirmEmail">'
        . $flash_html
        . '<p><strong>Please confirm your email address</strong> to ' . e($what) . '. '
        . 'We sent you a link when you registered (it works for ' . EMAIL_CONFIRM_HOURS . ' hours). Check your spam folder too.</p>'
        . '<form method="POST" action="confirm_email.php" class="confirm-email-notice__form">'
        . csrf_field()
        . '<input type="hidden" name="action" value="resend">'
        . '<input type="hidden" name="return" value="' . e($return) . '">'
        . '<button type="submit" class="btn-secondary">Resend link</button>'
        . '</form></div>';
}
