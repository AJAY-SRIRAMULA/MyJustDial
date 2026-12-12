<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/member_forms.php';
require_once __DIR__ . '/../../includes/form_fields.php';
require_once __DIR__ . '/../../includes/recaptcha.php';
require_once __DIR__ . '/../../includes/custom_components.php';

require_once __DIR__ . '/../../includes/membership_runtime.php';
require_once __DIR__ . '/../../includes/post_publishing.php';
$isAdminPreview = !empty($_SESSION['admin_id']) && isset($_GET['admin_member']);
if (empty($_SESSION['member_id']) && !$isAdminPreview) {
    redirect('/public/login.php');
}
$memberId = $isAdminPreview ? (int)$_GET['admin_member'] : (int)$_SESSION['member_id'];
$memberQuery = $pdo->prepare(
    'SELECT u.*, s.subscription_name
     FROM users_data u
     LEFT JOIN subscription_types s ON s.subscription_id = u.subscription_id
     WHERE u.user_id = ? LIMIT 1'
);
$memberQuery->execute([$memberId]);
$member = $memberQuery->fetch();

if (!$member || (!$isAdminPreview && ((int)$member['user_id'] !== (int)$_SESSION['member_id'] || !isActiveMemberRecord($member['active'])))) {
    unset($_SESSION['member_id'], $_SESSION['member_email'], $_SESSION['member_name'], $_SESSION['is_impersonating']);
    if (!empty($_SESSION['admin_impersonation']['admin_id'])) {
        $_SESSION['admin_id'] = (int) $_SESSION['admin_impersonation']['admin_id'];
        $_SESSION['admin_name'] = (string) ($_SESSION['admin_impersonation']['admin_name'] ?? '');
        unset($_SESSION['admin_impersonation']);
        session_regenerate_id(true);
        redirect('/admin/search-members.php');
    }
    redirect('/public/login.php');
}

$section = $section ?? 'home';
$sectionTitles = [
    'home' => 'My Dashboard',
    'contact' => 'Contact Details',
    'profile' => 'Profile Photo',
    'listing' => 'Listing Details',
    'about' => 'About Me'
];
$pageTitle = $sectionTitles[$section] ?? 'My Dashboard';
$memberName = trim($member['first_name'] . ' ' . $member['last_name']);
$profileImage = memberFieldValue($pdo, $member, 'profile_photo');
$member['profile_photo_url'] = $profileImage;
$member['profile_logo_url'] = memberFieldValue($pdo, $member, 'profile_logo');
$progress = 75;
$member['dashboard_settings'] = membershipDashboardSettings($pdo, (int)$member['subscription_id']);
$member['photo_permissions'] = membershipPhotoPermissions($member['dashboard_settings']);
if (!membershipAccountSectionEnabled($member['dashboard_settings'], $section)) redirect('/public/account/home.php' . ($isAdminPreview ? '?admin_member=' . $memberId : ''));
if ($section === 'profile' && !in_array(true, $member['photo_permissions'], true)) redirect('/public/account/home.php' . ($isAdminPreview ? '?admin_member=' . $memberId : ''));

