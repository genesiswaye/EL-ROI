<?php
/**
 * Safe file-upload helper.
 *
 * Files are stored under uploads/<subdir>/ with a random name and an
 * allow-listed extension, so an uploaded script can never be executed or
 * overwrite another file.
 */

/** Documents accepted for cover letters. */
const SL_UPLOAD_DOCS = ['pdf', 'doc', 'docx', 'odt', 'rtf', 'txt'];

/** Images. SVG is excluded because it can carry JavaScript. */
const SL_UPLOAD_IMAGES = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

/** Everything a freelancer may reasonably deliver (code should be zipped). */
const SL_UPLOAD_WORK = [
    'pdf', 'doc', 'docx', 'odt', 'rtf', 'txt', 'md', 'csv', 'tex', 'bib',
    'xls', 'xlsx', 'ods', 'ppt', 'pptx', 'odp',
    'png', 'jpg', 'jpeg', 'gif', 'webp',
    'zip', 'rar', '7z', 'tar', 'gz',
    'mp3', 'wav', 'mp4', 'mov', 'webm',
    'psd', 'ai', 'fig', 'sketch', 'xd', 'dwg', 'dxf', 'pdsprj', 'fzz', 'ipynb',
];

/**
 * Validate and store one entry of $_FILES.
 *
 * @return array{stored:string, original:string, size:int, mime:string}
 * @throws RuntimeException with a user-friendly message
 */
function sl_store_upload(array $file, string $subdir, array $allowedExt, int $maxBytes, string $prefix = ''): array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE   => 'The file is larger than the server allows.',
            UPLOAD_ERR_FORM_SIZE  => 'The file is too large.',
            UPLOAD_ERR_PARTIAL    => 'The file was only partially uploaded. Please try again.',
            UPLOAD_ERR_NO_FILE    => 'Please choose a file to upload.',
        ];
        throw new RuntimeException($messages[$error] ?? 'The file could not be uploaded.');
    }

    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Invalid upload.');
    }

    $size = (int) $file['size'];
    if ($size <= 0) {
        throw new RuntimeException('The uploaded file is empty.');
    }
    if ($size > $maxBytes) {
        throw new RuntimeException('The file must be smaller than ' . round($maxBytes / 1048576) . ' MB.');
    }

    $original = basename((string) $file['name']);
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, $allowedExt, true)) {
        throw new RuntimeException('This file type is not allowed. Allowed: ' . implode(', ', $allowedExt) . '.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string) finfo_file($finfo, $file['tmp_name']) : 'application/octet-stream';
    if ($finfo) {
        finfo_close($finfo);
    }
    // Reject files whose real content is a script/HTML regardless of extension
    if (preg_match('#^(text/html|text/x-php|application/x-php|application/x-httpd-php|application/x-sh|text/x-shellscript|image/svg)#', $mime)) {
        throw new RuntimeException('This file type is not allowed.');
    }

    $dir = dirname(__DIR__) . '/uploads/' . trim($subdir, '/');
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Upload folder is not writable.');
    }

    $stored = $prefix . bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) {
        throw new RuntimeException('Failed to save the uploaded file.');
    }

    return ['stored' => $stored, 'original' => $original, 'size' => $size, 'mime' => $mime];
}
