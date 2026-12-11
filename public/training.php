<?php

require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/public_website.php';
require_once __DIR__ . '/../includes/menu_manager.php';
require_once __DIR__ . '/../includes/public_forms.php';

$settings = getPublicWebsiteSettings($pdo);
$baseUrl = $config['base_url'];
$phoneNumber = $settings['contact_phone'] !== ''
    ? $settings['contact_phone']
    : '1-800-555-5555';
require_once __DIR__.'/../includes/sidebar_manager.php';
$bannerImage = $baseUrl . '/public/assets/images/contact-banner.jpg';
$websiteCssPath = __DIR__ . '/assets/css/website.css';
$websiteCssVersion = is_file($websiteCssPath) ? filemtime($websiteCssPath) : time();
$contactCssPath = __DIR__ . '/assets/css/contact.css';
$contactCssVersion = is_file($contactCssPath) ? filemtime($contactCssPath) : time();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Contact <?= e($settings['site_name']) ?>">
    <title>Training | <?= e($settings['site_name']) ?></title>
    <link rel="stylesheet" href="<?= e($baseUrl) ?>/public/assets/css/website.css?v=<?= (int)$websiteCssVersion ?>">
    <link rel="stylesheet" href="<?= e($baseUrl) ?>/public/assets/css/contact.css?v=<?= (int)$contactCssVersion ?>">
<link rel="icon" type="image/svg+xml" href="<?=e($config['base_url'])?>/assets/images/favicons/public-favicon.svg">
    <link rel="stylesheet" href="<?= e($baseUrl) ?>/public/assets/css/menu-manager.css">
    <link rel="stylesheet" href="<?= e($baseUrl) ?>/public/assets/css/training.css?v=<?= (int)filemtime(__DIR__ . '/assets/css/training.css') ?>">
</head>
<body class="contact-page training-page">
    <header class="public-header">
        <div class="site-container header-inner">
            <a class="brand" href="<?= e($baseUrl) ?>/public/index.php">
                <?php if ($settings['logo_url'] !== ''): ?>
                    <img src="<?= e($settings['logo_url']) ?>" alt="<?= e($settings['site_name']) ?>">
                <?php else: ?>
                    <span class="brand-mark">
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <circle cx="12" cy="8" r="4"></circle>
                            <path d="M4 21c0-4.2 3.4-7 8-7s8 2.8 8 7"></path>
                        </svg>
                    </span>
                <?php endif; ?>
                <span class="brand-copy">
                    <strong><?= e($settings['site_name']) ?></strong>
                    <small><?= e($settings['tagline']) ?></small>
                </span>
            </a>
            <div class="header-actions">
                <a class="header-phone" href="tel:<?= e($phoneNumber) ?>"><?= e($phoneNumber) ?></a><?= mmPublic($pdo, 'header_mini_nav', $baseUrl) ?? '' ?></div>
        </div>
    </header>

    <nav class="public-nav" aria-label="Main navigation">
        <div class="site-container nav-inner"><?= mmPublic($pdo, 'main_menu', $baseUrl) ?? '' ?></div>
    </nav>

    <main>
        <section class="contact-content">
            <div class="site-container training-content">
                <div class="training-shortcodes">
                    <?php ob_start(); ?>
                    [widget=test_widget_2]
                    <?php echo renderPublicShortcodes($pdo, ob_get_clean()); ?>
                </div>
                <?php $trainingSidebar = smPublic($pdo, 'training'); ?>
                <?php if (trim($trainingSidebar) !== ''): ?>
                    <aside class="training-sidebar"><?= $trainingSidebar ?></aside>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <footer class="public-footer">
        <div class="site-container footer-main">
            <div class="footer-about">
                <strong>About</strong>
                <p>Finding members is easy with <?= e($settings['site_name']) ?>. Easily connect with members in your area. For members, our website is a powerful tool for attracting more customers.</p>
                <?php if ($settings['contact_email'] !== ''): ?>
                    <a class="footer-email" href="mailto:<?= e($settings['contact_email']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="m4 7 8 6 8-6"></path></svg></a>
                <?php else: ?>
                    <a class="footer-email" href="#contact"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="m4 7 8 6 8-6"></path></svg></a>
                <?php endif; ?>
            </div>
            <?= mmPublic($pdo, 'footer_menu', $baseUrl) ?? '' ?>
            <a class="footer-join-button" href="<?= e($baseUrl) ?>/public/membership.php"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><circle cx="12" cy="12" r="4"></circle></svg> Members – Join Today</a>
        </div>
        <div class="footer-bottom">
            <div class="site-container">
                <span>&copy; <?= date('Y') ?> <?= e($settings['site_name']) ?>. All Rights Reserved.</span>
                <span><a href="#terms">Terms of Use</a><i>|</i><a href="#privacy">Privacy Policy</a></span>
            </div>
        </div>
    </footer>
</body>
</html>
