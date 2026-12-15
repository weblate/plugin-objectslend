<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Filters;

use Galette\Core\Pagination;
use GaletteObjectsLend\Repository\Locations;

/**
 * Storage locations list filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string $filter_str
 * @property ?int    $active_filter
 */
class LocationsList extends Pagination
{
    use ListFilters;

    /**
     * Returns the field we want to default set order to
     */
    protected function getDefaultOrder(): int|string
    {
        return Locations::ORDERBY_NAME;
    }

    /**
     * Reinit default parameters
     */
    public function reinit(): void
    {
        parent::reinit();
        $this->reinitListFilters();
    }

    /**
     * Filtering properties of the class, besides filter_str and active_filter
     *
     * @return array<string>
     */
    protected function getOwnFilters(): array
    {
        return [];
    }

    /**
     * Set a filtering property of the class
     *
     * @param string $name  Property name
     * @param mixed  $value Value
     */
    protected function setOwnFilter(string $name, mixed $value): bool
    {
        return false;
    }
}
