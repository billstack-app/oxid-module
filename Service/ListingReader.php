<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;

/**
 * Categories and SEO data of articles, one query per table for a whole page.
 *
 * Read with plain SQL on purpose: the URL getters of OXID's SEO encoder insert the missing
 * rows, and a GET must not write.
 */
final class ListingReader
{
    /** oxseo.OXTYPE of article URLs. */
    const SEO_TYPE = 'oxarticle';

    /** @var CategoryTree */
    private $tree;

    public function __construct()
    {
        $this->tree = new CategoryTree();
    }

    /**
     * The contract keys `categories`, `main_category_id`, `seo_url`, `seo_keywords` and
     * `seo_description` of each article.
     *
     * @param string[] $parentIds article OXID => its OXPARENTID ('' without parent)
     *
     * @return array[] by article OXID
     */
    public function forArticles(array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }
        // PHP turns a numeric OXID into an int key.
        $articleIds = array_map('strval', array_keys($parentIds));
        $categoryIds = $this->categoryIds(array_merge($articleIds, array_values($parentIds)));
        $urls = $this->urls($articleIds);
        $texts = $this->texts($articleIds);

        $fields = [];
        foreach ($parentIds as $articleId => $parentId) {
            $own = isset($categoryIds[$articleId]) ? $categoryIds[$articleId] : [];
            $categories = [];
            foreach ($own as $categoryId) {
                $categories[] = ['id' => $categoryId, 'title' => $this->tree->path($categoryId)];
            }
            $params = $this->seoParams($categoryIds, (string) $articleId, $parentId);
            $fields[$articleId] = [
                'categories' => $categories,
                'main_category_id' => $own === [] ? null : $own[0],
                'seo_url' => isset($urls[$articleId][$params]) ? $urls[$articleId][$params] : null,
                'seo_keywords' => isset($texts[$articleId]) ? Format::decoded($texts[$articleId]['oxkeywords']) : '',
                'seo_description' => isset($texts[$articleId]) ? Format::decoded($texts[$articleId]['oxdescription']) : '',
            ];
        }

        return $fields;
    }

    /**
     * What SeoWriter needs to know before a change: the OXPARAMS of the article's SEO row, its
     * current URL, and the two texts exactly as stored (HTML-encoded).
     *
     * @return array{params: string, url: string|null, keywords: string, description: string}
     */
    public function seoState(string $articleId, string $parentId): array
    {
        $params = $this->seoParams($this->categoryIds([$articleId, $parentId]), $articleId, $parentId);
        $urls = $this->urls([$articleId]);
        $texts = $this->texts([$articleId]);

        return [
            'params' => $params,
            'url' => isset($urls[$articleId][$params]) ? $urls[$articleId][$params] : null,
            'keywords' => isset($texts[$articleId]) ? Format::text($texts[$articleId]['oxkeywords']) : '',
            'description' => isset($texts[$articleId]) ? Format::text($texts[$articleId]['oxdescription']) : '',
        ];
    }

    /**
     * OXID keeps one URL per article and category; OXPARAMS holds the category. The article's
     * own page uses the main category, for a variant the one of its parent
     * (SeoEncoderArticle::_getMainCategory), and '' without a category.
     */
    private function seoParams(array $categoryIds, string $articleId, string $parentId): string
    {
        $ownerId = $parentId === '' ? $articleId : $parentId;

        return isset($categoryIds[$ownerId][0]) ? $categoryIds[$ownerId][0] : '';
    }

    /**
     * Existing categories of each article, the main category (lowest OXTIME) first. OXID leaves
     * the order of equal times open; the OXID of the assignment makes it stable here.
     *
     * @param string[] $articleIds
     *
     * @return array[] category OXIDs by article OXID
     */
    private function categoryIds(array $articleIds): array
    {
        $articleIds = array_values(array_unique(array_filter($articleIds, 'strlen')));
        $sql = 'SELECT l.OXOBJECTID AS oxobjectid, l.OXCATNID AS oxcatnid FROM oxobject2category l'
            . ' WHERE l.OXOBJECTID IN (' . Db::placeholders(count($articleIds)) . ')'
            . ' ORDER BY l.OXTIME ASC, l.OXID ASC';

        $grouped = [];
        foreach (Db::all($sql, $articleIds) as $row) {
            $categoryId = (string) $row['oxcatnid'];
            if ($this->tree->has($categoryId)) {
                $grouped[(string) $row['oxobjectid']][] = $categoryId;
            }
        }

        return $grouped;
    }

    /**
     * URLs the shop uses now. It skips an expired row unless it is fixed and generates a new URL
     * the next time it links the article (SeoEncoder::_loadFromDb); such a row is left out.
     *
     * @param string[] $articleIds
     *
     * @return array[] article OXID => OXPARAMS => URL
     */
    private function urls(array $articleIds): array
    {
        $sql = 'SELECT s.OXOBJECTID AS oxobjectid, s.OXPARAMS AS oxparams, s.OXSEOURL AS oxseourl FROM oxseo s'
            . ' WHERE s.OXTYPE = ? AND s.OXOBJECTID IN (' . Db::placeholders(count($articleIds)) . ')'
            . ' AND s.OXSHOPID = ? AND s.OXLANG = ? AND (s.OXEXPIRED = 0 OR s.OXFIXED = 1)';

        $urls = [];
        foreach (Db::all($sql, array_merge([self::SEO_TYPE], $articleIds, [Db::shopId(), Db::baseLanguage()])) as $row) {
            $url = Format::nullableText($row['oxseourl']);
            if ($url !== null) {
                $urls[(string) $row['oxobjectid']][(string) $row['oxparams']] = $url;
            }
        }

        return $urls;
    }

    /**
     * @param string[] $articleIds
     *
     * @return array[] rows with `oxkeywords` and `oxdescription` by article OXID
     */
    private function texts(array $articleIds): array
    {
        $sql = 'SELECT d.OXOBJECTID AS oxobjectid, d.OXKEYWORDS AS oxkeywords, d.OXDESCRIPTION AS oxdescription'
            . ' FROM oxobject2seodata d WHERE d.OXOBJECTID IN (' . Db::placeholders(count($articleIds)) . ')'
            . ' AND d.OXSHOPID = ? AND d.OXLANG = ?';

        $texts = [];
        foreach (Db::all($sql, array_merge($articleIds, [Db::shopId(), Db::baseLanguage()])) as $row) {
            $texts[(string) $row['oxobjectid']] = $row;
        }

        return $texts;
    }
}
