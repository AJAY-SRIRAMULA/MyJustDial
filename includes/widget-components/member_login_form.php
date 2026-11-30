<?php
require_once __DIR__ . '/../public_forms.php';

return [
    'render' => static function (PDO $pdo): string {
        global $config;
        $email = (string)($GLOBALS['day11LoginEmail'] ?? '');
        return renderPublicLoginForm($pdo, '[form=member_login]', csrfToken(), $email,
            $config['base_url'] . '/public/login.php');
    },
];
