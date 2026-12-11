<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/messages.php';
require_once __DIR__ . '/../backend/mailer.php';
require_once __DIR__ . '/../backend/admin_tools.php';

// Super admin only (technical role). Reports are reviewed by partner admins on review.php.
require_role(ADMIN_PAGE_ROLES);

$admin_id = (int) $_SESSION['user_id'];
$errors = array();

$notice = $_SESSION['admin_report_notice'] ?? '';
$notice = is_string($notice) ? $notice : '';
unset($_SESSION['admin_report_notice']);

// Result of review_message.php: array(type, text).
$message_notice = $_SESSION['message_review_notice'] ?? null;
unset($_SESSION['message_review_notice']);

// Live status of the services (cached 60 seconds; "Check again" forces a new check).
$system = admin_system_status(isset($_GET['recheck']));
$blockchain_state = $system['items']['blockchain'];
$blockchain_ready = $blockchain_state[1] === 'ok';

// Audit log: filters from the query string, repeated identical rows grouped.
$audit_filters = admin_audit_filters($_GET);
$audit_filtered = implode('', $audit_filters) !== '';
$audit_groups = array();
$audit_actions = array();
$audit_organisations = array();
$activity_failed = false;

try {
    $audit_groups = array_slice(admin_audit_group(admin_audit_rows($audit_filters, 500)), 0, 50);
    $audit_actions = admin_audit_actions();
    $audit_organisations = db_rows('SELECT id, name FROM organisations ORDER BY name');
} catch (Throwable $exception) {
    $activity_failed = true;
    error_log('DiSSENT: admin activity could not be loaded.');
}

// Summary numbers: reports waiting per organisation and in the shared queue.
$waiting_by_org = array();
$waiting_shared = 0;
$contact_new = 0;
$help_counts = array('asked' => 0, 'unanswered' => 0, 'ai' => 0);
$summary_failed = false;

