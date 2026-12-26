<?php

/**
 * CI only: router for PHP's built-in web server. It stands in for two rewrite rules of the shop's
 * .htaccess: SEO URLs ("(\.html|\/)$ oxseo.php") go to oxseo.php, resized pictures that do not
 * exist yet ("\/out\/pictures\/generated\/") to getimg.php. Everything else is served as before.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

$bsPath = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($bsPath === '/' || file_exists($_SERVER['DOCUMENT_ROOT'] . $bsPath)) {
    return false;
}
if (preg_match('#^/out/pictures/generated/.*\.(jpe?g|gif|png|svg)$#i', $bsPath)) {
    $bsScript = '/getimg.php';
} elseif (preg_match('#(\.html|/)$#', $bsPath)) {
    $bsScript = '/oxseo.php';
} else {
    return false;
}

$_SERVER['SCRIPT_NAME'] = $bsScript;
$_SERVER['PHP_SELF'] = $bsScript;
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . $bsScript;
chdir($_SERVER['DOCUMENT_ROOT']);
require $_SERVER['DOCUMENT_ROOT'] . $bsScript;
