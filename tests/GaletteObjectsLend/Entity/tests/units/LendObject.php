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
 * Object tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LendObject extends GaletteTestCase
{
    protected int $seed = 20240522000325;
    protected bool $load_plugins = true;

    private int $active_category_id;
    private int $inactive_category_id;
    private int $location_id;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->createCategories();
        $location = new \GaletteObjectsLend\Entity\LendLocation($this->zdb);
        $location->setName('Shed');
        $location->store();
        $this->location_id = (int)$location->getId();
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendRent::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendObject::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendCategory::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendLocation::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $delete->where(['fingerprint' => 'FAKER' . $this->seed]);
        $this->zdb->execute($delete);

        parent::tearDown();
    }

    /**
     * Test empty
     */
    public function testEmpty(): void
    {
        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $this->assertTrue($object->isActive());
        $this->assertTrue($object->isObjectActive());
        $this->assertNull($object->getCategoryName());
        $this->assertSame('', $object->getMemberName());
        $this->assertSame('', $object->getDescription());
        $this->assertSame('', $object->getDimension());
        $this->assertNull($object->getId());
        $this->assertNull($object->getCategoryId());
        $this->assertSame('', $object->getName());
        $this->assertSame(0.0, $object->getPrice());
        $this->assertSame(0.0, $object->getRentPrice());
        $this->assertFalse($object->isPricePerDay());
        $this->assertSame(0.0, $object->getWeight());
        $this->assertNull($object->getLocationId());
        $this->assertNull($object->getLocationName());
        $this->assertFalse($object->isInMaintenance());
        $this->assertNull($object->getCategoryRentDays());
        $this->assertSame('', $object->getDateBegin());
        $this->assertSame('', $object->getDateForecast());
        $this->assertNull($object->getIdAdh());
        $this->assertNull($object->getRentId());
        $this->assertNull($object->getCategoryId());
        $this->assertSame('', $object->getSerialNumber());
    }

    /**
     * Test add and update
     */
    public function testCrud(): void
    {
        $objects = new \GaletteObjectsLend\Repository\Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login
        );
        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);

        $object->setName('An object');
        $object->setCategoryId($this->active_category_id);
        $object->setActive(active: true);
        $object->setPrice(1500.00);
        $object->setRentPrice(10.00);
        $object->setPricePerDay(price_per_day: true);
        $object->setWeight(186.00);
        $object->setLocationId($this->location_id);
        $object->setInMaintenance(in_maintenance: true);

        $object->store();
        $oid = $object->getId();
        $this->assertGreaterThan(0, $oid);

        $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb);
        $bdate = new \DateTime('2024-05-22 19:46:21');
        $rent->setDateBegin($bdate->format('Y-m-d H:i:s'));
        $edate = clone $bdate;
        $edate->add(new \DateInterval('P1Y'));
        $rent->setDateForecast($edate->format('Y-m-d'));
        $rent->setAdherentId($this->getMemberOne()->id);
        $rent->setObjectId($oid);
        $rent->store();
        //current rent is set by LendService
        $update = $this->zdb->update(LEND_PREFIX . \GaletteObjectsLend\Entity\LendObject::TABLE)
            ->set([\GaletteObjectsLend\Entity\LendRent::PK => $rent->getId()])
            ->where([\GaletteObjectsLend\Entity\LendObject::PK => $oid]);
        $this->zdb->execute($update);

        $object = $objects->getWithCurrentRent($oid);
        $this->assertTrue($object->isActive());
        $this->assertSame(1500.00, $object->getPrice());
        $this->assertSame(10.00, $object->getRentPrice());
        $this->assertSame(186.00, $object->getWeight());
        $this->assertSame('Active test category', $object->getCategoryName());
        $this->assertSame(7, $object->getCategoryRentDays());
        $this->assertSame($this->location_id, $object->getLocationId());
        $this->assertSame('Shed', $object->getLocationName());
        $this->assertTrue($object->isInMaintenance());
        $this->assertSame('2024-05-22', $object->getDateBegin());
        $this->assertSame('2025-05-22', $object->getDateForecast());
        $this->assertSame($this->getMemberOne()->id, $object->getIdAdh());

        //loaded alone, without its current rent
        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb, $oid);
        $this->assertSame($rent->getId(), $object->getRentId());
        $this->assertSame($this->location_id, $object->getLocationId());
        $this->assertNull($object->getLocationName());
        $this->assertSame('', $object->getDateBegin());
        $object->setInMaintenance(in_maintenance: false);
        $object->setName('An object (edited)');
        $object->setDescription('An object description');
        $object->setSerialNumber('SE-aBc-RI@L');
        $object->setDimension('10x50');
        $object->store();

        $object = $objects->getWithCurrentRent($oid);
        $this->assertSame('An object (edited)', $object->getName());
        $this->assertSame('An object description', $object->getDescription());
        $this->assertSame('SE-aBc-RI@L', $object->getSerialNumber());
        $this->assertSame('10x50', $object->getDimension());
        $this->assertFalse($object->isInMaintenance());

        //edit category to inactive one
        $object->setCategoryId($this->inactive_category_id);
        $object->store();
        $object = $objects->getWithCurrentRent($oid);
        $this->assertFalse($object->isActive());
        $this->assertTrue($object->isObjectActive());
        $this->assertSame('Inactive test category', $object->getCategoryName());

        //removing category
        $rm_category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);

        $rm_category->setName('Category to be removed');
        $rm_category->setActive(active: true);
        $rm_category->store();
        $category_id = $rm_category->getId();

        $object->setCategoryId($category_id);
        $object->store();

        $object = $objects->getWithCurrentRent($oid);
        $this->assertSame($category_id, $object->getCategoryId());

        $rm_category->delete();
        $object = $objects->getWithCurrentRent($oid);
        $this->assertNull($object->getCategoryId());

        //clone
        $object->clone();
        $clone_id = $object->getId();
        $this->assertNotEquals($oid, $clone_id);
        $this->assertSame('An object (edited)', $object->getName());

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb, $oid);
        $object->delete();
        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb, $clone_id);
        $object->delete();
    }

    /**
     * Create few categories
     */
    private function createCategories(): void
    {
        $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);

        $category->setName('Active test category')->setRentDays(7);
        $category->setActive(active: true);

        $category->store();
        $this->active_category_id = $category->getId();
        $this->assertGreaterThan(0, $this->active_category_id);

        $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);

        $category->setName('Inactive test category');
        $category->setActive(active: false);

        $category->store();
        $this->inactive_category_id = $category->getId();
        $this->assertGreaterThan(0, $this->inactive_category_id);
    }

    /**
     * Test description is sanitized
     */
    public function testDescriptionHtml(): void
    {
        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setDescription('A & B');
        $this->assertSame('A &amp; B', $object->getDescriptionHtml());

        $description = '<p>Nice <strong>object</strong></p><script>alert("description")</script>';
        $object->setDescription($description);
        $this->assertSame($description, $object->getDescription());
        $this->assertSame('<p>Nice <strong>object</strong></p>', $object->getDescriptionHtml());
    }

    /**
     * Test a description written with the HTML editor is stored whole
     */
    public function testLongDescription(): void
    {
        $description = str_repeat('<p>A <strong>long</strong> description, with <em>markup</em>.</p>', 20);
        $this->assertGreaterThan(500, mb_strlen($description));

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName('An object');
        $object->setDescription($description);
        $object->setActive(active: true);
        $object->store();

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb, $object->getId());
        $this->assertSame($description, $object->getDescription());
    }
}