function memberAccountHeader(array $member, string $section, array $config, bool $isAdminPreview): void
{
    global $pdo;
    require_once __DIR__.'/../../includes/menu_manager.php';
    $base = $config['base_url'];
    $accountMenu = mmPublic($pdo, 'member_account_menu', $base);
    $reviewCount = $pdo->prepare('SELECT COUNT(*) FROM users_reviews WHERE user_id=? AND review_status=0');
    $reviewCount->execute([(int)$member['user_id']]);
    $pendingReviews = (int)$reviewCount->fetchColumn();
    $links = [
        'home' => $base . '/public/account/home.php',
        'contact' => $base . '/public/account/contact.php',
        'profile' => $base . '/public/account/profile.php',
        'listing' => $base . '/public/account/listing.php',
        'about' => $base . '/public/account/about.php'
    ];
    $memberName = trim((string)$member['first_name'] . ' ' . (string)$member['last_name']);
    $publicListingUrl = $base . '/public/member.php?id=' . (int)$member['user_id'];
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= e($section === 'home' ? 'My Dashboard' : ucwords($section)) ?> | Brilliant Directories Demo</title>
        <link rel="stylesheet" href="<?= e($base) ?>/public/assets/css/website.css">
        <link rel="stylesheet" href="<?= e($base) ?>/public/assets/css/member-account.css">
        <link rel="stylesheet" href="https://cdn.ckeditor.com/ckeditor5/48.5.1/ckeditor5.css">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.min.css">
        <?php if ($section === 'posts'): ?><link rel="stylesheet" href="<?= e($base) ?>/public/assets/css/member-posts.css"><?php endif; ?>
        <?php if (in_array($section, ['leads','reviews'], true)): ?><link rel="stylesheet" href="<?= e($base) ?>/public/assets/css/account-leads.css"><?php endif; ?>
        <?php if ($section === 'reviews'): ?><link rel="stylesheet" href="<?= e($base) ?>/public/assets/css/account-reviews.css"><?php endif; ?>
    </head>
    <body class="member-account-body">
    <?php $accountFlash = getFlash(); ?>
    <?php if (!empty($_SESSION['is_impersonating'])): ?>
        <div class="impersonation-bar">You are viewing this website as a member.
            <form method="post" action="<?= e($base) ?>/admin/return-to-admin.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <button type="submit">Return to Admin Panel</button>
            </form>
        </div>
    <?php elseif ($isAdminPreview): ?>
        <div class="impersonation-bar">Administrator preview of this member account. <a href="<?= e($base) ?>/admin/search-members.php">Return to Search Members</a></div>
    <?php endif; ?>
    <header class="member-site-header">
        <a class="member-brand" href="<?= e($base) ?>/public/index.php"><span class="member-brand-icon"><i class="fa fa-user-o"></i></span><span><strong>Brilliant Directories Demo</strong><small>The All-In-One Business Search Directory Theme</small></span></a>
        <details class="member-welcome-menu">
            <summary><span class="member-welcome-avatar" data-account-logo><?php if (!empty($member['profile_logo_url'])): ?><img src="<?= e($member['profile_logo_url']) ?>" alt=""><?php else: ?><i class="fa fa-user"></i><?php endif; ?></span> Welcome, <?= e((string)$member['first_name']) ?> <i class="fa fa-angle-down"></i></summary>
            <div class="member-welcome-dropdown">
                <?php if (!empty($member['profile_logo_url'])): ?><img data-account-dropdown-logo class="member-dropdown-avatar" src="<?= e($member['profile_logo_url']) ?>" alt="Profile logo"><?php else: ?><span data-account-dropdown-logo class="member-dropdown-avatar member-avatar-placeholder"><i class="fa fa-user"></i></span><?php endif; ?>
                <strong><?= e($memberName) ?></strong>
                <small>Status: <b>Active</b></small>
                <small>Plan: <b><?= e((string)($member['subscription_name'] ?? 'Membership')) ?></b></small>
                <div><a href="<?= e($publicListingUrl) ?>">View Listing</a><a href="<?= e($links['home']) ?>">Dashboard</a></div>
                <a class="member-dropdown-logout" href="<?= e($base) ?>/public/login.php?logout=1">Logout</a>
            </div>
        </details>
    </header>
    <nav class="member-top-nav"><a href="<?= e($base) ?>/public/index.php">Home</a><a href="<?= e($base) ?>/public/search.php">Search Directory</a><a href="<?= e($base) ?>/public/index.php#how-it-works">How It Works</a><a href="<?= e($base) ?>/public/index.php#blog">Website Blog</a></nav>
    <div class="member-account-layout">
        <aside class="member-account-sidebar">
            <div class="member-profile-card">
                <strong><?= e($memberName) ?></strong>
                <?php if (!empty($member['profile_photo_url'])): ?><img data-account-photo class="member-profile-avatar" src="<?= e($member['profile_photo_url']) ?>" alt="Profile photo"><?php else: ?><span data-account-photo class="member-profile-avatar"><i class="fa fa-user"></i></span><?php endif; ?>
                <a class="view-public-listing" href="<?= e($publicListingUrl) ?>">View Public Listing <i class="fa fa-external-link"></i></a>
                <b>Member ID #<?= (int)$member['user_id'] ?></b>
                <small>Plan: <?= e((string)($member['subscription_name'] ?? 'Membership')) ?></small>
                <a class="change-plan" href="<?= e($base) ?>/public/membership.php?change=1">Change Membership Plan</a>
            </div>
            <a href="<?= e($links['home']) ?>" class="<?= $section === 'home' ? 'selected' : '' ?>"><i class="fa fa-home"></i> My Dashboard</a>
            <details class="member-sidebar-group"<?= in_array($section, ['leads','reviews'], true) ? '' : ' open' ?>><summary><i class="fa fa-id-card"></i> Manage Listing <i class="fa fa-caret-down member-sidebar-caret"></i></summary>
                <a href="<?= e($links['contact']) ?>" class="<?= $section === 'contact' ? 'selected' : '' ?>">– Contact Details</a>
                <?php if (in_array(true, $member['photo_permissions'], true)): ?><a href="<?= e($links['profile']) ?>" class="<?= $section === 'profile' ? 'selected' : '' ?>">– Profile Photo</a><?php endif; ?>
                <?php if (membershipAccountSectionEnabled($member['dashboard_settings'], 'listing')): ?><a href="<?= e($links['listing']) ?>" class="<?= $section === 'listing' ? 'selected' : '' ?>">– Listing Details</a><?php endif; ?>
                <?php if (membershipAccountSectionEnabled($member['dashboard_settings'], 'about')): ?><a href="<?= e($links['about']) ?>" class="<?= $section === 'about' ? 'selected' : '' ?>">– About Me</a><?php endif; ?>
            </details>
            <a href="<?= e($base) ?>/public/account/leads.php<?= $isAdminPreview ? '?admin_member=' . (int)$member['user_id'] : '' ?>"><i class="fa fa-check-square-o"></i> Manage Leads</a>
            <a href="<?= e($base) ?>/public/account/reviews.php<?= $isAdminPreview ? '?admin_member=' . (int)$member['user_id'] : '' ?>"><i class="fa fa-star-o"></i> Manage Reviews<?php if ($pendingReviews): ?> <span class="member-sidebar-count"><?= $pendingReviews ?></span><?php endif; ?></a>
            <details class="member-sidebar-group"><summary><i class="fa fa-bookmark"></i> My Favorites <i class="fa fa-caret-down member-sidebar-caret"></i></summary><a href="<?= e($base) ?>/public/search.php">Browse Directory</a></details>
            <?php foreach(memberPostTypes($pdo,$member) as $pt): if(!$pt['post']) continue; $postRoute=memberPostTypeUrl($pt,'view',$isAdminPreview?['admin_member'=>(int)$member['user_id']]:[]); ?>
            <a href="<?= e($base . $postRoute) ?>"><i class="fa fa-<?= $pt['system_name']==='event'?'calendar':'pencil' ?>"></i> <?= e($pt['label']) ?> <span class="member-sidebar-count"><?= (int)$pt['count'] ?></span></a>
            <?php endforeach; ?>
            <details class="member-sidebar-group"><summary><i class="fa fa-cog"></i> Account <i class="fa fa-caret-down member-sidebar-caret"></i></summary><?php if ($accountMenu !== null): ?><?= $accountMenu ?><?php else: ?><a href="<?= e($links['contact']) ?>">Account Details</a><a href="<?= e($base) ?>/public/login.php?logout=1">Logout</a><?php endif; ?></details>
        </aside>
        <main class="member-account-main">
            <?php if ($accountFlash): ?><div class="member-account-alert <?= e($accountFlash['type']) ?>"><?= e($accountFlash['message']) ?></div><?php endif; ?>
<?php if (!in_array($section,['membership','posts','leads','reviews'],true) && membershipDashboardEnabled($member['dashboard_settings'], 'show_dashboard_steps')): ?>
            <div class="member-section-tabs">
                <a class="<?= $section === 'contact' ? 'active' : 'complete' ?>" href="<?= e($links['contact']) ?>"><i class="fa fa-check-circle-o"></i> Contact Details</a>
                <?php if (in_array(true, $member['photo_permissions'], true)): ?><a class="<?= $section === 'profile' ? 'active' : 'pending' ?>" href="<?= e($links['profile']) ?>"><i class="fa fa-picture-o"></i> Profile Photo</a><?php endif; ?>
                <?php if (membershipAccountSectionEnabled($member['dashboard_settings'], 'listing')): ?><a class="<?= $section === 'listing' ? 'active' : 'complete' ?>" href="<?= e($links['listing']) ?>"><i class="fa fa-check-circle-o"></i> Listing Details</a><?php endif; ?>
                <?php if (membershipAccountSectionEnabled($member['dashboard_settings'], 'about')): ?><a class="<?= $section === 'about' ? 'active' : 'pending' ?>" href="<?= e($links['about']) ?>"><i class="fa fa-exclamation-circle"></i> About Me</a><?php endif; ?>
            </div>
            <?php endif; ?>
    <?php
}

