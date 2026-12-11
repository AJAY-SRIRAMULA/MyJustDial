<?php
require_once __DIR__ . "/widget_components.php";
require_once __DIR__ . "/form_fields.php";

function newWidgetShortCode(PDO $pdo): string
{
    $query = $pdo->prepare('SELECT COUNT(*) FROM data_widgets WHERE short_code = ?');
    do {
        $shortCode = bin2hex(random_bytes(16));
        $query->execute([$shortCode]);
    } while ((int)$query->fetchColumn() !== 0);
    return $shortCode;
}

function setWidgetMetaValue(PDO $pdo, int $widgetId, string $key, string $value): void
{
    if (!tableExists($pdo, 'users_meta')) {
        throw new RuntimeException('The users_meta table is required to map readable widget shortcodes.');
    }

    $find = $pdo->prepare("SELECT meta_id FROM users_meta WHERE `database`='data_widgets' AND database_id=? AND `key`=? ORDER BY meta_id ASC LIMIT 1");
    $find->execute([$widgetId, $key]);
    $metaId = $find->fetchColumn();

    if ($metaId) {
        $update = $pdo->prepare('UPDATE users_meta SET value=?, date_added=? WHERE meta_id=?');
        $update->execute([$value, date('YmdHis'), (int)$metaId]);
        return;
    }

    $insert = $pdo->prepare("INSERT INTO users_meta (`database`,database_id,`key`,`value`,date_added) VALUES ('data_widgets',?,?,?,?)");
    $insert->execute([$widgetId, $key, $value, date('YmdHis')]);
}

function widgetMetaValue(PDO $pdo, int $widgetId, string $key): string
{
    if (!tableExists($pdo, 'users_meta')) return '';
    $query = $pdo->prepare("SELECT value FROM users_meta WHERE `database`='data_widgets' AND database_id=? AND `key`=? ORDER BY meta_id ASC LIMIT 1");
    $query->execute([$widgetId, $key]);
    return (string)($query->fetchColumn() ?: '');
}

function newWidgetPublicAlias(PDO $pdo, string $widgetName, int $widgetId = 0): string
{
    $base = trim($widgetName);
    if ($base === '') $base = 'Widget';
    $base = substr($base, 0, 180);

    $sql = "SELECT COUNT(*) FROM users_meta WHERE `database`='data_widgets' AND `key`='widget_shortcode' AND value=?";
    if ($widgetId > 0) $sql .= ' AND database_id <> ?';
    $check = $pdo->prepare($sql);
    $alias = $base;
    $suffix = 2;
    do {
        $params = [$alias];
        if ($widgetId > 0) $params[] = $widgetId;
        $check->execute($params);
        if ((int)$check->fetchColumn() === 0) break;
        $tail = ' (' . $suffix++ . ')';
        $alias = substr($base, 0, 180 - strlen($tail)) . $tail;
    } while (true);

    return $alias;
}

function ensureWidgetShortcodeMapping(PDO $pdo, array $widget): array
{
    $widgetId = (int)($widget['widget_id'] ?? 0);
    if ($widgetId <= 0) throw new RuntimeException('Invalid widget identifier.');
    if (!tableExists($pdo, 'users_meta')) {
        throw new RuntimeException('The users_meta table is required to map readable widget shortcodes.');
    }

    $storedCode = trim((string)($widget['short_code'] ?? ''));
    $hexCode = '';
    $legacyCode = '';

    if (preg_match('/^[a-f0-9]{32}$/i', $storedCode)) {
        $hexCode = strtolower($storedCode);
    } elseif (preg_match('/^data_widgets-([a-f0-9]{32})\.bd$/i', $storedCode, $match)) {
        $hexCode = strtolower($match[1]);
        $legacyCode = $storedCode;
    } else {
        $hexCode = newWidgetShortCode($pdo);
        $legacyCode = $storedCode;
    }

    if ($storedCode !== $hexCode) {
        if ($legacyCode !== '') {
            setWidgetMetaValue($pdo, $widgetId, 'widget_legacy_shortcode', $legacyCode);
        }
        $update = $pdo->prepare('UPDATE data_widgets SET short_code=? WHERE widget_id=?');
        $update->execute([$hexCode, $widgetId]);
    }

    $widgetName = trim((string)($widget['widget_name'] ?? 'Widget'));
    $alias = widgetMetaValue($pdo, $widgetId, 'widget_shortcode');
    if ($alias !== $widgetName) {
        $alias = newWidgetPublicAlias($pdo, $widgetName, $widgetId);
        setWidgetMetaValue($pdo, $widgetId, 'widget_shortcode', $alias);
    }

    $widget['short_code'] = $hexCode;
    $widget['public_shortcode'] = $alias;
    return $widget;
}

