<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$current_page = basename($_SERVER['SCRIPT_NAME'] ?? '');
$is_logged_in = isset($_SESSION['user_id']);
$is_admin = false;
$is_reviewer = false;

// This controls the navigation links only. Every page and action checks the role itself
// on the server (require_role() in backend/content.php).
if ($is_logged_in && function_exists('account_current')) {
    try {
        $header_account = account_current();
        $is_admin = $header_account && in_array($header_account['role'], ADMIN_PAGE_ROLES, true);
        $is_reviewer = $header_account && in_array($header_account['role'], REVIEWER_ROLES, true);
    } catch (Throwable $exception) {
        error_log('DiSSENT: header permission check unavailable.');
    }
}

// Visitors only see public pages; the rest need an account.
if ($is_logged_in) {
    $nav_links = array(
        'home.php' => 'Home',
        'about.php' => 'About',
        'media_center.php' => 'Media Centre',
        'publications.php' => 'Publications',
        'messaging.php' => 'Messaging',
        'reports.php' => 'Reports',
        'verification.php' => 'Verification',
        'dashboard.php' => 'Dashboard',
        'help.php' => 'Help',
        'contact_us.php' => 'Contact'
    );
} else {
    $nav_links = array(
        'home.php' => 'Home',
        'about.php' => 'About',
        'media_center.php' => 'Media Centre',
        'publications.php' => 'Publications',
        'verification.php' => 'Verification',
        'help.php' => 'Help',
        'contact_us.php' => 'Contact'
    );
}

if ($is_admin) {
    $nav_links['admin.php'] = 'Admin';
}

// Partner admins review reports; the super admin reviews verification requests there (phase 7).
if ($is_reviewer || $is_admin) {
    $nav_links['review.php'] = 'Review';
}

// Number of unread messages and message requests, shown on "Messaging".
$header_unread = 0;

if ($is_logged_in && function_exists('unread_message_counts')) {
    $header_unread = array_sum(unread_message_counts((int) $_SESSION['user_id']))
        + (function_exists('message_request_count') ? message_request_count((int) $_SESSION['user_id']) : 0);
}

$search_input = $_GET['q'] ?? '';
$header_search = is_string($search_input) ? $search_input : '';

$header_fullname = $_SESSION['fullname'] ?? 'My profile';
$header_picture = '';

// Name and picture from the database, so a new name or picture shows at once.
if ($is_logged_in && isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
    try {
        $header_stmt = mysqli_prepare($GLOBALS['conn'], 'SELECT fullname, profile_picture FROM users WHERE id = ? LIMIT 1');

        if ($header_stmt) {
            $header_user_id = (int) $_SESSION['user_id'];
            mysqli_stmt_bind_param($header_stmt, 'i', $header_user_id);
            mysqli_stmt_execute($header_stmt);
            $header_row = mysqli_fetch_assoc(mysqli_stmt_get_result($header_stmt));
            mysqli_stmt_close($header_stmt);

            if ($header_row) {
                $header_fullname = (string) $header_row['fullname'];
                $header_picture = (string) ($header_row['profile_picture'] ?? '');
            }
        }
    } catch (Throwable $exception) {
        error_log('DiSSENT: header profile details unavailable.');
    }
}

if (!is_string($header_fullname) || trim($header_fullname) === '') {
    $header_fullname = 'My profile';
}

$header_escape = static function ($value) {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};
?>

<a class="skip-link" href="#main-content">Skip to main content</a>

<link rel="icon" href="../favicon.ico?v=2" sizes="16x16 32x32 48x48" type="image/x-icon">
<script nonce="<?php echo defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : ''; ?>">document.documentElement.classList.add('has-js');</script>

