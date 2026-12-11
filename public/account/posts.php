<?php
$section = 'posts';
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/razorpay_test.php';
require_once __DIR__ . '/../../includes/widget_components.php';
require_once __DIR__ . '/../../includes/public_forms.php';

$allTypes = memberPostTypes($pdo, $member);
$requestedSlug = strtolower(trim((string)($_GET['slug'] ?? '')));
$type = (int)($_GET['type'] ?? 0);
$pt = null;
foreach ($allTypes as $candidate) {
    if ($type > 0 && (int)$candidate['data_id'] === $type) { $pt = $candidate; break; }
    if ($requestedSlug !== '' && memberPostTypeSlug($candidate) === $requestedSlug) { $pt = $candidate; $type = (int)$candidate['data_id']; break; }
}
if (!$pt || (!$pt['post'] && !$pt['view'])) {
    http_response_code(403);
    exit('This post type is not available for your membership.');
}

$isAddRequest = isset($_GET['add']) || (($requestedSlug !== '') && basename(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '') === 'add');
 $editId = (int)($_GET['edit'] ?? 0);
$cloneId = (int)($_GET['clone'] ?? 0);
$detailId = (int)($_GET['post'] ?? 0);
$source = null;
if ($editId || $cloneId || $detailId) {
    $q = $pdo->prepare('SELECT * FROM data_posts WHERE post_id=? AND user_id=? AND data_id=?');
    $q->execute([$editId ?: ($cloneId ?: $detailId), $memberId, $type]);
    $source = $q->fetch(PDO::FETCH_ASSOC);
    if (!$source) { http_response_code(404); exit('Post not found.'); }
}
$add = $isAddRequest && $pt['post'] && !$isAdminPreview;
$viewUrl = memberPostTypeUrl($pt, 'view', $isAdminPreview ? ['admin_member' => $memberId] : []);
$addUrl = memberPostTypeUrl($pt, 'add');
$baseUrl = rtrim((string)$config['base_url'], '/');
$error = '';
$notice = '';

function memberPostFormIdentity(array $postType): array
{
    $slug = memberPostTypeSlug($postType);
    $name = 'feature_member_' . str_replace('-', '_', $slug);
    $title = 'Feature-Member ' . ucwords(str_replace('-', ' ', $slug));
    return ['name' => $name, 'title' => $title];
}

function memberPostFormName(PDO $pdo, array $postType): ?string
{
    if (!tableExists($pdo, 'forms')) return null;
    $identity = memberPostFormIdentity($postType);
    $q = $pdo->prepare('SELECT form_name FROM forms WHERE form_name=? OR form_title=? ORDER BY CASE WHEN form_title=? THEN 0 ELSE 1 END, form_id DESC LIMIT 1');
    $q->execute([$identity['name'], $identity['title'], $identity['title']]);
    $value = $q->fetchColumn();
    if ($value !== false) return (string)$value;
    // Use the existing post-type form mapping when available.
    $mapping = $pdo->prepare("SELECT value FROM users_meta WHERE `database`='data_categories' AND database_id=? AND `key`='form_fields_name' ORDER BY meta_id DESC LIMIT 1");
    $mapping->execute([(int)$postType['data_id']]);
    $configured = trim((string)$mapping->fetchColumn());
    if ($configured !== '') {
        $form = getPublicFormByShortcode($pdo, $configured);
        if ($form && (string)$form['form_name'] === $configured) return $configured;
    }
    // Conventional form name and display title, derived from the post type.
    $fallback = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$postType['system_name'])) . '_fields';
    $q = $pdo->prepare('SELECT form_name FROM forms WHERE form_name=? AND form_title=? LIMIT 1');
    $q->execute([$fallback, 'Feature - ' . $postType['label']]);
    if ($name = $q->fetchColumn()) return (string)$name;
    return null;
}

function memberArticleFieldMap(PDO $pdo, string $formName): array
{
    $q = $pdo->prepare('SELECT field_name, field_text, field_type, field_required FROM form_fields WHERE form_name=? AND field_input_view<>\'0\' ORDER BY field_order, field_id');
    $q->execute([$formName]);
    $map = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $field) {
        $name = trim((string)$field['field_name']);
        $label = strtolower(trim(strip_tags((string)$field['field_text'])));
        $key = strtolower($name) . ' ' . $label;
        if (preg_match('/title|headline|article.?name/', $key)) $map['title'] = $name;
        elseif (preg_match('/categor/', $key)) $map['category'] = $name;
        elseif (preg_match('/tag|keyword/', $key)) $map['tags'] = $name;
        elseif (preg_match('/content|description|article.?body|body/', $key)) $map['content'] = $name;
        elseif (preg_match('/image|photo|thumbnail|featured.?picture/', $key) && formFieldInternalType((string)$field['field_type']) === 'file') $map['image'] = $name;
        elseif (preg_match('/publish/', $key)) $map['publish'] = $name;
    }
    return $map;
}