function ensureWidgetShortcodeMappings(PDO $pdo): void
{
    if (!tableExists($pdo, 'data_widgets')) return;
    $widgets = $pdo->query('SELECT * FROM data_widgets ORDER BY widget_id ASC')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($widgets as $widget) ensureWidgetShortcodeMapping($pdo, $widget);
}

function widgetPublicShortcode(PDO $pdo, array $widget): string
{
    $mapped = ensureWidgetShortcodeMapping($pdo, $widget);
    return '[widget=' . $mapped['public_shortcode'] . ']';
}

function widgetByReference(PDO $pdo, string $reference, bool $map = true): ?array
{
    if (!tableExists($pdo, 'data_widgets')) return null;
    $reference = trim($reference);
    if (!preg_match('/^[^\]\r\n]{1,255}$/', $reference)) return null;

    $statement = $pdo->prepare('SELECT * FROM data_widgets WHERE short_code = ? LIMIT 1');
    $statement->execute([$reference]);
    $widget = $statement->fetch(PDO::FETCH_ASSOC);

    if (!$widget && tableExists($pdo, 'users_meta')) {
        $mapped = $pdo->prepare("SELECT w.* FROM users_meta m INNER JOIN data_widgets w ON w.widget_id=m.database_id WHERE m.`database`='data_widgets' AND m.`key` IN ('widget_shortcode','widget_legacy_shortcode') AND m.value=? ORDER BY CASE m.`key` WHEN 'widget_shortcode' THEN 0 ELSE 1 END, m.meta_id ASC LIMIT 1");
        $mapped->execute([$reference]);
        $widget = $mapped->fetch(PDO::FETCH_ASSOC);
    }

    if (!$widget && ctype_digit($reference)) {
        $byId = $pdo->prepare('SELECT * FROM data_widgets WHERE widget_id = ? LIMIT 1');
        $byId->execute([(int)$reference]);
        $widget = $byId->fetch(PDO::FETCH_ASSOC);
    }

    if (!$widget) {
        $byName = $pdo->prepare('SELECT * FROM data_widgets WHERE widget_name = ? LIMIT 2');
        $byName->execute([$reference]);
        $rows = $byName->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 1) $widget = $rows[0];
    }
    return $widget ? ($map ? ensureWidgetShortcodeMapping($pdo, $widget) : $widget) : null;
}

