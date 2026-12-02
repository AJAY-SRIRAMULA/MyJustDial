<?php
function sendApplicationEmail(string $recipient, string $subject, string $body, bool $html = false): bool
{
    if (getenv('MYJUSTDIAL_MAIL_DRY_RUN') === '1') { error_log('Email dry run: delivery skipped.'); return true; }
    try {
        $localPath = __DIR__ . '/../config/config.local.php';
        $local = is_file($localPath) ? require $localPath : [];
        $settings = $local['mail'] ?? [];
        $sender = (string)($settings['username'] ?? 'sriramulaajay162@gmail.com');
        $password = preg_replace('/\s+/', '', (string)($settings['app_password'] ?? getenv('MYJUSTDIAL_SMTP_PASSWORD') ?: ''));
        if (!function_exists('curl_init') || !defined('CURLOPT_MAIL_FROM') || !$password || !filter_var($sender, FILTER_VALIDATE_EMAIL) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            error_log('Password retrieval SMTP: missing configuration or PHP cURL SMTP support.');
            return false;
        }
        if (preg_match('/[\r\n]/', $subject)) return false;
        $message = 'Date: ' . date(DATE_RFC2822) . "\r\nFrom: MyJustDial <" . $sender . ">\r\nTo: <" . $recipient . ">\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMIME-Version: 1.0\r\nContent-Type: " . ($html ? 'text/html' : 'text/plain') . "; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $message);
        rewind($stream);
        $curl = curl_init('smtp://smtp.gmail.com:587');
        try {
            curl_setopt_array($curl, [
                CURLOPT_USERNAME => $sender,
                CURLOPT_PASSWORD => $password,
                CURLOPT_USE_SSL => CURLUSESSL_ALL,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CAINFO => __DIR__ . '/../certificates/cacert.pem',
                CURLOPT_MAIL_FROM => '<' . $sender . '>',
                CURLOPT_MAIL_RCPT => ['<' . $recipient . '>'],
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $stream,
                CURLOPT_INFILESIZE => strlen($message),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_RETURNTRANSFER => true,
            ]);
            $result = curl_exec($curl);
            if ($result === false) {
                error_log(
    'Password retrieval SMTP: ' . curl_error($curl)
);
                return false;
            }
            return true;
        } finally {
            curl_close($curl);
            fclose($stream);
        }
    } catch (Throwable $e) {
        error_log('Password retrieval SMTP: configuration or transport failure.');
        return false;
    }
}

function sendPasswordResetEmail(string $recipient, string $url): bool {
    $body = "Hello,\r\n\r\nWe received a request to reset your MyJustDial password.\r\nOpen the following link within 30 minutes:\r\n" . $url . "\r\n\r\nIf you did not request this, ignore this message.\r\n\r\nMyJustDial Team";
    return sendApplicationEmail($recipient,'Reset your MyJustDial password',$body);
}
