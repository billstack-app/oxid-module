<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Db;
use OxidEsales\Eshop\Application\Model\Article;

/**
 * Loads articles independent of OXID's field-name file cache.
 *
 * Frontend models select only the columns listed in the file cache
 * "fieldnames_oxarticles_<view><controller>", which holds whatever earlier lazy loads touched
 * (BaseModel::__construct, BaseModel::_initDataStructure). disableLazyLoading() does not
 * bypass that cache, and with lazy loading off BaseModel::__set no longer registers newly set
 * fields for saving.
 */
final class ArticleLoader
{
    /**
     * For reading only: every column of the base-language view is assigned, so OXID's own
     * parent inheritance (price, VAT, pictures of variants) covers all fields. Never save it.
     *
     * @return Article|null
     */
    public static function forReading(string $articleId)
    {
        $article = oxNew(Article::class);
        $article->disableLazyLoading();
        if (!$article->loadInLang(Db::baseLanguage(), $articleId)) {
            return null;
        }
        $row = Db::row('SELECT * FROM ' . $article->getViewName() . ' WHERE OXID = ?', [$articleId]);
        if ($row === null) {
            return null;
        }
        // Article::assign() sets the own values of all columns and then applies the parent
        // values to the empty ones, exactly as load() does for the columns it selected.
        $article->assign($row);

        return $article;
    }

    /**
     * For writing: own values only (no parent inheritance) and lazy loading left on, so every
     * field set afterwards is added to the UPDATE by BaseModel::__set.
     *
     * @return Article|null
     */
    public static function forWriting(string $articleId)
    {
        $article = oxNew(Article::class);
        $article->setSkipAssign(true);
        if (!$article->loadInLang(Db::baseLanguage(), $articleId)) {
            return null;
        }

        return $article;
    }
}
