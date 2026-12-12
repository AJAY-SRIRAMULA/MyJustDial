<?php
require_once __DIR__.'/public_forms.php';
require_once __DIR__.'/menu_manager.php';

// Call only with trusted template or administrator-authored content, never member text.
function renderPublicWidget(PDO $pdo, array $widget): string
{
    if (($widget['widget_viewport'] ?? '') !== 'front') return '';
    $content = composeWidgetContent($pdo, $widget);
    return '<style>'.str_ireplace('</style', '<\/style', $content['css']).'</style>'
        .$content['html'].'<script>'.str_ireplace('</script', '<\/script', $content['js']).'</script>';
}

function renderFormReferences(PDO $pdo, string $html): string
{
    return preg_replace_callback('/\[form=([a-zA-Z0-9_-]+)\]/', function ($match) use ($pdo) {
        static $active = [];
        global $config;
        $reference = $match[1];
        $form = getPublicFormByShortcode($pdo, $reference);
        if (!$form) return '<div class="contact-form-alert contact-form-alert-error">Form unavailable.</div>';
        $leadTarget = publicFormTargetsLeads($form) ? (int)($GLOBALS['managed_profile_target'] ?? 0) : 0;
        if ($leadTarget && !($GLOBALS['sidebar_profile_context']['showMessages'] ?? true)) return '';
        if (isset($GLOBALS['managed_form_context']) && is_callable($GLOBALS['managed_form_context'])) {
            $contextOutput = ($GLOBALS['managed_form_context'])($form, $reference);
            if ($contextOutput !== null) return $contextOutput;
        }
        require_once __DIR__.'/member_forms.php';
        require_once __DIR__.'/membership_runtime.php';
        require_once __DIR__.'/member_form_renderer.php';
        $member = null;
        if (!empty($_SESSION['member_id'])) {
            $q = $pdo->prepare('SELECT * FROM users_data WHERE user_id=?');
            $q->execute([(int)$_SESSION['member_id']]);
            $member = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($member && !isActiveMemberRecord($member['active'])) $member = null;
        }
        foreach (['contact'=>'member_contact_details','profile'=>'member_profile_photo','listing'=>'member_listing_details','about'=>'about'] as $section=>$canonical) {
            $resolved = resolveMemberFormName($pdo, $canonical);
            $selected = $member ? membershipAccountForm($pdo, $member, $section, $canonical) : $resolved;
            if (!in_array($form['form_name'], [$resolved,$selected], true)) continue;
            if (!$member) return '<p>Please <a href="'.e($config['base_url'].'/public/login.php').'">sign in</a> to use this form.</p>';
            $member['dashboard_settings'] = membershipDashboardSettings($pdo, (int)$member['subscription_id']);
            $member['photo_permissions'] = membershipPhotoPermissions($member['dashboard_settings']);
            if (!membershipAccountSectionEnabled($member['dashboard_settings'], $section) || ($section === 'profile' && !in_array(true,$member['photo_permissions'],true))) return '<p>Form unavailable for this membership.</p>';
            ob_start();
            try { renderMemberConfiguredForm($pdo,$member,$canonical,$section,csrfToken()); return ob_get_contents(); }
            finally { ob_end_clean(); }
        }
        $id = (int)$form['form_id'];
        if (isset($active[$id]) || count($active) >= 12) return '';
        $active[$id] = true;
        try {
            $action = $config['base_url'].'/public/form-submit.php';
            $login = publicFormIsLogin($form, $reference);
            if (isset($GLOBALS['public_rendered_form_titles'])) $GLOBALS['public_rendered_form_titles'][] = (string)$form['form_title'];
            $body = $login
                ? renderPublicLoginForm($pdo, $reference, csrfToken(), (string)($GLOBALS['day11LoginEmail'] ?? ''), $action)
                : renderPublicForm($pdo, $reference, csrfToken(), $action);
            // A standalone review needs a real target, unlike a member profile page.
            if (!$login && ($form['form_table'] ?? '') === 'users_reviews') {
                if (!empty($GLOBALS['managed_profile_target'])) {
                    $selector = '<input type="hidden" name="review_target_member" value="'.(int)$GLOBALS['managed_profile_target'].'">';
                } else {
                $members = $pdo->query('SELECT user_id, first_name, last_name, company, '.reviewRatingVisibilitySql().'
                    AS hide_ratings FROM users_data u WHERE active=2 ORDER BY company, first_name, user_id');
                $selector = '<div class="public-form-field"><label>Member to review</label><select name="review_target_member" required><option value="">Select a member</option>';
                foreach ($members as $member) {
                    $name = trim($member['company'] ?? '') ?: trim($member['first_name'].' '.$member['last_name']);
                    $selector .= '<option value="'.(int)$member['user_id'].'" data-hide-ratings="'.(int)$member['hide_ratings'].'">'.e($name ?: 'Member '.(int)$member['user_id']).'</option>';
                }
                $selector .= '</select></div>';
                $ratingScript = <<<'HTML'
<script>
(() => {
    const select = document.currentScript.closest('form').querySelector('select[name="review_target_member"]');
    if (!select) return;
    const sync = () => {
        const hide = select.selectedOptions[0]?.dataset.hideRatings === '1';
        select.form.querySelectorAll('.profile-rating-row').forEach(row => {
            row.dataset.initialDisplay ??= row.style.display;
            row.style.display = hide ? 'none' : row.dataset.initialDisplay;
            row.querySelectorAll('input').forEach(input => input.disabled = hide);
        });
    };
    select.addEventListener('change', sync);
    sync();
})();
</script>
HTML;
                $body = preg_replace_callback('~</form>~i', fn($m) => $ratingScript.$m[0], $body, 1);
                }
                $body = preg_replace_callback('/(<form\b[^>]*>)/i', fn($m) => $m[1].$selector, $body, 1);
            }
            if (!$login && $leadTarget > 0) {
                $targetFields = '<input type="hidden" name="review_target_member" value="'.$leadTarget.'">'
                    .'<input type="hidden" name="lead_signature" value="'.profileLeadSignature($form, $leadTarget).'">';
                $body = preg_replace_callback('/(<form\b[^>]*>)/i', fn($m) => $m[1].$targetFields, $body, 1);
            }
            $return = (string)($_SERVER['REQUEST_URI'] ?? '');
            $body = preg_replace_callback('/(<form\b[^>]*>)/i', fn($m) => $m[1].'<input type="hidden" name="return_path" value="'.e($return).'">', $body, 1);
            $notice = $_SESSION['shortcode_form_notice'][$reference] ?? null;
            unset($_SESSION['shortcode_form_notice'][$reference]);

if ($notice && (!$notice['ok'] || ($notice['mode'] ?? '') !== 'none')) {
    if ($notice['ok'] && ($notice['mode'] ?? '') === 'message') {
        $body = configuredFormReplacement($form, $notice).'<dialog open class="contact-form-alert contact-form-alert-success" style="position:relative;inset:auto;margin:0 auto 16px;z-index:1;max-width:90%;padding:24px;text-align:center"><p>'.e($notice['message']).'</p><form method="dialog"><button type="submit">OK</button></form></dialog>'.$body;
    } else {
    $noticeClass = $login && !$notice['ok']
        ? 'login-message'
        : 'contact-form-alert '.($notice['ok']?'contact-form-alert-success':'contact-form-alert-error');

    $body = '<div role="'.($notice['ok']?'status':'alert').'" class="'.$noticeClass.'">'.e($notice['message']).'</div>'.$body;
    }
}

            $css = $login ? 'login.css' : 'contact.css';
            return '<link rel="stylesheet" href="'.e($config['base_url'].'/public/assets/css/'.$css).'">'.$body;
        } finally { unset($active[$id]); }
    }, $html);
}

function renderPublicShortcodes(PDO $pdo, string $html): string
{
    global $config;
    // Single pass over the template; widget composition resolves its own children.
    return preg_replace_callback('/\[(widget|form|sidebar|menu)=([^\]\r\n]+)\]/', function ($m) use ($pdo, $config) {
        switch ($m[1]) {
            case 'widget':
                $widget = widgetByReference($pdo, $m[2], false);
                return $widget && ($widget['widget_viewport'] ?? '') === 'front'
                    ? renderPublicWidget($pdo, $widget)
                    : '<span class="widget-unavailable">Widget unavailable: '.e(trim($m[2])).'</span>';
            case 'form': return renderFormReferences($pdo, $m[0]);
            case 'menu': return mmShortcodes($pdo, $m[0], $config['base_url']);
            case 'sidebar':
                require_once __DIR__.'/sidebar_manager.php';
                return smShortcodes($pdo, $m[0]);
        }
        return '';
    }, $html);
}

// Shared placement helper: context is scoped to this widget, never to the entire request.
function renderManagedPlacement(PDO $pdo, string $shortcode, ?callable $context = null, bool $heading = false): string
{
    $previous = $GLOBALS['managed_form_context'] ?? null;
    $previousTitles = $GLOBALS['public_rendered_form_titles'] ?? null;
    $GLOBALS['managed_form_context'] = $context;
    $GLOBALS['public_rendered_form_titles'] = [];
    try {
        $body = renderPublicShortcodes($pdo, $shortcode);
        $titles = $GLOBALS['public_rendered_form_titles'];
        return ($heading && $titles ? '<h2>'.e(implode(' / ', array_unique($titles))).'</h2>' : '').$body;
    } finally {
        if ($previous === null) unset($GLOBALS['managed_form_context']); else $GLOBALS['managed_form_context'] = $previous;
        if ($previousTitles === null) unset($GLOBALS['public_rendered_form_titles']); else $GLOBALS['public_rendered_form_titles'] = $previousTitles;
    }
}
