<?php
if (empty($detail) || !isset($memberId, $leadId, $listArgs)) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../../includes/public_forms.php';

$canSetStatus = !$isAdminPreview && in_array($detail['lead_response'], ['', ...$personalStatuses], true);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verifyCsrf();
    if ($isAdminPreview) {
        http_response_code(403);
        exit('Preview is read-only.');
    }
    $where = " WHERE match_id=? AND user_id=? AND lead_id=? AND lead_type='direct'";
    $args = [date('YmdHis'), $detail['match_id'], $memberId, $leadId];
    if (isset($_POST['notes']) && is_string($_POST['notes'])) {
        $save = $pdo->prepare("UPDATE lead_matches SET lead_match_notes=?,lead_updated=? $where");
        $save->execute([$_POST['notes'], ...$args]);
        flash('success', 'Your notes have been saved.');
    } elseif ($canSetStatus && in_array($_POST['personal'] ?? null, ['', ...$personalStatuses], true)) {
        $save = $pdo->prepare("UPDATE lead_matches SET lead_response=?,lead_updated=? $where AND lead_response=?");
        $save->execute([$_POST['personal'], ...$args, $detail['lead_response']]);
    } else {
        http_response_code(400);
        exit('Invalid lead update.');
    }
    header('Location: ?' . http_build_query(['view'=>$leadId] + $listArgs), true, 303);
    exit;
}

$metaQuery = $pdo->prepare("SELECT `key`,value FROM users_meta WHERE `database`='leads' AND database_id=?");
$metaQuery->execute([$leadId]);
$meta = $metaQuery->fetchAll(PDO::FETCH_KEY_PAIR);
// Customized and original forms can share a shortcode. Use the submitted form name.
$source = $pdo->prepare('SELECT formname FROM leads WHERE lead_id=?');
$source->execute([$leadId]);
$formName = (string)$source->fetchColumn();
$fields = $formName === '' ? [] : memberLeadFields(['fields'=>publicFieldsByFormName($pdo, $formName)]);
$labels = ['lead_name'=>'Name','lead_email'=>'Email','lead_phone'=>'Phone Number',
    'preferred_reply_day'=>'Preferred Reply Day','preferred_reply_time'=>'Preferred Reply Time',
    'lead_location'=>'Location','lead_message'=>'Message'];
foreach (array_intersect_key($meta, $fields) as $key=>$value) {
    $labels[$key] ??= $fields[$key]['field_text'] ?: $key;
}
$origin = publicFormRedirectUrl((string)$detail['url_from']) ?: $config['base_url'].'/public/member.php?id='.$memberId.'&view=message';
$formatDate = static function ($value) {
    $date = DateTimeImmutable::createFromFormat('!YmdHis', (string)$value);
    return $date ? $date->format('m/d/Y g:i a') : '';
};
$accepted = $detail['display_status'] === 'Accepted' ? $formatDate($detail['lead_accepted']) : '';
$price = (float)$detail['match_price'] ?: (float)$detail['lead_price'];
memberAccountHeader($member, $section, $config, $isAdminPreview);
?>
<div class="lead-actions">
    <a href="?<?= e(http_build_query($listArgs)) ?>"><i class="fa fa-reply"></i> Go Back</a>
    <button type="button" onclick="window.print()"><i class="fa fa-print"></i> Print Lead</button>
</div>
<section class="lead-detail">
    <div class="lead-record">
        <form method="post" class="lead-title">
            <strong>Lead #<?= $leadId ?></strong>
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <select aria-label="My Status" name="personal" <?= $canSetStatus ? '' : 'disabled' ?> onchange="this.form.requestSubmit()">
                <option value="">My Status</option>
                <?php foreach ($personalStatuses as $label): ?>
                    <option <?= $detail['lead_response'] === $label ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <div class="lead-info">
            <dl>
                <div><dt>Lead Status</dt><dd><span class="lead-badge" data-status="<?= e($detail['display_status']) ?>">
                    <?php if ($detail['display_status'] === 'Accepted'): ?><i class="fa fa-check"></i><?php endif; ?>
                    <?= e($detail['display_status']) ?><?= $accepted ? ' on '.e($accepted) : '' ?>
                </span></dd></div>
                <div><dt>Date Matched</dt><dd><?= e($formatDate($detail['lead_matched'])) ?></dd></div>
                <div><dt>Lead Price</dt><dd class="lead-price">&#8377;<?= number_format($price,2) ?></dd></div>
            </dl>
            <dl>
                <?php foreach ($labels as $key=>$label):
                    $value = (string)($detail[$key] ?? $meta[$key] ?? '');
                    $decoded = json_decode($value,true);
                    if (is_array($decoded)) $value = implode(', ',array_filter($decoded,'is_scalar'));
                ?>
                    <div><dt><?= e($label) ?></dt><dd><span><?= nl2br(e($value)) ?></span>
                    <?php if ($value !== '' && in_array($key,['lead_name','lead_email','lead_phone'],true)): ?>
                        <button type="button" class="lead-copy"><i class="fa fa-copy"></i> Copy</button>
                    <?php endif; ?>
                    </dd></div>
                <?php endforeach; ?>
                <div class="lead-origin"><dt>Origin Page</dt><dd><a href="<?= e($origin) ?>" target="_blank" rel="noopener noreferrer"><?= e($origin) ?> <i class="fa fa-external-link"></i></a></dd></div>
            </dl>
            <form method="post" class="lead-notes">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <label for="personal-notes">My Personal Notes for This Lead:</label>
                <textarea id="personal-notes" name="notes" <?= $isAdminPreview ? 'readonly' : '' ?>><?= e($detail['lead_match_notes']) ?></textarea>
                <button <?= $isAdminPreview ? 'disabled' : '' ?>>Save My Notes</button>
            </form>
        </div>
    </div>
</section>
<script>
document.querySelectorAll('.lead-copy').forEach(button => {
    button.addEventListener('click', async () => {
        const source = button.previousElementSibling;
        const original = button.innerHTML;
        button.disabled = true;
        try {
            await navigator.clipboard.writeText(source.innerText);
            button.textContent = 'Copied';
        } catch {
            window.getSelection().selectAllChildren(source);
            button.textContent = 'Press Ctrl+C';
        }
        setTimeout(() => { button.innerHTML = original; button.disabled = false; }, 1800);
    });
});
</script>
<?php memberAccountFooter($config); ?>
