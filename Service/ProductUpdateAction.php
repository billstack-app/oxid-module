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
 * POST product_update: changes title, short text, long text, price, stock flag, categories
 * and/or SEO data of one existing article in the base language and answers with the values as
 * stored afterwards.
 *
 * The article is loaded without the frontend's parent inheritance (ArticleLoader::forWriting),
 * so saving a variant never writes the parent's title, price or long text into the variant.
 * It is saved only when one of its own columns was sent: categories and SEO data live in other
 * tables and, as in the OXID admin, do not move the article's change time.
 */
class ProductUpdateAction implements Action
{
    const FIELDS = [
        'id', 'title', 'short_description', 'long_description', 'price',
        'stock_flag', 'categories', 'seo_url', 'seo_keywords', 'seo_description',
    ];
    const MAX_TITLE = 255;
    const MAX_SHORT_DESCRIPTION = 255;
    const MAX_LONG_DESCRIPTION_BYTES = 65535;
    /** OXSEOURL holds 2048 characters; the rest is for the suffix OXID adds to a taken URL. */
    const MAX_SEO_URL = 2000;
    /** Fits the TEXT column (65535 bytes) even when every character is stored as an entity. */
    const MAX_SEO_TEXT = 10000;

    public function handle(): array
    {
        $body = Http::jsonBody();
        Input::onlyKeys($body, self::FIELDS);
        $articleId = Input::oxid(isset($body['id']) ? $body['id'] : null, 'invalid_id');

        $longDescription = $this->text($body, 'long_description', self::MAX_LONG_DESCRIPTION_BYTES, true);
        $columns = array_filter([
            'oxtitle' => $this->text($body, 'title', self::MAX_TITLE, false),
            'oxshortdesc' => $this->text($body, 'short_description', self::MAX_SHORT_DESCRIPTION, false),
            'oxprice' => $this->price($body),
            'oxstockflag' => $this->stockFlag($body),
        ], function ($value) {
            return $value !== null;
        });
        $categoryIds = $this->categoryIds($body);
        $seoUrl = $this->seoUrl($body);
        $seoKeywords = $this->text($body, 'seo_keywords', self::MAX_SEO_TEXT, false);
        $seoDescription = $this->text($body, 'seo_description', self::MAX_SEO_TEXT, false);

        $saveArticle = $columns !== [] || $longDescription !== null;
        $saveSeo = $seoUrl !== null || $seoKeywords !== null || $seoDescription !== null;
        if (!$saveArticle && $categoryIds === null && !$saveSeo) {
            throw ApiException::unprocessable('no_fields');
        }

        $reader = new ProductReader();
        $changedCategories = [];
        $db = Db::connection();
        $db->startTransaction();
        try {
            // The row lock keeps a parallel order from changing OXSTOCK between our read and our
            // save: Article::save() writes back every column the model has loaded.
            $locked = Db::row('SELECT OXID AS oxid FROM oxarticles WHERE OXID = ? AND OXSHOPID = ? FOR UPDATE', [$articleId, Db::shopId()]);
            $article = $locked === null ? null : ArticleLoader::forWriting($articleId);
            if ($article === null) {
                throw ApiException::notFound('product_not_found');
            }
            if ($saveArticle) {
                // Article::save() always writes the long text; without an explicit value it would
                // fetch it with frontend inheritance and copy the parent's text into a variant.
                $this->saveArticle($article, $columns, $longDescription !== null ? $longDescription : $reader->ownLongDescription($articleId));
            }
            if ($categoryIds !== null) {
                $changedCategories = (new CategoryWriter())->replace($articleId, $categoryIds);
            }
            if ($saveSeo) {
                (new SeoWriter())->write($article, $seoUrl, $seoKeywords, $seoDescription);
            }
            $db->commitTransaction();
        } catch (\Throwable $exception) {
            $db->rollbackTransaction();
            throw $exception;
        }
        // The stock flag decides whether a sold out article counts in its categories.
        if ($changedCategories !== [] || isset($columns['oxstockflag'])) {
            CategoryWriter::resetCaches($changedCategories);
        }

        $stored = $reader->storedValues($articleId);
        if ($stored === null) {
            throw ApiException::notFound('product_not_found');
        }

        return ['product' => $stored];
    }

    private function saveArticle(Article $article, array $columns, string $longDescription)
    {
        foreach ($columns as $column => $value) {
            $property = 'oxarticles__' . $column;
            $article->$property = new Field($value, Field::T_RAW);
        }
        $article->setArticleLongDesc($longDescription);
        $article->save();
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

    /**
     * @return string|null null when the field is absent
     *
     * @throws ApiException
     */
    private function price(array $body)
    {
        if (!array_key_exists('price', $body)) {
            return null;
        }
        $price = Input::moneyOrNull($body['price']);
        if ($price === null) {
            throw ApiException::unprocessable('invalid_price');
        }

        return $price;
    }

    /**
     * @return int|null null when the field is absent
     *
     * @throws ApiException
     */
    private function stockFlag(array $body)
    {
        if (!array_key_exists('stock_flag', $body)) {
            return null;
        }
        if (!in_array($body['stock_flag'], [1, 2, 3, 4], true)) {
            throw ApiException::unprocessable('invalid_stock_flag');
        }

        return $body['stock_flag'];
    }

    /**
     * The complete list of category OXIDs without duplicates; an empty list is allowed.
     *
     * @return string[]|null null when the field is absent
     *
     * @throws ApiException
     */
    private function categoryIds(array $body)
    {
        if (!array_key_exists('categories', $body)) {
            return null;
        }
        $raw = $body['categories'];
        if (!is_array($raw) || array_values($raw) !== $raw) {
            throw ApiException::unprocessable('invalid_categories');
        }
        $categoryIds = [];
        foreach ($raw as $categoryId) {
            $categoryIds[] = Input::oxid($categoryId, 'invalid_categories');
        }

        return array_values(array_unique($categoryIds));
    }

    /**
     * A path relative to the shop. Slashes at both ends are dropped: OXID would store them, but
     * never find the URL again.
     *
     * @return string|null null when the field is absent
     *
     * @throws ApiException
     */
    private function seoUrl(array $body)
    {
        $url = $this->text($body, 'seo_url', self::MAX_SEO_URL, false);
        if ($url === null) {
            return null;
        }
        $url = trim($url, " \t\n\r\0\x0B/");
        if ($url === '' || preg_match('#[\x00-\x1F\x7F?\#]|://#', $url)) {
            throw ApiException::unprocessable('invalid_seo_url');
        }

        return $url;
    }
}
