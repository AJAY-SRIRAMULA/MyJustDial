<?php
require_once __DIR__ . '/form_fields.php';
require_once __DIR__ . '/form_destination.php';
require_once __DIR__ . '/recaptcha.php';
require_once __DIR__ . '/custom_components.php';
require_once __DIR__ . '/widgets.php';
require_once __DIR__ . '/form_uploads.php';

function getPublicFormByShortcode(PDO $pdo, string $shortcode): ?array
{
    $shortcode = trim($shortcode);

    if (preg_match('/^\\[form=([a-zA-Z0-9\_-]+)\\]$/', $shortcode, $matches)) {
        $shortcode = $matches[1];
    }

    if (in_array($shortcode, ['newsletter_modal_signup', 'website_newsletter_signup_form'], true)) {
        $shortcode = 'newsletter_modal_signup';
    }

    $publicAliases = [
        'contact_form' => 'public_shortcode_contact_form',
        'member_login' => 'public_shortcode_member_login',
        'signup_free' => 'public_shortcode_signup_free',
        'signup_paid' => 'public_shortcode_signup_paid',
    ];

    $form = null;
    $mappedFormId = 0;

    // Explicit saved shortcode wins over compatibility aliases.
    $exact = $pdo->prepare("SELECT * FROM forms WHERE short_code = ? OR form_name = ? ORDER BY (short_code = ?) DESC, (form_action_type <> 'default') DESC, form_id DESC LIMIT 1");
    $exact->execute(['[form='.$shortcode.']', $shortcode, '[form='.$shortcode.']']);
    $form = $exact->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($form && ($form['form_action_type'] ?? '') === 'default' && isset($publicAliases[$shortcode])) $form = null;

    if (!$form && isset($publicAliases[$shortcode]) && tableExists($pdo, 'users_meta')) {
        $mapping = $pdo->prepare(
            "SELECT m.database_id
             FROM users_meta m
             INNER JOIN forms f ON f.form_id = m.database_id
             WHERE m.`database` = 'forms'
             AND m.`key` = ?
             AND m.`value` = ?
             AND (m.`key` <> 'public_shortcode_contact_form' OR (
                 f.form_name NOT LIKE 'member\_contact\_details%'
                 AND NOT EXISTS (SELECT 1 FROM users_meta identity_meta WHERE identity_meta.`database` = 'forms' AND identity_meta.database_id = f.form_id AND identity_meta.`key` = 'member_form_seeded' AND identity_meta.value = 'member_contact_details')
             ))
             ORDER BY m.database_id DESC
             LIMIT 1"
        );

        $mapping->execute([$publicAliases[$shortcode], $shortcode]);
        $mappedFormId = (int)$mapping->fetchColumn();
    }

    if ($mappedFormId > 0) {
        $statement = $pdo->prepare(
            "SELECT *
             FROM forms
             WHERE form_id = ?
             AND form_action_type <> 'default'
             LIMIT 1"
        );

        $statement->execute([$mappedFormId]);
        $form = $statement->fetch(PDO::FETCH_ASSOC);
    }

    if (!$form) {
        $candidates = [$shortcode];
        if ($shortcode === 'newsletter_modal_signup') $candidates = ['website_newsletter_signup_form', 'newsletter_modal_signup'];
        if ($shortcode === 'bootstrap_get_match') $candidates = ['website_lead_form_get_matched','bootstrap_get_match'];

        if ($shortcode === 'contact_form') {
            $candidates = ['contact_form_custom', 'nxt_wave_form_custom', 'contact_form'];
        } elseif ($shortcode === 'member_login') {
            $candidates = ['member_login_custom', 'login_custom', 'member_login'];
        } elseif ($shortcode === 'signup_free') {
            $candidates = ['signup_free_custom', 'signup_free'];
        }

        $conditions = [];
        $params = [];

        foreach ($candidates as $candidate) {
            $conditions[] = 'form_name = ?';
            $params[] = $candidate;

            $conditions[] = 'short_code = ?';
            $params[] = '[form=' . $candidate . ']';
        }

        if ($shortcode === 'contact_form') {
            $conditions = ['form_name IN (?, ?, ?)'];
            $params = $candidates;
        } elseif ($shortcode === 'member_login') {
            $conditions[] = "(form_title LIKE '%Login%' AND form_action_type <> 'default')";
        }

        $statement = $pdo->prepare(
            'SELECT *
             FROM forms
             WHERE (' . implode(' OR ', $conditions) . ')
             AND form_action_type <> ?
             ORDER BY
                CASE
                    WHEN form_name = \'website_newsletter_signup_form\' THEN -2
                    WHEN form_name = \'website_lead_form_get_matched\' THEN -1
                    WHEN form_name LIKE ? THEN 0
                    WHEN form_name LIKE ? THEN 1
                    ELSE 2
                END,
                form_id DESC
             LIMIT 1'
        );

        $statement->execute(array_merge(
            $params,
            ['default', '%\_custom%', '%custom%']
        ));

        $form = $statement->fetch(PDO::FETCH_ASSOC);
    }

    if (!$form) {
        if ($shortcode === 'contact_form') {
            $fallbackNames = ['nxt_wave_form', 'contact_form'];
            $fallbackTitle = '';
        } elseif ($shortcode === 'member_login') {
            $fallbackNames = ['member_login', 'login'];
            $fallbackTitle = '%Login%';
        } elseif ($shortcode === 'signup_free') {
            $fallbackNames = ['signup_free'];
            $fallbackTitle = '%Membership%';
        } else {
            $fallbackNames = $shortcode === 'bootstrap_get_match' ? ['website_lead_form_get_matched','bootstrap_get_match'] : [$shortcode];
            if ($shortcode === 'newsletter_modal_signup') $fallbackNames = ['website_newsletter_signup_form', 'newsletter_modal_signup'];
            $fallbackTitle = '';
        }

        $fallbackConditions = [];
        $fallbackParams = [];

        foreach ($fallbackNames as $fallbackName) {
            $fallbackConditions[] = 'form_name = ?';
            $fallbackParams[] = $fallbackName;
        }

        if ($fallbackTitle !== '') {
            $fallbackConditions[] = 'form_title LIKE ?';
            $fallbackParams[] = $fallbackTitle;
        }

        $fallbackStatement = $pdo->prepare(
            "SELECT *
             FROM forms
             WHERE (" . implode(' OR ', $fallbackConditions) . ")
             ORDER BY
                CASE WHEN form_action_type = 'default' THEN 0 ELSE 1 END,
                form_id DESC
             LIMIT 1"
        );

        $fallbackStatement->execute($fallbackParams);
        $form = $fallbackStatement->fetch(PDO::FETCH_ASSOC);
    }

    if (!$form && tableExists($pdo, 'users_meta')) {
        $previous = $pdo->prepare("SELECT f.* FROM forms f INNER JOIN users_meta m ON m.database_id = f.form_id WHERE m.`database` = 'forms' AND m.`key` = 'form_previous_system_name' AND m.value = ? ORDER BY m.meta_id DESC LIMIT 1");
        $previous->execute([$shortcode]);
        $form = $previous->fetch(PDO::FETCH_ASSOC);
    }

    if (!$form) {
        return null;
    }

    if (tableExists($pdo, 'users_meta')) {
        $status = $pdo->prepare(
            "SELECT value
             FROM users_meta
             WHERE `database` = 'forms'
             AND database_id = ?
             AND `key` = 'form_status'
             LIMIT 1"
        );

        $status->execute([(int)$form['form_id']]);

        if ($status->fetchColumn() === 'disabled') {
            if ($shortcode === 'contact_form') {
                $defaultNames = ['contact_form', 'nxt_wave_form'];
            } elseif ($shortcode === 'member_login') {
                $defaultNames = ['member_login', 'login'];
            } elseif ($shortcode === 'signup_free') {
                $defaultNames = ['signup_free'];
            } else {
                $defaultNames = [];
            }

            if ($defaultNames) {
                $placeholders = implode(',', array_fill(0, count($defaultNames), '?'));

                $defaultStatement = $pdo->prepare(
                    "SELECT *
                     FROM forms
                     WHERE form_action_type = 'default'
                     AND form_name IN ($placeholders)
                     ORDER BY FIELD(form_name, " . implode(',', array_fill(0, count($defaultNames), '?')) . ")
                     LIMIT 1"
                );

                $defaultStatement->execute(array_merge($defaultNames, $defaultNames));
                $defaultForm = $defaultStatement->fetch(PDO::FETCH_ASSOC);

                if ($defaultForm) {
                    $defaultStatus = $pdo->prepare(
                        "SELECT value
                         FROM users_meta
                         WHERE `database` = 'forms'
                         AND database_id = ?
                         AND `key` = 'form_status'
                         LIMIT 1"
                    );

                    $defaultStatus->execute([(int)$defaultForm['form_id']]);

                    if ($defaultStatus->fetchColumn() !== 'disabled') {
                        $form = $defaultForm;
                    } else {
                        return null;
                    }
                } else {
                    return null;
                }
            } else {
                return null;
            }
        }
    }

    $form['fields'] = publicFieldsByFormName($pdo, $form['form_name']);
    return $form;
}

