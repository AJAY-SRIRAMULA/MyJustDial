<?php
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/public_forms.php';
require_once __DIR__ . '/../includes/member_forms.php';
require_once __DIR__ . '/../includes/member_leads.php';

$pageTitle = 'Member Leads';
$activeMenu = 'member-leads';
$base = rtrim($config['base_url'], '/');
$extraHead = '<link rel="stylesheet" href="' . e($base) . '/assets/css/member-leads.css?v=' . filemtime(__DIR__ . '/../assets/css/member-leads.css') . '">';
$leadForm = getPublicFormByShortcode($pdo,'bootstrap_get_match');
$fieldSettings = $leadForm ? memberLeadFields($leadForm) : [];
$saveLabel = 'Save';
foreach ($leadForm['fields'] ?? [] as $field) {
    if (publicFormFieldType($field) === 'submit' && (string)$field['field_input_view'] !== '0') {
        $saveLabel = trim((string)$field['field_text']) ?: $saveLabel;
        break;
    }
}
$categories = $pdo->query('SELECT profession_id,name FROM list_professions ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
$plans = $pdo->query('SELECT subscription_id,subscription_name FROM subscription_types ORDER BY subscription_name')->fetchAll(PDO::FETCH_KEY_PAIR);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    try {
        $pdo->beginTransaction();
        $message = memberLeadAdminAction($pdo,$_POST,$leadForm ?? ['fields'=>[]],$categories,$plans);
        $pdo->commit();
        commitConfiguredFormUploads();
        flash('success',$message);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($exception instanceof PDOException) error_log('Lead action failed: ' . $exception->getMessage());
        flash('error',$exception instanceof PDOException ? 'The lead changes could not be saved.' : $exception->getMessage());
    }
    $returnFilters = is_array($_POST['filters'] ?? null) ? memberLeadFilters($_POST['filters']) : [];
    header('Location: ' . $base . '/admin/member-leads.php' . ($returnFilters ? '?' . http_build_query($returnFilters) : ''), true, 303);
    exit;
}

