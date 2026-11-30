<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Format;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;
use OxidEsales\Eshop\Application\Model\Article;

/**
 * POST stock: sets absolute stock values for up to 200 articles or variants.
 *
 * The write goes through Article::reduceStock(), the same model method OXID uses for orders
 * and cancellations. It runs Article::onChange(ACTION_UPDATE_STOCK), which recalculates the
 * parent's OXVARSTOCK for variants and resets category counts. Each item is its own
 * transaction with the article row locked, so a parallel order cannot be lost in between.
 */
class StockAction implements Action
{
    const MAX_ITEMS = 200;

    public function handle(): array
    {
        $body = Http::jsonBody();
        Input::onlyKeys($body, ['items']);
        if (!isset($body['items']) || !is_array($body['items']) || $body['items'] === []) {
            throw ApiException::unprocessable('no_items');
        }
        if (count($body['items']) > self::MAX_ITEMS) {
            throw ApiException::unprocessable('too_many_items', ['max' => self::MAX_ITEMS]);
        }

        $results = [];
        $seen = [];
        foreach (array_values($body['items']) as $item) {
            $results[] = $this->applyItem($item, $seen);
        }

        return ['results' => $results];
    }

    /**
     * @param mixed $item
     */
    private function applyItem($item, array &$seen): array
    {
        if (!is_array($item)) {
            return ['id' => null, 'status' => 'invalid_item'];
        }
        $rawId = isset($item['id']) ? $item['id'] : null;
        $articleId = Input::oxidOrNull($rawId);
        if ($articleId === null) {
            return ['id' => is_string($rawId) ? $rawId : null, 'status' => 'invalid_id'];
        }
        $target = Input::stockOrNull(array_key_exists('stock', $item) ? $item['stock'] : null);
        if ($target === null) {
            return ['id' => $articleId, 'status' => 'invalid_stock'];
        }
        if (isset($seen[$articleId])) {
            return ['id' => $articleId, 'status' => 'duplicate_id'];
        }
        $seen[$articleId] = true;

        $db = Db::connection();
        $db->startTransaction();
        try {
            $result = $this->writeLocked($articleId, $target);
            $db->commitTransaction();
        } catch (\Throwable $exception) {
            $db->rollbackTransaction();
            throw $exception;
        }

        return $result;
    }

    private function writeLocked(string $articleId, float $target): array
    {
        $row = Db::row(
            'SELECT OXSTOCK AS oxstock FROM oxarticles WHERE OXID = ? AND OXSHOPID = ? FOR UPDATE',
            [$articleId, Db::shopId()]
        );
        if ($row === null) {
            return ['id' => $articleId, 'status' => 'not_found'];
        }

        $current = (float) $row['oxstock'];
        if (abs($current - $target) < 0.00005) {
            return [
                'id' => $articleId,
                'status' => 'ok',
                'changed' => false,
                'previous_stock' => Format::quantity($current),
                'stock' => Format::quantity($current),
            ];
        }

        $article = oxNew(Article::class);
        // Raw values only: no parent inheritance, no stock rounding of the frontend loader.
        $article->setSkipAssign(true);
        if (!$article->load($articleId)) {
            return ['id' => $articleId, 'status' => 'not_found'];
        }
        // reduceStock() re-reads OXSTOCK under the same lock and stores (actual - amount).
        $article->reduceStock($current - $target, true);

        $after = Db::row('SELECT OXSTOCK AS oxstock FROM oxarticles WHERE OXID = ?', [$articleId]);

        return [
            'id' => $articleId,
            'status' => 'ok',
            'changed' => true,
            'previous_stock' => Format::quantity($current),
            'stock' => Format::quantity($after === null ? $target : $after['oxstock']),
        ];
    }
}
