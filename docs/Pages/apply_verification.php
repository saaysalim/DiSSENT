<?php
/*
 * "Apply for verification" for independent journalists (phase 7, 10/12/2026).
 * Logged-in members ('user') with a confirmed email address. Logic and rules in
 * backend/journalist_verification.php; the decision is made on the Review page.
 */
session_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/email_confirm.php';
require_once __DIR__ . '/../backend/journalist_verification.php';
require_once __DIR__ . '/../backend/admin_tools.php';

require_login();

$errors = array();
$form = array('display_name' => '', 'outlets' => '', 'link1' => '', 'link2' => '', 'link3' => '', 'referee_name' => '', 'referee_contact' => '', 'note' => '');
$latest = null;
$account = null;
$load_failed = false;

$sent = !empty($_SESSION['verification_sent']);
unset($_SESSION['verification_sent']);

try {
    jv_purge_old();
    $account = account_current();
    if (!$account) {
        require_login();
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        verify_csrf();
        list($ok, $errors, $form) = jv_submit($account, $_POST);
        if ($ok) {
            $_SESSION['verification_sent'] = 1;
            header('Location: apply_verification.php', true, 303);
            exit();
        }
    }

    $latest = jv_latest($account['id']);
} catch (Throwable $error) {
    error_log('DiSSENT: verification page failed: ' . get_class($error));
    $load_failed = true;
}

$role = $account['role'] ?? '';
$pending = $latest && $latest['status'] === 'pending';
$show_form = !$load_failed && $role === 'user' && !empty($account['email_confirmed']) && !$pending;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Apply for verification - DiSSENT</title>
    <meta name="description" content="Independent journalists can ask the DiSSENT team to verify their account.">
    <link rel="stylesheet" href="../assets/css/base.css?v=10">
    <link rel="stylesheet" href="../assets/css/auth.css?v=8">
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main class="auth-section" id="main-content" tabindex="-1" aria-labelledby="applyHeading">
    <div class="auth-card auth-card--wide">
        <h1 id="applyHeading">Apply for verification</h1>
        <p class="auth-intro">
            For independent journalists who do not work with MiCT or ECHO. The DiSSENT team checks your published
            work. If they approve, your profile and your name in Messaging show
            &ldquo;Verified independent journalist&rdquo;, and your published reports show &ldquo;Independent&rdquo;.
            Your reports are still reviewed before they are published.
        </p>

        <?php if ($load_failed): ?>
            <div class="auth-message auth-message--error" role="alert">This page is temporarily unavailable. Please try again later.</div>

        <?php elseif ($role === 'independent_journalist'): ?>
            <div class="auth-message auth-message--success" role="status">
                You are a verified independent journalist. <?php echo verified_badge_html($role); ?>
            </div>

        <?php elseif ($role === 'journalist'): ?>
            <div class="auth-message" role="status">
                You are a journalist of <?php echo e($account['organisation_name'] ?: 'a partner organisation'); ?>, so you do not need to apply.
            </div>

        <?php elseif ($role !== 'user'): ?>
            <div class="auth-message" role="status">Administrator accounts do not need verification.</div>

        <?php elseif (empty($account['email_confirmed'])): ?>
            <?php echo email_confirm_notice_html('apply for verification', 'apply_verification.php'); ?>

        <?php else: ?>
            <?php if ($sent || $pending): ?>
                <div class="auth-message auth-message--success" role="status">
                    <?php echo $sent ? 'Thank you, your request was sent.' : 'Your request is waiting for a decision.'; ?>
                    It was sent on <?php echo e(admin_time($latest['created_at'])); ?>. The DiSSENT team will check it and email you the outcome.
                </div>
            <?php elseif ($latest && $latest['status'] === 'declined'): ?>
                <div class="auth-message auth-message--error" role="status">
                    Your last request was not approved (<?php echo e(admin_time($latest['decided_at'])); ?>).
                    Reason: <?php echo e($latest['decision_reason'] ?: '(no reason given)'); ?>
                    You can apply again below, for example with more links to your published work.
                </div>
            <?php endif; ?>

            <?php if ($errors): ?>
                <div class="auth-message auth-message--error" role="alert" tabindex="-1">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo e($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($show_form): ?>
            <p class="apply-privacy"><strong>A pen name is fine. Nothing you write here is shown publicly, and these details are deleted 30 days after the decision.</strong></p>

            <form method="POST" action="apply_verification.php" class="auth-form" novalidate>
                <?php echo csrf_field(); ?>

                <div class="auth-field">
                    <label for="applyName">Display name or pen name *</label>
                    <input class="auth-input" id="applyName" name="display_name" type="text" maxlength="100" required
                        value="<?php echo e($form['display_name']); ?>" aria-describedby="applyNameHelp">
                    <small id="applyNameHelp" class="auth-help">The name your work is published under. Up to 100 characters.</small>
                </div>

                <div class="auth-field">
                    <label for="applyOutlets">Outlets you worked for *</label>
                    <textarea class="auth-input" id="applyOutlets" name="outlets" rows="3" maxlength="500" required
                        aria-describedby="applyOutletsHelp"><?php echo e($form['outlets']); ?></textarea>
                    <small id="applyOutletsHelp" class="auth-help">Newspapers, websites, radio or TV, now or in the past. Up to 500 characters.</small>
                </div>

                <fieldset class="auth-fieldset">
                    <legend>Your published work (1&ndash;3 links) *</legend>
                    <?php for ($i = 1; $i <= 3; $i++): ?>
                        <div class="auth-field">
                            <label for="applyLink<?php echo $i; ?>">Link <?php echo $i; ?><?php echo $i === 1 ? ' *' : ' (optional)'; ?></label>
                            <input class="auth-input" id="applyLink<?php echo $i; ?>" name="link<?php echo $i; ?>" type="url" maxlength="500"
                                inputmode="url" autocapitalize="none" spellcheck="false" placeholder="https://"
                                value="<?php echo e($form['link' . $i]); ?>"<?php echo $i === 1 ? ' required' : ''; ?>>
                        </div>
                    <?php endfor; ?>
                </fieldset>

                <fieldset class="auth-fieldset">
                    <legend>Referee (optional)</legend>
                    <p class="auth-help">An editor or colleague who can confirm your work. Give both, or leave both empty.</p>
                    <div class="auth-field">
                        <label for="applyRefName">Their name</label>
                        <input class="auth-input" id="applyRefName" name="referee_name" type="text" maxlength="150" value="<?php echo e($form['referee_name']); ?>">
                    </div>
                    <div class="auth-field">
                        <label for="applyRefContact">How to contact them (email or phone)</label>
                        <input class="auth-input" id="applyRefContact" name="referee_contact" type="text" maxlength="200" value="<?php echo e($form['referee_contact']); ?>">
                    </div>
                </fieldset>

                <div class="auth-field">
                    <label for="applyNote">Short note (optional)</label>
                    <textarea class="auth-input" id="applyNote" name="note" rows="4" maxlength="1000" aria-describedby="applyNoteHelp"><?php echo e($form['note']); ?></textarea>
                    <small id="applyNoteHelp" class="auth-help">Anything that helps us check your work. Up to 1,000 characters.</small>
                </div>

                <button type="submit" class="auth-submit">Send my request</button>
            </form>
        <?php endif; ?>

        <div class="auth-links">
            <p><a href="dashboard.php">Back to your Dashboard</a></p>
        </div>
    </div>
</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
