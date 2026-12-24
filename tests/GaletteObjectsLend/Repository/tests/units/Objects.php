<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Repository\tests\units;

use Galette\Tests\GaletteTestCase;
use Safe\DateTime;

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
        $update = $this->zdb->update(LEND_PREFIX . \GaletteObjectsLend\Entity\LendObject::TABLE)
            ->set([\GaletteObjectsLend\Entity\LendRent::PK => null]);
        $this->zdb->execute($update);
        $delete = $this->zdb->delete(LEND_PREFIX . \GaletteObjectsLend\Entity\LendRent::TABLE);
        $this->zdb->execute($delete);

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
     * Only valid identifiers are considered on removal
     */
    public function testRemoveObjectsSelection(): void
    {
        $ids = [];
        foreach (['First', 'Second'] as $name) {
            $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
            $object->setName($name);
            $object->store();
            $ids[] = $object->getId();
        }

        $objects = new \GaletteObjectsLend\Repository\Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login
        );

        //nothing valid, nothing removed
        $objects->removeObjects([]);
        $objects->removeObjects([[(string)$ids[0]], null, 'abc', 0]);
        $this->assertCount(2, $objects->getList());

        $objects->removeObjects([(string)$ids[0], [(string)$ids[1]]]);
        $list = $objects->getList(as_objects: true);
        $this->assertCount(1, $list);
        $this->assertSame($ids[1], reset($list)->getId());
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
     * Store an object, borrowed until given day when there is one
     *
     * @param string  $name      Name
     * @param ?string $forecast  Expected return day, relative to today
     * @param bool    $in_repair In maintenance
     */
    private function storeObject(string $name, ?string $forecast = null, bool $in_repair = false): int
    {
        $object = new \GaletteObjectsLend\Entity\LendObject($this->zdb);
        $object->setName($name);
        $object->setActive(active: true);
        $object->setInMaintenance($in_repair);
        $object->store();

        if ($forecast !== null) {
            $rent = new \GaletteObjectsLend\Entity\LendRent($this->zdb);
            $rent->setObjectId($object->getId());
            $rent->setAdherentId($this->getMemberOne()->id);
            $rent->setDateBegin((new DateTime('-10 days'))->format('Y-m-d H:i:s'));
            $rent->setDateForecast((new DateTime($forecast))->format('Y-m-d'));
            $rent->store();
            $update = $this->zdb->update(LEND_PREFIX . \GaletteObjectsLend\Entity\LendObject::TABLE)
                ->set([\GaletteObjectsLend\Entity\LendRent::PK => $rent->getId()])
                ->where([\GaletteObjectsLend\Entity\LendObject::PK => $object->getId()]);
            $this->zdb->execute($update);
        }
        return $object->getId();
    }

    /**
     * Filter on availability, count overdue objects
     */
    public function testAvailability(): void
    {
        $available = $this->storeObject('Available');
        $repair = $this->storeObject('In repair', in_repair: true);
        $tomorrow = $this->storeObject('Back tomorrow', forecast: '+1 day');
        $today = $this->storeObject('Back today', forecast: 'today');
        $late = $this->storeObject('Late', forecast: '-3 days');

        $filters = new \GaletteObjectsLend\Filters\ObjectsList($this->preferences);
        $objects = new \GaletteObjectsLend\Repository\Objects(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );
        $ids = function () use ($objects): array {
            $list = array_map(fn($object) => $object->getId(), $objects->getObjectsList(as_objects: true));
            sort($list);
            return $list;
        };

        $this->assertSame([$available, $repair, $tomorrow, $today, $late], $ids());
        $this->assertSame(1, $objects->countOverdue());

        $filters->availability_filter = \GaletteObjectsLend\Repository\Objects::AVAILABILITY_AVAILABLE;
        $this->assertSame([$available], $ids());
        $filters->availability_filter = \GaletteObjectsLend\Repository\Objects::AVAILABILITY_BORROWED;
        $this->assertSame([$tomorrow, $today, $late], $ids());
        //expected return day is still a borrow day
        $filters->availability_filter = \GaletteObjectsLend\Repository\Objects::AVAILABILITY_OVERDUE;
        $this->assertSame([$late], $ids());
        $filters->availability_filter = \GaletteObjectsLend\Repository\Objects::AVAILABILITY_MAINTENANCE;
        $this->assertSame([$repair], $ids());

        //availability combines with other criteria
        $filters->filter_str = 'Available';
        $this->assertSame([], $ids());

        $filters->reinit();
        $this->assertNull($filters->availability_filter);

        $by_id = [];
        foreach ($objects->getObjectsList(as_objects: true) as $object) {
            $by_id[$object->getId()] = $object->isOverdue();
        }
        ksort($by_id);
        $this->assertSame(
            [$available => false, $repair => false, $tomorrow => false, $today => false, $late => true],
            $by_id
        );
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
