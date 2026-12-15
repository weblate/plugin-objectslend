<?php

/**
 * This file is part of Galette Objects Lend plugin (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2013-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteObjectsLend\Controllers\tests\units;

use Analog\Analog;
use Galette\Tests\GaletteRoutingTestCase;
use GaletteObjectsLend\Entity\LendLocation;
use GaletteObjectsLend\Entity\LendObject;
use GaletteObjectsLend\Repository\Locations;

/**
 * Storage locations controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LocationsController extends GaletteRoutingTestCase
{
    protected int $seed = 20260923101542;
    protected bool $load_plugins = true;
    //a failing query aborts the whole transaction on PostgreSQL
    protected bool $db_transactions = false;

    /**
     * Start each test without locations, an upgrade may have created some
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendLocation::TABLE));
    }

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        $this->zdb->execute($this->zdb->delete(LEND_PREFIX . LendLocation::TABLE));
        parent::tearDown();
    }

    /**
     * Store a location
     *
     * @param string $name Name
     */
    private function addLocation(string $name): LendLocation
    {
        $location = new LendLocation($this->zdb);
        $location->setName($name)->setActive(active: true);
        $location->store();
        return $location;
    }

    /**
     * List locations
     */
    public function testList(): void
    {
        $this->logSuperAdmin();
        $this->addLocation('Shelf <A>');

        $test_response = $this->app->handle($this->createRequest(route_name: 'objectslend_locations'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Shelf &lt;A&gt;', $body);
        $this->assertStringContainsString('1 location', $body);
    }

    /**
     * Filters are stored in session, search string as is
     */
    public function testFilter(): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(route_name: 'objectslend_filter_locations', method: 'POST')
            ->withParsedBody([
                'filter_str' => '<A> & B',
                'active_filter' => (string)Locations::ACTIVE
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_locations')],
            $test_response->getHeader('Location')
        );

        $filters = $this->session->plugin_objectslend_locations_filter;
        $this->assertSame('<A> & B', $filters->filter_str);
        $this->assertSame(Locations::ACTIVE, $filters->active_filter);

        //search string is found
        $this->addLocation('Shelf <A> & B');
        $this->addLocation('Shelf C');
        $locations = new Locations(
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            filters: $filters
        );
        $this->assertCount(1, $locations->getLocationsList(as_loc: true));

        $request = $this->createRequest(route_name: 'objectslend_filter_locations', method: 'POST')
            ->withParsedBody(['clear_filter' => '1']);
        $this->app->handle($request);
        $this->assertNull($this->session->plugin_objectslend_locations_filter->filter_str);
    }

    /**
     * Locations are ordered from columns headers
     */
    public function testOrder(): void
    {
        $this->logSuperAdmin();
        $active = $this->addLocation('Garage');
        $inactive = $this->addLocation('Shelf');
        $inactive->setActive(active: false);
        $inactive->store();

        $ids = [(string)$active->getId(), (string)$inactive->getId()];
        $args = ['option' => 'order', 'value' => (string)Locations::ORDERBY_ACTIVE];
        $orders = [];
        for ($i = 0; $i < 2; ++$i) {
            $test_response = $this->app->handle($this->createRequest(route_name: 'objectslend_locations', route_args: $args));
            $this->assertSame(200, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            \Safe\preg_match_all('#/location/edit/(\d+)"#', (string)$test_response->getBody(), $matches);
            $orders[] = $matches[1];
        }

        //inactive first, then the other way round when the same header is used again
        $this->assertSame([[$ids[1], $ids[0]], $ids], $orders);

        $this->session->plugin_objectslend_locations_filter->reinit();
    }

    /**
     * Add and edit a location
     */
    public function testAddAndEdit(): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest(route_name: 'objectslend_location_action_add', method: 'POST')
            ->withParsedBody([
                'name' => 'Garage',
                'is_active' => '1'
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_locations')],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData(['success_detected' => ['Location has been saved']]);

        $list = (new Locations($this->zdb, $this->preferences, $this->login))->getList(as_loc: true);
        $this->assertCount(1, $list);
        $location = $list[0];
        $this->assertSame('Garage', $location->getName());
        $this->assertTrue($location->isActive());

        $test_response = $this->app->handle(
            $this->createRequest(route_name: 'objectslend_location_edit', route_args: ['id' => (string)$location->getId()])
        );
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString('value="Garage"', (string)$test_response->getBody());

        $request = $this->createRequest(
            route_name: 'objectslend_location_action_edit',
            route_args: ['id' => (string)$location->getId()],
            method: 'POST'
        )->withParsedBody(['name' => 'Garage (edited)']);
        $this->app->handle($request);
        $this->expectFlashData(['success_detected' => ['Location has been saved']]);

        $location = new LendLocation($this->zdb, $location->getId());
        $this->assertSame('Garage (edited)', $location->getName());
        $this->assertFalse($location->isActive());
    }

    /**
     * A location that cannot be stored brings the form back with posted values
     */
    public function testStoreError(): void
    {
        $this->logSuperAdmin();
        $name = str_repeat('x', 150);
        $request = $this->createRequest(route_name: 'objectslend_location_action_add', method: 'POST')
            ->withParsedBody(['name' => $name]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame(
            [$this->routeparser->urlFor('objectslend_location_add')],
            $test_response->getHeader('Location')
        );
        $this->expectFlashData(['error_detected' => ['An error occurred while storing the location.']]);
        $this->expectLogEntry(Analog::ERROR, 'Unable to store location #new');
        $this->expectLogEntry(Analog::ERROR, 'Query error');
        $this->assertSame($name, $this->session->form_values_objectslend_location_new['name']);
        $this->assertCount(0, (new Locations($this->zdb, $this->preferences, $this->login))->getList(as_loc: true));
    }

    /**
     * Removing a location keeps its objects, stored nowhere
     */
    public function testRemove(): void
    {
        $this->logSuperAdmin();
        $location = $this->addLocation('To be removed');
        $object = new LendObject($this->zdb);
        $object->setName('Stored object')->setLocationId($location->getId());
        $object->store();

        try {
            $test_response = $this->app->handle(
                $this->createRequest(route_name: 'objectslend_remove_location', route_args: ['id' => (string)$location->getId()])
            );
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertStringContainsString('Remove location To be removed', (string)$test_response->getBody());

            $request = $this->createRequest(
                route_name: 'objectslend_doremove_location',
                route_args: ['id' => (string)$location->getId()],
                method: 'POST'
            )->withParsedBody(['confirm' => '1']);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->assertNull((new LendLocation($this->zdb, $location->getId()))->getId());
            $this->assertNull((new LendObject($this->zdb, $object->getId()))->getLocationId());
        } finally {
            $object->delete();
        }
    }
}
