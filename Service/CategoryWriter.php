<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Db;
use OxidEsales\Eshop\Application\Model\Object2Category;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;

/**
 * Sets the categories of one article the way the OXID admin does
 * (Admin\ArticleExtendAjax::addCat, removeCat, _updateOxTime).
 */
final class CategoryWriter
{
    /**
     * Makes `$categoryIds` the complete list. Assignments that stay keep their row and their
     * OXTIME, so the main category (lowest OXTIME) stays as well; when it is removed, the oldest
     * remaining one takes its place. Call inside a transaction.
     *
     * @param string[] $categoryIds
     *
     * @return string[] categories the article was added to or removed from
     *
     * @throws ApiException when a category does not exist in this shop
     */
    public function replace(string $articleId, array $categoryIds): array
    {
        $this->assertExist($categoryIds);

        $changed = [];
        $kept = [];
        foreach (Db::all('SELECT OXID AS oxid, OXCATNID AS oxcatnid FROM oxobject2category WHERE OXOBJECTID = ?', [$articleId]) as $row) {
            $categoryId = (string) $row['oxcatnid'];
            if (in_array($categoryId, $categoryIds, true)) {
                $kept[] = $categoryId;
                continue;
            }
            $assignment = oxNew(Object2Category::class);
            if ($assignment->load((string) $row['oxid'])) {
                $assignment->delete();
                $changed[] = $categoryId;
            }
        }

        // One second apart, so a later "oldest" follows the order of the request.
        $time = time();
        foreach (array_values(array_diff($categoryIds, $kept)) as $position => $categoryId) {
            $assignment = oxNew(Object2Category::class);
            $assignment->setId(md5($articleId . $categoryId . Db::shopId()));
            $assignment->setProductId($articleId);
            $assignment->setCategoryId($categoryId);
            $assignment->oxobject2category__oxtime = new Field($time + $position, Field::T_RAW);
            $assignment->save();
            $changed[] = $categoryId;
        }

        if ($changed !== []) {
            $this->markMainCategory($articleId);
            // ListComponentAjax::resetArtSeoUrl(): the generated URLs carry the category path.
            Registry::getSeoEncoder()->markAsExpired($articleId, Db::shopId(), 1, null, "oxtype = 'oxarticle'");
        }

        return $changed;
    }

    /**
     * Article counts per category and the content cache, as the admin resets them on every save.
     * Call after the commit, otherwise a parallel page view caches the old state again.
     *
     * @param string[] $categoryIds
     */
    public static function resetCaches(array $categoryIds)
    {
        foreach ($categoryIds as $categoryId) {
            Registry::getUtilsCount()->resetCatArticleCount($categoryId);
        }
        if (!Registry::getConfig()->getConfigParam('blClearCacheOnLogout')) {
            Registry::getUtils()->oxResetFileCache();
        }
    }

    /**
     * The admin marks the main category with OXTIME 0.
     */
    private function markMainCategory(string $articleId)
    {
        $main = Db::row(
            'SELECT OXID AS oxid FROM oxobject2category WHERE OXOBJECTID = ? ORDER BY OXTIME ASC, OXID ASC LIMIT 1',
            [$articleId]
        );
        if ($main !== null) {
            Db::connection()->execute('UPDATE oxobject2category SET OXTIME = 0 WHERE OXID = ?', [(string) $main['oxid']]);
        }
    }

    /**
     * @param string[] $categoryIds
     *
     * @throws ApiException
     */
    private function assertExist(array $categoryIds)
    {
        if ($categoryIds === []) {
            return;
        }
        $sql = 'SELECT OXID AS oxid FROM oxcategories WHERE OXSHOPID = ? AND OXID IN (' . Db::placeholders(count($categoryIds)) . ')';
        $known = [];
        foreach (Db::all($sql, array_merge([Db::shopId()], $categoryIds)) as $row) {
            $known[] = (string) $row['oxid'];
        }
        $missing = array_values(array_diff($categoryIds, $known));
        if ($missing !== []) {
            throw ApiException::unprocessable('category_not_found', ['categories' => $missing]);
        }
    }
}
