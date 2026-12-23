<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

/**
 * Opaque paging position: the change time in Unix seconds plus the row OXID.
 *
 * The time comes from UNIX_TIMESTAMP() on the TIMESTAMP column, so neither the caller nor
 * the module does any time zone arithmetic while paging. Only orders whose TIMESTAMP the shop
 * has emptied take their time from the DATETIME columns, see OrderReader::changeTime().
 */
final class Cursor
{
    const VERSION = 1;

    /** @var int */
    private $timestamp;

    /** @var string */
    private $id;

    public function __construct(int $timestamp, string $id)
    {
        $this->timestamp = $timestamp;
        $this->id = $id;
    }

    public static function start(): self
    {
        return new self(0, '');
    }

    public function getTimestamp(): int
    {
        return $this->timestamp;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function encode(): string
    {
        $json = json_encode(['v' => self::VERSION, 't' => $this->timestamp, 'i' => $this->id]);

        return rtrim(strtr(base64_encode((string) $json), '+/', '-_'), '=');
    }

    /**
     * @param mixed $value
     *
     * @throws ApiException
     */
    public static function decode($value): self
    {
        if (!is_string($value) || $value === '' || strlen($value) > 256 || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            throw ApiException::unprocessable('invalid_cursor');
        }
        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }
        $json = base64_decode($padded, true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (
            !is_array($data)
            || !isset($data['v'], $data['t'], $data['i'])
            || $data['v'] !== self::VERSION
            || !is_int($data['t'])
            || $data['t'] < 0
            || !is_string($data['i'])
            || strlen($data['i']) > 32
        ) {
            throw ApiException::unprocessable('invalid_cursor');
        }

        return new self($data['t'], $data['i']);
    }
}
