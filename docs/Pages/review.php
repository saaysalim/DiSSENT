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
require_once __DIR__ . '/../backend/invites.php';
require_once __DIR__ . '/../backend/report_check.php';

$account = require_role(REVIEWER_ROLES);
$organisation_id = (int) $account['organisation_id'];
$organisation_name = (string) ($account['organisation_name'] ?? '');

$errors = array();
$reason_input = '';
$submitted_id = 0;

$notice = $_SESSION['review_notice'] ?? '';
$notice = is_string($notice) ? $notice : '';
unset($_SESSION['review_notice']);

// Invites: "Invite a journalist" and "Withdraw" (step 4). Result shown in that section.
$invite_result = $_SESSION['invite_notice'] ?? null;
unset($_SESSION['invite_notice']);
$invite_email = '';
$invite_action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($invite_action, array('invite', 'withdraw_invite'), true)) {
    verify_csrf();
    try {
        if ($invite_action === 'invite') {
            $invite_email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
            $invite_result = invite_create($account, $invite_email);
            $audit_action = 'Invite sent';
        } else {
            $invite_result = invite_withdraw($account, (int) ($_POST['invite_id'] ?? 0));
            $audit_action = 'Invite withdrawn';
        }
        if ($invite_result[0] && isset($invite_result[2])) {
            admin_audit($account['id'], $audit_action, $invite_result[2]);
        }
    } catch (Throwable $error) {
        error_log('DiSSENT: invite action failed: ' . get_class($error));
        $invite_result = array(false, 'This could not be saved. Please try again.');
    }
    if ($invite_result[0]) {
        $_SESSION['invite_notice'] = array(true, $invite_result[1]);
        header('Location: review.php#journalists', true, 303);
        exit();
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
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

$journalists = array();
$invites = array();
try {
    $journalists = organisation_journalists($organisation_id);
    $invites = invite_list($organisation_id, 30);
} catch (Throwable $exception) {
    error_log('DiSSENT: journalists or invites could not be loaded.');
}

$reports = array();
$checks = array();
$decisions = array();
$load_failed = false;
$stats = array('pending' => 0, 'flagged' => 0, 'approved' => 0, 'rejected' => 0);

try {
    // Waiting reports first (oldest first, so nothing waits too long), then decided ones.
    $stmt = report_review_query(
        "SELECT r.id, r.user_id, r.title, r.category, r.description, r.location, r.evidence, r.status,
                r.rejection_reason, r.created_at, r.organisation_id, u.fullname,
                (c.id IS NULL OR c.decision = 'REVIEW' OR c.status <> 'ok') AS flagged
         FROM reports r
         LEFT JOIN users u ON u.id = r.user_id
         LEFT JOIN report_ai_checks c ON c.report_id = r.id
         WHERE " . report_review_scope_sql() . "
         ORDER BY (r.status IN ('Pending', 'Verified')) DESC,
                  (r.status IN ('Pending', 'Verified') AND (c.id IS NULL OR c.decision = 'REVIEW' OR c.status <> 'ok')) DESC,
                  CASE WHEN r.status IN ('Pending', 'Verified') THEN r.created_at END ASC,
                  r.created_at DESC, r.id DESC",
        'i',
        array($organisation_id)
    );
    $reports = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    $checks = report_checks(array_column($reports, 'id'));

    foreach ($reports as $row) {
        if (in_array($row['status'], array('Pending', 'Verified'), true)) {
            $stats['pending']++;
            $stats['flagged'] += (int) $row['flagged'];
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
    <link rel="stylesheet" href="../assets/css/admin.css?v=13">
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

    <nav class="review-sections" aria-label="Review sections">
        <ul>
            <li><a href="#submittedReports">Reports</a></li>
            <li><a href="#reviewDecisions">Recent decisions</a></li>
            <li><a href="#journalists">Journalists and invites</a></li>
        </ul>
    </nav>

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
            <div class="review-stat"><strong><?php echo $stats['flagged']; ?></strong> Need extra review</div>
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
            <?php $check = $checks[$id] ?? null; $flagged = $reviewable && (int) $r['flagged'] === 1; ?>
            <article class="review-card<?php echo $flagged ? ' review-card--flagged' : ''; ?>" id="report-<?php echo $id; ?>">
                <?php if ($flagged): ?>
                    <p class="flag-badge" role="note">&#9888; Needs extra review</p>
                <?php endif; ?>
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

                    <?php if ($reviewable): ?>
                        <!-- Automatic check: a suggestion only; the partner admin decides. -->
                        <section class="ai-suggestion<?php echo $check && $check['status'] === 'ok' ? '' : ' ai-suggestion--failed'; ?>" aria-labelledby="reportCheck<?php echo $id; ?>">
                            <h4 id="reportCheck<?php echo $id; ?>">Automatic check &ndash; you decide</h4>
                            <?php if (!$check): ?>
                                <p class="ai-suggestion__summary">This report has not been checked (it was submitted before the check existed, or the result could not be saved). Read it with extra care.</p>
                            <?php else: ?>
                                <p class="ai-suggestion__summary">
                                    Suggestion: <strong><?php echo $check['status'] !== 'ok' ? 'Review (the check did not work)' : ($check['decision'] === 'REVIEW' ? 'Review' : 'No concerns found'); ?></strong>
                                    &middot; model: <?php echo e($check['model_name']); ?>
                                    &middot; checked <?php echo e(admin_time($check['created_at'])); ?>
                                </p>
                                <?php if ($check['reasons']): ?>
                                    <ul class="ai-suggestion__reasons">
                                        <?php foreach ($check['reasons'] as $check_reason): ?>
                                            <li><?php echo e(is_string($check_reason) ? $check_reason : ''); ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php if ($check['citations']): ?>
                                    <p class="ai-suggestion__label">Cited passages</p>
                                    <ul class="ai-citations">
                                        <?php foreach ($check['citations'] as $citation): ?>
                                            <li>
                                                <strong><?php echo e($citation['passage_id'] ?? ''); ?></strong>
                                                (<?php echo e($citation['country'] ?? ''); ?>, <?php echo e($citation['source'] ?? ''); ?>)
                                                <q><?php echo e($citation['quote'] ?? ''); ?></q>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php if ($check['steps']): ?>
                                    <details class="ai-steps">
                                        <summary>How the check reached this (<?php echo count($check['steps']); ?> steps)</summary>
                                        <ol>
                                            <?php foreach ($check['steps'] as $step): ?>
                                                <li>
                                                    <span><strong>Thought:</strong> <?php echo e($step['thought'] ?? ''); ?></span>
                                                    <span><strong>Action:</strong> <code><?php echo e($step['action'] ?? ''); ?></code></span>
                                                    <span><strong>Observation:</strong> <?php echo e($step['observation'] ?? ''); ?></span>
                                                </li>
                                            <?php endforeach; ?>
                                        </ol>
                                    </details>
                                <?php endif; ?>
                            <?php endif; ?>
                            <p class="ai-suggestion__note">The check reads the title, description, location and evidence link, not the PDF. It never approves or rejects: your decision below is final. The journalist only sees &ldquo;Needs extra review&rdquo;, not these reasons.</p>
                        </section>
                    <?php endif; ?>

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

    <section class="review-journalists" id="journalists" aria-labelledby="journalistsHeading">
        <h2 id="journalistsHeading">Journalists and invites</h2>
        <p class="review-muted">
            Invite a journalist to join <?php echo e($organisation_name !== '' ? $organisation_name : 'your organisation'); ?>.
            They get an email with a link that works once and for <?php echo (int) INVITE_DAYS; ?> days. Their reports then come to
            <?php echo e($organisation_name !== '' ? $organisation_name : 'your organisation'); ?>&rsquo;s review list.
        </p>

        <?php if (is_array($invite_result) && count($invite_result) >= 2): ?>
            <div class="notice notice--<?php echo $invite_result[0] ? 'success' : 'error'; ?>" role="<?php echo $invite_result[0] ? 'status' : 'alert'; ?>"><?php echo e($invite_result[1]); ?></div>
        <?php endif; ?>

        <form method="POST" action="review.php#journalists" class="review-form review-card" aria-labelledby="inviteFormHeading">
            <h3 id="inviteFormHeading">Invite a journalist</h3>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="invite">
            <label for="inviteEmail">Their email address</label>
            <input type="email" id="inviteEmail" name="email" required maxlength="255" autocomplete="off" placeholder="name@example.com" value="<?php echo e($invite_email); ?>">
            <div class="review-buttons">
                <button type="submit" class="review-button review-approve">Send invite</button>
            </div>
        </form>

        <h3>Journalists of <?php echo e($organisation_name !== '' ? $organisation_name : 'your organisation'); ?> (<?php echo count($journalists); ?>)</h3>
        <?php if (!$journalists): ?>
            <p class="review-muted">No journalists have joined yet.</p>
        <?php else: ?>
            <ul class="review-activity">
                <?php foreach ($journalists as $j): ?>
                    <li><strong><?php echo e($j['fullname']); ?></strong> &middot; <?php echo e($j['email']); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <h3>Invites</h3>
        <?php if (!$invites): ?>
            <p class="review-muted">No invites yet.</p>
        <?php else: ?>
            <ul class="review-activity invite-list">
                <?php
                $invite_states = array('pending' => 'Waiting', 'joined' => 'Joined', 'withdrawn' => 'Withdrawn', 'expired' => 'Expired');
                foreach ($invites as $inv): ?>
                    <li>
                        <span>
                            <strong><?php echo e($inv['email']); ?></strong>
                            &middot; <span class="invite-state invite-state--<?php echo e($inv['state']); ?>"><?php echo e($invite_states[$inv['state']] ?? $inv['state']); ?></span>
                            &middot; sent <?php echo e(admin_time($inv['created_at'])); ?><?php echo $inv['invited_by_name'] ? ' by ' . e($inv['invited_by_name']) : ''; ?>
                            <?php if ($inv['state'] === 'pending'): ?>&middot; works until <?php echo e(admin_time($inv['expires_at'])); ?><?php endif; ?>
                            <?php if ($inv['state'] === 'joined'): ?>&middot; joined <?php echo e(admin_time($inv['used_at'])); ?><?php endif; ?>
                        </span>
                        <?php if ($inv['state'] === 'pending'): ?>
                            <form method="POST" action="review.php#journalists" class="invite-withdraw">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="withdraw_invite">
                                <input type="hidden" name="invite_id" value="<?php echo (int) $inv['id']; ?>">
                                <button type="submit" class="invite-withdraw__button">Withdraw</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
