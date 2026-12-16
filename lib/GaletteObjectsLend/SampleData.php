<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend;

use Galette\Core\Db;
use Galette\Entity\Adherent;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Entity\LendLocation;
use Throwable;

/**
 * Sample data: categories, locations, objects and their rents history
 *
 * Data live in `scripts/sample-data.json`. Dates there are days relative to
 * the import, so a history loaded today reads as recent. A rent without end
 * is the object current one.
 *
 * Categories and locations are looked up by name and created if missing. Rents
 * are given to existing members, picked by their position in the list passed
 * in; with no members, there are no rents.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @phpstan-type Rent array{member: int, begin: int, end?: int, forecast?: int, comment?: string, reserved?: bool}
 * @phpstan-type Item array{
 *     name: string,
 *     description: string,
 *     serial: string,
 *     price: float|int,
 *     rent_price: float|int,
 *     deposit?: float|int,
 *     per_day: bool,
 *     dimension: string,
 *     weight: float|int,
 *     category: ?string,
 *     active: bool,
 *     location: ?string,
 *     maintenance?: bool,
 *     rents: list<Rent>
 * }
 */
final class SampleData
{
    public const string FILE = __DIR__ . '/../../scripts/sample-data.json';

    /** @var array<string, int> Category key => id */
    private array $categories = [];
    /** @var array<string, int> Location key => id */
    private array $locations = [];

    /**
     * Constructor
     *
     * @param Db     $zdb  Database instance
     * @param string $file Data file
     */
    public function __construct(private readonly Db $zdb, private readonly string $file = self::FILE)
    {
    }

