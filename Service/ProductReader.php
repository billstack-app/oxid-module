<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Cursor;
use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;

/**
 * Reads articles and variants in the shop's base language.
 *
 * Texts, stock and the own price come straight from the row. Effective VAT rate, inherited
 * price and image URLs come from the Article model, because OXID resolves them at runtime
 * (variant inherits from parent, VAT can come from a category, pictures from the master
 * folder or a CDN host). Categories and SEO data come from ListingReader, once per page.
 */
class ProductReader
{
    const MAX_PICTURES = 12;

    const COLUMNS = [
        'OXID', 'OXPARENTID', 'OXARTNUM', 'OXEAN', 'OXTITLE', 'OXSHORTDESC', 'OXPRICE', 'OXVAT',
        'OXSTOCK', 'OXSTOCKFLAG', 'OXVARSTOCK', 'OXVARCOUNT', 'OXWEIGHT', 'OXACTIVE',
        'OXVARNAME', 'OXVARSELECT', 'OXISCONFIGURABLE',
    ];

    /**
     * Change time of an article: a change of the long description (oxartextends) counts.
     */
    const CHANGED = 'GREATEST(UNIX_TIMESTAMP(a.OXTIMESTAMP), COALESCE(UNIX_TIMESTAMP(e.OXTIMESTAMP), 0))';

    /**
     * Order of `products` pages; `product` lists variants in the same order.
     */
    const ORDER = ' ORDER BY bs_changed ASC, BINARY a.OXID ASC';

    /**
     * Articles changed after the cursor, active and inactive.
     */
    public function changedSince(Cursor $cursor, int $limit, bool $cursorGiven): array
    {
        $changed = self::CHANGED;
        $sql = $this->selectFrom()
            . ' WHERE a.OXSHOPID = ?'
            . ' AND ' . $changed . ' < UNIX_TIMESTAMP()'
            . ' AND (' . $changed . ' > ? OR (' . $changed . ' = ? AND BINARY a.OXID > BINARY ?))'
            . self::ORDER
            . ' LIMIT ' . ((int) $limit + 1);

        $rows = Db::all($sql, [Db::shopId(), $cursor->getTimestamp(), $cursor->getTimestamp(), $cursor->getId()]);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $next = $cursorGiven ? $cursor->encode() : null;
        if ($rows !== []) {
            $last = $rows[count($rows) - 1];
            $next = (new Cursor((int) $last['bs_changed'], (string) $last['oxid']))->encode();
        }

        return [
            'products' => $this->mapAll($rows),
            'next_cursor' => $next,
            'has_more' => $hasMore,
        ];
    }

    /**
     * One article, active or inactive, as the item `products` returns, plus its variants (same
     * item shape, same order as `products`). Variants of a variant do not exist, so a variant
     * comes with an empty list.
     *
     * @return array|null ['product' => item, 'variants' => item[]]
     */
    public function findOne(string $articleId)
    {
        $row = Db::row($this->selectFrom() . ' WHERE a.OXID = ? AND a.OXSHOPID = ?', [$articleId, Db::shopId()]);
        if ($row === null) {
            return null;
        }
        $variantRows = Db::all($this->selectFrom() . ' WHERE a.OXPARENTID = ? AND a.OXSHOPID = ?' . self::ORDER, [$articleId, Db::shopId()]);
        $items = $this->mapAll(array_merge([$row], $variantRows));

        return [
            'product' => $items[0],
            'variants' => array_slice($items, 1),
        ];
    }

