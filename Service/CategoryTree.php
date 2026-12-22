<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;

/**
 * All categories of the shop in the base language, read once per request.
 *
 * The path follows OXPARENTID, not the nested set (OXLEFT, OXRIGHT), which imports into
 * OXID often leave out of date.
 */
final class CategoryTree
{
    const SEPARATOR = ' > ';

    /** @var array[]|null rows by category OXID, null until first used */
    private $rows = null;

    public function has(string $categoryId): bool
    {
        return isset($this->rows()[$categoryId]);
    }

    /**
     * Titles from the root down to the category ("Tassen > Kinder"), '' for an unknown one.
     */
    public function path(string $categoryId): string
    {
        $rows = $this->rows();
        $titles = [];
        $seen = [];
        while (isset($rows[$categoryId]) && !isset($seen[$categoryId])) {
            $seen[$categoryId] = true;
            array_unshift($titles, Format::text($rows[$categoryId]['oxtitle']));
            $categoryId = (string) $rows[$categoryId]['oxparentid'];
        }

        return implode(self::SEPARATOR, $titles);
    }

    /**
     * The categories an article can be assigned to, ordered by path. Price categories
     * (OXPRICETO set) are left out as in the OXID admin: their articles follow from the price.
     *
     * @return array[] list of ['id' => string, 'title' => string, 'active' => bool]
     */
    public function assignable(): array
    {
        $categories = [];
        foreach ($this->rows() as $row) {
            if ((float) $row['oxpriceto'] != 0.0) {
                continue;
            }
            $id = (string) $row['oxid'];
            $categories[] = [
                'id' => $id,
                'title' => $this->path($id),
                'active' => Format::flag($row['oxactive']),
            ];
        }
        usort($categories, function (array $left, array $right) {
            return strcmp($left['title'], $right['title']) ?: strcmp($left['id'], $right['id']);
        });

        return $categories;
    }

    private function rows(): array
    {
        if ($this->rows === null) {
            $this->rows = [];
            $sql = 'SELECT ' . Db::select('c', ['OXID', 'OXPARENTID', 'OXTITLE', 'OXACTIVE', 'OXPRICETO'])
                . ' FROM ' . Db::view('oxcategories') . ' c WHERE c.OXSHOPID = ?';
            foreach (Db::all($sql, [Db::shopId()]) as $row) {
                $this->rows[(string) $row['oxid']] = $row;
            }
        }

        return $this->rows;
    }
}
