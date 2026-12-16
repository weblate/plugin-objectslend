<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\tests\units;

use Galette\Tests\GaletteTestCase;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Repository\Rents;

/**
 * Sample data tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SampleData extends GaletteTestCase
{
    protected int $seed = 20260924143015;
    protected bool $load_plugins = true;

    /**
     * Set up tests: sample data need an empty catalog
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->emptyCatalog();
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->emptyCatalog();
        parent::tearDown();
    }

    /**
     * Remove objects, rents, categories and locations
     */
    private function emptyCatalog(): void
    {
        $this->zdb->execute($this->zdb->update(LEND_PREFIX . LendObject::TABLE)->set([LendRent::PK => null]));
        foreach ([LendRent::TABLE, LendObject::TABLE, LendCategory::TABLE, LendLocation::TABLE] as $table) {
            $this->zdb->execute($this->zdb->delete(LEND_PREFIX . $table));
        }
    }

    /**
     * Count rows of a plugin table
     *
     * @param string $table Table name, without prefixes
     */
    private function countRows(string $table): int
    {
        return $this->zdb->execute($this->zdb->select(LEND_PREFIX . $table))->count();
    }

    /**
     * Load sample data
     */
    public function testLoad(): void
    {
        $data = json_decode(
            (string)file_get_contents(\GaletteObjectsLend\SampleData::FILE),
            associative: true,
            flags: JSON_THROW_ON_ERROR
        );
        $this->assertIsArray($data);

        //an existing category is reused
        $category = new LendCategory($this->zdb);
        $category->setName($data['categories'][0]['name'])->setActive(active: true);
        $category->store();

        $member = $this->getMemberOne();
        $sample = new \GaletteObjectsLend\SampleData($this->zdb);
        $this->assertFalse($sample->hasObjects());

        $created = $sample->load([(int)$member->id]);
        $this->assertTrue($sample->hasObjects());

        $nb_rents = array_sum(array_map(fn($o) => count($o['rents']), $data['objects']));
        $this->assertSame(
            [
                'categories' => count($data['categories']) - 1,
                'locations' => count($data['locations']),
                'objects' => count($data['objects']),
                'rents' => $nb_rents
            ],
            $created
        );
        $this->assertSame(count($data['categories']), $this->countRows(LendCategory::TABLE));
        $this->assertSame(count($data['objects']), $this->countRows(LendObject::TABLE));
        $this->assertSame($nb_rents, $this->countRows(LendRent::TABLE));

        //a rent left open is the object current one, objects without are available
        $rents_repo = new Rents($this->zdb);
        $lent = 0;
        foreach ($this->zdb->execute($this->zdb->select(LEND_PREFIX . LendObject::TABLE)) as $row) {
            $rents = $rents_repo->getForObject((int)$row['object_id']);
            $open = array_values(array_filter($rents, fn(LendRent $rent) => $rent->getState() === LendRent::STATE_ONGOING));
            if ($row['rent_id'] === null) {
                $this->assertCount(0, $open, $row['name']);
                continue;
            }
            ++$lent;
            $this->assertCount(1, $open, $row['name']);
            $this->assertSame((int)$row['rent_id'], $open[0]->getId());
        }
        $this->assertGreaterThan(0, $lent);

        //some ask for a deposit
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE);
        $select->where->greaterThan('deposit', 0);
        $this->assertCount(3, $this->zdb->execute($select));

        //some are reserved for later, past ones were returned
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE)->where(['state' => LendRent::STATE_RESERVED]);
        $this->assertCount(2, $this->zdb->execute($select));
        $select = $this->zdb->select(LEND_PREFIX . LendRent::TABLE)->where(['state' => LendRent::STATE_RETURNED]);
        $this->assertGreaterThan(0, $this->zdb->execute($select)->count());

        //some objects are in maintenance, stored somewhere
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE)->where(['in_maintenance' => true]);
        $this->assertGreaterThan(0, $this->zdb->execute($select)->count());
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE);
        $select->where->isNotNull(LendLocation::PK);
        $this->assertGreaterThan(0, $this->zdb->execute($select)->count());

        //rents are given to the only member available
        foreach ($this->zdb->execute($this->zdb->select(LEND_PREFIX . LendRent::TABLE)) as $row) {
            $this->assertSame((int)$member->id, (int)$row['adherent_id']);
        }
    }

    /**
     * Remove sample data, keeping what is not part of it
     */
    public function testRemove(): void
    {
        $data = json_decode(
            (string)file_get_contents(\GaletteObjectsLend\SampleData::FILE),
            associative: true,
            flags: JSON_THROW_ON_ERROR
        );
        $this->assertIsArray($data);

        $sample = new \GaletteObjectsLend\SampleData($this->zdb);
        $created = $sample->load([(int)$this->getMemberOne()->id]);

        //an object of the user, in a sample category and location, and rented
        $select = $this->zdb->select(LEND_PREFIX . LendCategory::TABLE)
            ->where(['name' => $data['categories'][0]['name']]);
        $category_id = (int)$this->zdb->execute($select)->current()[LendCategory::PK];
        $select = $this->zdb->select(LEND_PREFIX . LendLocation::TABLE)
            ->where(['name' => $data['locations'][0]['name']]);
        $location_id = (int)$this->zdb->execute($select)->current()[LendLocation::PK];

        $object = new LendObject($this->zdb);
        $object->setName('User object')->setSerialNumber('USER-001')->setCategoryId($category_id)->setLocationId($location_id);
        $object->store();
        $rent = new LendRent($this->zdb);
        $rent->setObjectId((int)$object->getId())->setAdherentId((int)$this->getMemberOne()->id)->setComments('');
        $rent->store();

        $removed = $sample->remove();
        $this->assertSame(
            [
                'categories' => $created['categories'] - 1,
                'locations' => $created['locations'] - 1,
                'objects' => $created['objects'],
                'rents' => $created['rents']
            ],
            $removed
        );
        $this->assertSame(1, $this->countRows(LendObject::TABLE));
        $this->assertSame(1, $this->countRows(LendRent::TABLE));
        $this->assertSame(1, $this->countRows(LendCategory::TABLE));
        $this->assertSame(1, $this->countRows(LendLocation::TABLE));

        //nothing left to remove
        $this->assertSame(
            ['categories' => 0, 'locations' => 0, 'objects' => 0, 'rents' => 0],
            $sample->remove()
        );
    }

    /**
     * No rents without members: every object is available
     */
    public function testLoadWithoutMembers(): void
    {
        $created = (new \GaletteObjectsLend\SampleData($this->zdb))->load([]);
        $this->assertSame(0, $created['rents']);
        $this->assertSame(0, $this->countRows(LendRent::TABLE));
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE);
        $select->where->isNotNull(LendRent::PK);
        $this->assertCount(0, $this->zdb->execute($select));
    }

    /**
     * Nothing is kept when loading fails
     */
    public function testInvalidFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'lend');
        file_put_contents($file, '{"categories": []}');
        try {
            $this->expectException(\RuntimeException::class);
            (new \GaletteObjectsLend\SampleData($this->zdb, $file))->load([]);
        } finally {
            unlink($file);
        }
    }
}
