<?php
return ['render'=>static function(PDO $pdo): string {
    $ctx=$GLOBALS['sidebar_profile_context']??null;
    if (!$ctx) return !empty($GLOBALS['sidebar_preview']) ? renderManagedPlacement($pdo,'[widget=Get Matched Widget]') : '';
    if (isset($ctx['showMessages']) && !$ctx['showMessages']) return '';
    extract($ctx, EXTR_SKIP);
    ob_start();
    try { ?><section class="profile-box profile-lead-panel"><h2>Contact <?= e($name) ?></h2><?= profileForm($pdo,$shortcode,$result) ?></section><?php return ob_get_contents(); } finally { ob_end_clean(); if (isset($ctx['memberId'])) $GLOBALS['managed_profile_target']=$ctx['memberId']; }
}];
