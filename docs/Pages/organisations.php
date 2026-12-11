<?php
/*
 * Organisations and partner admins (super admin only, 01/12/2026).
 * The super admin adds partner organisations and their partner admins. It does not
 * review reports: that is done by the partner admins on review.php.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../backend/db.php';
require_once __DIR__ . '/../backend/content.php';
require_once __DIR__ . '/../backend/organisations.php';
require_once __DIR__ . '/../backend/admin_tools.php';

$account = require_role(ADMIN_PAGE_ROLES);

$result = $_SESSION['organisations_notice'] ?? null;
unset($_SESSION['organisations_notice']);
$form = array('organisation_id' => 0, 'fullname' => '', 'email' => '', 'name' => '');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $text = function ($key) {
        return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    };

    try {
        if ($action === 'add_organisation') {
            $result = organisation_create($text('name'));
            $form['name'] = $text('name');
        } elseif ($action === 'add_admin') {
            $result = partner_admin_add((int) $text('organisation_id'), $text('fullname'), $text('email'));
            $form = array('organisation_id' => (int) $text('organisation_id'), 'fullname' => $text('fullname'), 'email' => $text('email'), 'name' => '');
        } elseif ($action === 'remove_admin') {
            $result = partner_admin_remove((int) $text('user_id'));
        } else {
            $result = array(false, 'Unknown action.');
        }
    } catch (Throwable $error) {
        error_log('DiSSENT: organisations action failed: ' . get_class($error));
        $result = array(false, 'This could not be saved. Please try again.');
    }

    if ($result[0]) {
        // Audit log: who did what and when (only when something changed).
        $audit_actions = array('add_organisation' => 'Organisation added', 'add_admin' => 'Partner admin added', 'remove_admin' => 'Partner admin removed');
        if (isset($result[2], $audit_actions[$action])) {
            try {
                admin_audit($account['id'], $audit_actions[$action], $result[2]);
            } catch (Throwable $error) {
                error_log('DiSSENT: audit log write failed for ' . $action);
            }
        }
        $_SESSION['organisations_notice'] = array($result[0], $result[1]);
        header('Location: organisations.php', true, 303);
        exit();
    }
}

$organisations = array();
$load_failed = false;
try {
    $organisations = organisations_overview();
} catch (Throwable $error) {
    $load_failed = true;
    error_log('DiSSENT: organisations could not be loaded.');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Organisations - DiSSENT</title>
    <meta name="description" content="The DiSSENT super admin manages partner organisations and their partner admins.">

    <link rel="stylesheet" href="../assets/css/base.css?v=10">
    <link rel="stylesheet" href="../assets/css/admin.css?v=14">
</head>

<body>

<?php include __DIR__ . '/../includes/header.php'; ?>

<main id="main-content" tabindex="-1">

<section class="page-hero page-hero--compact" aria-labelledby="organisationsHeading">
    <h1 id="organisationsHeading">Organisations and partner admins</h1>
    <p>Partner admins review the reports of their organisation&rsquo;s journalists and the shared queue, and invite journalists.</p>
</section>

<div class="review-page">

    <p class="report-navigation"><a href="admin.php">&larr; Back to Site Administration</a></p>

    <?php if (is_array($result) && count($result) === 2): ?>
        <div class="notice notice--<?php echo $result[0] ? 'success' : 'error'; ?>" role="<?php echo $result[0] ? 'status' : 'alert'; ?>"><?php echo e($result[1]); ?></div>
    <?php endif; ?>

    <?php if ($load_failed): ?>
        <div class="notice notice--error" role="alert">Organisations could not be loaded. Has the migration 2026-12-01_partner_review.sql been run?</div>
    <?php else: ?>

        <h2>Organisations</h2>

        <?php if (!$organisations): ?>
            <div class="review-card"><p>No organisations yet.</p></div>
        <?php endif; ?>

        <?php foreach ($organisations as $organisation): ?>
            <article class="review-card org-card">
                <h3><?php echo e($organisation['name']); ?></h3>
                <p><?php echo (int) $organisation['journalists']; ?> journalist(s) &middot; <?php echo count($organisation['admins']); ?> partner admin(s)</p>

                <?php if ($organisation['admins']): ?>
                    <ul class="org-admins">
                        <?php foreach ($organisation['admins'] as $admin): ?>
                            <li>
                                <span><strong><?php echo e($admin['fullname']); ?></strong> <small><?php echo e($admin['email']); ?></small></span>
                                <form method="POST" action="organisations.php">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="action" value="remove_admin">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $admin['id']; ?>">
                                    <div class="review-buttons">
                                        <button type="submit" class="review-button review-reject">Remove as partner admin</button>
                                    </div>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p>No partner admin yet, so nobody can review this organisation&rsquo;s reports.</p>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>

        <h2 id="addAdminHeading">Add a partner admin</h2>
        <form method="POST" action="organisations.php" class="review-form review-card" aria-labelledby="addAdminHeading">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="add_admin">

            <label for="adminOrganisation">Organisation</label>
            <select id="adminOrganisation" name="organisation_id" required>
                <option value="">Choose an organisation</option>
                <?php foreach ($organisations as $organisation): ?>
                    <option value="<?php echo (int) $organisation['id']; ?>"<?php echo (int) $form['organisation_id'] === (int) $organisation['id'] ? ' selected' : ''; ?>><?php echo e($organisation['name']); ?></option>
                <?php endforeach; ?>
            </select>

            <label for="adminName">Full name</label>
            <input type="text" id="adminName" name="fullname" maxlength="255" autocomplete="off" value="<?php echo e($form['fullname']); ?>">

            <label for="adminEmail">Email address</label>
            <input type="email" id="adminEmail" name="email" required maxlength="255" autocomplete="off" value="<?php echo e($form['email']); ?>">
            <small>A new account gets an email to choose its own password. An existing member keeps their password and becomes partner admin.</small>

            <div class="review-buttons">
                <button type="submit" class="review-button review-approve">Add partner admin</button>
            </div>
        </form>

        <h2 id="addOrganisationHeading">Add an organisation</h2>
        <form method="POST" action="organisations.php" class="review-form review-card" aria-labelledby="addOrganisationHeading">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="add_organisation">

            <label for="organisationName">Organisation name</label>
            <input type="text" id="organisationName" name="name" required maxlength="120" value="<?php echo e($form['name']); ?>">

            <div class="review-buttons">
                <button type="submit" class="review-button review-approve">Add organisation</button>
            </div>
        </form>

    <?php endif; ?>
</div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

</body>
</html>
