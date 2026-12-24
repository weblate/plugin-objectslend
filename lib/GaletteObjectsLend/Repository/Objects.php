<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Repository;

use Analog\Analog;
use ArrayObject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Entity\LendRent;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Entity\ObjectGallery;
use GaletteObjectsLend\Entity\ObjectPicture;
use GaletteObjectsLend\Filters\ObjectsList;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;

/**
 * Objects list
 *
 * @author Mélissa Djebel <melissa.djebel@gmx.net>
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @extends AbstractRepository<LendObject>
 */
class Objects extends AbstractRepository
{
    public const string TABLE = LendObject::TABLE;
    public const string PK = LendObject::PK;
    protected const string ALIAS = 'o';

    public const int ALL_OBJECTS = self::ALL;
    public const int ACTIVE_OBJECTS = self::ACTIVE;
    public const int INACTIVE_OBJECTS = self::INACTIVE;

    public const int FILTER_NAME = 0;
    public const int FILTER_SERIAL = 1;
    public const int FILTER_DIM = 2;
    public const int FILTER_ID = 3;

    public const int ORDERBY_NAME = 0;
    public const int ORDERBY_SERIAL = 1;
    public const int ORDERBY_PRICE = 2;
    public const int ORDERBY_RENTPRICE = 3;
    public const int ORDERBY_WEIGHT = 4;
    public const int ORDERBY_LOCATION = 5;
    public const int ORDERBY_BDATE = 6;
    public const int ORDERBY_FDATE = 7;
    public const int ORDERBY_MEMBER = 8;
    public const int ORDERBY_CATEGORY = 9;

    public const int AVAILABILITY_AVAILABLE = 1;
    public const int AVAILABILITY_BORROWED = 2;
    public const int AVAILABILITY_OVERDUE = 3;
    public const int AVAILABILITY_MAINTENANCE = 4;

    /** @var ObjectsList */
    protected \Galette\Core\Pagination $filters;

    /**
     * Default constructor
     *
     * @param Db           $zdb         Database instance
     * @param Preferences  $preferences Preferences instance
     * @param Login        $login       Logged in instance
     * @param ?ObjectsList $filters     Filtering
     */
    public function __construct(
        Db $zdb,
        Preferences $preferences,
        Login $login,
        ?ObjectsList $filters = null
    ) {
        parent::__construct(
            zdb: $zdb,
            preferences: $preferences,
            login: $login,
            entity: 'LendObject',
            filters: $filters ?? new ObjectsList($preferences)
        );
    }

    /**
     * Tell which optional fields at least one of the objects fills
     *
     * A list shows a column only when one of its rows has something to put in it.
     *
     * @param array<LendObject> $objects Objects
     *
     * @return array<string, bool>
     */
    public static function getFilledFields(array $objects): array
    {
        $filled = [
            'picture' => false,
            'serial' => false,
            'price' => false,
            'rent_price' => false,
            'dimension' => false,
            'weight' => false,
            'location' => false,
            'date_forecast' => false,
        ];

        foreach ($objects as $object) {
            $filled['picture'] = $filled['picture'] || $object->getPicture()->hasPicture();
            $filled['serial'] = $filled['serial'] || $object->getSerialNumber() !== '';
            $filled['price'] = $filled['price'] || $object->getPrice() > 0;
            $filled['rent_price'] = $filled['rent_price'] || $object->getRentPrice() > 0 || $object->getDeposit() > 0;
            $filled['dimension'] = $filled['dimension'] || $object->getDimension() !== '';
            $filled['weight'] = $filled['weight'] || $object->getWeight() > 0;
            $filled['location'] = $filled['location'] || $object->getLocationName() !== null;
            $filled['date_forecast'] = $filled['date_forecast'] || $object->getDateForecast() !== '';
        }

        return $filled;
    }

    /**
     * Get objects list
     *
     * @param bool $as_objects return the results as an array of Object object.
     * @param bool $count      true if we want to count rows
     * @param bool $limit      true if we want records pagination
     *
     * @return ($as_objects is true ? LendObject[] : ResultSet)
     */
    public function getObjectsList(bool $as_objects = false, bool $count = true, bool $limit = true): array|ResultSet
    {
        return $this->fetchList($as_objects, $count, $limit);
    }

    /**
     * Get whole objects list
     *
     * @param bool $as_objects return the results as an array of Object object.
     *
     * @return ($as_objects is true ? LendObject[] : ResultSet)
     */
    public function getList(bool $as_objects = false): array|ResultSet
    {
        return $this->fetchList($as_objects, count: false, limit: false);
    }

    /**
     * Keep only valid identifiers from a selection
     *
     * @param array<mixed> $ids Selected identifiers
     *
     * @return list<int>
     */
    public static function filterIds(array $ids): array
    {
        $ids = array_map(intval(...), array_filter($ids, is_scalar(...)));
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }

