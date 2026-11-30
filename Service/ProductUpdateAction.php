<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Core\Field;

/**
 * POST product_update: changes title, short text, long text and/or price of one existing
 * article in the base language and answers with the values as stored afterwards.
 *
 * The article is loaded without the frontend's parent inheritance (setSkipAssign), so saving
 * a variant never writes the parent's title, price or long text into the variant.
 */
class ProductUpdateAction implements Action
{
    const FIELDS = ['id', 'title', 'short_description', 'long_description', 'price'];
    const MAX_TITLE = 255;
    const MAX_SHORT_DESCRIPTION = 255;
    const MAX_LONG_DESCRIPTION_BYTES = 65535;

    public function handle(): array
    {
        $body = Http::jsonBody();
        Input::onlyKeys($body, self::FIELDS);
        $articleId = Input::oxid(isset($body['id']) ? $body['id'] : null, 'invalid_id');

        $title = $this->text($body, 'title', self::MAX_TITLE, false);
        $shortDescription = $this->text($body, 'short_description', self::MAX_SHORT_DESCRIPTION, false);
        $longDescription = $this->text($body, 'long_description', self::MAX_LONG_DESCRIPTION_BYTES, true);
        $price = null;
        if (array_key_exists('price', $body)) {
            $price = Input::moneyOrNull($body['price']);
            if ($price === null) {
                throw ApiException::unprocessable('invalid_price');
            }
        }
        if ($title === null && $shortDescription === null && $longDescription === null && $price === null) {
            throw ApiException::unprocessable('no_fields');
        }

        $reader = new ProductReader();
        if ($reader->storedValues($articleId) === null) {
            throw ApiException::notFound('product_not_found');
        }

        $article = oxNew(Article::class);
        $article->disableLazyLoading();
        $article->setSkipAssign(true);
        if (!$article->loadInLang(Db::baseLanguage(), $articleId)) {
            throw ApiException::notFound('product_not_found');
        }
        if ($title !== null) {
            $article->oxarticles__oxtitle = new Field($title, Field::T_RAW);
        }
        if ($shortDescription !== null) {
            $article->oxarticles__oxshortdesc = new Field($shortDescription, Field::T_RAW);
        }
        if ($price !== null) {
            $article->oxarticles__oxprice = new Field($price, Field::T_RAW);
        }
        // Article::save() always writes the long text; without an explicit value it would
        // fetch it with frontend inheritance and copy the parent's text into a variant.
        $article->setArticleLongDesc($longDescription !== null ? $longDescription : $reader->ownLongDescription($articleId));
        $article->save();

        $stored = $reader->storedValues($articleId);
        if ($stored === null) {
            throw ApiException::notFound('product_not_found');
        }

        return ['product' => $stored];
    }

    /**
     * @return string|null null when the field is absent
     *
     * @throws ApiException
     */
    private function text(array $body, string $key, int $max, bool $countBytes)
    {
        if (!array_key_exists($key, $body)) {
            return null;
        }
        $value = $body[$key];
        if (!is_string($value)) {
            throw ApiException::unprocessable('invalid_' . $key);
        }
        $length = $countBytes ? strlen($value) : mb_strlen($value, 'UTF-8');
        if ($length > $max) {
            throw ApiException::unprocessable($key . '_too_long', ['max_length' => $max]);
        }

        return $value;
    }
}
