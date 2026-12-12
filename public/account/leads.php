<?php
$section = 'leads';
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/member_leads.php';

$sizes = [25, 50, 100];
$personalStatuses = ['Deal Won', 'Deal Lost', 'In Progress', 'Needs Contact'];
$statuses = ['New', ...memberLeadStatuses()];
$size = in_array((int)($_GET['size'] ?? 0), $sizes, true) ? (int)$_GET['size'] : 25;
$mine = in_array($_GET['mine'] ?? '', $personalStatuses, true) ? $_GET['mine'] : '';
$status = in_array($_GET['status'] ?? '', $statuses, true) ? $_GET['status'] : '';
$keyword = is_string($_GET['keyword'] ?? null) ? trim($_GET['keyword']) : '';

$from = " FROM lead_matches m JOIN leads l ON l.lead_id=m.lead_id
          WHERE m.user_id=? AND m.lead_type='direct'";
$params = [$memberId];
$statusSql = "CASE WHEN l.status='Declined' THEN 'Declined' WHEN m.lead_accepted<>'' THEN 'Accepted' ELSE COALESCE(NULLIF(l.status,''),'New') END";
$listArgs = compact('size', 'mine', 'status', 'keyword');
$listArgs['page'] = max(1, (int)($_GET['page'] ?? 1));
if ($isAdminPreview) $listArgs['admin_member'] = $memberId;
if (isset($_GET['view'])) {
    $leadId = (int)$_GET['view'];
    $query = $pdo->prepare("SELECT l.lead_id,l.lead_name,l.lead_email,l.lead_phone,l.lead_message,
        l.lead_location,l.url_from,l.lead_price,m.match_id,m.match_price,m.lead_accepted,m.lead_matched,
        m.lead_response,m.lead_match_notes,$statusSql AS display_status $from AND l.lead_id=? LIMIT 1");
    $query->execute([$memberId,$leadId]);
    $detail = $query->fetch(PDO::FETCH_ASSOC);
    if (!$detail) {
        http_response_code(404);
        exit('Lead not found.');
    }
    require __DIR__ . '/_lead-detail.php';
    return;
}
if ($mine !== '') {
    $from .= ' AND m.lead_response=?';
    $params[] = $mine;
}
if ($status !== '') {
    $from .= " AND ($statusSql)=?";
    $params[] = $status;
}
if ($keyword !== '') {
    $from .= " AND LOCATE(?, CONCAT_WS(' ',l.lead_id,l.lead_name,l.lead_location,l.lead_message))>0";
    $params[] = $keyword;
}
$count = $pdo->prepare('SELECT COUNT(*)' . $from);
$count->execute($params);
$pages = max(1, (int)ceil($count->fetchColumn() / $size));
$page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $size;
$query = $pdo->prepare("SELECT l.lead_id,l.lead_name,l.lead_location,m.lead_matched,m.lead_response,
    $statusSql AS display_status $from ORDER BY m.lead_matched DESC,m.match_id DESC LIMIT $size OFFSET $offset");
$query->execute($params);
$rows = $query->fetchAll(PDO::FETCH_ASSOC);

memberAccountHeader($member, $section, $config, $isAdminPreview);
?>
<section class="lead-box">
    <h1><i class="fa fa-check-square-o"></i> Manage Leads</h1>
    <form class="lead-content" method="get">
        <?php if ($isAdminPreview): ?><input type="hidden" name="admin_member" value="<?= $memberId ?>"><?php endif; ?>
        <div class="lead-filters">
            <select name="size" aria-label="Results per page" onchange="this.form.requestSubmit()">
                <?php foreach ($sizes as $n): ?><option value="<?= $n ?>" <?= $n === $size ? 'selected' : '' ?>><?= $n ?> results</option><?php endforeach; ?>
            </select>
            <select name="mine" aria-label="My Status" onchange="this.form.requestSubmit()">
                <option value="">My Status</option>
                <?php foreach ($personalStatuses as $label): ?><option <?= $label === $mine ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
            <select name="status" aria-label="Status" onchange="this.form.requestSubmit()">
                <option value="">Status</option>
                <?php foreach ($statuses as $label): ?><option <?= $label === $status ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select>
            <input type="search" name="keyword" placeholder="Filter by Keyword" aria-label="Filter by Keyword" value="<?= e($keyword) ?>" onchange="this.form.requestSubmit()">
            <button hidden type="submit">Filter</button>
        </div>
        <div class="lead-grid">
            <table>
                <thead><tr><th>ID</th><th>Name</th><th>Location</th><th>Date Matched</th><th>My Status</th><th>Lead Status</th><th aria-label="Actions"></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $date = DateTimeImmutable::createFromFormat('YmdHis', (string)$row['lead_matched']);
                    $label = $row['display_status'];
                ?>
                    <tr>
                        <td><?= (int)$row['lead_id'] ?></td>
                        <td><?= e($row['lead_name']) ?></td>
                        <td><?= e($row['lead_location']) ?></td>
                        <td><?= $date ? $date->format('m/d/Y g:i a') : '' ?></td>
                        <td><?= in_array($row['lead_response'], $personalStatuses, true) ? e($row['lead_response']) : '' ?></td>
                        <td><span class="lead-badge" data-status="<?= e($label) ?>"><?= e($label) ?></span></td>
                        <td><a href="?<?= e(http_build_query(['view'=>(int)$row['lead_id'],'page'=>$page] + $listArgs)) ?>">View More</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!$rows): ?><p style="text-align:center">No leads found.</p><?php endif; ?>
        </div>
        <div class="lead-footer">
            <span>Showing <?= $page ?> of <?= $pages ?></span>
            <nav class="lead-pages" aria-label="Lead pages">
                <button name="page" value="<?= $page-1 ?>" <?= $page === 1 ? 'disabled' : '' ?>>Previous</button>
                <?php for ($n=max(1,$page-2); $n<=min($pages,$page+2); $n++): ?>
                    <button name="page" value="<?= $n ?>" <?= $n === $page ? 'aria-current="page" disabled' : '' ?>><?= $n ?></button>
                <?php endfor; ?>
                <button name="page" value="<?= $page+1 ?>" <?= $page === $pages ? 'disabled' : '' ?>>Next</button>
            </nav>
        </div>
    </form>
</section>
<?php memberAccountFooter($config); ?>
