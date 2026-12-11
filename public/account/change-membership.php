<?php
$section = 'membership';
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/membership_plans.php';
require_once __DIR__ . '/../../includes/razorpay_test.php';
$paymentBlocked = $isAdminPreview || !empty($_SESSION['is_impersonating']);
$current = membershipPlanFor($pdo, (int)$member['subscription_id']);
$meta = mpMeta($pdo, (int)$member['subscription_id']);
$allowed = mpIds($current['upgradable_membership'] ?? '');
$plans = [];
foreach ($allowed as $id) {
    if ($id === (int)$member['subscription_id']) continue;
    $p = membershipPlanFor($pdo, $id);
    if (!$p || (int)$p['sub_active'] !== 1 || $p['subscription_type'] !== 'member' || $p['profile_type'] !== 'paid') continue;
    $p['meta'] = mpMeta($pdo, $id);
    $plans[$id] = $p;
}
$order = mpMap($meta['upgrade_order'] ?? '');
uasort($plans, static fn($a, $b) => ((int)($order[$a['subscription_id']] ?? 999)) <=> ((int)($order[$b['subscription_id']] ?? 999)));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    try {
        if ($paymentBlocked) throw new RuntimeException('Use your own member account to change plans.');
        if (!hash_equals(csrfToken(), (string)($_POST['csrf_token'] ?? ''))) throw new RuntimeException('Invalid request.');
        if (!tableExists($pdo, 'membership_test_payments')) throw new RuntimeException('Payment setup is incomplete.');
        $id = (int)($_POST['plan_id'] ?? 0);
        $p = $plans[$id] ?? null;
        $cycle = (string)($_POST['billing_cycle'] ?? '');
        if (!$p || !in_array($cycle, ['monthly', 'yearly'], true) || ($p['meta']['hide_' . $cycle . '_amount'] ?? '0') === '1') throw new RuntimeException('Select an available plan and billing period.');
        $amount = razorpayPlanAmount($p, $cycle);
        $key = razorpayTestKey();
        if (($_POST['action'] ?? '') === 'order') {
            $o = razorpayTestRequest('orders', ['amount' => $amount, 'currency' => 'INR', 'receipt' => 'mjc_' . bin2hex(random_bytes(12))]);
            $_SESSION['membership_change_orders'][$o['id']] = ['user' => $memberId, 'from' => (int)$member['subscription_id'], 'to' => $id, 'cycle' => $cycle, 'amount' => $amount];
            echo json_encode(['ok' => true, 'key' => $key, 'order_id' => $o['id'], 'amount' => $amount]);
            exit;
        }
        if (($_POST['action'] ?? '') !== 'verify') throw new RuntimeException('Invalid action.');
        $oid = (string)($_POST['razorpay_order_id'] ?? '');
        $pid = (string)($_POST['razorpay_payment_id'] ?? '');
        $pending = $_SESSION['membership_change_orders'][$oid] ?? null;
        if (!$pending || $pending !== ['user' => $memberId, 'from' => (int)$member['subscription_id'], 'to' => $id, 'cycle' => $cycle, 'amount' => $amount] || !preg_match('/^pay_[A-Za-z0-9]+$/D', $pid)) throw new RuntimeException('Payment does not match this plan change.');
        if (!hash_equals(hash_hmac('sha256', $oid . '|' . $pid, (string)getenv('RAZORPAY_KEY_SECRET')), (string)($_POST['razorpay_signature'] ?? ''))) throw new RuntimeException('Invalid payment signature.');
        $record = razorpayTestRequest('payments/' . rawurlencode($pid));
        if ($record['order_id'] !== $oid || $record['status'] !== 'captured' || (int)$record['amount'] !== $amount || $record['currency'] !== 'INR' || (int)($record['amount_refunded'] ?? 0) !== 0) throw new RuntimeException('Payment has not been captured.');
        $pdo->beginTransaction();
        $pdo->query('SELECT subscription_id FROM subscription_types ORDER BY subscription_id FOR UPDATE')->fetchAll();
        $fresh = membershipPlanFor($pdo, $id);
        $old = membershipPlanFor($pdo, $pending['from']);
        if (!$fresh || (int)$fresh['sub_active'] !== 1 || $fresh['profile_type'] !== 'paid' || !in_array($id, mpIds($old['upgradable_membership'] ?? ''), true) || razorpayPlanAmount($fresh, $cycle) !== $amount || (mpMeta($pdo, $id)['hide_' . $cycle . '_amount'] ?? '0') === '1') throw new RuntimeException('Plan settings changed. Contact support about your payment.');
        $q = $pdo->prepare('UPDATE users_data SET subscription_id=? WHERE user_id=? AND subscription_id=?');
        $q->execute([$id, $memberId, $pending['from']]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Membership changed. Contact support.');
        $pdo->prepare('INSERT INTO membership_test_payments (payment_id,order_id,user_id,subscription_id,amount_paise,billing_cycle) VALUES (?,?,?,?,?,?)')->execute([$pid, $oid, $memberId, $id, $amount, $cycle]);
        $pdo->commit();
        unset($_SESSION['membership_change_orders'][$oid]);
        require_once __DIR__ . '/../../includes/email_templates.php';
        emailTemplateSend($pdo, 'upgrade-response', $memberId);
        echo json_encode(['ok' => true, 'redirect' => $config['base_url'] . '/public/account/home.php']);
        exit;
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Membership change: ' . $ex->getMessage());
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => $ex instanceof RuntimeException && !($ex instanceof PDOException) ? $ex->getMessage() : 'Unable to complete plan change. Contact support if payment was deducted.']);
        exit;
    }
}
memberAccountHeader($member, $section, $config, $isAdminPreview);
?>
<link rel="stylesheet" href="<?= e($config['base_url']) ?>/public/assets/css/change-membership.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/change-membership.css') ?>">
<section class="mc-panel">
    <h1><?= e(($meta['upgrade_page_header'] ?? '') ?: 'Change Your Membership Plan') ?><small><?= e($member['subscription_name'] ?? '') ?></small></h1>
    <form id="mc-form" data-payment-blocked="<?= $paymentBlocked ? '1' : '0' ?>">
        <?php if ($paymentBlocked): ?><p class="mc-notice">Payment is unavailable in administrator preview or Login as Member. Sign in directly with the member account to continue to payment.</p><?php endif; ?>
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
        <?php if (!empty($meta['upgrade_page_description'])): ?><p><?= e($meta['upgrade_page_description']) ?></p><?php endif; ?>
        <?php foreach ($plans as $id => $p): ?>
            <div class="mc-card">
                <label class="mc-name"><input type="radio" name="plan_id" value="<?= $id ?>" <?= ((int)($meta['upgrade_preselected'] ?? 0) === $id) ? 'checked' : '' ?> required> <?= e($p['subscription_name']) ?></label>
                <?php foreach (['monthly' => 'Monthly', 'yearly' => 'Annually'] as $cycle => $label): if (($p['meta']['hide_' . $cycle . '_amount'] ?? '0') === '1' || (float)$p[$cycle . '_amount'] < 1) continue; ?>
                    <label class="mc-price"><input type="radio" name="billing_cycle" value="<?= $cycle ?>" data-plan="<?= $id ?>" disabled> <?= $label ?>: &nbsp; ₹<?= number_format((float)$p[$cycle . '_amount'], 2) ?> per <?= $cycle === 'monthly' ? 'Month' : 'Year' ?>
                        <?php if ($cycle === 'yearly' && (float)$p['monthly_amount'] > 0 && ($p['meta']['hide_monthly_amount'] ?? '0') !== '1' && ($saving = floor(100 * (1 - (float)$p['yearly_amount'] / (12 * (float)$p['monthly_amount'])))) > 0): ?><span>Save <?= $saving ?>% with this option</span><?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <?php if (!$plans): ?><p>No paid plan changes are currently available for your membership.</p><?php endif; ?>
        <p id="mc-error" role="alert"></p>
        <button class="mc-continue" type="submit" disabled>Click to Continue</button>
    </form>
