<?php
/*
 * Deleting, withdrawing and duplicate reports (addition A, 10/12/2026;
 * migration 2026-12-10_report_withdrawal.sql).
 *
 *  - The author deletes their own Pending or Rejected report (with its PDF file and its
 *    automatic check). Logged in admin_actions ("Report deleted by author").
 *  - An Approved report cannot be deleted. The author asks for its removal with a reason; a
 *    partner admin of the report's organisation, or the super admin for the shared queue,
 *    withdraws it (status 'Withdrawn': gone from Publications, the Media Centre and search;
 *    the article address says "This report was withdrawn"; the blockchain record stays) or
 *    keeps it published with a reason. Logged and emailed.
 *  - Before a new report is saved: a warning when the same author sent a report with the same
 *    title, or almost the same text, in the last 24 hours.
 */
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/admin_tools.php';

const REPORT_REMOVAL_REASON_MAX = 500;
const REPORT_DUPLICATE_HOURS = 24;
const REPORT_DUPLICATE_SIMILARITY = 90;   // percent of the same text

function report_manage_rows($sql, $types = '', array $values = array())
{
    global $conn;
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt || ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) || !mysqli_stmt_execute($stmt)) {
        throw new RuntimeException('Report database operation failed.');
    }
    $result = mysqli_stmt_get_result($stmt);
    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : array();
    $affected = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    return $result ? $rows : $affected;
}

/*
 * The author deletes their own Pending or Rejected report. Returns array(ok, message).
 * Files are removed only after the database change is saved.
 */