function publicFieldsByFormName(PDO $pdo, string $formName): array
{
    $fields = $pdo->prepare(
        'SELECT *
         FROM form_fields
         WHERE form_name = ?
         ORDER BY field_order, field_id'
    );

    $fields->execute([$formName]);
    return uniqueConfiguredFormFields($fields->fetchAll(PDO::FETCH_ASSOC));
}

function publicFormTargetsLeads(array $form): bool
{
    return trim((string)($form['form_table'] ?? '')) === 'leads';
}

function profileLeadSignature(array $form, int $memberId): string
{
    $_SESSION['profile_lead_key'] ??= bin2hex(random_bytes(32));
    return hash_hmac('sha256', $form['form_id'].':'.$memberId, $_SESSION['profile_lead_key']);
}

function publicFormFieldType(array $field): string
{
    return formFieldInternalType((string)($field['field_type'] ?? 'text'));
}

// Authentication is a form action, independent of the containing page or widget.
function publicFormIsLogin(array $form, string $reference): bool
{
    $reference = preg_replace('/^\[form=([^\]]+)\]$/', '$1', trim($reference));
    return strtolower((string)($form['form_action_type'] ?? '')) === 'login'
        || in_array(strtolower($reference), ['member_login', 'member_login_custom', 'login_custom'], true)
        || in_array(strtolower((string)($form['form_name'] ?? '')), ['member_login', 'member_login_custom', 'login_custom'], true);
}

function publicFormIsCredentialField(array $field): bool
{
    return publicFormFieldType($field) === 'password'
        || preg_match('/(?:^|[^a-z0-9])(?:password|passcode|passwd|pwd)(?:$|[^a-z0-9])/i', (string)($field['field_name'] ?? '').' '.(string)($field['field_text'] ?? '')) === 1;
}

function publicFormFieldOptions(array $field): array
{
    return array_values(array_filter(
        preg_split('/\r\n|\r|\n/', (string)($field['field_options'] ?? '')),
        static fn($option) => trim((string)$option) !== ''
    ));
}

function publicFormSettings(PDO $pdo, array $form): array {
    $q = $pdo->prepare("SELECT value FROM users_meta WHERE `database`='forms' AND database_id=? AND `key`='form_settings_json' ORDER BY meta_id DESC LIMIT 1");
    $q->execute([(int)$form['form_id']]);
    return json_decode((string)$q->fetchColumn(), true) ?: [];
}
function publicFormRedirectUrl(string $url): string {
    $url = trim($url);
    if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, chr(92)) || str_starts_with($url, '//')) return '';
    if (str_starts_with($url, '/')) return $url;
    if (filter_var($url, FILTER_VALIDATE_URL) && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http','https'], true)) return $url;
    return '';
}
// Keep runtime hooks separate from administrator-configured presentation attributes.
function configuredFormAttributes(array $form, string $runtimeClass, string $defaultAction, string $defaultId = ''): string
{
    $id = trim((string)($form['form_element_id'] ?? '')) ?: $defaultId;
    $class = trim($runtimeClass.' '.($form['form_class'] ?? ''));
    $style = (string)($form['form_style'] ?? '');
    $url = trim((string)($form['form_url'] ?? ''));
    // Legacy Brilliant Directories API routes do not exist on this installation.
    // Keep credential and CSRF submissions on the local origin.
    if ($url === '' || str_starts_with($url, '/api/widget/') || preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, chr(92)) || str_starts_with($url, '//') || parse_url($url, PHP_URL_SCHEME) !== null || parse_url($url, PHP_URL_HOST) !== null) $url = $defaultAction;
    return ($id !== '' ? ' id="'.e($id).'"' : '').' class="'.e($class).'" style="'.e($style).'" action="'.e($url).'"';
}

// CSS properties that normally inherit must also reach controls with explicit theme styles.
function configuredFormStyleScript(array $form): string
{
    if (trim((string)($form['form_style'] ?? '')) === '') return '';
    return <<<'HTML'
<script>(function(){
const form=document.currentScript.previousElementSibling;
if(!form || form.tagName!=='FORM') return;
const inherited=/^(color|font(?:-.*)?|line-height|letter-spacing|word-spacing|text-align|text-transform|text-indent|text-shadow|direction|writing-mode|white-space|caret-color)$/;
function apply(){form.querySelectorAll('input:not([type=hidden]),textarea,select,button,[contenteditable=true]').forEach(function(control){
for(const property of form.style){if(inherited.test(property)) control.style.setProperty(property,form.style.getPropertyValue(property),form.style.getPropertyPriority(property));}
});}
apply(); new MutationObserver(apply).observe(form,{childList:true,subtree:true});
})();</script>
HTML;
}

