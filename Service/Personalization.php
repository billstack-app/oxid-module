<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Format;

/**
 * oxorderarticles.OXPERSPARAM: what the buyer typed on the article page, as a PHP serialised
 * array (OXID's own templates use the key "details").
 *
 * The request layer escapes keys and values before the basket stores them
 * (Request::checkParamSpecialChars), so both are decoded here.
 */
final class Personalization
{
    /**
     * An unreadable value gives an empty list, never an error. Nested values, objects and
     * empty texts are left out.
     *
     * @param mixed $stored
     *
     * @return array[] list of ['key' => string, 'value' => string] in the stored order
     */
    public static function entries($stored): array
    {
        $stored = Format::text($stored);
        // A cut off or foreign value makes unserialize() raise a notice and return false.
        $params = $stored === '' ? false : @unserialize($stored, ['allowed_classes' => false]);
        if (!is_array($params)) {
            return [];
        }

        $entries = [];
        foreach ($params as $key => $value) {
            if (!is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $entries[] = ['key' => Format::decoded($key), 'value' => Format::decoded($value)];
        }

        return $entries;
    }
}
