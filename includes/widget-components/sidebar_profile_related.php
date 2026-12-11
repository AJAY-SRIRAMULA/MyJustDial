<?php
return ['render'=>static function(PDO $pdo): string {
    $ctx=$GLOBALS['sidebar_profile_context']??null;
    if (!$ctx) return '';
    extract($ctx, EXTR_SKIP);
    ob_start();
    try { ?><section class="profile-box"><h2>Related Searches</h2><p><a href="<?= e($categoryUrl) ?>">All <?= e($category) ?></a></p><p><a href="<?= e($categoryUrl.'&location='.rawurlencode($member['country_ln'])) ?>"><?= e($category.' in '.$member['country_ln']) ?></a></p></section><?php return ob_get_contents(); } finally { ob_end_clean(); }
}];
