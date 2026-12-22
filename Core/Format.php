<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

/**
 * Turns OXID column values into the contract's JSON representation.
 *
 * Money is always a string with exactly two decimals, quantities are strings without
 * trailing zeros, times are ISO-8601 in UTC, and OXID's empty dates become null.
 */
final class Format
{
    /**
     * @param mixed $value
     */
    public static function money($value): string
    {
        return self::fixed($value, 2);
    }

    /**
     * Rates (VAT percent) with exactly two decimals, or null when the column is NULL.
     *
     * @param mixed $value
     *
     * @return string|null
     */
    public static function rate($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::fixed($value, 2);
    }

    /**
     * Quantities and other measures (OXAMOUNT, OXSTOCK, OXWEIGHT are doubles).
     *
     * @param mixed $value
     */
    public static function quantity($value): string
    {
        return self::trimmed($value, 4);
    }

    /**
     * Decimal without fixed precision, for currency rates.
     *
     * @param mixed $value
     */
    public static function decimal($value, int $maxDecimals): string
    {
        return self::trimmed($value, $maxDecimals);
    }

    /**
     * Converts a DATETIME column, written by OXID in the shop's PHP time zone, to UTC.
     *
     * @param mixed $value
     *
     * @return string|null
     */
    public static function dateTimeUtc($value)
    {
        if (self::isEmptyDate($value)) {
            return null;
        }
        $parsed = \DateTime::createFromFormat('Y-m-d H:i:s', (string) $value, new \DateTimeZone(date_default_timezone_get()));
        if ($parsed === false) {
            return null;
        }
        $parsed->setTimezone(new \DateTimeZone('UTC'));

        return $parsed->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * A DATE column (no time part) stays a calendar date.
     *
     * @param mixed $value
     *
     * @return string|null
     */
    public static function date($value)
    {
        if (self::isEmptyDate($value)) {
            return null;
        }
        $parsed = \DateTime::createFromFormat('!Y-m-d', substr((string) $value, 0, 10));

        return $parsed === false ? null : $parsed->format('Y-m-d');
    }

    /**
     * Unix seconds (from UNIX_TIMESTAMP() on a TIMESTAMP column) to ISO-8601 UTC.
     *
     * @param mixed $epoch
     *
     * @return string|null
     */
    public static function epochUtc($epoch)
    {
        if ($epoch === null || $epoch === '' || !is_numeric($epoch)) {
            return null;
        }

        return gmdate('Y-m-d\TH:i:s\Z', (int) $epoch);
    }

    /**
     * @param mixed $value
     */
    public static function isEmptyDate($value): bool
    {
        if ($value === null) {
            return true;
        }
        $value = trim((string) $value);

        return $value === '' || $value === '-' || strpos($value, '0000-00-00') === 0;
    }

    /**
     * @param mixed $value
     */
    public static function text($value): string
    {
        return $value === null ? '' : (string) $value;
    }

    /**
     * @param mixed $value
     *
     * @return string|null
     */
    public static function nullableText($value)
    {
        if ($value === null) {
            return null;
        }
        $value = (string) $value;

        return $value === '' ? null : $value;
    }

    /**
     * Text OXID stores HTML-encoded (SEO texts, personalisation), decoded exactly once: the
     * inverse of htmlspecialchars() and of Request::checkParamSpecialChars().
     *
     * @param mixed $value
     */
    public static function decoded($value): string
    {
        return html_entity_decode(self::text($value), ENT_QUOTES | ENT_HTML401, 'UTF-8');
    }

    /**
     * @param mixed $value
     */
    public static function flag($value): bool
    {
        return (int) $value === 1;
    }

    /**
     * @param mixed $value
     */
    private static function fixed($value, int $decimals): string
    {
        $rounded = round((float) $value, $decimals);
        if ($rounded == 0.0) {
            // Avoid "-0.00".
            $rounded = 0.0;
        }

        return number_format($rounded, $decimals, '.', '');
    }

    /**
     * @param mixed $value
     */
    private static function trimmed($value, int $maxDecimals): string
    {
        $text = self::fixed($value, $maxDecimals);
        if (strpos($text, '.') !== false) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
