<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Application\Model\SeoEncoderArticle;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\Str;

/**
 * Changes the SEO URL, keywords and meta description of one article in the base language.
 */
final class SeoWriter
{
    /**
     * A null field stays as it is. Call inside a transaction, after a category change: the URL
     * belongs to the main category.
     *
     * @param string|null $url         relative path without a leading slash
     * @param string|null $keywords
     * @param string|null $description
     */
    public function write(Article $article, $url, $keywords, $description)
    {
        $articleId = (string) $article->getId();
        $state = (new ListingReader())->seoState($articleId, (string) $article->oxarticles__oxparentid->value);
        $storedKeywords = $keywords === null ? $state['keywords'] : $this->encodeKeywords($keywords);
        $storedDescription = $description === null ? $state['description'] : $this->encodeDescription($description);

        if ($url !== null && $url !== $state['url']) {
            $this->changeUrl($article, $url, $state['params'], Format::decoded($storedKeywords), Format::decoded($storedDescription));
        }
        // Not left to addSeoEntry(): it cannot write texts without a URL, it encodes a text the
        // caller did not send a second time, and it skips both when its URL statement fails.
        $this->storeTexts($articleId, $storedKeywords, $storedDescription);
    }

    /**
     * The steps of Admin\ObjectSeo::save(): expire the current row, then store the new URL as
     * fixed. Only an expired row reaches oxseohistory, from which the shop answers the old URL
     * with a 301 to the new one. OXID cleans the URL and adds a suffix when it is taken.
     */
    private function changeUrl(Article $article, string $url, string $params, string $keywords, string $description)
    {
        $articleId = (string) $article->getId();
        $shopId = Db::shopId();
        $language = Db::baseLanguage();
        $db = Db::connection();

        // The same URL on another row of this article (another or a former main category) is not
        // "taken" for OXID, but the primary key would send the INSERT to that other row.
        $key = [md5(strtolower($url)), $shopId, $language];
        $holder = Db::row(
            'SELECT OXTYPE AS oxtype, OXOBJECTID AS oxobjectid, OXPARAMS AS oxparams FROM oxseo WHERE OXIDENT = ? AND OXSHOPID = ? AND OXLANG = ?',
            $key
        );
        if (
            $holder !== null && (string) $holder['oxtype'] === ListingReader::SEO_TYPE
            && (string) $holder['oxobjectid'] === $articleId && (string) $holder['oxparams'] !== $params
        ) {
            $db->execute('DELETE FROM oxseo WHERE OXIDENT = ? AND OXSHOPID = ? AND OXLANG = ?', $key);
        }

        $standardUrl = $article->getBaseStdLink($language, true, false);
        $expire = "oxtype = 'oxarticle'";
        if ($params !== '') {
            $standardUrl = Registry::getUtilsUrl()->appendUrl($standardUrl, ['cnid' => $params]);
            $expire = 'oxparams = ' . $db->quote($params);
        }
        $encoder = Registry::get(SeoEncoderArticle::class);
        $encoder->markAsExpired($articleId, $shopId, 1, $language, $expire);
        $encoder->addSeoEntry(
            $articleId,
            $shopId,
            $language,
            $standardUrl,
            $url,
            ListingReader::SEO_TYPE,
            1,
            $keywords,
            $description,
            $params,
            true
        );

        // When the cleaned URL is the one already stored, OXID only lifts the expiry; for an
        // article without a category that statement fails in 6.5 (SeoEncoder::_saveToDb binds
        // :oxparams without using it). Without this the row would stay expired.
        $db->execute(
            'UPDATE oxseo SET OXEXPIRED = 0, OXFIXED = 1'
            . ' WHERE OXTYPE = ? AND OXOBJECTID = ? AND OXSHOPID = ? AND OXLANG = ? AND OXPARAMS = ? AND OXEXPIRED = 1',
            [ListingReader::SEO_TYPE, $articleId, $shopId, $language, $params]
        );
    }

    /**
     * The statement of SeoEncoder::addSeoEntry() for the texts alone; OXID has no model for this
     * table. Both values are already encoded.
     */
    private function storeTexts(string $articleId, string $keywords, string $description)
    {
        Db::connection()->execute(
            'INSERT INTO oxobject2seodata (OXOBJECTID, OXSHOPID, OXLANG, OXKEYWORDS, OXDESCRIPTION) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE OXKEYWORDS = ?, OXDESCRIPTION = ?',
            [$articleId, Db::shopId(), Db::baseLanguage(), $keywords, $description, $keywords, $description]
        );
    }

    /**
     * Encoded as SeoEncoder::addSeoEntry() does.
     */
    private function encodeKeywords(string $keywords): string
    {
        $string = Str::getStr();
        $clean = Registry::get(SeoEncoderArticle::class)->encodeString($string->strip_tags(trim($keywords)), false, Db::baseLanguage());

        return $string->htmlspecialchars($clean);
    }

    /**
     * Encoded as SeoEncoder::addSeoEntry() does.
     */
    private function encodeDescription(string $description): string
    {
        $string = Str::getStr();

        return $string->htmlspecialchars($string->strip_tags(trim($description)));
    }
}
