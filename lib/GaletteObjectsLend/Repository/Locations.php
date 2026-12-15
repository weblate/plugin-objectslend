<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Repository;

use ArrayObject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Preferences;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Filters\LocationsList;
use Laminas\Db\ResultSet\ResultSet;
use Laminas\Db\Sql\Select;

/**
 * Storage locations list
 *
 * @author Mélissa Djebel <melissa.djebel@gmx.net>
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @extends AbstractRepository<LendLocation>
 */
class Locations extends AbstractRepository
{
    public const string TABLE = LendLocation::TABLE;
    public const string PK = LendLocation::PK;
    protected const string ALIAS = 'l';

    public const int FILTER_NAME = 0;

    public const int ORDERBY_ID = 0;
    public const int ORDERBY_NAME = 1;
    public const int ORDERBY_ACTIVE = 2;

    /** @var LocationsList */
    protected \Galette\Core\Pagination $filters;

    /**
     * Default constructor
     *
     * @param Db             $zdb         Database instance
     * @param Preferences    $preferences Preferences instance
     * @param Login          $login       Logged in instance
     * @param ?LocationsList $filters     Filtering
     */
    public function __construct(Db $zdb, Preferences $preferences, Login $login, ?LocationsList $filters = null)
    {
        parent::__construct(
            zdb: $zdb,
            preferences: $preferences,
            login: $login,
            entity: 'LendLocation',
            filters: $filters ?? new LocationsList($preferences)
        );
    }

    /**
     * Get locations list
     *
     * @param bool $as_loc return the results as an array of LendLocation objects
     * @param bool $count  true if we want to count rows
     * @param bool $limit  true if we want records pagination
     *
     * @return ($as_loc is true ? LendLocation[] : ResultSet)
     */
    public function getLocationsList(bool $as_loc = false, bool $count = true, bool $limit = true): array|ResultSet
    {
        return $this->fetchList($as_loc, $count, $limit);
    }

    /**
     * Get whole locations list
     *
     * @param bool $as_loc return the results as an array of LendLocation objects
     *
     * @return ($as_loc is true ? LendLocation[] : ResultSet)
     */
    public function getList(bool $as_loc = false): array|ResultSet
    {
        return $this->fetchList($as_loc, count: false, limit: false);
    }

    /**
     * Builds the SELECT statement
     */
    protected function buildSelect(): Select
    {
        $select = $this->zdb->select(LEND_PREFIX . self::TABLE, self::ALIAS);

        $this->whereActive($select, $this->filters->active_filter);

        if ((string)$this->filters->filter_str !== '') {
            $select->where($this->contains('l.name', $this->filters->filter_str));
        }

        return $select;
    }

    /**
     * Builds the order clause
     *
     * @return array<string> SQL ORDER clauses
     */
    protected function buildOrderClause(): array
    {
        $field = match ($this->filters->orderby) {
            self::ORDERBY_ID => self::PK,
            self::ORDERBY_NAME => 'name',
            self::ORDERBY_ACTIVE => 'is_active',
            default => null
        };

        return $field === null ? [] : [$field . ' ' . $this->filters->getDirection()];
    }

    /**
     * Create an entity from a resultset row
     *
     * @param ArrayObject<string,mixed> $row Resultset row
     */
    protected function createEntity(ArrayObject $row): LendLocation
    {
        return new LendLocation($this->zdb, $row);
    }

    /**
     * Get active locations, sorted by name
     *
     * @return LendLocation[]
     */
    public function getActiveLocations(): array
    {
        $select = $this->zdb->select(LEND_PREFIX . self::TABLE)
            ->where(['is_active' => 1])
            ->order('name');

        $locations = [];
        foreach ($this->zdb->execute($select) as $row) {
            $locations[] = new LendLocation($this->zdb, $row);
        }
        return $locations;
    }
}
