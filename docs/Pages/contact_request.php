<?php
/*
 * "New message" (backend/contacts.php):
 *  - "Name or email" with a full email address: a message request to the account with exactly
 *    this address. Always the same answer whether or not the address has an account.
 *  - with a name (at least 3 letters, plan phase 3): up to 10 members, shown under the box on
 *    messaging.php (name and organisation, never the email address).
 *  - action=request_user: "Send request" next to a person from those results.
 * All POST, so names and addresses never appear in an address or the web server's log.
 */
session_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/contacts.php';

require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: messaging.php');
    exit();
}

verify_csrf();

$user_id = (int) $_SESSION['user_id'];
$text = is_string($_POST['message'] ?? null) ? $_POST['message'] : '';
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
// "who" is the box "Name or email"; "email" is the older field name.
$who = is_string($_POST['who'] ?? null) ? $_POST['who'] : (is_string($_POST['email'] ?? null) ? $_POST['email'] : '');

try {
    if ($action === 'request_user') {
        $result = contacts_send_request_to_user($user_id, (int) ($_POST['user_id'] ?? 0), $text);
    } elseif (strpos($who, '@') === false && trim($who) !== '') {
        // A name: search, then show the results under the box.
        $confirmed = messages_rows('SELECT email_confirmed_at IS NOT NULL AS ok FROM users WHERE id = ?', 'i', array($user_id));
        if ((int) ($confirmed[0]['ok'] ?? 0) !== 1) {
            $result = array('ok' => false, 'message' => CONTACT_CONFIRM_FIRST);
        } else {
            $search = contacts_name_search($user_id, $who);
            if ($search['status'] === 'short') {
                $result = array('ok' => false, 'message' => CONTACT_WHO_INVALID, 'field' => 'email');
            } elseif ($search['status'] === 'limited') {
                $result = array('ok' => false, 'message' => 'You searched many times in the last minute. Please wait a minute and try again.');
            } else {
                $_SESSION['contact_search'] = array(
                    'term' => mb_substr(trim($who), 0, 100, 'UTF-8'),
                    'people' => $search['people'],
                    'message' => mb_substr($text, 0, CONTACT_FIRST_MESSAGE_MAX, 'UTF-8'),
                );
                header('Location: messaging.php?new=1#searchResults', true, 303);
                exit();
            }
        }
    } else {
        $result = contacts_send_request($user_id, $who, $text);
    }
} catch (Throwable $error) {
    error_log('DiSSENT: message request failed: ' . get_class($error));
    $result = array('ok' => false, 'message' => 'Your request could not be sent. Please try again.');
}

// Not a name or email address: the error is shown next to the box, not at the top.
$field_error = ($result['field'] ?? '') === 'email' ? $result['message'] : '';
if ($field_error === '') {
    $_SESSION['contact_notice'] = array($result['ok'] ? 'success' : 'error', $result['message']);
}

// Keep what was typed only when the form has to be corrected.
if (!$result['ok'] && $result['message'] !== CONTACT_REQUEST_LIMIT_REPLY) {
    $_SESSION['contact_form'] = array('email' => mb_substr(trim($who), 0, 255, 'UTF-8'), 'message' => mb_substr($text, 0, 500, 'UTF-8'), 'email_error' => $field_error);
}

header('Location: messaging.php' . ($result['ok'] ? '' : '?new=1#newRequest'), true, 303);
exit();
