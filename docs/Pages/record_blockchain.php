<?php
/*
 * "Record on blockchain now" (Admin page): tries again to record a published
 * report that has no blockchain record yet, for example because the
 * verification service was offline when it was approved.
 * Admins only, POST with CSRF. Every attempt is logged in admin_actions.
 * The report is only shown as recorded when the service returns a block hash.
 */
session_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/blockchain_client.php';

require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: admin.php#unrecordedReports', true, 303);
    exit();
}

verify_csrf();

$admin_id = (int) $_SESSION['user_id'];
$report_id = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
$notice = '';
$lock = '';

try {
    if (!$report_id) {
        throw new InvalidArgumentException('no report');
    }

    // One attempt per report at a time (for example after a double click).
    $lock = 'dissent_blockchain_' . (int) $report_id;
    $stmt = mysqli_prepare($conn, 'SELECT GET_LOCK(?, 0)');
    mysqli_stmt_bind_param($stmt, 's', $lock);
    mysqli_stmt_execute($stmt);
    $locked = (int) (mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 0) === 1;
    mysqli_stmt_close($stmt);

    if (!$locked) {
        $lock = '';
        $notice = 'Report #' . (int) $report_id . ' is already being recorded. Please wait a moment and reload the page.';
    } else {
        // Only published reports without a blockchain record.
        $stmt = mysqli_prepare(
            $conn,
            "SELECT r.id, r.title, r.description
             FROM reports r
             WHERE r.id = ? AND r.status = 'Approved'
               AND NOT EXISTS (
                   SELECT 1 FROM verification_chain vc
                   WHERE vc.report_id = r.id AND vc.block_hash IS NOT NULL AND vc.block_hash <> ''
               )
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, 'i', $report_id);
        mysqli_stmt_execute($stmt);
        $report = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$report) {
            $notice = 'Report #' . (int) $report_id . ' is not waiting to be recorded (it is not published, or it already has a blockchain record).';
        } else {
            $block_hash = null;

            try {
                $block_hash = bc_add_verification_block((int) $report['id'], $report['title'], $report['description']);
            } catch (Throwable $error) {
                error_log('DiSSENT: blockchain retry failed for report ' . (int) $report['id']);
            }

            $recorded = is_string($block_hash) && trim($block_hash) !== '';
            $action = $recorded ? 'Recorded on blockchain' : 'Blockchain recording failed';

            mysqli_begin_transaction($conn);
            try {
                if ($recorded) {
                    cache_verification_block((int) $report['id'], trim($block_hash));
                }

                $status = $recorded ? 'Reported recorded' : 'Unconfirmed';
                $write = static function ($sql, $types, array $values) use ($conn) {
                    $stmt = mysqli_prepare($conn, $sql);
                    if (!$stmt || !mysqli_stmt_bind_param($stmt, $types, ...$values) || !mysqli_stmt_execute($stmt)) {
                        throw new RuntimeException('Database write failed.');
                    }
                    mysqli_stmt_close($stmt);
                };
                $write('UPDATE reports SET blockchain_status = ? WHERE id = ?', 'si', array($status, $report_id));
                $write('INSERT INTO admin_actions (admin_id, report_id, action) VALUES (?, ?, ?)', 'iis', array($admin_id, $report_id, $action));

                if (!mysqli_commit($conn)) {
                    throw new RuntimeException('Commit failed.');
                }
            } catch (Throwable $error) {
                mysqli_rollback($conn);
                throw $error;
            }

            $notice = $recorded
                ? 'Report #' . (int) $report_id . ' was recorded on the blockchain. The block hash was saved.'
                : 'Report #' . (int) $report_id . ' could not be recorded: the blockchain service did not confirm it '
                    . '(it may be offline). The report stays published. Please try again later.';
        }
    }
} catch (InvalidArgumentException $error) {
    $notice = 'Please choose a report to record.';
} catch (Throwable $error) {
    error_log('DiSSENT: blockchain retry error: ' . get_class($error));
    $notice = 'The attempt could not be saved. Please try again.';
} finally {
    if ($lock !== '') {
        $stmt = mysqli_prepare($conn, 'SELECT RELEASE_LOCK(?)');
        mysqli_stmt_bind_param($stmt, 's', $lock);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

$_SESSION['blockchain_retry_notice'] = $notice;
header('Location: admin.php#unrecordedReports', true, 303);
exit();
