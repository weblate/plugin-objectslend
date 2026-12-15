<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Entity\tests\units;

use Galette\Tests\GaletteTestCase;

/**
 * Storage location tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendLocation extends GaletteTestCase
{
    protected int $seed = 20240521230915;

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
     * Test empty
     */
    public function testEmpty(): void
    {
        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb);
        $this->assertNull($location->getId());
        $this->assertSame('', $location->getName());
        $this->assertTrue($location->isActive());
    }

    /**
     * Test add, update and remove
     */
    public function testCrud(): void
    {
        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb);
        $location->setName('Shed')->setActive(active: true);
        $location->store();
        $location_one = $location->getId();

        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb);
        $location->setName('Attic')->setActive(active: true);
        $location->store();
        $location_two = $location->getId();

        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb);
        $location->setName('Old garage')->setActive(active: false);
        $location->store();

        $list = (new \GaletteObjectsLend\Repository\Locations($this->zdb, $this->preferences, $this->login))->getActiveLocations();
        $this->assertSame(
            [$location_two, $location_one],
            array_map(fn($location) => $location->getId(), $list)
        );

        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb, $location_one);
        $location->setName('Shed (edited)');
        $location->store();

        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb, $location_one);
        $this->assertSame('Shed (edited)', $location->getName());
        $this->assertTrue($location->isActive());

        $location->delete();
        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb, $location_one);
        $this->assertNull($location->getId());
    }

    /**
     * Objects of a removed location are stored nowhere
     */
    public function testRemoveKeepsObjects(): void
    {
        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb);
        $location->setName('Shed');
        $location->store();

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName('Ladder')->setLocationId($location->getId());
        $object->store();
        $object_id = (int)$object->getId();

        $location->delete();
        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb, $object_id);
        $this->assertSame('Ladder', $object->getName());
        $this->assertNull($object->getLocationId());
        $object->delete();
    }
}
