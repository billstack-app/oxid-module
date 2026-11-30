<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Cursor;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;

/**
 * GET orders: orders changed since the cursor (or since a Unix time on the first call).
 */
class OrdersAction implements Action
{
    const DEFAULT_LIMIT = 100;
    const MAX_LIMIT = 100;

    public function handle(): array
    {
        $limit = Input::limit(Http::query('limit'), self::DEFAULT_LIMIT, self::MAX_LIMIT);
        $rawCursor = Http::query('cursor');
        $since = Input::since(Http::query('since'));

        $cursorGiven = $rawCursor !== null && $rawCursor !== '';
        if ($cursorGiven) {
            $cursor = Cursor::decode($rawCursor);
        } elseif ($since !== null) {
            $cursor = new Cursor($since, '');
            $cursorGiven = true;
        } else {
            $cursor = Cursor::start();
        }

        $reader = new OrderReader();

        return $reader->changedSince($cursor, $limit, $cursorGiven);
    }
}
