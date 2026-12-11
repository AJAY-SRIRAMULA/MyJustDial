<?php
require __DIR__ . '/../../../includes/bootstrap.php';
require __DIR__ . '/../../../includes/auth.php';
require __DIR__ . '/../../../includes/sidebar_manager.php';
$pageTitle = 'Sidebar Manager';
$activeMenu = 'sidebars';
$extraHead = '<link rel="stylesheet" href="' . e($config['base_url']) . '/assets/css/sidebar-manager.css?v=20261208-3">';
$id = max(0, (int)($_GET['id'] ?? 0));
$ready = smReady($pdo);
$error = '';
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $id = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM sidebars WHERE sidebar_id=? FOR UPDATE');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $name = trim((string)($_POST['name'] ?? ''));
        $page = (string)($_POST['page'] ?? '');
        $now = date('YmdHis');
        $admin = (string)$_SESSION['admin_id'];
        if (in_array($action, ['create', 'save', 'clone'], true)) {
            if ($action === 'clone') $name = substr($row['name'] ?? '', 0, 250) . ' Copy';
            if ($name === '' || strlen($name) > 255 || !array_key_exists($page, smPages())) throw new RuntimeException('Enter a valid nickname and page.');
            if ($action === 'save' && $row) {
                $pdo->prepare('UPDATE sidebars SET name=?,manager_page=?,date_updated=?,updated_by=? WHERE sidebar_id=?')->execute([$name, $page, $now, $admin, $id]);
            } elseif ($action === 'create' || ($action === 'clone' && $row)) {
                $old = $id;
                $code = 'sidebar-' . bin2hex(random_bytes(8));
                $pdo->prepare("INSERT INTO sidebars (name,`desc`,active,`separator`,css,script,date_updated,updated_by,short_code,type,div_id,div_class,manager_page,manager_created) VALUES (?,'',1,'','','',?, ?,?,'custom','','',?,NOW())")->execute([$name, $now, $admin, $code, $page]);
                $id = (int)$pdo->lastInsertId();
                if ($action === 'clone') $pdo->prepare("INSERT INTO data_widgets_rel (widget_id,data_id,page_type,active,display_order,date_updated,updated_by,sidebar_id,website_id) SELECT widget_id,data_id,page_type,active,display_order,?,?,?,website_id FROM data_widgets_rel WHERE sidebar_id=? AND page_type='sidebar_manager'")->execute([$now, $admin, $id, $old]);
            } else throw new RuntimeException('Sidebar not found.');
        } elseif (!$row) throw new RuntimeException('Sidebar not found.');
        elseif ($action === 'toggle') {
            $pdo->prepare('UPDATE sidebars SET active=1-active,date_updated=?,updated_by=? WHERE sidebar_id=?')->execute([$now, $admin, $id]);
        } elseif ($action === 'delete') {
            if ($row['type'] === 'default') throw new RuntimeException('Default sidebars cannot be deleted.');
            $q = $pdo->prepare("SELECT COUNT(*) FROM data_widgets_rel WHERE sidebar_id=? AND page_type<>'sidebar_manager'");
            $q->execute([$id]);
            if ($q->fetchColumn()) throw new RuntimeException('Sidebar has existing legacy placements and cannot be deleted safely.');
            $pdo->prepare('DELETE FROM data_widgets_rel WHERE sidebar_id=? AND page_type=\'sidebar_manager\'')->execute([$id]);
            $pdo->prepare('DELETE FROM sidebars WHERE sidebar_id=?')->execute([$id]);
            $id = 0;
        } elseif ($action === 'add') {
            $wid = (int)($_POST['widget'] ?? 0);
            $q = $pdo->prepare("SELECT widget_id FROM data_widgets WHERE widget_id=? AND widget_viewport='front'");
            $q->execute([$wid]);
            if (!$q->fetchColumn()) throw new RuntimeException('Select an available widget.');
            $q = $pdo->prepare("SELECT COUNT(*) FROM data_widgets_rel WHERE sidebar_id=? AND page_type='sidebar_manager' AND widget_id=?");
            $q->execute([$id, $wid]);
            if ($q->fetchColumn()) throw new RuntimeException('Widget already assigned.');
            $q = $pdo->prepare("SELECT COALESCE(MAX(display_order),0)+1 FROM data_widgets_rel WHERE sidebar_id=? AND page_type='sidebar_manager'");
            $q->execute([$id]);
            $order = $q->fetchColumn();
            $pdo->prepare("INSERT INTO data_widgets_rel (widget_id,data_id,page_type,active,display_order,date_updated,updated_by,sidebar_id,website_id) VALUES (?,'0','sidebar_manager',1,?,?,?,?,0)")->execute([$wid, $order, $now, $admin, $id]);
        } elseif ($action === 'reorder') {
            $ids = array_map('intval', explode(',', (string)($_POST['rels'] ?? '')));
            $existing = array_map(fn($w) => (int)$w['rel_id'], smWidgets($pdo, $id));
            $a = $ids;
            $b = $existing;
            sort($a);
            sort($b);
            if ($a !== $b) throw new RuntimeException('Sidebar changed; refresh and retry.');
            $q = $pdo->prepare("UPDATE data_widgets_rel SET display_order=?,updated_by=?,date_updated=? WHERE rel_id=? AND sidebar_id=? AND page_type='sidebar_manager'");
            foreach ($ids as $i => $rel) $q->execute([$i + 1, $admin, $now, $rel, $id]);
        } elseif (in_array($action, ['remove', 'placement', 'order'], true)) {
            $rel = (int)($_POST['rel'] ?? 0);
            if ($action === 'remove') $sql = 'DELETE FROM data_widgets_rel WHERE rel_id=? AND sidebar_id=?';
            elseif ($action === 'placement') $sql = 'UPDATE data_widgets_rel SET active=1-active WHERE rel_id=? AND sidebar_id=?';
            else $sql = 'UPDATE data_widgets_rel SET display_order=' . max(0, (int)($_POST['order'] ?? 0)) . ' WHERE rel_id=? AND sidebar_id=?';
            $pdo->prepare($sql . " AND page_type='sidebar_manager'")->execute([$rel, $id]);
        } else throw new RuntimeException('Unknown action.');
        if ($id) $pdo->prepare('UPDATE sidebars SET date_updated=?,updated_by=? WHERE sidebar_id=?')->execute([$now, $admin, $id]);
        $pdo->commit();
        flash('success', 'Sidebar changes saved.');
        header('Location: index.php' . ($id && !isset($_POST['listing']) ? '?id=' . $id : ''));
        exit;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $ex instanceof PDOException ? 'Database operation failed. Check the migration and server log.' : $ex->getMessage();
        error_log($ex->getMessage());
    }
}
$rows = $ready ? $pdo->query('SELECT * FROM sidebars ORDER BY sidebar_id DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$current = null;
foreach ($rows as $r) if ((int)$r['sidebar_id'] === $id) $current = $r;
// Display-only: omit a theme namespace, regardless of the theme name.
function smWidgetDisplayName(string $name): string
{
    $parts = explode(' - ', $name, 2);
    return count($parts) === 2 && str_ends_with(trim($parts[0]), ' Theme') && trim($parts[1]) !== '' ? $parts[1] : $name;
}
function smFields(int $id, string $action): void
{ ?><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="<?= e($action) ?>"><?php }
                                                                                                                                                                                                                                function smAction(array $r, string $action, string $label, bool $listing = false): void
                                                                                                                                                                                                                                { ?><form method="post"><?php smFields((int)$r['sidebar_id'], $action);
                                                                                                                                                                                                                                    if ($listing): ?><input type="hidden" name="listing" value="1"><?php endif; ?><button><?= e($label) ?></button></form><?php }
                                                                                                                                                                                                                                                                        require __DIR__ . '/../../../includes/header.php'; ?>
<div class="sm-page"><?php if ($error): ?><p role="alert" class="sm-error"><?= e($error) ?></p><?php endif; ?>
    <?php if (!$ready): ?><h1>Sidebar Manager</h1>
        <p>Sidebar Manager database check failed. Check the PHP error log and verify that the sidebars table is accessible and has the required columns. Do not import SQL until the cause is identified and a backup is available.</p>
    <?php elseif ($current): $placements = smWidgets($pdo, $id);
        $widgets = $pdo->query("SELECT widget_id,widget_name FROM data_widgets WHERE widget_viewport='front' ORDER BY widget_name")->fetchAll(PDO::FETCH_ASSOC); ?>
        <div class="sm-editor">
            <p><a href="index.php">Sidebar Manager</a> / Customize Sidebar #<?= $id ?></p>
            <div class="sm-top">
                <div>
                    <h2><?= e($current['name']) ?> </h2><?php if ($current['type'] === 'default'): ?><p class="sm-default-note"><span>Default</span> Default sidebar configuration</p><?php endif; ?>
                </div>
                <div class="sm-editor-actions"><select aria-label="Switch Sidebar" onchange="if(this.value)location.href='?id='+this.value">
                        <option value="">Switch Sidebar</option><?php foreach ($rows as $r): ?><option value="<?= $r['sidebar_id'] ?>"><?= e($r['name']) ?></option><?php endforeach; ?>
                    </select>
                    <details class="sm-editor-menu">
                        <summary>Actions ⌄</summary>
                        <div class="sm-menu"><button type="button" data-copy="<?= e('[sidebar=' . $current['short_code'] . ']') ?>">Copy Shortcode</button><button type="button" data-open="settings">Sidebar Settings</button><?php smAction($current, 'clone', 'Clone Sidebar');
                                                                                                                                                                                                                            smAction($current, 'toggle', $current['active'] ? 'Disable Sidebar' : 'Enable Sidebar'); ?></div>
                    </details>
                </div>
            </div>
            <div class="sm-builder">
                <div>
                    <form class="sm-toolbar" method="post" data-widget-picker><?php smFields($id, 'add'); ?><strong>Add Widgets to Sidebar</strong>
                        <div class="sm-picker"><input name="widget_label" placeholder="Search by widget name" autocomplete="off" aria-label="Search widgets">
                            <div class="sm-options" hidden><?php foreach ($widgets as $w): ?><button type="button" data-widget="<?= $w['widget_id'] ?>"><?= e($w['widget_name']) ?></button><?php endforeach; ?></div>
                        </div><input type="hidden" name="widget">
                    </form>
                    <div class="sm-content">
                        <form method="post" id="sm-reorder"><?php smFields($id, 'reorder'); ?><input type="hidden" name="rels"></form>
                        <div class="sm-sort-list"><?php if (!$placements): ?><div class="sm-empty">▣<strong>This Sidebar Is Empty</strong>Search above to add a widget.</div><?php endif;
                                                                                                                                                                        foreach ($placements as $w): ?><div class="sm-placement" data-rel="<?= $w['rel_id'] ?>" draggable="true"><button type="button" class="sm-grip" title="Drag to reorder" aria-label="Drag to reorder"><i class="fa fa-ellipsis-v" aria-hidden="true"></i></button><span class="sm-widget-icon"><?= str_contains($w['widget_name'], 'Search') ? '⌕' : (str_contains($w['widget_name'], 'Banner') ? '▣' : '▥') ?></span><strong><?= e(smWidgetDisplayName($w['widget_name'])) ?></strong>
                                    <div class="sm-row-tools"><button type="button" title="Copy widget shortcode" data-copy="<?= e(smWidgetPublicShortcode($pdo, $w)) ?>" <?= empty($w['resolved_widget_id']) ? ' disabled' : '' ?>><i class="fa fa-clipboard" aria-hidden="true"></i></button><?php if (ctype_digit((string)$w['widget_id'])): ?><a title="Edit widget" href="../widget-manager/edit.php?id=<?= (int)$w['widget_id'] ?>"><i class="fa fa-pencil" aria-hidden="true"></i></a><?php endif; ?><form method="post"><?php smFields($id, 'placement'); ?><input type="hidden" name="rel" value="<?= $w['rel_id'] ?>"><button title="<?= $w['active'] ? 'Disable' : 'Enable' ?>"><?= $w['active'] ? '◉' : '○' ?></button></form>
                                        <form method="post" onsubmit="return confirm('Remove this widget from the sidebar?')"><?php smFields($id, 'remove'); ?><input type="hidden" name="rel" value="<?= $w['rel_id'] ?>"><button title="Remove widget">×</button></form>
                                    </div>
                                </div><?php endforeach; ?></div>
                    </div>
                </div>
                <div class="sm-preview">
                    <div class="sm-toolbar"><strong>Preview ⓘ</strong><button type="button" data-expand title="Expand preview">⤢</button></div>
                    <div class="sm-content"><iframe title="Sidebar preview" sandbox="" srcdoc="<?= e('<style>body{font:16px Arial,sans-serif;margin:18px;background:#f3f5f8;color:#30363b}section.managed-sidebar-widget{background:#fafafa;border:1px solid #e5e5e5;border-radius:14px;padding:22px;margin-bottom:26px;box-shadow:0 5px 8px #0001}h2{font-size:22px;margin:0 0 14px}a,summary,button{display:block;background:#006eae;color:white;padding:12px;border-radius:8px;text-align:center;text-decoration:none}input,select,textarea{width:100%;box-sizing:border-box;padding:10px;border:1px solid #ccd2da;border-radius:7px;margin:6px 0 12px}</style>' . smRender($pdo, $id, true)) ?>"></iframe></div>
                </div>
            </div>
            <dialog id="settings">
                <form method="post"><?php smFields($id, 'save'); ?><h2>Sidebar settings</h2><label>Sidebar nickname<input name="name" required maxlength="255" value="<?= e($current['name']) ?>"></label><label>Assigned page<select name="page"><?php foreach (smPages() as $key => $label): ?><option value="<?= e($key) ?>" <?= $key === $current['manager_page'] ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
                    <footer><button type="button" data-close>Cancel</button><button class="sm-primary">Save</button></footer>
                </form>
            </dialog>
        </div>
    <?php else: ?><div class="sm-top">
            <div>
                <h1>Sidebar Manager</h1>
                <p>Build and manage website sidebars. Add or remove widgets in each sidebar.</p>
            </div><button class="sm-primary" data-open="new-sidebar">＋ New Sidebar</button>
        </div>
        <?php foreach ([false, true] as $default): $group = array_values(array_filter($rows, fn($r) => ($r['type'] === 'default') === $default)); ?><section class="sm-panel" data-list>
                <div class="sm-toolbar"><?php if ($default): ?><h2>Default Sidebars</h2><?php else: ?><select data-status>
                            <option value="">Any status</option>
                            <option value="1">Enabled</option>
                            <option value="0">Disabled</option>
                        </select><input data-search placeholder="⌕ Search"><select data-date-field>
                            <option value="updated">Updated</option>
                            <option value="created">Created</option>
                        </select><input type="date" data-from aria-label="From date"><input type="date" data-to aria-label="To date"><?php endif; ?><span class="sm-count"><?= count($group) ?> records</span></div>
                <div class="sm-table-wrap">
                    <table><?php if (!$default): ?><thead>
                                <tr>
                                    <th>ID</th>
                                    <th></th>
                                    <th>Custom Sidebars</th>
                                    <th>Status</th>
                                    <th>Created</th>
                                    <th>Updated</th>
                                </tr>
                            </thead><?php endif; ?><tbody><?php foreach ($group as $r): $rid = (int)$r['sidebar_id']; ?><tr data-name="<?= e(strtolower($r['name'])) ?>" data-active="<?= $r['active'] ?>" data-created="<?= e(substr($r['manager_created'] ?? '', 0, 10)) ?>" data-updated="<?= e(substr($r['revision_timestamp'], 0, 10)) ?>"><?php if (!$default): ?><td><?= $rid ?></td><?php endif; ?><td class="sm-actions"><a class="<?= $default ? 'sm-primary' : 'sm-dark' ?>" href="?id=<?= $rid ?>"><?= $default ? 'Customize' : 'Edit' ?></a>
                                        <details>
                                            <summary>Actions ⌄</summary>
                                            <div class="sm-menu"><button data-copy="<?= e('[sidebar=' . $r['short_code'] . ']') ?>">Copy Shortcode</button><?php smAction($r, 'clone', 'Clone Sidebar', true);
                                                                                                                                                        smAction($r, 'toggle', $r['active'] ? 'Disable Sidebar' : 'Enable Sidebar', true);
                                                                                                                                                        if (!$default): ?><button class="sm-danger" data-open="delete-<?= $rid ?>">Delete Sidebar</button><?php endif; ?></div>
                                        </details>
                                    </td>
                                    <td><a href="?id=<?= $rid ?>"><?= e($r['name']) ?></a></td><?php if (!$default): ?><td><span class="sm-status <?= $r['active'] ? '' : 'off' ?>"><?= $r['active'] ? 'Enabled' : 'Disabled' ?></span></td>
                                        <td><?= e($r['manager_created'] ?? '—') ?></td>
                                        <td><?= e($r['revision_timestamp']) ?></td><?php endif; ?>
                                </tr><?php endforeach; ?></tbody>
                    </table>
                </div>
            </section>
            <div class="sm-pagination"><span data-range></span> Rows per page <select data-limit>
                    <option>25</option>
                    <option>10</option>
                    <option>50</option>
                    <option>100</option>
                </select><button data-prev>‹</button><span data-page>1</span><button data-next>›</button></div><?php endforeach; ?>
        <dialog id="new-sidebar">
            <form method="post"><?php smFields(0, 'create'); ?><h2>New Sidebar</h2>
                <p>Name it, then add widgets.</p><label>Sidebar nickname<input name="name" placeholder="Enter sidebar nickname" required maxlength="255"></label>
                <footer><button type="button" data-close>Cancel</button><button class="sm-primary">Save</button></footer>
            </form>
        </dialog>
        <?php foreach ($rows as $r): if ($r['type'] === 'default') continue; ?><dialog id="delete-<?= $r['sidebar_id'] ?>" class="sm-delete">
                <form method="post"><?php smFields((int)$r['sidebar_id'], 'delete'); ?><div class="sm-warning">!</div>
                    <h2>Delete Sidebar</h2><strong><?= e($r['name']) ?></strong>
                    <p>The custom sidebar is deleted from your website.<br>This cannot be undone.</p>
                    <footer><button type="button" data-close>Cancel</button><button class="sm-red">Delete Sidebar</button></footer>
                </form>
            </dialog><?php endforeach; ?>
    <?php endif; ?>
</div>
<script src="<?= e($config['base_url']) ?>/assets/js/sidebar-manager.js?v=20261208-3"></script><?php require __DIR__ . '/../../../includes/footer.php'; ?>