function memberAccountFooter(array $config): void
{
    ?>
        </main>
    </div>
    <footer class="member-account-footer">
        <div><strong>About</strong><p>Finding members is easy with Brilliant Directories Demo. Easily connect with members in your area. For members, our website is a powerful tool for attracting more customers.</p><a class="member-footer-email" href="#contact"><i class="fa fa-envelope-o"></i></a></div>
        <div><strong>Website</strong><a href="<?= e($config['base_url']) ?>/public/index.php#how-it-works">How It Works</a><a href="<?= e($config['base_url']) ?>/public/index.php#contact">Contact Us</a></div>
        <div><strong>Search</strong><a href="<?= e($config['base_url']) ?>/public/search.php">Browse Directory</a><a href="<?= e($config['base_url']) ?>/public/search.php">Search by Category</a></div>
        <div><strong>Support</strong><a href="<?= e($config['base_url']) ?>/public/login.php">Member Login</a><a href="<?= e($config['base_url']) ?>/public/login.php">Reset Password</a></div>
        <a class="member-footer-join" href="<?= e($config['base_url']) ?>/public/membership.php"><i class="fa fa-plus-circle"></i> Members – Join Today</a>
        <small>© <?= date('Y') ?> Brilliant Directories Demo &nbsp; All Rights Reserved &nbsp; Terms of Use &nbsp; Privacy Policy</small>
    </footer>
    </body>
    </html>
    <?php
}

require_once __DIR__ . '/../../includes/member_form_renderer.php';