function memberArticleUpload(array $files, string $fieldName): ?string
{
    if ($fieldName === '' || !isset($files['name'][$fieldName])) return null;
    $error = (int)($files['error'][$fieldName] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) return null;
    if ($error !== UPLOAD_ERR_OK) throw new RuntimeException('The image upload failed. Please try again.');
    $tmp = (string)($files['tmp_name'][$fieldName] ?? '');
    $size = (int)($files['size'][$fieldName] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp) || $size < 1 || $size > 5 * 1024 * 1024) throw new RuntimeException('Choose an image smaller than 5 MB.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $extensions = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'image/gif'=>'gif'];
    if (!isset($extensions[$mime]) || !getimagesize($tmp)) throw new RuntimeException('Choose a valid JPG, PNG, WEBP or GIF image.');
    $directory = dirname(__DIR__) . '/uploads/member_posts';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('The image upload directory is unavailable.');
    $filename = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($tmp, $directory . '/' . $filename)) throw new RuntimeException('The image could not be saved.');
    return 'uploads/member_posts/' . $filename;
}

function saveMemberPost(PDO $pdo, array $member, array $postType, array $data, ?string $image): int
{
    $values = [
        'post_title' => $data['title'],
        'post_caption' => '',
        'post_content' => safeMemberRichText($data['content']),
        'post_category' => $data['category'],
        'post_filename' => $image ? basename($image) : bin2hex(random_bytes(16)),
        'post_image' => $image ?? '',
        'post_type' => (string)$postType['system_name'],
        'data_type' => (string)$postType['data_type'],
        'post_date' => date('YmdHis'),
        'post_tags' => $data['tags'],
        'post_status' => $data['publish'] ? 1 : 0,
        'post_live_date' => date('YmdHis'),
        'post_author' => trim((string)$member['first_name'] . ' ' . (string)$member['last_name']),
        'post_token' => bin2hex(random_bytes(16)),
        'post_updated' => date('YmdHis'),
        'user_id' => (int)$member['user_id'],
        'data_id' => (int)$postType['data_id'],
        'sticky_post_expiration_date' => '1970-01-01',
        'additional_fields' => json_encode($data['extra'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE),
    ];
    $formName = (string)($data['form_name'] ?? '');
    $selected = $formName !== '' ? getPublicFormByShortcode($pdo, $formName) : null;
    if (!$selected || (string)$selected['form_name'] !== $formName || (int)$selected['form_id'] !== (int)($data['form_id'] ?? 0)) throw new RuntimeException('Post form is unavailable or has changed.');
    $destination = configuredFormDestination($pdo, $formName, 'data_posts', 'post_id');
    validateIndependentDestination($pdo, $destination);
    if (isset($data['destination']) && $data['destination'] !== array_slice($destination, 0, 2)) throw new RuntimeException('Form destination changed during submission.');
    $canonical = ['data_posts', 'post_id', [], $formName];
    $q = $pdo->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $q->execute(['data_posts']);
    $canonical[2] = $q->fetchAll(PDO::FETCH_COLUMN);
    $submitted = $data['extra'] ?? [];
    foreach (memberArticleFieldMap($pdo, $formName) as $kind => $name) {
        $mapped = ['title'=>'post_title','content'=>'post_content','category'=>'post_category','tags'=>'post_tags','image'=>'post_image','publish'=>'post_status'];
        if (isset($mapped[$kind])) $submitted[$name] = $values[$mapped[$kind]];
    }
    [$direct, $metadata] = splitDestinationFields($destination[2], $destination[1], $submitted);
    // System-owned publishing attributes cannot be overridden by submitted fields.
    $values['additional_fields'] = '{}';
    // Keep event listing fields in the canonical post even for custom destinations.
    foreach (['post_start_date','post_expire_date','post_location','post_price','post_org_url'] as $column) {
        if (array_key_exists($column, $submitted)) $values[$column] = $submitted[$column];
    }
    if (isset($values['post_price']) && $values['post_price'] === '') $values['post_price'] = '0';
    if (isset($values['post_price']) && !is_numeric($values['post_price'])) throw new RuntimeException('Enter a valid cost to attend.');
    $indexValues = array_intersect_key($values, array_flip($canonical[2]));
    if (!empty($data['edit_id'])) {
        $postId = (int)$data['edit_id'];
        $q = $pdo->prepare('SELECT post_id FROM data_posts WHERE post_id=? AND user_id=? AND data_id=? FOR UPDATE');
        $q->execute([$postId, $member['user_id'], $postType['data_id']]);
        if (!$q->fetchColumn()) throw new RuntimeException('Post not found.');
        $q = $pdo->prepare("SELECT value FROM users_meta WHERE `database`='data_posts' AND database_id=? AND `key`='__mjd_post_destination'");
        $q->execute([$postId]); $link = json_decode((string)$q->fetchColumn(), true);
        $recordId = $postId;
        if ($link) {
            if ($link[0] !== $destination[0] || $link[1] !== $destination[1]) throw new RuntimeException('The original post destination has changed.');
            $recordId = (int)$link[2];
        } elseif ($destination[0] !== 'data_posts') throw new RuntimeException('The original post destination has changed.');
        foreach (['post_date','post_live_date','post_token','post_filename','additional_fields','sticky_post_expiration_date'] as $key) unset($indexValues[$key]);
        $update = static function($table,$pk,$id,$fields) use ($pdo) {
            unset($fields[$pk]); if (!$fields) return;
            $sql = implode(',',array_map(static fn($k)=>'`'.str_replace('`','``',$k).'`=?',array_keys($fields)));
            $q=$pdo->prepare('UPDATE `'.$table.'` SET '.$sql.' WHERE `'.$pk.'`=?'); $q->execute([...array_values($fields),$id]);
        };
        $update('data_posts','post_id',$postId,$destination[0]==='data_posts'?array_replace($direct,$indexValues):$indexValues);
        if ($link) $update($destination[0],$destination[1],$recordId,array_replace($direct,array_intersect_key($indexValues,array_flip($destination[2]))));
        $del=$pdo->prepare('DELETE FROM users_meta WHERE `database`=? AND database_id=? AND `key`=?');
        foreach ($metadata as $key=>$value) $del->execute([$destination[0],$recordId,$key]);
    } else     if ($destination[0] === 'data_posts') {
        $indexValues = array_replace($direct, $indexValues);
        $postId = insertDynamicDestination($pdo, $destination, $indexValues);
        $recordId = $postId;
    } else {
        $direct = array_replace($direct, array_intersect_key($values, array_flip($destination[2])));
        unset($direct[$destination[1]]);
        $recordId = insertDynamicDestination($pdo, $destination, $direct);
        $postId = insertDynamicDestination($pdo, $canonical, $indexValues);
    }
    $meta = $pdo->prepare('INSERT INTO users_meta (`database`,database_id,`key`,`value`,date_added) VALUES (?,?,?,?,?)');
    foreach ($metadata as $name => $value) {
        $meta->execute([$destination[0], $recordId, $name, is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : (string)$value, date('YmdHis')]);
    }
    if (empty($data['edit_id']) && $destination[0] !== 'data_posts') {
        $meta->execute(['data_posts', $postId, '__mjd_post_destination', json_encode([$destination[0], $destination[1], $recordId], JSON_THROW_ON_ERROR), date('YmdHis')]);
    }
    return $postId;
}

// Notifications use the submitted form's current settings, after a successful commit.
function notifySavedMemberPost(PDO $pdo, array $member, array $postType, array $data, int $postId, string $baseUrl): void
{
    try {
        require_once __DIR__ . '/../../includes/email_templates.php';
        $q = $pdo->prepare('SELECT * FROM forms WHERE form_id=? AND form_name=?');
        $q->execute([(int)$data['form_id'], (string)$data['form_name']]);
        $form = $q->fetch(PDO::FETCH_ASSOC);
        if (!$form || (empty($form['form_email_on']) && empty($form['email_admin']))) return;
        $q = $pdo->prepare('SELECT * FROM data_posts WHERE post_id=? AND user_id=? AND data_id=?');
        $q->execute([$postId, (int)$member['user_id'], (int)$postType['data_id']]);
        $post = $q->fetch(PDO::FETCH_ASSOC);
        if (!$post) return;
        $origin = rtrim(getenv('MYJUSTDIAL_RESET_ORIGIN') ?: 'http://localhost', '/');
        $url = (preg_match('~^https?://~i', $baseUrl) ? $baseUrl : $origin . $baseUrl)
            . memberPostTypeUrl($postType, 'view', ['post'=>$postId]);
        $values = ['post_url'=>$url, 'post_status'=>empty($post['post_status']) ? 'Draft' : 'Published'];
        foreach (['post_title','post_date','post_start_date','post_expire_date','post_location','post_category','post_tags','post_author','post_price','post_org_url'] as $key) {
            $values[$key] = (string)($post[$key] ?? '');
        }
        emailFormNotifications($pdo, $form, (string)$member['email'], $values, (int)$member['user_id']);
    } catch (Throwable $e) {
        error_log('Post notification unavailable: ' . $e->getMessage());
    }
}

function createPostPaymentOrder(array $postType, int $memberId, array $postData, ?string $image): array
{
    $amount = (int)$postType['price'];
    if ($amount < 100) throw new RuntimeException('The configured additional post price is invalid. Contact the website administrator.');
    $order = razorpayTestRequest('orders', ['amount' => $amount, 'currency' => 'INR', 'receipt' => 'post_' . bin2hex(random_bytes(10)), 'notes' => ['member_id' => (string)$memberId, 'data_id' => (string)$postType['data_id']]]);
    if (empty($order['id']) || (int)($order['amount'] ?? 0) !== $amount || ($order['currency'] ?? '') !== 'INR') throw new RuntimeException('The payment gateway returned an invalid order.');
    $_SESSION['member_post_orders'][$order['id']] = ['member_id'=>$memberId, 'data_id'=>(int)$postType['data_id'], 'amount'=>$amount, 'data'=>$postData, 'image'=>$image, 'created'=>time()];
    return ['id'=>$order['id'], 'amount'=>$amount, 'key'=>razorpayTestKey()];
}

// Each publishing page has its own editable shortcode placement, if present.
$placementSlug = memberPostTypeSlug($pt);
$placementFile = __DIR__ . '/post-publishing/' . $placementSlug . '.php';
if (preg_match('/^[a-z0-9-]+$/D', $placementSlug) && is_file($placementFile)) {
    $postPlacement = trim((string) require $placementFile);
    $widgetMapping = true; // Explicit placement: never fall back to a form.
} else {
    // Each post type can select its own managed widget using existing metadata.
    // Unconfigured post types retain their previous direct-form behavior.
    $placementQuery = $pdo->prepare("SELECT `value` FROM users_meta WHERE `database`='data_categories' AND database_id=? AND `key`='post_widget_shortcode' ORDER BY meta_id DESC LIMIT 1");
    $placementQuery->execute([$type]);
    $widgetMapping = $placementQuery->fetchColumn();
    $configuredWidget = trim((string)$widgetMapping);
    // A configured placement is widget-only, even if empty or invalid.
    if ($widgetMapping !== false) {
        $postPlacement = preg_match('/^\[widget=[^\]\r\n]+\]$/D', $configuredWidget) ? $configuredWidget : '';
    } else {
        $defaultPostForm = memberPostFormName($pdo, $pt);
        $postPlacement = $defaultPostForm !== null ? '[form=' . $defaultPostForm . ']' : '';
    }
}
$placedPostForms = [];
$postFormHtml = '';
if ($add) {
    require_once __DIR__ . '/../../includes/public_shortcodes.php';
    $managedPostFormContext = static function (array $form, string $reference) use ($pdo, &$placedPostForms): ?string {
        // Authentication must retain its own handler, not become a post submission.
        if (publicFormIsLogin($form, $reference)) return null;
        foreach ($form['fields'] ?? [] as $field) {
            if (publicFormIsCredentialField($field)) return null;
        }
        $placedPostForms[$reference] = ['name'=>(string)$form['form_name'], 'id'=>(int)$form['form_id']];
        $action = (string)($_SERVER['REQUEST_URI'] ?? '');
        return '<div class="function-form-widget">' . renderPublicForm($pdo, $reference, csrfToken(), $action, true) . '</div>';
    };
    $postFormHtml = $postPlacement !== '' ? renderManagedPlacement($pdo, $postPlacement, $managedPostFormContext) : ($widgetMapping !== false ? '<p>Post widget is not configured correctly.</p>' : '<p>Post form is not configured in Form Manager.</p>');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uploadedImage = null;
    try {
        verifyCsrf();
        if (isset($_POST['delete_post'])) {
            if (!$pt['post'] || $isAdminPreview) throw new RuntimeException('Not permitted.');
            $pdo->beginTransaction();
            $id=(int)$_POST['delete_post'];
            $q=$pdo->prepare('SELECT post_id FROM data_posts WHERE post_id=? AND user_id=? AND data_id=? FOR UPDATE'); $q->execute([$id,$memberId,$type]);
            if (!$q->fetchColumn()) throw new RuntimeException('Post not found.');
            $q=$pdo->prepare("SELECT value FROM users_meta WHERE `database`='data_posts' AND database_id=? AND `key`='__mjd_post_destination'"); $q->execute([$id]);
            if ($q->fetchColumn()) throw new RuntimeException('This post has a custom destination; deletion is not supported safely.');
            $q=$pdo->prepare("DELETE FROM users_meta WHERE `database`='data_posts' AND database_id=?"); $q->execute([$id]);
            $q=$pdo->prepare('DELETE FROM data_posts WHERE post_id=? AND user_id=? AND data_id=?'); $q->execute([$id,$memberId,$type]);
            $pdo->commit(); header('Location: '.$baseUrl.$viewUrl,true,303); exit;
        }
        if (!$add) throw new RuntimeException('Publishing is not permitted for this membership.');
        $lock = $pdo->prepare('SELECT subscription_id FROM users_data WHERE user_id=? FOR UPDATE');
        $pdo->beginTransaction();
        $lock->execute([$memberId]);
        $freshPlanId = (int)$lock->fetchColumn();
        $member['subscription_id'] = $freshPlanId;
        $fresh = memberPostTypes($pdo, $member)[$type] ?? null;
        if (!$fresh || !$fresh['post']) throw new RuntimeException('Your publishing permission has changed. Refresh the page.');

        $paymentOrderId = trim((string)($_POST['razorpay_order_id'] ?? ''));
        $paymentId = trim((string)($_POST['razorpay_payment_id'] ?? ''));
        $paymentSignature = trim((string)($_POST['razorpay_signature'] ?? ''));
        if ($paymentOrderId !== '' || $paymentId !== '' || $paymentSignature !== '') {
            $pending = $_SESSION['member_post_orders'][$paymentOrderId] ?? null;
            if (!$pending || (int)$pending['member_id'] !== $memberId || (int)$pending['data_id'] !== $type || $pending['created'] < time() - 1800) throw new RuntimeException('This payment session has expired. Please try again.');
            if (!preg_match('/^pay_[A-Za-z0-9]+$/D', $paymentId)) throw new RuntimeException('Invalid payment reference.');
            $secret = (string)getenv('RAZORPAY_KEY_SECRET');
            if ($secret === '' || !hash_equals(hash_hmac('sha256', $paymentOrderId . '|' . $paymentId, $secret), $paymentSignature)) throw new RuntimeException('Payment signature verification failed.');
            $payment = razorpayTestRequest('payments/' . rawurlencode($paymentId));
            if (($payment['order_id'] ?? '') !== $paymentOrderId || ($payment['status'] ?? '') !== 'captured' || (int)($payment['amount'] ?? 0) !== (int)$pending['amount'] || ($payment['currency'] ?? '') !== 'INR' || (int)($payment['amount_refunded'] ?? 0) > 0) throw new RuntimeException('Payment has not been captured for the configured amount.');
            if (!$fresh['charge'] || (int)$fresh['price'] !== (int)$pending['amount']) throw new RuntimeException('Membership publishing settings changed during checkout.');
            if (tableExists($pdo, 'users_meta')) {
                $duplicate = $pdo->prepare("SELECT COUNT(*) FROM users_meta WHERE `database`='post_transactions' AND `key`='razorpay_payment_id' AND value=?");
                $duplicate->execute([$paymentId]);
                if ((int)$duplicate->fetchColumn() > 0) throw new RuntimeException('This payment has already been applied.');
            }
            $postId = saveMemberPost($pdo, $member, $fresh, $pending['data'], $pending['image']);
            $transaction = $pdo->prepare('INSERT INTO post_transactions (invoice_id,bought_by,related_id,credit_used,payment_action,created) VALUES (0,?,?,0,?,NOW())');
            $transaction->execute([$memberId, $postId, 'razorpay_post:' . $paymentId]);
            $transactionId = (int)$pdo->lastInsertId();
            if (tableExists($pdo, 'users_meta')) {
                $meta = $pdo->prepare("INSERT INTO users_meta (`database`,database_id,`key`,`value`,date_added) VALUES ('post_transactions',?,?,?,?)");
                $meta->execute([$transactionId, 'razorpay_order_id', $paymentOrderId, date('YmdHis')]);
                $meta->execute([$transactionId, 'razorpay_payment_id', $paymentId, date('YmdHis')]);
                $meta->execute([$transactionId, 'razorpay_amount', (string)$pending['amount'], date('YmdHis')]);
            }
            $pdo->commit();
            unset($_SESSION['member_post_orders'][$paymentOrderId]);
            notifySavedMemberPost($pdo, $member, $fresh, $pending['data'], $postId, $baseUrl);
            header('Location: ' . $baseUrl . $viewUrl, true, 303);
            exit;
        }

        $reference = $_POST['public_form_shortcode'] ?? '';
        $selected = is_string($reference) ? ($placedPostForms[$reference] ?? null) : null;
        if (!$selected) throw new RuntimeException('The submitted form is not configured on this page. Refresh and try again.');
        $formName = $selected['name'];
        $destination = configuredFormDestination($pdo, $formName, 'data_posts', 'post_id');
        validateIndependentDestination($pdo, $destination);
        $fieldMap = memberArticleFieldMap($pdo, $formName);
        $fields = is_array($_POST['fields'] ?? null) ? $_POST['fields'] : [];
        $getField = static function (string $key, string $fallback = '') use ($fieldMap, $fields): string {
            $name = $fieldMap[$key] ?? '';
            $value = $name !== '' ? ($fields[$name] ?? $fallback) : $fallback;
            return is_scalar($value) ? trim((string)$value) : $fallback;
        };
        $title = $getField('title', (string)($_POST['title'] ?? ''));
        $content = $getField('content', (string)($_POST['content'] ?? ''));
        $category = $getField('category', (string)($_POST['category'] ?? ''));
        $tags = $getField('tags', (string)($_POST['tags'] ?? ''));
        if (!empty($_POST['website_address'])) throw new RuntimeException('The form could not be submitted.');
        $requiredQuery = $pdo->prepare('SELECT field_name, field_text, field_type FROM form_fields WHERE form_name=? AND field_required=1 AND field_input_view<>\'0\'');
        $requiredQuery->execute([$formName]);
        foreach ($requiredQuery->fetchAll(PDO::FETCH_ASSOC) as $requiredField) {
            $requiredName = (string)$requiredField['field_name'];
            $requiredType = formFieldInternalType((string)$requiredField['field_type']);
            if ($requiredType === 'file') {
                if ($source && !empty($source['post_image']) && $requiredName === ($fieldMap['image'] ?? '')) continue;
                if (!isset($_FILES['fields']['error'][$requiredName]) || (int)$_FILES['fields']['error'][$requiredName] === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Please upload ' . trim(strip_tags((string)$requiredField['field_text'])) . '.');
            } elseif (!in_array($requiredType, ['submit', 'captcha', 'html', 'section', 'honeypot'], true)) {
                $value = $fields[$requiredName] ?? '';
                if (is_array($value)) {
                    $present = count(array_filter($value, static fn($item) => is_scalar($item) && trim((string)$item) !== '')) > 0;
                } elseif (is_scalar($value)) {
                    $text = (string)$value;
                    if (in_array($requiredType, ['richtext', 'richtext_image', 'richtext_elements', 'richtext_media'], true)) {
                        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $text = str_replace("\u{00A0}", ' ', $text);
                    }
                    $present = trim($text) !== '';
                } else {
                    $present = false;
                }
                if (!$present) throw new RuntimeException('Please complete ' . trim(strip_tags((string)$requiredField['field_text'])) . '.');
            }
        }
        if (strlen($title) > 255) throw new RuntimeException('Enter an article title up to 255 characters.');
        $publishValue = strtolower($getField('publish', (string)($_POST['publish'] ?? 'no')));
        $publish = in_array($publishValue, ['1','yes','true','publish'], true);
        if (isset($_FILES['fields']) && is_array($_FILES['fields']['name'] ?? null)) {
            $uploadedImage = memberArticleUpload($_FILES['fields'], (string)($fieldMap['image'] ?? ''));
        }
        $allowed = $pdo->prepare("SELECT field_name FROM form_fields WHERE form_name=? AND field_input_view<>'0'");
        $allowed->execute([$formName]);
        $allowedNames = $allowed->fetchAll(PDO::FETCH_COLUMN);
        $extra = [];
        foreach ($fields as $fieldName => $value) {
            if (!in_array($fieldName, $allowedNames, true) || !is_scalar($value) || in_array($fieldName, array_values($fieldMap), true)) continue;
            $extra[(string)$fieldName] = substr((string)$value, 0, 20000);
        }
        if (!$uploadedImage && $source) $uploadedImage = $source['post_image'] ?: null;
        $postData = ['edit_id'=>$editId, 'title'=>$title, 'content'=>$content, 'category'=>$category, 'tags'=>$tags, 'publish'=>$publish, 'extra'=>$extra, 'form_name'=>$formName, 'form_id'=>$selected['id'], 'destination'=>array_slice($destination, 0, 2)];
        $pdo->commit();

        $fresh = memberPostTypes($pdo, $member)[$type] ?? null;
        if (!$fresh || !$fresh['post']) throw new RuntimeException('Publishing permission changed.');
        if ($editId) {
            $pdo->beginTransaction(); $postId = saveMemberPost($pdo,$member,$fresh,$postData,$uploadedImage); $pdo->commit();
            notifySavedMemberPost($pdo, $member, $fresh, $postData, $postId, $baseUrl);
            header('Location: '.$baseUrl.$viewUrl,true,303); exit;
        }
        if ($fresh['charge']) {
            $order = createPostPaymentOrder($fresh, $memberId, $postData, $uploadedImage);
            $checkout = $order;
        } else {
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT subscription_id FROM users_data WHERE user_id=? FOR UPDATE');
            $q->execute([$memberId]);
            $member['subscription_id'] = (int)$q->fetchColumn();
            $latest = memberPostTypes($pdo, $member)[$type] ?? null;
            if (!$latest || !$latest['post'] || $latest['charge']) throw new RuntimeException('Your free post allowance has changed. Refresh and try again.');
            $postId = saveMemberPost($pdo, $member, $latest, $postData, $uploadedImage);
            $pdo->commit();
            notifySavedMemberPost($pdo, $member, $latest, $postData, $postId, $baseUrl);
            header('Location: ' . $baseUrl . $viewUrl, true, 303);
            exit;
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception instanceof PDOException ? 'Unable to save the post. No database changes were committed.' : $exception->getMessage();
    }
}

$rows = [];
if ($pt['view'] || $pt['post']) {
    $list = $pdo->prepare('SELECT post_id,post_title,post_status,post_date,post_image,post_content,post_location,post_start_date,post_expire_date FROM data_posts WHERE data_id=? AND user_id=? ORDER BY post_id DESC');
    $list->execute([$type, $memberId]);
    $rows = $list->fetchAll(PDO::FETCH_ASSOC);
}

$newLabel = '+ New ' . $pt['data_name'] . ($pt['charge'] ? ' — ₹' . number_format($pt['price']/100, 2) : '');
function memberPostDisplayDate(string $value): string {
    if (preg_match('/^\d{8}(?:\d{6})?$/D', $value)) $value = substr($value,0,4).'-'.substr($value,4,2).'-'.substr($value,6,2);
    $time = strtotime($value);
    return $time && $value !== '0000-00-00' ? date('d/m/Y', $time) : '';
}
memberAccountHeader($member, $section, $config, $isAdminPreview);
?>
<section class="member-posts-page">
    <?php if ($error !== ''): ?><div class="member-post-alert" role="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($detailId && $source): ?>
<a class="member-post-back" href="<?= e($baseUrl.$viewUrl) ?>">← Go Back</a><div class="member-post-panel"><h2><?= e($source['post_title']) ?></h2><?php if ($source['post_image']): ?><img style="max-width:100%" src="<?= e($baseUrl.'/public/'.ltrim($source['post_image'],'/')) ?>" alt=""><?php endif; ?><div><?= safeMemberRichText($source['post_content']) ?></div></div>
<?php elseif (!$add): ?>
        <div class="member-post-tab"><i class="fa fa-<?= $pt['system_name'] === 'event' ? 'calendar' : 'pencil' ?>"></i> <?= e($pt['label']) ?> <span class="member-post-count"><?= count($rows) ?></span></div>
        <div class="member-post-panel">
            <?php if (!$rows): ?>
                <div class="member-post-empty"><h2>Publish Your First <?= e($pt['data_name']) ?></h2>
                    <?php if ($pt['post'] && !$isAdminPreview): ?><a class="member-post-primary" href="<?= e($baseUrl . $addUrl) ?>"><?= e($newLabel) ?></a><?php endif; ?>
                </div>
            <?php else: ?>
                <?php if ($pt['post'] && !$isAdminPreview): ?><a class="member-post-primary member-post-new" href="<?= e($baseUrl . $addUrl) ?>"><?= e($newLabel) ?></a><?php endif; ?>
                <div class="member-post-filters"><select data-post-size aria-label="Entries"><option value="5">5 entries</option><option value="10">10 entries</option><option value="25">25 entries</option></select><span></span><select data-post-sort aria-label="Sort"><option value="new">Newest</option><option value="old">Oldest</option></select><select data-post-status aria-label="Status"><option value="">Status</option><option value="Published">Published</option><option value="Draft">Draft</option></select><input data-post-search placeholder="Filter by Keyword" aria-label="Filter by Keyword"></div>
                <div class="member-post-list">
                    <?php foreach ($rows as $row): ?>
                        <article class="member-post-row" data-post-id="<?= (int)$row['post_id'] ?>" data-status="<?= !empty($row['post_status']) ? 'Published' : 'Draft' ?>">
                            <div class="member-post-thumb"><strong><?= !empty($row['post_status']) ? 'Published' : 'Draft' ?></strong><?php if (!empty($row['post_image'])): ?><img src="<?= e($baseUrl . '/public/' . ltrim((string)$row['post_image'], '/')) ?>" alt=""><?php endif; ?></div>
                            <div class="member-post-summary"><strong><?= e($row['post_title']) ?></strong><p><?= e(mb_substr(trim(strip_tags($row['post_content'])),0,240)) ?></p><?php if ($row['post_location'] !== ''): ?><small><b>Location:</b> <?= e($row['post_location']) ?></small><?php endif; ?></div>
                            <div class="member-post-details"><details><summary>Actions</summary><div class="member-post-actions"><a href="<?= e($baseUrl . memberPostTypeUrl($pt,'view',['post'=>$row['post_id']])) ?>">View Post</a><?php if ($pt['post'] && !$isAdminPreview): ?><a href="<?= e($baseUrl . memberPostTypeUrl($pt,'add',['edit'=>$row['post_id']])) ?>">Edit Post</a><a href="<?= e($baseUrl . memberPostTypeUrl($pt,'add',['clone'=>$row['post_id']])) ?>">Clone Post</a><form method="post" action="<?= e($baseUrl.$viewUrl) ?>" onsubmit="return confirm('Delete this post?')"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><button name="delete_post" value="<?= (int)$row['post_id'] ?>">Delete</button></form><?php endif; ?></div></details><?php if ($created=memberPostDisplayDate($row['post_date'])): ?><small><b>Created:</b> <?= e($created) ?></small><?php endif; ?><?php foreach (['post_start_date'=>'Starts','post_expire_date'=>'Ends'] as $key=>$label): if ($date=memberPostDisplayDate($row[$key])): ?><small><b><?= e($label) ?>:</b> <?= e($date) ?></small><?php endif; endforeach; ?></div>
                        </article>
                    <?php endforeach; ?>
                </div><div class="member-post-pagination"><span data-post-page-label></span><div><button type="button" data-post-prev>Previous</button><span data-post-page></span><button type="button" data-post-next>Next</button></div></div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <a class="member-post-back" href="<?= e($baseUrl . $viewUrl) ?>">← Go Back</a>
        <div class="member-post-tab"><?= $editId ? 'Edit' : ($cloneId ? 'Clone' : 'New') ?> <?= e($pt['data_name']) ?></div>
        <div class="member-post-editor-card">
            <h2>Enter Details Below</h2>
            <?php if ($pt['charge'] && !$editId): ?><div class="member-post-payment-note">Your free post allowance has been used. Additional publishing charge: <strong>₹<?= e(number_format($pt['price'] / 100, 2)) ?></strong>.</div><?php else: ?><div class="member-post-allowance"><?= $pt['limit'] > 0 ? e((string)$pt['free_remaining']) . ' free posts remaining' : 'Included with your membership' ?></div><?php endif; ?>
            <?php
            echo $postFormHtml;
            if ($source) {
                $prefill=[];
                foreach ($source as $key=>$value) if (is_scalar($value)) $prefill[$key]=$value;
                $q=$pdo->prepare("SELECT `key`,value FROM users_meta WHERE `database`='data_posts' AND database_id=?"); $q->execute([$source['post_id']]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) $prefill[$m['key']]=$m['value'];
                foreach ($placedPostForms as $f) foreach (memberArticleFieldMap($pdo,$f['name']) as $kind=>$name) {
                    $columns=['title'=>'post_title','content'=>'post_content','category'=>'post_category','tags'=>'post_tags','publish'=>'post_status'];
                    if (isset($columns[$kind])) $prefill[$name]=$source[$columns[$kind]];
                }
                echo '<script>window.memberPostPrefill='.json_encode($prefill,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE).';window.memberPostExistingImage='.json_encode($source['post_image'] ? $baseUrl.'/public/'.ltrim($source['post_image'],'/') : '',JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';</script>';
            }
            ?>
            <?php if (isset($checkout) && is_array($checkout)): ?>
                <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
                <form method="post" id="member-post-payment-confirm"><input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="razorpay_order_id"><input type="hidden" name="razorpay_payment_id"><input type="hidden" name="razorpay_signature"></form>
                <script>
                (function(){
                    const options={key:<?= json_encode($checkout['key']) ?>,amount:<?= (int)$checkout['amount'] ?>,currency:'INR',name:<?= json_encode($config['site_name'] ?? 'Directory', JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>,description:'Additional post publishing',order_id:<?= json_encode($checkout['id']) ?>,handler:function(response){const form=document.getElementById('member-post-payment-confirm');form.elements.razorpay_order_id.value=response.razorpay_order_id;form.elements.razorpay_payment_id.value=response.razorpay_payment_id;form.elements.razorpay_signature.value=response.razorpay_signature;form.submit();},modal:{ondismiss:function(){}}};
                    new Razorpay(options).open();
                })();
                </script>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
<?php if ($add): ?>
<link rel="stylesheet" href="https://cdn.ckeditor.com/ckeditor5/48.5.1/ckeditor5.css">
<script>window.memberPostEditorLicense=<?= json_encode((string)(getenv('CKEDITOR_LICENSE_KEY') ?: require __DIR__.'/../../includes/ckeditor_license.php'), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;</script>
<?php endif; ?>
<script src="<?= e($baseUrl) ?>/public/assets/js/member-posts.js?v=<?= filemtime(__DIR__.'/../assets/js/member-posts.js') ?>"></script>
<?php memberAccountFooter($config); ?>
