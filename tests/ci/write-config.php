<?php

/**
 * CI only: fills the placeholders of source/config.inc.php the same way the OXID web setup
 * does (Setup\Utilities::updateConfigFile replaces "<name>" tokens).
 *
 * Usage: php write-config.php <shop-source-dir>
 * Reads DB_HOST, DB_NAME, DB_USER, DB_PASS, SHOP_URL from the environment.
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

if ($argc < 2) {
    fwrite(STDERR, "usage: php write-config.php <shop-source-dir>\n");
    exit(2);
}

$sourceDir = rtrim($argv[1], '/');
$configFile = $sourceDir . '/config.inc.php';
$distFile = $sourceDir . '/config.inc.php.dist';

if (!is_file($configFile)) {
    if (!is_file($distFile) || !copy($distFile, $configFile)) {
        fwrite(STDERR, "config.inc.php and config.inc.php.dist missing in $sourceDir\n");
        exit(1);
    }
}

$values = [
    'dbHost' => getenv('DB_HOST'),
    'dbName' => getenv('DB_NAME'),
    'dbUser' => getenv('DB_USER'),
    'dbPwd' => getenv('DB_PASS'),
    'sShopURL' => rtrim((string) getenv('SHOP_URL'), '/'),
    'sShopDir' => $sourceDir,
    'sCompileDir' => $sourceDir . '/tmp',
];

$content = file_get_contents($configFile);
foreach ($values as $name => $value) {
    if ($value === false || $value === '') {
        fwrite(STDERR, "missing value for $name\n");
        exit(1);
    }
    $content = str_replace('<' . $name . '>', str_replace("'", "\\'", (string) $value), $content);
}

if (preg_match('/<(dbHost|dbName|dbUser|dbPwd|sShopURL|sShopDir|sCompileDir)>/', $content)) {
    fwrite(STDERR, "placeholders left in config.inc.php\n");
    exit(1);
}

file_put_contents($configFile, $content);
if (!is_dir($values['sCompileDir'])) {
    mkdir($values['sCompileDir'], 0777, true);
}

echo "config.inc.php written\n";
