<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Repository\tests\units;

use Galette\Tests\GaletteTestCase;

/**
 * Storage locations repository tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Locations extends GaletteTestCase
{
    protected int $seed = 20240526084251;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendLocation::TABLE);
        $this->zdb->execute($delete);

        parent::tearDown();
    }

    /**
     * Test getList
     */
    public function testGetList(): void
    {
        $locations = new \GaletteObjectsLend\Repository\Locations($this->zdb, $this->preferences, $this->login);

        $rs_list = $locations->getList();
        $this->assertCount(0, $rs_list);
        $this->assertSame([], $locations->getList(as_loc: true));
        $this->assertNull($locations->getCount());

        $this->assertSame([], $locations->getLocationsList(as_loc: true));
        $this->assertSame(0, $locations->getCount());

        foreach (
            [
                'One active location' => true,
                'Another active location' => true,
                'Not active location' => false
            ] as $name => $active
        ) {
            $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb);
            $location->setName($name)->setActive($active);
            $location->store();
        }

        $filters = new \GaletteObjectsLend\Filters\LocationsList($this->preferences);
        $locations = new \GaletteObjectsLend\Repository\Locations(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );

        $this->assertCount(3, $locations->getLocationsList(as_loc: true));
        $this->assertSame(3, $locations->getCount());

        $filters->filter_str = 'active';
        $this->assertCount(3, $locations->getLocationsList(as_loc: true));

        $filters->filter_str = 'another';
        $this->assertCount(1, $locations->getLocationsList(as_loc: true));

        $filters->filter_str = 'noone';
        $this->assertCount(0, $locations->getLocationsList(as_loc: true));

        $filters->reinit();
        $filters->active_filter = \GaletteObjectsLend\Repository\Locations::ACTIVE;
        $this->assertCount(2, $locations->getLocationsList(as_loc: true));

        $filters->active_filter = \GaletteObjectsLend\Repository\Locations::INACTIVE;
        $this->assertCount(1, $locations->getLocationsList(as_loc: true));

        //ordering
        $filters->reinit();
        $names = fn() => array_map(
            fn($location) => $location->getName(),
            $locations->getLocationsList(as_loc: true)
        );
        $this->assertSame(['Another active location', 'Not active location', 'One active location'], $names());

        $filters->orderby = \GaletteObjectsLend\Repository\Locations::ORDERBY_ID;
        $this->assertSame(['One active location', 'Another active location', 'Not active location'], $names());

        $filters->orderby = \GaletteObjectsLend\Repository\Locations::ORDERBY_ACTIVE;
        $this->assertCount(3, $locations->getLocationsList(as_loc: true));
    }
}
