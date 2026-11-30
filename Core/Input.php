<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

/**
 * Validation of request values. Every failure is a 422 with a machine-readable code.
 */
final class Input
{
    /**
     * @param mixed $raw
     *
     * @throws ApiException
     */
    public static function limit($raw, int $default, int $max): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!is_string($raw) || !preg_match('/^[0-9]{1,4}$/', $raw)) {
            throw ApiException::unprocessable('invalid_limit', ['max' => $max]);
        }
        $limit = (int) $raw;
        if ($limit < 1 || $limit > $max) {
            throw ApiException::unprocessable('invalid_limit', ['max' => $max]);
        }

        return $limit;
    }

    /**
     * Unix seconds from the "since" parameter, or null when absent.
     *
     * @param mixed $raw
     *
     * @return int|null
     *
     * @throws ApiException
     */
    public static function since($raw)
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) || !preg_match('/^[0-9]{1,10}$/', $raw)) {
            throw ApiException::unprocessable('invalid_since');
        }

        return (int) $raw;
    }

    /**
     * An OXID primary key (CHAR(32)).
     *
     * @param mixed $raw
     *
     * @throws ApiException
     */
    public static function oxid($raw, string $errorCode): string
    {
        if (!is_string($raw)) {
            throw ApiException::unprocessable($errorCode);
        }
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 32 || preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            throw ApiException::unprocessable($errorCode);
        }

        return $raw;
    }

    /**
     * Checks an OXID primary key without throwing (for per-item batch results).
     *
     * @param mixed $raw
     *
     * @return string|null
     */
    public static function oxidOrNull($raw)
    {
        try {
            return self::oxid($raw, 'invalid_id');
        } catch (ApiException $exception) {
            return null;
        }
    }

    /**
     * Rejects keys the action does not know, so a typo cannot silently do nothing.
     *
     * @throws ApiException
     */
    public static function onlyKeys(array $data, array $allowed)
    {
        $unknown = array_values(array_diff(array_keys($data), $allowed));
        if ($unknown !== []) {
            throw ApiException::unprocessable('unknown_field', ['fields' => $unknown]);
        }
    }

    /**
     * Money given as "12.30" or 12.3; at most two decimals, not negative.
     *
     * @param mixed $raw
     *
     * @return string|null normalised "12.30", or null when invalid
     */
    public static function moneyOrNull($raw)
    {
        if (is_int($raw) || is_float($raw)) {
            if (!is_finite((float) $raw)) {
                return null;
            }
            $raw = (string) $raw;
        }
        if (!is_string($raw) || !preg_match('/^[0-9]{1,9}(\.[0-9]{1,2})?$/', $raw)) {
            return null;
        }

        return number_format((float) $raw, 2, '.', '');
    }

    /**
     * Stock given as number or numeric string; not negative, at most four decimals.
     *
     * @param mixed $raw
     *
     * @return float|null
     */
    public static function stockOrNull($raw)
    {
        if (is_int($raw) || is_float($raw)) {
            if (!is_finite((float) $raw)) {
                return null;
            }
            $raw = (string) $raw;
        }
        if (!is_string($raw) || !preg_match('/^[0-9]{1,9}(\.[0-9]{1,4})?$/', $raw)) {
            return null;
        }

        return (float) $raw;
    }
}
