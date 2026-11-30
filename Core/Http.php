<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

/**
 * Raw request access and the single JSON response path of the module.
 */
final class Http
{
    /** Largest accepted request body (a stock batch of 200 items is far below this). */
    const MAX_BODY_BYTES = 2097152;

    public static function method(): string
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';

        return strtoupper($method);
    }

    /**
     * Returns a request header as string or null when it is absent.
     */
    public static function header(string $name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
            return $_SERVER[$key];
        }

        return null;
    }

    /**
     * Returns a query parameter exactly as sent, or null when it is absent.
     *
     * @return mixed
     */
    public static function query(string $name)
    {
        return array_key_exists($name, $_GET) ? $_GET[$name] : null;
    }

    /**
     * Decodes the request body as a JSON object.
     *
     * @throws ApiException
     */
    public static function jsonBody(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if (!is_string($raw) || trim($raw) === '') {
            throw ApiException::unprocessable('invalid_json');
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw ApiException::unprocessable('body_too_large');
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE || self::isList($data)) {
            throw ApiException::unprocessable('invalid_json');
        }

        return $data;
    }

    /**
     * Sends the JSON response and ends the request. Never returns.
     */
    public static function send(int $status, array $payload, array $headers = [])
    {
        $body = self::encode($payload);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (!headers_sent()) {
            header_remove('Set-Cookie');
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex');
            foreach ($headers as $headerName => $headerValue) {
                header($headerName . ': ' . $headerValue);
            }
        }

        echo $body;

        // Not Utils::showMessageAndExit(): it serialises a session basket and (6.5) sends
        // registered headers after the body. An API answer needs neither.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        exit;
    }

    private static function encode(array $payload): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $json = json_encode($payload, $flags);
        if ($json === false && json_last_error() === JSON_ERROR_UTF8) {
            $json = json_encode(self::repairUtf8($payload), $flags);
        }
        if ($json === false) {
            return '{"error":"encoding_failed"}';
        }

        return $json;
    }

    /**
     * Replaces invalid UTF-8 byte sequences so one broken text cannot break a whole page.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private static function repairUtf8($value)
    {
        if (is_string($value)) {
            return mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::repairUtf8($item);
            }
        }

        return $value;
    }

    private static function isList(array $data): bool
    {
        return $data !== [] && array_keys($data) === range(0, count($data) - 1);
    }
}
