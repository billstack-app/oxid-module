<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

use OxidEsales\Eshop\Core\Registry;

/**
 * Module identity and the stored API key.
 *
 * OXID 6.1 keeps module settings only in oxconfig. OXID 6.2 to 6.5 keep them in the project
 * configuration (var/configuration/shops/<id>.yaml) and mirror them into oxconfig on
 * activation; the admin form reads the YAML. Writing therefore has to use the 6.2+ setting
 * bridge when it exists, otherwise a generated key would be invisible in the admin and lost
 * on the next activation.
 */
final class Settings
{
    const MODULE_ID = 'billstack_connector';
    const MODULE_VERSION = '1.0.0';
    const CONTRACT_VERSION = 1;
    const API_KEY_SETTING = 'billstackApiKey';
    const MIN_KEY_LENGTH = 32;

    const SETTING_BRIDGE = 'OxidEsales\\EshopCommunity\\Internal\\Framework\\Module\\Configuration\\Bridge\\ModuleSettingBridgeInterface';
    const CONTAINER_FACTORY = 'OxidEsales\\EshopCommunity\\Internal\\Container\\ContainerFactory';

    /**
     * The key as the request sees it (oxconfig, same table in 6.1 to 6.5).
     */
    public static function readApiKey(): string
    {
        $value = Registry::getConfig()->getShopConfVar(self::API_KEY_SETTING, null, self::configModule());

        return is_string($value) ? trim($value) : '';
    }

    public static function isUsableKey($key): bool
    {
        return is_string($key) && strlen(trim($key)) >= self::MIN_KEY_LENGTH;
    }

    /**
     * Generates and stores a key when none (or a too short one) is set. Keeps an existing key.
     */
    public static function ensureApiKey()
    {
        $bridge = self::settingBridge();
        if ($bridge !== null) {
            try {
                $current = $bridge->get(self::API_KEY_SETTING, self::MODULE_ID);
                if (self::isUsableKey($current)) {
                    return;
                }
                $bridge->save(self::API_KEY_SETTING, self::generateKey(), self::MODULE_ID);

                return;
            } catch (\Throwable $exception) {
                Registry::getLogger()->warning(
                    'billstack_connector: module setting bridge unavailable, storing the API key in oxconfig only',
                    ['exception' => get_class($exception)]
                );
            }
        }

        $config = Registry::getConfig();
        $current = $config->getShopConfVar(self::API_KEY_SETTING, null, self::configModule());
        if (self::isUsableKey($current)) {
            return;
        }
        $config->saveShopConfVar('str', self::API_KEY_SETTING, self::generateKey(), $config->getShopId(), self::configModule());
    }

    public static function generateKey(): string
    {
        return bin2hex(random_bytes(20));
    }

    public static function configModule(): string
    {
        return 'module:' . self::MODULE_ID;
    }

    /**
     * The OXID 6.2+ setting bridge, or null on OXID 6.1.
     *
     * @return object|null
     */
    private static function settingBridge()
    {
        $factoryClass = self::CONTAINER_FACTORY;
        if (!interface_exists(self::SETTING_BRIDGE) || !class_exists($factoryClass)) {
            return null;
        }

        return $factoryClass::getInstance()->getContainer()->get(self::SETTING_BRIDGE);
    }
}
