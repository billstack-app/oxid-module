<?php

/**
 * CI only: loads https://media.billstack.app/ready.txt with the module's own download class, without
 * a shop, and compares the outcome.
 *
 * Usage: php media-check.php loaded|untrusted
 *
 * Runs behind the test proxy (media-server.py). "untrusted" expects cURL error 60: without the
 * proxy's CA in openssl.cafile the module has to refuse the certificate.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

error_reporting(E_ALL);

spl_autoload_register(function ($class) {
    require dirname(__DIR__, 2) . '/' . str_replace('\\', '/', substr($class, strlen('Billstack\\OxidModule\\'))) . '.php';
});

$expected = isset($argv[1]) ? $argv[1] : '';
$file = tempnam(sys_get_temp_dir(), 'billstack');
try {
    (new Billstack\OxidModule\Service\PictureDownload())->toFile('https://media.billstack.app/ready.txt', $file);
    $outcome = trim((string) file_get_contents($file)) === 'billstack ci media host' ? 'loaded' : 'loaded from another host';
} catch (Billstack\OxidModule\Core\ApiException $exception) {
    $details = $exception->getDetails();
    $outcome = isset($details['curl_errno']) && $details['curl_errno'] === 60 ? 'untrusted' : json_encode($exception->toPayload());
}
unlink($file);

echo 'media.billstack.app: ' . $outcome . ($outcome === $expected ? '' : ', expected ' . $expected) . "\n";
exit($outcome === $expected ? 0 : 1);
