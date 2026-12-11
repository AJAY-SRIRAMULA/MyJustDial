<?php
return ['render'=>static function(PDO $pdo): string {
    $ctx=$GLOBALS['sidebar_profile_context']??null;
    if (!$ctx) { if(empty($GLOBALS['sidebar_preview']) && empty($GLOBALS['article'])) return ''; $ctx=['listing'=>!empty($GLOBALS['sidebar_preview'])?'':((isset($_SERVER['HTTPS'])?'https':'http').'://'.($_SERVER['HTTP_HOST']??'').($_SERVER['REQUEST_URI']??''))]; }
    extract($ctx, EXTR_SKIP);
    ob_start();
    try { ?><section class="profile-box profile-share"><h2>♧ Share This Page</h2><div><a href="https://www.facebook.com/sharer/sharer.php?u=<?= e(rawurlencode($listing)) ?>" target="_blank" rel="noopener">Facebook</a><a href="https://www.linkedin.com/sharing/share-offsite/?url=<?= e(rawurlencode($listing)) ?>" target="_blank" rel="noopener">LinkedIn</a><a href="https://twitter.com/intent/tweet?url=<?= e(rawurlencode($listing)) ?>" target="_blank" rel="noopener">X</a><button type="button" onclick="navigator.clipboard.writeText(location.href)">↗</button></div></section><?php return ob_get_contents(); } finally { ob_end_clean(); }
}];
