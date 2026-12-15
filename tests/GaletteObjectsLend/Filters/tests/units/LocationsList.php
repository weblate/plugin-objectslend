<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Filters\tests\units;

use Analog\Analog;
use Galette\Tests\GaletteTestCase;

/**
 * Storage locations filters tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LocationsList extends GaletteTestCase
{
    /**
     * Test filter defaults values
     *
     * @param \GaletteObjectsLend\Filters\LocationsList $filters Filters instance
     */
    protected function testDefaults(\GaletteObjectsLend\Filters\LocationsList $filters): void
    {
        $this->assertSame(\GaletteObjectsLend\Repository\Locations::ORDERBY_NAME, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::ASC->value, $filters->getDirection());
        $this->assertNull($filters->filter_str);
        $this->assertNull($filters->active_filter);
    }

    /**
     * Test creation
     */
    public function testCreate(): void
    {
        $filters = new \GaletteObjectsLend\Filters\LocationsList($this->preferences);

        $this->testDefaults($filters);

        //change order field
        $filters->orderby = \GaletteObjectsLend\Repository\Locations::ORDERBY_ACTIVE;
        $this->assertSame(\GaletteObjectsLend\Repository\Locations::ORDERBY_ACTIVE, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::ASC->value, $filters->getDirection());

        //same order field again: direction inverted
        $filters->orderby = \GaletteObjectsLend\Repository\Locations::ORDERBY_ACTIVE;
        $this->assertSame(\GaletteObjectsLend\Repository\Locations::ORDERBY_ACTIVE, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());

        //not existing order, same kept
        $filters->setDirection('abcd');
        $this->expectLogEntry(
            Analog::INFO,
            '[GaletteObjectsLend\Filters\LocationsList|Pagination] Invalid direction | "abcd" is not a valid backing value for enum Galette\Enums\SQLOrder'
        );
        $this->assertSame(\GaletteObjectsLend\Repository\Locations::ORDERBY_ACTIVE, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::DESC->value, $filters->getDirection());

        //change direction only
        $filters->setDirection(\Galette\Enums\SQLOrder::ASC);
        $this->assertSame(\GaletteObjectsLend\Repository\Locations::ORDERBY_ACTIVE, $filters->orderby);
        $this->assertSame(\Galette\Enums\SQLOrder::ASC->value, $filters->getDirection());

        //set string filter
        $filters->filter_str = 'a string';
        $this->assertSame('a string', $filters->filter_str);

        //Set activity filter
        $filters->active_filter = \GaletteObjectsLend\Repository\Locations::INACTIVE;
        $this->assertSame(\GaletteObjectsLend\Repository\Locations::INACTIVE, $filters->active_filter);

        //out of known values, no change
        $filters->active_filter = 42;
        $this->expectLogEntry(
            Analog::WARNING,
            '[GaletteObjectsLend\Filters\LocationsList] Value for active_filter should be one of 0, 1, 2 (42 given)'
        );
        $this->assertSame(\GaletteObjectsLend\Repository\Locations::INACTIVE, $filters->active_filter);

        //reinit and test defaults are back
        $filters->reinit();
        $this->testDefaults($filters);
    }

    /**
     * Test setting non existing filter
     */
    public function testSetNotExisting(): void
    {
        $filters = new \GaletteObjectsLend\Filters\LocationsList($this->preferences);
        $this->testDefaults($filters);

        $this->expectException(\RuntimeException::class);
        $filters->non_existing = 42; // @phpstan-ignore property.notFound
    }

    /**
     * Test getting non existing filter
     */
    public function testGetNotExisting(): void
    {
        $filters = new \GaletteObjectsLend\Filters\LocationsList($this->preferences);
        $this->testDefaults($filters);

        $this->expectException(\RuntimeException::class);
        $this->assertNull($filters->non_existing); // @phpstan-ignore property.notFound
    }
}
