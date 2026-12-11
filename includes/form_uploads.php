<?php
// Shared upload handling for configured form controls. Files are never executable.
function configuredFormUpload(string $group, string $name): ?string
{
    $files = $_FILES[$group] ?? [];
    $error = $files['error'][$name] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) return null;
    if ($error !== UPLOAD_ERR_OK) throw new RuntimeException('Upload failed for ' . $name . '.');
    $tmp = $files['tmp_name'][$name] ?? '';
    $original = $files['name'][$name] ?? '';
    if (!is_string($tmp) || !is_string($original) || !is_uploaded_file($tmp) || filesize($tmp) > 5 * 1024 * 1024 || filesize($tmp) === 0) throw new RuntimeException('Invalid file or file exceeds 5 MB.');
    $types = ['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if (!isset($types[$ext]) || $types[$ext] !== $mime) throw new RuntimeException('Unsupported file type. Choose PDF, JPG, PNG, GIF or WEBP.');
    if ($ext !== 'pdf' && !getimagesize($tmp)) throw new RuntimeException('Invalid image.');
    $dir = dirname(__DIR__) . '/public/uploads/forms';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('Upload directory unavailable.');
    $filename = bin2hex(random_bytes(24)) . '.' . $ext;
    $path = $dir . '/' . $filename;
    if (!move_uploaded_file($tmp, $path)) throw new RuntimeException('Could not save uploaded file.');
    $GLOBALS['pendingConfiguredUploads'][] = $path;
    static $registered = false;
    if (!$registered) { register_shutdown_function(static function () { foreach ($GLOBALS['pendingConfiguredUploads'] ?? [] as $file) if (is_file($file)) unlink($file); }); $registered = true; }
    return 'uploads/forms/' . $filename;
}
function commitConfiguredFormUploads(): void { $GLOBALS['pendingConfiguredUploads'] = []; }
