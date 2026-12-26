<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;

/**
 * The only outgoing request of the module: one picture from Billstack's media host.
 *
 * The host is fixed here on purpose. Whoever holds the key must not be able to make the shop
 * call any other address, so redirects are not followed either.
 */
class PictureDownload
{
    const HOST = 'media.billstack.app';
    const MAX_BYTES = 20971520;
    const MAX_URL = 2048;
    const CONNECT_TIMEOUT = 5;
    const TIMEOUT = 20;

    /**
     * The host has to be followed by the path (or by ":443"), which rules out credentials, other
     * ports and hosts that only start with the same name.
     *
     * @param mixed $url
     */
    public static function isAllowed($url): bool
    {
        return is_string($url) && strlen($url) <= self::MAX_URL
            && preg_match('#\Ahttps://' . preg_quote(self::HOST, '#') . '(:443)?/[\x21-\x7E]*\z#', $url) === 1;
    }

    /**
     * Writes the picture to $path. The file may be incomplete when this throws.
     *
     * @throws ApiException
     */
    public function toFile(string $url, string $path)
    {
        if (!function_exists('curl_init') || !function_exists('curl_exec')) {
            throw new ApiException(500, 'curl_missing');
        }
        $file = @fopen($path, 'wb');
        if ($file === false) {
            throw PictureFolder::notWritable();
        }

        $bytes = 0;
        $tooLarge = false;
        $diskFailed = false;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_USERAGENT => 'Billstack Connector',
            // A return value other than the length of the chunk makes cURL stop right away.
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use ($file, &$bytes, &$tooLarge, &$diskFailed) {
                $length = strlen($chunk);
                $bytes += $length;
                $tooLarge = $bytes > self::MAX_BYTES;
                if ($tooLarge) {
                    return 0;
                }
                $diskFailed = @fwrite($file, $chunk) !== $length;

                return $diskFailed ? 0 : $length;
            },
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        // Not the result of curl_exec(): PHP reports a transfer that broke off (error 18) as a success.
        $error = curl_errno($curl);
        fclose($file);

        if ($diskFailed) {
            throw PictureFolder::notWritable();
        }
        if ($status === 200 && $tooLarge) {
            throw ApiException::unprocessable('picture_too_large', ['max_bytes' => self::MAX_BYTES]);
        }
        if ($status !== 200 || $error !== 0) {
            throw new ApiException(502, 'picture_not_loaded', ['status' => $status === 0 ? null : $status, 'curl_errno' => $error]);
        }
    }
}
