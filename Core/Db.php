<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Core;

use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\TableViewNameGenerator;

/**
 * Read access with bound parameters, plus the shop context every query is scoped to.
 *
 * DatabaseProvider::getDb() sets the fetch mode on the shared connection, so every call
 * here asks for associative rows again instead of relying on an earlier call.
 */
final class Db
{
    /**
     * @return array[]
     */
    public static function all(string $sql, array $params = []): array
    {
        $rows = DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC)->getAll($sql, $params);

        return is_array($rows) ? $rows : [];
    }

    /**
     * @return array|null
     */
    public static function row(string $sql, array $params = [])
    {
        $rows = self::all($sql, $params);

        return $rows === [] ? null : $rows[0];
    }

    /**
     * @return \OxidEsales\Eshop\Core\Database\Adapter\DatabaseInterface
     */
    public static function connection()
    {
        return DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC);
    }

    public static function shopId(): int
    {
        return (int) Registry::getConfig()->getShopId();
    }

    /**
     * The shop's default language. Multi-language shops are out of scope: always this one.
     */
    public static function baseLanguage(): int
    {
        return (int) Registry::getConfig()->getConfigParam('sDefaultLang');
    }

    /**
     * Language view (oxv_<table>_<lang>) of the base language, or the table itself when the
     * shop runs without views.
     */
    public static function view(string $table): string
    {
        $generator = oxNew(TableViewNameGenerator::class);

        return $generator->getViewName($table, self::baseLanguage());
    }

    /**
     * "?, ?, ?" for an IN list.
     */
    public static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }

    /**
     * Column list "t.COL AS col, ..." with lower-case keys in the result rows.
     */
    public static function select(string $alias, array $columns): string
    {
        $parts = [];
        foreach ($columns as $column) {
            $parts[] = $alias . '.' . $column . ' AS ' . strtolower($column);
        }

        return implode(', ', $parts);
    }
}