<header id="siteHeader">

    <button
        type="button"
        class="nav-toggle"
        aria-label="Open menu"
        aria-expanded="false"
        aria-controls="siteMenu"
    >
        <span aria-hidden="true"></span>
        <span aria-hidden="true"></span>
        <span aria-hidden="true"></span>
    </button>

    <div class="logo">
        <a href="home.php" aria-label="DiSSENT home">
            DiSSENT
        </a>
    </div>

    <div class="site-menu" id="siteMenu">

        <div class="site-menu-top">
            <span class="site-menu-title" aria-hidden="true">DiSSENT</span>

            <button type="button" class="nav-close" aria-label="Close menu">
                <svg
                    viewBox="0 0 24 24"
                    width="22"
                    height="22"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    aria-hidden="true"
                    focusable="false"
                >
                    <path d="M6 6l12 12M18 6L6 18"></path>
                </svg>
            </button>
        </div>

        <nav id="primaryNavigation" aria-label="Main navigation">
            <ul>
                <?php foreach ($nav_links as $link => $label): ?>
                    <li>
                        <a
                            href="<?php echo $header_escape($link); ?>"
                            <?php if ($current_page === $link): ?>
                                class="active"
                                aria-current="page"
                            <?php endif; ?>
                        >
                            <?php echo $header_escape($label); ?>
                            <?php if ($link === 'messaging.php' && $header_unread > 0): ?>
                                <span class="nav-badge" id="navUnreadBadge"><?php echo (int) min($header_unread, 99); ?><span class="visually-hidden"> unread</span></span>
                            <?php endif; ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <div class="header-right" id="headerTools">

            <form
                action="publications.php"
                method="GET"
                class="header-search"
                role="search"
                aria-label="Search publications"
            >
                <input
                    type="search"
                    name="q"
                    aria-label="Search publications"
                    placeholder="Search publications..."
                    maxlength="255"
                    required
                    pattern=".*\S.*"
                    title="Enter a title, topic, organisation or author."
                    value="<?php echo $header_escape($header_search); ?>"
                >

                <button type="submit" aria-label="Search publications">
                    <svg
                        viewBox="0 0 24 24"
                        width="20"
                        height="20"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                        focusable="false"
                    >
                        <circle cx="10.5" cy="10.5" r="6.5"></circle>
                        <path d="m16 16 4.5 4.5"></path>
                    </svg>
                </button>
            </form>

            <details class="header-language-menu">
                <summary
                    aria-label="Website languages"
                    aria-controls="headerLanguageDropdown"
                >
                    <svg
                        viewBox="0 0 24 24"
                        width="23"
                        height="23"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.6"
                        aria-hidden="true"
                        focusable="false"
                    >
                        <circle cx="12" cy="12" r="9"></circle>
                        <ellipse cx="12" cy="12" rx="4" ry="9"></ellipse>
                        <path d="M3 12h18M5 6.5h14M5 17.5h14"></path>
                    </svg>
                </summary>

                <div
                    class="header-language-dropdown"
                    id="headerLanguageDropdown"
                >
                    <!-- Translation is planned (see README, Future Work). Only English works now. -->
                    <p>Translations coming soon</p>
                    <ul>
                        <li class="language-current"><span lang="en">English</span> <small>(current)</small></li>
                        <li class="language-soon" aria-disabled="true"><span lang="fa" dir="rtl">فارسی</span> <small>Farsi</small></li>
                        <li class="language-soon" aria-disabled="true"><span lang="ar" dir="rtl">العربية</span> <small>Arabic</small></li>
                        <li class="language-soon" aria-disabled="true"><span lang="fr">Français</span> <small>French</small></li>
                        <li class="language-soon" aria-disabled="true"><span lang="es">Español</span> <small>Spanish</small></li>
                        <li class="language-soon" aria-disabled="true"><span lang="de">Deutsch</span> <small>German</small></li>
                        <li class="language-soon" aria-disabled="true"><span lang="nl">Nederlands</span> <small>Dutch</small></li>
                    </ul>
                </div>
            </details>

            <?php if ($is_logged_in): ?>
                <!-- Small round picture (or first letter) with the name underneath; goes to My Profile. -->
                <a
                    href="profile.php"
                    class="login-btn header-account header-profile"
                    title="<?php echo $header_escape($header_fullname); ?>"
                    <?php if ($current_page === 'profile.php'): ?>aria-current="page"<?php endif; ?>
                >
                    <?php if (function_exists('avatar_small_html')): ?>
                        <?php echo avatar_small_html($header_fullname, $header_picture, 'header-avatar'); ?>
                    <?php endif; ?>
                    <span class="header-profile__name"><?php echo $header_escape($header_fullname); ?></span>
                </a>

                <a
                    href="settings.php"
                    class="login-btn header-settings"
                    <?php if ($current_page === 'settings.php'): ?>aria-current="page"<?php endif; ?>
                >
                    Settings
                </a>

                <a href="logout.php" class="login-btn header-logout">
                    Logout
                </a>
            <?php else: ?>
                <a href="login.php" class="login-btn header-account">
                    Login
                </a>

                <a href="register.php" class="login-btn header-register">
                    Create account
                </a>
            <?php endif; ?>

        </div>

    </div>
</header>

<div class="site-menu-backdrop" hidden></div>