function configuredFormReplacement(array $form, array $notice): string
{
    $id = ltrim(trim((string)($form['form_action_div'] ?? '')), '#');
    if ($id === '' || ($notice['mode'] ?? '') !== 'message' || empty($notice['ok'])) return '';
    $data = json_encode([$id,(string)($notice['message'] ?? '')], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE);
    return '<script>(function(){const data='.$data.';function replace(){const target=document.getElementById(data[0]);if(!target)return;const message=document.createElement("div");message.setAttribute("role","status");message.textContent=data[1];target.replaceChildren(message);}if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",replace,{once:true});else replace();})();</script>';
}

// Use the listing owner's plan, including when the visitor is another member.
function reviewRatingVisibilitySql(): string
{
    return "COALESCE((SELECT m.value FROM users_meta m WHERE m.`database`='subscription_types'
        AND m.database_id=u.subscription_id AND m.`key`='hide_reviews_rating_options'
        ORDER BY m.meta_id DESC LIMIT 1),'0')";
}

function reviewRatingsHidden(PDO $pdo, int $owner): bool
{
    $query = $pdo->prepare('SELECT '.reviewRatingVisibilitySql().' FROM users_data u WHERE u.user_id=?');
    $query->execute([$owner]);
    return (string)$query->fetchColumn() === '1';
}