    /**
     * Remove specified objects, and their full history
     *
     * @param array<mixed> $ids Objects identifiers to delete, invalid ones are ignored
     */
    public function removeObjects(array $ids): void
    {
        $ids = self::filterIds($ids);
        if ($ids === []) {
            return;
        }

        $need_transaction = !$this->zdb->inTransaction();
        try {
            if ($need_transaction) {
                $this->zdb->beginTransaction();
            }

            $pictures = [];
            $galleries = [];
            foreach ($ids as $id) {
                $picture = new ObjectPicture($id);
                if ($picture->hasPicture()) {
                    $pictures[$id] = $picture;
                }
                $gallery = new ObjectGallery($id);
                if ($gallery->count() > 0) {
                    $galleries[$id] = $gallery;
                }
            }
            //a rolled back transaction cannot restore files: remove them once changes are committed,
            //unless the transaction belongs to the caller
            if (!$need_transaction) {
                $this->removePictures($pictures, $galleries);
            }

            $update = $this->zdb->update(LEND_PREFIX . self::TABLE);
            $update->set(['rent_id' => null]);
            $update->where->in(self::PK, $ids);
            $this->zdb->execute($update);

            $delete = $this->zdb->delete(LEND_PREFIX . LendRent::TABLE);
            $delete->where->in(self::PK, $ids);
            $this->zdb->execute($delete);

            $delete = $this->zdb->delete(LEND_PREFIX . self::TABLE);
            $delete->where->in(self::PK, $ids);
            $this->zdb->execute($delete);

            if ($need_transaction) {
                $this->zdb->commit();
                $this->removePictures($pictures, $galleries);
            }
        } catch (\Throwable $e) {
            if ($need_transaction && $this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }
            throw $e;
        }
    }

    /**
     * Remove objects pictures files
     *
     * @param array<int, ObjectPicture> $pictures  Main pictures, by object id
     * @param array<int, ObjectGallery> $galleries Other photos, by object id
     */
    private function removePictures(array $pictures, array $galleries): void
    {
        foreach ($pictures as $id => $picture) {
            if (!$picture->delete()) {
                Analog::log('Unable to remove picture for object #' . $id, Analog::ERROR);
            }
        }
        foreach ($galleries as $id => $gallery) {
            if (!$gallery->removeAll()) {
                Analog::log('Unable to remove other photos for object #' . $id, Analog::ERROR);
            }
        }
    }

    /**
     * Builds the SELECT statement for objects with their current rent, category and location
     */
    private function buildBaseSelect(): Select
    {
        $select = $this->zdb->select(LEND_PREFIX . self::TABLE, 'o');

        $select->join(
            name: ['r' => PREFIX_DB . LEND_PREFIX . LendRent::TABLE],
            on: 'o.' . LendRent::PK . '=r.' . LendRent::PK,
            columns: ['date_begin', 'date_forecast', 'date_end', 'comments'],
            type: $select::JOIN_LEFT
        );

        $select->join(
            name: ['l' => PREFIX_DB . LEND_PREFIX . LendLocation::TABLE],
            on: 'o.' . LendLocation::PK . '=l.' . LendLocation::PK,
            columns: ['location_name' => 'name'],
            type: $select::JOIN_LEFT
        );

        $select->join(
            name: ['a' => PREFIX_DB . Adherent::TABLE],
            on: 'r.adherent_id=a.' . Adherent::PK,
            columns: [Adherent::PK, 'nom_adh', 'prenom_adh'],
            type: $select::JOIN_LEFT
        );

        $select->join(
            name: ['c' => PREFIX_DB . LEND_PREFIX . LendCategory::TABLE],
            on: 'o.' . LendCategory::PK . '=c.' . LendCategory::PK,
            columns: ['cat_active' => 'is_active', 'cat_name' => 'name', 'cat_rent_days' => 'rent_days'],
            type: $select::JOIN_LEFT
        );

        return $select;
    }

    /**
     * Get an object with its current rent and its category
     *
     * @param int $id Object ID
     */
    public function getWithCurrentRent(int $id): LendObject
    {
        $select = $this->buildBaseSelect();
        $select->where(['o.' . self::PK => $id]);
        $results = $this->zdb->execute($select);
        if ($results->count() === 1) {
            return new LendObject($this->zdb, $results->current());
        }
        return new LendObject($this->zdb);
    }

    /**
     * Get objects a member currently holds, first expected back first
     *
     * @param int $member_id Member ID
     *
     * @return LendObject[]
     */
    public function getBorrowedBy(int $member_id): array
    {
        $select = $this->buildBaseSelect();
        $select->where->equalTo('r.adherent_id', $member_id);
        $select->where->isNotNull('o.' . LendRent::PK);
        $select->order(['r.date_forecast', 'r.date_begin']);

        $objects = [];
        foreach ($this->zdb->execute($select) as $row) {
            $objects[] = new LendObject($this->zdb, $row);
        }
        return $objects;
    }

