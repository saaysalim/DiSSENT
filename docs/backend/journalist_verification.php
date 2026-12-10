<?php
/*
 * Independent journalists (phase 7, 10/12/2026; migration 2026-12-10_independent_journalists.sql).
 *
 * A member ('user') with a confirmed email address applies on apply_verification.php with a
 * display name or pen name, the outlets they worked for, 1-3 links to published work, an
 * optional referee and a short note. Reviewers decide on the Review page ("Verification requests"):
 *   - the super admin, always;
 *   - partner admins only when PARTNER_ADMINS_VERIFY_JOURNALISTS=1 (docker-compose / .env).
 * Approve: the account becomes 'independent_journalist' (no organisation; their reports go to
 * the shared review queue). Decline: a reason is required and the applicant sees it.
 * Both: one row in admin_actions ('Verification approved' / 'Verification declined', with the
 * reason) and an email to the applicant. The application row itself (pen name, outlets, links,
 * referee, note) is deleted JV_KEEP_DAYS days after the decision (jv_purge_old(), which runs
 * whenever the Review page or the apply page is opened), so only the admin_actions row stays.
 * Nothing in an application is ever shown publicly.
 */
require_once __DIR__ . '/mailer.php';

const JV_KEEP_DAYS = 30;
const JV_APPLICATIONS_PER_30_DAYS = 3;
const JV_REASON_MAX = 2000;

function jv_query($sql, $types = '', array $values = array())
{
    global $conn;

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt || ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Verification request database operation failed.');
    }
    return $stmt;
}

