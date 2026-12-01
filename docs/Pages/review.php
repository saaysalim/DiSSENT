<?php
/*
 * Report review for partner admins (01/12/2026).
 * Shows the reports of the admin's own organisation and the shared queue (reports from
 * members who are not in an organisation). A person decides every report; the decision
 * and its reason are logged in admin_actions (backend/report_review.php).
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/report_review.php';
require_once __DIR__ . '/../backend/admin_tools.php';

$account = require_role(REVIEWER_ROLES);
$organisation_id = (int) $account['organisation_id'];
$organisation_name = (string) ($account['organisation_name'] ?? '');

$errors = array();
$reason_input = '';
$submitted_id = 0;

$notice = $_SESSION['review_notice'] ?? '';
$notice = is_string($notice) ? $notice : '';
unset($_SESSION['review_notice']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();

    $report_id = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    $decision = is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '';
    $reason_input = is_string($_POST['rejection_reason'] ?? null) ? trim($_POST['rejection_reason']) : '';
    $submitted_id = $report_id ? (int) $report_id : 0;

    $result = report_review_decide($account, (int) $report_id, $decision, $reason_input);
    $errors = $result['errors'];

    if (!$errors) {
        $_SESSION['review_notice'] = $result['notice'];
        header('Location: review.php', true, 303);
        exit();
    }
}

$reports = array();
$decisions = array();
$load_failed = false;
$stats = array('pending' => 0, 'approved' => 0, 'rejected' => 0);

try {
    // Waiting reports first (oldest first, so nothing waits too long), then decided ones.
    $stmt = report_review_query(
        "SELECT r.id, r.user_id, r.title, r.category, r.description, r.location, r.evidence, r.status,
                r.rejection_reason, r.created_at, r.organisation_id, u.fullname
         FROM reports r
         LEFT JOIN users u ON u.id = r.user_id
         WHERE " . report_review_scope_sql() . "
         ORDER BY (r.status IN ('Pending', 'Verified')) DESC,
                  CASE WHEN r.status IN ('Pending', 'Verified') THEN r.created_at END ASC,
                  r.created_at DESC, r.id DESC",
        'i',
        array($organisation_id)
    );
    $reports = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);

    foreach ($reports as $row) {
        if (in_array($row['status'], array('Pending', 'Verified'), true)) {
            $stats['pending']++;
        } elseif ($row['status'] === 'Approved') {
            $stats['approved']++;
        } elseif ($row['status'] === 'Rejected') {
            $stats['rejected']++;
        }
    }

    // Recent decisions on reports in this queue (who, when, decision, reason).
    $stmt = report_review_query(
        "SELECT aa.action, aa.reason, aa.action_at, r.id AS report_id, r.title, u.fullname AS reviewer, o.name AS reviewer_organisation
         FROM admin_actions aa
         JOIN reports r ON r.id = aa.report_id
         LEFT JOIN users u ON u.id = aa.admin_id
         LEFT JOIN organisations o ON o.id = aa.organisation_id
         WHERE aa.action IN ('Approved', 'Rejected') AND " . report_review_scope_sql() . "
         ORDER BY aa.action_at DESC, aa.id DESC
         LIMIT 10",
        'i',
        array($organisation_id)
    );
    $decisions = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
} catch (Throwable $exception) {
    $load_failed = true;
    error_log('DiSSENT: review list could not be loaded.');
}

$status_labels = array(
    'Pending' => 'Pending review',
    'Approved' => 'Published',
    'Rejected' => 'Rejected',
    'Verified' => 'Older report: publication decision needed',
);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Report Review - DiSSENT</title>
    <meta name="description" content="Partner administrators review reports before they are published on DiSSENT.">

    <link rel="stylesheet" href="../assets/css/base.css?v=5">
    <link rel="stylesheet" href="../assets/css/admin.css?v=11">
</head>

<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero page-hero--compact" aria-labelledby="reviewHeading">
    <h1 id="reviewHeading">Report Review<?php echo $organisation_name !== '' ? ' &ndash; ' . e($organisation_name) : ''; ?></h1>

    <p>
        Read each report and decide whether it is published. You see reports from
        <?php echo $organisation_name !== '' ? e($organisation_name) . '&rsquo;s' : 'your organisation&rsquo;s'; ?>
        journalists and the shared queue (members who are not in an organisation).
    </p>
</section>

<div class="review-page">

    <?php if ($notice !== ''): ?>
        <div class="notice notice--success" role="status"><?php echo e($notice); ?></div>
    <?php endif; ?>

    <?php if ($errors): ?>
        <div class="notice notice--error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?php echo e($error); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($load_failed): ?>
        <div class="notice notice--error" role="alert">Reports could not be loaded. Please try again.</div>
    <?php else: ?>

        <div class="review-stats">
            <div class="review-stat"><strong><?php echo $stats['pending']; ?></strong> Waiting for review</div>
            <div class="review-stat"><strong><?php echo $stats['approved']; ?></strong> Published</div>
            <div class="review-stat"><strong><?php echo $stats['rejected']; ?></strong> Rejected</div>
        </div>

        <h2 id="submittedReports">Reports</h2>

        <?php if (!$reports): ?>
            <div class="review-card"><p>There are no reports in your review list yet.</p></div>
        <?php endif; ?>

        <?php foreach ($reports as $r):
            $id = (int) $r['id'];
            $own = (int) $r['user_id'] === (int) $account['id'];
            $reviewable = in_array($r['status'], array('Pending', 'Verified'), true) && !$own;
            $evidence = trim((string) ($r['evidence'] ?? ''));
            $scheme = strtolower((string) parse_url($evidence, PHP_URL_SCHEME));
            $valid_link = filter_var($evidence, FILTER_VALIDATE_URL) !== false && in_array($scheme, array('http', 'https'), true);
            $queue = $r['organisation_id'] === null ? 'Shared queue' : ($organisation_name !== '' ? $organisation_name : 'Your organisation');
        ?>
            <article class="review-card" id="report-<?php echo $id; ?>">
                <h3><?php echo e($r['title']); ?></h3>

                <p>
                    <strong>Report ID:</strong> <?php echo $id; ?><br>
                    <strong>Status:</strong> <?php echo e($status_labels[$r['status']] ?? 'Unknown status'); ?><br>
                    <strong>Review list:</strong> <?php echo e($queue); ?><br>
                    <strong>Submitted by:</strong> <?php echo e($r['fullname'] ?? 'Unavailable account'); ?><br>
                    <strong>Submitted:</strong> <?php echo e(admin_time($r['created_at'])); ?>
                </p>

                <details <?php echo $submitted_id === $id || ($reviewable && $id === (int) ($reports[0]['id'] ?? 0)) ? 'open' : ''; ?>>
                    <summary><?php echo $reviewable ? 'Read report and decide' : 'Read report'; ?></summary>

                    <p>
                        <strong>Category:</strong> <?php echo e($r['category']); ?><br>
                        <strong>Location:</strong> <?php echo e($r['location'] ?: 'Not provided'); ?>
                    </p>

                    <h4>Report Description</h4>
                    <p class="review-description"><?php echo e($r['description']); ?></p>

                    <h4>Supporting Evidence</h4>
                    <p>
                        <?php if ($valid_link): ?>
                            <a href="<?php echo e($evidence); ?>" target="_blank" rel="noopener noreferrer">Open evidence link (new tab)</a>
                        <?php elseif ($evidence !== ''): ?>
                            <?php echo e($evidence); ?>
                        <?php else: ?>
                            No evidence link provided.
                        <?php endif; ?>
                    </p>

                    <?php if (!empty($r['rejection_reason'])): ?>
                        <h4>Rejection reason (shown to the journalist)</h4>
                        <p class="review-description"><?php echo e($r['rejection_reason']); ?></p>
                    <?php endif; ?>

                    <?php if ($reviewable): ?>
                        <p>
                            Approving publishes the report in the Media Centre and then records its
                            fingerprint on the blockchain. Rejecting needs a short reason, which the
                            journalist will see.
                        </p>

                        <form method="POST" action="review.php" class="review-form">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="report_id" value="<?php echo $id; ?>">

                            <label for="reason-<?php echo $id; ?>">Reason &ndash; required when rejecting (the journalist sees it)</label>
                            <textarea id="reason-<?php echo $id; ?>" name="rejection_reason" maxlength="2000" rows="3"><?php echo $submitted_id === $id ? e($reason_input) : ''; ?></textarea>

                            <div class="review-buttons">
                                <button type="submit" name="decision" value="Approved" class="review-button review-approve">Approve and publish</button>
                                <button type="submit" name="decision" value="Rejected" class="review-button review-reject">Reject report</button>
                                <a href="reports.php?review=<?php echo $id; ?>" class="review-button review-document">Open report and document</a>
                            </div>
                        </form>
                    <?php else: ?>
                        <?php if ($own && in_array($r['status'], array('Pending', 'Verified'), true)): ?>
                            <p>This is your own report, so another partner admin has to decide it.</p>
                        <?php endif; ?>
                        <div class="review-buttons">
                            <a href="reports.php?review=<?php echo $id; ?>" class="review-button review-document">Open report and document</a>
                            <?php if ($r['status'] === 'Approved'): ?>
                                <a href="verification.php?report_id=<?php echo $id; ?>" class="review-button review-document">View verification</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </details>
            </article>
        <?php endforeach; ?>

        <h2 id="reviewDecisions">Recent decisions</h2>
        <?php if (!$decisions): ?>
            <p>No decisions yet.</p>
        <?php else: ?>
            <ul class="review-activity">
                <?php foreach ($decisions as $d): ?>
                    <li>
                        <?php echo e($d['reviewer'] ?? 'Unavailable account'); ?><?php echo $d['reviewer_organisation'] ? ' (' . e($d['reviewer_organisation']) . ')' : ''; ?>
                        <?php echo $d['action'] === 'Approved' ? 'published' : 'rejected'; ?>
                        &ldquo;<?php echo e($d['title']); ?>&rdquo; on <?php echo e(admin_time($d['action_at'])); ?><?php echo $d['reason'] ? ': ' . e($d['reason']) : '.'; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

    <?php endif; ?>
</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
