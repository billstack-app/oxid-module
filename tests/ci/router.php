<?php

/**
 * CI only: router for PHP's built-in web server. It stands in for the rewrite rule of the
 * shop's .htaccess that hands SEO URLs ("(\.html|\/)$ oxseo.php") to oxseo.php; everything else
 * is served as before.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

$bsPath = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($bsPath === '/' || !preg_match('#(\.html|/)$#', $bsPath) || file_exists($_SERVER['DOCUMENT_ROOT'] . $bsPath)) {
    return false;
}

$_SERVER['SCRIPT_NAME'] = '/oxseo.php';
$_SERVER['PHP_SELF'] = '/oxseo.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/oxseo.php';
chdir($_SERVER['DOCUMENT_ROOT']);
require $_SERVER['DOCUMENT_ROOT'] . '/oxseo.php';
