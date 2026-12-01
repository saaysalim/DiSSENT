<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/messages.php';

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

$activity_log = array();
$activity_failed = false;

try {
    $activity_log = db_rows(
        "SELECT
            aa.action, aa.action_at, aa.reason,
            r.title AS report_title,
            u.fullname AS admin_name,
            o.name AS organisation_name
         FROM admin_actions aa
         LEFT JOIN reports r ON aa.report_id = r.id
         LEFT JOIN users u ON aa.admin_id = u.id
         LEFT JOIN organisations o ON o.id = aa.organisation_id
         ORDER BY aa.action_at DESC, aa.id DESC
         LIMIT 20"
    );
} catch (Throwable $exception) {
    $activity_failed = true;
    error_log('DiSSENT: admin activity could not be loaded.');
}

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
        "SELECT id, full_name, email, subject, message, created_at
         FROM contact_messages
         ORDER BY created_at DESC, id DESC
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

    <link rel="stylesheet" href="../assets/css/base.css?v=5">
    <link rel="stylesheet" href="../assets/css/admin.css?v=7">
</head>

<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero" aria-labelledby="adminHeading">
    <h1 id="adminHeading">Site Administration</h1>

    <p>
        Organisations and partner admins, held messages, blockchain records and contact messages.
        Reports are reviewed by the partner admins of each organisation.
    </p>
</section>

<div class="review-page">

    <nav class="review-sections" aria-label="Admin sections">
        <ul>
            <li><a href="organisations.php">Organisations and partner admins</a></li>
            <?php if (!empty($unrecorded)): ?>
                <li><a href="#unrecordedReports">Waiting for the blockchain (<?php echo count($unrecorded); ?>)</a></li>
            <?php endif; ?>
            <li><a href="#messageReviews">Messages waiting for review<?php echo $held_total > 0 ? ' (' . (int) $held_total . ')' : ''; ?></a></li>
            <li><a href="#adminActivity">Recent activity</a></li>
            <li><a href="#contactMessages">Contact messages</a></li>
        </ul>
    </nav>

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
                        <strong>Sent:</strong> <?php echo e(date('d M Y, H:i', strtotime((string) $held['sent_at']))); ?> UTC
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
                        on <?php echo e($decision_row['created_at']); ?> UTC.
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
                <div class="notice <?php echo strpos($blockchain_notice, 'was recorded on the blockchain') !== false ? 'notice--success' : 'notice--error'; ?>" role="status">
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
                <ul class="review-blockchain__list">
                    <?php foreach ($unrecorded as $item): ?>
                        <li class="review-card">
                            <h3><?php echo e($item['title'] ?? 'Untitled report'); ?></h3>
                            <p>Report ID <?php echo (int) $item['id']; ?> · submitted <?php echo e(date('d/m/Y', strtotime((string) $item['created_at']))); ?></p>
                            <form action="record_blockchain.php" method="POST">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="report_id" value="<?php echo (int) $item['id']; ?>">
                                <button type="submit" class="btn-primary">Record on blockchain now</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <h2 id="adminActivity">Report decisions and blockchain activity (audit log)</h2>

    <?php if ($activity_failed): ?>

        <p role="status">
            Admin activity is temporarily unavailable.
        </p>

    <?php elseif (empty($activity_log)): ?>

        <p>No admin decisions have been logged yet.</p>

    <?php else: ?>

        <ul class="review-activity">
            <?php foreach ($activity_log as $log): ?>
                <li>
                    <?php echo e($log['admin_name'] ?? 'Unavailable account'); ?><?php echo !empty($log['organisation_name']) ? ' (' . e($log['organisation_name']) . ')' : ''; ?>
                    marked
                    “<?php echo e($log['report_title'] ?? 'Unavailable report'); ?>”
                    as <strong><?php echo e($log['action']); ?></strong>
                    on <?php echo e($log['action_at']); ?><?php echo !empty($log['reason']) ? '. Reason: ' . e($log['reason']) : '.'; ?>
                </li>
            <?php endforeach; ?>
        </ul>

    <?php endif; ?>

    <section class="review-contact" id="contactMessages" aria-labelledby="contactMessagesHeading">
        <h2 id="contactMessagesHeading">Contact messages</h2>

        <?php if ($contact_failed): ?>
            <div class="notice notice--error" role="alert">
                Contact messages could not be loaded. Please try again later.
            </div>
        <?php elseif ($contact_total === 0): ?>
            <p class="review-muted">No messages have been sent through the Contact page yet.</p>
        <?php else: ?>
            <p class="review-muted">
                <?php echo (int) $contact_total; ?> message<?php echo $contact_total === 1 ? '' : 's'; ?>, newest first.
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
                    ?>
                    <details class="review-contact-item">
                        <summary>
                            <span class="review-contact-subject"><?php echo e($contact_subject); ?></span>
                            <span class="review-contact-meta">
                                <?php echo e($contact['full_name']); ?>
                                · <time datetime="<?php echo e(date('c', $contact_time ?: time())); ?>"><?php echo e($contact_time ? date('d M Y, H:i', $contact_time) : ''); ?></time>
                            </span>
                        </summary>

                        <div class="review-contact-body">
                            <p>
                                <strong>From:</strong>
                                <?php echo e($contact['full_name']); ?>
                                (<a href="mailto:<?php echo e(rawurlencode((string) $contact['email'])); ?>"><?php echo e($contact['email']); ?></a>)
                            </p>
                            <p class="review-contact-text"><?php echo nl2br(e($contact['message'])); ?></p>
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