function composeWidgetContent(PDO $pdo, array $widget, array $seen = [], int $depth = 0, bool $allowForms = true): array
{
    $widgetId = (int)($widget['widget_id'] ?? 0);
    if ($depth >= 12 || $widgetId <= 0 || in_array($widgetId, $seen, true)) {
        return ['html' => '<span class="widget-unavailable">Widget composition unavailable</span>', 'css' => '', 'js' => ''];
    }

    $seen[] = $widgetId;
    $html = (string)($widget['widget_data'] ?? '');
    // Portable site-root URL for managed widget links (no PHP execution).
    $html = str_replace('{{base_url}}', htmlspecialchars(rtrim((string)($GLOBALS['config']['base_url'] ?? ''), '/'), ENT_QUOTES, 'UTF-8'), $html);
    // Sidebar templates may use escaped values from the current public page.
    if (!empty($GLOBALS['sidebar_shortcode_scope'])) {
        $ctx = $GLOBALS['sidebar_profile_context'] ?? [];
        $article = $GLOBALS['article'] ?? [];
        $url = (string)($ctx['listing'] ?? ((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http').'://'.($_SERVER['HTTP_HOST'] ?? '').($_SERVER['REQUEST_URI'] ?? '')));
        $values = ['member_name'=>$ctx['name'] ?? '', 'category'=>$ctx['category'] ?? '',
            'category_url'=>$ctx['categoryUrl'] ?? '', 'location'=>$ctx['member']['country_ln'] ?? '',
            'category_location_url'=>isset($ctx['categoryUrl']) ? $ctx['categoryUrl'].'&location='.rawurlencode((string)($ctx['member']['country_ln'] ?? '')) : '',
            'share_url'=>rawurlencode($url), 'post_date'=>$article['post_date'] ?? ''];
        // Context-dependent widgets are intentionally blank in an unrelated page or admin preview.
        if ((str_contains($html, '{{sidebar.member_name}}') || str_contains($html, '{{sidebar.category_url}}')) && !$ctx && empty($GLOBALS['sidebar_preview'])) $html = '';
        if (str_contains($html, '{{sidebar.post_date}}') && empty($values['post_date'])) $html = '';
        $html = preg_replace_callback('/\{\{sidebar\.([a-z_]+)\}\}/', static fn($m) => htmlspecialchars((string)($values[$m[1]] ?? ''), ENT_QUOTES, 'UTF-8'), $html);
    }
    $css = (string)($widget['widget_style'] ?? '');
    $js = (string)($widget['widget_javascript'] ?? '');
    $js = preg_replace('#^\s*<script(?:\s[^>]*)?>|</script>\s*$#i', '', $js);
    $nestedCss = [];
    $nestedJs = [];

    $html = preg_replace_callback('/\[widget=([^\]\r\n]+)\]/', function ($match) use ($pdo, $seen, $depth, &$nestedCss, &$nestedJs, $allowForms) {
        $child = widgetByReference($pdo, $match[1], false);
        if (!$child || (string)($child['widget_viewport'] ?? '') !== 'front') {
            return '<span class="widget-unavailable">Widget unavailable</span>';
        }
        $composition = composeWidgetContent($pdo, $child, $seen, $depth + 1, $allowForms);
        if ($composition['css'] !== '') $nestedCss[] = $composition['css'];
        if ($composition['js'] !== '') $nestedJs[] = $composition['js'];
        return $composition['html'];
    }, $html);

    $html = preg_replace_callback(widgetComponentPattern(), static function ($match) use ($pdo) {
        $component = loadWidgetComponent($match[1]);
        return $component ? ($component['render'])($pdo) : '<span class="widget-unavailable">Widget component unavailable</span>';
    }, $html);
    // Resolve form references from saved widget content, including child widgets.
    if (strpos($html, '[form=') !== false) {
        require_once __DIR__ . '/public_shortcodes.php';
        $html = $allowForms ? renderFormReferences($pdo, $html) : preg_replace('/\[form=[^\]\r\n]+\]/', '<span class="widget-unavailable">A complete form must be placed outside another form.</span>', $html);
    }
    // Expand explicitly configured navigation shortcodes only.
    if (strpos($html, '[menu=') !== false) {
        require_once __DIR__ . '/menu_manager.php';
        global $config;
        $html = mmShortcodes($pdo, $html, $config['base_url'] ?? '');
    }
    if (strpos($html, '[sidebar=') !== false) {
        require_once __DIR__ . '/sidebar_manager.php';
        $html = smShortcodes($pdo, $html);
    }
    $combinedCss = implode("\n", array_filter([$css, ...$nestedCss]));
    $combinedJs = implode("\n", array_filter([$js, ...$nestedJs]));
    return ['html' => $html, 'css' => $combinedCss, 'js' => $combinedJs];
}

function renderWidgetShortcodes(PDO $pdo, string $content): string
{
    $parts = preg_split('/(\[widget=[^\]\r\n]+\])/', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
    $result = '';
    foreach ($parts as $part) {
        if (!preg_match('/^\[widget=([^\]\r\n]+)\]$/', $part, $match)) {
            $result .= nl2br(e($part));
            continue;
        }
        $widget = widgetByReference($pdo, $match[1], false);
        if (!$widget || (string)$widget['widget_viewport'] !== 'front') {
            $result .= '<span class="widget-unavailable">Widget unavailable</span>';
            continue;
        }
        $composition = composeWidgetContent($pdo, $widget, [], 0, false);
        $widgetHtml = $composition['html'];
        if (preg_match('/<\/?form\b/i', $widgetHtml)) {
            $result .= '<span class="widget-unavailable">A complete form must be placed outside another form.</span>';
            continue;
        }
        $widgetHtml = preg_replace_callback('/<(?:input|select|textarea)\b[^>]*>/i', static function ($tag) {
            if (preg_match('/\btype\s*=\s*["\']?(?:password|submit|reset|button)\b/i', $tag[0])) return $tag[0];
            return preg_replace_callback('/(?<![\w-])name\s*=\s*(?:(["\'])(.*?)\1|([^\s>]+))/i', static function ($m) {
            $original = trim(html_entity_decode(($m[1] ?? '') !== '' ? $m[2] : ($m[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (!preg_match('/^([a-zA-Z0-9_.-]{1,190})(\[\])?$/D', $original, $nameParts)) return $m[0];
            $submitName = 'widget_fields[' . $nameParts[1] . ']' . ($nameParts[2] ?? '');
            return 'name="' . htmlspecialchars($submitName, ENT_QUOTES, 'UTF-8') . '" data-widget-original-name="' . htmlspecialchars($original, ENT_QUOTES, 'UTF-8') . '" data-widget-submit-name="' . htmlspecialchars($submitName, ENT_QUOTES, 'UTF-8') . '"';
            }, $tag[0]);
        }, $widgetHtml);
        $css = str_replace('</style', '<\/style', $composition['css']);
        $js = preg_replace('#^\s*<script(?:\s[^>]*)?>|</script>\s*$#i', '', $composition['js']);
        $js = str_replace('</script', '<\/script', $js);
        $result .= '<div class="embedded-widget-inline" data-widget-id="' . (int)$widget['widget_id'] . '"><style>' . $css . '</style>' . $widgetHtml . '<script>' . $js . '</script></div>';
    }
    return $result;
}

// Collect only administrator-configured controls from widgets attached to this form.
// Do not trust arbitrary POST keys or use submitted widget IDs as authority.
function configuredWidgetFieldNames(PDO $pdo, array $fields): array
{
    $names = [];
    $walk = function (string $content, array $seen = []) use ($pdo, &$names, &$walk): void {
        if (count($seen) >= 12) return;
        if (!preg_match_all('/\[widget=([^\]\r\n]+)\]/', $content, $refs)) return;
        foreach ($refs[1] as $ref) {
            $widget = widgetByReference($pdo, $ref, false);
            if (!$widget || ($widget['widget_viewport'] ?? '') !== 'front') continue;
            $id = (int)$widget['widget_id'];
            if (in_array($id, $seen, true)) continue;
            $html = (string)$widget['widget_data'];
            // Only named input/select/textarea controls, not arbitrary HTML attributes.
            preg_match_all('/<(?:input|select|textarea)\b[^>]*>/i', $html, $controls);
            foreach ($controls[0] as $tag) {
                if (preg_match('/\btype\s*=\s*["\']?(?:password|submit|reset|button)\b/i', $tag)) continue;
                if (!preg_match('/(?<![\w-])name\s*=\s*(?:(["\'])(.*?)\1|([^\s>]+))/i', $tag, $attr)) continue;
                $original = html_entity_decode(($attr[1] ?? '') !== '' ? $attr[2] : ($attr[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('/^([a-zA-Z0-9_.-]{1,190})(\[\])?$/D', $original, $m)) continue;
                if (preg_match('/(?:^|[^a-z0-9])(?:password|passcode|passwd|pwd)(?:$|[^a-z0-9])/i', $m[1])) continue;
                $names[$m[1]] = preg_match('/\btype\s*=\s*["\']?file\b/i', $tag) ? 'file' : 'value';
            }
            $walk($html, [...$seen, $id]);
        }
    };
    foreach ($fields as $field) {
        if (formFieldInternalType((string)$field['field_type']) !== 'html' || (string)($field['field_input_view'] ?? '1') === '0') continue;
        $walk((string)$field['field_text'].' '.(string)($field['field_ldesc'] ?? ''));
    }
    return $names;
}

function submittedConfiguredWidgetFields(PDO $pdo, array $fields, $submitted): array
{
    if (!is_array($submitted)) $submitted = [];
    $allowed = configuredWidgetFieldNames($pdo, $fields);
    $values = [];
    foreach (array_intersect_key($submitted, $allowed) as $name => $value) {
        if ($allowed[$name] === 'file') continue;
        if (is_array($value)) {
            if (count($value) > 100 || count(array_filter($value, 'is_scalar')) !== count($value)) continue;
            $value = json_encode(array_values($value), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        }
        if (!is_scalar($value) || strlen((string)$value) > 65535) continue;
        $values[$name] = trim((string)$value);
    }
    require_once __DIR__ . '/form_uploads.php';
    foreach ($allowed as $name => $type) {
        if ($type !== 'file') continue;
        $path = configuredFormUpload('widget_fields', $name);
        if ($path !== null) $values[$name] = $path;
    }
    return $values;
}
