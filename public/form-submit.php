<?php
require __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/public_shortcodes.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
verifyCsrf();
$reference = $_POST['public_form_shortcode'] ?? '';
if (!is_string($reference) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $reference)) { http_response_code(400); exit; }
$form = getPublicFormByShortcode($pdo, $reference);
if (!$form) { http_response_code(404); exit('Form unavailable.'); }
if (publicFormIsLogin($form, $reference)) {
    $result = processPublicLoginSubmission($pdo, $reference);
    if ($result['ok']) redirect('/public/account/home.php');
} else {
    // Dedicated account/payment/review workflows must not be bypassed by a generic insert.
    $identity = $pdo->prepare("SELECT 1 FROM users_meta WHERE `database`='forms' AND database_id=? AND `key`='member_form_seeded' LIMIT 1");
    $identity->execute([(int)$form['form_id']]);
    if ($identity->fetchColumn() || preg_match('/^(signup_|member_contact_details|member_profile_photo|member_listing_details|member_about)/i', (string)$form['form_name'])) {
        $result = ['ok'=>false, 'message'=>'Use the dedicated account or registration page for this form.'];
    } else {
        $target = null;
        if (($form['form_table'] ?? '') === 'users_reviews') {
            $target = filter_var($_POST['review_target_member'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$target) $result = ['ok'=>false,'message'=>'Select a member to review.'];
            else $result = processPublicFormSubmission($pdo, $reference, $target);
        } elseif (isset($_POST['lead_signature']) || (publicFormTargetsLeads($form) && isset($_POST['review_target_member']))) {
            $target = filter_var($_POST['review_target_member'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $signature = $_POST['lead_signature'] ?? null;
            if (!$target || !publicFormTargetsLeads($form) || !is_string($signature)
                || !hash_equals(profileLeadSignature($form, $target), $signature)) {
                $result = ['ok'=>false,'message'=>'Refresh the listing and send your message again.'];
            } else {
                $result = processPublicFormSubmission($pdo, $reference, $target);
            }
        } else {
            $result = processPublicFormSubmission($pdo, $reference);
        }
    }
}
if ($result['ok'] && ($result['mode'] ?? '') === 'redirect') {
    $destination = publicFormRedirectUrl((string)(publicFormSettings($pdo,$form)['redirect_url'] ?? ''));
    if ($destination !== '') { header('Location: '.$destination, true, 303); exit; }
}
$_SESSION['shortcode_form_notice'][$reference] = $result;
$path = $_POST['return_path'] ?? '';
$prefix = rtrim((string)parse_url($config['base_url'], PHP_URL_PATH), '/').'/public/';
if (!is_string($path) || !str_starts_with($path, $prefix) || preg_match('/[\x00-\x20\x7f\\\\]/', $path) || str_contains(rawurldecode($path), '..')) redirect('/public/index.php');
header('Location: '.$path, true, 303);
exit;
