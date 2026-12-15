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
 * Categories tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Objects extends GaletteTestCase
{
    protected int $seed = 20240526224135;
    protected bool $load_plugins = true;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendObject::TABLE);
        $this->zdb->execute($delete);

        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendCategory::TABLE);
        $this->zdb->execute($delete);

        parent::tearDown();
    }

    /**
     * Test getList
     */
    public function testGetList(): void
    {
        $objects = new \GaletteObjectsLend\Repository\Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login
        );

        $rs_list = $objects->getList();
        $this->assertInstanceOf(\Laminas\Db\ResultSet\ResultSet::class, $rs_list);
        $this->assertSame(0, $rs_list->count());
        $this->assertSame([], $objects->getList(as_objects: true));
        $this->assertNull($objects->getCount());

        $this->assertSame([], $objects->getObjectsList(as_objects: true));
        $this->assertSame(0, $objects->getCount());

        $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);
        $category->setName('First category');
        $category->setActive(active: true);
        $category->store();
        $first_category_id = $category->getId();
        $this->assertGreaterThan(0, $first_category_id);

        $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);
        $category->setName('Second category');
        $category->setActive(active: true);
        $category->store();
        $second_category_id = $category->getId();
        $this->assertGreaterThan(0, $second_category_id);

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName('First object');
        $object->setCategoryId($first_category_id);
        $object->setActive(active: true);
        $object->store();
        $first_object_id = $object->getId();

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName('Second object');
        $object->setDescription('First description');
        $object->setCategoryId($first_category_id);
        $object->setActive(active: true);
        $object->store();
        $second_object_id = $object->getId();

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName('Third object');
        $object->setCategoryId($second_category_id);
        $object->setActive(active: true);
        $object->store();
        $third_object_id = $object->getId();

        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName('Fourth object');
        $object->setSerialNumber('GGABCDEXX');
        $object->setDimension('210x297');
        $object->setActive(active: false);
        $object->store();
        //ids are not reset between tests, a hardcoded one may exist
        $missing_id = $object->getId() + 1;

        $filters = new \GaletteObjectsLend\Filters\ObjectsList($this->preferences);
        $objects = new \GaletteObjectsLend\Repository\Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );

        $this->assertCount(4, $objects->getObjectsList(as_objects: true));
        $this->assertSame(4, $objects->getCount());

        $selected = [
            $first_object_id,
            $third_object_id
        ];
        $filters->selected = $selected;
        $this->assertCount(2, $objects->getObjectsList(as_objects: true));
        $this->assertSame(2, $objects->getCount());

        $filters->reinit();
        $filters->active_filter = \GaletteObjectsLend\Repository\Objects::ACTIVE_OBJECTS;
        $this->assertCount(3, $objects->getObjectsList(as_objects: true));
        $this->assertSame(3, $objects->getCount());

        $filters->active_filter = \GaletteObjectsLend\Repository\Objects::INACTIVE_OBJECTS;
        $this->assertCount(1, $objects->getObjectsList(as_objects: true));
        $this->assertSame(1, $objects->getCount());

        $filters->reinit();
        $filters->category_filter = -1;
        $this->assertCount(1, $objects->getObjectsList(as_objects: true));
        $this->assertSame(1, $objects->getCount());

        $filters->category_filter = $first_category_id;
        $this->assertCount(2, $objects->getObjectsList(as_objects: true));
        $this->assertSame(2, $objects->getCount());

        $filters->category_filter = $second_category_id;
        $this->assertCount(1, $objects->getObjectsList(as_objects: true));
        $this->assertSame(1, $objects->getCount());

        $filters->reinit();
        $filters->filter_str = 'OBJECT';
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));
        $this->assertSame(4, $objects->getCount());

        $filters->filter_str = 'first';
        $this->assertCount(2, $objects->getObjectsList(as_objects: true));
        $this->assertSame(2, $objects->getCount());

        $filters->field_filter = \GaletteObjectsLend\Repository\Objects::FILTER_ID;
        $filters->filter_str = (string)$third_object_id;
        $this->assertCount(1, $objects->getObjectsList(as_objects: true));
        $this->assertSame(1, $objects->getCount());

        $filters->filter_str = (string)$missing_id;
        $this->assertCount(0, $objects->getObjectsList(as_objects: true));
        $this->assertSame(0, $objects->getCount());

        $filters->field_filter = \GaletteObjectsLend\Repository\Objects::FILTER_SERIAL;
        $filters->filter_str = 'ABCDE';
        $this->assertCount(1, $objects->getObjectsList(as_objects: true));
        $this->assertSame(1, $objects->getCount());

        $filters->field_filter = \GaletteObjectsLend\Repository\Objects::FILTER_DIM;
        $filters->filter_str = '297';
        $this->assertCount(1, $objects->getObjectsList(as_objects: true));
        $this->assertSame(1, $objects->getCount());

        //quick test ordering
        $filters->reinit();

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_NAME;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_SERIAL;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_PRICE;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_RENTPRICE;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_WEIGHT;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_LOCATION;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_BDATE;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_FDATE;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_MEMBER;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_CATEGORY;
        $this->assertCount(4, $objects->getObjectsList(as_objects: true));

        $objects->removeObjects([$first_object_id, $second_object_id, $third_object_id]);
        $this->assertCount(1, $objects->getObjectsList(as_objects: true));
    }

    /**
     * Objects of homonymous categories are not mixed when ordered by category
     */
    public function testOrderByHomonymousCategories(): void
    {
        $category_ids = [];
        foreach ([1, 2] as $i) {
            $category = new \GaletteObjectsLend\Entity\LendCategory($this->zdb);
            $category->setName('Same name');
            $category->setActive(active: true);
            $category->store();
            $category_ids[] = $category->getId();
        }

        //stored alternately, so that an order on the name alone may mix them
        foreach ([0, 1, 0, 1, 0, 1] as $i => $index) {
            $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
            $object->setName('Object ' . $i);
            $object->setCategoryId($category_ids[$index]);
            $object->setActive(active: true);
            $object->store();
        }

        $filters = new \GaletteObjectsLend\Filters\ObjectsList($this->preferences);
        $filters->orderby = \GaletteObjectsLend\Repository\Objects::ORDERBY_CATEGORY;
        $objects = new \GaletteObjectsLend\Repository\Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );
        $list = $objects->getObjectsList(as_objects: true, count: true, limit: false);
        $this->assertCount(6, $list);

        $sequence = array_map(fn($object) => $object->getCategoryId(), $list);
        $changes = 0;
        for ($i = 1; $i < count($sequence); $i++) {
            if ($sequence[$i] !== $sequence[$i - 1]) {
                $changes++;
            }
        }
        $this->assertSame(1, $changes, 'Categories order: ' . implode(', ', $sequence));
    }

    /**
     * Optional fields are filled when one object at least has a value
     */
    public function testGetFilledFields(): void
    {
        $empty = [
            'picture' => false,
            'serial' => false,
            'price' => false,
            'rent_price' => false,
            'dimension' => false,
            'weight' => false,
            'location' => false,
            'date_forecast' => false,
        ];
        $this->assertSame($empty, \GaletteObjectsLend\Repository\Objects::getFilledFields([]));

        $bare = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $bare->setName('Bare');
        $this->assertSame($empty, \GaletteObjectsLend\Repository\Objects::getFilledFields([$bare]));

        $filled = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $filled
            ->setName('Filled')
            ->setSerialNumber('SN-1')
            ->setRentPrice(2.5)
            ->setWeight(1.2);
        $this->assertSame(
            array_merge($empty, ['serial' => true, 'rent_price' => true, 'weight' => true]),
            \GaletteObjectsLend\Repository\Objects::getFilledFields([$bare, $filled])
        );
    }
}
