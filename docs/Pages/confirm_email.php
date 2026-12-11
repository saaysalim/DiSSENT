<?php
/*
 * Email confirmation (phase 7, 10/12/2026).
 *   GET  ?token=...    the link in the "Confirm your email address" email: confirms the address.
 *   POST action=resend "Resend link" (logged in, not yet confirmed): emails a new link and goes
 *                      back to the page it was pressed on.
 * Logic in backend/email_confirm.php.
 */
session_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/email_confirm.php';

// Pages that show the "Please confirm your email" box and may be returned to.
$return_pages = array('reports.php', 'messaging.php', 'dashboard.php', 'apply_verification.php', 'confirm_email.php');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_login();
    verify_csrf();

    $return = is_string($_POST['return'] ?? null) && in_array($_POST['return'], $return_pages, true) ? $_POST['return'] : 'dashboard.php';
    try {
        $account = account_current();
        $result = $account ? email_confirm_resend($account) : array(false, 'Please log in again.');
    } catch (Throwable $error) {
        error_log('DiSSENT: confirmation resend failed: ' . get_class($error));
        $result = array(false, 'The link could not be sent. Please try again later.');
    }
    $_SESSION['confirm_notice'] = array($result[0], $result[1]);
    header('Location: ' . $return . '#confirmEmail', true, 303);
    exit();
}

$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$state = 'no_token';
$account = null;

try {
    if ($token !== '') {
        $state = email_confirm_use($token) > 0 ? 'confirmed' : 'invalid';
    }
    $account = isset($_SESSION['user_id']) ? account_current() : null;
} catch (Throwable $error) {
    error_log('DiSSENT: email confirmation failed: ' . get_class($error));
    $state = 'error';
}

// A link that was already used, while the logged-in account is confirmed: say so plainly.
if ($state === 'invalid' && $account && $account['email_confirmed']) {
    $state = 'already';
}
if ($state === 'no_token' && $account && $account['email_confirmed']) {
    $state = 'already';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Confirm your email - DiSSENT</title>
    <meta name="description" content="Confirm the email address of your DiSSENT account.">
    <link rel="stylesheet" href="../assets/css/base.css?v=10">
    <link rel="stylesheet" href="../assets/css/auth.css?v=8">
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main class="auth-section" id="main-content" tabindex="-1" aria-labelledby="confirmHeading">
    <div class="auth-card">
        <?php if ($state === 'confirmed' || $state === 'already'): ?>
            <h1 id="confirmHeading"><?php echo $state === 'confirmed' ? 'Email address confirmed' : 'Your email is already confirmed'; ?></h1>
            <p class="auth-intro" role="status">
                Thank you. You can now submit reports and send message requests.
                Independent journalists can also apply to be verified.
            </p>
            <div class="auth-form">
                <?php if ($account): ?>
                    <a class="auth-submit" href="dashboard.php">Go to your Dashboard</a>
                    <a class="auth-submit auth-submit--secondary" href="reports.php">Submit a report</a>
                <?php else: ?>
                    <a class="auth-submit" href="login.php">Log in</a>
                <?php endif; ?>
            </div>
        <?php elseif ($state === 'error'): ?>
            <h1 id="confirmHeading">Confirm your email</h1>
            <p class="auth-intro" role="alert">This page is temporarily unavailable. Please try again later.</p>
        <?php else: ?>
            <h1 id="confirmHeading">Confirm your email</h1>
            <?php if ($state === 'invalid'): ?>
                <p class="auth-intro" role="alert">
                    This confirmation link is not valid any more. It may have been used already, replaced by a newer
                    link, or it is older than <?php echo (int) EMAIL_CONFIRM_HOURS; ?> hours.
                </p>
            <?php else: ?>
                <p class="auth-intro">Open the link in the &ldquo;Confirm your email address&rdquo; email we sent you.</p>
            <?php endif; ?>
            <?php if ($account): ?>
                <?php echo email_confirm_notice_html('submit reports and send message requests', 'confirm_email.php'); ?>
            <?php else: ?>
                <div class="auth-links">
                    <p><a href="login.php">Log in</a>, then press &ldquo;Resend link&rdquo; to get a new link.</p>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
