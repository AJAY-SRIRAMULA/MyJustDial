<?php
require_once __DIR__ . '/public_shortcodes.php';

const MEMBER_LOGIN_CHILD_WIDGET = 'd1100000000000000000000000000001';
const MEMBER_LOGIN_PARENT_WIDGET = 'd1100000000000000000000000000002';

function renderStandaloneLoginWidget(PDO $pdo, array $widget, string $email = ''): string
{
    // Standalone forms must not use the embedded-widget field renaming handler.
    $previous = $GLOBALS['day11LoginEmail'] ?? null;
    $GLOBALS['day11LoginEmail'] = $email;
    try {
        $content = composeWidgetContent($pdo, $widget);
    } finally {
        if ($previous === null) unset($GLOBALS['day11LoginEmail']);
        else $GLOBALS['day11LoginEmail'] = $previous;
    }
    return '<style>' . str_ireplace('</style', '<\/style', $content['css']) . '</style>'
        . $content['html'] . '<script>' . str_ireplace('</script', '<\/script', $content['js']) . '</script>';
}

function memberLoginWidget(PDO $pdo, string $reference): ?array
{
    $widget = widgetByReference($pdo, $reference, false);
    return $widget && ($widget['widget_viewport'] ?? '') === 'front' ? $widget : null;
}
