<?php

/**
 * CI only, OXID 6.1: activates the module with the same calls as the admin
 * (Admin\ModuleList::render scans source/modules, Admin\ModuleMain::activateModule runs the
 * ModuleInstaller). OXID 6.1 has no oe-console.
 *
 * Usage: php activate-6.1.php <shop-dir>
 *
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

if ($argc < 2) {
    fwrite(STDERR, "usage: php activate-6.1.php <shop-dir>\n");
    exit(2);
}

require rtrim($argv[1], '/') . '/source/bootstrap.php';

$moduleId = 'billstack_connector';
$config = \OxidEsales\Eshop\Core\Registry::getConfig();

$moduleList = oxNew(\OxidEsales\Eshop\Core\Module\ModuleList::class);
$moduleList->getModulesFromDir($config->getModulesDir());

$module = oxNew(\OxidEsales\Eshop\Core\Module\Module::class);
if (!$module->load($moduleId)) {
    fwrite(STDERR, "module $moduleId not found below " . $config->getModulesDir() . "\n");
    exit(1);
}

$cache = oxNew(\OxidEsales\Eshop\Core\Module\ModuleCache::class, $module);
$installer = oxNew(\OxidEsales\Eshop\Core\Module\ModuleInstaller::class, $cache);
if (!$installer->activate($module)) {
    fwrite(STDERR, "activation of $moduleId failed\n");
    exit(1);
}

$check = oxNew(\OxidEsales\Eshop\Core\Module\Module::class);
$check->load($moduleId);
echo 'module ' . $moduleId . ' active: ' . ($check->isActive() ? 'yes' : 'no') . "\n";
exit($check->isActive() ? 0 : 1);
