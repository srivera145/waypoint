<?php

/*
 * Router for PHP's built-in server, for the Android shell's dev setup (README: Dev setup):
 *
 *   php -S 127.0.0.1:8765 -t public_html mobile/android-shell/dev/router.php
 *
 * The same rules as public_html/.htaccess under Apache: a real file is served as it is (with the
 * JavaScript type browsers need for .mjs), a dotfile is refused, and everything else goes to the
 * front controller. The Waypoint app itself is unchanged: it reads .env as usual.
 */

$public = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'public_html';
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

if (preg_match('#(^|/)\.#', $path) === 1) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}

$file = realpath($public . $path);

if ($file !== false && is_file($file) && str_starts_with($file, realpath($public) . DIRECTORY_SEPARATOR) && !str_ends_with($file, '.php')) {
    $types = ['mjs' => 'text/javascript', 'pbf' => 'application/x-protobuf'];
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

    if (!isset($types[$extension])) {
        // The built-in server knows every other type the site serves.
        return false;
    }

    header('Content-Type: ' . $types[$extension]);
    header('Content-Length: ' . filesize($file));
    readfile($file);
    return true;
}

chdir($public);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $public . DIRECTORY_SEPARATOR . 'index.php';

require $public . DIRECTORY_SEPARATOR . 'index.php';
