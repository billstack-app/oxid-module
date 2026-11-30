<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;

/**
 * GET product: one article by its OXID, in the item shape of `products`, plus its variants.
 */
class ProductAction implements Action
{
    public function handle(): array
    {
        $articleId = Input::oxid(Http::query('id'), 'invalid_id');

        $result = (new ProductReader())->findOne($articleId);
        if ($result === null) {
            throw ApiException::notFound('product_not_found');
        }

        return $result;
    }
}
