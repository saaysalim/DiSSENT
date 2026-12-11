<?php
/*
 * The link in an invite email (partner review workflow, step 4, 01/12/2026).
 *   Not logged in:  "Create an account" (register.php?invite=...) or "Log in, then open the link again".
 *   Logged in with the invited email (ordinary member or journalist): "Join <organisation>".
 * The token is checked again on every step; it works once and only until it expires.
 */
session_start();
require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/invites.php';
require_once __DIR__ . '/../backend/admin_tools.php';

$token = $_GET['token'] ?? ($_POST['token'] ?? '');
$token = is_string($token) ? $token : '';

$invite = null;
$account = null;
$problem = '';
$done = '';

try {
    $invite = invite_find($token);
    $account = isset($_SESSION['user_id']) ? account_current() : null;
} catch (Throwable $error) {
    error_log('DiSSENT: invite lookup failed: ' . get_class($error));
    $problem = 'This page is temporarily unavailable. Please try again later.';
}

if ($problem === '' && !$invite) {
    $problem = 'This invite link is not valid any more. It may have been used already, withdrawn, or it is older than ' . INVITE_DAYS . ' days. Please ask the person who invited you for a new one.';
}

$same_email = false;
if ($invite && $account) {
    $stmt = mysqli_prepare($conn, 'SELECT email FROM users WHERE id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $account['id']);
    mysqli_stmt_execute($stmt);
    $own_email = (string) (mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? '');
    mysqli_stmt_close($stmt);
    $same_email = strtolower($own_email) === strtolower($invite['email']);
}

if ($invite && $account && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();

    if (!$same_email || !in_array($account['role'], INVITE_JOIN_ROLES, true)) {
        $problem = 'This account cannot accept this invite.';
    } else {
        try {
            mysqli_begin_transaction($conn);
            $ok = invite_redeem($token, $account['id']);
            if ($ok) {
                admin_audit($account['id'], 'Invite accepted', array(
                    'organisation_id' => $invite['organisation_id'], 'target_type' => 'invite', 'target_id' => $invite['id'], 'details' => 'existing member',
                ));
            }
            mysqli_commit($conn);
            $done = $ok
                ? 'You joined ' . $invite['organisation_name'] . '. Your reports now go to ' . $invite['organisation_name'] . '\'s partner admins for review.'
                : '';
            if (!$ok) {
                $problem = 'This invite link is not valid any more. Please ask for a new one.';
            }
            $invite = $ok ? $invite : null;
        } catch (Throwable $error) {
            mysqli_rollback($conn);
            error_log('DiSSENT: invite redeem failed: ' . get_class($error));
            $problem = 'The invite could not be accepted. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="referrer" content="no-referrer">
    <title>Invite - DiSSENT</title>
    <meta name="description" content="Accept an invite to join a partner organisation on DiSSENT.">
    <link rel="stylesheet" href="../assets/css/base.css?v=13">
    <link rel="stylesheet" href="../assets/css/auth.css?v=8">
</head>
<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main class="auth-section" id="main-content" tabindex="-1" aria-labelledby="inviteHeading">
    <div class="auth-card">
        <?php if ($done !== ''): ?>
            <h1 id="inviteHeading">Welcome to <?php echo e($invite['organisation_name']); ?></h1>
            <p class="auth-intro" role="status"><?php echo e($done); ?></p>
            <div class="auth-form">
                <a class="auth-submit" href="reports.php">Submit a report</a>
                <a class="auth-submit auth-submit--secondary" href="dashboard.php">Go to your Dashboard</a>
            </div>
        <?php elseif ($problem !== ''): ?>
            <h1 id="inviteHeading">Invite</h1>
            <p class="auth-intro" role="alert"><?php echo e($problem); ?></p>
            <div class="auth-form">
                <a class="auth-submit" href="home.php">Go to the Home page</a>
            </div>
        <?php elseif (!$account): ?>
            <h1 id="inviteHeading">Join <?php echo e($invite['organisation_name']); ?></h1>
            <p class="auth-intro">
                You were invited to join <?php echo e($invite['organisation_name']); ?> on DiSSENT as a journalist,
                with the email address <strong><?php echo e($invite['email']); ?></strong>.
                This link works once, until <?php echo e(admin_time($invite['expires_at'])); ?>.
            </p>
            <div class="auth-form">
                <a class="auth-submit" href="register.php?invite=<?php echo e($token); ?>">Create my account and join</a>
            </div>
            <div class="auth-links">
                <p>Already have a DiSSENT account with this email address? <a href="login.php">Log in</a>, then open the link in the invite email again.</p>
            </div>
        <?php elseif (!$same_email): ?>
            <h1 id="inviteHeading">This invite is for another email address</h1>
            <p class="auth-intro">
                The invite was sent to a different email address than the one of the account you are logged in with.
                Log out, then open the link again and log in or register with the invited address.
            </p>
            <div class="auth-form">
                <a class="auth-submit" href="logout.php">Log out</a>
            </div>
        <?php elseif (!in_array($account['role'], INVITE_JOIN_ROLES, true)): ?>
            <h1 id="inviteHeading">This account cannot join as a journalist</h1>
            <p class="auth-intro">Administrator accounts cannot accept a journalist invite. Please contact the DiSSENT team.</p>
        <?php else: ?>
            <h1 id="inviteHeading">Join <?php echo e($invite['organisation_name']); ?></h1>
            <p class="auth-intro">
                Join <?php echo e($invite['organisation_name']); ?> as a journalist? Your future reports will then be
                reviewed by <?php echo e($invite['organisation_name']); ?>&rsquo;s partner admins.
                <?php if ($account['role'] === 'journalist' && $account['organisation_name']): ?>
                    You will leave <?php echo e($account['organisation_name']); ?>.
                <?php elseif ($account['role'] === 'independent_journalist'): ?>
                    You will then be shown as a journalist of <?php echo e($invite['organisation_name']); ?>, no longer as an independent journalist.
                <?php endif; ?>
            </p>
            <form method="POST" action="invite.php" class="auth-form">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="token" value="<?php echo e($token); ?>">
                <button type="submit" class="auth-submit">Join <?php echo e($invite['organisation_name']); ?></button>
            </form>
        <?php endif; ?>
    </div>
</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
