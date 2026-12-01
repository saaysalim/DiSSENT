<?php
/*
 * Contact messages on the Admin page (super admin only, 01/12/2026):
 * "Mark as handled", "Mark as new" and "Delete" (after a confirmation step on the page).
 * Every action is written to the audit log. The log keeps only the message number,
 * never the sender's name, email address or text.
 */
session_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/admin_tools.php';

$account = require_role(ADMIN_PAGE_ROLES);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: admin.php#contactMessages', true, 303);
    exit();
}

verify_csrf();

$id = filter_var($_POST['contact_id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$result = array('error', 'Please choose a contact message.');

if ($id && in_array($action, array('handled', 'new', 'delete'), true)) {
    try {
        mysqli_begin_transaction($conn);

        if ($action === 'delete') {
            $stmt = mysqli_prepare($conn, 'DELETE FROM contact_messages WHERE id = ?');
            mysqli_stmt_bind_param($stmt, 'i', $id);
        } elseif ($action === 'handled') {
            $stmt = mysqli_prepare($conn, "UPDATE contact_messages SET status = 'handled', handled_at = CURRENT_TIMESTAMP, handled_by = ? WHERE id = ? AND status = 'new'");
            mysqli_stmt_bind_param($stmt, 'ii', $account['id'], $id);
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE contact_messages SET status = 'new', handled_at = NULL, handled_by = NULL WHERE id = ? AND status = 'handled'");
            mysqli_stmt_bind_param($stmt, 'i', $id);
        }

        if (!$stmt || !mysqli_stmt_execute($stmt)) {
            throw new RuntimeException('Contact message update failed.');
        }
        $changed = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);

        if ($changed === 1) {
            $labels = array('handled' => 'Contact message handled', 'new' => 'Contact message marked new', 'delete' => 'Contact message deleted');
            admin_audit($account['id'], $labels[$action], array('target_type' => 'contact_message', 'target_id' => $id));
            $words = array('handled' => 'marked as handled', 'new' => 'marked as new', 'delete' => 'deleted');
            $result = array('success', 'Contact message #' . $id . ' was ' . $words[$action] . '.');
        } else {
            $result = array('error', 'Contact message #' . $id . ' was already changed or deleted. Nothing was done.');
        }

        mysqli_commit($conn);
    } catch (Throwable $error) {
        mysqli_rollback($conn);
        error_log('DiSSENT: contact message action failed: ' . get_class($error));
        $result = array('error', 'This could not be saved. Please try again.');
    }
}

$_SESSION['contact_admin_notice'] = $result;
header('Location: admin.php#contactMessages', true, 303);
exit();
