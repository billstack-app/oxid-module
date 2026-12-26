<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;

/**
 * GET product_pictures: the own pictures of one article or variant, as stored.
 */
class ProductPicturesAction implements Action
{
    public function handle(): array
    {
        $article = ArticleLoader::forWriting(Input::oxid(Http::query('id'), 'invalid_id'));
        $pictures = $article === null ? null : new ArticlePictures($article);
        if ($pictures === null || $pictures->isDerived()) {
            throw ApiException::notFound('product_not_found');
        }

        return $pictures->toArray();
    }
}
