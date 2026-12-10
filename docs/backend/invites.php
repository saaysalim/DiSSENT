<?php
/*
 * Organisation invites (partner review workflow, step 4, 01/12/2026).
 *
 * A partner admin invites a journalist by email. The invite is a single-use link that
 * expires after INVITE_DAYS days; the database keeps only a SHA-256 hash of the token
 * (organisation_invites.token_hash), so a copy of the database cannot be used to join.
 *
 *  - No account yet: register.php?invite=TOKEN registers a journalist of that organisation
 *    (the email address is fixed to the invited one).
 *  - Existing ordinary member: invite.php?token=TOKEN, logged in with the invited email,
 *    "Join <organisation>" makes them a journalist of that organisation.
 * The partner admin always sees the same answer ("Invite sent"), whether or not the
 * address already has an account.
 */
require_once __DIR__ . '/mailer.php';

const INVITE_DAYS = 7;
const INVITES_PER_DAY = 30;   // per partner admin
const INVITE_JOIN_ROLES = array('user', 'journalist', 'independent_journalist');   // who may accept an invite

function invite_query($sql, $types = '', array $values = array())
{
    global $conn;

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt || ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Invite database operation failed.');
    }
    return $stmt;
}

function invite_token_hash($token)
{
    return hash('sha256', (string) $token);
}

/*
 * Creates an invite and emails the link. $account is the partner admin (account_current()).
 * Returns array(ok, message, audit) like the organisation functions.
 */
function invite_create(array $account, $email)
{
    $email = strtolower(trim((string) $email));

    if (($account['role'] ?? '') !== 'partner_admin' || empty($account['organisation_id'])) {
        return array(false, 'Only partner admins can invite journalists.');
    }
    if ($email === '' || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return array(false, 'Please type their full email address, e.g. name@example.com');
    }

    $stmt = invite_query(
        'SELECT COUNT(*) FROM organisation_invites WHERE invited_by = ? AND created_at >= NOW() - INTERVAL 1 DAY',
        'i',
        array($account['id'])
    );
    $today = (int) mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];
    mysqli_stmt_close($stmt);
    if ($today >= INVITES_PER_DAY) {
        return array(false, 'You have sent the maximum number of invites for today. Please try again tomorrow.');
    }

    // An earlier pending invite for the same address and organisation is replaced.
    mysqli_stmt_close(invite_query(
        'UPDATE organisation_invites SET revoked_at = CURRENT_TIMESTAMP
         WHERE organisation_id = ? AND email = ? AND used_at IS NULL AND revoked_at IS NULL',
        'is',
        array($account['organisation_id'], $email)
    ));

    $token = bin2hex(random_bytes(32));
    mysqli_stmt_close(invite_query(
        'INSERT INTO organisation_invites (organisation_id, email, token_hash, invited_by, expires_at)
         VALUES (?, ?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ' . INVITE_DAYS . ' DAY))',
        'issi',
        array($account['organisation_id'], $email, invite_token_hash($token), $account['id'])
    ));
    global $conn;
    $invite_id = (int) mysqli_insert_id($conn);

    $sent = send_invite_email($email, (string) $account['organisation_name'], (string) $account['fullname'], app_page_url('invite.php?token=' . $token));

    return array(true,
        'Invite sent to ' . $email . '. The link works once and for ' . INVITE_DAYS . ' days.'
            . ($sent ? '' : ' The email could not be sent; please check the System status or try again later.'),
        array('organisation_id' => $account['organisation_id'], 'target_type' => 'invite', 'target_id' => $invite_id, 'details' => $email));
}

/*
 * A valid invite for this token, or null: not used, not withdrawn, not expired.
 * Returns id, organisation_id, organisation_name, email, expires_at.
 */