    /**
     * The stored own values of one article, used to answer product_update.
     *
     * @return array|null
     */
    public function storedValues(string $articleId)
    {
        $sql = 'SELECT ' . Db::select('a', ['OXID', 'OXPARENTID', 'OXTITLE', 'OXSHORTDESC', 'OXPRICE', 'OXSTOCKFLAG']) . ','
            . ' e.OXLONGDESC AS oxlongdesc, GREATEST(UNIX_TIMESTAMP(a.OXTIMESTAMP), COALESCE(UNIX_TIMESTAMP(e.OXTIMESTAMP), 0)) AS bs_changed'
            . ' FROM ' . Db::view('oxarticles') . ' a'
            . ' LEFT JOIN ' . Db::view('oxartextends') . ' e ON e.OXID = a.OXID'
            . ' WHERE a.OXID = ? AND a.OXSHOPID = ?';
        $row = Db::row($sql, [$articleId, Db::shopId()]);
        if ($row === null) {
            return null;
        }

        $id = (string) $row['oxid'];
        $listing = (new ListingReader())->forArticles([$id => (string) $row['oxparentid']]);

        return array_merge([
            'id' => $id,
            'title' => Format::text($row['oxtitle']),
            'short_description' => Format::text($row['oxshortdesc']),
            'long_description' => Format::text($row['oxlongdesc']),
            'price' => Format::money($row['oxprice']),
            'stock_flag' => (int) $row['oxstockflag'],
            'updated_at' => Format::epochUtc($row['bs_changed']),
        ], $listing[$id]);
    }

    /**
     * The own long description of the article in the base language ('' when none).
     */
    public function ownLongDescription(string $articleId): string
    {
        $row = Db::row('SELECT e.OXLONGDESC AS oxlongdesc FROM ' . Db::view('oxartextends') . ' e WHERE e.OXID = ?', [$articleId]);

        return $row === null ? '' : Format::text($row['oxlongdesc']);
    }

    /**
     * The one SELECT both `products` and `product` read through.
     */
    private function selectFrom(): string
    {
        return 'SELECT ' . Db::select('a', self::COLUMNS) . ', e.OXLONGDESC AS oxlongdesc, ' . self::CHANGED . ' AS bs_changed'
            . ' FROM ' . Db::view('oxarticles') . ' a'
            . ' LEFT JOIN ' . Db::view('oxartextends') . ' e ON e.OXID = a.OXID';
    }

    /**
     * @param array[] $rows rows of selectFrom()
     *
     * @return array[] items in the same order
     */
    private function mapAll(array $rows): array
    {
        $parentIds = [];
        foreach ($rows as $row) {
            $parentIds[(string) $row['oxid']] = (string) $row['oxparentid'];
        }
        $listing = (new ListingReader())->forArticles($parentIds);

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->map($row, $listing[(string) $row['oxid']]);
        }

        return $items;
    }

    /**
     * @param array $listing the item's keys from ListingReader
     */
    private function map(array $row, array $listing): array
    {
        $id = (string) $row['oxid'];
        $ownPrice = (float) $row['oxprice'];

        $article = ArticleLoader::forReading($id);

        $effectivePrice = $ownPrice;
        $vatRate = $row['oxvat'];
        $images = [];
        if ($article !== null) {
            $effectivePrice = (float) $article->oxarticles__oxprice->value;
            $vatRate = $article->getArticleVat();
            for ($index = 1; $index <= self::MAX_PICTURES; $index++) {
                $url = $article->getMasterZoomPictureUrl($index);
                if (is_string($url) && $url !== '') {
                    $images[] = $url;
                }
            }
        }

        $parentId = (string) $row['oxparentid'];

        return array_merge([
            'id' => $id,
            'parent_id' => $parentId === '' ? null : $parentId,
            'article_number' => Format::text($row['oxartnum']),
            'ean' => Format::text($row['oxean']),
            'title' => Format::text($row['oxtitle']),
            'short_description' => Format::text($row['oxshortdesc']),
            'long_description' => Format::text($row['oxlongdesc']),
            'price' => Format::money($effectivePrice),
            'price_inherited' => $parentId !== '' && $ownPrice == 0.0 && $effectivePrice != 0.0,
            'vat_rate' => Format::rate($vatRate),
            'vat_rate_own' => Format::rate($row['oxvat']),
            'stock' => Format::quantity($row['oxstock']),
            'stock_flag' => (int) $row['oxstockflag'],
            'variant_stock' => Format::quantity($row['oxvarstock']),
            'variant_count' => (int) $row['oxvarcount'],
            'weight' => Format::quantity($row['oxweight']),
            'active' => Format::flag($row['oxactive']),
            'configurable' => Format::flag($row['oxisconfigurable']),
            'variant_name' => Format::text($row['oxvarname']),
            'variant_selection' => Format::text($row['oxvarselect']),
            'images' => $images,
            'updated_at' => Format::epochUtc($row['bs_changed']),
        ], $listing);
    }
}
