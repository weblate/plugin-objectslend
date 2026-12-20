<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\Crud;

use Galette\Controllers\Attributes\Route;
use Galette\Core\Pagination;
use GaletteObjectsLend\Entity\LendCategory;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Filters\LocationsList;
use GaletteObjectsLend\Repository\Locations;

/**
 * Storage locations controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @extends AbstractListController<LendLocation, LocationsList>
 */
#[Route(
    name: 'objectslend_location_add',
    pattern: '/location/add',
    handler: 'add'
)]
#[Route(
    name: 'objectslend_location_edit',
    pattern: '/location/edit/{id:\d+}',
    handler: 'edit'
)]
#[Route(
    name: 'objectslend_location_action_add',
    pattern: '/location/add',
    methods: 'POST',
    handler: 'doAdd'
)]
#[Route(
    name: 'objectslend_location_action_edit',
    pattern: '/location/edit/{id:\d+}',
    methods: 'POST',
    handler: 'doEdit'
)]
#[Route(
    name: 'objectslend_locations',
    pattern: '/locations[/{option:page|order}/{value:\d+}]',
    handler: 'list'
)]
#[Route(
    name: 'objectslend_filter_locations',
    pattern: '/locations/filter',
    methods: 'POST',
    handler: 'filter'
)]
#[Route(
    name: 'objectslend_remove_location',
    pattern: '/location/remove/{id:\d+}',
    handler: 'confirmDelete'
)]
#[Route(
    name: 'objectslend_doremove_location',
    pattern: '/location/remove/{id:\d+}',
    methods: 'POST',
    handler: 'delete'
)]
class LocationsController extends AbstractListController
{
    /**
     * Default filter name, used to store filters in session
     */
    public static function getDefaultFilterName(): string
    {
        return 'locations';
    }

    /**
     * Routes name part
     */
    protected function getEntityRouteName(): string
    {
        return 'location';
    }

    /**
     * Name of the list route
     */
    protected function getListRouteName(): string
    {
        return 'objectslend_locations';
    }

    /**
     * Create empty filters
     */
    protected function createFilters(): LocationsList
    {
        return new LocationsList($this->preferences);
    }

    /**
     * Apply posted filters specific to the list
     *
     * @param LocationsList       $filters Filters
     * @param array<string,mixed> $post    Posted values
     */
    protected function applyOwnFilters(Pagination $filters, array $post): void
    {
        //no filter besides text search and activity
    }

    /**
     * Get list template name and parameters
     *
     * @param LocationsList $filters Filters
     *
     * @return array{0: string, 1: array<string,mixed>}
     */
    protected function getListView(Pagination $filters): array
    {
        $locations = new Locations(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );
        $list = $locations->getLocationsList(as_loc: true);

        return [
            'locations_list',
            [
                'page_title'    => _T("Storage locations", "objectslend"),
                'locations'     => $list,
                'nb_locations'  => count($list)
            ]
        ];
    }

    /**
     * Load an entity
     *
     * @param ?int $id Entity ID, null for a new one
     */
    protected function loadEntity(?int $id): LendLocation
    {
        return new LendLocation($this->zdb, $id);
    }

    /**
     * Fill location from posted values
     *
     * @param LendLocation        $entity Location
     * @param array<string,mixed> $post   Posted values
     */
    protected function fillEntity(LendCategory|LendLocation $entity, array $post): void
    {
        $entity
            ->setName($post['name'])
            ->setActive(isset($post['is_active']));
    }

    /**
     * Get edit template name and parameters
     *
     * @param LendLocation $entity Location
     * @param string       $action Either add or edit
     *
     * @return array{0: string, 1: array<string,mixed>}
     */
    protected function getEditView(LendCategory|LendLocation $entity, string $action): array
    {
        if ($entity->getId() !== null) {
            $title = sprintf(
                //TRANS: %1$s is the location name
                _T('Edit location %1$s', 'objectslend'),
                $entity->getName()
            );
        } else {
            $title = _T("New location", "objectslend");
        }

        return [
            'location_edit',
            [
                'page_title'    => $title,
                'location'      => $entity
            ]
        ];
    }

    /**
     * Message displayed once the entity has been stored
     */
    protected function getStoredMessage(): string
    {
        return _T("Location has been saved", "objectslend");
    }

    /**
     * Message displayed when the entity cannot be stored
     */
    protected function getStoreErrorMessage(): string
    {
        return _T("An error occurred while storing the location.", "objectslend");
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        return sprintf(
            _T('Remove location %1$s', 'objectslend'),
            $this->loadEntity((int)$args['id'])->getName()
        );
    }
}
