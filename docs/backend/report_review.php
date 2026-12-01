<?php
/*
 * Report review by partner admins (review.php). Moved here from admin.php on 01/12/2026.
 *
 * Who may decide: can_review_report() in content.php — a partner admin, for reports of
 * their own organisation and the shared queue (reports.organisation_id IS NULL).
 * Every decision is saved with its audit entry (admin_actions: who, when, decision,
 * reason, organisation) in one transaction. After an approval is saved, the report's
 * fingerprint is sent to the blockchain service (same behaviour as before).
 */
require_once __DIR__ . '/blockchain_client.php';

const REPORT_REASON_MAX = 2000;

// SQL condition (for reports alias r) limiting rows to this reviewer's queue.
function report_review_scope_sql()
{
    return '(r.organisation_id IS NULL OR r.organisation_id = ?)';
}

function report_review_query($sql, $types = '', array $values = array())
{
    global $conn;

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        throw new RuntimeException('Could not prepare database operation.');
    }
    if ($types !== '' && !mysqli_stmt_bind_param($stmt, $types, ...$values)) {
        mysqli_stmt_close($stmt);
        throw new RuntimeException('Could not bind database values.');
    }
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        throw new RuntimeException('Database operation failed.');
    }
    return $stmt;
}

/*
 * Approve or reject one report.
 *   $decision  'Approved' or 'Rejected'
 *   $reason    required when rejecting (the journalist sees it); optional when approving
 * Returns array('errors' => [...], 'notice' => '').
 */
function report_review_decide(array $account, $report_id, $decision, $reason)
{
    global $conn;

    $errors = array();
    $reason = trim((string) $reason);
    $report_id = (int) $report_id;

    if ($report_id <= 0) {
        $errors[] = 'Please select a valid report.';
    }
    if (!in_array($decision, array('Approved', 'Rejected'), true)) {
        $errors[] = 'Please choose Approve or Reject.';
    }
    if ($decision === 'Rejected' && $reason === '') {
        $errors[] = 'Please explain why the report is being rejected. The journalist will see this reason.';
    }
    if (preg_match('//u', $reason) !== 1 || mb_strlen($reason, 'UTF-8') > REPORT_REASON_MAX) {
        $errors[] = 'Please keep the reason within 2,000 characters.';
    }
    if (!in_array($account['role'] ?? '', REVIEWER_ROLES, true)) {
        $errors[] = 'Only partner administrators can review reports.';
    }
    if ($errors) {
        return array('errors' => $errors, 'notice' => '');
    }

    $transaction_started = false;
    $report = null;
    $was_legacy = false;

    try {
        if (!mysqli_begin_transaction($conn)) {
            throw new RuntimeException('Could not start review transaction.');
        }
        $transaction_started = true;

        $stmt = report_review_query(
            'SELECT id, user_id, title, description, status, blockchain_status, organisation_id
             FROM reports WHERE id = ? FOR UPDATE',
            'i',
            array($report_id)
        );
        $report = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        // Same answer for "does not exist" and "not in your queue".
        if (!$report || !can_review_report($account, $report['organisation_id'])) {
            $errors[] = 'This report is not in your review list.';
        } elseif ((int) $report['user_id'] === (int) $account['id']) {
            $errors[] = 'You cannot review your own report. Another partner admin has to decide it.';
        } elseif (!in_array($report['status'], array('Pending', 'Verified'), true)) {
            $errors[] = 'This report already has a current review decision. Refresh the page to see its status.';
        }

        if ($errors) {
            mysqli_rollback($conn);
            return array('errors' => $errors, 'notice' => '');
        }

        $old_status = $report['status'];
        $was_legacy = $old_status === 'Verified';

        // Older "Verified" reports keep their technical blockchain status.
        if ($was_legacy) {
            $ledger_status = trim((string) ($report['blockchain_status'] ?? '')) ?: 'Unknown';
        } else {
            $ledger_status = $decision === 'Approved' ? 'Pending' : 'Not requested';
        }

        $saved_reason = $decision === 'Rejected' ? $reason : null;
        $stmt = report_review_query(
            'UPDATE reports SET status = ?, rejection_reason = ?, blockchain_status = ? WHERE id = ? AND status = ?',
            'sssis',
            array($decision, $saved_reason, $ledger_status, $report_id, $old_status)
        );
        $changed = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
        if ($changed !== 1) {
            throw new RuntimeException('Report changed during review.');
        }

        // The decision and its audit entry are saved together.
        $audit_reason = $reason !== '' ? $reason : null;
        $organisation_id = $account['organisation_id'];
        $stmt = report_review_query(
            'INSERT INTO admin_actions (admin_id, report_id, action, reason, organisation_id) VALUES (?, ?, ?, ?, ?)',
            'iissi',
            array($account['id'], $report_id, $decision, $audit_reason, $organisation_id)
        );
        mysqli_stmt_close($stmt);

        if (!mysqli_commit($conn)) {
            throw new RuntimeException('Could not save review transaction.');
        }
        $transaction_started = false;
    } catch (Throwable $exception) {
        if ($transaction_started) {
            try {
                mysqli_rollback($conn);
            } catch (Throwable $rollback_exception) {
                error_log('DiSSENT: report review rollback failed.');
            }
        }
        error_log('DiSSENT: report review failed for report ' . $report_id);
        return array('errors' => array('The review could not be completed. Check the report status before trying again.'), 'notice' => '');
    }

    $notice = 'Report #' . $report_id . ' ' . ($decision === 'Approved' ? 'approved and published.' : 'rejected.');

    if ($was_legacy) {
        $notice .= ' Its previous verification records were preserved.';
        if ($decision === 'Approved') {
            $notice .= ' No new blockchain recording request was sent.';
        }
    } elseif ($decision === 'Approved') {
        /*
         * Remote recording happens after the decision is saved. A timeout does not prove
         * that recording failed, so the status is "Unconfirmed", not "Failed". The super
         * admin can try again with "Record on blockchain now" on the Admin page.
         */
        $ledger_status = 'Unconfirmed';
        try {
            $block_hash = bc_add_verification_block($report_id, $report['title'], $report['description']);
            if (is_string($block_hash) && trim($block_hash) !== '') {
                $ledger_status = 'Reported recorded';
                try {
                    cache_verification_block($report_id, trim($block_hash));
                    $notice .= ' It was recorded on the blockchain.';
                } catch (Throwable $exception) {
                    error_log('DiSSENT: verification cache failed for report ' . $report_id);
                    $notice .= ' A blockchain hash was returned, but its local copy could not be saved.';
                }
            } else {
                $notice .= ' Blockchain recording was not confirmed; the report stays published and waits to be recorded.';
            }
        } catch (Throwable $exception) {
            error_log('DiSSENT: blockchain request failed for report ' . $report_id);
            $notice .= ' Blockchain recording was not confirmed; the report stays published and waits to be recorded.';
        }

        try {
            $stmt = report_review_query(
                "UPDATE reports SET blockchain_status = ? WHERE id = ? AND status = 'Approved' AND blockchain_status = 'Pending'",
                'si',
                array($ledger_status, $report_id)
            );
            mysqli_stmt_close($stmt);
        } catch (Throwable $exception) {
            error_log('DiSSENT: recording status update failed for report ' . $report_id);
        }
    }

    return array('errors' => array(), 'notice' => $notice);
}
