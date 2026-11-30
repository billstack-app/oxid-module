<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

/**
 * OXTRACKCODE holds one code in OXID. Further parcels are appended comma-separated.
 */
final class TrackingCodes
{
    /** oxorder.OXTRACKCODE is VARCHAR(128) in OXID 6.1 to 6.5. */
    const COLUMN_LENGTH = 128;

    /**
     * @return string[]
     */
    public static function split(string $stored): array
    {
        $codes = [];
        foreach (explode(',', $stored) as $code) {
            $code = trim($code);
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public static function join(array $codes): string
    {
        return implode(',', $codes);
    }

    public static function fits(string $joined): bool
    {
        return mb_strlen($joined, 'UTF-8') <= self::COLUMN_LENGTH;
    }
}
