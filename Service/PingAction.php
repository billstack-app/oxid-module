<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;
use Billstack\OxidModule\Core\Settings;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\ShopVersion;

/**
 * GET ping: versions and the settings the caller needs to interpret amounts.
 */
class PingAction implements Action
{
    public function handle(): array
    {
        $config = Registry::getConfig();
        $currencies = $config->getCurrencyArray();
        $defaultCurrency = null;
        if (is_array($currencies) && isset($currencies[0]) && isset($currencies[0]->name)) {
            $defaultCurrency = (string) $currencies[0]->name;
        }

        return [
            'contract' => Settings::CONTRACT_VERSION,
            'module_version' => Settings::MODULE_VERSION,
            'shop_version' => ShopVersion::getVersion(),
            'edition' => (string) $config->getEdition(),
            'php_version' => PHP_VERSION,
            'shop_id' => Db::shopId(),
            'language' => Db::baseLanguage(),
            'enter_net_price' => (bool) $config->getConfigParam('blEnterNetPrice'),
            'show_net_price' => (bool) $config->getConfigParam('blShowNetPrice'),
            'default_currency' => $defaultCurrency,
            'default_vat_rate' => Format::rate($config->getConfigParam('dDefaultVAT')),
            'timezone' => date_default_timezone_get(),
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }
}
