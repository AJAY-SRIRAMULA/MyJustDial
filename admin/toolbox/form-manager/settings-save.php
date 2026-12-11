<?php

require __DIR__ . '/../../../includes/bootstrap.php';
require __DIR__ . '/../../../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/admin/toolbox/form-manager/index.php');
}

verifyCsrf();

$id = (int) ($_POST['form_id'] ?? 0);

$q = $pdo->prepare("SELECT * FROM forms WHERE form_id = ?");
$q->execute([$id]);
$f = $q->fetch(PDO::FETCH_ASSOC);

if (!$f) {
    flash('warning', 'Form not found.');
    redirect('/admin/toolbox/form-manager/index.php');
}

$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

$table = (string) ($_POST['table'] ?? '');

if (
    $table &&
    (
        !in_array($table, $tables, true) ||
        !preg_match('/^[A-Za-z0-9_]+$/', $table)
    )
) {
    flash('danger', 'The selected destination table is invalid.');
    redirect('/admin/toolbox/form-manager/settings.php?id=' . $id);
}

$columns = [];

if ($table) {
    $q = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ?
    ");
    $q->execute([$table]);
    $columns = $q->fetchAll(PDO::FETCH_COLUMN);
}

$pk = (string) ($_POST['primary_key'] ?? '');

$primaryColumns = [];

if ($table) {
    $q = $pdo->prepare('
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = ?
            AND COLUMN_KEY = "PRI"
    ');
    $q->execute([$table]);
    $primaryColumns = $q->fetchAll(PDO::FETCH_COLUMN);
}

if ($pk && !in_array($pk, $primaryColumns, true)) {
    flash('danger', 'The selected key is not a primary key for this table.');
    redirect('/admin/toolbox/form-manager/settings.php?id=' . $id);
}

$s = [
    'label_position' => ($_POST['label_position'] ?? '') === 'left' ? 'left' : 'above',
    'label_placeholder' => !empty($_POST['label_placeholder']) ? 1 : 0,
    'input_class' => trim((string) ($_POST['input_class'] ?? 'form-control')),
    'after_submit' => in_array($_POST['after_submit'] ?? '', ['none','message','alert','redirect','member'], true) ? $_POST['after_submit'] : 'message',
    'success_message' => trim((string) ($_POST['success_message'] ?? '')),
    'redirect_url' => trim((string) ($_POST['redirect_url'] ?? '')),
    'target_selector' => trim((string) ($_POST['target_selector'] ?? '#main-content')),
    'email_user' => (string)($_POST['email_user'] ?? '0') === '1' ? 1 : 0,
    'email_template' => trim((string) ($_POST['email_template'] ?? '')),
    'email_template_admin' => trim((string) ($_POST['email_template_admin'] ?? '')),
    'email_admin' => (string)($_POST['email_admin'] ?? '0') === '1' ? 1 : 0,
    'admin_email' => trim((string) ($_POST['admin_email'] ?? '')),
    'form_element_id' => trim((string) ($_POST['form_element_id'] ?? '')),
    'form_class' => trim((string) ($_POST['form_class'] ?? '')),
    'form_style' => trim((string) ($_POST['form_style'] ?? '')),
    'form_url' => trim((string) ($_POST['form_url'] ?? '')),
    'form_action_div' => trim((string) ($_POST['form_action_div'] ?? '')),
    'table' => $table,
    'primary_key' => $pk
];

try {
    $pdo->beginTransaction();

    $lock = $pdo->prepare('SELECT form_name, short_code, form_action_type FROM forms WHERE form_id = ? FOR UPDATE');
    $lock->execute([$id]);
    $current = $lock->fetch(PDO::FETCH_ASSOC);
    if (!$current) throw new DomainException('Form not found.');
    $oldName = (string)$current['form_name'];
    $newName = trim((string)($_POST['form_name'] ?? $oldName));
    if ($newName !== $oldName) {
        if (!preg_match('/^[A-Za-z0-9_-]{1,248}$/D', $newName)) {
            throw new DomainException('Invalid form system name.');
        }
        $reserved = '/(?:signup|login|contact|member|profile|listing|about|newsletter|review|lead|bootstrap|whmcs|find_members)/i';
        $identity = $pdo->prepare("SELECT 1 FROM users_meta WHERE `database` = 'forms' AND database_id = ? AND (`key` = 'member_form_seeded' OR `key` LIKE 'public_shortcode_%') LIMIT 1");
        $identity->execute([$id]);
        if ($current['form_action_type'] === 'default' || $identity->fetchColumn() || preg_match($reserved, $oldName) || preg_match($reserved, $newName) || (!empty($current['short_code']) && $current['short_code'] !== '[form='.$oldName.']')) {
            throw new DomainException('Integrated system forms are protected from renaming.');
        }
        $collision = $pdo->prepare("SELECT form_id FROM forms WHERE form_id <> ? AND (form_name = ? OR short_code = ?) LIMIT 1");
        $collision->execute([$id, $newName, '[form='.$newName.']']);
        $alias = $pdo->prepare("SELECT database_id FROM users_meta WHERE `database` = 'forms' AND `key` = 'form_previous_system_name' AND value = ? AND database_id <> ? LIMIT 1");
        $alias->execute([$newName, $id]);
        if ($collision->fetchColumn() || $alias->fetchColumn()) throw new DomainException('That form system name is already in use.');
        $pdo->prepare('UPDATE form_fields SET form_name = ? WHERE form_name = ?')->execute([$newName, $oldName]);
        $pdo->prepare('UPDATE forms SET form_name = ?, short_code = ? WHERE form_id = ?')->execute([$newName, '[form='.$newName.']', $id]);
        $pdo->prepare("INSERT INTO users_meta (`database`, database_id, `key`, `value`, date_added) VALUES ('forms', ?, 'form_previous_system_name', ?, ?)")->execute([$id, $oldName, date('YmdHis')]);
    }

    $q = $pdo->prepare("
        UPDATE forms
        SET form_title = ?,
            email_template_admin = ?,
            form_table = ?,
            table_index = ?,
            form_element_id = ?,
            form_class = ?,
            form_style = ?,
            form_url = ?,
            form_action_div = ?,
            form_email_on = ?,
            email_template = ?,
            email_admin = ?,
            form_email_recipient = ?
        WHERE form_id = ?
    ");

    $q->execute([
        trim((string) ($_POST['form_title'] ?? $f['form_title'])) ?: $f['form_title'],
        $s['email_template_admin'],
        $table,
        $pk,
        $s['form_element_id'],
        $s['form_class'],
        $s['form_style'],
        $s['form_url'],
        $s['form_action_div'],
        $s['email_user'],
        $s['email_template'],
        $s['email_admin'],
        $s['admin_email'],
        $id
    ]);

    $pdo->prepare("
        DELETE FROM users_meta
        WHERE `database` = 'forms'
            AND database_id = ?
            AND `key` = 'form_settings_json'
    ")->execute([$id]);

    $pdo->prepare("
        INSERT INTO users_meta (`database`, database_id, `key`, `value`, date_added)
        VALUES ('forms', ?, 'form_settings_json', ?, ?)
    ")->execute([
        $id,
        json_encode($s),
        date('YmdHis')
    ]);

    $pdo->commit();

    flash('success', 'Settings saved.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    flash('danger', $e instanceof DomainException ? $e->getMessage() : 'Unable to save settings.');
}

redirect('/admin/toolbox/form-manager/settings.php?id=' . $id);