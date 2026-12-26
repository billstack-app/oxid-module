<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;

/**
 * POST picture_upload: loads one picture from Billstack into the shop's picture folder.
 *
 * No article changes here; product_pictures_update assigns the file. One picture per call keeps
 * every call far below the time limits of PHP and the web server.
 */
class PictureUploadAction implements Action
{
    public function handle(): array
    {
        $body = Http::jsonBody();
        Input::onlyKeys($body, ['url', 'name']);
        $url = isset($body['url']) ? $body['url'] : null;
        $name = isset($body['name']) ? $body['name'] : null;
        if (!PictureDownload::isAllowed($url)) {
            throw ApiException::unprocessable('picture_url_not_allowed');
        }
        if (!PictureFolder::isUploadName($name)) {
            throw ApiException::unprocessable('invalid_name');
        }

        $folder = new PictureFolder();
        $path = $folder->path(1, $name);
        $stored = PictureFolder::jpeg($path);
        $loaded = $stored === null;
        if ($loaded) {
            $folder->add(1, $name, function (string $temporary) use ($url, &$stored) {
                (new PictureDownload())->toFile($url, $temporary);
                $stored = PictureFolder::jpeg($temporary);
                if ($stored === null) {
                    throw ApiException::unprocessable('picture_not_supported');
                }
            });
        }

        return array_merge(['file' => $name], $stored, ['loaded' => $loaded]);
    }
}
