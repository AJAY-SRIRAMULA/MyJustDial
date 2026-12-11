<?php
$section = 'home';
require __DIR__ . '/_bootstrap.php';

$dashboardSettings = $member['dashboard_settings'];
$show = static fn(string $key): bool => membershipDashboardEnabled($dashboardSettings, $key);
$completionFields = ['first_name', 'last_name', 'email', 'phone_number', 'company', 'city', 'website', 'about_me'];
$completedFields = 0;
foreach ($completionFields as $completionField) {
    if (trim((string)($member[$completionField] ?? '')) !== '') {
        $completedFields++;
    }
}
if ($profileImage !== '') {
    $completedFields++;
}
$progress = (int)round(($completedFields / (count($completionFields) + 1)) * 100);
$publicListingUrl = $config['base_url'] . '/public/member.php?id=' . (int)$member['user_id'];
$qrImageUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&margin=8&data=' . rawurlencode($publicListingUrl);
$badgeImageUrl = $config['base_url'] . '/public/assets/images/memberbadge.svg';
$badgeCode = '<a href="' . $publicListingUrl . '" target="_blank" rel="noopener"><img src="' . $badgeImageUrl . '" alt="Find me on Brilliant Directories Demo" width="180"></a>';
$joinedDate = !empty($member['signup_date']) ? DateTime::createFromFormat('YmdHis', (string)$member['signup_date']) : false;

memberAccountHeader($member, $section, $config, $isAdminPreview);
?>
<h1 class="member-account-title"><i class="fa fa-home"></i> My Dashboard</h1>

<?php if ($show('show_dashboard_progress_bar')): ?>
    <section class="member-progress-card">
        <div>Your listing is <?= $progress ?>% Complete</div>
        <div class="member-progress"><span style="width:<?= $progress ?>%"><?= $progress ?>%</span></div>
    </section>
<?php endif; ?>

<?php if ($show('show_dashboard_manage_listing') || $show('show_dashboard_account_details') || $show('show_dashboard_qr_code') || $show('show_dashboard_transaction_history')): ?>
    <div class="member-dashboard-cards">
        <?php if ($show('show_dashboard_manage_listing')): ?>
            <section class="member-manage-card">
                <h2><i class="fa fa-id-card-o"></i> Manage Listing</h2>
                <a href="<?= e($config['base_url']) ?>/public/account/contact.php">Basic Information</a>
                <?php if (in_array(true, $member['photo_permissions'], true)): ?><a href="<?= e($config['base_url']) ?>/public/account/profile.php">Profile Photo</a><?php endif; ?>
                <?php if (membershipAccountSectionEnabled($dashboardSettings, 'listing')): ?><a href="<?= e($config['base_url']) ?>/public/account/listing.php">Additional Details</a><?php endif; ?>
                <?php if (membershipAccountSectionEnabled($dashboardSettings, 'about')): ?><a href="<?= e($config['base_url']) ?>/public/account/about.php">About Me</a><?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($show('show_dashboard_account_details')): ?>
            <section class="member-details-card">
                <h2><i class="fa fa-cog"></i> Account Details</h2>
                <div class="member-account-detail-plan"><?= e((string)($member['subscription_name'] ?? 'Membership Plan')) ?></div>
                <p><i class="fa fa-arrow-circle-right"></i> Status: <strong><?= isActiveMemberRecord($member['active']) ? 'Active' : ((int)$member['active'] === 0 ? 'Inactive' : 'Pending / Other') ?></strong></p>
                <p><i class="fa fa-arrow-circle-right"></i> Join Date: <strong><?= $joinedDate ? e($joinedDate->format('d/m/Y')) : '—' ?></strong></p>
                <a href="<?= e($config['base_url']) ?>/public/login.php?logout=1"><i class="fa fa-arrow-circle-right"></i> Logout</a>
            </section>
        <?php endif; ?>

        <?php if ($show('show_dashboard_qr_code')): ?>
            <section class="member-qr-card">
                <h2><i class="fa fa-bullhorn"></i> Free QR Code Image</h2>
                <p>Links to your public listing</p>
                <a class="member-qr-link" href="<?= e($publicListingUrl) ?>" target="_blank" rel="noopener">
                    <img src="<?= e($qrImageUrl) ?>" alt="QR code linking to <?= e(trim($member['first_name'] . ' ' . $member['last_name'])) ?>'s public listing" loading="lazy">
                </a>
                <p>Use the QR code image to attract people directly to your listing</p>
            </section>
        <?php endif; ?>
        <?php if ($show('show_dashboard_transaction_history')): ?>
            <section class="member-details-card">
                <h2><i class="fa fa-history"></i> Recent Transactions</h2>
                <?php
                $transactions = [];
                if (tableExists($pdo, 'membership_test_payments')) {
                    $query = $pdo->prepare('SELECT amount_paise, billing_cycle, created_at FROM membership_test_payments WHERE user_id = ? ORDER BY created_at DESC LIMIT 5');
                    $query->execute([(int)$member['user_id']]);
                    $transactions = $query->fetchAll(PDO::FETCH_ASSOC);
                }
                ?>
                <?php if (!$transactions): ?><p>No recent transactions.</p><?php endif; ?>
                <?php foreach ($transactions as $transaction): ?>
                    <p>₹<?= e(number_format((int)$transaction['amount_paise'] / 100, 2)) ?> · <?= e(ucfirst($transaction['billing_cycle'])) ?><br><?= e($transaction['created_at']) ?></p>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($show('show_dashboard_member_badge')): ?>
    <section class="member-badge-card">
        <h2>Attract More Clients<br>Add This To Your Website</h2>
        <p>Increases Trust &amp; Credibility</p>
        <img class="member-badge-image" src="<?= e($badgeImageUrl) ?>" alt="Brilliant Directories member badge">
        <label for="member-badge-code">Copy and paste the code below into your website's source code</label>
        <textarea id="member-badge-code" readonly><?= e($badgeCode) ?></textarea>
        <button type="button" class="member-copy-badge" onclick="var field=document.getElementById('member-badge-code');field.select();field.setSelectionRange(0,field.value.length);if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(field.value);}else{document.execCommand('copy');}this.textContent='Copied';">Copy Badge Code</button>
    </section>

<?php endif; ?>

<?php memberAccountFooter($config); ?>