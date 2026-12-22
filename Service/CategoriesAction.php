<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

/**
 * GET categories: every category an article can be assigned to, active and inactive.
 */
class CategoriesAction implements Action
{
    public function handle(): array
    {
        return ['categories' => (new CategoryTree())->assignable()];
    }
}
