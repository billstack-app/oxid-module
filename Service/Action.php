<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

/**
 * One API action. Returns the JSON payload or throws an ApiException.
 */
interface Action
{
    public function handle(): array;
}