function report_delete_own($user_id, $report_id)
{
    global $conn;

    $user_id = (int) $user_id;
    $report_id = (int) $report_id;
    $files = array();
    $started = false;
    try {
        mysqli_begin_transaction($conn);
        $started = true;
        $rows = report_manage_rows('SELECT id, status, organisation_id FROM reports WHERE id = ? AND user_id = ? FOR UPDATE', 'ii', array($report_id, $user_id));
        if (!$rows || !in_array($rows[0]['status'], array('Pending', 'Rejected'), true)) {
            mysqli_rollback($conn);
            return array(false, 'Only your own reports that are waiting for review or were rejected can be deleted.');
        }
        foreach (report_manage_rows('SELECT stored_name FROM report_documents WHERE report_id = ?', 'i', array($report_id)) as $doc) {
            if (preg_match('/\A[a-f0-9]{48}\.pdf\z/', (string) $doc['stored_name'])) {
                $files[] = dirname(__DIR__, 2) . '/private/report-documents/' . $doc['stored_name'];
            }
        }
        report_manage_rows('DELETE FROM report_documents WHERE report_id = ?', 'i', array($report_id));
        report_manage_rows('DELETE FROM report_ai_checks WHERE report_id = ?', 'i', array($report_id));
        report_manage_rows('DELETE FROM verification_chain WHERE report_id = ?', 'i', array($report_id));
        report_manage_rows('DELETE FROM reports WHERE id = ? AND user_id = ?', 'ii', array($report_id, $user_id));
        // The title is not logged: it may be sensitive and the author wanted it gone.
        admin_audit($user_id, 'Report deleted by author', array(
            'target_type' => 'report', 'target_id' => $report_id, 'details' => 'was ' . $rows[0]['status'],
            'organisation_id' => $rows[0]['organisation_id'],
        ));
        mysqli_commit($conn);
        $started = false;
    } catch (Throwable $error) {
        if ($started) {
            try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
        }
        error_log('DiSSENT: report delete failed for report ' . $report_id . ': ' . get_class($error));
        return array(false, 'The report could not be deleted. Please try again.');
    }
    foreach ($files as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
    return array(true, 'Report #' . $report_id . ' was deleted, with its document.');
}

// The author asks for the removal of their own approved report. Returns array(ok, message).
function report_request_removal($user_id, $report_id, $reason)
{
    $user_id = (int) $user_id;
    $report_id = (int) $report_id;
    $reason = trim((string) $reason);
    if ($reason === '' || preg_match('//u', $reason) !== 1 || mb_strlen($reason, 'UTF-8') > REPORT_REMOVAL_REASON_MAX) {
        return array(false, 'Please give a short reason (up to 500 characters), for example "Duplicate".');
    }
    $rows = report_manage_rows('SELECT status, organisation_id FROM reports WHERE id = ? AND user_id = ?', 'ii', array($report_id, $user_id));
    if (!$rows || $rows[0]['status'] !== 'Approved') {
        return array(false, 'Removal can only be requested for your own published reports.');
    }
    if (report_manage_rows("SELECT id FROM report_removal_requests WHERE report_id = ? AND status = 'pending'", 'i', array($report_id))) {
        return array(false, 'You already asked for this report to be removed. A reviewer will decide.');
    }
    report_manage_rows('INSERT INTO report_removal_requests (report_id, user_id, reason) VALUES (?, ?, ?)', 'iis', array($report_id, $user_id, $reason));
    admin_audit($user_id, 'Removal requested', array('report_id' => $report_id, 'reason' => $reason, 'organisation_id' => $rows[0]['organisation_id']));
    return array(true, 'Your removal request for report #' . $report_id . ' was sent. A reviewer will decide, and you will get an email.');
}

// SQL limiting removal requests to what this account decides (alias r = reports).
function report_removal_scope(array $account)
{
    if (in_array($account['role'] ?? '', ADMIN_PAGE_ROLES, true)) {
        return array('r.organisation_id IS NULL', '', array());
    }
    if (($account['role'] ?? '') === 'partner_admin' && !empty($account['organisation_id'])) {
        return array('r.organisation_id = ?', 'i', array((int) $account['organisation_id']));
    }
    return null;
}

// Waiting removal requests for this reviewer, oldest first.
function report_removal_requests(array $account)
{
    $scope = report_removal_scope($account);
    if ($scope === null) {
        return array();
    }
    return report_manage_rows(
        "SELECT q.id, q.report_id, q.reason, q.created_at, r.title, r.approved_at, u.fullname AS author
         FROM report_removal_requests q JOIN reports r ON r.id = q.report_id LEFT JOIN users u ON u.id = q.user_id
         WHERE q.status = 'pending' AND r.status = 'Approved' AND " . $scope[0] . "
         ORDER BY q.created_at ASC, q.id ASC",
        $scope[1],
        $scope[2]
    );
}

/*
 * Withdraw ('withdraw') or keep ('keep', reason required) a report after a removal request.
 * Returns array(ok, message).
 */
function report_removal_decide(array $account, $request_id, $decision, $reason)
{
    global $conn;

    $reason = trim((string) $reason);
    if (!in_array($decision, array('withdraw', 'keep'), true)) {
        return array(false, 'Please choose Withdraw or Keep published.');
    }
    if ($decision === 'keep' && $reason === '') {
        return array(false, 'Please say why the report stays published. The author will see it.');
    }
    if (preg_match('//u', $reason) !== 1 || mb_strlen($reason, 'UTF-8') > 2000) {
        return array(false, 'Please keep the reason within 2,000 characters.');
    }
    $scope = report_removal_scope($account);
    if ($scope === null) {
        return array(false, 'You cannot decide removal requests.');
    }

    $started = false;
    try {
        mysqli_begin_transaction($conn);
        $started = true;
        $rows = report_manage_rows(
            "SELECT q.id, q.report_id, q.user_id, r.title, r.organisation_id, u.email
             FROM report_removal_requests q JOIN reports r ON r.id = q.report_id LEFT JOIN users u ON u.id = q.user_id
             WHERE q.id = ? AND q.status = 'pending' AND r.status = 'Approved' AND " . $scope[0] . ' FOR UPDATE',
            'i' . $scope[1],
            array_merge(array((int) $request_id), $scope[2])
        );
        if (!$rows) {
            mysqli_rollback($conn);
            return array(false, 'This removal request was already decided or is not in your list. Refresh the page.');
        }
        $req = $rows[0];
        if ($decision === 'withdraw') {
            report_manage_rows("UPDATE reports SET status = 'Withdrawn', withdrawn_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'Approved'", 'i', array((int) $req['report_id']));
        }
        report_manage_rows(
            'UPDATE report_removal_requests SET status = ?, decision_reason = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP WHERE id = ?',
            'ssii',
            array($decision === 'withdraw' ? 'withdrawn' : 'kept', $reason !== '' ? $reason : null, (int) $account['id'], (int) $req['id'])
        );
        admin_audit($account['id'], $decision === 'withdraw' ? 'Report withdrawn' : 'Removal declined', array(
            'report_id' => (int) $req['report_id'], 'reason' => $reason, 'organisation_id' => $account['organisation_id'] ?? null,
        ));
        mysqli_commit($conn);
        $started = false;
    } catch (Throwable $error) {
        if ($started) {
            try { mysqli_rollback($conn); } catch (Throwable $ignored) {}
        }
        error_log('DiSSENT: removal decision failed: ' . get_class($error));
        return array(false, 'The decision could not be saved. Please try again.');
    }

    $sent = !empty($req['email']) && send_report_removal_email((string) $req['email'], (string) $req['title'], $decision === 'withdraw', $reason);
    return array(true, ($decision === 'withdraw'
            ? 'Report #' . (int) $req['report_id'] . ' was withdrawn. It no longer appears in Publications or the Media Centre; its blockchain record stays.'
            : 'Report #' . (int) $req['report_id'] . ' stays published.')
        . ($sent ? ' The author was emailed.' : ''));
}

// Text for comparing reports: lower case, single spaces, at most 3,000 characters.
function report_duplicate_text($text)
{
    return mb_substr(trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $text, 'UTF-8'))), 0, 3000, 'UTF-8');
}

/*
 * A report by the same author from the last 24 hours with the same title, or with almost the
 * same text (at least REPORT_DUPLICATE_SIMILARITY percent). Returns array(id, title) or null.
 */
function report_find_duplicate($user_id, $title, $description)
{
    $title = report_duplicate_text($title);
    $text = report_duplicate_text($description);
    $rows = report_manage_rows(
        'SELECT id, title, description FROM reports WHERE user_id = ? AND created_at >= NOW() - INTERVAL ' . REPORT_DUPLICATE_HOURS . ' HOUR ORDER BY id DESC LIMIT 20',
        'i',
        array((int) $user_id)
    );
    foreach ($rows as $row) {
        if ($title !== '' && report_duplicate_text($row['title']) === $title) {
            return array('id' => (int) $row['id'], 'title' => $row['title']);
        }
        $other = report_duplicate_text($row['description']);
        if ($text !== '' && $other !== '') {
            similar_text($text, $other, $percent);
            if ($percent >= REPORT_DUPLICATE_SIMILARITY) {
                return array('id' => (int) $row['id'], 'title' => $row['title']);
            }
        }
    }
    return null;
}