function renderPublicForm(PDO $pdo, string $shortcode, string $csrfToken, ?string $submitAction = null, bool $memberPostCategories = false, ?array $embeddedFields = null): string
{
    if (in_array($shortcode, ['website_newsletter_signup_form', '[form=website_newsletter_signup_form]', '[form=newsletter_modal_signup]'], true)) {
        $shortcode = 'newsletter_modal_signup';
    }
    $form = getPublicFormByShortcode($pdo, $shortcode);

    if (!$form) {
        return '<div class="contact-form-alert contact-form-alert-error">The requested form is not available. Please create or enable the form in Admin → Toolbox → Form Manager.</div>';
    }

    $settings = [];
    if ((int)$form['form_id'] > 0) {
        $settingsQuery = $pdo->prepare("SELECT value FROM users_meta WHERE `database`='forms' AND database_id=? AND `key`='form_settings_json' LIMIT 1");
        $settingsQuery->execute([$form['form_id']]);
        $settings = json_decode((string)$settingsQuery->fetchColumn(), true) ?: [];
    }
    $html = '';
    if ($embeddedFields === null) {
        $html = '<form'.configuredFormAttributes($form, 'public-dynamic-form', $submitAction ?? ($_SERVER['REQUEST_URI'] ?? ''), $form['form_name']).' method="post" enctype="multipart/form-data">';

        $html .= '<input type="hidden" name="public_form_shortcode" value="' . e(preg_match('/^\\[form=([a-zA-Z0-9\_-]+)\\]$/', trim($shortcode), $shortcodeMatches) ? $shortcodeMatches[1] : $shortcode) . '">';
        $html .= '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">';
        $html .= '<div class="public-form-honeypot" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;"><label>Leave this field empty<input type="text" name="website_address" tabindex="-1" autocomplete="off" data-fake-filler-ignore="true" hidden></label></div>';
    }

    $hideRatings = ($form['form_table'] ?? '') === 'users_reviews' && !empty($GLOBALS['managed_profile_target'])
        && reviewRatingsHidden($pdo, (int)$GLOBALS['managed_profile_target']);
    foreach ($embeddedFields ?? $form['fields'] as $field) {
        if ($hideRatings && str_starts_with(trim((string)$field['field_name']), 'rating_')) continue;
        if ((string)($field['field_input_view'] ?? '1') === '0') {
            continue;
        }

        $type = publicFormFieldType($field);
        $name = trim((string)$field['field_name']);
        $label = trim((string)$field['field_text']);
        $required = !empty($field['field_required']);
        $placeholder = !empty($settings['label_placeholder']) ? ($label ?: $name) : (string)$field['field_placeholder'];
        $value = (string)$field['default_value'];
        $options = publicFormFieldOptions($field);
        if ($memberPostCategories && ($type === 'top_category' || ($type === 'select' && preg_match('/categor/i', $name . ' ' . $label)))) {
            require_once __DIR__ . '/directory_search.php';
            $options = [];
            foreach (directoryCategories($pdo) as $top) {
                $options[] = (string)$top['name'];
                foreach ($top['children'] as $sub) {
                    $options[] = (string)$sub['name'];
                    foreach ($sub['children'] as $child) $options[] = (string)$child;
                }
            }
            $options = array_values(array_unique($options));
            $placeholder = 'Select Category';
        }


        if ($type === 'captcha') { $html .= renderConfiguredCaptcha($pdo); continue; }
        if ($type === 'submit') {
            $buttonMeta = json_decode((string)($field['json_meta'] ?? ''), true);
            if (!empty($buttonMeta['adminOnly'])) continue;
            $html .= '<button class="public-form-submit" type="submit">' . e($label) . '</button>';
            continue;
        }
        if ($type === 'honeypot') {
            continue;
        }

        if ($type === 'section') {
            $html .= '<div class="public-form-section-title">' . e($label) . '</div>';
            continue;
        }

        if ($type === 'html') {
            $widgetContent = $label . ' ' . (string)($field['field_ldesc'] ?? '');
            if (preg_match('/\[widget=[^\]\r\n]+\]/', $widgetContent)) {
                $html .= renderWidgetShortcodes($pdo, $widgetContent);
                continue;
            }
            if (isTrustedComponentReference($label)) {
                $componentMember = null;
                $componentUserId = (int)($_SESSION['member_id'] ?? 0);
                if ($componentUserId > 0) {
                    $componentMemberQuery = $pdo->prepare('SELECT * FROM users_data WHERE user_id = ? LIMIT 1');
                    $componentMemberQuery->execute([$componentUserId]);
                    $componentMember = $componentMemberQuery->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                $html .= renderTrustedPhpComponent($label, [
                    'pdo' => $pdo,
                    'member' => $componentMember,
                    'user_id' => $componentUserId,
                    'form_id' => (int)($form['form_id'] ?? 0),
                    'field_id' => (int)$field['field_id'],
                    'context' => 'public-form',
                    'preview' => !$componentMember,
                    'csrf' => $csrfToken,
                    'base_url' => $GLOBALS['config']['base_url']
                ]);
            } elseif ($label !== '') {
                $html .= '<div class="public-form-description">' . nl2br(e($label)) . '</div>';
            }
            continue;
        }

        if ($type === 'help_alert') {
            $html .= '<div class="public-form-help">' . nl2br(e($field['field_sdesc'] ?: $label)) . '</div>';
            continue;
        }

        if ($name === '') {
            continue;
        }

        $inputName = 'fields[' . e($name) . ']';
        $id = 'contact-field-' . (int)$field['field_id'];
        $requiredAttribute = $required ? ' required' : '';
        $requiredMark = $required ? '<span class="public-form-required" aria-hidden="true">*</span>' : '';
        $help = trim((string)$field['field_sdesc']);

         $rating = ($form['form_table'] ?? '') === 'users_reviews' && $type === 'radio' && str_starts_with($name, 'rating_');
        $html .= '<div class="public-form-field' . ($rating ? ' profile-rating-row' : '') . '"' . (($settings['label_position'] ?? '') === 'left' ? ' style="display:grid;grid-template-columns: minmax(100px, 1fr) 2fr;gap:10px;align-items:center"' : '') . '>';

        if ($type !== 'hidden') {
            $newsletterPlaceholderLabel = $shortcode === 'newsletter_modal_signup' && in_array($name, ['yourname', 'first_name', 'inquiry_email', 'email'], true) && $placeholder !== '' && empty($settings['label_position']);
            $html .= '<label' . ($newsletterPlaceholderLabel ? ' class="newsletter-placeholder-label"' : '') . ' for="' . e($id) . '">' . e($label ?: $name) . $requiredMark . '</label>';
        }

        if ($type === 'file') {
            $html .= '<input type="file" id="' . e($id) . '" name="' . $inputName . '"' . $requiredAttribute . '>';
        } elseif ($type === 'textarea' || in_array($type, ['richtext', 'richtext_image', 'richtext_elements', 'richtext_media'], true)) {
            $html .= '<textarea class="' . e($settings['input_class'] ?? '') . '" id="' . e($id) . '" name="' . $inputName . '" placeholder="' . e($placeholder) . '"' . $requiredAttribute . '>' . e($value) . '</textarea>';
        } elseif ($type === 'select' || $type === 'country' || $type === 'state' || $type === 'top_category' || $type === 'years') {
            $html .= '<select class="' . e($settings['input_class'] ?? '') . '" id="' . e($id) . '" name="' . $inputName . '"' . $requiredAttribute . '>';
            $html .= '<option value="">' . e($placeholder ?: 'Select an option') . '</option>';

            foreach ($options as $option) {
                $html .= '<option value="' . e($option) . '"' . ($value === $option ? ' selected' : '') . '>' . e($option) . '</option>';
            }

            $html .= '</select>';
        } elseif ($type === 'radio' || $type === 'yes_no') {
            $radioOptions = $type === 'yes_no' ? ['Yes', 'No'] : $options;
            $html .= '<div class="public-form-choice-group">';

            foreach ($radioOptions as $index => $option) {
                $choiceId = $id . '-' . $index;
                $html .= '<label class="public-form-choice" for="' . e($choiceId) . '"><input id="' . e($choiceId) . '" type="radio" name="' . $inputName . '" value="' . e($option) . '"' . ($value === $option ? ' checked' : '') . $requiredAttribute . '> ' . ($rating ? '<span aria-hidden="true">★</span><span class="rating-accessible">'.e($option).'</span>' : e($option)) . '</label>';
            }

            $html .= '</div>';
        } elseif ($type === 'checkbox_group') {
            $html .= '<div class="public-form-choice-group">';

            foreach ($options as $index => $option) {
                $choiceId = $id . '-' . $index;
                $html .= '<label class="public-form-choice" for="' . e($choiceId) . '"><input id="' . e($choiceId) . '" type="checkbox" name="' . $inputName . '[]" value="' . e($option) . '"> ' . e($option) . '</label>';
            }

            $html .= '</div>';
        } else {
            $inputType = match ($type) {
                'email' => 'email',
                'tel', 'phone_country' => 'tel',
                'number', 'price', 'years' => 'number',
                'url' => 'url',
                'date' => 'date',
                'datetime-local' => 'datetime-local',
                'password' => 'password',
                'hidden' => 'hidden',
                default => 'text'
            };

            $step = $embeddedFields !== null && in_array($type, ['number', 'price'], true) ? ' step="any"' : '';
            $html .= '<input class="' . e($settings['input_class'] ?? '') . '" id="' . e($id) . '" type="' . e($inputType) . '" name="' . $inputName . '" value="' . e($value) . '" placeholder="' . e($placeholder) . '"' . $step . $requiredAttribute . '>';
        }

        if ($help !== '') {
            $html .= '<small class="public-form-help-text">' . e($help) . '</small>';
        }

        $html .= '</div>';
    }

    if ($embeddedFields === null) $html .= '</form>'.configuredFormStyleScript($form);

    return $html;
}

function processPublicFormSubmission(PDO $pdo, string $shortcode, ?int $profileMemberId = null): array
{
    if (in_array($shortcode, ['website_newsletter_signup_form', '[form=website_newsletter_signup_form]', '[form=newsletter_modal_signup]'], true)) {
        $shortcode = 'newsletter_modal_signup';
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['ok' => false, 'message' => 'Invalid request.'];
    }

    if (!hash_equals(csrfToken(), (string)($_POST['csrf_token'] ?? ''))) {
        return ['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'];
    }

    if (!empty($_POST['website_address'])) {
        return ['ok' => false, 'message' => 'Your submission could not be processed.'];
    }

    $form = getPublicFormByShortcode($pdo, $shortcode);

    if (!$form) {
        return ['ok' => false, 'message' => 'This form is currently unavailable.'];
    }

    if (publicFormIsLogin($form, $shortcode)) return ['ok'=>false, 'message'=>'Use the authentication handler for this form.'];

    if ($profileMemberId !== null && publicFormTargetsLeads($form)) {
        require_once __DIR__.'/membership_runtime.php';
        $targetPlan = $pdo->prepare('SELECT subscription_id FROM users_data WHERE user_id=? AND active=2');
        $targetPlan->execute([$profileMemberId]);
        $planId = $targetPlan->fetchColumn();
        if ($planId === false || !membershipProfileMessagesAllowed($pdo, (int)$planId)) return ['ok'=>false,'message'=>'This member is not accepting messages.'];
    }
    $hideRatings = $profileMemberId !== null && ($form['form_table'] ?? '') === 'users_reviews'
        && reviewRatingsHidden($pdo, $profileMemberId);
    if ($hideRatings) {
        $form['fields'] = array_filter($form['fields'], static fn($field) =>
            !str_starts_with(trim((string)$field['field_name']), 'rating_'));
    }
    $submissionSettings = publicFormSettings($pdo, $form);
    if (($submissionSettings['after_submit'] ?? '') === 'member') return ['ok'=>false,'message'=>'Use the dedicated authenticated member or post editing page for this form.'];
    $captchaError = configuredCaptchaError($pdo, $form['fields']);
    if ($captchaError !== '') return ['ok' => false, 'message' => $captchaError];

    $destinationTable = trim((string)($form['form_table'] ?? 'form_inquiries'));
    if ($destinationTable === '') {
        $destinationTable = 'form_inquiries';
    }
    if (!preg_match('/^[A-Za-z0-9_]+$/', $destinationTable) || !tableExists($pdo, $destinationTable)) {
        return ['ok' => false, 'message' => 'The configured form destination table is not available.'];
    }

    foreach ($form['fields'] as $field) {
        if (publicFormIsCredentialField($field)) {
            return [
                'ok' => false,
                'message' => 'Password fields cannot be stored by standard forms. Use the dedicated Member Login Form.'
            ];
        }
    }

    $submitted = $_POST['fields'] ?? [];

    if (!is_array($submitted)) {
        $submitted = [];
    }

    $values = [];
    $customValues = [];
    $errors = [];
    $nameValue = '';
    $emailValue = '';
    $phoneValue = '';
    $commentsValue = '';

    foreach ($form['fields'] as $field) {
        if (($field['field_input_view'] ?? '1') === '0') {
            continue;
        }

        $type = publicFormFieldType($field);
        $fieldName = trim((string)$field['field_name']);

        if (
            $fieldName === ''
            || in_array($type, ['submit', 'section', 'html', 'help_alert', 'honeypot', 'captcha'], true)
        ) {
            continue;
        }

        if ($type === 'file') {
            try { $rawValue = configuredFormUpload('fields', $fieldName) ?? ''; }
            catch (RuntimeException $ex) { $errors[] = $ex->getMessage(); continue; }
        } else { $rawValue = $submitted[$fieldName] ?? ''; }

        if (is_array($rawValue)) {
            $rawValue = array_map(
                static fn($item) => trim((string)$item),
                $rawValue
            );
        } else {
            $rawValue = trim((string)$rawValue);
        }

        $isEmpty = is_array($rawValue)
            ? count(array_filter($rawValue, static fn($item) => $item !== '')) === 0
            : $rawValue === '';

        if (!empty($field['field_required']) && $isEmpty) {
            $errors[] = ($field['field_text'] ?: $fieldName) . ' is required.';
            continue;
        }

        if ($isEmpty && ($form['form_table'] ?? '') === 'users_reviews' && str_starts_with($fieldName, 'rating_')) { continue; }
        if ($isEmpty) {
            $values[$fieldName] = is_array($rawValue) ? [] : '';

            continue;
        }

        if (is_array($rawValue)) {
            if ($type !== 'checkbox_group') {
                $errors[] = 'Invalid value submitted for ' . ($field['field_text'] ?: $fieldName) . '.';
                continue;
            }

            $allowed = publicFormFieldOptions($field);
            $rawValue = array_values(array_intersect($rawValue, $allowed));
        } else {
            if (in_array($type, ['select', 'radio', 'yes_no'], true)) {
                $allowed = $type === 'yes_no' ? ['Yes', 'No'] : publicFormFieldOptions($field);

                if (!in_array($rawValue, $allowed, true)) {
                    $errors[] = 'Invalid option selected for ' . ($field['field_text'] ?: $fieldName) . '.';
                    continue;
                }
            }

            if ($type === 'email' && !filter_var($rawValue, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid email address.';
                continue;
            }

            if ($type === 'url' && !filter_var($rawValue, FILTER_VALIDATE_URL)) {
                $errors[] = 'Enter a valid URL.';
                continue;
            }

            if (in_array($type, ['number', 'price', 'years'], true) && !is_numeric($rawValue)) {
                $errors[] = 'Enter a valid number for ' . ($field['field_text'] ?: $fieldName) . '.';
                continue;
            }

            if (in_array($type, ['tel', 'phone_country'], true) && !validFormPhone($rawValue)) {
                $errors[] = 'Enter a valid phone number.';
                continue;
            }
        }

        $values[$fieldName] = $rawValue;

        $label = strtolower(trim((string)$field['field_text']));
        $normalizedFieldName = strtolower(trim((string)$fieldName));
        $normalizedFieldName = preg_replace('/[^a-z0-9]+/', '_', $normalizedFieldName);
        $normalizedLabel = preg_replace('/[^a-z0-9]+/', ' ', $label);
        $normalizedLabel = trim(preg_replace('/\s+/', ' ', $normalizedLabel));
        $isCommentsField = in_array($normalizedFieldName, ['comments', 'enter_a_message'], true)
            || in_array($normalizedLabel, ['comments', 'message', 'enter a message'], true);

        if ($type === 'email') {
            $emailValue = is_array($rawValue) ? '' : $rawValue;
        } elseif (in_array($type, ['tel', 'phone_country'], true)) {
            $phoneValue = is_array($rawValue) ? '' : $rawValue;
        } elseif ($isCommentsField) {
            $commentsValue = is_array($rawValue) ? implode(', ', $rawValue) : $rawValue;
        } elseif (
            $nameValue === ''
            && (
                in_array($normalizedFieldName, [
                    'name',
                    'full_name',
                    'your_name',
                    'contact_name',
                    'first_name',
                    'yourname',
                    'customer_name'
                ], true)
                || in_array($normalizedLabel, [
                    'name',
                    'full name',
                    'your name',
                    'your full name',
                    'contact name',
                    'first name',
                    'customer name'
                ], true)
            )
        ) {
            $nameValue = is_array($rawValue) ? implode(' ', $rawValue) : $rawValue;
        }
    }

    // Validate only components attached to enabled form widgets.
    foreach ($form['fields'] as $configuredField) {
        if (publicFormFieldType($configuredField) !== 'html' || (string)($configuredField['field_input_view'] ?? '1') === '0') continue;
        $content = (string)$configuredField['field_text'] . ' ' . (string)($configuredField['field_ldesc'] ?? '');
        try {
            foreach (widgetComponentsInContent($pdo, $content) as $component) {
                if (isset($component['validate'])) {
                    $values += ($component['validate'])($pdo, $submitted);
                }
            }
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }
    }

    // Widget controls follow the same destination-column mapping as normal fields.
    try { $values += submittedConfiguredWidgetFields($pdo, $form['fields'], $_POST['widget_fields'] ?? []); }
    catch (RuntimeException $ex) { $errors[] = $ex->getMessage(); }

    // Save values submitted by controls rendered inside configured Custom HTML fields.
    // Verify the field ID against this form; do not require a particular PHP filename.
    $customHtmlFieldIds = [];
    foreach ($form['fields'] as $configuredField) {
        if (publicFormFieldType($configuredField) === 'html'
            && (string)($configuredField['field_input_view'] ?? '1') !== '0') {
            $customHtmlFieldIds[(int)$configuredField['field_id']] = true;
        }
    }

    $componentValuesByField = [];
    foreach ($submitted as $submittedKey => $submittedValue) {
        if (!preg_match('/^component_(\d+)_([a-zA-Z0-9_-]{1,80})$/', (string)$submittedKey, $matches)) {
            continue;
        }

        $componentFieldId = (int)$matches[1];
        $valueKey = $matches[2];
        if (!isset($customHtmlFieldIds[$componentFieldId])) {
            continue;
        }

        if (is_array($submittedValue)) {
            $storedValue = json_encode(
                array_values(array_map(static fn($item) => trim((string)$item), $submittedValue)),
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($storedValue === false) {
                $errors[] = 'A custom field value could not be processed.';
                continue;
            }
        } elseif (is_scalar($submittedValue) || $submittedValue === null) {
            $storedValue = trim((string)$submittedValue);
        } else {
            continue;
        }

        $metaKey = 'component_' . $componentFieldId . '_' . $valueKey;
        $values[$metaKey] = $storedValue;
        $customValues[] = [
            'key' => $metaKey,
            'value' => $storedValue,
        ];
        $componentValuesByField[$componentFieldId][$valueKey] = $storedValue;
    }

    foreach ($componentValuesByField as $componentValues) {
        if (!array_key_exists('course', $componentValues) && !array_key_exists('specialization', $componentValues)) {
            continue;
        }

        $courseOptions = [
            'btech' => ['Computer Science', 'Information Technology', 'Electronics', 'Mechanical', 'Civil'],
            'mba' => ['Finance', 'Marketing', 'Human Resources', 'Business Analytics'],
            'bca' => ['Computer Applications', 'Web Development', 'Data Science'],
            'mtech' => ['Computer Science', 'VLSI', 'Structural Engineering'],
        ];

        $selectedCourse = (string)($componentValues['course'] ?? '');
        $selectedSpecialization = (string)($componentValues['specialization'] ?? '');

        if (!isset($courseOptions[$selectedCourse])
            || !in_array($selectedSpecialization, $courseOptions[$selectedCourse], true)) {
            $errors[] = 'Choose a valid course and specialization.';
        }
    }

    if ($errors) {
        return ['ok' => false, 'message' => implode(' ', $errors)];
    }

    if ($emailValue === '') {
        foreach ($values as $key => $value) {
            if (stripos($key, 'email') !== false && is_string($value)) {
                $emailValue = $value;
                break;
            }
        }
    }

    if ($customValues && !tableExists($pdo, 'users_meta')) {
        return ['ok' => false, 'message' => 'Customized form fields could not be saved. Please try again later.'];
    }

    $leadVisitorLock = null;
    try {
        [$destinationTable, $destinationKey, $writableColumns] = configuredFormDestination(
            $pdo, (string)$form['form_name'], 'form_inquiries', 'inquiry_id'
        );
        if (preg_match('/^(admin|bd_api|users_meta$|forms$|form_fields$|users_data$|subscription|membership|data_widgets|website_)/i', $destinationTable)) {
            throw new RuntimeException('This destination is not permitted for public inquiries.');
        }
        if ($hideRatings) {
            // Also discard rating values supplied through custom widget controls.
            foreach (array_keys($values) as $key) {
                if (str_starts_with((string)$key, 'rating_')) unset($values[$key]);
            }
        }
        [$matched, $unmatched] = splitDestinationFields($writableColumns, $destinationKey, $values);
        $aliases = ['inquiry_email' => 'email', 'phone' => 'phone_number', 'enter_a_message' => 'comments'];
        foreach ($destinationTable === 'form_inquiries' ? $aliases : [] as $source => $target) {
            if (array_key_exists($source, $unmatched) && in_array($target, $writableColumns, true) && !array_key_exists($target, $matched)) {
                $matched[$target] = $unmatched[$source];
                unset($unmatched[$source]);
            }
        }
        $systemValues = [
            'inquiry_ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 40),
            'inquiry_user_id' => 0,
            'inquiry_status' => 'New',
            'inquiry_archived' => 0,
            'inquiry_notes' => '',
            'inquiry_form' => (string)$form['form_name'],
            'inquiry_content' => json_encode($matched, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'date_submitted' => date('YmdHis'),
            'url_origin' => substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 255),
        ];
        $matched = array_replace($matched, array_intersect_key($systemValues, array_flip($writableColumns)));
        $profileReview = $profileMemberId !== null && $destinationTable === 'users_reviews';
        if ($destinationTable === 'users_reviews' && !$profileReview) throw new RuntimeException('A review requires a valid member.');
        $profileLead = $profileMemberId !== null && $destinationTable === 'leads';
        if ($profileLead !== ($profileMemberId !== null && publicFormTargetsLeads($form))) {
            throw new RuntimeException('The form destination changed. Refresh the page and try again.');
        }
        $leadSettings = null;
        $invalidLeadEmails = 0;
        if ($destinationTable === 'leads') {
            require_once __DIR__ . '/member_leads.php';
            $leadSettings = memberLeadSettings($pdo);
            $originIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            if ($leadSettings['visitor_limit'] && filter_var($originIp, FILTER_VALIDATE_IP)) {
                $lockName = 'mjd_lead_' . substr(hash('sha256', $originIp), 0, 48);
                $lock = $pdo->prepare('SELECT GET_LOCK(?, 3)');
                $lock->execute([$lockName]);
                if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Lead submission lock unavailable.');
                $leadVisitorLock = $lockName;
                $recent = $pdo->prepare('SELECT COUNT(*) FROM leads WHERE origin_ip=? AND date_added>=?');
                $recent->execute([$originIp,date('YmdHis', time() - 86400)]);
                if ((int)$recent->fetchColumn() >= (int)$leadSettings['visitor_limit']) {
                    return ['ok'=>false,'message'=>'You have reached the lead submission limit. Please try again later.'];
                }
            }
            $matched = array_replace($matched, [
                'token'=>bin2hex(random_bytes(16)), 'date_added'=>date('YmdHis'), 'status'=>'New',
                'formname'=>$form['form_name'], 'origin_ip'=>$originIp,
                'url_from'=>substr((string)($_SERVER['HTTP_REFERER'] ?? ''),0,255),
            ]);
        }
        if ($profileReview || $profileLead) {
            $check = $pdo->prepare('SELECT user_id FROM users_data WHERE user_id=? AND active=2');
            $check->execute([$profileMemberId]);
            if (!$check->fetchColumn()) throw new RuntimeException('Member unavailable.');
            $trusted = $profileReview ? ['user_id'=>$profileMemberId,'member_id'=>(int)($_SESSION['member_id']??0),'review_status'=>0,'review_added'=>date('YmdHis'),'review_token'=>bin2hex(random_bytes(16)),'ip'=>$_SERVER['REMOTE_ADDR']??'','formname'=>$form['form_name']] : ['token'=>bin2hex(random_bytes(16)),'date_added'=>date('YmdHis'),'status'=>'New','formname'=>$form['form_name'],'origin_ip'=>$_SERVER['REMOTE_ADDR']??''];
            // if ($profileReview && $destinationTable === 'users_reviews') {
            //     // Legacy enum has no unspecified value; require explicit choice rather than invent it.
            //     if (!isset($matched['gender']) || !in_array($matched['gender'], ['male','female'],true)) throw new RuntimeException('Review gender is required by the legacy schema.');
            // }
            unset($unmatched['__profile_member_id']);
            $matched = array_replace($matched,array_intersect_key($trusted,array_flip($writableColumns)));
            if ($profileReview && $destinationTable === 'users_reviews') { foreach ($matched as $k=>$v) if (str_starts_with($k,'rating_') && !in_array((string)$v,['1','2','3','4','5'],true)) throw new RuntimeException('Invalid review rating.'); }
            $unmatched['__profile_member_id'] = (string)$profileMemberId;
        }
        $pdo->beginTransaction();
        $inquiryId = insertDynamicDestination($pdo, [$destinationTable, $destinationKey, $writableColumns], $matched, null, $profileReview);
        if ($profileLead && $destinationTable === 'leads') {
            memberLeadAddMatch($pdo,$inquiryId,$profileMemberId,'direct','website');
        } elseif ($leadSettings !== null) {
            $invalidLeadEmails = memberLeadAutoMatch($pdo,$inquiryId,$matched,$leadSettings);
        }
        $customValues = [];
        foreach ($unmatched as $name => $value) {
            $customValues[] = ['key' => $name, 'value' => $value];
        }

        if ($customValues) {
            if ($inquiryId === false || $inquiryId === '0' || $inquiryId === '') {
                throw new RuntimeException('The inquiry ID could not be retrieved.');
            }

            $saveCustomValue = $pdo->prepare(
                "INSERT INTO users_meta (`database`, database_id, `key`, `value`, date_added)
                 VALUES (?, ?, ?, ?, ?)"
            );

            $dateAdded = date('YmdHis');

            foreach ($customValues as $customValue) {
                $storedValue = is_array($customValue['value'])
                    ? json_encode($customValue['value'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
                    : (string)$customValue['value'];

                if ($storedValue === false) {
                    throw new RuntimeException('A customized field value could not be encoded.');
                }

                $saveCustomValue->execute([
                    $destinationTable,
                    $inquiryId,
                    $customValue['key'],
                    $storedValue,
                    $dateAdded,
                ]);
            }
        }

        $pdo->commit();
        commitConfiguredFormUploads();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Public form submission failed [dynamic-v4]: ' . $exception->getMessage());
        return ['ok' => false, 'message' => 'Your message could not be saved. Please try again.'];
    } finally {
        if ($leadVisitorLock !== null) {
            try {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$leadVisitorLock]);
            } catch (PDOException $exception) {
                error_log('Lead submission lock release failed.');
            }
        }
    }

    require_once __DIR__.'/email_templates.php';
    emailFormNotifications($pdo, $form, $emailValue, $values);
    if ($invalidLeadEmails > 0 && !empty($leadSettings['notify_invalid'])) {
        try {
            require_once __DIR__ . '/public_website.php';
            require_once __DIR__ . '/mailer.php';
            $adminEmail = getPublicWebsiteSettings($pdo)['contact_email'];
            if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                sendApplicationEmail($adminEmail, 'Lead matching skipped invalid member emails',
                    "Lead #$inquiryId skipped $invalidLeadEmails eligible member(s) with an invalid email address.");
            }
        } catch (Throwable $exception) {
            error_log('Lead matching notification could not be sent.');
        }
    }

    return ['ok'=>true, 'message'=>trim((string)($submissionSettings['success_message'] ?? '')) ?: ($shortcode === 'newsletter_modal_signup' ? 'Thank you! Your newsletter signup has been saved.' : 'Thank you! Your message has been sent successfully.'), 'mode'=>$submissionSettings['after_submit'] ?? 'alert'];
}

function renderPublicLoginForm(PDO $pdo, string $shortcode, string $csrfToken, string $email = '', ?string $action = null): string
{
    $form = getPublicFormByShortcode($pdo, $shortcode);
    $shortcodeKey = $shortcode;

    if (preg_match('/^\\[form=([a-zA-Z0-9\_-]+)\\]$/', trim($shortcode), $matches)) {
        $shortcodeKey = $matches[1];
    }

    if (
        !$form
        || (
            !publicFormIsLogin($form, $shortcodeKey)
        )
    ) {
        return '<div class="login-message" role="alert">The Member Login Form is not available. Please create it in Admin → Toolbox → Form Manager.</div>';
    }

    $html = '<form'.configuredFormAttributes($form, 'public-login-form', $action ?? ($_SERVER['PHP_SELF'] ?? ''), $form['form_name']).' method="post">';
    $html .= '<input type="hidden" name="public_form_shortcode" value="' . e($shortcodeKey) . '">';
    $html .= '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">';
    $html .= '<div class="public-form-honeypot" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;"><label>Leave this field empty<input type="text" name="website_address" tabindex="-1" autocomplete="off" data-fake-filler-ignore="true" hidden></label></div>';

    foreach ($form['fields'] as $field) {
        if ((string)($field['field_input_view'] ?? '1') === '0') {
            continue;
        }

        $type = publicFormFieldType($field);
        $name = trim((string)($field['field_name'] ?? ''));
        $label = trim((string)($field['field_text'] ?? ''));
        $placeholder = (string)($field['field_placeholder'] ?? '');
        $required = !empty($field['field_required']);
        $requiredAttribute = $required ? ' required' : '';
        $requiredMark = $required ? '<span class="required-mark" aria-hidden="true">*</span>' : '';
        $id = 'login-field-' . (int)$field['field_id'];
        $options = publicFormFieldOptions($field);
        $semantic = strtolower($name . ' ' . $label);

        $isEmailField = $type === 'email' || preg_match('/\\b(email|e-mail)\\b/i', $semantic);
        $isPasswordField = $type === 'password' || preg_match('/\\b(password|passcode)\\b/i', $semantic);

        if ($type === 'submit') {
            $buttonMeta = json_decode((string)($field['json_meta'] ?? ''), true);
            if (!empty($buttonMeta['adminOnly'])) continue;
            $html .= '<button class="login-submit" type="submit">' . e(in_array(strtolower(trim($label)), ['', 'submit message'], true) ? 'Login' : $label) . '</button>';
            continue;
        }

        if ($type === 'honeypot') {
            $html .= '<div class="public-form-honeypot" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;"><input type="text" name="extra_honeypot_' . (int)$field['field_id'] . '" tabindex="-1" autocomplete="off"></div>';
            continue;
        }

        if ($type === 'captcha') {
            $html .= renderConfiguredCaptcha($pdo);
            continue;
        }

        if ($type === 'section') {
            $html .= '<div class="login-field login-section-title">' . e($label) . '</div>';
            continue;
        }

        if ($type === 'html') {
            $widgetContent = $label . ' ' . (string)($field['field_ldesc'] ?? '');
            if (preg_match('/\[widget=[^\]\r\n]+\]/', $widgetContent)) {
                $html .= renderWidgetShortcodes($pdo, $widgetContent);
                continue;
            }
            if (isTrustedComponentReference($label)) {
                $html .= renderTrustedPhpComponent($label, [
                    'pdo' => $pdo,
                    'member' => null,
                    'form_id' => (int)($form['form_id'] ?? 0),
                    'field_id' => (int)$field['field_id'],
                    'user_id' => 0,
                    'context' => 'public-login',
                    'preview' => true,
                    'csrf' => $csrfToken,
                    'base_url' => $GLOBALS['config']['base_url']
                ]);
            } elseif ($label !== '') {
                $html .= '<div class="login-field login-description">' . nl2br(e($label)) . '</div>';
            }
            continue;
        }

        if ($type === 'help_alert') {
            $helpText = trim((string)($field['field_sdesc'] ?? $label));

            if ($helpText !== '') {
                $html .= '<div class="login-field login-help">' . nl2br(e($helpText)) . '</div>';
            }

            continue;
        }

        if ($name === '') {
            continue;
        }

        $isEmail = $type === 'email' || preg_match('/\b(email|e-mail)\b/i', $semantic);
        $isPassword = $type === 'password' || preg_match('/\b(password|passcode)\b/i', $semantic);
        $postName = $isEmail ? 'email' : ($isPassword ? 'password' : $name);

        $inputType = $isPassword ? 'password' : ($isEmail ? 'email' : match ($type) {
            'tel', 'phone_country' => 'tel',
            'number', 'price' => 'number',
            'url' => 'url',
            'date' => 'date',
            'datetime-local' => 'datetime-local',
            'hidden' => 'hidden',
            default => 'text',
        });

        $value = $isEmail ? $email : (string)($field['default_value'] ?? '');
        $help = trim((string)($field['field_sdesc'] ?? ''));
        $inputName = 'fields[' . e($postName) . ']';

        $html .= '<div class="login-field">';

        if ($inputType !== 'hidden') {
            $html .= '<label for="' . e($id) . '"><span>' . $requiredMark . e($label ?: $name) . '</span></label>';
        }

        if (in_array($type, ['textarea', 'richtext', 'richtext_image', 'richtext_elements', 'richtext_media'], true)) {
            $html .= '<textarea id="' . e($id) . '" name="' . $inputName . '" placeholder="' . e($placeholder) . '"' . $requiredAttribute . '>' . e($value) . '</textarea>';
        } elseif (in_array($type, ['select', 'country', 'state', 'top_category', 'years'], true)) {
            $html .= '<select id="' . e($id) . '" name="' . $inputName . '"' . $requiredAttribute . '>';
            $html .= '<option value="">' . e($placeholder ?: 'Select an option') . '</option>';

            foreach ($options as $option) {
                $html .= '<option value="' . e($option) . '"' . ($value === $option ? ' selected' : '') . '>' . e($option) . '</option>';
            }

            $html .= '</select>';
        } elseif ($type === 'radio' || $type === 'yes_no') {
            $choiceOptions = $type === 'yes_no' ? ['Yes', 'No'] : $options;
            $html .= '<div class="login-choice-group">';

            foreach ($choiceOptions as $index => $option) {
                $choiceId = $id . '-' . $index;
                $html .= '<label for="' . e($choiceId) . '"><input id="' . e($choiceId) . '" type="radio" name="' . $inputName . '" value="' . e($option) . '"' . $requiredAttribute . '> ' . e($option) . '</label>';
            }

            $html .= '</div>';
        } elseif ($type === 'checkbox_group') {
            $html .= '<div class="login-choice-group">';

            foreach ($options as $index => $option) {
                $choiceId = $id . '-' . $index;
                $html .= '<label for="' . e($choiceId) . '"><input id="' . e($choiceId) . '" type="checkbox" name="' . $inputName . '[]" value="' . e($option) . '"> ' . e($option) . '</label>';
            }

            $html .= '</div>';
        } else {
            $autocomplete = $isPassword ? 'current-password' : ($isEmail ? 'username' : 'off');
            $html .= '<input id="' . e($id) . '" type="' . e($inputType) . '" name="' . $inputName . '" value="' . e($value) . '" placeholder="' . e($placeholder) . '" autocomplete="' . $autocomplete . '"' . $requiredAttribute . '>';
        }

        if ($help !== '') {
            $html .= '<small class="login-help-text">' . e($help) . '</small>';
        }

        $html .= '</div>';
    }

    $html .= '</form>'.configuredFormStyleScript($form);

    return $html;
}

function processPublicLoginSubmission(PDO $pdo, string $shortcode): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['ok' => false, 'message' => 'Invalid request.'];
    }

    if (!hash_equals(csrfToken(), (string)($_POST['csrf_token'] ?? ''))) {
        return ['ok' => false, 'message' => 'Your session expired. Refresh the page and try again.'];
    }

    if (!empty($_POST['website_address'])) {
        return ['ok' => false, 'message' => 'The email address or password is incorrect.'];
    }

    $form = getPublicFormByShortcode($pdo, $shortcode);

    $shortcodeKey = trim($shortcode);

    if (preg_match('/^\\[form=([a-zA-Z0-9\_-]+)\\]$/', $shortcodeKey, $matches)) {
        $shortcodeKey = $matches[1];
    }

    if (
        !$form
        || (
            !publicFormIsLogin($form, $shortcodeKey)
        )
    ) {
        return ['ok' => false, 'message' => 'The Member Login Form is currently unavailable.'];
    }

    $captchaError = configuredCaptchaError($pdo, $form['fields']);
    if ($captchaError !== '') return ['ok' => false, 'message' => $captchaError];
    $hasEmailField = false;
    $hasPasswordField = false;

    foreach ($form['fields'] as $field) {
        $fieldName = trim((string)($field['field_name'] ?? ''));
        $fieldLabel = trim((string)($field['field_text'] ?? ''));
        $semantic = strtolower($fieldName . ' ' . $fieldLabel);
        $fieldType = publicFormFieldType($field);

        if ($fieldType === 'email' || preg_match('/\b(email|e-mail)\b/i', $semantic)) {
            $hasEmailField = true;
        }

        if ($fieldType === 'password' || preg_match('/\b(password|passcode)\b/i', $semantic)) {
            $hasPasswordField = true;
        }
    }

    if (!$hasEmailField || !$hasPasswordField) {
        return ['ok' => false, 'message' => 'The Login Form must include an email field and a password field.'];
    }

    $submitted = $_POST['fields'] ?? [];

    if (!is_array($submitted)) {
        $submitted = [];
    }

    $email = trim((string)($submitted['email'] ?? ''));
    $password = (string)($submitted['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        return ['ok' => false, 'message' => 'Enter a valid email address and password.'];
    }

    $statement = $pdo->prepare(
        'SELECT user_id, first_name, last_name, email, password, active
         FROM users_data
         WHERE email = ?
         LIMIT 1'
    );

    $statement->execute([$email]);
    $member = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$member || !password_verify($password, (string)$member['password'])) {
        return ['ok' => false, 'message' => 'The email address or password is incorrect.'];
    }

    if (!isActiveMemberRecord($member['active'])) {
        return ['ok' => false, 'message' => 'Your account is not active yet. Please contact support or your administrator.'];
    }

    session_regenerate_id(true);

    $_SESSION['member_id'] = (int)$member['user_id'];
    $_SESSION['member_email'] = (string)$member['email'];
    $_SESSION['member_name'] = trim(
        (string)$member['first_name'] . ' ' . (string)$member['last_name']
    );

    $lastLogin = $pdo->prepare(
        'UPDATE users_data SET last_login = ? WHERE user_id = ?'
    );

    $lastLogin->execute([date('YmdHis'), (int)$member['user_id']]);

    require_once __DIR__.'/email_templates.php';
    emailFormNotifications($pdo, $form, (string)$member['email'], [], (int)$member['user_id']);
    return ['ok' => true, 'message' => 'Login successful.'];
}
