<?php

/**
 * Router for PHP's built-in web server in the desktop app. Uploaded pictures
 * and design files live in the user's data folder, so that installing or
 * updating the program never touches them.
 */
$dataFolder = getenv('OSPOS_PUBLIC_DATA') ?: '';
$wanted     = urldecode((string) parse_url('http://localhost' . $_SERVER['REQUEST_URI'], PHP_URL_PATH));

if ($dataFolder !== '' && str_starts_with($wanted, '/uploads/')) {
    $types  = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf'];
    $folder = realpath($dataFolder . '/uploads');
    $file   = str_contains($wanted, "\0") ? false : realpath($dataFolder . $wanted);
    $type   = $types[strtolower(pathinfo((string) $file, PATHINFO_EXTENSION))] ?? null;
    if ($folder === false || $file === false || $type === null || ! is_file($file) || ! str_starts_with($file, $folder . DIRECTORY_SEPARATOR)) {
        http_response_code(404);

        return true;
    }
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($file));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    readfile($file);

    return true;
}
unset($dataFolder, $wanted);

return require __DIR__ . '/../vendor/codeigniter4/framework/system/rewrite.php';
