<?php
/*
 * Report review for partner admins (01/12/2026).
 * Shows the reports of the admin's own organisation and the shared queue (reports from
 * members who are not in an organisation). A person decides every report; the decision
 * and its reason are logged in admin_actions (backend/report_review.php).
 * Phase 7 (10/12/2026): "Verification requests" from independent journalists
 * (backend/journalist_verification.php). The super admin sees only that section; partner
 * admins see it too when PARTNER_ADMINS_VERIFY_JOURNALISTS=1.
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
require_once __DIR__ . '/../backend/journalist_verification.php';
require_once __DIR__ . '/../backend/report_manage.php';   // removal requests (addition A)

$account = require_role(array_merge(REVIEWER_ROLES, ADMIN_PAGE_ROLES));
$is_partner = in_array($account['role'], REVIEWER_ROLES, true);   // reports and invites
$can_verify = jv_can_review($account);                             // verification requests
if (!$is_partner && !$can_verify) {
    http_response_code(403);
    require __DIR__ . '/../includes/no_permission.php';
    exit();
}
$organisation_id = (int) $account['organisation_id'];
$organisation_name = (string) ($account['organisation_name'] ?? '');

$errors = array();
$reason_input = '';
$submitted_id = 0;

$notice = $_SESSION['review_notice'] ?? '';
$notice = is_string($notice) ? $notice : '';
unset($_SESSION['review_notice']);

// Verification requests: result shown in that section.
$verify_notice = $_SESSION['verify_notice'] ?? '';
$verify_notice = is_string($verify_notice) ? $verify_notice : '';
unset($_SESSION['verify_notice']);
$verify_errors = array();
$verify_reason = '';
$verify_submitted = 0;

// Invites: "Invite a journalist" and "Withdraw" (step 4). Result shown in that section.
$invite_result = $_SESSION['invite_notice'] ?? null;
unset($_SESSION['invite_notice']);
$invite_email = '';
$invite_action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

// Addition A: removal requests for published reports (partner admins: their organisation;
// the super admin: the shared queue). Result shown in that section.
$removal_notice = $_SESSION['removal_notice'] ?? null;
unset($_SESSION['removal_notice']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $invite_action === 'removal_decide') {
    verify_csrf();
    $removal_decision = is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '';
    $removal_reason = is_string($_POST['removal_reason'] ?? null) ? $_POST['removal_reason'] : '';
    try {
        $removal_result = report_removal_decide($account, (int) ($_POST['request_id'] ?? 0), $removal_decision, $removal_reason);
    } catch (Throwable $error) {
        error_log('DiSSENT: removal decision failed: ' . get_class($error));
        $removal_result = array(false, 'The decision could not be saved. Please try again.');
    }
    $_SESSION['removal_notice'] = $removal_result;
    header('Location: review.php#removalRequests', true, 303);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $invite_action === 'verify_decide') {
    verify_csrf();
    if (!$can_verify) {
        http_response_code(403);
        require __DIR__ . '/../includes/no_permission.php';
        exit();
    }
    $verify_submitted = (int) ($_POST['application_id'] ?? 0);
    $verify_reason = is_string($_POST['verify_reason'] ?? null) ? trim($_POST['verify_reason']) : '';
    $decision = is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '';
    $verify_result = jv_decide($account, $verify_submitted, $decision, $verify_reason);
    $verify_errors = $verify_result['errors'];
    if (!$verify_errors) {
        $_SESSION['verify_notice'] = $verify_result['notice'];
        header('Location: review.php#verificationRequests', true, 303);
        exit();
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$is_partner) {
    // Only partner admins decide reports and send invites.
    http_response_code(403);
    require __DIR__ . '/../includes/no_permission.php';
    exit();
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($invite_action, array('invite', 'withdraw_invite'), true)) {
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
    // Addition A: "Reject: duplicate" fills in a standard reason (anything typed is kept after it).
    if ($decision === 'Rejected-duplicate') {
        $decision = 'Rejected';
        $reason_input = 'Duplicate: this report repeats a report you already sent.' . ($reason_input !== '' ? ' ' . $reason_input : '');
    }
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
$applications = array();
$jv_decisions = array();
$removal_requests = array();
try {
    $removal_requests = report_removal_requests($account);
} catch (Throwable $exception) {
    error_log('DiSSENT: removal requests could not be loaded.');
}
$verify_load_failed = false;

if ($can_verify) {
    try {
        jv_purge_old();   // application details are deleted 30 days after the decision
        $applications = jv_pending();
        $jv_decisions = jv_recent_decisions(10);
    } catch (Throwable $exception) {
        $verify_load_failed = true;
        error_log('DiSSENT: verification requests could not be loaded.');
    }
}

if ($is_partner) {
    try {
        $journalists = organisation_journalists($organisation_id);
        $invites = invite_list($organisation_id, 30);
    } catch (Throwable $exception) {
        error_log('DiSSENT: journalists or invites could not be loaded.');
    }
}

$reports = array();
$checks = array();
$decisions = array();
$load_failed = false;
$stats = array('pending' => 0, 'flagged' => 0, 'approved' => 0, 'rejected' => 0);

if ($is_partner) {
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
}

$status_labels = array(
    'Pending' => 'Pending review',
    'Approved' => 'Published',
    'Rejected' => 'Rejected',
    'Verified' => 'Older report: publication decision needed',
    'Withdrawn' => 'Withdrawn (removed from Publications after the author asked)',
);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?php echo $is_partner ? 'Report Review' : 'Verification requests'; ?> - DiSSENT</title>
    <meta name="description" content="Partner administrators review reports before they are published on DiSSENT.">

    <link rel="stylesheet" href="../assets/css/base.css?v=13">
    <link rel="stylesheet" href="../assets/css/admin.css?v=14">
</head>

<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero page-hero--compact" aria-labelledby="reviewHeading">
    <?php if ($is_partner): ?>
        <h1 id="reviewHeading">Report Review<?php echo $organisation_name !== '' ? ' &ndash; ' . e($organisation_name) : ''; ?></h1>

        <p>
            Read each report and decide whether it is published. You see reports from
            <?php echo $organisation_name !== '' ? e($organisation_name) . '&rsquo;s' : 'your organisation&rsquo;s'; ?>
            journalists and the shared queue (members who are not in an organisation).
        </p>
    <?php else: ?>
        <h1 id="reviewHeading">Verification requests</h1>
        <p>
            Independent journalists who are not with MiCT or ECHO ask to be verified. Check their published
            work and decide. Below, you also decide removal requests for published reports from the shared
            queue. Reports themselves are reviewed by partner admins, not here.
        </p>
    <?php endif; ?>
</section>

<div class="review-page">

    <?php if ($is_partner): ?>
    <nav class="review-sections" aria-label="Review sections">
        <ul>
            <li><a href="#submittedReports">Reports</a></li>
            <li><a href="#reviewDecisions">Recent decisions</a></li>
            <li><a href="#journalists">Journalists and invites</a></li>
            <li><a href="#removalRequests">Removal requests (<?php echo count($removal_requests); ?>)</a></li>
            <?php if ($can_verify): ?>
                <li><a href="#verificationRequests">Verification requests (<?php echo count($applications); ?>)</a></li>
            <?php endif; ?>
        </ul>
    </nav>
    <?php endif; ?>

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

    <?php if (!$is_partner): ?>
        <!-- Super admin: only the verification requests below. -->
    <?php elseif ($load_failed): ?>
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
                                <button type="submit" name="decision" value="Rejected-duplicate" class="review-button review-reject review-reject--quick">Reject: duplicate</button>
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
                                <a href="publications.php?id=<?php echo $id; ?>" class="review-button review-document">Read the published report</a>
                                <a href="verification.php?report_id=<?php echo $id; ?>" class="review-button review-document">Check the blockchain record</a>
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

    <!-- Addition A: authors ask for published reports to be removed. Partner admins see their
         organisation's, the super admin the shared queue's. -->
    <section class="review-removals" id="removalRequests" aria-labelledby="removalHeading">
        <h2 id="removalHeading">Removal requests</h2>
        <p class="review-muted">
            Authors cannot delete published reports; they ask for their removal. &ldquo;Withdraw&rdquo; takes the report off
            Publications, the Media Centre and search, and its page then says it was withdrawn; its blockchain record stays.
            &ldquo;Keep published&rdquo; needs a reason, which the author sees. Both are logged and the author is emailed.
        </p>
        <?php if (is_array($removal_notice) && count($removal_notice) === 2): ?>
            <div class="notice notice--<?php echo $removal_notice[0] ? 'success' : 'error'; ?>" role="<?php echo $removal_notice[0] ? 'status' : 'alert'; ?>"><?php echo e($removal_notice[1]); ?></div>
        <?php endif; ?>
        <?php if (!$removal_requests): ?>
            <div class="review-card"><p>There are no removal requests waiting.</p></div>
        <?php endif; ?>
        <?php foreach ($removal_requests as $rq): ?>
            <article class="review-card" id="removal-<?php echo (int) $rq['id']; ?>">
                <h3><?php echo e($rq['title']); ?></h3>
                <p>
                    <strong>Report ID:</strong> <?php echo (int) $rq['report_id']; ?><br>
                    <strong>Author:</strong> <?php echo e($rq['author'] ?? 'Unavailable account'); ?><br>
                    <strong>Requested:</strong> <?php echo e(admin_time($rq['created_at'])); ?><br>
                    <strong>Reason:</strong> <?php echo e($rq['reason']); ?>
                </p>
                <p><a href="publications.php?id=<?php echo (int) $rq['report_id']; ?>" target="_blank" rel="noopener">Open the published report (new tab)</a></p>
                <form method="POST" action="review.php#removalRequests" class="review-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="removal_decide">
                    <input type="hidden" name="request_id" value="<?php echo (int) $rq['id']; ?>">
                    <label for="removalReason<?php echo (int) $rq['id']; ?>">Reason &ndash; required to keep it published (the author sees it)</label>
                    <textarea id="removalReason<?php echo (int) $rq['id']; ?>" name="removal_reason" maxlength="2000" rows="2"></textarea>
                    <div class="review-buttons">
                        <button type="submit" name="decision" value="withdraw" class="review-button review-reject">Withdraw report</button>
                        <button type="submit" name="decision" value="keep" class="review-button review-approve">Keep published</button>
                    </div>
                </form>
            </article>
        <?php endforeach; ?>
    </section>

    <?php if ($is_partner): ?>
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
    <?php endif; ?>

    <?php if ($can_verify): ?>
    <!-- Independent journalists (phase 7). Nothing here is public; details are deleted 30 days after the decision. -->
    <section class="review-verification" id="verificationRequests" aria-labelledby="verificationHeading">
        <h2 id="verificationHeading">Verification requests</h2>
        <p class="review-muted">
            Members who are not in an organisation ask to be verified as independent journalists. Open their links and
            check that the work is theirs. Approving gives them the badge &ldquo;Verified independent journalist&rdquo;;
            their reports still go to the shared review queue. Declining needs a reason, which the applicant sees.
            The request details are deleted <?php echo (int) JV_KEEP_DAYS; ?> days after the decision; the decision stays in the audit log.
        </p>

        <?php if ($verify_notice !== ''): ?>
            <div class="notice notice--success" role="status"><?php echo e($verify_notice); ?></div>
        <?php endif; ?>
        <?php if ($verify_errors): ?>
            <div class="notice notice--error" role="alert">
                <ul>
                    <?php foreach ($verify_errors as $verify_error): ?>
                        <li><?php echo e($verify_error); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($verify_load_failed): ?>
            <div class="notice notice--error" role="alert">Verification requests could not be loaded. Please try again.</div>
        <?php elseif (!$applications): ?>
            <div class="review-card"><p>There are no verification requests waiting.</p></div>
        <?php endif; ?>

        <?php foreach ($applications as $app):
            $app_id = (int) $app['id']; ?>
            <article class="review-card" id="request-<?php echo $app_id; ?>">
                <h3><?php echo e($app['display_name']); ?></h3>
                <p>
                    <strong>Account:</strong> <?php echo e($app['fullname']); ?> &middot; <?php echo e($app['email']); ?><br>
                    <strong>Professional category:</strong> <?php echo e($app['category'] ?: 'Not given'); ?><br>
                    <strong>Member since:</strong> <?php echo e(admin_time($app['member_since'])); ?><br>
                    <strong>Requested:</strong> <?php echo e(admin_time($app['created_at'])); ?>
                </p>

                <h4>Outlets</h4>
                <p class="review-description"><?php echo e($app['outlets']); ?></p>

                <h4>Published work</h4>
                <ul class="review-links">
                    <?php foreach ($app['links'] as $link): ?>
                        <li>
                            <?php if (jv_valid_link($link)): ?>
                                <a href="<?php echo e($link); ?>" target="_blank" rel="noopener noreferrer nofollow"><?php echo e($link); ?></a>
                            <?php else: ?>
                                <?php echo e($link); ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <h4>Referee</h4>
                <p><?php echo $app['referee_name'] !== null ? e($app['referee_name']) . ' &middot; ' . e($app['referee_contact']) : 'None given.'; ?></p>

                <?php if ($app['note'] !== null && $app['note'] !== ''): ?>
                    <h4>Note</h4>
                    <p class="review-description"><?php echo e($app['note']); ?></p>
                <?php endif; ?>

                <form method="POST" action="review.php#request-<?php echo $app_id; ?>" class="review-form">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="verify_decide">
                    <input type="hidden" name="application_id" value="<?php echo $app_id; ?>">
                    <label for="verifyReason<?php echo $app_id; ?>">Reason &ndash; required when declining (the applicant sees it)</label>
                    <textarea id="verifyReason<?php echo $app_id; ?>" name="verify_reason" maxlength="2000" rows="3"><?php echo $verify_submitted === $app_id ? e($verify_reason) : ''; ?></textarea>
                    <div class="review-buttons">
                        <button type="submit" name="decision" value="approve" class="review-button review-approve">Approve</button>
                        <button type="submit" name="decision" value="decline" class="review-button review-reject">Decline</button>
                    </div>
                </form>
            </article>
        <?php endforeach; ?>

        <h3>Recent verification decisions</h3>
        <?php if (!$jv_decisions): ?>
            <p class="review-muted">No decisions yet.</p>
        <?php else: ?>
            <ul class="review-activity">
                <?php foreach ($jv_decisions as $d): ?>
                    <li>
                        <?php echo e($d['reviewer'] ?? 'Unavailable account'); ?><?php echo $d['reviewer_organisation'] ? ' (' . e($d['reviewer_organisation']) . ')' : ''; ?>
                        <?php echo $d['action'] === 'Verification approved' ? 'approved' : 'declined'; ?>
                        <?php echo e($d['member'] ?? 'a deleted account'); ?> on <?php echo e(admin_time($d['action_at'])); ?><?php echo $d['reason'] ? ': ' . e($d['reason']) : '.'; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
