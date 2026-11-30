<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

/**
 * Module lifecycle hooks referenced from metadata.php.
 */
class Events
{
    /**
     * Creates the API key on the first activation; an existing key is never replaced.
     */
    public static function onActivate()
    {
        Settings::ensureApiKey();
    }
}
