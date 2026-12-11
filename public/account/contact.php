<?php
$section = 'contact';
require __DIR__ . '/_bootstrap.php';
memberAccountHeader($member, $section, $config, $isAdminPreview);
?>
<div class="member-section-caption">Basic Information</div>
<section class="member-form-card">
    
    <?= renderAccountWidget($pdo, $member, '[widget=Contact Details Widget]') ?>
</section>
<?php memberAccountFooter($config); ?>
