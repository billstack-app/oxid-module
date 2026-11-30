<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Db;
use OxidEsales\Eshop\Application\Model\Article;

/**
 * Builds Article models from the complete row of the base-language view, without load().
 *
 * Two OXID 6 behaviours make load() unreliable here (oxideshop_ce 6.3.3 and 6.14.4):
 * - Frontend models select only the columns in the file cache
 *   "fieldnames_oxarticles_<view><controller>" (BaseModel::__construct, _initDataStructure);
 *   disableLazyLoading() does not bypass that cache.
 * - Article::load() reads the aSortCols columns (default oxtitle, oxvarminprice) through the
 *   magic getter (_saveSortingFieldValuesOnLoad). Article::__get() lazy-loads a column that was
 *   not selected and calls _assignParentFieldValue() even with setSkipAssign(true): a variant's
 *   empty OXTITLE becomes the parent title, is registered for saving and written by save().
 *
 * Assigning the complete row with lazy loading off registers every column with its stored
 * value, so the magic getter never runs for a column and the field set does not depend on the
 * cache.
 */
final class ArticleLoader
{
    /**
     * For reading only: OXID's own parent inheritance (price, VAT, pictures of variants) is
     * applied to all columns. Never save the returned object.
     *
     * @return Article|null
     */
    public static function forReading(string $articleId)
    {
        return self::fromRow($articleId, false);
    }

    /**
     * For writing: every column holds its own stored value, nothing is taken from the parent.
     * save() then writes the stored values back unchanged plus the fields the caller set.
     *
     * @return Article|null
     */
    public static function forWriting(string $articleId)
    {
        return self::fromRow($articleId, true);
    }

    /**
     * @return Article|null
     */
    private static function fromRow(string $articleId, bool $ownValuesOnly)
    {
        $article = oxNew(Article::class);
        // With lazy loading off, BaseModel::_setFieldData() registers every column of the row.
        $article->disableLazyLoading();
        $article->setSkipAssign($ownValuesOnly);
        $article->setLanguage(Db::baseLanguage());
        $row = Db::row('SELECT * FROM ' . $article->getViewName() . ' WHERE OXID = ?', [$articleId]);
        if ($row === null) {
            return null;
        }
        $article->assign($row);

        return $article;
    }
}