    /**
     * Does the catalog already hold objects?
     *
     * Sample data are meant for an empty catalog; loading them twice would
     * duplicate every object.
     */
    public function hasObjects(): bool
    {
        $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE);
        $select->limit(1);
        return $this->zdb->execute($select)->count() > 0;
    }

    /**
     * Get active members ids, as sample data would pick them
     *
     * @param int $limit Maximum number of members
     *
     * @return list<int>
     */
    public function getMembers(int $limit = 10): array
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK])
            ->where(['activite_adh' => true])
            ->order(Adherent::PK)
            ->limit($limit);

        $ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $ids[] = (int)$row[Adherent::PK];
        }
        return $ids;
    }

    /**
     * Load sample data, in a single transaction
     *
     * @param list<int> $members Members to give rents to
     *
     * @return array{categories: int, locations: int, objects: int, rents: int} What was created
     */
    public function load(array $members): array
    {
        $data = $this->read();
        $created = ['categories' => 0, 'locations' => 0, 'objects' => 0, 'rents' => 0];

        $need_transaction = !$this->zdb->inTransaction();
        try {
            if ($need_transaction) {
                $this->zdb->beginTransaction();
            }

            foreach ($data['categories'] as $category) {
                $created['categories'] += (int)$this->addCategory($category);
            }
            foreach ($data['locations'] as $location) {
                $created['locations'] += (int)$this->addLocation($location);
            }
            foreach ($data['objects'] as $item) {
                $created['rents'] += $this->addObject($item, $members);
                ++$created['objects'];
            }

            if ($need_transaction) {
                $this->zdb->commit();
            }
        } catch (Throwable $e) {
            if ($need_transaction) {
                $this->zdb->rollback();
            }
            throw $e;
        }

        return $created;
    }

    /**
     * Remove sample data, in a single transaction
     *
     * Objects are found by their serial number, with their rents. Categories
     * and locations are found by name, and only removed when nothing else uses
     * them.
     *
     * @return array{categories: int, locations: int, objects: int, rents: int} What was removed
     */
    public function remove(): array
    {
        $data = $this->read();
        $removed = ['categories' => 0, 'locations' => 0, 'objects' => 0, 'rents' => 0];

        $need_transaction = !$this->zdb->inTransaction();
        try {
            if ($need_transaction) {
                $this->zdb->beginTransaction();
            }

            $select = $this->zdb->select(LEND_PREFIX . LendObject::TABLE)
                ->columns([LendObject::PK]);
            $select->where->in('serial_number', array_column($data['objects'], 'serial'));
            $objects = [];
            foreach ($this->zdb->execute($select) as $row) {
                $objects[] = (int)$row[LendObject::PK];
            }

            if ($objects !== []) {
                //objects and rents reference each other: drop current rent first
                $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
                    ->set([LendRent::PK => null]);
                $update->where->in(LendObject::PK, $objects);
                $this->zdb->execute($update);

                $delete = $this->zdb->delete(LEND_PREFIX . LendRent::TABLE);
                $delete->where->in(LendObject::PK, $objects);
                $removed['rents'] = $this->zdb->execute($delete)->getAffectedRows();

                $delete = $this->zdb->delete(LEND_PREFIX . LendObject::TABLE);
                $delete->where->in(LendObject::PK, $objects);
                $removed['objects'] = $this->zdb->execute($delete)->getAffectedRows();
            }

            $removed['categories'] = $this->removeUnused(
                table: LEND_PREFIX . LendCategory::TABLE,
                pk: LendCategory::PK,
                column: 'name',
                names: array_column($data['categories'], 'name'),
                referencer: LEND_PREFIX . LendObject::TABLE
            );
            $removed['locations'] = $this->removeUnused(
                table: LEND_PREFIX . LendLocation::TABLE,
                pk: LendLocation::PK,
                column: 'name',
                names: array_column($data['locations'], 'name'),
                referencer: LEND_PREFIX . LendObject::TABLE
            );

            if ($need_transaction) {
                $this->zdb->commit();
            }
        } catch (Throwable $e) {
            if ($need_transaction) {
                $this->zdb->rollback();
            }
            throw $e;
        }

        return $removed;
    }

    /**
     * Remove named rows nothing references anymore
     *
     * @param string       $table      Table name
     * @param string       $pk         Primary key, also the referencing column
     * @param string       $column     Name column
     * @param list<string> $names      Names to remove
     * @param string       $referencer Table referencing rows
     *
     * @return int Number of removed rows
     */
    private function removeUnused(string $table, string $pk, string $column, array $names, string $referencer): int
    {
        $select = $this->zdb->select($referencer)
            ->columns([$pk])
            ->quantifier('DISTINCT');
        $select->where->isNotNull($pk);
        $used = [];
        foreach ($this->zdb->execute($select) as $row) {
            $used[] = (int)$row->{$pk};
        }

        $delete = $this->zdb->delete($table);
        $delete->where->in($column, $names);
        if ($used !== []) {
            $delete->where->notIn($pk, $used);
        }
        return $this->zdb->execute($delete)->getAffectedRows();
    }

    /**
     * Read and check data file
     *
     * @return array{
     *     categories: list<array{key: string, name: string, active: bool, days?: int}>,
     *     locations: list<array{key: string, name: string, active: bool}>,
     *     objects: list<Item>
     * }
     */
    private function read(): array
    {
        $contents = file_get_contents($this->file);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Unable to read sample data file %s', $this->file));
        }
        $data = json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || !isset($data['categories'], $data['locations'], $data['objects'])) {
            throw new \RuntimeException(sprintf('Invalid sample data file %s', $this->file));
        }
        return $data;
    }

    /**
     * Get category, create it if missing
     *
     * @param array{key: string, name: string, active: bool, days?: int} $data Category data
     *
     * @return bool Whether it has been created
     */
    private function addCategory(array $data): bool
    {
        $select = $this->zdb->select(LEND_PREFIX . LendCategory::TABLE)
            ->where(['name' => $data['name']])
            ->limit(1);
        $row = $this->zdb->execute($select)->current();
        if ($row) {
            $this->categories[$data['key']] = (int)$row[LendCategory::PK];
            return false;
        }

        $category = new LendCategory($this->zdb);
        $category->setName($data['name'])->setActive($data['active'])->setRentDays($data['days'] ?? null);
        $category->store();
        $this->categories[$data['key']] = (int)$category->getId();
        return true;
    }

    /**
     * Get location, create it if missing
     *
     * @param array{key: string, name: string, active: bool} $data Location data
     *
     * @return bool Whether it has been created
     */
    private function addLocation(array $data): bool
    {
        $select = $this->zdb->select(LEND_PREFIX . LendLocation::TABLE)
            ->where(['name' => $data['name']])
            ->limit(1);
        $row = $this->zdb->execute($select)->current();
        if ($row) {
            $this->locations[$data['key']] = (int)$row[LendLocation::PK];
            return false;
        }

        $location = new LendLocation($this->zdb);
        $location->setName($data['name'])->setActive($data['active']);
        $location->store();
        $this->locations[$data['key']] = (int)$location->getId();
        return true;
    }

    /**
     * Create object, its rents, and set the last one as current
     *
     * @param Item      $data    Object data
     * @param list<int> $members Members to give rents to
     *
     * @return int Number of rents created
     */
    private function addObject(array $data, array $members): int
    {
        $object = new LendObject($this->zdb);
        $object
            ->setName($data['name'])
            ->setDescription($data['description'])
            ->setSerialNumber($data['serial'])
            ->setPrice((float)$data['price'])
            ->setRentPrice((float)$data['rent_price'])
            ->setDeposit((float)($data['deposit'] ?? 0))
            ->setPricePerDay($data['per_day'])
            ->setDimension($data['dimension'])
            ->setWeight((float)$data['weight'])
            ->setActive($data['active'])
            ->setCategoryId($data['category'] !== null ? $this->categories[$data['category']] : null)
            ->setLocationId($data['location'] !== null ? $this->locations[$data['location']] : null)
            ->setInMaintenance($data['maintenance'] ?? false);
        $object->store();
        $object_id = (int)$object->getId();

        if ($members === []) {
            return 0;
        }

        $current = null;
        foreach ($data['rents'] as $entry) {
            $rent = new LendRent($this->zdb);
            $rent
                ->setObjectId($object_id)
                ->setAdherentId($this->getMember($entry['member'], $members))
                ->setComments($entry['comment'] ?? '')
                ->setDateBegin($this->getDate($entry['begin']));
            if (isset($entry['forecast'])) {
                $rent->setDateForecast(substr($this->getDate($entry['forecast']), 0, 10));
            }
            if ($entry['reserved'] ?? false) {
                $rent
                    ->setState(LendRent::STATE_RESERVED)
                    ->setDateBegin(substr($this->getDate($entry['begin']), 0, 10) . ' 00:00:00');
            } elseif (isset($entry['end'])) {
                $rent->setDateEnd($this->getDate($entry['end']));
            } else {
                $current = $rent;
            }
            $rent->store();
        }

        if ($current !== null) {
            $update = $this->zdb->update(LEND_PREFIX . LendObject::TABLE)
                ->set([LendRent::PK => $current->getId()])
                ->where([LendObject::PK => $object_id]);
            $this->zdb->execute($update);
        }

        return count($data['rents']);
    }

    /**
     * Get member for a rent
     *
     * @param int                 $position Member position in sample data
     * @param non-empty-list<int> $members  Available members
     */
    private function getMember(int $position, array $members): int
    {
        return $members[$position % count($members)];
    }

    /**
     * Get date from a number of days relative to today
     *
     * @param int $days Days, negative in the past
     */
    private function getDate(int $days): string
    {
        return (new \DateTimeImmutable())->modify(sprintf('%+d days', $days))->format('Y-m-d H:i:s');
    }
}
