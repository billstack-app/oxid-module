<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;

/**
 * GET order: one order by its OXID.
 */
class OrderAction implements Action
{
    public function handle(): array
    {
        $orderId = Input::oxid(Http::query('id'), 'invalid_id');

        $order = (new OrderReader())->findOne($orderId);
        if ($order === null) {
            throw ApiException::notFound('order_not_found');
        }

        return ['order' => $order];
    }
}