</section>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
    const f = document.getElementById('mc-form'),
        msg = document.getElementById('mc-error'),
        btn = f.querySelector('button');
    const blocked = f.dataset.paymentBlocked === '1';
    let busy = false;

    function sync() {
        const id = f.querySelector('[name=plan_id]:checked')?.value;
        for (const r of f.querySelectorAll('[name=billing_cycle]')) {
            r.disabled = r.dataset.plan !== id;
            if (r.disabled) r.checked = false;
        }
        const first = f.querySelector('[name=billing_cycle]:not(:disabled)');
        if (first && !f.querySelector('[name=billing_cycle]:checked')) first.checked = true;
        btn.disabled = blocked || busy || !id || !f.querySelector('[name=billing_cycle]:checked:not(:disabled)');
    }
    f.addEventListener('change', sync);
    sync();
    async function request(data) {
        const res = await fetch(location.href, {
            method: 'POST',
            body: data
        });
        const result = await res.json();
        if (!result.ok) throw Error(result.message);
        return result;
    }
    f.addEventListener('submit', async e => {
        e.preventDefault();
        if (blocked || busy) return;
        msg.textContent = '';
        const data = new FormData(f);
        if (!data.get('billing_cycle')) {
            msg.textContent = 'Select a billing period.';
            return;
        }
        busy = true;
        sync();
        try {
            data.set('action', 'order');
            const o = await request(data);
            const checkout = new Razorpay({
                key: o.key,
                order_id: o.order_id,
                amount: o.amount,
                currency: 'INR',
                name: 'Membership Plan Change',
                handler: async payment => {
                    try {
                        data.set('action', 'verify');
                        for (const [k, v] of Object.entries(payment)) data.set(k, v);
                        const result = await request(data);
                        location.href = result.redirect;
                    } catch (err) {
                        msg.textContent = err.message;
                        busy = false;
                        sync();
                    }
                },
                modal: {
                    ondismiss: () => {
                        busy = false;
                        sync();
                    }
                }
            });
            checkout.on('payment.failed', () => {
                msg.textContent = 'Payment failed. Your current plan is unchanged.';
                busy = false;
                sync();
            });
            checkout.open();
        } catch (err) {
            msg.textContent = err.message;
            busy = false;
            sync();
        }
    });
</script>
<?php memberAccountFooter($config); ?>