if (isset($_GET['match_for'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $query = $pdo->prepare('SELECT top_id,lead_location FROM leads WHERE lead_id=?');
    $query->execute([(int)$_GET['match_for']]);
    $lead = $query->fetch(PDO::FETCH_ASSOC);
    if (!$lead) { http_response_code(404); echo '[]'; exit; }
    $keyword = mb_substr(trim((string)($_GET['member_q'] ?? '')),0,100);
    $candidates = memberLeadCandidates($pdo,$lead,$keyword);
    $existing = $pdo->prepare('SELECT user_id FROM lead_matches WHERE lead_id=?');
    $existing->execute([(int)$_GET['match_for']]);
    $existingIds = array_map('intval',$existing->fetchAll(PDO::FETCH_COLUMN));
    $options = [];
    foreach ($candidates as $candidate) {
        $id = (int)$candidate['user_id'];
        if (in_array($id,$existingIds,true)) continue;
        if ($keyword === '' && !$candidate['same_category'] && !$candidate['same_city']) continue;
        $name = trim($candidate['first_name'].' '.$candidate['last_name']) ?: $candidate['company'];
        $options[] = ['id'=>$id,'name'=>$name,'city'=>$candidate['city']];
    }
    echo json_encode($options,JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$settings = memberLeadSettings($pdo);
$savedLists = $pdo->query("SELECT smart_list_id,smart_list_name,smart_list_query_params FROM smart_lists
    WHERE smart_list_type='leads' AND LEFT(smart_list_query_token,4)='mjd:' ORDER BY smart_list_name")->fetchAll(PDO::FETCH_ASSOC);
$filters = memberLeadFilters($_GET);
foreach ($savedLists as $list) {
    if ((int)$list['smart_list_id'] !== (int)($_GET['smart_list'] ?? 0)) continue;
    $savedFilters = json_decode($list['smart_list_query_params'],true);
    if (is_array($savedFilters)) $filters = memberLeadFilters($savedFilters);
    break;
}
$value = static fn(string $key,string $default=''): string => (string)($filters[$key] ?? $default);
$statuses = array_values(array_unique([...memberLeadStatuses(), ...$pdo->query("SELECT DISTINCT status FROM leads WHERE status NOT IN ('','New') ORDER BY status")->fetchAll(PDO::FETCH_COLUMN)]));
$matchJoin = "LEFT JOIN (SELECT lead_id,COUNT(DISTINCT user_id) matched,
    COUNT(DISTINCT CASE WHEN lead_accepted<>'' THEN user_id END) accepted FROM lead_matches GROUP BY lead_id) m ON m.lead_id=l.lead_id";
$soldOut = $settings['accept_limit'] === null ? '' : ' WHEN COALESCE(m.accepted,0)>=' . (int)$settings['accept_limit'] . " THEN 'Sold Out'";
$statusSql = "CASE WHEN l.status NOT IN ('','New') THEN l.status$soldOut
    WHEN COALESCE(m.accepted,0)>0 THEN 'Accepted' WHEN COALESCE(m.matched,0)>0 THEN 'Matched' ELSE 'Unmatched' END";
$where = [];
$args = [];
if ($value('q') !== '') {
    $where[] = "CONCAT_WS(' ', l.lead_id,l.lead_name,l.lead_email,l.lead_phone,l.lead_location,l.lead_message) LIKE ? ESCAPE '!'";
    $args[] = '%' . str_replace(['!','%','_'],['!!','!%','!_'],$value('q')) . '%';
}
foreach (['from'=>['>=','000000'],'to'=>['<=','235959']] as $key=>[$operator,$time]) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value($key))) continue;
    $where[] = "l.date_added $operator ?";
    $args[] = str_replace('-','',$value($key)) . $time;
}
if (in_array($value('status'),$statuses,true)) { $where[] = "($statusSql)=?"; $args[]=$value('status'); }
if (isset($categories[(int)$value('category')])) { $where[] = 'l.top_id=?'; $args[]=(int)$value('category'); }
$activity = ['matched'=>'m.matched>0','unmatched'=>'COALESCE(m.matched,0)=0','accepted'=>'m.accepted>0'];
if (isset($activity[$value('activity')])) $where[]=$activity[$value('activity')];
$export = ($_GET['export'] ?? '') === 'csv';
if ($export && isset($_GET['selected'])) {
    $selected = array_values(array_unique(array_filter(array_map('intval',explode(',',(string)$_GET['selected'])), static fn($id) => $id > 0)));
    $selected = array_slice($selected,0,100);
    $where[] = $selected ? 'l.lead_id IN (' . implode(',',array_fill(0,count($selected),'?')) . ')' : '1=0';
    $args = array_merge($args,$selected);
}
$fromSql = " FROM leads l $matchJoin" . ($where ? ' WHERE ' . implode(' AND ',$where) : '');
$query = $pdo->prepare('SELECT COUNT(*)' . $fromSql);
$query->execute($args);
$total = (int)$query->fetchColumn();
$limits = [10,25,50,100];
$limit = (int)$value('limit','25');
if (!in_array($limit,$limits,true)) $limit=25;
$pages = max(1,(int)ceil($total/$limit));
$page = min(max(1,(int)($_GET['page'] ?? 1)),$pages);
$offset = ($page-1)*$limit;
$sorts = ['id'=>'l.lead_id','status'=>'computed_status','lead'=>'l.lead_location','price'=>'l.lead_price'];
$sort = $sorts[$value('sort')] ?? 'l.lead_id';
$direction = $value('direction') === 'asc' ? 'ASC' : 'DESC';
$query = $pdo->prepare("SELECT l.*, COALESCE(m.matched,0) matched,COALESCE(m.accepted,0) accepted, $statusSql AS computed_status"
    . $fromSql . " ORDER BY $sort $direction,l.lead_id DESC" . ($export ? '' : " LIMIT $limit OFFSET $offset"));
$query->execute($args);
if ($export) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="member-leads.csv"');
    header('Cache-Control: no-store');
    $output=fopen('php://output','w');
    fputcsv($output,['ID','Status','Name','Email','Phone','Location','Message','Date submitted','Price','Matched','Accepted'],',','"','');
    while ($lead=$query->fetch(PDO::FETCH_ASSOC)) {
        $columns=['lead_id','computed_status','lead_name','lead_email','lead_phone','lead_location','lead_message','date_added','lead_price','matched','accepted'];
        fputcsv($output,array_map(static function ($key) use ($lead) {
            $cell=(string)$lead[$key];
            return preg_match('/^\s*[=+\-@\t\r]/',$cell) ? "'".$cell : $cell;
        },$columns),',','"','');
    }
    exit;
}
$leads = $query->fetchAll(PDO::FETCH_ASSOC);
$matches = $metadata = [];
if ($leads) {
    $ids = array_column($leads,'lead_id');
    $slots = implode(',',array_fill(0,count($ids),'?'));
    $query=$pdo->prepare("SELECT m.lead_id,m.user_id,m.lead_accepted,m.lead_type,u.first_name,u.last_name,u.company,u.email,u.phone_number,u.active,
        s.subscription_name,s.subscription_id,
        (SELECT p.file FROM users_photo p WHERE p.user_id=u.user_id AND p.type='photo' ORDER BY p.photo_id DESC LIMIT 1) photo,
        (SELECT p.original FROM users_photo p WHERE p.user_id=u.user_id AND p.type='photo' ORDER BY p.photo_id DESC LIMIT 1) photo_original
        FROM lead_matches m LEFT JOIN users_data u ON u.user_id=m.user_id LEFT JOIN subscription_types s ON s.subscription_id=u.subscription_id
        WHERE m.lead_id IN ($slots) ORDER BY m.match_id");
    $query->execute($ids);
    foreach ($query as $match) $matches[$match['lead_id']][$match['user_id']]=$match;
    $metaKeys = array_values(array_unique(['preferred_reply_day','preferred_reply_time',...array_filter(array_keys($fieldSettings),'is_string')]));
    $metaSlots = implode(',', array_fill(0,count($metaKeys),'?'));
    $query=$pdo->prepare("SELECT database_id,`key`,value FROM users_meta
        WHERE `database`='leads' AND database_id IN ($slots) AND `key` IN ($metaSlots) ORDER BY meta_id");
    $query->execute([...$ids,...$metaKeys]);
    foreach ($query as $item) $metadata[$item['database_id']][$item['key']]=$item['value'];
}
$link = static fn(array $changes=[]): string => 'member-leads.php?' . http_build_query(array_replace($filters,$changes));
$csrf = csrfToken();
function mlHidden(string $action, string $csrf, array $filters): void
{
    ?>
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <?php foreach ($filters as $key=>$val): ?><input type="hidden" name="filters[<?= e($key) ?>]" value="<?= e($val) ?>"><?php endforeach;
}
require __DIR__ . '/../includes/header.php';
?>
<section class="ml-page">
    <header class="ml-heading">
        <div><h1>Member Leads</h1><p>Manage leads generated from member listings and the Get Matched form.</p></div>
        <div class="ml-buttons">
            <button type="button" data-ml-open="ml-smart"><i class="fa fa-list-ul" aria-hidden="true"></i> Create Smart List</button>
            <button type="button" data-ml-open="ml-settings"><i class="fa fa-cog" aria-hidden="true"></i> Lead Settings</button>
            <button type="button" class="ml-primary" data-ml-open="ml-editor" data-ml-new <?= $leadForm ? '' : 'disabled' ?>>＋ New Lead</button>
        </div>
    </header>
    <div class="ml-panel">
        <form class="ml-toolbar" id="ml-filter" method="get">
            <label class="ml-search"><i class="fa fa-search" aria-hidden="true"></i><input type="search" name="q" placeholder="Search" aria-label="Search leads" value="<?= e($value('q')) ?>"></label>
            <details class="ml-pop"><summary><i class="fa fa-calendar" aria-hidden="true"></i> <?= $value('from') || $value('to') ? e(trim($value('from').' – '.$value('to'))) : 'Date submitted' ?></summary>
                <div class="ml-flyout"><label>From <input type="date" name="from" value="<?= e($value('from')) ?>"></label><label>To <input type="date" name="to" value="<?= e($value('to')) ?>"></label><button type="submit">Apply dates</button></div>
            </details>
            <select name="status" aria-label="Filter by status" data-ml-change><option value="">Any status</option><?php foreach($statuses as $status): ?><option <?= $value('status')===$status?'selected':'' ?>><?= e($status) ?></option><?php endforeach; ?></select>
            <select name="activity" aria-label="Member activity" data-ml-change><option value="">Member Activity</option><?php foreach (['matched'=>'Matched','unmatched'=>'Unmatched','accepted'=>'Accepted match'] as $key=>$label): ?><option value="<?= $key ?>" <?= $value('activity')===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select>
            <select name="category" aria-label="Top category" data-ml-change><option value="">Top Category</option><?php foreach($categories as $id=>$name): ?><option value="<?= (int)$id ?>" <?= (int)$value('category')===(int)$id?'selected':'' ?>><?= e($name) ?></option><?php endforeach; ?></select>
            <?php foreach (['sort','direction'] as $key): ?><input type="hidden" name="<?= $key ?>" value="<?= e($value($key)) ?>"><?php endforeach; ?>
            <div class="ml-table-tools">
                <?php if ($savedLists): ?><select aria-label="Open smart list" data-ml-smart-list><option value="">Smart Lists</option><?php foreach ($savedLists as $list): ?><option value="<?= (int)$list['smart_list_id'] ?>"><?= e($list['smart_list_name']) ?></option><?php endforeach; ?></select><?php endif; ?>
                <span><?= number_format($total) ?> <?= $total===1?'record':'records' ?></span>
                <a class="ml-button" data-ml-export href="<?= e($link(['export'=>'csv'])) ?>" title="Download CSV" aria-label="Download CSV"><i class="fa fa-download" aria-hidden="true"></i></a>
                <details class="ml-pop"><summary title="Columns" aria-label="Columns"><i class="fa fa-columns" aria-hidden="true"></i></summary><div class="ml-flyout">
                    <?php foreach (['status'=>'Status','lead'=>'Lead','sent'=>'Sent To','matches'=>'Matches','price'=>'Price'] as $key=>$label): ?><label><input type="checkbox" data-ml-column="<?= $key ?>" checked> <?= e($label) ?></label><?php endforeach; ?>
                </div></details>
                <button type="button" data-ml-density aria-label="Toggle compact rows" aria-pressed="false"><i class="fa fa-compress" aria-hidden="true"></i></button>
            </div>
        </form>
        <div class="ml-table-wrap"><table class="ml-table">
            <thead><tr>
                <th><input type="checkbox" data-ml-select-all aria-label="Select all visible leads"></th>
                <?php foreach (['id'=>'ID','actions'=>'','status'=>'Status','lead'=>'Lead','sent'=>'Sent To','matches'=>'Matches','price'=>'Price'] as $key=>$label): ?>
                    <th data-ml-col="<?= $key ?>"><?php if(isset($sorts[$key])): ?>
                        <a href="<?= e($link(['sort'=>$key,'direction'=>$value('sort','id')===$key && $direction==='DESC'?'asc':'desc'])) ?>"><?= e($label) ?> <span aria-hidden="true"><?= $value('sort','id')===$key ? ($direction==='ASC'?'↑':'↓') : '↕' ?></span></a>
                    <?php else: ?><?= e($label) ?><?php endif; ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php if (!$leads): ?><tr><td colspan="8" class="ml-empty">No leads found.</td></tr><?php endif; ?>
            <?php foreach ($leads as $lead):
                $id=(int)$lead['lead_id']; $status=$lead['computed_status']; $statusClass=strtolower(str_replace(' ','-',$status));
                $meta=$metadata[$id] ?? []; $recipients=$matches[$id] ?? [];
                $origin = publicFormRedirectUrl((string)$lead['url_from']);
                $submittedDate = DateTimeImmutable::createFromFormat('!YmdHis',(string)$lead['date_added']);
                $editable=array_intersect_key($lead + $meta,$fieldSettings);
                foreach ($editable as $key => $saved) {
                    if (publicFormFieldType($fieldSettings[$key]) !== 'checkbox_group') continue;
                    $decoded = json_decode((string)$saved,true);
                    $editable[$key] = is_array($decoded) ? $decoded : ($saved !== '' ? [$saved] : []);
                }
                $extraDetails = array_diff_key($editable, array_flip(['lead_message','lead_name','lead_email','lead_phone','lead_location','preferred_reply_day','preferred_reply_time']));
                ?>
                <tr class="<?= $status==='Accepted'?'ml-accepted-row':'' ?>">
                    <td><input type="checkbox" data-ml-row-check value="<?= $id ?>" aria-label="Select lead <?= $id ?>"></td>
                    <td><?= $id ?></td>
                    <td data-ml-col="actions"><details class="ml-pop" data-ml-hover><summary>Actions <i class="fa fa-angle-down"></i></summary><div class="ml-flyout ml-action-menu">
                        <button type="button" data-ml-open="ml-match" data-ml-match="<?= $id ?>"><i class="fa fa-random"></i> Match Lead</button>
                        <button type="button" data-ml-open="ml-editor" data-ml-edit="<?= $id ?>" data-ml-values="<?= e(json_encode($editable,JSON_INVALID_UTF8_SUBSTITUTE)) ?>"><i class="fa fa-pencil-square-o"></i> Edit Lead</button>
                        <button type="button" data-ml-status="<?= $id ?>"><i class="fa fa-flag-o"></i> Change Status</button>
                        <form method="post"><?php mlHidden('clone',$csrf,$filters); ?><input type="hidden" name="lead_id" value="<?= $id ?>"><button type="submit"><i class="fa fa-clone"></i> Clone Lead</button></form>
                        <?php if (filter_var($lead['lead_email'],FILTER_VALIDATE_EMAIL)): ?><a href="mailto:<?= e($lead['lead_email']) ?>"><i class="fa fa-envelope-o"></i> Email Submitter</a><?php endif; ?>
                        <button class="ml-danger" type="button" data-ml-open="ml-delete" data-ml-delete="<?= $id ?>"><i class="fa fa-trash-o"></i> Delete Lead</button>
                    </div></details></td>
                    <td data-ml-col="status"><details class="ml-pop" id="ml-status-<?= $id ?>" data-ml-hover>
                        <summary class="ml-status ml-<?= e($statusClass) ?>"><?= e($status) ?> <i class="fa fa-angle-down"></i></summary>
                        <form class="ml-flyout ml-action-menu" method="post"><?php mlHidden('status',$csrf,$filters); ?><input type="hidden" name="lead_id" value="<?= $id ?>">
                            <?php foreach (memberLeadStatuses() as $option): ?><button type="submit" name="status" value="<?= e($option) ?>" class="ml-status-option ml-<?= e(strtolower(str_replace(' ','-',$option))) ?> <?= $option===$status?'ml-current':'' ?>"><?= e($option) ?></button><?php endforeach; ?>
                        </form>
                    </details></td>
                    <td data-ml-col="lead"><details class="ml-pop ml-lead-pop"><summary><?= e($lead['lead_location'] ?: ($categories[$lead['top_id']] ?? 'Lead details')) ?> →</summary>
                        <div class="ml-flyout ml-lead-card">
                            <header><span class="ml-status ml-<?= e($statusClass) ?>"><?= e($status) ?></span><span><?= $submittedDate ? e($submittedDate->format('M j, Y')) : '' ?></span><button type="button" data-ml-open="ml-match" data-ml-match="<?= $id ?>">Match Lead</button></header>
                            <dl>
                                <?php if($origin!==''): ?><dt>Origin</dt><dd><a href="<?= e($origin) ?>" target="_blank" rel="noopener noreferrer"><?= e($origin) ?></a></dd><?php endif; ?>
                                <?php foreach (['Message'=>$lead['lead_message'],'Name'=>$lead['lead_name'],'Email'=>$lead['lead_email'],'Phone Number'=>$lead['lead_phone'],'Preferred Reply Day'=>$meta['preferred_reply_day']??'','Preferred Reply Time'=>$meta['preferred_reply_time']??'','Location'=>$lead['lead_location']] as $label=>$val): if ($val==='') continue; ?>
                                    <dt><?= e($label) ?></dt><dd><?= nl2br(e($val)) ?></dd>
                                <?php endforeach; ?>
                                <?php foreach ($extraDetails as $key => $val): if ($val === '' || $val === []) continue; ?>
                                    <dt><?= e($fieldSettings[$key]['field_text'] ?: $key) ?></dt><dd><?= nl2br(e(is_array($val) ? implode(', ',$val) : $val)) ?></dd>
                                <?php endforeach; ?>
                            </dl>
                        </div>
                    </details>
                    <div class="ml-snippet"><?= e(mb_strimwidth($lead['lead_message'],0,120,'…')) ?></div>
                    <div class="ml-person"><?= e($lead['lead_name']) ?><?php if ($lead['lead_name'] !== ''): ?> <button type="button" class="ml-copy" aria-label="Copy submitter name" data-ml-copy="<?= e($lead['lead_name']) ?>"><i class="fa fa-clipboard" aria-hidden="true"></i></button><?php endif; ?></div>
                    <div class="ml-email"><?= e($lead['lead_email']) ?><?php if ($lead['lead_email'] !== ''): ?> <button type="button" class="ml-copy" aria-label="Copy submitter email" data-ml-copy="<?= e($lead['lead_email']) ?>"><i class="fa fa-clipboard" aria-hidden="true"></i></button><?php endif; ?></div></td>
                    <td data-ml-col="sent">
                        <?php if (!$recipients): ?><span class="ml-muted">Unassigned</span><?php endif; ?>
                        <?php foreach ($recipients as $recipient):
                            $memberId=(int)$recipient['user_id'];
                            $name=trim(($recipient['first_name'] ?? '').' '.($recipient['last_name'] ?? '')) ?: ($recipient['company'] ?: 'Member #'.$memberId);
                            $photo=memberPhotoUrl((string)$recipient['photo'],(string)$recipient['photo_original']) ?: $base.'/assets/images/directory-avatar.svg';
                            ?>
                            <details class="ml-pop ml-recipient"><summary><img src="<?= e($photo) ?>" alt=""><?= e($name) ?><i class="fa fa-angle-down"></i></summary>
                                <div class="ml-flyout ml-member-card">
                                    <header><span>#<?= $memberId ?><?php if ($recipient['subscription_id']): ?> · <a href="<?= e($base) ?>/admin/finance/membership-plans.php?edit=<?= (int)$recipient['subscription_id'] ?>"><?= e($recipient['subscription_name']) ?></a><?php endif; ?></span><span class="ml-status <?= (int)$recipient['active']===2?'ml-accepted':'ml-closed' ?>"><?= (int)$recipient['active']===2?'Active':'Inactive' ?></span></header>
                                    <div class="ml-member-profile"><img src="<?= e($photo) ?>" alt=""><div><strong><?= e($name) ?></strong><div><?= e($recipient['email']) ?></div><div><?= e($recipient['phone_number']) ?></div></div></div>
                                    <?php if ($recipient['active'] !== null): ?>
                                        <div class="ml-member-links">
                                            <a href="<?= e($base) ?>/admin/member-actions.php?action=details&amp;id=<?= $memberId ?>">Account Details</a>
                                            <a href="<?= e($base) ?>/public/member.php?id=<?= $memberId ?>" target="_blank" rel="noopener">View Live Profile</a>
                                            <a href="<?= e($base) ?>/public/account/contact.php?admin_member=<?= $memberId ?>">Quick Edit</a>
                                            <?php if ((int)$recipient['active']===2): ?><form method="post" action="<?= e($base) ?>/admin/login-as-member.php" target="_blank"><input type="hidden" name="csrf_token" value="<?= e($csrf) ?>"><input type="hidden" name="member_id" value="<?= $memberId ?>"><button type="submit">Login as Member</button></form><?php endif; ?>
                                            <a href="<?= e($base) ?>/admin/member-actions.php?action=payment-history&amp;id=<?= $memberId ?>">Billing History</a>
                                            <?php if (filter_var($recipient['email'],FILTER_VALIDATE_EMAIL)): ?><a href="mailto:<?= e($recipient['email']) ?>">Email Member</a><?php endif; ?>
                                        </div>
                                        <?php if ($recipient['lead_accepted']===''): ?><form method="post" class="ml-accept"><?php mlHidden('accept',$csrf,$filters); ?><input type="hidden" name="lead_id" value="<?= $id ?>"><input type="hidden" name="member_id" value="<?= $memberId ?>"><button type="submit">Mark Match Accepted</button></form><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </details><small class="ml-muted">Member #<?= $memberId ?></small>
                        <?php endforeach; ?>
                    </td>
                    <td data-ml-col="matches">
                        <div><?= (int)$lead['matched'] ?><?= (int)$settings['match_limit']>0 ? ' / '.(int)$settings['match_limit'] : '' ?> matched
                        <?php if ((int)$settings['match_limit']>0): ?><progress max="<?= (int)$settings['match_limit'] ?>" value="<?= min((int)$settings['match_limit'],(int)$lead['matched']) ?>" aria-label="Configured match target"></progress><?php endif; ?></div>
                        <small class="ml-muted"><?= (int)$lead['accepted'] ?><?= $settings['accept_limit']!==null ? ' / '.(int)$settings['accept_limit'] : '' ?> accepted</small>
                    </td>
                    <td data-ml-col="price"><span class="ml-status ml-accepted">₹<?= e(number_format((float)$lead['lead_price'],2)) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
    <footer class="ml-pagination">
        <span><?= $total?$offset+1:0 ?>–<?= $offset+count($leads) ?> of <?= $total ?></span>
        <label>Rows per page <select name="limit" form="ml-filter" data-ml-change><?php foreach ($limits as $size): ?><option <?= $limit===$size?'selected':'' ?>><?= $size ?></option><?php endforeach; ?></select></label>
        <nav aria-label="Lead pages">
            <?php if ($page>1): ?><a class="ml-button" href="<?= e($link(['page'=>$page-1])) ?>" aria-label="Previous page">‹</a><?php else: ?><button disabled aria-label="Previous page">‹</button><?php endif; ?>
            <span aria-current="page"><?= $page ?></span>
            <?php if ($page<$pages): ?><a class="ml-button" href="<?= e($link(['page'=>$page+1])) ?>" aria-label="Next page">›</a><?php else: ?><button disabled aria-label="Next page">›</button><?php endif; ?>
        </nav>
    </footer>
    <dialog class="ml-dialog ml-smart-dialog" id="ml-smart" aria-labelledby="ml-smart-title">
        <form method="post"><?php mlHidden('smart-list',$csrf,$filters); ?>
            <span class="ml-question" aria-hidden="true">?</span>
            <h2 id="ml-smart-title">Create Smart List</h2>
            <p>The smart list keeps the current search and filters.</p>
            <label>Smart list name<input name="name" maxlength="255" placeholder="Enter a smart list name" required autofocus></label>
            <footer class="ml-buttons"><button type="button" data-ml-close>Cancel</button><button class="ml-primary" type="submit">Create Smart List</button></footer>
        </form>
    </dialog>

    <dialog class="ml-dialog ml-drawer" id="ml-editor" aria-labelledby="ml-editor-title">
        <form method="post" enctype="multipart/form-data"><?php mlHidden('new',$csrf,$filters); ?><input type="hidden" name="lead_id" value="">
            <header class="ml-drawer-header"><h2 id="ml-editor-title">New Lead</h2><div class="ml-buttons"><button type="button" data-ml-close>Cancel</button><button type="submit" class="ml-primary"><?= e($saveLabel) ?></button></div></header>
            <div class="ml-drawer-body">
                <div class="ml-info" data-ml-new-note><strong><i class="fa fa-info-circle"></i> Not Matched Automatically</strong><p>Leads added here are matched manually. After saving, use Match Lead.</p></div>
                <div class="ml-editor-grid">
                    <label class="ml-full">Lead Form<input value="<?= e($leadForm['form_title'] ?? '') ?>" readonly></label>
                    <?php if ($leadForm): ?><?= renderPublicForm($pdo,'bootstrap_get_match',$csrf,embeddedFields: $fieldSettings) ?><?php endif; ?>
                </div>
            </div>
        </form>
    </dialog>

    <dialog class="ml-dialog ml-drawer" id="ml-settings" aria-labelledby="ml-settings-title">
        <header class="ml-drawer-header"><h2 id="ml-settings-title">Lead Settings</h2><div class="ml-buttons"><button type="button" data-ml-close>Close</button><button type="submit" form="ml-general" class="ml-primary" data-ml-general-save>Save</button></div></header>
        <div class="ml-tabs" role="tablist" aria-label="Lead Settings">
            <button type="button" role="tab" aria-controls="ml-general" aria-selected="true" data-ml-tab="general">General</button>
            <button type="button" role="tab" aria-controls="ml-rules" aria-selected="false" data-ml-tab="rules">Lead Rules <span><?= count($settings['rules']) ?></span></button>
        </div>
        <form id="ml-general" class="ml-drawer-body" role="tabpanel" method="post" data-ml-tab-panel="general">
            <?php mlHidden('settings',$csrf,$filters); ?>
            <div class="ml-settings-list">
                <?php foreach ([
                    ['auto','Enable Automatic Lead Matching','Auto-matches leads to qualified members by location and/or category.',true],
                    ['visitor_limit','Maximum Leads per Visitor in 24 Hours','Enter 0 or leave empty for unlimited.',false],
                    ['match_limit','Maximum Matches','Entering 0 stops auto-matching. Manual matches are not limited.',false],
                    ['accept_limit','Maximum Accepted Matches','Entering 0 prevents match acceptance. Leave empty for unlimited.',false],
                    ['notify_invalid','Notify Admin When a Member Email Is Invalid','Emails the website contact when matching skips members with invalid email addresses.',true],
                    ] as [$key,$label,$help,$switch]): ?>
                    <label><span><strong><?= e($label) ?></strong><small><?= e($help) ?></small></span>
                        <?php if ($switch): ?><input class="ml-switch" type="checkbox" role="switch" name="<?= $key ?>" <?= $settings[$key]?'checked':'' ?>>
                        <?php else: ?><input type="number" min="0" max="9999" name="<?= $key ?>" value="<?= e($settings[$key]) ?>"><?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </form>
        <section id="ml-rules" class="ml-drawer-body" role="tabpanel" data-ml-tab-panel="rules" hidden>
            <div class="ml-info"><i class="fa fa-info-circle"></i> Decide how leads get routed, per membership plan.</div>
            <div class="ml-panel">
                <div class="ml-rule-toolbar"><input type="search" data-ml-rule-search placeholder="Search" aria-label="Search rules"><select data-ml-rule-status aria-label="Rule status"><option value="">Any status</option><option value="1">Enabled</option><option value="0">Disabled</option></select><button type="button" class="ml-primary" data-ml-rule="">＋ New Rule</button></div>
                <?php foreach ($settings['rules'] as $rule): ?>
                    <div class="ml-rule-row" data-ml-rule-name="<?= e(mb_strtolower($rule['name'])) ?>" data-ml-rule-enabled="<?= $rule['enabled']?'1':'0' ?>">
                        <button type="button" class="ml-dark" data-ml-rule="<?= e(json_encode($rule,JSON_INVALID_UTF8_SUBSTITUTE)) ?>">Edit</button>
                        <span><?= e($rule['name']) ?> <?php if ($rule['id']==='main'): ?><small class="ml-default">DEFAULT</small><?php else: ?><small><?= e($plans[$rule['plan']] ?? '') ?></small><?php endif; ?></span>
                        <span class="ml-status <?= $rule['enabled']?'ml-accepted':'ml-closed' ?>"><?= $rule['enabled']?'Enabled':'Disabled' ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </dialog>

    <dialog class="ml-dialog" id="ml-rule" aria-labelledby="ml-rule-title">
        <form method="post"><?php mlHidden('rule',$csrf,$filters); ?><input type="hidden" name="rule_id">
            <h2 id="ml-rule-title">New Rule</h2>
            <label>Rule name<input name="rule_name" maxlength="100" required></label>
            <label data-ml-rule-plan>Membership plan<select name="plan"><?php foreach ($plans as $id=>$name): ?><option value="<?= (int)$id ?>"><?= e($name) ?></option><?php endforeach; ?></select></label>
            <label>Match by<select name="by"><option value="either">Category or location</option><option value="both">Category and location</option><option value="category">Category</option><option value="location">Location</option></select></label>
            <label class="ml-inline"><input type="checkbox" name="enabled" checked> Enabled</label>
            <footer class="ml-buttons"><button type="button" data-ml-close>Cancel</button><button type="submit" class="ml-primary">Save</button></footer>
        </form>
    </dialog>
    <dialog class="ml-dialog" id="ml-match" aria-labelledby="ml-match-title">
        <form method="post"><?php mlHidden('match',$csrf,$filters); ?><input type="hidden" name="lead_id">
            <h2 id="ml-match-title">Match Lead</h2>
            <label>Find members<input type="search" data-ml-find placeholder="Search by name, email, or member ID"></label>
            <label>Member<select name="member_id" required></select></label>
            <p data-ml-match-result role="status"></p>
            <footer class="ml-buttons"><button type="button" data-ml-close>Cancel</button><button class="ml-primary" type="submit">Match Lead</button></footer>
        </form>
    </dialog>
    <dialog class="ml-dialog" id="ml-delete" aria-labelledby="ml-delete-title">
        <form method="post"><?php mlHidden('delete',$csrf,$filters); ?><input type="hidden" name="lead_id"><input type="hidden" name="confirmed" value="1">
            <h2 id="ml-delete-title">Delete Lead?</h2>
            <p>The lead and its match records will be removed.</p>
            <footer class="ml-buttons"><button type="button" data-ml-close>Cancel</button><button class="ml-delete-button" type="submit">Delete Lead</button></footer>
        </form>
    </dialog>
</section>
<script src="<?= e($base) ?>/assets/js/member-leads.js?v=<?= filemtime(__DIR__ . '/../assets/js/member-leads.js') ?>" defer></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
