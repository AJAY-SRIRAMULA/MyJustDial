<?php
require_once __DIR__.'/email_templates.php';
function emailEventSend(PDO $pdo,string $template,int $id,array $extra=[]): bool {
    try {
        if ($id===0 && !filter_var($extra['email']??'',FILTER_VALIDATE_EMAIL)) return false;
        return emailTemplateSend($pdo,$template,$id,$extra);
    } catch(Throwable $e) { error_log('Email event unavailable: '.$template); return false; }
}
function emailFailedPayment(PDO $pdo,string $order,string $payment,array $pending,int $id=0): bool {
    if (!preg_match('/^pay_[A-Za-z0-9]+$/D',$payment)) return false;
    $record=razorpayTestRequest('payments/'.rawurlencode($payment));
    if (($record['order_id']??'')!==$order || ($record['status']??'')!=='failed') return false;
    // One notification per verified failed payment in the originating checkout session.
    if (!empty($_SESSION['email_failed_payments'][$payment])) return true;
    $_SESSION['email_failed_payments'][$payment]=true;
    return emailEventSend($pdo,'payment-failure',$id,$id?[]:['email'=>$pending['email']]);
}