    /**
     * Count borrowed objects not returned at their expected return date
     */
    public function countOverdue(): int
    {
        $select = $this->zdb->select(LEND_PREFIX . self::TABLE, 'o');
        $select->columns(['count' => new Expression('COUNT(1)')]);
        $select->join(
            name: ['r' => PREFIX_DB . LEND_PREFIX . LendRent::TABLE],
            on: 'o.' . LendRent::PK . '=r.' . LendRent::PK,
            columns: []
        );
        $this->whereOverdue($select);
        return (int)$this->zdb->execute($select)->current()['count'];
    }

    /**
     * Keep objects whose current rent should have ended before today
     *
     * The expected return day is a borrow day: an object is late from the next day on.
     *
     * @param Select $select Statement, rents joined as r
     */
    private function whereOverdue(Select $select): void
    {
        $select->where
            ->isNotNull('o.' . LendRent::PK)
            ->lessThan('r.date_forecast', date('Y-m-d'));
    }

    /**
     * Builds the SELECT statement
     */
    protected function buildSelect(): Select
    {
        $select = $this->buildBaseSelect();
        $this->applyFilters($select);
        return $select;
    }

    /**
     * Builds the order clause
     *
     * @return array<string> SQL ORDER clauses
     */
    protected function buildOrderClause(): array
    {
        $fields = match ($this->filters->orderby) {
            self::ORDERBY_NAME => ['o.name'],
            self::ORDERBY_SERIAL => ['o.serial_number'],
            self::ORDERBY_PRICE => ['o.price'],
            self::ORDERBY_RENTPRICE => ['o.rent_price'],
            self::ORDERBY_WEIGHT => ['o.weight'],
            self::ORDERBY_LOCATION => ['l.name'],
            self::ORDERBY_BDATE => ['r.date_begin'],
            self::ORDERBY_FDATE => ['r.date_forecast'],
            self::ORDERBY_MEMBER => ['a.nom_adh', 'a.prenom_adh'],
            //homonymous categories must not be mixed: the objects list PDF relies on it
            self::ORDERBY_CATEGORY => ['c.name', 'o.category_id'],
            default => []
        };

        $direction = $this->filters->getDirection();
        return array_map(fn(string $field) => $field . ' ' . $direction, $fields);
    }

    /**
     * Create an entity from a resultset row
     *
     * @param ArrayObject<string,mixed> $row Resultset row
     */
    protected function createEntity(ArrayObject $row): LendObject
    {
        return new LendObject($this->zdb, $row);
    }

    /**
     * Add filters on objects
     *
     * Objects table must be aliased as "o", and categories one as "c".
     *
     * @param Select $select Select
     */
    public function applyFilters(Select $select): void
    {
        if (count($this->filters->selected) > 0) {
            $select->where->in('o.' . self::PK, $this->filters->selected);
        }

        //object and its category, if any, must be active
        if ($this->filters->active_filter === self::ACTIVE) {
            $select->where
                ->equalTo('o.is_active', 1)
                ->nest()
                    ->isNull('c.is_active')
                    ->or
                    ->equalTo('c.is_active', 1)
                ->unnest();
        } elseif ($this->filters->active_filter === self::INACTIVE) {
            $select->where
                ->nest()
                    ->equalTo('o.is_active', 0)
                    ->or
                    ->equalTo('c.is_active', 0)
                ->unnest();
        }

        switch ($this->filters->availability_filter) {
            case self::AVAILABILITY_AVAILABLE:
                $select->where
                    ->isNull('o.' . LendRent::PK)
                    ->equalTo('o.in_maintenance', 0);
                break;
            case self::AVAILABILITY_BORROWED:
                $select->where->isNotNull('o.' . LendRent::PK);
                break;
            case self::AVAILABILITY_OVERDUE:
                $this->whereOverdue($select);
                break;
            case self::AVAILABILITY_MAINTENANCE:
                $select->where->equalTo('o.in_maintenance', 1);
                break;
        }

        if ($this->filters->category_filter === -1) {
            $select->where->isNull('o.' . LendCategory::PK);
        } elseif ($this->filters->category_filter !== null) {
            $select->where->equalTo('o.' . LendCategory::PK, $this->filters->category_filter);
        }

        $search = (string)$this->filters->filter_str;
        if ($search === '') {
            return;
        }

        switch ($this->filters->field_filter) {
            case self::FILTER_NAME:
                $select->where
                    ->nest()
                        ->addPredicate($this->contains('o.name', $search))
                        ->orPredicate($this->contains('o.description', $search))
                    ->unnest();
                break;
            case self::FILTER_SERIAL:
                $select->where($this->contains('o.serial_number', $search));
                break;
            case self::FILTER_DIM:
                $select->where($this->contains('o.dimension', $search));
                break;
            case self::FILTER_ID:
                $select->where->equalTo('o.' . self::PK, (int)$search);
                break;
        }
    }
}