function jv_rows($sql, $types = '', array $values = array())
{
    $stmt = jv_query($sql, $types, $values);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

// Config option: may partner admins decide verification requests too? (default: no)
function jv_partner_admins_may_review()
{
    return getenv('PARTNER_ADMINS_VERIFY_JOURNALISTS') === '1';
}

function jv_can_review($account)
{
    if (!is_array($account)) {
        return false;
    }
    return in_array($account['role'] ?? '', ADMIN_PAGE_ROLES, true)
        || (($account['role'] ?? '') === 'partner_admin' && jv_partner_admins_may_review());
}

// Deletes application details JV_KEEP_DAYS days after the decision. Returns the number deleted.
function jv_purge_old()
{
    $stmt = jv_query(
        "DELETE FROM journalist_applications
         WHERE status <> 'pending' AND decided_at IS NOT NULL AND decided_at < NOW() - INTERVAL " . JV_KEEP_DAYS . ' DAY'
    );
    $deleted = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    return max(0, (int) $deleted);
}

function jv_decode(array $row)
{
    $links = json_decode((string) $row['links'], true);
    $row['links'] = is_array($links) ? array_values(array_filter($links, 'is_string')) : array();
    return $row;
}

// The member's newest application (null if none, or deleted after the decision).
function jv_latest($user_id)
{
    $rows = jv_rows('SELECT * FROM journalist_applications WHERE user_id = ? ORDER BY id DESC LIMIT 1', 'i', array((int) $user_id));
    return $rows ? jv_decode($rows[0]) : null;
}

// Plain text of at most $max characters (valid UTF-8, no NUL); '' when empty.
function jv_text($value, $max, &$ok)
{
    $value = is_string($value) ? trim($value) : '';
    if (preg_match('//u', $value) !== 1 || strpos($value, "\0") !== false || mb_strlen($value, 'UTF-8') > $max) {
        $ok = false;
    }
    return $value;
}

function jv_valid_link($url)
{
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    return strlen($url) <= 500 && filter_var($url, FILTER_VALIDATE_URL) !== false && in_array($scheme, array('http', 'https'), true);
}

/*
 * Saves an application from the form. Returns array(ok, errors, form).
 * $account comes from account_current().
 */
function jv_submit(array $account, array $post)
{
    $form = array(
        'display_name' => '', 'outlets' => '', 'link1' => '', 'link2' => '', 'link3' => '',
        'referee_name' => '', 'referee_contact' => '', 'note' => '',
    );
    $limits = array(
        'display_name' => 100, 'outlets' => 500, 'link1' => 500, 'link2' => 500, 'link3' => 500,
        'referee_name' => 150, 'referee_contact' => 200, 'note' => 1000,
    );
    $errors = array();
    $text_ok = true;
    foreach ($limits as $field => $max) {
        $form[$field] = jv_text($post[$field] ?? '', $max, $text_ok);
    }

    if (($account['role'] ?? '') !== 'user') {
        return array(false, array('Only members who are not in an organisation can apply.'), $form);
    }
    if (empty($account['email_confirmed'])) {
        return array(false, array('Please confirm your email address first.'), $form);
    }
    if (!$text_ok) {
        $errors[] = 'Please keep each answer within its length limit (shown under the box).';
    }
    if ($form['display_name'] === '') {
        $errors[] = 'Please enter the name you publish under (a pen name is fine).';
    }
    if ($form['outlets'] === '') {
        $errors[] = 'Please name at least one outlet you worked for.';
    }
    $links = array();
    foreach (array('link1', 'link2', 'link3') as $field) {
        if ($form[$field] === '') {
            continue;
        }
        if (!jv_valid_link($form[$field])) {
            $errors[] = 'Please enter each link as a full web address starting with https:// or http://.';
            break;
        }
        $links[] = $form[$field];
    }
    if (!$links && !$errors) {
        $errors[] = 'Please add at least one link to your published work.';
    }
    if (($form['referee_name'] === '') !== ($form['referee_contact'] === '')) {
        $errors[] = 'For a referee, please give both a name and a way to contact them, or leave both empty.';
    }
    if ($errors) {
        return array(false, $errors, $form);
    }

    $counts = jv_rows(
        "SELECT SUM(status = 'pending') AS pending, SUM(created_at >= NOW() - INTERVAL 30 DAY) AS recent
         FROM journalist_applications WHERE user_id = ?",
        'i',
        array((int) $account['id'])
    )[0];
    if ((int) $counts['pending'] > 0) {
        return array(false, array('You already have a request waiting for a decision.'), $form);
    }
    if ((int) $counts['recent'] >= JV_APPLICATIONS_PER_30_DAYS) {
        return array(false, array('You have applied ' . JV_APPLICATIONS_PER_30_DAYS . ' times in the last 30 days. Please try again later.'), $form);
    }

    $null = function ($value) {
        return $value === '' ? null : $value;
    };
    mysqli_stmt_close(jv_query(
        'INSERT INTO journalist_applications (user_id, display_name, outlets, links, referee_name, referee_contact, note)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        'issssss',
        array(
            (int) $account['id'], $form['display_name'], $form['outlets'],
            json_encode($links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $null($form['referee_name']), $null($form['referee_contact']), $null($form['note']),
        )
    ));

    return array(true, array(), $form);
}

// Waiting requests, oldest first, with the member's account details.
function jv_pending()
{
    return array_map('jv_decode', jv_rows(
        "SELECT a.*, u.fullname, u.email, u.organisation AS category, u.created_at AS member_since
         FROM journalist_applications a JOIN users u ON u.id = a.user_id
         WHERE a.status = 'pending' AND u.role = 'user'
         ORDER BY a.created_at ASC, a.id ASC"
    ));
}

// Recent decisions from the audit log (the application rows themselves are deleted later).
function jv_recent_decisions($limit = 10)
{
    $limit = max(1, min(50, (int) $limit));
    return jv_rows(
        "SELECT aa.action, aa.reason, aa.action_at, member.fullname AS member, reviewer.fullname AS reviewer, o.name AS reviewer_organisation
         FROM admin_actions aa
         LEFT JOIN users member ON member.id = aa.target_id
         LEFT JOIN users reviewer ON reviewer.id = aa.admin_id
         LEFT JOIN organisations o ON o.id = aa.organisation_id
         WHERE aa.action IN ('Verification approved', 'Verification declined') AND aa.target_type = 'user'
         ORDER BY aa.action_at DESC, aa.id DESC
         LIMIT $limit"
    );
}

/*
 * Approve or decline a request. $decision 'approve' or 'decline'; $reason is required when
 * declining (the applicant sees it). Returns array('errors' => [...], 'notice' => '').
 */
function jv_decide(array $account, $application_id, $decision, $reason)
{
    global $conn;

    $reason = trim((string) $reason);
    $application_id = (int) $application_id;
    $errors = array();

    if (!jv_can_review($account)) {
        $errors[] = 'You cannot decide verification requests.';
    }
    if ($application_id <= 0 || !in_array($decision, array('approve', 'decline'), true)) {
        $errors[] = 'Please choose Approve or Decline for a request.';
    }
    if ($decision === 'decline' && $reason === '') {
        $errors[] = 'Please give a reason for declining. The applicant will see it.';
    }
    if (preg_match('//u', $reason) !== 1 || mb_strlen($reason, 'UTF-8') > JV_REASON_MAX) {
        $errors[] = 'Please keep the reason within 2,000 characters.';
    }
    if ($errors) {
        return array('errors' => $errors, 'notice' => '');
    }

    $approved = $decision === 'approve';
    $started = false;
    try {
        if (!mysqli_begin_transaction($conn)) {
            throw new RuntimeException('Could not start transaction.');
        }
        $started = true;

        $rows = jv_rows(
            "SELECT a.id, a.user_id, a.status, u.role, u.email, u.fullname
             FROM journalist_applications a JOIN users u ON u.id = a.user_id
             WHERE a.id = ? FOR UPDATE",
            'i',
            array($application_id)
        );
        $app = $rows[0] ?? null;

        if (!$app || $app['status'] !== 'pending') {
            mysqli_rollback($conn);
            return array('errors' => array('This request was already decided or no longer exists. Refresh the page.'), 'notice' => '');
        }
        if ((int) $app['user_id'] === (int) $account['id']) {
            mysqli_rollback($conn);
            return array('errors' => array('You cannot decide your own request.'), 'notice' => '');
        }
        if ($approved) {
            $stmt = jv_query(
                "UPDATE users SET role = 'independent_journalist', organisation_id = NULL WHERE id = ? AND role = 'user'",
                'i',
                array((int) $app['user_id'])
            );
            $changed = mysqli_stmt_affected_rows($stmt);
            mysqli_stmt_close($stmt);
            if ($changed !== 1) {
                mysqli_rollback($conn);
                return array('errors' => array('This member is no longer an ordinary member (for example, they joined an organisation). Please decline the request instead.'), 'notice' => '');
            }
        }

        $status = $approved ? 'approved' : 'declined';
        $saved_reason = $reason !== '' ? $reason : null;
        mysqli_stmt_close(jv_query(
            'UPDATE journalist_applications SET status = ?, decision_reason = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP WHERE id = ?',
            'ssii',
            array($status, $saved_reason, (int) $account['id'], $application_id)
        ));

        // The lasting record: who decided, when, the decision and the reason.
        admin_audit($account['id'], $approved ? 'Verification approved' : 'Verification declined', array(
            'organisation_id' => $account['organisation_id'] ?? null,
            'target_type' => 'user',
            'target_id' => (int) $app['user_id'],
            'details' => 'independent journalist',
            'reason' => $reason,
        ));

        if (!mysqli_commit($conn)) {
            throw new RuntimeException('Could not save the decision.');
        }
        $started = false;
    } catch (Throwable $error) {
        if ($started) {
            try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
        }
        error_log('DiSSENT: verification decision failed for request ' . $application_id . ': ' . get_class($error));
        return array('errors' => array('The decision could not be saved. Please try again.'), 'notice' => '');
    }

    $sent = send_verification_outcome_email((string) $app['email'], $approved, $reason);
    $notice = ($approved ? 'Approved: ' . $app['fullname'] . ' is now a verified independent journalist.' : 'Declined the request from ' . $app['fullname'] . '.')
        . ($sent ? ' They were emailed.' : ' The email could not be sent.');

    return array('errors' => array(), 'notice' => $notice);
}