try {
    $waiting_by_org = db_rows(
        "SELECT o.name, COUNT(r.id) AS waiting
         FROM organisations o
         LEFT JOIN reports r ON r.organisation_id = o.id AND r.status IN ('Pending', 'Verified')
         GROUP BY o.id, o.name
         ORDER BY o.name"
    );
    $waiting_shared = (int) db_rows("SELECT COUNT(*) AS n FROM reports WHERE organisation_id IS NULL AND status IN ('Pending', 'Verified')")[0]['n'];
    $contact_new = (int) db_rows("SELECT COUNT(*) AS n FROM contact_messages WHERE status = 'new'")[0]['n'];
    // Help assistant, last 30 days: counts only, the questions are never stored.
    $help_row = db_rows("SELECT COALESCE(SUM(asked), 0) AS asked, COALESCE(SUM(unanswered), 0) AS unanswered, COALESCE(SUM(answered_ai), 0) AS ai
                         FROM help_stats WHERE day >= UTC_DATE() - INTERVAL 30 DAY")[0];
    $help_counts = array('asked' => (int) $help_row['asked'], 'unanswered' => (int) $help_row['unanswered'], 'ai' => (int) $help_row['ai']);
} catch (Throwable $exception) {
    $summary_failed = true;
    error_log('DiSSENT: admin summary could not be loaded.');
}

$contact_notice = $_SESSION['contact_admin_notice'] ?? null;
unset($_SESSION['contact_admin_notice']);

// Published reports without a blockchain record (record_blockchain.php tries again).
$unrecorded = array();
$unrecorded_failed = false;
try {
    $unrecorded = get_unrecorded_publications(50);
} catch (Throwable $exception) {
    $unrecorded_failed = true;
    error_log('DiSSENT: unrecorded publications could not be loaded.');
}
$blockchain_notice = $_SESSION['blockchain_retry_notice'] ?? '';
$blockchain_notice = is_string($blockchain_notice) ? $blockchain_notice : '';
unset($_SESSION['blockchain_retry_notice']);

// One message only: if a retry just failed and the status check says the blockchain is not
// working, the status message below already explains why, so the retry message is not shown.
$blockchain_retry_ok = strpos($blockchain_notice, 'was recorded on the blockchain') !== false;
if (strpos($blockchain_notice, 'could not be recorded') !== false && !$blockchain_ready) {
    $blockchain_notice = '';
}

// Messages held by the compliance check, oldest first, and the latest decisions.
$held_messages = array();
$held_total = 0;
$message_decisions = array();
$held_failed = false;

try {
    $held_total = db_count('messages', "status = 'pending_review'");
    $held_messages = messages_rows(
        "SELECT m.id, m.sender_id, m.receiver_id, m.message, m.sent_at, m.review_reasons,
                s.fullname AS sender_name, r.fullname AS receiver_name,
                f.id AS file_id, f.original_name, f.mime, f.file_size, f.removed_at
         FROM messages m
         JOIN users s ON s.id = m.sender_id
         JOIN users r ON r.id = m.receiver_id
         LEFT JOIN message_files f ON f.message_id = m.id
         WHERE m.status = 'pending_review'
         ORDER BY m.sent_at ASC, m.id ASC
         LIMIT 50"
    );
    $message_decisions = messages_rows(
        "SELECT v.message_id, v.decision, v.reasons, v.note, v.created_at, u.fullname AS admin_name
         FROM message_reviews v
         LEFT JOIN users u ON u.id = v.reviewer_id
         WHERE v.decision <> 'held'
         ORDER BY v.id DESC
         LIMIT 10"
    );
} catch (Throwable $exception) {
    $held_failed = true;
    error_log('DiSSENT: held messages could not be loaded.');
}

// AI suggestions for the held messages, and how often admins agreed with the AI so far.
$ai_checks = array();
$ai_agreement = null;

foreach ($held_messages as $held_row) {
    $ai_row = messages_ai_check((int) $held_row['id']);
    if ($ai_row !== null) {
        $ai_checks[(int) $held_row['id']] = $ai_row;
    }
}

try {
    $ai_agreement = messages_rows('SELECT COUNT(*) AS decided, COALESCE(SUM(admin_agreed = 1), 0) AS agreed FROM message_ai_checks WHERE admin_agreed IS NOT NULL')[0];
} catch (Throwable $exception) {
    $ai_agreement = null;
}

$contact_messages = array();
$contact_total = 0;
$contact_failed = false;

try {
    $contact_total = db_count('contact_messages');
    $contact_messages = db_rows(
        "SELECT c.id, c.full_name, c.email, c.subject, c.message, c.created_at, c.status, c.handled_at,
                u.fullname AS handled_by_name
         FROM contact_messages c
         LEFT JOIN users u ON u.id = c.handled_by
         ORDER BY (c.status = 'new') DESC, c.created_at DESC, c.id DESC
         LIMIT 50"
    );
} catch (Throwable $exception) {
    $contact_failed = true;
    error_log('DiSSENT: contact messages could not be loaded.');
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Site Administration - DiSSENT</title>
    <meta name="description" content="The DiSSENT super admin manages organisations, held messages and the blockchain records.">

    <link rel="stylesheet" href="../assets/css/base.css?v=13">
    <link rel="stylesheet" href="../assets/css/admin.css?v=14">
</head>

<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero page-hero--compact" aria-labelledby="adminHeading">
    <h1 id="adminHeading">Site Administration</h1>

    <p>
        Organisations and partner admins, held messages, blockchain records and contact messages.
        Reports are reviewed by the partner admins of each organisation.
    </p>
</section>

<div class="review-page">

    <!-- Section buttons in the same order as the sections below. -->
    <nav class="review-sections" aria-label="Admin sections">
        <ul>
            <li><a href="#systemStatus">System status</a></li>
            <li><a href="#adminSummary">Summary</a></li>
            <li><a href="#messageReviews">Messages waiting for review<?php echo $held_total > 0 ? ' (' . (int) $held_total . ')' : ''; ?></a></li>
            <?php if ($unrecorded_failed || !empty($unrecorded) || $blockchain_notice !== ''): ?>
                <li><a href="#unrecordedReports">Waiting for the blockchain<?php echo !empty($unrecorded) ? ' (' . count($unrecorded) . ')' : ''; ?></a></li>
            <?php endif; ?>
            <li><a href="#adminActivity">Audit log</a></li>
            <li><a href="#contactMessages">Contact messages<?php echo $contact_new > 0 ? ' (' . (int) $contact_new . ' new)' : ''; ?></a></li>
        </ul>
    </nav>

    <section class="admin-status" id="systemStatus" aria-labelledby="systemStatusHeading">
        <div class="admin-status__head">
            <h2 id="systemStatusHeading">System status</h2>
            <p>
                Checked <?php echo e(admin_time((int) $system['checked_at'])); ?> &middot;
                <a href="admin.php?recheck=1#systemStatus">Check again</a>
            </p>
        </div>
        <?php if (isset($_GET['recheck'])): ?>
            <p class="admin-status__done" role="status">&#10003; Checked just now: all five services were checked again.</p>
        <?php endif; ?>
        <ul class="admin-status__list">
            <?php
            $state_words = array('ok' => 'Working', 'warn' => 'Partly working', 'down' => 'Not working', 'off' => 'Switched off');
            foreach ($system['items'] as $key => $item): ?>
                <li class="admin-status__item admin-status__item--<?php echo e($item[1]); ?>">
                    <span class="admin-status__name"><?php echo e($item[0]); ?></span>
                    <span class="admin-status__state"><?php echo e($state_words[$item[1]] ?? ''); ?></span>
                    <span class="admin-status__text"><?php echo e($item[2]); ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="admin-summary" id="adminSummary" aria-labelledby="adminSummaryHeading">
        <div class="admin-status__head">
            <h2 id="adminSummaryHeading">Summary</h2>
            <p><a href="organisations.php">Organisations and partner admins &rarr;</a></p>
        </div>
        <?php if ($summary_failed): ?>
            <p class="review-muted">The numbers could not be loaded.</p>
        <?php else: ?>
            <ul class="admin-summary__list">
                <?php foreach ($waiting_by_org as $org_row): ?>
                    <li><strong><?php echo (int) $org_row['waiting']; ?></strong> <span>reports waiting for <?php echo e($org_row['name']); ?></span></li>
                <?php endforeach; ?>
                <li><strong><?php echo (int) $waiting_shared; ?></strong> <span>reports waiting in the shared queue</span></li>
                <li><a href="#messageReviews"><strong><?php echo (int) $held_total; ?></strong> <span>held messages</span></a></li>
                <li><a href="#unrecordedReports"><strong><?php echo count($unrecorded); ?></strong> <span>reports waiting for the blockchain</span></a></li>
                <li><a href="#contactMessages"><strong><?php echo (int) $contact_new; ?></strong> <span>new contact messages</span></a></li>
                <li><a href="help.php"><strong><?php echo (int) $help_counts['asked']; ?></strong> <span>help assistant questions in 30 days (<?php echo (int) $help_counts['unanswered']; ?> without an answer, <?php echo (int) $help_counts['ai']; ?> answered by the AI)</span></a></li>
            </ul>
            <p class="review-muted">Reports are reviewed by the partner admins of each organisation; the shared queue is for members who are not in an organisation.</p>
        <?php endif; ?>
    </section>

    <?php if ($notice !== ''): ?>
        <div class="notice notice--success" role="status">
            <?php echo e($notice); ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="notice notice--error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?php echo e($error); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="review-messages" id="messageReviews" aria-labelledby="messageReviewsHeading">
        <h2 id="messageReviewsHeading">Messages waiting for review</h2>

        <?php if (is_array($message_notice) && count($message_notice) === 2): ?>
            <div class="notice notice--<?php echo $message_notice[0] === 'success' ? 'success' : 'error'; ?>" role="<?php echo $message_notice[0] === 'success' ? 'status' : 'alert'; ?>">
                <?php echo e($message_notice[1]); ?>
            </div>
        <?php endif; ?>

        <?php if ($held_failed): ?>
            <div class="notice notice--error" role="alert">
                Messages could not be loaded. If this is a new database, run the file in database/migrations/ first (see README).
            </div>
        <?php elseif (empty($held_messages)): ?>
            <p class="review-muted">No messages are waiting for review.</p>
        <?php endif; ?>

        <?php if ($ai_agreement !== null && (int) $ai_agreement['decided'] > 0): ?>
            <p class="review-muted ai-agreement">
                AI suggestions so far: administrators agreed with <?php echo (int) $ai_agreement['agreed']; ?>
                of <?php echo (int) $ai_agreement['decided']; ?> (recorded for the evaluation).
            </p>
        <?php endif; ?>

        <?php if (!$held_failed && !empty($held_messages)): ?>
            <p class="review-muted">
                <?php echo (int) $held_total; ?> waiting, oldest first. The receiver cannot see these messages.
                <?php if ($held_total > count($held_messages)): ?>
                    Showing the first <?php echo count($held_messages); ?>.
                <?php endif; ?>
            </p>

            <?php foreach ($held_messages as $held): ?>
                <?php $own_conversation = in_array($admin_id, array((int) $held['sender_id'], (int) $held['receiver_id']), true); ?>
                <article class="review-card">
                    <h3>Message #<?php echo (int) $held['id']; ?></h3>

                    <p>
                        <strong>From:</strong> <?php echo e($held['sender_name']); ?><br>
                        <strong>To:</strong> <?php echo e($held['receiver_name']); ?><br>
                        <strong>Sent:</strong> <?php echo e(admin_time($held['sent_at'])); ?>
                    </p>

                    <p><strong>Why it was held:</strong></p>
                    <ul class="review-reasons">
                        <?php foreach (messages_reasons($held['review_reasons']) as $reason): ?>
                            <li><?php echo e($reason); ?></li>
                        <?php endforeach; ?>
                    </ul>

                    <?php $ai = $ai_checks[(int) $held['id']] ?? null; ?>
                    <?php if ($ai !== null && !$own_conversation): ?>
                        <!-- AI compliance check (ai/README.md): a suggestion only; the admin's decision is final. -->
                        <section class="ai-suggestion<?php echo $ai['status'] === 'ok' ? '' : ' ai-suggestion--failed'; ?>" aria-labelledby="aiSuggestion<?php echo (int) $held['id']; ?>">
                            <h4 id="aiSuggestion<?php echo (int) $held['id']; ?>">AI suggestion &ndash; the admin decides</h4>
                            <?php if ($ai['status'] === 'ok'): ?>
                                <p class="ai-suggestion__summary">
                                    Suggestion: <strong><?php echo $ai['decision'] === 'REVIEW' ? 'Review' : 'Allow'; ?></strong>
                                    &middot; risk: <?php echo e($ai['risk_level']); ?>
                                    &middot; model: <?php echo e($ai['model_name']); ?>
                                    &middot; <?php echo (int) $ai['latency_ms']; ?> ms
                                </p>
                            <?php endif; ?>
                            <ul class="ai-suggestion__reasons">
                                <?php foreach ($ai['reasons'] as $ai_reason): ?>
                                    <li><?php echo e(is_string($ai_reason) ? $ai_reason : ''); ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if (!empty($ai['citations'])): ?>
                                <p class="ai-suggestion__label">Cited passages</p>
                                <ul class="ai-citations">
                                    <?php foreach ($ai['citations'] as $citation): ?>
                                        <li>
                                            <strong><?php echo e($citation['passage_id'] ?? ''); ?></strong>
                                            (<?php echo e($citation['country'] ?? ''); ?>, <?php echo e($citation['source'] ?? ''); ?>)
                                            <q><?php echo e($citation['quote'] ?? ''); ?></q>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <?php if (!empty($ai['steps'])): ?>
                                <details class="ai-steps">
                                    <summary>How the AI reached this (<?php echo count($ai['steps']); ?> steps)</summary>
                                    <ol>
                                        <?php foreach ($ai['steps'] as $step): ?>
                                            <li>
                                                <span><strong>Thought:</strong> <?php echo e($step['thought'] ?? ''); ?></span>
                                                <span><strong>Action:</strong> <code><?php echo e($step['action'] ?? ''); ?></code></span>
                                                <span><strong>Observation:</strong> <?php echo e($step['observation'] ?? ''); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ol>
                                </details>
                            <?php endif; ?>
                            <p class="ai-suggestion__note">Your Approve or Reject below is the final decision. Whether it matches the AI is recorded for the evaluation.</p>
                        </section>
                    <?php endif; ?>

                    <?php if ($own_conversation): ?>
                        <div class="notice">You are part of this conversation, so another administrator must decide.</div>
                    <?php else: ?>
                        <?php if ((string) $held['message'] !== ''): ?>
                            <p class="review-message-text"><?php echo e($held['message']); ?></p>
                        <?php endif; ?>

                        <?php if ($held['file_id'] !== null): ?>
                            <div class="review-message-file">
                                <?php echo message_file_html($held['file_id'], $held['original_name'], $held['mime'], (int) $held['file_size'], $held['removed_at']); ?>
                            </div>
                        <?php endif; ?>

                        <form method="POST" action="review_message.php" class="review-form">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="message_id" value="<?php echo (int) $held['id']; ?>">

                            <label for="messageNote<?php echo (int) $held['id']; ?>">Reason (optional, the sender sees it if you reject)</label>
                            <textarea id="messageNote<?php echo (int) $held['id']; ?>" name="note" rows="2" maxlength="500"></textarea>

                            <div class="review-buttons">
                                <button type="submit" name="decision" value="approve" class="review-button review-approve">Approve and deliver</button>
                                <button type="submit" name="decision" value="reject" class="review-button review-reject">Reject message</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if (!empty($message_decisions)): ?>
            <h3>Latest message decisions</h3>
            <ul class="review-activity">
                <?php foreach ($message_decisions as $decision_row): ?>
                    <li>
                        Message #<?php echo (int) $decision_row['message_id']; ?>:
                        <strong><?php echo e(ucfirst($decision_row['decision'])); ?></strong>
                        by <?php echo e($decision_row['admin_name'] ?? 'the system'); ?>
                        on <?php echo e(admin_time($decision_row['created_at'])); ?>.
                        <?php if (messages_reasons($decision_row['reasons']) !== array()): ?>
                            Held because: <?php echo e(implode('; ', messages_reasons($decision_row['reasons']))); ?>.
                        <?php endif; ?>
                        <?php if ((string) $decision_row['note'] !== ''): ?>
                            Note: <?php echo e($decision_row['note']); ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <?php if ($unrecorded_failed || !empty($unrecorded) || $blockchain_notice !== ''): ?>
        <section class="review-blockchain" id="unrecordedReports" aria-labelledby="unrecordedHeading">
            <h2 id="unrecordedHeading">Waiting to be recorded on the blockchain</h2>

            <?php if ($blockchain_notice !== ''): ?>
                <div class="notice <?php echo $blockchain_retry_ok ? 'notice--success' : 'notice--error'; ?>" role="status">
                    <?php echo e($blockchain_notice); ?>
                </div>
            <?php endif; ?>

            <?php if ($unrecorded_failed): ?>
                <p role="status">This list is temporarily unavailable.</p>
            <?php elseif (empty($unrecorded)): ?>
                <p>Every published report has a blockchain record.</p>
            <?php else: ?>
                <p>
                    These reports are published, but the blockchain service did not record them
                    (for example because it was offline). "Record on blockchain now" tries again.
                    A report is only shown as recorded when the service returns a block hash.
                </p>
                <?php if (!$blockchain_ready): ?>
                    <p class="notice notice--error" id="blockchainOffline">
                        "Record on blockchain now" is switched off because the blockchain service is not working:
                        <?php echo e($blockchain_state[2]); ?>
                        Start it (see README), then <a href="admin.php?recheck=1#unrecordedReports">check again</a>.
                    </p>
                <?php endif; ?>
                <ul class="review-blockchain__list">
                    <?php foreach ($unrecorded as $item): ?>
                        <li class="review-card">
                            <h3><?php echo e($item['title'] ?? 'Untitled report'); ?></h3>
                            <p>Report ID <?php echo (int) $item['id']; ?> · submitted <?php echo e(admin_time($item['created_at'])); ?></p>
                            <form action="record_blockchain.php" method="POST">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="report_id" value="<?php echo (int) $item['id']; ?>">
                                <button type="submit" class="btn-primary"<?php echo $blockchain_ready ? '' : ' disabled aria-describedby="blockchainOffline"'; ?>>Record on blockchain now</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="admin-audit" id="adminActivity" aria-labelledby="adminActivityHeading">
        <h2 id="adminActivityHeading">Audit log</h2>
        <p class="review-muted">Report decisions, blockchain attempts and the super admin&rsquo;s actions (organisations, partner admins, contact messages): who, what and when. Repeated identical entries in a row are grouped.</p>

        <form method="GET" action="admin.php#adminActivity" class="admin-filters" aria-label="Filter the audit log">
            <div>
                <label for="auditOrg">Organisation</label>
                <select id="auditOrg" name="org">
                    <option value="">All</option>
                    <?php foreach ($audit_organisations as $org_row): ?>
                        <option value="<?php echo (int) $org_row['id']; ?>"<?php echo $audit_filters['org'] === (string) $org_row['id'] ? ' selected' : ''; ?>><?php echo e($org_row['name']); ?></option>
                    <?php endforeach; ?>
                    <option value="shared"<?php echo $audit_filters['org'] === 'shared' ? ' selected' : ''; ?>>Shared queue</option>
                    <option value="site"<?php echo $audit_filters['org'] === 'site' ? ' selected' : ''; ?>>No organisation (site)</option>
                </select>
            </div>
            <div>
                <label for="auditAction">Action</label>
                <select id="auditAction" name="action">
                    <option value="">All</option>
                    <?php foreach ($audit_actions as $action_name): ?>
                        <option value="<?php echo e($action_name); ?>"<?php echo $audit_filters['action'] === $action_name ? ' selected' : ''; ?>><?php echo e($action_name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="auditFrom">From (UTC)</label>
                <input type="date" id="auditFrom" name="from" value="<?php echo e($audit_filters['from']); ?>">
            </div>
            <div>
                <label for="auditTo">To (UTC)</label>
                <input type="date" id="auditTo" name="to" value="<?php echo e($audit_filters['to']); ?>">
            </div>
            <div class="admin-filters__buttons">
                <button type="submit" class="review-button review-document">Filter</button>
                <?php if ($audit_filtered): ?>
                    <a href="admin.php#adminActivity" class="review-button review-document">Clear</a>
                <?php endif; ?>
                <a href="admin_audit_export.php?<?php echo e(http_build_query($audit_filters)); ?>" class="review-button review-document">Export CSV</a>
            </div>
        </form>

        <?php if ($activity_failed): ?>
            <p role="status">The audit log is temporarily unavailable.</p>
        <?php elseif (empty($audit_groups)): ?>
            <p><?php echo $audit_filtered ? 'Nothing matches these filters.' : 'Nothing has been logged yet.'; ?></p>
        <?php else: ?>
            <ul class="review-activity admin-audit__list">
                <?php foreach ($audit_groups as $group): $log = $group['row']; ?>
                    <li>
                        <span class="admin-audit__time"><?php echo e(admin_time($log['action_at'])); ?></span>
                        <span>
                            <strong><?php echo e($log['action']); ?></strong>
                            <?php if ($group['count'] > 1): ?>
                                &ndash; <?php echo (int) $group['count']; ?> times in a row, last at <?php echo e(admin_time($log['action_at'])); ?> (first at <?php echo e(admin_time($group['first_at'])); ?>)
                            <?php endif; ?>
                            &middot; <?php echo e(admin_audit_subject($log)); ?>
                            &middot; by <?php echo e($log['admin_name'] ?? 'a deleted account'); ?><?php echo !empty($log['organisation_name']) ? ' (' . e($log['organisation_name']) . ')' : ''; ?>
                            <?php if (!empty($log['reason'])): ?>
                                &middot; Reason: <?php echo e($log['reason']); ?>
                            <?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="review-muted">Showing the latest <?php echo count($audit_groups); ?> entries. Export CSV for everything.</p>
        <?php endif; ?>
    </section>

    <section class="review-contact" id="contactMessages" aria-labelledby="contactMessagesHeading">
        <h2 id="contactMessagesHeading">Contact messages</h2>

        <?php if (is_array($contact_notice) && count($contact_notice) === 2): ?>
            <div class="notice notice--<?php echo $contact_notice[0] === 'success' ? 'success' : 'error'; ?>" role="<?php echo $contact_notice[0] === 'success' ? 'status' : 'alert'; ?>"><?php echo e($contact_notice[1]); ?></div>
        <?php endif; ?>

        <?php if ($contact_failed): ?>
            <div class="notice notice--error" role="alert">
                Contact messages could not be loaded. Please try again later.
            </div>
        <?php elseif ($contact_total === 0): ?>
            <p class="review-muted">No messages have been sent through the Contact page yet.</p>
        <?php else: ?>
            <p class="review-muted">
                <?php echo (int) $contact_total; ?> message<?php echo $contact_total === 1 ? '' : 's'; ?> (<?php echo (int) $contact_new; ?> new). New ones first, then newest first.
                <?php if ($contact_total > count($contact_messages)): ?>
                    Showing the latest <?php echo count($contact_messages); ?>.
                <?php endif; ?>
            </p>

            <div class="review-contact-list">
                <?php foreach ($contact_messages as $contact): ?>
                    <?php
                        $contact_subject = trim((string) $contact['subject']) !== ''
                            ? (string) $contact['subject']
                            : '(No subject)';
                        $contact_time = strtotime((string) $contact['created_at']);
                        $contact_is_new = $contact['status'] === 'new';
                        $contact_id = (int) $contact['id'];
                    ?>
                    <details class="review-contact-item<?php echo $contact_is_new ? ' review-contact-item--new' : ''; ?>" id="contact-<?php echo $contact_id; ?>">
                        <summary>
                            <span class="review-contact-subject">
                                <span class="contact-status contact-status--<?php echo $contact_is_new ? 'new' : 'handled'; ?>"><?php echo $contact_is_new ? 'New' : 'Handled'; ?></span>
                                <?php echo e($contact_subject); ?>
                            </span>
                            <span class="review-contact-meta">
                                <?php echo e($contact['full_name']); ?>
                                · <time datetime="<?php echo e(gmdate('c', $contact_time ?: time())); ?>"><?php echo e(admin_time($contact['created_at'])); ?></time>
                            </span>
                        </summary>

                        <div class="review-contact-body">
                            <p>
                                <strong>From:</strong>
                                <?php echo e($contact['full_name']); ?>
                                (<a href="mailto:<?php echo e(rawurlencode((string) $contact['email'])); ?>"><?php echo e($contact['email']); ?></a>)
                            </p>
                            <p class="review-contact-text"><?php echo nl2br(e($contact['message'])); ?></p>
                            <?php if (!$contact_is_new): ?>
                                <p class="review-muted">Handled <?php echo e(admin_time($contact['handled_at'])); ?><?php echo $contact['handled_by_name'] ? ' by ' . e($contact['handled_by_name']) : ''; ?>.</p>
                            <?php endif; ?>

                            <div class="review-buttons contact-actions">
                                <form method="POST" action="admin_contact.php">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="contact_id" value="<?php echo $contact_id; ?>">
                                    <input type="hidden" name="action" value="<?php echo $contact_is_new ? 'handled' : 'new'; ?>">
                                    <button type="submit" class="review-button <?php echo $contact_is_new ? 'review-approve' : 'review-document'; ?>"><?php echo $contact_is_new ? 'Mark as handled' : 'Mark as new'; ?></button>
                                </form>
                                <!-- Two steps, no JavaScript: open "Delete…", then confirm. -->
                                <details class="contact-delete">
                                    <summary class="review-button review-reject">Delete&hellip;</summary>
                                    <form method="POST" action="admin_contact.php" class="contact-delete__confirm">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="contact_id" value="<?php echo $contact_id; ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <p>Delete this message permanently? This cannot be undone.</p>
                                        <button type="submit" class="review-button review-reject">Yes, delete message</button>
                                    </form>
                                </details>
                            </div>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>