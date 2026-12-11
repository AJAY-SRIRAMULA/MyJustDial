<?php
require_once __DIR__ . '/widgets.php';
require_once __DIR__ . '/public_forms.php';
function smPages(): array
{
    $pages = ['' => 'Unassigned', 'member_search' => 'Member Search Result', 'member_profile' => 'Member Profile Page', 'post_single' => 'Post Single Page', 'post_search' => 'Post Search Result', 'global_search' => 'Global Website Search', 'personal_feed' => 'Personal Post Feed'];
    foreach (glob(__DIR__ . '/../public/*.php') as $file) {
        $name = basename($file, '.php');
        if (in_array($name, ['search', 'member', 'razorpay-order', 'member-category-options', 'form-submit', 'destination-test', 'test-destination'], true)) continue;
        $pages[$name] = ucwords(str_replace('-', ' ', $name));
    }
    return $pages;
}
function smReady(PDO $pdo): bool
{
    try {
        $pdo->query('SELECT manager_page,manager_created FROM sidebars LIMIT 0');
        return true;
    } catch (PDOException $e) {
        error_log('Sidebar Manager readiness check failed: ' . $e->getMessage());
        return false;
    }
}

function smWidgets(PDO $pdo, int $id): array
{
    $q = $pdo->prepare("SELECT * FROM data_widgets_rel WHERE sidebar_id=? AND page_type='sidebar_manager' ORDER BY display_order,rel_id");
    $q->execute([$id]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $rel) {
        if (ctype_digit((string)$rel['widget_id'])) {
            $byId = $pdo->prepare('SELECT * FROM data_widgets WHERE widget_id=?');
            $byId->execute([(int)$rel['widget_id']]);
            $widget = $byId->fetch(PDO::FETCH_ASSOC);
        } else {
            $widget = widgetByReference($pdo, (string)$rel['widget_id'], false);
        }
        $out[] = array_merge(['resolved_widget_id' => (int)($widget['widget_id'] ?? 0)], $widget ?: ['widget_name' => $rel['widget_id'] . ' (missing widget)', 'widget_viewport' => 'missing'], $rel);
    }
    return $out;
}

// Use the same public shortcode mapping as Widget Manager, not the placement ID.
function smWidgetPublicShortcode(PDO $pdo, array $placement): string
{
    $widgetId = (int)($placement['resolved_widget_id'] ?? 0);
    if ($widgetId <= 0) return '';
    $placement['widget_id'] = $widgetId;
    return widgetPublicShortcode($pdo, $placement);
}

function smRender(PDO $pdo, int $id, bool $preview = false): string
{
    require_once __DIR__ . '/public_shortcodes.php';
    static $rendering = [];
    if (isset($rendering[$id]) || count($rendering) >= 12) return '';
    $rendering[$id] = true;
    try {
        $out = '';
        foreach (smWidgets($pdo, $id) as $widget) {
            if (!$widget['active'] || $widget['widget_viewport'] !== 'front') continue;
            $previous = $GLOBALS['sidebar_preview'] ?? false;
            $previousScope = $GLOBALS['sidebar_shortcode_scope'] ?? false;
            $GLOBALS['sidebar_shortcode_scope'] = true;
            $GLOBALS['sidebar_preview'] = $preview;
            try {
                $body = renderPublicShortcodes($pdo, smWidgetPublicShortcode($pdo, $widget));
            } finally {
                $GLOBALS['sidebar_preview'] = $previous;
                $GLOBALS['sidebar_shortcode_scope'] = $previousScope;
            }
            $visible = preg_replace('~<(style|script)\b[^>]*>.*?</\1>~is', '', $body);
            if (trim($visible) === '') continue;
            if (trim(strip_tags($body)) === '' && trim((string)($widget['widget_data'] ?? '')) === '') continue;
            // The member contact form may be assigned directly as a widget, without its legacy card component.
            $profile = $GLOBALS['sidebar_profile_context'] ?? null;
            if (
                !$preview && is_array($profile) && isset($profile['name'])
                && strpos($body, 'name="public_form_shortcode" value="bootstrap_get_match"') !== false
                && strpos($body, 'profile-lead-panel') === false
            ) {
                $body = '<section class="profile-box profile-lead-panel"><h2>Contact ' . e($profile['name']) . '</h2>' . $body . '</section>';
            }
            $out .= '<section class="managed-sidebar-widget">' . $body . '</section>';
        }
        return $out;
    } finally {
        unset($rendering[$id]);
    }
}
function smPublic(PDO $pdo, string $page, ?callable $fallback = null): string
{
    if (!smReady($pdo)) return '';
    $q = $pdo->prepare('SELECT sidebar_id,short_code,active FROM sidebars WHERE manager_page=? ORDER BY sidebar_id DESC');
    $q->execute([$page]);
    $out = '';
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['active']) {
            require_once __DIR__ . '/public_shortcodes.php';
            $out .= renderPublicShortcodes($pdo, '[sidebar=' . $row['short_code'] . ']');
        }
    }
    return $out;
}

function smShortcodes(PDO $pdo, string $html): string
{
    if (strpos($html, '[sidebar=') === false) return $html;
    return preg_replace_callback('/\[sidebar=([^\]\r\n]+)\]/', function ($m) use ($pdo) {
        if (!smReady($pdo)) return '';
        $q = $pdo->prepare('SELECT sidebar_id FROM sidebars WHERE (short_code=? OR name=?) AND active=1 ORDER BY (short_code=?) DESC,sidebar_id LIMIT 1');
        $ref = trim($m[1]);
        $q->execute([$ref, $ref, $ref]);
        $id = $q->fetchColumn();
        return $id ? smRender($pdo, (int)$id) : '';
    }, $html);
}