function invite_find($token)
{
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = invite_query(
        'SELECT i.id, i.organisation_id, o.name AS organisation_name, i.email, i.expires_at
         FROM organisation_invites i JOIN organisations o ON o.id = i.organisation_id
         WHERE i.token_hash = ? AND i.used_at IS NULL AND i.revoked_at IS NULL AND i.expires_at > CURRENT_TIMESTAMP
         LIMIT 1',
        's',
        array(invite_token_hash($token))
    );
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

/*
 * Uses the invite for account $user_id (single use, safe against two tabs at once).
 * The account becomes a journalist of the organisation. Only ordinary members ('user'),
 * journalists and independent journalists can join. Returns true when it worked. Call inside a transaction.
 */
function invite_redeem($token, $user_id)
{
    $invite = invite_find($token);
    if (!$invite) {
        return false;
    }

    $stmt = invite_query(
        'UPDATE organisation_invites SET used_at = CURRENT_TIMESTAMP, used_by = ?
         WHERE id = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > CURRENT_TIMESTAMP',
        'ii',
        array((int) $user_id, (int) $invite['id'])
    );
    $claimed = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    if (!$claimed) {
        return false;
    }

    // The invite link was emailed to this address, so it also counts as confirmed.
    // An independent journalist who accepts becomes a journalist of the organisation.
    $stmt = invite_query(
        "UPDATE users SET role = 'journalist', organisation_id = ?, email_confirmed_at = COALESCE(email_confirmed_at, CURRENT_TIMESTAMP)
         WHERE id = ? AND LOWER(email) = ? AND role IN ('user', 'journalist', 'independent_journalist')",
        'iis',
        array((int) $invite['organisation_id'], (int) $user_id, strtolower($invite['email']))
    );
    $changed = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    if (!$changed) {
        throw new RuntimeException('Invite does not match this account.');
    }

    return true;
}

// The partner admin's invites for their organisation, newest first.
function invite_list($organisation_id, $limit = 50)
{
    $limit = max(1, min(200, (int) $limit));
    $stmt = invite_query(
        "SELECT i.id, i.email, i.created_at, i.expires_at, i.used_at, i.revoked_at, u.fullname AS invited_by_name,
                CASE WHEN i.used_at IS NOT NULL THEN 'joined'
                     WHEN i.revoked_at IS NOT NULL THEN 'withdrawn'
                     WHEN i.expires_at <= CURRENT_TIMESTAMP THEN 'expired'
                     ELSE 'pending' END AS state
         FROM organisation_invites i LEFT JOIN users u ON u.id = i.invited_by
         WHERE i.organisation_id = ?
         ORDER BY i.created_at DESC, i.id DESC
         LIMIT $limit",
        'i',
        array((int) $organisation_id)
    );
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

// Withdraw a pending invite of the admin's own organisation. Returns array(ok, message, audit).
function invite_withdraw(array $account, $invite_id)
{
    $stmt = invite_query(
        'SELECT email FROM organisation_invites WHERE id = ? AND organisation_id = ? AND used_at IS NULL AND revoked_at IS NULL',
        'ii',
        array((int) $invite_id, (int) $account['organisation_id'])
    );
    $row = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$row) {
        return array(false, 'This invite cannot be withdrawn (it was already used, withdrawn, or belongs to another organisation).');
    }
    mysqli_stmt_close(invite_query('UPDATE organisation_invites SET revoked_at = CURRENT_TIMESTAMP WHERE id = ?', 'i', array((int) $invite_id)));
    return array(true, 'The invite to ' . $row[0] . ' was withdrawn. The link no longer works.',
        array('organisation_id' => $account['organisation_id'], 'target_type' => 'invite', 'target_id' => (int) $invite_id, 'details' => $row[0]));
}

// Journalists of an organisation (for the partner admin).
function organisation_journalists($organisation_id)
{
    $stmt = invite_query(
        "SELECT id, fullname, email, created_at FROM users WHERE organisation_id = ? AND role = 'journalist' ORDER BY fullname",
        'i',
        array((int) $organisation_id)
    );
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}
